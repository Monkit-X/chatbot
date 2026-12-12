<?php

declare(strict_types=1);

namespace App\Services\Channels;

use PDO;

/**
 * Resolves email conversations strictly within organization/bot/integration scope using:
 *  1) RFC `In-Reply-To` / `References` Message-ID headers (checked via indexed `channel_email_messages`)
 *  2) Provider native thread/conversation ID (`external_thread_id`)
 * Never merges unrelated threads solely by sender email or subject alone, and never crosses tenants.
 */
class EmailThreadResolver
{
    public static function buildSessionId(string $channelType, int $integrationId, string $threadKey): string
    {
        $cleanKey = trim($threadKey) ?: bin2hex(random_bytes(8));
        return strtolower($channelType) . '_' . $integrationId . '_' . sha1($cleanKey);
    }

    /**
     * Find existing conversation row belonging strictly to `(organizationId, botId, integrationId)`.
     *
     * @return array<string, mixed>|null
     */
    public static function resolveExistingConversation(
        PDO $pdo,
        int $organizationId,
        int $botId,
        int $integrationId,
        NormalizedEmailMessage $email
    ): ?array {
        // 1. Primary RFC reply matching via In-Reply-To, then References (newest -> oldest)
        $candidateMsgIds = [];
        if ($email->inReplyTo !== null && $email->inReplyTo !== '') {
            $normInReply = NormalizedEmailMessage::normalizeRfcMessageId($email->inReplyTo);
            if ($normInReply !== null) {
                $candidateMsgIds[] = $normInReply;
            }
        }
        foreach (array_reverse($email->references) as $ref) {
            $normRef = NormalizedEmailMessage::normalizeRfcMessageId($ref);
            if ($normRef !== null && !in_array($normRef, $candidateMsgIds, true)) {
                $candidateMsgIds[] = $normRef;
            }
        }

        if (!empty($candidateMsgIds)) {
            $placeholders = implode(',', array_fill(0, count($candidateMsgIds), '?'));
            $sql = "SELECT c.id, c.status, c.channel_integration_id, c.external_chat_id, c.external_thread_id,
                           c.subject, c.window_expires_at, c.channel_metadata, c.session_id
                    FROM channel_email_messages cem
                    INNER JOIN conversations c ON c.id = cem.conversation_id
                    WHERE cem.organization_id = ?
                      AND cem.channel_integration_id = ?
                      AND c.bot_id = ?
                      AND c.deleted_at IS NULL
                      AND cem.internet_message_id IN ({$placeholders})
                    ORDER BY cem.id DESC
                    LIMIT 1";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge([$organizationId, $integrationId, $botId], $candidateMsgIds));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $row;
            }
        }

        // 2. Fallback: match exact provider_thread_id (Gmail threadId or MS Graph conversationId)
        $providerThread = trim($email->providerThreadId);
        if ($providerThread !== '') {
            $tStmt = $pdo->prepare(
                'SELECT c.id, c.status, c.channel_integration_id, c.external_chat_id, c.external_thread_id,
                        c.subject, c.window_expires_at, c.channel_metadata, c.session_id
                 FROM conversations c
                 INNER JOIN bots b ON b.id = c.bot_id
                 WHERE b.organization_id = ?
                   AND c.bot_id = ?
                   AND c.channel = ?
                   AND c.channel_integration_id = ?
                   AND c.external_thread_id = ?
                   AND c.deleted_at IS NULL
                 ORDER BY c.id DESC
                 LIMIT 1'
            );
            $tStmt->execute([$organizationId, $botId, $email->channelType, $integrationId, $providerThread]);
            $row = $tStmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $row;
            }
        }

        // 3. Do NOT match solely on subject or sender email — prevents merging unrelated threads or forwarding collisions
        return null;
    }

    /**
     * Gather ordered References chain for an outbound reply in this conversation.
     *
     * @return array<int, string>
     */
    public static function getReplyHeadersForConversation(PDO $pdo, int $organizationId, int $conversationId): array
    {
        $stmt = $pdo->prepare(
            'SELECT provider_message_id, direction, internet_message_id, in_reply_to, references_json, subject, provider_thread_id
             FROM channel_email_messages
             WHERE organization_id = ?
               AND conversation_id = ?
             ORDER BY id DESC
             LIMIT 10'
        );
        $stmt->execute([$organizationId, $conversationId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $inReplyTo = null;
        $refs = [];
        $subject = '';
        $threadId = null;
        $replyToProviderMsgId = null;

        foreach ($rows as $idx => $r) {
            if ($idx === 0) {
                $inReplyTo = $r['internet_message_id'] ?: null;
                $subject = (string) ($r['subject'] ?? '');
                $threadId = $r['provider_thread_id'] ?: null;
                $decodedRefs = json_decode((string) ($r['references_json'] ?? '[]'), true);
                if (is_array($decodedRefs)) {
                    foreach ($decodedRefs as $refId) {
                        $n = NormalizedEmailMessage::normalizeRfcMessageId((string) $refId);
                        if ($n !== null && !in_array($n, $refs, true)) {
                            $refs[] = $n;
                        }
                    }
                }
            }
            if ($replyToProviderMsgId === null && ($r['direction'] ?? '') === 'inbound' && !empty($r['provider_message_id'])) {
                $replyToProviderMsgId = (string) $r['provider_message_id'];
            }
            $nSelf = NormalizedEmailMessage::normalizeRfcMessageId((string) ($r['internet_message_id'] ?? ''));
            if ($nSelf !== null && !in_array($nSelf, $refs, true)) {
                $refs[] = $nSelf;
            }
        }
        if ($replyToProviderMsgId === null && !empty($rows[0]['provider_message_id'])) {
            $replyToProviderMsgId = (string) $rows[0]['provider_message_id'];
        }

        if ($inReplyTo !== null && !in_array($inReplyTo, $refs, true)) {
            $refs[] = $inReplyTo;
        }

        // Ensure subject starts with "Re: " cleanly when non-empty
        $cleanSub = trim(str_replace(["\r", "\n"], ' ', $subject));
        if ($cleanSub !== '' && !preg_match('/^re:/i', $cleanSub)) {
            $cleanSub = 'Re: ' . $cleanSub;
        } elseif ($cleanSub === '') {
            $cleanSub = 'Re: Support Inquiry';
        }

        return [
            'in_reply_to' => $inReplyTo,
            'references' => array_slice($refs, -20),
            'subject' => $cleanSub,
            'provider_thread_id' => $threadId,
            'reply_to_provider_message_id' => $replyToProviderMsgId,
        ];
    }
}
