<?php

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/DocumentExtractor.php';
require_once __DIR__ . '/TextChunker.php';
require_once __DIR__ . '/EmbeddingService.php';
require_once __DIR__ . '/QdrantService.php';
require_once __DIR__ . '/RAG/ChunkEntityExtractor.php';

use App\Database\Database;
use App\Services\DocumentExtractor;
use App\Services\SystemSettingsService;

class DocumentIngestionService
{
    private DocumentExtractor $extractor;
    private TextChunker $chunker;
    private EmbeddingService $embeddingService;
    private QdrantService $qdrantService;

    public function __construct()
    {
        $chunkSize = SystemSettingsService::getInteger('rag_chunk_size', 1000);
        $overlap = SystemSettingsService::getInteger('rag_chunk_overlap', 150);
        if ($overlap >= $chunkSize) {
            $overlap = max(0, intdiv($chunkSize, 4));
        }
        $this->extractor = new DocumentExtractor();
        $this->chunker = new TextChunker($chunkSize, $overlap);
        $this->embeddingService = new EmbeddingService();
        $this->qdrantService = new QdrantService();
    }

    public const REDIS_QUEUE_KEY = 'monkitx:queue:documents';
    public const REDIS_WORKER_HEARTBEAT_KEY = 'monkitx:worker:documents:alive';

    /**
     * Dispatch background worker to process large/complex documents asynchronously.
     * Uses Redis queue when Redis and an active redis_worker heartbeat are available,
     * falling back immediately to direct CLI subprocess dispatch.
     */
    public static function dispatchAsync(int $documentId, ?string $originalExtension = null): bool
    {
        if (\App\Services\RedisService::isConfigured()) {
            $heartbeat = \App\Services\RedisService::get(self::REDIS_WORKER_HEARTBEAT_KEY);
            if ($heartbeat !== null && $heartbeat !== '') {
                $payload = json_encode([
                    'document_id' => $documentId,
                    'extension' => $originalExtension,
                    'queued_at' => time(),
                ]);
                if ($payload !== false && \App\Services\RedisService::lPush(self::REDIS_QUEUE_KEY, $payload) !== null) {
                    return true;
                }
            }
        }

        $workerScript = '/var/www/html/scripts/process_document.php';
        if (!is_file($workerScript)) {
            $localWorker = dirname(__DIR__, 2) . '/scripts/process_document.php';
            if (is_file($localWorker)) {
                $workerScript = $localWorker;
            } else {
                return false;
            }
        }

        $cmd = 'php ' . escapeshellarg($workerScript) . ' ' . (int) $documentId;
        if ($originalExtension !== null && $originalExtension !== '') {
            $cmd .= ' ' . escapeshellarg($originalExtension);
        }

        if (stripos(PHP_OS_FAMILY, 'Windows') !== false) {
            @pclose(@popen('start /B ' . $cmd, 'r'));
            return true;
        }

        @exec($cmd . ' > /dev/null 2>&1 &');
        return true;
    }

