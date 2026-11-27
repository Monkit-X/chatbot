<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SecurityPrivacyService;
use App\Services\TeamService;

header('Content-Type: application/json; charset=utf-8');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $requestId = (int) ($input['request_id'] ?? 0);
    if ($requestId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid request_id is required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $userId = SaaSAuth::userId();
    $orgId = SaaSAuth::organizationId();
    $isOwner = TeamService::getRoleRank($pdo, SaaSAuth::roleId()) >= 100 || SaaSAuth::roleId() === 1;

    $cancelled = SecurityPrivacyService::cancelDeletionRequest($pdo, $requestId, $userId, $orgId, $isOwner);

    echo json_encode([
        'success' => true,
        'message' => 'Deletion request cancelled.',
        'request' => $cancelled,
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to cancel deletion request.']);
}
