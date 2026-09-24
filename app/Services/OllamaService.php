<?php

class OllamaService
{
    private string $baseUrl = 'http://ollama:11434';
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

                /*
                 * Process only complete lines.
                 * Keep incomplete JSON in $buffer
                 * for the next callback.
                 */
                while (($newlinePos = strpos(
                    $buffer,
                    "\n"
                )) !== false) {

                    $line = substr(
                        $buffer,
                        0,
                        $newlinePos
                    );

                    $buffer = substr(
                        $buffer,
                        $newlinePos + 1
                    );

                    $line = trim($line);

                    if ($line === '') {
                        continue;
                    }

                    $data = json_decode(
                        $line,
                        true
                    );

                    if (!is_array($data)) {
                        continue;
                    }

                    /*
                     * Ollama sends a final chunk with done=true.
                     * We don't need to emit anything from it.
                     */
                    if (
                        isset($data['done']) &&
                        $data['done'] === true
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