    /**
     * Extract, chunk, embed, index into Qdrant + document_chunks, and verify exact Qdrant counts.
     */
    public function ingest(
        int $botId,
        int $documentId,
        string $filePath,
        string $fileType = '',
        ?int $organizationId = null,
        ?string $originalExtension = null,
        bool $forceReindex = false
    ): int {
        if ($botId <= 0) {
            throw new InvalidArgumentException('Invalid bot ID.');
        }
        if ($documentId <= 0) {
            throw new InvalidArgumentException('Invalid document ID.');
        }

        $pdo = Database::getConnection();
        $docMetaStmt = $pdo->prepare('SELECT name, content_hash, chunk_count, status FROM documents WHERE id = ? AND bot_id = ? LIMIT 1');
        $docMetaStmt->execute([$documentId, $botId]);
        $docMeta = $docMetaStmt->fetch(PDO::FETCH_ASSOC);
        $docTitle = trim((string) ($docMeta['name'] ?? '')) ?: basename($filePath);

        // Stage 1: EXTRACTING
        $this->updateDocumentStage($pdo, $documentId, 'EXTRACTING', 15);

        $extracted = $this->extractor->extract($filePath, $fileType, $originalExtension);
        $text = $extracted['text'];
        $totalChars = (int) $extracted['total_chars'];
        $pageCount = (int) $extracted['page_count'];
        $extractionMethod = (string) $extracted['extraction_method'];
        $metaJson = json_encode($extracted['metadata'] ?? []);
        $contentHash = hash('sha256', trim($text));

        // Stage 2: EXTRACTED
        $updExtracted = $pdo->prepare(
            'UPDATE documents
             SET status = "EXTRACTED", progress_percent = 30, total_chars = ?, page_count = ?, extraction_method = ?, metadata_json = ?, updated_at = NOW()
             WHERE id = ?'
        );
        $updExtracted->execute([$totalChars, $pageCount, $extractionMethod, $metaJson ?: null, $documentId]);

        // Skip redundant re-embedding only when content is identical AND Qdrant count is already verified
        if (
            !$forceReindex &&
            $docMeta &&
            !empty($docMeta['content_hash']) &&
            $docMeta['content_hash'] === $contentHash &&
            (int) ($docMeta['chunk_count'] ?? 0) > 0 &&
            strtoupper((string) ($docMeta['status'] ?? '')) === 'INDEXED'
        ) {
            $existingQdrantCount = $this->qdrantService->countByDocument($botId, $documentId);
            if ($existingQdrantCount === (int) $docMeta['chunk_count']) {
                $this->updateDocumentStage($pdo, $documentId, 'INDEXED', 100);
                return $existingQdrantCount;
            }
        }

        // Stage 3: CHUNKING
        $this->updateDocumentStage($pdo, $documentId, 'CHUNKING', 45);
        $chunkItems = $this->chunker->chunkWithMetadata($text);
        $expectedChunks = count($chunkItems);

        if ($expectedChunks === 0) {
            throw new Exception('No usable text chunks found after extraction.');
        }

        $pdo->prepare('UPDATE documents SET expected_chunks = ? WHERE id = ?')->execute([$expectedChunks, $documentId]);

        // Clean obsolete vectors & MySQL chunks before re-indexing
        $this->qdrantService->deleteByDocument($botId, $documentId);
        $pdo->prepare('DELETE FROM document_chunks WHERE document_id = ?')->execute([$documentId]);

        // Stage 4: EMBEDDING (batched)
        $this->updateDocumentStage($pdo, $documentId, 'EMBEDDING', 65);
        \App\Services\AIUsageTracker::setContext([
            'organization_id' => $organizationId ?: null,
            'bot_id' => $botId,
            'request_source' => 'doc_ingest',
        ]);
        $chunkTexts = array_map(static fn(array $c): string => $c['text'], $chunkItems);
        $vectors = $this->embeddingService->embedBatch($chunkTexts);

        if (count($vectors) !== $expectedChunks) {
            throw new Exception('Embedding count mismatch: expected ' . $expectedChunks . ', got ' . count($vectors));
        }

        $pdo->prepare('UPDATE documents SET embedded_chunks = ? WHERE id = ?')->execute([count($vectors), $documentId]);

        // Stage 5: INDEXING (Qdrant batch upsert + MySQL document_chunks)
        $this->updateDocumentStage($pdo, $documentId, 'INDEXING', 85);

        $points = [];
        $insertStmt = $pdo->prepare(
            'INSERT INTO document_chunks (organization_id, bot_id, document_id, chunk_index, document_title, page_number, section_title, chunk_text)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $resolvedOrgId = ($organizationId !== null && $organizationId > 0) ? $organizationId : 0;
        if ($resolvedOrgId <= 0) {
            $botOrgStmt = $pdo->prepare('SELECT organization_id FROM bots WHERE id = ? LIMIT 1');
            $botOrgStmt->execute([$botId]);
            $resolvedOrgId = (int) ($botOrgStmt->fetchColumn() ?: 0);
        }
        $orgIdVal = $resolvedOrgId > 0 ? $resolvedOrgId : 1;

        foreach ($chunkItems as $index => $item) {
            $pointId = $this->generatePointId($botId, $documentId, $index);
            $entities = \App\Services\RAG\ChunkEntityExtractor::extractFromChunk($item['text'], $docTitle, $item['section']);

            $payload = [
                'bot_id' => $botId,
                'document_id' => $documentId,
                'chunk_id' => $index,
                'document_title' => $docTitle,
                'page_number' => $item['page_number'],
                'section' => $item['section'],
                'text' => $item['text'],
                'organization_id' => $orgIdVal,
                'locations' => $entities['locations'],
                'projects' => $entities['projects'],
                'item_types' => $entities['item_types'],
            ];

            $points[] = [
                'id' => $pointId,
                'vector' => $vectors[$index],
                'payload' => $payload,
            ];

            $insertStmt->execute([
                $orgIdVal,
                $botId,
                $documentId,
                $index,
                mb_substr($docTitle, 0, 255),
                $item['page_number'],
                $item['section'] !== null ? mb_substr($item['section'], 0, 255) : null,
                $item['text'],
            ]);
        }

        $this->qdrantService->upsertBatch($points);

        // Stage 6: QDRANT VERIFICATION — do not mark INDEXED unless Qdrant count matches expected
        $verifiedCount = $this->qdrantService->countByDocument($botId, $documentId);

        if ($verifiedCount === $expectedChunks) {
            $upd = $pdo->prepare(
                'UPDATE documents
                 SET status = "INDEXED", progress_percent = 100, content_hash = ?, chunk_count = ?, indexed_chunks = ?, error_message = NULL, updated_at = NOW()
                 WHERE id = ?'
            );
            $upd->execute([$contentHash, $verifiedCount, $verifiedCount, $documentId]);
            require_once __DIR__ . '/RAGService.php';
            RAGService::invalidateBotCache($botId);
            return $verifiedCount;
        }

        if ($verifiedCount > 0) {
            $msg = "Partial indexing detected: {$verifiedCount} of {$expectedChunks} chunks verified in Qdrant.";
            $upd = $pdo->prepare(
                'UPDATE documents
                 SET status = "PARTIALLY_FAILED", progress_percent = ?, content_hash = ?, chunk_count = ?, indexed_chunks = ?, error_message = ?, updated_at = NOW()
                 WHERE id = ?'
            );
            $pct = (int) min(95, round(($verifiedCount / $expectedChunks) * 100));
            $upd->execute([$pct, $contentHash, $verifiedCount, $verifiedCount, $msg, $documentId]);
            throw new Exception($msg);
        }

        throw new Exception('Qdrant verification failed: 0 chunks found after indexing.');
    }

    private function updateDocumentStage(PDO $pdo, int $documentId, string $status, int $progress): void
    {
        $stmt = $pdo->prepare(
            'UPDATE documents SET status = ?, progress_percent = ?, updated_at = NOW() WHERE id = ?'
        );
        $stmt->execute([$status, $progress, $documentId]);
    }

    private function generatePointId(int $botId, int $documentId, int $chunkIndex): string
    {
        return "bot_{$botId}_doc_{$documentId}_chunk_{$chunkIndex}";
    }
}
