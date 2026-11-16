<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Services\WebhookService;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

if (!SaaSAuth::hasPermission('integrations.manage') && !SaaSAuth::hasPermission('integrations.view')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $input = json_decode(file_get_contents('php://input'), true);
    $id = isset($input['id']) ? (int)$input['id'] : 0;

    if ($id <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid webhook ID is required.']);
        exit;
    }

    $orgId = SaaSAuth::organizationId();
    $result = WebhookService::testDelivery($id, $orgId);

    echo json_encode([
        'success' => $result['success'] ?? false,
        'event_id' => $result['event_id'] ?? null,
        'result' => $result
    ]);
} catch (Throwable $e) {
    error_log('Test webhook error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to test webhook delivery: ' . $e->getMessage()]);
}
