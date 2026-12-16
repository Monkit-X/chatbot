<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Security\PreviewUrlGuard;

ini_set('display_errors', '0');

SaaSAuth::requireLogin();
header('Content-Type: application/json; charset=utf-8');

try {
    $rawUrl = trim((string) ($_GET['url'] ?? ''));
    $result = PreviewUrlGuard::inspectUrl($rawUrl);
    http_response_code($result['http_status']);
    echo json_encode($result['payload']);
} catch (Throwable $e) {
    error_log('Widget preview-site error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to inspect preview URL.']);
}
