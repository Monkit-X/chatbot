<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\R2StorageService;
use App\Services\RuntimeThemeService;

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $assetId = (int) ($_GET['id'] ?? 0);
    if ($assetId <= 0) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Valid asset id is required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $asset = RuntimeThemeService::getAssetById($pdo, $assetId);
    if (!$asset) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Asset not found.']);
        exit;
    }

    // Access control: public/global assets are readable by all; organization-private assets require matching org or Admin
    if (($asset['visibility'] ?? 'organization') !== 'public' && $asset['organization_id'] !== null) {
        $isAdmin = !empty($_COOKIE['monkitx_admin_session']) && AdminAuth::check();
        if (!$isAdmin) {
            SaaSAuth::requireLogin();
            if (SaaSAuth::organizationId() !== (int) $asset['organization_id']) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error' => 'Cross-tenant asset access denied.']);
                exit;
            }
        }
    }

    $etag = '"' . $asset['sha256_hash'] . '"';
    $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($ifNoneMatch === $etag) {
        http_response_code(304);
        header('ETag: ' . $etag);
        exit;
    }

    $obj = R2StorageService::getObject((string) $asset['object_key']);
    $cacheControl = ($asset['visibility'] === 'public')
        ? 'public, max-age=3600, stale-while-revalidate=86400'
        : 'private, max-age=300';

    header('Content-Type: ' . $asset['mime_type']);
    header('Content-Length: ' . (string) $obj['content_length']);
    header('ETag: ' . $etag);
    header('Cache-Control: ' . $cacheControl);
    header('X-Content-Type-Options: nosniff');
    echo $obj['body'];
    exit;
} catch (RuntimeException $e) {
    $code = $e->getCode();
    http_response_code(in_array($code, [403, 404, 502, 503], true) ? $code : 500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Failed to retrieve runtime asset.']);
}
