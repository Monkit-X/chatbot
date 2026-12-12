<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Services\Channels\ChannelEmailMailboxService;
use App\Services\Channels\ChannelQueueService;
use App\Services\Channels\ChannelWebhookEventService;
use App\Services\Channels\MicrosoftEmailOAuthService;

// 1. Microsoft Graph Subscription Validation Handshake (must respond HTTP 200 text/plain in <10s)
if (isset($_GET['validationToken']) && trim((string) $_GET['validationToken']) !== '') {
    $rawToken = (string) $_GET['validationToken'];
    // Strip non-printable/HTML characters while preserving opaque base64/URL tokens safely
    $safeToken = preg_replace('/[^\x20-\x7E]/', '', str_replace(['<', '>'], '', $rawToken)) ?? '';
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    echo $safeToken;
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

RateLimiter::enforce('ms_webhook:' . RateLimiter::getClientIp(), 240, 60, false);

$rawBody = (string) file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload) || !isset($payload['value']) || !is_array($payload['value']) || empty($payload['value'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid or empty Graph notification payload']);
    exit;
}

try {
    $pdo = Database::getConnection();
    $queuedCount = 0;
    $duplicateCount = 0;
    $rejectedAuth = 0;
    $unknownSub = 0;
    $ignoredResource = 0;

    foreach ($payload['value'] as $item) {
        if (!is_array($item)) {
            $ignoredResource++;
            continue;
        }

        $subId = trim((string) ($item['subscriptionId'] ?? ''));
        if ($subId === '') {
            $unknownSub++;
            continue;
        }

        // Resolve tenant/mailbox strictly from stored active subscriptionId (never trust external org/bot params)
        $resolved = ChannelEmailMailboxService::findActiveBySubscriptionId($pdo, 'email_microsoft', $subId);
        if (!$resolved) {
            $unknownSub++;
            continue;
        }

        $integration = $resolved['integration'];
        $mailbox = $resolved['mailbox'];
        $orgId = (int) $integration['organization_id'];
        $integrationId = (int) $integration['id'];
        $botId = (int) $integration['bot_id'];

        $lifecycleEvent = trim((string) ($item['lifecycleEvent'] ?? ''));
        $isLifecycle = in_array(strtolower($lifecycleEvent), ['reauthorizationrequired', 'subscriptionremoved', 'missed'], true);

        // Reject expired subscriptions unless delivering a Graph recovery lifecycle notification
        $subExp = trim((string) ($mailbox['subscription_expires_at'] ?? ''));
        if (!$isLifecycle && $subExp !== '' && strtotime($subExp . ' UTC') <= (time() - 300)) {
            $unknownSub++;
            continue;
        }

        // Constant-time validation of clientState against stored SHA-256 hash
        $expectedHash = (string) ($mailbox['client_state_hash'] ?? '');
        $incomingClientState = (string) ($item['clientState'] ?? '');
        if (!MicrosoftEmailOAuthService::verifyClientStateHash($expectedHash, $incomingClientState)) {
            $rejectedAuth++;
            continue;
        }

        // Verify optional tenantId claim when mailbox has an Entra tenant_id bound
        $boundTid = trim((string) ($mailbox['tenant_id'] ?? ''));
        $notifTid = trim((string) ($item['tenantId'] ?? ''));
        if ($boundTid !== '' && $notifTid !== '' && !hash_equals(strtolower($boundTid), strtolower($notifTid))) {
            $rejectedAuth++;
            continue;
        }

        $resource = trim((string) ($item['resource'] ?? ''));
        $changeType = strtolower(trim((string) ($item['changeType'] ?? '')));
        if (!$isLifecycle) {
            $validMailResource = (bool) preg_match('~^(users/[^/]+/|me/)(mailfolders\([^)]+\)/)?messages(/|$)~i', $resource);
            if (!$validMailResource || $changeType === '') {
                $ignoredResource++;
                continue;
            }
        }

        $resourceId = trim((string) ($item['resourceData']['id'] ?? $resource));
        $eventSeed = $subId . '|' . ($isLifecycle ? 'lifecycle:' . strtolower($lifecycleEvent) : $changeType) . '|' . $resourceId;
        $eventId = 'ms_' . hash('sha256', $eventSeed);
        $eventType = $isLifecycle ? ('lifecycle_' . strtolower($lifecycleEvent)) : ('mail_' . $changeType);

        $eventRec = ChannelWebhookEventService::recordOrIgnore(
            $pdo,
            $orgId,
            $integrationId,
            'email_microsoft',
            $eventId,
            $eventType,
            $rawBody
        );

        if (!empty($eventRec['duplicate'])) {
            $duplicateCount++;
            continue;
        }

        $eventRowId = (int) $eventRec['event_row_id'];
        $dedupKey = 'ms_push:' . $orgId . ':' . $integrationId . ':' . hash('sha256', $eventSeed);

        $enqueue = ChannelQueueService::enqueue(
            $pdo,
            'email_microsoft',
            'email_sync_notification',
            [
                'channel_type' => 'email_microsoft',
                'organization_id' => $orgId,
                'bot_id' => $botId,
                'channel_integration_id' => $integrationId,
                'notification' => [
                    'subscription_id' => $subId,
                    'change_type' => $changeType,
                    'lifecycle_event' => $lifecycleEvent !== '' ? $lifecycleEvent : null,
                    'resource_id' => $resourceId,
                ],
            ],
            $dedupKey,
            $orgId,
            $integrationId,
            $eventRowId
        );

        if (!empty($enqueue['job_id'])) {
            ChannelQueueService::triggerWorkerAsync((int) $enqueue['job_id']);
            $queuedCount++;
        }
    }

    // Fail closed if any item failed clientState auth and nothing valid was accepted
    if ($rejectedAuth > 0 && $queuedCount === 0 && $duplicateCount === 0) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Invalid clientState or tenant verification failure']);
        exit;
    }

    // Fail closed on unknown/expired subscription notifications when nothing valid matched
    if ($unknownSub > 0 && $queuedCount === 0 && $duplicateCount === 0) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Unknown or expired Microsoft Graph subscription']);
        exit;
    }

    if ($queuedCount === 0 && $duplicateCount > 0) {
        http_response_code(200);
        echo json_encode(['success' => true, 'status' => 'duplicate_ignored', 'queued' => 0]);
        exit;
    }

    http_response_code(202);
    echo json_encode([
        'success' => true,
        'status' => $queuedCount > 0 ? 'queued' : 'ignored',
        'queued' => $queuedCount,
        'duplicates' => $duplicateCount,
    ]);
} catch (\Throwable $e) {
    error_log('Microsoft Graph webhook error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Internal webhook error']);
}
