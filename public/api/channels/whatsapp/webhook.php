<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Config\Config;
use App\Database\Database;
use App\Security\CryptoService;
use App\Security\RateLimiter;
use App\Services\Channels\Adapters\WhatsAppAdapter;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelPipelineService;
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

            if (($credsVerify !== '' && hash_equals($credsVerify, $verifyToken)) ||
                ($credsVerify === '' && $secretPlain !== '' && hash_equals($secretPlain, $verifyToken))) {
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

    header('Content-Type: application/json; charset=utf-8');

    // Step 1: Read raw body and reject empty payloads immediately
    $raw = (string) file_get_contents('php://input');
    if (trim($raw) === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Empty webhook payload']);
        exit;
    }

    // Step 2: Read signature header & validate basic prefix before resolving secret/parsing
    $sigHeader = trim((string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''));
    if ($sigHeader === '' || !str_starts_with($sigHeader, 'sha256=') || strlen($sigHeader) <= 7) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Missing or malformed X-Hub-Signature-256 header']);
        exit;
    }

    // Step 3: Resolve authoritative App Secret (META_APP_SECRET -> WHATSAPP_APP_SECRET; never verify_token)
    // and verify raw-body HMAC-SHA256 strictly BEFORE parsing any JSON payload.
    $secretInfo = WhatsAppAdapter::resolveAppSecret([]);
    if (!empty($secretInfo['ambiguous']) || empty($secretInfo['secret'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid webhook signature or App Secret not configured']);
        exit;
    }

    $adapter = new WhatsAppAdapter();
    if (!$adapter->verifyWebhookSignature(['x-hub-signature-256' => $sigHeader], $raw, [])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid webhook signature']);
        exit;
    }

    // Step 4: Only after verified HMAC, parse & validate JSON payload
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }

    if (isset($payload['object']) && $payload['object'] !== 'whatsapp_business_account') {
        http_response_code(200);
        echo json_encode(['success' => true, 'status' => 'ignored']);
        exit;
    }

    $pdo = Database::getConnection();

    // Process WhatsApp delivery status receipts (sent / delivered / read / failed) strictly per verified account
    $statusUpdates = WhatsAppAdapter::parseStatusUpdates($payload);
    if (!empty($statusUpdates) && empty($adapter->parseInbound($payload))) {
        $updatedStatuses = 0;
        $accountCache = [];
        foreach ($statusUpdates as $st) {
            $pid = $st['phone_number_id'];
            if (!array_key_exists($pid, $accountCache)) {
                $accountCache[$pid] = ChannelIntegrationService::findActiveByExternalAccount($pdo, 'whatsapp', $pid);
            }
            $acct = $accountCache[$pid];
            if (!$acct) {
                continue;
            }
            if (ChannelPipelineService::recordExternalDeliveryStatus(
                $pdo,
                (int) $acct['organization_id'],
                'whatsapp',
                $st['external_message_id'],
                $st['delivery_status'],
                $st['error']
            )) {
                $updatedStatuses++;
            }
        }
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'status' => 'delivery_status_processed',
            'updated' => $updatedStatuses,
        ]);
        exit;
    }

    $normalizedMessages = $adapter->parseInbound($payload);
    if (empty($normalizedMessages)) {
        // Non-text notifications
        http_response_code(200);
        echo json_encode(['success' => true, 'status' => 'acknowledged']);
        exit;
    }

    // Step 5: Resolve active WhatsApp integration strictly via verified payload account ID
    $phoneId = (string) ($normalizedMessages[0]->externalAccountId ?? '');
    $integration = $phoneId !== ''
        ? ChannelIntegrationService::findActiveByExternalAccount($pdo, 'whatsapp', $phoneId)
        : null;

    if (!$integration) {
        http_response_code(200);
        echo json_encode([
            'success' => false,
            'error' => 'No active chatbot mapped to this WhatsApp phone number ID.'
        ]);
        exit;
    }

    try {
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
