<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    if (!SaaSAuth::hasPermission('leads.update') && !SaaSAuth::hasPermission('channels.manage') && !SaaSAuth::hasPermission('agents.update')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied']);
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $rawBody = (string) file_get_contents('php://input');
    $input = json_decode($rawBody, true);
    if (!is_array($input)) {
        if (trim($rawBody) !== '' && empty($_POST)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
            exit;
        }
        $input = $_POST;
    }
    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $organizationId = SaaSAuth::organizationId();
    $botId = filter_var($input['bot_id'] ?? null, FILTER_VALIDATE_INT);
    $requestedFormId = isset($input['form_id']) && $input['form_id'] !== null && $input['form_id'] !== ''
        ? filter_var($input['form_id'], FILTER_VALIDATE_INT)
        : null;

    if (!$botId || $botId < 1) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Valid bot_id is required']);
        exit;
    }

    SaaSAuth::requireBotAccess($botId);

    $title = mb_substr(trim((string) ($input['title'] ?? 'Contact Us')), 0, 255);
    $description = mb_substr(trim((string) ($input['description'] ?? '')), 0, 2000);
    $submitBtnText = mb_substr(trim((string) ($input['submit_button_text'] ?? 'Submit')), 0, 100);
    $successMessage = mb_substr(trim((string) ($input['success_message'] ?? 'Thank you! We will get in touch shortly.')), 0, 1000);
    $fields = $input['fields'] ?? [];
    $rawStatus = strtolower(trim((string) ($input['status'] ?? 'published')));
    if (!in_array($rawStatus, ['draft', 'published', 'archived'], true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Invalid form status. Allowed: draft, published, archived']);
        exit;
    }
    $status = $rawStatus;

    if ($title === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Form title is required']);
        exit;
    }
    if ($submitBtnText === '') {
        $submitBtnText = 'Submit';
    }
    if ($successMessage === '') {
        $successMessage = 'Thank you! We will get in touch shortly.';
    }

    if (!is_array($fields) || empty($fields)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'At least one form field is required']);
        exit;
    }
    if (count($fields) > 30) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Forms cannot contain more than 30 fields']);
        exit;
    }

    // Validate each field
    $allowedTypes = ['text', 'email', 'phone', 'dropdown', 'radio', 'checkbox', 'consent'];
    $sanitizedFields = [];
    $seenNames = [];
    $order = 1;

    foreach ($fields as $field) {
        if (!is_array($field)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Invalid field configuration']);
            exit;
        }
        $name = preg_replace('/[^a-zA-Z0-9_]/', '', strtolower(trim((string) ($field['name'] ?? ''))));
        $label = mb_substr(trim((string) ($field['label'] ?? '')), 0, 200);
        $type = strtolower(trim((string) ($field['type'] ?? 'text')));

        if ($name === '' || $label === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'Each field must have a valid name and label']);
            exit;
        }
        if (isset($seenNames[$name])) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => "Duplicate field name '{$name}' is not permitted"]);
            exit;
        }
        $seenNames[$name] = true;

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
            $options = is_array($rawOptions) ? array_values(array_filter(array_map(static fn($o) => mb_substr(trim((string) $o), 0, 120), $rawOptions))) : [];
            if (empty($options)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'error' => "Field '{$label}' must have at least one option"]);
                exit;
            }
        }

        $sanitizedFields[] = [
            'id' => mb_substr(preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($field['id'] ?? ('field_' . $name))) ?: ('field_' . $name), 0, 64),
            'name' => $name,
            'label' => $label,
            'type' => $type,
            'required' => !empty($field['required']),
            'placeholder' => mb_substr(trim((string) ($field['placeholder'] ?? '')), 0, 200),
            'options' => $options,
            'sort_order' => (int) ($field['sort_order'] ?? $order++)
        ];
    }

    $pdo = Database::getConnection();

    // Check if form already exists for this org & bot
    $stmt = $pdo->prepare('SELECT id, version, status FROM lead_forms WHERE bot_id = ? AND organization_id = ? LIMIT 1');
    $stmt->execute([$botId, $organizationId]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($requestedFormId !== null) {
        if (!$existing || (int) $existing['id'] !== (int) $requestedFormId) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Form access denied or does not belong to selected agent']);
            exit;
        }
    }

    $fieldsJson = json_encode($sanitizedFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $pdo->beginTransaction();
    try {
        if ($existing) {
            $formId = (int) $existing['id'];
            $currentVersion = (int) $existing['version'];

            $vCountStmt = $pdo->prepare('SELECT COUNT(*) FROM lead_form_versions WHERE form_id = ?');
            $vCountStmt->execute([$formId]);
            $hasSnapshots = ((int) $vCountStmt->fetchColumn()) > 0;

            $newVersion = ($status === 'published')
                ? ($hasSnapshots ? ($currentVersion + 1) : max(1, $currentVersion))
                : $currentVersion;

            $updStmt = $pdo->prepare(
                'UPDATE lead_forms
                 SET title = ?, description = ?, submit_button_text = ?, success_message = ?, fields = ?, version = ?, status = ?, updated_at = UTC_TIMESTAMP()
                 WHERE id = ? AND organization_id = ?'
            );
            $updStmt->execute([$title, $description, $submitBtnText, $successMessage, $fieldsJson, $newVersion, $status, $formId, $organizationId]);
        } else {
            $newVersion = 1;
            $insStmt = $pdo->prepare(
                'INSERT INTO lead_forms (organization_id, bot_id, title, description, submit_button_text, success_message, fields, version, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insStmt->execute([$organizationId, $botId, $title, $description, $submitBtnText, $successMessage, $fieldsJson, $newVersion, $status]);
            $formId = (int) $pdo->lastInsertId();
        }

        // If published, write immutable version snapshot to lead_form_versions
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
        $pdo->commit();
    } catch (Throwable $txErr) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $txErr;
    }

    echo json_encode([
        'success' => true,
        'form_id' => $formId,
        'bot_id' => $botId,
        'version' => $newVersion,
        'status' => $status,
        'fields_count' => count($sanitizedFields),
        'message' => $status === 'published'
            ? "Lead capture form published (v{$newVersion})."
            : ($status === 'archived' ? 'Lead capture form unpublished / archived.' : 'Lead capture form saved as draft.')
    ]);

} catch (Throwable $e) {
    error_log('Form save error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to save lead capture form.']);
}

