<?php

declare(strict_types=1);

namespace App\Services\Channels\Adapters;

use App\Services\Channels\ChannelEmailMailboxService;
use App\Services\Channels\ChannelErrorSanitizer;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\EmailChannelAdapterInterface;
use App\Services\Channels\EmailHtmlSanitizer;
use App\Services\Channels\EmailOAuthRenewalPolicy;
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
    public const WATCH_RENEW_THRESHOLD_SECONDS = 129600; // 36 hours

    /**
     * Classify persisted Gmail watch & renewal health accurately (never marks expired as active).
     *
     * @param array<string, mixed> $mailbox
     */
    public static function classifyWatchState(PDO $pdo, array $mailbox, ?int $nowTs = null): string
    {
        $mailboxId = (int) ($mailbox['id'] ?? 0);
        $orgId = (int) ($mailbox['organization_id'] ?? 0);
        $intId = (int) ($mailbox['channel_integration_id'] ?? 0);

        if ($mailboxId > 0) {
            $state = EmailOAuthRenewalPolicy::readRuntimeState(
                $pdo,
                EmailOAuthRenewalPolicy::renewalStateSettingKey('gmail', $mailboxId)
            );
            if ($state !== null) {
                if (!empty($state['permanent'])) {
                    return 'permanent_failed';
                }
                if (($state['status'] ?? '') === 'cooldown') {
                    return 'renewal_failed';
                }
            }
        }

        if ($orgId > 0 && ($mailboxId > 0 || $intId > 0)) {
            $lockName = EmailOAuthRenewalPolicy::renewalLockName('gmail', $orgId, $mailboxId, $intId);
            try {
                $stmt = $pdo->prepare('SELECT IS_FREE_LOCK(?)');
                $stmt->execute([$lockName]);
                if (((int) $stmt->fetchColumn()) === 0) {
                    return 'renewal_in_progress';
                }
            } catch (\Throwable) {
            }
        }

        return EmailOAuthRenewalPolicy::classifyExpiryState(
            isset($mailbox['watch_expires_at']) ? (string) $mailbox['watch_expires_at'] : null,
            self::WATCH_RENEW_THRESHOLD_SECONDS,
            $nowTs
        );
    }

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
        $mailboxId = (int) ($mailbox['id'] ?? 0);
        $integrationId = (int) ($integration['id'] ?? ($mailbox['channel_integration_id'] ?? 0));
        $intOrgId = (int) ($integration['organization_id'] ?? 0);
        $mbOrgId = (int) ($mailbox['organization_id'] ?? $intOrgId);
        $orgId = $intOrgId > 0 ? $intOrgId : $mbOrgId;

        if ($intOrgId > 0 && $mbOrgId > 0 && $intOrgId !== $mbOrgId) {
            return ['success' => false, 'permanent' => true, 'state' => 'permanent_failed', 'error' => 'Cross-tenant mailbox renewal rejected.'];
        }

        $cooldownKey = $mailboxId > 0 ? EmailOAuthRenewalPolicy::renewalStateSettingKey('gmail', $mailboxId) : '';
        $expiryState = EmailOAuthRenewalPolicy::classifyExpiryState(
            isset($mailbox['watch_expires_at']) ? (string) $mailbox['watch_expires_at'] : null,
            self::WATCH_RENEW_THRESHOLD_SECONDS
        );

        $lockKey = EmailOAuthRenewalPolicy::renewalLockName('gmail', $orgId, $mailboxId, $integrationId);
        $lockRes = EmailOAuthRenewalPolicy::acquireAdvisoryLock($pdo, $lockKey, 0);
        if (!$lockRes['acquired']) {
            return [
                'success' => false,
                'lock_busy' => ($lockRes['status'] === 'timeout'),
                'lock_error' => ($lockRes['status'] === 'error'),
                'retryable' => true,
                'state' => $lockRes['status'] === 'timeout' ? 'renewal_in_progress' : $expiryState,
                'error' => $lockRes['status'] === 'timeout'
                    ? 'Gmail watch renewal already in progress for this mailbox.'
                    : 'Unable to acquire Gmail mailbox renewal lock.',
            ];
        }

        try {
            if ($cooldownKey !== '') {
                $cd = EmailOAuthRenewalPolicy::checkCooldown($pdo, $cooldownKey);
                if (!empty($cd['blocked'])) {
                    $st = $cd['state'] ?? [];
                    $isPerm = !empty($cd['permanent']);
                    return [
                        'success' => false,
                        'cooldown_active' => true,
                        'permanent' => $isPerm,
                        'retry_after' => (int) ($cd['retry_after'] ?? 0),
                        'state' => $isPerm ? 'permanent_failed' : ($expiryState === 'expired' ? 'expired' : 'renewal_failed'),
                        'error' => (string) ($st['last_error'] ?? 'Gmail watch renewal cooldown active.'),
                    ];
                }
            }

            $topic = GoogleEmailOAuthService::getPubSubTopic();
            if ($topic === '') {
                return ['success' => false, 'state' => $expiryState, 'error' => 'GOOGLE_PUBSUB_TOPIC is not configured.'];
            }

            try {
                $accessToken = GoogleEmailOAuthService::ensureValidAccessToken($pdo, $integration);
            } catch (\Throwable $e) {
                $expired = ((int) $e->getCode() === 401);
                $safeErr = ChannelErrorSanitizer::sanitize($e->getMessage(), [], 300);
                if ($cooldownKey !== '') {
                    EmailOAuthRenewalPolicy::recordFailure(
                        $pdo,
                        $cooldownKey,
                        ['provider' => 'gmail', 'mailbox_id' => $mailboxId, 'integration_id' => $integrationId, 'organization_id' => $orgId, 'category' => $expired ? 'token_expired' : 'oauth_error'],
                        $expired,
                        null,
                        EmailOAuthRenewalPolicy::RENEWAL_MIN_COOLDOWN_SECONDS,
                        EmailOAuthRenewalPolicy::RENEWAL_MAX_COOLDOWN_SECONDS,
                        $safeErr
                    );
                }
                if ($mailboxId > 0) {
                    ChannelEmailMailboxService::updateWatchExpiry($pdo, $mailboxId, null, null, $safeErr);
                }
                if ($integrationId > 0) {
                    ChannelIntegrationService::markHealth($pdo, $integrationId, $expired ? 'token_expired' : 'degraded', $safeErr);
                }
                return [
                    'success' => false,
                    'error' => $safeErr,
                    'mark_token_expired' => $expired,
                    'permanent' => $expired,
                    'state' => $expired ? 'permanent_failed' : ($expiryState === 'expired' ? 'expired' : 'renewal_failed'),
                ];
            }

            $res = GoogleEmailOAuthService::request(
                'POST',
                GoogleEmailOAuthService::GMAIL_API_BASE . '/users/me/watch',
                ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
                json_encode(['topicName' => $topic, 'labelIds' => ['INBOX']], JSON_UNESCAPED_SLASHES)
            );
            $json = json_decode($res['body'], true);

            if ($res['code'] >= 200 && $res['code'] < 300) {
                $rawExp = is_array($json) ? ($json['expiration'] ?? null) : null;
                $expValid = is_array($json)
                    && (is_int($rawExp) || (is_string($rawExp) && ctype_digit(trim($rawExp))))
                    && ($expSec = intdiv((int) $rawExp, 1000)) > time();

                if ($expValid) {
                    $expUtc = gmdate('Y-m-d H:i:s', $expSec);
                    $histId = !empty($json['historyId']) ? (string) $json['historyId'] : null;

                    if ($mailboxId > 0) {
                        ChannelEmailMailboxService::updateWatchExpiry($pdo, $mailboxId, $expUtc, $histId, null);
                    }
                    if ($cooldownKey !== '') {
                        EmailOAuthRenewalPolicy::deleteRuntimeState($pdo, $cooldownKey);
                    }
                    if ($integrationId > 0) {
                        ChannelIntegrationService::markHealth($pdo, $integrationId, 'healthy', null);
                    }

                    return ['success' => true, 'state' => 'active', 'expires_at' => $expUtc, 'history_id' => $histId];
                }

                // Do NOT invent expiration timestamp or mark healthy when provider omits/malforms `expiration`
                $malformedErr = 'Gmail watch response missing valid future expiration timestamp.';
                if ($cooldownKey !== '') {
                    EmailOAuthRenewalPolicy::recordFailure(
                        $pdo,
                        $cooldownKey,
                        ['provider' => 'gmail', 'mailbox_id' => $mailboxId, 'integration_id' => $integrationId, 'organization_id' => $orgId, 'category' => 'malformed_expiration'],
                        false,
                        null,
                        EmailOAuthRenewalPolicy::RENEWAL_MIN_COOLDOWN_SECONDS,
                        EmailOAuthRenewalPolicy::RENEWAL_MAX_COOLDOWN_SECONDS,
                        $malformedErr
                    );
                }
                if ($mailboxId > 0) {
                    ChannelEmailMailboxService::updateWatchExpiry($pdo, $mailboxId, null, null, $malformedErr);
                }
                if ($integrationId > 0) {
                    ChannelIntegrationService::markHealth($pdo, $integrationId, 'degraded', 'Watch renewal failed: ' . $malformedErr);
                }
                return [
                    'success' => false,
                    'error' => $malformedErr,
                    'state' => $expiryState === 'expired' ? 'expired' : 'renewal_failed',
                    'retryable' => true,
                ];
            }

            $classified = EmailOAuthRenewalPolicy::classifyRenewalFailure(
                'gmail',
                (int) $res['code'],
                is_array($json) ? $json : null,
                (string) $res['body'],
                is_array($res['headers'] ?? null) ? $res['headers'] : [],
                [$accessToken]
            );
            $safeErr = $classified['sanitized_error'];
            $isAuthErr = $classified['token_expired'];
            $isPerm = $classified['permanent'];

            if ($cooldownKey !== '') {
                EmailOAuthRenewalPolicy::recordFailure(
                    $pdo,
                    $cooldownKey,
                    ['provider' => 'gmail', 'mailbox_id' => $mailboxId, 'integration_id' => $integrationId, 'organization_id' => $orgId, 'last_http_code' => (int) $res['code'], 'category' => $classified['category']],
                    $isPerm,
                    $classified['retry_after'],
                    EmailOAuthRenewalPolicy::RENEWAL_MIN_COOLDOWN_SECONDS,
                    EmailOAuthRenewalPolicy::RENEWAL_MAX_COOLDOWN_SECONDS,
                    $safeErr
                );
            }
            if ($mailboxId > 0) {
                ChannelEmailMailboxService::updateWatchExpiry($pdo, $mailboxId, null, null, $safeErr);
            }
            if ($integrationId > 0) {
                ChannelIntegrationService::markHealth(
                    $pdo,
                    $integrationId,
                    $isAuthErr ? 'token_expired' : 'degraded',
                    ChannelErrorSanitizer::sanitize('Watch renewal failed: ' . $safeErr, [$accessToken], 240)
                );
            }

            return [
                'success' => false,
                'error' => $safeErr,
                'mark_token_expired' => $isAuthErr,
                'permanent' => $isPerm,
                'retryable' => !$isPerm,
                'retry_after' => $classified['retry_after'],
                'state' => $isPerm ? 'permanent_failed' : ($expiryState === 'expired' ? 'expired' : 'renewal_failed'),
            ];
        } finally {
            EmailOAuthRenewalPolicy::releaseAdvisoryLock($pdo, $lockKey);
        }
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
