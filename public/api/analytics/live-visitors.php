<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\AnalyticsService;
use App\Services\SubscriptionEntitlementService;

header('Content-Type: application/json; charset=utf-8');

try {
    SaaSAuth::requireLogin();
    SaaSAuth::requireOperationalSubscription();
    SaaSAuth::requirePermission('analytics.view');

    $organizationId = SaaSAuth::organizationId();
    $pdo = Database::getConnection();

    // Check entitlement for advanced analytics
    $entitlementCheck = SubscriptionEntitlementService::canAccessFeature($pdo, $organizationId, 'advanced_analytics');
    $hasAdvancedAnalytics = (bool) ($entitlementCheck['allowed'] ?? false);

    $range = trim((string) ($_GET['range'] ?? 'today'));
    $startDate = $_GET['start_date'] ?? null;
    $endDate = $_GET['end_date'] ?? null;
    $botId = !empty($_GET['bot_id']) ? (int) $_GET['bot_id'] : null;

    if ($botId !== null) {
        SaaSAuth::requireBotAccess($botId);
    }

    // Configurable inactivity threshold in seconds (default: 300s = 5 minutes)
    $inactivitySeconds = isset($_GET['inactivity_threshold']) ? max(30, min(3600, (int) $_GET['inactivity_threshold'])) : 300;

    // Resolve date boundaries using organization timezone
    $tzName = 'UTC';
    $tzStmt = $pdo->prepare('SELECT timezone FROM business_hours WHERE organization_id = ? LIMIT 1');
    $tzStmt->execute([$organizationId]);
    $fetchedTz = $tzStmt->fetchColumn();
    if ($fetchedTz && in_array($fetchedTz, timezone_identifiers_list(), true)) {
        $tzName = $fetchedTz;
    }

    $tz = new DateTimeZone($tzName);
    $utcTz = new DateTimeZone('UTC');
    $now = new DateTime('now', $tz);

    // Resolve date range
    switch (strtolower($range)) {
        case 'yesterday':
            $start = (clone $now)->modify('-1 day')->setTime(0, 0, 0);
            $end = (clone $now)->modify('-1 day')->setTime(23, 59, 59);
            $rangeLabel = 'Yesterday';
            break;
        case '7d':
        case 'week':
            $start = (clone $now)->modify('-6 days')->setTime(0, 0, 0);
            $end = (clone $now)->setTime(23, 59, 59);
            $rangeLabel = 'Last 7 Days';
            break;
        case '30d':
        case 'month':
            $start = (clone $now)->modify('-29 days')->setTime(0, 0, 0);
            $end = (clone $now)->setTime(23, 59, 59);
            $rangeLabel = 'Last 30 Days';
            break;
        case '90d':
            $start = (clone $now)->modify('-89 days')->setTime(0, 0, 0);
            $end = (clone $now)->setTime(23, 59, 59);
            $rangeLabel = 'Last 90 Days';
            break;
        case 'custom':
            if ($startDate && $endDate) {
                $cStart = DateTime::createFromFormat('Y-m-d', trim((string)$startDate), $tz);
                $cEnd = DateTime::createFromFormat('Y-m-d', trim((string)$endDate), $tz);
                if ($cStart && $cEnd && $cStart <= $cEnd) {
                    $start = $cStart->setTime(0, 0, 0);
                    $end = $cEnd->setTime(23, 59, 59);
                    $rangeLabel = $start->format('M j, Y') . ' - ' . $end->format('M j, Y');
                    break;
                }
            }
            // fallback to today
        case 'today':
        default:
            $range = 'today';
            $start = (clone $now)->setTime(0, 0, 0);
            $end = (clone $now)->setTime(23, 59, 59);
            $rangeLabel = 'Today';
            break;
    }

    $utcStart = (clone $start)->setTimezone($utcTz)->format('Y-m-d H:i:s');
    $utcEnd = (clone $end)->setTimezone($utcTz)->format('Y-m-d H:i:s');

    // Also get today's start/end for "Today" KPIs
    $todayStart = (clone $now)->setTime(0, 0, 0)->setTimezone($utcTz)->format('Y-m-d H:i:s');
    $todayEnd = (clone $now)->setTime(23, 59, 59)->setTimezone($utcTz)->format('Y-m-d H:i:s');

    $botFilter = $botId ? ' AND bot_id = :bot_id' : '';
    $botFilterB = $botId ? ' AND b.id = :bot_id' : '';
    $params = ['org_id' => $organizationId];
    if ($botId) {
        $params['bot_id'] = $botId;
    }

    // 1. Currently active visitors (last N seconds, default 5 mins)
    $activeVisitorsStmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT session_id) 
         FROM visitor_sessions 
         WHERE organization_id = :org_id 
           AND last_seen_at >= NOW() - INTERVAL {$inactivitySeconds} SECOND
           {$botFilter}"
    );
    $activeVisitorsStmt->execute($params);
    $activeVisitors = (int) $activeVisitorsStmt->fetchColumn();

    // 2. Total visitors today (organization timezone)
    $todayVisitorsStmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT session_id) 
         FROM visitor_sessions 
         WHERE organization_id = :org_id 
           AND last_seen_at >= :today_start AND last_seen_at <= :today_end
           {$botFilter}"
    );
    $todayVisitorsStmt->execute(array_merge($params, [
        'today_start' => $todayStart,
        'today_end' => $todayEnd
    ]));
    $totalVisitorsToday = (int) $todayVisitorsStmt->fetchColumn();

    // 3. Total visitors in selected date range
    $rangeVisitorsStmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT session_id) 
         FROM visitor_sessions 
         WHERE organization_id = :org_id 
           AND last_seen_at >= :range_start AND last_seen_at <= :range_end
           {$botFilter}"
    );
    $rangeVisitorsStmt->execute(array_merge($params, [
        'range_start' => $utcStart,
        'range_end' => $utcEnd
    ]));
    $totalVisitorsInRange = (int) $rangeVisitorsStmt->fetchColumn();

    // 4. Currently active conversations (status 'open' or 'human')
    $activeConvosStmt = $pdo->prepare(
        "SELECT COUNT(*) 
         FROM conversations c 
         JOIN bots b ON b.id = c.bot_id 
         WHERE b.organization_id = :org_id 
           AND c.deleted_at IS NULL
           AND c.status IN ('open', 'human')
           {$botFilterB}"
    );
    $activeConvosStmt->execute($params);
    $activeConversations = (int) $activeConvosStmt->fetchColumn();

    // 5. Total conversations today
    $todayConvosStmt = $pdo->prepare(
        "SELECT COUNT(*) 
         FROM conversations c 
         JOIN bots b ON b.id = c.bot_id 
         WHERE b.organization_id = :org_id 
           AND c.deleted_at IS NULL
           AND c.created_at >= :today_start AND c.created_at <= :today_end
           {$botFilterB}"
    );
    $todayConvosStmt->execute(array_merge($params, [
        'today_start' => $todayStart,
        'today_end' => $todayEnd
    ]));
    $totalConversationsToday = (int) $todayConvosStmt->fetchColumn();

    // 6. Total conversations in selected date range
    $rangeConvosStmt = $pdo->prepare(
        "SELECT COUNT(*) 
         FROM conversations c 
         JOIN bots b ON b.id = c.bot_id 
         WHERE b.organization_id = :org_id 
           AND c.deleted_at IS NULL
           AND c.created_at >= :range_start AND c.created_at <= :range_end
           {$botFilterB}"
    );
    $rangeConvosStmt->execute(array_merge($params, [
        'range_start' => $utcStart,
        'range_end' => $utcEnd
    ]));
    $totalConversationsInRange = (int) $rangeConvosStmt->fetchColumn();

    // 7. Leads generated today
    $todayLeadsStmt = $pdo->prepare(
        "SELECT COUNT(*) 
         FROM leads l 
         JOIN bots b ON b.id = l.bot_id
         WHERE b.organization_id = :org_id 
           AND l.created_at >= :today_start AND l.created_at <= :today_end
           {$botFilterB}"
    );
    $todayLeadsStmt->execute(array_merge($params, [
        'today_start' => $todayStart,
        'today_end' => $todayEnd
    ]));
    $leadsToday = (int) $todayLeadsStmt->fetchColumn();

    // 8. Leads generated in selected range
    $rangeLeadsStmt = $pdo->prepare(
        "SELECT COUNT(*) 
         FROM leads l 
         JOIN bots b ON b.id = l.bot_id
         WHERE b.organization_id = :org_id 
           AND l.created_at >= :range_start AND l.created_at <= :range_end
           {$botFilterB}"
    );
    $rangeLeadsStmt->execute(array_merge($params, [
        'range_start' => $utcStart,
        'range_end' => $utcEnd
    ]));
    $leadsInRange = (int) $rangeLeadsStmt->fetchColumn();

    // 9. Visitors currently browsing website
    $browsingVisitors = [];
    if ($hasAdvancedAnalytics) {
        $browsingStmt = $pdo->prepare(
            "SELECT 
                vs.session_id,
                vs.bot_id,
                b.name as bot_name,
                vs.current_url,
                vs.referrer,
                vs.ip_address,
                vs.first_seen_at,
                vs.last_seen_at,
                c.id as conversation_id,
                c.status as conversation_status,
                TIMESTAMPDIFF(SECOND, vs.last_seen_at, NOW()) as seconds_since_active,
                (vs.last_seen_at >= NOW() - INTERVAL {$inactivitySeconds} SECOND) as is_active
             FROM visitor_sessions vs
             JOIN bots b ON b.id = vs.bot_id
             LEFT JOIN conversations c ON c.bot_id = vs.bot_id AND c.session_id = vs.session_id AND c.deleted_at IS NULL
             WHERE vs.organization_id = :org_id
               {$botFilterB}
             ORDER BY vs.last_seen_at DESC
             LIMIT 50"
        );
        $browsingStmt->execute($params);
        $rows = $browsingStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $browsingVisitors[] = [
                'session_id' => $row['session_id'],
                'bot_id' => (int) $row['bot_id'],
                'bot_name' => $row['bot_name'] ?? 'AI Chatbot',
                'current_url' => $row['current_url'] ?? '',
                'referrer' => $row['referrer'] ?? '',
                'first_seen_at' => $row['first_seen_at'],
                'last_seen_at' => $row['last_seen_at'],
                'seconds_since_active' => (int) ($row['seconds_since_active'] ?? 0),
                'is_active' => (bool) ($row['is_active'] ?? false),
                'conversation_id' => $row['conversation_id'] ? (int) $row['conversation_id'] : null,
                'conversation_status' => $row['conversation_status'] ?? null
            ];
        }
    }

    echo json_encode([
        'success' => true,
        'timezone' => $tzName,
        'range' => $range,
        'range_label' => $rangeLabel,
        'inactivity_threshold_seconds' => $inactivitySeconds,
        'has_advanced_analytics' => $hasAdvancedAnalytics,
        'metrics' => [
            'active_visitors' => $activeVisitors,
            'total_visitors_today' => $totalVisitorsToday,
            'total_visitors_in_range' => $totalVisitorsInRange,
            'active_conversations' => $activeConversations,
            'total_conversations_today' => $totalConversationsToday,
            'total_conversations_in_range' => $totalConversationsInRange,
            'leads_today' => $leadsToday,
            'leads_in_range' => $leadsInRange
        ],
        'browsing_visitors' => $browsingVisitors
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
