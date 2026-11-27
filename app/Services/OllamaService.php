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
            'num_thread' => 2,
            'num_predict' => $numPredict,
            'num_ctx' => $numCtx,
            'temperature' => $temp,
            'top_p' => $topP,
            'stop' => ["\nUser:", "User:"]
        ];
    }

    public function chat(array $messages, ?string $modelOverride = null, array $optionsOverride = []): string
    {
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
            throw new Exception(
                'Ollama returned HTTP ' . $statusCode
            );
        }

        $data = json_decode(
            $response,
            true
        );

        if (!isset($data['message']['content'])) {
            throw new Exception(
                'Invalid Ollama response.'
            );
        }

        return $data['message']['content'];
    }

    public function streamChat(
        array $messages,
        callable $onToken,
        ?string $modelOverride = null,
        array $optionsOverride = []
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
                $onToken,
                &$buffer
            ) {

                $buffer .= $chunk;

                while (($pos = strpos($buffer, "\n")) !== false) {

                    $line = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 1);

                    $line = trim($line);

                    if ($line === '') {
                        continue;
                    }

                    $data = json_decode(
                        $line,
                        true
                    );

                    if (
                        !is_array($data) ||
                        !isset($data['message']['content'])
                    ) {
                        continue;
                    }

                    $token =
                        $data['message']['content'];

                    if ($token !== '') {
                        $onToken($token);
                    }
                }

                return strlen($chunk);
            }
        ]);

        $result = curl_exec($ch);

        if ($result === false) {

            $error = curl_error($ch);

            curl_close($ch);

            throw new Exception(
                'Ollama streaming failed: ' . $error
            );
        }

        /*
         * Process any final buffered line.
         */
        $buffer = trim($buffer);

        if ($buffer !== '') {

            $data = json_decode(
                $buffer,
                true
            );

            if (
                is_array($data) &&
                isset($data['message']['content'])
            ) {
                $content =
                    $data['message']['content'];

                if ($content !== '') {
                    $onToken($content);
                }
            }
        }

        $statusCode = curl_getinfo(
            $ch,
            CURLINFO_HTTP_CODE
        );

        curl_close($ch);

        if ($statusCode !== 200) {
            throw new Exception(
                'Ollama returned HTTP ' . $statusCode
            );
        }
    }
}
