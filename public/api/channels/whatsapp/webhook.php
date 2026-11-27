<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Config\Config;
use App\Database\Database;
use App\Security\CryptoService;
use App\Security\RateLimiter;
use App\Services\WhatsAppService;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// 1. Meta Webhook Verification (GET)
if ($method === 'GET') {
    $verifyToken = trim((string) ($_GET['hub_verify_token'] ?? ($_GET['hub.verify_token'] ?? '')));

    if ($verifyToken !== '') {
        $pdo = Database::getConnection();
        $stmt = $pdo->query(
            'SELECT credentials, webhook_secret FROM channel_integrations
             WHERE channel_type = "whatsapp"
               AND status = "active"'
        );
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $creds = json_decode((string) $row['credentials'], true) ?: [];
            $creds = CryptoService::decryptFields($creds, ['verify_token']);
            $secretPlain = (string) (CryptoService::decryptValue($row['webhook_secret'] ?? null) ?? '');
            $credsVerify = (string) ($creds['verify_token'] ?? '');

            if (($secretPlain !== '' && hash_equals($secretPlain, $verifyToken)) ||
                ($credsVerify !== '' && hash_equals($credsVerify, $verifyToken))) {
                $challenge = WhatsAppService::verifyWebhook($_GET, $verifyToken);
                if ($challenge !== null) {
                    header('Content-Type: text/plain');
                    http_response_code(200);
                    echo $challenge;
                    exit;
                }
            }
        }
    }

    http_response_code(403);
    echo "Verification failed";
    exit;
}

// 2. Meta Incoming Message Webhook (POST)
if ($method === 'POST') {
    RateLimiter::enforce('wa_webhook:' . RateLimiter::getClientIp(), 120, 60, false);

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
    $creds = CryptoService::decryptFields($creds, ['access_token', 'verify_token', 'app_secret']);
    $webhookSecret = $integrationWh ? (string) (CryptoService::decryptValue($integrationWh['webhook_secret'] ?? null) ?? '') : '';

    $appSecret = $webhookSecret !== ''
        ? $webhookSecret
        : (!empty($creds['app_secret']) ? (string) $creds['app_secret'] : (string) Config::get('WHATSAPP_APP_SECRET', ''));

    $sigHeader = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
    $isProd = Config::isProduction();
    $requireSig = $isProd || Config::getBool('WHATSAPP_REQUIRE_SIGNATURE', false);

    if ($appSecret !== '' || $sigHeader !== '' || $requireSig) {
        if ($sigHeader === '' || !str_starts_with($sigHeader, 'sha256=')) {
            http_response_code(401);
            echo json_encode(['error' => 'Missing or malformed X-Hub-Signature-256 header']);
            exit;
        }

        if ($appSecret === '') {
            http_response_code(403);
            echo json_encode(['error' => 'Invalid webhook signature or secret not configured']);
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
        echo json_encode(['status' => 'error', 'message' => 'Internal webhook processing error']);
    }
    exit;
}

http_response_code(405);
echo "Method not allowed";
