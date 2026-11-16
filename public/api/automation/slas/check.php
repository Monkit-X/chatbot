<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SLAService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('automation.manage');

    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    SubscriptionEntitlementService::enforceFeatureAccess($db, $organizationId, 'sla_monitoring');

    $result = SLAService::checkSlaBreaches($db, $organizationId);

    echo json_encode([
        'success' => true,
        'breaches_detected' => $result['breaches_detected'] ?? $result['breaches_found'] ?? count($result['breaches'] ?? []),
        'breaches_found' => $result['breaches_found'] ?? 0,
        'result' => $result
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to check SLA breaches: ' . $e->getMessage()
    ]);
}