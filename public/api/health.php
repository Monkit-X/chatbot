<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Services\Channels\SystemHealthService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

$snapshot = SystemHealthService::collect(null, [
    'include_details' => false,
]);

$httpStatus = (int) ($snapshot['http_status'] ?? 503);
http_response_code($httpStatus);

$response = [
    'status' => $snapshot['status'] ?? 'unhealthy',
    'timestamp' => $snapshot['timestamp'] ?? gmdate('Y-m-d\TH:i:s\Z'),
    'app' => $snapshot['app'] ?? 'Monk IT X AI Chatbot SaaS',
    'environment' => $snapshot['environment'] ?? 'production',
    'checks' => $snapshot['checks'] ?? [],
];

if (isset($snapshot['php_version'])) {
    $response['php_version'] = $snapshot['php_version'];
}

echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
