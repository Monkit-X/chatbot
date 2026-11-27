<?php

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Auth/AdminAuth.php';
require_once __DIR__ . '/../../app/Database/Database.php';

use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $db = Database::getConnection();

    $conversations = (int) $db
        ->query("SELECT COUNT(*) FROM conversations")
        ->fetchColumn();

    $leads = (int) $db
        ->query("SELECT COUNT(*) FROM leads")
        ->fetchColumn();

    echo json_encode([
        'success' => true,
        'stats' => [
            'conversations' => $conversations,
            'leads' => $leads
        ]
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to load dashboard statistics.'
    ]);
}
