<?php

header('Content-Type: application/json');

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Auth/AdminAuth.php';

if (\App\Auth\AdminAuth::check()) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }
    $raw = file_get_contents('php://input');
    $input = $raw ? json_decode($raw, true) : null;
    \App\Auth\AdminAuth::requireCsrfToken(is_array($input) ? ($input['_csrf_token'] ?? ($input['csrf_token'] ?? null)) : null);
}

\App\Auth\AdminAuth::logout();

echo json_encode([
    'success' => true,
    'message' => 'Logged out successfully'
]);
