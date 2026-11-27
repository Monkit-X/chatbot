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
    $invitationId = (int) ($input['invitation_id'] ?? 0);

    if ($invitationId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid invitation_id is required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $currentUserId = SaaSAuth::userId();
    $currentUserRoleId = SaaSAuth::roleId();

    $result = TeamService::resendInvitation(
        $pdo,
        $organizationId,
        $invitationId,
        $currentUserId,
        $currentUserRoleId
    );

    echo json_encode([
        'success' => true,
        'message' => 'Invitation refreshed and resent.',
        'invitation' => $result
    ]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
