<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;

if (session_status() === PHP_SESSION_NONE) {
    session_cache_limiter('');
}

AdminAuth::startSession();

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if (AdminAuth::check()) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }
    $raw = file_get_contents('php://input');
    $input = $raw ? json_decode($raw, true) : null;
    AdminAuth::requireCsrfToken(is_array($input) ? ($input['_csrf_token'] ?? ($input['csrf_token'] ?? null)) : null);
}

AdminAuth::logout();

echo json_encode([
    'success' => true,
    'message' => 'Logged out successfully',
    'redirect' => '/admin/login/'
]);

