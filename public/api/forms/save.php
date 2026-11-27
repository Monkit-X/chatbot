<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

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

    $organizationId = SaaSAuth::organizationId();
    $botId = filter_var($input['bot_id'] ?? null, FILTER_VALIDATE_INT);

    if (!$botId || $botId < 1) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid bot_id is required']);
        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    $title = trim((string) ($input['title'] ?? 'Contact Us'));
    $description = trim((string) ($input['description'] ?? ''));
    $submitBtnText = trim((string) ($input['submit_button_text'] ?? 'Submit'));
    $successMessage = trim((string) ($input['success_message'] ?? 'Thank you! We will get in touch shortly.'));
    $fields = $input['fields'] ?? [];
    $status = in_array($input['status'] ?? '', ['draft', 'published', 'archived'], true) ? $input['status'] : 'published';

    if (!is_array($fields) || empty($fields)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'At least one form field is required']);
        exit;
    }

    // Validate each field
    $allowedTypes = ['text', 'email', 'phone', 'dropdown', 'radio', 'checkbox', 'consent'];
    $sanitizedFields = [];
    $order = 1;

    foreach ($fields as $field) {
        $name = preg_replace('/[^a-zA-Z0-9_]/', '', strtolower(trim((string) ($field['name'] ?? ''))));
        $label = trim((string) ($field['label'] ?? ''));
        $type = strtolower(trim((string) ($field['type'] ?? 'text')));

        if ($name === '' || $label === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Each field must have a valid name and label']);
            exit;
        }

        if (!in_array($type, $allowedTypes, true)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => "Invalid field type '{$type}'. Allowed: " . implode(', ', $allowedTypes)]);
            exit;
        }

        $options = [];
        if (in_array($type, ['dropdown', 'radio'], true)) {
            $rawOptions = $field['options'] ?? [];
            if (is_string($rawOptions)) {
                $rawOptions = array_map('trim', explode(',', $rawOptions));
            }
            $options = is_array($rawOptions) ? array_values(array_filter(array_map('trim', $rawOptions))) : [];
        }

        $sanitizedFields[] = [
            'id' => $field['id'] ?? ('field_' . $name),
            'name' => $name,
            'label' => $label,
            'type' => $type,
            'required' => !empty($field['required']),
            'placeholder' => trim((string) ($field['placeholder'] ?? '')),
            'options' => $options,
            'sort_order' => (int) ($field['sort_order'] ?? $order++)
        ];
    }

    $pdo = Database::getConnection();

    // Check if form already exists
    $stmt = $pdo->prepare('SELECT id, version, status FROM lead_forms WHERE bot_id = ? AND organization_id = ? LIMIT 1');
    $stmt->execute([$botId, $organizationId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    $fieldsJson = json_encode($sanitizedFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($existing) {
        $formId = (int) $existing['id'];
        $currentVersion = (int) $existing['version'];
        $newVersion = ($status === 'published') ? ($currentVersion + 1) : $currentVersion;

        $updStmt = $pdo->prepare(
            'UPDATE lead_forms
             SET title = ?, description = ?, submit_button_text = ?, success_message = ?, fields = ?, version = ?, status = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?'
        );
        $updStmt->execute([$title, $description, $submitBtnText, $successMessage, $fieldsJson, $newVersion, $status, $formId]);
    } else {
        $newVersion = 1;
        $insStmt = $pdo->prepare(
            'INSERT INTO lead_forms (organization_id, bot_id, title, description, submit_button_text, success_message, fields, version, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insStmt->execute([$organizationId, $botId, $title, $description, $submitBtnText, $successMessage, $fieldsJson, $newVersion, $status]);
        $formId = (int) $pdo->lastInsertId();
    }

    // If published, write version snapshot to lead_form_versions
    if ($status === 'published') {
        $verStmt = $pdo->prepare(
            'INSERT INTO lead_form_versions (form_id, version, fields_schema, submit_button_text, success_message)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                 fields_schema = VALUES(fields_schema),
                 submit_button_text = VALUES(submit_button_text),
                 success_message = VALUES(success_message)'
        );
        $verStmt->execute([$formId, $newVersion, $fieldsJson, $submitBtnText, $successMessage]);
    }

    echo json_encode([
        'success' => true,
        'form_id' => $formId,
        'bot_id' => $botId,
        'version' => $newVersion,
        'status' => $status,
        'fields_count' => count($sanitizedFields),
        'message' => 'Lead capture form saved successfully.'
    ]);

} catch (Throwable $e) {
    error_log('Form save error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

