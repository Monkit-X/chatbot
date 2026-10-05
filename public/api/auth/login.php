<?php

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

SaaSAuth::startSession();

header('Content-Type: application/json');

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $input = json_decode(
        file_get_contents('php://input'),
        true
    );

    if (!is_array($input)) {
        $input = [];
    }

    $email = trim(
        strtolower($input['email'] ?? '')
    );

    $password = (string) (
        $input['password'] ?? ''
    );

    if ($email === '' || $password === '') {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Email and password are required'
        ]);

        exit;
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid email or password'
        ]);

        exit;
    }

    $pdo = Database::getConnection();

    $stmt = $pdo->prepare(
        'SELECT
            u.id AS user_id,
            u.name,
            u.email,
            u.password_hash,
            u.status AS user_status,
            om.organization_id,
            om.role_id,
            o.name AS organization_name,
            o.slug AS organization_slug,
            o.status AS organization_status,
            r.name AS role_name
         FROM users u
         INNER JOIN organization_members om
             ON om.user_id = u.id
         INNER JOIN organizations o
             ON o.id = om.organization_id
         INNER JOIN roles r
             ON r.id = om.role_id
         WHERE u.email = ?
         LIMIT 1'
    );

    $stmt->execute([
        $email
    ]);

    $user = $stmt->fetch();

    if (
        !$user ||
        $user['user_status'] !== 'active' ||
        $user['organization_status'] !== 'active' ||
        !password_verify(
            $password,
            $user['password_hash']
        )
    ) {
        http_response_code(401);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid email or password'
        ]);

        exit;
    }

    SaaSAuth::login(
        (int) $user['user_id'],
        (int) $user['organization_id'],
        (int) $user['role_id']
    );

    $update = $pdo->prepare(
        'UPDATE users
         SET last_login_at = CURRENT_TIMESTAMP
         WHERE id = ?'
    );

    $update->execute([
        (int) $user['user_id']
    ]);

    echo json_encode([
        'success' => true,
        'message' => 'Login successful',
        'user' => [
            'id' => (int) $user['user_id'],
            'name' => $user['name'],
            'email' => $user['email']
        ],
        'organization' => [
            'id' => (int) $user['organization_id'],
            'name' => $user['organization_name'],
            'slug' => $user['organization_slug']
        ],
        'role' => [
            'id' => (int) $user['role_id'],
            'name' => $user['role_name']
        ]
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Internal server error'
    ]);
}
