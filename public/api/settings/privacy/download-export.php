<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SecurityPrivacyService;

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    $exportId = (int) ($_GET['id'] ?? 0);
    if ($exportId <= 0) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Valid export id is required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $userId = SaaSAuth::userId();
    $orgId = SaaSAuth::organizationId();
    $canManageOrgPrivacy = SaaSAuth::hasPermission('privacy.manage');

    $file = SecurityPrivacyService::getExportForDownload($pdo, $exportId, $userId, $orgId, $canManageOrgPrivacy);

    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file['download_name'] . '"');
    header('Content-Length: ' . (string) filesize($file['file_path']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    readfile($file['file_path']);
    exit;
} catch (InvalidArgumentException $e) {
    http_response_code(410);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (RuntimeException $e) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Failed to download export bundle.']);
}
