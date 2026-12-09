<?php

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/EmbeddingService.php';
require_once __DIR__ . '/QdrantService.php';

class RAGService
{
    private EmbeddingService $embeddingService;
    private QdrantService $qdrantService;
    private int $defaultLimit;
    private float $defaultMinScore;
    private int $defaultMaxChars;
    private bool $hybridEnabled;
    private int $cacheTtlSeconds;

    /** @var array{cache_hit:bool, cache_layer:string, chunks_raw:int, chunks_kept:int, overlap_chars_removed:int, raw_chars:int, compact_chars:int} */
    private array $lastMeta = [
        'cache_hit' => false,
        'cache_layer' => 'miss',
        'chunks_raw' => 0,
        'chunks_kept' => 0,
        'overlap_chars_removed' => 0,
        'raw_chars' => 0,
        'compact_chars' => 0,
    ];

    public function __construct()
    {
        $this->embeddingService = new EmbeddingService();
        $this->qdrantService = new QdrantService();
        $this->defaultLimit = \App\Services\SystemSettingsService::getInteger('rag_top_k', 5);
        $this->defaultMinScore = \App\Services\SystemSettingsService::getFloat('vector_similarity_threshold', 0.35);
        $this->defaultMaxChars = \App\Services\SystemSettingsService::getInteger('rag_max_context_chars', 2700);
        $this->hybridEnabled = \App\Services\SystemSettingsService::getBoolean('rag_hybrid_enabled', true);
        $this->cacheTtlSeconds = \App\Services\SystemSettingsService::getInteger('rag_cache_ttl_seconds', 120);
    }

    /**
     * @return array{cache_hit:bool, cache_layer:string, chunks_raw:int, chunks_kept:int, overlap_chars_removed:int, raw_chars:int, compact_chars:int}
     */
    public function getLastMeta(): array
    {
        return $this->lastMeta;
    }

    /**
     * Retrieve with full diagnostics so callers can distinguish genuine KB gaps
     * from retrieval/indexing errors or in-progress documents.
     *
     * @param array<int, array{role:string, content:string}> $conversationHistory
     * @return array{
     *   documents: array<int, array<string, mixed>>,
     *   had_error: bool,
     *   error_message: ?string,
     *   has_indexed_docs: bool,
     *   has_pending_docs: bool
     * }
     */
    public function retrieveWithDiagnostics(
        string $question,
        int $botId,
        ?int $limit = null,
        ?int $organizationId = null,
        array $conversationHistory = []
    ): array {
        $question = trim($question);
        if ($question === '' || $botId <= 0) {
            return [
                'documents' => [],
                'had_error' => false,
                'error_message' => null,
                'has_indexed_docs' => false,
                'has_pending_docs' => false,
            ];
        }

        try {
            $pdo = \App\Database\Database::getConnection();
            $statusRows = $this->fetchBotDocumentStatusSummary($pdo, $botId, $organizationId);
            $hasIndexed = !empty($statusRows['indexed']);
            $hasPending = $statusRows['pending_count'] > 0;

            if (!$hasIndexed) {
                return [
                    'documents' => [],
                    'had_error' => false,
                    'error_message' => null,
                    'has_indexed_docs' => false,
                    'has_pending_docs' => $hasPending,
                ];
            }

            $docs = $this->executeRetrieval($pdo, $question, $botId, $limit, $organizationId, $conversationHistory, $statusRows['indexed']);

            return [
                'documents' => $docs,
                'had_error' => false,
                'error_message' => null,
                'has_indexed_docs' => true,
                'has_pending_docs' => $hasPending,
            ];
        } catch (\Throwable $e) {
            error_log("RAG retrieve error (bot {$botId}): " . $e->getMessage());
            return [
                'documents' => [],
                'had_error' => true,
                'error_message' => $e->getMessage(),
                'has_indexed_docs' => true,
                'has_pending_docs' => false,
            ];
        }
    }

