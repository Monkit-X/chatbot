<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\Channels\Adapters\GmailAdapter;
use App\Services\Channels\ChannelEmailMailboxService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelWebhookEventService;
use App\Services\Channels\GoogleEmailOAuthService;

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

RateLimiter::enforce('gm_webhook:' . RateLimiter::getClientIp(), 240, 60, false);

$rawBody = (string) file_get_contents('php://input');
$authHeader = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$expectedAudience = GoogleEmailOAuthService::resolvePubSubAudience($_SERVER['HTTP_HOST'] ?? null, $isHttps);

// 1. Fail-closed verification of Google Cloud Pub/Sub OIDC JWT BEFORE trusting body
$oidc = GoogleEmailOAuthService::verifyPubSubOidcJwt($authHeader, $expectedAudience);
if (empty($oidc['valid'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => (string) ($oidc['error'] ?? 'Unauthorized webhook request')]);
    exit;
}

$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
    exit;
}

$envelope = GmailAdapter::decodePubSubPushEnvelope($payload);
if (!$envelope) {
    http_response_code(200);
    echo json_encode(['success' => true, 'status' => 'ignored_malformed_envelope']);
    exit;
}

try {
    $pdo = Database::getConnection();
    // Resolve tenant + bot + integration strictly via verified mailbox email (never trust request query/params)
    $resolved = ChannelEmailMailboxService::findActiveByMailboxEmail($pdo, 'email_gmail', $envelope['email']);
    if (!$resolved) {
        // Acknowledge with 200 to prevent infinite Pub/Sub redelivery loops for unmapped/disconnected addresses
        http_response_code(200);
        echo json_encode(['success' => true, 'status' => 'unmapped_mailbox']);
        exit;
    }

    $integration = $resolved['integration'];
    $orgId = (int) $integration['organization_id'];
    $integrationId = (int) $integration['id'];
    $botId = (int) $integration['bot_id'];

    $eventId = $envelope['message_id'] !== ''
        ? ('pubsub_' . $envelope['message_id'])
        : ('hist_' . $envelope['email'] . '_' . $envelope['history_id']);

    $eventRec = ChannelWebhookEventService::recordOrIgnore(
        $pdo,
        $orgId,
        $integrationId,
        'email_gmail',
        $eventId,
        'pubsub_push',
        $rawBody
    );

    if (!empty($eventRec['duplicate'])) {
        http_response_code(200);
        echo json_encode(['success' => true, 'status' => 'duplicate_ignored', 'queued' => false]);
        exit;
    }

    $eventRowId = (int) $eventRec['event_row_id'];
    $dedupKey = 'gm_push:' . $orgId . ':' . $integrationId . ':' . ($envelope['history_id'] !== '' ? $envelope['history_id'] : $eventId);

    $enqueue = ChannelQueueService::enqueue(
        $pdo,
        'email_gmail',
        'email_sync_notification',
        [
            'channel_type' => 'email_gmail',
            'organization_id' => $orgId,
            'bot_id' => $botId,
            'channel_integration_id' => $integrationId,
            'webhook_event_id' => $eventRowId,
            'notification' => $envelope,
        ],
        $dedupKey,
        $orgId,
        $integrationId,
        $eventRowId
    );

    ChannelWebhookEventService::markQueued($pdo, $eventRowId, $orgId, $integrationId);
    if (!empty($enqueue['job_id'])) {
        ChannelQueueService::triggerWorkerAsync((int) $enqueue['job_id']);
    }

    http_response_code(200);
    echo json_encode([
        'success' => true,
        'status' => !empty($enqueue['duplicate']) ? 'duplicate_ignored' : 'queued',
        'queued' => empty($enqueue['duplicate']),
        'job_uuid' => $enqueue['job_uuid'] ?? null,
    ]);
} catch (\Throwable $e) {
    error_log('Gmail Pub/Sub webhook error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Temporary internal processing failure']);
}
