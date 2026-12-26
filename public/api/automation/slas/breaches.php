<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('automation.view');

    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    SubscriptionEntitlementService::enforceFeatureAccess($db, $organizationId, 'sla_monitoring');

    $stmt = $db->prepare('
        SELECT
            sb.id,
            sb.sla_id,
            sb.conversation_id,
            sb.breach_type,
            sb.target_minutes,
            sb.elapsed_minutes,
            sb.breached_at,
            sb.acknowledged_at,
            c.title AS conversation_title,
            c.channel,
            c.status AS conversation_status,
            u.name AS assignee_name
        FROM sla_breaches sb
        INNER JOIN conversations c ON c.id = sb.conversation_id
        LEFT JOIN users u ON u.id = c.assigned_user_id
        WHERE sb.organization_id = ?
          AND c.deleted_at IS NULL
        ORDER BY sb.id DESC
        LIMIT 100
    ');
    $stmt->execute([$organizationId]);
    $breaches = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'breaches' => $breaches
    ]);
} catch (Throwable $e) {
    error_log('SLA breaches list error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load SLA breaches.'
    ]);
}

