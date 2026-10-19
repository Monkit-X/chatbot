<?php

declare(strict_types=1);

namespace App\Config;

class Config
{
    private static ?array $cache = null;

    /**
     * Retrieve configuration value with priority:
     * 1. getenv()
     * 2. $_ENV
     * 3. $_SERVER
     * 4. .env file
     * 5. Default fallback
     */
    public static function get(string $key, ?string $default = null): ?string
    {
        // 1. Check getenv
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return (string) $val;
        }

        // 2. Check $_ENV
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }

        // 3. Check $_SERVER
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return (string) $_SERVER[$key];
        }

        // 4. Check cached .env
        self::loadEnv();
        if (isset(self::$cache[$key]) && self::$cache[$key] !== '') {
            return (string) self::$cache[$key];
        }

        return $default;
    }

    public static function getInt(string $key, int $default = 0): int
    {
        $val = self::get($key);
        if ($val === null || $val === '') {
            return $default;
        }
        return (int) $val;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $val = self::get($key);
        if ($val === null || $val === '') {
            return $default;
        }
        $lower = strtolower(trim($val));
        return in_array($lower, ['true', '1', 'yes', 'on'], true);
    }

    public static function isProduction(): bool
    {
        return strtolower(self::get('APP_ENV', 'local')) === 'production';
    }

    public static function isLocal(): bool
    {
        return strtolower(self::get('APP_ENV', 'local')) === 'local';
    }

    private static function loadEnv(): void
    {
        if (self::$cache !== null) {
            return;
        }

        self::$cache = [];
        $envPath = dirname(__DIR__, 2) . '/.env';

        if (!file_exists($envPath) || !is_readable($envPath)) {
            return;
        }

        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (strpos($line, '=') !== false) {
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v);

                // Strip quotes if present
                if ((str_starts_with($v, '"') && str_ends_with($v, '"')) ||
                    (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
                    $v = substr($v, 1, -1);
                }

                self::$cache[$k] = $v;
            }
        }
    }
}
