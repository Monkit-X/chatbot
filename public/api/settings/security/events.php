<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SecurityPrivacyService;

header('Content-Type: application/json; charset=utf-8');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    $pdo = Database::getConnection();
    $userId = SaaSAuth::userId();
    $orgId = SaaSAuth::organizationId();
    $canViewOrgSecurity = SaaSAuth::hasPermission('activity.view');

    $scope = strtolower(trim((string) ($_GET['scope'] ?? 'personal')));
    if ($scope === 'organization' && !$canViewOrgSecurity) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied to view organization security history.']);
        exit;
    }

    $page = max(1, (int) ($_GET['page'] ?? 1));
    $limit = min(100, max(1, (int) ($_GET['limit'] ?? 25)));

    $data = SecurityPrivacyService::getSecurityEvents($pdo, $userId, $orgId, $canViewOrgSecurity, $scope, $page, $limit);
    echo json_encode(array_merge(['success' => true], $data));
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load security history.']);
}
