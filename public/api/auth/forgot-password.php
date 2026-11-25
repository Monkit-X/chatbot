<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\MailService;
use App\Security\RateLimiter;

SaaSAuth::startSession();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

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

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'A valid email address is required']);
        exit;
    }

    $ip = RateLimiter::getClientIp();
    $emailHash = hash('sha256', $email);

    // 1. Uniform IP flood rate limit (10 requests per 15 minutes)
    $ipLimitKey = "forgot_pwd_ip:{$ip}";
    if (RateLimiter::tooManyAttempts($ipLimitKey, 10)) {
        $retryAfter = max(1, RateLimiter::availableIn($ipLimitKey));
        http_response_code(429);
        header("Retry-After: {$retryAfter}");
        echo json_encode([
            'success' => false,
            'error' => "Too many password reset requests. Please wait {$retryAfter} seconds.",
            'retry_after' => $retryAfter,
            'cooldown_seconds' => $retryAfter
        ]);
        exit;
    }

    // 2. Uniform per-email resend cooldown (60 seconds) — enforced before user lookup to avoid enumeration
    $cooldownKey = "forgot_pwd_cd:{$emailHash}";
    if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
        $retryAfter = max(1, RateLimiter::availableIn($cooldownKey));
        http_response_code(429);
        header("Retry-After: {$retryAfter}");
        echo json_encode([
            'success' => false,
            'error' => "Please wait {$retryAfter} seconds before requesting a new OTP.",
            'retry_after' => $retryAfter,
            'cooldown_seconds' => $retryAfter
        ]);
        exit;
    }

    // 3. Uniform per-email window limit (5 requests per 15 minutes)
    $emailLimitKey = "forgot_pwd_email:{$emailHash}";
    if (RateLimiter::tooManyAttempts($emailLimitKey, 5)) {
        $retryAfter = max(1, RateLimiter::availableIn($emailLimitKey));
        http_response_code(429);
        header("Retry-After: {$retryAfter}");
        echo json_encode([
            'success' => false,
            'error' => "Too many OTP requests for this email. Please wait {$retryAfter} seconds.",
            'retry_after' => $retryAfter,
            'cooldown_seconds' => $retryAfter
        ]);
        exit;
    }

    // Record uniform rate-limit hits
    RateLimiter::hit($ipLimitKey, 900);
    RateLimiter::hit($cooldownKey, 60);
    RateLimiter::hit($emailLimitKey, 900);

    // Clear any stale verification state in this browser session when initiating a new OTP flow
    unset($_SESSION['password_reset_verified']);

    $pdo = Database::getConnection();

    $stmtUser = $pdo->prepare('SELECT id, name, email, status FROM users WHERE email = ? LIMIT 1');
    $stmtUser->execute([$email]);
    $user = $stmtUser->fetch();

    if ($user && in_array($user['status'], ['active', 'invited'], true)) {
        $userId = (int) $user['id'];

        // Invalidate any previous unused password_reset OTPs for this user
        $stmtInvalidate = $pdo->prepare(
            'UPDATE email_verifications
             SET used_at = NOW(), token = NULL
             WHERE user_id = ? AND type = "password_reset" AND used_at IS NULL'
        );
        $stmtInvalidate->execute([$userId]);

        // Generate cryptographically secure 6-digit OTP and hash with per-OTP random bcrypt salt
        $otpCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
        $otpHash = password_hash($otpCode, PASSWORD_BCRYPT);

        $stmtInsert = $pdo->prepare(
            'INSERT INTO email_verifications (user_id, email, otp_code, token, type, attempts, max_attempts, resend_available_at, expires_at, created_at)
             VALUES (?, ?, NULL, ?, "password_reset", 0, 3, DATE_ADD(NOW(), INTERVAL 60 SECOND), DATE_ADD(NOW(), INTERVAL 5 MINUTE), NOW())'
        );
        $stmtInsert->execute([$userId, $email, $otpHash]);

        try {
            MailService::sendPasswordResetOtp($email, (string) $user['name'], $otpCode, 5);
        } catch (\Throwable $mailErr) {
            error_log('forgot-password OTP mail error: ' . $mailErr->getMessage());
        }
    }

    // Uniform non-enumerating response; never return OTP or token
    echo json_encode([
        'success' => true,
        'message' => 'If an account exists with this email, an OTP has been sent.',
        'cooldown_seconds' => 60,
        'expires_in_minutes' => 5
    ]);
} catch (\Throwable $e) {
    error_log('forgot-password error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An error occurred while processing your password reset request.'
    ]);
}
