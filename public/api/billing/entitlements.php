<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    SaaSAuth::requirePermission('dashboard.view');

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    $entitlements = SubscriptionEntitlementService::getEntitlements($pdo, $organizationId);

    echo json_encode([
        'success' => true,
        'user_id' => SaaSAuth::userId(),
        'organization_id' => $organizationId,
        'data' => $entitlements
    ]);
} catch (Throwable $e) {
    error_log('Entitlements API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to retrieve entitlements.'
    ]);
}

