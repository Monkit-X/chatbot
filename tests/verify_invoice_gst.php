<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingService;
use App\Services\RazorpayClient;

try {
    $pdo = Database::getConnection();

    // 0. Save original subscription plan for Org 1
    $origSub = $pdo->query("SELECT plan_id FROM organization_subscriptions WHERE organization_id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $originalPlanId = $origSub ? (int)$origSub['plan_id'] : 4;

    // 1. Set Pro plan to 12.00% GST temporarily
    $pdo->exec("UPDATE plans SET gst_rate_percent = 12.00 WHERE slug = 'pro'");

    // 2. Insert mock payment for Organization #1
    $ts = time();
    $orderId = 'order_test_gst_' . $ts;
    $paymentId = 'pay_test_gst_' . $ts;
    $pdo->prepare("
        INSERT INTO billing_payments (
            organization_id, user_id, plan_id, amount_paise, currency, status,
            billing_interval, razorpay_order_id, razorpay_payment_id, created_at, verified_at
        ) VALUES (
            1, 1, 3, 249900, 'INR', 'created', 'monthly', ?, NULL, NOW(), NULL
        )
    ")->execute([$orderId]);
    $localPaymentId = (int)$pdo->lastInsertId();

    // 3. Create mock Razorpay client
    $sec = 'mock_secret_test_123';
    $sig = hash_hmac('sha256', $orderId . '|' . $paymentId, $sec);
    $mockClient = new class($sec, $orderId, $paymentId) extends RazorpayClient {
        private string $sec;
        private string $oid;
        private string $pid;
        public function __construct(string $sec, string $oid, string $pid) {
            parent::__construct('rzp_test_mock', $sec);
            $this->sec = $sec;
            $this->oid = $oid;
            $this->pid = $pid;
        }
        public function verifyCheckoutSignature(string $orderId, string $paymentId, string $signature, ?string $customSecret = null): bool {
            return hash_equals(hash_hmac('sha256', $orderId . '|' . $paymentId, $this->sec), $signature);
        }
        public function fetchPayment(string $paymentId): array {
            return [
                'id' => $this->pid,
                'order_id' => $this->oid,
                'status' => 'captured',
                'amount' => 249900,
                'currency' => 'INR'
            ];
        }
    };

    // 4. Call BillingService::verifyAndActivatePayment
    $res = BillingService::verifyAndActivatePayment($pdo, 1, 1, $orderId, $paymentId, $sig, $mockClient);

    // 5. Fetch the generated invoice
    $inv = $pdo->query("SELECT * FROM billing_invoices WHERE payment_id = " . $localPaymentId)->fetch(PDO::FETCH_ASSOC);

    // 6. Restore Pro plan to 18.00% and Org 1 subscription plan
    $pdo->exec("UPDATE plans SET gst_rate_percent = 18.00 WHERE slug = 'pro'");
    $pdo->prepare("UPDATE organization_subscriptions SET plan_id = ? WHERE organization_id = 1")->execute([$originalPlanId]);

    // 7. Fetch the invoice again to prove immutability
    $invAfter = $pdo->query("SELECT * FROM billing_invoices WHERE id = " . (int)$inv['id'])->fetch(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'payment_id' => $localPaymentId,
        'invoice_id' => (int)$inv['id'],
        'invoice_number' => $inv['invoice_number'],
        'tax_rate_percent' => (float)$inv['tax_rate_percent'],
        'amount_inr' => (float)$inv['amount_inr'],
        'tax_inr' => (float)$inv['tax_inr'],
        'total_inr' => (float)$inv['total_inr'],
        'after_plan_update' => [
            'tax_rate_percent' => (float)$invAfter['tax_rate_percent'],
            'amount_inr' => (float)$invAfter['amount_inr'],
            'tax_inr' => (float)$invAfter['tax_inr'],
            'total_inr' => (float)$invAfter['total_inr']
        ]
    ]);
} catch (Throwable $e) {
    if (isset($pdo)) {
        $pdo->exec("UPDATE plans SET gst_rate_percent = 18.00 WHERE slug = 'pro'");
        if (isset($originalPlanId)) {
            $pdo->prepare("UPDATE organization_subscriptions SET plan_id = ? WHERE organization_id = 1")->execute([$originalPlanId]);
        }
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
