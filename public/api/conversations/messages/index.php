<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\Channels\ChannelErrorSanitizer;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.view');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require __DIR__ . '/../reply.php';
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);
        exit;
    }

    $conversationId = isset($_GET['conversation_id'])
        ? (int)$_GET['conversation_id']
        : 0;

    if ($conversationId <= 0) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Valid conversation_id is required'
        ]);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    /*
     * Verify that the conversation belongs
     * to a bot owned by the current organization.
     */
    $conversationStmt = $pdo->prepare(
        'SELECT
            c.id,
            c.bot_id,
            b.name AS bot_name,
            c.channel,
            c.session_id,
            c.external_chat_id,
            c.contact_id,
            c.title,
            c.status,
            c.is_read,
            c.sla_status,
            c.sentiment,
            c.has_negative_feedback,
            c.negative_feedback_count,
            c.assigned_user_id,
            u.name AS assigned_user_name,
            c.resolved_at,
            c.resolved_by,
            c.created_at,
            c.updated_at
         FROM conversations c
         INNER JOIN bots b
            ON b.id = c.bot_id
         LEFT JOIN users u
            ON u.id = c.assigned_user_id
         WHERE c.id = ?
           AND b.organization_id = ?
           AND c.deleted_at IS NULL
         LIMIT 1'
    );

    $conversationStmt->execute([
        $conversationId,
        $organizationId
    ]);

    $conversation = $conversationStmt->fetch(PDO::FETCH_ASSOC);

    if (!$conversation) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Conversation not found'
        ]);
        exit;
    }

    // Auto-mark conversation as read only when caller holds conversations.manage permission (Viewers remain strictly read-only)
    $skipMarkRead = isset($_GET['skip_mark_read']) && $_GET['skip_mark_read'] === '1';
    if (!$skipMarkRead && SaaSAuth::hasPermission('conversations.manage') && (int)($conversation['is_read'] ?? 1) === 0) {
        $markReadStmt = $pdo->prepare('UPDATE conversations SET is_read = 1 WHERE id = ? AND deleted_at IS NULL');
        $markReadStmt->execute([$conversationId]);
        $conversation['is_read'] = 1;
    }

    /*
     * Fetch any associated lead for this conversation
     */
    $leadStmt = $pdo->prepare(
        'SELECT 
            l.id,
            l.contact_id,
            l.name,
            l.email,
            l.phone,
            l.lead_score,
            l.status AS lead_status,
            l.assigned_user_id,
            l.metadata,
            l.created_at,
            cont.source AS contact_source,
            u.name AS assignee_name
         FROM leads l
         LEFT JOIN contacts cont ON cont.id = l.contact_id
         LEFT JOIN users u ON u.id = l.assigned_user_id
         WHERE l.conversation_id = ?
         ORDER BY l.id DESC
         LIMIT 1'
    );
    $leadStmt->execute([$conversationId]);
    $lead = $leadStmt->fetch(PDO::FETCH_ASSOC);

    if ($lead) {
        $conversation['lead'] = $lead;
        $conversation['has_lead'] = true;
        $conversation['customer_name'] = !empty($lead['name']) ? trim($lead['name']) : 'Unknown Visitor';
        
        $sourceVal = $lead['contact_source'] ?? '';
        if (isset($lead['metadata'])) {
            $meta = is_string($lead['metadata']) ? json_decode($lead['metadata'], true) : $lead['metadata'];
            if (is_array($meta) && !empty($meta['source'])) {
                $sourceVal = $meta['source'];
            }
        }
        $rawSrc = strtolower((string)$sourceVal);
        if ($conversation['channel'] === 'whatsapp' || str_contains($rawSrc, 'whatsapp')) {
            $conversation['channel'] = 'WhatsApp';
        } elseif ($conversation['channel'] === 'telegram' || str_contains($rawSrc, 'telegram')) {
            $conversation['channel'] = 'Telegram';
        } elseif (str_contains($rawSrc, 'instagram')) {
            $conversation['channel'] = 'Instagram';
        } elseif (str_contains($rawSrc, 'facebook')) {
            $conversation['channel'] = 'Facebook';
        } else {
            $conversation['channel'] = 'Website Chat';
        }
    } else {
        $conversation['lead'] = null;
        $conversation['has_lead'] = false;
        $conversation['customer_name'] = 'Unknown Visitor';
        if ($conversation['channel'] === 'whatsapp') {
            $conversation['channel'] = 'WhatsApp';
        } elseif ($conversation['channel'] === 'telegram') {
            $conversation['channel'] = 'Telegram';
        } else {
            $conversation['channel'] = 'Website Chat';
        }
    }

    // Fetch associated contact
    $contactId = $conversation['contact_id'] ?: ($lead['contact_id'] ?? null);
    $contact = null;
    if ($contactId) {
        $ctStmt = $pdo->prepare('SELECT id, name, email, phone, company, source, tags FROM contacts WHERE id = ? AND organization_id = ? LIMIT 1');
        $ctStmt->execute([$contactId, $organizationId]);
        $contact = $ctStmt->fetch(PDO::FETCH_ASSOC);
    }
    $conversation['contact'] = $contact;
    if ($contact && !empty($contact['name']) && $conversation['customer_name'] === 'Unknown Visitor') {
        $conversation['customer_name'] = trim((string)$contact['name']);
    }

    $hasContactDetails = $contact && (
        trim((string)($contact['name'] ?? '')) !== ''
        || trim((string)($contact['email'] ?? '')) !== ''
        || trim((string)($contact['phone'] ?? '')) !== ''
    );
    $conversation['is_identified'] = (bool)($lead || $hasContactDetails);
    $conversation['is_read'] = (bool)(int)($conversation['is_read'] ?? 1);
    $conversation['has_negative_feedback'] = (bool)(int)($conversation['has_negative_feedback'] ?? 0);
    $conversation['negative_feedback_count'] = (int)($conversation['negative_feedback_count'] ?? 0);

    /*
     * Retrieve the conversation messages.
     */
    $messageStmt = $pdo->prepare(
        'SELECT
            m.id,
            m.role,
            m.content,
            m.token_count,
            m.author_user_id,
            m.is_human,
            m.delivery_status,
            m.delivery_error,
            m.external_message_id,
            u.name AS author_name,
            m.created_at
         FROM messages m
         LEFT JOIN users u ON u.id = m.author_user_id
         WHERE m.conversation_id = ?
         ORDER BY m.id ASC'
    );

    $messageStmt->execute([
        $conversationId
    ]);

    $messages = $messageStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($messages as &$message) {
        $message['id'] = (int)$message['id'];
        if ($message['token_count'] !== null) {
            $message['token_count'] = (int)$message['token_count'];
        }
        $message['is_human'] = (bool)(int)($message['is_human'] ?? 0);
        $message['delivery_status'] = trim((string)($message['delivery_status'] ?? 'sent')) ?: 'sent';
        $rawDeliveryErr = $message['delivery_error'] ?? null;
        $message['delivery_error'] = ($rawDeliveryErr !== null && trim((string)$rawDeliveryErr) !== '')
            ? ChannelErrorSanitizer::sanitize((string)$rawDeliveryErr, [], 500)
            : null;
        $message['external_message_id'] = !empty($message['external_message_id'])
            ? (string)$message['external_message_id']
            : null;
    }
    unset($message);

    $conversation['id'] = (int)$conversation['id'];
    $conversation['bot_id'] = (int)$conversation['bot_id'];

    echo json_encode([
        'success' => true,
        'conversation' => $conversation,
        'messages' => $messages
    ]);

} catch (Throwable $e) {
    error_log('Conversation messages error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load conversation messages.'
    ]);
}
