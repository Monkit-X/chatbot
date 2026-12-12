<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

$checks = [];
$allHealthy = true;

// 1. MySQL Database Health
$dbStart = microtime(true);
try {
    $pdo = Database::getConnection();
    $stmt = $pdo->query('SELECT 1');
    $dbLatency = (int)round((microtime(true) - $dbStart) * 1000);
    $checks['database'] = [
        'status' => 'ok',
        'latency_ms' => $dbLatency
    ];
} catch (Throwable $e) {
    $allHealthy = false;
    $checks['database'] = [
        'status' => 'error',
        'error' => 'Database connection failed'
    ];
}

// 2. Vector Store (Qdrant)
$qdrantHost = getenv('QDRANT_HOST') ?: 'qdrant';
$qdrantPort = getenv('QDRANT_PORT') ?: '6333';
$qdrantStart = microtime(true);
$qdrantCh = curl_init("http://{$qdrantHost}:{$qdrantPort}/readyz");
curl_setopt_array($qdrantCh, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 2,
    CURLOPT_CONNECTTIMEOUT => 1
]);
$qdrantResp = curl_exec($qdrantCh);
$qdrantCode = (int)curl_getinfo($qdrantCh, CURLINFO_HTTP_CODE);
curl_close($qdrantCh);
$qdrantLatency = (int)round((microtime(true) - $qdrantStart) * 1000);

if ($qdrantCode >= 200 && $qdrantCode < 300) {
    $checks['vector_store'] = [
        'status' => 'ok',
        'service' => 'Qdrant',
        'latency_ms' => $qdrantLatency
    ];
} else {
    // Also check root/collections if readyz not implemented in older versions
    $qdrantColCh = curl_init("http://{$qdrantHost}:{$qdrantPort}/collections");
    curl_setopt_array($qdrantColCh, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 2,
        CURLOPT_CONNECTTIMEOUT => 1
    ]);
    curl_exec($qdrantColCh);
    $qdrantColCode = (int)curl_getinfo($qdrantColCh, CURLINFO_HTTP_CODE);
    curl_close($qdrantColCh);

    $checks['vector_store'] = [
        'status' => ($qdrantColCode >= 200 && $qdrantColCode < 300) ? 'ok' : 'degraded',
        'service' => 'Qdrant',
        'latency_ms' => (int)round((microtime(true) - $qdrantStart) * 1000)
    ];
}

// 3. AI Runtime (Ollama)
$ollamaHost = getenv('OLLAMA_HOST') ?: 'ollama';
$ollamaPort = getenv('OLLAMA_PORT') ?: '11434';
$ollamaStart = microtime(true);
$ollamaCh = curl_init("http://{$ollamaHost}:{$ollamaPort}/api/tags");
curl_setopt_array($ollamaCh, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 3,
    CURLOPT_CONNECTTIMEOUT => 1
]);
$ollamaResp = curl_exec($ollamaCh);
$ollamaCode = (int)curl_getinfo($ollamaCh, CURLINFO_HTTP_CODE);
curl_close($ollamaCh);
$ollamaLatency = (int)round((microtime(true) - $ollamaStart) * 1000);

if ($ollamaCode >= 200 && $ollamaCode < 300) {
    $tagData = json_decode((string)$ollamaResp, true);
    $modelCount = isset($tagData['models']) && is_array($tagData['models']) ? count($tagData['models']) : 0;
    $checks['ai_runtime'] = [
        'status' => 'ok',
        'service' => 'Ollama',
        'models_available' => $modelCount,
        'latency_ms' => $ollamaLatency
    ];
} else {
    $checks['ai_runtime'] = [
        'status' => 'degraded',
        'service' => 'Ollama',
        'latency_ms' => $ollamaLatency
    ];
}

// 4. Automation Queue Status
if ($checks['database']['status'] === 'ok') {
    try {
        $qStmt = $pdo->query("
            SELECT 
                COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending,
                COUNT(CASE WHEN status = 'running' THEN 1 END) AS running,
                COUNT(CASE WHEN status = 'retrying' THEN 1 END) AS retrying,
                COUNT(CASE WHEN status = 'failed' THEN 1 END) AS failed,
                COUNT(CASE WHEN status = 'running' AND locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE) THEN 1 END) AS stuck
            FROM automation_queue
        ");
        $qStats = $qStmt->fetch(PDO::FETCH_ASSOC);
        $checks['automation_queue'] = [
            'status' => ((int)($qStats['stuck'] ?? 0) > 20) ? 'warning' : 'ok',
            'pending' => (int)($qStats['pending'] ?? 0),
            'running' => (int)($qStats['running'] ?? 0),
            'retrying' => (int)($qStats['retrying'] ?? 0),
            'failed' => (int)($qStats['failed'] ?? 0),
            'stuck' => (int)($qStats['stuck'] ?? 0)
        ];
    } catch (Throwable) {
        $checks['automation_queue'] = ['status' => 'unknown'];
    }
}

// 4B. Multi-Channel Queue & Worker Status
if ($checks['database']['status'] === 'ok') {
    try {
        $checks['channel_queue'] = \App\Services\Channels\ChannelQueueService::getHealthStats($pdo);
    } catch (Throwable) {
        $checks['channel_queue'] = ['status' => 'unknown'];
    }
}

// 5. Storage Directory Permissions
$storagePath = __DIR__ . '/../../storage';
$isWritable = is_writable($storagePath);
$checks['storage'] = [
    'status' => $isWritable ? 'ok' : 'error',
    'writable' => $isWritable
];
if (!$isWritable) {
    $allHealthy = false;
}

$httpStatus = $allHealthy ? 200 : 503;
http_response_code($httpStatus);

$env = getenv('APP_ENV') ?: 'production';
$response = [
    'status' => $allHealthy ? 'healthy' : 'unhealthy',
    'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
    'app' => 'Monk IT X AI Chatbot SaaS',
    'environment' => $env,
    'checks' => $checks
];

if (in_array($env, ['local', 'testing'], true)) {
    $response['php_version'] = PHP_VERSION;
}

echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
