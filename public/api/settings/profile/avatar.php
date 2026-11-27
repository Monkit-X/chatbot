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
        $targetUserId = isset($_GET['user_id']) ? (int) $_GET['user_id'] : $userId;
        if ($targetUserId <= 0) {
            http_response_code(400);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Invalid user_id.']);
            exit;
        }

        if ($targetUserId !== $userId) {
            $stmtMember = $pdo->prepare('SELECT 1 FROM organization_members WHERE organization_id = ? AND user_id = ? LIMIT 1');
            $stmtMember->execute([$orgId, $targetUserId]);
            if (!$stmtMember->fetchColumn()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error' => 'Cross-tenant avatar access denied.']);
                exit;
            }
        }

        $fileInfo = SettingsService::getProfileAvatarFile($pdo, $targetUserId);
        if (!$fileInfo) {
            http_response_code(404);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Profile avatar not uploaded.']);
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

    if ($method === 'DELETE') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }
        SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));
        $profile = SettingsService::removeProfileAvatar($pdo, $userId, $orgId);
        echo json_encode([
            'success' => true,
            'message' => 'Profile avatar removed successfully.',
            'profile' => $profile,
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

    RateLimiter::enforce('profile_avatar:' . $userId, 15, 300, false);

    $action = is_array($jsonInput) ? (string) ($jsonInput['action'] ?? '') : (string) ($_POST['action'] ?? '');
    if ($action === 'remove') {
        $profile = SettingsService::removeProfileAvatar($pdo, $userId, $orgId);
        echo json_encode([
            'success' => true,
            'message' => 'Profile avatar removed successfully.',
            'profile' => $profile,
        ]);
        exit;
    }

    if (!isset($_FILES['avatar']) || !is_array($_FILES['avatar'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Avatar image file is required (field name: avatar).']);
        exit;
    }

    $profile = SettingsService::uploadProfileAvatar($pdo, $userId, $orgId, $_FILES['avatar']);
    echo json_encode([
        'success' => true,
        'message' => 'Profile avatar uploaded successfully.',
        'profile' => $profile,
    ]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Failed to process avatar request.']);
}
