<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SettingsService;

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
    RateLimiter::enforce('profile_phone:' . $userId, 10, 300, false);

    $action = (string) ($input['action'] ?? 'update');
    if ($action === 'request_verification') {
        http_response_code(501);
        echo json_encode([
            'success' => false,
            'code' => 'SMS_PROVIDER_UNCONFIGURED',
            'sms_provider_configured' => false,
            'error' => 'Phone OTP verification requires a configured SMS provider.',
        ]);
        exit;
    }

    if (!array_key_exists('phone', $input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'phone field is required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $profile = SettingsService::updatePhone($pdo, $userId, $orgId, $input['phone'] !== null ? (string) $input['phone'] : null);

    echo json_encode([
        'success' => true,
        'message' => 'Phone number updated.',
        'sms_provider_configured' => false,
        'profile' => $profile,
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to update phone number.']);
}
