<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use DateTime;
use DateTimeZone;
use PDO;

class AnalyticsService
{
    /**
     * Resolves date range filter and converts to organization timezone and UTC boundaries.
     */
    public static function resolveDateRange(
        PDO $pdo,
        int $organizationId,
        string $range = '30d',
        ?string $customStart = null,
        ?string $customEnd = null,
        ?string $overrideTz = null
    ): array {
        // Fetch organization timezone from business_hours or override parameter
        $tzName = 'UTC';
        if ($overrideTz && in_array($overrideTz, timezone_identifiers_list(), true)) {
            $tzName = $overrideTz;
        } else {
            $stmt = $pdo->prepare('SELECT timezone FROM business_hours WHERE organization_id = ? LIMIT 1');
            $stmt->execute([$organizationId]);
            $fetchedTz = $stmt->fetchColumn();
            if ($fetchedTz && in_array($fetchedTz, timezone_identifiers_list(), true)) {
                $tzName = $fetchedTz;
            }
        }

        $tz = new DateTimeZone($tzName);
        $utcTz = new DateTimeZone('UTC');
        $now = new DateTime('now', $tz);

        $range = strtolower(trim($range));
        $grouping = 'day';

        switch ($range) {
            case 'today':
                $start = (clone $now)->setTime(0, 0, 0);
                $end = (clone $now)->setTime(23, 59, 59);
                $days = 1;
                $grouping = 'hour';
                $rangeLabel = 'Today';
                break;

            case 'week':
            case '7d':
                $start = (clone $now)->modify('-6 days')->setTime(0, 0, 0);
                $end = (clone $now)->setTime(23, 59, 59);
                $days = 7;
                $rangeLabel = 'Last 7 Days';
                break;

            case '90d':
                $start = (clone $now)->modify('-89 days')->setTime(0, 0, 0);
                $end = (clone $now)->setTime(23, 59, 59);
                $days = 90;
                $rangeLabel = 'Last 90 Days';
                break;

            case 'custom':
                if ($customStart && $customEnd) {
                    $cStart = DateTime::createFromFormat('Y-m-d', trim($customStart), $tz);
                    $cEnd = DateTime::createFromFormat('Y-m-d', trim($customEnd), $tz);

                    if ($cStart && $cEnd && $cStart <= $cEnd) {
                        $start = $cStart->setTime(0, 0, 0);
                        $end = $cEnd->setTime(23, 59, 59);
                        $diff = $start->diff($end);
                        $days = (int) $diff->days + 1;
                        if ($days <= 1) {
                            $grouping = 'hour';
                        }
                        $rangeLabel = $start->format('M j, Y') . ' - ' . $end->format('M j, Y');
                        break;
                    }
                }
                // Fallback to 30d if custom format invalid
                $range = '30d';
                // fallthrough to 30d
            case 'month':
            case '30d':
            default:
                $range = '30d';
                $start = (clone $now)->modify('-29 days')->setTime(0, 0, 0);
                $end = (clone $now)->setTime(23, 59, 59);
                $days = 30;
                $rangeLabel = 'Last 30 Days';
                break;
        }

        // Calculate duration and previous period of identical length for comparison
        $durationSeconds = $end->getTimestamp() - $start->getTimestamp() + 1;
        $prevEnd = (clone $start)->modify('-1 second');
        $prevStart = (clone $start)->modify("-{$durationSeconds} seconds");

        // UTC equivalents for database timestamp queries
        $utcStart = (clone $start)->setTimezone($utcTz);
        $utcEnd = (clone $end)->setTimezone($utcTz);
        $utcPrevStart = (clone $prevStart)->setTimezone($utcTz);
        $utcPrevEnd = (clone $prevEnd)->setTimezone($utcTz);

        // Generate timeline intervals for zero-filling charts
        $timeline = [];
        if ($grouping === 'hour') {
            $curr = clone $start;
            while ($curr <= $end) {
                $key = $curr->format('Y-m-d H:00');
                $label = $curr->format('g A');
                $timeline[$key] = [
                    'key' => $key,
                    'label' => $label,
                    'date' => $curr->format('Y-m-d'),
                    'hour' => (int) $curr->format('H')
                ];
                $curr->modify('+1 hour');
            }
        } else {
            $curr = clone $start;
            while ($curr <= $end) {
                $key = $curr->format('Y-m-d');
                $label = $curr->format('M j');
                $timeline[$key] = [
                    'key' => $key,
                    'label' => $label,
                    'date' => $key
                ];
                $curr->modify('+1 day');
            }
        }

        return [
            'range' => $range,
            'range_label' => $rangeLabel,
            'timezone' => $tzName,
            'grouping' => $grouping,
            'days' => $days,
            'local_start' => $start->format('Y-m-d H:i:s'),
            'local_end' => $end->format('Y-m-d H:i:s'),
            'utc_start' => $utcStart->format('Y-m-d H:i:s'),
            'utc_end' => $utcEnd->format('Y-m-d H:i:s'),
            'utc_prev_start' => $utcPrevStart->format('Y-m-d H:i:s'),
            'utc_prev_end' => $utcPrevEnd->format('Y-m-d H:i:s'),
            'timeline' => $timeline
        ];
    }

    /**
     * Compute percentage change between current and previous periods.
     * Returns null if previous period has zero baseline to prevent misleading +100% growth.
     */
    public static function calcPercentChange(float|int $current, float|int|null $previous = null): ?float
    {
        if ($previous === null || $previous == 0) {
            return $current == 0 ? 0.0 : null;
        }

        return round((($current - $previous) / $previous) * 100.0, 1);
    }

