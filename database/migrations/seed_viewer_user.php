<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Database\Database;

$pdo = Database::getConnection();

// Create Viewer User in Org 1
$hash = password_hash('Password123!', PASSWORD_BCRYPT);
$stmt = $pdo->prepare(
    "INSERT INTO users (id, name, email, password_hash, status)
     VALUES (3, 'Viewer User', 'viewer@example.com', ?, 'active')
     ON DUPLICATE KEY UPDATE password_hash = ?"
);
$stmt->execute([$hash, $hash]);

// Assign Viewer Role (Role 5) in Organization 1
$pdo->exec(
    "INSERT INTO organization_members (organization_id, user_id, role_id)
     VALUES (1, 3, 5)
     ON DUPLICATE KEY UPDATE role_id = 5"
);

echo "Viewer user seeded.\n";
