<?php

class OllamaService
{
    private string $baseUrl = 'http://127.0.0.1:11434';
    private string $model = 'qwen3:1.7b';

    public function chat(array $messages): string
    {
        $payload = [
            'model' => $this->model,
            'messages' => $messages,
            'stream' => false,
            'think' => false,
            'keep_alive' => '10m'
        ];

        $ch = curl_init($this->baseUrl . '/api/chat');

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json'
            ],
            CURLOPT_RETURNTRANSFER => true,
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

        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);

        if ($statusCode !== 200) {
            throw new Exception(
                'Ollama returned HTTP ' . $statusCode
            );
        }

        $data = json_decode($response, true);

        if (!isset($data['message']['content'])) {
            throw new Exception(
                'Invalid Ollama response.'
            );
        }

        return $data['message']['content'];
    }

    public function streamChat(
        array $messages,
        callable $onToken
    ): void {
        $payload = [
            'model' => $this->model,
            'messages' => $messages,
            'stream' => true,
            'think' => false,
            'keep_alive' => '10m'
        ];

        $ch = curl_init(
            $this->baseUrl . '/api/chat'
        );

        curl_setopt_array($ch, [
            CURLOPT_POST => true,

            CURLOPT_POSTFIELDS => json_encode(
                $payload
            ),

            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json'
            ],

            CURLOPT_TIMEOUT => 180,

            CURLOPT_WRITEFUNCTION => function (
                $ch,
                $chunk
            ) use ($onToken) {

                $lines = preg_split(
                    "/\r\n|\n|\r/",
                    $chunk
                );

                foreach ($lines as $line) {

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
                        !isset($data['message'])
                    ) {
                        continue;
                    }

                    if (
                        isset(
                            $data['message']['content']
                        )
                    ) {
                        $content =
                            $data['message']['content'];

                        if ($content !== '') {
                            $onToken($content);
                        }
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