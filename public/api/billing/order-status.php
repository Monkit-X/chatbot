<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\BillingService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    SaaSAuth::requirePermission('billing.view');

    $orderId = isset($_GET['order_id']) ? trim((string) $_GET['order_id']) : null;
    $pdo = Database::getConnection();

    $result = BillingService::getOrderStatus(
        $pdo,
        SaaSAuth::organizationId(),
        $orderId !== '' ? $orderId : null
    );

    echo json_encode($result);
} catch (Throwable $e) {
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
