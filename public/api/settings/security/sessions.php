<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SecurityPrivacyService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    $pdo = Database::getConnection();
    $userId = SaaSAuth::userId();
    $orgId = SaaSAuth::organizationId();
    $currentHash = SaaSAuth::currentSessionIdHash();

    $sessions = SecurityPrivacyService::getUserSessions($pdo, $userId, $orgId, $currentHash);

    echo json_encode([
        'success' => true,
        'sessions' => $sessions,
        'count' => count($sessions),
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load active sessions.']);
}
