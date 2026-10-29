<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Services\MailService;
use App\Security\RateLimiter;

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = Database::getConnection();

    // GET request: Validate token validity before showing form
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $rawToken = trim((string) ($_GET['token'] ?? ''));
        if ($rawToken === '' || strlen($rawToken) < 32) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid or missing password reset token']);
            exit;
        }

        $tokenHash = hash('sha256', $rawToken);
        $stmtCheck = $pdo->prepare(
            'SELECT ev.id, ev.expires_at, ev.used_at, u.email 
             FROM email_verifications ev
             LEFT JOIN users u ON u.id = ev.user_id
             WHERE ev.token = ? AND ev.type = "password_reset"
             LIMIT 1'
        );
        $stmtCheck->execute([$tokenHash]);
        $row = $stmtCheck->fetch();

        if (!$row || !empty($row['used_at'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'This password reset link has already been used.']);
            exit;
        }

        if (strtotime((string) $row['expires_at']) < time()) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'This password reset link has expired.']);
            exit;
        }

        echo json_encode([
            'success' => true,
            'valid' => true,
            'email' => $row['email']
        ]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }

    $rawToken = trim((string) ($input['token'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $confirmPassword = (string) ($input['confirm_password'] ?? '');

    if ($rawToken === '' || strlen($rawToken) < 32) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid or missing password reset token']);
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

    $tokenHash = hash('sha256', $rawToken);

    $stmt = $pdo->prepare(
        'SELECT ev.id, ev.user_id, ev.expires_at, ev.used_at, u.name, u.email 
         FROM email_verifications ev
         INNER JOIN users u ON u.id = ev.user_id
         WHERE ev.token = ? AND ev.type = "password_reset"
         LIMIT 1'
    );
    $stmt->execute([$tokenHash]);
    $resetRecord = $stmt->fetch();

    if (!$resetRecord || !empty($resetRecord['used_at'])) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'This reset link is invalid or has already been used. Please request a new link.'
        ]);
        exit;
    }

    if (strtotime((string) $resetRecord['expires_at']) < time()) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'This reset link has expired. Please request a new password reset.'
        ]);
        exit;
    }

    $userId = (int) $resetRecord['user_id'];
    $newHash = password_hash($password, PASSWORD_BCRYPT);

    $pdo->beginTransaction();

    // 1. Update user password
    $stmtUpdate = $pdo->prepare('UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?');
    $stmtUpdate->execute([$newHash, $userId]);

    // 2. Mark reset token as used (single-use guarantee)
    $stmtMarkUsed = $pdo->prepare('UPDATE email_verifications SET used_at = NOW() WHERE id = ?');
    $stmtMarkUsed->execute([(int) $resetRecord['id']]);

    $pdo->commit();

    // 3. Dispatch Security Alert Email
    $ip = RateLimiter::getClientIp();
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Web Browser';
    try {
        MailService::sendPasswordChangedAlert(
            $resetRecord['email'],
            $resetRecord['name'],
            $ip,
            $userAgent
        );
    } catch (\Throwable $e) {
        // Mail delivery failure should not revert password reset
    }

    echo json_encode([
        'success' => true,
        'message' => 'Your password has been reset successfully. You can now sign in with your new password.',
        'redirect' => '/login/'
    ]);
} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An error occurred while resetting your password: ' . $e->getMessage()
    ]);
}

