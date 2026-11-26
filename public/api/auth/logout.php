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

SaaSAuth::logout();

echo json_encode([
    'success' => true,
    'message' => 'Logged out successfully'
]);
