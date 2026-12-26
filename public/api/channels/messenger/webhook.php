<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Config\Config;
use App\Database\Database;
use App\Security\CryptoService;
use App\Security\RateLimiter;
use App\Services\Channels\Adapters\MessengerAdapter;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelWebhookEventService;
use App\Services\Channels\MetaOAuthService;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// 1. Meta Webhook Verification (GET)
if ($method === 'GET') {
    $mode = trim((string) ($_GET['hub_mode'] ?? ($_GET['hub.mode'] ?? '')));
    $verifyToken = trim((string) ($_GET['hub_verify_token'] ?? ($_GET['hub.verify_token'] ?? '')));
    $challenge = (string) ($_GET['hub_challenge'] ?? ($_GET['hub.challenge'] ?? ''));

    if ($mode === 'subscribe' && $verifyToken !== '') {
        $envToken = trim((string) Config::get('META_WEBHOOK_VERIFY_TOKEN', ''));
        if ($envToken !== '' && hash_equals($envToken, $verifyToken)) {
            MetaOAuthService::recordAppWebhookChallengeVerified('messenger');
            header('Content-Type: text/plain');
            http_response_code(200);
            echo $challenge;
            exit;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->query(
            'SELECT credentials, webhook_secret
             FROM channel_integrations
             WHERE channel_type = "messenger" AND status = "active"'
        );
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $creds = json_decode((string) ($row['credentials'] ?? '{}'), true) ?: [];
            $creds = CryptoService::decryptFields($creds, ['verify_token', 'app_secret']);
            $storedVerify = (string) ($creds['verify_token'] ?? '');
            $secretPlain = (string) (CryptoService::decryptValue($row['webhook_secret'] ?? null) ?? '');

            if (($storedVerify !== '' && hash_equals($storedVerify, $verifyToken))
                || ($secretPlain !== '' && hash_equals($secretPlain, $verifyToken))) {
                MetaOAuthService::recordAppWebhookChallengeVerified('messenger');
                header('Content-Type: text/plain');
                http_response_code(200);
                echo $challenge;
                exit;
            }
        }
    }

    http_response_code(403);
    echo 'Verification failed';
    exit;
}

