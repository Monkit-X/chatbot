<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Services\BusinessHoursService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('automation.manage');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $organizationId = SaaSAuth::organizationId();
    $result = BusinessHoursService::saveConfig($organizationId, $input);

    if (empty($result['success'])) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => $result['error'] ?? 'Failed to update business hours'
        ]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'config' => $result['config'],
        'message' => 'Business hours updated successfully'
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to save business hours: ' . $e->getMessage()
    ]);
}