    /**
     * Backwards-compatible retrieve() returning ranked document chunks.
     *
     * @param array<int, array{role:string, content:string}> $conversationHistory
     * @return array<int, array<string, mixed>>
     */
    public function retrieve(
        string $question,
        int $botId,
        ?int $limit = null,
        ?int $organizationId = null,
        array $conversationHistory = []
    ): array {
        $diag = $this->retrieveWithDiagnostics($question, $botId, $limit, $organizationId, $conversationHistory);
        return $diag['documents'];
    }

    /**
     * @return array{indexed: array<int, array{id:int, name:string, updated_at:string}>, pending_count: int}
     */
    private function fetchBotDocumentStatusSummary(\PDO $pdo, int $botId, ?int $organizationId): array
    {
        if ($organizationId !== null && $organizationId > 0) {
            $stmt = $pdo->prepare(
                'SELECT d.id, d.name, d.status, d.updated_at
                 FROM documents d
                 INNER JOIN bots b ON b.id = d.bot_id
                 WHERE d.bot_id = ? AND b.organization_id = ?'
            );
            $stmt->execute([$botId, $organizationId]);
        } else {
            $stmt = $pdo->prepare('SELECT id, name, status, updated_at FROM documents WHERE bot_id = ?');
            $stmt->execute([$botId]);
        }

        $indexed = [];
        $pendingCount = 0;

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $st = strtoupper((string) ($row['status'] ?? ''));
            if (in_array($st, ['INDEXED', 'READY', 'PARTIALLY_FAILED'], true)) {
                $indexed[] = [
                    'id' => (int) $row['id'],
                    'name' => (string) ($row['name'] ?: 'Knowledge Document'),
                    'updated_at' => (string) ($row['updated_at'] ?? ''),
                ];
            } elseif (in_array($st, ['UPLOADED', 'PROCESSING', 'EXTRACTING', 'EXTRACTED', 'CHUNKING', 'EMBEDDING', 'INDEXING'], true)) {
                $pendingCount++;
            }
        }

