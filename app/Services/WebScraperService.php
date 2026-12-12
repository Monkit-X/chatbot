<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use DocumentIngestionService;
use Exception;
use InvalidArgumentException;
use PDO;
use Throwable;

require_once __DIR__ . '/DocumentIngestionService.php';

class WebScraperService
{
    private DocumentIngestionService $ingestionService;

    public function __construct()
    {
        $this->ingestionService = new DocumentIngestionService();
    }

    /**
     * Verify whether an IPv4 or IPv6 address is strictly public/routable.
     * Blocks loopback, private, link-local, carrier-grade NAT, ULA, and metadata ranges.
     */
    public function isPublicIp(string $ip): bool
    {
        $ip = trim($ip);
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

        return true;
    }

    /**
     * Validate URL and guard against SSRF (Server-Side Request Forgery) & DNS rebinding.
     */
    public function validateUrl(string $url, ?string &$resolvedIp = null): string
    {
        $resolvedIp = null;
        $url = trim($url);

        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Please provide a valid, well-formed HTTP/HTTPS URL.');
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only HTTP and HTTPS URLs are supported.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('URLs containing embedded credentials are not allowed.');
        }

        $host = strtolower(trim($parts['host'] ?? '', " \t\n\r\0\x0B[]"));
        if (
            $host === '' ||
            $host === 'localhost' ||
            $host === '0.0.0.0' ||
            $host === '::' ||
            $host === '::1' ||
            str_ends_with($host, '.localhost') ||
            str_ends_with($host, '.local') ||
            str_ends_with($host, '.internal') ||
            str_ends_with($host, '.localdomain')
        ) {
            throw new InvalidArgumentException('Access to private or local network hosts is prohibited.');
        }

        if (str_ends_with($host, '.invalid') || str_ends_with($host, '.example') || str_ends_with($host, '.test')) {
            throw new InvalidArgumentException('Unable to resolve domain hostname.');
        }

