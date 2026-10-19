<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Services\TelegramService;

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw, true);

if (!is_array($payload)) {
    http_response_code(200);
    echo json_encode(['ok' => true]);
    exit;
}

$parsed = TelegramService::parseUpdate($payload);
if (!$parsed || empty($parsed['text'])) {
    http_response_code(200);
    echo json_encode(['ok' => true]);
    exit;
}

try {
    $tokenParam = isset($_GET['token']) ? trim((string) $_GET['token']) : null;
    $result = TelegramService::handleUpdate($parsed, $tokenParam);

    http_response_code(200);
    echo json_encode($result);
} catch (Throwable $e) {
    error_log('Telegram Webhook handler error: ' . $e->getMessage());
    http_response_code(200);
    echo json_encode(['ok' => true, 'error' => $e->getMessage()]);
}
