<?php

require_once __DIR__ . '/EmbeddingService.php';
require_once __DIR__ . '/QdrantService.php';

class RAGService
{
    private EmbeddingService $embeddingService;
    private QdrantService $qdrantService;
    private int $defaultLimit;
    private float $defaultMinScore;
    private int $defaultMaxChars;

    public function __construct()
    {
        $this->embeddingService = new EmbeddingService();
        $this->qdrantService = new QdrantService();
        $this->defaultLimit = \App\Services\SystemSettingsService::getInteger('rag_top_k', 3);
        $this->defaultMinScore = \App\Services\SystemSettingsService::getFloat('vector_similarity_threshold', 0.45);
        $this->defaultMaxChars = \App\Services\SystemSettingsService::getInteger('rag_max_context_chars', 1400);
    }

    /**
     * Effective RAG configuration parameters resolved from central settings.
     *
     * @return array{top_k:int, min_score:float, max_chars:int}
     */
    public function getEffectiveConfig(): array
    {
        return [
            'top_k' => $this->defaultLimit,
            'min_score' => $this->defaultMinScore,
            'max_chars' => $this->defaultMaxChars,
        ];
    }

    /**
     * Retrieve relevant knowledge for a question.
     */
    public function retrieve(
        string $question,
        int $botId,
        ?int $limit = null
    ): array {
        $effectiveLimit = $limit !== null ? max(1, min(20, $limit)) : $this->defaultLimit;
        $question = trim($question);

        if ($question === '' || strlen($question) < 3) {
            return [];
        }

        if ($botId <= 0) {
            throw new InvalidArgumentException(
                'Invalid bot ID.'
            );
        }

        /*
         * Convert the user question into
         * a semantic embedding (cached for speed).
         */
        $vector = $this->embeddingService->embed($question);

        /*
         * Search only this bot's knowledge.
         */
        $result = $this->qdrantService->search(
            $vector,
            $botId,
            $effectiveLimit
        );

        /*
         * Qdrant query response contains
         * matching points inside result.points.
         */
        $points = $result['result']['points'] ?? [];
        $documents = [];

        foreach ($points as $point) {
            $payload = $point['payload'] ?? [];

            if (!isset($payload['text'])) {
                continue;
            }

            $documents[] = [
                'score' => (float) ($point['score'] ?? 0),
                'bot_id' => (int) ($payload['bot_id'] ?? 0),
                'document_id' => (int) ($payload['document_id'] ?? 0),
                'chunk_id' => (int) ($payload['chunk_id'] ?? 0),
                'title' => (string) ($payload['title'] ?? $payload['filename'] ?? ''),
                'text' => (string) $payload['text']
            ];
        }

        return $documents;
    }

    /**
     * Build a context string from retrieved documents with character budget.
     */
    public function buildContext(
        array $documents,
        ?float $minScore = null,
        ?int $maxChars = null
    ): string {
        $effectiveMinScore = $minScore !== null ? max(0.0, min(1.0, $minScore)) : $this->defaultMinScore;
        $effectiveMaxChars = $maxChars !== null ? max(200, min(12000, $maxChars)) : $this->defaultMaxChars;

        $contextParts = [];
        $currentChars = 0;

        foreach ($documents as $document) {
            if ($document['score'] < $effectiveMinScore) {
                continue;
            }

            $text = trim($document['text']);
            if ($text === '') {
                continue;
            }

            if ($currentChars + strlen($text) > $effectiveMaxChars) {
                $remaining = $effectiveMaxChars - $currentChars;
                if ($remaining > 100) {
                    $contextParts[] = substr($text, 0, $remaining) . '...';
                }
                break;
            }

            $contextParts[] = $text;
            $currentChars += strlen($text);
        }

        if (empty($contextParts)) {
            return '';
        }

        return implode("\n\n---\n\n", $contextParts);
    }

    /**
     * Extract structured sources for metadata.
     */
    public function getSources(array $documents, ?float $minScore = null): array
    {
        $effectiveMinScore = $minScore !== null ? max(0.0, min(1.0, $minScore)) : $this->defaultMinScore;
        $sources = [];
        foreach ($documents as $doc) {
            if ($doc['score'] >= $effectiveMinScore) {
                $sources[] = [
                    'document_id' => $doc['document_id'],
                    'chunk_id' => $doc['chunk_id'],
                    'score' => round($doc['score'], 3),
                    'title' => $doc['title'] !== '' ? $doc['title'] : 'Document #' . $doc['document_id']
                ];
            }
        }
        return $sources;
    }

    /**
     * Retrieve knowledge and directly return
     * the formatted context.
     */
    public function getContext(
        string $question,
        int $botId,
        ?int $limit = null,
        ?float $minScore = null,
        ?int $maxChars = null
    ): string {
        $documents = $this->retrieve(
            $question,
            $botId,
            $limit
        );

        return $this->buildContext(
            $documents,
            $minScore,
            $maxChars
        );
    }
}
