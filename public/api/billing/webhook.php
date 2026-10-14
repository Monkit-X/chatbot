<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingService;

header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed. Only POST is supported.']);
        exit;
    }

    $rawBody = file_get_contents('php://input');
    if ($rawBody === false || trim($rawBody) === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Empty webhook payload.']);
        exit;
    }

    // Razorpay sends signature in X-Razorpay-Signature header
    $signatureHeader = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';

    $pdo = Database::getConnection();

    $result = BillingService::processWebhook($pdo, $rawBody, $signatureHeader);

    http_response_code($result['status'] ?? 200);
    echo json_encode($result);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Webhook processing failed: ' . $e->getMessage()
    ]);
}
