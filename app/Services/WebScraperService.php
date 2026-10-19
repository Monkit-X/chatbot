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
     * Validate URL and guard against SSRF (Server-Side Request Forgery).
     */
    public function validateUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Please provide a valid, well-formed HTTP/HTTPS URL.');
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only HTTP and HTTPS URLs are supported.');
        }

        $host = strtolower($parts['host'] ?? '');
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('Access to private or local network hosts is prohibited.');
        }

        $ip = gethostbyname($host);
        if ($ip === $host && !filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('Unable to resolve domain hostname.');
        }

        // Validate public IP address (reject private, loopback, link-local, cloud metadata ranges)
        $isPublic = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );

        if ($isPublic === false) {
            throw new InvalidArgumentException('Access to private or internal IP addresses is prohibited for security.');
        }

        return $url;
    }

    /**
     * Fetch HTML content with cURL safely.
     */
    public function fetchHtml(string $url): string
    {
        $ch = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'MonkITX-Crawler/1.0 (+https://monkitx.com/crawler)',
            CURLOPT_HTTPHEADER => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language: en-US,en;q=0.9',
            ],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        $html = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($html === false || !empty($error)) {
            throw new Exception("Failed to fetch URL: {$error}");
        }

        if ($httpCode >= 400) {
            throw new Exception("Web server responded with HTTP status {$httpCode}.");
        }

        if (stripos($contentType, 'html') === false && stripos($contentType, 'text') === false && stripos($contentType, 'xml') === false) {
            throw new Exception("URL returned non-HTML content-type: {$contentType}");
        }

        return (string) $html;
    }

    /**
     * Clean HTML and extract text content + page title.
     */
    public function extractContent(string $html, string $url): array
    {
        // 1. Extract Page Title
        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $matches)) {
            $title = trim(html_entity_decode(strip_tags($matches[1])));
        }
        if ($title === '') {
            $parts = parse_url($url);
            $title = ($parts['host'] ?? 'Web Page') . ($parts['path'] ?? '');
        }

        // 2. Remove script, style, navigation, footer, and interactive tags
        $stripped = preg_replace([
            '/<script\b[^>]*>(.*?)<\/script>/is',
            '/<style\b[^>]*>(.*?)<\/style>/is',
            '/<nav\b[^>]*>(.*?)<\/nav>/is',
            '/<footer\b[^>]*>(.*?)<\/footer>/is',
            '/<header\b[^>]*>(.*?)<\/header>/is',
            '/<aside\b[^>]*>(.*?)<\/aside>/is',
            '/<noscript\b[^>]*>(.*?)<\/noscript>/is',
            '/<svg\b[^>]*>(.*?)<\/svg>/is',
            '/<iframe\b[^>]*>(.*?)<\/iframe>/is',
            '/<form\b[^>]*>(.*?)<\/form>/is',
        ], ' ', $html);

        // 3. Convert block elements to newlines
        $converted = preg_replace([
            '/<(h[1-6]|p|div|tr|li|blockquote)[^>]*>/i',
            '/<\/(h[1-6]|p|div|tr|li|blockquote)>/i',
            '/<br\s*\/?>/i'
        ], ["\n", "\n", "\n"], $stripped);

        // 4. Strip all remaining tags & decode HTML entities
        $text = html_entity_decode(strip_tags($converted), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // 5. Clean whitespace: collapse excessive blank lines and spaces
        $lines = explode("\n", $text);
        $cleanLines = [];
        foreach ($lines as $line) {
            $line = trim(preg_replace('/[ \t]+/', ' ', $line));
            if ($line !== '') {
                $cleanLines[] = $line;
            }
        }
        $cleanedText = implode("\n", $cleanLines);

        if (mb_strlen($cleanedText) < 50) {
            throw new Exception("Unable to extract sufficient readable content from this webpage (only found " . mb_strlen($cleanedText) . " characters).");
        }

        // Prepend source URL context to the knowledge content
        $finalContent = "Source URL: {$url}\nPage Title: {$title}\n\n" . $cleanedText;

        return [
            'title' => mb_substr($title, 0, 250),
            'text' => $finalContent,
            'char_count' => mb_strlen($finalContent)
        ];
    }

    /**
     * Crawl, clean, save, and ingest URL into Knowledge Base and Qdrant.
     */
    public function crawlAndIngest(int $botId, string $url): array
    {
        $validatedUrl = $this->validateUrl($url);
        $rawHtml = $this->fetchHtml($validatedUrl);
        $extracted = $this->extractContent($rawHtml, $validatedUrl);

        $pdo = Database::getConnection();
        $contentHash = hash('sha256', $extracted['text']);

        // Check if document already exists
        $stmt = $pdo->prepare(
            'SELECT id FROM documents WHERE bot_id = ? AND file_hash = ? LIMIT 1'
        );
        $stmt->execute([$botId, $contentHash]);
        $existing = $stmt->fetch();

        if ($existing) {
            return [
                'success' => true,
                'already_indexed' => true,
                'document_id' => (int) $existing['id'],
                'bot_id' => $botId,
                'name' => $extracted['title'],
                'url' => $validatedUrl,
                'status' => 'INDEXED',
                'message' => 'This webpage content is already up-to-date in the knowledge base.'
            ];
        }

        // Prepare storage file
        $storageDirectory = '/var/www/html/storage/documents/' . $botId;
        if (!is_dir($storageDirectory)) {
            mkdir($storageDirectory, 0755, true);
        }

        $safeName = 'url_' . substr($contentHash, 0, 16) . '.txt';
        $destination = $storageDirectory . '/' . $safeName;
        file_put_contents($destination, $extracted['text']);

        $relativePath = 'storage/documents/' . $botId . '/' . $safeName;
        $displayName = 'URL: ' . $extracted['title'];

        // Record in documents table
        $insertStmt = $pdo->prepare(
            'INSERT INTO documents (bot_id, name, file_path, file_type, status, file_hash)
             VALUES (?, ?, ?, "text/html;url", "PROCESSING", ?)'
        );
        $insertStmt->execute([
            $botId,
            mb_substr($displayName, 0, 255),
            $relativePath,
            $contentHash
        ]);

        $documentId = (int) $pdo->lastInsertId();

        try {
            $chunkCount = $this->ingestionService->ingest(
                $botId,
                $documentId,
                $destination,
                'text/plain'
            );

            $updateStmt = $pdo->prepare('UPDATE documents SET status = "INDEXED" WHERE id = ?');
            $updateStmt->execute([$documentId]);

            return [
                'success' => true,
                'already_indexed' => false,
                'document_id' => $documentId,
                'bot_id' => $botId,
                'name' => $displayName,
                'url' => $validatedUrl,
                'status' => 'INDEXED',
                'chunks' => $chunkCount,
                'char_count' => $extracted['char_count'],
                'message' => 'Webpage successfully scraped, chunked, and indexed.'
            ];
        } catch (Throwable $e) {
            $failStmt = $pdo->prepare('UPDATE documents SET status = "FAILED" WHERE id = ?');
            $failStmt->execute([$documentId]);
            throw $e;
        }
    }
}
