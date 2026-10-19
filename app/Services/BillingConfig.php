<?php

declare(strict_types=1);

namespace App\Services;

class BillingConfig
{
    private static ?array $envCache = null;

    /**
     * Load environment value using centralized App\Config\Config
     */
    public static function get(string $key, ?string $default = null): ?string
    {
        return \App\Config\Config::get($key, $default);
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