    /**
     * Compute real average response time from usage_logs (primary) or message timestamp differentials (fallback).
     */
    public static function calculateAverageResponseTime(
        PDO $pdo,
        int $organizationId,
        string $utcStart,
        string $utcEnd,
        ?int $botId = null
    ): ?float {
        $botCondition = $botId ? ' AND b.id = :bot_id' : '';
        $params = [
            'org_id' => $organizationId,
            'start' => $utcStart,
            'end' => $utcEnd
        ];
        if ($botId) {
            $params['bot_id'] = $botId;
        }

        // 1. Primary: check usage_logs for recorded LLM latency
        $sqlUsage = "
            SELECT AVG(u.response_time_ms) as avg_ms
            FROM usage_logs u
            JOIN bots b ON b.id = u.bot_id
            WHERE b.organization_id = :org_id
              AND u.created_at >= :start AND u.created_at <= :end
              {$botCondition}
        ";
        $stmtUsage = $pdo->prepare($sqlUsage);
        $stmtUsage->execute($params);
        $avgMs = (float) $stmtUsage->fetchColumn();
        if ($avgMs > 0) {
            return round($avgMs / 1000.0, 2);
        }

        // 2. Fallback: calculate timestamp difference between user message and immediate next assistant reply
        // Cap outliers at 300 seconds (5 minutes) to represent realistic interactive chatbot turns,
        // ignoring multi-day/multi-hour offline gaps.
        $sqlDiff = "
            SELECT AVG(diff_sec) as avg_diff_sec
            FROM (
                SELECT TIMESTAMPDIFF(SECOND, m1.created_at, m2.created_at) as diff_sec
                FROM messages m1
                JOIN messages m2 ON m2.conversation_id = m1.conversation_id 
                  AND m2.id = (
                      SELECT MIN(m3.id) FROM messages m3 
                      WHERE m3.conversation_id = m1.conversation_id 
                        AND m3.id > m1.id 
                        AND m3.role = 'assistant'
                  )
                JOIN conversations c ON c.id = m1.conversation_id
                JOIN bots b ON b.id = c.bot_id
                WHERE b.organization_id = :org_id
                  AND c.deleted_at IS NULL
                  AND m1.created_at >= :start AND m1.created_at <= :end
                  AND m1.role = 'user'
                  {$botCondition}
            ) t
            WHERE diff_sec BETWEEN 0 AND 300
        ";
        $stmtDiff = $pdo->prepare($sqlDiff);
        $stmtDiff->execute($params);
        $avgDiff = $stmtDiff->fetchColumn();

        if ($avgDiff !== false && $avgDiff !== null) {
            return round((float) $avgDiff, 1);
        }

        return null;
    }

