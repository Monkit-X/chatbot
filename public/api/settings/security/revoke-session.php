<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SecurityPrivacyService;

header('Content-Type: application/json; charset=utf-8');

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
    RateLimiter::enforce('revoke_single_session:' . $userId, 20, 300, false);

    $sessionId = (int) ($input['session_id'] ?? 0);
    $pdo = Database::getConnection();
    $result = SecurityPrivacyService::revokeSingleSession(
        $pdo,
        $userId,
        $orgId,
        $sessionId,
        SaaSAuth::currentSessionIdHash()
    );

    if (!empty($result['logged_out_current'])) {
        SaaSAuth::logout();
    }

    echo json_encode([
        'success' => true,
        'message' => 'Session revoked successfully.',
        'revoked_session_id' => $result['revoked_session_id'],
        'logged_out_current' => $result['logged_out_current'],
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to revoke session.']);
}
