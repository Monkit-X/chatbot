<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\TeamService;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('team.manage');

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
    $targetUserId = (int) ($input['user_id'] ?? 0);
    $newStatus = trim((string) ($input['status'] ?? ''));

    if ($targetUserId <= 0 || !in_array($newStatus, ['active', 'inactive', 'suspended'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid user_id and status (active/inactive/suspended) are required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $currentUserId = SaaSAuth::userId();
    $currentUserRoleId = SaaSAuth::roleId();

    $result = TeamService::updateMemberStatus(
        $pdo,
        $organizationId,
        $currentUserId,
        $currentUserRoleId,
        $targetUserId,
        $newStatus
    );

    echo json_encode([
        'success' => true,
        'message' => 'Member status updated successfully.',
        'member' => $result
    ]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
