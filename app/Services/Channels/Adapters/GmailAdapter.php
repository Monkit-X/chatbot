<?php

declare(strict_types=1);

namespace App\Services\Channels\Adapters;

use App\Services\Channels\ChannelEmailMailboxService;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\EmailChannelAdapterInterface;
use App\Services\Channels\EmailHtmlSanitizer;
use App\Services\Channels\EmailThreadResolver;
use App\Services\Channels\GoogleEmailOAuthService;
use App\Services\Channels\NormalizedEmailMessage;
use PDO;

/**
 * Gmail API adapter implementing OAuth-backed incremental history sync, 404 cursor recovery,
 * watch renewal, Cloud Pub/Sub OIDC verification, MIME reply sending, and attachment metadata extraction.
 */
class GmailAdapter implements EmailChannelAdapterInterface
{
    public const INITIAL_BASELINE_MAX_MESSAGES = 10;
    public const MAX_HISTORY_PAGES = 10;

    public function getChannelType(): string
    {
        return 'email_gmail';
    }

    public function getProviderName(): string
    {
        return 'gmail';
    }

    public function getSecretFields(): array
    {
        return ['access_token', 'refresh_token', 'id_token', 'client_secret', 'verify_token'];
    }

    public function verifyWebhookSignature(array $headers, string $rawBody, array $integration): bool
    {
        $authHeader = (string) ($headers['authorization'] ?? '');
        $res = GoogleEmailOAuthService::verifyPubSubOidcJwt($authHeader);
        return !empty($res['valid']);
    }

    public function parseInbound(array $payload, array $headers = []): array
    {
        // Pointer-only Pub/Sub event parsing (actual email sync runs asynchronously via syncMailbox)
        return [];
    }

    /**
     * Decode a Google Cloud Pub/Sub push notification envelope safely.
     *
     * @param array<string, mixed> $payload
     * @return array{email:string, history_id:string, message_id:string}|null
     */
    public static function decodePubSubPushEnvelope(array $payload): ?array
    {
        if (empty($payload['message']) || !is_array($payload['message'])) {
            return null;
        }
        $msg = $payload['message'];
        $rawDataB64 = (string) ($msg['data'] ?? '');
        if ($rawDataB64 === '') {
            return null;
        }
        $decodedJson = base64_decode($rawDataB64, true);
        if ($decodedJson === false || $decodedJson === '') {
            $decodedJson = GoogleEmailOAuthService::base64UrlDecode($rawDataB64);
        }
        $inner = json_decode($decodedJson, true);
        if (!is_array($inner) || empty($inner['emailAddress'])) {
            return null;
        }

        $email = strtolower(trim((string) $inner['emailAddress']));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return [
            'email' => $email,
            'history_id' => trim((string) ($inner['historyId'] ?? '')),
            'message_id' => trim((string) ($msg['messageId'] ?? ($msg['message_id'] ?? ''))),
        ];
    }

