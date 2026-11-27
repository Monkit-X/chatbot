<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SystemSettingsService;

AdminAuth::startSession();

header('Content-Type: application/json');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }

    $email = trim(strtolower((string) ($input['email'] ?? '')));
    $password = (string) ($input['password'] ?? '');

    if ($email === '' || $password === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Email and password are required']);
        exit;
    }

    $ip = RateLimiter::getClientIp();
    $rateLimitKey = 'admin_login:' . $ip;
    $maxFailedLogins = RateLimiter::limitFor('max_failed_logins', 5);
    $lockoutSeconds = RateLimiter::limitFor('lockout_minutes', 5) * 60;

    if (RateLimiter::tooManyAttempts($rateLimitKey, $maxFailedLogins)) {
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
    $stmt = $pdo->prepare('SELECT id, name, email, role, password_hash, status FROM admins WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $admin = $stmt->fetch();

    if (!$admin || $admin['status'] !== 'active' || !password_verify($password, $admin['password_hash'])) {
        RateLimiter::hit($rateLimitKey, $lockoutSeconds);
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Invalid admin credentials or account inactive']);
        exit;
    }

    RateLimiter::reset($rateLimitKey);

    $role = (string) ($admin['role'] ?? 'sub_admin');

    // Set isolated AdminAuth session
    AdminAuth::login((int) $admin['id'], (string) $admin['name'], (string) $admin['email'], $role);

    echo json_encode([
        'success' => true,
        'message' => 'Admin authentication successful',
        'csrf_token' => AdminAuth::csrfToken(),
        'redirect' => '/admin/',
        'role' => $role,
        'is_super_admin' => ($role === 'super_admin'),
        'admin' => [
            'id' => (int) $admin['id'],
            'name' => $admin['name'],
            'email' => $admin['email'],
            'role' => $role,
            'is_super_admin' => ($role === 'super_admin')
        ]
    ]);
} catch (\Throwable $e) {
    error_log('Admin login error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Internal server error']);
}

