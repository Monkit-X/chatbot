<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\ContactService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('leads.update');

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid JSON request.'
        ]);
        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $leadId = filter_var($input['lead_id'] ?? null, FILTER_VALIDATE_INT);

    if (!$leadId || $leadId < 1) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Valid lead ID is required.'
        ]);
        exit;
    }

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    // Verify lead belongs to current organization
    $stmt = $pdo->prepare(
        'SELECT
            l.id,
            l.bot_id,
            l.contact_id,
            l.conversation_id,
            l.name,
            l.email,
            l.phone,
            l.lead_score,
            l.status,
            l.assigned_user_id,
            l.metadata
         FROM leads l
         INNER JOIN bots b ON b.id = l.bot_id
         WHERE l.id = :lead_id
           AND b.organization_id = :organization_id
         LIMIT 1'
    );

    $stmt->execute([
        ':lead_id' => $leadId,
        ':organization_id' => $organizationId
    ]);

    $existingLead = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$existingLead) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Lead not found.'
        ]);
        exit;
    }

    $name = isset($input['name']) ? trim((string)$input['name']) : (string)($existingLead['name'] ?? '');
    $email = isset($input['email']) ? trim((string)$input['email']) : (string)($existingLead['email'] ?? '');
    $phone = isset($input['phone']) ? trim((string)$input['phone']) : (string)($existingLead['phone'] ?? '');

    if ($name === '' && $email === '' && $phone === '') {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'At least one contact field is required.'
        ]);
        exit;
    }

    if ($name !== '' && mb_strlen($name) > 255) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Name is too long.'
        ]);
        exit;
    }

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid email address.'
        ]);
        exit;
    }

    if ($email !== '' && mb_strlen($email) > 255) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Email is too long.'
        ]);
        exit;
    }

    if ($phone !== '' && mb_strlen($phone) > 50) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Phone number is too long.'
        ]);
        exit;
    }

    $allowedStatuses = [
        'NEW',
        'CONTACTED',
        'QUALIFIED',
        'PROPOSAL',
        'CONVERTED',
        'LOST'
    ];

    $status = isset($input['status'])
        ? strtoupper(trim((string)$input['status']))
        : $existingLead['status'];

    if (!in_array($status, $allowedStatuses, true)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid lead status.',
            'allowed_statuses' => $allowedStatuses
        ]);
        exit;
    }

    $leadScore = array_key_exists('lead_score', $input)
        ? ($input['lead_score'] === '' || $input['lead_score'] === null ? null : (int)$input['lead_score'])
        : ($existingLead['lead_score'] !== null ? (int)$existingLead['lead_score'] : null);

    if ($leadScore !== null && ($leadScore < 0 || $leadScore > 100)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Lead score must be between 0 and 100.'
        ]);
        exit;
    }

    $botId = isset($input['bot_id']) && $input['bot_id'] !== ''
        ? (int)$input['bot_id']
        : (int)$existingLead['bot_id'];

    if ($botId !== (int)$existingLead['bot_id']) {
        $stmt = $pdo->prepare(
            'SELECT id FROM bots WHERE id = ? AND organization_id = ? LIMIT 1'
        );
        $stmt->execute([$botId, $organizationId]);
        if (!$stmt->fetchColumn()) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'Invalid agent.'
            ]);
            exit;
        }
    }

    $assignedUserId = array_key_exists('assigned_user_id', $input)
        ? ($input['assigned_user_id'] === '' || $input['assigned_user_id'] === null ? null : (int)$input['assigned_user_id'])
        : ($existingLead['assigned_user_id'] !== null ? (int)$existingLead['assigned_user_id'] : null);

    if ($assignedUserId !== null && $assignedUserId !== (int)$existingLead['assigned_user_id']) {
        $stmt = $pdo->prepare(
            'SELECT u.id
             FROM organization_members om
             INNER JOIN users u ON u.id = om.user_id
             WHERE om.organization_id = ?
               AND u.id = ?
               AND u.status = "active"
             LIMIT 1'
        );
        $stmt->execute([$organizationId, $assignedUserId]);
        if (!$stmt->fetchColumn()) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'error' => 'Invalid assignee.'
            ]);
            exit;
        }
    }

    $existingMetadata = !empty($existingLead['metadata'])
        ? json_decode((string)$existingLead['metadata'], true)
        : [];
    if (!is_array($existingMetadata)) {
        $existingMetadata = [];
    }

    $message = isset($input['message']) ? trim((string)$input['message']) : (string)($existingMetadata['message'] ?? '');
    $source = isset($input['source']) ? trim((string)$input['source']) : (string)($existingMetadata['source'] ?? 'dashboard');
    $pageUrl = isset($input['page_url']) ? trim((string)$input['page_url']) : (string)($existingMetadata['page_url'] ?? '');

    $updatedMetadata = array_merge($existingMetadata, [
        'message' => $message,
        'source' => $source,
        'page_url' => $pageUrl
    ]);

    $contactId = ContactService::findOrCreateContact(
        $pdo,
        $organizationId,
        $name !== '' ? $name : null,
        $email !== '' ? $email : null,
        $phone !== '' ? $phone : null,
        $source !== '' ? $source : 'lead',
        $updatedMetadata
    );

    $stmt = $pdo->prepare(
        'UPDATE leads
         SET
            bot_id = :bot_id,
            contact_id = :contact_id,
            name = :name,
            email = :email,
            phone = :phone,
            lead_score = :lead_score,
            status = :status,
            assigned_user_id = :assigned_user_id,
            metadata = :metadata
         WHERE id = :lead_id'
    );

    $stmt->execute([
        ':bot_id' => $botId,
        ':contact_id' => $contactId,
        ':name' => $name !== '' ? $name : null,
        ':email' => $email !== '' ? $email : null,
        ':phone' => $phone !== '' ? $phone : null,
        ':lead_score' => $leadScore,
        ':status' => $status,
        ':assigned_user_id' => $assignedUserId,
        ':metadata' => json_encode($updatedMetadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ':lead_id' => $leadId
    ]);

    echo json_encode([
        'success' => true,
        'lead_id' => $leadId,
        'contact_id' => $contactId,
        'message' => 'Lead updated successfully.'
    ]);

} catch (Throwable $e) {
    error_log('Lead update error: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Unable to update lead.'
    ]);
}
