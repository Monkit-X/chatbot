<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

SaaSAuth::requireLogin();
SaaSAuth::requireOperationalSubscription();

if (!SaaSAuth::hasPermission('integrations.view')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Permission denied. integrations.view required.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $db = Database::getConnection();
    $orgId = SaaSAuth::organizationId();

    $webhookId = isset($_GET['webhook_id']) ? (int)$_GET['webhook_id'] : 0;
    $status = trim((string)($_GET['status'] ?? ''));
    $limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 25;
    $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;

    $where = ['d.organization_id = :org_id'];
    $params = [':org_id' => $orgId];

    if ($webhookId > 0) {
        $where[] = 'd.webhook_id = :webhook_id';
        $params[':webhook_id'] = $webhookId;
    }

    if (in_array($status, ['success', 'failed', 'pending'], true)) {
        $where[] = 'd.status = :status';
        $params[':status'] = $status;
    }

    $whereSql = implode(' AND ', $where);

    // Count total
    $countStmt = $db->prepare("
        SELECT COUNT(*)
        FROM webhook_deliveries d
        WHERE {$whereSql}
    ");
    $countStmt->execute($params);
    $totalCount = (int)$countStmt->fetchColumn();

    // Fetch deliveries
    $stmt = $db->prepare("
        SELECT
            d.id,
            d.webhook_id,
            w.name as webhook_name,
            w.url as webhook_url,
            d.event_type,
            d.event_id,
            d.payload,
            d.response_code,
            d.response_body,
            d.error_message,
            d.duration_ms,
            d.status,
            d.delivered_at
        FROM webhook_deliveries d
        INNER JOIN webhooks w ON w.id = d.webhook_id
        WHERE {$whereSql}
        ORDER BY d.id DESC
        LIMIT :limit OFFSET :offset
    ");

    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $deliveries = array_map(function ($row) {
        $payload = json_decode((string)$row['payload'], true);
        if (!is_array($payload)) {
            $payload = [];
        }

        return [
            'id' => (int)$row['id'],
            'webhook_id' => (int)$row['webhook_id'],
            'webhook_name' => $row['webhook_name'],
            'webhook_url' => $row['webhook_url'],
            'event_type' => $row['event_type'],
            'event_id' => $row['event_id'],
            'payload' => $payload,
            'response_code' => $row['response_code'] !== null ? (int)$row['response_code'] : null,
            'response_body' => $row['response_body'],
            'error_message' => $row['error_message'],
            'duration_ms' => $row['duration_ms'] !== null ? (int)$row['duration_ms'] : null,
            'status' => $row['status'],
            'delivered_at' => $row['delivered_at']
        ];
    }, $rows);

    echo json_encode([
        'success' => true,
        'deliveries' => $deliveries,
        'pagination' => [
            'total' => $totalCount,
            'limit' => $limit,
            'offset' => $offset
        ]
    ]);
} catch (Throwable $e) {
    error_log('Webhook deliveries error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load webhook delivery logs.']);
}
