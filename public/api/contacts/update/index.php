<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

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

    $contactId = filter_var($input['contact_id'] ?? null, FILTER_VALIDATE_INT);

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

    // Verify contact belongs to organization
    $stmt = $pdo->prepare(
        'SELECT id, name, email, phone, metadata
         FROM contacts
         WHERE id = ?
           AND organization_id = ?
         LIMIT 1'
    );
    $stmt->execute([$contactId, $organizationId]);
    $existingContact = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$existingContact) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Contact not found.'
        ]);
        exit;
    }

    $name = isset($input['name']) ? trim((string)$input['name']) : (string)($existingContact['name'] ?? '');
    $email = isset($input['email']) ? trim((string)$input['email']) : (string)($existingContact['email'] ?? '');
    $phone = isset($input['phone']) ? trim((string)$input['phone']) : (string)($existingContact['phone'] ?? '');
    $company = isset($input['company']) ? trim((string)$input['company']) : (string)($existingContact['company'] ?? '');
    $tags = isset($input['tags']) ? (is_array($input['tags']) ? $input['tags'] : json_decode((string)$input['tags'], true)) : null;
    $customFields = isset($input['custom_fields']) ? (is_array($input['custom_fields']) ? $input['custom_fields'] : json_decode((string)$input['custom_fields'], true)) : null;

    if ($name === '' && $email === '' && $phone === '' && $company === '') {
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

    $normEmail = ContactService::normalizeEmail($email !== '' ? $email : null);
    $normPhone = ContactService::normalizePhone($phone !== '' ? $phone : null);

    $stmt = $pdo->prepare(
        'UPDATE contacts
         SET
            name = :name,
            email = :email,
            phone = :phone,
            company = :company,
            tags = :tags,
            custom_fields = :custom_fields,
            normalized_email = :normalized_email,
            normalized_phone = :normalized_phone,
            updated_at = CURRENT_TIMESTAMP
         WHERE id = :id
           AND organization_id = :organization_id'
    );

    $stmt->execute([
        ':name' => $name !== '' ? $name : null,
        ':email' => $email !== '' ? $email : null,
        ':phone' => $phone !== '' ? $phone : null,
        ':company' => $company !== '' ? $company : null,
        ':tags' => $tags !== null ? json_encode($tags, JSON_UNESCAPED_UNICODE) : ($existingContact['tags'] ?? null),
        ':custom_fields' => $customFields !== null ? json_encode($customFields, JSON_UNESCAPED_UNICODE) : ($existingContact['custom_fields'] ?? null),
        ':normalized_email' => $normEmail,
        ':normalized_phone' => $normPhone,
        ':id' => $contactId,
        ':organization_id' => $organizationId
    ]);

    // Dispatch webhook for contact.updated
    WebhookService::dispatch('contact.updated', [
        'contact_id' => $contactId,
        'organization_id' => $organizationId,
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'company' => $company,
        'updated_at' => gmdate('Y-m-d\TH:i:s\Z')
    ], $organizationId);

    echo json_encode([
        'success' => true,
        'contact_id' => $contactId,
        'message' => 'Contact updated successfully.'
    ]);

} catch (Throwable $e) {
    error_log('Contact update error: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Unable to update contact.'
    ]);
}
