<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Services\AdminBillingService;

AdminAuth::requireSuperAdmin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $rawId = $_GET['id'] ?? '';
    if (!ctype_digit((string) $rawId) || (int) $rawId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid numeric payment ID is required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $detail = AdminBillingService::getPaymentDetail($pdo, (int) $rawId);

    if (!$detail) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Payment record not found.']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'payment' => $detail
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to load payment details.']);
}
