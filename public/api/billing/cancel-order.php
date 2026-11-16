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

    $data = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($data) || empty($data['razorpay_order_id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid razorpay_order_id is required.']);
        exit;
    }

    $orderId = trim((string) $data['razorpay_order_id']);
    $targetStatus = isset($data['status']) && is_string($data['status']) ? strtolower(trim($data['status'])) : 'cancelled';
    $reason = isset($data['reason']) && is_string($data['reason']) ? trim($data['reason']) : null;
    $errorCode = isset($data['error_code']) && is_string($data['error_code']) ? trim($data['error_code']) : null;

    $pdo = Database::getConnection();
    $result = BillingService::cancelCheckoutOrder(
        $pdo,
        SaaSAuth::organizationId(),
        SaaSAuth::userId(),
        $orderId,
        $targetStatus,
        $reason,
        $errorCode
    );

    echo json_encode($result);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
