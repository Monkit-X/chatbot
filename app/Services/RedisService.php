<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use Throwable;

/**
 * Pure-PHP RESP2 Redis client supporting Docker internal networking, authentication
 * (password or ACL username+password), TLS, DB selection, timeouts, retries,
 * reconnection, cache/rate-limit/queue operations, and 4-state health checks.
 *
 * Never executes FLUSHDB or FLUSHALL.
 */
class RedisService
{
    /** @var resource|null */
    private static $socket = null;
    private static string $connectedKey = '';
    private static bool $unavailableThisRequest = false;

    public static function getConfig(): array
    {
        $host = trim((string) Config::get('REDIS_HOST', ''));
        $port = Config::getInt('REDIS_PORT', 6379);
        if ($port <= 0 || $port > 65535) {
            $port = 6379;
        }
        $username = trim((string) Config::get('REDIS_USERNAME', ''));
        $password = (string) Config::get('REDIS_PASSWORD', '');
        $db = max(0, Config::getInt('REDIS_DB', 0));
        $tlsRaw = strtolower(trim((string) Config::get('REDIS_TLS', 'false')));
        $tls = in_array($tlsRaw, ['1', 'true', 'yes', 'on'], true);
        $timeout = (float) Config::get('REDIS_TIMEOUT', '1.5');
        if ($timeout <= 0.1 || $timeout > 30.0) {
            $timeout = 1.5;
        }
        $retries = max(1, min(5, Config::getInt('REDIS_RETRY_ATTEMPTS', 2)));

        return [
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'password' => $password,
            'db' => $db,
            'tls' => $tls,
            'timeout' => $timeout,
            'retries' => $retries,
        ];
    }

    public static function isConfigured(): bool
    {
        return self::getConfig()['host'] !== '';
    }

    public static function disconnect(): void
    {
        if (is_resource(self::$socket)) {
            @fclose(self::$socket);
        }
        self::$socket = null;
        self::$connectedKey = '';
    }

    public static function resetCircuit(): void
    {
        self::$unavailableThisRequest = false;
    }

    /**
     * Execute a Redis command with automatic retry & reconnect.
     *
     * @param array<int, string|int|float> $args
     * @return mixed
     */
    public static function command(array $args, bool $forceRetry = false)
    {
        $cfg = self::getConfig();
        if ($cfg['host'] === '') {
            throw new \RuntimeException('Redis is not configured.');
        }
        if (self::$unavailableThisRequest && !$forceRetry) {
            throw new \RuntimeException('Redis temporarily unavailable.');
        }

        $lastErr = 'Connection failed';
        for ($attempt = 0; $attempt < $cfg['retries']; $attempt++) {
            try {
                self::ensureConnected($cfg);
                return self::sendAndRead($args);
            } catch (Throwable $e) {
                $lastErr = $e->getMessage();
                self::disconnect();
                if ($attempt + 1 < $cfg['retries']) {
                    usleep(50000); // 50ms backoff before reconnect retry
                }
            }
        }

        self::$unavailableThisRequest = true;
        throw new \RuntimeException('Redis command failed: ' . $lastErr);
    }

    public static function ping(): bool
    {
        $res = self::command(['PING'], true);
        return $res === 'PONG' || $res === true;
    }

