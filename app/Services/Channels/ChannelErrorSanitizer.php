<?php

declare(strict_types=1);

namespace App\Services\Channels;

/**
 * Central diagnostic sanitizer for persisted channel job/integration errors and worker logs (G3).
 * Redacts credentials, tokens, API keys, passwords, auth headers, and credential-bearing URLs
 * without corrupting useful operational error messages.
 */
class ChannelErrorSanitizer
{
    /**
     * Sanitize an error message before persistence in MySQL or emission to worker logs.
     *
     * @param array<int, string> $explicitSecrets Optional extra raw secret strings to redact
     */
    public static function sanitize(string $message, array $explicitSecrets = [], int $maxLength = 1000): string
    {
        $clean = trim(str_replace(["\r", "\n", "\0"], ' ', $message));
        if ($clean === '') {
            return '';
        }

        // Redact any explicitly supplied secret values first
        foreach ($explicitSecrets as $secret) {
            $s = trim((string) $secret);
            if (strlen($s) >= 4) {
                $clean = str_replace([$s, urlencode($s), rawurlencode($s)], '[REDACTED]', $clean);
            }
        }

        $patterns = [
            // Authorization / Bearer headers
            '/\b(Authorization\s*:\s*)(?:Bearer|Basic|Token)\s+[^\s,;]+/i' => '$1[REDACTED]',
            '/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i' => 'Bearer [REDACTED]',
            '/\bX-Telegram-Bot-Api-Secret-Token\s*:\s*[^\s,;]+/i' => 'X-Telegram-Bot-Api-Secret-Token: [REDACTED]',

            // Telegram Bot API token embedded in URL path (/bot12345:ABC...)
            '#(\/bot)([^\/\s?]+)(\/)#i' => '$1[REDACTED]$3',

            // Credential-bearing URL authority (scheme://user:pass@host)
            '#([a-z][a-z0-9+.-]*:\/\/)([^\/\s:@]+):([^\/\s@]+)@#i' => '$1$2:[REDACTED]@',

            // Query-string secret parameters
            '/([?&](?:access_token|refresh_token|bot_token|token|api_key|apikey|client_secret|secret|secret_token|webhook_secret|verify_token|password|pass|passwd|key|signature|hub\.verify_token)=)[^&\s]+/i' => '$1[REDACTED]',

            // JSON or key=value credential pairs
            '/("?(?:access_token|refresh_token|bot_token|page_access_token|user_access_token|api_key|client_secret|app_secret|webhook_secret|secret_token|verify_token|password|passwd|imap_password|smtp_password|private_key)"?\s*[:=]\s*"?)([^"\s,;&}]+)/i' => '$1[REDACTED]',

            // Known prefixed provider tokens / encrypted envelopes
            '/\b(?:EAAB|EAAG|EAA)[A-Za-z0-9_-]{12,}/' => '[REDACTED_TOKEN]',
            '/\bya29\.[A-Za-z0-9_-]{12,}/' => '[REDACTED_TOKEN]',
            '/\b(?:mk_live_|mk_test_|sk_live_|sk_test_|xoxb-|xoxp-|ghp_)[A-Za-z0-9_-]{6,}/i' => '[REDACTED_KEY]',
            '/\benc:v1:[A-Za-z0-9+\/=]+/' => '[REDACTED_CIPHERTEXT]',

            // DSN / PDO password attributes
            '/(\bpassword=)[^\s;]+/i' => '$1[REDACTED]',
        ];

        foreach ($patterns as $regex => $replacement) {
            $updated = @preg_replace($regex, $replacement, $clean);
            if (is_string($updated)) {
                $clean = $updated;
            }
        }

        // Collapse whitespace and trim to DB column limit
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));
        if ($maxLength > 0 && mb_strlen($clean, 'UTF-8') > $maxLength) {
            $clean = mb_substr($clean, 0, $maxLength, 'UTF-8');
        }

        return $clean;
    }
}
