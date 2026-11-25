<?php

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

if (session_status() === PHP_SESSION_NONE) {
    session_cache_limiter('');
}

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

try {

    SaaSAuth::requireLogin();

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');

    $pdo = Database::getConnection();

    $stmt = $pdo->prepare(
        'SELECT
            u.id AS user_id,
            u.name,
            u.email,
            u.status AS user_status,
            om.organization_id,
            om.role_id,
            o.name AS organization_name,
            o.slug AS organization_slug,
            o.status AS organization_status,
            o.onboarding_completed,
            r.name AS role_name
         FROM users u
         INNER JOIN organization_members om
             ON om.user_id = u.id
         INNER JOIN organizations o
             ON o.id = om.organization_id
         INNER JOIN roles r
             ON r.id = om.role_id
         WHERE u.id = ?
           AND om.organization_id = ?
           AND om.role_id = ?
         LIMIT 1'
    );

    $stmt->execute([
        SaaSAuth::userId(),
        SaaSAuth::organizationId(),
        SaaSAuth::roleId()
    ]);

    $user = $stmt->fetch();

    if (
        !$user ||
        $user['user_status'] !== 'active' ||
        $user['organization_status'] !== 'active'
    ) {
        SaaSAuth::logout();

        http_response_code(401);

        echo json_encode([
            'success' => false,
            'authenticated' => false
        ]);

        exit;
    }

    $permissionStmt = $pdo->prepare(
        'SELECT p.permission_key
         FROM organization_members om
         INNER JOIN role_permissions rp
             ON rp.role_id = om.role_id
         INNER JOIN permissions p
             ON p.id = rp.permission_id
         WHERE om.user_id = ?
           AND om.organization_id = ?
           AND om.role_id = ?
         ORDER BY p.permission_key'
    );

    $permissionStmt->execute([
        (int) $user['user_id'],
        (int) $user['organization_id'],
        (int) $user['role_id']
    ]);

    $permissions = $permissionStmt->fetchAll(
        PDO::FETCH_COLUMN
    );

    echo json_encode([
        'success' => true,
        'authenticated' => true,
        'csrf_token' => SaaSAuth::csrfToken(),

        'user' => [
            'id' => (int) $user['user_id'],
            'name' => $user['name'],
            'email' => $user['email']
        ],

        'organization' => [
            'id' => (int) $user['organization_id'],
            'name' => $user['organization_name'],
            'slug' => $user['organization_slug'],
            'onboarding_completed' => (bool) ($user['onboarding_completed'] ?? false)
        ],

        'role' => [
            'id' => (int) $user['role_id'],
            'name' => $user['role_name']
        ],

        'permissions' => $permissions
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Internal server error'
    ]);
}
