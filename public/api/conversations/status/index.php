<?php

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\AutomationEngine;
use App\Services\NotificationService;
use App\Services\SettingsService;
use App\Services\TeamService;

header('Content-Type: application/json');

try {

    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('conversations.manage');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);

        echo json_encode([
            'success' => false,
            'error' => 'Method not allowed'
        ]);

        exit;
    }

    $input =
        json_decode(
            file_get_contents('php://input'),
            true
        );

    if (!is_array($input)) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Invalid JSON payload'
        ]);

        exit;
    }

    SaaSAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

    $conversationId =
        isset($input['conversation_id'])
            ? (int) $input['conversation_id']
            : 0;

    $action =
        isset($input['action'])
            ? trim((string) $input['action'])
            : '';

    if ($conversationId <= 0) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Valid conversation_id is required'
        ]);

        exit;
    }

    $validActions = ['resolve', 'reopen', 'handover', 'transfer_to_human', 'return_to_ai', 'mark_read', 'mark_unread'];
    if (!in_array($action, $validActions, true)) {
        http_response_code(400);

        echo json_encode([
            'success' => false,
            'error' => 'Action must be one of: ' . implode(', ', $validActions)
        ]);

        exit;
    }

    $pdo = Database::getConnection();

    $organizationId =
        SaaSAuth::organizationId();

    $userId =
        SaaSAuth::userId();

    // Feature entitlement enforcement for human handover
    if ($action === 'handover' || $action === 'transfer_to_human') {
        \App\Services\SubscriptionEntitlementService::enforceFeatureAccess($pdo, $organizationId, 'human_handover');
    }

    $pdo->beginTransaction();

    /*
     * Verify that the conversation belongs
     * to a bot owned by the current organization and lock row atomically.
     */
    $conversationStmt = $pdo->prepare(
        'SELECT
            c.id,
            c.bot_id,
            c.status,
            c.is_read,
            c.assigned_user_id,
            c.human_handover_at,
            c.human_handover_by,
            b.name AS bot_name
         FROM conversations c
         INNER JOIN bots b
            ON b.id = c.bot_id
         WHERE c.id = ?
           AND b.organization_id = ?
           AND c.deleted_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );

    $conversationStmt->execute([
        $conversationId,
        $organizationId
    ]);

    $conversation =
        $conversationStmt->fetch();

    if (!$conversation) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(404);

        echo json_encode([
            'success' => false,
            'error' => 'Conversation not found'
        ]);

        exit;
    }

    $currentStatus = (string) ($conversation['status'] ?? 'open');
    $previousAssignee = $conversation['assigned_user_id'] !== null ? (int) $conversation['assigned_user_id'] : null;
    $targetAssignee = $previousAssignee;
    $wantsAutoAssign = false;
    $shouldDispatchStatusEvent = false;
    $resolvedEventPayload = null;
    $capacityWarning = null;
    $unassignedFallback = false;

    if ($action === 'resolve') {
        if ($currentStatus === 'resolved') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Conversation is already resolved'
            ]);
            exit;
        }

        $stmt = $pdo->prepare(
            'UPDATE conversations
             SET
                status = "resolved",
                resolved_at = CURRENT_TIMESTAMP,
                resolved_by = ?
             WHERE id = ? AND status IN ("open", "human") AND deleted_at IS NULL'
        );
        $stmt->execute([$userId, $conversationId]);
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Conversation status changed concurrently'
            ]);
            exit;
        }

        $shouldDispatchStatusEvent = true;
        $resolvedEventPayload = [
            'conversation_id' => $conversationId,
            'status' => 'resolved',
            'resolved_by' => $userId,
            'resolved_at' => gmdate('Y-m-d\TH:i:s\Z')
        ];

    } elseif ($action === 'handover' || $action === 'transfer_to_human') {
        $hasExplicitAssignee = array_key_exists('assigned_user_id', $input)
            && $input['assigned_user_id'] !== null
            && $input['assigned_user_id'] !== '';
        $wantsAutoAssign = !empty($input['auto_assign']);

        $targetAssignee = null;
        if ($hasExplicitAssignee) {
            $requestedAssignee = (int) $input['assigned_user_id'];
            if ($requestedAssignee <= 0) {
                $pdo->rollBack();
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'error' => 'Invalid assignee user ID'
                ]);
                exit;
            }
            $targetAssignee = $requestedAssignee;
        } elseif ($wantsAutoAssign) {
            $existingAssignee = (int) ($conversation['assigned_user_id'] ?? 0);
            if ($existingAssignee > 0) {
                $existingCap = TeamService::getMemberCapacityState(
                    $pdo,
                    $organizationId,
                    $existingAssignee,
                    true,
                    $currentStatus === 'human' ? $conversationId : null
                );
                if (
                    $existingCap !== null
                    && $existingCap['is_available']
                    && !$existingCap['at_capacity']
                    && TeamService::canMemberAccessBot($pdo, $organizationId, $existingAssignee, (int) $conversation['bot_id'])
                ) {
                    $targetAssignee = $existingAssignee;
                }
            }
            if ($targetAssignee === null) {
                $assignMode = !empty($input['language']) ? 'language_match' : 'round_robin';
                $resolvedAuto = AutomationEngine::resolveAssignee(
                    ['mode' => $assignMode],
                    $organizationId,
                    "conv_handover_{$organizationId}",
                    [
                        'bot_id' => (int) $conversation['bot_id'],
                        'language' => $input['language'] ?? null,
                    ]
                );
                if ($resolvedAuto !== null) {
                    $targetAssignee = $resolvedAuto;
                } else {
                    $unassignedFallback = true;
                }
            }
        } else {
            $existingAssignee = (int) ($conversation['assigned_user_id'] ?? 0);
            if ($existingAssignee > 0) {
                $existingCap = TeamService::getMemberCapacityState(
                    $pdo,
                    $organizationId,
                    $existingAssignee,
                    true,
                    $currentStatus === 'human' ? $conversationId : null
                );
                if ($existingCap !== null) {
                    $targetAssignee = $existingAssignee;
                }
            }
            if ($targetAssignee === null) {
                $targetAssignee = $userId; // Default assign to current user who initiated manual Take Over
            }
        }

        if ($targetAssignee !== null && !$wantsAutoAssign) {
            $excludeConvoId = ($currentStatus === 'human'
                && (int) ($conversation['assigned_user_id'] ?? 0) === $targetAssignee)
                ? $conversationId
                : null;
            try {
                $capacityWarning = TeamService::validateManualAssigneeCapacity(
                    $pdo,
                    $organizationId,
                    $userId,
                    SaaSAuth::roleId(),
                    $targetAssignee,
                    $conversationId,
                    'handover',
                    $excludeConvoId
                );
            } catch (\RuntimeException $capEx) {
                $pdo->rollBack();
                $statusCode = (int) $capEx->getCode();
                http_response_code(in_array($statusCode, [403, 409], true) ? $statusCode : 403);
                $errPayload = [
                    'success' => false,
                    'error' => $capEx->getMessage()
                ];
                if ($statusCode === 409) {
                    $errPayload['code'] = 'CAPACITY_EXCEEDED';
                }
                echo json_encode($errPayload);
                exit;
            }
        }

        $previousAssignee = $conversation['assigned_user_id'] !== null ? (int) $conversation['assigned_user_id'] : null;
        $stmt = $pdo->prepare(
            'UPDATE conversations
             SET
                status = "human",
                assigned_user_id = ?,
                human_handover_at = COALESCE(human_handover_at, CURRENT_TIMESTAMP),
                human_handover_by = COALESCE(human_handover_by, ?),
                resolved_at = NULL,
                resolved_by = NULL
             WHERE id = ? AND deleted_at IS NULL'
        );
        $stmt->execute([$targetAssignee, $userId, $conversationId]);

        if ($currentStatus !== 'human' || $previousAssignee !== $targetAssignee) {
            $noteContent = $unassignedFallback
                ? 'Conversation placed in Unassigned Human Queue (all eligible agents unavailable or at capacity).'
                : 'Conversation transferred to Human Support.';
            $noteStmt = $pdo->prepare('INSERT INTO conversation_notes (conversation_id, user_id, content) VALUES (?, ?, ?)');
            $noteStmt->execute([$conversationId, $userId, $noteContent]);
            $shouldDispatchStatusEvent = ($currentStatus !== 'human');
        }

    } elseif ($action === 'return_to_ai') {
        if ($currentStatus === 'resolved') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Resolved conversations must be reopened before returning to AI'
            ]);
            exit;
        }
        if ($currentStatus !== 'human') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Conversation is not in human handover mode'
            ]);
            exit;
        }

        // Decision 1 (Option B): Return status to 'open' while preserving assigned_user_id attribution.
        $stmt = $pdo->prepare(
            'UPDATE conversations
             SET
                status = "open",
                resolved_at = NULL,
                resolved_by = NULL
             WHERE id = ? AND status = "human" AND deleted_at IS NULL'
        );
        $stmt->execute([$conversationId]);
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Conversation status changed concurrently'
            ]);
            exit;
        }

        $noteStmt = $pdo->prepare('INSERT INTO conversation_notes (conversation_id, user_id, content) VALUES (?, ?, ?)');
        $noteStmt->execute([$conversationId, $userId, 'Conversation returned to AI Mode.']);
        $shouldDispatchStatusEvent = true;

    } elseif ($action === 'mark_read') {
        // Explicitly preserve updated_at so read-state toggles do not alter inbox activity ordering
        $stmt = $pdo->prepare('UPDATE conversations SET is_read = 1, updated_at = updated_at WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$conversationId]);

    } elseif ($action === 'mark_unread') {
        // Explicitly preserve updated_at so read-state toggles do not alter inbox activity ordering
        $stmt = $pdo->prepare('UPDATE conversations SET is_read = 0, updated_at = updated_at WHERE id = ? AND deleted_at IS NULL');
        $stmt->execute([$conversationId]);

    } else {
        // reopen
        if ($currentStatus !== 'resolved') {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Only resolved conversations can be reopened'
            ]);
            exit;
        }

        $stmt = $pdo->prepare(
            'UPDATE conversations
             SET
                status = "open",
                resolved_at = NULL,
                resolved_by = NULL
             WHERE id = ? AND status = "resolved" AND deleted_at IS NULL'
        );
        $stmt->execute([$conversationId]);
        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'error' => 'Conversation status changed concurrently'
            ]);
            exit;
        }
        $shouldDispatchStatusEvent = true;
    }

    $updatedStmt = $pdo->prepare(
        'SELECT
            c.id,
            c.bot_id,
            b.name AS bot_name,
            c.session_id,
            c.title,
            c.status,
            c.is_read,
            c.assigned_user_id,
            c.resolved_at,
            c.resolved_by,
            c.created_at,
            c.updated_at
         FROM conversations c
         INNER JOIN bots b
            ON b.id = c.bot_id
         WHERE c.id = ?
           AND b.organization_id = ?
           AND c.deleted_at IS NULL
         LIMIT 1'
    );

    $updatedStmt->execute([
        $conversationId,
        $organizationId
    ]);

    $updatedConversation =
        $updatedStmt->fetch();

    $pdo->commit();

    // Post-commit audit logging & notification emission
    if ($action === 'resolve') {
        SettingsService::logAudit($pdo, $organizationId, $userId, 'conversation.resolved', 'conversation', $conversationId, [
            'conversation_id' => $conversationId,
            'bot_id' => (int) $conversation['bot_id'],
            'previous_status' => $currentStatus,
            'new_status' => 'resolved',
            'source' => 'manual_resolve',
        ]);
    } elseif ($action === 'reopen') {
        SettingsService::logAudit($pdo, $organizationId, $userId, 'conversation.reopened', 'conversation', $conversationId, [
            'conversation_id' => $conversationId,
            'bot_id' => (int) $conversation['bot_id'],
            'previous_status' => 'resolved',
            'new_status' => 'open',
            'source' => 'manual_reopen',
        ]);
    } elseif ($action === 'return_to_ai') {
        // Audit-only per Stage 5.2-E decision (no notification created for return-to-AI)
        SettingsService::logAudit($pdo, $organizationId, $userId, 'conversation.return_to_ai', 'conversation', $conversationId, [
            'conversation_id' => $conversationId,
            'bot_id' => (int) $conversation['bot_id'],
            'previous_status' => 'human',
            'new_status' => 'open',
            'preserved_assigned_user_id' => $previousAssignee,
            'source' => 'manual_return_to_ai',
        ]);
    } elseif ($action === 'handover' || $action === 'transfer_to_human') {
        $handoverSource = $wantsAutoAssign ? 'manual_handover_auto_assign' : 'manual_handover';
        if ($currentStatus !== 'human') {
            SettingsService::logAudit($pdo, $organizationId, $userId, 'conversation.handover', 'conversation', $conversationId, [
                'conversation_id' => $conversationId,
                'bot_id' => (int) $conversation['bot_id'],
                'previous_status' => $currentStatus,
                'assigned_user_id' => $targetAssignee,
                'unassigned_fallback' => $unassignedFallback,
                'source' => $handoverSource,
            ]);
        }
        if ($unassignedFallback) {
            NotificationService::notifyUnassignedHumanHandover(
                $pdo,
                $organizationId,
                $conversationId,
                (int) $conversation['bot_id'],
                isset($conversation['bot_name']) ? (string) $conversation['bot_name'] : null,
                $userId,
                $handoverSource,
                $currentStatus,
                $previousAssignee
            );
        } elseif ($targetAssignee !== null && $targetAssignee !== $previousAssignee) {
            NotificationService::notifyConversationAssigned(
                $pdo,
                $organizationId,
                $conversationId,
                (int) $conversation['bot_id'],
                isset($conversation['bot_name']) ? (string) $conversation['bot_name'] : null,
                $targetAssignee,
                $previousAssignee,
                $userId,
                $handoverSource
            );
        }
    }

    if ($updatedConversation) {
        $updatedConversation['is_read'] = (bool)(int)($updatedConversation['is_read'] ?? 1);
        if ($resolvedEventPayload !== null) {
            \App\Services\WebhookService::dispatch('conversation.resolved', $resolvedEventPayload, $organizationId);
        }
        if ($shouldDispatchStatusEvent) {
            $statusEventPayload = [
                'conversation_id' => (int)$conversationId,
                'bot_id' => (int)$updatedConversation['bot_id'],
                'status' => $updatedConversation['status'],
                'resolved_by' => $updatedConversation['resolved_by'] ? (int)$updatedConversation['resolved_by'] : null,
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z')
            ];

            \App\Services\WebhookService::dispatch('conversation.status_changed', $statusEventPayload, (int)$organizationId);
            \App\Services\AutomationEngine::handleEvent('conversation.status_changed', $statusEventPayload, (int)$organizationId);
        }
    }

    $responsePayload = [
        'success' => true,
        'conversation' => $updatedConversation
    ];
    if ($capacityWarning !== null) {
        $responsePayload['capacity_warning'] = $capacityWarning;
        $responsePayload['warning'] = $capacityWarning['message'];
    }
    if ($unassignedFallback) {
        $responsePayload['unassigned_fallback'] = true;
        $responsePayload['warning'] = 'All eligible agents are unavailable or at capacity. Conversation placed in Unassigned Human Queue.';
    }

    echo json_encode($responsePayload);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Conversation status update error: ' . $e->getMessage());
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => 'Failed to update conversation status.'
    ]);
}
