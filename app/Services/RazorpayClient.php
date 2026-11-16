<?php

declare(strict_types=1);

namespace App\Services;

use Exception;
use RuntimeException;

class RazorpayClient
{
    private const API_BASE_URL = 'https://api.razorpay.com/v1';

    private ?string $keyId;
    private ?string $keySecret;
    private int $timeoutSeconds;

    public function __construct(?string $keyId = null, ?string $keySecret = null, int $timeoutSeconds = 20)
    {
        $this->keyId = $keyId ?? BillingConfig::getKeyId();
        $this->keySecret = $keySecret ?? BillingConfig::getKeySecret();
        $this->timeoutSeconds = $timeoutSeconds;
    }

    /**
     * Create an order on Razorpay server
     */
    public function createOrder(array $params): array
    {
        if (empty($this->keyId) || empty($this->keySecret)) {
            throw new RuntimeException('Razorpay API keys are not configured. Please set RAZORPAY_KEY_ID and RAZORPAY_KEY_SECRET.');
        }

        if (empty($params['amount']) || (int)$params['amount'] <= 0) {
            throw new RuntimeException('Order amount must be greater than zero.');
        }

        $payload = [
            'amount' => (int) $params['amount'],
            'currency' => $params['currency'] ?? 'INR',
            'receipt' => (string) ($params['receipt'] ?? ('rcpt_' . bin2hex(random_bytes(8)))),
            'notes' => (array) ($params['notes'] ?? [])
        ];

        return $this->request('POST', '/orders', $payload);
    }

    /**
     * Fetch order details by Razorpay order ID
     */
    public function fetchOrder(string $orderId): array
    {
        if (empty($this->keyId) || empty($this->keySecret)) {
            throw new RuntimeException('Razorpay API keys are not configured.');
        }

        return $this->request('GET', '/orders/' . urlencode($orderId));
    }

    /**
     * Fetch payment details by Razorpay payment ID
     */
    public function fetchPayment(string $paymentId): array
    {
        if (empty($this->keyId) || empty($this->keySecret)) {
            throw new RuntimeException('Razorpay API keys are not configured.');
        }

        return $this->request('GET', '/payments/' . urlencode($paymentId));
    }

    /**
     * Verify the checkout signature returned by Razorpay Checkout JavaScript SDK.
     * Formula: HMAC_SHA256(order_id + "|" + payment_id, key_secret)
     */
    public function verifyCheckoutSignature(
        string $orderId,
        string $paymentId,
        string $signature,
        ?string $customSecret = null
    ): bool {
        $secret = $customSecret ?? $this->keySecret ?? BillingConfig::getKeySecret();

        if (empty($secret) || empty($orderId) || empty($paymentId) || empty($signature)) {
            return false;
        }

        $payload = $orderId . '|' . $paymentId;
        $expectedSignature = hash_hmac('sha256', $payload, $secret);

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Verify Razorpay Webhook signature against raw request body.
     * Formula: HMAC_SHA256(raw_body, webhook_secret)
     */
    public static function verifyWebhookSignature(
        string $rawBody,
        string $signature,
        ?string $customWebhookSecret = null
    ): bool {
        $secret = $customWebhookSecret ?? BillingConfig::getWebhookSecret();

        if (empty($secret) || empty($rawBody) || empty($signature)) {
            return false;
        }

        $expectedSignature = hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Execute HTTP request to Razorpay REST API with bounded retry on rate-limit (429) or transient 5xx.
     */
    private function request(string $method, string $endpoint, ?array $body = null): array
    {
        $url = self::API_BASE_URL . $endpoint;
        $maxAttempts = 4;
        $backoffUs = [400000, 900000, 1800000];

        $headers = [
            'Content-Type: application/json',
            'User-Agent: MonkITX-AIChatbot-Billing/1.0'
        ];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ch = curl_init();

            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_USERPWD => $this->keyId . ':' . $this->keySecret,
                CURLOPT_TIMEOUT => max(20, $this->timeoutSeconds),
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2
            ]);

            if (strtoupper($method) === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body ?? []));
            } elseif (strtoupper($method) !== 'GET') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
                if ($body !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
                }
            }

            $response = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                throw new RuntimeException('Razorpay API network error: ' . $curlError);
            }

            $decoded = json_decode((string) $response, true);

            if (($httpCode === 429 || in_array($httpCode, [502, 503, 504], true)) && $attempt < $maxAttempts) {
                usleep($backoffUs[$attempt - 1]);
                continue;
            }

            if ($httpCode >= 400) {
                $errorDesc = $decoded['error']['description'] ?? ('HTTP Error ' . $httpCode);
                throw new RuntimeException('Razorpay API error [' . $httpCode . ']: ' . $errorDesc);
            }

            if (!is_array($decoded)) {
                throw new RuntimeException('Invalid JSON response received from Razorpay API.');
            }

            return $decoded;
        }

        throw new RuntimeException('Razorpay API request failed after retries.');
    }
}
