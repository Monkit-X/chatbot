<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Logging\Logger;

AdminAuth::requireSuperAdmin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();

    $orgId = (int) ($_GET['organization_id'] ?? 0);
    $action = trim((string) ($_GET['action'] ?? ''));
    $search = trim((string) ($_GET['search'] ?? ''));
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $limit = min(100, max(10, (int) ($_GET['limit'] ?? 25)));
    $offset = ($page - 1) * $limit;

    $where = 'WHERE 1=1';
    $params = [];

    if ($orgId > 0) {
        $where .= ' AND a.organization_id = ?';
        $params[] = $orgId;
    }

    if ($action !== '') {
        $where .= ' AND a.action = ?';
        $params[] = $action;
    }

    if ($search !== '') {
        $where .= ' AND (a.action LIKE ? OR a.resource_type LIKE ? OR o.name LIKE ? OR u.email LIKE ?)';
        $params[] = "%{$search}%";
        $params[] = "%{$search}%";
        $params[] = "%{$search}%";
        $params[] = "%{$search}%";
    }

    // Count
    $stmtCount = $pdo->prepare("
        SELECT COUNT(*) 
        FROM audit_logs a
        LEFT JOIN organizations o ON o.id = a.organization_id
        LEFT JOIN users u ON u.id = a.user_id
        {$where}
    ");
    $stmtCount->execute($params);
    $totalCount = (int) $stmtCount->fetchColumn();

    // Rows
    $stmtRows = $pdo->prepare("
        SELECT 
            a.id,
            a.organization_id,
            a.user_id,
            a.action,
            a.resource_type,
            a.resource_id,
            a.metadata,
            a.ip_address,
            a.created_at,
            o.name as organization_name,
            u.name as user_name,
            u.email as user_email
        FROM audit_logs a
        LEFT JOIN organizations o ON o.id = a.organization_id
        LEFT JOIN users u ON u.id = a.user_id
        {$where}
        ORDER BY a.id DESC
        LIMIT {$limit} OFFSET {$offset}
    ");
    $stmtRows->execute($params);
    $logs = $stmtRows->fetchAll();

    foreach ($logs as &$log) {
        if (!empty($log['metadata']) && is_string($log['metadata'])) {
            $decoded = json_decode($log['metadata'], true);
            if (is_array($decoded)) {
                $log['metadata'] = json_encode(Logger::redact($decoded), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
    }
    unset($log);

    $distinctActions = $pdo->query('SELECT DISTINCT action FROM audit_logs ORDER BY action ASC')->fetchAll(PDO::FETCH_COLUMN);
    $orgs = $pdo->query('SELECT id, name FROM organizations ORDER BY name ASC')->fetchAll();

    echo json_encode([
        'success' => true,
        'logs' => $logs,
        'pagination' => [
            'total' => $totalCount,
            'page' => $page,
            'limit' => $limit,
            'total_pages' => ceil($totalCount / $limit)
        ],
        'distinct_actions' => $distinctActions,
        'organizations' => $orgs
    ]);
} catch (\Throwable $e) {
    error_log('Admin audit error: ' . $e->getMessage());
    http_response_code(500);
    $isDev = in_array(getenv('APP_ENV'), ['local', 'testing'], true);
    echo json_encode([
        'success' => false,
        'error' => $isDev ? $e->getMessage() : 'An internal server error occurred'
    ]);
}

