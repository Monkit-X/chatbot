<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingConfig;
use App\Services\BillingService;

$pdo = Database::getConnection();

// 1. Check config
if (!BillingConfig::isConfigured()) {
    echo json_encode([
        'success' => false,
        'error' => 'Gateway is not configured'
    ], JSON_PRETTY_PRINT);
    exit(1);
}

// 2. Organization 1 Owner
$organizationId = 1;
$userId = 1;
$planId = 2; // Starter Plan (₹999 / mo = 99900 paise)

try {
    $result = BillingService::createCheckoutOrder($pdo, $organizationId, $userId, $planId, 'monthly');

    // Verify local record in billing_payments
    $stmt = $pdo->prepare('
        SELECT id, organization_id, plan_id, razorpay_order_id, amount_paise, currency, status, billing_interval
        FROM billing_payments
        WHERE id = :id
        LIMIT 1
    ');
    $stmt->execute([':id' => $result['local_payment_id']]);
    $paymentRecord = $stmt->fetch(PDO::FETCH_ASSOC);

    $safeResult = [
        'success' => true,
        'razorpay_api_response' => [
            'order_created' => !empty($result['order_id']),
            'order_id_format' => str_starts_with($result['order_id'] ?? '', 'order_') ? 'valid_razorpay_order_id' : 'invalid_format',
            'amount_paise' => $result['amount_paise'],
            'amount_inr' => $result['amount_inr'],
            'currency' => $result['currency'],
            'plan_name' => $result['plan_name'],
            'interval' => $result['interval'],
            'public_key_present' => !empty($result['key_id']),
            'public_key_is_test' => str_starts_with($result['key_id'] ?? '', 'rzp_test_'),
            'secret_exposed' => isset($result['key_secret']) || isset($result['secret'])
        ],
        'local_database_record' => [
            'payment_id' => $paymentRecord['id'] ?? null,
            'organization_id' => $paymentRecord['organization_id'] ?? null,
            'plan_id' => $paymentRecord['plan_id'] ?? null,
            'razorpay_order_id' => $paymentRecord['razorpay_order_id'] ?? null,
            'amount_paise' => $paymentRecord['amount_paise'] ?? null,
            'currency' => $paymentRecord['currency'] ?? null,
            'status' => $paymentRecord['status'] ?? null,
            'interval' => $paymentRecord['billing_interval'] ?? null
        ]
    ];

    echo json_encode($safeResult, JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    echo json_encode([
        'success' => false,
        'error_type' => get_class($e),
        'error_message' => $e->getMessage()
    ], JSON_PRETTY_PRINT);
    exit(1);
}
