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
    if ($id <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid rule ID is required']);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();
    $db = Database::getConnection();

    $stmt = $db->prepare('
        SELECT name, description, trigger_type, conditions, actions, priority
        FROM automation_rules
        WHERE id = :id AND organization_id = :org_id
        LIMIT 1
    ');
    $stmt->execute([':id' => $id, ':org_id' => $organizationId]);
    $rule = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$rule) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Automation rule not found or access denied']);
        exit;
    }

    $duplicateName = $rule['name'] . ' (Copy)';
    $insertStmt = $db->prepare('
        INSERT INTO automation_rules (
            organization_id, name, description, trigger_type, conditions, actions,
            is_active, priority, created_by
        ) VALUES (
            :org_id, :name, :description, :trigger_type, :conditions, :actions,
            0, :priority, :created_by
        )
    ');

    $insertStmt->execute([
        ':org_id' => $organizationId,
        ':name' => $duplicateName,
        ':description' => $rule['description'],
        ':trigger_type' => $rule['trigger_type'],
        ':conditions' => $rule['conditions'],
        ':actions' => $rule['actions'],
        ':priority' => (int)$rule['priority'],
        ':created_by' => $userId
    ]);

    $newId = (int)$db->lastInsertId();

    echo json_encode([
        'success' => true,
        'id' => $newId,
        'message' => 'Automation rule duplicated successfully as inactive copy'
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to duplicate automation rule: ' . $e->getMessage()
    ]);
}
