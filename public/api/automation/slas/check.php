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

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    SubscriptionEntitlementService::enforceFeatureAccess($db, $organizationId, 'sla_monitoring');

    $input = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $result = SLAService::checkSlaBreaches($db, $organizationId);

    echo json_encode([
        'success' => true,
        'breaches_detected' => $result['breaches_detected'] ?? $result['breaches_found'] ?? count($result['breaches'] ?? []),
        'breaches_found' => $result['breaches_found'] ?? 0,
        'result' => $result
    ]);
} catch (Throwable $e) {
    error_log('SLA check error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to check SLA breaches.'
    ]);
}