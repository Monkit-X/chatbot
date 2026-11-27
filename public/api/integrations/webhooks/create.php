<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\CryptoService;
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

    $pdo = Database::getConnection();
    $orgId = SaaSAuth::organizationId();
    \App\Services\SubscriptionEntitlementService::enforceFeatureAccess($pdo, $orgId, 'webhooks');

    $name = trim((string)($input['name'] ?? ''));
    $url = trim((string)($input['url'] ?? ''));
    $rawEvents = $input['events'] ?? [];
    $status = trim((string)($input['status'] ?? 'active'));

    if ($name === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Webhook name is required.']);
        exit;
    }

    if (mb_strlen($name) > 150) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Webhook name cannot exceed 150 characters.']);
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

    $secret = 'whsec_' . bin2hex(random_bytes(24));
    $storedSecret = CryptoService::encryptForStorage($secret);
    $orgId = SaaSAuth::organizationId();

    $db = Database::getConnection();
    $stmt = $db->prepare('
        INSERT INTO webhooks (
            organization_id,
            name,
            url,
            secret,
            events,
            status
        ) VALUES (
            :org_id,
            :name,
            :url,
            :secret,
            :events,
            :status
        )
    ');

    $stmt->execute([
        ':org_id' => $orgId,
        ':name' => $name,
        ':url' => $url,
        ':secret' => $storedSecret,
        ':events' => json_encode($selectedEvents),
        ':status' => $status
    ]);

    $webhookId = (int)$db->lastInsertId();

    echo json_encode([
        'success' => true,
        'message' => 'Webhook created successfully.',
        'webhook' => [
            'id' => $webhookId,
            'name' => $name,
            'url' => $url,
            'secret' => $secret, // Full secret returned ONLY upon creation
            'events' => $selectedEvents,
            'status' => $status,
            'created_at' => gmdate('Y-m-d H:i:s')
        ]
    ]);
} catch (Throwable $e) {
    error_log('Create webhook error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to create webhook.']);
}
