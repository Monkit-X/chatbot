<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

ini_set('memory_limit', '512M');
set_time_limit(0);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/DocumentIngestionService.php';

use App\Database\Database;

$documentId = (int) ($argv[1] ?? 0);
$originalExt = isset($argv[2]) ? trim((string) $argv[2]) : null;

if ($documentId <= 0) {
    fwrite(STDERR, "Usage: php process_document.php <document_id> [extension]\n");
    exit(1);
}

$pdo = Database::getConnection();

$stmt = $pdo->prepare(
    'SELECT d.id, d.bot_id, d.file_path, d.file_type, d.name, b.organization_id
     FROM documents d
     INNER JOIN bots b ON b.id = d.bot_id
     WHERE d.id = ?
     LIMIT 1'
);
$stmt->execute([$documentId]);
$doc = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$doc) {
    fwrite(STDERR, "Document {$documentId} not found.\n");
    exit(1);
}

$rawPath = (string) ($doc['file_path'] ?? '');
$diskPath = file_exists($rawPath) ? $rawPath : (dirname(__DIR__) . '/' . ltrim($rawPath, '/\\'));

try {
    $ingestion = new DocumentIngestionService();
    $chunks = $ingestion->ingest(
        (int) $doc['bot_id'],
        $documentId,
        $diskPath,
        (string) ($doc['file_type'] ?? ''),
        (int) ($doc['organization_id'] ?? 1),
        $originalExt ?: pathinfo((string) ($doc['name'] ?? ''), PATHINFO_EXTENSION)
    );
    fwrite(STDOUT, "Document {$documentId} indexed successfully ({$chunks} chunks).\n");
    exit(0);
} catch (Throwable $e) {
    $errMsg = mb_substr($e->getMessage(), 0, 1000);
    // Preserve PARTIALLY_FAILED if already set by ingest()
    $curStatus = strtoupper((string) $pdo->query("SELECT status FROM documents WHERE id = " . (int) $documentId)->fetchColumn());
    if ($curStatus !== 'PARTIALLY_FAILED') {
        $pdo->prepare('UPDATE documents SET status = "FAILED", error_message = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$errMsg, $documentId]);
    }
    fwrite(STDERR, "Document {$documentId} ingestion error: {$errMsg}\n");
    exit(1);
}
