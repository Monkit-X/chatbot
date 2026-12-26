<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Config\Config;
use App\Database\Database;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Shared OAuth refresh & webhook renewal reliability policy (Phase 4 Stage 4 - G5 & G6).
 *
 * Centralizes:
 * - Validated OAUTH_REFRESH_BUFFER_SECONDS configuration
 * - Non-racing MySQL advisory locks (`GET_LOCK` acquired/timeout/error + safe release)
 * - Transient vs permanent failure classification & bounded UTC exponential cooldowns
 * - Mailbox push-subscription expiration classification
 * - Secret-safe error sanitization via ChannelErrorSanitizer
 */
class EmailOAuthRenewalPolicy
{
    public const REFRESH_BUFFER_SETTING_KEY = 'OAUTH_REFRESH_BUFFER_SECONDS';
    public const DEFAULT_REFRESH_BUFFER_SECONDS = 300; // 5 minutes
    public const MIN_REFRESH_BUFFER_SECONDS = 60;
    public const MAX_REFRESH_BUFFER_SECONDS = 1800;

    public const DEFAULT_LOCK_WAIT_SECONDS = 5;

    public const OAUTH_MIN_COOLDOWN_SECONDS = 30;
    public const OAUTH_MAX_COOLDOWN_SECONDS = 900; // 15 minutes

    public const RENEWAL_MIN_COOLDOWN_SECONDS = 60;
    public const RENEWAL_MAX_COOLDOWN_SECONDS = 3600; // 1 hour

    public const SETTING_OAUTH_PREFIX = 'runtime.oauth_refresh_state.';
    public const SETTING_RENEWAL_PREFIX = 'runtime.email_renewal_state.';

    /**
     * Validate an explicit OAUTH_REFRESH_BUFFER_SECONDS candidate strictly as a positive integer within [60..1800].
     *
     * @return array{valid:bool, value:int, error:?string}
     */
    public static function validateRefreshBufferSeconds(mixed $raw): array
    {
        if (is_bool($raw) || $raw === null) {
            return [
                'valid' => false,
                'value' => self::DEFAULT_REFRESH_BUFFER_SECONDS,
                'error' => 'OAUTH_REFRESH_BUFFER_SECONDS must be an integer between ' . self::MIN_REFRESH_BUFFER_SECONDS . ' and ' . self::MAX_REFRESH_BUFFER_SECONDS . '.',
            ];
        }

        if (is_int($raw)) {
            $intVal = $raw;
        } elseif (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || preg_match('/^\d+$/', $trimmed) !== 1) {
                return [
                    'valid' => false,
                    'value' => self::DEFAULT_REFRESH_BUFFER_SECONDS,
                    'error' => 'OAUTH_REFRESH_BUFFER_SECONDS must be a positive integer string.',
                ];
            }
            $intVal = (int) $trimmed;
        } else {
            return [
                'valid' => false,
                'value' => self::DEFAULT_REFRESH_BUFFER_SECONDS,
                'error' => 'OAUTH_REFRESH_BUFFER_SECONDS must be an integer.',
            ];
        }

        if ($intVal < self::MIN_REFRESH_BUFFER_SECONDS || $intVal > self::MAX_REFRESH_BUFFER_SECONDS) {
            return [
                'valid' => false,
                'value' => self::DEFAULT_REFRESH_BUFFER_SECONDS,
                'error' => sprintf(
                    'OAUTH_REFRESH_BUFFER_SECONDS (%d) out of allowed range [%d..%d].',
                    $intVal,
                    self::MIN_REFRESH_BUFFER_SECONDS,
                    self::MAX_REFRESH_BUFFER_SECONDS
                ),
            ];
        }

