<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\TeamService;

header('Content-Type: application/json; charset=utf-8');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('team.manage');

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $targetUserId = (int) ($input['user_id'] ?? 0);
    $botIds = $input['bot_ids'] ?? null;
    $canManage = !empty($input['can_manage']);

    if ($targetUserId <= 0 || !is_array($botIds)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid user_id and bot_ids array are required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $orgId = SaaSAuth::organizationId();
    $currentUserId = SaaSAuth::userId();
    $currentUserRoleId = SaaSAuth::roleId();

    $result = TeamService::assignBotsToMember(
        $pdo,
        $orgId,
        $currentUserId,
        $currentUserRoleId,
        $targetUserId,
        $botIds,
        $canManage
    );

    echo json_encode([
        'success' => true,
        'message' => 'Team member bot assignments updated.',
        'member' => $result['member'],
        'bots' => $result['bots'],
    ]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
