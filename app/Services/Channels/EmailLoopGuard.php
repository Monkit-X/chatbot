<?php

declare(strict_types=1);

namespace App\Services\Channels;

use PDO;

/**
 * Prevents automated mail loops, bounce/DSN storms, noreply responders, self-sent echoes,
 * duplicate RFC Message-ID reprocessing, and rapid ping-pong bursts while preserving legitimate customer mail.
 */
class EmailLoopGuard
{
    public const MAX_AUTO_REPLIES_PER_THREAD_WINDOW = 4;
    public const THREAD_RATE_WINDOW_SECONDS = 600;

    /**
     * Evaluate whether an inbound normalized email should be stored without triggering an AI auto-reply.
     *
     * Policy notes:
     * - `Auto-Submitted` != `no`, `Precedence: bulk|list|junk`, DSN/bounce reports, self-sender, and noreply local-parts
     *   ALWAYS suppress auto-replies.
     * - Presence of `List-Id` or `List-Unsubscribe` alone WITHOUT `Precedence: bulk|list|junk` or `Auto-Submitted`
     *   does NOT blanket-drop customer support mail relayed through helpdesk aliases.
     *
     * @return array{suppress: bool, reason: ?string}
     */
    public static function evaluateInbound(PDO $pdo, NormalizedEmailMessage $email, ?int $integrationId = null, ?int $conversationId = null): array
    {
        if ($email->direction === 'outbound') {
            return ['suppress' => true, 'reason' => 'outbound_direction'];
        }

        $fromLower = strtolower(trim($email->fromEmail));
        $mailboxLower = strtolower(trim($email->mailboxEmail));
        if ($fromLower === '' || ($mailboxLower !== '' && $fromLower === $mailboxLower)) {
            return ['suppress' => true, 'reason' => 'self_sent'];
        }

        $headers = $email->headers;

        // 1. RFC 3834 Auto-Submitted
        $autoSubmitted = strtolower(trim((string) ($headers['auto-submitted'] ?? '')));
        if ($autoSubmitted !== '' && $autoSubmitted !== 'no') {
            return ['suppress' => true, 'reason' => 'header_auto_submitted:' . mb_substr($autoSubmitted, 0, 48)];
        }

        // 2. X-Auto-Response-Suppress (Exchange / M365)
        $autoSuppress = strtolower(trim((string) ($headers['x-auto-response-suppress'] ?? '')));
        if ($autoSuppress !== '' && (str_contains($autoSuppress, 'autoreply') || str_contains($autoSuppress, 'all') || str_contains($autoSuppress, 'oof'))) {
            return ['suppress' => true, 'reason' => 'header_x_auto_response_suppress'];
        }

        // 3. Precedence header (RFC 2076 / 3834)
        $precedence = strtolower(trim((string) ($headers['precedence'] ?? '')));
        if (in_array($precedence, ['bulk', 'list', 'junk', 'auto_reply', 'auto-reply'], true)) {
            return ['suppress' => true, 'reason' => 'header_precedence:' . $precedence];
        }

        // 4. Bounce / Delivery Status Notifications (DSN)
        $returnPath = trim((string) ($headers['return-path'] ?? ''));
        $contentType = strtolower(trim((string) ($headers['content-type'] ?? '')));
        $failedRecipients = trim((string) ($headers['x-failed-recipients'] ?? ''));
        if ($returnPath === '<>' || $failedRecipients !== '' || str_contains($contentType, 'multipart/report') || str_contains($contentType, 'delivery-status')) {
            return ['suppress' => true, 'reason' => 'dsn_or_bounce'];
        }

        // 5. Known noreply / daemon sender addresses
        $localPart = explode('@', $fromLower)[0] ?? '';
        if (preg_match('/^(no[-_.]?reply|donotreply|mailer[-_.]?daemon|postmaster|bounce[s]?|auto[-_.]?reply|notifications?)$/i', $localPart)) {
            return ['suppress' => true, 'reason' => 'noreply_or_system_sender'];
        }

        // 6. Duplicate RFC Internet Message-ID or Provider Message ID within org/integration
        if ($integrationId !== null && $integrationId > 0) {
            $dupProv = $pdo->prepare(
                'SELECT id FROM channel_email_messages WHERE channel_integration_id = ? AND provider_message_id = ? LIMIT 1'
            );
            $dupProv->execute([$integrationId, $email->providerMessageId]);
            if ($dupProv->fetchColumn()) {
                return ['suppress' => true, 'reason' => 'duplicate_provider_message_id'];
            }

            if ($email->internetMessageId !== null && $email->internetMessageId !== '') {
                $orgStmt = $pdo->prepare('SELECT organization_id FROM channel_integrations WHERE id = ? LIMIT 1');
                $orgStmt->execute([$integrationId]);
                $orgId = (int) $orgStmt->fetchColumn();
                if ($orgId > 0) {
                    $dupRfc = $pdo->prepare(
                        'SELECT id FROM channel_email_messages WHERE organization_id = ? AND internet_message_id = ? AND channel_integration_id = ? LIMIT 1'
                    );
                    $dupRfc->execute([$orgId, $email->internetMessageId, $integrationId]);
                    if ($dupRfc->fetchColumn()) {
                        return ['suppress' => true, 'reason' => 'duplicate_internet_message_id'];
                    }
                }
            }
        }

        // 7. Per-thread outbound auto-reply burst guard (stops automated ping-pong across non-compliant responders)
        if ($conversationId !== null && $conversationId > 0) {
            $since = gmdate('Y-m-d H:i:s', time() - self::THREAD_RATE_WINDOW_SECONDS);
            $burstStmt = $pdo->prepare(
                'SELECT COUNT(*)
                 FROM channel_email_messages
                 WHERE conversation_id = ?
                   AND direction = "outbound"
                   AND created_at >= ?'
            );
            $burstStmt->execute([$conversationId, $since]);
            $recentOutbound = (int) $burstStmt->fetchColumn();
            if ($recentOutbound >= self::MAX_AUTO_REPLIES_PER_THREAD_WINDOW) {
                return ['suppress' => true, 'reason' => 'thread_auto_reply_rate_limit'];
            }
        }

        return ['suppress' => false, 'reason' => null];
    }
}
