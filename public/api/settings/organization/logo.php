<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\SettingsService;

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    SaaSAuth::requireLogin();
    $pdo = Database::getConnection();
    $orgId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();

    if ($method === 'GET') {
        SaaSAuth::requirePermission('dashboard.view');

        if (isset($_GET['organization_id']) && (int) $_GET['organization_id'] !== $orgId) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Cross-tenant organization logo access denied.']);
            exit;
        }

        $fileInfo = SettingsService::getOrganizationLogoFile($pdo, $orgId);
        if (!$fileInfo) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Workspace logo not configured.']);
            exit;
        }

        header('Content-Type: ' . $fileInfo['mime']);
        header('Content-Length: ' . (string) filesize($fileInfo['file_path']));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');
        readfile($fileInfo['file_path']);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('settings.manage');

    if ($method === 'DELETE') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
        $settings = SettingsService::removeOrganizationLogo($pdo, $orgId, $userId);
        echo json_encode([
            'success' => true,
            'message' => 'Workspace logo removed successfully.',
            'settings' => $settings,
        ]);
        exit;
    }

    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $raw = file_get_contents('php://input');
    $jsonInput = $raw ? json_decode($raw, true) : null;
    $csrfProvided = is_array($jsonInput)
        ? ($jsonInput['_csrf_token'] ?? ($jsonInput['csrf_token'] ?? null))
        : ($_POST['_csrf_token'] ?? ($_POST['csrf_token'] ?? null));
    SaaSAuth::requireCsrfToken(is_string($csrfProvided) ? $csrfProvided : null);

    RateLimiter::enforce('org_logo_upload:' . $orgId, 15, 300, false);

    $action = is_array($jsonInput) ? (string) ($jsonInput['action'] ?? '') : (string) ($_POST['action'] ?? '');
    if ($action === 'remove') {
        $settings = SettingsService::removeOrganizationLogo($pdo, $orgId, $userId);
        echo json_encode([
            'success' => true,
            'message' => 'Workspace logo removed successfully.',
            'settings' => $settings,
        ]);
        exit;
    }

    if (!isset($_FILES['logo']) || !is_array($_FILES['logo'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Logo image file is required (field name: logo).']);
        exit;
    }

    $settings = SettingsService::uploadOrganizationLogo($pdo, $orgId, $userId, $_FILES['logo']);
    echo json_encode([
        'success' => true,
        'message' => 'Workspace logo uploaded successfully.',
        'settings' => $settings,
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Failed to process workspace logo request.']);
}
