<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Security\CryptoService;
use PDO;
use Throwable;

class WebhookService
{
    /**
     * Supported webhook event types
     */
    public const SUPPORTED_EVENTS = [
        'conversation.created' => 'Triggered when a new conversation session begins',
        'conversation.resolved' => 'Triggered when a conversation is resolved or closed',
        'conversation.status_changed' => 'Triggered when a conversation status changes (active, human, resolved)',
        'message.received' => 'Triggered when a visitor or customer sends a message',
        'message.sent' => 'Triggered when the AI or a team member sends a response',
        'lead.created' => 'Triggered when a visitor submits contact details or becomes a lead',
        'lead.updated' => 'Triggered when a lead status or assignment changes',
        'contact.created' => 'Triggered when a new contact record is created in CRM',
        'contact.updated' => 'Triggered when an existing contact is updated with new details',
        'ticket.created' => 'Triggered when a customer submits a new support ticket',
        'webhook.test' => 'Manual ping test from the Integrations dashboard'
    ];

    /**
     * Verify whether an IPv4 or IPv6 address is strictly public/routable.
     * Blocks loopback, private, link-local, carrier-grade NAT, ULA, and metadata ranges.
     */
    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        if ($ip === '') {
            return false;
        }

        // Unwrap IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1)
        if (stripos($ip, '::ffff:') === 0) {
            $mapped = substr($ip, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $ip = $mapped;
            }
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Extra defense for CGNAT 100.64.0.0/10 and cloud metadata 169.254.0.0/16
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }
            $u = sprintf('%u', $long);
            $cgnatStart = sprintf('%u', ip2long('100.64.0.0'));
            $cgnatEnd = sprintf('%u', ip2long('100.127.255.255'));
            $linkStart = sprintf('%u', ip2long('169.254.0.0'));
            $linkEnd = sprintf('%u', ip2long('169.254.255.255'));
            if (($u >= $cgnatStart && $u <= $cgnatEnd) || ($u >= $linkStart && $u <= $linkEnd)) {
                return false;
            }
        }

        // Loopback / unspecified IPv6 check
        if (in_array(strtolower($ip), ['::1', '::', '0:0:0:0:0:0:0:1'], true)) {
            return false;
        }

        return true;
    }

    /**
     * Validate whether an endpoint URL is safe from SSRF attacks
     */
    public static function isSafeUrl(string $url, ?string &$errorMessage = null, ?string &$resolvedIp = null): bool
    {
        $resolvedIp = null;
        $parsed = parse_url($url);

        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            $errorMessage = 'Invalid URL format. Scheme and host are required.';
            return false;
        }

        $scheme = strtolower($parsed['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            $errorMessage = 'Only HTTP and HTTPS protocols are allowed.';
            return false;
        }

        if (!empty($parsed['user']) || !empty($parsed['pass'])) {
            $errorMessage = 'Embedded user credentials in URLs are not permitted.';
            return false;
        }

        $host = strtolower($parsed['host']);
        $cleanHost = trim($host, '[]');

        // Block local hostnames & container names
        $blockedHosts = [
            'localhost',
            '127.0.0.1',
            '0.0.0.0',
            '::1',
            'metadata.google.internal',
            '169.254.169.254',
            'nginx',
            'mysql',
            'php',
            'ollama',
            'qdrant',
            'host.docker.internal'
        ];

        if (in_array($cleanHost, $blockedHosts, true)) {
            $errorMessage = 'Webhook destinations targeting localhost or internal infrastructure are blocked.';
            return false;
        }

        // Check if IP literal
        if (filter_var($cleanHost, FILTER_VALIDATE_IP)) {
            if (!self::isPublicIp($cleanHost)) {
                $errorMessage = 'Webhook destinations resolving to private, local, or cloud metadata IP ranges are blocked for security.';
                return false;
            }
            $resolvedIp = $cleanHost;
            return true;
        }

        // Dual-stack DNS resolution (A and AAAA records)
        $ips = [];
        $records = @dns_get_record($cleanHost, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!empty($rec['ip'])) {
                    $ips[] = $rec['ip'];
                } elseif (!empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }

        if (empty($ips)) {
            $ipv4List = @gethostbynamel($cleanHost);
            if (is_array($ipv4List)) {
                $ips = $ipv4List;
            }
        }

        if (empty($ips)) {
            $fallback = gethostbyname($cleanHost);
            if ($fallback !== $cleanHost && filter_var($fallback, FILTER_VALIDATE_IP)) {
                $ips[] = $fallback;
            }
        }

        if (empty($ips)) {
            $errorMessage = 'Target hostname could not be resolved.';
            return false;
        }

        $firstPublicIpv4 = null;
        $firstPublicAny = null;
        $isDev = in_array(getenv('APP_ENV'), ['testing', 'local'], true);

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                $errorMessage = 'Webhook destinations resolving to private, local, or cloud metadata IP ranges are blocked for security.';
                return false;
            }
            if ($firstPublicAny === null) {
                $firstPublicAny = $ip;
            }
            if ($firstPublicIpv4 === null && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $firstPublicIpv4 = $ip;
            }
        }

        $resolvedIp = $firstPublicIpv4 ?? $firstPublicAny ?? $ips[0];
        return true;
    }

    /**
     * Dispatch an event to all active webhooks subscribed to this event in the organization
     */
    public static function dispatch(string $eventType, array $eventData, int $organizationId): int
    {
        if ($organizationId <= 0) {
            return 0;
        }

        try {
            $db = Database::getConnection();

            $stmt = $db->prepare('
                SELECT id, name, url, secret, events
                FROM webhooks
                WHERE organization_id = :org_id
                  AND status = "active"
            ');
            $stmt->execute([':org_id' => $organizationId]);
            $webhooks = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($webhooks)) {
                return 0;
            }

            $dispatchedCount = 0;

            foreach ($webhooks as $wh) {
                $subscribedEvents = json_decode((string)$wh['events'], true);
                if (!is_array($subscribedEvents)) {
                    $subscribedEvents = [];
                }

                // Match specific event or wildcard '*'
                if (!in_array($eventType, $subscribedEvents, true) && !in_array('*', $subscribedEvents, true)) {
                    continue;
                }

                self::sendPayload(
                    (int)$wh['id'],
                    $organizationId,
                    $wh['url'],
                    $wh['secret'],
                    $eventType,
                    $eventData
                );

                $dispatchedCount++;
            }

            return $dispatchedCount;
        } catch (Throwable $e) {
            error_log('Webhook dispatch error: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Execute test delivery for a specific webhook
     */
    public static function testDelivery(int $webhookId, int $organizationId): array
    {
        $db = Database::getConnection();

        $stmt = $db->prepare('
            SELECT id, name, url, secret, events, status
            FROM webhooks
            WHERE id = :id AND organization_id = :org_id
            LIMIT 1
        ');
        $stmt->execute([':id' => $webhookId, ':org_id' => $organizationId]);
        $wh = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$wh) {
            return [
                'success' => false,
                'error' => 'Webhook not found or access denied.'
            ];
        }

        $testData = [
            'test_message' => 'This is a test webhook delivery from your AI Chatbot SaaS platform.',
            'webhook_id' => (int)$wh['id'],
            'webhook_name' => $wh['name'],
            'timestamp' => time(),
            'organization_id' => $organizationId,
            'sample_lead' => [
                'id' => 9999,
                'name' => 'Alex Morgan',
                'email' => 'alex.morgan@example.com',
                'phone' => '+1 (555) 019-2834',
                'source' => 'website_widget',
                'score' => 85,
                'status' => 'new'
            ]
        ];

        return self::sendPayload(
            (int)$wh['id'],
            $organizationId,
            $wh['url'],
            $wh['secret'],
            'webhook.test',
            $testData
        );
    }

    /**
     * Retry delivery of a previously failed webhook event with exponential backoff calculation
     */
    public static function retryDelivery(int $deliveryId, int $organizationId): array
    {
        $db = Database::getConnection();

        $stmt = $db->prepare('
            SELECT d.id, d.webhook_id, d.organization_id, d.event_type, d.event_id, d.payload, d.attempts,
                   w.url, w.secret, w.status as webhook_status
            FROM webhook_deliveries d
            INNER JOIN webhooks w ON w.id = d.webhook_id
            WHERE d.id = :id AND d.organization_id = :org_id
            LIMIT 1
        ');
        $stmt->execute([':id' => $deliveryId, ':org_id' => $organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return [
                'success' => false,
                'error' => 'Delivery record not found or access denied.'
            ];
        }

        $maxRetries = SystemSettingsService::getInteger('webhook_retries', 3);
        $backoffBase = SystemSettingsService::getInteger('webhook_backoff_base_seconds', 60);
        $maxRetryDelay = SystemSettingsService::getInteger('webhook_max_retry_delay', 3600);
        $connectTimeout = SystemSettingsService::getInteger('webhook_connect_timeout', 3);
        $totalTimeout = max($connectTimeout, SystemSettingsService::getInteger('webhook_timeout', 5));

        $currentAttempts = (int) ($row['attempts'] ?? 1);
        if ($currentAttempts >= $maxRetries) {
            return [
                'success' => false,
                'error' => "Maximum retry attempts ({$maxRetries}) reached.",
                'attempts' => $currentAttempts,
                'next_retry_at' => null
            ];
        }

        $attempts = $currentAttempts + 1;
        $url = (string) $row['url'];
        $secret = (string) CryptoService::decryptValue((string) $row['secret']);
        $payloadJson = is_string($row['payload']) ? $row['payload'] : json_encode($row['payload']);
        $signature = hash_hmac('sha256', $payloadJson, $secret);
        $timestamp = time();

        // SSRF check & DNS rebinding resolution
        $errorMsg = null;
        $resolvedIp = null;
        if (!self::isSafeUrl($url, $errorMsg, $resolvedIp)) {
            $delay = min($maxRetryDelay, (int) (pow(2, min(20, $attempts)) * $backoffBase));
            $nextRetry = $attempts < $maxRetries ? date('Y-m-d H:i:s', time() + $delay) : null;
            $uStmt = $db->prepare('UPDATE webhook_deliveries SET attempts = ?, next_retry_at = ?, error_message = ? WHERE id = ?');
            $uStmt->execute([$attempts, $nextRetry, 'SSRF Blocked: ' . ($errorMsg ?? 'Unsafe URL'), $deliveryId]);

            return [
                'success' => false,
                'error' => 'SSRF Protection: ' . ($errorMsg ?? 'Target URL is blocked.'),
                'attempts' => $attempts,
                'next_retry_at' => $nextRetry
            ];
        }

        $headers = [
            'Content-Type: application/json; charset=utf-8',
            'User-Agent: AI-Chatbot-Webhook/1.0',
            'X-Webhook-Event: ' . $row['event_type'],
            'X-Webhook-Delivery: ' . $row['event_id'],
            'X-Webhook-Timestamp: ' . $timestamp,
            'X-Webhook-Signature: sha256=' . $signature,
            'X-Webhook-Retry-Attempt: ' . $attempts
        ];

        $parsedUrl = parse_url($url);
        $urlHost = $parsedUrl['host'] ?? '';
        $urlPort = (int)($parsedUrl['port'] ?? (($parsedUrl['scheme'] ?? 'https') === 'https' ? 443 : 80));

        $curlOpts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payloadJson,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $totalTimeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ];

        // Pin IP via CURLOPT_RESOLVE to prevent TOCTOU DNS rebinding
        if (!empty($resolvedIp) && !empty($urlHost)) {
            $curlOpts[CURLOPT_RESOLVE] = ["{$urlHost}:{$urlPort}:{$resolvedIp}"];
        }

        $startTime = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, $curlOpts);

        $responseBody = curl_exec($ch);
        $durationMs = (int)round((microtime(true) - $startTime) * 1000);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        $isSuccess = ($httpCode >= 200 && $httpCode < 300);
        $status = $isSuccess ? 'success' : 'failed';
        $errorMessage = $curlError ?: ($isSuccess ? null : 'HTTP response code ' . $httpCode);
        $truncatedBody = is_string($responseBody) ? mb_substr($responseBody, 0, 2048) : null;
        $delay = min($maxRetryDelay, (int) (pow(2, min(20, $attempts)) * $backoffBase));
        $nextRetry = ($isSuccess || $attempts >= $maxRetries) ? null : date('Y-m-d H:i:s', time() + $delay);

        $upd = $db->prepare('
            UPDATE webhook_deliveries
            SET response_code = ?, response_body = ?, error_message = ?, duration_ms = ?, status = ?, attempts = ?, next_retry_at = ?, delivered_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ');
        $upd->execute([
            $httpCode > 0 ? $httpCode : null,
            $truncatedBody,
            $errorMessage,
            $durationMs,
            $status,
            $attempts,
            $nextRetry,
            $deliveryId
        ]);

        return [
            'success' => $isSuccess,
            'status_code' => $httpCode,
            'status' => $status,
            'error' => $errorMessage,
            'duration_ms' => $durationMs,
            'attempts' => $attempts,
            'next_retry_at' => $nextRetry,
            'delivery_id' => $deliveryId
        ];
    }

    /**
     * Construct signed envelope, send HTTP POST, and record delivery in webhook_deliveries
     */
    public static function sendPayload(
        int $webhookId,
        int $organizationId,
        string $url,
        string $secret,
        string $eventType,
        array $eventData
    ): array {
        $eventId = 'evt_' . bin2hex(random_bytes(16));
        $timestamp = time();
        $isoDate = gmdate('Y-m-d\TH:i:s\Z');

        $envelope = [
            'id' => $eventId,
            'event' => $eventType,
            'timestamp' => $timestamp,
            'created_at' => $isoDate,
            'organization_id' => $organizationId,
            'data' => $eventData
        ];

        $payloadJson = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($payloadJson === false) {
            $payloadJson = '{}';
        }

        // Calculate HMAC SHA-256 signature (decrypt encrypted secret transparently)
        $plainSecret = (string) CryptoService::decryptValue($secret);
        $signature = hash_hmac('sha256', $payloadJson, $plainSecret);

        // SSRF check & DNS rebinding resolution
        $errorMsg = null;
        $resolvedIp = null;
        if (!self::isSafeUrl($url, $errorMsg, $resolvedIp)) {
            self::logDelivery(
                $webhookId,
                $organizationId,
                $eventType,
                $eventId,
                $envelope,
                0,
                null,
                'SSRF Protection Blocked Request: ' . ($errorMsg ?? 'Unsafe URL'),
                0,
                'failed'
            );

            return [
                'success' => false,
                'status_code' => 0,
                'error' => 'SSRF Protection: ' . ($errorMsg ?? 'Target URL is blocked.'),
                'duration_ms' => 0,
                'event_id' => $eventId
            ];
        }

        $headers = [
            'Content-Type: application/json; charset=utf-8',
            'User-Agent: AI-Chatbot-Webhook/1.0',
            'X-Webhook-Event: ' . $eventType,
            'X-Webhook-Delivery: ' . $eventId,
            'X-Webhook-Timestamp: ' . $timestamp,
            'X-Webhook-Signature: sha256=' . $signature
        ];

        $parsedUrl = parse_url($url);
        $urlHost = $parsedUrl['host'] ?? '';
        $urlPort = (int)($parsedUrl['port'] ?? (($parsedUrl['scheme'] ?? 'https') === 'https' ? 443 : 80));

        $connectTimeout = SystemSettingsService::getInteger('webhook_connect_timeout', 3);
        $totalTimeout = max($connectTimeout, SystemSettingsService::getInteger('webhook_timeout', 5));

        $curlOpts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payloadJson,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $totalTimeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_MAXREDIRS => 0, // Prevent SSRF via open redirects
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ];

        // Pin IP via CURLOPT_RESOLVE to prevent TOCTOU DNS rebinding
        if (!empty($resolvedIp) && !empty($urlHost)) {
            $curlOpts[CURLOPT_RESOLVE] = ["{$urlHost}:{$urlPort}:{$resolvedIp}"];
        }

        $startTime = microtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, $curlOpts);

        $responseBody = curl_exec($ch);
        $durationMs = (int)round((microtime(true) - $startTime) * 1000);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        $isSuccess = ($httpCode >= 200 && $httpCode < 300);
        $status = $isSuccess ? 'success' : 'failed';
        $errorMessage = $curlError ?: ($isSuccess ? null : 'HTTP response code ' . $httpCode);

        // Truncate response body for storage
        $truncatedBody = is_string($responseBody) ? mb_substr($responseBody, 0, 2048) : null;

        self::logDelivery(
            $webhookId,
            $organizationId,
            $eventType,
            $eventId,
            $envelope,
            $httpCode,
            $truncatedBody,
            $errorMessage,
            $durationMs,
            $status
        );

        return [
            'success' => $isSuccess,
            'status_code' => $httpCode,
            'response_body' => $truncatedBody,
            'error' => $errorMessage,
            'duration_ms' => $durationMs,
            'event_id' => $eventId,
            'signature' => 'sha256=' . $signature
        ];
    }

    /**
     * Log a delivery event into webhook_deliveries
     */
    private static function logDelivery(
        int $webhookId,
        int $organizationId,
        string $eventType,
        string $eventId,
        array $payload,
        int $responseCode,
        ?string $responseBody,
        ?string $errorMessage,
        int $durationMs,
        string $status
    ): void {
        try {
            $db = Database::getConnection();
            $stmt = $db->prepare('
                INSERT INTO webhook_deliveries (
                    webhook_id,
                    organization_id,
                    event_type,
                    event_id,
                    payload,
                    response_code,
                    response_body,
                    error_message,
                    duration_ms,
                    status
                ) VALUES (
                    :webhook_id,
                    :org_id,
                    :event_type,
                    :event_id,
                    :payload,
                    :response_code,
                    :response_body,
                    :error_message,
                    :duration_ms,
                    :status
                )
            ');

            $stmt->execute([
                ':webhook_id' => $webhookId,
                ':org_id' => $organizationId,
                ':event_type' => $eventType,
                ':event_id' => $eventId,
                ':payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ':response_code' => $responseCode > 0 ? $responseCode : null,
                ':response_body' => $responseBody,
                ':error_message' => $errorMessage,
                ':duration_ms' => $durationMs,
                ':status' => $status
            ]);
        } catch (Throwable $e) {
            error_log('Failed to log webhook delivery: ' . $e->getMessage());
        }
    }
}
