<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Security\RateLimiter;
use App\Services\TelegramService;

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

RateLimiter::enforce('tg_webhook:' . RateLimiter::getClientIp(), 120, 60, false);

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
    $tokenParam = trim((string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ($_GET['token'] ?? '')));
    if ($tokenParam === '') {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Secret token or bot token is required']);
        exit;
    }

    $result = TelegramService::handleUpdate($parsed, $tokenParam);
    if (!empty($result['error'])) {
        http_response_code(403);
        echo json_encode($result);
        exit;
    }

    http_response_code(200);
    echo json_encode($result);
} catch (Throwable $e) {
    error_log('Telegram Webhook handler error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Internal server error']);
}
