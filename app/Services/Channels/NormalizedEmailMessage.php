<?php

declare(strict_types=1);

namespace App\Services\Channels;

/**
 * Provider-neutral email representation shared by Gmail and Microsoft 365 adapters.
 */
final class NormalizedEmailMessage
{
    /**
     * @param array<int, string> $references
     * @param array<int, string> $toEmails
     * @param array<int, string> $ccEmails
     * @param array<int, string> $bccEmails
     * @param array<int, array<string, mixed>> $attachments
     * @param array<string, string> $headers Normalized lowercase header keys
     * @param array<string, mixed> $rawPayload
     */
    public function __construct(
        public readonly string $channelType,
        public readonly string $provider,
        public readonly string $mailboxId,
        public readonly string $mailboxEmail,
        public readonly string $providerMessageId,
        public readonly string $providerThreadId,
        public readonly ?string $internetMessageId,
        public readonly ?string $inReplyTo,
        public readonly array $references,
        public readonly string $fromEmail,
        public readonly string $fromName,
        public readonly array $toEmails,
        public readonly array $ccEmails,
        public readonly array $bccEmails,
        public readonly ?string $replyToEmail,
        public readonly string $subject,
        public readonly string $plainBody,
        public readonly string $sanitizedHtml,
        public readonly string $direction = 'inbound',
        public readonly int $timestamp = 0,
        public readonly string $deliveryState = 'received',
        public readonly ?string $syncCursor = null,
        public readonly array $attachments = [],
        public readonly array $headers = [],
        public readonly bool $isAutomatedLoop = false,
        public readonly ?string $loopSuppressionReason = null,
        public readonly array $rawPayload = []
    ) {
    }

    public static function normalizeRfcMessageId(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = trim($value);
        if ($clean === '') {
            return null;
        }
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $clean, $m)) {
            return '<' . strtolower(trim($m[1])) . '>';
        }
        $stripped = trim($clean, "<> \t\r\n");
        if ($stripped === '' || !str_contains($stripped, '@')) {
            return mb_substr($clean, 0, 250);
        }
        return '<' . strtolower($stripped) . '>';
    }

    /**
     * Extract header address (display name + normalized email) from RFC `From` / `Reply-To`.
     *
     * @return array{name:string, email:string}
     */
    public static function parseAddressHeader(string $rawHeader): array
    {
        $clean = trim(str_replace(["\r", "\n"], ' ', $rawHeader));
        if ($clean === '') {
            return ['name' => '', 'email' => ''];
        }
        if (preg_match('/^(.*?)<\s*([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})\s*>/i', $clean, $m)) {
            $name = trim($m[1], " \t\"'");
            return ['name' => $name, 'email' => strtolower(trim($m[2]))];
        }
        if (preg_match('/([A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})/i', $clean, $m)) {
            return ['name' => '', 'email' => strtolower(trim($m[1]))];
        }
        return ['name' => $clean, 'email' => ''];
    }

    /**
     * Parse comma-separated address list (`To`, `Cc`) into normalized lowercase email strings.
     *
     * @return array<int, string>
     */
    public static function parseAddressList(string $rawHeader): array
    {
        $clean = trim(str_replace(["\r", "\n"], ' ', $rawHeader));
        if ($clean === '') {
            return [];
        }
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $clean, $matches);
        $emails = [];
        foreach ($matches[0] ?? [] as $email) {
            $norm = strtolower(trim($email));
            if ($norm !== '' && filter_var($norm, FILTER_VALIDATE_EMAIL) && !in_array($norm, $emails, true)) {
                $emails[] = $norm;
            }
        }
        return $emails;
    }

    /**
     * Convert to the shared pipeline InboundChannelMessage while preserving rich email metadata.
     */
    public function toInboundChannelMessage(string $promptBody): InboundChannelMessage
    {
        $senderDisplay = $this->fromName !== '' ? $this->fromName : ($this->fromEmail !== '' ? $this->fromEmail : 'Email Sender');
        $effectiveReplyTarget = $this->replyToEmail !== null && $this->replyToEmail !== '' ? $this->replyToEmail : $this->fromEmail;

        return new InboundChannelMessage(
            channelType: $this->channelType,
            providerEventId: $this->provider . ':' . $this->providerMessageId,
            externalAccountId: $this->mailboxId,
            senderId: $effectiveReplyTarget,
            senderName: $senderDisplay,
            senderEmail: $effectiveReplyTarget !== '' ? $effectiveReplyTarget : null,
            senderPhone: null,
            text: $promptBody,
            threadId: $this->providerThreadId,
            externalMessageId: $this->providerMessageId,
            subject: $this->subject !== '' ? $this->subject : null,
            timestamp: $this->timestamp > 0 ? $this->timestamp : time(),
            isEcho: ($this->direction === 'outbound'),
            isAutomatedLoop: $this->isAutomatedLoop,
            eventType: 'email_message',
            metadata: [
                'email_provider' => $this->provider,
                'mailbox_id' => $this->mailboxId,
                'mailbox_email' => $this->mailboxEmail,
                'from_email' => $this->fromEmail,
                'from_name' => $this->fromName,
                'reply_to' => $this->replyToEmail,
                'to_emails' => $this->toEmails,
                'cc_emails' => $this->ccEmails,
                'bcc_emails' => $this->bccEmails,
                'subject' => $this->subject,
                'provider_message_id' => $this->providerMessageId,
                'provider_thread_id' => $this->providerThreadId,
                'internet_message_id' => $this->internetMessageId,
                'in_reply_to' => $this->inReplyTo,
                'references' => $this->references,
                'sanitized_html' => $this->sanitizedHtml,
                'attachments' => $this->attachments,
                'sync_cursor' => $this->syncCursor,
                'loop_suppression_reason' => $this->loopSuppressionReason,
            ],
            rawPayload: $this->rawPayload
        );
    }
}
