<?php

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;

if (session_status() === PHP_SESSION_NONE) {
    session_cache_limiter('');
}

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if (SaaSAuth::isLoggedIn()) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }
    $raw = file_get_contents('php://input');
    $input = $raw ? json_decode($raw, true) : null;
    SaaSAuth::requireCsrfToken(is_array($input) ? ($input['_csrf_token'] ?? ($input['csrf_token'] ?? null)) : null);
}

SaaSAuth::logout();

echo json_encode([
    'success' => true,
    'message' => 'Logged out successfully'
]);
