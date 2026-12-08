<?php

declare(strict_types=1);

namespace App\Security;

use App\Config\Config;
use App\Database\Database;
use App\Services\RedisService;
use App\Services\SystemSettingsService;
use PDO;
use Throwable;

class RateLimiter
{
    private static function redisKey(string $key): string
    {
        return 'monkitx:rl:' . sha1($key);
    }

    /**
     * Increment the hit count for a key.
     *
     * @param string $key Unique identifier for the rate limiter bucket
     * @param int $decaySeconds Seconds until the rate limit expires
     * @return int Current number of hits
     */
    public static function hit(string $key, int $decaySeconds = 60): int
    {
        $ttl = max(1, $decaySeconds);
        if (RedisService::isConfigured()) {
            $hits = RedisService::incr(self::redisKey($key), $ttl);
            if ($hits !== null) {
                return $hits;
            }
        }

        try {
            $pdo = Database::getConnection();

            // Periodic garbage collection (1% chance)
            if (mt_rand(1, 100) === 1) {
                self::cleanExpired();
            }

            $stmt = $pdo->prepare(
                'INSERT INTO rate_limits (`key`, hits, expires_at)
                 VALUES (?, 1, DATE_ADD(NOW(), INTERVAL ? SECOND))
                 ON DUPLICATE KEY UPDATE
                     hits = IF(expires_at < NOW(), 1, hits + 1),
                     expires_at = IF(expires_at < NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), expires_at)'
            );

            $stmt->execute([$key, $decaySeconds, $decaySeconds]);

            return self::attempts($key);
        } catch (Throwable $e) {
            error_log('RateLimiter hit error: ' . $e->getMessage());
            return 1;
        }
    }

    /**
     * Check if a key has exceeded the maximum attempts.
     */
    public static function tooManyAttempts(string $key, int $maxAttempts): bool
    {
        return self::attempts($key) >= $maxAttempts;
    }

    /**
     * Get current number of attempts for a key (0 if expired or not found).
     */
    public static function attempts(string $key): int
    {
        if (RedisService::isConfigured()) {
            try {
                $val = RedisService::command(['GET', self::redisKey($key)]);
                return $val !== null ? max(0, (int) $val) : 0;
            } catch (Throwable $e) {
                error_log('RateLimiter Redis attempts fallback: ' . $e->getMessage());
            }
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare(
                'SELECT hits
                 FROM rate_limits
                 WHERE `key` = ?
                   AND expires_at > NOW()
                 LIMIT 1'
            );
            $stmt->execute([$key]);
            $hits = $stmt->fetchColumn();

            return $hits !== false ? (int) $hits : 0;
        } catch (Throwable $e) {
            error_log('RateLimiter attempts error: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Get remaining allowed attempts.
     */
    public static function remaining(string $key, int $maxAttempts): int
    {
        $attempts = self::attempts($key);
        return max(0, $maxAttempts - $attempts);
    }

    /**
     * Get number of seconds until the rate limit resets.
     */
    public static function availableIn(string $key): int
    {
        if (RedisService::isConfigured()) {
            try {
                $ttl = (int) RedisService::command(['TTL', self::redisKey($key)]);
                return $ttl > 0 ? $ttl : 0;
            } catch (Throwable $e) {
                error_log('RateLimiter Redis availableIn fallback: ' . $e->getMessage());
            }
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare(
                'SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), expires_at)) AS retry_after
                 FROM rate_limits
                 WHERE `key` = ?
                   AND expires_at > NOW()
                 LIMIT 1'
            );
            $stmt->execute([$key]);
            $seconds = $stmt->fetchColumn();

            return $seconds !== false ? (int) $seconds : 0;
        } catch (Throwable $e) {
            error_log('RateLimiter availableIn error: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Reset/clear the rate limit for a key.
     */
    public static function reset(string $key): void
    {
        if (RedisService::isConfigured()) {
            RedisService::del(self::redisKey($key));
        }

        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare('DELETE FROM rate_limits WHERE `key` = ?');
            $stmt->execute([$key]);
        } catch (Throwable $e) {
            error_log('RateLimiter reset error: ' . $e->getMessage());
        }
    }

    /**
     * Remove all expired records from rate_limits table.
     */
    public static function cleanExpired(): void
    {
        try {
            $pdo = Database::getConnection();
            $pdo->exec('DELETE FROM rate_limits WHERE expires_at < NOW()');
        } catch (Throwable $e) {
            error_log('RateLimiter cleanExpired error: ' . $e->getMessage());
        }
    }

    /**
     * Resolve reliable client IP.
     */
    public static function getClientIp(): string
    {
        $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
        if (!filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            $remoteAddr = '127.0.0.1';
        }

        $trustedProxies = trim((string) Config::get('TRUSTED_PROXIES', ''));
        if ($trustedProxies === '' || !self::isTrustedProxy($remoteAddr, $trustedProxies)) {
            return $remoteAddr;
        }

        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $cfIp = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
            if (filter_var($cfIp, FILTER_VALIDATE_IP)) {
                return $cfIp;
            }
        }

        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
            // Walk right-to-left skipping trusted proxies if multiple hops exist, or take first valid client IP
            foreach ($parts as $rawPart) {
                $candidate = trim($rawPart);
                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    return $candidate;
                }
            }
        }

        return $remoteAddr;
    }

    /**
     * Checks whether the direct peer IP matches the comma-separated TRUSTED_PROXIES list (exact IPs or CIDRs).
     */
    private static function isTrustedProxy(string $ip, string $trustedList): bool
    {
        $entries = array_filter(array_map('trim', explode(',', $trustedList)));
        foreach ($entries as $entry) {
            if ($entry === '*') {
                return true;
            }
            if (strpos($entry, '/') === false) {
                if (strcasecmp($ip, $entry) === 0) {
                    return true;
                }
                continue;
            }
            if (self::ipInCidr($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bitsRaw] = array_pad(explode('/', $cidr, 2), 2, null);
        if ($subnet === null || $bitsRaw === null || !is_numeric($bitsRaw)) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton(trim($subnet));
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = (int) $bitsRaw;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Enforce rate limit immediately.
     * Increments the bucket and halts execution with 429 if limit exceeded.
     *
     * @param string $key Rate limit key
     * @param int $maxAttempts Max attempts allowed
     * @param int $decaySeconds Window length in seconds
     * @param bool $isSse Whether to format output as Server-Sent Events
     */
    public static function enforce(string $key, int $maxAttempts, int $decaySeconds, bool $isSse = false): void
    {
        if (self::tooManyAttempts($key, $maxAttempts)) {
            $retryAfter = max(1, self::availableIn($key));

            http_response_code(429);
            header("Retry-After: {$retryAfter}");

            if ($isSse) {
                header('Content-Type: text/event-stream');
                echo "data: " . json_encode([
                    'type' => 'error',
                    'error' => "Too many requests. Please try again in {$retryAfter} seconds.",
                    'retry_after' => $retryAfter
                ]) . "\n\n";
            } else {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success' => false,
                    'error' => "Too many requests. Please try again in {$retryAfter} seconds.",
                    'retry_after' => $retryAfter
                ]);
            }
            exit;
        }

        self::hit($key, $decaySeconds);
    }

    /**
     * Resolve configured rate/attempt threshold safely from central runtime settings.
     */
    public static function limitFor(string $settingKey, int $default): int
    {
        return max(1, SystemSettingsService::getInteger($settingKey, $default));
    }

    private const SSE_SLOT_DIR_MODE = 0770;
    private const SSE_SLOT_FILE_MODE = 0660;
    private static ?string $lastStreamSlotError = null;
    private static int $lastStaleCleanupAt = 0;

    public static function getLastStreamSlotError(): ?string
    {
        return self::$lastStreamSlotError;
    }

    public static function getDefaultStreamSlotDirectory(): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'monkitx_sse_slots';
    }

    /**
     * @return array<int, int>
     */
    private static function getTrustedSlotOwnerUids(): array
    {
        $uids = [0];
        if (function_exists('posix_getpwnam')) {
            $pw = @posix_getpwnam('www-data');
            if (is_array($pw) && isset($pw['uid'])) {
                $uids[] = (int) $pw['uid'];
            }
        }
        if (function_exists('posix_geteuid')) {
            $euid = posix_geteuid();
            // Only add effective UID automatically if already root/www-data or local test user
            if ($euid === 0 || in_array($euid, $uids, true)) {
                $uids[] = $euid;
            }
        }
        return array_values(array_unique($uids));
    }

    /**
     * Prepare and strictly validate the SSE lock directory (no symlinks, no world-writable mode).
     */
    private static function prepareSecureSlotDirectory(string $dir): ?string
    {
        clearstatcache(true, $dir);
        if (is_link($dir)) {
            error_log('[RateLimiter] Refusing SSE lock directory because path is a symlink: ' . $dir);
            return null;
        }

        $createdNow = false;
        if (!is_dir($dir)) {
            $prevUmask = umask(0007);
            try {
                $createdNow = @mkdir($dir, self::SSE_SLOT_DIR_MODE, true);
            } finally {
                umask($prevUmask);
            }
        }

        clearstatcache(true, $dir);
        if (is_link($dir) || !is_dir($dir)) {
            error_log('[RateLimiter] SSE lock directory missing or unsafe: ' . $dir);
            return null;
        }

        $trustedUids = self::getTrustedSlotOwnerUids();
        $st = @lstat($dir);
        if (
            $st === false ||
            ($st['mode'] & 0170000) !== 0040000 ||
            !in_array((int) $st['uid'], $trustedUids, true)
        ) {
            error_log('[RateLimiter] SSE lock directory has untrusted owner or file type: ' . $dir);
            return null;
        }

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($dir, 'www-data');
            @chgrp($dir, 'www-data');
        }
        $curMode = (int) ($st['mode'] & 0777);
        if ($createdNow) {
            @chmod($dir, self::SSE_SLOT_DIR_MODE);
        } elseif (($curMode & 0007) !== 0) {
            // Strip world permission bits without granting write access back to an intentionally read-only directory
            @chmod($dir, $curMode & 0770);
        }

        clearstatcache(true, $dir);
        $stAfter = @lstat($dir);
        if (
            $stAfter === false ||
            ($stAfter['mode'] & 0007) !== 0 ||
            !is_writable($dir)
        ) {
            error_log('[RateLimiter] SSE lock directory failed permission or writeability enforcement: ' . $dir);
            return null;
        }

        $realDir = realpath($dir);
        return $realDir !== false ? $realDir : null;
    }

    /**
     * Open a regular lock file while strictly preventing symlink traversal / TOCTOU swaps.
     *
     * @param array<int, int> $trustedUids
     * @return resource|null
     */
    private static function openLockFileNoFollow(string $path, array $trustedUids)
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            error_log('[RateLimiter] Security block: detected symlink at SSE lock path: ' . $path);
            return null;
        }

        $prevUmask = umask(0117);
        $fp = false;
        try {
            $fp = @fopen($path, 'c+');
        } finally {
            umask($prevUmask);
        }

        if (!is_resource($fp)) {
            return null;
        }

        clearstatcache(true, $path);
        $fstat = @fstat($fp);
        $lstat = @lstat($path);

        if (
            $fstat === false ||
            $lstat === false ||
            ($fstat['mode'] & 0170000) !== 0100000 ||
            ($lstat['mode'] & 0170000) !== 0100000 ||
            $fstat['dev'] !== $lstat['dev'] ||
            $fstat['ino'] !== $lstat['ino'] ||
            !in_array((int) $fstat['uid'], $trustedUids, true)
        ) {
            @fclose($fp);
            error_log('[RateLimiter] Security block: SSE lock file failed regular-file / inode / owner verification.');
            return null;
        }

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($path, 'www-data');
            @chgrp($path, 'www-data');
        }
        @chmod($path, self::SSE_SLOT_FILE_MODE);

        clearstatcache(true, $path);
        $permStat = @lstat($path);
        if ($permStat === false || ($permStat['mode'] & 0007) !== 0) {
            @fclose($fp);
            error_log('[RateLimiter] Security block: SSE lock file retains world-accessible permission bits.');
            return null;
        }

        return $fp;
    }

    /**
     * Acquire an active concurrent SSE stream slot with fail-closed security semantics.
     *
     * @return array{acquired:bool, handle:mixed, reason:string}
     */
    public static function tryAcquireStreamSlot(string $bucket, int $maxConcurrent, ?string $slotDirOverride = null): array
    {
        $max = max(1, min(100, $maxConcurrent));
        $targetDir = $slotDirOverride !== null ? $slotDirOverride : self::getDefaultStreamSlotDirectory();
        $dir = self::prepareSecureSlotDirectory($targetDir);

        if ($dir === null) {
            self::$lastStreamSlotError = 'lock_unavailable';
            return ['acquired' => false, 'handle' => null, 'reason' => 'lock_unavailable'];
        }

        $trustedUids = self::getTrustedSlotOwnerUids();
        $bucketHash = substr(hash('sha256', $bucket), 0, 32);
        $openedAny = false;
        $hadInfraFailure = false;

        for ($i = 0; $i < $max; $i++) {
            $path = $dir . DIRECTORY_SEPARATOR . "sse_{$bucketHash}_{$i}.lock";
            $fp = self::openLockFileNoFollow($path, $trustedUids);
            if ($fp === null) {
                $hadInfraFailure = true;
                continue;
            }

            $openedAny = true;
            if (@flock($fp, LOCK_EX | LOCK_NB)) {
                @ftruncate($fp, 0);
                @fwrite($fp, (string) getmypid() . ':' . time());
                @fflush($fp);
                self::$lastStreamSlotError = null;

                // Opportunistic bounded stale-slot cleanup at most once per 60 seconds
                if ((time() - self::$lastStaleCleanupAt) >= 60) {
                    self::$lastStaleCleanupAt = time();
                    self::cleanupStaleStreamSlots(3600, $dir);
                }

                return ['acquired' => true, 'handle' => $fp, 'reason' => 'ok'];
            }
            @fclose($fp);
        }

        // Strictly fail closed if shared locking failed cleanly rather than hitting capacity
        if (!$openedAny || $hadInfraFailure) {
            self::$lastStreamSlotError = 'lock_unavailable';
            return ['acquired' => false, 'handle' => null, 'reason' => 'lock_unavailable'];
        }

        self::$lastStreamSlotError = 'capacity_exhausted';
        return ['acquired' => false, 'handle' => null, 'reason' => 'capacity_exhausted'];
    }

    /**
     * Acquire an active concurrent SSE stream slot (non-blocking flock pool).
     * Returns an open file handle to pass to releaseStreamSlot(), or null on capacity or lock unavailability.
     * Callers should inspect getLastStreamSlotError() when null is returned.
     *
     * @return resource|null
     */
    public static function acquireStreamSlot(string $bucket, int $maxConcurrent, ?string $slotDirOverride = null)
    {
        $res = self::tryAcquireStreamSlot($bucket, $maxConcurrent, $slotDirOverride);
        return $res['acquired'] ? $res['handle'] : null;
    }

    /**
     * Clean up inactive stale lock files older than $maxAgeSeconds without touching actively locked slots.
     */
    public static function cleanupStaleStreamSlots(int $maxAgeSeconds = 3600, ?string $slotDirOverride = null): int
    {
        $targetDir = $slotDirOverride !== null ? $slotDirOverride : self::getDefaultStreamSlotDirectory();
        if (is_link($targetDir) || !is_dir($targetDir)) {
            return 0;
        }

        $trustedUids = self::getTrustedSlotOwnerUids();
        $cutoff = time() - max(1, $maxAgeSeconds);
        $removed = 0;
        $entries = @scandir($targetDir);
        if (!is_array($entries)) {
            return 0;
        }

        $scanned = 0;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || !str_ends_with($entry, '.lock')) {
                continue;
            }
            if (++$scanned > 200) {
                break;
            }
            $path = $targetDir . DIRECTORY_SEPARATOR . $entry;
            clearstatcache(true, $path);
            if (is_link($path)) {
                @unlink($path);
                $removed++;
                continue;
            }

            $st = @lstat($path);
            if (
                $st === false ||
                ($st['mode'] & 0170000) !== 0100000 ||
                !in_array((int) $st['uid'], $trustedUids, true) ||
                (int) $st['mtime'] > $cutoff
            ) {
                continue;
            }

            $fp = @fopen($path, 'r+');
            if (!is_resource($fp)) {
                continue;
            }
            $fstat = @fstat($fp);
            $locked = false;
            if (
                $fstat !== false &&
                $fstat['dev'] === $st['dev'] &&
                $fstat['ino'] === $st['ino'] &&
                @flock($fp, LOCK_EX | LOCK_NB)
            ) {
                $locked = true;
                // Delete while holding non-blocking exclusive lock only after staleness recheck
                @unlink($path);
                $removed++;
            }
            if ($locked) {
                @flock($fp, LOCK_UN);
            }
            @fclose($fp);
        }

        return $removed;
    }

    /**
     * Release a previously acquired SSE stream slot.
     *
     * @param resource|null $handle
     */
    public static function releaseStreamSlot($handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }
}