        return ['indexed' => $indexed, 'pending_count' => $pendingCount];
    }

    /**
     * @param array<int, array{id:int, name:string, updated_at:string}> $docRows
     * @param array<int, array{role:string, content:string}> $conversationHistory
     * @return array<int, array<string, mixed>>
     */
    private function executeRetrieval(
        \PDO $pdo,
        string $question,
        int $botId,
        ?int $limit,
        ?int $organizationId,
        array $conversationHistory,
        array $docRows
    ): array {
        $effectiveLimit = $limit !== null && $limit > 0 ? $limit : $this->defaultLimit;
        $retrievalQuery = $this->contextualizeFollowUpQuery($question, $conversationHistory);

        $docTitles = [];
        $kbVersionParts = [];
        foreach ($docRows as $row) {
            $docId = $row['id'];
            $docTitles[$docId] = $row['name'];
            $kbVersionParts[] = $docId . ':' . $row['updated_at'];
        }
        $kbSignature = md5(implode('|', $kbVersionParts));

        $this->lastMeta['cache_hit'] = false;
        $this->lastMeta['cache_layer'] = 'miss';

        // Short-TTL retrieval cache (tenant + bot scoped Redis primary, local file fallback)
        $cacheFile = null;
        $redisCacheKey = null;
        if ($this->cacheTtlSeconds > 0) {
            $orgScope = (int) ($organizationId ?? 0);
            $cacheKey = hash('sha256', implode(':', [
                'v3',
                $orgScope,
                $botId,
                $effectiveLimit,
                $kbSignature,
                mb_strtolower($retrievalQuery, 'UTF-8'),
            ]));
            $redisCacheKey = "monkitx:rag:org{$orgScope}:bot{$botId}:{$cacheKey}";
            if (\App\Services\RedisService::isConfigured()) {
                $redisRaw = \App\Services\RedisService::get($redisCacheKey);
                if ($redisRaw !== null && $redisRaw !== '') {
                    $cached = json_decode($redisRaw, true);
                    if (is_array($cached)) {
                        $this->lastMeta['cache_hit'] = true;
                        $this->lastMeta['cache_layer'] = 'redis_rag';
                        return $cached;
                    }
                }
            }

            $cacheDir = __DIR__ . '/../../storage/cache/rag';
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }
            $cacheFile = $cacheDir . '/' . $cacheKey . '.json';
            if (is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) <= $this->cacheTtlSeconds) {
                $rawCache = @file_get_contents($cacheFile);
                if ($rawCache !== false) {
                    $cached = json_decode($rawCache, true);
                    if (is_array($cached)) {
                        $this->lastMeta['cache_hit'] = true;
                        $this->lastMeta['cache_layer'] = 'file_rag';
                        if ($redisCacheKey !== null && \App\Services\RedisService::isConfigured()) {
                            \App\Services\RedisService::setex($redisCacheKey, $this->cacheTtlSeconds, $rawCache);
                        }
                        return $cached;
                    }
                }
            }
        }

        $candidateLimit = max($effectiveLimit * 3, 12);
        $merged = [];

        // Pass 1: Primary semantic + lexical retrieval
        $this->collectCandidates($pdo, $retrievalQuery, $botId, $organizationId, $candidateLimit, $docTitles, $merged);

        // Pass 2: Multi-query expansion if primary pass found < 2 strong candidates
        $strongCount = 0;
        foreach ($merged as $item) {
            if (($item['vector_score'] ?? 0.0) >= $this->defaultMinScore || ($item['lexical_score'] ?? 0.0) >= 0.45) {
                $strongCount++;
            }
        }

        if ($strongCount < 2) {
            $subQueries = $this->buildExpandedQueries($question);
            $subVectors = [];
            if (!empty($subQueries)) {
                \App\Services\AIUsageTracker::setContext([
                    'bot_id' => $botId,
                    'organization_id' => ($organizationId !== null && $organizationId > 0) ? $organizationId : null,
                    'request_source' => 'rag_embed',
                ]);
                try {
                    $subVectors = $this->embeddingService->embedBatch($subQueries);
                } catch (\Throwable $e) {
                    $subVectors = [];
                }
            }
            $sqLimit = max(6, $effectiveLimit);
            foreach ($subQueries as $idx => $sq) {
                $this->collectCandidates($pdo, $sq, $botId, $organizationId, $sqLimit, $docTitles, $merged, $subVectors[$idx] ?? null);
            }

            // Pass 3: Exact LIKE keyword fallback on document_chunks for rare terms/numbers/SKUs
            if ($this->hybridEnabled) {
                $this->collectLikeFallbackCandidates($pdo, $question, $botId, $organizationId, $docTitles, $merged);
            }
        }

        // Score fusion & exact keyword reranking
        $queryTokens = $this->extractKeywords($retrievalQuery . ' ' . $question);
        $documents = [];
        foreach ($merged as $item) {
            $haystack = ($item['title'] ?? '') . ' ' . ($item['section'] ?? '') . ' ' . ($item['text'] ?? '');
            $tokenScore = $this->computeKeywordOverlap($queryTokens, $haystack);
            $lex = max((float) ($item['lexical_score'] ?? 0.0), $tokenScore);
            $vec = (float) ($item['vector_score'] ?? 0.0);

            if ($vec > 0.0 && $lex > 0.0) {
                $finalScore = min(1.0, max($vec, (0.68 * $vec) + (0.32 * $lex) + (0.08 * $tokenScore)));
            } elseif ($vec > 0.0) {
                $finalScore = $vec;
            } else {
                $finalScore = $lex > 0.15 ? min(0.90, 0.38 + (0.50 * $lex)) : ($lex * 0.6);
            }

            $documents[] = [
                'document_id' => $item['document_id'],
                'chunk_id' => $item['chunk_id'],
                'score' => round($finalScore, 6),
                'text' => $item['text'],
                'title' => $item['title'],
                'page_number' => $item['page_number'] ?? null,
                'section' => $item['section'] ?? null,
            ];
        }

        usort($documents, static fn($a, $b) => $b['score'] <=> $a['score']);

        // Expand top hits with neighboring chunks (i-1, i+1) to preserve multi-paragraph/table context
        $documents = $this->expandWithNeighbors($pdo, $documents, $botId, $organizationId, $effectiveLimit);
        $documents = array_slice($documents, 0, $effectiveLimit);

        $encodedDocs = ($cacheFile !== null || $redisCacheKey !== null) ? json_encode($documents) : false;
        if ($encodedDocs !== false) {
            if ($redisCacheKey !== null && \App\Services\RedisService::isConfigured()) {
                \App\Services\RedisService::setex($redisCacheKey, $this->cacheTtlSeconds, $encodedDocs);
            }
            if ($cacheFile !== null) {
                @file_put_contents($cacheFile, $encodedDocs);
            }
        }

        return $documents;
    }

    private function collectCandidates(
        \PDO $pdo,
        string $queryText,
        int $botId,
        ?int $organizationId,
        int $limit,
        array $docTitles,
        array &$merged,
        ?array $precomputedVector = null
    ): void {
        \App\Services\AIUsageTracker::setContext([
            'bot_id' => $botId,
            'organization_id' => ($organizationId !== null && $organizationId > 0) ? $organizationId : null,
        ]);
        $queryVector = $precomputedVector ?? $this->embeddingService->embed($queryText, ['request_source' => 'rag_embed']);
        $rawResults = $this->qdrantService->search($queryVector, $botId, $limit, $organizationId);

        $points = $rawResults['result']['points'] ?? ($rawResults['result'] ?? []);
        if (is_array($points)) {
            foreach ($points as $point) {
                $payload = $point['payload'] ?? [];
                $text = trim((string) ($payload['text'] ?? ''));
                $docId = (int) ($payload['document_id'] ?? 0);
                $chunkId = (int) ($payload['chunk_id'] ?? 0);

                if ($text === '' || $docId <= 0 || !isset($docTitles[$docId])) {
                    continue;
                }
                if ($organizationId !== null && $organizationId > 0 && isset($payload['organization_id']) && (int) $payload['organization_id'] !== $organizationId) {
                    continue;
                }

                $key = $docId . ':' . $chunkId;
                $vScore = (float) ($point['score'] ?? 0.0);
                if (!isset($merged[$key])) {
                    $merged[$key] = [
                        'document_id' => $docId,
                        'chunk_id' => $chunkId,
                        'vector_score' => $vScore,
                        'lexical_score' => 0.0,
                        'text' => $text,
                        'title' => (string) ($payload['document_title'] ?? $docTitles[$docId]),
                        'page_number' => isset($payload['page_number']) ? (int) $payload['page_number'] : null,
                        'section' => isset($payload['section']) ? (string) $payload['section'] : null,
                    ];
                } else {
                    $merged[$key]['vector_score'] = max($merged[$key]['vector_score'], $vScore);
                }
            }
        }

        if (!$this->hybridEnabled) {
            return;
        }

        try {
            if ($organizationId !== null && $organizationId > 0) {
                $ftStmt = $pdo->prepare(
                    'SELECT document_id, chunk_index, document_title, page_number, section_title, chunk_text,
                            MATCH(chunk_text, document_title) AGAINST (? IN NATURAL LANGUAGE MODE) AS ft_score
                     FROM document_chunks
                     WHERE bot_id = ? AND organization_id = ?
                       AND MATCH(chunk_text, document_title) AGAINST (? IN NATURAL LANGUAGE MODE)
                     ORDER BY ft_score DESC
                     LIMIT ' . (int) $limit
                );
                $ftStmt->execute([$queryText, $botId, $organizationId, $queryText]);
            } else {
                $ftStmt = $pdo->prepare(
                    'SELECT document_id, chunk_index, document_title, page_number, section_title, chunk_text,
                            MATCH(chunk_text, document_title) AGAINST (? IN NATURAL LANGUAGE MODE) AS ft_score
                     FROM document_chunks
                     WHERE bot_id = ?
                       AND MATCH(chunk_text, document_title) AGAINST (? IN NATURAL LANGUAGE MODE)
                     ORDER BY ft_score DESC
                     LIMIT ' . (int) $limit
                );
                $ftStmt->execute([$queryText, $botId, $queryText]);
            }

            $ftRows = $ftStmt->fetchAll(\PDO::FETCH_ASSOC);
            $maxFt = 0.0;
            foreach ($ftRows as $r) {
                $maxFt = max($maxFt, (float) ($r['ft_score'] ?? 0.0));
            }

            foreach ($ftRows as $r) {
                $docId = (int) $r['document_id'];
                if (!isset($docTitles[$docId])) {
                    continue;
                }
                $chunkId = (int) $r['chunk_index'];
                $key = $docId . ':' . $chunkId;
                $normFt = $maxFt > 0.0 ? min(1.0, (float) $r['ft_score'] / $maxFt) : 0.0;

                if (isset($merged[$key])) {
                    $merged[$key]['lexical_score'] = max($merged[$key]['lexical_score'], $normFt);
                } else {
                    $merged[$key] = [
                        'document_id' => $docId,
                        'chunk_id' => $chunkId,
                        'vector_score' => 0.0,
                        'lexical_score' => $normFt,
                        'text' => trim((string) $r['chunk_text']),
                        'title' => (string) ($r['document_title'] ?: $docTitles[$docId]),
                        'page_number' => isset($r['page_number']) ? (int) $r['page_number'] : null,
                        'section' => isset($r['section_title']) ? (string) $r['section_title'] : null,
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Gracefully continue with vector results
        }
    }

    private function collectLikeFallbackCandidates(
        \PDO $pdo,
        string $question,
        int $botId,
        ?int $organizationId,
        array $docTitles,
        array &$merged
    ): void {
        $keywords = $this->extractKeywords($question);
        if (empty($keywords)) {
            return;
        }
        usort($keywords, static fn($a, $b) => strlen($b) <=> strlen($a));
        $topKw = array_slice($keywords, 0, 3);

        $likeClauses = [];
        $params = [$botId];
        if ($organizationId !== null && $organizationId > 0) {
            $orgSql = ' AND organization_id = ?';
            $params[] = $organizationId;
        } else {
            $orgSql = '';
        }

        foreach ($topKw as $kw) {
            $likeClauses[] = 'chunk_text LIKE ?';
            $params[] = '%' . $kw . '%';
        }

        $sql = 'SELECT document_id, chunk_index, document_title, page_number, section_title, chunk_text
                FROM document_chunks
                WHERE bot_id = ?' . $orgSql . ' AND (' . implode(' OR ', $likeClauses) . ')
                LIMIT 8';

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $docId = (int) $r['document_id'];
                if (!isset($docTitles[$docId])) {
                    continue;
                }
                $chunkId = (int) $r['chunk_index'];
                $key = $docId . ':' . $chunkId;
                if (!isset($merged[$key])) {
                    $merged[$key] = [
                        'document_id' => $docId,
                        'chunk_id' => $chunkId,
                        'vector_score' => 0.0,
                        'lexical_score' => 0.55,
                        'text' => trim((string) $r['chunk_text']),
                        'title' => (string) ($r['document_title'] ?: $docTitles[$docId]),
                        'page_number' => isset($r['page_number']) ? (int) $r['page_number'] : null,
                        'section' => isset($r['section_title']) ? (string) $r['section_title'] : null,
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Ignore
        }
    }

    /**
     * Fetch adjacent chunks (i-1, i+1) for top hits so split tables/sections remain intact.
     */
    private function expandWithNeighbors(
        \PDO $pdo,
        array $documents,
        int $botId,
        ?int $organizationId,
        int $limit
    ): array {
        if (empty($documents) || count($documents) >= $limit) {
            return $documents;
        }

        $existingKeys = [];
        foreach ($documents as $d) {
            $existingKeys[$d['document_id'] . ':' . $d['chunk_id']] = true;
        }

        $topSeeds = array_slice($documents, 0, 2);
        foreach ($topSeeds as $seed) {
            if (($seed['score'] ?? 0.0) < $this->defaultMinScore) {
                continue;
            }
            $neighbors = [max(0, (int) $seed['chunk_id'] - 1), (int) $seed['chunk_id'] + 1];
            foreach ($neighbors as $nIdx) {
                if (count($documents) >= $limit) {
                    break 2;
                }
                $key = $seed['document_id'] . ':' . $nIdx;
                if (isset($existingKeys[$key])) {
                    continue;
                }

                $sql = 'SELECT document_id, chunk_index, document_title, page_number, section_title, chunk_text
                        FROM document_chunks
                        WHERE bot_id = ? AND document_id = ? AND chunk_index = ?';
                $params = [$botId, $seed['document_id'], $nIdx];
                if ($organizationId !== null && $organizationId > 0) {
                    $sql .= ' AND organization_id = ?';
                    $params[] = $organizationId;
                }
                $sql .= ' LIMIT 1';

                try {
                    $st = $pdo->prepare($sql);
                    $st->execute($params);
                    $row = $st->fetch(\PDO::FETCH_ASSOC);
                    if ($row && trim((string) $row['chunk_text']) !== '') {
                        $existingKeys[$key] = true;
                        $documents[] = [
                            'document_id' => (int) $row['document_id'],
                            'chunk_id' => (int) $row['chunk_index'],
                            'score' => round(max($this->defaultMinScore, (float) $seed['score'] - 0.04), 6),
                            'text' => trim((string) $row['chunk_text']),
                            'title' => (string) ($row['document_title'] ?: $seed['title']),
                            'page_number' => isset($row['page_number']) ? (int) $row['page_number'] : null,
                            'section' => isset($row['section_title']) ? (string) $row['section_title'] : null,
                        ];
                    }
                } catch (\Throwable $e) {
                    // Ignore
                }
            }
        }

        return $documents;
    }

    /**
     * Build focused sub-queries for multi-part or keyword-heavy questions.
     *
     * @return array<int, string>
     */
    private function buildExpandedQueries(string $question): array
    {
        $queries = [];
        $keywords = $this->extractKeywords($question);
        if (count($keywords) >= 2) {
            $queries[] = implode(' ', $keywords);
        }
        if (preg_match('/\b(and|also|as well as)\b/i', $question)) {
            $parts = preg_split('/\b(?:and|also|as well as)\b/i', $question) ?: [];
            foreach ($parts as $p) {
                $p = trim($p, " \t\n\r\0\x0B?.!");
                if (mb_strlen($p, 'UTF-8') >= 6) {
                    $queries[] = $p;
                }
            }
        }
        return array_slice(array_values(array_unique($queries)), 0, 2);
    }

    /**
     * Build deduplicated, overlap-trimmed, document-grouped context with preserved source attribution.
     */
    public function buildContext(array $documents, ?float $minScore = null, ?int $maxChars = null): string
    {
        $effectiveMinScore = $minScore !== null ? $minScore : $this->defaultMinScore;
        $effectiveMaxChars = $maxChars !== null && $maxChars > 0 ? $maxChars : $this->defaultMaxChars;

        $this->lastMeta['chunks_raw'] = count($documents);
        $this->lastMeta['chunks_kept'] = 0;
        $this->lastMeta['overlap_chars_removed'] = 0;
        $this->lastMeta['raw_chars'] = 0;
        $this->lastMeta['compact_chars'] = 0;

        // 1. Score filter + exact/near-duplicate chunk suppression
        $selected = [];
        $seenHashes = [];
        foreach ($documents as $doc) {
            if (($doc['score'] ?? 0.0) < $effectiveMinScore) {
                continue;
            }
            $text = trim((string) ($doc['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $norm = (string) preg_replace('/\s+/', ' ', mb_strtolower($text, 'UTF-8'));
            $h = sha1($norm);
            if (isset($seenHashes[$h])) {
                continue;
            }
            $seenHashes[$h] = true;
            $this->lastMeta['raw_chars'] += strlen($text);
            $selected[] = $doc;
        }

        if (empty($selected)) {
            return '';
        }

        // 2. Strip verbatim suffix-prefix overlap between chunks from the same document
        $selectedCount = count($selected);
        for ($i = 0; $i < $selectedCount; $i++) {
            $docId = (int) ($selected[$i]['document_id'] ?? 0);
            $textI = trim((string) $selected[$i]['text']);
            for ($j = 0; $j < $i; $j++) {
                if ((int) ($selected[$j]['document_id'] ?? 0) !== $docId) {
                    continue;
                }
                $textJ = trim((string) $selected[$j]['text']);
                $trimmed = $this->stripChunkOverlap($textJ, $textI);
                if ($trimmed !== $textI) {
                    $this->lastMeta['overlap_chars_removed'] += max(0, strlen($textI) - strlen($trimmed));
                    $textI = $trimmed;
                    $selected[$i]['text'] = $textI;
                }
            }
        }

        // 3. Budget chunks and format grouped by document to avoid repeating identical [Source: ...] titles
        $keptByDoc = [];
        $docOrder = [];
        $usedChars = 0;

        foreach ($selected as $doc) {
            $text = trim((string) ($doc['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $docId = (int) ($doc['document_id'] ?? 0);
            $title = trim((string) ($doc['title'] ?? 'Knowledge Document'));
            $docKey = $docId . ':' . $title;

            $isNewDoc = !isset($keptByDoc[$docKey]);
            $headerOverhead = $isNewDoc ? (strlen($title) + 14) : 12;
            if (!empty($doc['page_number'])) {
                $headerOverhead += 10;
            }
            if (!empty($doc['section'])) {
                $headerOverhead += min(45, strlen(trim((string) $doc['section'])) + 6);
            }

            $needed = strlen($text) + $headerOverhead;
            if ($usedChars + $needed > $effectiveMaxChars) {
                $remaining = $effectiveMaxChars - $usedChars - $headerOverhead;
                if ($remaining >= 220) {
                    $text = $this->trimCleanBoundary($text, $remaining);
                    if ($text === '') {
                        break;
                    }
                    $doc['text'] = $text;
                } else {
                    break;
                }
            }

            if ($isNewDoc) {
                $docOrder[] = $docKey;
                $keptByDoc[$docKey] = ['title' => $title, 'items' => []];
            }
            $keptByDoc[$docKey]['items'][] = $doc;
            $usedChars += strlen($text) + $headerOverhead;
            $this->lastMeta['chunks_kept']++;
        }

        $docBlocks = [];
        foreach ($docOrder as $docKey) {
            $group = $keptByDoc[$docKey];
            $parts = ['[Source: ' . $group['title'] . ']'];
            $lastSection = '';
            foreach ($group['items'] as $item) {
                $sec = trim((string) ($item['section'] ?? ''));
                $page = !empty($item['page_number']) ? 'p.' . (int) $item['page_number'] : '';
                $subMeta = [];
                if ($page !== '') {
                    $subMeta[] = $page;
                }
                if ($sec !== '' && strcasecmp($sec, $lastSection) !== 0) {
                    $subMeta[] = $sec;
                    $lastSection = $sec;
                }
                $prefix = !empty($subMeta) ? '[' . implode(' | ', $subMeta) . "]\n" : '';
                $parts[] = $prefix . trim((string) $item['text']);
            }
            $docBlocks[] = implode("\n", $parts);
        }

        $result = implode("\n\n", $docBlocks);
        $this->lastMeta['compact_chars'] = strlen($result);
        return $result;
    }

    private function stripChunkOverlap(string $alreadyIncluded, string $candidate): string
    {
        $maxCheck = min(strlen($alreadyIncluded), strlen($candidate), 350);
        // Case 1: suffix of included matches prefix of candidate (normal forward order)
        for ($len = $maxCheck; $len >= 25; $len--) {
            if (substr($alreadyIncluded, -$len) === substr($candidate, 0, $len)) {
                return ltrim(substr($candidate, $len));
            }
        }
        // Case 2: suffix of candidate matches prefix of included (reverse ranking order)
        for ($len = $maxCheck; $len >= 25; $len--) {
            if (substr($candidate, -$len) === substr($alreadyIncluded, 0, $len)) {
                return rtrim(substr($candidate, 0, strlen($candidate) - $len));
            }
        }
        return $candidate;
    }

    private function trimCleanBoundary(string $text, int $maxBytes): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }
        $slice = function_exists('mb_strcut')
            ? mb_strcut($text, 0, $maxBytes, 'UTF-8')
            : substr($text, 0, $maxBytes);
        $lastSent = max((int) strrpos($slice, '. '), (int) strrpos($slice, "\n"));
        if ($lastSent >= (int) floor($maxBytes * 0.55)) {
            return rtrim(substr($slice, 0, $lastSent + 1));
        }
        $lastSpace = strrpos($slice, ' ');
        return $lastSpace !== false && $lastSpace > 100
            ? rtrim(substr($slice, 0, $lastSpace)) . '...'
            : rtrim($slice) . '...';
    }

    /**
     * Return source metadata for retrieved chunks meeting the similarity threshold.
     */
    public function getSources(array $documents, ?float $minScore = null): array
    {
        $effectiveMinScore = $minScore !== null ? $minScore : $this->defaultMinScore;
        $sources = [];

        foreach ($documents as $document) {
            if (($document['score'] ?? 0.0) < $effectiveMinScore) {
                continue;
            }

            $src = [
                'document_id' => $document['document_id'],
                'chunk_id' => $document['chunk_id'],
                'score' => round((float) $document['score'], 4),
                'title' => $document['title'] ?? 'Knowledge Document',
            ];
            if (!empty($document['page_number'])) {
                $src['page_number'] = (int) $document['page_number'];
            }
            if (!empty($document['section'])) {
                $src['section'] = $document['section'];
            }
            $sources[] = $src;
        }

        return $sources;
    }

    private function contextualizeFollowUpQuery(string $question, array $history): string
    {
        if (empty($history)) {
            return $question;
        }

        $wordCount = count(preg_split('/\s+/', trim($question)) ?: []);
        $hasPronounRef = (bool) preg_match('/\b(it|its|they|their|them|that|this|those|these|same|above|more details?|explain it|pricing for it|cost of it)\b/i', $question);

        if ($wordCount > 6 && !$hasPronounRef) {
            return $question;
        }
        if ($wordCount >= 4 && !$hasPronounRef) {
            return $question;
        }

        $prevUser = '';
        for ($i = count($history) - 1; $i >= 0; $i--) {
            if (($history[$i]['role'] ?? '') !== 'user') {
                continue;
            }
            $candidate = trim((string) ($history[$i]['content'] ?? ''));
            if ($candidate !== '' && strcasecmp($candidate, $question) !== 0) {
                $prevUser = $candidate;
                break;
            }
        }

        if ($prevUser === '') {
            return $question;
        }

        return mb_substr($prevUser, 0, 140) . ' ' . $question;
    }

    /**
     * @return array<int, string>
     */
    private function extractKeywords(string $text): array
    {
        $clean = mb_strtolower($text, 'UTF-8');
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $clean) ?: [];
        $stopWords = [
            'the', 'is', 'are', 'was', 'were', 'what', 'when', 'where', 'which', 'who', 'whom',
            'how', 'why', 'can', 'could', 'would', 'should', 'does', 'did', 'do', 'for', 'and',
            'with', 'from', 'that', 'this', 'these', 'those', 'have', 'has', 'had', 'your', 'you',
            'about', 'into', 'tell', 'give', 'please', 'explain', 'will', 'not', 'but', 'our',
        ];
        $tokens = [];
        foreach ($parts as $p) {
            if ($p === '') {
                continue;
            }
            if (!is_numeric($p) && mb_strlen($p, 'UTF-8') < 3) {
                continue;
            }
            if (in_array($p, $stopWords, true)) {
                continue;
            }
            $tokens[$p] = true;
        }

        return array_keys($tokens);
    }

    private function computeKeywordOverlap(array $keywords, string $candidateText): float
    {
        if (empty($keywords)) {
            return 0.0;
        }
        $haystack = mb_strtolower($candidateText, 'UTF-8');
        $hits = 0;
        foreach ($keywords as $kw) {
            if (str_contains($haystack, $kw)) {
                $hits++;
            }
        }

        return $hits / count($keywords);
    }
}
