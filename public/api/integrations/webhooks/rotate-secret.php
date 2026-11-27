<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\CryptoService;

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
        $input = [];
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $pdo = Database::getConnection();
    $orgId = SaaSAuth::organizationId();
    \App\Services\SubscriptionEntitlementService::enforceFeatureAccess($pdo, $orgId, 'webhooks');

    $id = isset($input['id']) ? (int)$input['id'] : 0;

    if ($id <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid webhook ID is required.']);
        exit;
    }

    $orgId = SaaSAuth::organizationId();
    $newSecret = 'whsec_' . bin2hex(random_bytes(24));
    $storedSecret = CryptoService::encryptForStorage($newSecret);

    $db = Database::getConnection();
    $stmt = $db->prepare('
        UPDATE webhooks
        SET secret = :secret, updated_at = CURRENT_TIMESTAMP
        WHERE id = :id AND organization_id = :org_id
    ');
    $stmt->execute([
        ':secret' => $storedSecret,
        ':id' => $id,
        ':org_id' => $orgId
    ]);

    if ($stmt->rowCount() === 0) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Webhook not found or access denied.']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'message' => 'Signing secret rotated successfully.',
        'secret' => $newSecret // Returned ONLY once upon rotation
    ]);
} catch (Throwable $e) {
    error_log('Rotate secret error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to rotate signing secret.']);
}
