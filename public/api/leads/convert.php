<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\ContactService;
use App\Services\WebhookService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('leads.update');

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $leadId = filter_var($input['lead_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$leadId || $leadId < 1) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid lead_id is required']);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $userId = SaaSAuth::userId();
    $pdo = Database::getConnection();

    // 1. Fetch lead details with organization check
    $stmt = $pdo->prepare(
        'SELECT l.id, l.bot_id, l.contact_id, l.conversation_id, l.name, l.email, l.phone, l.status, l.metadata
         FROM leads l
         INNER JOIN bots b ON b.id = l.bot_id
         WHERE l.id = ? AND b.organization_id = ?
         LIMIT 1'
    );
    $stmt->execute([$leadId, $organizationId]);
    $lead = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$lead) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Lead not found']);
        exit;
    }

    // 2. Resolve or create contact using ContactService deduplication
    $contactId = $lead['contact_id'] !== null ? (int)$lead['contact_id'] : null;
    $metadata = !empty($lead['metadata']) ? json_decode((string)$lead['metadata'], true) : [];

    if ($contactId === null) {
        $contactId = ContactService::findOrCreateContact(
            $pdo,
            $organizationId,
            $lead['name'],
            $lead['email'],
            $lead['phone'],
            'lead_conversion',
            $metadata
        );
    }

    // 3. Update lead to CONVERTED and link contact_id
    $updStmt = $pdo->prepare(
        'UPDATE leads
         SET status = "CONVERTED",
             contact_id = COALESCE(contact_id, ?),
             metadata = JSON_SET(COALESCE(metadata, "{}"), "$.converted_at", NOW(), "$.converted_by", ?)
         WHERE id = ?'
    );
    $updStmt->execute([$contactId, $userId, $leadId]);

    // 4. If conversation is linked, update conversation contact_id
    if (!empty($lead['conversation_id']) && $contactId !== null) {
        $cStmt = $pdo->prepare('UPDATE conversations SET contact_id = ? WHERE id = ?');
        $cStmt->execute([$contactId, $lead['conversation_id']]);
    }

    // 5. Add audit notes to lead and contact
    $noteText = "Lead converted to contact/customer by staff member #" . $userId . " (Contact #" . ($contactId ?? 'N/A') . ")";
    $lnStmt = $pdo->prepare('INSERT INTO lead_notes (lead_id, organization_id, author_user_id, note) VALUES (?, ?, ?, ?)');
    $lnStmt->execute([$leadId, $organizationId, $userId, $noteText]);

    if ($contactId !== null) {
        $cnStmt = $pdo->prepare('INSERT INTO contact_notes (contact_id, organization_id, author_user_id, note) VALUES (?, ?, ?, ?)');
        $cnStmt->execute([$contactId, $organizationId, $userId, "Created from converted lead #" . $leadId]);
    }

    // 6. Dispatch Webhooks
    WebhookService::dispatch('lead.updated', [
        'lead_id' => $leadId,
        'contact_id' => $contactId,
        'status' => 'CONVERTED',
        'updated_at' => gmdate('Y-m-d\TH:i:s\Z')
    ], $organizationId);

    echo json_encode([
        'success' => true,
        'lead_id' => $leadId,
        'contact_id' => $contactId,
        'status' => 'CONVERTED',
        'message' => 'Lead converted successfully.'
    ]);

} catch (Throwable $e) {
    error_log('Lead conversion error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

