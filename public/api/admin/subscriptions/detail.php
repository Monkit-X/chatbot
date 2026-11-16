<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Services\AdminSubscriptionService;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $rawOrgId = $_GET['organization_id'] ?? ($_GET['id'] ?? '');
    if (!ctype_digit((string) $rawOrgId) || (int) $rawOrgId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid numeric organization_id is required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $detail = AdminSubscriptionService::getSubscriptionDetail($pdo, (int) $rawOrgId);

    if (!$detail) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Organization subscription record not found.']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'detail' => $detail
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to load subscription details.']);
}
