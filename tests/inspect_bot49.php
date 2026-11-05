<?php
require_once __DIR__ . '/../vendor/autoload.php';
$pdo = \App\Database\Database::getConnection();
$stmt = $pdo->query('SELECT id, name, model, system_prompt, welcome_message FROM bots WHERE id = 49');
print_r($stmt->fetch(PDO::FETCH_ASSOC));

