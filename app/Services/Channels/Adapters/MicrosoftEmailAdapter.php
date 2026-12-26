<?php

declare(strict_types=1);

namespace App\Services\Channels\Adapters;

use App\Services\Channels\ChannelEmailMailboxService;
use App\Services\Channels\ChannelErrorSanitizer;
use App\Services\Channels\ChannelIntegrationService;
use App\Services\Channels\EmailChannelAdapterInterface;
use App\Services\Channels\EmailHtmlSanitizer;
use App\Services\Channels\EmailOAuthRenewalPolicy;
use App\Services\Channels\MicrosoftEmailOAuthService;
use App\Services\Channels\NormalizedEmailMessage;
use PDO;

/**
 * Microsoft 365 / Outlook Graph API Mail adapter (`email_microsoft`).
 *
 * Implements:
 *  - `/me/mailFolders('Inbox')/messages/delta` sync with `@odata.nextLink` pagination & `@odata.deltaLink` persistence
 *  - HTTP 410 delta cursor expiration recovery via full baseline resync
 *  - Graph Change Notifications + Lifecycle subscription create/renew (`PATCH`/`POST /v1.0/subscriptions`)
 *  - Attachment metadata-only inspection (never downloads binaries)
 *  - Thread-preserving `/me/messages/{id}/reply` + `/me/sendMail` fallback with CRLF safety & retry handling
 */
class MicrosoftEmailAdapter implements EmailChannelAdapterInterface
{
    public const MAX_DELTA_PAGES = 10;
    public const SUBSCRIPTION_RENEW_MINUTES = 4320; // 72 hours (well within Graph 10,080 min limit)
    public const SUBSCRIPTION_RENEW_THRESHOLD_SECONDS = 86400; // 24 hours

