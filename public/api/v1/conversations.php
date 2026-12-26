<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Services\TenantApiService;

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'Method not allowed'
    ]);
    exit;
}

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '';
$auth = TenantApiService::authenticate($authHeader, ['conversations.read']);

if (!$auth) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => 'Unauthorized or missing "conversations.read" scope.'
    ]);
    exit;
}

try {
    $db = Database::getConnection();
    $orgId = $auth['organization_id'];

    $limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 25;
    $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
    $status = trim((string)($_GET['status'] ?? ''));

    $where = ['b.organization_id = :org_id', 'c.deleted_at IS NULL'];
    $params = [':org_id' => $orgId];

    if ($status !== '') {
        $where[] = 'c.status = :status';
        $params[':status'] = $status;
    }

    $whereSql = implode(' AND ', $where);

    $countStmt = $db->prepare("
        SELECT COUNT(*)
        FROM conversations c
        INNER JOIN bots b ON b.id = c.bot_id
        WHERE {$whereSql}
    ");
    $countStmt->execute($params);
    $totalCount = (int)$countStmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT
            c.id,
            c.session_id,
            c.title,
            c.bot_id,
            b.name as bot_name,
            c.status,
            c.created_at,
            c.updated_at,
            COUNT(m.id) as message_count
        FROM conversations c
        INNER JOIN bots b ON b.id = c.bot_id
        LEFT JOIN messages m ON m.conversation_id = c.id
        WHERE {$whereSql}
        GROUP BY c.id
        ORDER BY c.id DESC
        LIMIT :limit OFFSET :offset
    ");

    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $conversations = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'data' => $conversations,
        'pagination' => [
            'total' => $totalCount,
            'limit' => $limit,
            'offset' => $offset
        ]
    ]);
} catch (Throwable $e) {
    error_log('V1 conversations API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Internal server error.']);
}
