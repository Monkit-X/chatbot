<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Config\Config;
use App\Database\Database;
use App\Services\MailService;
use App\Security\RateLimiter;

header('Content-Type: application/json; charset=utf-8');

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
    $type = (string) ($input['type'] ?? 'signup_otp');

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid email address is required']);
        exit;
    }

    if (!in_array($type, ['signup_otp', 'email_verify'], true)) {
        $type = 'signup_otp';
    }

    $ip = RateLimiter::getClientIp();
    $rateLimitKey = "send_otp:{$ip}:{$email}";
    if (RateLimiter::tooManyAttempts($rateLimitKey, 10)) {
        $retryAfter = max(1, RateLimiter::availableIn($rateLimitKey));
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'error' => "Too many OTP requests. Please wait {$retryAfter} seconds.",
            'retry_after' => $retryAfter
        ]);
        exit;
    }

    $pdo = Database::getConnection();

    // Check user record if user exists
    $stmtUser = $pdo->prepare('SELECT id, name, status, email_verified_at FROM users WHERE email = ? LIMIT 1');
    $stmtUser->execute([$email]);
    $user = $stmtUser->fetch();

    $userName = $user['name'] ?? 'User';
    $userId = $user ? (int) $user['id'] : null;

    // Check existing active verification code for cooldown
    $stmtActive = $pdo->prepare(
        'SELECT id, resend_available_at, expires_at, attempts, max_attempts 
         FROM email_verifications 
         WHERE email = ? AND type = ? AND used_at IS NULL AND expires_at > NOW()
         ORDER BY id DESC LIMIT 1'
    );
    $stmtActive->execute([$email, $type]);
    $existing = $stmtActive->fetch();

    if ($existing) {
        $resendAvailableAt = strtotime((string) $existing['resend_available_at']);
        $now = time();
        if ($resendAvailableAt && $resendAvailableAt > $now) {
            $waitSeconds = $resendAvailableAt - $now;
            http_response_code(429);
            echo json_encode([
                'success' => false,
                'error' => "Please wait {$waitSeconds} seconds before requesting a new code.",
                'cooldown_seconds' => $waitSeconds
            ]);
            exit;
        }

        // Mark previous active code as superseded
        $stmtInvalidate = $pdo->prepare('UPDATE email_verifications SET used_at = NOW() WHERE id = ?');
        $stmtInvalidate->execute([(int) $existing['id']]);
    }

    // Generate cryptographically secure 6-digit OTP
    $otpCode = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
    $expiresAt = date('Y-m-d H:i:s', time() + (15 * 60)); // 15 minutes
    $resendAvailableAt = date('Y-m-d H:i:s', time() + 60); // 60 seconds cooldown

    $stmtInsert = $pdo->prepare(
        'INSERT INTO email_verifications (user_id, email, otp_code, type, attempts, max_attempts, resend_available_at, expires_at, created_at)
         VALUES (?, ?, ?, ?, 0, 5, ?, ?, NOW())'
    );
    $stmtInsert->execute([$userId, $email, $otpCode, $type, $resendAvailableAt, $expiresAt]);

    RateLimiter::hit($rateLimitKey, 900);

    // Dispatch email
    $mailResult = MailService::sendSignupOtp($email, $userName, $otpCode, 15);
    if (empty($mailResult['success'])) {
        http_response_code(502);
        echo json_encode([
            'success' => false,
            'error' => 'Unable to send the verification email. Please try again later.',
            'email_sent' => false
        ]);
        exit;
    }

    $response = [
        'success' => true,
        'message' => 'Verification code sent to your email address.',
        'email' => $email,
        'email_sent' => true,
        'cooldown_seconds' => 60,
        'expires_in_minutes' => 15
    ];

    // For test / non-production environment with SMTP disabled, include mock_otp for automated testing
    if (Config::isLocal() && !Config::getBool('MAIL_ENABLED', false)) {
        $response['mock_otp'] = $otpCode;
    }

    echo json_encode($response);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An error occurred while dispatching verification code: ' . $e->getMessage()
    ]);
}

