<?php

require_once __DIR__ . '/EmbeddingService.php';
require_once __DIR__ . '/QdrantService.php';

class RAGService
{
    private EmbeddingService $embeddingService;
    private QdrantService $qdrantService;

    public function __construct()
    {
        $this->embeddingService = new EmbeddingService();
        $this->qdrantService = new QdrantService();
    }

    /**
     * Retrieve relevant knowledge for a question.
     */
    public function retrieve(
        string $question,
        int $botId,
        int $limit = 3
    ): array {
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
            $limit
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
        float $minScore = 0.45,
        int $maxChars = 1400
    ): string {
        $contextParts = [];
        $currentChars = 0;

        foreach ($documents as $document) {
            if ($document['score'] < $minScore) {
                continue;
            }

            $text = trim($document['text']);
            if ($text === '') {
                continue;
            }

            if ($currentChars + strlen($text) > $maxChars) {
                $remaining = $maxChars - $currentChars;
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
    public function getSources(array $documents, float $minScore = 0.45): array
    {
        $sources = [];
        foreach ($documents as $doc) {
            if ($doc['score'] >= $minScore) {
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
        int $limit = 3,
        float $minScore = 0.45
    ): string {
        $documents = $this->retrieve(
            $question,
            $botId,
            $limit
        );

        return $this->buildContext(
            $documents,
            $minScore
        );
    }
}
