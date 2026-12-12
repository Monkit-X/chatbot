<?php

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/EmbeddingService.php';
require_once __DIR__ . '/QdrantService.php';
require_once __DIR__ . '/RAG/ChunkEntityExtractor.php';
require_once __DIR__ . '/RAG/QueryConstraintExtractor.php';

class RAGService
{
    private EmbeddingService $embeddingService;
    private QdrantService $qdrantService;
    private int $defaultLimit;
    private float $defaultMinScore;
    private int $defaultMaxChars;
    private bool $hybridEnabled;
    private int $cacheTtlSeconds;

    /** @var array{cache_hit:bool, cache_layer:string, chunks_raw:int, chunks_kept:int, overlap_chars_removed:int, raw_chars:int, compact_chars:int, query_used:string, chunk_ids:array<int, string>, scores:array<int, float>, constraints?:array<string, mixed>, validation_decision?:string} */
    private array $lastMeta = [
        'cache_hit' => false,
        'cache_layer' => 'miss',
        'chunks_raw' => 0,
        'chunks_kept' => 0,
        'overlap_chars_removed' => 0,
        'raw_chars' => 0,
        'compact_chars' => 0,
        'query_used' => '',
        'chunk_ids' => [],
        'scores' => [],
        'validation_decision' => 'none',
    ];
    private string $lastRetrievalQuery = '';
    /** @var array<string, mixed> */
    private array $lastConstraints = [];
    private ?string $lastClarificationPrompt = null;

    /**
     * Common semantic synonym clusters used strictly for query expansion & lexical recall.
     * Keys are normalized lowercase tokens; each group expands recall without lowering precision.
     *
     * @var array<string, array<int, string>>
     */
    private const SYNONYM_MAP = [
        'gurgaon' => ['gurugram'],
        'gurugram' => ['gurgaon'],
        'price' => ['cost', 'pricing', 'rate', 'fee', 'charges', 'starting'],
        'cost' => ['price', 'pricing', 'rate', 'fee', 'charges'],
        'pricing' => ['price', 'cost', 'rate', 'plan'],
        'fee' => ['price', 'cost', 'charges', 'penalty'],
        'flat' => ['apartment', 'apartments', 'bhk', 'residential'],
        'flats' => ['apartment', 'apartments', 'bhk', 'residential'],
        'apartment' => ['flat', 'flats', 'bhk', 'residential'],
        'apartments' => ['flat', 'flats', 'bhk', 'residential'],
        'property' => ['project', 'projects', 'apartment', 'apartments', 'plot', 'plots', 'residential', 'commercial'],
        'properties' => ['project', 'projects', 'apartment', 'apartments', 'plot', 'plots', 'residential', 'commercial'],
        'cancel' => ['cancellation', 'refund'],
        'cancellation' => ['cancel', 'refund'],
        'hours' => ['timing', 'timings', 'schedule', 'open'],
        'warranty' => ['guarantee', 'manufacturer'],
    ];

    public function __construct()
    {
        $this->embeddingService = new EmbeddingService();
        $this->qdrantService = new QdrantService();
        $this->defaultLimit = \App\Services\SystemSettingsService::getInteger('rag_top_k', 5);
        $this->defaultMinScore = \App\Services\SystemSettingsService::getFloat('vector_similarity_threshold', 0.35);
        $this->defaultMaxChars = \App\Services\SystemSettingsService::getInteger('rag_max_context_chars', 3400);
        $this->hybridEnabled = \App\Services\SystemSettingsService::getBoolean('rag_hybrid_enabled', true);
        $this->cacheTtlSeconds = \App\Services\SystemSettingsService::getInteger('rag_cache_ttl_seconds', 120);
    }

    /**
     * @return array{cache_hit:bool, cache_layer:string, chunks_raw:int, chunks_kept:int, overlap_chars_removed:int, raw_chars:int, compact_chars:int, query_used:string, chunk_ids:array<int, string>, scores:array<int, float>}
     */
    public function getLastMeta(): array
    {
        return $this->lastMeta;
    }

    /**
     * Bump per-bot RAG cache epoch immediately on document upload, edit, reindex, or deletion
     * so same-second MySQL updates never serve stale cached retrieval results.
     */
    public static function invalidateBotCache(int $botId): void
    {
        if ($botId <= 0) {
            return;
        }
        $epoch = (string) ((int) (microtime(true) * 1000000));
        if (\App\Services\RedisService::isConfigured()) {
            \App\Services\RedisService::setex("monkitx:rag:epoch:bot{$botId}", 86400 * 7, $epoch);
        }
        $cacheDir = __DIR__ . '/../../storage/cache/rag';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        @file_put_contents($cacheDir . "/epoch_bot{$botId}.txt", $epoch);
    }

    private static function getBotCacheEpoch(int $botId): string
    {
        if ($botId <= 0) {
            return '0';
        }
        if (\App\Services\RedisService::isConfigured()) {
            $r = \App\Services\RedisService::get("monkitx:rag:epoch:bot{$botId}");
            if ($r !== null && $r !== '') {
                return $r;
            }
        }
        $file = __DIR__ . "/../../storage/cache/rag/epoch_bot{$botId}.txt";
        if (is_file($file)) {
            $f = @file_get_contents($file);
            if ($f !== false && trim($f) !== '') {
                return trim($f);
            }
        }
        return '0';
    }

