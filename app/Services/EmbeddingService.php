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
            'input' => $text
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
