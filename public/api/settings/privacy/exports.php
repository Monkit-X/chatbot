<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SecurityPrivacyService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    $pdo = Database::getConnection();
    $userId = SaaSAuth::userId();
    $orgId = SaaSAuth::organizationId();
    $canManageOrgPrivacy = SaaSAuth::hasPermission('privacy.manage');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $exports = SecurityPrivacyService::listExports($pdo, $userId, $orgId, $canManageOrgPrivacy);
        echo json_encode([
            'success' => true,
            'can_export_workspace' => $canManageOrgPrivacy,
            'exports' => $exports,
        ]);
        exit;
    }

    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
    RateLimiter::enforce('privacy_export:' . $userId, 5, 300, false);

    $scope = (string) ($input['scope'] ?? 'personal');
    $sections = isset($input['sections']) && is_array($input['sections']) ? $input['sections'] : [];

    $export = SecurityPrivacyService::createExport($pdo, $userId, $orgId, $scope, $sections, $canManageOrgPrivacy);
    http_response_code(201);
    echo json_encode([
        'success' => true,
        'message' => 'Data export generated and ready for download.',
        'export' => $export,
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to process data export request.']);
}
