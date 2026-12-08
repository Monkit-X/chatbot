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

                $reqId = \App\Services\AIUsageTracker::generateRequestId();
                $t0 = microtime(true);
                $estTokens = max(1, (int) ceil(array_sum(array_map(static fn($t) => mb_strlen($t, 'UTF-8'), $batchTexts)) / 4));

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
                    \App\Services\AIUsageTracker::record([
                        'request_id' => $reqId,
                        'provider' => 'ollama',
                        'model' => $this->model,
                        'model_type' => 'embedding',
                        'request_source' => \App\Services\AIUsageTracker::getContext()['request_source'] ?? 'doc_embed',
                        'prompt_tokens' => $estTokens,
                        'completion_tokens' => 0,
                        'tokens_estimated' => 1,
                        'response_time_ms' => (int) round((microtime(true) - $t0) * 1000),
                        'status' => 'failed',
                        'error_category' => \App\Services\AIUsageTracker::classifyError($error, 0),
                    ]);
                    throw new Exception('Batch embedding request failed: ' . $error);
                }
                $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($statusCode < 200 || $statusCode >= 300) {
                    \App\Services\AIUsageTracker::record([
                        'request_id' => $reqId,
                        'provider' => 'ollama',
                        'model' => $this->model,
                        'model_type' => 'embedding',
                        'request_source' => \App\Services\AIUsageTracker::getContext()['request_source'] ?? 'doc_embed',
                        'prompt_tokens' => $estTokens,
                        'completion_tokens' => 0,
                        'tokens_estimated' => 1,
                        'response_time_ms' => (int) round((microtime(true) - $t0) * 1000),
                        'status' => 'failed',
                        'error_category' => \App\Services\AIUsageTracker::classifyError('HTTP ' . $statusCode, (int) $statusCode),
                    ]);
                    throw new Exception("Batch embedding API error ({$statusCode}): {$response}");
                }

                $data = json_decode($response, true);
                if (!isset($data['embeddings']) || !is_array($data['embeddings']) || count($data['embeddings']) !== count($batchTexts)) {
                    \App\Services\AIUsageTracker::record([
                        'request_id' => $reqId,
                        'provider' => 'ollama',
                        'model' => $this->model,
                        'model_type' => 'embedding',
                        'request_source' => \App\Services\AIUsageTracker::getContext()['request_source'] ?? 'doc_embed',
                        'prompt_tokens' => $estTokens,
                        'completion_tokens' => 0,
                        'tokens_estimated' => 1,
                        'response_time_ms' => (int) round((microtime(true) - $t0) * 1000),
                        'status' => 'failed',
                        'error_category' => 'invalid_response',
                    ]);
                    throw new Exception('Invalid batch embedding response from Ollama.');
                }

                $hasExact = isset($data['prompt_eval_count']) && is_numeric($data['prompt_eval_count']);
                $wallMs = (int) round((microtime(true) - $t0) * 1000);
                $latMs = isset($data['total_duration']) && is_numeric($data['total_duration'])
                    ? max(1, (int) round(((float) $data['total_duration']) / 1000000))
                    : $wallMs;
                \App\Services\AIUsageTracker::record([
                    'request_id' => $reqId,
                    'provider' => 'ollama',
                    'model' => (string) ($data['model'] ?? $this->model),
                    'model_type' => 'embedding',
                    'request_source' => \App\Services\AIUsageTracker::getContext()['request_source'] ?? 'doc_embed',
                    'prompt_tokens' => $hasExact ? (int) $data['prompt_eval_count'] : $estTokens,
                    'completion_tokens' => 0,
                    'tokens_estimated' => $hasExact ? 0 : 1,
                    'response_time_ms' => $latMs > 0 ? $latMs : $wallMs,
                    'status' => 'success',
                ]);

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
     *
     * @param array<string, mixed> $usageContext
     */
    public function embed(string $text, array $usageContext = []): array
    {
        $text = trim($text);

        if ($text === '') {
            throw new InvalidArgumentException(
                'Cannot generate embedding for empty text.'
            );
        }

        // Fast cache lookup (Redis L1/L2 -> local file fallback)
        $cacheKey = hash('sha256', $this->model . ':' . mb_strtolower($text, 'UTF-8'));
        $redisEmbKey = 'monkitx:emb:' . $cacheKey;
        if (\App\Services\RedisService::isConfigured()) {
            $rawRedisVec = \App\Services\RedisService::get($redisEmbKey);
            if ($rawRedisVec !== null && $rawRedisVec !== '') {
                $cached = json_decode($rawRedisVec, true);
                if (is_array($cached) && count($cached) === 768) {
                    return $cached;
                }
            }
        }

        $cacheFile = $this->cacheDir . '/' . $cacheKey . '.json';

        if (is_file($cacheFile)) {
            $cachedContent = @file_get_contents($cacheFile);
            if ($cachedContent !== false && $cachedContent !== '') {
                $cached = json_decode($cachedContent, true);
                if (is_array($cached) && count($cached) === 768) {
                    if (\App\Services\RedisService::isConfigured()) {
                        \App\Services\RedisService::setex($redisEmbKey, 86400, $cachedContent);
                    }
                    return $cached;
                }
            }
        }

        $payload = [
            'model' => $this->model,
            'input' => $text,
            'keep_alive' => '30m'
        ];

        $reqId = \App\Services\AIUsageTracker::generateRequestId();
        $t0 = microtime(true);
        $estTokens = \App\Services\AIUsageTracker::estimateTokens($text);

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
            \App\Services\AIUsageTracker::record([
                'request_id' => $reqId,
                'provider' => 'ollama',
                'model' => $this->model,
                'model_type' => 'embedding',
                'request_source' => \App\Services\AIUsageTracker::getContext()['request_source'] ?? 'rag_embed',
                'prompt_tokens' => $estTokens,
                'completion_tokens' => 0,
                'tokens_estimated' => 1,
                'response_time_ms' => (int) round((microtime(true) - $t0) * 1000),
                'status' => 'failed',
                'error_category' => \App\Services\AIUsageTracker::classifyError($error, 0),
            ]);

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
            \App\Services\AIUsageTracker::record([
                'request_id' => $reqId,
                'provider' => 'ollama',
                'model' => $this->model,
                'model_type' => 'embedding',
                'request_source' => \App\Services\AIUsageTracker::getContext()['request_source'] ?? 'rag_embed',
                'prompt_tokens' => $estTokens,
                'completion_tokens' => 0,
                'tokens_estimated' => 1,
                'response_time_ms' => (int) round((microtime(true) - $t0) * 1000),
                'status' => 'failed',
                'error_category' => \App\Services\AIUsageTracker::classifyError('HTTP ' . $statusCode, (int) $statusCode),
            ]);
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
            \App\Services\AIUsageTracker::record([
                'request_id' => $reqId,
                'provider' => 'ollama',
                'model' => $this->model,
                'model_type' => 'embedding',
                'request_source' => \App\Services\AIUsageTracker::getContext()['request_source'] ?? 'rag_embed',
                'prompt_tokens' => $estTokens,
                'completion_tokens' => 0,
                'tokens_estimated' => 1,
                'response_time_ms' => (int) round((microtime(true) - $t0) * 1000),
                'status' => 'failed',
                'error_category' => 'invalid_response',
            ]);
            throw new Exception(
                'Invalid embedding response from Ollama.'
            );
        }

        $hasExact = isset($data['prompt_eval_count']) && is_numeric($data['prompt_eval_count']);
        $wallMs = (int) round((microtime(true) - $t0) * 1000);
        $latMs = isset($data['total_duration']) && is_numeric($data['total_duration'])
            ? max(1, (int) round(((float) $data['total_duration']) / 1000000))
            : $wallMs;
        \App\Services\AIUsageTracker::record(array_merge($usageContext, [
            'request_id' => $reqId,
            'provider' => 'ollama',
            'model' => (string) ($data['model'] ?? $this->model),
            'model_type' => 'embedding',
            'request_source' => $usageContext['request_source'] ?? (\App\Services\AIUsageTracker::getContext()['request_source'] ?? 'rag_embed'),
            'prompt_tokens' => $hasExact ? (int) $data['prompt_eval_count'] : $estTokens,
            'completion_tokens' => 0,
            'tokens_estimated' => $hasExact ? 0 : 1,
            'response_time_ms' => $latMs > 0 ? $latMs : $wallMs,
            'status' => 'success',
        ]));

        $vector = $data['embeddings'][0];

        // Cache vector for future queries
        if (count($vector) === 768) {
            $encodedVec = json_encode($vector);
            if ($encodedVec !== false) {
                if (\App\Services\RedisService::isConfigured()) {
                    \App\Services\RedisService::setex($redisEmbKey, 86400, $encodedVec);
                }
                @file_put_contents($cacheFile, $encodedVec);
            }
        }

        return $vector;
    }
}
