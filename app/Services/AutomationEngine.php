<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Services\BusinessHoursService;
use App\Services\WebhookService;
use PDO;
use Throwable;

class AutomationEngine
{
    /**
     * Maximum recursive execution depth to prevent infinite loops
     */
    private const MAX_DEPTH = 5;

    /**
     * Active execution call stack for loop detection: [[orgId, trigger, entityId], ...]
     */
    private static array $callStack = [];

    /**
     * Supported Trigger Types
     */
    public const SUPPORTED_TRIGGERS = [
        'lead.created' => 'New lead captured',
        'conversation.created' => 'New conversation started',
        'conversation.status_changed' => 'Conversation status updated',
        'contact.created' => 'New contact created'
    ];

    /**
     * Supported Condition Fields
     */
    public const SUPPORTED_FIELDS = [
        'lead.score' => 'Lead Score (number)',
        'lead.status' => 'Lead Status (NEW, CONTACTED, QUALIFIED, UNQUALIFIED)',
        'lead.source' => 'Lead Source (e.g. widget, api)',
        'lead.name' => 'Lead Name',
        'lead.email' => 'Lead Email',
        'lead.phone' => 'Lead Phone',
        'conversation.status' => 'Conversation Status (open, resolved)',
        'conversation.title' => 'Conversation Title',
        'bot.id' => 'Bot ID (number)',
        'business_hours.is_open' => 'Business Hours State (true = open, false = closed)',
        'contact.source' => 'Contact Source'
    ];

    /**
     * Supported Condition Operators
     */
    public const SUPPORTED_OPERATORS = [
        'equals',
        'not_equals',
        'contains',
        'not_contains',
        'starts_with',
        'ends_with',
        'greater_than',
        'less_than',
        'greater_than_or_equal',
        'less_than_or_equal',
        'is_empty',
        'is_not_empty',
        'in',
        'not_in'
    ];

    /**
     * Supported Actions
     */
    public const SUPPORTED_ACTIONS = [
        'assign_lead' => 'Assign Lead to Team Member',
        'assign_conversation' => 'Assign Conversation to Team Member',
        'change_conversation_status' => 'Change Conversation Status',
        'send_bot_message' => 'Send Automated Chat Response',
        'update_lead_status' => 'Update Lead Status',
        'trigger_webhook' => 'Dispatch Webhook Event'
    ];

