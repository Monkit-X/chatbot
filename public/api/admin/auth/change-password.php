<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Security\RateLimiter;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $adminId = AdminAuth::adminId();
    if ($adminId <= 0) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Unauthorized admin session']);
        exit;
    }

    $ip = RateLimiter::getClientIp();
    $rateLimitKey = 'admin_change_pw:' . $adminId . ':' . $ip;

    if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
        $retryAfter = max(1, RateLimiter::availableIn($rateLimitKey));
        http_response_code(429);
        header("Retry-After: {$retryAfter}");
        echo json_encode([
            'success' => false,
            'error' => "Too many attempts. Please try again in {$retryAfter} seconds."
        ]);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }

    AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $currentPassword = (string) ($input['current_password'] ?? '');
    $newPassword = (string) ($input['new_password'] ?? '');
    $confirmPassword = (string) ($input['confirm_password'] ?? '');

    if ($currentPassword === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Current password is required']);
        exit;
    }

    if (strlen($newPassword) < 8) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'New password must be at least 8 characters long']);
        exit;
    }

    if ($newPassword !== $confirmPassword) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'New password and confirmation do not match']);
        exit;
    }

    if ($newPassword === $currentPassword) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'New password must be different from current password']);
        exit;
    }

    $pdo = Database::getConnection();
    $stmt = $pdo->prepare('SELECT id, name, email, password_hash, status FROM admins WHERE id = ? LIMIT 1');
    $stmt->execute([$adminId]);
    $admin = $stmt->fetch();

    if (!$admin || $admin['status'] !== 'active') {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Admin account not found or inactive']);
        exit;
    }

    if (!password_verify($currentPassword, $admin['password_hash'])) {
        RateLimiter::hit($rateLimitKey, 900);
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Current password does not match']);
        exit;
    }

    RateLimiter::reset($rateLimitKey);

    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $updateStmt = $pdo->prepare('UPDATE admins SET password_hash = ?, session_version = session_version + 1, updated_at = NOW() WHERE id = ?');
    $updateStmt->execute([$newHash, $adminId]);

    $verStmt = $pdo->prepare('SELECT session_version FROM admins WHERE id = ? LIMIT 1');
    $verStmt->execute([$adminId]);
    $newVersion = (int) ($verStmt->fetchColumn() ?: 1);
    AdminAuth::refreshSessionVersion($newVersion);

    // Audit log
    $stmtAudit = $pdo->prepare('
        INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, user_agent, created_at)
        VALUES (NULL, NULL, "admin_change_password", "admin", ?, ?, ?, ?, NOW())
    ');
    $stmtAudit->execute([
        $adminId,
        json_encode(['admin_id' => $adminId, 'email' => $admin['email']]),
        $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        $_SERVER['HTTP_USER_AGENT'] ?? 'Admin Dashboard'
    ]);

    echo json_encode([
        'success' => true,
        'message' => 'Admin password changed successfully'
    ]);
} catch (\Throwable $e) {
    error_log('Admin change password error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to change administrator password.']);
}

