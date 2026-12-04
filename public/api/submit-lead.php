<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Database\Database;
use App\Services\ContactService;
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
     * Resolve public API key -> bot & organization.
     */
    $stmt = $db->prepare(
        'SELECT k.bot_id, b.organization_id
         FROM api_keys k
         INNER JOIN bots b ON b.id = k.bot_id
         WHERE k.public_key = :public_key
           AND k.status = "active"
         LIMIT 1'
    );

    $stmt->execute([
        ':public_key' => $apiKey
    ]);

    $apiKeyRow = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$apiKeyRow) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid API key'
        ]);
        exit;
    }

    $botId = (int)$apiKeyRow['bot_id'];
    $organizationId = (int)$apiKeyRow['organization_id'];

    WidgetSecurity::enforceCorsAndOrigin($db, $botId, 'POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);

    /*
     * Verify the conversation belongs to this bot.
     */
    $conversationId = null;

    if ($sessionId !== '') {
        $stmt = $db->prepare(
            'SELECT id
             FROM conversations
             WHERE bot_id = :bot_id
               AND session_id = :session_id
             ORDER BY id DESC
             LIMIT 1'
        );

        $stmt->execute([
            ':bot_id' => $botId,
            ':session_id' => $sessionId
        ]);

        $conversation = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($conversation) {
            $conversationId = (int)$conversation['id'];
        }
    }

    /*
     * Store additional lead information in metadata JSON.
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

    $contactId = ContactService::findOrCreateContact(
        $db,
        $organizationId,
        $name !== '' ? $name : null,
        $email !== '' ? $email : null,
        $phone !== '' ? $phone : null,
        $source !== '' ? $source : 'widget',
        $metadata
    );

    $stmt = $db->prepare(
        'INSERT INTO leads
            (bot_id, contact_id, conversation_id, name, email, phone, metadata)
         VALUES
            (:bot_id, :contact_id, :conversation_id, :name, :email, :phone, :metadata)'
    );

    $stmt->execute([
        ':bot_id' => $botId,
        ':contact_id' => $contactId,
        ':conversation_id' => $conversationId,
        ':name' => $name !== '' ? $name : null,
        ':email' => $email !== '' ? $email : null,
        ':phone' => $phone !== '' ? $phone : null,
        ':metadata' => json_encode(
            $metadata,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ),
    ]);

    $leadId = (int)$db->lastInsertId();

    // Dispatch webhook event for lead.created
    \App\Services\WebhookService::dispatch('lead.created', [
        'lead_id' => $leadId,
        'contact_id' => $contactId,
        'conversation_id' => $conversationId,
        'bot_id' => $botId,
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'source' => $source,
        'score' => 0,
        'created_at' => gmdate('Y-m-d\TH:i:s\Z')
    ], $organizationId);

    // Trigger automation rules for lead.created
    \App\Services\AutomationEngine::handleEvent('lead.created', [
        'lead_id' => $leadId,
        'contact_id' => $contactId,
        'conversation_id' => $conversationId,
        'bot_id' => $botId,
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'source' => $source,
        'score' => 0,
        'status' => 'NEW',
        'created_at' => gmdate('Y-m-d\TH:i:s\Z')
    ], $organizationId);

    echo json_encode([
        'success' => true,
        'lead_id' => $leadId,
        'contact_id' => $contactId,
        'conversation_id' => $conversationId,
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