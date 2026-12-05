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

    public function __construct()
    {
        $this->embeddingService = new EmbeddingService();
        $this->qdrantService = new QdrantService();
        $this->defaultLimit = \App\Services\SystemSettingsService::getInteger('rag_top_k', 4);
        $this->defaultMinScore = \App\Services\SystemSettingsService::getFloat('vector_similarity_threshold', 0.45);
        $this->defaultMaxChars = \App\Services\SystemSettingsService::getInteger('rag_max_context_chars', 1400);
        $this->hybridEnabled = \App\Services\SystemSettingsService::getBoolean('rag_hybrid_enabled', true);
        $this->cacheTtlSeconds = \App\Services\SystemSettingsService::getInteger('rag_cache_ttl_seconds', 60);
    }

    /**
     * Retrieve relevant KB chunks using hybrid semantic + lexical search,
     * conversation-aware follow-up expansion, and strict tenant isolation.
     *
     * @param array<int, array{role:string, content:string}> $conversationHistory
     * @return array<int, array{document_id:int, chunk_id:int, score:float, text:string, title:string}>
     */
    public function retrieve(
        string $question,
        int $botId,
        ?int $limit = null,
        ?int $organizationId = null,
        array $conversationHistory = []
    ): array {
        $question = trim($question);

        if ($question === '' || $botId <= 0) {
            return [];
        }

        $effectiveLimit = $limit !== null && $limit > 0 ? $limit : $this->defaultLimit;
        $retrievalQuery = $this->contextualizeFollowUpQuery($question, $conversationHistory);

        $pdo = \App\Database\Database::getConnection();

        // Fetch active/indexed documents for this bot (and org when supplied) to enforce strict isolation
        if ($organizationId !== null && $organizationId > 0) {
            $docStmt = $pdo->prepare(
                'SELECT d.id, d.name, d.updated_at
                 FROM documents d
                 INNER JOIN bots b ON b.id = d.bot_id
                 WHERE d.bot_id = ? AND b.organization_id = ? AND d.status IN ("INDEXED", "ready")'
            );
            $docStmt->execute([$botId, $organizationId]);
        } else {
            $docStmt = $pdo->prepare(
                'SELECT id, name, updated_at
                 FROM documents
                 WHERE bot_id = ? AND status IN ("INDEXED", "ready")'
            );
            $docStmt->execute([$botId]);
        }

        $docRows = $docStmt->fetchAll(\PDO::FETCH_ASSOC);
        if (empty($docRows)) {
            return [];
        }

        $docTitles = [];
        $kbVersionParts = [];
        foreach ($docRows as $row) {
            $docId = (int) $row['id'];
            $docTitles[$docId] = (string) ($row['name'] ?: 'Knowledge Document');
            $kbVersionParts[] = $docId . ':' . ($row['updated_at'] ?? '');
        }
        $kbSignature = md5(implode('|', $kbVersionParts));

        // Short-TTL retrieval cache (invalidated automatically when any doc updates/uploads/deletes)
        $cacheFile = null;
        if ($this->cacheTtlSeconds > 0) {
            $cacheDir = __DIR__ . '/../../storage/cache/rag';
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }
            $cacheKey = hash('sha256', implode(':', [
                $botId,
                (int) ($organizationId ?? 0),
                $effectiveLimit,
                $kbSignature,
                mb_strtolower($retrievalQuery, 'UTF-8'),
            ]));
            $cacheFile = $cacheDir . '/' . $cacheKey . '.json';
            if (is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) <= $this->cacheTtlSeconds) {
                $rawCache = @file_get_contents($cacheFile);
                if ($rawCache !== false) {
                    $cached = json_decode($rawCache, true);
                    if (is_array($cached)) {
                        return $cached;
                    }
                }
            }
        }

        $candidateLimit = max($effectiveLimit * 2, 6);
        $merged = [];

        // 1. Semantic vector search via Qdrant
        $queryVector = $this->embeddingService->embed($retrievalQuery);
        $rawResults = $this->qdrantService->search(
            $queryVector,
            $botId,
            $candidateLimit,
            $organizationId
        );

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
                $merged[$key] = [
                    'document_id' => $docId,
                    'chunk_id' => $chunkId,
                    'vector_score' => (float) ($point['score'] ?? 0.0),
                    'lexical_score' => 0.0,
                    'text' => $text,
                    'title' => (string) ($payload['document_title'] ?? $docTitles[$docId]),
                ];
            }
        }

        // 2. Hybrid lexical FULLTEXT search on document_chunks (when enabled)
        if ($this->hybridEnabled) {
            try {
                if ($organizationId !== null && $organizationId > 0) {
                    $ftStmt = $pdo->prepare(
                        'SELECT document_id, chunk_index, document_title, chunk_text,
                                MATCH(chunk_text, document_title) AGAINST (? IN NATURAL LANGUAGE MODE) AS ft_score
                         FROM document_chunks
                         WHERE bot_id = ? AND organization_id = ?
                           AND MATCH(chunk_text, document_title) AGAINST (? IN NATURAL LANGUAGE MODE)
                         ORDER BY ft_score DESC
                         LIMIT ' . (int) $candidateLimit
                    );
                    $ftStmt->execute([$retrievalQuery, $botId, $organizationId, $retrievalQuery]);
                } else {
                    $ftStmt = $pdo->prepare(
                        'SELECT document_id, chunk_index, document_title, chunk_text,
                                MATCH(chunk_text, document_title) AGAINST (? IN NATURAL LANGUAGE MODE) AS ft_score
                         FROM document_chunks
                         WHERE bot_id = ?
                           AND MATCH(chunk_text, document_title) AGAINST (? IN NATURAL LANGUAGE MODE)
                         ORDER BY ft_score DESC
                         LIMIT ' . (int) $candidateLimit
                    );
                    $ftStmt->execute([$retrievalQuery, $botId, $retrievalQuery]);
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
                        ];
                    }
                }
            } catch (\Throwable $e) {
                // Gracefully degrade to vector + in-memory keyword scoring if FULLTEXT fails
            }
        }

        // 3. Exact keyword & numeric coverage reranking across all candidates
        $queryTokens = $this->extractKeywords($retrievalQuery);
        $documents = [];
        foreach ($merged as $item) {
            $tokenScore = $this->computeKeywordOverlap($queryTokens, $item['title'] . ' ' . $item['text']);
            $lex = max($item['lexical_score'], $tokenScore);
            $vec = $item['vector_score'];

            if ($vec > 0.0 && $lex > 0.0) {
                $finalScore = min(1.0, max($vec, (0.72 * $vec) + (0.28 * $lex) + (0.06 * $tokenScore)));
            } elseif ($vec > 0.0) {
                $finalScore = $vec;
            } else {
                // Lexical-only match: promote above threshold only when keyword overlap is strong
                $finalScore = $lex > 0.25 ? min(0.88, 0.42 + (0.45 * $lex)) : ($lex * 0.6);
            }

            $documents[] = [
                'document_id' => $item['document_id'],
                'chunk_id' => $item['chunk_id'],
                'score' => round($finalScore, 6),
                'text' => $item['text'],
                'title' => $item['title'],
            ];
        }

        usort($documents, static function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        $documents = array_slice($documents, 0, $effectiveLimit);

        if ($cacheFile !== null) {
            @file_put_contents($cacheFile, json_encode($documents));
        }

        return $documents;
    }

    /**
     * Build formatted context string with source titles for the LLM prompt.
     */
    public function buildContext(array $documents, ?float $minScore = null, ?int $maxChars = null): string
    {
        $effectiveMinScore = $minScore !== null ? $minScore : $this->defaultMinScore;
        $effectiveMaxChars = $maxChars !== null && $maxChars > 0 ? $maxChars : $this->defaultMaxChars;

        $contextParts = [];
        $currentChars = 0;

        foreach ($documents as $document) {
            if (($document['score'] ?? 0.0) < $effectiveMinScore) {
                continue;
            }

            $text = trim((string) ($document['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $title = trim((string) ($document['title'] ?? 'Knowledge Document'));
            $entry = "[Source: {$title}]\n{$text}";
            $entryLen = strlen($entry);

            if ($currentChars + $entryLen > $effectiveMaxChars) {
                $remaining = $effectiveMaxChars - $currentChars;
                if ($remaining > 140) {
                    $contextParts[] = substr($entry, 0, $remaining) . '...';
                }
                break;
            }

            $contextParts[] = $entry;
            $currentChars += $entryLen;
        }

        return implode("\n\n---\n\n", $contextParts);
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

            $sources[] = [
                'document_id' => $document['document_id'],
                'chunk_id' => $document['chunk_id'],
                'score' => round((float) $document['score'], 4),
                'title' => $document['title'] ?? 'Knowledge Document',
            ];
        }

        return $sources;
    }

    /**
     * Expand short or pronoun-based follow-up questions with the previous user turn.
     *
     * @param array<int, array{role:string, content:string}> $history
     */
    private function contextualizeFollowUpQuery(string $question, array $history): string
    {
        if (empty($history)) {
            return $question;
        }

        $wordCount = count(preg_split('/\s+/', trim($question)) ?: []);
        $hasReference = (bool) preg_match('/\b(it|its|they|their|them|that|this|those|these|same|above|more|details?|explain|pricing|cost|sla)\b/i', $question);

        if ($wordCount > 8 && !$hasReference) {
            return $question;
        }

        // Find the most recent prior user message (skipping the current question if already saved)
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
     * Extract meaningful lowercase keywords & numbers from a query.
     *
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

    /**
     * Compute fraction of query keywords present in candidate text.
     *
     * @param array<int, string> $keywords
     */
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
