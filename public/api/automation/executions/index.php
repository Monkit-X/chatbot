<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('automation.view');

    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    \App\Services\SubscriptionEntitlementService::enforceFeatureAccess($db, $organizationId, 'automations');

    $ruleId = (int)($_GET['rule_id'] ?? 0);
    $status = trim((string)($_GET['status'] ?? ''));
    $search = trim((string)($_GET['search'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(100, max(10, (int)($_GET['per_page'] ?? 20)));
    $offset = ($page - 1) * $perPage;

    $where = ['e.organization_id = :org_id'];
    $params = [':org_id' => $organizationId];

    if ($ruleId > 0) {
        $where[] = 'e.rule_id = :rule_id';
        $params[':rule_id'] = $ruleId;
    }

    if ($status !== '' && $status !== 'all') {
        $where[] = 'e.status = :status';
        $params[':status'] = $status;
    }

    if ($search !== '') {
        $where[] = '(e.trigger_event LIKE :search OR r.name LIKE :search OR e.error_message LIKE :search)';
        $params[':search'] = '%' . $search . '%';
    }

    $whereSql = implode(' AND ', $where);

    // Count
    $countStmt = $db->prepare("
        SELECT COUNT(*)
        FROM automation_executions e
        LEFT JOIN automation_rules r ON r.id = e.rule_id
        WHERE {$whereSql}
    ");
    $countStmt->execute($params);
    $totalCount = (int)$countStmt->fetchColumn();

    // Fetch executions
    $sql = "
        SELECT
            e.id,
            e.rule_id,
            r.name AS rule_name,
            e.trigger_event,
            e.event_id,
            e.entity_type,
            e.entity_id,
            e.status,
            e.execution_status,
            e.attempts,
            e.next_retry_at,
            e.matched_conditions,
            e.actions_taken,
            e.workflow_trace,
            e.error_message,
            e.latency_ms,
            e.created_at
        FROM automation_executions e
        LEFT JOIN automation_rules r ON r.id = e.rule_id
        WHERE {$whereSql}
        ORDER BY e.id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $executions = array_map(function ($row) {
        return [
            'id' => (int)$row['id'],
            'rule_id' => $row['rule_id'] ? (int)$row['rule_id'] : null,
            'rule_name' => $row['rule_name'] ?? 'Deleted / System Rule',
            'trigger_event' => $row['trigger_event'],
            'entity_type' => $row['entity_type'],
            'entity_id' => $row['entity_id'] ? (int)$row['entity_id'] : null,
            'event_id' => $row['event_id'] ?? null,
            'status' => $row['status'],
            'execution_status' => $row['execution_status'] ?? $row['status'],
            'attempts' => (int)($row['attempts'] ?? 1),
            'next_retry_at' => $row['next_retry_at'] ?? null,
            'matched_conditions' => json_decode((string)$row['matched_conditions'], true) ?? [],
            'actions_taken' => json_decode((string)$row['actions_taken'], true) ?? [],
            'workflow_trace' => json_decode((string)($row['workflow_trace'] ?? '[]'), true) ?? [],
            'error_message' => $row['error_message'],
            'latency_ms' => (int)$row['latency_ms'],
            'created_at' => $row['created_at']
        ];
    }, $rows);

    echo json_encode([
        'success' => true,
        'executions' => $executions,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $totalCount,
            'total_pages' => (int)ceil($totalCount / $perPage)
        ]
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load execution history: ' . $e->getMessage()
    ]);
}
