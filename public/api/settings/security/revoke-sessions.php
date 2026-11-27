<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SettingsService;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
    RateLimiter::enforce('revoke_sessions:' . SaaSAuth::userId(), 5, 300, false);

    $pdo = Database::getConnection();
    $userId = SaaSAuth::userId();
    $organizationId = SaaSAuth::organizationId();
    $keepCurrent = (bool) ($input['keep_current'] ?? true);

    $newVersion = SettingsService::revokeAllSessions(
        $pdo,
        $userId,
        $organizationId,
        $keepCurrent,
        SaaSAuth::currentSessionIdHash()
    );

    if ($keepCurrent) {
        SaaSAuth::refreshSessionVersion($newVersion);
    } else {
        SaaSAuth::logout();
    }

    echo json_encode([
        'success' => true,
        'message' => $keepCurrent
            ? 'All other active sessions have been signed out.'
            : 'All active sessions have been signed out.',
        'session_version' => $newVersion,
        'logged_out' => !$keepCurrent
    ]);
} catch (Throwable $e) {
    error_log('Revoke sessions error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to revoke active sessions.']);
}