    /**
     * Get Overview KPI Cards & Performance Summary.
     */
    public static function getOverview(
        PDO $pdo,
        int $organizationId,
        array $df,
        ?int $botId = null,
        ?string $channel = null
    ): array {
        $botCondition = $botId ? ' AND b.id = :bot_id' : '';
        $paramsCurrent = [
            'org_id' => $organizationId,
            'start' => $df['utc_start'],
            'end' => $df['utc_end']
        ];
        $paramsPrev = [
            'org_id' => $organizationId,
            'start' => $df['utc_prev_start'],
            'end' => $df['utc_prev_end']
        ];
        if ($botId) {
            $paramsCurrent['bot_id'] = $botId;
            $paramsPrev['bot_id'] = $botId;
        }

        // 1. Total Conversations & Status Breakdown (Current)
        $sqlConv = "
            SELECT 
                COUNT(c.id) as total_conversations,
                COUNT(CASE WHEN c.status = 'open' THEN 1 END) as open_conversations,
                COUNT(CASE WHEN c.status = 'resolved' THEN 1 END) as resolved_conversations,
                COUNT(DISTINCT c.session_id) as unique_sessions,
                AVG(CASE WHEN c.status = 'resolved' AND c.resolved_at IS NOT NULL 
                    THEN TIMESTAMPDIFF(SECOND, c.created_at, c.resolved_at) END) as avg_resolution_time_sec
            FROM conversations c
            JOIN bots b ON b.id = c.bot_id
            WHERE b.organization_id = :org_id
              AND c.deleted_at IS NULL
              AND c.created_at >= :start AND c.created_at <= :end
              {$botCondition}
        ";
        $stmt = $pdo->prepare($sqlConv);
        $stmt->execute($paramsCurrent);
        $convCurrent = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // Previous Period Conversations
        $stmt = $pdo->prepare($sqlConv);
        $stmt->execute($paramsPrev);
        $convPrev = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $totalConv = (int) ($convCurrent['total_conversations'] ?? 0);
        $prevTotalConv = (int) ($convPrev['total_conversations'] ?? 0);
        $openConv = (int) ($convCurrent['open_conversations'] ?? 0);
        $resolvedConv = (int) ($convCurrent['resolved_conversations'] ?? 0);
        $resolutionRate = $totalConv > 0 ? round(($resolvedConv / $totalConv) * 100.0, 1) : 0.0;
        $prevResRate = $prevTotalConv > 0 ? round(((int)($convPrev['resolved_conversations'] ?? 0) / $prevTotalConv) * 100.0, 1) : 0.0;
        $avgResolutionTimeSec = round((float) ($convCurrent['avg_resolution_time_sec'] ?? 0), 1);

        // 2. Unique Visitor Sessions & CRM Contacts in period
        $uniqueSessions = (int) ($convCurrent['unique_sessions'] ?? 0);
        $prevUniqueSessions = (int) ($convPrev['unique_sessions'] ?? 0);

        $sqlContacts = "
            SELECT COUNT(id) as total_contacts
            FROM contacts
            WHERE organization_id = :org_id
              AND created_at >= :start AND created_at <= :end
        ";
        $stmt = $pdo->prepare($sqlContacts);
        $stmt->execute(['org_id' => $organizationId, 'start' => $df['utc_start'], 'end' => $df['utc_end']]);
        $contactsCurrent = (int) $stmt->fetchColumn();

        $stmt->execute(['org_id' => $organizationId, 'start' => $df['utc_prev_start'], 'end' => $df['utc_prev_end']]);
        $contactsPrev = (int) $stmt->fetchColumn();

        // 3. Message Counts (AI vs User)
        $sqlMsgs = "
            SELECT 
                COUNT(m.id) as total_messages,
                COUNT(CASE WHEN m.role = 'assistant' THEN 1 END) as ai_messages,
                COUNT(CASE WHEN m.role = 'user' THEN 1 END) as user_messages
            FROM messages m
            JOIN conversations c ON c.id = m.conversation_id
            JOIN bots b ON b.id = c.bot_id
            WHERE b.organization_id = :org_id
              AND c.deleted_at IS NULL
              AND m.created_at >= :start AND m.created_at <= :end
              {$botCondition}
        ";
        $stmt = $pdo->prepare($sqlMsgs);
        $stmt->execute($paramsCurrent);
        $msgsCurrent = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $stmt = $pdo->prepare($sqlMsgs);
        $stmt->execute($paramsPrev);
        $msgsPrev = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $totalMsgs = (int) ($msgsCurrent['total_messages'] ?? 0);
        $prevTotalMsgs = (int) ($msgsPrev['total_messages'] ?? 0);
        $aiMsgs = (int) ($msgsCurrent['ai_messages'] ?? 0);
        $prevAiMsgs = (int) ($msgsPrev['ai_messages'] ?? 0);
        $userMsgs = (int) ($msgsCurrent['user_messages'] ?? 0);

        // 4. Real Average Response Time (No hardcoding)
        $avgResponseTimeSec = self::calculateAverageResponseTime($pdo, $organizationId, $df['utc_start'], $df['utc_end'], $botId);
        $prevAvgResponseTimeSec = self::calculateAverageResponseTime($pdo, $organizationId, $df['utc_prev_start'], $df['utc_prev_end'], $botId);

        $respChangePct = ($avgResponseTimeSec !== null && $prevAvgResponseTimeSec !== null)
            ? self::calcPercentChange($avgResponseTimeSec, $prevAvgResponseTimeSec)
            : null;

        // 5. Leads Generated and Status Breakdown
        $sqlLeads = "
            SELECT 
                COUNT(l.id) as total_leads,
                COUNT(CASE WHEN UPPER(l.status) IN ('QUALIFIED', 'CONVERTED') THEN 1 END) as qualified_leads,
                COUNT(CASE WHEN UPPER(l.status) = 'CONTACTED' THEN 1 END) as contacted_leads,
                COUNT(CASE WHEN UPPER(l.status) = 'NEW' THEN 1 END) as new_leads,
                COUNT(CASE WHEN UPPER(l.status) = 'UNQUALIFIED' THEN 1 END) as unqualified_leads,
                COUNT(CASE WHEN UPPER(l.status) = 'CONVERTED' THEN 1 END) as converted_leads
            FROM leads l
            JOIN bots b ON b.id = l.bot_id
            WHERE b.organization_id = :org_id
              AND l.created_at >= :start AND l.created_at <= :end
              {$botCondition}
        ";
        $stmt = $pdo->prepare($sqlLeads);
        $stmt->execute($paramsCurrent);
        $leadsCurrent = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $stmt = $pdo->prepare($sqlLeads);
        $stmt->execute($paramsPrev);
        $leadsPrev = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $totalLeads = (int) ($leadsCurrent['total_leads'] ?? 0);
        $prevTotalLeads = (int) ($leadsPrev['total_leads'] ?? 0);
        $qualifiedLeads = (int) ($leadsCurrent['qualified_leads'] ?? 0);
        $prevQualifiedLeads = (int) ($leadsPrev['qualified_leads'] ?? 0);
        $leadConversionRate = $totalLeads > 0 ? round(($qualifiedLeads / $totalLeads) * 100.0, 1) : 0.0;
        $prevLeadConversionRate = $prevTotalLeads > 0 ? round(($prevQualifiedLeads / $prevTotalLeads) * 100.0, 1) : 0.0;

        // 6. Unanswered Conversations (conversations with 0 assistant messages)
        $sqlUnanswered = "
            SELECT COUNT(c.id)
            FROM conversations c
            JOIN bots b ON b.id = c.bot_id
            WHERE b.organization_id = :org_id
              AND c.deleted_at IS NULL
              AND c.created_at >= :start AND c.created_at <= :end
              {$botCondition}
              AND NOT EXISTS (
                  SELECT 1 FROM messages m 
                  WHERE m.conversation_id = c.id AND m.role = 'assistant'
              )
        ";
        $stmt = $pdo->prepare($sqlUnanswered);
        $stmt->execute($paramsCurrent);
        $unansweredConv = (int) $stmt->fetchColumn();

        // 7. Token Usage (Authoritative source: usage_logs, fallback: messages)
        $sqlUsageTokens = "
            SELECT 
                COALESCE(SUM(u.prompt_tokens), 0) as prompt_tokens,
                COALESCE(SUM(u.completion_tokens), 0) as completion_tokens,
                COALESCE(SUM(u.prompt_tokens + u.completion_tokens), 0) as total_tokens
            FROM usage_logs u
            JOIN bots b ON b.id = u.bot_id
            WHERE b.organization_id = :org_id
              AND u.created_at >= :start AND u.created_at <= :end
              {$botCondition}
        ";
        $stmtTokens = $pdo->prepare($sqlUsageTokens);
        $stmtTokens->execute($paramsCurrent);
        $usageRow = $stmtTokens->fetch(PDO::FETCH_ASSOC) ?: [];

        $stmtTokens->execute($paramsPrev);
        $usagePrevRow = $stmtTokens->fetch(PDO::FETCH_ASSOC) ?: [];

        $currPromptTokens = (int) ($usageRow['prompt_tokens'] ?? 0);
        $currCompletionTokens = (int) ($usageRow['completion_tokens'] ?? 0);
        $currTotalTokens = (int) ($usageRow['total_tokens'] ?? 0);

        $prevPromptTokens = (int) ($usagePrevRow['prompt_tokens'] ?? 0);
        $prevCompletionTokens = (int) ($usagePrevRow['completion_tokens'] ?? 0);
        $prevTotalTokens = (int) ($usagePrevRow['total_tokens'] ?? 0);

        $tokenSource = 'usage_logs';

        // Fallback: check messages token_count if usage_logs has 0
        if ($currTotalTokens === 0) {
            $sqlMsgTokens = "
                SELECT COALESCE(SUM(m.token_count), 0) as total_tokens
                FROM messages m
                JOIN conversations c ON c.id = m.conversation_id
                JOIN bots b ON b.id = c.bot_id
                WHERE b.organization_id = :org_id
                  AND c.deleted_at IS NULL
                  AND m.created_at >= :start AND m.created_at <= :end
                  {$botCondition}
            ";
            $stmtMsgTokens = $pdo->prepare($sqlMsgTokens);
            $stmtMsgTokens->execute($paramsCurrent);
            $currMsgTokens = (int) $stmtMsgTokens->fetchColumn();

            $stmtMsgTokens->execute($paramsPrev);
            $prevMsgTokens = (int) $stmtMsgTokens->fetchColumn();

            if ($currMsgTokens > 0 || $prevMsgTokens > 0) {
                $currTotalTokens = $currMsgTokens;
                $prevTotalTokens = $prevMsgTokens;
                $tokenSource = 'messages';
            }
        }

        $formattedTokens = self::formatTokens($currTotalTokens);

        return [
            'date_range' => [
                'label' => $df['range_label'],
                'range' => $df['range'],
                'timezone' => $df['timezone'],
                'local_start' => $df['local_start'],
                'local_end' => $df['local_end']
            ],
            'kpis' => [
                'conversations' => [
                    'value' => $totalConv,
                    'previous' => $prevTotalConv,
                    'change_pct' => self::calcPercentChange($totalConv, $prevTotalConv),
                    'open' => $openConv,
                    'resolved' => $resolvedConv,
                    'unanswered' => $unansweredConv
                ],
                'unique_users' => [
                    'value' => $uniqueSessions,
                    'previous' => $prevUniqueSessions,
                    'change_pct' => self::calcPercentChange($uniqueSessions, $prevUniqueSessions),
                    'unique_sessions' => $uniqueSessions,
                    'total_contacts' => $contactsCurrent,
                    'label' => 'Unique Visitors'
                ],
                'active_users' => [
                    'value' => $uniqueSessions,
                    'previous' => $prevUniqueSessions,
                    'change_pct' => self::calcPercentChange($uniqueSessions, $prevUniqueSessions),
                    'unique_sessions' => $uniqueSessions,
                    'total_contacts' => $contactsCurrent,
                    'label' => 'Active Users'
                ],
                'ai_messages' => [
                    'value' => $aiMsgs,
                    'previous' => $prevAiMsgs,
                    'change_pct' => self::calcPercentChange($aiMsgs, $prevAiMsgs),
                    'total_messages' => $totalMsgs,
                    'user_messages' => $userMsgs
                ],
                'avg_response_time' => [
                    'value_sec' => $avgResponseTimeSec,
                    'previous_sec' => $prevAvgResponseTimeSec,
                    'change_pct' => $respChangePct,
                    'formatted' => $avgResponseTimeSec !== null ? ($avgResponseTimeSec < 60 ? $avgResponseTimeSec . 's' : self::formatDuration($avgResponseTimeSec)) : 'N/A',
                    'has_data' => $avgResponseTimeSec !== null
                ],
                'resolution_rate' => [
                    'value_pct' => $resolutionRate,
                    'previous_pct' => $prevResRate,
                    'change_pct' => round($resolutionRate - $prevResRate, 1),
                    'avg_resolution_time_sec' => $avgResolutionTimeSec,
                    'formatted_resolution_time' => self::formatDuration($avgResolutionTimeSec)
                ],
                'leads_generated' => [
                    'value' => $totalLeads,
                    'previous' => $prevTotalLeads,
                    'change_pct' => self::calcPercentChange($totalLeads, $prevTotalLeads),
                    'new' => (int) ($leadsCurrent['new_leads'] ?? 0),
                    'contacted' => (int) ($leadsCurrent['contacted_leads'] ?? 0),
                    'qualified' => $qualifiedLeads,
                    'unqualified' => (int) ($leadsCurrent['unqualified_leads'] ?? 0),
                    'converted' => (int) ($leadsCurrent['converted_leads'] ?? 0)
                ],
                'qualified_leads' => [
                    'value' => $qualifiedLeads,
                    'previous' => $prevQualifiedLeads,
                    'change_pct' => self::calcPercentChange($qualifiedLeads, $prevQualifiedLeads),
                    'conversion_rate_pct' => $leadConversionRate
                ],
                'total_usage' => [
                    'value' => $currTotalTokens,
                    'previous' => $prevTotalTokens,
                    'change_pct' => self::calcPercentChange($currTotalTokens, $prevTotalTokens),
                    'prompt_tokens' => $currPromptTokens,
                    'completion_tokens' => $currCompletionTokens,
                    'formatted' => $formattedTokens,
                    'source' => $tokenSource,
                    'label' => 'Total Usage'
                ]
            ],
            'status_breakdown' => [
                'open' => [
                    'count' => $openConv,
                    'pct' => $totalConv > 0 ? round(($openConv / $totalConv) * 100.0, 1) : 0.0
                ],
                'resolved' => [
                    'count' => $resolvedConv,
                    'pct' => $totalConv > 0 ? round(($resolvedConv / $totalConv) * 100.0, 1) : 0.0
                ]
            ]
        ];
    }

