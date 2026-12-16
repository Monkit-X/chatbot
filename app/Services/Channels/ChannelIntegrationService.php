<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Security\CryptoService;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Tenant-isolated channel integration lookup, ownership enforcement,
 * credential encryption/masking, and health tracking.
 */
class ChannelIntegrationService
{
    /**
     * All secret field keys across supported and planned channel types.
     *
     * @var array<int, string>
     */
    public const SECRET_CREDENTIAL_FIELDS = [
        'access_token',
        'page_access_token',
        'user_access_token',
        'bot_token',
        'verify_token',
        'secret_token',
        'app_secret',
        'refresh_token',
        'id_token',
        'client_state',
        'signing_secret',
        'client_secret',
        'imap_password',
        'smtp_password',
    ];

    /**
     * Resolve an active integration for webhook processing with optional external_account_id match.
     * Enforces active bot + organization membership.
     *
     * @return array<string, mixed>|null
     */
    public static function findActiveByExternalAccount(
        PDO $pdo,
        string $channelType,
        string $externalAccountId
    ): ?array {
        $cleanChannel = strtolower(trim($channelType));
        $cleanAcct = trim($externalAccountId);
        if ($cleanChannel === '' || $cleanAcct === '') {
            return null;
        }

        $sql = 'SELECT ci.*, b.name AS bot_name, b.system_prompt, b.model, b.language, b.kb_only_mode, b.welcome_message
                FROM channel_integrations ci
                INNER JOIN bots b ON b.id = ci.bot_id AND b.organization_id = ci.organization_id
                WHERE ci.channel_type = ?
                  AND ci.status = "active"
                  AND ci.external_account_id = ?
                ORDER BY ci.id ASC
                LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$cleanChannel, $cleanAcct]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row && $cleanChannel === 'whatsapp') {
            // Backward compatibility for rows where external_account_id wasn't set yet
            $fallbackStmt = $pdo->prepare(
                'SELECT ci.*, b.name AS bot_name, b.system_prompt, b.model, b.language, b.kb_only_mode, b.welcome_message
                 FROM channel_integrations ci
                 INNER JOIN bots b ON b.id = ci.bot_id AND b.organization_id = ci.organization_id
                 WHERE ci.channel_type = "whatsapp"
                   AND ci.status = "active"
                   AND JSON_UNQUOTE(JSON_EXTRACT(ci.credentials, "$.phone_number_id")) = ?
                 ORDER BY ci.id ASC
                 LIMIT 1'
            );
            $fallbackStmt->execute([$cleanAcct]);
            $row = $fallbackStmt->fetch(PDO::FETCH_ASSOC);
        }

        return $row ? self::hydrateCredentials($row, $cleanChannel) : null;
    }

    /**
     * Resolve an integration strictly scoped to an organization (and optionally bot/integration ID).
     *
     * @return array<string, mixed>|null
     */
    public static function findForOrganization(
        PDO $pdo,
        int $organizationId,
        string $channelType,
        ?int $botId = null,
        ?int $integrationId = null
    ): ?array {
        $cleanChannel = strtolower(trim($channelType));
        if ($organizationId <= 0 || $cleanChannel === '') {
            return null;
        }

        $sql = 'SELECT ci.*, b.name AS bot_name, b.system_prompt, b.model, b.language, b.kb_only_mode, b.welcome_message
                FROM channel_integrations ci
                INNER JOIN bots b ON b.id = ci.bot_id AND b.organization_id = ci.organization_id
                WHERE ci.organization_id = ?
                  AND ci.channel_type = ?';
        $params = [$organizationId, $cleanChannel];

        if ($integrationId !== null && $integrationId > 0) {
            $sql .= ' AND ci.id = ?';
            $params[] = $integrationId;
        } elseif ($botId !== null && $botId > 0) {
            $sql .= ' AND ci.bot_id = ?';
            $params[] = $botId;
        }

        $sql .= ' ORDER BY ci.status = "active" DESC, ci.id ASC LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? self::hydrateCredentials($row, $cleanChannel) : null;
    }

    /**
     * Save or update a channel integration with strict bot ownership and cross-tenant external account conflict guard.
     *
     * @param array<string, mixed> $credentials
     * @param array<string, mixed> $options
     */
    public static function saveIntegration(
        PDO $pdo,
        int $organizationId,
        int $botId,
        string $channelType,
        array $credentials,
        ?string $rawWebhookSecret = null,
        array $options = []
    ): int {
        if ($organizationId <= 0 || $botId <= 0) {
            throw new InvalidArgumentException('Valid organization_id and bot_id are required.');
        }

        $cleanChannel = strtolower(trim($channelType));
        if ($cleanChannel === '') {
            throw new InvalidArgumentException('channel_type is required.');
        }

        // Verify bot belongs to organization
        $botCheck = $pdo->prepare('SELECT id FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
        $botCheck->execute([$botId, $organizationId]);
        if (!$botCheck->fetchColumn()) {
            throw new RuntimeException('Bot access denied for this organization.');
        }

        $externalAccountId = isset($options['external_account_id']) && trim((string) $options['external_account_id']) !== ''
            ? trim((string) $options['external_account_id'])
            : null;
        $externalAccountName = isset($options['external_account_name']) && trim((string) $options['external_account_name']) !== ''
            ? mb_substr(trim((string) $options['external_account_name']), 0, 255)
            : null;
        $integrationId = isset($options['integration_id']) ? (int) $options['integration_id'] : 0;
        $allowLegacySingleReplace = (bool) ($options['single_per_channel_compat'] ?? true);

        // Enforce cross-tenant external_account_id isolation on new saves
        if ($externalAccountId !== null && empty($options['allow_shared_test_account'])) {
            $conflictStmt = $pdo->prepare(
                'SELECT id FROM channel_integrations
                 WHERE channel_type = ?
                   AND external_account_id = ?
                   AND organization_id != ?
                   AND status = "active"
                 LIMIT 1'
            );
            $conflictStmt->execute([$cleanChannel, $externalAccountId, $organizationId]);
            if ($conflictStmt->fetchColumn()) {
                throw new RuntimeException('This external channel account is already connected to another workspace.');
            }
        }

        // Locate existing row to update (explicit ID -> same org+bot+channel -> legacy single-row compat for org+channel)
        $existingId = 0;
        if ($integrationId > 0) {
            $ownStmt = $pdo->prepare(
                'SELECT id FROM channel_integrations WHERE id = ? AND organization_id = ? AND channel_type = ? LIMIT 1'
            );
            $ownStmt->execute([$integrationId, $organizationId, $cleanChannel]);
            $existingId = (int) $ownStmt->fetchColumn();
            if ($existingId <= 0) {
                throw new RuntimeException('Channel integration access denied.');
            }
        } else {
            $sameBotStmt = $pdo->prepare(
                'SELECT id FROM channel_integrations WHERE organization_id = ? AND bot_id = ? AND channel_type = ? LIMIT 1'
            );
            $sameBotStmt->execute([$organizationId, $botId, $cleanChannel]);
            $existingId = (int) $sameBotStmt->fetchColumn();

            if ($existingId <= 0 && $allowLegacySingleReplace) {
                $legacyStmt = $pdo->prepare(
                    'SELECT id FROM channel_integrations WHERE organization_id = ? AND channel_type = ? ORDER BY id ASC LIMIT 1'
                );
                $legacyStmt->execute([$organizationId, $cleanChannel]);
                $existingId = (int) $legacyStmt->fetchColumn();
            }
        }

        $encryptedCreds = CryptoService::encryptFields($credentials, self::SECRET_CREDENTIAL_FIELDS);
        $credsJson = json_encode($encryptedCreds, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $webhookSecretEnc = ($rawWebhookSecret !== null && $rawWebhookSecret !== '')
            ? CryptoService::encryptForStorage($rawWebhookSecret)
            : null;

        $authType = trim((string) ($options['auth_type'] ?? 'token')) ?: 'token';
        $status = trim((string) ($options['status'] ?? 'active')) ?: 'active';
        $configJson = isset($options['config']) && is_array($options['config'])
            ? json_encode($options['config'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;
        $scopesJson = isset($options['scopes']) && is_array($options['scopes'])
            ? json_encode(array_values($options['scopes']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;
        $tokenExpiresAt = $options['token_expires_at'] ?? null;
        $refreshAfterAt = $options['refresh_after_at'] ?? null;
        $preserveHealth = !empty($options['preserve_health']);
        $clearWebhookSecret = !empty($options['clear_webhook_secret']);

        if ($existingId > 0) {
            $webhookSecretSql = $clearWebhookSecret ? 'NULL' : 'COALESCE(?, webhook_secret)';
            $healthSql = $preserveHealth ? '' : 'health_status = "healthy", last_error = NULL, ';
            $upd = $pdo->prepare(
                "UPDATE channel_integrations
                 SET bot_id = ?,
                     external_account_id = COALESCE(?, external_account_id),
                     external_account_name = COALESCE(?, external_account_name),
                     status = ?,
                     auth_type = ?,
                     credentials = ?,
                     webhook_secret = {$webhookSecretSql},
                     config = COALESCE(?, config),
                     scopes = COALESCE(?, scopes),
                     token_expires_at = COALESCE(?, token_expires_at),
                     refresh_after_at = COALESCE(?, refresh_after_at),
                     {$healthSql}
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND organization_id = ?"
            );
            $updParams = [
                $botId,
                $externalAccountId,
                $externalAccountName,
                $status,
                $authType,
                $credsJson,
            ];
            if (!$clearWebhookSecret) {
                $updParams[] = $webhookSecretEnc;
            }
            array_push(
                $updParams,
                $configJson,
                $scopesJson,
                $tokenExpiresAt,
                $refreshAfterAt,
                $existingId,
                $organizationId
            );
            $upd->execute($updParams);
            return $existingId;
        }

        $ins = $pdo->prepare(
            'INSERT INTO channel_integrations
                (organization_id, bot_id, channel_type, external_account_id, external_account_name,
                 status, auth_type, credentials, webhook_secret, config, scopes,
                 token_expires_at, refresh_after_at, health_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "healthy")'
        );
        $ins->execute([
            $organizationId,
            $botId,
            $cleanChannel,
            $externalAccountId,
            $externalAccountName,
            $status,
            $authType,
            $credsJson,
            $webhookSecretEnc,
            $configJson,
            $scopesJson,
            $tokenExpiresAt,
            $refreshAfterAt,
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * Build a safe masked representation of stored credentials for API responses (no raw secrets).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function maskCredentialsForApi(array $row): array
    {
        $rawCreds = is_array($row['credentials_decrypted'] ?? null)
            ? $row['credentials_decrypted']
            : CryptoService::decryptFields(
                json_decode((string) ($row['credentials'] ?? '{}'), true) ?: [],
                self::SECRET_CREDENTIAL_FIELDS
            );

        $safe = $rawCreds;
        foreach (self::SECRET_CREDENTIAL_FIELDS as $field) {
            if (!empty($safe[$field])) {
                $val = (string) $safe[$field];
                $prefixLen = $field === 'bot_token' ? 8 : ($field === 'access_token' ? 6 : 4);
                if (in_array($field, ['access_token', 'page_access_token', 'user_access_token', 'bot_token', 'verify_token'], true)) {
                    $safe[$field . '_masked'] = CryptoService::maskSecret($val, $prefixLen, 4);
                }
                $safe['has_' . $field] = true;
                unset($safe[$field]);
            }
        }

        return $safe;
    }

    public static function touchLastEvent(PDO $pdo, int $integrationId): void
    {
        if ($integrationId <= 0) {
            return;
        }
        $pdo->prepare(
            'UPDATE channel_integrations
             SET last_event_at = UTC_TIMESTAMP(), health_status = "healthy", last_error = NULL
             WHERE id = ?'
        )->execute([$integrationId]);
    }

    public static function markHealth(PDO $pdo, int $integrationId, string $healthStatus, ?string $error = null): void
    {
        if ($integrationId <= 0) {
            return;
        }
        $pdo->prepare(
            'UPDATE channel_integrations
             SET health_status = ?, last_error = ?, last_health_check_at = UTC_TIMESTAMP()
             WHERE id = ?'
        )->execute([
            mb_substr(trim($healthStatus) ?: 'error', 0, 32),
            $error !== null ? mb_substr($error, 0, 1000) : null,
            $integrationId,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function hydrateCredentials(array $row, ?string $channelType = null): array
    {
        $creds = json_decode((string) ($row['credentials'] ?? '{}'), true);
        if (!is_array($creds)) {
            $creds = [];
        }
        $row['credentials_decrypted'] = CryptoService::decryptFields($creds, self::SECRET_CREDENTIAL_FIELDS);
        $row['webhook_secret_decrypted'] = !empty($row['webhook_secret'])
            ? (string) (CryptoService::decryptValue((string) $row['webhook_secret']) ?? '')
            : '';
        $row['config_decoded'] = !empty($row['config']) ? (json_decode((string) $row['config'], true) ?: []) : [];
        return $row;
    }
}
