<?php

declare(strict_types=1);

namespace App\Logging;

use App\Services\SystemSettingsService;
use Throwable;

class Logger
{
    private const LOG_DIR = __DIR__ . '/../../storage/logs';

    private const LEVEL_WEIGHTS = [
        'DEBUG' => 100,
        'INFO' => 200,
        'WARNING' => 300,
        'ERROR' => 400,
        'CRITICAL' => 500,
    ];

    private static bool $resolvingSettings = false;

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
     * Write structured JSON log entry with secret redaction, configured level filtering, and PII telemetry masking
     */
    public static function log(string $level, string $message, array $context = []): void
    {
        try {
            $upperLevel = strtoupper($level);
            $maskPii = true;

            $logRawPrompts = true;
            if (!self::$resolvingSettings) {
                self::$resolvingSettings = true;
                try {
                    $minLevel = strtoupper(SystemSettingsService::getString('debug_log_level', 'info'));
                    $minWeight = self::LEVEL_WEIGHTS[$minLevel] ?? 200;
                    $curWeight = self::LEVEL_WEIGHTS[$upperLevel] ?? 200;
                    if ($curWeight < $minWeight) {
                        return;
                    }
                    $maskPii = SystemSettingsService::getBoolean('mask_pii_telemetry', true);
                    $logRawPrompts = SystemSettingsService::getBoolean('log_raw_prompts', true);
                } finally {
                    self::$resolvingSettings = false;
                }
            }

            $logDir = self::LOG_DIR;
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0755, true);
            }

            $date = date('Y-m-d');
            $logFile = $logDir . "/app-{$date}.log";

            $redactedContext = self::redact($context);
            if (!$logRawPrompts) {
                $redactedContext = self::redactPrompts($redactedContext);
            }
            if ($maskPii) {
                $redactedContext = self::maskPii($redactedContext);
            }

            $entry = [
                'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
                'level' => $upperLevel,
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

    /**
     * Mask PII fields/patterns (emails, phone numbers) in diagnostic telemetry when mask_pii_telemetry is active.
     */
    public static function maskPii(mixed $data): mixed
    {
        if (is_string($data)) {
            return preg_replace('/([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*(@[A-Za-z0-9.-]+\.[A-Za-z]{2,})/', '$1***$2', $data) ?? $data;
        }
        if (!is_array($data)) {
            return $data;
        }
        $out = [];
        foreach ($data as $k => $v) {
            $lk = strtolower((string) $k);
            if (is_string($v) && (str_contains($lk, 'phone') || str_contains($lk, 'mobile')) && strlen($v) >= 6) {
                $out[$k] = substr($v, 0, 2) . '****' . substr($v, -2);
            } else {
                $out[$k] = self::maskPii($v);
            }
        }
        return $out;
    }

    /**
     * Suppress raw user/system prompt payloads in telemetry when log_raw_prompts is disabled.
     */
    public static function redactPrompts(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        $out = [];
        foreach ($data as $k => $v) {
            $lk = strtolower((string) $k);
            if (in_array($lk, ['prompt', 'system_prompt', 'user_prompt', 'message', 'query', 'question'], true)) {
                $out[$k] = '[PROMPT_REDACTED]';
            } elseif (is_array($v)) {
                $out[$k] = self::redactPrompts($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
