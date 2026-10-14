<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Database\Database;
use App\Services\ContactService;

$pdo = Database::getConnection();

$leads = $pdo->query(
    'SELECT l.id, l.name, l.email, l.phone, b.organization_id, l.metadata
     FROM leads l
     INNER JOIN bots b ON b.id = l.bot_id
     WHERE l.contact_id IS NULL'
)->fetchAll();

$count = 0;
foreach ($leads as $lead) {
    $meta = !empty($lead['metadata']) ? json_decode($lead['metadata'], true) : [];
    $source = is_array($meta) && isset($meta['source']) ? (string)$meta['source'] : 'lead';

    $contactId = ContactService::findOrCreateContact(
        $pdo,
        (int) $lead['organization_id'],
        $lead['name'],
        $lead['email'],
        $lead['phone'],
        $source,
        is_array($meta) ? $meta : []
    );

    if ($contactId !== null) {
        $stmt = $pdo->prepare('UPDATE leads SET contact_id = ? WHERE id = ?');
        $stmt->execute([$contactId, $lead['id']]);
        $count++;
    }
}

echo "Successfully backfilled {$count} leads to contacts.\n";
