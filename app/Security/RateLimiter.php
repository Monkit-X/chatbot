<?php

declare(strict_types=1);

namespace App\Security;

use App\Database\Database;
use PDO;
use Throwable;

class RateLimiter
{
    /**
     * Increment the hit count for a key.
     *
     * @param string $key Unique identifier for the rate limiter bucket
     * @param int $decaySeconds Seconds until the rate limit expires
     * @return int Current number of hits
     */
    public static function hit(string $key, int $decaySeconds = 60): int
    {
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
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            return trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
        }

        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($parts[0] ?? '');
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        return trim((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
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
}
