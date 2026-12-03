<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use RuntimeException;

/**
 * Cloudflare R2 S3-compatible Object Storage client using AWS Signature Version 4.
 * Zero external SDK dependencies; uses PHP cURL and hash_hmac('sha256', ...).
 */
class R2StorageService
{
    private const SERVICE = 's3';
    private const DEFAULT_TIMEOUT = 20;

    private static function env(string $key, string $default = ''): string
    {
        $val = Config::get($key);
        if ($val !== null && $val !== '') {
            return trim((string) $val);
        }
        $g = getenv($key);
        if ($g !== false && $g !== '') {
            return trim((string) $g);
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return trim((string) $_ENV[$key]);
        }
        return $default;
    }

    public static function getConfig(): array
    {
        $accountId = self::env('R2_ACCOUNT_ID');
        $accessKey = self::env('R2_ACCESS_KEY_ID');
        $secretKey = self::env('R2_SECRET_ACCESS_KEY');
        $bucket = self::env('R2_BUCKET');
        $region = self::env('R2_REGION', 'auto');
        $endpoint = rtrim(self::env('R2_ENDPOINT'), '/');
        if ($endpoint === '' && $accountId !== '') {
            $endpoint = 'https://' . $accountId . '.r2.cloudflarestorage.com';
        }
        $publicUrl = rtrim(self::env('R2_PUBLIC_URL'), '/');
        $maxUploadBytes = (int) self::env('R2_MAX_UPLOAD_BYTES', '5242880');
        if ($maxUploadBytes <= 0) {
            $maxUploadBytes = 5242880;
        }

        return [
            'account_id' => $accountId,
            'access_key_id' => $accessKey,
            'secret_access_key' => $secretKey,
            'bucket' => $bucket,
            'region' => $region !== '' ? $region : 'auto',
            'endpoint' => $endpoint,
            'public_url' => $publicUrl,
            'max_upload_bytes' => $maxUploadBytes,
        ];
    }

    public static function isConfigured(): bool
    {
        $cfg = self::getConfig();
        return $cfg['endpoint'] !== ''
            && $cfg['access_key_id'] !== ''
            && $cfg['secret_access_key'] !== ''
            && $cfg['bucket'] !== '';
    }

    public static function getMaxUploadBytes(): int
    {
        return self::getConfig()['max_upload_bytes'];
    }

    public static function getDiagnostics(): array
    {
        $cfg = self::getConfig();
        $parsed = $cfg['endpoint'] !== '' ? parse_url($cfg['endpoint']) : null;
        $endpointHost = is_array($parsed) && !empty($parsed['host'])
            ? $parsed['host'] . (!empty($parsed['port']) ? ':' . $parsed['port'] : '')
            : '';

        return [
            'configured' => self::isConfigured(),
            'provider' => 'cloudflare_r2',
            'bucket' => $cfg['bucket'] !== '' ? $cfg['bucket'] : null,
            'region' => $cfg['region'],
            'endpoint_host' => $endpointHost !== '' ? $endpointHost : null,
            'public_url_configured' => $cfg['public_url'] !== '',
            'max_upload_bytes' => $cfg['max_upload_bytes'],
        ];
    }

    public static function getPublicUrl(string $objectKey): ?string
    {
        $cfg = self::getConfig();
        if ($cfg['public_url'] === '') {
            return null;
        }
        $encoded = implode('/', array_map('rawurlencode', explode('/', ltrim($objectKey, '/'))));
        return $cfg['public_url'] . '/' . $encoded;
    }

    public static function putObject(string $objectKey, string $binaryBody, string $contentType): array
    {
        $res = self::signedRequest('PUT', $objectKey, $binaryBody, [
            'Content-Type' => $contentType,
        ]);

        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException(
                'Cloudflare R2 upload failed with HTTP ' . $res['status'] . ($res['error'] ? ': ' . $res['error'] : ''),
                502
            );
        }

