<?php
require_once __DIR__ . '/../app/Config/Config.php';
require_once __DIR__ . '/../app/Services/RAGService.php';

$botId = 1;
$question = 'What services do you provide?';

echo "Benchmarking RAG for: '{$question}' (botId={$botId})\n";

$start = microtime(true);
$rag = new RAGService();
$initTime = microtime(true) - $start;
echo sprintf("RAG init: %.3fs\n", $initTime);

$t0 = microtime(true);
$embed = new EmbeddingService();
$vec = $embed->embed($question);
$embedTime = microtime(true) - $t0;
echo sprintf("Embedding time: %.3fs (dim: %d)\n", $embedTime, count($vec));

$t1 = microtime(true);
$qdrant = new QdrantService();
$searchRes = $qdrant->search($vec, $botId, 5);
$qdrantTime = microtime(true) - $t1;
echo sprintf("Qdrant search time: %.3fs\n", $qdrantTime);

$t2 = microtime(true);
$context = $rag->getContext($question, $botId, 5, 0.35);
$totalRagTime = microtime(true) - $t2;
echo sprintf("Full getContext: %.3fs, context length: %d chars\n", $totalRagTime, strlen($context));
echo "Context sample (first 300 chars):\n" . substr($context, 0, 300) . "\n";

