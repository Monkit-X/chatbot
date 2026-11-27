<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\CryptoService;
use App\Services\WebhookService;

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

    $stmt = $db->prepare('
        SELECT
            w.id,
            w.name,
            w.url,
            w.secret,
            w.events,
            w.status,
            w.created_at,
            w.updated_at,
            COUNT(d.id) as total_deliveries,
            SUM(CASE WHEN d.status = "success" THEN 1 ELSE 0 END) as successful_deliveries,
            MAX(d.delivered_at) as last_delivery_at,
            (
                SELECT d2.status
                FROM webhook_deliveries d2
                WHERE d2.webhook_id = w.id
                ORDER BY d2.id DESC
                LIMIT 1
            ) as last_delivery_status,
            (
                SELECT d3.response_code
                FROM webhook_deliveries d3
                WHERE d3.webhook_id = w.id
                ORDER BY d3.id DESC
                LIMIT 1
            ) as last_response_code
        FROM webhooks w
        LEFT JOIN webhook_deliveries d ON d.webhook_id = w.id
        WHERE w.organization_id = :org_id
        GROUP BY w.id
        ORDER BY w.id DESC
    ');

    $stmt->execute([':org_id' => $orgId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $webhooks = array_map(function ($row) {
        $events = json_decode((string)$row['events'], true);
        if (!is_array($events)) {
            $events = [];
        }

        $secret = (string)(CryptoService::decryptValue($row['secret'] ?? null) ?? '');
        $maskedSecret = strlen($secret) > 10
            ? CryptoService::maskSecret($secret, 8, 4)
            : 'whsec_••••••••';

        $total = (int)$row['total_deliveries'];
        $success = (int)$row['successful_deliveries'];
        $rate = $total > 0 ? round(($success / $total) * 100, 1) : 100.0;

        return [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'url' => $row['url'],
            'secret_masked' => $maskedSecret,
            'events' => $events,
            'status' => $row['status'],
            'total_deliveries' => $total,
            'successful_deliveries' => $success,
            'success_rate' => $rate,
            'last_delivery_at' => $row['last_delivery_at'],
            'last_delivery_status' => $row['last_delivery_status'],
            'last_response_code' => $row['last_response_code'] !== null ? (int)$row['last_response_code'] : null,
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at']
        ];
    }, $rows);

    echo json_encode([
        'success' => true,
        'webhooks' => $webhooks,
        'supported_events' => WebhookService::SUPPORTED_EVENTS
    ]);
} catch (Throwable $e) {
    error_log('List webhooks error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load webhooks.']);
}