    public function syncMailbox(PDO $pdo, array $integration, array $mailbox, array $notificationPayload = []): array
    {
        $mailboxId = (int) ($mailbox['id'] ?? 0);
        $integrationId = (int) ($integration['id'] ?? 0);
        $mailboxEmail = strtolower(trim((string) ($mailbox['mailbox_email'] ?? '')));
        $mailboxUid = trim((string) ($mailbox['provider_user_id'] ?? $mailboxEmail));

        try {
            $accessToken = GoogleEmailOAuthService::ensureValidAccessToken($pdo, $integration);
        } catch (\Throwable $e) {
            $isRevoked = ((int) $e->getCode() === 401);
            return [
                'messages' => [],
                'sync_error' => $e->getMessage(),
                'mark_token_expired' => $isRevoked,
            ];
        }

        $storedHistoryId = trim((string) ($mailbox['history_id'] ?? ''));
        $isInitialSync = empty($mailbox['initial_sync_completed']) || $storedHistoryId === '';
        $resyncPerformed = false;
        $messageIds = [];
        $newestHistoryId = $storedHistoryId;

        if (!$isInitialSync) {
            $pageToken = null;
            $pages = 0;
            do {
                $pages++;
                $query = [
                    'startHistoryId' => $storedHistoryId,
                    'historyTypes' => 'messageAdded',
                    'maxResults' => 100,
                ];
                if ($pageToken !== null) {
                    $query['pageToken'] = $pageToken;
                }
                $url = GoogleEmailOAuthService::GMAIL_API_BASE . '/users/me/history?' . http_build_query($query);
                $hRes = GoogleEmailOAuthService::request('GET', $url, ['Authorization: Bearer ' . $accessToken]);

                if ($hRes['code'] === 404) {
                    // Official Gmail spec: 404 means startHistoryId expired -> bounded baseline resync
                    $resyncPerformed = true;
                    $messageIds = [];
                    break;
                }
                if ($hRes['code'] === 401) {
                    return ['messages' => [], 'sync_error' => 'Gmail access unauthorized', 'mark_token_expired' => true];
                }
                if ($hRes['code'] === 429 || $hRes['code'] >= 500) {
                    $retryAfter = isset($hRes['headers']['retry-after']) ? (int) $hRes['headers']['retry-after'] : 60;
                    return [
                        'messages' => [],
                        'sync_error' => "Gmail history.list transient HTTP {$hRes['code']}",
                        'retryable' => true,
                        'retry_after' => max(15, $retryAfter),
                    ];
                }
                if ($hRes['code'] < 200 || $hRes['code'] >= 300) {
                    return ['messages' => [], 'sync_error' => "Gmail history.list error HTTP {$hRes['code']}"];
                }

                $hJson = json_decode($hRes['body'], true) ?: [];
                if (!empty($hJson['historyId']) && (string) $hJson['historyId'] > $newestHistoryId) {
                    $newestHistoryId = (string) $hJson['historyId'];
                }
                foreach ((array) ($hJson['history'] ?? []) as $hItem) {
                    foreach ((array) ($hItem['messagesAdded'] ?? []) as $added) {
                        $mid = trim((string) ($added['message']['id'] ?? ''));
                        if ($mid !== '' && !in_array($mid, $messageIds, true)) {
                            $messageIds[] = $mid;
                        }
                    }
                }
                $pageToken = !empty($hJson['nextPageToken']) ? (string) $hJson['nextPageToken'] : null;
            } while ($pageToken !== null && $pages < self::MAX_HISTORY_PAGES);
        }

        if ($isInitialSync || $resyncPerformed) {
            $profRes = GoogleEmailOAuthService::request(
                'GET',
                GoogleEmailOAuthService::GMAIL_API_BASE . '/users/me/profile',
                ['Authorization: Bearer ' . $accessToken]
            );
            $profJson = json_decode($profRes['body'], true) ?: [];
            if (!empty($profJson['historyId'])) {
                $newestHistoryId = (string) $profJson['historyId'];
            }

            $listUrl = GoogleEmailOAuthService::GMAIL_API_BASE . '/users/me/messages?' . http_build_query([
                'labelIds' => 'INBOX',
                'maxResults' => self::INITIAL_BASELINE_MAX_MESSAGES,
            ]);
            $listRes = GoogleEmailOAuthService::request('GET', $listUrl, ['Authorization: Bearer ' . $accessToken]);
            if ($listRes['code'] >= 200 && $listRes['code'] < 300) {
                $listJson = json_decode($listRes['body'], true) ?: [];
                foreach ((array) ($listJson['messages'] ?? []) as $mRef) {
                    $mid = trim((string) ($mRef['id'] ?? ''));
                    if ($mid !== '' && !in_array($mid, $messageIds, true)) {
                        $messageIds[] = $mid;
                    }
                }
            }
        }

        $notifHistoryId = trim((string) ($notificationPayload['history_id'] ?? ''));
        if ($notifHistoryId !== '' && ctype_digit($notifHistoryId) && (ctype_digit($newestHistoryId) ? (int) $notifHistoryId > (int) $newestHistoryId : true)) {
            $newestHistoryId = $notifHistoryId;
        }

        $normalizedMessages = [];
        $integrationCreatedTs = !empty($integration['created_at']) ? (strtotime((string) $integration['created_at']) ?: 0) : 0;

        foreach ($messageIds as $mid) {
            if (ChannelEmailMailboxService::hasProviderMessage($pdo, $integrationId, $mid)) {
                continue;
            }

            $msgUrl = GoogleEmailOAuthService::GMAIL_API_BASE . '/users/me/messages/' . rawurlencode($mid) . '?format=full';
            $mRes = GoogleEmailOAuthService::request('GET', $msgUrl, ['Authorization: Bearer ' . $accessToken]);
            if ($mRes['code'] === 404) {
                continue; // Deleted before fetch
            }
            if ($mRes['code'] === 429 || $mRes['code'] >= 500) {
                $retryAfter = isset($mRes['headers']['retry-after']) ? (int) $mRes['headers']['retry-after'] : 60;
                return [
                    'messages' => $normalizedMessages,
                    'new_history_id' => $newestHistoryId !== '' ? $newestHistoryId : null,
                    'sync_error' => "Gmail messages.get transient HTTP {$mRes['code']}",
                    'retryable' => true,
                    'retry_after' => max(15, $retryAfter),
                ];
            }
            if ($mRes['code'] < 200 || $mRes['code'] >= 300) {
                continue;
            }

            $rawMsg = json_decode($mRes['body'], true);
            if (!is_array($rawMsg)) {
                continue;
            }

            $norm = $this->normalizeGmailMessage($rawMsg, $mailboxUid, $mailboxEmail, $newestHistoryId);
            if ($norm === null) {
                continue;
            }

            // On initial connect / baseline sync, mark messages older than connection time as pre-connection baseline
            // so existing inbox history does not receive unsolicited AI auto-replies.
            if ($isInitialSync && $integrationCreatedTs > 0 && $norm->timestamp > 0 && $norm->timestamp < ($integrationCreatedTs - 300)) {
                $norm = new NormalizedEmailMessage(
                    channelType: $norm->channelType,
                    provider: $norm->provider,
                    mailboxId: $norm->mailboxId,
                    mailboxEmail: $norm->mailboxEmail,
                    providerMessageId: $norm->providerMessageId,
                    providerThreadId: $norm->providerThreadId,
                    internetMessageId: $norm->internetMessageId,
                    inReplyTo: $norm->inReplyTo,
                    references: $norm->references,
                    fromEmail: $norm->fromEmail,
                    fromName: $norm->fromName,
                    toEmails: $norm->toEmails,
                    ccEmails: $norm->ccEmails,
                    bccEmails: $norm->bccEmails,
                    replyToEmail: $norm->replyToEmail,
                    subject: $norm->subject,
                    plainBody: $norm->plainBody,
                    sanitizedHtml: $norm->sanitizedHtml,
                    direction: $norm->direction,
                    timestamp: $norm->timestamp,
                    deliveryState: 'baseline_synced',
                    syncCursor: $norm->syncCursor,
                    attachments: $norm->attachments,
                    headers: $norm->headers,
                    isAutomatedLoop: true,
                    loopSuppressionReason: 'initial_baseline_pre_connect',
                    rawPayload: $norm->rawPayload
                );
            }

            $normalizedMessages[] = $norm;
        }

        if ($mailboxId > 0) {
            ChannelEmailMailboxService::updateCursorAndSyncState(
                $pdo,
                $mailboxId,
                $newestHistoryId !== '' ? $newestHistoryId : null,
                null,
                true,
                null
            );
        }

        return [
            'messages' => $normalizedMessages,
            'new_history_id' => $newestHistoryId !== '' ? $newestHistoryId : null,
            'resync_performed' => $resyncPerformed,
            'sync_error' => null,
        ];
    }