// 2. Meta Facebook Messenger Inbound Webhook (POST)
if ($method === 'POST') {
    RateLimiter::enforce('fb_webhook:' . RateLimiter::getClientIp(), 120, 60, false);

    $raw = (string) file_get_contents('php://input');
    $sigHeader = (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');

    header('Content-Type: application/json; charset=utf-8');

    // Enforce X-Hub-Signature-256 header presence/format fail-closed BEFORE parsing payload
    if ($sigHeader === '' || !str_starts_with($sigHeader, 'sha256=')) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Missing or malformed X-Hub-Signature-256 header']);
        exit;
    }

    // Validate raw body signature strictly before acknowledging ANY POST payload (including malformed JSON / non-page)
    $adapter = new MessengerAdapter();
    $envSecret = trim((string) Config::get('META_APP_SECRET', ''));
    if ($envSecret !== '') {
        if (!$adapter->verifyWebhookSignature(['x-hub-signature-256' => $sigHeader], $raw, [])) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Invalid webhook signature']);
            exit;
        }
    }

    $payload = json_decode($raw, true);
    if (!is_array($payload) || ($payload['object'] ?? '') !== 'page') {
        if ($envSecret === '') {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Invalid webhook signature or App Secret not configured']);
            exit;
        }
        http_response_code(200);
        echo json_encode(['success' => true, 'status' => 'ignored']);
        exit;
    }

    $pdo = Database::getConnection();
    $parsedEvents = $adapter->parseInbound($payload);

    $firstPageId = '';
    if (!empty($parsedEvents)) {
        $firstPageId = $parsedEvents[0]->externalAccountId;
    } elseif (!empty($payload['entry'][0]['id'])) {
        $firstPageId = trim((string) $payload['entry'][0]['id']);
    }

    $integration = $firstPageId !== ''
        ? ChannelIntegrationService::findActiveByExternalAccount($pdo, 'messenger', $firstPageId)
        : null;

    if ($envSecret === '' && !$adapter->verifyWebhookSignature(['x-hub-signature-256' => $sigHeader], $raw, $integration ?? [])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid webhook signature']);
        exit;
    }

    // Process Messenger delivery confirmation events strictly under verified Page tenant
    $deliveryConfirmations = MessengerAdapter::parseDeliveryConfirmations($payload);
    if (!empty($deliveryConfirmations)) {
        $pageCache = $firstPageId !== '' && $integration ? [$firstPageId => $integration] : [];
        $updatedDelivered = 0;
        foreach ($deliveryConfirmations as $conf) {
            $pId = $conf['page_id'];
            if (!array_key_exists($pId, $pageCache)) {
                $pageCache[$pId] = ChannelIntegrationService::findActiveByExternalAccount($pdo, 'messenger', $pId);
            }
            $acct = $pageCache[$pId];
            if (!$acct) {
                continue;
            }
            foreach ($conf['mids'] as $mid) {
                if (ChannelPipelineService::recordExternalDeliveryStatus(
                    $pdo,
                    (int) $acct['organization_id'],
                    'messenger',
                    $mid,
                    'delivered',
                    null
                )) {
                    $updatedDelivered++;
                }
            }
        }
        if (empty($parsedEvents)) {
            http_response_code(200);
            echo json_encode([
                'success' => true,
                'status' => 'delivery_confirmed',
                'updated' => $updatedDelivered,
            ]);
            exit;
        }
    }

    if (empty($parsedEvents)) {
        http_response_code(200);
        echo json_encode(['success' => true, 'status' => 'acknowledged']);
        exit;
    }

    try {
        $queuedJobs = [];
        $duplicates = 0;
        $echoIgnored = 0;
        $unsupportedIgnored = 0;

        foreach ($parsedEvents as $msg) {
            if ($msg->isEcho) {
                $echoIgnored++;
                continue;
            }

            // Never trust tenant/bot IDs from payload; resolve strictly via verified Facebook Page ID
            $msgIntegration = ($msg->externalAccountId === $firstPageId && $integration)
                ? $integration
                : ChannelIntegrationService::findActiveByExternalAccount($pdo, 'messenger', $msg->externalAccountId);

            if (!$msgIntegration) {
                continue;
            }

            $orgId = (int) $msgIntegration['organization_id'];
            $integrationId = (int) $msgIntegration['id'];
            $botId = (int) $msgIntegration['bot_id'];

            $eventRecord = ChannelWebhookEventService::recordOrIgnore(
                $pdo,
                $orgId,
                $integrationId,
                'messenger',
                $msg->providerEventId,
                $msg->eventType,
                $raw
            );

            if (!empty($eventRecord['duplicate'])) {
                $duplicates++;
                continue;
            }

            $eventRowId = (int) $eventRecord['event_row_id'];

            if ($msg->text === '') {
                ChannelWebhookEventService::markIgnored(
                    $pdo,
                    $eventRowId,
                    'Unsupported non-text Messenger message (' . ($msg->metadata['unsupported_type'] ?? 'media') . ')'
                );
                $unsupportedIgnored++;
                continue;
            }

            $jobPayload = [
                'channel_type' => 'messenger',
                'organization_id' => $orgId,
                'bot_id' => $botId,
                'channel_integration_id' => $integrationId,
                'webhook_event_id' => $eventRowId,
                'message' => $msg->toArray(),
            ];
            $dedupKey = 'fb:' . $orgId . ':' . $msg->providerEventId;

            $enqueue = ChannelQueueService::enqueue(
                $pdo,
                'messenger',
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
        if (!empty($queuedJobs)) {
            echo json_encode([
                'success' => true,
                'status' => 'queued',
                'queued' => true,
                'job_uuid' => $queuedJobs[0],
                'job_count' => count($queuedJobs),
            ]);
        } elseif ($duplicates > 0) {
            echo json_encode(['success' => true, 'status' => 'duplicate_ignored', 'queued' => false]);
        } elseif ($echoIgnored > 0) {
            echo json_encode(['success' => true, 'status' => 'echo_ignored', 'queued' => false]);
        } elseif ($unsupportedIgnored > 0) {
            echo json_encode(['success' => true, 'status' => 'unsupported_ignored', 'queued' => false]);
        } elseif (!$integration) {
            echo json_encode(['success' => false, 'status' => 'unmapped_account', 'error' => 'No active chatbot mapped to this Facebook Page ID.']);
        } else {
            echo json_encode(['success' => true, 'status' => 'acknowledged', 'queued' => false]);
        }
    } catch (Throwable $e) {
        error_log('Messenger webhook error: ' . $e->getMessage());
        http_response_code(200);
        echo json_encode(['success' => false, 'status' => 'error', 'error' => 'Internal webhook processing error']);
    }
    exit;
}

http_response_code(405);
echo 'Method not allowed';
