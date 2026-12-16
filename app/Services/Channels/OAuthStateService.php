<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Security\CryptoService;
use InvalidArgumentException;
use PDO;

/**
 * Cryptographically secure, expiring, single-use OAuth CSRF & PKCE state manager.
 */
class OAuthStateService
{
    public const DEFAULT_TTL_SECONDS = 600;

    /**
     * Issue a single-use OAuth state token and store only its SHA-256 hash in MySQL.
     *
     * @param array<string, mixed> $metadata
     * @return array{state: string, code_challenge: ?string, expires_at: string}
     */
    public static function createState(
        PDO $pdo,
        int $organizationId,
        int $userId,
        int $botId,
        string $channelType,
        ?string $redirectUri = null,
        array $metadata = [],
        bool $withPkce = false,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS
    ): array {
        if ($organizationId <= 0 || $userId <= 0 || $botId <= 0) {
            throw new InvalidArgumentException('Valid organization, user, and bot IDs are required.');
        }

        $cleanChannel = strtolower(trim($channelType));
        if ($cleanChannel === '') {
            throw new InvalidArgumentException('Channel type is required.');
        }

        // Purge expired states opportunistically using UTC consistently
        $pdo->exec('DELETE FROM channel_oauth_states WHERE expires_at < UTC_TIMESTAMP()');

        $rawState = bin2hex(random_bytes(32));
        $stateHash = hash('sha256', $rawState);

        $codeVerifier = null;
        $codeChallenge = null;
        $codeVerifierEnc = null;
        if ($withPkce) {
            $codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
            $codeVerifierEnc = CryptoService::encryptForStorage($codeVerifier);
        }

        $ttl = max(60, min(1800, $ttlSeconds));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $ttl);

        $stmt = $pdo->prepare(
            'INSERT INTO channel_oauth_states
                (state_token_hash, organization_id, user_id, bot_id, channel_type, code_verifier_enc, redirect_uri, metadata, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $stateHash,
            $organizationId,
            $userId,
            $botId,
            $cleanChannel,
            $codeVerifierEnc,
            $redirectUri !== null ? mb_substr($redirectUri, 0, 500) : null,
            !empty($metadata) ? json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            $expiresAt,
        ]);

        return [
            'state' => $rawState,
            'code_challenge' => $codeChallenge,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Atomically validate and consume an OAuth state token (single-use, unexpired, tenant & channel bound).
     *
     * @return array<string, mixed>|null
     */
    public static function consumeState(
        PDO $pdo,
        string $rawState,
        int $organizationId,
        string $channelType
    ): ?array {
        $cleanState = trim($rawState);
        $cleanChannel = strtolower(trim($channelType));
        if ($cleanState === '' || $organizationId <= 0 || $cleanChannel === '') {
            return null;
        }

        $stateHash = hash('sha256', $cleanState);

        $upd = $pdo->prepare(
            'UPDATE channel_oauth_states
             SET consumed_at = UTC_TIMESTAMP()
             WHERE state_token_hash = ?
               AND organization_id = ?
               AND channel_type = ?
               AND consumed_at IS NULL
               AND expires_at > UTC_TIMESTAMP()'
        );
        $upd->execute([$stateHash, $organizationId, $cleanChannel]);

        if ($upd->rowCount() !== 1) {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT id, organization_id, user_id, bot_id, channel_type, code_verifier_enc, redirect_uri, metadata, expires_at, consumed_at
             FROM channel_oauth_states
             WHERE state_token_hash = ?
             LIMIT 1'
        );
        $stmt->execute([$stateHash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $row['code_verifier'] = !empty($row['code_verifier_enc'])
            ? CryptoService::decryptValue((string) $row['code_verifier_enc'])
            : null;
        unset($row['code_verifier_enc']);
        $row['metadata'] = !empty($row['metadata']) ? (json_decode((string) $row['metadata'], true) ?: []) : [];

        return $row;
    }
}
