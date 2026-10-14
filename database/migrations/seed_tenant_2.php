<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Database\Database;

$pdo = Database::getConnection();

// Create Org 2
$pdo->exec(
    "INSERT INTO organizations (id, name, slug, status)
     VALUES (2, 'Acme Corp', 'acme-corp', 'active')
     ON DUPLICATE KEY UPDATE name = 'Acme Corp'"
);

// Create User 2 (password: Password123!)
$hash = password_hash('Password123!', PASSWORD_BCRYPT);
$stmt = $pdo->prepare(
    "INSERT INTO users (id, name, email, password_hash, status)
     VALUES (2, 'Acme Admin', 'acme_admin@example.com', ?, 'active')
     ON DUPLICATE KEY UPDATE password_hash = ?"
);
$stmt->execute([$hash, $hash]);

// Create Organization Member (Role 1: Owner)
$pdo->exec(
    "INSERT INTO organization_members (organization_id, user_id, role_id)
     VALUES (2, 2, 1)
     ON DUPLICATE KEY UPDATE role_id = 1"
);

// Create Bot 10 belonging to Org 2
$pdo->exec(
    "INSERT INTO bots (id, organization_id, name, slug, status)
     VALUES (10, 2, 'Acme Support Bot', 'acme-support-bot', 'active')
     ON DUPLICATE KEY UPDATE organization_id = 2, name = 'Acme Support Bot'"
);

// Create Contact 10 belonging to Org 2
$pdo->exec(
    "INSERT INTO contacts (id, organization_id, name, email, phone, normalized_email, normalized_phone, source)
     VALUES (10, 2, 'Acme Contact Person', 'acme_contact@example.com', '1112223333', 'acme_contact@example.com', '1112223333', 'acme-web')
     ON DUPLICATE KEY UPDATE organization_id = 2, name = 'Acme Contact Person'"
);

// Create Lead 10 belonging to Bot 10 (Org 2)
$pdo->exec(
    "INSERT INTO leads (id, bot_id, contact_id, name, email, phone, status, lead_score)
     VALUES (10, 10, 10, 'Acme Opportunity', 'acme_contact@example.com', '1112223333', 'NEW', 90)
     ON DUPLICATE KEY UPDATE bot_id = 10, name = 'Acme Opportunity'"
);

echo "Tenant 2 seeded successfully.\n";
