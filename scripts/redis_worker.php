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
use App\Services\RedisService;

$once = in_array('--once', $argv, true);
$maxJobs = 0;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--max-jobs=')) {
        $maxJobs = max(1, (int) substr($arg, strlen('--max-jobs=')));
    }
}

if (!RedisService::isConfigured()) {
    fwrite(STDERR, "Redis is not configured.\n");
    exit(1);
}

$processed = 0;
$lastHeartbeat = 0;

while (true) {
    $now = time();
    if (($now - $lastHeartbeat) >= 10) {
        RedisService::setex(DocumentIngestionService::REDIS_WORKER_HEARTBEAT_KEY, 30, (string) $now);
        $lastHeartbeat = $now;
    }

    $rawJob = RedisService::rPop(DocumentIngestionService::REDIS_QUEUE_KEY);
    if ($rawJob === null) {
        if ($once) {
            break;
        }
        usleep(500000);
        continue;
    }

    $job = json_decode($rawJob, true);
    $documentId = is_array($job) ? (int) ($job['document_id'] ?? 0) : 0;
    $originalExt = is_array($job) && isset($job['extension']) ? trim((string) $job['extension']) : null;

    if ($documentId <= 0) {
        fwrite(STDERR, "Skipping invalid queue payload.\n");
        continue;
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
        $processed++;
        if ($maxJobs > 0 && $processed >= $maxJobs) {
            break;
        }
        continue;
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
        fwrite(STDOUT, "Processed document {$documentId} ({$chunks} chunks).\n");
    } catch (Throwable $e) {
        $errMsg = mb_substr($e->getMessage(), 0, 1000);
        $curStatus = strtoupper((string) $pdo->query('SELECT status FROM documents WHERE id = ' . (int) $documentId)->fetchColumn());
        if ($curStatus !== 'PARTIALLY_FAILED') {
            $pdo->prepare('UPDATE documents SET status = "FAILED", error_message = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$errMsg, $documentId]);
        }
        fwrite(STDERR, "Document {$documentId} worker error: {$errMsg}\n");
    }

    $processed++;
    if ($maxJobs > 0 && $processed >= $maxJobs) {
        break;
    }
    if ($once && RedisService::lLen(DocumentIngestionService::REDIS_QUEUE_KEY) === 0) {
        break;
    }
}

RedisService::del(DocumentIngestionService::REDIS_WORKER_HEARTBEAT_KEY);
exit(0);
