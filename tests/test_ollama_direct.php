<?php
require_once __DIR__ . '/../app/Config/Config.php';
require_once __DIR__ . '/../app/Services/OllamaService.php';

$ollama = new OllamaService('qwen3:1.7b');
echo "Testing Ollama streamChat with model: " . $ollama->getModel() . "\n";
$start = microtime(true);
$tokens = 0;
try {
    $ollama->streamChat(
        [['role' => 'user', 'content' => 'Say hello in 3 words']],
        function ($token) use (&$tokens, $start) {
            $tokens++;
            $elapsed = microtime(true) - $start;
            echo sprintf("[+%.3fs] token #%d: %s\n", $elapsed, $tokens, json_encode($token));
        }
    );
    echo "Total tokens: {$tokens}, Total time: " . (microtime(true) - $start) . "s\n";
} catch (Throwable $e) {
    echo "Error: " . $e->getMessage() . "\n";
}