    public static function get(string $key): ?string
    {
        try {
            $res = self::command(['GET', $key]);
            return $res === null ? null : (string) $res;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function setex(string $key, int $ttlSeconds, string $value): bool
    {
        try {
            $ttl = max(1, $ttlSeconds);
            $res = self::command(['SETEX', $key, (string) $ttl, $value]);
            return $res === 'OK';
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function set(string $key, string $value): bool
    {
        try {
            $res = self::command(['SET', $key, $value]);
            return $res === 'OK';
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function del(string ...$keys): int
    {
        if (empty($keys)) {
            return 0;
        }
        try {
            return (int) self::command(array_merge(['DEL'], $keys));
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function incr(string $key, ?int $ttlSeconds = null): ?int
    {
        try {
            $val = (int) self::command(['INCR', $key]);
            if ($ttlSeconds !== null && $ttlSeconds > 0 && $val === 1) {
                self::command(['EXPIRE', $key, (string) $ttlSeconds]);
            }
            return $val;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function ttl(string $key): ?int
    {
        try {
            return (int) self::command(['TTL', $key]);
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function lPush(string $queue, string $payload): ?int
    {
        try {
            return (int) self::command(['LPUSH', $queue, $payload]);
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function rPop(string $queue): ?string
    {
        try {
            $res = self::command(['RPOP', $queue]);
            return $res === null ? null : (string) $res;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function lLen(string $queue): ?int
    {
        try {
            return (int) self::command(['LLEN', $queue]);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Evaluate accurate 4-state Redis health:
     * healthy | degraded | unavailable | not_configured
     *
     * @return array{status:string, latency_ms:?int, detail:string}
     */
    public static function getHealth(): array
    {
        $cfg = self::getConfig();
        if ($cfg['host'] === '') {
            return [
                'status' => 'not_configured',
                'latency_ms' => null,
                'detail' => 'Not Configured',
            ];
        }

        self::$unavailableThisRequest = false;
        self::disconnect();

        $t0 = microtime(true);
        try {
            $pong = self::ping();
            $latencyMs = (int) round((microtime(true) - $t0) * 1000);
            if (!$pong) {
                return [
                    'status' => 'unavailable',
                    'latency_ms' => $latencyMs,
                    'detail' => 'PING failed',
                ];
            }

            $degradedReasons = [];
            if ($latencyMs >= 150) {
                $degradedReasons[] = 'High latency';
            }

            // Inspect persistence & memory health safely via INFO
            $infoStr = (string) self::command(['INFO', 'persistence']);
            if (preg_match('/aof_enabled:1/', $infoStr) && preg_match('/aof_last_write_status:err/i', $infoStr)) {
                $degradedReasons[] = 'AOF write error';
            }
            if (preg_match('/rdb_last_bgsave_status:err/i', $infoStr)) {
                $degradedReasons[] = 'RDB save error';
            }
            if (preg_match('/loading:1/', $infoStr)) {
                $degradedReasons[] = 'Loading dataset';
            }

            $aofOn = preg_match('/aof_enabled:1/', $infoStr) === 1;
            $queueDepth = (int) (self::lLen('monkitx:queue:documents') ?? 0);

            if (!empty($degradedReasons)) {
                return [
                    'status' => 'degraded',
                    'latency_ms' => $latencyMs,
                    'detail' => implode(', ', $degradedReasons),
                ];
            }

            $modeLabel = $aofOn ? 'PONG • AOF' : 'PONG';
            if ($cfg['tls']) {
                $modeLabel .= ' • TLS';
            }
            if ($queueDepth > 0) {
                $modeLabel .= " • {$queueDepth} queued";
            }

            return [
                'status' => 'healthy',
                'latency_ms' => $latencyMs,
                'detail' => $modeLabel,
            ];
        } catch (Throwable $e) {
            $latencyMs = (int) round((microtime(true) - $t0) * 1000);
            $safeDetail = str_contains(strtolower($e->getMessage()), 'auth')
                ? 'Authentication failed'
                : 'Connection unreachable';
            return [
                'status' => 'unavailable',
                'latency_ms' => $latencyMs,
                'detail' => $safeDetail,
            ];
        }
    }

    private static function ensureConnected(array $cfg): void
    {
        $connKey = implode(':', [$cfg['host'], $cfg['port'], $cfg['db'], $cfg['tls'] ? 'tls' : 'tcp', $cfg['username']]);
        if (is_resource(self::$socket) && self::$connectedKey === $connKey && !@feof(self::$socket)) {
            return;
        }

        self::disconnect();
        $scheme = $cfg['tls'] ? 'tls' : 'tcp';
        $target = "{$scheme}://{$cfg['host']}:{$cfg['port']}";

        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client($target, $errno, $errstr, $cfg['timeout'], STREAM_CLIENT_CONNECT, $ctx);
        if (!is_resource($sock)) {
            throw new \RuntimeException("Unable to connect to Redis ({$errno}: {$errstr})");
        }

        $sec = (int) floor($cfg['timeout']);
        $usec = (int) (($cfg['timeout'] - $sec) * 1000000);
        @stream_set_timeout($sock, $sec, $usec);

        self::$socket = $sock;
        self::$connectedKey = $connKey;

        if ($cfg['password'] !== '') {
            $authCmd = $cfg['username'] !== ''
                ? ['AUTH', $cfg['username'], $cfg['password']]
                : ['AUTH', $cfg['password']];
            $authRes = self::sendAndRead($authCmd);
            if ($authRes !== 'OK') {
                throw new \RuntimeException('Redis AUTH failed.');
            }
        }

        if ($cfg['db'] > 0) {
            $selRes = self::sendAndRead(['SELECT', (string) $cfg['db']]);
            if ($selRes !== 'OK') {
                throw new \RuntimeException('Redis SELECT DB failed.');
            }
        }
    }

    /**
     * @param array<int, string|int|float> $args
     * @return mixed
     */
    private static function sendAndRead(array $args)
    {
        if (!is_resource(self::$socket)) {
            throw new \RuntimeException('Socket closed.');
        }

        $cmd = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $s = (string) $arg;
            $cmd .= '$' . strlen($s) . "\r\n" . $s . "\r\n";
        }

        $written = @fwrite(self::$socket, $cmd);
        if ($written === false || $written === 0) {
            throw new \RuntimeException('Failed writing to Redis socket.');
        }

        return self::readResponse();
    }

    /**
     * @return mixed
     */
    private static function readResponse()
    {
        $line = @fgets(self::$socket);
        if ($line === false) {
            $meta = is_resource(self::$socket) ? stream_get_meta_data(self::$socket) : [];
            if (!empty($meta['timed_out'])) {
                throw new \RuntimeException('Redis read timeout.');
            }
            throw new \RuntimeException('Unexpected EOF from Redis.');
        }

        $line = rtrim($line, "\r\n");
        $prefix = $line[0] ?? '';
        $payload = substr($line, 1);

        switch ($prefix) {
            case '+':
                return $payload;
            case '-':
                throw new \RuntimeException('Redis error: ' . $payload);
            case ':':
                return (int) $payload;
            case '$':
                $len = (int) $payload;
                if ($len === -1) {
                    return null;
                }
                $data = '';
                $need = $len + 2;
                while (strlen($data) < $need) {
                    $chunk = @fread(self::$socket, $need - strlen($data));
                    if ($chunk === false || $chunk === '') {
                        throw new \RuntimeException('Interrupted bulk read from Redis.');
                    }
                    $data .= $chunk;
                }
                return substr($data, 0, $len);
            case '*':
                $count = (int) $payload;
                if ($count === -1) {
                    return null;
                }
                $arr = [];
                for ($i = 0; $i < $count; $i++) {
                    $arr[] = self::readResponse();
                }
                return $arr;
            default:
                throw new \RuntimeException('Unknown RESP reply prefix.');
        }
    }
}
