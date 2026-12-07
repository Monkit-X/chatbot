<?php

class OllamaService
{
    private string $baseUrl;
    private string $model;
    private float $temperature;
    private float $topP;
    private int $maxTokens;
    private int $contextWindow;
    private int $timeoutSeconds;

    public function __construct(?string $model = null, ?string $host = null, ?int $port = null)
    {
        $h = $host ?? \App\Config\Config::get('OLLAMA_HOST', 'ollama');
        $p = $port ?? \App\Config\Config::getInt('OLLAMA_PORT', 11434);
        $this->baseUrl = "http://{$h}:{$p}";
        $this->model = \App\Services\SystemSettingsService::resolveLlmModel($model);
        $this->temperature = \App\Services\SystemSettingsService::getFloat('llm_temperature', 0.4);
        $this->topP = \App\Services\SystemSettingsService::getFloat('llm_top_p', 0.9);
        $this->maxTokens = \App\Services\SystemSettingsService::getInteger('llm_max_tokens', 350);
        $this->contextWindow = \App\Services\SystemSettingsService::getInteger('llm_context_window', 2048);
        $this->timeoutSeconds = \App\Services\SystemSettingsService::getInteger('sse_timeout_seconds', 180);
    }

    public function setModel(string $model): void
    {
        if (trim($model) !== '') {
            $this->model = \App\Services\SystemSettingsService::resolveLlmModel(trim($model));
        }
    }

    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * Effective generation options resolved via central settings.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public function getEffectiveOptions(array $overrides = []): array
    {
        $temp = isset($overrides['temperature']) && is_numeric($overrides['temperature'])
            ? max(0.0, min(2.0, (float) $overrides['temperature']))
            : $this->temperature;
        $topP = isset($overrides['top_p']) && is_numeric($overrides['top_p'])
            ? max(0.05, min(1.0, (float) $overrides['top_p']))
            : $this->topP;
        $numPredict = isset($overrides['num_predict']) && is_numeric($overrides['num_predict'])
            ? max(32, min($this->maxTokens, (int) $overrides['num_predict']))
            : $this->maxTokens;
        $numCtx = isset($overrides['num_ctx']) && is_numeric($overrides['num_ctx'])
            ? max(512, min($this->contextWindow, (int) $overrides['num_ctx']))
            : $this->contextWindow;

        return [
            'num_predict' => $numPredict,
            'num_ctx' => $numCtx,
            'temperature' => $temp,
            'top_p' => $topP,
            'stop' => ["\nUser:", "User:"]
        ];
    }

