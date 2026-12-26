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

    SubscriptionEntitlementService::enforceFeatureAccess($pdo, $organizationId, 'advanced_analytics');

    $range = $_GET['range'] ?? '30d';
    $customStart = $_GET['start_date'] ?? null;
    $customEnd = $_GET['end_date'] ?? null;
    $botId = !empty($_GET['bot_id']) ? (int)$_GET['bot_id'] : null;
    $channel = !empty($_GET['channel']) && $_GET['channel'] !== 'all' ? trim($_GET['channel']) : null;
    $assignedUserId = !empty($_GET['team_member_id']) ? (int)$_GET['team_member_id'] : null;
    $leadStatus = !empty($_GET['lead_status']) ? strtoupper(trim($_GET['lead_status'])) : null;
    $timezone = !empty($_GET['timezone']) ? trim($_GET['timezone']) : null;

    if ($botId !== null) {
        SaaSAuth::requireBotAccess($botId);
    }

    $df = AnalyticsService::resolveDateRange($pdo, $organizationId, (string)$range, $customStart, $customEnd, $timezone);
    $startUtc = $df['utc_start'];
    $endUtc = $df['utc_end'];

    // 1. Conversation Operations Metrics
    $botFilter = $botId ? ' AND c.bot_id = ' . $botId : '';
    $chanFilter = $channel ? ' AND c.channel = ' . $pdo->quote($channel) : '';
    $userFilter = $assignedUserId ? ' AND c.assigned_user_id = ' . $assignedUserId : '';

    $cStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_conversations,
            SUM(CASE WHEN c.status = 'open' THEN 1 ELSE 0 END) AS open_conversations,
            SUM(CASE WHEN c.status = 'human' THEN 1 ELSE 0 END) AS human_conversations,
            SUM(CASE WHEN c.status = 'resolved' THEN 1 ELSE 0 END) AS resolved_conversations,
            SUM(CASE WHEN c.human_handover_at IS NOT NULL THEN 1 ELSE 0 END) AS human_handover_count,
            SUM(CASE WHEN c.human_handover_at IS NULL THEN 1 ELSE 0 END) AS ai_handled_count,
            AVG(CASE WHEN c.first_response_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, c.created_at, c.first_response_at) ELSE NULL END) AS avg_first_response_sec,
            AVG(CASE WHEN c.resolved_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, c.created_at, c.resolved_at) ELSE NULL END) AS avg_resolution_sec,
            SUM(CASE WHEN c.sla_status = 'breached' THEN 1 ELSE 0 END) AS sla_breached_count
        FROM conversations c
        INNER JOIN bots b ON b.id = c.bot_id
        WHERE b.organization_id = :org_id
          AND c.deleted_at IS NULL
          AND c.created_at >= :start AND c.created_at <= :end
          {$botFilter} {$chanFilter} {$userFilter}
    ");
    $cStmt->execute([':org_id' => $organizationId, ':start' => $startUtc, ':end' => $endUtc]);
    $convStats = $cStmt->fetch(PDO::FETCH_ASSOC);

    // Channel Volume Breakdown
    $chStmt = $pdo->prepare("
        SELECT
            c.channel,
            COUNT(*) AS count
        FROM conversations c
        INNER JOIN bots b ON b.id = c.bot_id
        WHERE b.organization_id = :org_id
          AND c.deleted_at IS NULL
          AND c.created_at >= :start AND c.created_at <= :end
          {$botFilter} {$userFilter}
        GROUP BY c.channel
    ");
    $chStmt->execute([':org_id' => $organizationId, ':start' => $startUtc, ':end' => $endUtc]);
    $channelVolume = $chStmt->fetchAll(PDO::FETCH_ASSOC);

    // 2. Team Performance Metrics
    $tpStmt = $pdo->prepare("
        SELECT
            u.id AS user_id,
            u.name AS user_name,
            u.email AS user_email,
            COUNT(c.id) AS conversations_handled,
            SUM(CASE WHEN c.status = 'resolved' THEN 1 ELSE 0 END) AS resolved_count,
            SUM(CASE WHEN c.status IN ('open', 'human') THEN 1 ELSE 0 END) AS pending_count,
            SUM(CASE WHEN c.human_handover_at IS NOT NULL THEN 1 ELSE 0 END) AS handover_count,
            AVG(CASE WHEN c.first_response_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, c.created_at, c.first_response_at) ELSE NULL END) AS avg_first_response_sec,
            AVG(CASE WHEN c.resolved_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, c.created_at, c.resolved_at) ELSE NULL END) AS avg_resolution_sec
        FROM users u
        INNER JOIN organization_members om ON om.user_id = u.id
        LEFT JOIN conversations c ON c.assigned_user_id = u.id
            AND c.deleted_at IS NULL
            AND c.bot_id IN (SELECT id FROM bots WHERE organization_id = :org_id_c)
            AND c.created_at >= :start AND c.created_at <= :end
        WHERE om.organization_id = :org_id
          AND u.status = 'active'
        GROUP BY u.id, u.name, u.email
        ORDER BY conversations_handled DESC, u.name ASC
    ");
    $tpStmt->execute([':org_id_c' => $organizationId, ':org_id' => $organizationId, ':start' => $startUtc, ':end' => $endUtc]);
    $teamPerformance = $tpStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($teamPerformance as &$tp) {
        $tp['user_id'] = (int)$tp['user_id'];
        $tp['name'] = $tp['user_name'];
        $tp['email'] = $tp['user_email'];
        $tp['conversations_handled'] = (int)$tp['conversations_handled'];
        $tp['resolved_count'] = (int)$tp['resolved_count'];
        $tp['pending_count'] = (int)$tp['pending_count'];
        $tp['handover_count'] = (int)$tp['handover_count'];
        $tp['avg_first_response_seconds'] = $tp['avg_first_response_sec'] !== null ? round((float)$tp['avg_first_response_sec'], 1) : null;
        $tp['avg_resolution_seconds'] = $tp['avg_resolution_sec'] !== null ? round((float)$tp['avg_resolution_sec'], 1) : null;
    }
    unset($tp);

    // 3. Lead Conversion Funnel & Analytics
    $leadStatusFilter = $leadStatus ? ' AND l.status = ' . $pdo->quote($leadStatus) : '';
    $lStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_leads,
            SUM(CASE WHEN l.status = 'QUALIFIED' THEN 1 ELSE 0 END) AS qualified_leads,
            SUM(CASE WHEN l.status = 'CONVERTED' THEN 1 ELSE 0 END) AS converted_leads,
            SUM(CASE WHEN l.status = 'UNQUALIFIED' THEN 1 ELSE 0 END) AS lost_leads,
            SUM(CASE WHEN l.status = 'NEW' THEN 1 ELSE 0 END) AS new_leads,
            AVG(l.lead_score) AS avg_lead_score
        FROM leads l
        INNER JOIN bots b ON b.id = l.bot_id
        WHERE b.organization_id = :org_id
          AND l.created_at >= :start AND l.created_at <= :end
          {$botFilter} {$leadStatusFilter}
    ");
    $lStmt->execute([':org_id' => $organizationId, ':start' => $startUtc, ':end' => $endUtc]);
    $leadStats = $lStmt->fetch(PDO::FETCH_ASSOC);

    $totalLeads = (int)($leadStats['total_leads'] ?? 0);
    $convertedLeads = (int)($leadStats['converted_leads'] ?? 0);
    $qualifiedLeads = (int)($leadStats['qualified_leads'] ?? 0);
    $conversionRate = $totalLeads > 0 ? round(($convertedLeads / $totalLeads) * 100, 1) : 0.0;

    // Leads by Source
    $srcStmt = $pdo->prepare("
        SELECT
            COALESCE(NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT(l.metadata, '$.source'))), ''), 'widget') AS source,
            COUNT(*) AS count
        FROM leads l
        INNER JOIN bots b ON b.id = l.bot_id
        WHERE b.organization_id = :org_id
          AND l.created_at >= :start AND l.created_at <= :end
          {$botFilter}
        GROUP BY source
    ");
    $srcStmt->execute([':org_id' => $organizationId, ':start' => $startUtc, ':end' => $endUtc]);
    $leadsBySource = $srcStmt->fetchAll(PDO::FETCH_ASSOC);

    $avgFirstResponseSec = $convStats['avg_first_response_sec'] !== null ? round((float)$convStats['avg_first_response_sec'], 1) : 0.0;
    $avgResolutionSec = $convStats['avg_resolution_sec'] !== null ? round((float)$convStats['avg_resolution_sec'], 1) : 0.0;

    $formatSec = function(float $seconds): string {
        if ($seconds <= 0) return '0s';
        if ($seconds < 60) return round($seconds) . 's';
        $m = floor($seconds / 60);
        $s = round($seconds % 60);
        return $s > 0 ? "{$m}m {$s}s" : "{$m}m";
    };

    $operationalMetrics = [
        'avg_first_response_time_seconds' => $avgFirstResponseSec,
        'avg_first_response_sec' => $avgFirstResponseSec,
        'avg_first_response_formatted' => $formatSec($avgFirstResponseSec),
        'avg_resolution_time_seconds' => $avgResolutionSec,
        'avg_resolution_sec' => $avgResolutionSec,
        'avg_resolution_formatted' => $formatSec($avgResolutionSec),
        'total_conversations' => (int)($convStats['total_conversations'] ?? 0),
        'open_conversations' => (int)($convStats['open_conversations'] ?? 0),
        'human_conversations' => (int)($convStats['human_conversations'] ?? 0),
        'resolved_conversations' => (int)($convStats['resolved_conversations'] ?? 0),
        'human_handover_count' => (int)($convStats['human_handover_count'] ?? 0),
        'ai_handled_count' => (int)($convStats['ai_handled_count'] ?? 0),
        'sla_breaches_count' => (int)($convStats['sla_breached_count'] ?? 0),
        'sla_breached_count' => (int)($convStats['sla_breached_count'] ?? 0)
    ];

    $leadFunnel = [
        'total_leads' => $totalLeads,
        'new_leads' => (int)($leadStats['new_leads'] ?? 0),
        'qualified_leads' => $qualifiedLeads,
        'converted_leads' => $convertedLeads,
        'lost_leads' => (int)($leadStats['lost_leads'] ?? 0),
        'conversion_rate_percent' => $conversionRate,
        'avg_lead_score' => $leadStats['avg_lead_score'] !== null ? round((float)$leadStats['avg_lead_score'], 1) : null,
        'leads_by_source' => $leadsBySource
    ];

    $data = [
        'date_range' => [
            'range' => $df['range'],
            'label' => $df['range_label'],
            'timezone' => $df['timezone'],
            'local_start' => $df['local_start'],
            'local_end' => $df['local_end']
        ],
        'operational_metrics' => $operationalMetrics,
        'conversation_metrics' => array_merge($operationalMetrics, ['channel_volume' => $channelVolume]),
        'team_performance' => $teamPerformance,
        'channel_breakdown' => $channelVolume,
        'lead_funnel' => $leadFunnel,
        'lead_analytics' => $leadFunnel
    ];

    echo json_encode(array_merge([
        'success' => true,
        'data' => $data
    ], $data), JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('Advanced analytics error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to load advanced analytics.'
    ]);
}