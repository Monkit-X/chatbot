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
            r.name AS role_name
         FROM organization_members om
         INNER JOIN users u
            ON u.id = om.user_id
         INNER JOIN roles r
            ON r.id = om.role_id
         WHERE om.organization_id = ?
           AND u.status = ?
         ORDER BY u.name ASC, u.id ASC'
    );

    $stmt->execute([
        $organizationId,
        'active'
    ]);

    $members =
        $stmt->fetchAll();

    foreach ($members as &$member) {

        $member['id'] =
            (int) $member['id'];

        $member['role_id'] =
            (int) $member['role_id'];
    }

    unset($member);

    echo json_encode([
        'success' => true,
        'members' => $members
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
