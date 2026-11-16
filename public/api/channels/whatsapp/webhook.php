<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Database\Database;
use App\Services\WhatsAppService;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// 1. Meta Webhook Verification (GET)
if ($method === 'GET') {
    $verifyToken = $_GET['hub_verify_token'] ?? ($_GET['hub.verify_token'] ?? '');

    // Check if token matches any active WhatsApp integration
    $pdo = Database::getConnection();
    $stmt = $pdo->prepare(
        'SELECT id FROM channel_integrations
         WHERE channel_type = "whatsapp"
           AND status = "active"
           AND (webhook_secret = ? OR JSON_UNQUOTE(JSON_EXTRACT(credentials, "$.verify_token")) = ?)
         LIMIT 1'
    );
    $stmt->execute([(string) $verifyToken, (string) $verifyToken]);
    $matched = (bool) $stmt->fetchColumn();

    if ($matched && !empty($verifyToken)) {
        $challenge = WhatsAppService::verifyWebhook($_GET, (string) $verifyToken);
        if ($challenge !== null) {
            header('Content-Type: text/plain');
            http_response_code(200);
            echo $challenge;
            exit;
        }
    }

    http_response_code(403);
    echo "Verification failed";
    exit;
}

// 2. Meta Incoming Message Webhook (POST)
if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $payload = json_decode($raw, true);

    header('Content-Type: application/json');

    if (!is_array($payload)) {
        http_response_code(200);
        echo json_encode(['status' => 'ignored']);
        exit;
    }

    $parsed = WhatsAppService::parseIncoming($payload);
    if (!$parsed || empty($parsed['text'])) {
        // Status updates (delivered, read, etc.)
        http_response_code(200);
        echo json_encode(['status' => 'acknowledged']);
        exit;
    }

    // Validate Meta X-Hub-Signature-256 HMAC
    $pdo = Database::getConnection();
    $phoneId = $parsed['phone_number_id'] ?? '';
    $stmtWh = $pdo->prepare(
        'SELECT webhook_secret, credentials FROM channel_integrations
         WHERE channel_type = "whatsapp" AND status = "active"
           AND JSON_UNQUOTE(JSON_EXTRACT(credentials, "$.phone_number_id")) = ?
         LIMIT 1'
    );
    $stmtWh->execute([$phoneId]);
    $integrationWh = $stmtWh->fetch();

    $creds = $integrationWh ? (json_decode((string) $integrationWh['credentials'], true) ?: []) : [];
    $appSecret = !empty($integrationWh['webhook_secret'])
        ? (string) $integrationWh['webhook_secret']
        : (!empty($creds['app_secret']) ? (string) $creds['app_secret'] : (getenv('WHATSAPP_APP_SECRET') ?: ''));

    $sigHeader = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
    $isProd = (getenv('APP_ENV') === 'production');

    if ($appSecret !== '' || $sigHeader !== '' || $isProd) {
        if ($sigHeader === '' || !str_starts_with($sigHeader, 'sha256=')) {
            http_response_code(401);
            echo json_encode(['error' => 'Missing or malformed X-Hub-Signature-256 header']);
            exit;
        }

        $signature = substr($sigHeader, 7);
        $expected = hash_hmac('sha256', $raw, $appSecret);
        if (!hash_equals($expected, $signature)) {
            http_response_code(403);
            echo json_encode(['error' => 'Invalid webhook signature']);
            exit;
        }
    }

    try {
        $result = WhatsAppService::handleMessage($parsed);
        http_response_code(200);
        echo json_encode($result);
    } catch (Throwable $e) {
        error_log('WhatsApp Webhook handler error: ' . $e->getMessage());
        http_response_code(200);
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

http_response_code(405);
echo "Method not allowed";
