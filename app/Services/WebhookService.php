<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use PDO;
use Throwable;

class WebhookService
{
    /**
     * Supported webhook event types
     */
    public const SUPPORTED_EVENTS = [
        'conversation.created' => 'Triggered when a new conversation session begins',
        'conversation.status_changed' => 'Triggered when a conversation status changes (active, closed, escalated)',
        'lead.created' => 'Triggered when a visitor submits contact details or becomes a lead',
        'contact.created' => 'Triggered when a new contact record is created in CRM',
        'contact.updated' => 'Triggered when an existing contact is updated with new details',
        'webhook.test' => 'Manual ping test from the Integrations dashboard'
    ];

    /**
     * Validate whether an endpoint URL is safe from SSRF attacks
     */
    public static function isSafeUrl(string $url, ?string &$errorMessage = null): bool
    {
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

        if (in_array($host, $blockedHosts, true)) {
            $errorMessage = 'Webhook destinations targeting localhost or internal infrastructure are blocked.';
            return false;
        }

        // Check if host resolves to private/loopback IP address
        $ip = gethostbyname($host);

        // If DNS fails to resolve or returns the same unresolvable hostname
        if ($ip === $host && !filter_var($host, FILTER_VALIDATE_IP)) {
            // Unresolvable hostname in production
            $errorMessage = 'Target hostname could not be resolved.';
            return false;
        }

        // Validate that IP is not in private or reserved network ranges
        // (10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 127.0.0.0/8, 169.254.0.0/16, etc.)
        $isPublicIp = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );

        // Allow webhook test mock servers only if explicit env variable or mock domain is used
        $allowLocalMock = (getenv('APP_ENV') === 'testing' || str_ends_with($host, '.webhook.site') || str_ends_with($host, '.requestcatcher.com') || str_ends_with($host, '.pipedream.net') || str_ends_with($host, '.ngrok-free.app'));

        if (!$isPublicIp && !$allowLocalMock) {
            $errorMessage = 'Webhook destinations resolving to private, local, or cloud metadata IP ranges are blocked for security.';
            return false;
        }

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

        // Calculate HMAC SHA-256 signature
        $signature = hash_hmac('sha256', $payloadJson, $secret);

        // SSRF check
        $errorMsg = null;
        if (!self::isSafeUrl($url, $errorMsg)) {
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

        $startTime = microtime(true);
        $ch = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payloadJson,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_MAXREDIRS => 0, // Prevent SSRF via open redirects
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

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
