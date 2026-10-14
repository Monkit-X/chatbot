<?php

declare(strict_types=1);

namespace App\Services;

class BillingConfig
{
    private static ?array $envCache = null;

    /**
     * Load environment value checking getenv, $_ENV, $_SERVER, or .env file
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

        // 4. Parse .env file if cached or available
        if (self::$envCache === null) {
            self::$envCache = [];
            $envPath = dirname(__DIR__, 2) . '/.env';
            if (file_exists($envPath) && is_readable($envPath)) {
                $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if ($lines !== false) {
                    foreach ($lines as $line) {
                        $line = trim($line);
                        if ($line === '' || str_starts_with($line, '#')) {
                            continue;
                        }
                        if (strpos($line, '=') !== false) {
                            [$k, $v] = explode('=', $line, 2);
                            $k = trim($k);
                            $v = trim($v);
                            // Strip outer quotes if present
                            if ((str_starts_with($v, '"') && str_ends_with($v, '"')) ||
                                (str_starts_with($v, "'") && str_ends_with($v, "'"))) {
                                $v = substr($v, 1, -1);
                            }
                            self::$envCache[$k] = $v;
                        }
                    }
                }
            }
        }

        if (isset(self::$envCache[$key]) && self::$envCache[$key] !== '') {
            return (string) self::$envCache[$key];
        }

        return $default;
    }

    /**
     * Get Razorpay Key ID
     */
    public static function getKeyId(): ?string
    {
        $keyId = self::get('RAZORPAY_KEY_ID');
        return !empty($keyId) ? trim($keyId) : null;
    }

    /**
     * Get Razorpay Key Secret (Strictly server-side only)
     */
    public static function getKeySecret(): ?string
    {
        $secret = self::get('RAZORPAY_KEY_SECRET');
        return !empty($secret) ? trim($secret) : null;
    }

    /**
     * Get Razorpay Webhook Secret (Strictly server-side only)
     */
    public static function getWebhookSecret(): ?string
    {
        $secret = self::get('RAZORPAY_WEBHOOK_SECRET');
        return !empty($secret) ? trim($secret) : null;
    }

    /**
     * Check if payment gateway is administratively enabled
     */
    public static function isEnabled(): bool
    {
        $enabled = strtolower((string) self::get('PAYMENT_GATEWAY_ENABLED', 'false'));
        return in_array($enabled, ['true', '1', 'yes', 'on'], true);
    }

    /**
     * Get gateway mode ('test' or 'live')
     */
    public static function getMode(): string
    {
        $mode = strtolower((string) self::get('PAYMENT_GATEWAY_MODE', 'test'));
        return $mode === 'live' ? 'live' : 'test';
    }

    /**
     * Get default payment currency
     */
    public static function getCurrency(): string
    {
        return strtoupper((string) self::get('PAYMENT_CURRENCY', 'INR'));
    }

    /**
     * Get application public URL
     */
    public static function getAppUrl(): string
    {
        return rtrim((string) self::get('APP_URL', 'http://localhost:8080'), '/');
    }

    /**
     * Check if Razorpay is fully configured with valid non-empty credentials and enabled
     */
    public static function isConfigured(): bool
    {
        $keyId = self::getKeyId();
        $keySecret = self::getKeySecret();

        return self::isEnabled() && !empty($keyId) && !empty($keySecret);
    }

    /**
     * Safe public configuration array exposed to frontend clients.
     * NEVER includes Key Secret or Webhook Secret.
     */
    public static function getPublicConfig(): array
    {
        $isConfigured = self::isConfigured();

        return [
            'is_enabled' => self::isEnabled(),
            'is_configured' => $isConfigured,
            'mode' => self::getMode(),
            'key_id' => $isConfigured ? self::getKeyId() : null,
            'currency' => self::getCurrency()
        ];
    }
}