    /**
     * Safe structured RAG decision observability log (zero secrets, zero raw PII/user prompts).
     */
    public static function logGroundingDecision(
        ?int $organizationId,
        int $botId,
        string $decision,
        array $retrievedDocs,
        int $contextChars = 0,
        string $channel = 'api'
    ): void {
        $enabled = \App\Services\SystemSettingsService::getBoolean('rag_debug_logging', false);
        if (!$enabled) {
            return;
        }
        $chunkIds = [];
        $scores = [];
        foreach (array_slice($retrievedDocs, 0, 8) as $d) {
            $chunkIds[] = ((int) ($d['document_id'] ?? 0)) . ':' . ((int) ($d['chunk_id'] ?? 0));
            $scores[] = round((float) ($d['score'] ?? 0.0), 4);
        }
        error_log(json_encode([
            'event' => 'rag_decision',
            'org_id' => $organizationId ?? 0,
            'bot_id' => $botId,
            'channel' => $channel,
            'decision' => $decision,
            'chunk_ids' => $chunkIds,
            'scores' => $scores,
            'context_chars' => $contextChars,
        ], JSON_UNESCAPED_SLASHES));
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
        $this->lastConstraints = [];
        $this->lastClarificationPrompt = null;
        $this->lastMeta['validation_decision'] = 'none';
        if ($question === '' || $botId <= 0) {
            return [
                'documents' => [],
                'had_error' => false,
                'error_message' => null,
                'has_indexed_docs' => false,
                'has_pending_docs' => false,
                'clarification_prompt' => null,
                'constraints' => [],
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
                    'clarification_prompt' => null,
                    'constraints' => [],
                ];
            }

            $docs = $this->executeRetrieval($pdo, $question, $botId, $limit, $organizationId, $conversationHistory, $statusRows['indexed']);

            return [
                'documents' => $docs,
                'had_error' => false,
                'error_message' => null,
                'has_indexed_docs' => true,
                'has_pending_docs' => $hasPending,
                'clarification_prompt' => $this->lastClarificationPrompt,
                'constraints' => $this->lastConstraints,
            ];
        } catch (\Throwable $e) {
            error_log("RAG retrieve error (bot {$botId}): " . $e->getMessage());
            return [
                'documents' => [],
                'had_error' => true,
                'error_message' => $e->getMessage(),
                'has_indexed_docs' => true,
                'has_pending_docs' => false,
                'clarification_prompt' => null,
                'constraints' => $this->lastConstraints,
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
                'SELECT d.id, d.name, d.status, d.updated_at, d.content_hash, d.chunk_count
                 FROM documents d
                 INNER JOIN bots b ON b.id = d.bot_id
                 WHERE d.bot_id = ? AND b.organization_id = ?'
            );
            $stmt->execute([$botId, $organizationId]);
        } else {
            $stmt = $pdo->prepare('SELECT id, name, status, updated_at, content_hash, chunk_count FROM documents WHERE bot_id = ?');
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
                    'content_hash' => (string) ($row['content_hash'] ?? ''),
                    'chunk_count' => (int) ($row['chunk_count'] ?? 0),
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
        $this->lastRetrievalQuery = $retrievalQuery;
        $this->lastMeta['query_used'] = $retrievalQuery;

        $docTitles = [];
        $kbVersionParts = [];
        foreach ($docRows as $row) {
            $docId = $row['id'];
            $docTitles[$docId] = $row['name'];
            $kbVersionParts[] = $docId . ':' . $row['updated_at'] . ':' . ($row['content_hash'] ?? '') . ':' . ($row['chunk_count'] ?? 0);
        }
        $kbSignature = md5(implode('|', $kbVersionParts) . '|ep:' . self::getBotCacheEpoch($botId));

        // 1. Pre-retrieval Query Constraint Understanding (< 2ms, deterministic)
        $botCatalog = $this->getBotCatalogIndex($pdo, $botId, $organizationId, $kbSignature);
        $constraints = \App\Services\RAG\QueryConstraintExtractor::extract($question, $conversationHistory, $botCatalog);
        $this->lastConstraints = $constraints;
        $this->lastMeta['constraints'] = $constraints;

        if (!empty($constraints['is_ambiguous']) && !empty($constraints['clarification_options'])) {
            $optsText = implode(', ', $constraints['clarification_options']);
            $this->lastClarificationPrompt = "Could you please specify which city, location, or project you are looking for? I currently have information for: {$optsText}.";
            $this->lastMeta['validation_decision'] = 'clarify_ambiguous';
            return [];
        }

        // Include location/project constraint tokens inside retrieval query when follow-up or state->city alias applies
        $searchQuery = $retrievalQuery;
        if (!empty($constraints['has_hard_location'])) {
            $extraLocs = array_slice(array_diff($constraints['expanded_locations'], $constraints['locations']), 0, 3);
            if (!empty($extraLocs)) {
                $searchQuery = trim($searchQuery . ' ' . implode(' ', $extraLocs));
            }
        }

        $this->lastMeta['cache_hit'] = false;
        $this->lastMeta['cache_layer'] = 'miss';

        // Short-TTL retrieval cache (tenant + bot + epoch + content_hash scoped Redis primary, local file fallback)
        $cacheFile = null;
        $redisCacheKey = null;
        if ($this->cacheTtlSeconds > 0) {
            $orgScope = (int) ($organizationId ?? 0);
            $cacheKey = hash('sha256', implode(':', [
                'v5',
                $orgScope,
                $botId,
                $effectiveLimit,
                $kbSignature,
                mb_strtolower($searchQuery, 'UTF-8'),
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

        $candidateLimit = max($effectiveLimit * 3, 15);
        $merged = [];
        $qdrantFilters = [];
        if (!empty($constraints['has_hard_location']) && !empty($constraints['expanded_locations'])) {
            $qdrantFilters['locations'] = $constraints['expanded_locations'];
        }

        // Pass 1: Primary semantic + lexical retrieval (with structural location filter first when constrained)
        $this->collectCandidates($pdo, $searchQuery, $botId, $organizationId, $candidateLimit, $docTitles, $merged, null, $qdrantFilters);

        // If location-constrained structural Qdrant + FULLTEXT returned sparse results (e.g. legacy un-tagged Qdrant vectors),
        // fetch exact location/alias SQL candidates immediately (< 3ms) rather than falling back to unrelated cities
        if (!empty($constraints['has_hard_location']) && !empty($constraints['expanded_locations'])) {
            $this->collectLocationConstrainedCandidates($pdo, $botId, $organizationId, $docTitles, $constraints['expanded_locations'], $merged);
            if (empty($merged)) {
                // Zero chunks anywhere in KB match the requested location -> fast empty fail-closed return
                $this->lastMeta['validation_decision'] = 'location_not_found';
                return [];
            }
        }

        // Identify query terms (and synonym variants) so exact entities/SKUs/cities missing from top vector hits trigger Pass 2/3
        $baseKeywords = $this->extractKeywords($retrievalQuery);
        $distinctiveKeywords = $this->extractDistinctiveKeywords($retrievalQuery, $question);

        $strongCount = 0;
        $missingDistinctive = false;
        foreach ($merged as $item) {
            if (($item['vector_score'] ?? 0.0) >= max(0.45, $this->defaultMinScore) || ($item['lexical_score'] ?? 0.0) >= 0.45) {
                $strongCount++;
            }
        }
        if (!empty($distinctiveKeywords)) {
            $topCheckHaystack = '';
            $checked = 0;
            foreach ($merged as $item) {
                $topCheckHaystack .= ' ' . mb_strtolower(($item['title'] ?? '') . ' ' . ($item['section'] ?? '') . ' ' . ($item['text'] ?? ''), 'UTF-8');
                if (++$checked >= 8) {
                    break;
                }
            }
            foreach ($distinctiveKeywords as $dk) {
                if (!$this->containsTokenOrSynonym($topCheckHaystack, $dk)) {
                    $missingDistinctive = true;
                    break;
                }
            }
        }

        // Pass 2 & 3: Expanded multi-query + exact LIKE keyword fallback when primary pass is weak OR missed a distinctive entity/term
        if ($strongCount < 2 || $missingDistinctive) {
            $subQueries = $this->buildExpandedQueries($retrievalQuery);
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
            $sqLimit = max(8, $effectiveLimit);
            foreach ($subQueries as $idx => $sq) {
                $this->collectCandidates($pdo, $sq, $botId, $organizationId, $sqLimit, $docTitles, $merged, $subVectors[$idx] ?? null);
            }

            if ($this->hybridEnabled) {
                $this->collectLikeFallbackCandidates($pdo, $retrievalQuery . ' ' . $question, $botId, $organizationId, $docTitles, $merged);
            }
        }

        // Compute query token corpus coverage so rare/specific terms carry higher discriminative weight than generic domain words
        $queryTokens = $this->extractKeywords($retrievalQuery . ' ' . $question);
        $tokenDocFreq = [];
        $candidateCount = max(1, count($merged));
        foreach ($merged as $item) {
            $h = mb_strtolower(($item['title'] ?? '') . ' ' . ($item['section'] ?? '') . ' ' . ($item['text'] ?? ''), 'UTF-8');
            foreach ($queryTokens as $qt) {
                if ($this->containsTokenOrSynonym($h, $qt)) {
                    $tokenDocFreq[$qt] = ($tokenDocFreq[$qt] ?? 0) + 1;
                }
            }
        }

        // Determine if all distinctive entities/numbers/codes in the user's question are completely absent from the bot's indexed chunks
        $hasCorpusTermMatch = false;
        if (empty($merged)) {
            $hasCorpusTermMatch = false;
        } else {
            foreach ($tokenDocFreq as $cnt) {
                if ($cnt > 0) {
                    $hasCorpusTermMatch = true;
                    break;
                }
            }
        }

        // Check whether out-of-scope rare entities/nouns exist in the question with zero matches anywhere in the bot's chunks
        $oovEntityCount = 0;
        foreach ($distinctiveKeywords as $dk) {
            if (($tokenDocFreq[$dk] ?? 0) === 0 && !$this->existsTermInBotChunks($pdo, $botId, $organizationId, $dk)) {
                $oovEntityCount++;
            }
        }

        // Score fusion with IDF specificity weighting & OOS penalty so weak filler hits cannot pass threshold
        $documents = [];
        foreach ($merged as $item) {
            $haystack = ($item['title'] ?? '') . ' ' . ($item['section'] ?? '') . ' ' . ($item['text'] ?? '');
            $tokenScore = $this->computeWeightedKeywordOverlap($queryTokens, $haystack, $tokenDocFreq, $candidateCount);
            $distinctiveHits = 0;
            $hayLow = mb_strtolower($haystack, 'UTF-8');
            foreach ($distinctiveKeywords as $dk) {
                if ($this->containsTokenOrSynonym($hayLow, $dk)) {
                    $distinctiveHits++;
                }
            }
            $distinctiveRatio = !empty($distinctiveKeywords) ? ($distinctiveHits / count($distinctiveKeywords)) : $tokenScore;

            $lex = max((float) ($item['lexical_score'] ?? 0.0), $tokenScore);
            $vec = (float) ($item['vector_score'] ?? 0.0);

            // Title/section match boost when the user specifically names the product/doc/section (e.g. SolarX-200, Gurugram)
            $metaHay = mb_strtolower(($item['title'] ?? '') . ' ' . ($item['section'] ?? ''), 'UTF-8');
            $metaHits = 0;
            foreach ($distinctiveKeywords as $dk) {
                if ($this->containsTokenOrSynonym($metaHay, $dk)) {
                    $metaHits++;
                }
            }
            $metaBoost = !empty($distinctiveKeywords) ? min(0.14, 0.07 * $metaHits) : 0.0;

            if ($vec > 0.0 && $lex > 0.0) {
                $finalScore = min(1.0, (0.60 * $vec) + (0.28 * $lex) + (0.12 * $distinctiveRatio) + $metaBoost);
            } elseif ($vec > 0.0) {
                $finalScore = $vec;
            } else {
                $finalScore = $lex > 0.12 ? min(0.88, 0.34 + (0.44 * $lex) + (0.12 * $distinctiveRatio) + $metaBoost) : ($lex * 0.55);
            }

            // OOS & zero-overlap guard: if a specific entity/concept asked by user (e.g. Bitcoin, Tesla)
            // does not appear in ANY indexed chunk of the bot and vector similarity is not high, reject partial matches
            $oovRatio = !empty($distinctiveKeywords) ? ($oovEntityCount / count($distinctiveKeywords)) : 0.0;
            if ($oovEntityCount >= 1 && $vec < 0.66 && ($distinctiveHits === 0 || $oovRatio >= 0.30)) {
                $finalScore = min($finalScore, max(0.0, $this->defaultMinScore - 0.05), $vec > 0.0 ? $vec * 0.55 : 0.28);
            } elseif ($tokenScore <= 0.0 && $vec > 0.0 && $vec < 0.56) {
                $finalScore *= 0.65;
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

        // Suppress cross-document / tail noise when top hits are strongly grounded and low-ranked items belong elsewhere
        if (!empty($documents)) {
            $topScore = (float) $documents[0]['score'];
            if ($topScore >= 0.72) {
                $documents = array_values(array_filter($documents, function (array $d) use ($topScore, $documents): bool {
                    $sc = (float) ($d['score'] ?? 0.0);
                    if ($sc < $this->defaultMinScore) {
                        return false;
                    }
                    $sameDoc = (int) ($d['document_id'] ?? 0) === (int) ($documents[0]['document_id'] ?? 0);
                    if (!$sameDoc && $sc < max($this->defaultMinScore, $topScore - 0.24)) {
                        return false;
                    }
                    return true;
                }));
            }
        }

        // Fast Rule & Metadata Constraint Validation (< 1ms; corrected re-query or fail-closed on mismatch)
        $documents = $this->validateAndEnforceConstraints($pdo, $botId, $organizationId, $docTitles, $documents, $constraints, $question);

        // Expand top hits with neighboring chunks (i-1, i+1) ONLY when not strictly location-locked across multi-city docs
        if (empty($constraints['has_hard_location'])) {
            $documents = $this->expandWithNeighbors($pdo, $documents, $botId, $organizationId, $effectiveLimit);
        }
        $documents = array_slice($documents, 0, max($effectiveLimit, 5));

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
        ?array $precomputedVector = null,
        array $qdrantFilters = []
    ): void {
        \App\Services\AIUsageTracker::setContext([
            'bot_id' => $botId,
            'organization_id' => ($organizationId !== null && $organizationId > 0) ? $organizationId : null,
        ]);
        $queryVector = $precomputedVector ?? $this->embeddingService->embed($queryText, ['request_source' => 'rag_embed']);
        $rawResults = $this->qdrantService->search($queryVector, $botId, $limit, $organizationId, $qdrantFilters);

        $points = $rawResults['result']['points'] ?? ($rawResults['result'] ?? []);
        // If structural payload filter matched zero points (legacy pre-enrichment collection), retry unfiltered vector search once
        if (!empty($qdrantFilters) && (!is_array($points) || empty($points))) {
            $rawResults = $this->qdrantService->search($queryVector, $botId, $limit, $organizationId, []);
            $points = $rawResults['result']['points'] ?? ($rawResults['result'] ?? []);
        }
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

            // Cap FULLTEXT normalization denominator at >= 2.0 so weak single-stopword matches never inflate to 1.0
            $normDenom = max(2.0, $maxFt);

            foreach ($ftRows as $r) {
                $docId = (int) $r['document_id'];
                if (!isset($docTitles[$docId])) {
                    continue;
                }
                $chunkId = (int) $r['chunk_index'];
                $key = $docId . ':' . $chunkId;
                $normFt = $normDenom > 0.0 ? min(1.0, (float) $r['ft_score'] / $normDenom) : 0.0;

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
        // Include synonym variants in LIKE scan (e.g. gurugram <-> gurgaon) and search text + title + section
        $expanded = [];
        foreach ($keywords as $kw) {
            $expanded[] = $kw;
            foreach (self::SYNONYM_MAP[$kw] ?? [] as $syn) {
                $expanded[] = $syn;
            }
        }
        $expanded = array_values(array_unique($expanded));
        usort($expanded, static fn($a, $b) => strlen($b) <=> strlen($a));
        $topKw = array_slice($expanded, 0, 5);

        $likeClauses = [];
        $params = [$botId];
        if ($organizationId !== null && $organizationId > 0) {
            $orgSql = ' AND organization_id = ?';
            $params[] = $organizationId;
        } else {
            $orgSql = '';
        }

        foreach ($topKw as $kw) {
            $like = '%' . $kw . '%';
            $likeClauses[] = '(chunk_text LIKE ? OR section_title LIKE ? OR document_title LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql = 'SELECT document_id, chunk_index, document_title, page_number, section_title, chunk_text
                FROM document_chunks
                WHERE bot_id = ?' . $orgSql . ' AND (' . implode(' OR ', $likeClauses) . ')
                LIMIT 24';

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            // Rank matching rows by how many query keywords appear rather than arbitrary table scan order
            $scored = [];
            foreach ($rows as $r) {
                $hay = mb_strtolower(($r['document_title'] ?? '') . ' ' . ($r['section_title'] ?? '') . ' ' . ($r['chunk_text'] ?? ''), 'UTF-8');
                $hits = 0;
                foreach ($topKw as $kw) {
                    if (str_contains($hay, $kw)) {
                        $hits++;
                    }
                }
                $scored[] = ['row' => $r, 'hits' => $hits];
            }
            usort($scored, static fn($a, $b) => $b['hits'] <=> $a['hits']);

            foreach (array_slice($scored, 0, 8) as $entry) {
                $r = $entry['row'];
                $docId = (int) $r['document_id'];
                if (!isset($docTitles[$docId])) {
                    continue;
                }
                $chunkId = (int) $r['chunk_index'];
                $key = $docId . ':' . $chunkId;
                $likeLex = min(0.85, 0.35 + (0.15 * max(1, $entry['hits'])));
                if (!isset($merged[$key])) {
                    $merged[$key] = [
                        'document_id' => $docId,
                        'chunk_id' => $chunkId,
                        'vector_score' => 0.0,
                        'lexical_score' => $likeLex,
                        'text' => trim((string) $r['chunk_text']),
                        'title' => (string) ($r['document_title'] ?: $docTitles[$docId]),
                        'page_number' => isset($r['page_number']) ? (int) $r['page_number'] : null,
                        'section' => isset($r['section_title']) ? (string) $r['section_title'] : null,
                    ];
                } else {
                    $merged[$key]['lexical_score'] = max($merged[$key]['lexical_score'], $likeLex);
                }
            }
        } catch (\Throwable $e) {
            // Ignore
        }
    }

    /**
     * Fetch adjacent chunks (i-1, i+1) for top seeds so split sections/tables remain complete.
     */
    private function expandWithNeighbors(
        \PDO $pdo,
        array $documents,
        int $botId,
        ?int $organizationId,
        int $limit
    ): array {
        if (empty($documents)) {
            return $documents;
        }

        $existingKeys = [];
        foreach ($documents as $d) {
            $existingKeys[$d['document_id'] . ':' . $d['chunk_id']] = true;
        }

        $maxExpanded = max($limit + 2, 6);
        $topSeeds = array_slice($documents, 0, 2);
        foreach ($topSeeds as $seed) {
            if (($seed['score'] ?? 0.0) < $this->defaultMinScore) {
                continue;
            }
            $neighbors = [(int) $seed['chunk_id'] + 1];
            if ((int) $seed['chunk_id'] > 0 && str_starts_with(trim((string) ($seed['text'] ?? '')), '[Section:')) {
                array_unshift($neighbors, (int) $seed['chunk_id'] - 1);
            }
            foreach ($neighbors as $nIdx) {
                if (count($documents) >= $maxExpanded) {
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
    public function buildContext(array $documents, ?float $minScore = null, ?int $maxChars = null, ?string $query = null): string
    {
        $effectiveMinScore = $minScore !== null ? $minScore : $this->defaultMinScore;
        $effectiveMaxChars = $maxChars !== null && $maxChars > 0 ? $maxChars : $this->defaultMaxChars;
        $activeQuery = $query !== null ? $query : $this->lastRetrievalQuery;
        $focusTerms = $this->extractKeywords($activeQuery);

        $this->lastMeta['chunks_raw'] = count($documents);
        $this->lastMeta['chunks_kept'] = 0;
        $this->lastMeta['overlap_chars_removed'] = 0;
        $this->lastMeta['raw_chars'] = 0;
        $this->lastMeta['compact_chars'] = 0;
        $this->lastMeta['chunk_ids'] = [];
        $this->lastMeta['scores'] = [];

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
            if (!empty($this->lastConstraints['has_hard_location']) && !empty($this->lastConstraints['expanded_locations'])) {
                $text = $this->pruneMultiLocationChunk($text, $this->lastConstraints['expanded_locations']);
                if ($text === '') {
                    continue;
                }
                $doc['text'] = $text;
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
                    $text = $this->trimCleanBoundary($text, $remaining, $focusTerms);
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
            $this->lastMeta['chunk_ids'][] = $docId . ':' . ((int) ($doc['chunk_id'] ?? 0));
            $this->lastMeta['scores'][] = round((float) ($doc['score'] ?? 0.0), 4);
        }

        $docBlocks = [];
        foreach ($docOrder as $docKey) {
            $group = $keptByDoc[$docKey];
            $parts = ['[Source: ' . $group['title'] . ']'];
            $lastSection = '';
            foreach ($group['items'] as $item) {
                $sec = trim((string) ($item['section'] ?? ''));
                $page = !empty($item['page_number']) ? 'p.' . (int) $item['page_number'] : '';
                $firstLine = trim((string) strtok(trim((string) $item['text']), "\n"));
                $subMeta = [];
                if ($page !== '') {
                    $subMeta[] = $page;
                }
                if ($sec !== '' && strcasecmp($sec, $lastSection) !== 0 && stripos($firstLine, $sec) === false) {
                    $subMeta[] = $sec;
                    $lastSection = $sec;
                } elseif ($sec !== '') {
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

    private function trimCleanBoundary(string $text, int $maxBytes, array $focusTerms = []): string
    {
        if (strlen($text) <= $maxBytes) {
            return $text;
        }

        // If query focus terms appear later inside the chunk (e.g. Gurugram at line bottom of a city list),
        // window around the matching segment so query-relevant lines are never dropped by top-only truncation.
        if (!empty($focusTerms)) {
            $low = mb_strtolower($text, 'UTF-8');
            $bestPos = null;
            foreach ($focusTerms as $term) {
                $p = strpos($low, $term);
                if ($p !== false && ($bestPos === null || $p > $bestPos)) {
                    $bestPos = $p;
                }
                foreach (self::SYNONYM_MAP[$term] ?? [] as $syn) {
                    $sp = strpos($low, $syn);
                    if ($sp !== false && ($bestPos === null || $sp > $bestPos)) {
                        $bestPos = $sp;
                    }
                }
            }
            if ($bestPos !== null && $bestPos >= (int) floor($maxBytes * 0.7)) {
                $start = max(0, $bestPos - (int) floor($maxBytes * 0.45));
                $nl = strpos($text, "\n", $start);
                if ($nl !== false && $nl < $bestPos) {
                    $start = $nl + 1;
                }
                $window = substr($text, $start, $maxBytes);
                return ($start > 0 ? "...\n" : '') . trim($window);
            }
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

        $trimmed = trim($question);
        $wordCount = count(preg_split('/\s+/', $trimmed) ?: []);
        $hasPronounRef = (bool) preg_match('/\b(it|its|they|their|them|that|this|those|these|same|above|more details?|explain it|pricing for it|cost of it)\b/i', $trimmed);
        $isEllipticalFollowUp = (bool) preg_match('/^(what about|how about|and what|and how|also|any other|what else|how much|are there|does it|is there|tell me more)\b/i', $trimmed);

        if (!$hasPronounRef && !$isEllipticalFollowUp && $wordCount >= 5) {
            return $question;
        }

        $prevUser = '';
        $prevAssistant = '';
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $role = (string) ($history[$i]['role'] ?? '');
            $candidate = trim((string) ($history[$i]['content'] ?? ''));
            if ($candidate === '' || strcasecmp($candidate, $trimmed) === 0) {
                continue;
            }
            if ($role === 'user' && $prevUser === '') {
                $prevUser = $candidate;
            } elseif ($role === 'assistant' && $prevAssistant === '') {
                $prevAssistant = $candidate;
            }
            if ($prevUser !== '' && $prevAssistant !== '') {
                break;
            }
        }

        if ($prevUser === '' && $prevAssistant === '') {
            return $question;
        }

        // For topic-switch follow-ups ("what about Dubai?"), inherit only general topic words from prior user turn
        // and omit proper-noun targets that were replaced by the follow-up's new target.
        $baseRef = $prevUser !== '' ? $prevUser : $prevAssistant;
        if ($isEllipticalFollowUp && !$hasPronounRef) {
            $topicWords = $this->extractKeywords($baseRef);
            $newWords = $this->extractKeywords($trimmed);
            // Keep general intent verbs/nouns (<= 4 words) without mixing conflicting named location/product
            $intentKeep = [];
            foreach ($topicWords as $tw) {
                if (in_array($tw, $newWords, true)) {
                    continue;
                }
                if (preg_match('/^(property|properties|project|projects|apartment|apartments|flat|flats|plan|plans|price|pricing|cost|policy|service|services|warranty|support|offer|residential|commercial|buying|sell|rent)$/i', $tw)) {
                    $intentKeep[] = $tw;
                }
            }
            if (!empty($intentKeep)) {
                return trim(implode(' ', array_slice($intentKeep, 0, 4)) . ' ' . $trimmed);
            }
        }

        // For pronoun references ("Does it have an IP rating?"), preserve the active entity from prevUser + prevAssistant
        $entityHint = trim(mb_substr($prevUser, 0, 120));
        if ($prevAssistant !== '' && preg_match('/\b([A-Z][A-Za-z0-9\-]{2,}(?:\s+[A-Z0-9][A-Za-z0-9\-]+)*)\b/', $prevAssistant, $m)) {
            if (stripos($entityHint, $m[1]) === false) {
                $entityHint = trim($m[1] . ' ' . $entityHint);
            }
        }

        return trim(mb_substr($entityHint, 0, 140) . ' ' . $trimmed);
    }

    /**
     * Extract distinctive query terms (codes, numbers, capitalized proper nouns, rare domain nouns).
     *
     * @return array<int, string>
     */
    private function extractDistinctiveKeywords(string $primary, string $rawQuestion): array
    {
        $all = $this->extractKeywords($primary . ' ' . $rawQuestion);
        $generic = [
            'tell', 'about', 'what', 'which', 'where', 'when', 'does', 'have', 'want', 'need',
            'buy', 'sell', 'suggest', 'offer', 'available', 'details', 'information', 'info',
            'current', 'find', 'please', 'help', 'know', 'more', 'with', 'they', 'there', 'their',
        ];
        $distinct = [];
        foreach ($all as $t) {
            if (in_array($t, $generic, true)) {
                continue;
            }
            $distinct[] = $t;
        }
        return array_values(array_unique($distinct));
    }

    private function containsTokenOrSynonym(string $lowerHaystack, string $token): bool
    {
        if (str_contains($lowerHaystack, $token)) {
            return true;
        }
        foreach (self::SYNONYM_MAP[$token] ?? [] as $syn) {
            if (str_contains($lowerHaystack, $syn)) {
                return true;
            }
        }
        return false;
    }

    private function existsTermInBotChunks(\PDO $pdo, int $botId, ?int $organizationId, string $term): bool
    {
        if (mb_strlen($term, 'UTF-8') < 3) {
            return false;
        }
        $variants = array_merge([$term], self::SYNONYM_MAP[$term] ?? []);
        $clauses = [];
        $params = [$botId];
        $orgSql = '';
        if ($organizationId !== null && $organizationId > 0) {
            $orgSql = ' AND organization_id = ?';
            $params[] = $organizationId;
        }
        foreach (array_slice($variants, 0, 3) as $v) {
            $like = '%' . $v . '%';
            $clauses[] = '(chunk_text LIKE ? OR section_title LIKE ? OR document_title LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        try {
            $st = $pdo->prepare('SELECT 1 FROM document_chunks WHERE bot_id = ?' . $orgSql . ' AND (' . implode(' OR ', $clauses) . ') LIMIT 1');
            $st->execute($params);
            return $st->fetchColumn() !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function computeWeightedKeywordOverlap(array $keywords, string $candidateText, array $tokenDocFreq, int $totalCandidates): float
    {
        if (empty($keywords)) {
            return 0.0;
        }
        $haystack = mb_strtolower($candidateText, 'UTF-8');
        $matchedWeight = 0.0;
        $totalWeight = 0.0;
        foreach ($keywords as $kw) {
            $df = max(1, (int) ($tokenDocFreq[$kw] ?? 0));
            $idf = 1.0 + log((max(2, $totalCandidates) + 1.0) / ($df + 0.5));
            // Extra discriminative weight for numeric/SKU tokens and long entity words
            if (preg_match('/\d/', $kw) || mb_strlen($kw, 'UTF-8') >= 7) {
                $idf *= 1.35;
            }
            $totalWeight += $idf;
            if ($this->containsTokenOrSynonym($haystack, $kw)) {
                $matchedWeight += $idf;
            }
        }
        return $totalWeight > 0.0 ? min(1.0, $matchedWeight / $totalWeight) : 0.0;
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

    /**
     * Build and cache a lightweight per-bot entity/location index from document_chunks.
     * Reuses ChunkEntityExtractor once per KB version so retrieval stays < 2ms.
     *
     * @return array{
     *   locations: array<int, string>,
     *   major_locations: array<int, string>,
     *   projects: array<int, string>,
     *   location_links: array<string, array<int, string>>
     * }
     */
    private function getBotCatalogIndex(\PDO $pdo, int $botId, ?int $organizationId, string $kbSignature): array
    {
        $redisKey = "monkitx:rag:catalog:bot{$botId}:{$kbSignature}";
        if (\App\Services\RedisService::isConfigured()) {
            $cached = \App\Services\RedisService::get($redisKey);
            if ($cached !== null && $cached !== '') {
                $decoded = json_decode($cached, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        $sql = 'SELECT document_title, section_title, chunk_text FROM document_chunks WHERE bot_id = ?';
        $params = [$botId];
        if ($organizationId !== null && $organizationId > 0) {
            $sql .= ' AND organization_id = ?';
            $params[] = $organizationId;
        }
        $sql .= ' LIMIT 250';

        $locations = [];
        $majorLocations = [];
        $projects = [];
        $locationLinks = [];

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $ext = \App\Services\RAG\ChunkEntityExtractor::extractFromChunk(
                    (string) ($row['chunk_text'] ?? ''),
                    (string) ($row['document_title'] ?? ''),
                    $row['section_title'] ?? null
                );
                foreach ($ext['locations'] as $l) {
                    $locations[$l] = true;
                }
                foreach ($ext['projects'] as $p) {
                    $projects[$p] = true;
                }
                foreach ($ext['location_links'] as $k => $targets) {
                    foreach ($targets as $t) {
                        $locationLinks[$k][$t] = true;
                    }
                }
                // Extract clean major city names from Markdown tables ("City" col), italic "*City (State)*", bold "**City (State):**", or known geo cities
                if (preg_match_all('/^\|\s*[^|\n]+\s*\|\s*([A-Za-z][A-Za-z\s]{1,28})\s*\|/m', (string) ($row['chunk_text'] ?? ''), $tm)) {
                    foreach ($tm[1] as $cName) {
                        $cTrim = trim($cName);
                        if ($cTrim !== '' && !preg_match('/^(City|Location|---)/i', $cTrim)) {
                            $majorLocations[mb_strtolower($cTrim, 'UTF-8')] = $cTrim;
                        }
                    }
                }
                if (preg_match_all('/(?:\*{1,2})([A-Z][^*\n:]{1,24})\s*\(([A-Za-z\s]{2,24})\):?\*{1,2}/', (string) ($row['chunk_text'] ?? ''), $bm, PREG_SET_ORDER)) {
                    foreach ($bm as $m) {
                        $city = trim($m[1]);
                        $parent = trim($m[2]);
                        if (str_contains($city, '–') || str_contains($city, '-') || preg_match('/commercial|residential|bhk|sq\.?ft|plots?|property|project/i', $parent)) {
                            continue;
                        }
                        $majorLocations[mb_strtolower($city, 'UTF-8')] = $city . ' (' . $parent . ')';
                    }
                }
                foreach ($ext['locations'] as $locTok) {
                    if ($locTok === 'gurgaon' && isset($majorLocations['gurugram'])) {
                        continue;
                    }
                    if ($locTok === 'bangalore' && isset($majorLocations['bengaluru'])) {
                        continue;
                    }
                    foreach (\App\Services\RAG\ChunkEntityExtractor::getGeoRelations() as $cities) {
                        if (in_array($locTok, $cities, true) && !isset($majorLocations[$locTok])) {
                            $majorLocations[$locTok] = ucwords($locTok);
                        }
                    }
                }
                if (isset($majorLocations['gurugram'], $majorLocations['gurgaon'])) {
                    unset($majorLocations['gurgaon']);
                }
            }
        } catch (\Throwable $e) {
            // Ignore catalog error gracefully
        }

        $flatLinks = [];
        foreach ($locationLinks as $k => $v) {
            $flatLinks[$k] = array_keys($v);
        }

        $catalog = [
            'locations' => array_keys($locations),
            'major_locations' => array_values($majorLocations),
            'projects' => array_keys($projects),
            'location_links' => $flatLinks,
        ];

        if (\App\Services\RedisService::isConfigured()) {
            $enc = json_encode($catalog);
            if ($enc !== false) {
                \App\Services\RedisService::setex($redisKey, 3600, $enc);
            }
        }

        return $catalog;
    }

    /**
     * Fast indexed SQL constraint scan for chunks matching extracted location terms/aliases.
     * Ensures exact matching rows (e.g. Lansdowne/Uttarakhand) enter candidates even when generic vector similarity favored Noida.
     */
    private function collectLocationConstrainedCandidates(
        \PDO $pdo,
        int $botId,
        ?int $organizationId,
        array $docTitles,
        array $expandedLocations,
        array &$merged
    ): void {
        if (empty($expandedLocations)) {
            return;
        }
        $clauses = [];
        $params = [$botId];
        $orgSql = '';
        if ($organizationId !== null && $organizationId > 0) {
            $orgSql = ' AND organization_id = ?';
            $params[] = $organizationId;
        }
        foreach (array_slice($expandedLocations, 0, 8) as $loc) {
            $like = '%' . $loc . '%';
            $clauses[] = '(chunk_text LIKE ? OR section_title LIKE ? OR document_title LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $sql = 'SELECT document_id, chunk_index, document_title, page_number, section_title, chunk_text
                FROM document_chunks
                WHERE bot_id = ?' . $orgSql . ' AND (' . implode(' OR ', $clauses) . ')
                LIMIT 24';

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
                $text = trim((string) $r['chunk_text']);
                $hayLow = mb_strtolower(($r['document_title'] ?? '') . ' ' . ($r['section_title'] ?? '') . ' ' . $text, 'UTF-8');
                $locHits = 0;
                foreach ($expandedLocations as $loc) {
                    if (\App\Services\RAG\ChunkEntityExtractor::containsWholePhrase($hayLow, $loc)) {
                        $locHits++;
                    }
                }
                if ($locHits === 0) {
                    continue;
                }
                // Strongly boost table/project rows containing the requested location over generic Contact/Office mentions
                $hasProjectSignals = (str_contains($hayLow, '| project |') || str_contains($hayLow, 'bhk') || str_contains($hayLow, 'plot') || str_contains($hayLow, 'land') || str_contains($hayLow, 'project'));
                $constrainedLex = min(0.96, 0.58 + (0.14 * min(2, $locHits)) + ($hasProjectSignals ? 0.14 : 0.0));
                if (!isset($merged[$key])) {
                    $merged[$key] = [
                        'document_id' => $docId,
                        'chunk_id' => $chunkId,
                        'vector_score' => 0.0,
                        'lexical_score' => $constrainedLex,
                        'text' => $text,
                        'title' => (string) ($r['document_title'] ?: $docTitles[$docId]),
                        'page_number' => isset($r['page_number']) ? (int) $r['page_number'] : null,
                        'section' => isset($r['section_title']) ? (string) $r['section_title'] : null,
                    ];
                } else {
                    $merged[$key]['lexical_score'] = max($merged[$key]['lexical_score'], $constrainedLex);
                }
            }
        } catch (\Throwable $e) {
            // Ignore
        }
    }

    /**
     * Fast Rule + Metadata Reasoning Step (< 1ms on clear hits/misses; corrected re-query on mismatch;
     * optional lightweight LLM verification only when ambiguous boundary cases remain).
     *
     * @return array<int, array<string, mixed>>
     */
    private function validateAndEnforceConstraints(
        \PDO $pdo,
        int $botId,
        ?int $organizationId,
        array $docTitles,
        array $documents,
        array $constraints,
        string $rawQuestion
    ): array {
        if (empty($constraints['has_hard_location']) || empty($constraints['expanded_locations'])) {
            $this->lastMeta['validation_decision'] = 'unconstrained_pass';
            return $documents;
        }

        $allowedLocs = $constraints['expanded_locations'];
        $matchesLocation = static function (array $doc) use ($allowedLocs): bool {
            $hay = mb_strtolower(($doc['title'] ?? '') . ' ' . ($doc['section'] ?? '') . ' ' . ($doc['text'] ?? ''), 'UTF-8');
            foreach ($allowedLocs as $loc) {
                if (\App\Services\RAG\ChunkEntityExtractor::containsWholePhrase($hay, $loc)) {
                    return true;
                }
            }
            return false;
        };

        $valid = [];
        $projectRichValid = [];
        $hadMismatch = false;
        $asksContact = (bool) preg_match('/\b(office|address|contact|phone|email|headquarter|support)\b/i', $rawQuestion);
        foreach ($documents as $d) {
            if ($matchesLocation($d)) {
                $hayLow = mb_strtolower((string) ($d['text'] ?? ''), 'UTF-8');
                $secLow = mb_strtolower((string) ($d['section'] ?? ''), 'UTF-8');
                $isProjectRich = str_contains($hayLow, '| project |') || str_contains($hayLow, 'land') || str_contains($hayLow, 'bhk') || str_contains($hayLow, 'e.g.');
                $isBoilerplateOnly = !$asksContact && (
                    str_contains($secLow, 'contact')
                    || str_starts_with(trim($hayLow), '# catseye realtors – knowledge base')
                    || str_contains($hayLow, 'the following knowledge base is organized into topics')
                );
                if ($isProjectRich && !$isBoilerplateOnly) {
                    $d['score'] = min(1.0, round((float) ($d['score'] ?? 0.5) + 0.16, 6));
                    $projectRichValid[] = $d;
                } elseif ($isBoilerplateOnly) {
                    $d['score'] = round((float) ($d['score'] ?? 0.5) * 0.55, 6);
                }
                $valid[] = $d;
            } else {
                $hadMismatch = true;
            }
        }

        // When project/listing rows exist for the requested location, drop contact/intro boilerplate chunks
        // so unrelated head-office cities (e.g. Noida address) never pollute Uttarakhand/Pune/Gurugram answers
        if (!empty($projectRichValid)) {
            $valid = $projectRichValid;
        }

        if (!empty($valid)) {
            usort($valid, static fn($a, $b) => $b['score'] <=> $a['score']);
            $this->lastMeta['validation_decision'] = $hadMismatch ? 'filtered_mismatch' : 'validated_exact';
            return $valid;
        }

        // Mismatch recovery: run 1 targeted corrected location lookup before declaring not found
        $recoveredMerged = [];
        $this->collectLocationConstrainedCandidates($pdo, $botId, $organizationId, $docTitles, $allowedLocs, $recoveredMerged);
        if (!empty($recoveredMerged)) {
            $recoveredDocs = [];
            foreach ($recoveredMerged as $item) {
                $recoveredDocs[] = [
                    'document_id' => $item['document_id'],
                    'chunk_id' => $item['chunk_id'],
                    'score' => round(max(0.70, (float) ($item['lexical_score'] ?? 0.70)), 6),
                    'text' => $item['text'],
                    'title' => $item['title'],
                    'page_number' => $item['page_number'] ?? null,
                    'section' => $item['section'] ?? null,
                ];
            }
            usort($recoveredDocs, static fn($a, $b) => $b['score'] <=> $a['score']);
            $this->lastMeta['validation_decision'] = 'corrected_requery';
            return $recoveredDocs;
        }

        // Optional lightweight LLM verification ONLY if enabled and high-vector ambiguous candidates existed
        if (
            !empty($documents)
            && ((float) ($documents[0]['score'] ?? 0.0)) >= 0.72
            && \App\Services\SystemSettingsService::getBoolean('rag_ambiguous_llm_verify', false)
        ) {
            if ($this->verifyLocationViaLightweightLlm($rawQuestion, $constraints['locations'], $documents[0]['text'] ?? '')) {
                $this->lastMeta['validation_decision'] = 'llm_verified_ambiguous';
                return [$documents[0]];
            }
        }

        $this->lastMeta['validation_decision'] = 'location_not_found';
        return [];
    }

    /**
     * When a location-constrained query hits a multi-city table or multi-city bullet list,
     * filter rows/bullets down to table headers + matching location entries so wrong-city rows
     * (like Noida or Greater Noida prices) cannot distract or hallucinate into generation.
     *
     * @param array<int, string> $allowedLocations
     */
    private function pruneMultiLocationChunk(string $text, array $allowedLocations): string
    {
        if (empty($allowedLocations)) {
            return $text;
        }

        $matchesAllowed = static function (string $segment) use ($allowedLocations): bool {
            $low = mb_strtolower($segment, 'UTF-8');
            foreach ($allowedLocations as $loc) {
                if (\App\Services\RAG\ChunkEntityExtractor::containsWholePhrase($low, $loc)) {
                    return true;
                }
            }
            return false;
        };

        $lines = preg_split("/\r\n|\n|\r/", trim($text)) ?: [];
        // Case A: Markdown pipe table -> keep header/separator + ONLY rows matching the requested location
        $tableHeaderLines = [];
        $isTableChunk = false;
        foreach ($lines as $idx => $line) {
            $t = trim($line);
            if ($idx <= 2 && str_starts_with($t, '|')) {
                $isTableChunk = true;
            }
        }
        if ($isTableChunk) {
            $outLines = [];
            $headers = [];
            $keptRows = [];
            $sawSeparator = false;
            foreach ($lines as $line) {
                $t = trim($line);
                if (str_starts_with($t, '[Section:') || str_starts_with($t, '#')) {
                    $outLines[] = $t;
                    continue;
                }
                if (str_starts_with($t, '|')) {
                    if (!$sawSeparator && preg_match('/^\|\s*[-:|\s]+\|$/', $t)) {
                        $sawSeparator = true;
                        continue;
                    }
                    $cells = array_values(array_map('trim', explode('|', trim($t, "| \t"))));
                    if (!$sawSeparator) {
                        $headers = $cells;
                        continue;
                    }
                    if ($matchesAllowed($t)) {
                        $pairs = [];
                        foreach ($cells as $cIdx => $val) {
                            $colName = $headers[$cIdx] ?? '';
                            if ($val === '') {
                                continue;
                            }
                            $pairs[] = $colName !== '' ? "{$colName}: {$val}" : $val;
                        }
                        if (!empty($pairs)) {
                            $keptRows[] = '- ' . implode(' | ', $pairs);
                        }
                    }
                    continue;
                }
            }
            if (!empty($keptRows)) {
                return implode("\n", array_merge($outLines, $keptRows));
            }
        }

        // Case B: Inline or line-based multi-city bullet list (e.g. "- *Dholera... - *Lansdowne..." or "- **Residential...")
        $splitText = (string) preg_replace('/\.\s+(?=-\s+\*{1,2}[A-Z])/', ".\n", trim($text));
        $splitLines = preg_split("/\r\n|\n|\r/", $splitText) ?: [];
        if (count($splitLines) > 1) {
            $kept = [];
            foreach ($splitLines as $ln) {
                $t = trim($ln);
                if ($t === '') {
                    continue;
                }
                if (str_starts_with($t, '[Section:') || str_starts_with($t, '#') || str_starts_with($t, '**Notable') || $matchesAllowed($t)) {
                    $kept[] = $t;
                }
            }
            if (!empty($kept)) {
                return implode("\n", $kept);
            }
        }

        return $text;
    }

    private function verifyLocationViaLightweightLlm(string $question, array $locations, string $chunkSnippet): bool
    {
        try {
            $model = \App\Services\SystemSettingsService::get('default_llm_model', 'qwen3:0.6b');
            $locsStr = implode(', ', $locations);
            $prompt = "Does the following excerpt actually mention or contain a listing/fact for location [{$locsStr}] requested in question \"{$question}\"? Reply strictly YES or NO.\nExcerpt: " . mb_substr($chunkSnippet, 0, 500);
            $ch = curl_init('http://ollama:11434/api/chat');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode([
                    'model' => $model,
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                    'stream' => false,
                    'think' => false,
                    'keep_alive' => -1,
                    'options' => ['temperature' => 0.0, 'num_predict' => 8],
                ]),
                CURLOPT_TIMEOUT => 15,
            ]);
            $res = json_decode((string) curl_exec($ch), true);
            curl_close($ch);
            $ans = strtoupper(trim((string) ($res['message']['content'] ?? 'NO')));
            return str_starts_with($ans, 'YES');
        } catch (\Throwable $e) {
            return false;
        }
    }
}
