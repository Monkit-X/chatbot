<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Security\CryptoService;
use App\Services\TelegramService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('channels.view');

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare(
        'SELECT ci.id, ci.bot_id, ci.status, ci.credentials, ci.updated_at, b.name AS bot_name
         FROM channel_integrations ci
         INNER JOIN bots b ON b.id = ci.bot_id
         WHERE ci.organization_id = ? AND ci.channel_type = "telegram"
         LIMIT 1'
    );
    $stmt->execute([$organizationId]);
    $integration = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$integration) {
        echo json_encode([
            'success' => true,
            'configured' => false,
            'status' => 'setup_required',
            'message' => 'Telegram Bot is not connected yet.'
        ]);
        exit;
    }

    $creds = json_decode((string) $integration['credentials'], true) ?: [];
    $creds = CryptoService::decryptFields($creds, ['bot_token', 'secret_token', 'verify_token']);
    $token = (string) ($creds['bot_token'] ?? '');
    $isTokenMasked = !empty($token);

    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8080';
    $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $webhookUrl = "{$proto}://{$host}/api/channels/telegram/webhook.php";

    // Validate bot token
    $botInfo = $isTokenMasked ? TelegramService::getMe($token) : null;
    $webhookInfo = $isTokenMasked ? TelegramService::getWebhookInfo($token) : null;

    echo json_encode([
        'success' => true,
        'configured' => true,
        'status' => $integration['status'],
        'bot_id' => (int) $integration['bot_id'],
        'bot_name' => $integration['bot_name'],
        'has_token' => $isTokenMasked,
        'token_preview' => $isTokenMasked ? CryptoService::maskSecret($token, 4, 4) : null,
        'webhook_url' => $webhookUrl,
        'telegram_bot' => $botInfo['result'] ?? null,
        'webhook_status' => $webhookInfo['result'] ?? null,
        'updated_at' => $integration['updated_at']
    ]);

} catch (Throwable $e) {
    error_log('Telegram status error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load Telegram status.']);
}