    public function chat(
        array $messages,
        ?string $modelOverride = null,
        array $optionsOverride = [],
        array $usageContext = []
    ): string {
        $targetModel = $modelOverride !== null && trim($modelOverride) !== ''
            ? \App\Services\SystemSettingsService::resolveLlmModel($modelOverride)
            : $this->model;

        $payload = [
            'model' => $targetModel,
            'messages' => $messages,
            'stream' => false,
            'think' => false,
            'keep_alive' => -1,
            'options' => $this->getEffectiveOptions($optionsOverride),
        ];

        $requestId = trim((string) ($usageContext['request_id'] ?? '')) ?: \App\Services\AIUsageTracker::generateRequestId();
        $t0 = microtime(true);

        $ch = curl_init(
            $this->baseUrl . '/api/chat'
        );

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/x-ndjson'
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeoutSeconds
        ]);

        $response = curl_exec($ch);

        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            \App\Services\AIUsageTracker::record(array_merge($usageContext, [
                'request_id' => $requestId,
                'provider' => 'ollama',
                'model' => $targetModel,
                'model_type' => 'chat',
                'prompt_tokens' => $this->estimateMessagesTokens($messages),
                'completion_tokens' => 0,
                'tokens_estimated' => 1,
                'response_time_ms' => (int) round((microtime(true) - $t0) * 1000),
                'status' => 'failed',
                'error_category' => \App\Services\AIUsageTracker::classifyError($error, 0),
            ]));

            throw new Exception(
                'Ollama request failed: ' . $error
            );
        }

        $statusCode = curl_getinfo(
            $ch,
            CURLINFO_HTTP_CODE
        );

        curl_close($ch);

        if ($statusCode !== 200) {
            \App\Services\AIUsageTracker::record(array_merge($usageContext, [
                'request_id' => $requestId,
                'provider' => 'ollama',
                'model' => $targetModel,
                'model_type' => 'chat',
                'prompt_tokens' => $this->estimateMessagesTokens($messages),
                'completion_tokens' => 0,
                'tokens_estimated' => 1,
                'response_time_ms' => (int) round((microtime(true) - $t0) * 1000),
                'status' => 'failed',
                'error_category' => \App\Services\AIUsageTracker::classifyError('HTTP ' . $statusCode, (int) $statusCode),
            ]));
            throw new Exception(
                'Ollama returned HTTP ' . $statusCode
            );
        }

        $data = json_decode(
            $response,
            true
        );

        if (!isset($data['message']['content'])) {
            \App\Services\AIUsageTracker::record(array_merge($usageContext, [
                'request_id' => $requestId,
                'provider' => 'ollama',
                'model' => $targetModel,
                'model_type' => 'chat',
                'prompt_tokens' => $this->estimateMessagesTokens($messages),
                'completion_tokens' => 0,
                'tokens_estimated' => 1,
                'response_time_ms' => (int) round((microtime(true) - $t0) * 1000),
                'status' => 'failed',
                'error_category' => 'invalid_response',
            ]));
            throw new Exception(
                'Invalid Ollama response.'
            );
        }

        $reply = (string) $data['message']['content'];
        $hasExactPrompt = isset($data['prompt_eval_count']) && is_numeric($data['prompt_eval_count']);
        $hasExactComp = isset($data['eval_count']) && is_numeric($data['eval_count']);
        $promptTokens = $hasExactPrompt ? (int) $data['prompt_eval_count'] : $this->estimateMessagesTokens($messages);
        $completionTokens = $hasExactComp ? (int) $data['eval_count'] : \App\Services\AIUsageTracker::estimateTokens($reply);
        $wallMs = (int) round((microtime(true) - $t0) * 1000);
        $latencyMs = isset($data['total_duration']) && is_numeric($data['total_duration'])
            ? max(1, (int) round(((float) $data['total_duration']) / 1000000))
            : $wallMs;

        \App\Services\AIUsageTracker::record(array_merge($usageContext, [
            'request_id' => $requestId,
            'provider' => 'ollama',
            'model' => (string) ($data['model'] ?? $targetModel),
            'model_type' => 'chat',
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'tokens_estimated' => ($hasExactPrompt && $hasExactComp) ? 0 : 1,
            'response_time_ms' => $latencyMs > 0 ? $latencyMs : $wallMs,
            'status' => 'success',
        ]));

        return $reply;
    }

    public function streamChat(
        array $messages,
        callable $onToken,
        ?string $modelOverride = null,
        array $optionsOverride = [],
        array $usageContext = []
    ): void {
        $targetModel = $modelOverride !== null && trim($modelOverride) !== ''
            ? \App\Services\SystemSettingsService::resolveLlmModel($modelOverride)
            : $this->model;

        $payload = [
            'model' => $targetModel,
            'messages' => $messages,
            'stream' => true,
            'think' => false,
            'keep_alive' => -1,
            'options' => $this->getEffectiveOptions($optionsOverride),
        ];

        $requestId = trim((string) ($usageContext['request_id'] ?? '')) ?: \App\Services\AIUsageTracker::generateRequestId();
        $t0 = microtime(true);
        $streamedText = '';
        $exactPromptTokens = null;
        $exactCompletionTokens = null;
        $exactDurationMs = null;
        $reportedModel = $targetModel;

        $ch = curl_init(
            $this->baseUrl . '/api/chat'
        );

        /*
         * IMPORTANT:
         * cURL can split one NDJSON line across
         * multiple write callbacks.
         *
         * Therefore we keep a persistent buffer.
         */
        $buffer = '';

        $processNdjsonLine = function (string $line) use (
            $onToken,
            &$streamedText,
            &$exactPromptTokens,
            &$exactCompletionTokens,
            &$exactDurationMs,
            &$reportedModel
        ): void {
            $line = trim($line);
            if ($line === '') {
                return;
            }
            $data = json_decode($line, true);
            if (!is_array($data)) {
                return;
            }
            if (!empty($data['model']) && is_string($data['model'])) {
                $reportedModel = $data['model'];
            }
            if (isset($data['message']['content'])) {
                $token = (string) $data['message']['content'];
                if ($token !== '') {
                    $streamedText .= $token;
                    $onToken($token);
                }
            }
            if (!empty($data['done'])) {
                if (isset($data['prompt_eval_count']) && is_numeric($data['prompt_eval_count'])) {
                    $exactPromptTokens = (int) $data['prompt_eval_count'];
                }
                if (isset($data['eval_count']) && is_numeric($data['eval_count'])) {
                    $exactCompletionTokens = (int) $data['eval_count'];
                }
                if (isset($data['total_duration']) && is_numeric($data['total_duration'])) {
                    $exactDurationMs = max(1, (int) round(((float) $data['total_duration']) / 1000000));
                }
            }
        };

        curl_setopt_array($ch, [
            CURLOPT_POST => true,

            CURLOPT_POSTFIELDS => json_encode(
                $payload
            ),

            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/x-ndjson'
            ],

            CURLOPT_CONNECTTIMEOUT => 10,

            CURLOPT_TIMEOUT => $this->timeoutSeconds,

            CURLOPT_WRITEFUNCTION => function (
                $ch,
                $chunk
            ) use (
                &$buffer,
                $processNdjsonLine
            ) {

                $buffer .= $chunk;

                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 1);
                    $processNdjsonLine($line);
                }

                return strlen($chunk);
            }
        ]);

        $result = curl_exec($ch);

        if ($result === false) {
            $error = curl_error($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            \App\Services\AIUsageTracker::record(array_merge($usageContext, [
                'request_id' => $requestId,
                'provider' => 'ollama',
                'model' => $reportedModel,
                'model_type' => 'chat',
                'prompt_tokens' => $exactPromptTokens ?? $this->estimateMessagesTokens($messages),
                'completion_tokens' => $exactCompletionTokens ?? \App\Services\AIUsageTracker::estimateTokens($streamedText),
                'tokens_estimated' => ($exactPromptTokens !== null && $exactCompletionTokens !== null) ? 0 : 1,
                'response_time_ms' => (int) round((microtime(true) - $t0) * 1000),
                'status' => 'failed',
                'error_category' => \App\Services\AIUsageTracker::classifyError($error, $httpCode),
            ]));

            throw new Exception(
                'Ollama streaming failed: ' . $error
            );
        }

        /*
         * Process any final buffered line.
         */
        $buffer = trim($buffer);
        if ($buffer !== '') {
            $processNdjsonLine($buffer);
        }

        $statusCode = (int) curl_getinfo(
            $ch,
            CURLINFO_HTTP_CODE
        );

        curl_close($ch);

        $wallMs = (int) round((microtime(true) - $t0) * 1000);
        $hasExact = ($exactPromptTokens !== null && $exactCompletionTokens !== null);

        if ($statusCode !== 200) {
            \App\Services\AIUsageTracker::record(array_merge($usageContext, [
                'request_id' => $requestId,
                'provider' => 'ollama',
                'model' => $reportedModel,
                'model_type' => 'chat',
                'prompt_tokens' => $exactPromptTokens ?? $this->estimateMessagesTokens($messages),
                'completion_tokens' => $exactCompletionTokens ?? \App\Services\AIUsageTracker::estimateTokens($streamedText),
                'tokens_estimated' => $hasExact ? 0 : 1,
                'response_time_ms' => $exactDurationMs ?? $wallMs,
                'status' => 'failed',
                'error_category' => \App\Services\AIUsageTracker::classifyError('HTTP ' . $statusCode, $statusCode),
            ]));

            throw new Exception(
                'Ollama returned HTTP ' . $statusCode
            );
        }

        \App\Services\AIUsageTracker::record(array_merge($usageContext, [
            'request_id' => $requestId,
            'provider' => 'ollama',
            'model' => $reportedModel,
            'model_type' => 'chat',
            'prompt_tokens' => $exactPromptTokens ?? $this->estimateMessagesTokens($messages),
            'completion_tokens' => $exactCompletionTokens ?? \App\Services\AIUsageTracker::estimateTokens($streamedText),
            'tokens_estimated' => $hasExact ? 0 : 1,
            'response_time_ms' => $exactDurationMs ?? $wallMs,
            'status' => 'success',
        ]));
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     */
    private function estimateMessagesTokens(array $messages): int
    {
        $totalChars = 0;
        foreach ($messages as $m) {
            $totalChars += mb_strlen((string) ($m['content'] ?? ''), 'UTF-8');
        }
        return $totalChars > 0 ? max(1, (int) ceil($totalChars / 4)) : 0;
    }
}
