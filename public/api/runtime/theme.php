<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\R2StorageService;
use App\Services\RuntimeThemeService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $pdo = Database::getConnection();

    $raw = $method === 'POST' ? file_get_contents('php://input') : '';
    $input = $raw ? json_decode($raw, true) : null;
    if (!is_array($input)) {
        $input = [];
    }

    $scope = trim((string) ($_GET['scope'] ?? $input['scope'] ?? ''));
    $hasAdminCookie = !empty($_COOKIE['monkitx_admin_session']);
    $isGlobal = ($scope === 'global') || ($scope === '' && $hasAdminCookie && AdminAuth::check());

    $organizationId = null;
    $adminId = null;
    $userId = null;

    if ($isGlobal) {
        if ($method === 'GET') {
            AdminAuth::requireLogin();
        } else {
            AdminAuth::requireSuperAdmin();
            AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
        }
        $adminId = AdminAuth::adminId();
    } else {
        SaaSAuth::requireLogin();
        $organizationId = SaaSAuth::organizationId();
        $userId = SaaSAuth::userId();
        if ($method === 'GET') {
            SaaSAuth::requirePermission('settings.view');
        } else {
            SaaSAuth::requireOperationalSubscription();
            SaaSAuth::requirePermission('settings.manage');
            SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
        }
    }

    if ($method === 'GET') {
        echo json_encode([
            'success' => true,
            'scope' => $isGlobal ? 'global' : 'organization',
            'r2' => R2StorageService::getDiagnostics(),
            'theme' => RuntimeThemeService::getTheme($pdo, $organizationId),
            'assets' => RuntimeThemeService::listAssets($pdo, $organizationId),
        ]);
        exit;
    }

    if ($method === 'POST') {
        $themePayload = is_array($input['theme'] ?? null) ? $input['theme'] : $input;
        $saved = RuntimeThemeService::saveTheme($pdo, $organizationId, $themePayload, $adminId, $userId);
        echo json_encode([
            'success' => true,
            'message' => 'Theme configuration saved and published.',
            'theme' => $saved,
            'bundle' => RuntimeThemeService::getRuntimeBundle($pdo, $organizationId),
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    $code = $e->getCode();
    http_response_code(in_array($code, [403, 404, 502, 503], true) ? $code : 500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to process theme configuration.']);
}
