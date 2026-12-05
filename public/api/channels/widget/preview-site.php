<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;

SaaSAuth::requireLogin();
header('Content-Type: application/json; charset=utf-8');

try {
    $rawUrl = trim((string) ($_GET['url'] ?? ''));
    if ($rawUrl === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Website URL is required.']);
        exit;
    }

    if (!preg_match('/^https?:\/\//i', $rawUrl)) {
        $rawUrl = 'https://' . $rawUrl;
    }

    $parts = parse_url($rawUrl);
    if (!is_array($parts) || empty($parts['host']) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid website URL.']);
        exit;
    }

    $host = strtolower((string) $parts['host']);
    $ip = gethostbyname($host);
    if (
        $ip === $host && !filter_var($host, FILTER_VALIDATE_IP)
        || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
    ) {
        echo json_encode([
            'success' => true,
            'embeddable' => false,
            'url' => $rawUrl,
            'reason' => 'Private or unresolvable hostnames cannot be fetched for preview.',
        ]);
        exit;
    }

    $ch = curl_init($rawUrl);
    $headers = [];
    curl_setopt_array($ch, [
        CURLOPT_NOBODY => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_USERAGENT => 'MonkITX-WidgetPreview/1.0',
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
            $kv = explode(':', $line, 2);
            if (count($kv) === 2) {
                $headers[strtolower(trim($kv[0]))] = trim($kv[1]);
            }
            return strlen($line);
        },
    ]);
    curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $finalUrl = (string) (curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $rawUrl);
    $err = curl_error($ch);
    curl_close($ch);

    if ($status === 0) {
        echo json_encode([
            'success' => true,
            'embeddable' => false,
            'url' => $rawUrl,
            'reason' => $err ?: 'Could not reach target website.',
        ]);
        exit;
    }

    $xfo = strtolower((string) ($headers['x-frame-options'] ?? ''));
    $csp = strtolower((string) ($headers['content-security-policy'] ?? ''));
    $blockedByXfo = ($xfo === 'deny' || $xfo === 'sameorigin');
    $blockedByCsp = preg_match('/frame-ancestors\s+([^;]+)/i', $csp, $m) && !str_contains($m[1], '*');

    $embeddable = !$blockedByXfo && !$blockedByCsp;
    echo json_encode([
        'success' => true,
        'embeddable' => $embeddable,
        'url' => $finalUrl,
        'http_status' => $status,
        'reason' => $embeddable ? null : 'Target website blocks iframe embedding via X-Frame-Options or CSP frame-ancestors.',
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to inspect preview URL.']);
}
