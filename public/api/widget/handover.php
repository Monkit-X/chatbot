<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Database\Database;
use App\Security\RateLimiter;
use App\Security\WidgetSecurity;
use App\Services\AutomationEngine;
use App\Services\NotificationService;
use App\Services\SettingsService;
use App\Services\SubscriptionEntitlementService;
use App\Services\SystemSettingsService;
use App\Services\TeamService;
use App\Services\WebhookService;
use App\Services\WidgetSettingsService;

WidgetSecurity::handlePreflight('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
WidgetSecurity::emitPermittedOriginOnError('POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);
header('Content-Type: application/json; charset=utf-8');
SystemSettingsService::enforceMaintenance(false);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'Method not allowed',
    ]);
    exit;
}

try {
    $clientIp = RateLimiter::getClientIp();
    $ipLimit = RateLimiter::limitFor('rate_limit_chat_rpm', 30);
    RateLimiter::enforce('widget_handover_ip:' . $clientIp, $ipLimit, 60, false);

    $rawBody = file_get_contents('php://input');
    $input = json_decode($rawBody ?: '', true);
    if (!is_array($input)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid JSON payload',
        ]);
        exit;
    }

    $apiKey = trim((string) ($input['api_key'] ?? ($input['key'] ?? ($_SERVER['HTTP_X_API_KEY'] ?? ''))));
    $sessionId = trim((string) ($input['session_id'] ?? ''));
    $clientConversationId = isset($input['conversation_id']) ? (int) $input['conversation_id'] : 0;

    if ($apiKey === '' || $sessionId === '' || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $sessionId)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Valid API key and session_id are required',
        ]);
        exit;
    }

    RateLimiter::enforce('widget_handover_sess:' . sha1($apiKey . '|' . $sessionId), 15, 60, false);

    $pdo = Database::getConnection();

    $botStmt = $pdo->prepare(
        'SELECT
            b.id AS bot_id,
            b.organization_id,
            b.name AS bot_name,
            b.status AS bot_status,
            b.deleted_at AS bot_deleted_at,
            b.welcome_message,
            b.widget_settings
         FROM api_keys ak
         INNER JOIN bots b ON b.id = ak.bot_id
         WHERE ak.public_key = ?
           AND ak.status = "active"
         LIMIT 1'
    );
    $botStmt->execute([$apiKey]);
    $botRow = $botStmt->fetch(PDO::FETCH_ASSOC);

    if (!$botRow) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid or inactive API key',
        ]);
        exit;
    }

    $botId = (int) $botRow['bot_id'];
    $organizationId = (int) ($botRow['organization_id'] ?? 0);
    $botName = (string) ($botRow['bot_name'] ?? 'AI Assistant');

    WidgetSecurity::enforceCorsAndOrigin($pdo, $botId, 'POST, OPTIONS', WidgetSecurity::DEFAULT_ALLOWED_HEADERS);

    if ($botRow['bot_deleted_at'] !== null || ($botRow['bot_status'] ?? '') !== 'active') {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'This assistant is currently unavailable.',
        ]);
        exit;
    }

    if ($organizationId > 0) {
        $sub = SubscriptionEntitlementService::getSubscription($pdo, $organizationId);
        if (!SubscriptionEntitlementService::isSubscriptionOperational($sub)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'Subscription inactive or expired.',
            ]);
            exit;
        }
        $entitlement = SubscriptionEntitlementService::canAccessFeature($pdo, $organizationId, 'human_handover');
        if (empty($entitlement['allowed'])) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'Human handover is not available on the current plan.',
                'code' => 'FEATURE_RESTRICTED',
            ]);
            exit;
        }
    }

    $rawSettings = !empty($botRow['widget_settings']) && is_string($botRow['widget_settings'])
        ? (json_decode($botRow['widget_settings'], true) ?: [])
        : [];
    $normalizedSettings = WidgetSettingsService::normalize(
        $rawSettings,
        $botName,
        (string) ($botRow['welcome_message'] ?? '')
    );

    if (empty($normalizedSettings['handover_enabled'])) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'Human handover is not enabled for this assistant.',
            'code' => 'HANDOVER_DISABLED',
        ]);
        exit;
    }

    if ($organizationId <= 0) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'Workspace configuration incomplete.',
        ]);
        exit;
    }

    $pdo->beginTransaction();

    $convoStmt = $pdo->prepare(
        'SELECT
            c.id,
            c.bot_id,
            c.session_id,
            c.status,
            c.assigned_user_id,
            c.human_handover_at
         FROM conversations c
         WHERE c.bot_id = ?
           AND c.session_id = ?
           AND c.deleted_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );
    $convoStmt->execute([$botId, $sessionId]);
    $conversation = $convoStmt->fetch(PDO::FETCH_ASSOC);

    $justCreated = false;
    if (!$conversation) {
        if ($clientConversationId > 0) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'error' => 'Conversation not found for this session.',
            ]);
            exit;
        }

        $insStmt = $pdo->prepare(
            'INSERT INTO conversations (bot_id, session_id, title, status, is_read)
             VALUES (?, ?, ?, "open", 0)'
        );
        $insStmt->execute([$botId, $sessionId, 'Human Agent Request']);
        $conversationId = (int) $pdo->lastInsertId();
        $currentStatus = 'open';
        $previousAssignee = null;
        $justCreated = true;
    } else {
        $conversationId = (int) $conversation['id'];
        if ($clientConversationId > 0 && $clientConversationId !== $conversationId) {
            $pdo->rollBack();
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'error' => 'Session mismatch for conversation.',
            ]);
            exit;
        }
        $currentStatus = (string) ($conversation['status'] ?? 'open');
        $previousAssignee = $conversation['assigned_user_id'] !== null ? (int) $conversation['assigned_user_id'] : null;
    }

    $alreadyActive = ($currentStatus === 'human');
    $changedStatus = !$alreadyActive;
    $targetAssignee = $previousAssignee;
    $unassignedFallback = false;

    if ($alreadyActive) {
        $agentConnected = ($previousAssignee !== null && $previousAssignee > 0);
    } else {
        $targetAssignee = null;
        if ($previousAssignee !== null && $previousAssignee > 0) {
            $existingCap = TeamService::getMemberCapacityState($pdo, $organizationId, $previousAssignee, true, null);
            if (
                $existingCap !== null
                && $existingCap['is_available']
                && !$existingCap['at_capacity']
                && TeamService::userHasRolePermission($pdo, (int) $existingCap['role_id'], 'conversations.manage')
                && TeamService::canMemberAccessBot($pdo, $organizationId, $previousAssignee, $botId)
            ) {
                $targetAssignee = $previousAssignee;
            }
        }

        if ($targetAssignee === null) {
            $resolvedAuto = AutomationEngine::resolveAssignee(
                ['mode' => 'round_robin'],
                $organizationId,
                "conv_handover_{$organizationId}",
                ['bot_id' => $botId]
            );
            if ($resolvedAuto !== null && $resolvedAuto > 0) {
                $targetAssignee = $resolvedAuto;
            } else {
                $unassignedFallback = true;
            }
        }

        $updStmt = $pdo->prepare(
            'UPDATE conversations
             SET
                status = "human",
                assigned_user_id = ?,
                human_handover_at = COALESCE(human_handover_at, CURRENT_TIMESTAMP),
                is_read = 0,
                resolved_at = NULL,
                resolved_by = NULL,
                updated_at = CURRENT_TIMESTAMP
             WHERE id = ?
               AND deleted_at IS NULL'
        );
        $updStmt->execute([$targetAssignee, $conversationId]);
        $agentConnected = ($targetAssignee !== null && $targetAssignee > 0);
    }

    try {
        $vsStmt = $pdo->prepare(
            'INSERT INTO visitor_sessions
                (organization_id, bot_id, session_id, ip_address, first_seen_at, last_seen_at)
             VALUES
                (?, ?, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE
                ip_address = VALUES(ip_address),
                last_seen_at = CURRENT_TIMESTAMP'
        );
        $vsStmt->execute([$organizationId, $botId, $sessionId, $clientIp]);
    } catch (Throwable $vsErr) {
        error_log('[WidgetHandover] visitor_sessions upsert skipped: ' . $vsErr->getMessage());
    }

    $pdo->commit();

    if ($changedStatus) {
        try {
            SettingsService::logAudit(
                $pdo,
                $organizationId,
                null,
                'conversation.handover',
                'conversation',
                $conversationId,
                [
                    'conversation_id' => $conversationId,
                    'bot_id' => $botId,
                    'previous_status' => $currentStatus,
                    'assigned_user_id' => $targetAssignee,
                    'unassigned_fallback' => $unassignedFallback,
                    'source' => 'widget_handover',
                ]
            );
        } catch (Throwable $auditErr) {
            error_log('[WidgetHandover] audit log failed: ' . $auditErr->getMessage());
        }

        try {
            if ($unassignedFallback) {
                NotificationService::notifyUnassignedHumanHandover(
                    $pdo,
                    $organizationId,
                    $conversationId,
                    $botId,
                    $botName,
                    null,
                    'widget_handover',
                    $currentStatus,
                    $previousAssignee
                );
            } elseif ($targetAssignee !== null && $targetAssignee !== $previousAssignee) {
                NotificationService::notifyConversationAssigned(
                    $pdo,
                    $organizationId,
                    $conversationId,
                    $botId,
                    $botName,
                    $targetAssignee,
                    $previousAssignee,
                    null,
                    'widget_handover'
                );
            }
        } catch (Throwable $notifErr) {
            error_log('[WidgetHandover] notification dispatch failed: ' . $notifErr->getMessage());
        }

        try {
            if ($justCreated) {
                $createdPayload = [
                    'conversation_id' => $conversationId,
                    'bot_id' => $botId,
                    'session_id' => $sessionId,
                    'title' => 'Human Agent Request',
                    'status' => 'human',
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ];
                WebhookService::dispatch('conversation.created', $createdPayload, $organizationId);
                AutomationEngine::handleEvent('conversation.created', $createdPayload, $organizationId);
            }

            $statusPayload = [
                'conversation_id' => $conversationId,
                'bot_id' => $botId,
                'status' => 'human',
                'resolved_by' => null,
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
            WebhookService::dispatch('conversation.status_changed', $statusPayload, $organizationId);
            AutomationEngine::handleEvent('conversation.status_changed', $statusPayload, $organizationId);
        } catch (Throwable $eventErr) {
            error_log('[WidgetHandover] webhook/automation dispatch failed: ' . $eventErr->getMessage());
        }
    }

    echo json_encode([
        'success' => true,
        'already_active' => $alreadyActive,
        'conversation_id' => $conversationId,
        'status' => 'human',
        'handover_state' => $agentConnected ? 'agent_connected' : 'waiting_for_agent',
        'agent_connected' => $agentConnected,
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[WidgetHandover] error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Unable to process human agent request right now.',
    ]);
}
