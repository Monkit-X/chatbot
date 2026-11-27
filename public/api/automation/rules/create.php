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

    $pdo = Database::getConnection();
    $orgId = SaaSAuth::organizationId();
    \App\Services\SubscriptionEntitlementService::enforceFeatureAccess($pdo, $orgId, 'automations');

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

    $name = trim((string)($input['name'] ?? ''));
    $description = trim((string)($input['description'] ?? ''));
    $triggerType = trim((string)($input['trigger_type'] ?? ''));
    $rawConditions = $input['conditions'] ?? [];
    $rawActions = $input['actions'] ?? [];
    $priority = (int)($input['priority'] ?? 0);
    $isActive = isset($input['is_active']) ? (int)(bool)$input['is_active'] : 1;

    // Validation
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

    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();
    $db = Database::getConnection();

    $stmt = $db->prepare('
        INSERT INTO automation_rules (
            organization_id, name, description, trigger_type, conditions, actions,
            is_active, priority, created_by
        ) VALUES (
            :org_id, :name, :description, :trigger_type, :conditions, :actions,
            :is_active, :priority, :created_by
        )
    ');

    $stmt->execute([
        ':org_id' => $organizationId,
        ':name' => $name,
        ':description' => $description !== '' ? $description : null,
        ':trigger_type' => $triggerType,
        ':conditions' => json_encode($finalConditions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ':actions' => json_encode($cleanActions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ':is_active' => $isActive,
        ':priority' => $priority,
        ':created_by' => $userId
    ]);

    $newId = (int)$db->lastInsertId();

    echo json_encode([
        'success' => true,
        'id' => $newId,
        'rule_id' => $newId,
        'message' => 'Automation rule created successfully'
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to create automation rule: ' . $e->getMessage()
    ]);
}
