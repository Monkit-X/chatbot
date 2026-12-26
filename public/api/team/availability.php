<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\AutomationEngine;
use App\Services\TeamService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    $organizationId = SaaSAuth::organizationId();
    $currentUserId = SaaSAuth::userId();
    $db = Database::getConnection();

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $canViewTeam = SaaSAuth::hasPermission('team.view');
        $canManageConvos = SaaSAuth::hasPermission('conversations.manage');
        if (!$canViewTeam && !$canManageConvos) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Permission denied']);
            exit;
        }

        $members = AutomationEngine::getEligibleTeamMembers($organizationId);
        if (!$canViewTeam) {
            // Agent without team.view sees strictly their own availability/capacity record
            $members = array_values(array_filter(
                $members,
                static fn(array $m): bool => (int) ($m['id'] ?? 0) === $currentUserId
            ));
        }

        echo json_encode([
            'success' => true,
            'members' => $members
        ]);
        exit;
    }

    if ($method === 'POST') {
        $canManageTeam = SaaSAuth::hasPermission('team.manage');
        $canManageConvos = SaaSAuth::hasPermission('conversations.manage');
        if (!$canManageTeam && !$canManageConvos) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Permission denied']);
            exit;
        }

        $input = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $targetUserId = (array_key_exists('user_id', $input) && $input['user_id'] !== null && $input['user_id'] !== '')
            ? (int) $input['user_id']
            : $currentUserId;

        if ($targetUserId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid user_id is required']);
            exit;
        }

        if ($targetUserId !== $currentUserId && !$canManageTeam) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Permission denied: you can only update your own availability.']);
            exit;
        }

        if (array_key_exists('max_active_chats', $input) && !$canManageTeam) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Permission denied: team management permission required to update capacity.']);
            exit;
        }

        $updates = [];
        if (array_key_exists('is_available', $input)) {
            $updates['is_available'] = filter_var($input['is_available'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($updates['is_available'] === null) {
                $updates['is_available'] = (bool) $input['is_available'];
            }
        } elseif (!array_key_exists('max_active_chats', $input) && !array_key_exists('languages', $input)) {
            $updates['is_available'] = true;
        }

        if (array_key_exists('max_active_chats', $input)) {
            $updates['max_active_chats'] = $input['max_active_chats'];
        }
        if (array_key_exists('languages', $input) && $input['languages'] !== null) {
            $updates['languages'] = $input['languages'];
        }

        $updated = TeamService::updateMemberAvailability(
            $db,
            $organizationId,
            $currentUserId,
            $targetUserId,
            $updates,
            $canManageTeam
        );

        echo json_encode([
            'success' => true,
            'message' => 'Team member availability updated successfully',
            'user_id' => $updated['user_id'],
            'is_available' => $updated['is_available'],
            'max_active_chats' => $updated['max_active_chats'],
            'active_human_chats' => $updated['active_human_chats'],
            'languages' => array_key_exists('languages', $updates) ? $updated['languages'] : null
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
} catch (\RuntimeException $e) {
    $code = (int) $e->getCode();
    http_response_code(in_array($code, [400, 403, 404, 409], true) ? $code : 400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log('Team availability error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to update team availability.'
    ]);
}

