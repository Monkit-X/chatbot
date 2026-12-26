<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\Channels\ChannelErrorSanitizer;
use App\Services\Channels\ChannelPipelineService;
use App\Services\Channels\ChannelQueueService;
use App\Services\SettingsService;
use App\Services\SubscriptionEntitlementService;
use App\Services\WebhookService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.manage');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $conversationId = isset($input['conversation_id']) ? (int) $input['conversation_id'] : 0;
    $content = trim((string) ($input['message'] ?? $input['content'] ?? ''));

    if ($conversationId <= 0 || $content === '') {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Valid conversation_id and non-empty message are required'
        ]);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();

    // Enforce human handover entitlement
    SubscriptionEntitlementService::enforceFeatureAccess($pdo, $organizationId, 'human_handover');

    $pdo->beginTransaction();

    // Verify conversation belongs to this organization and lock row atomically
    $stmt = $pdo->prepare(
        'SELECT c.id, c.bot_id, c.channel, c.channel_integration_id, c.external_chat_id,
                c.external_thread_id, c.subject, c.window_expires_at, c.channel_metadata,
                c.status, c.assigned_user_id, b.name as bot_name
         FROM conversations c
         INNER JOIN bots b ON b.id = c.bot_id
         WHERE c.id = ? AND b.organization_id = ? AND c.deleted_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );
    $stmt->execute([$conversationId, $organizationId]);
    $convo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$convo) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Conversation not found'
        ]);
        exit;
    }

    $previousStatus = (string) ($convo['status'] ?? 'open');
    $convoChannel = strtolower(trim((string) ($convo['channel'] ?? 'website')));
    $initialDeliveryStatus = ($convoChannel === '' || $convoChannel === 'website') ? 'sent' : 'pending';

    // Insert agent message inside the transaction
    $msgStmt = $pdo->prepare(
        'INSERT INTO messages (conversation_id, role, content, delivery_status, author_user_id, is_human)
         VALUES (?, "agent", ?, ?, ?, 1)'
    );
    $msgStmt->execute([$conversationId, $content, $initialDeliveryStatus, $userId]);
    $messageId = (int) $pdo->lastInsertId();

    // Transition open/resolved conversation to human mode and clear resolved metadata atomically
    $newStatus = 'human';
    $assignee = 0;
    $existingAssignee = !empty($convo['assigned_user_id']) ? (int) $convo['assigned_user_id'] : 0;
    if ($existingAssignee > 0) {
        $memStmt = $pdo->prepare(
            'SELECT u.id
             FROM organization_members om
             INNER JOIN users u ON u.id = om.user_id
             WHERE om.organization_id = ?
               AND om.user_id = ?
               AND om.member_status = "active"
               AND u.status = "active"
               AND u.deleted_at IS NULL
             LIMIT 1'
        );
        $memStmt->execute([$organizationId, $existingAssignee]);
        if ($memStmt->fetchColumn()) {
            $assignee = $existingAssignee;
        }
    }
    if ($assignee <= 0) {
        $assignee = $userId;
    }

    $updStmt = $pdo->prepare(
        'UPDATE conversations
         SET status = ?,
             assigned_user_id = ?,
             is_read = 1,
             first_response_at = COALESCE(first_response_at, CURRENT_TIMESTAMP),
             human_handover_at = COALESCE(human_handover_at, CURRENT_TIMESTAMP),
             human_handover_by = COALESCE(human_handover_by, ?),
             resolved_at = NULL,
             resolved_by = NULL,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ? AND deleted_at IS NULL'
    );
    $updStmt->execute([$newStatus, $assignee, $userId, $conversationId]);
    if ($updStmt->rowCount() !== 1) {
        throw new \RuntimeException('Conversation update failed.');
    }

    $pdo->commit();

    if ($previousStatus !== 'human') {
        SettingsService::logAudit($pdo, $organizationId, $userId, 'conversation.handover', 'conversation', $conversationId, [
            'conversation_id' => $conversationId,
            'bot_id' => (int) ($convo['bot_id'] ?? 0),
            'previous_status' => $previousStatus,
            'assigned_user_id' => $assignee,
            'unassigned_fallback' => false,
            'source' => 'agent_reply',
        ]);
    }

    // Channel-specific outbound delivery through shared ChannelPipelineService (post-commit)
    $channel = $convo['channel'] ?? 'website';
    $dispatchResult = ChannelPipelineService::dispatchOutboundReply(
        $pdo,
        $organizationId,
        $convo,
        $content,
        $messageId,
        true
    );
    $deliveredExternal = !empty($dispatchResult['delivered']);
    $isExternalChannel = ($convoChannel !== '' && $convoChannel !== 'website');
    $deliveryStatus = $isExternalChannel
        ? (string) ($dispatchResult['delivery_status'] ?? ($deliveredExternal ? 'sent' : 'failed'))
        : 'sent';
    $deliveryError = !$deliveredExternal && !empty($dispatchResult['error'])
        ? ChannelErrorSanitizer::sanitize((string) $dispatchResult['error'], [], 500)
        : null;
    $externalMessageId = !empty($dispatchResult['external_message_id'])
        ? (string) $dispatchResult['external_message_id']
        : null;
    $isRetryable = $isExternalChannel && !$deliveredExternal && !empty($dispatchResult['retryable']);
    $queuedRetry = false;
    $retryJobId = null;

    if ($isRetryable) {
        $enqueue = ChannelQueueService::enqueue(
            $pdo,
            $convoChannel,
            'outbound_delivery',
            [
                'channel_type' => $convoChannel,
                'organization_id' => $organizationId,
                'bot_id' => (int) ($convo['bot_id'] ?? 0),
                'channel_integration_id' => !empty($convo['channel_integration_id']) ? (int) $convo['channel_integration_id'] : null,
                'conversation_id' => $conversationId,
                'message_id' => $messageId,
                'text' => $content,
                'is_human' => true,
            ],
            'out_retry:' . $messageId,
            $organizationId,
            !empty($convo['channel_integration_id']) ? (int) $convo['channel_integration_id'] : null,
            null,
            3,
            null,
            max(5, (int) ($dispatchResult['retry_after'] ?? 15))
        );
        if (!empty($enqueue['enqueued']) || !empty($enqueue['duplicate'])) {
            $queuedRetry = true;
            $retryJobId = !empty($enqueue['job_id']) ? (int) $enqueue['job_id'] : null;
            $deliveryStatus = 'retrying';
            $pdo->prepare(
                'UPDATE messages
                 SET delivery_status = "retrying"
                 WHERE id = ? AND delivery_status <> "delivered"'
            )->execute([$messageId]);
            if (!empty($enqueue['job_id']) && !empty($enqueue['enqueued'])) {
                ChannelQueueService::triggerWorkerAsync((int) $enqueue['job_id']);
            }
        }
    }

    // Dispatch webhook for message.sent
    WebhookService::dispatch('message.sent', [
        'message_id' => $messageId,
        'conversation_id' => $conversationId,
        'channel' => $channel,
        'role' => 'agent',
        'content' => $content,
        'is_human' => true,
        'author_user_id' => $userId,
        'delivered_external' => $deliveredExternal,
        'delivery_status' => $deliveryStatus,
        'created_at' => gmdate('Y-m-d\TH:i:s\Z')
    ], $organizationId);

    // Fetch author details
    $uStmt = $pdo->prepare('SELECT name FROM users WHERE id = ? LIMIT 1');
    $uStmt->execute([$userId]);
    $authorName = (string) $uStmt->fetchColumn() ?: 'Support Agent';

    echo json_encode([
        'success' => true,
        'delivery_status' => $deliveryStatus,
        'delivery_error' => $deliveryError,
        'external_message_id' => $externalMessageId,
        'delivered_external' => $deliveredExternal,
        'retryable' => $isRetryable,
        'queued_retry' => $queuedRetry,
        'retry_job_id' => $retryJobId,
        'message' => [
            'id' => $messageId,
            'conversation_id' => $conversationId,
            'channel' => $channel,
            'role' => 'agent',
            'content' => $content,
            'author_user_id' => $userId,
            'author_name' => $authorName,
            'is_human' => true,
            'delivered_external' => $deliveredExternal,
            'delivery_status' => $deliveryStatus,
            'delivery_error' => $deliveryError,
            'external_message_id' => $externalMessageId,
            'retryable' => $isRetryable,
            'queued_retry' => $queuedRetry,
            'retry_job_id' => $retryJobId,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z')
        ],
        'conversation_status' => $newStatus
    ]);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Conversation reply error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to send reply.'
    ]);
}

