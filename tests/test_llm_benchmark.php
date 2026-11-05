<?php
require_once __DIR__ . '/../app/Config/Config.php';
require_once __DIR__ . '/../app/Services/OllamaService.php';
require_once __DIR__ . '/../app/Services/RAGService.php';

$botId = 1;
$question = 'What services do you provide?';

$rag = new RAGService();
// Top 2 chunks, min score 0.45
$ragContext = $rag->getContext($question, $botId, 2, 0.45);

$systemPrompt = "You are Monk IT X AI assistant. Answer using context concisely:\n\n" .
    "CONTEXT:\n" . $ragContext;

$messages = [
    ['role' => 'system', 'content' => $systemPrompt],
    ['role' => 'user', 'content' => $question]
];

echo "Total system prompt chars: " . strlen($systemPrompt) . "\n";
echo "Testing Ollama qwen3:0.6b...\n";

$start = microtime(true);
$ollama = new OllamaService('qwen3:0.6b');
$firstTokenTime = null;
$tokens = 0;

$ollama->streamChat($messages, function ($t) use ($start, &$firstTokenTime, &$tokens) {
    $tokens++;
    if ($firstTokenTime === null) {
        $firstTokenTime = microtime(true) - $start;
        echo sprintf("[+%.3fs] First token received! Token: %s\n", $firstTokenTime, json_encode($t));
    }
});

echo sprintf("Finished qwen3:0.6b: TTFT: %.3fs, Total time: %.3fs, Tokens: %d\n", $firstTokenTime, microtime(true) - $start, $tokens);
