<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Database\Database;
use App\Services\LeadCaptureService;
use App\Services\SystemSettingsService;
use App\Security\RateLimiter;
use App\Security\WidgetSecurity;

WidgetSecurity::handlePreflight('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
SystemSettingsService::enforceMaintenance(false);

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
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
            'error' => 'Invalid JSON'
        ]);
        exit;
    }

    // Rate Limiting: max 10 lead submissions per hour per IP
    $clientIp = RateLimiter::getClientIp();
    $rateLimitKey = 'submit_lead:' . $clientIp;
    RateLimiter::enforce($rateLimitKey, 10, 3600, false);

    $apiKey = trim((string)($input['api_key'] ?? ''));
    $sessionId = trim((string)($input['session_id'] ?? ''));
    $name = trim((string)($input['name'] ?? ''));
    $email = trim((string)($input['email'] ?? ''));
    $phone = trim((string)($input['phone'] ?? ''));
    $message = trim((string)($input['message'] ?? ''));
    $source = trim((string)($input['source'] ?? 'widget'));

    if ($apiKey === '') {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid API key'
        ]);
        exit;
    }

    if ($name === '' && $email === '' && $phone === '') {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'At least one contact field is required'
        ]);
        exit;
    }

    if ($name !== '' && mb_strlen($name) > 255) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Name is too long'
        ]);
        exit;
    }

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid email address'
        ]);
        exit;
    }

    if ($email !== '' && mb_strlen($email) > 255) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Email is too long'
        ]);
        exit;
    }

    if ($phone !== '' && mb_strlen($phone) > 50) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Phone number is too long'
        ]);
        exit;
    }

    if ($message !== '' && mb_strlen($message) > 5000) {
        http_response_code(422);
        echo json_encode([
            'success' => false,
            'error' => 'Message is too long'
        ]);
        exit;
    }

    $db = Database::getConnection();

    /*
     * Resolve & authorize public API key -> bot & organization via shared LeadCaptureService.
     */
    $target = LeadCaptureService::resolveTargetBot($db, $apiKey, null, true);
    if (empty($target['ok'])) {
        http_response_code((int) $target['status']);
        echo json_encode([
            'success' => false,
            'error' => $target['error']
        ]);
        exit;
    }

    $botId = (int) $target['bot_id'];
    $organizationId = (int) $target['organization_id'];

    $submissionToken = mb_substr(trim((string) ($input['submission_token'] ?? ($input['idempotency_key'] ?? ''))), 0, 128);
    if ($submissionToken !== '') {
        $fp = hash('sha256', json_encode(['bot_id' => $botId, 'session_id' => $sessionId, 'email' => $email, 'phone' => $phone, 'source' => $source]) ?: '');
        if (!LeadCaptureService::claimSubmissionDedupLock($db, $botId, 0, $submissionToken, $fp)) {
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'duplicate' => true,
                'error' => 'Duplicate submission detected.'
            ]);
            exit;
        }
    }

    /*
     * Store additional lead information in metadata JSON through shared LeadCaptureService.
     */
    $metadata = [
        'message' => $message,
        'source' => $source,
        'page_url' => trim((string)($input['page_url'] ?? '')),
        'user_agent' => substr(
            (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
            0,
            1000
        ),
    ];

    $captured = LeadCaptureService::captureLead($db, [
        'organization_id' => $organizationId,
        'bot_id' => $botId,
        'session_id' => $sessionId,
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'source' => $source !== '' ? $source : 'widget',
        'client_ip' => $clientIp,
        'user_agent' => $metadata['user_agent'],
        'contact_metadata' => $metadata,
        'lead_metadata' => $metadata,
    ]);

    echo json_encode([
        'success' => true,
        'lead_id' => $captured['lead_id'],
        'contact_id' => $captured['contact_id'],
        'conversation_id' => $captured['conversation_id'],
        'message' => 'Lead submitted successfully'
    ]);

} catch (Throwable $e) {
    error_log(
        'Lead submission error: ' . $e->getMessage()
    );

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Unable to submit lead'
    ]);
}