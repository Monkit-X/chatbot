<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Services\TenantApiService;

header('Content-Type: application/json; charset=utf-8');

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '';
$auth = TenantApiService::authenticate($authHeader, ['leads.read']);

if (!$auth) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => 'Unauthorized or missing "leads.read" scope.'
    ]);
    exit;
}

try {
    $db = Database::getConnection();
    $orgId = $auth['organization_id'];

    $limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 25;
    $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
    $status = trim((string)($_GET['status'] ?? ''));

    $where = ['b.organization_id = :org_id'];
    $params = [':org_id' => $orgId];

    if ($status !== '') {
        $where[] = 'l.status = :status';
        $params[':status'] = $status;
    }

    $whereSql = implode(' AND ', $where);

    $countStmt = $db->prepare("
        SELECT COUNT(*)
        FROM leads l
        INNER JOIN bots b ON b.id = l.bot_id
        WHERE {$whereSql}
    ");
    $countStmt->execute($params);
    $totalCount = (int)$countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT
            l.id,
            l.name,
            l.email,
            l.phone,
            l.lead_score as score,
            l.status,
            l.bot_id,
            b.name as bot_name,
            l.contact_id,
            l.conversation_id,
            l.created_at
        FROM leads l
        INNER JOIN bots b ON b.id = l.bot_id
        WHERE {$whereSql}
        ORDER BY l.id DESC
        LIMIT :limit OFFSET :offset
    ");

    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $leads = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'data' => $leads,
        'pagination' => [
            'total' => $totalCount,
            'limit' => $limit,
            'offset' => $offset
        ]
    ]);
} catch (Throwable $e) {
    error_log('V1 leads API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Internal server error.']);
}
