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

    $search = trim((string)($_GET['search'] ?? ''));
    $triggerType = trim((string)($_GET['trigger_type'] ?? ''));
    $status = trim((string)($_GET['status'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(100, max(10, (int)($_GET['per_page'] ?? 20)));
    $offset = ($page - 1) * $perPage;

    $where = ['r.organization_id = :org_id'];
    $params = [':org_id' => $organizationId];

    if ($search !== '') {
        $where[] = '(r.name LIKE :search OR r.description LIKE :search)';
        $params[':search'] = '%' . $search . '%';
    }

    if ($triggerType !== '' && $triggerType !== 'all') {
        $where[] = 'r.trigger_type = :trigger_type';
        $params[':trigger_type'] = $triggerType;
    }

    if ($status === 'active') {
        $where[] = 'r.is_active = 1';
    } elseif ($status === 'inactive') {
        $where[] = 'r.is_active = 0';
    }

    $whereSql = implode(' AND ', $where);

    // Total count
    $countStmt = $db->prepare("SELECT COUNT(*) FROM automation_rules r WHERE {$whereSql}");
    $countStmt->execute($params);
    $totalCount = (int)$countStmt->fetchColumn();

    // Fetch records
    $sql = "
        SELECT
            r.id,
            r.name,
            r.description,
            r.trigger_type,
            r.conditions,
            r.actions,
            r.is_active,
            r.priority,
            r.execution_count,
            r.last_executed_at,
            r.created_at,
            r.updated_at,
            u.name AS created_by_name
        FROM automation_rules r
        LEFT JOIN users u ON u.id = r.created_by
        WHERE {$whereSql}
        ORDER BY r.priority DESC, r.id DESC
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

    $rules = array_map(function ($row) {
        $conditions = json_decode((string)$row['conditions'], true);
        $actions = json_decode((string)$row['actions'], true);

        return [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'description' => $row['description'],
            'trigger_type' => $row['trigger_type'],
            'conditions' => is_array($conditions) ? $conditions : [],
            'actions' => is_array($actions) ? $actions : [],
            'is_active' => (bool)$row['is_active'],
            'priority' => (int)$row['priority'],
            'execution_count' => (int)$row['execution_count'],
            'last_executed_at' => $row['last_executed_at'],
            'created_by_name' => $row['created_by_name'] ?? 'System',
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at']
        ];
    }, $rows);

    echo json_encode([
        'success' => true,
        'rules' => $rules,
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
        'error' => 'Failed to list automation rules: ' . $e->getMessage()
    ]);
}
