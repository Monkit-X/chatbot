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

function runQuery($label, $messages) {
    $payload = [
        'model' => 'qwen3:0.6b',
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
    $reply = '';
    $telemetry = [];

    $ch = curl_init('http://ollama:11434/api/chat');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$firstTokenTime, &$reply, &$telemetry) {
            $lines = explode("\n", $chunk);
            foreach ($lines as $line) {
                $line = trim($line);
                if (!$line) continue;
                $data = json_decode($line, true);
                if (isset($data['message']['content']) && $data['message']['content'] !== '') {
                    if ($firstTokenTime === null) {
                        $firstTokenTime = microtime(true);
                    }
                    $reply .= $data['message']['content'];
                }
                if (isset($data['done']) && $data['done']) {
                    $telemetry = $data;
                }
            }
            return strlen($chunk);
        }
    ]);

    curl_exec($ch);
    curl_close($ch);

    $totalTime = round((microtime(true) - $start) * 1000);
    $ttft = $firstTokenTime ? round(($firstTokenTime - $start) * 1000) : 0;
    $loadDur = isset($telemetry['load_duration']) ? round($telemetry['load_duration'] / 1e6) : 0;
    $pEvalDur = isset($telemetry['prompt_eval_duration']) ? round($telemetry['prompt_eval_duration'] / 1e6) : 0;
    $pTokens = $telemetry['prompt_eval_count'] ?? 0;
    $evalDur = isset($telemetry['eval_duration']) ? round($telemetry['eval_duration'] / 1e6) : 0;
    $evalTokens = $telemetry['eval_count'] ?? 0;
    $speed = $evalDur > 0 ? round($evalTokens / ($evalDur / 1000), 2) : 0;

    echo "\n=== $label ===\n";
    echo "  Load Duration: {$loadDur} ms\n";
    echo "  Prompt Eval: {$pEvalDur} ms ($pTokens tokens)\n";
    echo "  Generation: {$evalDur} ms ($evalTokens tokens at $speed tok/s)\n";
    echo "  TTFT (First Token): {$ttft} ms\n";
    echo "  Total End-to-End: {$totalTime} ms\n";
    echo "  Reply: \"" . trim($reply) . "\"\n";
}

runQuery('WARM RUN 1 (qwen3:0.6b)', $messages);
runQuery('WARM RUN 2 (qwen3:0.6b)', $messages);