    /**
     * Dispatch an application event to evaluate and execute matching automation rules
     */
    public static function handleEvent(string $triggerType, array $payload, int $organizationId): int
    {
        if ($organizationId <= 0 || !isset(self::SUPPORTED_TRIGGERS[$triggerType])) {
            return 0;
        }

        // Loop / Recursion Guard
        $entityId = (int)($payload['lead_id'] ?? $payload['conversation_id'] ?? $payload['contact_id'] ?? 0);
        $stackKey = "{$organizationId}:{$triggerType}:{$entityId}";

        if (in_array($stackKey, self::$callStack, true) || count(self::$callStack) >= self::MAX_DEPTH) {
            error_log("Automation loop/depth detected for key: {$stackKey}. Halting execution.");
            return 0;
        }

        self::$callStack[] = $stackKey;
        $rulesExecuted = 0;

        try {
            $db = Database::getConnection();

            // Load active rules for this tenant and trigger ordered by priority
            $stmt = $db->prepare('
                SELECT id, name, trigger_type, conditions, actions, priority
                FROM automation_rules
                WHERE organization_id = :org_id
                  AND trigger_type = :trigger_type
                  AND is_active = 1
                ORDER BY priority DESC, id ASC
            ');
            $stmt->execute([
                ':org_id' => $organizationId,
                ':trigger_type' => $triggerType
            ]);
            $rules = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rules as $rule) {
                $startTime = microtime(true);
                $ruleId = (int)$rule['id'];
                $conditions = json_decode((string)$rule['conditions'], true);
                if (!is_array($conditions)) {
                    $conditions = [];
                }

                $actions = json_decode((string)$rule['actions'], true);
                if (!is_array($actions)) {
                    $actions = [];
                }

                // Evaluate conditions
                $matches = self::evaluateConditions($conditions, $payload, $organizationId);

                if (!$matches) {
                    continue;
                }

                // Execute actions in defined sequence
                $actionsTaken = [];
                $errorMessage = null;
                $status = 'success';

                try {
                    foreach ($actions as $action) {
                        $result = self::executeAction($action, $payload, $organizationId);
                        $actionsTaken[] = [
                            'action' => $action['type'] ?? 'unknown',
                            'result' => $result
                        ];
                    }
                } catch (Throwable $e) {
                    $status = 'failed';
                    $errorMessage = $e->getMessage();
                    error_log("Automation rule #{$ruleId} action failed: " . $e->getMessage());
                }

                $latencyMs = (int)round((microtime(true) - $startTime) * 1000);

                // Determine entity type and id
                $entityType = 'lead';
                if (!empty($payload['conversation_id'])) {
                    $entityType = 'conversation';
                } elseif (!empty($payload['contact_id'])) {
                    $entityType = 'contact';
                }

                // Record execution log
                self::logExecution(
                    $organizationId,
                    $ruleId,
                    $triggerType,
                    $entityType,
                    $entityId > 0 ? $entityId : null,
                    $status,
                    $conditions,
                    $actionsTaken,
                    $errorMessage,
                    $latencyMs
                );

                // Update rule execution counters
                $updateStmt = $db->prepare('
                    UPDATE automation_rules
                    SET execution_count = execution_count + 1,
                        last_executed_at = CURRENT_TIMESTAMP
                    WHERE id = :id AND organization_id = :org_id
                ');
                $updateStmt->execute([':id' => $ruleId, ':org_id' => $organizationId]);

                $rulesExecuted++;
            }
        } catch (Throwable $e) {
            error_log("AutomationEngine handleEvent critical error: " . $e->getMessage());
        } finally {
            // Remove from stack
            array_pop(self::$callStack);
        }

        return $rulesExecuted;
    }

    /**
     * Evaluate rule conditions against payload
     */
    public static function evaluateConditions(array $conditions, array $payload, int $organizationId): bool
    {
        if (empty($conditions)) {
            return true; // No conditions = always match
        }

        foreach ($conditions as $cond) {
            if (!is_array($cond)) {
                continue;
            }

            $field = trim((string)($cond['field'] ?? ''));
            $operator = trim((string)($cond['operator'] ?? 'equals'));
            $expectedValue = $cond['value'] ?? null;

            if ($field === '') {
                continue;
            }

            $actualValue = self::resolveFieldValue($field, $payload, $organizationId);

            if (!self::checkCondition($actualValue, $operator, $expectedValue)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve a field value from the event payload or services
     */
    private static function resolveFieldValue(string $field, array $payload, int $organizationId)
    {
        if ($field === 'business_hours.is_open') {
            return BusinessHoursService::isWithinBusinessHours($organizationId);
        }

        if (str_starts_with($field, 'lead.')) {
            $prop = substr($field, 5);
            return $payload[$prop] ?? $payload['lead'][$prop] ?? null;
        }

        if (str_starts_with($field, 'conversation.')) {
            $prop = substr($field, 13);
            return $payload[$prop] ?? $payload['conversation'][$prop] ?? null;
        }

        if (str_starts_with($field, 'contact.')) {
            $prop = substr($field, 8);
            return $payload[$prop] ?? $payload['contact'][$prop] ?? null;
        }

        if ($field === 'bot.id') {
            return $payload['bot_id'] ?? null;
        }

        return $payload[$field] ?? null;
    }

    /**
     * Safe comparison of values using allowlisted operators
     */
    private static function checkCondition($actual, string $operator, $expected): bool
    {
        switch ($operator) {
            case 'equals':
            case '==':
                if (is_bool($expected) || is_bool($actual)) {
                    return (bool)$actual === (bool)$expected;
                }
                if (is_numeric($actual) && is_numeric($expected)) {
                    return (float)$actual == (float)$expected;
                }
                return strcasecmp((string)$actual, (string)$expected) === 0;

            case 'not_equals':
            case '!=':
                if (is_bool($expected) || is_bool($actual)) {
                    return (bool)$actual !== (bool)$expected;
                }
                if (is_numeric($actual) && is_numeric($expected)) {
                    return (float)$actual != (float)$expected;
                }
                return strcasecmp((string)$actual, (string)$expected) !== 0;

            case 'contains':
                if ($actual === null) {
                    return false;
                }
                return stripos((string)$actual, (string)$expected) !== false;

            case 'not_contains':
                if ($actual === null) {
                    return true;
                }
                return stripos((string)$actual, (string)$expected) === false;

            case 'starts_with':
                if ($actual === null) {
                    return false;
                }
                return str_starts_with(strtolower((string)$actual), strtolower((string)$expected));

            case 'ends_with':
                if ($actual === null) {
                    return false;
                }
                return str_ends_with(strtolower((string)$actual), strtolower((string)$expected));

            case 'greater_than':
            case '>':
                return (float)$actual > (float)$expected;

            case 'less_than':
            case '<':
                return (float)$actual < (float)$expected;

            case 'greater_than_or_equal':
            case '>=':
                return (float)$actual >= (float)$expected;

            case 'less_than_or_equal':
            case '<=':
                return (float)$actual <= (float)$expected;

            case 'is_empty':
                return empty($actual) && $actual !== 0 && $actual !== '0';

            case 'is_not_empty':
                return !empty($actual) || $actual === 0 || $actual === '0';

            case 'in':
                $list = is_array($expected) ? $expected : array_map('trim', explode(',', (string)$expected));
                foreach ($list as $item) {
                    if (strcasecmp((string)$actual, (string)$item) === 0) {
                        return true;
                    }
                }
                return false;

            case 'not_in':
                $list = is_array($expected) ? $expected : array_map('trim', explode(',', (string)$expected));
                foreach ($list as $item) {
                    if (strcasecmp((string)$actual, (string)$item) === 0) {
                        return false;
                    }
                }
                return true;

            default:
                return false;
        }
    }

    /**
     * Execute a single action safely
     */
    private static function executeAction(array $action, array $payload, int $organizationId): array
    {
        $type = trim((string)($action['type'] ?? ''));
        $config = $action['config'] ?? [];
        if (!is_array($config)) {
            $config = [];
        }

        $db = Database::getConnection();

        switch ($type) {
            case 'assign_lead':
                $leadId = (int)($payload['lead_id'] ?? 0);
                if ($leadId <= 0) {
                    return ['status' => 'skipped', 'reason' => 'No lead_id in payload'];
                }

                $assigneeId = self::resolveAssignee($config, $organizationId, "lead_assignment_{$organizationId}");
                if ($assigneeId === null) {
                    return ['status' => 'skipped', 'reason' => 'No eligible assignee found'];
                }

                $stmt = $db->prepare('
                    UPDATE leads l
                    INNER JOIN bots b ON b.id = l.bot_id
                    SET l.assigned_user_id = :user_id
                    WHERE l.id = :lead_id AND b.organization_id = :org_id
                ');
                $stmt->execute([
                    ':user_id' => $assigneeId,
                    ':lead_id' => $leadId,
                    ':org_id' => $organizationId
                ]);

                return ['status' => 'success', 'assigned_user_id' => $assigneeId, 'lead_id' => $leadId];

            case 'assign_conversation':
                $convId = (int)($payload['conversation_id'] ?? 0);
                if ($convId <= 0) {
                    return ['status' => 'skipped', 'reason' => 'No conversation_id in payload'];
                }

                $assigneeId = self::resolveAssignee($config, $organizationId, "conv_assignment_{$organizationId}");
                if ($assigneeId === null) {
                    return ['status' => 'skipped', 'reason' => 'No eligible assignee found'];
                }

                $stmt = $db->prepare('
                    UPDATE conversations c
                    INNER JOIN bots b ON b.id = c.bot_id
                    SET c.assigned_user_id = :user_id
                    WHERE c.id = :conv_id AND b.organization_id = :org_id
                ');
                $stmt->execute([
                    ':user_id' => $assigneeId,
                    ':conv_id' => $convId,
                    ':org_id' => $organizationId
                ]);

                return ['status' => 'success', 'assigned_user_id' => $assigneeId, 'conversation_id' => $convId];

            case 'change_conversation_status':
                $convId = (int)($payload['conversation_id'] ?? 0);
                $newStatus = strtolower(trim((string)($config['status'] ?? 'resolved')));
                if (!in_array($newStatus, ['open', 'resolved'], true)) {
                    $newStatus = 'resolved';
                }

                if ($convId <= 0) {
                    return ['status' => 'skipped', 'reason' => 'No conversation_id in payload'];
                }

                $stmt = $db->prepare('
                    UPDATE conversations c
                    INNER JOIN bots b ON b.id = c.bot_id
                    SET c.status = :status,
                        c.resolved_at = IF(:status = "resolved", CURRENT_TIMESTAMP, NULL)
                    WHERE c.id = :conv_id AND b.organization_id = :org_id
                ');
                $stmt->execute([
                    ':status' => $newStatus,
                    ':conv_id' => $convId,
                    ':org_id' => $organizationId
                ]);

                return ['status' => 'success', 'new_status' => $newStatus, 'conversation_id' => $convId];

            case 'send_bot_message':
                $convId = (int)($payload['conversation_id'] ?? 0);
                $messageText = trim((string)($config['message'] ?? ''));

                if ($convId <= 0 || $messageText === '') {
                    return ['status' => 'skipped', 'reason' => 'Missing conversation_id or message content'];
                }

                // Verify conversation belongs to this organization
                $stmt = $db->prepare('
                    SELECT c.id FROM conversations c
                    INNER JOIN bots b ON b.id = c.bot_id
                    WHERE c.id = :conv_id AND b.organization_id = :org_id
                    LIMIT 1
                ');
                $stmt->execute([':conv_id' => $convId, ':org_id' => $organizationId]);
                if (!$stmt->fetch()) {
                    return ['status' => 'skipped', 'reason' => 'Conversation not found or unauthorized'];
                }

                $msgStmt = $db->prepare('
                    INSERT INTO messages (conversation_id, role, content)
                    VALUES (:conv_id, "assistant", :content)
                ');
                $msgStmt->execute([
                    ':conv_id' => $convId,
                    ':content' => $messageText
                ]);

                return ['status' => 'success', 'message_sent' => true, 'conversation_id' => $convId];

            case 'update_lead_status':
                $leadId = (int)($payload['lead_id'] ?? 0);
                $leadStatus = strtoupper(trim((string)($config['status'] ?? 'QUALIFIED')));
                $allowed = ['NEW', 'CONTACTED', 'QUALIFIED', 'UNQUALIFIED'];
                if (!in_array($leadStatus, $allowed, true)) {
                    $leadStatus = 'QUALIFIED';
                }

                if ($leadId <= 0) {
                    return ['status' => 'skipped', 'reason' => 'No lead_id in payload'];
                }

                $stmt = $db->prepare('
                    UPDATE leads l
                    INNER JOIN bots b ON b.id = l.bot_id
                    SET l.status = :status
                    WHERE l.id = :lead_id AND b.organization_id = :org_id
                ');
                $stmt->execute([
                    ':status' => $leadStatus,
                    ':lead_id' => $leadId,
                    ':org_id' => $organizationId
                ]);

                return ['status' => 'success', 'new_status' => $leadStatus, 'lead_id' => $leadId];

            case 'trigger_webhook':
                $eventName = trim((string)($config['event_name'] ?? 'automation.triggered'));
                $webhookData = array_merge($payload, [
                    'automation_triggered_at' => gmdate('Y-m-d\TH:i:s\Z'),
                    'action_config' => $config
                ]);
                $count = WebhookService::dispatch($eventName, $webhookData, $organizationId);
                return ['status' => 'success', 'webhooks_dispatched' => $count];

            default:
                return ['status' => 'skipped', 'reason' => "Unsupported action type: {$type}"];
        }
    }

    /**
     * Resolve eligible user for assignment (specific user or round-robin)
     */
    private static function resolveAssignee(array $config, int $organizationId, string $stateKey): ?int
    {
        $mode = $config['mode'] ?? 'specific_user';
        $db = Database::getConnection();

        if ($mode === 'specific_user') {
            $userId = (int)($config['user_id'] ?? 0);
            if ($userId <= 0) {
                return null;
            }

            // Verify user is an active member of this organization
            $stmt = $db->prepare('
                SELECT u.id
                FROM users u
                INNER JOIN organization_members om ON om.user_id = u.id
                WHERE u.id = :user_id
                  AND om.organization_id = :org_id
                  AND u.status = "active"
                LIMIT 1
            ');
            $stmt->execute([':user_id' => $userId, ':org_id' => $organizationId]);
            return $stmt->fetchColumn() ? $userId : null;
        }

        if ($mode === 'round_robin') {
            $targetUserIds = $config['user_ids'] ?? [];
            if (!is_array($targetUserIds) || empty($targetUserIds)) {
                // If no specific users specified, pick all active members in org
                $stmt = $db->prepare('
                    SELECT u.id
                    FROM users u
                    INNER JOIN organization_members om ON om.user_id = u.id
                    WHERE om.organization_id = :org_id
                      AND u.status = "active"
                    ORDER BY u.id ASC
                ');
                $stmt->execute([':org_id' => $organizationId]);
                $targetUserIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
            } else {
                // Filter down to valid org members
                $sanitizedIds = array_filter(array_map('intval', $targetUserIds));
                if (empty($sanitizedIds)) {
                    return null;
                }
                $inClause = implode(',', $sanitizedIds);
                $stmt = $db->prepare("
                    SELECT u.id
                    FROM users u
                    INNER JOIN organization_members om ON om.user_id = u.id
                    WHERE u.id IN ({$inClause})
                      AND om.organization_id = :org_id
                      AND u.status = 'active'
                    ORDER BY u.id ASC
                ");
                $stmt->execute([':org_id' => $organizationId]);
                $targetUserIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
            }

            if (empty($targetUserIds)) {
                return null;
            }

            return self::rotateRoundRobin($organizationId, $stateKey, $targetUserIds);
        }

        return null;
    }

    /**
     * Atomically select and advance next user in round-robin sequence
     */
    private static function rotateRoundRobin(int $organizationId, string $stateKey, array $userIds): ?int
    {
        if (empty($userIds)) {
            return null;
        }

        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        sort($userIds);

        $db = Database::getConnection();

        // Fetch last assigned user
        $stmt = $db->prepare('
            SELECT state_value
            FROM automation_state
            WHERE organization_id = :org_id AND key_name = :key_name
            LIMIT 1
        ');
        $stmt->execute([':org_id' => $organizationId, ':key_name' => $stateKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $lastAssignedId = null;
        if ($row && !empty($row['state_value'])) {
            $state = json_decode((string)$row['state_value'], true);
            $lastAssignedId = $state['last_assigned_user_id'] ?? null;
        }

        $nextIndex = 0;
        if ($lastAssignedId !== null) {
            $currentIndex = array_search((int)$lastAssignedId, $userIds, true);
            if ($currentIndex !== false) {
                $nextIndex = ($currentIndex + 1) % count($userIds);
            }
        }

        $selectedUserId = $userIds[$nextIndex];

        // Save state atomically
        $stateJson = json_encode([
            'last_assigned_user_id' => $selectedUserId,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z')
        ]);

        $upsertStmt = $db->prepare('
            INSERT INTO automation_state (organization_id, key_name, state_value)
            VALUES (:org_id, :key_name, :state_value)
            ON DUPLICATE KEY UPDATE
                state_value = VALUES(state_value),
                updated_at = CURRENT_TIMESTAMP
        ');
        $upsertStmt->execute([
            ':org_id' => $organizationId,
            ':key_name' => $stateKey,
            ':state_value' => $stateJson
        ]);

        return $selectedUserId;
    }

    /**
     * Record execution result in audit table
     */
    private static function logExecution(
        int $organizationId,
        int $ruleId,
        string $triggerEvent,
        string $entityType,
        ?int $entityId,
        string $status,
        array $matchedConditions,
        array $actionsTaken,
        ?string $errorMessage,
        int $latencyMs
    ): void {
        try {
            $db = Database::getConnection();
            $stmt = $db->prepare('
                INSERT INTO automation_executions (
                    organization_id, rule_id, trigger_event, entity_type, entity_id,
                    status, matched_conditions, actions_taken, error_message, latency_ms
                ) VALUES (
                    :org_id, :rule_id, :trigger_event, :entity_type, :entity_id,
                    :status, :matched_conditions, :actions_taken, :error_message, :latency_ms
                )
            ');

            $stmt->execute([
                ':org_id' => $organizationId,
                ':rule_id' => $ruleId,
                ':trigger_event' => $triggerEvent,
                ':entity_type' => $entityType,
                ':entity_id' => $entityId,
                ':status' => $status,
                ':matched_conditions' => json_encode($matchedConditions, JSON_UNESCAPED_SLASHES),
                ':actions_taken' => json_encode($actionsTaken, JSON_UNESCAPED_SLASHES),
                ':error_message' => $errorMessage,
                ':latency_ms' => $latencyMs
            ]);
        } catch (Throwable $e) {
            error_log('Failed to log automation execution: ' . $e->getMessage());
        }
    }

    /**
     * Retrieve assignable organization members for assignment UI dropdowns
     */
    public static function getEligibleTeamMembers(int $organizationId): array
    {
        if ($organizationId <= 0) {
            return [];
        }

        try {
            $db = Database::getConnection();
            $stmt = $db->prepare('
                SELECT
                    u.id,
                    u.name,
                    u.email,
                    r.name AS role_name
                FROM users u
                INNER JOIN organization_members om ON om.user_id = u.id
                INNER JOIN roles r ON r.id = om.role_id
                WHERE om.organization_id = :org_id
                  AND u.status = "active"
                ORDER BY u.name ASC
            ');
            $stmt->execute([':org_id' => $organizationId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('Error getting eligible team members: ' . $e->getMessage());
            return [];
        }
    }
}
