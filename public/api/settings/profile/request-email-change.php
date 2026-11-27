<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SettingsService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $userId = SaaSAuth::userId();
    $orgId = SaaSAuth::organizationId();
    RateLimiter::enforce('email_change_req:' . $userId, 5, 300, false);

    $newEmail = (string) ($input['new_email'] ?? '');
    $currentPassword = (string) ($input['current_password'] ?? '');

    $pdo = Database::getConnection();
    $result = SettingsService::requestEmailChange($pdo, $userId, $orgId, $newEmail, $currentPassword);

    echo json_encode([
        'success' => true,
        'message' => 'A 6-digit verification code has been issued to confirm your new email address.',
        'pending_email' => $result['pending_email'],
        'expires_in_minutes' => $result['expires_in_minutes'],
        'cooldown_seconds' => $result['cooldown_seconds'],
        'max_attempts' => $result['max_attempts'],
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to initiate email change verification.']);
}
