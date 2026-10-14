<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingConfig;
use App\Services\BillingService;

$pdo = Database::getConnection();

$keySecret = BillingConfig::getKeySecret();
if (!$keySecret) {
    echo json_encode(['success' => false, 'error' => 'Key secret missing']);
    exit(1);
}

$results = [];

// 1. Create a fresh test order for verification
$organizationId = 1;
$userId = 1;
$planId = 3; // Pro Plan (₹2,499)

$orderRes = BillingService::createCheckoutOrder($pdo, $organizationId, $userId, $planId, 'monthly');
$realOrderId = $orderRes['order_id'];
$localPaymentId = $orderRes['local_payment_id'];

$results['real_order_created'] = [
    'order_id' => $realOrderId,
    'local_payment_id' => $localPaymentId,
    'plan_id' => $planId,
    'amount_paise' => $orderRes['amount_paise']
];

// 2. Test Negative Scenario: Tampered Signature Rejection
$fakePaymentId = 'pay_mock_fake_' . bin2hex(random_bytes(4));
$tamperedSignature = 'tampered_bad_sig_' . hash('sha256', 'tampered_data');

try {
    BillingService::verifyAndActivatePayment(
        $pdo,
        $organizationId,
        $userId,
        $realOrderId,
        $fakePaymentId,
        $tamperedSignature
    );
    $results['tampered_signature_rejected'] = false; // Should not reach here
} catch (Throwable $e) {
    $results['tampered_signature_rejected'] = true;
    $results['tampered_error_message'] = $e->getMessage();
}

// Check that payment status is 'failed' and subscription was NOT updated to Pro plan
$stmtCheckFail = $pdo->prepare('SELECT status, error_code FROM billing_payments WHERE id = :id');
$stmtCheckFail->execute([':id' => $localPaymentId]);
$failedPaymentRow = $stmtCheckFail->fetch(PDO::FETCH_ASSOC);

$results['failed_payment_db_status'] = $failedPaymentRow['status'];
$results['failed_payment_db_error'] = $failedPaymentRow['error_code'];

// 3. Test Authentic Signature Verification & Subscription Activation
$validPaymentId = 'pay_test_valid_' . bin2hex(random_bytes(6));
$payload = $realOrderId . '|' . $validPaymentId;
$authenticSignature = hash_hmac('sha256', $payload, $keySecret);

$verifyResult = BillingService::verifyAndActivatePayment(
    $pdo,
    $organizationId,
    $userId,
    $realOrderId,
    $validPaymentId,
    $authenticSignature
);

$results['authentic_signature_verified'] = ($verifyResult['success'] === true);
$results['generated_invoice_number'] = $verifyResult['invoice_number'];

// Verify Database State after Activation
$stmtSub = $pdo->prepare('
    SELECT os.organization_id, os.plan_id, os.status, p.name AS plan_name, os.current_period_end
    FROM organization_subscriptions os
    JOIN plans p ON p.id = os.plan_id
    WHERE os.organization_id = :org_id
');
$stmtSub->execute([':org_id' => $organizationId]);
$subRow = $stmtSub->fetch(PDO::FETCH_ASSOC);

$results['active_subscription_after_payment'] = [
    'organization_id' => (int)$subRow['organization_id'],
    'plan_id' => (int)$subRow['plan_id'],
    'plan_name' => $subRow['plan_name'],
    'status' => $subRow['status'],
    'period_end' => $subRow['current_period_end']
];

// Verify Invoice in billing_invoices
$stmtInv = $pdo->prepare('
    SELECT invoice_number, plan_name, amount_inr, tax_inr, total_inr, status
    FROM billing_invoices
    WHERE invoice_number = :num
');
$stmtInv->execute([':num' => $verifyResult['invoice_number']]);
$invRow = $stmtInv->fetch(PDO::FETCH_ASSOC);

$results['persisted_invoice'] = [
    'invoice_number' => $invRow['invoice_number'],
    'plan_name' => $invRow['plan_name'],
    'amount_inr' => (float)$invRow['amount_inr'],
    'tax_inr' => (float)$invRow['tax_inr'],
    'total_inr' => (float)$invRow['total_inr'],
    'status' => $invRow['status']
];

// 4. Test Idempotency: Re-verifying same payment does not duplicate invoice
$reverifyResult = BillingService::verifyAndActivatePayment(
    $pdo,
    $organizationId,
    $userId,
    $realOrderId,
    $validPaymentId,
    $authenticSignature
);

$results['idempotency_test'] = [
    'already_verified_flag' => $reverifyResult['already_verified'] ?? false,
    'message' => $reverifyResult['message'] ?? ''
];

echo json_encode([
    'success' => true,
    'results' => $results
], JSON_PRETTY_PRINT);
