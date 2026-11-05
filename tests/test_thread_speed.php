<?php
require_once __DIR__ . '/../vendor/autoload.php';

$messages = [
    ['role' => 'system', 'content' => 'You are a helpful customer support assistant for Nexus Tech Systems.'],
    ['role' => 'user', 'content' => 'What is your name?']
];

function benchmarkThreads($model, $threads) {
    $payload = [
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => 'You are a helpful customer support assistant for Nexus Tech Systems.'],
            ['role' => 'user', 'content' => 'What is your name?']
        ],
        'stream' => true,
        'think' => false,
        'keep_alive' => -1,
        'options' => [
            'num_predict' => 60,
            'num_ctx' => 1024,
            'num_thread' => $threads,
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
    $pEvalDur = isset($telemetry['prompt_eval_duration']) ? round($telemetry['prompt_eval_duration'] / 1e6) : 0;
    $evalDur = isset($telemetry['eval_duration']) ? round($telemetry['eval_duration'] / 1e6) : 0;
    $tokens = $telemetry['eval_count'] ?? 0;
    $speed = $evalDur > 0 ? round($tokens / ($evalDur / 1000), 2) : 0;

    echo "Model: $model | num_thread: $threads => Prompt Eval: {$pEvalDur}ms | Gen: {$evalDur}ms ($tokens tokens at $speed tok/s) | TTFT: {$ttft}ms | Total: {$totalTime}ms\n";
}

echo "=== BENCHMARKING THREADS ON DUAL-CORE CPU ===\n";
benchmarkThreads('qwen3:0.6b', 2);
benchmarkThreads('qwen3:0.6b', 2); // Warm
benchmarkThreads('qwen3:0.6b', 4);
benchmarkThreads('qwen3:0.6b', 4); // Warm

