<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Database\Database;
use App\Services\AIUsageTracker;
use App\Services\ContactService;
use App\Services\ConversationMemoryService;
use App\Services\PromptBuilder;
use App\Services\SubscriptionEntitlementService;
use App\Services\SystemSettingsService;
use App\Services\WebhookService;
use OllamaService;
use PDO;
use RAGService;
use Throwable;

require_once __DIR__ . '/../OllamaService.php';
require_once __DIR__ . '/../RAGService.php';
require_once __DIR__ . '/../ContactService.php';
require_once __DIR__ . '/../WebhookService.php';

/**
 * Shared omnichannel execution pipeline connecting any ChannelAdapterInterface to:
 *  1) Tenant/bot/integration resolution & quota checks
 *  2) Contact deduplication (`ContactService`)
 *  3) Conversation resolution (including `channel_integration_id` & `external_thread_id`)
 *  4) Human handover gating (`status === 'human'`)
 *  5) Centralized AI/RAG stack (`PromptBuilder`, `ConversationMemoryService`, `RAGService`, `OllamaService`, `AIUsageTracker`)
 *  6) Outbound delivery via adapter & delivery status persistence
 */
class ChannelPipelineService
{
    /**
     * Process an already-validated normalized inbound channel message.
     *
     * @param array<string, mixed> $integration Hydrated channel_integrations + bots row
     * @return array<string, mixed>
     */
    public static function processInboundMessage(
        PDO $pdo,
        InboundChannelMessage $message,
        array $integration,
        ?int $webhookEventId = null
    ): array {
        if ($message->isEcho || $message->isAutomatedLoop) {
            if ($webhookEventId !== null) {
                ChannelWebhookEventService::markIgnored($pdo, $webhookEventId, 'Echo or automated loop filtered');
            }
            return [
                'success' => true,
                'ignored' => true,
                'reason' => 'echo_or_loop',
            ];
        }

        if ($message->text === '') {
            if ($webhookEventId !== null) {
                ChannelWebhookEventService::markIgnored($pdo, $webhookEventId, 'Empty text payload');
            }
            return [
                'success' => true,
                'ignored' => true,
                'reason' => 'empty_text',
            ];
        }

        $channel = $message->channelType;
        $adapter = ChannelRegistry::getAdapter($channel);
        $integrationId = (int) ($integration['id'] ?? 0);
        $botId = (int) ($integration['bot_id'] ?? 0);
        $organizationId = (int) ($integration['organization_id'] ?? 0);
        $botModel = (string) ($integration['model'] ?? 'qwen3:1.7b');

        if ($botId <= 0 || $organizationId <= 0) {
            throw new PermanentChannelException('Invalid channel integration organization or bot mapping.');
        }

        // 1. Entitlement & subscription quota check
        $entCheck = SubscriptionEntitlementService::getExternalChannelEntitlement(
            $pdo,
            $organizationId,
            $channel,
            $integrationId > 0 ? $integrationId : null
        );
        if (empty($entCheck['allowed'])) {
            if ($webhookEventId !== null) {
                ChannelWebhookEventService::markIgnored($pdo, $webhookEventId, (string) ($entCheck['reason'] ?? 'Channel entitlement denied'));
            }
            return [
                'success' => false,
                'blocked' => true,
                'code' => $entCheck['code'] ?? 'CHANNEL_ENTITLEMENT_DENIED',
                'error' => $entCheck['reason'] ?? 'External channel is not allowed under current subscription plan.',
            ];
        }

        $quotaCheck = SubscriptionEntitlementService::canSendMessage($pdo, $organizationId);
        if (empty($quotaCheck['allowed'])) {
            if ($webhookEventId !== null) {
                ChannelWebhookEventService::markIgnored($pdo, $webhookEventId, (string) ($quotaCheck['reason'] ?? 'Quota exceeded'));
            }
            return [
                'success' => false,
                'blocked' => true,
                'code' => $quotaCheck['code'] ?? 'QUOTA_EXCEEDED',
                'error' => $quotaCheck['reason'] ?? 'Subscription inactive or monthly message quota reached.',
            ];
        }

        // 2. Contact deduplication & lookup + strict timestamp validation for windowed Meta channels
        $isWindowedChannel = in_array($channel, ['instagram', 'messenger'], true);
        $windowExpiresAt = null;
        if ($isWindowedChannel) {
            $rawTs = (int) $message->timestamp;
            // Reject zero, negative, or implausibly future (>5m skew) timestamps rather than substituting time()
            if ($rawTs <= 0 || $rawTs > (time() + 300)) {
                if ($webhookEventId !== null) {
                    ChannelWebhookEventService::markIgnored($pdo, $webhookEventId, 'Invalid or implausibly future inbound timestamp');
                }
                return [
                    'success' => true,
                    'ignored' => true,
                    'reason' => 'invalid_timestamp',
                ];
            }
            $windowExpiresAt = gmdate('Y-m-d H:i:s', $rawTs + 86400);
        }

        $contactId = ContactService::findOrCreateContact(
            $pdo,
            $organizationId,
            $message->senderName !== '' ? $message->senderName : ucfirst($channel) . ' User',
            $message->senderEmail,
            $message->senderPhone,
            $channel,
            $message->metadata
        );

        // 3. Conversation lookup & duplicate check BEFORE mutating conversation timestamps/window
        $sessionId = self::buildSessionId($channel, $integrationId, $message);

        $cStmt = $pdo->prepare(
            'SELECT id, status, channel_integration_id, external_chat_id, external_thread_id, subject, window_expires_at, channel_metadata
             FROM conversations
             WHERE bot_id = ? AND session_id = ? AND deleted_at IS NULL
             LIMIT 1'
        );
        $cStmt->execute([$botId, $sessionId]);
        $convo = $cStmt->fetch(PDO::FETCH_ASSOC);

        if ($convo) {
            $conversationId = (int) $convo['id'];

            // Defense-in-depth duplicate inbound message check BEFORE updating window_expires_at or updated_at
            if ($message->externalMessageId !== null && $message->externalMessageId !== '') {
                $dupMsg = $pdo->prepare(
                    'SELECT id FROM messages WHERE conversation_id = ? AND external_message_id = ? LIMIT 1'
                );
                $dupMsg->execute([$conversationId, $message->externalMessageId]);
                $existingMsgId = (int) $dupMsg->fetchColumn();
                if ($existingMsgId > 0) {
                    if ($webhookEventId !== null) {
                        ChannelWebhookEventService::markProcessed($pdo, $webhookEventId);
                    }
                    return [
                        'success' => true,
                        'duplicate' => true,
                        'bot_id' => $botId,
                        'conversation_id' => $conversationId,
                        'message_id' => $existingMsgId,
                    ];
                }
            }

            $convoStatus = (string) $convo['status'];
            $pdo->prepare(
                'UPDATE conversations
                 SET contact_id = COALESCE(contact_id, ?),
                     channel_integration_id = COALESCE(channel_integration_id, ?),
                     external_thread_id = COALESCE(external_thread_id, ?),
                     window_expires_at = CASE
                         WHEN ? IS NULL THEN window_expires_at
                         WHEN window_expires_at IS NULL THEN ?
                         ELSE GREATEST(window_expires_at, ?)
                     END,
                     is_read = 0,
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            )->execute([
                $contactId,
                $integrationId > 0 ? $integrationId : null,
                $message->threadId,
                $windowExpiresAt,
                $windowExpiresAt,
                $windowExpiresAt,
                $conversationId,
            ]);
            $convo['channel_integration_id'] = $convo['channel_integration_id'] ?: $integrationId;
            if ($windowExpiresAt !== null) {
                $existingWin = trim((string) ($convo['window_expires_at'] ?? ''));
                $convo['window_expires_at'] = ($existingWin === '' || strcmp($windowExpiresAt, $existingWin) > 0)
                    ? $windowExpiresAt
                    : $existingWin;
            }
        } else {
            $label = ucfirst($channel);
            $title = ($message->senderName !== '' ? $message->senderName : $label . ' User') . " ({$label})";
            $metaJson = !empty($message->metadata)
                ? json_encode($message->metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : null;

            $insC = $pdo->prepare(
                'INSERT INTO conversations
                    (bot_id, channel, channel_integration_id, session_id, external_chat_id, external_thread_id,
                     contact_id, title, subject, window_expires_at, channel_metadata, status, is_read)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "open", 0)'
            );
            $insC->execute([
                $botId,
                $channel,
                $integrationId > 0 ? $integrationId : null,
                $sessionId,
                $message->senderId,
                $message->threadId,
                $contactId,
                mb_substr($title, 0, 255),
                $message->subject !== null ? mb_substr($message->subject, 0, 500) : null,
                $windowExpiresAt,
                $metaJson,
            ]);
            $conversationId = (int) $pdo->lastInsertId();
            $convoStatus = 'open';
            $convo = [
                'id' => $conversationId,
                'bot_id' => $botId,
                'channel' => $channel,
                'channel_integration_id' => $integrationId,
                'external_chat_id' => $message->senderId,
                'external_thread_id' => $message->threadId,
                'subject' => $message->subject,
                'window_expires_at' => $windowExpiresAt,
                'channel_metadata' => $metaJson,
            ];

            WebhookService::dispatch('conversation.created', [
                'conversation_id' => $conversationId,
                'channel' => $channel,
                'bot_id' => $botId,
                'contact_id' => $contactId,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ], $organizationId);
        }

        // 4. Insert inbound message safely

        $msgMetaJson = !empty($message->metadata)
            ? json_encode($message->metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;
        $mStmt = $pdo->prepare(
            'INSERT INTO messages (conversation_id, role, content, external_message_id, delivery_status, is_human, metadata)
             VALUES (?, "user", ?, ?, "delivered", 0, ?)'
        );
        $mStmt->execute([
            $conversationId,
            $message->text,
            $message->externalMessageId,
            $msgMetaJson,
        ]);
        $userMsgId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE conversations SET is_read = 0, updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$conversationId]);

