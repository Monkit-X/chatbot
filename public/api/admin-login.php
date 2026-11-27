<?php

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Auth/AdminAuth.php';
require_once __DIR__ . '/../../app/Database/Database.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SystemSettingsService;

AdminAuth::startSession();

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

    $rateLimitKey = 'admin_login:' . RateLimiter::getClientIp();
    $maxFailed = RateLimiter::limitFor('max_failed_logins', 5);
    $lockoutSec = RateLimiter::limitFor('lockout_minutes', 5) * 60;
    if (RateLimiter::tooManyAttempts($rateLimitKey, $maxFailed)) {
        $retryAfter = max(1, RateLimiter::availableIn($rateLimitKey));
        http_response_code(429);
        header("Retry-After: {$retryAfter}");
        echo json_encode([
            'success' => false,
            'error' => "Too many failed login attempts. Please try again in {$retryAfter} seconds.",
            'retry_after' => $retryAfter
        ]);
        exit;
    }

    $pdo = Database::getConnection();

    $stmt = $pdo->prepare(
        'SELECT
            id,
            name,
            email,
            role,
            password_hash,
            status
         FROM admins
         WHERE email = ?
         LIMIT 1'
    );

    $stmt->execute([
        $email
    ]);

    $admin = $stmt->fetch();

    if (
        !$admin ||
        $admin['status'] !== 'active' ||
        !password_verify(
            $password,
            $admin['password_hash']
        )
    ) {
        RateLimiter::hit($rateLimitKey, $lockoutSec);
        http_response_code(401);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid email or password'
        ]);

        exit;
    }

    RateLimiter::reset($rateLimitKey);

    $role = (string) ($admin['role'] ?? 'sub_admin');
    AdminAuth::login((int) $admin['id'], (string) $admin['name'], (string) $admin['email'], $role);

    echo json_encode([
        'success' => true,
        'message' => 'Login successful',
        'csrf_token' => AdminAuth::csrfToken(),
        'admin' => [
            'id' => (int) $admin['id'],
            'name' => $admin['name'],
            'email' => $admin['email'],
            'role' => $role
        ]
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Internal server error'
    ]);
}
