<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\WebhookService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('integrations.manage');

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    // Enforce webhooks plan entitlement
    SubscriptionEntitlementService::enforceFeatureAccess($pdo, $organizationId, 'webhooks');

    $deliveryId = filter_var($input['delivery_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$deliveryId || $deliveryId < 1) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid delivery_id is required']);
        exit;
    }

    $result = WebhookService::retryDelivery($deliveryId, $organizationId);

    if (empty($result['success']) && isset($result['error']) && str_contains($result['error'], 'not found')) {
        http_response_code(404);
    }

    echo json_encode($result);

} catch (Throwable $e) {
    error_log('Webhook retry error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to retry webhook delivery.']);
}