        WebhookService::dispatch('message.received', [
            'message_id' => $userMsgId,
            'conversation_id' => $conversationId,
            'channel' => $channel,
            'content' => $message->text,
            'sender' => $message->senderId,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ], $organizationId);

        if ($integrationId > 0) {
            ChannelIntegrationService::touchLastEvent($pdo, $integrationId);
        }

        // 5. Human handover rule: when conversation is in 'human' status, pause AI completely
        if ($convoStatus === 'human') {
            if ($webhookEventId !== null) {
                ChannelWebhookEventService::markProcessed($pdo, $webhookEventId);
            }
            return [
                'success' => true,
                'bot_id' => $botId,
                'conversation_id' => $conversationId,
                'contact_id' => $contactId,
                'mode' => 'human',
                'ai_response_generated' => false,
                'waiting_for_agent' => true,
            ];
        }

        // 6. Generate centralized RAG/AI reply
        $kbOnlyMode = isset($integration['kb_only_mode'])
            ? ((int) $integration['kb_only_mode'] === 1)
            : SystemSettingsService::getBoolean('kb_only_mode', true);

        $smalltalk = PromptBuilder::matchPureSmalltalk($message->text, $integration);
        if ($smalltalk !== null) {
            $replyText = $smalltalk['reply'];
        } else {
            $memory = ConversationMemoryService::loadForTurn(
                $pdo,
                $organizationId,
                $botId,
                $conversationId,
                $userMsgId,
                $message->text
            );
            $ragContext = '';
            $retrievedDocs = [];
            $ragDiag = ['had_error' => false, 'has_indexed_docs' => false, 'has_pending_docs' => false];
            $ragMeta = ['cache_hit' => false, 'cache_layer' => 'none', 'overlap_chars_removed' => 0];
            try {
                $rag = new RAGService();
                $ragDiag = $rag->retrieveWithDiagnostics($message->text, $botId, null, $organizationId, $memory['recent_history']);
                $retrievedDocs = $ragDiag['documents'] ?? [];
                $ragContext = $rag->buildContext($retrievedDocs);
                $ragMeta = $rag->getLastMeta();
            } catch (Throwable $e) {
                error_log("{$channel} RAG Context error: " . $e->getMessage());
                $ragDiag['had_error'] = true;
            }

            if (!empty($ragDiag['clarification_prompt'])) {
                \RAGService::logGroundingDecision($organizationId, $botId, 'clarify', $retrievedDocs, 0, $channel);
                $replyText = (string) $ragDiag['clarification_prompt'];
            } elseif ($kbOnlyMode && !$ragDiag['had_error'] && $ragContext === '' && $ragDiag['has_indexed_docs']) {
                \RAGService::logGroundingDecision($organizationId, $botId, 'abstain', $retrievedDocs, 0, $channel);
                $replyText = "I couldn't find this information in the provided Knowledge Base.";
            } else {
                \RAGService::logGroundingDecision($organizationId, $botId, $ragContext !== '' ? 'grounded' : 'no_kb', $retrievedDocs, strlen($ragContext), $channel);
                $built = PromptBuilder::build([
                    'bot' => $integration,
                    'user_message' => $message->text,
                    'history' => $memory['recent_history'],
                    'summary' => $memory['summary'],
                    'rag_context' => $ragContext,
                    'rag_docs' => $retrievedDocs,
                    'rag_constraints' => $ragDiag['constraints'] ?? [],
                    'kb_only_mode' => $kbOnlyMode,
                    'channel' => $channel,
                ]);
                $overlapSaved = (int) ceil(((int) ($ragMeta['overlap_chars_removed'] ?? 0)) / 3.5);
                $cacheHit = !empty($ragMeta['cache_hit']) || !empty($memory['cache_hit']);
                $cacheLayer = !empty($ragMeta['cache_hit'])
                    ? (string) ($ragMeta['cache_layer'] ?? 'redis_rag')
                    : (!empty($memory['cache_hit']) ? (string) ($memory['cache_layer'] ?? 'redis_summary') : 'miss');

                $ollama = new OllamaService($botModel);
                $replyText = $ollama->chat($built['messages'], null, $built['options'], array_merge($built['components'], [
                    'organization_id' => $organizationId,
                    'bot_id' => $botId,
                    'conversation_id' => $conversationId,
                    'request_source' => $channel,
                    'cache_hit' => $cacheHit ? 1 : 0,
                    'cache_layer' => $cacheLayer,
                    'estimated_tokens_saved' => max(0, $overlapSaved + ((int) ($memory['filtered_out_count'] ?? 0) * 16)),
                    'component_tokens_estimated' => 1,
                ]));
            }
        }

