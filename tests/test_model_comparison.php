<?php
require_once __DIR__ . '/../app/Config/Config.php';
require_once __DIR__ . '/../app/Services/OllamaService.php';

$system = "You are a customer support AI assistant. Answer concisely in 2-3 sentences based on context.\nContext: Monk IT X provides social media marketing, branding & design, website development, and performance marketing.";
$user = "What services do you provide?";

$messages = [
    ['role' => 'system', 'content' => $system],
    ['role' => 'user', 'content' => $user]
];

foreach (['qwen3:0.6b', 'qwen3:1.7b'] as $model) {
    echo "\n--- Benchmarking $model ---\n";
    $ollama = new OllamaService($model);
    $start = microtime(true);
    $firstToken = null;
    $reply = '';
    $ollama->streamChat($messages, function ($t) use ($start, &$firstToken, &$reply) {
        if ($firstToken === null) {
            $firstToken = microtime(true) - $start;
        }
        $reply .= $t;
    });
    $total = microtime(true) - $start;
    echo sprintf("TTFT: %.3fs | Total: %.3fs\nReply: %s\n", $firstToken, $total, trim($reply));
}

