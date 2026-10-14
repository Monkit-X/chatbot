<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingConfig;
use App\Services\BillingService;
use App\Services\RazorpayClient;

$pdo = Database::getConnection();

$tests = [];

// 1. Signature Math Verification
$secret = 'test_webhook_and_order_secret_123';
$orderId = 'order_test_unit_001';
$paymentId = 'pay_test_unit_002';
$expectedSig = hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);

$client = new RazorpayClient('rzp_test_mock', $secret);
$validSigCheck = $client->verifyCheckoutSignature($orderId, $paymentId, $expectedSig, $secret);
$invalidSigCheck = $client->verifyCheckoutSignature($orderId, $paymentId, 'tampered_signature_xyz', $secret);

$tests['checkout_sig_valid'] = $validSigCheck === true;
$tests['checkout_sig_tampered_rejected'] = $invalidSigCheck === false;

// 2. Webhook Signature & Idempotency Check
$eventId = 'evt_unit_dedup_' . bin2hex(random_bytes(6));
$webhookPayload = json_encode([
    'event' => 'order.paid',
    'id' => $eventId,
    'created_at' => time(),
    'payload' => [
        'order' => [
            'entity' => [
                'id' => 'order_unit_test',
                'amount' => 99900,
                'status' => 'paid'
            ]
        ]
    ]
]);
$webhookSig = hash_hmac('sha256', $webhookPayload, $secret);

// Process 1st time
putenv('RAZORPAY_WEBHOOK_SECRET=' . $secret);
$whRes1 = BillingService::processWebhook($pdo, $webhookPayload, $webhookSig);
$tests['webhook_first_call_success'] = ($whRes1['status'] === 200 && $whRes1['success'] === true);

// Process 2nd time (Duplicate Replay)
$whRes2 = BillingService::processWebhook($pdo, $webhookPayload, $webhookSig);
$tests['webhook_second_call_idempotent'] = ($whRes2['status'] === 200 && str_contains($whRes2['message'], 'idempotent duplicate'));

// 3. Webhook Invalid Signature Rejection
$badSigRes = BillingService::processWebhook($pdo, $webhookPayload, 'invalid_sig_abc');
$tests['webhook_invalid_sig_rejected'] = ($badSigRes['status'] === 401 && $badSigRes['success'] === false);

echo json_encode([
    'success' => true,
    'results' => $tests
]);
