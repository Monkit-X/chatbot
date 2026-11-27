<?php

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../app/Auth/AdminAuth.php';
require_once __DIR__ . '/../../app/Database/Database.php';

use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $db = Database::getConnection();

    $stmt = $db->query("
        SELECT
            id,
            name,
            slug,
            status,
            created_at,
            updated_at
        FROM bots
        ORDER BY id ASC
    ");

    $bots = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'bots' => $bots
    ]);

} catch (Throwable $e) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to load bots.'
    ]);
}
