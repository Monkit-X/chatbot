<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\SettingsService;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();

    $pdo = Database::getConnection();
    $userId = SaaSAuth::userId();
    $organizationId = SaaSAuth::organizationId();

    $profile = SettingsService::getProfile($pdo, $userId, $organizationId);

    echo json_encode([
        'success' => true,
        'profile' => $profile
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
