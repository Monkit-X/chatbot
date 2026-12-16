<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\Channels\Adapters\TelegramAdapter;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelWebhookEventService;
use App\Services\TelegramService;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'success' => false, 'error' => 'Method not allowed']);
    exit;
}

RateLimiter::enforce('tg_webhook:' . RateLimiter::getClientIp(), 120, 60, false);

// Step 1: Authenticate via X-Telegram-Bot-Api-Secret-Token BEFORE reading or parsing payload.
// Query-string tokens (?token=...) are never accepted so bot/webhook secrets never leak in URL logs.
$secretHeader = trim((string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''));
if ($secretHeader === '') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'success' => false, 'error' => 'Missing X-Telegram-Bot-Api-Secret-Token header']);
    exit;
}

try {
    $pdo = Database::getConnection();
    $integration = TelegramService::resolveIntegrationBySecretToken($pdo, $secretHeader);
    if (!$integration) {
        http_response_code(403);
        echo json_encode([
            'ok' => false,
            'success' => false,
            'error' => 'Invalid Telegram webhook secret token.',
        ]);
        exit;
    }

    // Step 2: Only after authentication passes, read and parse webhook JSON payload
    $raw = (string) file_get_contents('php://input');
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'success' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }

    $parsed = TelegramService::parseUpdate($payload);
    if (!$parsed || empty($parsed['text'])) {
        http_response_code(200);
        echo json_encode(['ok' => true]);
        exit;
    }

    $adapter = new TelegramAdapter();
    $normalizedMessages = $adapter->parseInbound($payload);
    if (empty($normalizedMessages)) {
        http_response_code(200);
        echo json_encode(['ok' => true]);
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
            'telegram',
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
            'channel_type' => 'telegram',
            'organization_id' => $orgId,
            'bot_id' => $botId,
            'channel_integration_id' => $integrationId,
            'webhook_event_id' => $eventRowId,
            'message' => $msg->toArray(),
        ];
        $dedupKey = 'tg:' . $orgId . ':' . $msg->providerEventId;

        $enqueue = ChannelQueueService::enqueue(
            $pdo,
            'telegram',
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
            'ok' => true,
            'success' => true,
            'status' => 'duplicate_ignored',
            'queued' => false,
        ]);
    } else {
        echo json_encode([
            'ok' => true,
            'success' => true,
            'status' => 'queued',
            'queued' => true,
            'job_uuid' => $queuedJobs[0] ?? null,
            'job_count' => count($queuedJobs),
        ]);
    }
} catch (Throwable $e) {
    error_log('Telegram webhook error: ' . get_class($e));
    http_response_code(500);
    echo json_encode(['ok' => false, 'success' => false, 'error' => 'Internal server error']);
}
