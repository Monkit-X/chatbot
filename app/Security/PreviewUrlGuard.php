<?php

declare(strict_types=1);

namespace App\Security;

/**
 * SSRF-hardened URL validator and bounded redirect inspector for website preview checks (SEC-01).
 */
class PreviewUrlGuard
{
    public const DEFAULT_MAX_REDIRECTS = 3;
    public const DEFAULT_TOTAL_TIMEOUT_SECONDS = 8;
    public const DEFAULT_MAX_RESPONSE_BYTES = 65536;

    /** @var array<int, int> */
    private const ALLOWED_PORTS = [80, 443];

    /** @var array<int, string> */
    private const BLOCKED_IP_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.88.99.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::1/128',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
        '2001:db8::/32',
    ];

    /**
     * Check whether an IPv4 or IPv6 address is publicly routable (rejecting loopback, private, link-local, CGNAT, multicast, reserved).
     */
    public static function isPublicIp(string $ip): bool
    {
        $clean = trim($ip, "[] \t\r\n");
        if ($clean === '' || !filter_var($clean, FILTER_VALIDATE_IP)) {
            return false;
        }

        // Unwrap IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1 or ::ffff:7f00:1)
        $packed = @inet_pton($clean);
        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
            $mappedV4 = @inet_ntop(substr($packed, 12, 4));
            if ($mappedV4 === false) {
                return false;
            }
            return self::isPublicIp($mappedV4);
        }

        if (filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        foreach (self::BLOCKED_IP_CIDRS as $cidr) {
            if (self::ipInCidr($packed, $cidr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate scheme, authority, port, hostname, and resolved DNS IPs before any outbound connection.
     *
     * @param callable|null $dnsResolver Optional resolver fn(string $host): array<int, string>
     * @return array{ok:bool, url:string, scheme:string, host:string, port:int, resolved_ip:string, error:?string, status_code:int}
     */
    public static function validateUrlTarget(string $rawUrl, ?callable $dnsResolver = null): array
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F\s]/', $trimmed)) {
            return self::invalidTarget($trimmed, 'Invalid website URL.', 400);
        }

        // Only auto-prepend https:// when no scheme is present; reject explicit non-HTTP(S) schemes like file://, gopher://, ftp://
        if (!preg_match('/^[a-z][a-z0-9+.-]*:/i', $trimmed)) {
            $trimmed = 'https://' . ltrim($trimmed, '/');
        }

        $parts = @parse_url($trimmed);
        if (!is_array($parts)) {
            return self::invalidTarget($trimmed, 'Invalid website URL.', 400);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return self::invalidTarget($trimmed, 'Only HTTP and HTTPS URLs are allowed.', 400);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return self::invalidTarget($trimmed, 'URLs with embedded credentials are not allowed.', 400);
        }

        $rawHost = trim((string) ($parts['host'] ?? ''));
        $host = strtolower(rtrim(trim($rawHost, '[]'), '.'));
        if ($host === '') {
            return self::invalidTarget($trimmed, 'Invalid website URL.', 400);
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, self::ALLOWED_PORTS, true)) {
            return self::invalidTarget($trimmed, 'Unsupported URL port for preview.', 400);
        }

        if (self::isBlockedInternalHostname($host)) {
            return self::invalidTarget($trimmed, 'Private or unresolvable hostnames cannot be fetched for preview.', 200);
        }

        $resolvedIps = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $resolvedIps[] = $host;
        } else {
            $resolvedIps = self::resolveHostIps($host, $dnsResolver);
        }

        if (empty($resolvedIps)) {
            return self::invalidTarget($trimmed, 'Private or unresolvable hostnames cannot be fetched for preview.', 200);
        }

        $selectedIp = null;
        foreach ($resolvedIps as $candidateIp) {
            if (!self::isPublicIp($candidateIp)) {
                return self::invalidTarget($trimmed, 'Private or unresolvable hostnames cannot be fetched for preview.', 200);
            }
            if ($selectedIp === null || (filter_var($candidateIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && filter_var($selectedIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false)) {
                $selectedIp = $candidateIp;
            }
        }

        return [
            'ok' => true,
            'url' => $trimmed,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'resolved_ip' => (string) $selectedIp,
            'error' => null,
            'status_code' => 200,
        ];
    }

    /**
     * Inspect a website URL safely with manual hop-by-hop redirect validation, DNS pinning,
     * tight timeouts, and response-size caps.
     *
     * @param callable|null $hopFetcher Optional fn(array $target, int $timeoutSec, int $maxBytes): array{status:int, headers:array<string,string>, error:?string, timed_out?:bool, oversized?:bool}
     * @param callable|null $dnsResolver Optional fn(string $host): array<int, string>
     * @return array{http_status:int, payload:array<string, mixed>}
     */
    public static function inspectUrl(
        string $rawUrl,
        ?callable $hopFetcher = null,
        ?callable $dnsResolver = null,
        int $maxRedirects = self::DEFAULT_MAX_REDIRECTS,
        int $totalTimeoutSeconds = self::DEFAULT_TOTAL_TIMEOUT_SECONDS,
        int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES
    ): array {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return [
                'http_status' => 400,
                'payload' => ['success' => false, 'error' => 'Website URL is required.'],
            ];
        }

        $target = self::validateUrlTarget($trimmed, $dnsResolver);
        if (!$target['ok']) {
            if ($target['status_code'] >= 400) {
                return [
                    'http_status' => $target['status_code'],
                    'payload' => ['success' => false, 'error' => $target['error']],
                ];
            }
            return [
                'http_status' => 200,
                'payload' => [
                    'success' => true,
                    'embeddable' => false,
                    'url' => $target['url'],
                    'reason' => $target['error'],
                ],
            ];
        }

        $deadline = microtime(true) + max(1, $totalTimeoutSeconds);
        $currentTarget = $target;

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $remaining = (int) ceil($deadline - microtime(true));
            if ($remaining <= 0) {
                return [
                    'http_status' => 200,
                    'payload' => [
                        'success' => true,
                        'embeddable' => false,
                        'url' => $currentTarget['url'],
                        'reason' => 'Preview request timed out while connecting to target website.',
                    ],
                ];
            }

            $perHopTimeout = min(4, max(1, $remaining));
            $res = $hopFetcher !== null
                ? $hopFetcher($currentTarget, $perHopTimeout, $maxResponseBytes)
                : self::fetchHopWithCurl($currentTarget, $perHopTimeout, $maxResponseBytes);

            if (!empty($res['timed_out'])) {
                return [
                    'http_status' => 200,
                    'payload' => [
                        'success' => true,
                        'embeddable' => false,
                        'url' => $currentTarget['url'],
                        'reason' => 'Preview request timed out while connecting to target website.',
                    ],
                ];
            }

            if (!empty($res['oversized'])) {
                return [
                    'http_status' => 200,
                    'payload' => [
                        'success' => true,
                        'embeddable' => false,
                        'url' => $currentTarget['url'],
                        'reason' => 'Target website response exceeded the preview size limit.',
                    ],
                ];
            }

            $status = (int) ($res['status'] ?? 0);
            $headers = is_array($res['headers'] ?? null) ? $res['headers'] : [];
            if ($status === 0) {
                return [
                    'http_status' => 200,
                    'payload' => [
                        'success' => true,
                        'embeddable' => false,
                        'url' => $currentTarget['url'],
                        'reason' => 'Could not reach target website.',
                    ],
                ];
            }

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                $location = trim((string) ($headers['location'] ?? ''));
                if ($location === '') {
                    return [
                        'http_status' => 200,
                        'payload' => [
                            'success' => true,
                            'embeddable' => false,
                            'url' => $currentTarget['url'],
                            'reason' => 'Target website returned an incomplete redirect.',
                        ],
                    ];
                }

                if ($hop >= $maxRedirects) {
                    return [
                        'http_status' => 200,
                        'payload' => [
                            'success' => true,
                            'embeddable' => false,
                            'url' => $currentTarget['url'],
                            'reason' => 'Too many redirects while inspecting preview URL.',
                        ],
                    ];
                }

                $nextUrl = self::resolveRedirectUrl($currentTarget['url'], $location);
                if ($nextUrl === null) {
                    return [
                        'http_status' => 200,
                        'payload' => [
                            'success' => true,
                            'embeddable' => false,
                            'url' => $currentTarget['url'],
                            'reason' => 'Redirect target URL is invalid or blocked.',
                        ],
                    ];
                }

                $nextTarget = self::validateUrlTarget($nextUrl, $dnsResolver);
                if (!$nextTarget['ok']) {
                    return [
                        'http_status' => 200,
                        'payload' => [
                            'success' => true,
                            'embeddable' => false,
                            'url' => $currentTarget['url'],
                            'reason' => 'Redirect target cannot be fetched for preview.',
                        ],
                    ];
                }

                $currentTarget = $nextTarget;
                continue;
            }

            $xfo = strtolower((string) ($headers['x-frame-options'] ?? ''));
            $csp = strtolower((string) ($headers['content-security-policy'] ?? ''));
            $blockedByXfo = ($xfo === 'deny' || $xfo === 'sameorigin');
            $blockedByCsp = preg_match('/frame-ancestors\s+([^;]+)/i', $csp, $m) && !str_contains($m[1], '*');
            $embeddable = !$blockedByXfo && !$blockedByCsp;

            return [
                'http_status' => 200,
                'payload' => [
                    'success' => true,
                    'embeddable' => $embeddable,
                    'url' => $currentTarget['url'],
                    'http_status' => $status,
                    'reason' => $embeddable ? null : 'Target website blocks iframe embedding via X-Frame-Options or CSP frame-ancestors.',
                ],
            ];
        }

        return [
            'http_status' => 200,
            'payload' => [
                'success' => true,
                'embeddable' => false,
                'url' => $currentTarget['url'],
                'reason' => 'Too many redirects while inspecting preview URL.',
            ],
        ];
    }

    /**
     * Resolve relative or scheme-relative redirect Location against the current URL safely.
     */
    public static function resolveRedirectUrl(string $baseUrl, string $location): ?string
    {
        $loc = trim($location);
        if ($loc === '' || preg_match('/[\x00-\x1F\x7F]/', $loc)) {
            return null;
        }

        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $loc)) {
            return $loc;
        }

        $base = @parse_url($baseUrl);
        if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return null;
        }

        $scheme = strtolower((string) $base['scheme']);
        $host = (string) $base['host'];
        $port = isset($base['port']) ? ':' . (int) $base['port'] : '';

        if (str_starts_with($loc, '//')) {
            return $scheme . ':' . $loc;
        }

        if (str_starts_with($loc, '/')) {
            return "{$scheme}://{$host}{$port}{$loc}";
        }

        $basePath = (string) ($base['path'] ?? '/');
        $dir = preg_replace('#/[^/]*$#', '/', $basePath);
        if ($dir === '' || $dir === null) {
            $dir = '/';
        }
        return "{$scheme}://{$host}{$port}{$dir}{$loc}";
    }

    /**
     * @return array<int, string>
     */
    private static function resolveHostIps(string $host, ?callable $dnsResolver): array
    {
        if ($dnsResolver !== null) {
            $custom = $dnsResolver($host);
            if (!is_array($custom)) {
                return [];
            }
            $out = [];
            foreach ($custom as $ip) {
                $clean = trim((string) $ip);
                if (filter_var($clean, FILTER_VALIDATE_IP)) {
                    $out[] = $clean;
                }
            }
            return array_values(array_unique($out));
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!is_array($rec)) {
                    continue;
                }
                $ip = (string) ($rec['ip'] ?? ($rec['ipv6'] ?? ''));
                if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                    $ips[] = $ip;
                }
            }
        }

        if (empty($ips)) {
            $v4List = @gethostbynamel($host);
            if (is_array($v4List)) {
                foreach ($v4List as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP)) {
                        $ips[] = $ip;
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * @param array{url:string, host:string, port:int, resolved_ip:string} $target
     * @return array{status:int, headers:array<string,string>, error:?string, timed_out:bool, oversized:bool}
     */
    private static function fetchHopWithCurl(array $target, int $timeoutSec, int $maxBytes): array
    {
        $ch = curl_init($target['url']);
        if ($ch === false) {
            return ['status' => 0, 'headers' => [], 'error' => 'Could not initialize HTTP client', 'timed_out' => false, 'oversized' => false];
        }

        $headers = [];
        $headerBytes = 0;
        $bodyBytes = 0;
        $oversized = false;

        $pinIp = filter_var($target['resolved_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ? "[{$target['resolved_ip']}]"
            : $target['resolved_ip'];
        $pinHost = filter_var($target['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ? "[{$target['host']}]"
            : $target['host'];

        $opts = [
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_TIMEOUT => $timeoutSec,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeoutSec),
            CURLOPT_MAXFILESIZE => $maxBytes,
            CURLOPT_USERAGENT => 'MonkITX-WidgetPreview/1.0',
            CURLOPT_RESOLVE => ["{$pinHost}:{$target['port']}:{$pinIp}"],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers, &$headerBytes, &$oversized): int {
                $len = strlen($line);
                $headerBytes += $len;
                if ($headerBytes > 32768) {
                    $oversized = true;
                    return 0;
                }
                $kv = explode(':', $line, 2);
                if (count($kv) === 2) {
                    $headers[strtolower(trim($kv[0]))] = trim($kv[1]);
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$bodyBytes, $maxBytes, &$oversized): int {
                $len = strlen($chunk);
                $bodyBytes += $len;
                if ($bodyBytes > $maxBytes) {
                    $oversized = true;
                    return 0;
                }
                return $len;
            },
        ];

        if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            if (defined('CURLOPT_REDIR_PROTOCOLS')) {
                $opts[CURLOPT_REDIR_PROTOCOLS] = 0;
            }
        }

        curl_setopt_array($ch, $opts);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $timedOut = ($errno === CURLE_OPERATION_TIMEDOUT);
        if ($errno === CURLE_FILESIZE_EXCEEDED || ($oversized && $errno === CURLE_WRITE_ERROR)) {
            $oversized = true;
        }

        return [
            'status' => $status,
            'headers' => $headers,
            'error' => $errno !== 0 ? 'Transport failure' : null,
            'timed_out' => $timedOut,
            'oversized' => $oversized,
        ];
    }

    private static function isBlockedInternalHostname(string $host): bool
    {
        if ($host === 'localhost' || $host === 'ip6-localhost' || $host === 'ip6-loopback') {
            return true;
        }
        foreach (['.localhost', '.local', '.internal', '.localdomain', '.home.arpa'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }
        return false;
    }

    private static function ipInCidr(string $packedIp, string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            return false;
        }
        [$subnet, $prefixStr] = explode('/', $cidr, 2);
        $packedSubnet = @inet_pton($subnet);
        if ($packedSubnet === false || strlen($packedIp) !== strlen($packedSubnet)) {
            return false;
        }

        $prefix = (int) $prefixStr;
        $fullBytes = intdiv($prefix, 8);
        $remBits = $prefix % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedSubnet, 0, $fullBytes)) {
            return false;
        }
        if ($remBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remBits)) & 0xFF;
        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedSubnet[$fullBytes]) & $mask);
    }

    /**
     * @return array{ok:bool, url:string, scheme:string, host:string, port:int, resolved_ip:string, error:?string, status_code:int}
     */
    private static function invalidTarget(string $url, string $error, int $statusCode): array
    {
        return [
            'ok' => false,
            'url' => $url,
            'scheme' => '',
            'host' => '',
            'port' => 0,
            'resolved_ip' => '',
            'error' => $error,
            'status_code' => $statusCode,
        ];
    }
}
