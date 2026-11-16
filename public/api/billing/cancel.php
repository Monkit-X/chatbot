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
    $data = json_decode($rawInput, true) ?: [];

    $action = $data['action'] ?? 'cancel';

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();

    if ($action === 'reactivate') {
        $result = BillingService::reactivateSubscription($pdo, $organizationId, $userId);
    } else {
        $result = BillingService::cancelSubscription($pdo, $organizationId, $userId);
    }

    echo json_encode($result);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
