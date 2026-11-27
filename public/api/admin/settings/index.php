<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Services\SystemSettingsService;
use InvalidArgumentException;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // =========================================================================
    // GET: Settings Snapshot, Effective Config Matrix, Registry, or Diagnostics
    // =========================================================================
    if ($method === 'GET') {
        $action = trim((string) ($_GET['action'] ?? ''));

        if ($action === 'diagnostics') {
            AdminAuth::requireSuperAdmin();
            echo json_encode([
                'success' => true,
                'diagnostics' => SystemSettingsService::getDiagnostics(),
            ]);
            exit;
        }

        if ($action === 'effective_config') {
            AdminAuth::requireSuperAdmin();
            echo json_encode([
                'success' => true,
                'effective_config' => SystemSettingsService::getEffectiveConfig(true),
            ]);
            exit;
        }

        if ($action === 'registry') {
            AdminAuth::requireSuperAdmin();
            echo json_encode([
                'success' => true,
                'registry' => SystemSettingsService::getRegistry(),
            ]);
            exit;
        }

        $snapshot = SystemSettingsService::getAdminSettingsSnapshot();
        echo json_encode([
            'success' => true,
            'grouped' => $snapshot['grouped'],
            'settings' => $snapshot['settings'],
        ]);
        exit;
    }

    // =========================================================================
    // POST: Validated Settings Update, Cache Invalidation, or Retention Dry-Run
    // =========================================================================
    if ($method === 'POST') {
        AdminAuth::requireSuperAdmin();
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }
        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $action = trim((string) ($input['action'] ?? ''));

        if ($action === 'invalidate_cache') {
            SystemSettingsService::invalidateCache();
            echo json_encode([
                'success' => true,
                'message' => 'Runtime settings cache invalidated successfully.',
            ]);
            exit;
        }

        if ($action === 'prune_retention_dry_run') {
            $report = SystemSettingsService::pruneRetention(true);
            echo json_encode([
                'success' => true,
                'report' => $report,
            ]);
            exit;
        }

        $settings = $input['settings'] ?? null;
        if (!is_array($settings)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Settings array required']);
            exit;
        }

        $defaultGroup = trim((string) ($input['group'] ?? 'general'));
        if ($defaultGroup === '') {
            $defaultGroup = 'general';
        }

        $result = SystemSettingsService::setMany($settings, AdminAuth::adminId(), [
            'group' => $defaultGroup,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'Admin Dashboard',
        ]);

        echo json_encode([
            'success' => true,
            'message' => 'System settings updated successfully',
            'updated_count' => count($result['updated_keys']),
            'updated_keys' => $result['updated_keys'],
            'skipped_keys' => $result['skipped_keys'],
        ]);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (\Throwable $e) {
    error_log('Admin settings error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to process system settings request.']);
}
