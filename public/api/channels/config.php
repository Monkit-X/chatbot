<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Config\Config;
use App\Database\Database;
use App\Security\CryptoService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelRegistry;
use App\Services\SubscriptionEntitlementService;
use App\Services\TelegramService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    $organizationId = SaaSAuth::organizationId();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $pdo = Database::getConnection();

    // 1. GET Channel Configurations
    if ($method === 'GET') {
        SaaSAuth::requirePermission('channels.view');

        $stmt = $pdo->prepare(
            'SELECT ci.id, ci.bot_id, ci.channel_type, ci.external_account_id, ci.external_account_name,
                    ci.status, ci.auth_type, ci.credentials, ci.webhook_secret, ci.health_status,
                    ci.last_error, ci.last_event_at, ci.updated_at, b.name AS bot_name
             FROM channel_integrations ci
             INNER JOIN bots b ON b.id = ci.bot_id
             WHERE ci.organization_id = ?
             ORDER BY ci.id ASC'
        );
        $stmt->execute([$organizationId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $configs = [];
        $configList = [];
        foreach ($rows as $row) {
            $type = $row['channel_type'];
            $creds = ChannelIntegrationService::maskCredentialsForApi($row);
            $rawWebhookSecret = (string) (CryptoService::decryptValue($row['webhook_secret'] ?? null) ?? '');
            $entry = [
                'id' => (int) $row['id'],
                'bot_id' => (int) $row['bot_id'],
                'bot_name' => $row['bot_name'],
                'channel_type' => $type,
                'external_account_id' => $row['external_account_id'],
                'external_account_name' => $row['external_account_name'],
                'status' => $row['status'],
                'auth_type' => $row['auth_type'] ?? 'token',
                'health_status' => $row['health_status'] ?? 'healthy',
                'last_error' => $row['last_error'] ?? null,
                'last_event_at' => $row['last_event_at'] ?? null,
                'credentials' => $creds,
                'has_webhook_secret' => ($rawWebhookSecret !== ''),
                'webhook_secret_masked' => $rawWebhookSecret !== '' ? CryptoService::maskSecret($rawWebhookSecret, 4, 4) : null,
                'updated_at' => $row['updated_at']
            ];
            if (!isset($configs[$type])) {
                $configs[$type] = $entry;
            }
            $configList[] = $entry;
        }

        echo json_encode([
            'success' => true,
            'configurations' => $configs,
            'integrations' => $configList
        ]);
        exit;
    }

    // 2. POST Save / Update Channel Configuration
    if ($method === 'POST') {
        SaaSAuth::requirePermission('channels.manage');

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $channelType = trim((string) ($input['channel_type'] ?? ''));
        $botId = (int) ($input['bot_id'] ?? 0);
        $integrationId = isset($input['integration_id']) ? (int) $input['integration_id'] : 0;
        $credentials = (array) ($input['credentials'] ?? []);

        if (!ChannelRegistry::isSupported($channelType)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Unsupported channel type. Supported: whatsapp, telegram, instagram, messenger']);
            exit;
        }

        if ($botId <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Valid bot_id is required']);
            exit;
        }

        SaaSAuth::requireBotAccess($botId);

        $existingForCheck = ChannelIntegrationService::findForOrganization($pdo, $organizationId, $channelType, null, $integrationId > 0 ? $integrationId : null);
        if ($integrationId > 0 && !$existingForCheck) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Channel integration access denied.']);
            exit;
        }
        SubscriptionEntitlementService::enforceExternalChannelLimit(
            $pdo,
            $organizationId,
            $channelType,
            $existingForCheck ? (int) $existingForCheck['id'] : null
        );

        // Instagram Direct, Facebook Messenger, Gmail Direct, and Microsoft 365 require OAuth for initial credential issuance; POST here only allows bot reassignment on an existing OAuth row
        if ($channelType === 'instagram' || $channelType === 'messenger' || $channelType === 'email_gmail' || $channelType === 'email_microsoft') {
            $label = match ($channelType) {
                'messenger' => 'Facebook Messenger',
                'email_gmail' => 'Gmail AI Assistant',
                'email_microsoft' => 'Microsoft 365 Email AI',
                default => 'Instagram Direct',
            };
            $oauthPath = match ($channelType) {
                'email_gmail' => '/api/channels/email/gmail/oauth_start.php',
                'email_microsoft' => '/api/channels/email/microsoft/oauth_start.php',
                default => '/api/channels/oauth/start.php',
            };
            if (!$existingForCheck) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => "{$label} must be connected via OAuth ({$oauthPath})."]);
                exit;
            }
            $pdo->prepare('UPDATE channel_integrations SET bot_id = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?')
                ->execute([$botId, (int) $existingForCheck['id'], $organizationId]);
            if ($channelType === 'email_gmail' || $channelType === 'email_microsoft') {
                $pdo->prepare('UPDATE channel_email_mailboxes SET bot_id = ?, updated_at = CURRENT_TIMESTAMP WHERE channel_integration_id = ? AND organization_id = ?')
                    ->execute([$botId, (int) $existingForCheck['id'], $organizationId]);
            }
            echo json_encode([
                'success' => true,
                'message' => "{$label} agent binding updated successfully.",
                'integration_id' => (int) $existingForCheck['id'],
                'channel_type' => $channelType,
                'status' => $existingForCheck['status']
            ]);
            exit;
        }

        $externalAccountId = null;
        $rawWebhookSecret = null;
        $preserveExistingSecret = false;
        $requestedWebhookUrl = trim((string) ($input['webhook_url'] ?? ($credentials['webhook_url'] ?? '')));
        unset($credentials['webhook_url']);
        $tgWebhookUrl = '';
        $tgBotToken = '';
        $tgEffectiveSecret = '';
        $preserveHealth = false;
        $clearWebhookSecret = false;
        if ($channelType === 'whatsapp') {
            $existingCreds = ($existingForCheck && is_array($existingForCheck['credentials_decrypted'] ?? null))
                ? $existingForCheck['credentials_decrypted']
                : [];
            $existingPhoneId = trim((string) ($existingCreds['phone_number_id'] ?? ($existingForCheck['external_account_id'] ?? '')));
            $existingToken = trim((string) ($existingCreds['access_token'] ?? ''));
            $existingVerifyToken = trim((string) ($existingCreds['verify_token'] ?? ($existingForCheck['webhook_secret_decrypted'] ?? '')));

            $hasPhoneKey = array_key_exists('phone_number_id', $credentials);
            $submittedPhoneId = $hasPhoneKey ? trim((string) $credentials['phone_number_id']) : '';
            if ($hasPhoneKey && $submittedPhoneId === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => 'Phone Number ID is required for WhatsApp.']);
                exit;
            }
            $phoneId = $submittedPhoneId !== '' ? $submittedPhoneId : $existingPhoneId;

            $submittedToken = trim((string) ($credentials['access_token'] ?? ''));
            $effectiveToken = $submittedToken !== '' ? $submittedToken : $existingToken;

            if ($phoneId === '' || $effectiveToken === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => 'Phone Number ID and Access Token are required for WhatsApp.']);
                exit;
            }

            $submittedVerifyToken = trim((string) ($credentials['verify_token'] ?? ''));
            if ($submittedVerifyToken !== '') {
                $verifyToken = $submittedVerifyToken;
            } elseif ($existingForCheck !== null && $existingVerifyToken !== '') {
                // Preserve existing verify_token on edits when no non-empty replacement is supplied
                $verifyToken = $existingVerifyToken;
            } else {
                // Auto-generate verify_token strictly on initial creation (or if none existed yet)
                $verifyToken = bin2hex(random_bytes(16));
            }

            $filteredSubmitted = array_filter($credentials, static function ($v): bool {
                return $v !== null && $v !== '';
            });
            $credentials = array_merge($existingCreds, $filteredSubmitted);
            $credentials['phone_number_id'] = $phoneId;
            $credentials['access_token'] = $effectiveToken;
            $credentials['verify_token'] = $verifyToken;

            $externalAccountId = $phoneId;
            // Keep GET verify_token separated from webhook_secret (webhook_secret must never validate Meta POST HMAC)
            $rawWebhookSecret = null;
            $clearWebhookSecret = true;
            $preserveHealth = ($existingForCheck !== null && $submittedToken === '');
        } elseif ($channelType === 'telegram') {
            $hasBotTokenKey = array_key_exists('bot_token', $credentials);
            $botToken = $hasBotTokenKey ? trim((string) $credentials['bot_token']) : '';
            $existingCreds = ($existingForCheck && is_array($existingForCheck['credentials_decrypted'] ?? null))
                ? $existingForCheck['credentials_decrypted']
                : [];
            $existingBotToken = trim((string) ($existingCreds['bot_token'] ?? ''));

            if ($hasBotTokenKey && $botToken === '') {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => 'Telegram Bot Token is required.']);
                exit;
            }

            if ($botToken === '') {
                if ($existingBotToken === '') {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'error' => 'Telegram Bot Token is required.']);
                    exit;
                }
                // Preserve existing encrypted credentials when updating agent binding / settings without rotating token
                $credentials = array_merge($existingCreds, array_filter($credentials, static function ($v): bool {
                    return $v !== null && $v !== '';
                }));
                $credentials['bot_token'] = $existingBotToken;
                $botToken = $existingBotToken;
                $preserveExistingSecret = true;
            }

            $externalAccountId = 'tg_hash_' . substr(hash('sha256', $botToken), 0, 24);
            $tgBotToken = $botToken;

            if ($requestedWebhookUrl !== '') {
                $scheme = strtolower((string) parse_url($requestedWebhookUrl, PHP_URL_SCHEME));
                $queryStr = (string) (parse_url($requestedWebhookUrl, PHP_URL_QUERY) ?? '');
                parse_str($queryStr, $queryVars);
                if (!filter_var($requestedWebhookUrl, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true)) {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'error' => 'Invalid Telegram webhook URL.']);
                    exit;
                }
                if (isset($queryVars['token']) || isset($queryVars['bot_token']) || str_contains($requestedWebhookUrl, $botToken)) {
                    http_response_code(422);
                    echo json_encode([
                        'success' => false,
                        'error' => 'Telegram webhook URL must not contain token query parameters; authentication uses X-Telegram-Bot-Api-Secret-Token.',
                    ]);
                    exit;
                }
                $tgWebhookUrl = $requestedWebhookUrl;
            } else {
                $appUrl = trim((string) Config::get('APP_URL', ''));
                if ($appUrl !== '' && str_starts_with(strtolower($appUrl), 'https://')) {
                    $tgWebhookUrl = rtrim($appUrl, '/') . '/api/channels/telegram/webhook.php';
                } else {
                    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8080';
                    $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
                    $tgWebhookUrl = "{$proto}://{$host}/api/channels/telegram/webhook.php";
                }
            }

            $existingTgSecret = trim((string) ($existingForCheck['webhook_secret_decrypted'] ?? ($existingCreds['secret_token'] ?? '')));
            $submittedSecretToken = trim((string) ($credentials['secret_token'] ?? ($credentials['verify_token'] ?? '')));
            if ($submittedSecretToken !== '') {
                if (!preg_match('/^[A-Za-z0-9_-]{1,256}$/', $submittedSecretToken)) {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'error' => 'Invalid Telegram webhook secret token format.']);
                    exit;
                }
                $rawWebhookSecret = $submittedSecretToken;
                $tgEffectiveSecret = $submittedSecretToken;
            } elseif ($existingTgSecret !== '' && preg_match('/^[A-Za-z0-9_-]{1,256}$/', $existingTgSecret)) {
                $rawWebhookSecret = $preserveExistingSecret ? null : $existingTgSecret;
                $tgEffectiveSecret = $existingTgSecret;
            } else {
                $rawWebhookSecret = bin2hex(random_bytes(24));
                $tgEffectiveSecret = $rawWebhookSecret;
            }
        } else {
            $rawWebhookSecret = (string) ($credentials['verify_token'] ?? bin2hex(random_bytes(16)));
        }

        try {
            $savedId = ChannelIntegrationService::saveIntegration(
                $pdo,
                $organizationId,
                $botId,
                $channelType,
                $credentials,
                $rawWebhookSecret,
                [
                    'integration_id' => $integrationId,
                    'external_account_id' => $externalAccountId,
                    'auth_type' => 'token',
                    'status' => 'active',
                    'preserve_health' => $preserveHealth,
                    'clear_webhook_secret' => $clearWebhookSecret,
                    'single_per_channel_compat' => $integrationId <= 0,
                ]
            );
        } catch (\RuntimeException $re) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => $re->getMessage()]);
            exit;
        }

        if ($channelType === 'telegram') {
            $webhookResult = TelegramService::setWebhookDetailed(
                $tgBotToken,
                $tgWebhookUrl,
                $tgEffectiveSecret !== '' ? $tgEffectiveSecret : null
            );
            if (empty($webhookResult['ok'])) {
                $safeDesc = trim((string) ($webhookResult['description'] ?? 'Unknown Telegram API error.'));
                $errMsg = 'Telegram credentials were saved, but automatic webhook registration failed: ' . $safeDesc;
                ChannelIntegrationService::markHealth($pdo, $savedId, 'error', $errMsg);
                http_response_code(422);
                echo json_encode([
                    'success' => false,
                    'error' => $errMsg,
                    'integration_id' => $savedId,
                    'channel_type' => 'telegram',
                    'webhook_registered' => false,
                    'webhook_url' => $tgWebhookUrl,
                ]);
                exit;
            }

            ChannelIntegrationService::markHealth($pdo, $savedId, 'healthy', null);
            echo json_encode([
                'success' => true,
                'message' => 'Telegram integration configured and webhook registered successfully.',
                'integration_id' => $savedId,
                'channel_type' => 'telegram',
                'status' => 'active',
                'webhook_registered' => true,
                'webhook_url' => $tgWebhookUrl,
            ]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'message' => ucfirst($channelType) . ' integration configured successfully.',
            'integration_id' => $savedId,
            'channel_type' => $channelType,
            'status' => 'active'
        ]);
        exit;
    }

    // 3. DELETE Disconnect Channel
    if ($method === 'DELETE') {
        SaaSAuth::requirePermission('channels.manage');

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
        $channelType = trim((string) ($input['channel_type'] ?? ($_GET['channel_type'] ?? '')));
        $integrationId = isset($input['integration_id']) ? (int) $input['integration_id'] : 0;

        if (!ChannelRegistry::isSupported($channelType)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Invalid channel type.']);
            exit;
        }

        if ($integrationId > 0) {
            $stmt = $pdo->prepare(
                'DELETE FROM channel_integrations WHERE id = ? AND organization_id = ? AND channel_type = ?'
            );
            $stmt->execute([$integrationId, $organizationId, $channelType]);
        } else {
            $stmt = $pdo->prepare(
                'DELETE FROM channel_integrations WHERE organization_id = ? AND channel_type = ?'
            );
            $stmt->execute([$organizationId, $channelType]);
        }

        echo json_encode([
            'success' => true,
            'message' => ucfirst($channelType) . ' disconnected successfully.'
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);

} catch (Throwable $e) {
    error_log('Channel config error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to process channel configuration.']);
}