        return ['valid' => true, 'value' => $intVal, 'error' => null];
    }

    /**
     * Resolve shared OAUTH_REFRESH_BUFFER_SECONDS across Google & Microsoft providers.
     * Priority: env Config::get('OAUTH_REFRESH_BUFFER_SECONDS') -> DB system_settings -> default 300s.
     * Invalid configured values log a sanitized warning and fall back safely to 300s.
     */
    public static function getRefreshBufferSeconds(?PDO $pdo = null): int
    {
        $envRaw = Config::get(self::REFRESH_BUFFER_SETTING_KEY);
        if ($envRaw !== null && trim($envRaw) !== '') {
            $check = self::validateRefreshBufferSeconds($envRaw);
            if ($check['valid']) {
                return $check['value'];
            }
            error_log('[OAuthPolicy] Ignoring invalid env OAUTH_REFRESH_BUFFER_SECONDS; using default ' . self::DEFAULT_REFRESH_BUFFER_SECONDS . 's: ' . $check['error']);
            return self::DEFAULT_REFRESH_BUFFER_SECONDS;
        }

        if ($pdo !== null) {
            try {
                $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
                $stmt->execute([self::REFRESH_BUFFER_SETTING_KEY]);
                $dbRaw = $stmt->fetchColumn();
                if (is_string($dbRaw) && trim($dbRaw) !== '') {
                    $check = self::validateRefreshBufferSeconds($dbRaw);
                    if ($check['valid']) {
                        return $check['value'];
                    }
                    error_log('[OAuthPolicy] Ignoring invalid DB OAUTH_REFRESH_BUFFER_SECONDS; using default ' . self::DEFAULT_REFRESH_BUFFER_SECONDS . 's.');
                    return self::DEFAULT_REFRESH_BUFFER_SECONDS;
                }
            } catch (Throwable) {
            }
        }

        return self::DEFAULT_REFRESH_BUFFER_SECONDS;
    }

    public static function oauthLockName(string $provider, int $integrationId): string
    {
        $prefix = $provider === 'microsoft' ? 'ms_refresh_' : 'gm_refresh_';
        return $prefix . max(0, $integrationId);
    }

    public static function renewalLockName(string $provider, int $orgId, int $mailboxId, int $integrationId = 0): string
    {
        $prefix = $provider === 'microsoft' ? 'ms_sub_' : 'gm_watch_';
        $scope = $mailboxId > 0 ? ('mb:' . $orgId . ':' . $mailboxId) : ('int:' . $orgId . ':' . $integrationId);
        return $prefix . substr(hash('sha256', $scope), 0, 32);
    }

    public static function oauthStateSettingKey(string $provider, int $integrationId): string
    {
        $cleanProv = $provider === 'microsoft' ? 'microsoft' : 'gmail';
        return self::SETTING_OAUTH_PREFIX . $cleanProv . '.' . max(0, $integrationId);
    }

    public static function renewalStateSettingKey(string $provider, int $mailboxId): string
    {
        $cleanProv = $provider === 'microsoft' ? 'microsoft' : 'gmail';
        return self::SETTING_RENEWAL_PREFIX . $cleanProv . '.' . max(0, $mailboxId);
    }

    /**
     * Explicitly acquire a MySQL session advisory lock, distinguishing:
     * - `acquired` (`1`)
     * - `timeout` (`0`)
     * - `error` (`NULL` or query/connection failure)
     *
     * @return array{status:string, acquired:bool, connection_lost:bool, error:?string}
     */
    public static function acquireAdvisoryLock(PDO $pdo, string $lockName, int $waitSeconds = self::DEFAULT_LOCK_WAIT_SECONDS): array
    {
        $cleanWait = max(0, min(30, $waitSeconds));
        try {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
            $stmt->execute([$lockName, $cleanWait]);
            $val = $stmt->fetchColumn();
            if ($val === false || $val === null) {
                return [
                    'status' => 'error',
                    'acquired' => false,
                    'connection_lost' => false,
                    'error' => 'MySQL GET_LOCK returned NULL/error.',
                ];
            }
            if ((int) $val === 1) {
                return [
                    'status' => 'acquired',
                    'acquired' => true,
                    'connection_lost' => false,
                    'error' => null,
                ];
            }
            return [
                'status' => 'timeout',
                'acquired' => false,
                'connection_lost' => false,
                'error' => 'Lock acquisition timed out.',
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'error',
                'acquired' => false,
                'connection_lost' => Database::isConnectionLoss($e),
                'error' => ChannelErrorSanitizer::sanitize($e->getMessage(), [], 300),
            ];
        }
    }

    public static function releaseAdvisoryLock(PDO $pdo, string $lockName): void
    {
        try {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$lockName]);
        } catch (Throwable) {
        }
    }

    public static function parseUtc(?string $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        foreach (['Y-m-d\TH:i:s\Z', 'Y-m-d H:i:s'] as $fmt) {
            $dt = DateTimeImmutable::createFromFormat($fmt, $trimmed, $utc);
            if ($dt instanceof DateTimeImmutable) {
                return $dt->getTimestamp();
            }
        }

        try {
            $dt = new DateTimeImmutable($trimmed, $utc);
            return $dt->getTimestamp();
        } catch (Throwable) {
            return null;
        }
    }

    public static function formatUtcIso(int $ts): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    public static function classifyExpiryState(?string $expiresAtUtc, int $expiringThresholdSeconds, ?int $nowTs = null): string
    {
        $ts = self::parseUtc($expiresAtUtc);
        if ($ts === null) {
            return 'missing';
        }
        $now = $nowTs ?? time();
        if ($ts <= $now) {
            return 'expired';
        }
        if ($ts <= ($now + max(0, $expiringThresholdSeconds))) {
            return 'expiring';
        }
        return 'active';
    }

    /**
     * @param array<string, string> $headers
     */
    public static function parseRetryAfterSeconds(array $headers): ?int
    {
        $raw = '';
        foreach ($headers as $k => $v) {
            if (strtolower((string) $k) === 'retry-after') {
                $raw = trim((string) $v);
                break;
            }
        }
        if ($raw === '') {
            return null;
        }
        if (ctype_digit($raw)) {
            return max(5, min(3600, (int) $raw));
        }
        $parsed = self::parseUtc($raw);
        $now = time();
        if ($parsed !== null && $parsed > $now) {
            return max(5, min(3600, $parsed - $now));
        }
        return null;
    }

    /**
     * Classify Google/Microsoft OAuth refresh responses into transient vs permanent failures.
     * Never treats every HTTP 400 blindly as permanent or retries revoked grants endlessly.
     *
     * @param array<string, mixed>|null $data
     * @param array<string, string> $headers
     * @return array{permanent:bool, token_expired:bool, retry_after:?int, category:string, sanitized_error:string}
     */
    public static function classifyOAuthRefreshFailure(
        int $httpCode,
        ?array $data,
        string $rawBody,
        array $headers = [],
        array $explicitSecrets = []
    ): array {
        $errCode = is_array($data) ? strtolower(trim((string) ($data['error'] ?? ''))) : '';
        $errDescRaw = is_array($data)
            ? (string) ($data['error_description'] ?? ($data['error'] ?? "HTTP {$httpCode}"))
            : ($httpCode === 0 ? ($rawBody !== '' ? $rawBody : 'Network connection failure') : "HTTP {$httpCode}");
        $sanitized = ChannelErrorSanitizer::sanitize($errDescRaw, $explicitSecrets, 300);
        if ($sanitized === '') {
            $sanitized = "HTTP {$httpCode}";
        }

        $retryAfter = self::parseRetryAfterSeconds($headers);
        $permCodes = ['invalid_grant', 'unauthorized_client', 'invalid_client', 'interaction_required', 'consent_required', 'unsupported_grant_type'];
        $revokedAadsts = ['AADSTS50173', 'AADSTS70008', 'AADSTS700082', 'AADSTS65001', 'AADSTS700016', 'AADSTS7000215', 'AADSTS9002313'];
        $hasPermanentAadsts = false;
        foreach ($revokedAadsts as $aad) {
            if (str_contains($errDescRaw, $aad)) {
                $hasPermanentAadsts = true;
                break;
            }
        }

        $isTokenExpired = in_array($errCode, ['invalid_grant', 'interaction_required', 'consent_required', 'unauthorized_client'], true)
            || $httpCode === 401
            || $hasPermanentAadsts;

        $isPermanent = $isTokenExpired || in_array($errCode, $permCodes, true) || $httpCode === 403;

        if ($isPermanent) {
            return [
                'permanent' => true,
                'token_expired' => $isTokenExpired || $httpCode === 401,
                'retry_after' => null,
                'category' => $errCode !== '' ? $errCode : ($httpCode === 401 || $httpCode === 403 ? 'oauth_unauthorized' : 'oauth_permanent'),
                'sanitized_error' => $sanitized,
            ];
        }

        $isTransient = ($httpCode === 0 || $httpCode === 408 || $httpCode === 429 || $httpCode >= 500)
            || in_array($errCode, ['temporarily_unavailable', 'server_error', 'slow_down'], true);

        return [
            'permanent' => false,
            'token_expired' => false,
            'retry_after' => $retryAfter,
            'category' => $isTransient ? ($httpCode === 429 ? 'rate_limited' : 'oauth_transient') : 'oauth_error',
            'sanitized_error' => $sanitized,
        ];
    }

    /**
     * Classify Gmail Watch / Microsoft Graph subscription renewal errors into transient vs permanent.
     *
     * @param array<string, mixed>|null $json
     * @param array<string, string> $headers
     * @return array{permanent:bool, token_expired:bool, retry_after:?int, category:string, sanitized_error:string}
     */
    public static function classifyRenewalFailure(
        string $provider,
        int $httpCode,
        ?array $json,
        string $rawBody,
        array $headers = [],
        array $explicitSecrets = []
    ): array {
        $errNode = is_array($json['error'] ?? null) ? $json['error'] : null;
        $graphCode = is_array($errNode) ? strtolower(trim((string) ($errNode['code'] ?? ''))) : '';
        $defaultLabel = $provider === 'microsoft' ? 'Microsoft Graph subscription failed' : 'Gmail watch failed';
        $rawMsg = is_array($errNode)
            ? (string) ($errNode['message'] ?? $defaultLabel)
            : ($httpCode === 0 ? ($rawBody !== '' ? $rawBody : 'Network connection failure') : "HTTP {$httpCode}");
        $sanitized = ChannelErrorSanitizer::sanitize($rawMsg, $explicitSecrets, 300);
        if ($sanitized === '') {
            $sanitized = $defaultLabel;
        }

        $retryAfter = self::parseRetryAfterSeconds($headers);
        $isAuthExpired = ($httpCode === 401)
            || ($provider === 'microsoft' && $httpCode === 403 && in_array($graphCode, ['invalidauthenticationtoken', 'authenticationtokenexpired', 'accessdenied', ''], true));

        $permanentGraphCodes = [
            'invalidauthenticationtoken',
            'authenticationtokenexpired',
            'mailboxnotenabledforrestapi',
            'accessdenied',
            'authorization_requestdenied',
            'insufficient_privileges',
        ];
        $gmailReason = '';
        if ($provider === 'gmail' && is_array($errNode['errors'][0] ?? null)) {
            $gmailReason = strtolower(trim((string) ($errNode['errors'][0]['reason'] ?? '')));
        }
        $permanentGmailReasons = ['forbidden', 'autherror', 'insufficientpermissions', 'invalidtopic', 'notfound'];

        $isPermanent = $isAuthExpired
            || ($httpCode === 403)
            || ($provider === 'microsoft' && in_array($graphCode, $permanentGraphCodes, true))
            || ($provider === 'gmail' && in_array($gmailReason, $permanentGmailReasons, true));

        $isTransient = !$isPermanent && ($httpCode === 0 || $httpCode === 408 || $httpCode === 429 || $httpCode >= 500);

        $category = $isAuthExpired
            ? 'token_expired'
            : ($isPermanent
                ? 'renewal_permanent'
                : ($httpCode === 429 ? 'rate_limited' : ($isTransient ? 'renewal_transient' : 'renewal_error')));

        return [
            'permanent' => $isPermanent,
            'token_expired' => $isAuthExpired,
            'retry_after' => $retryAfter,
            'category' => $category,
            'sanitized_error' => $sanitized,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function readRuntimeState(PDO $pdo, string $settingKey): ?array
    {
        try {
            $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
            $stmt->execute([$settingKey]);
            $raw = $stmt->fetchColumn();
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    public static function writeRuntimeState(PDO $pdo, string $settingKey, array $state): void
    {
        if (!empty($state['last_error']) && is_string($state['last_error'])) {
            $state['last_error'] = ChannelErrorSanitizer::sanitize($state['last_error'], [], 500);
        }
        $state['updated_at'] = self::formatUtcIso(time());
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return;
        }

        try {
            $stmt = $pdo->prepare(
                'INSERT INTO system_settings (setting_key, setting_value, is_encrypted, group_name)
                 VALUES (?, ?, 0, "runtime")
                 ON DUPLICATE KEY UPDATE
                    setting_value = VALUES(setting_value),
                    is_encrypted = 0,
                    group_name = "runtime",
                    updated_at = CURRENT_TIMESTAMP'
            );
            $stmt->execute([$settingKey, $json]);
        } catch (Throwable $e) {
            error_log('[OAuthPolicy] Failed persisting runtime state: ' . ChannelErrorSanitizer::sanitize($e->getMessage(), [], 250));
        }
    }

    public static function deleteRuntimeState(PDO $pdo, string $settingKey): void
    {
        try {
            $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$settingKey]);
        } catch (Throwable) {
        }
    }

    /**
     * Evaluate whether a mailbox/integration is currently suppressed by an active cooldown or permanent failure.
     *
     * @return array{blocked:bool, permanent:bool, retry_after:int, state:?array<string, mixed>}
     */
    public static function checkCooldown(PDO $pdo, string $settingKey, ?int $nowTs = null): array
    {
        $state = self::readRuntimeState($pdo, $settingKey);
        if ($state === null) {
            return ['blocked' => false, 'permanent' => false, 'retry_after' => 0, 'state' => null];
        }

        $now = $nowTs ?? time();
        if (!empty($state['permanent'])) {
            return ['blocked' => true, 'permanent' => true, 'retry_after' => 0, 'state' => $state];
        }

        $nextRetryTs = self::parseUtc(isset($state['next_retry_at']) ? (string) $state['next_retry_at'] : null);
        if ($nextRetryTs !== null && $nextRetryTs > $now) {
            return [
                'blocked' => true,
                'permanent' => false,
                'retry_after' => $nextRetryTs - $now,
                'state' => $state,
            ];
        }

        return ['blocked' => false, 'permanent' => false, 'retry_after' => 0, 'state' => $state];
    }

    /**
     * Record a transient or permanent failure with bounded exponential backoff in UTC.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    public static function recordFailure(
        PDO $pdo,
        string $settingKey,
        array $meta,
        bool $permanent,
        ?int $retryAfterHeader,
        int $minBackoffSeconds,
        int $maxBackoffSeconds,
        string $error,
        ?int $nowTs = null
    ): array {
        $now = $nowTs ?? time();
        $prior = self::readRuntimeState($pdo, $settingKey) ?? [];
        $failures = ((int) ($prior['failure_count'] ?? 0)) + 1;
        $cleanError = ChannelErrorSanitizer::sanitize($error, [], 500);

        if ($permanent) {
            $delay = 0;
            $nextRetryIso = null;
            $status = 'permanent_failed';
        } else {
            $exp = max(0, min(16, $failures - 1));
            $computed = (int) min($maxBackoffSeconds, max($minBackoffSeconds, $minBackoffSeconds * (2 ** $exp)));
            if ($retryAfterHeader !== null && $retryAfterHeader > 0) {
                $delay = max($computed, min(3600, $retryAfterHeader));
            } else {
                $delay = $computed;
            }
            $nextRetryIso = self::formatUtcIso($now + $delay);
            $status = 'cooldown';
        }

        $state = array_merge($meta, [
            'status' => $status,
            'failure_count' => $failures,
            'permanent' => $permanent,
            'backoff_seconds' => $delay,
            'last_error' => $cleanError,
            'last_failed_at' => self::formatUtcIso($now),
            'next_retry_at' => $nextRetryIso,
            'updated_at' => self::formatUtcIso($now),
        ]);

        self::writeRuntimeState($pdo, $settingKey, $state);
        return $state;
    }

    public static function clearStatesForIntegration(PDO $pdo, string $provider, int $integrationId, ?int $mailboxId = null): void
    {
        if ($integrationId > 0) {
            self::deleteRuntimeState($pdo, self::oauthStateSettingKey($provider, $integrationId));
        }
        if ($mailboxId !== null && $mailboxId > 0) {
            self::deleteRuntimeState($pdo, self::renewalStateSettingKey($provider, $mailboxId));
        }
    }
}
