<?php
require_once __DIR__ . '/../vendor/autoload.php';
$pdo = \App\Database\Database::getConnection();
$stmt = $pdo->query('SELECT id, bot_id, public_key, status FROM api_keys WHERE bot_id = 49');
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));
