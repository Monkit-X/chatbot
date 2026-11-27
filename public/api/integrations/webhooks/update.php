<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;
use App\Services\WebhookService;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

if (!SaaSAuth::hasPermission('integrations.manage')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied. integrations.manage required.']);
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
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON input.']);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
    $orgId = SaaSAuth::organizationId();
    $db = Database::getConnection();
    SubscriptionEntitlementService::enforceFeatureAccess($db, $orgId, 'webhooks');

    $id = isset($input['id']) ? (int)$input['id'] : 0;
    $name = trim((string)($input['name'] ?? ''));
    $url = trim((string)($input['url'] ?? ''));
    $rawEvents = $input['events'] ?? [];
    $status = trim((string)($input['status'] ?? 'active'));

    if ($id <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid webhook ID is required.']);
        exit;
    }

    if ($name === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Webhook name is required.']);
        exit;
    }

    if ($url === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Webhook target URL is required.']);
        exit;
    }

    // SSRF validation
    $ssrfError = null;
    if (!WebhookService::isSafeUrl($url, $ssrfError)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid or restricted URL: ' . ($ssrfError ?: 'Target URL is not permitted for security reasons.')
        ]);
        exit;
    }

    // Validate events
    if (!is_array($rawEvents) || empty($rawEvents)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'At least one event must be selected.']);
        exit;
    }

    $allowedEventKeys = array_keys(WebhookService::SUPPORTED_EVENTS);
    $selectedEvents = array_values(array_intersect($rawEvents, $allowedEventKeys));

    if (empty($selectedEvents) && !in_array('*', $rawEvents, true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'No valid events selected.']);
        exit;
    }

    if (in_array('*', $rawEvents, true)) {
        $selectedEvents = ['*'];
    }

    if (!in_array($status, ['active', 'inactive'], true)) {
        $status = 'active';
    }

    $orgId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    $stmt = $db->prepare('
        UPDATE webhooks
        SET
            name = :name,
            url = :url,
            events = :events,
            status = :status,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id AND organization_id = :org_id
    ');

    $stmt->execute([
        ':name' => $name,
        ':url' => $url,
        ':events' => json_encode($selectedEvents),
        ':status' => $status,
        ':id' => $id,
        ':org_id' => $orgId
    ]);

    if ($stmt->rowCount() === 0) {
        // Check if webhook belongs to another tenant or not found
        $checkStmt = $db->prepare('SELECT id FROM webhooks WHERE id = :id AND organization_id = :org_id');
        $checkStmt->execute([':id' => $id, ':org_id' => $orgId]);
        if (!$checkStmt->fetch()) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Webhook not found or access denied.']);
            exit;
        }
    }

    echo json_encode([
        'success' => true,
        'message' => 'Webhook updated successfully.'
    ]);
} catch (Throwable $e) {
    error_log('Update webhook error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to update webhook.']);
}
