<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\BillingService;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    SaaSAuth::requirePermission('billing.manage');
    SaaSAuth::requireCsrfToken();

    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true);

    if (
        !is_array($data) ||
        empty($data['razorpay_order_id']) ||
        empty($data['razorpay_payment_id']) ||
        empty($data['razorpay_signature'])
    ) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Missing required payment verification parameters: razorpay_order_id, razorpay_payment_id, and razorpay_signature are required.'
        ]);
        exit;
    }

    $orderId = trim((string) $data['razorpay_order_id']);
    $paymentId = trim((string) $data['razorpay_payment_id']);
    $signature = trim((string) $data['razorpay_signature']);

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();

    $result = BillingService::verifyAndActivatePayment(
        $pdo,
        $organizationId,
        $userId,
        $orderId,
        $paymentId,
        $signature
    );

    echo json_encode($result);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
