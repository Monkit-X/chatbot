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

    if (!is_array($data) || empty($data['plan_id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Plan ID is required']);
        exit;
    }

    $planId = (int) $data['plan_id'];
    $interval = isset($data['interval']) && is_string($data['interval']) ? $data['interval'] : 'monthly';

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();

    $result = BillingService::createCheckoutOrder($pdo, $organizationId, $userId, $planId, $interval);

    echo json_encode($result);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    $status = ($e->getCode() === 409) ? 409 : 400;
    http_response_code($status);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
