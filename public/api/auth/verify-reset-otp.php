<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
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
    $otpCode = trim((string) ($input['otp_code'] ?? ''));

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'A valid email address is required']);
        exit;
    }

    if (!preg_match('/^\d{6}$/', $otpCode)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Please enter a valid 6-digit OTP']);
        exit;
    }

    $ip = RateLimiter::getClientIp();
    $emailHash = hash('sha256', $email);
    RateLimiter::enforce("verify_reset_otp:{$ip}:{$emailHash}", 10, 300);

    $pdo = Database::getConnection();
    $pdo->beginTransaction();

    $stmtVerif = $pdo->prepare(
        'SELECT ev.id, ev.user_id, ev.email, ev.token, ev.attempts, ev.max_attempts,
                (ev.expires_at <= NOW()) AS is_expired
         FROM email_verifications ev
         INNER JOIN users u ON u.id = ev.user_id
         WHERE ev.email = ?
           AND ev.type = "password_reset"
           AND ev.used_at IS NULL
           AND ev.token IS NOT NULL
           AND u.status IN ("active", "invited")
         ORDER BY ev.id DESC
         LIMIT 1
         FOR UPDATE'
    );
    $stmtVerif->execute([$email]);
    $verif = $stmtVerif->fetch();

    if (!$verif) {
        $pdo->commit();

        // Uniform attempt counting for nonexistent/inactive OTPs to prevent account enumeration
        $missKey = "verify_reset_otp_miss:{$emailHash}";
        $hits = RateLimiter::hit($missKey, 300);
        $remaining = max(0, 3 - $hits);

        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => $remaining > 0
                ? "Invalid or expired OTP. {$remaining} attempt(s) remaining."
                : 'Maximum OTP verification attempts exceeded. Please request a new OTP.',
            'attempts_remaining' => $remaining
        ]);
        exit;
    }

    $verifId = (int) $verif['id'];

    // Check expiry (5 minutes)
    if (!empty($verif['is_expired'])) {
        $stmtExpire = $pdo->prepare('UPDATE email_verifications SET used_at = NOW(), token = NULL WHERE id = ?');
        $stmtExpire->execute([$verifId]);
        $pdo->commit();

        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'OTP has expired. Please request a new code.'
        ]);
        exit;
    }

    // Check max attempts (3 attempts)
    $currentAttempts = (int) $verif['attempts'];
    $maxAttempts = min(3, max(1, (int) $verif['max_attempts']));

    if ($currentAttempts >= $maxAttempts) {
        $stmtLock = $pdo->prepare('UPDATE email_verifications SET used_at = NOW(), token = NULL WHERE id = ?');
        $stmtLock->execute([$verifId]);
        $pdo->commit();

        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Maximum OTP verification attempts exceeded. Please request a new OTP.',
            'attempts_remaining' => 0
        ]);
        exit;
    }

    // Constant-time bcrypt verification against hashed OTP
    if (!password_verify($otpCode, (string) $verif['token'])) {
        $newAttempts = $currentAttempts + 1;
        $remaining = max(0, $maxAttempts - $newAttempts);

        if ($remaining === 0) {
            $stmtFailLock = $pdo->prepare(
                'UPDATE email_verifications SET attempts = ?, used_at = NOW(), token = NULL WHERE id = ?'
            );
            $stmtFailLock->execute([$newAttempts, $verifId]);
        } else {
            $stmtFailInc = $pdo->prepare('UPDATE email_verifications SET attempts = ? WHERE id = ?');
            $stmtFailInc->execute([$newAttempts, $verifId]);
        }

        $pdo->commit();

        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => $remaining > 0
                ? "Invalid OTP. {$remaining} attempt(s) remaining."
                : 'Maximum OTP verification attempts exceeded. Please request a new OTP.',
            'attempts_remaining' => $remaining
        ]);
        exit;
    }

    // Valid OTP! Mark used_at = NOW() immediately (single-use OTP; keep token non-null until password reset completes)
    $stmtMarkVerified = $pdo->prepare('UPDATE email_verifications SET used_at = NOW() WHERE id = ?');
    $stmtMarkVerified->execute([$verifId]);
    $pdo->commit();

    RateLimiter::reset("verify_reset_otp_miss:{$emailHash}");

    // Regenerate session ID to prevent session fixation and establish short-lived server-side verification state
    session_regenerate_id(true);
    $_SESSION['password_reset_verified'] = [
        'user_id' => (int) $verif['user_id'],
        'email' => (string) $verif['email'],
        'verification_id' => $verifId,
        'verified_at' => time(),
        'expires_at' => time() + 600 // 10 minutes to submit new password
    ];

    echo json_encode([
        'success' => true,
        'verified' => true,
        'message' => 'OTP verified. Please set your new password.'
    ]);
} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('verify-reset-otp error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An error occurred while verifying the OTP.'
    ]);
}
