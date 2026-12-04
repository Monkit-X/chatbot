<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\R2StorageService;
use App\Services\RuntimeThemeService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $pdo = Database::getConnection();

    $raw = ($method === 'DELETE' || ($method === 'POST' && empty($_POST) && empty($_FILES)))
        ? file_get_contents('php://input')
        : '';
    $jsonInput = $raw ? json_decode($raw, true) : null;
    if (!is_array($jsonInput)) {
        $jsonInput = [];
    }

    $scope = trim((string) ($_GET['scope'] ?? $_POST['scope'] ?? $jsonInput['scope'] ?? ''));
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
            $csrf = $_POST['_csrf_token'] ?? $_POST['csrf_token'] ?? $jsonInput['_csrf_token'] ?? $jsonInput['csrf_token'] ?? null;
            AdminAuth::requireCsrfToken(is_string($csrf) ? $csrf : null);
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
            $csrf = $_POST['_csrf_token'] ?? $_POST['csrf_token'] ?? $jsonInput['_csrf_token'] ?? $jsonInput['csrf_token'] ?? null;
            SaaSAuth::requireCsrfToken(is_string($csrf) ? $csrf : null);
        }
    }

    if ($method === 'GET') {
        $assetType = trim((string) ($_GET['asset_type'] ?? ''));
        $assets = RuntimeThemeService::listAssets($pdo, $organizationId, $assetType !== '' ? $assetType : null);
        echo json_encode([
            'success' => true,
            'r2' => R2StorageService::getDiagnostics(),
            'assets' => $assets,
        ]);
        exit;
    }

    if ($method === 'POST') {
        $rateKey = $isGlobal ? 'runtime_asset_global' : ('runtime_asset_org:' . $organizationId);
        RateLimiter::enforce($rateKey, 30, 300, false);

        if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Asset file is required (field name: file).']);
            exit;
        }

        $assetType = trim((string) ($_POST['asset_type'] ?? 'theme_image'));
        $visibility = $isGlobal ? 'public' : trim((string) ($_POST['visibility'] ?? 'organization'));
        $replaceId = isset($_POST['replace_asset_id']) ? (int) $_POST['replace_asset_id'] : null;

        $asset = RuntimeThemeService::uploadAsset(
            $pdo,
            $organizationId,
            $assetType,
            $_FILES['file'],
            $adminId,
            $userId,
            $visibility,
            $replaceId
        );

        echo json_encode([
            'success' => true,
            'message' => 'Asset uploaded to Cloudflare R2 successfully.',
            'asset' => $asset,
        ]);
        exit;
    }

    if ($method === 'DELETE') {
        $assetId = (int) ($_GET['id'] ?? $jsonInput['id'] ?? 0);
        if ($assetId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid asset id is required.']);
            exit;
        }

        RuntimeThemeService::deleteAsset($pdo, $assetId, $organizationId, $isGlobal);
        echo json_encode([
            'success' => true,
            'message' => 'Asset deleted from Cloudflare R2 and database.',
            'id' => $assetId,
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
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'error_code' => $code === 503 ? 'R2_NOT_CONFIGURED' : null,
    ]);
} catch (Throwable $e) {
    error_log('[runtime/assets] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to process runtime asset request.']);
}
