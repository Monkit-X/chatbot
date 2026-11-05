<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/OllamaService.php';
require_once __DIR__ . '/../app/Services/RAGService.php';
require_once __DIR__ . '/../app/Services/EmbeddingService.php';
require_once __DIR__ . '/../app/Services/QdrantService.php';

$tTotalStart = microtime(true);
echo "=== COMPREHENSIVE BOT 49 LATENCY DIAGNOSIS ===\n";

// 1. DB & Auth
$t0 = microtime(true);
$pdo = \App\Database\Database::getConnection();
$tDbConn = round((microtime(true) - $t0) * 1000, 2);

$t0 = microtime(true);
$stmt = $pdo->prepare('SELECT bot_id FROM api_keys WHERE public_key = ? AND status = "active" LIMIT 1');
$stmt->execute(['pk_live_084245d5532f9cb7cbe046cceb9d510c3606ed432d4954d5']);
$apiKeyRecord = $stmt->fetch();
$botId = (int)$apiKeyRecord['bot_id'];

$stmt = $pdo->prepare('SELECT id, name, model, system_prompt FROM bots WHERE id = ? LIMIT 1');
$stmt->execute([$botId]);
$bot = $stmt->fetch();
$tDbQueries = round((microtime(true) - $t0) * 1000, 2);

echo "1. DB Connection: {$tDbConn} ms\n";
echo "2. DB Auth & Bot Lookup (Bot ID: {$botId}, Model: {$bot['model']}): {$tDbQueries} ms\n";

// 2. RAG Retrieval for "what is your name"
$question = "what is your name";
$t0 = microtime(true);
$embeddingService = new EmbeddingService();
$tEmbedStart = microtime(true);
$vector = $embeddingService->embed($question);
$tEmbed = round((microtime(true) - $tEmbedStart) * 1000, 2);

$tQdrantStart = microtime(true);
$qdrantService = new QdrantService();
$searchResults = $qdrantService->search($vector, $botId, 3);
$tQdrant = round((microtime(true) - $tQdrantStart) * 1000, 2);

$rag = new RAGService();
$retrievedDocs = $rag->retrieve($question, $botId, 3);
$ragContext = $rag->buildContext($retrievedDocs, 0.35, 1600);
$tRAGTotal = round((microtime(true) - $t0) * 1000, 2);

echo "3. Embedding Generation: {$tEmbed} ms\n";
echo "4. Qdrant Vector Search: {$tQdrant} ms\n";
echo "5. Total RAG Pipeline: {$tRAGTotal} ms (Context Length: " . strlen($ragContext) . " chars)\n";
if (strlen($ragContext) > 0) {
    echo "   Context preview: " . substr(str_replace("\n", " ", $ragContext), 0, 100) . "...\n";
}

// 3. Conversation History
$t0 = microtime(true);
$stmt = $pdo->prepare('SELECT role, content FROM messages WHERE conversation_id = 65 ORDER BY id DESC LIMIT 6');
$stmt->execute();
$history = array_reverse($stmt->fetchAll());
$tHistory = round((microtime(true) - $t0) * 1000, 2);
echo "6. Load History (6 msgs): {$tHistory} ms\n";

// 4. Prompt Assembly
$messages = [];
$systemPrompt = trim((string)$bot['system_prompt']);
if ($ragContext !== '') {
    $systemPrompt .= "\n\nKNOWLEDGE BASE CONTEXT:\n" . $ragContext . "\n\n" .
        "Answer the user's question directly using the knowledge base context above. " .
        "If the information is not in the context, politely state that you do not have that specific information.";
}
$messages[] = ['role' => 'system', 'content' => $systemPrompt];
foreach ($history as $item) {
    $messages[] = ['role' => $item['role'], 'content' => $item['content']];
}
echo "7. Total Messages sent to Ollama: " . count($messages) . " messages\n";
$totalPromptChars = 0;
foreach ($messages as $m) $totalPromptChars += strlen($m['content']);
echo "   Total Prompt Characters: {$totalPromptChars} chars (~" . round($totalPromptChars / 4) . " tokens)\n";

// 5. Ollama Streaming with Micro-timings
echo "\n8. Starting Ollama streamChat with model: {$bot['model']}...\n";
$ollama = new OllamaService($bot['model']);
$tOllamaStart = microtime(true);
$firstTokenTime = null;
$tokenCount = 0;
$tokens = [];
$fullReply = '';

$ollama->streamChat(
    $messages,
    function ($token) use (&$tokens, &$tokenCount, &$firstTokenTime, &$fullReply, $tOllamaStart) {
        $now = microtime(true);
        if ($firstTokenTime === null) {
            $firstTokenTime = $now;
            echo "   --> FIRST TOKEN ARRIVED at: " . round(($firstTokenTime - $tOllamaStart) * 1000, 2) . " ms (TTFT)\n";
            echo "   First token text: [" . $token . "]\n";
        }
        $tokenCount++;
        $tokens[] = ['token' => $token, 'time' => $now];
        $fullReply .= $token;
    }
);

$tOllamaEnd = microtime(true);
$tOllamaTotal = round(($tOllamaEnd - $tOllamaStart) * 1000, 2);
$ttft = $firstTokenTime ? round(($firstTokenTime - $tOllamaStart) * 1000, 2) : 0;
$genDuration = $firstTokenTime ? ($tOllamaEnd - $firstTokenTime) : 0;
$tokensPerSec = $genDuration > 0 ? round($tokenCount / $genDuration, 2) : 0;

echo "\n=== OLLAMA MODEL PERFORMANCE BREAKDOWN ===\n";
echo "Model: {$bot['model']}\n";
echo "Time to First Token (TTFT / Prompt Eval): {$ttft} ms\n";
echo "Tokens Generated: {$tokenCount} tokens\n";
echo "Generation Duration: " . round($genDuration * 1000, 2) . " ms\n";
echo "Token Generation Speed: {$tokensPerSec} tokens/sec\n";
echo "Total Ollama Time: {$tOllamaTotal} ms\n";
echo "Total End-to-End Pipeline Time: " . round((microtime(true) - $tTotalStart) * 1000, 2) . " ms\n";
echo "Assistant Reply: \"{$fullReply}\"\n";

