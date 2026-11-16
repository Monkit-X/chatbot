<?php

declare(strict_types=1);

namespace App\Logging;

use Throwable;

class Logger
{
    private const LOG_DIR = __DIR__ . '/../../storage/logs';

    private const SENSITIVE_KEYS = [
        'password',
        'passwd',
        'secret',
        'webhook_secret',
        'token',
        'api_key',
        'access_token',
        'refresh_token',
        'authorization',
        'auth',
        'card',
        'cvv',
        'cvc',
        'pan',
        'key_id',
        'key_secret',
        'razorpay_secret'
    ];

    public static function debug(string $message, array $context = []): void
    {
        self::log('DEBUG', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::log('INFO', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::log('WARNING', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::log('ERROR', $message, $context);
    }

    public static function critical(string $message, array $context = []): void
    {
        self::log('CRITICAL', $message, $context);
    }

    /**
     * Write structured JSON log entry with secret redaction
     */
    public static function log(string $level, string $message, array $context = []): void
    {
        try {
            $logDir = self::LOG_DIR;
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0755, true);
            }

            $date = date('Y-m-d');
            $logFile = $logDir . "/app-{$date}.log";

            $redactedContext = self::redact($context);

            $entry = [
                'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
                'level' => strtoupper($level),
                'message' => $message,
                'context' => $redactedContext,
                'pid' => getmypid() ?: 0,
            ];

            if (isset($_SERVER['REQUEST_URI'])) {
                $entry['http'] = [
                    'method' => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
                    'uri' => $_SERVER['REQUEST_URI'] ?? '',
                    'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
                ];
            }

            $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
        } catch (Throwable) {
            // Fail-safe: do not crash application if logging fails
        }
    }

    /**
     * Recursively redact sensitive keys from context array
     */
    public static function redact(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        $clean = [];
        foreach ($data as $key => $value) {
            $normalizedKey = strtolower((string)$key);

            $isSensitive = false;
            foreach (self::SENSITIVE_KEYS as $secretPattern) {
                if (str_contains($normalizedKey, $secretPattern)) {
                    $isSensitive = true;
                    break;
                }
            }

            if ($isSensitive) {
                $clean[$key] = '***REDACTED***';
            } elseif (is_array($value)) {
                $clean[$key] = self::redact($value);
            } elseif ($value instanceof Throwable) {
                $clean[$key] = [
                    'class' => get_class($value),
                    'message' => $value->getMessage(),
                    'file' => $value->getFile(),
                    'line' => $value->getLine()
                ];
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
