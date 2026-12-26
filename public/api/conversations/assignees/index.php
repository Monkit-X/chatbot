<?php

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json');

try {

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.manage');

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $pdo = Database::getConnection();

    $organizationId =
        SaaSAuth::organizationId();

    $stmt = $pdo->prepare(
        'SELECT
            u.id,
            u.name,
            u.email,
            om.role_id,
            r.name AS role_name,
            om.is_available,
            om.max_active_chats,
            (
                SELECT COUNT(*)
                FROM conversations c
                INNER JOIN bots b ON b.id = c.bot_id
                WHERE b.organization_id = om.organization_id
                  AND c.assigned_user_id = u.id
                  AND c.status = "human"
                  AND c.deleted_at IS NULL
            ) AS active_human_chats
         FROM organization_members om
         INNER JOIN users u
            ON u.id = om.user_id
         INNER JOIN roles r
            ON r.id = om.role_id
         WHERE om.organization_id = ?
           AND om.member_status = ?
           AND u.status = ?
           AND u.deleted_at IS NULL
           AND EXISTS (
               SELECT 1
               FROM role_permissions rp
               INNER JOIN permissions p ON p.id = rp.permission_id
               WHERE rp.role_id = om.role_id
                 AND p.permission_key = "conversations.manage"
           )
         ORDER BY u.name ASC, u.id ASC'
    );

    $stmt->execute([
        $organizationId,
        'active',
        'active'
    ]);

    $members =
        $stmt->fetchAll();

    foreach ($members as &$member) {

        $member['id'] =
            (int) $member['id'];

        $member['role_id'] =
            (int) $member['role_id'];

        $member['is_available'] =
            (bool) ((int) ($member['is_available'] ?? 1));

        $member['max_active_chats'] =
            $member['max_active_chats'] !== null ? max(0, (int) $member['max_active_chats']) : 10;

        $member['active_human_chats'] =
            (int) ($member['active_human_chats'] ?? 0);
    }

    unset($member);

    echo json_encode([
        'success' => true,
        'members' => $members
    ]);

} catch (Throwable $e) {
    error_log('Conversation assignees error: ' . $e->getMessage());
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to load assignees.'
    ]);
}
