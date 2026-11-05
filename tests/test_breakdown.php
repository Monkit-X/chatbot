<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Services/OllamaService.php';
require_once __DIR__ . '/../app/Services/RAGService.php';

$t0 = microtime(true);
$pdo = \App\Database\Database::getConnection();
$t1 = microtime(true);

$stmt = $pdo->prepare('SELECT bot_id FROM api_keys WHERE public_key = ? AND status = "active" LIMIT 1');
$stmt->execute(['pk_live_5142e85bc1be2b03bd4a4a725a2fc5ddcffd357bc2c1b471']);
$apiKeyRecord = $stmt->fetch();
$t2 = microtime(true);

$botId = (int)$apiKeyRecord['bot_id'];
$stmt = $pdo->prepare('SELECT id, organization_id, system_prompt, welcome_message, model FROM bots WHERE id = ? LIMIT 1');
$stmt->execute([$botId]);
$bot = $stmt->fetch();
$t3 = microtime(true);

$botOrgId = (int)($bot['organization_id'] ?? 0);
\App\Services\SubscriptionEntitlementService::enforceMessageLimit($pdo, $botOrgId, true);
$t4 = microtime(true);

$rag = new RAGService();
$retrievedDocs = $rag->retrieve('What services do you provide?', $botId, 3);
$t5 = microtime(true);

echo "DB Connect: " . round(($t1 - $t0) * 1000) . "ms\n";
echo "API Key query: " . round(($t2 - $t1) * 1000) . "ms\n";
echo "Bot query: " . round(($t3 - $t2) * 1000) . "ms\n";
echo "Entitlement check: " . round(($t4 - $t3) * 1000) . "ms\n";
echo "RAG retrieve: " . round(($t5 - $t4) * 1000) . "ms\n";