    /**
     * Get Conversation Volume & Response Time Time-Series.
     */
    public static function getConversationTrends(
        PDO $pdo,
        int $organizationId,
        array $df,
        ?int $botId = null,
        ?string $channel = null
    ): array {
        $tzOffset = self::getTimezoneOffsetString($df['timezone']);
        $grouping = $df['grouping'];
        $botCondition = $botId ? ' AND b.id = :bot_id' : '';

        $timeFormat = $grouping === 'hour' 
            ? "DATE_FORMAT(CONVERT_TZ(c.created_at, '+00:00', '{$tzOffset}'), '%Y-%m-%d %H:00')"
            : "DATE_FORMAT(CONVERT_TZ(c.created_at, '+00:00', '{$tzOffset}'), '%Y-%m-%d')";

        $sql = "
            SELECT 
                {$timeFormat} as time_bucket,
                COUNT(c.id) as total_conversations,
                COUNT(CASE WHEN c.status = 'resolved' THEN 1 END) as resolved_conversations
            FROM conversations c
            JOIN bots b ON b.id = c.bot_id
            WHERE b.organization_id = :org_id
              AND c.deleted_at IS NULL
              AND c.created_at >= :start AND c.created_at <= :end
              {$botCondition}
            GROUP BY time_bucket
            ORDER BY time_bucket ASC
        ";

        $params = [
            'org_id' => $organizationId,
            'start' => $df['utc_start'],
            'end' => $df['utc_end']
        ];
        if ($botId) {
            $params['bot_id'] = $botId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $convRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $convMap = [];
        foreach ($convRows as $r) {
            $convMap[$r['time_bucket']] = $r;
        }

        // Response time trend from usage_logs (or message timestamp differences)
        $msgTimeFormat = $grouping === 'hour'
            ? "DATE_FORMAT(CONVERT_TZ(u.created_at, '+00:00', '{$tzOffset}'), '%Y-%m-%d %H:00')"
            : "DATE_FORMAT(CONVERT_TZ(u.created_at, '+00:00', '{$tzOffset}'), '%Y-%m-%d')";

        $sqlUsage = "
            SELECT 
                {$msgTimeFormat} as time_bucket,
                AVG(u.response_time_ms) as avg_ms
            FROM usage_logs u
            JOIN bots b ON b.id = u.bot_id
            WHERE b.organization_id = :org_id
              AND u.created_at >= :start AND u.created_at <= :end
              {$botCondition}
            GROUP BY time_bucket
            ORDER BY time_bucket ASC
        ";
        $stmtUsage = $pdo->prepare($sqlUsage);
        $stmtUsage->execute($params);
        $usageRows = $stmtUsage->fetchAll(PDO::FETCH_ASSOC);
        $usageMap = [];
        foreach ($usageRows as $u) {
            if ((float) $u['avg_ms'] > 0) {
                $usageMap[$u['time_bucket']] = (float) $u['avg_ms'];
            }
        }

        // If usage_logs has no data for this period, fallback to message turn timestamp differences per time bucket
        if (empty($usageMap)) {
            $msgDiffTimeFormat = $grouping === 'hour'
                ? "DATE_FORMAT(CONVERT_TZ(t.created_at, '+00:00', '{$tzOffset}'), '%Y-%m-%d %H:00')"
                : "DATE_FORMAT(CONVERT_TZ(t.created_at, '+00:00', '{$tzOffset}'), '%Y-%m-%d')";

            $sqlMsgDiff = "
                SELECT 
                    {$msgDiffTimeFormat} as time_bucket,
                    AVG(diff_sec) as avg_sec
                FROM (
                    SELECT 
                        m1.created_at,
                        TIMESTAMPDIFF(SECOND, m1.created_at, m2.created_at) as diff_sec
                    FROM messages m1
                    JOIN messages m2 ON m2.conversation_id = m1.conversation_id 
                      AND m2.id = (
                          SELECT MIN(m3.id) FROM messages m3 
                          WHERE m3.conversation_id = m1.conversation_id 
                            AND m3.id > m1.id 
                            AND m3.role = 'assistant'
                      )
                    JOIN conversations c ON c.id = m1.conversation_id
                    JOIN bots b ON b.id = c.bot_id
                    WHERE b.organization_id = :org_id
                      AND c.deleted_at IS NULL
                      AND m1.created_at >= :start AND m1.created_at <= :end
                      AND m1.role = 'user'
                      {$botCondition}
                ) t
                WHERE diff_sec BETWEEN 0 AND 300
                GROUP BY time_bucket
                ORDER BY time_bucket ASC
            ";
            $stmtMsgDiff = $pdo->prepare($sqlMsgDiff);
            $stmtMsgDiff->execute($params);
            $msgDiffRows = $stmtMsgDiff->fetchAll(PDO::FETCH_ASSOC);
            foreach ($msgDiffRows as $row) {
                if ((float) $row['avg_sec'] > 0) {
                    $usageMap[$row['time_bucket']] = ((float) $row['avg_sec']) * 1000.0;
                }
            }
        }

        // Zero-fill timeline
        $series = [];
        foreach ($df['timeline'] as $key => $meta) {
            $convData = $convMap[$key] ?? null;
            $avgMs = $usageMap[$key] ?? 0;
            $avgSec = $avgMs > 0 ? round($avgMs / 1000.0, 2) : 0.0;

            $series[] = [
                'key' => $key,
                'label' => $meta['label'],
                'date' => $meta['date'] ?? $key,
                'conversations' => (int) ($convData['total_conversations'] ?? 0),
                'resolved' => (int) ($convData['resolved_conversations'] ?? 0),
                'avg_response_time_sec' => $avgSec
            ];
        }

        return [
            'grouping' => $grouping,
            'series' => $series
        ];
    }

    /**
     * Get Lead Trends & Realistic Conversion Funnel Breakdown.
     */
    public static function getLeadAnalytics(
        PDO $pdo,
        int $organizationId,
        array $df,
        ?int $botId = null,
        ?string $channel = null
    ): array {
        $tzOffset = self::getTimezoneOffsetString($df['timezone']);
        $grouping = $df['grouping'];
        $botCondition = $botId ? ' AND b.id = :bot_id' : '';

        $timeFormat = $grouping === 'hour' 
            ? "DATE_FORMAT(CONVERT_TZ(l.created_at, '+00:00', '{$tzOffset}'), '%Y-%m-%d %H:00')"
            : "DATE_FORMAT(CONVERT_TZ(l.created_at, '+00:00', '{$tzOffset}'), '%Y-%m-%d')";

        $params = [
            'org_id' => $organizationId,
            'start' => $df['utc_start'],
            'end' => $df['utc_end']
        ];
        if ($botId) {
            $params['bot_id'] = $botId;
        }

        $sql = "
            SELECT 
                {$timeFormat} as time_bucket,
                COUNT(l.id) as total_leads,
                COUNT(CASE WHEN UPPER(l.status) IN ('QUALIFIED', 'CONVERTED') THEN 1 END) as qualified_leads
            FROM leads l
            JOIN bots b ON b.id = l.bot_id
            WHERE b.organization_id = :org_id
              AND l.created_at >= :start AND l.created_at <= :end
              {$botCondition}
            GROUP BY time_bucket
            ORDER BY time_bucket ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $leadMap = [];
        foreach ($rows as $r) {
            $leadMap[$r['time_bucket']] = $r;
        }

        $series = [];
        foreach ($df['timeline'] as $key => $meta) {
            $d = $leadMap[$key] ?? null;
            $series[] = [
                'key' => $key,
                'label' => $meta['label'],
                'date' => $meta['date'] ?? $key,
                'leads' => (int) ($d['total_leads'] ?? 0),
                'qualified' => (int) ($d['qualified_leads'] ?? 0)
            ];
        }

        // Unique Visitors & Contacts Count
        $stmtSessions = $pdo->prepare("
            SELECT COUNT(DISTINCT c.session_id) 
            FROM conversations c 
            JOIN bots b ON b.id = c.bot_id 
            WHERE b.organization_id = :org_id AND c.deleted_at IS NULL AND c.created_at >= :start AND c.created_at <= :end
            {$botCondition}
        ");
        $stmtSessions->execute($params);
        $uniqueVisitors = (int) $stmtSessions->fetchColumn();

        // Leads Breakdown by Real Statuses
        $stmtLeadCounts = $pdo->prepare("
            SELECT 
                COUNT(l.id) as total_leads,
                COUNT(CASE WHEN UPPER(l.status) IN ('CONTACTED', 'QUALIFIED', 'CONVERTED') THEN 1 END) as contacted_engaged,
                COUNT(CASE WHEN UPPER(l.status) IN ('QUALIFIED', 'CONVERTED') THEN 1 END) as qualified,
                COUNT(CASE WHEN UPPER(l.status) = 'CONVERTED' THEN 1 END) as converted,
                COUNT(CASE WHEN UPPER(l.status) = 'NEW' THEN 1 END) as new_leads,
                COUNT(CASE WHEN UPPER(l.status) = 'UNQUALIFIED' THEN 1 END) as unqualified
            FROM leads l
            JOIN bots b ON b.id = l.bot_id
            WHERE b.organization_id = :org_id
              AND l.created_at >= :start AND l.created_at <= :end
              {$botCondition}
        ");
        $stmtLeadCounts->execute($params);
        $lCounts = $stmtLeadCounts->fetch(PDO::FETCH_ASSOC) ?: [];

        $totalLeads = (int) ($lCounts['total_leads'] ?? 0);
        $contactedEngaged = (int) ($lCounts['contacted_engaged'] ?? 0);
        $qualified = (int) ($lCounts['qualified'] ?? 0);
        $converted = (int) ($lCounts['converted'] ?? 0);

        // Standard B2B Lead Conversion Funnel
        $leadBase = max($totalLeads, 1);
        $funnel = [
            [
                'step' => 'Total Inbound Leads',
                'count' => $totalLeads,
                'pct' => 100.0,
                'color' => '#6941c6'
            ],
            [
                'step' => 'Contacted / Engaged',
                'count' => $contactedEngaged,
                'pct' => $totalLeads > 0 ? round(($contactedEngaged / $leadBase) * 100.0, 1) : 0.0,
                'color' => '#7f56d9'
            ],
            [
                'step' => 'Qualified Prospects',
                'count' => $qualified,
                'pct' => $totalLeads > 0 ? round(($qualified / $leadBase) * 100.0, 1) : 0.0,
                'color' => '#9e77ed'
            ],
            [
                'step' => 'Converted Won',
                'count' => $converted,
                'pct' => $totalLeads > 0 ? round(($converted / $leadBase) * 100.0, 1) : 0.0,
                'color' => '#12b76a'
            ]
        ];

        // Lead Assignment Distribution
        $sqlAssign = "
            SELECT 
                COALESCE(u.name, 'Unassigned') as assignee_name,
                COUNT(l.id) as leads_count
            FROM leads l
            JOIN bots b ON b.id = l.bot_id
            LEFT JOIN users u ON u.id = l.assigned_user_id
            WHERE b.organization_id = :org_id
              AND l.created_at >= :start AND l.created_at <= :end
              {$botCondition}
            GROUP BY assignee_name
            ORDER BY leads_count DESC
        ";
        $stmtAssign = $pdo->prepare($sqlAssign);
        $stmtAssign->execute($params);
        $assignments = $stmtAssign->fetchAll(PDO::FETCH_ASSOC);

        return [
            'series' => $series,
            'funnel' => $funnel,
            'unique_visitors' => $uniqueVisitors,
            'status_distribution' => [
                'NEW' => (int) ($lCounts['new_leads'] ?? 0),
                'CONTACTED' => (int) ($lCounts['contacted_engaged'] ?? 0) - $qualified,
                'QUALIFIED' => $qualified,
                'UNQUALIFIED' => (int) ($lCounts['unqualified'] ?? 0),
                'CONVERTED' => $converted
            ],
            'assignments' => $assignments
        ];
    }

    /**
     * Get AI Agent / Bot Performance Comparison Table.
     */
    public static function getAgentPerformance(
        PDO $pdo,
        int $organizationId,
        array $df,
        ?int $botId = null,
        string $status = 'active'
    ): array {
        $statusCondition = $status !== '' ? ' AND b.status = :status' : '';
        $botCondition = $botId ? ' AND b.id = :bot_id' : '';
        $params = [
            'org_id' => $organizationId,
            'start1' => $df['utc_start'],
            'end1' => $df['utc_end'],
            'start2' => $df['utc_start'],
            'end2' => $df['utc_end']
        ];
        if ($status !== '') {
            $params['status'] = $status;
        }
        if ($botId) {
            $params['bot_id'] = $botId;
        }

        $sql = "
            SELECT 
                b.id as bot_id,
                b.name as bot_name,
                b.status as bot_status,
                COUNT(DISTINCT c.id) as total_conversations,
                COUNT(DISTINCT CASE WHEN c.status = 'resolved' THEN c.id END) as resolved_conversations,
                COUNT(DISTINCT l.id) as leads_captured,
                COUNT(DISTINCT CASE WHEN UPPER(l.status) IN ('QUALIFIED', 'CONVERTED') THEN l.id END) as qualified_leads
            FROM bots b
            LEFT JOIN conversations c ON c.bot_id = b.id AND c.deleted_at IS NULL AND c.created_at >= :start1 AND c.created_at <= :end1
            LEFT JOIN leads l ON l.bot_id = b.id AND l.created_at >= :start2 AND l.created_at <= :end2
            WHERE b.organization_id = :org_id
              {$statusCondition}
              {$botCondition}
            GROUP BY b.id, b.name, b.status
            ORDER BY total_conversations DESC, b.id ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $bots = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $totalOrgConversations = 0;
        foreach ($bots as $b) {
            $totalOrgConversations += (int) $b['total_conversations'];
        }

        // Fetch average response times per bot (without hardcoding)
        $usageParams = [
            'org_id' => $organizationId,
            'start' => $df['utc_start'],
            'end' => $df['utc_end']
        ];
        if ($botId) {
            $usageParams['bot_id'] = $botId;
        }

        $sqlUsage = "
            SELECT u.bot_id, AVG(u.response_time_ms) as avg_ms
            FROM usage_logs u
            JOIN bots b ON b.id = u.bot_id
            WHERE b.organization_id = :org_id
              AND u.created_at >= :start AND u.created_at <= :end
              {$botCondition}
            GROUP BY u.bot_id
        ";
        $stmtUsage = $pdo->prepare($sqlUsage);
        $stmtUsage->execute($usageParams);
        $usagePerBot = [];
        while ($row = $stmtUsage->fetch(PDO::FETCH_ASSOC)) {
            $usagePerBot[(int) $row['bot_id']] = (float) $row['avg_ms'];
        }

        $result = [];
        foreach ($bots as $b) {
            $cCount = (int) $b['total_conversations'];
            $rCount = (int) $b['resolved_conversations'];
            $resRate = $cCount > 0 ? round(($rCount / $cCount) * 100.0, 1) : 0.0;
            $sharePct = $totalOrgConversations > 0 ? round(($cCount / $totalOrgConversations) * 100.0, 1) : 0.0;
            
            $bId = (int) $b['bot_id'];
            $avgSec = isset($usagePerBot[$bId]) && $usagePerBot[$bId] > 0
                ? round($usagePerBot[$bId] / 1000.0, 2)
                : self::calculateAverageResponseTime($pdo, $organizationId, $df['utc_start'], $df['utc_end'], $bId);

            $result[] = [
                'bot_id' => $bId,
                'bot_name' => $b['bot_name'],
                'bot_status' => $b['bot_status'],
                'conversations' => $cCount,
                'resolved' => $rCount,
                'resolution_rate_pct' => $resRate,
                'leads_captured' => (int) $b['leads_captured'],
                'qualified_leads' => (int) $b['qualified_leads'],
                'avg_response_time_sec' => $avgSec,
                'formatted_response_time' => $avgSec !== null ? ($avgSec < 60 ? $avgSec . 's' : self::formatDuration($avgSec)) : 'N/A',
                'volume_share_pct' => $sharePct
            ];
        }

        return $result;
    }

    /**
     * Get Channel Attribution Breakdown based on actual persisted records.
     */
    public static function getChannelPerformance(
        PDO $pdo,
        int $organizationId,
        array $df,
        ?int $botId = null
    ): array {
        $botCondition = $botId ? ' AND b.id = :bot_id' : '';
        $params = [
            'org_id' => $organizationId,
            'start' => $df['utc_start'],
            'end' => $df['utc_end']
        ];
        if ($botId) {
            $params['bot_id'] = $botId;
        }

        // Widget conversations count
        $sql = "
            SELECT 
                COUNT(c.id) as widget_conversations
            FROM conversations c
            JOIN bots b ON b.id = c.bot_id
            WHERE b.organization_id = :org_id
              AND c.deleted_at IS NULL
              AND c.created_at >= :start AND c.created_at <= :end
              {$botCondition}
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $widgetConv = (int) $stmt->fetchColumn();

        // Contacts grouped by source
        $sqlContacts = "
            SELECT 
                COALESCE(source, 'widget') as source_name,
                COUNT(id) as count
            FROM contacts
            WHERE organization_id = :org_id
              AND created_at >= :start AND created_at <= :end
            GROUP BY source_name
        ";
        $stmtC = $pdo->prepare($sqlContacts);
        $stmtC->execute(['org_id' => $organizationId, 'start' => $df['utc_start'], 'end' => $df['utc_end']]);
        $sources = $stmtC->fetchAll(PDO::FETCH_ASSOC);

        $sourceMap = [];
        foreach ($sources as $s) {
            $sourceMap[$s['source_name']] = (int) $s['count'];
        }

        $channels = [
            [
                'channel_name' => 'Website Chat Widget',
                'channel_type' => 'widget',
                'conversations' => $widgetConv,
                'contacts_count' => $sourceMap['widget'] ?? 0,
                'is_active' => $widgetConv > 0 || ($sourceMap['widget'] ?? 0) > 0,
                'icon' => 'globe'
            ],
            [
                'channel_name' => 'REST API / Integrations',
                'channel_type' => 'api',
                'conversations' => 0,
                'contacts_count' => ($sourceMap['rest_api'] ?? 0) + ($sourceMap['api'] ?? 0),
                'is_active' => (($sourceMap['rest_api'] ?? 0) + ($sourceMap['api'] ?? 0)) > 0,
                'icon' => 'code'
            ],
            [
                'channel_name' => 'Dashboard & Direct CRM',
                'channel_type' => 'dashboard',
                'conversations' => 0,
                'contacts_count' => ($sourceMap['dashboard-test'] ?? 0) + ($sourceMap['dashboard'] ?? 0),
                'is_active' => (($sourceMap['dashboard-test'] ?? 0) + ($sourceMap['dashboard'] ?? 0)) > 0,
                'icon' => 'user'
            ]
        ];

        $totalConv = $widgetConv;
        $websitePct = $totalConv > 0 ? round(($widgetConv / $totalConv) * 100.0, 1) : 0.0;
        $whatsappPct = 0.0;
        $instagramPct = 0.0;
        $facebookPct = 0.0;
        $othersPct = 0.0;

        return [
            'channels' => $channels,
            'sources' => $sources,
            'total_conversations' => $totalConv,
            'distribution' => [
                'website' => ['name' => 'Website Chat', 'count' => $widgetConv, 'pct' => $websitePct, 'color' => '#3b82f6'],
                'whatsapp' => ['name' => 'WhatsApp', 'count' => 0, 'pct' => $whatsappPct, 'color' => '#25d366'],
                'instagram' => ['name' => 'Instagram', 'count' => 0, 'pct' => $instagramPct, 'color' => '#e1306c'],
                'facebook' => ['name' => 'Facebook', 'count' => 0, 'pct' => $facebookPct, 'color' => '#1877f2'],
                'others' => ['name' => 'Others', 'count' => 0, 'pct' => $othersPct, 'color' => '#94a3b8']
            ]
        ];
    }

    /**
     * Export Analytics Data to CSV format with formula injection protection.
     */
    public static function generateCsvExport(
        PDO $pdo,
        int $organizationId,
        array $df,
        ?int $botId = null,
        ?string $channel = null
    ): string {
        $overview = self::getOverview($pdo, $organizationId, $df, $botId, $channel);
        $trends = self::getConversationTrends($pdo, $organizationId, $df, $botId, $channel);
        $agents = self::getAgentPerformance($pdo, $organizationId, $df, $botId);
        $leads = self::getLeadAnalytics($pdo, $organizationId, $df, $botId, $channel);

        $fp = fopen('php://memory', 'w+');

        // CSV Header Block
        fputcsv($fp, ['=== Monk IT X AI Analytics Report ===']);
        fputcsv($fp, ['Date Range', $df['range_label']]);
        fputcsv($fp, ['Local Period', $df['local_start'] . ' to ' . $df['local_end']]);
        fputcsv($fp, ['Timezone', $df['timezone']]);
        fputcsv($fp, ['Generated At (UTC)', gmdate('Y-m-d H:i:s')]);
        fputcsv($fp, []);

        // 1. KPI Summary
        fputcsv($fp, ['=== KPI SUMMARY ===']);
        fputcsv($fp, ['Metric', 'Current Period', 'Previous Period', 'Change %']);
        fputcsv($fp, [
            'Total Conversations',
            $overview['kpis']['conversations']['value'],
            $overview['kpis']['conversations']['previous'],
            $overview['kpis']['conversations']['change_pct'] !== null ? $overview['kpis']['conversations']['change_pct'] . '%' : 'N/A'
        ]);
        fputcsv($fp, ['Open Conversations', $overview['kpis']['conversations']['open'], '-', '-']);
        fputcsv($fp, ['Resolved Conversations', $overview['kpis']['conversations']['resolved'], '-', '-']);
        fputcsv($fp, [
            'Resolution Rate',
            $overview['kpis']['resolution_rate']['value_pct'] . '%',
            $overview['kpis']['resolution_rate']['previous_pct'] . '%',
            $overview['kpis']['resolution_rate']['change_pct'] . '%'
        ]);
        fputcsv($fp, [
            'Unique Visitors (Sessions)',
            $overview['kpis']['unique_users']['value'],
            $overview['kpis']['unique_users']['previous'],
            $overview['kpis']['unique_users']['change_pct'] !== null ? $overview['kpis']['unique_users']['change_pct'] . '%' : 'N/A'
        ]);
        fputcsv($fp, [
            'AI Messages Generated',
            $overview['kpis']['ai_messages']['value'],
            $overview['kpis']['ai_messages']['previous'],
            $overview['kpis']['ai_messages']['change_pct'] !== null ? $overview['kpis']['ai_messages']['change_pct'] . '%' : 'N/A'
        ]);
        fputcsv($fp, [
            'Average Response Time',
            $overview['kpis']['avg_response_time']['formatted'],
            $overview['kpis']['avg_response_time']['previous_sec'] !== null ? $overview['kpis']['avg_response_time']['previous_sec'] . 's' : 'N/A',
            $overview['kpis']['avg_response_time']['change_pct'] !== null ? $overview['kpis']['avg_response_time']['change_pct'] . '%' : 'N/A'
        ]);
        fputcsv($fp, [
            'Leads Captured',
            $overview['kpis']['leads_generated']['value'],
            $overview['kpis']['leads_generated']['previous'],
            $overview['kpis']['leads_generated']['change_pct'] !== null ? $overview['kpis']['leads_generated']['change_pct'] . '%' : 'N/A'
        ]);
        fputcsv($fp, [
            'Qualified Prospects',
            $overview['kpis']['qualified_leads']['value'],
            $overview['kpis']['qualified_leads']['previous'],
            $overview['kpis']['qualified_leads']['change_pct'] !== null ? $overview['kpis']['qualified_leads']['change_pct'] . '%' : 'N/A'
        ]);
        fputcsv($fp, ['Lead Qualification Rate', $overview['kpis']['qualified_leads']['conversion_rate_pct'] . '%', '-', '-']);
        fputcsv($fp, []);

        // 2. Daily Time Series
        fputcsv($fp, ['=== DAILY TIMELINE DATA ===']);
        fputcsv($fp, ['Date / Time Interval', 'Conversations Created', 'Conversations Resolved', 'Avg Response Time (s)']);
        foreach ($trends['series'] as $row) {
            fputcsv($fp, [
                self::sanitizeCsvCell($row['label']),
                $row['conversations'],
                $row['resolved'],
                $row['avg_response_time_sec'] > 0 ? $row['avg_response_time_sec'] . 's' : '0s'
            ]);
        }
        fputcsv($fp, []);

        // 3. Agent Performance
        fputcsv($fp, ['=== AGENT PERFORMANCE ===']);
        fputcsv($fp, ['Agent Name', 'Status', 'Conversations', 'Resolved', 'Resolution Rate', 'Leads Captured', 'Avg Response Time', 'Volume Share']);
        foreach ($agents as $agent) {
            fputcsv($fp, [
                self::sanitizeCsvCell($agent['bot_name']),
                $agent['bot_status'],
                $agent['conversations'],
                $agent['resolved'],
                $agent['resolution_rate_pct'] . '%',
                $agent['leads_captured'],
                $agent['formatted_response_time'],
                $agent['volume_share_pct'] . '%'
            ]);
        }
        fputcsv($fp, []);

        // 4. Lead Funnel
        fputcsv($fp, ['=== LEAD CONVERSION FUNNEL ===']);
        fputcsv($fp, ['Funnel Stage', 'Count', 'Conversion %']);
        foreach ($leads['funnel'] as $f) {
            fputcsv($fp, [
                self::sanitizeCsvCell($f['step']),
                $f['count'],
                $f['pct'] . '%'
            ]);
        }

        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);

        return $csv;
    }

    /**
     * Prevent CSV Formula Injection by prepending a single quote to cells starting with unsafe chars.
     */
    public static function sanitizeCsvCell(mixed $value): string
    {
        $str = (string) $value;
        if (preg_match('/^[\=\+\-\@\t\r]/', $str)) {
            return "'" . $str;
        }

        return $str;
    }

    /**
     * Helper to get MySQL offset string from timezone name.
     */
    private static function getTimezoneOffsetString(string $tzName): string
    {
        try {
            $tz = new DateTimeZone($tzName);
            $offset = $tz->getOffset(new DateTime('now', new DateTimeZone('UTC')));
            $hours = intdiv($offset, 3600);
            $minutes = abs(intdiv($offset % 3600, 60));
            return sprintf('%+03d:%02d', $hours, $minutes);
        } catch (\Throwable $e) {
            return '+00:00';
        }
    }

    /**
     * Format duration in seconds to human readable string (e.g., '3m 15s').
     */
    private static function formatDuration(float|int $seconds): string
    {
        $sec = (int) round($seconds);
        if ($sec <= 0) return '0s';
        if ($sec < 60) return $sec . 's';
        $m = intdiv($sec, 60);
        $s = $sec % 60;
        if ($m < 60) return "{$m}m " . ($s > 0 ? "{$s}s" : '');
        $h = intdiv($m, 60);
        $remM = $m % 60;
        return "{$h}h " . ($remM > 0 ? "{$remM}m" : '');
    }

    /**
     * Format token counts with K/M abbreviations.
     */
    public static function formatTokens(int $tokens): string
    {
        if ($tokens <= 0) {
            return '0 tokens';
        }
        if ($tokens >= 1000000) {
            $val = round($tokens / 1000000.0, 1);
            return ($val == (int) $val ? (int) $val : $val) . 'M tokens';
        }
        if ($tokens >= 1000) {
            $val = round($tokens / 1000.0, 1);
            return ($val == (int) $val ? (int) $val : $val) . 'K tokens';
        }
        return number_format($tokens) . ' tokens';
    }
}
