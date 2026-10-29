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

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'A valid email address is required']);
        exit;
    }

    $ip = RateLimiter::getClientIp();
    $rateLimitKey = "forgot_pwd:{$ip}";
    if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
        $retryAfter = max(1, RateLimiter::availableIn($rateLimitKey));
        http_response_code(429);
        echo json_encode([
            'success' => false,
            'error' => "Too many password reset requests. Please wait {$retryAfter} seconds.",
            'retry_after' => $retryAfter
        ]);
        exit;
    }

    RateLimiter::hit($rateLimitKey, 900);

    $pdo = Database::getConnection();

    $stmtUser = $pdo->prepare('SELECT id, name, email, status FROM users WHERE email = ? LIMIT 1');
    $stmtUser->execute([$email]);
    $user = $stmtUser->fetch();

    $mockTokenForTest = null;

    if ($user && in_array($user['status'], ['active', 'invited'], true)) {
        // Invalidate any existing unused reset tokens for this user
        $stmtInvalidate = $pdo->prepare(
            'UPDATE email_verifications SET used_at = NOW() 
             WHERE user_id = ? AND type = "password_reset" AND used_at IS NULL'
        );
        $stmtInvalidate->execute([(int) $user['id']]);

        // Generate raw token and hash for DB
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = date('Y-m-d H:i:s', time() + 3600); // 60 minutes expiry

        $stmtInsert = $pdo->prepare(
            'INSERT INTO email_verifications (user_id, email, token, type, attempts, max_attempts, expires_at, created_at)
             VALUES (?, ?, ?, "password_reset", 0, 1, ?, NOW())'
        );
        $stmtInsert->execute([(int) $user['id'], $email, $tokenHash, $expiresAt]);

        $appUrl = Config::get('APP_URL') ?: 'http://localhost:8080';
        $resetUrl = rtrim($appUrl, '/') . '/reset-password/?token=' . $rawToken;

        MailService::sendPasswordReset($email, $user['name'], $resetUrl, 60);

        if (Config::isLocal() && !Config::getBool('MAIL_ENABLED', false)) {
            $mockTokenForTest = $rawToken;
        }
    }

    $response = [
        'success' => true,
        'message' => 'If an account exists with this email address, a password reset link has been dispatched.'
    ];

    if ($mockTokenForTest !== null) {
        $response['mock_reset_token'] = $mockTokenForTest;
    }

    echo json_encode($response);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An error occurred while processing your password reset request'
    ]);
}