        // Concurrency protection: re-check live conversation status/deletion before persisting or dispatching AI reply
        $liveStmt = $pdo->prepare('SELECT status, deleted_at FROM conversations WHERE id = ? LIMIT 1');
        $liveStmt->execute([$conversationId]);
        $liveConv = $liveStmt->fetch(PDO::FETCH_ASSOC);
        if (!$liveConv || $liveConv['deleted_at'] !== null || (string) ($liveConv['status'] ?? '') === 'human') {
            if ($webhookEventId !== null) {
                ChannelWebhookEventService::markProcessed($pdo, $webhookEventId);
            }
            $isHumanMode = ($liveConv && $liveConv['deleted_at'] === null && (string) ($liveConv['status'] ?? '') === 'human');
            return [
                'success' => true,
                'bot_id' => $botId,
                'conversation_id' => $conversationId,
                'contact_id' => $contactId,
                'mode' => $isHumanMode ? 'human' : 'closed',
                'ai_response_generated' => false,
                'waiting_for_agent' => $isHumanMode,
            ];
        }

        // 7. Save assistant reply (`pending` before external send, then updated cleanly)
        $aStmt = $pdo->prepare(
            'INSERT INTO messages (conversation_id, role, content, delivery_status, is_human)
             VALUES (?, "assistant", ?, "pending", 0)'
        );
        $aStmt->execute([$conversationId, $replyText]);
        $aiMsgId = (int) $pdo->lastInsertId();

        // 8. Outbound send through channel adapter
        $sendResult = $adapter->sendMessage($integration, $convo, $replyText, ['is_human' => false]);
        $sent = !empty($sendResult['success']);
        $deliveryStatus = $sent ? 'sent' : 'failed';
        $deliveryError = !$sent
            ? ChannelErrorSanitizer::sanitize((string) ($sendResult['error'] ?? 'Outbound delivery failed'), [], 500)
            : null;
        $extReplyId = !empty($sendResult['external_message_id']) ? (string) $sendResult['external_message_id'] : null;

        $pdo->prepare(
            'UPDATE messages
             SET delivery_status = ?, delivery_error = ?, external_message_id = COALESCE(?, external_message_id)
             WHERE id = ? AND delivery_status <> "delivered"'
        )->execute([
            $deliveryStatus,
            $deliveryError !== null ? mb_substr($deliveryError, 0, 500) : null,
            $extReplyId,
            $aiMsgId,
        ]);

        if (!$sent && $integrationId > 0) {
            if (!empty($sendResult['mark_token_expired'])) {
                ChannelIntegrationService::markHealth($pdo, $integrationId, 'token_expired', $deliveryError);
            } elseif (empty($sendResult['retryable'])) {
                ChannelIntegrationService::markHealth($pdo, $integrationId, 'error', $deliveryError);
            }
        }

        // Enqueue a dedicated idempotent outbound retry when provider fails transiently (no duplicate AI generation)
        if (!$sent && !empty($sendResult['retryable'])) {
            $retryEnq = ChannelQueueService::enqueue(
                $pdo,
                $channel,
                'outbound_delivery',
                [
                    'channel_type' => $channel,
                    'organization_id' => $organizationId,
                    'bot_id' => $botId,
                    'channel_integration_id' => $integrationId,
                    'conversation_id' => $conversationId,
                    'message_id' => $aiMsgId,
                    'text' => $replyText,
                    'is_human' => false,
                ],
                'out_retry:' . $aiMsgId,
                $organizationId,
                $integrationId > 0 ? $integrationId : null,
                $webhookEventId,
                3,
                null,
                max(0, (int) ($sendResult['retry_after'] ?? 0))
            );
            if (!empty($retryEnq['enqueued']) || !empty($retryEnq['duplicate'])) {
                $deliveryStatus = 'retrying';
                $pdo->prepare(
                    'UPDATE messages
                     SET delivery_status = "retrying"
                     WHERE id = ? AND delivery_status <> "delivered"'
                )->execute([$aiMsgId]);
            }
        }

        if ($webhookEventId !== null) {
            ChannelWebhookEventService::markProcessed($pdo, $webhookEventId);
        }

        WebhookService::dispatch('message.sent', [
            'message_id' => $aiMsgId,
            'conversation_id' => $conversationId,
            'channel' => $channel,
            'content' => $replyText,
            'recipient' => $message->senderId,
            'delivered_external' => $sent,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ], $organizationId);

