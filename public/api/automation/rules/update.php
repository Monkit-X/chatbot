<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\AutomationEngine;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('automation.manage');

    if (!in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT'], true)) {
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
    $db = Database::getConnection();

    // Verify ownership first to ensure 404 on cross-tenant requests
    $checkStmt = $db->prepare('SELECT * FROM automation_rules WHERE id = :id AND organization_id = :org_id LIMIT 1');
    $checkStmt->execute([':id' => $id, ':org_id' => $organizationId]);
    $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Automation rule not found or access denied']);
        exit;
    }

    $name = isset($input['name']) ? trim((string)$input['name']) : (string)$existing['name'];
    $description = isset($input['description']) ? trim((string)$input['description']) : (string)$existing['description'];
    $triggerType = isset($input['trigger_type']) ? trim((string)$input['trigger_type']) : (string)$existing['trigger_type'];
    $rawConditions = isset($input['conditions']) ? $input['conditions'] : json_decode((string)$existing['conditions'], true);
    $rawActions = isset($input['actions']) ? $input['actions'] : json_decode((string)$existing['actions'], true);
    $priority = isset($input['priority']) ? (int)$input['priority'] : (int)$existing['priority'];
    $isActive = isset($input['is_active']) ? (int)(bool)$input['is_active'] : (int)$existing['is_active'];

    if ($name === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Automation rule name is required']);
        exit;
    }

    if (!isset(AutomationEngine::SUPPORTED_TRIGGERS[$triggerType])) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Invalid trigger type specified']);
        exit;
    }

    if (!is_array($rawActions) || empty($rawActions)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'At least one action is required']);
        exit;
    }

    // Validate conditions (supports list or {match_type: 'AND'|'OR', rules: [...]})
    $matchType = 'AND';
    $ruleItems = $rawConditions;
    if (isset($rawConditions['match_type']) && isset($rawConditions['rules']) && is_array($rawConditions['rules'])) {
        $matchType = strtoupper(trim((string)$rawConditions['match_type'])) === 'OR' ? 'OR' : 'AND';
        $ruleItems = $rawConditions['rules'];
    }

    $cleanConditions = [];
    if (is_array($ruleItems)) {
        foreach ($ruleItems as $c) {
            if (!is_array($c)) continue;
            $field = trim((string)($c['field'] ?? ''));
            $operator = trim((string)($c['operator'] ?? 'equals'));
            $value = $c['value'] ?? '';

            if ($field === '') continue;

            if (!isset(AutomationEngine::SUPPORTED_FIELDS[$field])) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => "Unsupported condition field: {$field}"]);
                exit;
            }

            if (!in_array($operator, AutomationEngine::SUPPORTED_OPERATORS, true)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => "Unsupported condition operator: {$operator}"]);
                exit;
            }

            $cleanConditions[] = [
                'field' => $field,
                'operator' => $operator,
                'value' => $value
            ];
        }
    }

    $finalConditions = isset($rawConditions['match_type'])
        ? ['match_type' => $matchType, 'rules' => $cleanConditions]
        : $cleanConditions;

    // Validate actions
    $cleanActions = [];
    foreach ($rawActions as $a) {
        if (!is_array($a)) continue;
        $type = trim((string)($a['type'] ?? ''));
        $config = $a['config'] ?? [];
        if (!is_array($config)) $config = [];

        if (!isset(AutomationEngine::SUPPORTED_ACTIONS[$type])) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => "Unsupported action type: {$type}"]);
            exit;
        }

        $cleanActions[] = [
            'type' => $type,
            'config' => $config
        ];
    }

    if (empty($cleanActions)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'At least one valid action is required']);
        exit;
    }

    $stmt = $db->prepare('
        UPDATE automation_rules
        SET name = :name,
            description = :description,
            trigger_type = :trigger_type,
            conditions = :conditions,
            actions = :actions,
            is_active = :is_active,
            priority = :priority,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = :id AND organization_id = :org_id
    ');

    $stmt->execute([
        ':id' => $id,
        ':org_id' => $organizationId,
        ':name' => $name,
        ':description' => $description !== '' ? $description : null,
        ':trigger_type' => $triggerType,
        ':conditions' => json_encode($finalConditions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ':actions' => json_encode($cleanActions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ':is_active' => $isActive,
        ':priority' => $priority
    ]);

    echo json_encode([
        'success' => true,
        'message' => 'Automation rule updated successfully'
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to update automation rule: ' . $e->getMessage()
    ]);
}
