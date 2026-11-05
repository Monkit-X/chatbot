<?php
require_once __DIR__ . '/../vendor/autoload.php';

$messages = [
    [
        'role' => 'system',
        'content' => 'You are a professional, helpful AI customer support representative for Nexus Tech Systems. Answer customer questions accurately using the knowledge base. Be concise, polite, and assist visitors with product queries and scheduling.

KNOWLEDGE BASE CONTEXT:
products. Server.js :- This is the main file which contains all other files together. This file can start our server.
Routes :- This folder contains all api routes.
Models :- This folder contains all schema.

Answer the user\'s question directly using the knowledge base context above. If the information is not in the context, politely state that you do not have that specific information.'
    ],
    ['role' => 'user', 'content' => 'hi'],
    ['role' => 'assistant', 'content' => 'Hello! How can I assist you today?'],
    ['role' => 'user', 'content' => 'what is your name']
];

function testModel($modelName, $messages) {
    echo "\n============================================\n";
    echo "TESTING MODEL: $modelName\n";
    echo "============================================\n";
    $payload = [
        'model' => $modelName,
        'messages' => $messages,
        'stream' => true,
        'think' => false,
        'keep_alive' => -1,
        'options' => [
            'num_predict' => 150,
            'num_ctx' => 2048,
            'temperature' => 0.4,
            'top_p' => 0.9,
            'stop' => ["\nUser:", "User:"]
        ]
    ];

    $start = microtime(true);
    $firstTokenTime = null;
    $tokenCount = 0;
    $reply = '';

    $ch = curl_init('http://ollama:11434/api/chat');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$firstTokenTime, &$tokenCount, &$reply, $start) {
            $lines = explode("\n", $chunk);
            foreach ($lines as $line) {
                $line = trim($line);
                if (!$line) continue;
                $data = json_decode($line, true);
                if (isset($data['message']['content']) && $data['message']['content'] !== '') {
                    if ($firstTokenTime === null) {
                        $firstTokenTime = microtime(true);
                    }
                    $tokenCount++;
                    $reply .= $data['message']['content'];
                }
                if (isset($data['done']) && $data['done']) {
                    $totalDur = isset($data['total_duration']) ? round($data['total_duration'] / 1e6) : 0;
                    $promptEvalDur = isset($data['prompt_eval_duration']) ? round($data['prompt_eval_duration'] / 1e6) : 0;
                    $evalDur = isset($data['eval_duration']) ? round($data['eval_duration'] / 1e6) : 0;
                    $promptTokens = $data['prompt_eval_count'] ?? 0;
                    $evalTokens = $data['eval_count'] ?? 0;
                    echo "Ollama Telemetry:\n";
                    echo "  Prompt Tokens: $promptTokens\n";
                    echo "  Prompt Eval Duration: {$promptEvalDur} ms (" . ($promptTokens > 0 ? round($promptEvalDur / $promptTokens, 1) : 0) . " ms/token)\n";
                    echo "  Generated Tokens: $evalTokens\n";
                    echo "  Eval Duration: {$evalDur} ms (" . ($evalDur > 0 ? round($evalTokens / ($evalDur / 1000), 2) : 0) . " tokens/sec)\n";
                    echo "  Total Ollama Duration: {$totalDur} ms\n";
                }
            }
            return strlen($chunk);
        }
    ]);

    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $totalTime = round((microtime(true) - $start) * 1000);
    $ttft = $firstTokenTime ? round(($firstTokenTime - $start) * 1000) : 0;
    echo "Client Metrics:\n";
    echo "  HTTP Code: $code\n";
    echo "  TTFT (Time to First Token): {$ttft} ms\n";
    echo "  Total End-to-End Time: {$totalTime} ms\n";
    echo "  Reply: \"" . trim($reply) . "\"\n";
}

testModel('qwen3:0.6b', $messages);
testModel('qwen3:1.7b', $messages);

