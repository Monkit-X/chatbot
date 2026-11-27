<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Config\Config;
use App\Database\Database;
use App\Services\MailService;
use App\Services\SystemSettingsService;
use App\Security\RateLimiter;

SaaSAuth::startSession();

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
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

    $ip = RateLimiter::getClientIp();
    $rateLimitKey = 'auth_login:' . $ip;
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

    $stmt = $pdo->prepare(
        'SELECT
            u.id AS user_id,
            u.name,
            u.email,
            u.password_hash,
            u.status AS user_status,
            u.email_verified_at,
            om.organization_id,
            om.role_id,
            om.member_status,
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
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (
        !$user ||
        $user['user_status'] !== 'active' ||
        ($user['member_status'] ?? 'active') !== 'active' ||
        $user['organization_status'] !== 'active' ||
        !password_verify($password, $user['password_hash'])
    ) {
        RateLimiter::hit($rateLimitKey, $lockoutSeconds);
        SaaSAuth::recordLoginHistory(
            $user ? (int) $user['user_id'] : null,
            $user ? (int) $user['organization_id'] : null,
            $email,
            'failed',
            'password',
            !$user ? 'account_not_found' : (($user['user_status'] !== 'active' || $user['organization_status'] !== 'active') ? 'inactive_status' : 'invalid_password')
        );
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid email or password'
        ]);
        exit;
    }

    // Check email verification requirement
    $verificationRequired = SystemSettingsService::getBoolean('require_email_verify', Config::getBool('MAIL_VERIFICATION_REQUIRED', true));
    if ($verificationRequired && empty($user['email_verified_at'])) {
        // Look for existing active OTP code or generate fresh
        $stmtActive = $pdo->prepare(
            'SELECT id, otp_code, expires_at 
             FROM email_verifications 
             WHERE user_id = ? AND type = "signup_otp" AND used_at IS NULL AND expires_at > NOW() 
             ORDER BY id DESC LIMIT 1'
        );
        $stmtActive->execute([(int) $user['user_id']]);
        $activeVerif = $stmtActive->fetch();

        if ($activeVerif) {
            $otpCode = (string) $activeVerif['otp_code'];
        } else {
            $otpCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $expiresAt = date('Y-m-d H:i:s', time() + (15 * 60));
            $resendAvailableAt = date('Y-m-d H:i:s', time() + 60);

            $stmtVerif = $pdo->prepare(
                'INSERT INTO email_verifications (user_id, email, otp_code, type, attempts, max_attempts, resend_available_at, expires_at, created_at)
                 VALUES (?, ?, ?, "signup_otp", 0, 5, ?, ?, NOW())'
            );
            $stmtVerif->execute([(int) $user['user_id'], $email, $otpCode, $resendAvailableAt, $expiresAt]);
        }

        try {
            MailService::sendSignupOtp($email, $user['name'], $otpCode, 15);
        } catch (\Throwable $e) {
            // Keep going
        }

        http_response_code(403);
        $resp = [
            'success' => false,
            'unverified' => true,
            'email' => $email,
            'error' => 'Email verification is required before you can access your workspace. A verification code has been dispatched to your email.'
        ];

        if (Config::isLocal() && !Config::getBool('MAIL_ENABLED', false)) {
            $resp['mock_otp'] = $otpCode;
        }

        echo json_encode($resp);
        exit;
    }

    RateLimiter::reset($rateLimitKey);

    $remember = !empty($input['remember']);

    SaaSAuth::login(
        (int) $user['user_id'],
        (int) $user['organization_id'],
        (int) $user['role_id'],
        $remember
    );
    SaaSAuth::recordLoginHistory(
        (int) $user['user_id'],
        (int) $user['organization_id'],
        $email,
        'success',
        'password'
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
        'redirect' => '/',
        'csrf_token' => SaaSAuth::csrfToken(),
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
} catch (\Throwable $e) {
    error_log('Login error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Internal server error'
    ]);
}
