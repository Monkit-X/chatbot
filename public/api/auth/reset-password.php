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

/**
 * Validate active server-side OTP-verified password reset session state.
 *
 * @return array{user_id:int,email:string,verification_id:int,verified_at:int,expires_at:int}|null
 */
function getActiveResetSession(): ?array
{
    $state = $_SESSION['password_reset_verified'] ?? null;
    if (!is_array($state)) {
        return null;
    }

    $userId = (int) ($state['user_id'] ?? 0);
    $email = (string) ($state['email'] ?? '');
    $verificationId = (int) ($state['verification_id'] ?? 0);
    $expiresAt = (int) ($state['expires_at'] ?? 0);

    if ($userId <= 0 || $email === '' || $verificationId <= 0 || $expiresAt < time()) {
        unset($_SESSION['password_reset_verified']);
        return null;
    }

    return [
        'user_id' => $userId,
        'email' => $email,
        'verification_id' => $verificationId,
        'verified_at' => (int) ($state['verified_at'] ?? 0),
        'expires_at' => $expiresAt,
    ];
}

try {
    $pdo = Database::getConnection();

    // GET request: Check server-side OTP verification state before exposing Set New Password UI
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $resetSession = getActiveResetSession();
        if (!$resetSession) {
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'valid' => false,
                'error' => 'OTP verification is required or has expired.'
            ]);
            exit;
        }

        $stmtCheck = $pdo->prepare(
            'SELECT ev.id
             FROM email_verifications ev
             INNER JOIN users u ON u.id = ev.user_id
             WHERE ev.id = ?
               AND ev.user_id = ?
               AND ev.email = ?
               AND ev.type = "password_reset"
               AND ev.used_at IS NOT NULL
               AND ev.token IS NOT NULL
               AND u.status IN ("active", "invited")
             LIMIT 1'
        );
        $stmtCheck->execute([
            $resetSession['verification_id'],
            $resetSession['user_id'],
            $resetSession['email']
        ]);

        if (!$stmtCheck->fetchColumn()) {
            unset($_SESSION['password_reset_verified']);
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'valid' => false,
                'error' => 'OTP verification session is invalid or has already been used.'
            ]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'valid' => true
        ]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    // Strict server-side authorization: password reset requires verified OTP session state
    $resetSession = getActiveResetSession();
    if (!$resetSession) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'OTP verification is required before resetting your password.'
        ]);
        exit;
    }

    $ip = RateLimiter::getClientIp();
    RateLimiter::enforce('reset_pwd:' . $ip . ':' . hash('sha256', $resetSession['email']), 10, 300);

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }

    $password = (string) ($input['password'] ?? '');
    $confirmPassword = (string) ($input['confirm_password'] ?? '');

    if ($password === '' || $confirmPassword === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'New password and confirmation are required']);
        exit;
    }

    if (strlen($password) < 8) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Password must be at least 8 characters long']);
        exit;
    }

    if (!preg_match('/[a-zA-Z]/', $password)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Password must contain at least one letter']);
        exit;
    }

    if (!preg_match('/[0-9]/', $password)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Password must contain at least one number']);
        exit;
    }

    if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Password must contain at least one special character']);
        exit;
    }

    if ($password !== $confirmPassword) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Passwords do not match']);
        exit;
    }

    $userId = $resetSession['user_id'];
    $verificationId = $resetSession['verification_id'];
    $newHash = password_hash($password, PASSWORD_BCRYPT);

    $pdo->beginTransaction();

    // 1. Lock and verify OTP verification record has not already been consumed by a reset
    $stmtLockVerif = $pdo->prepare(
        'SELECT ev.id, u.name, u.email, u.status
         FROM email_verifications ev
         INNER JOIN users u ON u.id = ev.user_id
         WHERE ev.id = ?
           AND ev.user_id = ?
           AND ev.email = ?
           AND ev.type = "password_reset"
           AND ev.used_at IS NOT NULL
           AND ev.token IS NOT NULL
           AND u.status IN ("active", "invited")
         LIMIT 1
         FOR UPDATE'
    );
    $stmtLockVerif->execute([$verificationId, $userId, $resetSession['email']]);
    $resetRecord = $stmtLockVerif->fetch();

    if (!$resetRecord) {
        $pdo->rollBack();
        unset($_SESSION['password_reset_verified']);
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Password reset session is invalid or has already been used. Please request a new OTP.'
        ]);
        exit;
    }

    // 2. Update user password hash and increment session_version to invalidate all existing sessions across devices
    $stmtUpdate = $pdo->prepare(
        'UPDATE users
         SET password_hash = ?,
             session_version = session_version + 1,
             updated_at = NOW()
         WHERE id = ?'
    );
    $stmtUpdate->execute([$newHash, $userId]);

    // 3. Burn token on this verification record and invalidate any other password_reset rows for user
    $stmtConsume = $pdo->prepare(
        'UPDATE email_verifications
         SET used_at = COALESCE(used_at, NOW()), token = NULL
         WHERE user_id = ? AND type = "password_reset"'
    );
    $stmtConsume->execute([$userId]);

    $pdo->commit();

    // 4. Destroy verification state and current browser session
    unset($_SESSION['password_reset_verified']);
    SaaSAuth::logout();

    // 5. Dispatch security alert email safely
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Web Browser';
    try {
        MailService::sendPasswordChangedAlert(
            (string) $resetRecord['email'],
            (string) $resetRecord['name'],
            $ip,
            $userAgent
        );
    } catch (\Throwable $mailErr) {
        error_log('reset-password alert email error: ' . $mailErr->getMessage());
    }

    echo json_encode([
        'success' => true,
        'message' => 'Password reset successfully. Please log in with your new password.',
        'redirect' => '/login/'
    ]);
} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('reset-password error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An error occurred while resetting your password.'
    ]);
}
