<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\MailService;
use App\Security\RateLimiter;

SaaSAuth::startSession();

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
    $otpCode = trim((string) ($input['otp_code'] ?? ''));
    $type = (string) ($input['type'] ?? 'signup_otp');

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'A valid email address is required']);
        exit;
    }

    if (!in_array($type, ['signup_otp', 'email_verify'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid verification type']);
        exit;
    }

    RateLimiter::enforce('verify_otp:' . RateLimiter::getClientIp() . ':' . sha1($email), 10, 300);

    if ($otpCode === '' || strlen($otpCode) < 4) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Please enter the complete 6-digit verification code']);
        exit;
    }

    $pdo = Database::getConnection();

    // Query active verification record (matching code first, fallback to latest)
    $stmtVerif = $pdo->prepare(
        'SELECT id, user_id, otp_code, attempts, max_attempts, expires_at 
         FROM email_verifications 
         WHERE email = ? AND type = ? AND used_at IS NULL AND otp_code = ? AND expires_at > NOW()
         ORDER BY id DESC LIMIT 1'
    );
    $stmtVerif->execute([$email, $type, $otpCode]);
    $verif = $stmtVerif->fetch();

    if (!$verif) {
        $stmtLatest = $pdo->prepare(
            'SELECT id, user_id, otp_code, attempts, max_attempts, expires_at 
             FROM email_verifications 
             WHERE email = ? AND type = ? AND used_at IS NULL 
             ORDER BY id DESC LIMIT 1'
        );
        $stmtLatest->execute([$email, $type]);
        $verif = $stmtLatest->fetch();
    }

    if (!$verif) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'No active verification code found for this email. Please request a new code.'
        ]);
        exit;
    }

    // Check expiry
    if (strtotime((string) $verif['expires_at']) < time()) {
        $stmtExpire = $pdo->prepare('UPDATE email_verifications SET used_at = NOW() WHERE id = ?');
        $stmtExpire->execute([(int) $verif['id']]);

        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Verification code has expired. Please request a new code.'
        ]);
        exit;
    }

    // Check attempt limits
    $currentAttempts = (int) $verif['attempts'];
    $maxAttempts = (int) $verif['max_attempts'];

    if ($currentAttempts >= $maxAttempts) {
        $stmtExpire = $pdo->prepare('UPDATE email_verifications SET used_at = NOW() WHERE id = ?');
        $stmtExpire->execute([(int) $verif['id']]);

        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Maximum verification attempts exceeded. Please request a new code.'
        ]);
        exit;
    }

    // Validate OTP code
    if (!hash_equals((string) $verif['otp_code'], $otpCode)) {
        $newAttempts = $currentAttempts + 1;
        $stmtUpdateAttempt = $pdo->prepare('UPDATE email_verifications SET attempts = ? WHERE id = ?');
        $stmtUpdateAttempt->execute([$newAttempts, (int) $verif['id']]);

        $remaining = max(0, $maxAttempts - $newAttempts);
        if ($remaining === 0) {
            $stmtExpire = $pdo->prepare('UPDATE email_verifications SET used_at = NOW() WHERE id = ?');
            $stmtExpire->execute([(int) $verif['id']]);
        }

        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => $remaining > 0
                ? "Invalid verification code. {$remaining} attempt(s) remaining."
                : 'Maximum verification attempts exceeded. Please request a new code.',
            'attempts_remaining' => $remaining
        ]);
        exit;
    }

    // Code is valid! Mark as used
    $stmtUsed = $pdo->prepare('UPDATE email_verifications SET used_at = NOW() WHERE id = ?');
    $stmtUsed->execute([(int) $verif['id']]);

    // Find and update user record
    $stmtUser = $pdo->prepare(
        'SELECT u.id, u.name, u.email, u.status AS user_status, u.email_verified_at, om.organization_id, om.role_id, o.name AS organization_name, o.status AS organization_status
         FROM users u
         LEFT JOIN organization_members om ON om.user_id = u.id
         LEFT JOIN organizations o ON o.id = om.organization_id
         WHERE u.email = ?
         LIMIT 1'
    );
    $stmtUser->execute([$email]);
    $user = $stmtUser->fetch();

    if ($user) {
        if (in_array(strtolower((string) ($user['user_status'] ?? '')), ['suspended', 'deleted'], true)
            || in_array(strtolower((string) ($user['organization_status'] ?? 'active')), ['suspended', 'deleted'], true)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'Your workspace account is suspended or inactive.'
            ]);
            exit;
        }

        $isFirstVerification = empty($user['email_verified_at']);

        $stmtVerifyUser = $pdo->prepare('UPDATE users SET email_verified_at = NOW(), status = "active" WHERE id = ?');
        $stmtVerifyUser->execute([(int) $user['id']]);

        // Establish SaaS session if organization exists
        if (!empty($user['organization_id'])) {
            SaaSAuth::login(
                (int) $user['id'],
                (int) $user['organization_id'],
                (int) ($user['role_id'] ?? 1)
            );
            SaaSAuth::recordLoginHistory(
                (int) $user['id'],
                (int) $user['organization_id'],
                $email,
                'success',
                'otp'
            );
        }

        // Send welcome email on first verification
        if ($isFirstVerification && !empty($user['organization_name'])) {
            try {
                MailService::sendWelcome($email, $user['name'], $user['organization_name']);
            } catch (\Throwable $e) {
                // Email failures must not break login flow
            }
        }
    }

    echo json_encode([
        'success' => true,
        'message' => 'Email verified successfully!',
        'redirect' => '/'
    ]);
} catch (\Throwable $e) {
    error_log('verify-otp error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An error occurred during verification.'
    ]);
}