    /**
     * Classify persisted Microsoft Graph subscription & renewal state accurately:
     * active | expiring | expired | missing | renewal_in_progress | renewal_failed | permanent_failed.
     *
     * @param array<string, mixed> $mailbox
     */
    public static function classifySubscriptionState(PDO $pdo, array $mailbox, ?int $nowTs = null): string
    {
        $mailboxId = (int) ($mailbox['id'] ?? 0);
        $orgId = (int) ($mailbox['organization_id'] ?? 0);
        $intId = (int) ($mailbox['channel_integration_id'] ?? 0);

        if ($mailboxId > 0) {
            $state = EmailOAuthRenewalPolicy::readRuntimeState(
                $pdo,
                EmailOAuthRenewalPolicy::renewalStateSettingKey('microsoft', $mailboxId)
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
            $lockName = EmailOAuthRenewalPolicy::renewalLockName('microsoft', $orgId, $mailboxId, $intId);
            try {
                $stmt = $pdo->prepare('SELECT IS_FREE_LOCK(?)');
                $stmt->execute([$lockName]);
                if (((int) $stmt->fetchColumn()) === 0) {
                    return 'renewal_in_progress';
                }
            } catch (\Throwable) {
            }
        }

        $subId = trim((string) ($mailbox['subscription_id'] ?? ''));
        if ($subId === '') {
            return 'missing';
        }

        return EmailOAuthRenewalPolicy::classifyExpiryState(
            isset($mailbox['subscription_expires_at']) ? (string) $mailbox['subscription_expires_at'] : null,
            self::SUBSCRIPTION_RENEW_THRESHOLD_SECONDS,
            $nowTs
        );
    }

    public function getChannelType(): string
    {
        return 'email_microsoft';
    }

    public function getProviderName(): string
    {
        return 'microsoft';
    }

    public function getSecretFields(): array
    {
        return ['access_token', 'refresh_token', 'id_token', 'client_state', 'client_secret'];
    }

    public function verifyWebhookSignature(array $headers, string $rawBody, array $integration): bool
    {
        // Microsoft Graph validates requests per-notification using `clientState` hash + subscription ownership in webhook.php
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded) || empty($decoded['value']) || !is_array($decoded['value'])) {
            return false;
        }
        $pdo = \App\Database\Database::getConnection();
        $intId = (int) ($integration['id'] ?? 0);
        $orgId = (int) ($integration['organization_id'] ?? 0);
        if ($intId <= 0 || $orgId <= 0) {
            return false;
        }
        $mb = ChannelEmailMailboxService::findByIntegration($pdo, $orgId, $intId);
        if (!$mb || empty($mb['client_state_hash'])) {
            return false;
        }
        foreach ($decoded['value'] as $item) {
            if (!is_array($item)) {
                return false;
            }
            $cs = (string) ($item['clientState'] ?? '');
            if (!MicrosoftEmailOAuthService::verifyClientStateHash((string) $mb['client_state_hash'], $cs)) {
                return false;
            }
        }
        return true;
    }

    public function parseInbound(array $payload, array $headers = []): array
    {
        // Change notifications are pointer events; full email synchronization runs asynchronously inside syncMailbox()
        return [];
    }

    public function syncMailbox(PDO $pdo, array $integration, array $mailbox, array $notificationPayload = []): array
    {
        $mailboxId = (int) ($mailbox['id'] ?? 0);
        $integrationId = (int) ($integration['id'] ?? 0);
        $mailboxEmail = strtolower(trim((string) ($mailbox['mailbox_email'] ?? '')));
        $mailboxUid = trim((string) ($mailbox['provider_user_id'] ?? $mailboxEmail));

        $lifecycle = strtolower(trim((string) ($notificationPayload['lifecycle_event'] ?? '')));
        if ($lifecycle === 'reauthorizationrequired' || $lifecycle === 'subscriptionremoved') {
            $renewRes = $this->renewPushSubscription($pdo, $integration, $mailbox);
            if (!empty($renewRes['mark_token_expired'])) {
                return [
                    'messages' => [],
                    'sync_error' => (string) ($renewRes['error'] ?? 'Microsoft authorization expired; reconnect required.'),
                    'mark_token_expired' => true,
                ];
            }
            // Reload updated mailbox after subscription re-creation
            if ($integrationId > 0 && !empty($integration['organization_id'])) {
                $refreshedMb = ChannelEmailMailboxService::findByIntegration($pdo, (int) $integration['organization_id'], $integrationId);
                if ($refreshedMb) {
                    $mailbox = $refreshedMb;
                }
            }
        }

        try {
            $accessToken = MicrosoftEmailOAuthService::ensureValidAccessToken($pdo, $integration);
        } catch (\Throwable $e) {
            $isRevoked = ((int) $e->getCode() === 401);
            return [
                'messages' => [],
                'sync_error' => $e->getMessage(),
                'mark_token_expired' => $isRevoked,
            ];
        }

        $storedDeltaLink = trim((string) ($mailbox['delta_link'] ?? ''));
        $isInitialSync = empty($mailbox['initial_sync_completed']) || $storedDeltaLink === '';
        $resyncPerformed = false;

        $deltaResult = $this->fetchDeltaPages($accessToken, $storedDeltaLink !== '' ? $storedDeltaLink : null);

        // Graph HTTP 410 (SyncStateNotFound) -> clear delta cursor & run bounded baseline resync
        if (!empty($deltaResult['cursor_expired'])) {
            $resyncPerformed = true;
            $deltaResult = $this->fetchDeltaPages($accessToken, null);
        }

        if (!empty($deltaResult['mark_token_expired'])) {
            return [
                'messages' => [],
                'sync_error' => (string) ($deltaResult['error'] ?? 'Microsoft Graph authorization failed.'),
                'mark_token_expired' => true,
            ];
        }

        if (!empty($deltaResult['retryable'])) {
            return [
                'messages' => [],
                'sync_error' => (string) ($deltaResult['error'] ?? 'Microsoft Graph transient sync error.'),
                'retryable' => true,
                'retry_after' => $deltaResult['retry_after'] ?? 30,
            ];
        }

        if (!empty($deltaResult['error'])) {
            if ($mailboxId > 0) {
                ChannelEmailMailboxService::updateCursorAndSyncState($pdo, $mailboxId, null, null, null, (string) $deltaResult['error']);
            }
            return [
                'messages' => [],
                'sync_error' => (string) $deltaResult['error'],
                'resync_performed' => $resyncPerformed,
            ];
        }

        $newDeltaLink = $deltaResult['delta_link'] ?? null;
        $rawMessages = (array) ($deltaResult['items'] ?? []);
        $integrationCreatedTs = !empty($integration['created_at']) ? (strtotime((string) $integration['created_at']) ?: 0) : 0;

        $normalizedMessages = [];
        foreach ($rawMessages as $rawMsg) {
            if (!is_array($rawMsg) || empty($rawMsg['id']) || !empty($rawMsg['@removed'])) {
                continue;
            }
            $providerMsgId = trim((string) $rawMsg['id']);
            if ($integrationId > 0 && ChannelEmailMailboxService::hasProviderMessage($pdo, $integrationId, $providerMsgId)) {
                continue;
            }

            $attachmentsMeta = [];
            if (!empty($rawMsg['hasAttachments'])) {
                $attachmentsMeta = $this->fetchAttachmentMetadataOnly($accessToken, $providerMsgId);
            }

            $norm = $this->normalizeGraphMessage($rawMsg, $mailboxUid, $mailboxEmail, $attachmentsMeta, $newDeltaLink);
            if ($norm === null) {
                continue;
            }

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
                null,
                $newDeltaLink,
                true,
                null
            );
        }

        return [
            'messages' => $normalizedMessages,
            'new_delta_link' => $newDeltaLink,
            'resync_performed' => $resyncPerformed,
            'sync_error' => null,
        ];
    }

    /**
     * Normalize a Microsoft Graph message JSON resource into NormalizedEmailMessage.
     *
     * @param array<string, mixed> $rawMsg
     * @param array<int, array<string, mixed>> $attachmentsMeta
     */
    public function normalizeGraphMessage(
        array $rawMsg,
        string $mailboxUid,
        string $mailboxEmail,
        array $attachmentsMeta = [],
        ?string $deltaCursor = null
    ): ?NormalizedEmailMessage {
        $providerMsgId = trim((string) ($rawMsg['id'] ?? ''));
        if ($providerMsgId === '') {
            return null;
        }
        $providerThreadId = trim((string) ($rawMsg['conversationId'] ?? ''));

        $headers = [];
        foreach ((array) ($rawMsg['internetMessageHeaders'] ?? []) as $h) {
            if (!is_array($h) || empty($h['name'])) {
                continue;
            }
            $name = strtolower(trim((string) $h['name']));
            $headers[$name] = trim((string) ($h['value'] ?? ''));
        }

        $fromObj = is_array($rawMsg['from']['emailAddress'] ?? null)
            ? $rawMsg['from']['emailAddress']
            : (is_array($rawMsg['sender']['emailAddress'] ?? null) ? $rawMsg['sender']['emailAddress'] : []);
        $fromEmail = strtolower(trim((string) ($fromObj['address'] ?? '')));
        $fromName = trim((string) ($fromObj['name'] ?? ''));
        if ($fromEmail === '' && !empty($headers['from'])) {
            $parsed = NormalizedEmailMessage::parseAddressHeader((string) $headers['from']);
            $fromEmail = $parsed['email'];
            if ($fromName === '') {
                $fromName = $parsed['name'];
            }
        }

        $replyToEmail = null;
        foreach ((array) ($rawMsg['replyTo'] ?? []) as $rt) {
            $addr = strtolower(trim((string) ($rt['emailAddress']['address'] ?? '')));
            if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $replyToEmail = $addr;
                break;
            }
        }

        $extractRecipients = static function (array $list): array {
            $out = [];
            foreach ($list as $item) {
                $addr = strtolower(trim((string) ($item['emailAddress']['address'] ?? '')));
                if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL) && !in_array($addr, $out, true)) {
                    $out[] = $addr;
                }
            }
            return $out;
        };
        $toEmails = $extractRecipients((array) ($rawMsg['toRecipients'] ?? []));
        $ccEmails = $extractRecipients((array) ($rawMsg['ccRecipients'] ?? []));
        $bccEmails = $extractRecipients((array) ($rawMsg['bccRecipients'] ?? []));

        $subject = trim(str_replace(["\r", "\n"], ' ', (string) ($rawMsg['subject'] ?? '')));
        $internetMsgId = NormalizedEmailMessage::normalizeRfcMessageId(
            (string) ($rawMsg['internetMessageId'] ?? ($headers['message-id'] ?? ''))
        );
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

        $bodyType = strtolower(trim((string) ($rawMsg['body']['contentType'] ?? 'text')));
        $bodyContent = (string) ($rawMsg['body']['content'] ?? '');
        $sanitizedHtml = '';
        $plainBody = '';
        if ($bodyType === 'html') {
            $san = EmailHtmlSanitizer::sanitize($bodyContent);
            $sanitizedHtml = $san['sanitized_html'];
            $plainBody = trim($san['plain_text']);
        } else {
            $plainBody = trim(str_replace("\r\n", "\n", $bodyContent));
            $sanitizedHtml = nl2br(htmlspecialchars($plainBody, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        }
        if ($plainBody === '' && !empty($rawMsg['bodyPreview'])) {
            $plainBody = trim((string) $rawMsg['bodyPreview']);
        }

        $receivedStr = trim((string) ($rawMsg['receivedDateTime'] ?? ''));
        $ts = $receivedStr !== '' ? (strtotime($receivedStr) ?: time()) : time();

        $isDraft = !empty($rawMsg['isDraft']);
        $direction = ($isDraft || ($mailboxEmail !== '' && $fromEmail === strtolower($mailboxEmail))) ? 'outbound' : 'inbound';

        return new NormalizedEmailMessage(
            channelType: 'email_microsoft',
            provider: 'microsoft',
            mailboxId: $mailboxUid,
            mailboxEmail: strtolower($mailboxEmail),
            providerMessageId: $providerMsgId,
            providerThreadId: $providerThreadId,
            internetMessageId: $internetMsgId,
            inReplyTo: $inReplyTo,
            references: $references,
            fromEmail: $fromEmail,
            fromName: $fromName,
            toEmails: $toEmails,
            ccEmails: $ccEmails,
            bccEmails: $bccEmails,
            replyToEmail: $replyToEmail,
            subject: $subject,
            plainBody: $plainBody,
            sanitizedHtml: $sanitizedHtml,
            direction: $direction,
            timestamp: $ts,
            deliveryState: $direction === 'outbound' ? 'sent' : 'received',
            syncCursor: $deltaCursor,
            attachments: $attachmentsMeta,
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
        $replyToProviderMsgId = trim((string) ($options['reply_to_provider_message_id'] ?? ''));

        $subject = trim((string) ($options['subject'] ?? ($conversation['subject'] ?? 'Re: Support Inquiry')));
        $subject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
        if ($subject !== '' && !preg_match('/^re:/i', $subject)) {
            $subject = 'Re: ' . $subject;
        } elseif ($subject === '') {
            $subject = 'Re: Support Inquiry';
        }

        // Isolated test mock token short-circuit when no custom HTTP spy is attached
        if (str_starts_with($accessToken, 'mock_') && !MicrosoftEmailOAuthService::isMockTransportActive()) {
            return [
                'success' => true,
                'external_message_id' => 'ms_mock_' . bin2hex(random_bytes(6)),
                'provider_thread_id' => $threadId !== '' ? $threadId : ('ms_conv_' . bin2hex(random_bytes(4))),
                'error' => null,
                'retryable' => false,
            ];
        }

        if ($accessToken === '') {
            return ['success' => false, 'error' => 'Missing Microsoft Graph OAuth access_token.', 'retryable' => false, 'mark_token_expired' => true];
        }

        $safeHtmlBody = '<div style="font-family:sans-serif;font-size:14px;line-height:1.5;color:#111827;">'
            . nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
            . '</div>';

        // Prefer native Graph `/messages/{id}/reply` to preserve Exchange conversationId & In-Reply-To/References natively.
        // Graph spec: never pass both `comment` and `message` in `/reply`.
        $res = null;
        if ($replyToProviderMsgId !== '') {
            $replyUrl = MicrosoftEmailOAuthService::GRAPH_API_BASE . '/me/messages/' . rawurlencode($replyToProviderMsgId) . '/reply';
            $replyBody = [
                'message' => [
                    'toRecipients' => [
                        ['emailAddress' => ['address' => $toEmail]],
                    ],
                    'body' => [
                        'contentType' => 'HTML',
                        'content' => $safeHtmlBody,
                    ],
                ],
            ];
            $res = MicrosoftEmailOAuthService::request(
                'POST',
                $replyUrl,
                ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
                json_encode($replyBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            );

            // If original message was moved/deleted (404), fall through cleanly to `/me/sendMail`
            if ($res['code'] !== 404) {
                return $this->mapGraphSendResponse($res, $threadId);
            }
        }

        $sendMailUrl = MicrosoftEmailOAuthService::GRAPH_API_BASE . '/me/sendMail';
        $sendBody = [
            'message' => [
                'subject' => $subject,
                'body' => [
                    'contentType' => 'HTML',
                    'content' => $safeHtmlBody,
                ],
                'toRecipients' => [
                    ['emailAddress' => ['address' => $toEmail]],
                ],
            ],
            'saveToSentItems' => true,
        ];
        $res = MicrosoftEmailOAuthService::request(
            'POST',
            $sendMailUrl,
            ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
            json_encode($sendBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        return $this->mapGraphSendResponse($res, $threadId);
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

        $cooldownKey = $mailboxId > 0 ? EmailOAuthRenewalPolicy::renewalStateSettingKey('microsoft', $mailboxId) : '';
        $existingSubId = trim((string) ($mailbox['subscription_id'] ?? ''));
        $existingExp = trim((string) ($mailbox['subscription_expires_at'] ?? ''));
        $expiryState = $existingSubId === ''
            ? 'missing'
            : EmailOAuthRenewalPolicy::classifyExpiryState($existingExp !== '' ? $existingExp : null, self::SUBSCRIPTION_RENEW_THRESHOLD_SECONDS);

        $lockKey = EmailOAuthRenewalPolicy::renewalLockName('microsoft', $orgId, $mailboxId, $integrationId);
        $lockRes = EmailOAuthRenewalPolicy::acquireAdvisoryLock($pdo, $lockKey, 0);
        if (!$lockRes['acquired']) {
            return [
                'success' => false,
                'lock_busy' => ($lockRes['status'] === 'timeout'),
                'lock_error' => ($lockRes['status'] === 'error'),
                'retryable' => true,
                'state' => $lockRes['status'] === 'timeout' ? 'renewal_in_progress' : $expiryState,
                'error' => $lockRes['status'] === 'timeout'
                    ? 'Microsoft Graph renewal already in progress for this mailbox.'
                    : 'Unable to acquire Microsoft Graph mailbox renewal lock.',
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
                        'error' => (string) ($st['last_error'] ?? 'Microsoft Graph renewal cooldown active.'),
                    ];
                }
            }

            $webhookUrl = MicrosoftEmailOAuthService::resolveWebhookUrl();
            if (!str_starts_with(strtolower($webhookUrl), 'https://') && !MicrosoftEmailOAuthService::isMockTransportActive()) {
                return ['success' => false, 'state' => $expiryState, 'error' => 'Microsoft Graph subscriptions require a public HTTPS webhook URL (MS_GRAPH_WEBHOOK_BASE_URL or HTTPS APP_URL).'];
            }

            try {
                $accessToken = MicrosoftEmailOAuthService::ensureValidAccessToken($pdo, $integration);
            } catch (\Throwable $e) {
                $expired = ((int) $e->getCode() === 401);
                $safeErr = ChannelErrorSanitizer::sanitize($e->getMessage(), [], 300);
                if ($cooldownKey !== '') {
                    EmailOAuthRenewalPolicy::recordFailure(
                        $pdo,
                        $cooldownKey,
                        ['provider' => 'microsoft', 'mailbox_id' => $mailboxId, 'integration_id' => $integrationId, 'organization_id' => $orgId, 'category' => $expired ? 'token_expired' : 'oauth_error'],
                        $expired,
                        null,
                        EmailOAuthRenewalPolicy::RENEWAL_MIN_COOLDOWN_SECONDS,
                        EmailOAuthRenewalPolicy::RENEWAL_MAX_COOLDOWN_SECONDS,
                        $safeErr
                    );
                }
                if ($mailboxId > 0) {
                    ChannelEmailMailboxService::updateSubscriptionState($pdo, $mailboxId, null, null, null, $safeErr);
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

            $expUtc = gmdate('Y-m-d\TH:i:s\Z', time() + self::SUBSCRIPTION_RENEW_MINUTES * 60);

            // Attempt PATCH renewal whenever an existing subscription ID is present (preserves ID/clientState; only recreate on 404/410)
            if ($existingSubId !== '') {
                $patchUrl = MicrosoftEmailOAuthService::GRAPH_API_BASE . '/subscriptions/' . rawurlencode($existingSubId);
                $pRes = MicrosoftEmailOAuthService::request(
                    'PATCH',
                    $patchUrl,
                    ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
                    json_encode(['expirationDateTime' => $expUtc], JSON_UNESCAPED_SLASHES)
                );
                $pJson = json_decode($pRes['body'], true);
                if ($pRes['code'] >= 200 && $pRes['code'] < 300) {
                    $newExpUtc = is_array($pJson) ? self::parseValidatedGraphFutureUtc($pJson['expirationDateTime'] ?? null) : null;
                    if (is_array($pJson) && !empty($pJson['id']) && $newExpUtc !== null) {
                        if ($mailboxId > 0) {
                            ChannelEmailMailboxService::updateSubscriptionState($pdo, $mailboxId, (string) $pJson['id'], $newExpUtc, null, null);
                        }
                        if ($cooldownKey !== '') {
                            EmailOAuthRenewalPolicy::deleteRuntimeState($pdo, $cooldownKey);
                        }
                        if ($integrationId > 0) {
                            ChannelIntegrationService::markHealth($pdo, $integrationId, 'healthy', null);
                        }
                        return ['success' => true, 'state' => 'active', 'subscription_id' => (string) $pJson['id'], 'expires_at' => $newExpUtc];
                    }

                    return $this->handleMalformedRenewalResponse($pdo, $orgId, $integrationId, $mailboxId, $cooldownKey, $expiryState);
                }

                // 404/410 means subscription is deleted/expired on Graph -> fall through cleanly to create one replacement
                if ($pRes['code'] !== 404 && $pRes['code'] !== 410) {
                    return $this->handleSubscriptionFailure($pdo, $orgId, $integrationId, $mailboxId, $cooldownKey, $expiryState, $pRes, [$accessToken]);
                }
            }

            // Create new Graph Mail change subscription with cryptographic clientState hash
            $rawClientState = MicrosoftEmailOAuthService::generateClientStateSecret();
            $clientStateHash = MicrosoftEmailOAuthService::hashClientState($rawClientState);

            $createPayload = [
                'changeType' => 'created',
                'notificationUrl' => $webhookUrl,
                'lifecycleNotificationUrl' => $webhookUrl,
                'resource' => "me/mailFolders('Inbox')/messages",
                'expirationDateTime' => $expUtc,
                'clientState' => $rawClientState,
            ];
            $cRes = MicrosoftEmailOAuthService::request(
                'POST',
                MicrosoftEmailOAuthService::GRAPH_API_BASE . '/subscriptions',
                ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
                json_encode($createPayload, JSON_UNESCAPED_SLASHES)
            );
            $cJson = json_decode($cRes['body'], true);

            if ($cRes['code'] >= 200 && $cRes['code'] < 300) {
                $newExpUtc = is_array($cJson) ? self::parseValidatedGraphFutureUtc($cJson['expirationDateTime'] ?? null) : null;
                if (is_array($cJson) && !empty($cJson['id']) && $newExpUtc !== null) {
                    $newSubId = (string) $cJson['id'];
                    if ($mailboxId > 0) {
                        ChannelEmailMailboxService::updateSubscriptionState($pdo, $mailboxId, $newSubId, $newExpUtc, $clientStateHash, null);
                    }
                    if ($cooldownKey !== '') {
                        EmailOAuthRenewalPolicy::deleteRuntimeState($pdo, $cooldownKey);
                    }
                    if ($integrationId > 0) {
                        ChannelIntegrationService::markHealth($pdo, $integrationId, 'healthy', null);
                    }
                    return ['success' => true, 'state' => 'active', 'subscription_id' => $newSubId, 'expires_at' => $newExpUtc];
                }

                return $this->handleMalformedRenewalResponse($pdo, $orgId, $integrationId, $mailboxId, $cooldownKey, $expiryState);
            }

            return $this->handleSubscriptionFailure($pdo, $orgId, $integrationId, $mailboxId, $cooldownKey, $expiryState, $cRes, [$accessToken, $rawClientState]);
        } finally {
            EmailOAuthRenewalPolicy::releaseAdvisoryLock($pdo, $lockKey);
        }
    }

    /**
     * @return array{items:array<int, array<string, mixed>>, delta_link:?string, cursor_expired?:bool, mark_token_expired?:bool, retryable?:bool, retry_after?:int, error:?string}
     */
    private function fetchDeltaPages(string $accessToken, ?string $startDeltaUrl): array
    {
        $select = 'id,conversationId,internetMessageId,subject,from,sender,replyTo,toRecipients,ccRecipients,bccRecipients,receivedDateTime,isDraft,hasAttachments,body,bodyPreview,internetMessageHeaders';
        $nextUrl = $startDeltaUrl ?: (MicrosoftEmailOAuthService::GRAPH_API_BASE . "/me/mailFolders('Inbox')/messages/delta?" . http_build_query(['$select' => $select]));

        $items = [];
        $finalDeltaLink = null;
        $pages = 0;

        while ($nextUrl !== null && $pages < self::MAX_DELTA_PAGES) {
            if (!self::isAllowedGraphUrl($nextUrl)) {
                return ['items' => [], 'delta_link' => null, 'error' => 'Blocked invalid non-Graph pagination/delta URL.'];
            }
            $pages++;

            $res = MicrosoftEmailOAuthService::request(
                'GET',
                $nextUrl,
                [
                    'Authorization: Bearer ' . $accessToken,
                    'Prefer: odata.maxpagesize=50',
                ]
            );

            if ($res['code'] === 410) {
                return ['items' => [], 'delta_link' => null, 'cursor_expired' => true, 'error' => 'Graph delta cursor expired (410)'];
            }
            if ($res['code'] === 401 || $res['code'] === 403) {
                return ['items' => [], 'delta_link' => null, 'mark_token_expired' => true, 'error' => "Microsoft Graph unauthorized (HTTP {$res['code']})"];
            }
            if ($res['code'] === 429 || $res['code'] >= 500 || $res['code'] === 0) {
                $retryAfter = self::parseRetryAfterSeconds($res['headers'] ?? []);
                return [
                    'items' => [],
                    'delta_link' => null,
                    'retryable' => true,
                    'retry_after' => max(15, $retryAfter ?? 30),
                    'error' => "Microsoft Graph delta transient HTTP {$res['code']}",
                ];
            }
            if ($res['code'] < 200 || $res['code'] >= 300) {
                return ['items' => [], 'delta_link' => null, 'error' => "Microsoft Graph delta failed (HTTP {$res['code']})"];
            }

            $json = json_decode($res['body'], true);
            if (!is_array($json)) {
                return ['items' => [], 'delta_link' => null, 'error' => 'Invalid JSON from Microsoft Graph delta endpoint.'];
            }

            foreach ((array) ($json['value'] ?? []) as $row) {
                if (is_array($row)) {
                    $items[] = $row;
                }
            }

            if (!empty($json['@odata.deltaLink'])) {
                $candidateDelta = trim((string) $json['@odata.deltaLink']);
                if (self::isAllowedGraphUrl($candidateDelta)) {
                    $finalDeltaLink = $candidateDelta;
                }
            }

            $nextCandidate = !empty($json['@odata.nextLink']) ? trim((string) $json['@odata.nextLink']) : null;
            $nextUrl = ($nextCandidate !== null && $nextCandidate !== '') ? $nextCandidate : null;
        }

        return [
            'items' => $items,
            'delta_link' => $finalDeltaLink,
            'error' => null,
        ];
    }

    /**
     * Fetch attachments metadata ONLY (never downloads contentBytes or raw binaries).
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchAttachmentMetadataOnly(string $accessToken, string $providerMsgId): array
    {
        $url = MicrosoftEmailOAuthService::GRAPH_API_BASE
            . '/me/messages/' . rawurlencode($providerMsgId)
            . '/attachments?' . http_build_query(['$select' => 'id,name,contentType,size,isInline']);
        $res = MicrosoftEmailOAuthService::request('GET', $url, ['Authorization: Bearer ' . $accessToken]);
        if ($res['code'] < 200 || $res['code'] >= 300) {
            return [];
        }
        $json = json_decode($res['body'], true);
        $meta = [];
        foreach ((array) ($json['value'] ?? []) as $att) {
            if (!is_array($att)) {
                continue;
            }
            $meta[] = [
                'filename' => mb_substr((string) ($att['name'] ?? 'attachment'), 0, 255),
                'mime_type' => mb_substr((string) ($att['contentType'] ?? 'application/octet-stream'), 0, 128),
                'size' => (int) ($att['size'] ?? 0),
                'attachment_id' => mb_substr((string) ($att['id'] ?? ''), 0, 255),
                'is_inline' => !empty($att['isInline']),
            ];
        }
        return array_slice($meta, 0, 25);
    }

    /**
     * @param array{code:int, body:string, headers?:array<string, string>} $res
     * @return array<string, mixed>
     */
    private function mapGraphSendResponse(array $res, string $threadId): array
    {
        $json = json_decode($res['body'], true);
        if ($res['code'] >= 200 && $res['code'] < 300) {
            $extId = (is_array($json) && !empty($json['id']))
                ? (string) $json['id']
                : ('ms_out_' . bin2hex(random_bytes(8)));
            return [
                'success' => true,
                'external_message_id' => $extId,
                'provider_thread_id' => (is_array($json) && !empty($json['conversationId'])) ? (string) $json['conversationId'] : $threadId,
                'error' => null,
                'retryable' => false,
            ];
        }

        $errMsg = is_array($json['error'] ?? null)
            ? (string) ($json['error']['message'] ?? 'Microsoft Graph send failed')
            : "HTTP {$res['code']}";

        if ($res['code'] === 401 || $res['code'] === 403) {
            return [
                'success' => false,
                'error' => 'Microsoft Graph authorization error: ' . $errMsg,
                'error_code' => 'MS_GRAPH_AUTH_FAILED',
                'retryable' => false,
                'mark_token_expired' => true,
            ];
        }
        if ($res['code'] === 429 || $res['code'] >= 500 || $res['code'] === 0) {
            $retryAfter = self::parseRetryAfterSeconds($res['headers'] ?? []);
            return [
                'success' => false,
                'error' => 'Microsoft Graph temporary error: ' . $errMsg,
                'error_code' => 'MS_GRAPH_TRANSIENT',
                'retryable' => true,
                'retry_after' => $retryAfter !== null ? max(5, $retryAfter) : 30,
            ];
        }

        return ['success' => false, 'error' => $errMsg, 'retryable' => false];
    }

    /**
     * @param array<string, mixed> $res
     * @param array<int, string> $explicitSecrets
     * @return array<string, mixed>
     */
    private function handleSubscriptionFailure(
        PDO $pdo,
        int $orgId,
        int $integrationId,
        int $mailboxId,
        string $cooldownKey,
        string $expiryState,
        array $res,
        array $explicitSecrets = []
    ): array {
        $json = json_decode((string) ($res['body'] ?? ''), true);
        $classified = EmailOAuthRenewalPolicy::classifyRenewalFailure(
            'microsoft',
            (int) ($res['code'] ?? 0),
            is_array($json) ? $json : null,
            (string) ($res['body'] ?? ''),
            is_array($res['headers'] ?? null) ? $res['headers'] : [],
            $explicitSecrets
        );
        $safeErr = $classified['sanitized_error'];
        $isAuthErr = $classified['token_expired'];
        $isPerm = $classified['permanent'];

        if ($cooldownKey !== '') {
            EmailOAuthRenewalPolicy::recordFailure(
                $pdo,
                $cooldownKey,
                ['provider' => 'microsoft', 'mailbox_id' => $mailboxId, 'integration_id' => $integrationId, 'organization_id' => $orgId, 'last_http_code' => (int) ($res['code'] ?? 0), 'category' => $classified['category']],
                $isPerm,
                $classified['retry_after'],
                EmailOAuthRenewalPolicy::RENEWAL_MIN_COOLDOWN_SECONDS,
                EmailOAuthRenewalPolicy::RENEWAL_MAX_COOLDOWN_SECONDS,
                $safeErr
            );
        }
        if ($mailboxId > 0) {
            ChannelEmailMailboxService::updateSubscriptionState($pdo, $mailboxId, null, null, null, $safeErr);
        }
        if ($integrationId > 0) {
            ChannelIntegrationService::markHealth(
                $pdo,
                $integrationId,
                $isAuthErr ? 'token_expired' : 'degraded',
                ChannelErrorSanitizer::sanitize('Graph subscription failed: ' . $safeErr, $explicitSecrets, 240)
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
    }

    /**
     * @return array<string, mixed>
     */
    private function handleMalformedRenewalResponse(
        PDO $pdo,
        int $orgId,
        int $integrationId,
        int $mailboxId,
        string $cooldownKey,
        string $expiryState
    ): array {
        $malformedErr = 'Microsoft Graph subscription response missing valid future expirationDateTime.';
        if ($cooldownKey !== '') {
            EmailOAuthRenewalPolicy::recordFailure(
                $pdo,
                $cooldownKey,
                ['provider' => 'microsoft', 'mailbox_id' => $mailboxId, 'integration_id' => $integrationId, 'organization_id' => $orgId, 'category' => 'malformed_expiration'],
                false,
                null,
                EmailOAuthRenewalPolicy::RENEWAL_MIN_COOLDOWN_SECONDS,
                EmailOAuthRenewalPolicy::RENEWAL_MAX_COOLDOWN_SECONDS,
                $malformedErr
            );
        }
        if ($mailboxId > 0) {
            ChannelEmailMailboxService::updateSubscriptionState($pdo, $mailboxId, null, null, null, $malformedErr);
        }
        if ($integrationId > 0) {
            ChannelIntegrationService::markHealth($pdo, $integrationId, 'degraded', 'Graph subscription failed: ' . $malformedErr);
        }

        return [
            'success' => false,
            'error' => $malformedErr,
            'state' => $expiryState === 'expired' ? 'expired' : 'renewal_failed',
            'retryable' => true,
        ];
    }

    private static function parseValidatedGraphFutureUtc(mixed $iso): ?string
    {
        if (!is_string($iso) || trim($iso) === '') {
            return null;
        }
        $ts = EmailOAuthRenewalPolicy::parseUtc($iso);
        if ($ts === null || $ts <= time()) {
            return null;
        }
        return gmdate('Y-m-d H:i:s', $ts);
    }

    private static function isAllowedGraphUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        return $scheme === 'https' && $host === 'graph.microsoft.com';
    }

    /**
     * @param array<string, string> $headers
     */
    private static function parseRetryAfterSeconds(array $headers): ?int
    {
        $raw = trim((string) ($headers['retry-after'] ?? ''));
        if ($raw === '') {
            return null;
        }
        if (ctype_digit($raw)) {
            return max(5, min(3600, (int) $raw));
        }
        $ts = strtotime($raw);
        if ($ts !== false && $ts > time()) {
            return max(5, min(3600, $ts - time()));
        }
        return null;
    }

    private static function parseGraphTimestampToUtc(string $iso): string
    {
        $ts = strtotime($iso);
        if ($ts === false || $ts <= 0) {
            return gmdate('Y-m-d H:i:s', time() + self::SUBSCRIPTION_RENEW_MINUTES * 60);
        }
        return gmdate('Y-m-d H:i:s', $ts);
    }
}
