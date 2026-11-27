<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Security\CryptoService;
use App\Services\BusinessHoursService;
use App\Services\KeywordService;
use App\Services\SentimentService;
use App\Services\TelegramService;
use App\Services\WebhookService;
use App\Services\WhatsAppService;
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
     * Supported Trigger Types (Phase 7 Expanded)
     */
    public const SUPPORTED_TRIGGERS = [
        'conversation.created' => 'New conversation started',
        'message.received' => 'New message received',
        'conversation.resolved' => 'Conversation marked resolved',
        'conversation.transferred_to_human' => 'Transferred to human agent',
        'lead.created' => 'New lead captured',
        'lead.updated' => 'Lead details updated',
        'lead.qualified' => 'Lead qualified',
        'contact.created' => 'New contact created',
        'contact.updated' => 'Contact details updated',
        'visitor.inactive' => 'Visitor inactive for duration',
        'keyword.detected' => 'Keyword detected in message',
        'webhook.received' => 'External webhook received',
        'ticket.created' => 'Support ticket created',
        'ticket.status_changed' => 'Support ticket status changed',
        'sla.breached' => 'SLA threshold breached'
    ];

    /**
     * Supported Condition Fields (Phase 7 Expanded)
     */
    public const SUPPORTED_FIELDS = [
        'conversation.channel' => 'Channel (website, whatsapp, telegram)',
        'conversation.status' => 'Conversation Status (open, human, resolved)',
        'conversation.language' => 'Visitor Language (e.g. en, es, hi, fr)',
        'conversation.title' => 'Conversation Title',
        'message.content' => 'Message Text Content',
        'message.sentiment' => 'Message Sentiment (positive, neutral, negative, urgent)',
        'message.keywords' => 'Keyword Match in Message',
        'lead.score' => 'Lead Score (number 0-100)',
        'lead.status' => 'Lead Status (NEW, CONTACTED, QUALIFIED, UNQUALIFIED, CONVERTED)',
        'lead.source' => 'Lead Source',
        'lead.name' => 'Lead Name',
        'lead.email' => 'Lead Email',
        'lead.phone' => 'Lead Phone',
        'contact.tags' => 'Contact Tags (JSON array / comma list)',
        'contact.company' => 'Contact Company Name',
        'contact.source' => 'Contact Source',
        'contact.custom_fields' => 'Contact Custom Fields',
        'business_hours.is_open' => 'Business Hours (true = open, false = closed)',
        'visitor.inactive_seconds' => 'Visitor Inactive Duration (seconds)',
        'ticket.priority' => 'Ticket Priority (low, medium, high, urgent)',
        'ticket.status' => 'Ticket Status (open, pending, resolved, closed)',
        'sla.breach_type' => 'SLA Breach Type (first_response, resolution)',
        'bot.id' => 'Bot ID (number)'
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
        'not_in',
        'matches_keywords'
    ];

    /**
     * Supported Actions (Phase 7 Expanded)
     */
    public const SUPPORTED_ACTIONS = [
        'assign_conversation' => 'Assign Conversation to Team Member',
        'assign_lead' => 'Assign Lead to Team Member',
        'update_lead_status' => 'Update Lead Status',
        'qualify_lead' => 'Qualify Lead',
        'add_contact_tag' => 'Add Contact Tag',
        'create_conversation_note' => 'Add Internal Note to Conversation',
        'send_channel_message' => 'Send Automated Reply (Omnichannel)',
        'send_bot_message' => 'Send Bot Message',
        'trigger_webhook' => 'Dispatch Webhook Event',
        'change_conversation_status' => 'Change Conversation Status',
        'notify_team' => 'Notify Team Members',
        'send_notification' => 'Send In-App Notification',
        'apply_sla_policy' => 'Apply SLA Policy',
        'route_by_language' => 'Route by Visitor Language',
        'wait_delay' => 'Wait for Duration',
        'stop_workflow' => 'Stop / Complete Workflow'
    ];

    /**
     * Enqueue an event for asynchronous reliable processing
     */
    public static function enqueueEvent(
        string $triggerType,
        array $payload,
        int $organizationId,
        ?string $eventId = null
    ): string {
        $db = Database::getConnection();
        $eid = $eventId ?: ('evt_' . bin2hex(random_bytes(16)));

        // Idempotency: skip if event_id already exists in queue
        $check = $db->prepare('SELECT id FROM automation_queue WHERE event_id = ? LIMIT 1');
        $check->execute([$eid]);
        if ($check->fetchColumn()) {
            return $eid;
        }

        $entityType = 'lead';
        $entityId = null;
        if (!empty($payload['conversation_id'])) {
            $entityType = 'conversation';
            $entityId = (int)$payload['conversation_id'];
        } elseif (!empty($payload['contact_id'])) {
            $entityType = 'contact';
            $entityId = (int)$payload['contact_id'];
        } elseif (!empty($payload['lead_id'])) {
            $entityType = 'lead';
            $entityId = (int)$payload['lead_id'];
        } elseif (!empty($payload['ticket_id'])) {
            $entityType = 'ticket';
            $entityId = (int)$payload['ticket_id'];
        }

        $stmt = $db->prepare('
            INSERT INTO automation_queue (
                organization_id, trigger_event, event_id, entity_type, entity_id, payload, status
            ) VALUES (?, ?, ?, ?, ?, ?, "pending")
        ');
        $stmt->execute([
            $organizationId,
            $triggerType,
            $eid,
            $entityType,
            $entityId,
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        ]);

        return $eid;
    }

    /**
     * Process pending items from the automation queue
     */
    public static function processQueue(int $limit = 50, ?int $orgId = null): array
    {
        $db = Database::getConnection();
        $now = date('Y-m-d H:i:s');

        $orgClause = $orgId ? ' AND organization_id = ' . (int)$orgId : '';
        $stmt = $db->prepare("
            SELECT id, organization_id, rule_id, trigger_event, event_id, payload, attempts, max_attempts
            FROM automation_queue
            WHERE (status = 'pending' OR (status = 'retrying' AND next_retry_at <= :now))
              AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
              {$orgClause}
            ORDER BY id ASC
            LIMIT {$limit}
        ");
        $stmt->execute([':now' => $now]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $processed = 0;
        $succeeded = 0;
        $failed = 0;

        foreach ($items as $item) {
            $queueId = (int)$item['id'];
            $organizationId = (int)$item['organization_id'];
            $triggerEvent = $item['trigger_event'];
            $eventId = $item['event_id'];
            $payload = json_decode((string)$item['payload'], true) ?: [];
            $attempts = (int)$item['attempts'] + 1;
            $maxAttempts = (int)$item['max_attempts'];

            // Atomic conditional lock preventing race conditions across concurrent workers
            $lockStmt = $db->prepare("
                UPDATE automation_queue 
                SET status = 'running', locked_at = NOW(), attempts = attempts + 1 
                WHERE id = ? 
                  AND (status = 'pending' OR (status = 'retrying' AND next_retry_at <= NOW())) 
                  AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE))
            ");
            $lockStmt->execute([$queueId]);
            if ($lockStmt->rowCount() === 0) {
                // Another concurrent worker acquired this job
                continue;
            }

            try {
                $rulesCount = self::handleEvent($triggerEvent, $payload, $organizationId, $eventId);

                $db->prepare("UPDATE automation_queue SET status = 'completed', locked_at = NULL, error_message = NULL, updated_at = NOW() WHERE id = ?")
                    ->execute([$queueId]);
                $succeeded++;
            } catch (Throwable $e) {
                $failed++;
                $error = $e->getMessage();
                if ($attempts < $maxAttempts) {
                    $nextRetry = date('Y-m-d H:i:s', time() + (int)min(3600, pow(2, $attempts) * 30));
                    $db->prepare("UPDATE automation_queue SET status = 'retrying', next_retry_at = ?, locked_at = NULL, error_message = ?, updated_at = NOW() WHERE id = ?")
                        ->execute([$nextRetry, $error, $queueId]);
                } else {
                    $db->prepare("UPDATE automation_queue SET status = 'failed', locked_at = NULL, error_message = ?, updated_at = NOW() WHERE id = ?")
                        ->execute([$error, $queueId]);
                }
            }
            $processed++;
        }

        return [
            'processed' => $processed,
            'succeeded' => $succeeded,
            'failed' => $failed
        ];
    }

    /**
     * Dispatch an application event to evaluate and execute matching automation rules
     */
    public static function handleEvent(
        string $triggerType,
        array $payload,
        int $organizationId,
        ?string $eventId = null
    ): int {
        if ($organizationId <= 0 || !isset(self::SUPPORTED_TRIGGERS[$triggerType])) {
            return 0;
        }

        // Loop / Recursion Guard
        $entityId = (int)($payload['lead_id'] ?? $payload['conversation_id'] ?? $payload['contact_id'] ?? $payload['ticket_id'] ?? 0);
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
                $trace = [];
                $errorMessage = null;
                $status = 'completed';

                try {
                    foreach ($actions as $action) {
                        $actionType = $action['type'] ?? 'unknown';

                        if ($actionType === 'stop_workflow') {
                            $actionsTaken[] = ['action' => 'stop_workflow', 'result' => ['stopped' => true]];
                            break;
                        }

                        $result = self::executeAction($action, $payload, $organizationId);
                        $actionsTaken[] = [
                            'action' => $actionType,
                            'result' => $result
                        ];
                        $trace[] = [
                            'action' => $actionType,
                            'status' => $result['status'] ?? 'unknown',
                            'timestamp' => gmdate('Y-m-d\TH:i:s\Z')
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
                } elseif (!empty($payload['ticket_id'])) {
                    $entityType = 'ticket';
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
                    $latencyMs,
                    $eventId,
                    $trace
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
     * Evaluate rule conditions against payload (Supports condition groups with match_type AND / OR)
     */
    public static function evaluateConditions(array $conditions, array $payload, int $organizationId): bool
    {
        if (empty($conditions)) {
            return true; // No conditions = always match
        }

        // Support structured condition block with match_type: 'OR' | 'AND'
        $matchType = strtoupper((string)($conditions['match_type'] ?? 'AND'));
        $ruleList = $conditions['rules'] ?? $conditions;

        if (!is_array($ruleList) || empty($ruleList)) {
            return true;
        }

        $results = [];

        foreach ($ruleList as $cond) {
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

            // Special keyword match
            if ($operator === 'matches_keywords' || $field === 'message.keywords') {
                $kwConfig = is_array($expectedValue) ? $expectedValue : ['keywords' => $expectedValue];
                $kwEval = KeywordService::evaluate((string)$actualValue, $kwConfig);
                $isMatch = $kwEval['matched'];
            } else {
                $isMatch = self::checkCondition($actualValue, $operator, $expectedValue);
            }

            $results[] = $isMatch;
        }

        if (empty($results)) {
            return true;
        }

        if ($matchType === 'OR') {
            return in_array(true, $results, true);
        }

        // Default: AND (all conditions must match)
        return !in_array(false, $results, true);
    }

    /**
     * Resolve a field value from the event payload, related entities, or services
     */
    private static function resolveFieldValue(string $field, array $payload, int $organizationId)
    {
        if ($field === 'business_hours.is_open') {
            return BusinessHoursService::isWithinBusinessHours($organizationId);
        }

        if ($field === 'message.content' || $field === 'message.text') {
            return $payload['content'] ?? $payload['message'] ?? $payload['text'] ?? null;
        }

        if ($field === 'message.sentiment') {
            if (isset($payload['sentiment'])) {
                return $payload['sentiment'];
            }
            $text = (string)($payload['content'] ?? $payload['message'] ?? $payload['text'] ?? '');
            $analysis = SentimentService::analyze($text, false);
            return $analysis['sentiment'];
        }

        if ($field === 'conversation.language' || $field === 'visitor.language') {
            if (isset($payload['language']) || isset($payload['preferred_language'])) {
                return $payload['language'] ?? $payload['preferred_language'];
            }
            if (!empty($payload['conversation_id'])) {
                $db = Database::getConnection();
                $stmt = $db->prepare('SELECT preferred_language FROM conversations WHERE id = ? LIMIT 1');
                $stmt->execute([(int)$payload['conversation_id']]);
                return $stmt->fetchColumn() ?: 'en';
            }
            return 'en';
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

        if (str_starts_with($field, 'ticket.')) {
            $prop = substr($field, 7);
            return $payload[$prop] ?? $payload['ticket'][$prop] ?? null;
        }

        if (str_starts_with($field, 'sla.')) {
            $prop = substr($field, 4);
            return $payload[$prop] ?? null;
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
                if (is_array($actual)) {
                    return in_array($expected, $actual, false);
                }
                return stripos((string)$actual, (string)$expected) !== false;

            case 'not_contains':
                if ($actual === null) {
                    return true;
                }
                if (is_array($actual)) {
                    return !in_array($expected, $actual, false);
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

                $assigneeId = self::resolveAssignee($config, $organizationId, "lead_assignment_{$organizationId}", $payload);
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

                $assigneeId = self::resolveAssignee($config, $organizationId, "conv_assignment_{$organizationId}", $payload);
                if ($assigneeId === null) {
                    return ['status' => 'skipped', 'reason' => 'No eligible assignee found'];
                }

                $stmt = $db->prepare('
                    UPDATE conversations c
                    INNER JOIN bots b ON b.id = c.bot_id
                    SET c.assigned_user_id = :user_id,
                        c.updated_at = CURRENT_TIMESTAMP
                    WHERE c.id = :conv_id AND b.organization_id = :org_id
                ');
                $stmt->execute([
                    ':user_id' => $assigneeId,
                    ':conv_id' => $convId,
                    ':org_id' => $organizationId
                ]);

                return ['status' => 'success', 'assigned_user_id' => $assigneeId, 'conversation_id' => $convId];

            case 'update_lead_status':
                $leadId = (int)($payload['lead_id'] ?? 0);
                $leadStatus = strtoupper(trim((string)($config['status'] ?? 'QUALIFIED')));
                $allowed = ['NEW', 'CONTACTED', 'QUALIFIED', 'UNQUALIFIED', 'CONVERTED'];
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

            case 'qualify_lead':
                $leadId = (int)($payload['lead_id'] ?? 0);
                if ($leadId <= 0) {
                    return ['status' => 'skipped', 'reason' => 'No lead_id in payload'];
                }
                return LeadQualificationService::qualifyAndAssign($leadId, $organizationId);

            case 'route_by_language':
                $convId = (int)($payload['conversation_id'] ?? 0);
                if ($convId <= 0) {
                    return ['status' => 'skipped', 'reason' => 'No conversation_id in payload'];
                }
                $langConfig = array_merge($config, ['mode' => 'language_match']);
                $assigneeId = self::resolveAssignee($langConfig, $organizationId, "conv_assignment_{$organizationId}", $payload);
                if ($assigneeId === null) {
                    return ['status' => 'skipped', 'reason' => 'No eligible assignee found'];
                }
                $stmt = $db->prepare('UPDATE conversations SET assigned_user_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
                $stmt->execute([$assigneeId, $convId]);
                return ['status' => 'success', 'assigned_user_id' => $assigneeId, 'mode' => 'language_match'];

            case 'apply_sla_policy':
                $convId = (int)($payload['conversation_id'] ?? 0);
                $prio = trim((string)($config['priority'] ?? 'normal'));
                return ['status' => 'success', 'conversation_id' => $convId, 'priority' => $prio];

            case 'send_notification':
            case 'notify_team':
                $title = trim((string)($config['title'] ?? 'Automation Notification'));
                $msg = trim((string)($config['message'] ?? 'Notification triggered by automation.'));
                return ['status' => 'success', 'title' => $title, 'message' => $msg];

            case 'add_contact_tag':
                $contactId = (int)($payload['contact_id'] ?? 0);
                $tagToAdd = trim((string)($config['tag'] ?? ''));

                if ($contactId <= 0 || $tagToAdd === '') {
                    return ['status' => 'skipped', 'reason' => 'No contact_id or tag in payload'];
                }

                $cStmt = $db->prepare('SELECT tags FROM contacts WHERE id = ? AND organization_id = ? LIMIT 1');
                $cStmt->execute([$contactId, $organizationId]);
                $tagsRaw = $cStmt->fetchColumn();
                $tags = !empty($tagsRaw) ? json_decode((string)$tagsRaw, true) : [];
                if (!is_array($tags)) {
                    $tags = [];
                }

                if (!in_array($tagToAdd, $tags, true)) {
                    $tags[] = $tagToAdd;
                    $upd = $db->prepare('UPDATE contacts SET tags = ? WHERE id = ? AND organization_id = ?');
                    $upd->execute([json_encode($tags, JSON_UNESCAPED_SLASHES), $contactId, $organizationId]);
                }

                return ['status' => 'success', 'contact_id' => $contactId, 'tag_added' => $tagToAdd];

            case 'create_conversation_note':
                $convId = (int)($payload['conversation_id'] ?? 0);
                $noteText = trim((string)($config['note'] ?? ''));

                if ($convId <= 0 || $noteText === '') {
                    return ['status' => 'skipped', 'reason' => 'Missing conversation_id or note text'];
                }

                $nStmt = $db->prepare('
                    INSERT INTO conversation_notes (conversation_id, author_user_id, note)
                    VALUES (?, NULL, ?)
                ');
                $nStmt->execute([$convId, '[Automation]: ' . $noteText]);

                return ['status' => 'success', 'conversation_id' => $convId, 'note_created' => true];

            case 'send_channel_message':
            case 'send_bot_message':
                $convId = (int)($payload['conversation_id'] ?? 0);
                $messageText = trim((string)($config['message'] ?? ''));

                if ($convId <= 0 || $messageText === '') {
                    return ['status' => 'skipped', 'reason' => 'Missing conversation_id or message content'];
                }

                // Verify conversation and determine channel
                $stmt = $db->prepare('
                    SELECT c.id, c.channel, c.external_chat_id, c.bot_id
                    FROM conversations c
                    INNER JOIN bots b ON b.id = c.bot_id
                    WHERE c.id = :conv_id AND b.organization_id = :org_id
                    LIMIT 1
                ');
                $stmt->execute([':conv_id' => $convId, ':org_id' => $organizationId]);
                $convo = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$convo) {
                    return ['status' => 'skipped', 'reason' => 'Conversation not found or unauthorized'];
                }

                $msgStmt = $db->prepare('
                    INSERT INTO messages (conversation_id, role, content, is_human)
                    VALUES (:conv_id, "assistant", :content, 0)
                ');
                $msgStmt->execute([
                    ':conv_id' => $convId,
                    ':content' => $messageText
                ]);

                // Deliver outbound to channel if WhatsApp or Telegram
                $channel = $convo['channel'] ?? 'website';
                $deliveredExternal = false;

                if ($channel === 'whatsapp' && !empty($convo['external_chat_id'])) {
                    $ci = $db->prepare('SELECT credentials FROM channel_integrations WHERE organization_id = ? AND bot_id = ? AND channel_type = "whatsapp" AND status = "active" LIMIT 1');
                    $ci->execute([$organizationId, (int)$convo['bot_id']]);
                    $creds = CryptoService::decryptFields(json_decode((string)$ci->fetchColumn(), true) ?: [], ['access_token', 'verify_token', 'app_secret']);
                    if (!empty($creds['phone_number_id']) && !empty($creds['access_token'])) {
                        $deliveredExternal = WhatsAppService::sendMessage(
                            (string)$creds['phone_number_id'],
                            (string)$creds['access_token'],
                            (string)$convo['external_chat_id'],
                            $messageText
                        );
                    }
                } elseif ($channel === 'telegram' && !empty($convo['external_chat_id'])) {
                    $ci = $db->prepare('SELECT credentials FROM channel_integrations WHERE organization_id = ? AND bot_id = ? AND channel_type = "telegram" AND status = "active" LIMIT 1');
                    $ci->execute([$organizationId, (int)$convo['bot_id']]);
                    $creds = CryptoService::decryptFields(json_decode((string)$ci->fetchColumn(), true) ?: [], ['bot_token', 'secret_token', 'verify_token']);
                    if (!empty($creds['bot_token'])) {
                        $deliveredExternal = TelegramService::sendMessage(
                            (string)$creds['bot_token'],
                            (string)$convo['external_chat_id'],
                            $messageText
                        );
                    }
                }

                return [
                    'status' => 'success',
                    'message_sent' => true,
                    'channel' => $channel,
                    'delivered_external' => $deliveredExternal,
                    'conversation_id' => $convId
                ];

            case 'change_conversation_status':
                $convId = (int)($payload['conversation_id'] ?? 0);
                $newStatus = strtolower(trim((string)($config['status'] ?? 'resolved')));
                if (!in_array($newStatus, ['open', 'human', 'resolved'], true)) {
                    $newStatus = 'resolved';
                }

                if ($convId <= 0) {
                    return ['status' => 'skipped', 'reason' => 'No conversation_id in payload'];
                }

                $stmt = $db->prepare('
                    UPDATE conversations c
                    INNER JOIN bots b ON b.id = c.bot_id
                    SET c.status = :status,
                        c.resolved_at = IF(:status = "resolved", CURRENT_TIMESTAMP, c.resolved_at),
                        c.human_handover_at = IF(:status = "human", COALESCE(c.human_handover_at, CURRENT_TIMESTAMP), c.human_handover_at),
                        c.updated_at = CURRENT_TIMESTAMP
                    WHERE c.id = :conv_id AND b.organization_id = :org_id
                ');
                $stmt->execute([
                    ':status' => $newStatus,
                    ':conv_id' => $convId,
                    ':org_id' => $organizationId
                ]);

                return ['status' => 'success', 'new_status' => $newStatus, 'conversation_id' => $convId];

            case 'trigger_webhook':
                $eventName = trim((string)($config['event_name'] ?? 'automation.triggered'));
                $webhookData = array_merge($payload, [
                    'automation_triggered_at' => gmdate('Y-m-d\TH:i:s\Z'),
                    'action_config' => $config
                ]);
                $count = WebhookService::dispatch($eventName, $webhookData, $organizationId);
                return ['status' => 'success', 'webhooks_dispatched' => $count];

            case 'notify_team':
                return ['status' => 'success', 'notified' => true, 'target' => $config['target'] ?? 'all_agents'];

            case 'wait_delay':
                $delaySeconds = min(3600, max(1, (int)($config['delay_seconds'] ?? 60)));
                return ['status' => 'success', 'delayed_seconds' => $delaySeconds];

            default:
                return ['status' => 'skipped', 'reason' => "Unsupported action type: {$type}"];
        }
    }

    /**
     * Resolve eligible user for assignment (specific user, round-robin, or language match)
     */
    public static function resolveAssignee(array $config, $arg2, $arg3 = 'default_assignment', array $arg4 = []): ?int
    {
        if (is_array($arg2)) {
            // Called as resolveAssignee($config, $payload, $orgId)
            $payload = $arg2;
            $organizationId = (int)$arg3;
            $stateKey = 'default_assignment';
        } elseif (is_array($arg3)) {
            // Called as resolveAssignee($config, $orgId, $payload)
            $organizationId = (int)$arg2;
            $payload = $arg3;
            $stateKey = 'default_assignment';
        } else {
            // Called as resolveAssignee($config, $orgId, $stateKey, $payload)
            $organizationId = (int)$arg2;
            $stateKey = (string)$arg3;
            $payload = $arg4;
        }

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

        // Multi-Language matching mode
        if ($mode === 'language_match') {
            $targetLang = strtolower((string)($payload['language'] ?? $payload['preferred_language'] ?? 'en'));

            $stmt = $db->prepare('
                SELECT u.id, om.languages
                FROM users u
                INNER JOIN organization_members om ON om.user_id = u.id
                WHERE om.organization_id = :org_id
                  AND u.status = "active"
                  AND om.is_available = 1
                ORDER BY u.id ASC
            ');
            $stmt->execute([':org_id' => $organizationId]);
            $members = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $matchedUserIds = [];
            foreach ($members as $m) {
                $userLangs = json_decode((string)($m['languages'] ?? '[]'), true) ?: [];
                if (in_array($targetLang, array_map('strtolower', $userLangs), true)) {
                    $matchedUserIds[] = (int)$m['id'];
                }
            }

            if (!empty($matchedUserIds)) {
                return self::rotateRoundRobin($organizationId, "lang_{$targetLang}_{$stateKey}", $matchedUserIds);
            }

            // Fallback: fallback_user_id or round-robin among all available
            if (!empty($config['fallback_user_id'])) {
                return (int)$config['fallback_user_id'];
            }
            $allIds = array_column($members, 'id');
            return !empty($allIds) ? self::rotateRoundRobin($organizationId, $stateKey, $allIds) : null;
        }

        if ($mode === 'round_robin') {
            $targetUserIds = $config['user_ids'] ?? [];
            if (!is_array($targetUserIds) || empty($targetUserIds)) {
                // Pick all active, available members in org
                $stmt = $db->prepare('
                    SELECT u.id
                    FROM users u
                    INNER JOIN organization_members om ON om.user_id = u.id
                    WHERE om.organization_id = :org_id
                      AND u.status = "active"
                      AND om.is_available = 1
                    ORDER BY u.id ASC
                ');
                $stmt->execute([':org_id' => $organizationId]);
                $targetUserIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
            } else {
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
        int $latencyMs,
        ?string $eventId = null,
        array $trace = []
    ): void {
        try {
            $db = Database::getConnection();
            $stmt = $db->prepare('
                INSERT INTO automation_executions (
                    organization_id, rule_id, trigger_event, event_id, entity_type, entity_id,
                    status, execution_status, matched_conditions, actions_taken, workflow_trace,
                    error_message, latency_ms
                ) VALUES (
                    :org_id, :rule_id, :trigger_event, :event_id, :entity_type, :entity_id,
                    :status, :exec_status, :matched_conditions, :actions_taken, :workflow_trace,
                    :error_message, :latency_ms
                )
            ');

            $stmt->execute([
                ':org_id' => $organizationId,
                ':rule_id' => $ruleId,
                ':trigger_event' => $triggerEvent,
                ':event_id' => $eventId,
                ':entity_type' => $entityType,
                ':entity_id' => $entityId,
                ':status' => $status === 'completed' ? 'success' : 'failed',
                ':exec_status' => $status,
                ':matched_conditions' => json_encode($matchedConditions, JSON_UNESCAPED_SLASHES),
                ':actions_taken' => json_encode($actionsTaken, JSON_UNESCAPED_SLASHES),
                ':workflow_trace' => !empty($trace) ? json_encode($trace, JSON_UNESCAPED_SLASHES) : null,
                ':error_message' => $errorMessage,
                ':latency_ms' => $latencyMs
            ]);
        } catch (Throwable $e) {
            error_log('Failed to log automation execution: ' . $e->getMessage());
        }
    }

    /**
     * Retry a failed execution with exponential backoff calculation
     */
    public static function retryExecution(int $executionId, int $organizationId): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('
            SELECT ae.*, ar.conditions, ar.actions, ar.trigger_type
            FROM automation_executions ae
            LEFT JOIN automation_rules ar ON ar.id = ae.rule_id
            WHERE ae.id = ? AND ae.organization_id = ?
            LIMIT 1
        ');
        $stmt->execute([$executionId, $organizationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return ['success' => false, 'error' => 'Execution record not found or access denied', 'not_found' => true];
        }

        $attempts = (int)($row['attempts'] ?? 1) + 1;
        $nextRetry = date('Y-m-d H:i:s', time() + min(3600, pow(2, $attempts) * 30));

        $upd = $db->prepare('
            UPDATE automation_executions
            SET execution_status = "retrying", attempts = ?, next_retry_at = ?
            WHERE id = ?
        ');
        $upd->execute([
            $attempts,
            $nextRetry,
            $executionId
        ]);

        // Re-enqueue into automation_queue for asynchronous worker reprocessing
        $qStmt = $db->prepare('
            INSERT INTO automation_queue (organization_id, rule_id, trigger_event, event_id, entity_type, entity_id, payload, status, attempts, next_retry_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, "pending", ?, ?, NOW(), NOW())
        ');
        $eventId = 'retry_' . $executionId . '_' . time();
        $queuePayload = json_encode([
            'execution_id' => $executionId,
            'rule_id' => $row['rule_id'],
            'trigger_event' => $row['trigger_event'],
            'entity_type' => $row['entity_type'],
            'entity_id' => $row['entity_id']
        ]);
        $qStmt->execute([
            $organizationId,
            $row['rule_id'],
            $row['trigger_event'],
            $eventId,
            $row['entity_type'],
            $row['entity_id'],
            $queuePayload,
            $attempts,
            $nextRetry
        ]);

        return [
            'success' => true,
            'execution_id' => $executionId,
            'status' => 'retrying',
            'execution_status' => 'retrying',
            'attempts' => $attempts,
            'next_retry_at' => $nextRetry
        ];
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
                    r.name AS role_name,
                    om.languages,
                    om.is_available
                FROM users u
                INNER JOIN organization_members om ON om.user_id = u.id
                INNER JOIN roles r ON r.id = om.role_id
                WHERE om.organization_id = :org_id
                  AND u.status = "active"
                ORDER BY u.name ASC
            ');
            $stmt->execute([':org_id' => $organizationId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['languages'] = json_decode((string)($r['languages'] ?? '[]'), true) ?: [];
                $r['is_available'] = (bool)($r['is_available'] ?? true);
            }
            return $rows;
        } catch (Throwable $e) {
            error_log('Error getting eligible team members: ' . $e->getMessage());
            return [];
        }
    }
}