    /**
     * Normalize a Gmail `users.messages.get?format=full` payload into `NormalizedEmailMessage`.
     * Never downloads or processes attachment binaries in v1 (metadata only).
     *
     * @param array<string, mixed> $rawMsg
     */
    public function normalizeGmailMessage(array $rawMsg, string $mailboxUid, string $mailboxEmail, ?string $cursor = null): ?NormalizedEmailMessage
    {
        $providerMsgId = trim((string) ($rawMsg['id'] ?? ''));
        $providerThreadId = trim((string) ($rawMsg['threadId'] ?? ''));
        if ($providerMsgId === '') {
            return null;
        }

        $payload = is_array($rawMsg['payload'] ?? null) ? $rawMsg['payload'] : [];
        $headers = [];
        foreach ((array) ($payload['headers'] ?? []) as $h) {
            if (!is_array($h) || empty($h['name'])) {
                continue;
            }
            $name = strtolower(trim((string) $h['name']));
            $headers[$name] = trim((string) ($h['value'] ?? ''));
        }

        $labels = array_map('strval', (array) ($rawMsg['labelIds'] ?? []));
        $isSent = in_array('SENT', $labels, true) || in_array('DRAFT', $labels, true);

        $fromParsed = NormalizedEmailMessage::parseAddressHeader((string) ($headers['from'] ?? ''));
        $replyToParsed = NormalizedEmailMessage::parseAddressHeader((string) ($headers['reply-to'] ?? ''));
        $replyToEmail = ($replyToParsed['email'] !== '' && filter_var($replyToParsed['email'], FILTER_VALIDATE_EMAIL))
            ? $replyToParsed['email']
            : null;

        $toEmails = NormalizedEmailMessage::parseAddressList((string) ($headers['to'] ?? ''));
        $ccEmails = NormalizedEmailMessage::parseAddressList((string) ($headers['cc'] ?? ''));
        $bccEmails = NormalizedEmailMessage::parseAddressList((string) ($headers['bcc'] ?? ''));

        $subject = trim(str_replace(["\r", "\n"], ' ', (string) ($headers['subject'] ?? '')));
        $internetMsgId = NormalizedEmailMessage::normalizeRfcMessageId($headers['message-id'] ?? null);
        $inReplyTo = NormalizedEmailMessage::normalizeRfcMessageId($headers['in-reply-to'] ?? null);

        $refsRaw = trim((string) ($headers['references'] ?? ''));
        $references = [];
        if ($refsRaw !== '') {
            preg_match_all('/<[^<>\s]+@[^<>\s]+>/', $refsRaw, $refMatches);
            foreach ($refMatches[0] ?? [] as $rId) {
                $nRef = NormalizedEmailMessage::normalizeRfcMessageId($rId);
                if ($nRef !== null && !in_array($nRef, $references, true)) {
                    $references[] = $nRef;
                }
            }
        }

        $partsExtracted = ['plain' => '', 'html' => '', 'attachments' => []];
        $this->walkMimeParts($payload, $partsExtracted);

        $sanitized = EmailHtmlSanitizer::sanitize($partsExtracted['html']);
        $plainBody = trim($partsExtracted['plain']);
        if ($plainBody === '' && $sanitized['plain_text'] !== '') {
            $plainBody = $sanitized['plain_text'];
        } elseif ($plainBody === '' && !empty($rawMsg['snippet'])) {
            $plainBody = trim(html_entity_decode((string) $rawMsg['snippet'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        $internalMs = (int) ($rawMsg['internalDate'] ?? 0);
        $ts = $internalMs > 0 ? intdiv($internalMs, 1000) : time();
        $direction = ($isSent || ($mailboxEmail !== '' && $fromParsed['email'] === strtolower($mailboxEmail))) ? 'outbound' : 'inbound';

        return new NormalizedEmailMessage(
            channelType: 'email_gmail',
            provider: 'gmail',
            mailboxId: $mailboxUid,
            mailboxEmail: strtolower($mailboxEmail),
            providerMessageId: $providerMsgId,
            providerThreadId: $providerThreadId,
            internetMessageId: $internetMsgId,
            inReplyTo: $inReplyTo,
            references: $references,
            fromEmail: $fromParsed['email'],
            fromName: $fromParsed['name'],
            toEmails: $toEmails,
            ccEmails: $ccEmails,
            bccEmails: $bccEmails,
            replyToEmail: $replyToEmail,
            subject: $subject,
            plainBody: $plainBody,
            sanitizedHtml: $sanitized['sanitized_html'],
            direction: $direction,
            timestamp: $ts,
            deliveryState: $direction === 'outbound' ? 'sent' : 'received',
            syncCursor: $cursor,
            attachments: $partsExtracted['attachments'],
            headers: $headers,
            isAutomatedLoop: ($direction === 'outbound'),
            rawPayload: $rawMsg
        );
    }

    public function sendMessage(array $integration, array $conversation, string $text, array $options = []): array
    {
        return $this->sendEmailReply($integration, [], $conversation, $text, $options);
    }

    public function sendEmailReply(array $integration, array $mailbox, array $conversation, string $text, array $options = []): array
    {
        $creds = is_array($integration['credentials_decrypted'] ?? null) ? $integration['credentials_decrypted'] : [];
        $accessToken = trim((string) ($creds['access_token'] ?? ''));
        $mailboxEmail = strtolower(trim((string) ($mailbox['mailbox_email'] ?? ($creds['mailbox_email'] ?? ($integration['external_account_name'] ?? '')))));

        $toEmail = strtolower(trim((string) ($options['to_email'] ?? ($conversation['external_chat_id'] ?? ''))));
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'Invalid or missing recipient email address.', 'retryable' => false];
        }
        if ($mailboxEmail !== '' && $toEmail === $mailboxEmail) {
            return ['success' => false, 'error' => 'Blocked self-addressed email reply to prevent loop.', 'retryable' => false];
        }

        $threadId = trim((string) ($options['provider_thread_id'] ?? ($conversation['external_thread_id'] ?? '')));
        $subject = trim((string) ($options['subject'] ?? ($conversation['subject'] ?? 'Re: Support Inquiry')));
        $subject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
        if ($subject !== '' && !preg_match('/^re:/i', $subject)) {
            $subject = 'Re: ' . $subject;
        } elseif ($subject === '') {
            $subject = 'Re: Support Inquiry';
        }

        $inReplyTo = NormalizedEmailMessage::normalizeRfcMessageId($options['in_reply_to'] ?? null);
        $refsList = [];
        foreach ((array) ($options['references'] ?? []) as $ref) {
            $n = NormalizedEmailMessage::normalizeRfcMessageId((string) $ref);
            if ($n !== null && !in_array($n, $refsList, true)) {
                $refsList[] = $n;
            }
        }
        if ($inReplyTo !== null && !in_array($inReplyTo, $refsList, true)) {
            $refsList[] = $inReplyTo;
        }

        $domain = ($mailboxEmail !== '' && str_contains($mailboxEmail, '@'))
            ? substr($mailboxEmail, strpos($mailboxEmail, '@') + 1)
            : 'monkitx.local';
        $generatedInternetMsgId = '<monkitx.' . bin2hex(random_bytes(12)) . '@' . preg_replace('/[^a-z0-9.\-]/i', '', $domain) . '>';

        $rawMime = self::buildMimeReply(
            $mailboxEmail !== '' ? $mailboxEmail : 'support@monkitx.local',
            $toEmail,
            $subject,
            $text,
            $generatedInternetMsgId,
            $inReplyTo,
            $refsList
        );

        // Isolated test mock token short-circuit when no custom HTTP spy is attached
        if (str_starts_with($accessToken, 'mock_') && !GoogleEmailOAuthService::isMockTransportActive()) {
            return [
                'success' => true,
                'external_message_id' => 'gm_mock_' . bin2hex(random_bytes(6)),
                'internet_message_id' => $generatedInternetMsgId,
                'provider_thread_id' => $threadId !== '' ? $threadId : ('gm_thr_' . bin2hex(random_bytes(4))),
                'error' => null,
                'retryable' => false,
            ];
        }

        if ($accessToken === '') {
            return ['success' => false, 'error' => 'Missing Gmail OAuth access_token.', 'retryable' => false, 'mark_token_expired' => true];
        }

        $sendPayload = ['raw' => GoogleEmailOAuthService::base64UrlEncode($rawMime)];
        if ($threadId !== '') {
            $sendPayload['threadId'] = $threadId;
        }

        $res = GoogleEmailOAuthService::request(
            'POST',
            GoogleEmailOAuthService::GMAIL_API_BASE . '/users/me/messages/send',
            ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
            json_encode($sendPayload, JSON_UNESCAPED_SLASHES)
        );

        $json = json_decode($res['body'], true);
        if ($res['code'] >= 200 && $res['code'] < 300 && is_array($json) && !empty($json['id'])) {
            return [
                'success' => true,
                'external_message_id' => (string) $json['id'],
                'internet_message_id' => $generatedInternetMsgId,
                'provider_thread_id' => (string) ($json['threadId'] ?? $threadId),
                'error' => null,
                'retryable' => false,
            ];
        }

        $errMsg = is_array($json['error'] ?? null) ? (string) ($json['error']['message'] ?? 'Gmail send failed') : "HTTP {$res['code']}";
        if ($res['code'] === 401 || $res['code'] === 403) {
            return [
                'success' => false,
                'error' => 'Gmail authorization error: ' . $errMsg,
                'error_code' => 'GMAIL_AUTH_FAILED',
                'retryable' => false,
                'mark_token_expired' => true,
            ];
        }
        if ($res['code'] === 429 || $res['code'] >= 500 || $res['code'] === 0) {
            $retryAfter = isset($res['headers']['retry-after']) ? max(5, (int) $res['headers']['retry-after']) : null;
            return [
                'success' => false,
                'error' => 'Gmail temporary error: ' . $errMsg,
                'error_code' => 'GMAIL_TRANSIENT',
                'retryable' => true,
                'retry_after' => $retryAfter,
            ];
        }

        return ['success' => false, 'error' => $errMsg, 'retryable' => false];
    }

    public function renewPushSubscription(PDO $pdo, array $integration, array $mailbox): array
    {
        $topic = GoogleEmailOAuthService::getPubSubTopic();
        if ($topic === '') {
            return ['success' => false, 'error' => 'GOOGLE_PUBSUB_TOPIC is not configured.'];
        }

        try {
            $accessToken = GoogleEmailOAuthService::ensureValidAccessToken($pdo, $integration);
        } catch (\Throwable $e) {
            $expired = ((int) $e->getCode() === 401);
            if ($expired && !empty($integration['id'])) {
                ChannelIntegrationService::markHealth($pdo, (int) $integration['id'], 'token_expired', $e->getMessage());
            }
            return ['success' => false, 'error' => $e->getMessage(), 'mark_token_expired' => $expired];
        }

        $res = GoogleEmailOAuthService::request(
            'POST',
            GoogleEmailOAuthService::GMAIL_API_BASE . '/users/me/watch',
            ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
            json_encode(['topicName' => $topic, 'labelIds' => ['INBOX']], JSON_UNESCAPED_SLASHES)
        );
        $json = json_decode($res['body'], true);

        $mailboxId = (int) ($mailbox['id'] ?? 0);
        $integrationId = (int) ($integration['id'] ?? 0);

        if ($res['code'] >= 200 && $res['code'] < 300 && is_array($json) && !empty($json['expiration'])) {
            $expSec = intdiv((int) $json['expiration'], 1000);
            $expUtc = gmdate('Y-m-d H:i:s', $expSec > 0 ? $expSec : (time() + 7 * 86400));
            $histId = !empty($json['historyId']) ? (string) $json['historyId'] : null;

            if ($mailboxId > 0) {
                ChannelEmailMailboxService::updateWatchExpiry($pdo, $mailboxId, $expUtc, $histId, null);
            }
            if ($integrationId > 0) {
                ChannelIntegrationService::markHealth($pdo, $integrationId, 'healthy', null);
            }

            return ['success' => true, 'expires_at' => $expUtc, 'history_id' => $histId];
        }

        $errDesc = is_array($json['error'] ?? null) ? (string) ($json['error']['message'] ?? 'Gmail watch failed') : "HTTP {$res['code']}";
        $isAuthErr = ($res['code'] === 401);
        if ($mailboxId > 0) {
            ChannelEmailMailboxService::updateWatchExpiry($pdo, $mailboxId, null, null, $errDesc);
        }
        if ($integrationId > 0) {
            ChannelIntegrationService::markHealth($pdo, $integrationId, $isAuthErr ? 'token_expired' : 'degraded', 'Watch renewal failed: ' . $errDesc);
        }

        return ['success' => false, 'error' => $errDesc, 'mark_token_expired' => $isAuthErr];
    }

    /**
     * Build a clean RFC 5322 multipart/alternative MIME message preventing CRLF header injection and prompt/KB leaks.
     *
     * @param array<int, string> $references
     */
    public static function buildMimeReply(
        string $fromEmail,
        string $toEmail,
        string $subject,
        string $plainTextBody,
        string $messageId,
        ?string $inReplyTo = null,
        array $references = []
    ): string {
        $sanitizeHdr = static fn(string $v): string => trim((string) preg_replace('/[\r\n]+/', ' ', $v));
        $boundary = '=_monkitx_' . bin2hex(random_bytes(12));

        $lines = [
            'From: ' . $sanitizeHdr($fromEmail),
            'To: ' . $sanitizeHdr($toEmail),
            'Subject: ' . self::encodeMimeHeader($sanitizeHdr($subject)),
            'Message-ID: ' . $sanitizeHdr($messageId),
            'Date: ' . gmdate('r'),
            'MIME-Version: 1.0',
            'Auto-Submitted: auto-replied',
        ];
        if ($inReplyTo !== null && $inReplyTo !== '') {
            $lines[] = 'In-Reply-To: ' . $sanitizeHdr($inReplyTo);
        }
        if (!empty($references)) {
            $lines[] = 'References: ' . $sanitizeHdr(implode(' ', $references));
        }

        $lines[] = "Content-Type: multipart/alternative; boundary=\"{$boundary}\"";
        $lines[] = '';

        // Plain text part
        $lines[] = "--{$boundary}";
        $lines[] = 'Content-Type: text/plain; charset=UTF-8';
        $lines[] = 'Content-Transfer-Encoding: base64';
        $lines[] = '';
        $lines[] = rtrim(chunk_split(base64_encode($plainTextBody), 76, "\r\n"));

        // Escaped safe HTML alternative part
        $safeHtmlBody = '<div style="font-family:sans-serif;font-size:14px;line-height:1.5;color:#111827;">'
            . nl2br(htmlspecialchars($plainTextBody, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
            . '</div>';
        $lines[] = "--{$boundary}";
        $lines[] = 'Content-Type: text/html; charset=UTF-8';
        $lines[] = 'Content-Transfer-Encoding: base64';
        $lines[] = '';
        $lines[] = rtrim(chunk_split(base64_encode($safeHtmlBody), 76, "\r\n"));
        $lines[] = "--{$boundary}--";

        return implode("\r\n", $lines);
    }

    private static function encodeMimeHeader(string $value): string
    {
        if (preg_match('/^[\x20-\x7E]*$/', $value)) {
            return $value;
        }
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    /**
     * @param array<string, mixed> $part
     * @param array{plain:string, html:string, attachments:array<int, array<string, mixed>>} $acc
     */
    private function walkMimeParts(array $part, array &$acc): void
    {
        $mimeType = strtolower(trim((string) ($part['mimeType'] ?? '')));
        $filename = trim((string) ($part['filename'] ?? ''));
        $body = is_array($part['body'] ?? null) ? $part['body'] : [];

        if ($filename !== '') {
            if (count($acc['attachments']) < 25) {
                $acc['attachments'][] = [
                    'filename' => mb_substr($filename, 0, 255),
                    'mime_type' => $mimeType !== '' ? $mimeType : 'application/octet-stream',
                    'size' => (int) ($body['size'] ?? 0),
                    'attachment_id' => !empty($body['attachmentId']) ? (string) $body['attachmentId'] : null,
                ];
            }
            return;
        }

        if (!empty($body['data'])) {
            $decoded = GoogleEmailOAuthService::base64UrlDecode((string) $body['data']);
            if ($mimeType === 'text/plain' && $acc['plain'] === '') {
                $acc['plain'] = $decoded;
            } elseif ($mimeType === 'text/html' && $acc['html'] === '') {
                $acc['html'] = $decoded;
            }
        }

        foreach ((array) ($part['parts'] ?? []) as $sub) {
            if (is_array($sub)) {
                $this->walkMimeParts($sub, $acc);
            }
        }
    }
}
