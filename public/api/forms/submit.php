<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Services\ContactService;
use App\Services\SystemSettingsService;
use App\Services\WebhookService;
use App\Security\RateLimiter;

header('Content-Type: application/json; charset=utf-8');
SystemSettingsService::enforceMaintenance(false);

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $clientIp = RateLimiter::getClientIp();
    RateLimiter::enforce('submit_form:' . $clientIp, 20, 3600, false);

    $apiKey = trim((string) ($input['api_key'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? '')));
    $botId = filter_var($input['bot_id'] ?? null, FILTER_VALIDATE_INT);
    $sessionId = trim((string) ($input['session_id'] ?? ''));
    $formData = (array) ($input['data'] ?? $input['formData'] ?? $input);

    $pdo = Database::getConnection();

    // 1. Resolve bot & organization
    $botRow = null;
    if ($apiKey !== '') {
        $bStmt = $pdo->prepare(
            'SELECT k.bot_id, b.organization_id, b.name as bot_name
             FROM api_keys k
             INNER JOIN bots b ON b.id = k.bot_id
             WHERE k.public_key = :key AND k.status = "active"
             LIMIT 1'
        );
        $bStmt->execute([':key' => $apiKey]);
        $botRow = $bStmt->fetch(PDO::FETCH_ASSOC);
    } elseif ($botId && (\App\Auth\SaaSAuth::isLoggedIn() || \App\Auth\AdminAuth::check())) {
        if (\App\Auth\AdminAuth::check()) {
            $bStmt = $pdo->prepare('SELECT id as bot_id, organization_id, name as bot_name FROM bots WHERE id = ? LIMIT 1');
            $bStmt->execute([$botId]);
            $botRow = $bStmt->fetch(PDO::FETCH_ASSOC);
        } else {
            $orgId = \App\Auth\SaaSAuth::organizationId();
            $bStmt = $pdo->prepare('SELECT id as bot_id, organization_id, name as bot_name FROM bots WHERE id = ? AND organization_id = ? LIMIT 1');
            $bStmt->execute([$botId, $orgId]);
            $botRow = $bStmt->fetch(PDO::FETCH_ASSOC);
        }
    }

    if (!$botRow) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'API key or authorized session is required']);
        exit;
    }

    $resolvedBotId = (int) $botRow['bot_id'];
    $organizationId = (int) $botRow['organization_id'];

    // 2. Fetch published lead form for bot
    $fStmt = $pdo->prepare(
        'SELECT id, version, fields, submit_button_text, success_message, status
         FROM lead_forms
         WHERE bot_id = ? AND organization_id = ? AND status = "published"
         LIMIT 1'
    );
    $fStmt->execute([$resolvedBotId, $organizationId]);
    $form = $fStmt->fetch(PDO::FETCH_ASSOC);

    if (!$form) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'No active published lead form found for this chatbot']);
        exit;
    }

    $formId = (int) $form['id'];
    $formVersion = (int) $form['version'];
    $fields = json_decode((string) $form['fields'], true) ?: [];

    // 3. Server-side validation against form fields schema
    $errors = [];
    $sanitizedData = [];
    $extractedName = null;
    $extractedEmail = null;
    $extractedPhone = null;

    foreach ($fields as $field) {
        $fName = $field['name'] ?? '';
        $fLabel = $field['label'] ?? $fName;
        $fType = $field['type'] ?? 'text';
        $isRequired = !empty($field['required']);
        $value = $formData[$fName] ?? ($formData['field_' . $fName] ?? null);

        if ($value !== null && is_string($value)) {
            $value = trim($value);
        }

        // Required check
        if ($isRequired && ($value === null || $value === '' || (is_array($value) && empty($value)))) {
            $errors[$fName] = "The field '{$fLabel}' is required.";
            continue;
        }

        if ($value === null || $value === '') {
            $sanitizedData[$fName] = null;
            continue;
        }

        // Type specific validation
        if ($fType === 'email') {
            if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $errors[$fName] = "Please provide a valid email address for '{$fLabel}'.";
                continue;
            }
            $extractedEmail = (string) $value;
        } elseif ($fType === 'phone') {
            $extractedPhone = (string) $value;
        } elseif ($fType === 'consent') {
            $isAccepted = ($value === true || $value === '1' || $value === 1 || $value === 'on' || $value === 'true');
            if ($isRequired && !$isAccepted) {
                $errors[$fName] = "You must agree to '{$fLabel}' to proceed.";
                continue;
            }
            $value = $isAccepted ? true : false;
        } elseif (in_array($fType, ['dropdown', 'radio'], true)) {
            $allowedOptions = (array) ($field['options'] ?? []);
            if (!empty($allowedOptions) && !in_array((string)$value, $allowedOptions, true)) {
                $errors[$fName] = "Selected value for '{$fLabel}' is invalid.";
                continue;
            }
        }

        if ($fName === 'name' || $fType === 'name') {
            $extractedName = (string) $value;
        }

        $sanitizedData[$fName] = $value;
    }

    if (!empty($errors)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Validation failed for one or more fields.',
            'validation_errors' => $errors
        ]);
        exit;
    }

    // 4. Resolve conversation if session_id provided
    $conversationId = null;
    if ($sessionId !== '') {
        $cStmt = $pdo->prepare('SELECT id FROM conversations WHERE bot_id = ? AND session_id = ? LIMIT 1');
        $cStmt->execute([$resolvedBotId, $sessionId]);
        $convo = $cStmt->fetch(PDO::FETCH_ASSOC);
        if ($convo) {
            $conversationId = (int) $convo['id'];
        }
    }

    // 5. Contact Deduplication via ContactService
    $contactId = ContactService::findOrCreateContact(
        $pdo,
        $organizationId,
        $extractedName,
        $extractedEmail,
        $extractedPhone,
        'form_submission',
        $sanitizedData
    );

    // 6. Create Lead Record
    $lStmt = $pdo->prepare(
        'INSERT INTO leads (bot_id, contact_id, conversation_id, name, email, phone, status, metadata)
         VALUES (?, ?, ?, ?, ?, ?, "NEW", ?)'
    );
    $lStmt->execute([
        $resolvedBotId,
        $contactId,
        $conversationId,
        $extractedName,
        $extractedEmail,
        $extractedPhone,
        json_encode([
            'source' => 'lead_form',
            'form_id' => $formId,
            'form_version' => $formVersion,
            'submission' => $sanitizedData
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    ]);
    $leadId = (int) $pdo->lastInsertId();

    // 7. Store Submission in lead_form_submissions
    $subStmt = $pdo->prepare(
        'INSERT INTO lead_form_submissions (form_id, form_version, organization_id, bot_id, contact_id, lead_id, conversation_id, submission_data, ip_address, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $subStmt->execute([
        $formId,
        $formVersion,
        $organizationId,
        $resolvedBotId,
        $contactId,
        $leadId,
        $conversationId,
        json_encode($sanitizedData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $clientIp,
        substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500)
    ]);
    $submissionId = (int) $pdo->lastInsertId();

    // 8. If conversation active, link contact_id
    if ($conversationId !== null && $contactId !== null) {
        $updConvo = $pdo->prepare('UPDATE conversations SET contact_id = COALESCE(contact_id, ?) WHERE id = ?');
        $updConvo->execute([$contactId, $conversationId]);
    }

    // 9. Dispatch Webhook Events
    WebhookService::dispatch('lead.created', [
        'lead_id' => $leadId,
        'contact_id' => $contactId,
        'form_id' => $formId,
        'form_version' => $formVersion,
        'name' => $extractedName,
        'email' => $extractedEmail,
        'phone' => $extractedPhone,
        'source' => 'lead_form',
        'data' => $sanitizedData,
        'created_at' => gmdate('Y-m-d\TH:i:s\Z')
    ], $organizationId);

    echo json_encode([
        'success' => true,
        'message' => $form['success_message'] ?: 'Thank you! Your information has been submitted.',
        'submission_id' => $submissionId,
        'form_id' => $formId,
        'form_version' => $formVersion,
        'lead_id' => $leadId,
        'contact_id' => $contactId
    ]);

} catch (Throwable $e) {
    error_log('Form submission error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