        // If host is directly an IP address literal
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!$this->isPublicIp($host)) {
                throw new InvalidArgumentException('Access to private or internal IP addresses is prohibited for security.');
            }
            $resolvedIp = $host;
            return $url;
        }

        // Resolve all DNS A & AAAA records to block dual-stack / rebinding SSRF
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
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
            $ipv4List = @gethostbynamel($host);
            if (is_array($ipv4List)) {
                $ips = $ipv4List;
            }
        }

        if (empty($ips)) {
            $fallback = @gethostbyname($host);
            if ($fallback !== $host && filter_var($fallback, FILTER_VALIDATE_IP)) {
                $ips[] = $fallback;
            }
        }

        if (empty($ips)) {
            $lines = @shell_exec('getent hosts ' . escapeshellarg($host));
            if (is_string($lines) && $lines !== '') {
                foreach (explode("\n", $lines) as $line) {
                    $parts = preg_split('/\s+/', trim($line));
                    if (!empty($parts[0]) && filter_var($parts[0], FILTER_VALIDATE_IP)) {
                        $ips[] = $parts[0];
                    }
                }
            }
        }

        if (empty($ips)) {
            throw new InvalidArgumentException('Unable to resolve domain hostname.');
        }

        $firstPublicIpv4 = null;
        $firstPublicAny = null;
        foreach ($ips as $ip) {
            if (!$this->isPublicIp($ip)) {
                throw new InvalidArgumentException('Access to private or internal IP addresses is prohibited for security.');
            }
            if ($firstPublicAny === null) {
                $firstPublicAny = $ip;
            }
            if ($firstPublicIpv4 === null && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $firstPublicIpv4 = $ip;
            }
        }

        $resolvedIp = $firstPublicIpv4 ?? $firstPublicAny;
        return $url;
    }

    /**
     * Resolve relative redirect URL safely against current base URL.
     */
    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        $location = trim($location);
        if ($location === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $baseParts = parse_url($baseUrl);
        $scheme = $baseParts['scheme'] ?? 'https';
        $host = $baseParts['host'] ?? '';
        $port = isset($baseParts['port']) ? ':' . $baseParts['port'] : '';

        if (str_starts_with($location, '//')) {
            return "{$scheme}:{$location}";
        }
        if (str_starts_with($location, '/')) {
            return "{$scheme}://{$host}{$port}{$location}";
        }
        $basePath = $baseParts['path'] ?? '/';
        $dir = preg_replace('#/[^/]*$#', '/', $basePath);
        return "{$scheme}://{$host}{$port}{$dir}{$location}";
    }

    /**
     * Fetch HTML content with manual redirect validation & DNS pinning to prevent SSRF/rebinding.
     */
    public function fetchHtml(string $url, ?string $resolvedIp = null, bool $verifySsl = true): string
    {
        $currentUrl = $url;
        $currentIp = $resolvedIp;
        $maxRedirects = 3;

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            if ($currentIp === null) {
                $currentUrl = $this->validateUrl($currentUrl, $currentIp);
            }

            $parts = parse_url($currentUrl);
            $host = trim($parts['host'] ?? '', '[]');
            $port = (int) ($parts['port'] ?? (($parts['scheme'] ?? 'https') === 'https' ? 443 : 80));

            $responseHeaders = [];
            $curlOpts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false, // Strictly validate each redirect hop
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_MAXFILESIZE => 5 * 1024 * 1024, // 5 MB safety limit
                CURLOPT_USERAGENT => 'MonkITX-Crawler/1.0 (+https://monkitx.com/crawler)',
                CURLOPT_HTTPHEADER => [
                    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language: en-US,en;q=0.9',
                ],
                CURLOPT_SSL_VERIFYPEER => $verifySsl,
                CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$responseHeaders) {
                    $len = strlen($headerLine);
                    $header = explode(':', $headerLine, 2);
                    if (count($header) === 2) {
                        $responseHeaders[strtolower(trim($header[0]))] = trim($header[1]);
                    }
                    return $len;
                }
            ];

            // Pin resolved IP via CURLOPT_RESOLVE to block DNS rebinding
            if (!empty($currentIp) && !empty($host) && !filter_var($host, FILTER_VALIDATE_IP)) {
                $curlOpts[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$currentIp}"];
            }

            $ch = curl_init($currentUrl);
            curl_setopt_array($ch, $curlOpts);

            $html = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($html === false || !empty($error)) {
                throw new Exception("Failed to fetch URL: {$error}");
            }

            if (in_array($httpCode, [301, 302, 303, 307, 308], true) && !empty($responseHeaders['location'])) {
                if ($hop === $maxRedirects) {
                    throw new Exception('Too many HTTP redirects while accessing target URL.');
                }
                $nextUrl = $this->resolveRedirectUrl($currentUrl, $responseHeaders['location']);
                $nextIp = null;
                $currentUrl = $this->validateUrl($nextUrl, $nextIp);
                $currentIp = $nextIp;
                continue;
            }

            if ($httpCode >= 400) {
                throw new Exception("Web server responded with HTTP status {$httpCode}.");
            }

            if (
                $contentType !== '' &&
                stripos($contentType, 'html') === false &&
                stripos($contentType, 'text') === false &&
                stripos($contentType, 'xml') === false
            ) {
                throw new Exception("URL returned non-HTML content-type: {$contentType}");
            }

            return (string) $html;
        }

        throw new Exception('Unable to fetch webpage content.');
    }

    /**
     * Clean HTML and extract readable text content + page title.
     */
    public function extractContent(string $html, string $url): array
    {
        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $matches)) {
            $title = trim(html_entity_decode(strip_tags($matches[1])));
        }
        if ($title === '') {
            $parts = parse_url($url);
            $title = ($parts['host'] ?? 'Web Page') . ($parts['path'] ?? '');
        }

        // Remove repetitive navigation/chrome tags and extract headings, lists, FAQs, and Markdown tables cleanly
        $stripped = preg_replace([
            '/<header\b[^>]*>(.*?)<\/header>/is',
        ], ' ', $html) ?? $html;

        $extractor = new \App\Services\DocumentExtractor();
        $structured = $extractor->extractTextFromHtmlString($stripped, true);

        // Fallback to flat extraction only if DOM produced nothing (e.g. heavily malformed HTML)
        $text = $structured !== ''
            ? $structured
            : html_entity_decode(strip_tags($stripped), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Collapse duplicate navigation-like repeated short lines while keeping table rows/headers intact
        $lines = explode("\n", $text);
        $cleanLines = [];
        $seenShort = [];
        foreach ($lines as $line) {
            $trimmedLine = trim(preg_replace('/[ \t]+/', ' ', $line) ?? '');
            if ($trimmedLine === '') {
                if (!empty($cleanLines) && end($cleanLines) !== '') {
                    $cleanLines[] = '';
                }
                continue;
            }
            $isMarkdownMeta = str_starts_with($trimmedLine, '|') || str_starts_with($trimmedLine, '#');
            if (!$isMarkdownMeta && mb_strlen($trimmedLine) <= 40) {
                $key = mb_strtolower($trimmedLine);
                if (($seenShort[$key] ?? 0) >= 2) {
                    continue;
                }
                $seenShort[$key] = ($seenShort[$key] ?? 0) + 1;
            }
            $cleanLines[] = $trimmedLine;
        }
        $cleanedText = trim(implode("\n", $cleanLines));

        if (mb_strlen($cleanedText) < 50) {
            throw new Exception("Unable to extract sufficient readable content from this webpage (only found " . mb_strlen($cleanedText) . " characters).");
        }

        $finalContent = "Source URL: {$url}\nPage Title: {$title}\n\n" . $cleanedText;

        return [
            'title' => mb_substr($title, 0, 250),
            'text' => $finalContent,
            'char_count' => mb_strlen($finalContent)
        ];
    }

    /**
     * Discover internal same-host links for bounded multi-page crawling.
     */
    private function extractSameOriginLinks(string $html, string $baseUrl): array
    {
        $baseParts = parse_url($baseUrl);
        $baseHost = strtolower($baseParts['host'] ?? '');
        if ($baseHost === '') {
            return [];
        }

        $links = [];
        if (preg_match_all('/<a\b[^>]*href=["\']([^"\'#]+)["\']/i', $html, $matches)) {
            foreach ($matches[1] as $href) {
                $href = trim(html_entity_decode($href));
                if ($href === '' || preg_match('#^(mailto:|tel:|javascript:|data:)#i', $href)) {
                    continue;
                }
                $abs = $this->resolveRedirectUrl($baseUrl, $href);
                $abs = strtok($abs, '#');
                $parts = parse_url($abs);
                if (!$parts || empty($parts['host'])) {
                    continue;
                }
                if (strtolower($parts['host']) !== $baseHost) {
                    continue;
                }
                $path = strtolower($parts['path'] ?? '');
                if (preg_match('/\.(pdf|jpg|jpeg|png|gif|webp|svg|css|js|zip|mp4|mp3|woff2?)$/i', $path)) {
                    continue;
                }
                $links[] = $abs;
            }
        }

        return array_values(array_unique($links));
    }

    /**
     * Crawl one or more pages (within configured limits), store & index into Qdrant.
     */
    public function crawlAndIngest(int $botId, string $url, int $maxPages = 1): array
    {
        $maxPages = max(1, min(20, $maxPages));
        $resolvedIp = null;
        $seedUrl = $this->validateUrl($url, $resolvedIp);

        $pdo = Database::getConnection();
        $botStmt = $pdo->prepare('SELECT organization_id FROM bots WHERE id = ? LIMIT 1');
        $botStmt->execute([$botId]);
        $organizationId = (int) ($botStmt->fetchColumn() ?: 0);

        $queue = [$seedUrl];
        $visited = [];
        $crawledResults = [];
        $totalChunks = 0;
        $alreadyIndexedCount = 0;
        $primaryDoc = null;
        $lastError = null;

        while (!empty($queue) && count($visited) < $maxPages) {
            $currentUrl = array_shift($queue);
            $normalizedUrl = rtrim((string) strtok($currentUrl, '#'), '/');
            if (isset($visited[$normalizedUrl])) {
                continue;
            }
            $visited[$normalizedUrl] = true;

            try {
                $pageIp = null;
                $validatedPageUrl = $this->validateUrl($currentUrl, $pageIp);
                $rawHtml = $this->fetchHtml($validatedPageUrl, $pageIp);

                if ($maxPages > 1 && count($visited) + count($queue) < $maxPages * 2) {
                    foreach ($this->extractSameOriginLinks($rawHtml, $validatedPageUrl) as $link) {
                        $normLink = rtrim($link, '/');
                        if (!isset($visited[$normLink])) {
                            $queue[] = $link;
                        }
                    }
                }

                $extracted = $this->extractContent($rawHtml, $validatedPageUrl);
                $contentHash = hash('sha256', $extracted['text']);

                $stmt = $pdo->prepare(
                    'SELECT id, status FROM documents WHERE bot_id = ? AND file_hash = ? LIMIT 1'
                );
                $stmt->execute([$botId, $contentHash]);
                $existing = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($existing && strtoupper((string) $existing['status']) !== 'FAILED') {
                    $alreadyIndexedCount++;
                    $docMeta = [
                        'document_id' => (int) $existing['id'],
                        'name' => $extracted['title'],
                        'url' => $validatedPageUrl,
                        'status' => $existing['status'],
                        'already_indexed' => true,
                        'chunks' => 0
                    ];
                    if ($primaryDoc === null) {
                        $primaryDoc = $docMeta;
                    }
                    $crawledResults[] = $docMeta;
                    continue;
                }

                if ($organizationId > 0) {
                    SubscriptionEntitlementService::enforceStorageLimit($pdo, $organizationId, strlen($extracted['text']));
                }

                $storageDirectory = '/var/www/html/storage/documents/' . $botId;
                if (!is_dir($storageDirectory)) {
                    mkdir($storageDirectory, 0755, true);
                }

                $safeName = 'url_' . substr($contentHash, 0, 16) . '.txt';
                $destination = $storageDirectory . '/' . $safeName;
                file_put_contents($destination, $extracted['text']);

                $relativePath = 'storage/documents/' . $botId . '/' . $safeName;
                $displayName = mb_substr('URL: ' . $extracted['title'], 0, 255);

                if ($existing && strtoupper((string) $existing['status']) === 'FAILED') {
                    $documentId = (int) $existing['id'];
                    $updProc = $pdo->prepare(
                        'UPDATE documents SET name = ?, file_path = ?, file_type = "text/html;url", status = "PROCESSING", error_message = NULL, updated_at = NOW() WHERE id = ?'
                    );
                    $updProc->execute([$displayName, $relativePath, $documentId]);
                } else {
                    $insertStmt = $pdo->prepare(
                        'INSERT INTO documents (bot_id, name, file_path, file_type, status, file_hash)
                         VALUES (?, ?, ?, "text/html;url", "PROCESSING", ?)'
                    );
                    $insertStmt->execute([
                        $botId,
                        $displayName,
                        $relativePath,
                        $contentHash
                    ]);
                    $documentId = (int) $pdo->lastInsertId();
                }

                try {
                    $chunkCount = $this->ingestionService->ingest(
                        $botId,
                        $documentId,
                        $destination,
                        'text/plain',
                        $organizationId > 0 ? $organizationId : null
                    );

                    $updateStmt = $pdo->prepare('UPDATE documents SET status = "INDEXED", error_message = NULL, updated_at = NOW() WHERE id = ?');
                    $updateStmt->execute([$documentId]);

                    $totalChunks += $chunkCount;
                    $docMeta = [
                        'document_id' => $documentId,
                        'name' => $displayName,
                        'url' => $validatedPageUrl,
                        'status' => 'INDEXED',
                        'already_indexed' => false,
                        'chunks' => $chunkCount,
                        'char_count' => $extracted['char_count']
                    ];
                    if ($primaryDoc === null) {
                        $primaryDoc = $docMeta;
                    }
                    $crawledResults[] = $docMeta;
                } catch (Throwable $ingestErr) {
                    $failStmt = $pdo->prepare('UPDATE documents SET status = "FAILED", error_message = ?, updated_at = NOW() WHERE id = ?');
                    $failStmt->execute([mb_substr($ingestErr->getMessage(), 0, 1000), $documentId]);
                    throw $ingestErr;
                }
            } catch (Throwable $pageErr) {
                $lastError = $pageErr;
                if (count($visited) === 1 && empty($crawledResults)) {
                    throw $pageErr;
                }
            }
        }

        if (empty($crawledResults)) {
            throw ($lastError ?: new Exception('Unable to crawl or extract content from the provided website URL.'));
        }

        if (count($crawledResults) === 1 && $alreadyIndexedCount === 1) {
            return [
                'success' => true,
                'already_indexed' => true,
                'pages_crawled' => 1,
                'document_id' => $primaryDoc['document_id'],
                'bot_id' => $botId,
                'name' => $primaryDoc['name'],
                'url' => $primaryDoc['url'],
                'status' => 'INDEXED',
                'message' => 'This webpage content is already up-to-date in the knowledge base.'
            ];
        }

        return [
            'success' => true,
            'already_indexed' => false,
            'pages_crawled' => count($crawledResults),
            'document_id' => $primaryDoc['document_id'],
            'bot_id' => $botId,
            'name' => $primaryDoc['name'],
            'url' => $primaryDoc['url'],
            'status' => 'INDEXED',
            'chunks' => $totalChunks,
            'char_count' => $primaryDoc['char_count'] ?? 0,
            'documents' => $crawledResults,
            'message' => count($crawledResults) > 1
                ? 'Crawled ' . count($crawledResults) . ' pages and indexed ' . $totalChunks . ' knowledge vectors.'
                : 'Webpage successfully scraped, chunked, and indexed.'
        ];
    }
}