        $result = [
            'success' => true,
            'bot_id' => $botId,
            'conversation_id' => $conversationId,
            'contact_id' => $contactId,
            'reply' => $replyText,
            'sent' => $sent,
            'delivery_status' => $deliveryStatus,
        ];
        if ($channel === 'whatsapp') {
            $result['from'] = $message->senderId;
        } elseif ($channel === 'telegram') {
            $result['chat_id'] = $message->senderId;
        }
        return $result;
    }

    /**
     * Dispatch a dashboard human handover reply or automation message to an external channel.
     *
     * @param array<string, mixed> $conversation Row from conversations
     * @return array{delivered: bool, external_message_id: ?string, error: ?string}
     */
    public static function dispatchOutboundReply(
        PDO $pdo,
        int $organizationId,
        array $conversation,
        string $content,
        ?int $messageId = null,
        bool $isHuman = true
    ): array {
        $channel = strtolower(trim((string) ($conversation['channel'] ?? 'website')));
        if ($channel === 'website' || !ChannelRegistry::isSupported($channel) || empty($conversation['external_chat_id'])) {
            return ['delivered' => false, 'external_message_id' => null, 'error' => null];
        }

        $integrationId = !empty($conversation['channel_integration_id']) ? (int) $conversation['channel_integration_id'] : null;
        $botId = !empty($conversation['bot_id']) ? (int) $conversation['bot_id'] : null;

        $integration = ChannelIntegrationService::findForOrganization(
            $pdo,
            $organizationId,
            $channel,
            $botId,
            $integrationId
        );
        if (!$integration) {
            return ['delivered' => false, 'external_message_id' => null, 'error' => 'Active channel integration not found'];
        }

        $adapter = ChannelRegistry::getAdapter($channel);
        if ($adapter instanceof EmailChannelAdapterInterface) {
            $mailbox = $integrationId ? ChannelEmailMailboxService::findByIntegration($pdo, $organizationId, $integrationId) : null;
            $replyMeta = EmailThreadResolver::getReplyHeadersForConversation($pdo, $organizationId, (int) ($conversation['id'] ?? 0));
            $sendResult = $adapter->sendEmailReply($integration, $mailbox ?? [], $conversation, $content, [
                'is_human' => $isHuman,
                'to_email' => (string) ($conversation['external_chat_id'] ?? ''),
                'provider_thread_id' => $replyMeta['provider_thread_id'] ?: ($conversation['external_thread_id'] ?? ''),
                'subject' => $replyMeta['subject'] ?: ($conversation['subject'] ?? ''),
                'in_reply_to' => $replyMeta['in_reply_to'],
                'references' => $replyMeta['references'],
                'reply_to_provider_message_id' => $replyMeta['reply_to_provider_message_id'] ?? null,
            ]);
        } else {
            $sendResult = $adapter->sendMessage($integration, $conversation, $content, ['is_human' => $isHuman]);
        }
        $sent = !empty($sendResult['success']);
        $extId = !empty($sendResult['external_message_id']) ? (string) $sendResult['external_message_id'] : null;
        $err = !$sent
            ? ChannelErrorSanitizer::sanitize((string) ($sendResult['error'] ?? 'Outbound delivery failed'), [], 500)
            : null;

        if (!$sent && !empty($sendResult['mark_token_expired']) && !empty($integration['id'])) {
            ChannelIntegrationService::markHealth($pdo, (int) $integration['id'], 'token_expired', $err);
        }

        if ($messageId !== null && $messageId > 0) {
            $pdo->prepare(
                'UPDATE messages
                 SET delivery_status = ?, delivery_error = ?, external_message_id = COALESCE(?, external_message_id)
                 WHERE id = ? AND delivery_status <> "delivered"'
            )->execute([
                $sent ? 'sent' : 'failed',
                $err !== null ? mb_substr($err, 0, 500) : null,
                $extId,
                $messageId,
            ]);
        }

        if ($sent && ($adapter instanceof EmailChannelAdapterInterface) && !empty($integration['id'])) {
            $mailboxEmail = strtolower(trim((string) ($mailbox['mailbox_email'] ?? ($integration['external_account_name'] ?? ''))));
            $replyMeta = $replyMeta ?? [];
            $outEmail = new NormalizedEmailMessage(
                channelType: $channel,
                provider: $adapter->getProviderName(),
                mailboxId: (string) ($mailbox['provider_user_id'] ?? ''),
                mailboxEmail: $mailboxEmail,
                providerMessageId: $extId ?: ('out_' . bin2hex(random_bytes(8))),
                providerThreadId: (string) ($sendResult['provider_thread_id'] ?? ($conversation['external_thread_id'] ?? '')),
                internetMessageId: !empty($sendResult['internet_message_id']) ? (string) $sendResult['internet_message_id'] : null,
                inReplyTo: $replyMeta['in_reply_to'] ?? null,
                references: $replyMeta['references'] ?? [],
                fromEmail: $mailboxEmail,
                fromName: '',
                toEmails: [(string) ($conversation['external_chat_id'] ?? '')],
                ccEmails: [],
                bccEmails: [],
                replyToEmail: null,
                subject: (string) ($replyMeta['subject'] ?? ($conversation['subject'] ?? '')),
                plainBody: $content,
                sanitizedHtml: '',
                direction: 'outbound',
                timestamp: time(),
                deliveryState: 'sent'
            );
            ChannelEmailMailboxService::recordEmailMessage(
                $pdo,
                $organizationId,
                (int) $integration['id'],
                (int) ($conversation['id'] ?? 0) ?: null,
                $messageId,
                $outEmail,
                'sent'
            );
        }

        return [
            'delivered' => $sent,
            'delivery_status' => $sent ? 'sent' : 'failed',
            'external_message_id' => $extId,
            'error' => $err,
            'retryable' => !empty($sendResult['retryable']),
            'retry_after' => $sendResult['retry_after'] ?? null,
        ];
    }

    /**
     * Record external provider delivery/failure webhook status against a tenant-scoped outbound message.
     * Enforces monotonic state transitions: terminal `delivered` is never downgraded by stale webhooks.
     */
    public static function recordExternalDeliveryStatus(
        PDO $pdo,
        int $organizationId,
        string $channelType,
        string $externalMessageId,
        string $status,
        ?string $errorMessage = null
    ): bool {
        $cleanChannel = strtolower(trim($channelType));
        $cleanExtId = trim($externalMessageId);
        $cleanStatus = strtolower(trim($status));
        if ($organizationId <= 0 || $cleanChannel === '' || $cleanExtId === '') {
            return false;
        }
        if (!in_array($cleanStatus, ['sent', 'delivered', 'failed'], true)) {
            return false;
        }

        $cleanError = null;
        if ($cleanStatus === 'failed' && $errorMessage !== null && trim($errorMessage) !== '') {
            $cleanError = mb_substr(ChannelErrorSanitizer::sanitize($errorMessage, [], 500), 0, 500);
        }

        if ($cleanStatus === 'delivered') {
            $stmt = $pdo->prepare(
                'UPDATE messages m
                 INNER JOIN conversations c ON c.id = m.conversation_id
                 INNER JOIN bots b ON b.id = c.bot_id
                 SET m.delivery_status = "delivered",
                     m.delivery_error = NULL
                 WHERE b.organization_id = ?
                   AND c.channel = ?
                   AND c.deleted_at IS NULL
                   AND m.external_message_id = ?
                   AND m.role IN ("assistant", "agent")'
            );
            $stmt->execute([$organizationId, $cleanChannel, $cleanExtId]);
            return $stmt->rowCount() > 0;
        }

        if ($cleanStatus === 'sent') {
            $stmt = $pdo->prepare(
                'UPDATE messages m
                 INNER JOIN conversations c ON c.id = m.conversation_id
                 INNER JOIN bots b ON b.id = c.bot_id
                 SET m.delivery_status = "sent",
                     m.delivery_error = NULL
                 WHERE b.organization_id = ?
                   AND c.channel = ?
                   AND c.deleted_at IS NULL
                   AND m.external_message_id = ?
                   AND m.role IN ("assistant", "agent")
                   AND m.delivery_status IN ("pending", "retrying")'
            );
            $stmt->execute([$organizationId, $cleanChannel, $cleanExtId]);
            return $stmt->rowCount() > 0;
        }

        $stmt = $pdo->prepare(
            'UPDATE messages m
             INNER JOIN conversations c ON c.id = m.conversation_id
             INNER JOIN bots b ON b.id = c.bot_id
             SET m.delivery_status = "failed",
                 m.delivery_error = COALESCE(?, m.delivery_error)
             WHERE b.organization_id = ?
               AND c.channel = ?
               AND c.deleted_at IS NULL
               AND m.external_message_id = ?
               AND m.role IN ("assistant", "agent")
               AND m.delivery_status <> "delivered"'
        );
        $stmt->execute([$cleanError, $organizationId, $cleanChannel, $cleanExtId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Execute a queued `channel_jobs` payload from the CLI worker.
     *
     * @param array<string, mixed> $job Row from `channel_jobs`
     * @return array<string, mixed>
     */
    public static function executeJob(PDO $pdo, array $job): array
    {
        $payload = is_array($job['payload_decoded'] ?? null)
            ? $job['payload_decoded']
            : (json_decode((string) ($job['payload'] ?? '{}'), true) ?: []);

        $channelType = strtolower(trim((string) ($job['channel_type'] ?? ($payload['channel_type'] ?? ''))));
        $jobType = strtolower(trim((string) ($job['job_type'] ?? ($payload['job_type'] ?? 'inbound_message'))));
        $integrationId = (int) ($job['channel_integration_id'] ?? ($payload['channel_integration_id'] ?? 0));
        $webhookEventId = !empty($job['webhook_event_id']) ? (int) $job['webhook_event_id'] : null;
        $organizationId = (int) ($job['organization_id'] ?? ($payload['organization_id'] ?? 0));

        // Dedicated outbound retry path (avoids re-running AI/RAG and prevents duplicate sends)
        if ($jobType === 'outbound_delivery') {
            $convId = (int) ($payload['conversation_id'] ?? 0);
            $msgId = !empty($payload['message_id']) ? (int) $payload['message_id'] : null;
            $text = (string) ($payload['text'] ?? '');
            $isHuman = !empty($payload['is_human']);

            if ($convId <= 0 || $organizationId <= 0) {
                throw new PermanentChannelException('Invalid conversation or organization ID for outbound_delivery job.');
            }

            $cStmt = $pdo->prepare('SELECT * FROM conversations WHERE id = ? AND deleted_at IS NULL LIMIT 1');
            $cStmt->execute([$convId]);
            $convo = $cStmt->fetch(PDO::FETCH_ASSOC);
            if (!$convo) {
                throw new PermanentChannelException('Conversation not found for outbound_delivery retry.');
            }

            if ($msgId !== null && $msgId > 0) {
                $mChk = $pdo->prepare('SELECT delivery_status, external_message_id FROM messages WHERE id = ? AND conversation_id = ? LIMIT 1');
                $mChk->execute([$msgId, $convId]);
                $existingOut = $mChk->fetch(PDO::FETCH_ASSOC);
                if (
                    $existingOut
                    && in_array((string) ($existingOut['delivery_status'] ?? ''), ['sent', 'delivered'], true)
                    && !empty($existingOut['external_message_id'])
                ) {
                    return [
                        'delivered' => true,
                        'duplicate_prevented' => true,
                        'delivery_status' => (string) $existingOut['delivery_status'],
                        'external_message_id' => (string) $existingOut['external_message_id'],
                        'error' => null,
                        'retryable' => false,
                    ];
                }
            }

            $res = self::dispatchOutboundReply($pdo, $organizationId, $convo, $text, $msgId, $isHuman);
            if (!$res['delivered']) {
                $safeResErr = ChannelErrorSanitizer::sanitize((string) ($res['error'] ?? 'Outbound delivery failed'));
                if (!empty($res['retryable'])) {
                    $attempts = (int) ($job['attempts'] ?? 1);
                    $maxAttempts = (int) ($job['max_attempts'] ?? 3);
                    if ($msgId !== null && $msgId > 0 && $attempts < $maxAttempts) {
                        $pdo->prepare(
                            'UPDATE messages
                             SET delivery_status = "retrying"
                             WHERE id = ? AND delivery_status <> "delivered"'
                        )->execute([$msgId]);
                    }
                    throw new RetryableChannelException(
                        $safeResErr !== '' ? $safeResErr : 'Transient outbound delivery failure',
                        isset($res['retry_after']) ? (int) $res['retry_after'] : null
                    );
                }

                // Queued worker jobs must transition permanently failing sends to channel_jobs.status = "failed"
                if (!empty($job['id'])) {
                    throw new PermanentChannelException(
                        $safeResErr !== '' ? $safeResErr : 'Permanent outbound delivery failure'
                    );
                }
            }
            return $res;
        }

        if ($channelType === '' || !ChannelRegistry::isSupported($channelType)) {
            throw new PermanentChannelException('Unsupported or missing channel_type in queued job.');
        }

        // Asynchronous Email sync notification / initial sync / reconciliation job
        if (in_array($jobType, ['email_sync_notification', 'email_initial_sync', 'email_reconcile'], true)) {
            $integration = ChannelIntegrationService::findForOrganization($pdo, $organizationId, $channelType, null, $integrationId);
            if (!$integration) {
                if ($webhookEventId !== null) {
                    ChannelWebhookEventService::markFailed($pdo, $webhookEventId, 'Active email integration no longer available');
                }
                throw new PermanentChannelException('No active email channel integration found for sync job.');
            }

            $mailbox = ChannelEmailMailboxService::findByIntegration($pdo, $organizationId, (int) $integration['id']);
            if (!$mailbox) {
                if ($webhookEventId !== null) {
                    ChannelWebhookEventService::markFailed($pdo, $webhookEventId, 'Mailbox metadata missing');
                }
                throw new PermanentChannelException('Email mailbox metadata not found.');
            }

            $adapter = ChannelRegistry::getAdapter($channelType);
            if (!($adapter instanceof EmailChannelAdapterInterface)) {
                throw new PermanentChannelException('Adapter does not support email mailbox sync.');
            }

            $lockOwner = 'job_' . (string) ($job['id'] ?? bin2hex(random_bytes(4)));
            if (!ChannelEmailMailboxService::acquireSyncLock($pdo, (int) $mailbox['id'], $lockOwner, 120)) {
                throw new RetryableChannelException('Mailbox sync lock active; deferring retry.', 10);
            }

            try {
                if ($webhookEventId !== null) {
                    ChannelWebhookEventService::markProcessing($pdo, $webhookEventId);
                }

                $syncRes = $adapter->syncMailbox(
                    $pdo,
                    $integration,
                    $mailbox,
                    is_array($payload['notification'] ?? null) ? $payload['notification'] : []
                );

                if (!empty($syncRes['mark_token_expired'])) {
                    ChannelIntegrationService::markHealth(
                        $pdo,
                        (int) $integration['id'],
                        'token_expired',
                        (string) ($syncRes['sync_error'] ?? 'OAuth token expired or revoked')
                    );
                    if ($webhookEventId !== null) {
                        ChannelWebhookEventService::markFailed($pdo, $webhookEventId, (string) ($syncRes['sync_error'] ?? 'token_expired'));
                    }
                    return ['success' => false, 'token_expired' => true, 'error' => $syncRes['sync_error'] ?? 'token_expired'];
                }

                if (!empty($syncRes['retryable'])) {
                    throw new RetryableChannelException(
                        (string) ($syncRes['sync_error'] ?? 'Transient email sync error'),
                        isset($syncRes['retry_after']) ? (int) $syncRes['retry_after'] : 30
                    );
                }

                $processedCount = 0;
                $repliedCount = 0;
                foreach ((array) ($syncRes['messages'] ?? []) as $emailMsg) {
                    if ($emailMsg instanceof NormalizedEmailMessage) {
                        $emRes = self::processInboundEmail($pdo, $adapter, $integration, $mailbox, $emailMsg, null);
                        $processedCount++;
                        if (!empty($emRes['sent'])) {
                            $repliedCount++;
                        }
                    }
                }

                ChannelIntegrationService::touchLastEvent($pdo, (int) $integration['id']);
                if ($webhookEventId !== null) {
                    ChannelWebhookEventService::markProcessed($pdo, $webhookEventId);
                }

                return [
                    'success' => true,
                    'synced_messages' => $processedCount,
                    'replies_sent' => $repliedCount,
                    'new_history_id' => $syncRes['new_history_id'] ?? null,
                    'resync_performed' => !empty($syncRes['resync_performed']),
                ];
            } finally {
                ChannelEmailMailboxService::releaseSyncLock($pdo, (int) $mailbox['id'], $lockOwner);
            }
        }

        if ($webhookEventId !== null) {
            ChannelWebhookEventService::markProcessing($pdo, $webhookEventId);
        }

        if ($jobType !== 'inbound_message') {
            throw new PermanentChannelException('Unsupported queued job_type: ' . mb_substr($jobType, 0, 64));
        }

        $msgData = is_array($payload['message'] ?? null) ? $payload['message'] : $payload;
        $message = InboundChannelMessage::fromArray($msgData);
        if (trim($message->senderId) === '') {
            throw new PermanentChannelException('Invalid inbound job payload: missing sender_id.');
        }

        $integration = null;
        if ($integrationId > 0 && $organizationId > 0) {
            $integration = ChannelIntegrationService::findForOrganization($pdo, $organizationId, $channelType, null, $integrationId);
        } elseif ($message->externalAccountId !== '') {
            $integration = ChannelIntegrationService::findActiveByExternalAccount($pdo, $channelType, $message->externalAccountId);
        } elseif (!empty($payload['bot_id']) && $organizationId > 0) {
            $integration = ChannelIntegrationService::findForOrganization($pdo, $organizationId, $channelType, (int) $payload['bot_id']);
        }

        if (!$integration) {
            if ($webhookEventId !== null) {
                ChannelWebhookEventService::markFailed($pdo, $webhookEventId, 'Active integration no longer available');
            }
            throw new PermanentChannelException('No active channel integration found for queued job.');
        }

        return self::processInboundMessage($pdo, $message, $integration, $webhookEventId);
    }

    /**
     * Process an already-fetched, sanitized normalized email through the shared AI/RAG pipeline.
     *
     * @param array<string, mixed> $integration Hydrated channel_integrations + bots row
     * @param array<string, mixed> $mailbox Row from channel_email_mailboxes
     * @return array<string, mixed>
     */
    public static function processInboundEmail(
        PDO $pdo,
        EmailChannelAdapterInterface $adapter,
        array $integration,
        array $mailbox,
        NormalizedEmailMessage $email,
        ?int $webhookEventId = null
    ): array {
        $integrationId = (int) ($integration['id'] ?? 0);
        $organizationId = (int) ($integration['organization_id'] ?? 0);
        $botId = (int) ($integration['bot_id'] ?? 0);
        $channel = $email->channelType;
        $botModel = (string) ($integration['model'] ?? 'qwen3:1.7b');

        if ($integrationId <= 0 || $organizationId <= 0 || $botId <= 0) {
            throw new \RuntimeException('Invalid email integration organization or bot binding.');
        }

        // 1. Check duplicate before creating/updating conversations
        if (ChannelEmailMailboxService::hasProviderMessage($pdo, $integrationId, $email->providerMessageId)) {
            return ['success' => true, 'duplicate' => true, 'sent' => false];
        }

        $existingConvo = EmailThreadResolver::resolveExistingConversation($pdo, $organizationId, $botId, $integrationId, $email);
        $existingConvoId = $existingConvo ? (int) $existingConvo['id'] : null;

        $loopCheck = EmailLoopGuard::evaluateInbound($pdo, $email, $integrationId, $existingConvoId);
        if (!empty($loopCheck['suppress']) && in_array($loopCheck['reason'], ['duplicate_provider_message_id', 'duplicate_internet_message_id'], true)) {
            return ['success' => true, 'duplicate' => true, 'sent' => false, 'reason' => $loopCheck['reason']];
        }

        $entCheck = SubscriptionEntitlementService::getExternalChannelEntitlement(
            $pdo,
            $organizationId,
            $channel,
            $integrationId
        );
        $botStatusStmt = $pdo->prepare('SELECT status FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
        $botStatusStmt->execute([$botId, $organizationId]);
        $botStatus = strtolower(trim((string) ($botStatusStmt->fetchColumn() ?: 'active')));

        $suppressReason = null;
        if (!empty($loopCheck['suppress'])) {
            $suppressReason = (string) $loopCheck['reason'];
        } elseif ($email->isAutomatedLoop) {
            $suppressReason = $email->loopSuppressionReason ?: 'automated_loop';
        } elseif (empty($entCheck['allowed'])) {
            $suppressReason = 'entitlement:' . (string) ($entCheck['code'] ?? 'denied');
        } elseif ($botStatus !== 'active') {
            $suppressReason = 'bot_paused';
        }

        $replyTarget = ($email->replyToEmail !== null && $email->replyToEmail !== '')
            ? strtolower(trim($email->replyToEmail))
            : strtolower(trim($email->fromEmail));
        $senderDisplay = $email->fromName !== '' ? $email->fromName : ($replyTarget !== '' ? $replyTarget : 'Email Contact');

        $contactId = ContactService::findOrCreateContact(
            $pdo,
            $organizationId,
            $senderDisplay,
            $replyTarget !== '' ? $replyTarget : null,
            null,
            $channel,
            [
                'email_provider' => $email->provider,
                'mailbox_email' => $email->mailboxEmail,
            ]
        );

        // 2. Resolve or create conversation strictly bound to this org+bot+thread
        if ($existingConvo) {
            $conversationId = (int) $existingConvo['id'];
            $convoStatus = (string) $existingConvo['status'];
            $convo = $existingConvo;
            $pdo->prepare(
                'UPDATE conversations
                 SET contact_id = COALESCE(contact_id, ?),
                     channel_integration_id = COALESCE(channel_integration_id, ?),
                     external_thread_id = COALESCE(external_thread_id, ?),
                     subject = COALESCE(NULLIF(subject, ""), ?),
                     is_read = 0,
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            )->execute([
                $contactId,
                $integrationId,
                $email->providerThreadId !== '' ? $email->providerThreadId : null,
                $email->subject !== '' ? mb_substr($email->subject, 0, 500) : null,
                $conversationId,
            ]);
        } else {
            $threadKey = $email->providerThreadId !== ''
                ? $email->providerThreadId
                : ($email->internetMessageId ?: $email->providerMessageId);
            $sessionId = EmailThreadResolver::buildSessionId($channel, $integrationId, $threadKey);
            $title = $senderDisplay . ($email->subject !== '' ? (' — ' . $email->subject) : ' (Email)');
            $cMeta = json_encode([
                'provider' => $email->provider,
                'mailbox_email' => $email->mailboxEmail,
                'from_email' => $email->fromEmail,
                'to_emails' => $email->toEmails,
                'cc_emails' => $email->ccEmails,
                'attachments_count' => count($email->attachments),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $pdo->prepare(
                'INSERT INTO conversations
                    (bot_id, channel, channel_integration_id, session_id, external_chat_id, external_thread_id,
                     contact_id, title, subject, channel_metadata, status, is_read)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "open", 0)'
            )->execute([
                $botId,
                $channel,
                $integrationId,
                $sessionId,
                mb_substr($replyTarget !== '' ? $replyTarget : $email->fromEmail, 0, 255),
                $email->providerThreadId !== '' ? mb_substr($email->providerThreadId, 0, 255) : null,
                $contactId,
                mb_substr($title, 0, 255),
                $email->subject !== '' ? mb_substr($email->subject, 0, 500) : null,
                $cMeta,
            ]);
            $conversationId = (int) $pdo->lastInsertId();
            $convoStatus = 'open';
            $convo = [
                'id' => $conversationId,
                'bot_id' => $botId,
                'channel' => $channel,
                'channel_integration_id' => $integrationId,
                'external_chat_id' => $replyTarget !== '' ? $replyTarget : $email->fromEmail,
                'external_thread_id' => $email->providerThreadId,
                'subject' => $email->subject,
                'channel_metadata' => $cMeta,
            ];

            WebhookService::dispatch('conversation.created', [
                'conversation_id' => $conversationId,
                'channel' => $channel,
                'bot_id' => $botId,
                'contact_id' => $contactId,
                'subject' => $email->subject,
                'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ], $organizationId);
        }

        // 3. Persist inbound email content + immutable channel_email_messages ledger
        $msgContent = trim($email->plainBody) !== '' ? $email->plainBody : ($email->subject !== '' ? $email->subject : '(Empty email body)');
        $msgMeta = json_encode([
            'email_provider' => $email->provider,
            'from_email' => $email->fromEmail,
            'to_emails' => $email->toEmails,
            'cc_emails' => $email->ccEmails,
            'subject' => $email->subject,
            'internet_message_id' => $email->internetMessageId,
            'in_reply_to' => $email->inReplyTo,
            'attachments' => $email->attachments,
            'auto_reply_suppressed_reason' => $suppressReason,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $pdo->prepare(
            'INSERT INTO messages (conversation_id, role, content, external_message_id, delivery_status, is_human, metadata)
             VALUES (?, "user", ?, ?, "delivered", 0, ?)'
        )->execute([
            $conversationId,
            $msgContent,
            $email->providerMessageId,
            $msgMeta,
        ]);
        $userMsgId = (int) $pdo->lastInsertId();

        $recorded = ChannelEmailMailboxService::recordEmailMessage(
            $pdo,
            $organizationId,
            $integrationId,
            $conversationId,
            $userMsgId,
            $email,
            $suppressReason !== null ? 'suppressed' : 'processed',
            $suppressReason
        );
        if (!$recorded) {
            return ['success' => true, 'duplicate' => true, 'conversation_id' => $conversationId, 'sent' => false];
        }

        WebhookService::dispatch('message.received', [
            'message_id' => $userMsgId,
            'conversation_id' => $conversationId,
            'channel' => $channel,
            'subject' => $email->subject,
            'sender' => $replyTarget,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ], $organizationId);

        if ($suppressReason !== null) {
            return [
                'success' => true,
                'suppressed' => true,
                'reason' => $suppressReason,
                'conversation_id' => $conversationId,
                'sent' => false,
            ];
        }

        if ($convoStatus === 'human') {
            return [
                'success' => true,
                'bot_id' => $botId,
                'conversation_id' => $conversationId,
                'mode' => 'human',
                'sent' => false,
                'waiting_for_agent' => true,
            ];
        }

        // 4. Shared AI/RAG response (treating email body strictly as untrusted data)
        $kbOnlyMode = isset($integration['kb_only_mode'])
            ? ((int) $integration['kb_only_mode'] === 1)
            : SystemSettingsService::getBoolean('kb_only_mode', true);

        $ragQuery = trim(($email->subject !== '' ? ($email->subject . ' ') : '') . mb_substr($msgContent, 0, 800, 'UTF-8'));
        $memory = ConversationMemoryService::loadForTurn(
            $pdo,
            $organizationId,
            $botId,
            $conversationId,
            $userMsgId,
            $msgContent
        );

        $ragContext = '';
        $retrievedDocs = [];
        $ragDiag = ['had_error' => false, 'has_indexed_docs' => false];
        $ragMeta = ['cache_hit' => false, 'cache_layer' => 'none', 'overlap_chars_removed' => 0];
        try {
            $rag = new RAGService();
            $ragDiag = $rag->retrieveWithDiagnostics($ragQuery, $botId, null, $organizationId, $memory['recent_history']);
            $retrievedDocs = $ragDiag['documents'] ?? [];
            $ragContext = $rag->buildContext($retrievedDocs);
            $ragMeta = $rag->getLastMeta();
        } catch (Throwable $e) {
            error_log("email RAG Context error: " . $e->getMessage());
            $ragDiag['had_error'] = true;
        }

        if ($kbOnlyMode && !$ragDiag['had_error'] && $ragContext === '' && $ragDiag['has_indexed_docs']) {
            $replyText = "I couldn't find this information in the provided Knowledge Base.";
        } else {
            $untrustedPromptInput = EmailHtmlSanitizer::buildUntrustedPromptInput($email->subject, $msgContent);
            $built = PromptBuilder::build([
                'bot' => $integration,
                'user_message' => $untrustedPromptInput,
                'history' => $memory['recent_history'],
                'summary' => $memory['summary'],
                'rag_context' => $ragContext,
                'rag_docs' => $retrievedDocs,
                'kb_only_mode' => $kbOnlyMode,
                'visitor' => ['name' => $senderDisplay, 'email' => $replyTarget],
                'channel' => $channel,
            ]);
            $overlapSaved = (int) ceil(((int) ($ragMeta['overlap_chars_removed'] ?? 0)) / 3.5);
            $cacheHit = !empty($ragMeta['cache_hit']) || !empty($memory['cache_hit']);
            $cacheLayer = !empty($ragMeta['cache_hit'])
                ? (string) ($ragMeta['cache_layer'] ?? 'redis_rag')
                : (!empty($memory['cache_hit']) ? (string) ($memory['cache_layer'] ?? 'redis_summary') : 'miss');

            $ollama = new OllamaService($botModel);
            $replyText = $ollama->chat($built['messages'], null, $built['options'], array_merge($built['components'], [
                'organization_id' => $organizationId,
                'bot_id' => $botId,
                'conversation_id' => $conversationId,
                'request_source' => $channel,
                'cache_hit' => $cacheHit ? 1 : 0,
                'cache_layer' => $cacheLayer,
                'estimated_tokens_saved' => max(0, $overlapSaved + ((int) ($memory['filtered_out_count'] ?? 0) * 16)),
                'component_tokens_estimated' => 1,
            ]));
        }

        // Concurrency protection: re-check live conversation status/deletion before persisting or dispatching AI email reply
        $liveStmt = $pdo->prepare('SELECT status, deleted_at FROM conversations WHERE id = ? LIMIT 1');
        $liveStmt->execute([$conversationId]);
        $liveConv = $liveStmt->fetch(PDO::FETCH_ASSOC);
        if (!$liveConv || $liveConv['deleted_at'] !== null || (string) ($liveConv['status'] ?? '') === 'human') {
            $isHumanMode = ($liveConv && $liveConv['deleted_at'] === null && (string) ($liveConv['status'] ?? '') === 'human');
            return [
                'success' => true,
                'bot_id' => $botId,
                'conversation_id' => $conversationId,
                'mode' => $isHumanMode ? 'human' : 'closed',
                'sent' => false,
                'waiting_for_agent' => $isHumanMode,
            ];
        }

        // 5. Save assistant message & send reply via provider
        $pdo->prepare(
            'INSERT INTO messages (conversation_id, role, content, delivery_status, is_human)
             VALUES (?, "assistant", ?, "pending", 0)'
        )->execute([$conversationId, $replyText]);
        $aiMsgId = (int) $pdo->lastInsertId();

        $replyMeta = EmailThreadResolver::getReplyHeadersForConversation($pdo, $organizationId, $conversationId);
        $sendResult = $adapter->sendEmailReply($integration, $mailbox, $convo, $replyText, [
            'is_human' => false,
            'to_email' => $replyTarget,
            'provider_thread_id' => $email->providerThreadId ?: ($replyMeta['provider_thread_id'] ?? ''),
            'subject' => $replyMeta['subject'] ?: $email->subject,
            'in_reply_to' => $email->internetMessageId ?: ($replyMeta['in_reply_to'] ?? null),
            'references' => $replyMeta['references'] ?? [],
            'reply_to_provider_message_id' => $email->providerMessageId !== '' ? $email->providerMessageId : ($replyMeta['reply_to_provider_message_id'] ?? null),
        ]);
        $sent = !empty($sendResult['success']);
        $deliveryStatus = $sent ? 'sent' : 'failed';
        $deliveryError = !$sent
            ? ChannelErrorSanitizer::sanitize((string) ($sendResult['error'] ?? 'Outbound email delivery failed'), [], 500)
            : null;
        $extReplyId = !empty($sendResult['external_message_id']) ? (string) $sendResult['external_message_id'] : null;

        $pdo->prepare(
            'UPDATE messages
             SET delivery_status = ?, delivery_error = ?, external_message_id = COALESCE(?, external_message_id)
             WHERE id = ? AND delivery_status <> "delivered"'
        )->execute([
            $deliveryStatus,
            $deliveryError !== null ? mb_substr($deliveryError, 0, 500) : null,
            $extReplyId,
            $aiMsgId,
        ]);

        if ($sent) {
            $outEmail = new NormalizedEmailMessage(
                channelType: $channel,
                provider: $adapter->getProviderName(),
                mailboxId: (string) ($mailbox['provider_user_id'] ?? ''),
                mailboxEmail: (string) ($mailbox['mailbox_email'] ?? $email->mailboxEmail),
                providerMessageId: $extReplyId ?: ('out_' . bin2hex(random_bytes(8))),
                providerThreadId: (string) ($sendResult['provider_thread_id'] ?? $email->providerThreadId),
                internetMessageId: !empty($sendResult['internet_message_id']) ? (string) $sendResult['internet_message_id'] : null,
                inReplyTo: $email->internetMessageId ?: ($replyMeta['in_reply_to'] ?? null),
                references: $replyMeta['references'] ?? [],
                fromEmail: (string) ($mailbox['mailbox_email'] ?? $email->mailboxEmail),
                fromName: '',
                toEmails: [$replyTarget],
                ccEmails: [],
                bccEmails: [],
                replyToEmail: null,
                subject: (string) ($replyMeta['subject'] ?: $email->subject),
                plainBody: $replyText,
                sanitizedHtml: '',
                direction: 'outbound',
                timestamp: time(),
                deliveryState: 'sent'
            );
            ChannelEmailMailboxService::recordEmailMessage($pdo, $organizationId, $integrationId, $conversationId, $aiMsgId, $outEmail, 'sent');
        } elseif (!empty($sendResult['mark_token_expired'])) {
            ChannelIntegrationService::markHealth($pdo, $integrationId, 'token_expired', $deliveryError);
        } elseif (!empty($sendResult['retryable'])) {
            $retryEnq = ChannelQueueService::enqueue(
                $pdo,
                $channel,
                'outbound_delivery',
                [
                    'channel_type' => $channel,
                    'organization_id' => $organizationId,
                    'bot_id' => $botId,
                    'channel_integration_id' => $integrationId,
                    'conversation_id' => $conversationId,
                    'message_id' => $aiMsgId,
                    'text' => $replyText,
                    'is_human' => false,
                ],
                'out_retry:' . $aiMsgId,
                $organizationId,
                $integrationId,
                $webhookEventId,
                3,
                null,
                max(5, (int) ($sendResult['retry_after'] ?? 30))
            );
            if (!empty($retryEnq['enqueued']) || !empty($retryEnq['duplicate'])) {
                $deliveryStatus = 'retrying';
                $pdo->prepare(
                    'UPDATE messages
                     SET delivery_status = "retrying"
                     WHERE id = ? AND delivery_status <> "delivered"'
                )->execute([$aiMsgId]);
            }
        }

        WebhookService::dispatch('message.sent', [
            'message_id' => $aiMsgId,
            'conversation_id' => $conversationId,
            'channel' => $channel,
            'content' => $replyText,
            'recipient' => $replyTarget,
            'delivered_external' => $sent,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ], $organizationId);

        return [
            'success' => true,
            'bot_id' => $botId,
            'conversation_id' => $conversationId,
            'reply' => $replyText,
            'sent' => $sent,
            'delivery_status' => $deliveryStatus,
        ];
    }

    private static function buildSessionId(string $channel, int $integrationId, InboundChannelMessage $message): string
    {
        // Preserve existing WhatsApp/Telegram session_id format to avoid splitting historical threads
        if ($channel === 'whatsapp') {
            return 'wa_' . $message->senderId;
        }
        if ($channel === 'telegram') {
            return 'tg_' . $message->senderId;
        }
        $threadPart = $message->threadId !== null && $message->threadId !== '' ? '_' . $message->threadId : '';
        return $channel . '_' . $integrationId . '_' . $message->senderId . $threadPart;
    }
}
