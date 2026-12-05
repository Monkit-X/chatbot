<?php

class EmbeddingService
{
    private string $baseUrl;
    private string $model = 'nomic-embed-text';
    private int $dimension = 768;
    private string $cacheDir;

    public function __construct(?string $host = null, ?int $port = null)
    {
        $h = $host ?? \App\Config\Config::get('OLLAMA_HOST', 'ollama');
        $p = $port ?? \App\Config\Config::getInt('OLLAMA_PORT', 11434);
        $this->baseUrl = "http://{$h}:{$p}";

        $configuredModel = \App\Services\SystemSettingsService::getString('default_embedding_model', 'nomic-embed-text');
        $normModel = preg_replace('/:latest$/', '', trim($configuredModel));
        $configuredDim = \App\Services\SystemSettingsService::getInteger('vector_dimension', 768);
        if ($normModel !== 'nomic-embed-text' || $configuredDim !== 768) {
            throw new \RuntimeException('Incompatible embedding configuration detected; Qdrant collection requires nomic-embed-text (768 dimensions).');
        }
        $this->model = $configuredModel;
        $this->dimension = $configuredDim;

        $this->cacheDir = __DIR__ . '/../../storage/cache/embeddings';
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0777, true);
        }
    }

    public function getDimension(): int
    {
        return $this->dimension;
    }

    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * Generate embeddings for multiple texts in a single Ollama /api/embed call.
     * Falls back to cached entries for any already-embedded chunks.
     *
     * @param array<int, string> $texts
     * @return array<int, array<int, float>>
     */
    public function embedBatch(array $texts): array
    {
        if (empty($texts)) {
            return [];
        }

        $results = [];
        $missingIndices = [];
        $missingTexts = [];

        foreach ($texts as $idx => $raw) {
            $text = trim((string) $raw);
            if ($text === '') {
                throw new InvalidArgumentException('Cannot generate embedding for empty text.');
            }
            $cacheKey = hash('sha256', $this->model . ':' . mb_strtolower($text, 'UTF-8'));
            $cacheFile = $this->cacheDir . '/' . $cacheKey . '.json';
            if (is_file($cacheFile)) {
                $cachedContent = @file_get_contents($cacheFile);
                if ($cachedContent !== false && $cachedContent !== '') {
                    $cached = json_decode($cachedContent, true);
                    if (is_array($cached) && count($cached) === $this->dimension) {
                        $results[$idx] = $cached;
                        continue;
                    }
                }
            }
            $missingIndices[] = $idx;
            $missingTexts[] = $text;
        }

        if (!empty($missingTexts)) {
            // Process in batches of up to 32 chunks per Ollama call
            $batches = array_chunk($missingTexts, 32);
            $indexBatches = array_chunk($missingIndices, 32);

            foreach ($batches as $bIdx => $batchTexts) {
                $payload = [
                    'model' => $this->model,
                    'input' => $batchTexts,
                    'keep_alive' => '30m',
                ];

                $ch = curl_init($this->baseUrl . '/api/embed');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode($payload),
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 120,
                ]);
                $response = curl_exec($ch);
                if ($response === false) {
                    $error = curl_error($ch);
                    curl_close($ch);
                    throw new Exception('Batch embedding request failed: ' . $error);
                }
                $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($statusCode < 200 || $statusCode >= 300) {
                    throw new Exception("Batch embedding API error ({$statusCode}): {$response}");
                }

                $data = json_decode($response, true);
                if (!isset($data['embeddings']) || !is_array($data['embeddings']) || count($data['embeddings']) !== count($batchTexts)) {
                    throw new Exception('Invalid batch embedding response from Ollama.');
                }

                foreach ($data['embeddings'] as $pos => $vec) {
                    $origIdx = $indexBatches[$bIdx][$pos];
                    if (!is_array($vec) || count($vec) !== $this->dimension) {
                        throw new Exception('Invalid embedding dimension returned in batch.');
                    }
                    $results[$origIdx] = $vec;
                    $cacheKey = hash('sha256', $this->model . ':' . mb_strtolower($batchTexts[$pos], 'UTF-8'));
                    @file_put_contents($this->cacheDir . '/' . $cacheKey . '.json', json_encode($vec));
                }
            }
        }

        ksort($results);
        return array_values($results);
    }

    /**
     * Generate an embedding for a single text (with persistent caching).
     */
    public function embed(string $text): array
    {
        $text = trim($text);

        if ($text === '') {
            throw new InvalidArgumentException(
                'Cannot generate embedding for empty text.'
            );
        }

        // Fast cache lookup
        $cacheKey = hash('sha256', $this->model . ':' . mb_strtolower($text, 'UTF-8'));
        $cacheFile = $this->cacheDir . '/' . $cacheKey . '.json';

        if (is_file($cacheFile)) {
            $cachedContent = @file_get_contents($cacheFile);
            if ($cachedContent !== false && $cachedContent !== '') {
                $cached = json_decode($cachedContent, true);
                if (is_array($cached) && count($cached) === 768) {
                    return $cached;
                }
            }
        }

        $payload = [
            'model' => $this->model,
            'input' => $text,
            'keep_alive' => '30m'
        ];

        $ch = curl_init(
            $this->baseUrl . '/api/embed'
        );

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json'
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120
        ]);

        $response = curl_exec($ch);

        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);

            throw new Exception(
                'Embedding request failed: ' . $error
            );
        }

        $statusCode = curl_getinfo(
            $ch,
            CURLINFO_HTTP_CODE
        );

        curl_close($ch);

        if ($statusCode !== 200) {
            throw new Exception(
                'Ollama embedding returned HTTP ' .
                $statusCode
            );
        }

        $data = json_decode(
            $response,
            true
        );

        if (
            !isset($data['embeddings'][0]) ||
            !is_array($data['embeddings'][0])
        ) {
            throw new Exception(
                'Invalid embedding response from Ollama.'
            );
        }

        $vector = $data['embeddings'][0];

        // Cache vector for future queries
        if (count($vector) === 768) {
            @file_put_contents($cacheFile, json_encode($vector));
        }

        return $vector;
    }
}
