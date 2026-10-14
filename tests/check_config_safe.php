<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\BillingConfig;
use App\Services\RazorpayClient;

$keyId = BillingConfig::getKeyId();
$keySecret = BillingConfig::getKeySecret();
$webhookSecret = BillingConfig::getWebhookSecret();
$isEnabled = BillingConfig::isEnabled();
$mode = BillingConfig::getMode();
$currency = BillingConfig::getCurrency();
$isConfigured = BillingConfig::isConfigured();

$isTestKey = $keyId !== null && str_starts_with($keyId, 'rzp_test_');
$isLiveKey = $keyId !== null && str_starts_with($keyId, 'rzp_live_');

$maskedKeyId = null;
if ($keyId !== null) {
    if (strlen($keyId) > 12) {
        $maskedKeyId = substr($keyId, 0, 8) . '...' . substr($keyId, -4);
    } else {
        $maskedKeyId = 'rzp_test_***';
    }
}

$safeReport = [
    'key_id_present' => !empty($keyId),
    'key_id_type' => $isTestKey ? 'test_mode_key' : ($isLiveKey ? 'live_mode_key' : 'unknown_format'),
    'key_id_masked' => $maskedKeyId,
    'key_secret_present' => !empty($keySecret),
    'key_secret_length' => $keySecret !== null ? strlen($keySecret) : 0,
    'webhook_secret_present' => !empty($webhookSecret),
    'webhook_secret_length' => $webhookSecret !== null ? strlen($webhookSecret) : 0,
    'payment_gateway_enabled' => $isEnabled,
    'payment_gateway_mode' => $mode,
    'payment_currency' => $currency,
    'is_fully_configured' => $isConfigured
];

echo json_encode($safeReport, JSON_PRETTY_PRINT);
