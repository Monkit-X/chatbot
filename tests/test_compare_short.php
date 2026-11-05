<?php
$url = 'http://ollama:11434/api/chat';

function testChat($model, $prompt, $threads) {
    global $url;
    $payload = [
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => 'You are a helpful customer support AI. Be concise.'],
            ['role' => 'user', 'content' => $prompt]
        ],
        'stream' => false,
        'think' => false,
        'keep_alive' => -1,
        'options' => [
            'num_thread' => $threads,
            'num_predict' => 60,
            'num_ctx' => 1024
        ]
    ];
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    
    $t0 = microtime(true);
    $res = curl_exec($ch);
    $dur = round((microtime(true) - $t0) * 1000);
    $data = json_decode($res, true);
    
    $pEval = round(($data['prompt_eval_duration'] ?? 0) / 1e6);
    $pCount = $data['prompt_eval_count'] ?? 0;
    $eDur = round(($data['eval_duration'] ?? 0) / 1e6);
    $eCount = $data['eval_count'] ?? 0;
    $tokPerSec = $eDur > 0 ? round(($eCount / ($eDur / 1000)), 2) : 0;
    
    echo "Model: $model (threads=$threads)\n";
    echo "  Prompt count: $pCount | Prompt eval: {$pEval}ms (" . ($pCount > 0 ? round($pEval/$pCount, 1) : 0) . " ms/tok)\n";
    echo "  Eval count: $eCount | Eval dur: {$eDur}ms ($tokPerSec tok/s)\n";
    echo "  Total: {$dur}ms\n";
    echo "  Reply: " . trim($data['message']['content'] ?? '') . "\n\n";
}

testChat('qwen3:1.7b', 'What is your name?', 2);
testChat('qwen3:0.6b', 'What is your name?', 2);
