<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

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

    $id = (int)($input['id'] ?? 0);
    $isActive = isset($input['is_active']) ? (int)(bool)$input['is_active'] : null;

    if ($id <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid rule ID is required']);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    // If is_active is not explicitly provided, invert current
    if ($isActive === null) {
        $stmt = $db->prepare('SELECT is_active FROM automation_rules WHERE id = :id AND organization_id = :org_id LIMIT 1');
        $stmt->execute([':id' => $id, ':org_id' => $organizationId]);
        $curr = $stmt->fetchColumn();
        if ($curr === false) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Rule not found']);
            exit;
        }
        $isActive = $curr ? 0 : 1;
    }

    $updateStmt = $db->prepare('
        UPDATE automation_rules
        SET is_active = :is_active, updated_at = CURRENT_TIMESTAMP
        WHERE id = :id AND organization_id = :org_id
    ');
    $updateStmt->execute([
        ':id' => $id,
        ':org_id' => $organizationId,
        ':is_active' => $isActive
    ]);

    echo json_encode([
        'success' => true,
        'is_active' => (bool)$isActive,
        'message' => $isActive ? 'Rule activated' : 'Rule deactivated'
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to toggle automation rule: ' . $e->getMessage()
    ]);
}
