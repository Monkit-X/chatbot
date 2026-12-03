<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\RuntimeThemeService;

header('Content-Type: application/json; charset=utf-8');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = null;

    // If customer is authenticated, apply their organization's theme overrides on top of global theme
    if (SaaSAuth::isLoggedIn()) {
        $organizationId = SaaSAuth::organizationId();
    }

    $bundle = RuntimeThemeService::getRuntimeBundle($pdo, $organizationId);
    $etag = $bundle['etag'];

    header('ETag: ' . $etag);
    header('Cache-Control: no-cache, must-revalidate');

    $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($ifNoneMatch === $etag) {
        http_response_code(304);
        exit;
    }

    echo json_encode([
        'success' => true,
        'bundle' => $bundle,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to render global runtime configuration.']);
}
