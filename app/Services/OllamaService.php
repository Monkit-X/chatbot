<?php

class OllamaService
{
    private string $baseUrl;
    private string $model;

    public function __construct(?string $model = null, ?string $host = null, ?int $port = null)
    {
        $h = $host ?? \App\Config\Config::get('OLLAMA_HOST', 'ollama');
        $p = $port ?? \App\Config\Config::getInt('OLLAMA_PORT', 11434);
        $this->baseUrl = "http://{$h}:{$p}";
        $this->model = $model ?? \App\Config\Config::get('OLLAMA_DEFAULT_MODEL', 'qwen3:0.6b');
    }

    public function setModel(string $model): void
    {
        if (trim($model) !== '') {
            $this->model = trim($model);
        }
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public function chat(array $messages, ?string $modelOverride = null): string
    {
        $payload = [
            'model' => $modelOverride ?? $this->model,
            'messages' => $messages,
            'stream' => false,
            'think' => false,
            'keep_alive' => -1,
            'options' => [
                'num_thread' => 2,
                'num_predict' => 350,
                'num_ctx' => 2048,
                'temperature' => 0.4,
                'top_p' => 0.9,
                'stop' => ["\nUser:", "User:"]
            ]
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
            CURLOPT_TIMEOUT => 180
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
        ?string $modelOverride = null
    ): void {
        $payload = [
            'model' => $modelOverride ?? $this->model,
            'messages' => $messages,
            'stream' => true,
            'think' => false,
            'keep_alive' => -1,
            'options' => [
                'num_thread' => 2,
                'num_predict' => 350,
                'num_ctx' => 2048,
                'temperature' => 0.4,
                'top_p' => 0.9,
                'stop' => ["\nUser:", "User:"]
            ]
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

            CURLOPT_TIMEOUT => 180,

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