        return [
            'object_key' => ltrim($objectKey, '/'),
            'etag' => trim((string) ($res['headers']['etag'] ?? ''), '"'),
            'status' => $res['status'],
        ];
    }

    public static function getObject(string $objectKey): array
    {
        $res = self::signedRequest('GET', $objectKey);
        if ($res['status'] === 404) {
            throw new RuntimeException('Asset object not found in Cloudflare R2 storage.', 404);
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException('Cloudflare R2 retrieval failed with HTTP ' . $res['status'], 502);
        }

        return [
            'body' => $res['body'],
            'content_type' => $res['headers']['content-type'] ?? 'application/octet-stream',
            'etag' => trim((string) ($res['headers']['etag'] ?? ''), '"'),
            'content_length' => strlen($res['body']),
        ];
    }

    public static function headObject(string $objectKey): ?array
    {
        $res = self::signedRequest('HEAD', $objectKey);
        if ($res['status'] === 404) {
            return null;
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException('Cloudflare R2 HEAD failed with HTTP ' . $res['status'], 502);
        }

        return [
            'content_type' => $res['headers']['content-type'] ?? 'application/octet-stream',
            'etag' => trim((string) ($res['headers']['etag'] ?? ''), '"'),
            'content_length' => (int) ($res['headers']['content-length'] ?? 0),
        ];
    }

    public static function deleteObject(string $objectKey): bool
    {
        $res = self::signedRequest('DELETE', $objectKey);
        if ($res['status'] === 404) {
            return true;
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException('Cloudflare R2 deletion failed with HTTP ' . $res['status'], 502);
        }
        return true;
    }

    private static function signedRequest(string $method, string $objectKey, string $payload = '', array $extraHeaders = []): array
    {
        if (!self::isConfigured()) {
            throw new RuntimeException(
                'Cloudflare R2 storage is not configured. Please set R2_ACCOUNT_ID (or R2_ENDPOINT), R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY, and R2_BUCKET.',
                503
            );
        }

        $cfg = self::getConfig();
        $cleanKey = ltrim($objectKey, '/');
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', $cleanKey)));
        $bucketEncoded = rawurlencode($cfg['bucket']);

        $endpointParts = parse_url($cfg['endpoint']);
        if (!is_array($endpointParts) || empty($endpointParts['scheme']) || empty($endpointParts['host'])) {
            throw new RuntimeException('Invalid R2_ENDPOINT configuration.', 500);
        }

        $basePath = isset($endpointParts['path']) ? rtrim($endpointParts['path'], '/') : '';
        $canonicalUri = $basePath . '/' . $bucketEncoded . '/' . $encodedKey;
        $url = $endpointParts['scheme'] . '://' . $endpointParts['host']
            . (!empty($endpointParts['port']) ? ':' . $endpointParts['port'] : '')
            . $canonicalUri;

        $hostHeader = $endpointParts['host'] . (!empty($endpointParts['port']) ? ':' . $endpointParts['port'] : '');
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $payloadHash = hash('sha256', $payload);

        $headers = [
            'host' => $hostHeader,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        foreach ($extraHeaders as $k => $v) {
            $headers[strtolower((string) $k)] = trim((string) $v);
        }
        ksort($headers);

        $canonicalHeaders = '';
        $signedHeadersList = [];
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= $k . ':' . $v . "\n";
            $signedHeadersList[] = $k;
        }
        $signedHeaders = implode(';', $signedHeadersList);

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            '', // query string
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $credentialScope = $dateStamp . '/' . $cfg['region'] . '/' . self::SERVICE . '/aws4_request';
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kSecret = 'AWS4' . $cfg['secret_access_key'];
        $kDate = hash_hmac('sha256', $dateStamp, $kSecret, true);
        $kRegion = hash_hmac('sha256', $cfg['region'], $kDate, true);
        $kService = hash_hmac('sha256', self::SERVICE, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authorization = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $cfg['access_key_id'],
            $credentialScope,
            $signedHeaders,
            $signature
        );

        $curlHeaders = ['Authorization: ' . $authorization];
        foreach ($headers as $k => $v) {
            if ($k === 'host') {
                continue;
            }
            $curlHeaders[] = $k . ': ' . $v;
        }
        if ($method === 'PUT') {
            $curlHeaders[] = 'Content-Length: ' . strlen($payload);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL for Cloudflare R2 request.', 500);
        }

        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_TIMEOUT => self::DEFAULT_TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$respHeaders): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);

        if ($method === 'PUT') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        } elseif ($method === 'HEAD') {
            curl_setopt($ch, CURLOPT_NOBODY, true);
        }

        $body = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false && $curlErr !== '') {
            throw new RuntimeException('Cloudflare R2 network error: ' . $curlErr, 502);
        }

        return [
            'status' => $httpStatus,
            'headers' => $respHeaders,
            'body' => is_string($body) ? $body : '',
            'error' => $curlErr,
        ];
    }
}
