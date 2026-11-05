<?php
require_once __DIR__ . '/../vendor/autoload.php';
$pdo = \App\Database\Database::getConnection();
$stmt = $pdo->query('SELECT id, name, model FROM bots');
print_r($stmt->fetchAll(PDO::FETCH_ASSOC));

