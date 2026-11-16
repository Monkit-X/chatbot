<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('channels.view');

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    $stmt = $pdo->prepare(
        'SELECT ci.id, ci.bot_id, ci.status, ci.credentials, ci.webhook_secret, ci.updated_at, b.name AS bot_name
         FROM channel_integrations ci
         INNER JOIN bots b ON b.id = ci.bot_id
         WHERE ci.organization_id = ? AND ci.channel_type = "whatsapp"
         LIMIT 1'
    );
    $stmt->execute([$organizationId]);
    $integration = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$integration) {
        echo json_encode([
            'success' => true,
            'configured' => false,
            'status' => 'setup_required',
            'message' => 'WhatsApp Cloud API is not connected yet.'
        ]);
        exit;
    }

    $creds = json_decode((string) $integration['credentials'], true) ?: [];
    $token = (string) ($creds['access_token'] ?? '');
    $isTokenMasked = !empty($token);

    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8080';
    $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $webhookUrl = "{$proto}://{$host}/api/channels/whatsapp/webhook.php";

    echo json_encode([
        'success' => true,
        'configured' => true,
        'status' => $integration['status'],
        'bot_id' => (int) $integration['bot_id'],
        'bot_name' => $integration['bot_name'],
        'phone_number_id' => $creds['phone_number_id'] ?? null,
        'has_token' => $isTokenMasked,
        'token_preview' => $isTokenMasked ? substr($token, 0, 4) . '••••••••' . substr($token, -4) : null,
        'webhook_url' => $webhookUrl,
        'verify_token' => $integration['webhook_secret'] ?: ($creds['verify_token'] ?? null),
        'updated_at' => $integration['updated_at']
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

