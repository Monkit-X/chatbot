<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('leads.view');

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $contactId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);

    if (!$contactId || $contactId < 1) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Valid contact ID is required.'
        ]);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    // Fetch contact
    $stmt = $pdo->prepare(
        'SELECT
            id,
            organization_id,
            name,
            email,
            phone,
            company,
            source,
            tags,
            first_seen_at,
            last_seen_at,
            metadata,
            custom_fields,
            created_at,
            updated_at
         FROM contacts
         WHERE id = ?
           AND organization_id = ?
         LIMIT 1'
    );

    $stmt->execute([$contactId, $organizationId]);
    $contact = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$contact) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Contact not found.'
        ]);
        exit;
    }

    $contact['id'] = (int)$contact['id'];
    $contact['organization_id'] = (int)$contact['organization_id'];
    if (isset($contact['metadata']) && is_string($contact['metadata']) && $contact['metadata'] !== '') {
        $decoded = json_decode($contact['metadata'], true);
        $contact['metadata'] = is_array($decoded) ? $decoded : null;
    }
    if (isset($contact['tags']) && is_string($contact['tags']) && $contact['tags'] !== '') {
        $decoded = json_decode($contact['tags'], true);
        $contact['tags'] = is_array($decoded) ? $decoded : null;
    }
    if (isset($contact['custom_fields']) && is_string($contact['custom_fields']) && $contact['custom_fields'] !== '') {
        $decoded = json_decode($contact['custom_fields'], true);
        $contact['custom_fields'] = is_array($decoded) ? $decoded : null;
    }

    // Fetch linked leads
    $stmt = $pdo->prepare(
        'SELECT
            l.id,
            l.bot_id,
            b.name AS bot_name,
            l.conversation_id,
            l.name,
            l.email,
            l.phone,
            l.lead_score,
            l.status,
            l.assigned_user_id,
            u.name AS assignee_name,
            l.metadata,
            l.created_at
         FROM leads l
         INNER JOIN bots b ON b.id = l.bot_id
         LEFT JOIN users u ON u.id = l.assigned_user_id
         WHERE l.contact_id = ?
           AND b.organization_id = ?
         ORDER BY l.id DESC'
    );
    $stmt->execute([$contactId, $organizationId]);
    $leads = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($leads as &$lead) {
        $lead['id'] = (int)$lead['id'];
        $lead['bot_id'] = (int)$lead['bot_id'];
        $lead['conversation_id'] = $lead['conversation_id'] !== null ? (int)$lead['conversation_id'] : null;
        $lead['lead_score'] = $lead['lead_score'] !== null ? (int)$lead['lead_score'] : null;
        if (isset($lead['metadata']) && is_string($lead['metadata']) && $lead['metadata'] !== '') {
            $decoded = json_decode($lead['metadata'], true);
            $lead['metadata'] = is_array($decoded) ? $decoded : null;
        }
    }
    unset($lead);

    // Fetch linked conversations
    $conversationIds = [];
    foreach ($leads as $l) {
        if (!empty($l['conversation_id'])) {
            $conversationIds[] = (int)$l['conversation_id'];
        }
    }
    $conversationIds = array_unique($conversationIds);

    $conversations = [];
    if (!empty($conversationIds)) {
        $inPlaceholders = implode(',', array_fill(0, count($conversationIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT
                c.id,
                c.bot_id,
                b.name AS bot_name,
                c.session_id,
                c.title,
                c.status,
                c.created_at,
                c.updated_at
             FROM conversations c
             INNER JOIN bots b ON b.id = c.bot_id
             WHERE c.id IN ({$inPlaceholders})
               AND b.organization_id = ?"
        );
        $params = array_merge($conversationIds, [$organizationId]);
        $stmt->execute($params);
        $conversations = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($conversations as &$conv) {
            $conv['id'] = (int)$conv['id'];
            $conv['bot_id'] = (int)$conv['bot_id'];
        }
        unset($conv);
    }

    // Fetch contact notes
    $nStmt = $pdo->prepare(
        'SELECT cn.id, cn.note, cn.created_at, u.name AS author_name, cn.author_user_id
         FROM contact_notes cn
         LEFT JOIN users u ON u.id = cn.author_user_id
         WHERE cn.contact_id = ? AND cn.organization_id = ?
         ORDER BY cn.created_at DESC'
    );
    $nStmt->execute([$contactId, $organizationId]);
    $notes = $nStmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'contact' => $contact,
        'leads' => $leads,
        'conversations' => $conversations,
        'notes' => $notes
    ]);

} catch (Throwable $e) {
    error_log('Contact detail error: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load contact details.'
    ]);
}
