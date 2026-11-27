<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\NotificationPreferenceService;
use App\Services\SettingsService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    $pdo = Database::getConnection();
    $userId = SaaSAuth::userId();
    $orgId = SaaSAuth::organizationId();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $prefs = NotificationPreferenceService::getPreferences($pdo, $userId, $orgId);
        $orgSettings = SettingsService::getOrganizationSettings($pdo, $orgId);
        echo json_encode([
            'success' => true,
            'preferences' => $prefs,
            'organization_defaults' => $orgSettings['notification_preferences'] ?? [],
        ]);
        exit;
    }

    if (!in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
    RateLimiter::enforce('notif_prefs:' . $userId, 30, 300, false);

    $scope = strtolower(trim((string) ($input['scope'] ?? 'user')));
    if ($scope === 'organization') {
        SaaSAuth::requireOperationalSubscription();
        SaaSAuth::requirePermission('settings.manage');
        $orgPrefs = SettingsService::updateNotificationPreferences($pdo, $orgId, $userId, $input);
        echo json_encode([
            'success' => true,
            'scope' => 'organization',
            'message' => 'Organization notification preferences updated.',
            'organization_defaults' => $orgPrefs,
        ]);
        exit;
    }

    $prefs = NotificationPreferenceService::updatePreferences($pdo, $userId, $orgId, $input);
    echo json_encode([
        'success' => true,
        'scope' => 'user',
        'message' => 'Notification preferences saved.',
        'preferences' => $prefs,
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to handle notification preferences.']);
}
