<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Services\LeadCaptureService;
use App\Services\SystemSettingsService;
use App\Security\RateLimiter;
use App\Security\WidgetSecurity;

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
WidgetSecurity::handlePreflight('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
SystemSettingsService::enforceMaintenance(false);

try {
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

    $clientIp = RateLimiter::getClientIp();
    RateLimiter::enforce('submit_form:' . $clientIp, 20, 3600, false);

    $apiKey = trim((string) ($input['api_key'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? '')));
    $botId = filter_var($input['bot_id'] ?? null, FILTER_VALIDATE_INT);
    $requestedFormId = isset($input['form_id']) && $input['form_id'] !== null && $input['form_id'] !== ''
        ? filter_var($input['form_id'], FILTER_VALIDATE_INT)
        : null;
    $sessionId = mb_substr(trim((string) ($input['session_id'] ?? '')), 0, 128);
    $submissionToken = mb_substr(trim((string) ($input['submission_token'] ?? ($input['idempotency_key'] ?? ''))), 0, 128);
    $pageUrl = mb_substr(trim((string) ($input['page_url'] ?? '')), 0, 1000);
    $formData = (array) ($input['data'] ?? $input['formData'] ?? $input);

    $pdo = Database::getConnection();

    // 1. Resolve & authorize target bot + organization
    $target = LeadCaptureService::resolveTargetBot($pdo, $apiKey, $botId !== false ? (int) $botId : null, true);
    if (empty($target['ok'])) {
        http_response_code((int) $target['status']);
        echo json_encode(['success' => false, 'error' => $target['error']]);
        exit;
    }

    $resolvedBotId = (int) $target['bot_id'];
    $organizationId = (int) $target['organization_id'];

    // 2. Fetch published lead form for bot (never accept cross-bot or unpublished form_id)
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

    if ($requestedFormId !== null && ((int) $requestedFormId <= 0 || (int) $requestedFormId !== (int) $form['id'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Submitted form does not belong to this chatbot']);
        exit;
    }

    $formId = (int) $form['id'];
    $formVersion = (int) $form['version'];
    $fields = json_decode((string) $form['fields'], true) ?: [];

    // 3. Server-side validation against published form schema
    $errors = [];
    $sanitizedData = [];
    $extractedName = null;
    $extractedEmail = null;
    $extractedPhone = null;

    foreach ($fields as $field) {
        $fName = $field['name'] ?? '';
        $fLabel = $field['label'] ?? $fName;
        $fType = strtolower((string) ($field['type'] ?? 'text'));
        $isRequired = !empty($field['required']);
        $value = $formData[$fName] ?? ($formData['field_' . $fName] ?? null);

        if ($value !== null && is_string($value)) {
            $value = trim($value);
        }

        if ($fType === 'consent' || $fType === 'checkbox') {
            $isAccepted = ($value === true || $value === '1' || $value === 1 || $value === 'on' || $value === 'true' || $value === 'yes');
            if ($isRequired && !$isAccepted) {
                $errors[$fName] = "You must confirm '{$fLabel}' to proceed.";
                continue;
            }
            $value = $isAccepted;
        } elseif ($isRequired && ($value === null || $value === '' || (is_array($value) && empty($value)))) {
            $errors[$fName] = "The field '{$fLabel}' is required.";
            continue;
        } elseif ($value === null || $value === '') {
            $sanitizedData[$fName] = null;
            continue;
        } elseif (!is_scalar($value)) {
            $errors[$fName] = "Invalid value for '{$fLabel}'.";
            continue;
        } else {
            $strVal = mb_substr(trim((string) $value), 0, 2000);
            if ($fType === 'email') {
                if (mb_strlen($strVal) > 255 || !filter_var($strVal, FILTER_VALIDATE_EMAIL)) {
                    $errors[$fName] = "Please provide a valid email address for '{$fLabel}'.";
                    continue;
                }
                $extractedEmail = $strVal;
            } elseif ($fType === 'phone') {
                $digits = preg_replace('/\D+/', '', $strVal) ?? '';
                if (mb_strlen($strVal) > 50 || strlen($digits) < 6) {
                    $errors[$fName] = "Please provide a valid phone number for '{$fLabel}'.";
                    continue;
                }
                $extractedPhone = $strVal;
            } elseif (in_array($fType, ['dropdown', 'radio'], true)) {
                $allowedOptions = (array) ($field['options'] ?? []);
                if (!empty($allowedOptions) && !in_array($strVal, $allowedOptions, true)) {
                    $errors[$fName] = "Selected value for '{$fLabel}' is invalid.";
                    continue;
                }
            }
            $value = $strVal;
        }

        if (in_array($fName, ['name', 'full_name'], true) || $fType === 'name') {
            $extractedName = is_string($value) ? mb_substr($value, 0, 255) : null;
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

    // 4. Duplicate submission protection (atomic token + payload fingerprint)
    $fpSource = json_encode([
        'form_id' => $formId,
        'bot_id' => $resolvedBotId,
        'session_id' => $sessionId,
        'data' => $sanitizedData,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    $payloadFingerprint = hash('sha256', $fpSource);

    if (!LeadCaptureService::claimSubmissionDedupLock($pdo, $resolvedBotId, $formId, $submissionToken, $payloadFingerprint)) {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'duplicate' => true,
            'error' => 'Duplicate form submission detected. Your inquiry was already received.'
        ]);
        exit;
    }

    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000);

    // 5. Persist via canonical shared LeadCaptureService pipeline
    $captured = LeadCaptureService::captureLead($pdo, [
        'organization_id' => $organizationId,
        'bot_id' => $resolvedBotId,
        'session_id' => $sessionId,
        'name' => $extractedName,
        'email' => $extractedEmail,
        'phone' => $extractedPhone,
        'source' => 'lead_form',
        'form_id' => $formId,
        'form_version' => $formVersion,
        'submission_data' => $sanitizedData,
        'submission_token' => $submissionToken,
        'payload_fingerprint' => $payloadFingerprint,
        'client_ip' => $clientIp,
        'user_agent' => $userAgent,
        'contact_metadata' => $sanitizedData,
        'lead_metadata' => [
            'source' => 'lead_form',
            'form_id' => $formId,
            'form_version' => $formVersion,
            'page_url' => $pageUrl,
            'submission' => $sanitizedData
        ],
    ]);

    echo json_encode([
        'success' => true,
        'message' => $form['success_message'] ?: 'Thank you! Your information has been submitted.',
        'submission_id' => $captured['submission_id'],
        'form_id' => $formId,
        'form_version' => $formVersion,
        'lead_id' => $captured['lead_id'],
        'contact_id' => $captured['contact_id'],
        'conversation_id' => $captured['conversation_id']
    ]);

} catch (Throwable $e) {
    error_log('Form submission error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to process form submission. Please try again.']);
}

