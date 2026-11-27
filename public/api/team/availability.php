<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\AutomationEngine;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    $organizationId = SaaSAuth::organizationId();
    $db = Database::getConnection();

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        SaaSAuth::requirePermission('team.view');
        $members = AutomationEngine::getEligibleTeamMembers($organizationId);

        echo json_encode([
            'success' => true,
            'members' => $members
        ]);
        exit;
    }

    if ($method === 'POST') {
        SaaSAuth::requirePermission('team.manage');

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $userId = isset($input['user_id']) ? (int)$input['user_id'] : SaaSAuth::userId();
        $isAvailable = isset($input['is_available']) ? ((bool)$input['is_available'] ? 1 : 0) : 1;
        $languages = $input['languages'] ?? null;

        $updateParts = ['is_available = :is_available'];
        $params = [
            ':is_available' => $isAvailable,
            ':user_id' => $userId,
            ':org_id' => $organizationId
        ];

        if ($languages !== null) {
            $langList = is_array($languages) ? $languages : array_filter(array_map('trim', explode(',', (string)$languages)));
            $updateParts[] = 'languages = :languages';
            $params[':languages'] = json_encode(array_values(array_unique($langList)));
        }

        $sql = 'UPDATE organization_members SET ' . implode(', ', $updateParts) . ' WHERE user_id = :user_id AND organization_id = :org_id';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        echo json_encode([
            'success' => true,
            'message' => 'Team member availability updated successfully',
            'user_id' => $userId,
            'is_available' => (bool)$isAvailable,
            'languages' => $languages !== null ? (is_array($languages) ? $languages : explode(',', (string)$languages)) : null
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to update team availability: ' . $e->getMessage()
    ]);
}

