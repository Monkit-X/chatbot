<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SecurityPrivacyService;
use App\Services\TeamService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    $pdo = Database::getConnection();
    $userId = SaaSAuth::userId();
    $orgId = SaaSAuth::organizationId();
    $roleId = SaaSAuth::roleId();
    $isOwnerOrAdmin = TeamService::getRoleRank($pdo, $roleId) >= 80;
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $requests = SecurityPrivacyService::listDeletionRequests($pdo, $userId, $orgId, $isOwnerOrAdmin);
        echo json_encode([
            'success' => true,
            'requests' => $requests,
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
    RateLimiter::enforce('privacy_delete_req:' . $userId, 5, 300, false);

    $scope = (string) ($input['scope'] ?? 'user_account');
    $confirmation = (string) ($input['confirmation'] ?? '');
    $currentPassword = (string) ($input['current_password'] ?? '');
    $reason = isset($input['reason']) ? (string) $input['reason'] : null;

    $req = SecurityPrivacyService::createDeletionRequest(
        $pdo,
        $userId,
        $orgId,
        $roleId,
        $scope,
        $confirmation,
        $currentPassword,
        $reason
    );

    http_response_code(201);
    echo json_encode([
        'success' => true,
        'message' => 'Deletion request recorded for cooling-off review. Your workspace and financial records remain intact.',
        'request' => $req,
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to process deletion request.']);
}
