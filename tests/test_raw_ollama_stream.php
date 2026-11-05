<?php
require_once __DIR__ . '/../vendor/autoload.php';

$payload = [
    'model' => 'qwen3:1.7b',
    'messages' => [
        ['role' => 'system', 'content' => 'You are a helpful assistant.'],
        ['role' => 'user', 'content' => 'what is your name']
    ],
    'stream' => true,
    'think' => false,
    'keep_alive' => -1,
    'options' => [
        'num_predict' => 350,
        'num_ctx' => 2048,
        'temperature' => 0.4,
        'top_p' => 0.9,
        'stop' => ["\nUser:", "User:"]
    ]
];

$ch = curl_init('http://ollama:11434/api/chat');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Accept: application/x-ndjson'
    ],
    CURLOPT_WRITEFUNCTION => function ($ch, $chunk) {
        echo "CHUNK (" . strlen($chunk) . " bytes): " . $chunk . "\n";
        return strlen($chunk);
    }
]);

$start = microtime(true);
$res = curl_exec($ch);
$err = curl_error($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "\n--- Summary ---\n";
echo "HTTP Code: $code\n";
echo "Duration: " . round((microtime(true) - $start) * 1000) . " ms\n";
if ($err) echo "Error: $err\n";

