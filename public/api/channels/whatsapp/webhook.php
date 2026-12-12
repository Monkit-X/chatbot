<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Config\Config;
use App\Database\Database;
use App\Security\CryptoService;
use App\Security\RateLimiter;
use App\Services\Channels\Adapters\WhatsAppAdapter;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelWebhookEventService;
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
    $phoneId = (string) ($parsed['phone_number_id'] ?? '');
    $integration = ChannelIntegrationService::findActiveByExternalAccount($pdo, 'whatsapp', $phoneId);

    $creds = $integration['credentials_decrypted'] ?? [];
    $webhookSecret = (string) ($integration['webhook_secret_decrypted'] ?? '');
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

        $adapter = new WhatsAppAdapter();
        if (!$adapter->verifyWebhookSignature(['x-hub-signature-256' => $sigHeader], $raw, $integration ?? [])) {
            http_response_code(403);
            echo json_encode(['error' => 'Invalid webhook signature']);
            exit;
        }
    }

    if (!$integration) {
        http_response_code(200);
        echo json_encode([
            'success' => false,
            'error' => 'No active chatbot mapped to this WhatsApp phone number ID.'
        ]);
        exit;
    }

    try {
        $adapter = new WhatsAppAdapter();
        $normalizedMessages = $adapter->parseInbound($payload);
        if (empty($normalizedMessages)) {
            http_response_code(200);
            echo json_encode(['status' => 'acknowledged']);
            exit;
        }

        $orgId = (int) $integration['organization_id'];
        $integrationId = (int) $integration['id'];
        $botId = (int) $integration['bot_id'];

        $queuedJobs = [];
        $duplicates = 0;

        foreach ($normalizedMessages as $msg) {
            $eventRecord = ChannelWebhookEventService::recordOrIgnore(
                $pdo,
                $orgId,
                $integrationId,
                'whatsapp',
                $msg->providerEventId,
                $msg->eventType,
                $raw
            );

            if (!empty($eventRecord['duplicate'])) {
                $duplicates++;
                continue;
            }

            $eventRowId = (int) $eventRecord['event_row_id'];
            $jobPayload = [
                'channel_type' => 'whatsapp',
                'organization_id' => $orgId,
                'bot_id' => $botId,
                'channel_integration_id' => $integrationId,
                'webhook_event_id' => $eventRowId,
                'message' => $msg->toArray(),
            ];
            $dedupKey = 'wa:' . $orgId . ':' . $msg->providerEventId;

            $enqueue = ChannelQueueService::enqueue(
                $pdo,
                'whatsapp',
                'inbound_message',
                $jobPayload,
                $dedupKey,
                $orgId,
                $integrationId,
                $eventRowId
            );

            ChannelWebhookEventService::markQueued($pdo, $eventRowId, $orgId, $integrationId);
            if (!empty($enqueue['job_id'])) {
                ChannelQueueService::triggerWorkerAsync((int) $enqueue['job_id']);
            }
            $queuedJobs[] = $enqueue['job_uuid'];
        }

        http_response_code(200);
        if (empty($queuedJobs) && $duplicates > 0) {
            echo json_encode([
                'success' => true,
                'status' => 'duplicate_ignored',
                'queued' => false
            ]);
        } else {
            echo json_encode([
                'success' => true,
                'status' => 'queued',
                'queued' => true,
                'job_uuid' => $queuedJobs[0] ?? null,
                'job_count' => count($queuedJobs)
            ]);
        }
    } catch (Throwable $e) {
        error_log('WhatsApp Webhook handler error: ' . $e->getMessage());
        http_response_code(200);
        echo json_encode(['status' => 'error', 'message' => 'Internal webhook processing error']);
    }
    exit;
}

http_response_code(405);
echo "Method not allowed";
