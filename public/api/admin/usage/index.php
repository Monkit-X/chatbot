<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Config\Config;
use App\Database\Database;
use App\Services\AIUsageTracker;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try {
    $pdo = Database::getConnection();

    // Parse & sanitize query filters
    $daysParam = strtolower(trim((string) ($_GET['days'] ?? '30')));
    $startDate = trim((string) ($_GET['start_date'] ?? ''));
    $endDate = trim((string) ($_GET['end_date'] ?? ''));
    $tenantId = isset($_GET['organization_id']) && $_GET['organization_id'] !== '' ? (int) $_GET['organization_id'] : 0;
    $modelFilter = trim((string) ($_GET['model'] ?? ''));
    $modelTypeFilter = strtolower(trim((string) ($_GET['model_type'] ?? '')));
    $statusFilter = strtolower(trim((string) ($_GET['status'] ?? '')));
    $search = trim((string) ($_GET['search'] ?? ''));
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = max(5, min(100, (int) ($_GET['per_page'] ?? 20)));
    $offset = ($page - 1) * $perPage;

    $where = [];
    $params = [];

    if ($startDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
        $where[] = 'u.created_at >= ?';
        $params[] = $startDate . ' 00:00:00';
    } elseif ($daysParam !== 'all') {
        $daysInt = in_array((int) $daysParam, [1, 7, 14, 30, 90, 365], true) ? (int) $daysParam : 30;
        $where[] = 'u.created_at >= DATE_SUB(NOW(), INTERVAL ' . $daysInt . ' DAY)';
    }

    if ($endDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
        $where[] = 'u.created_at <= ?';
        $params[] = $endDate . ' 23:59:59';
    }

    if ($tenantId > 0) {
        $where[] = 'u.organization_id = ?';
        $params[] = $tenantId;
    }

    if ($modelFilter !== '') {
        $where[] = 'u.model = ?';
        $params[] = $modelFilter;
    }

    if (in_array($modelTypeFilter, ['chat', 'embedding'], true)) {
        $where[] = 'u.model_type = ?';
        $params[] = $modelTypeFilter;
    }

    if (in_array($statusFilter, ['success', 'failed'], true)) {
        $where[] = 'u.status = ?';
        $params[] = $statusFilter;
    }

    if ($search !== '') {
        $where[] = '(u.request_id LIKE ? OR u.model LIKE ? OR u.request_source LIKE ? OR u.error_category LIKE ? OR o.name LIKE ?)';
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like, $like);
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

    $infraRateRaw = Config::get('OLLAMA_INFRA_COST_PER_1M_TOKENS', '');
    $costConfigured = ($infraRateRaw !== '' && is_numeric($infraRateRaw) && (float) $infraRateRaw > 0);

    // 1. Platform-wide aggregated AI usage statistics (filtered)
    $stmtStats = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_requests,
            COALESCE(SUM(CASE WHEN u.model_type = 'chat' THEN 1 ELSE 0 END), 0) AS chat_requests,
            COALESCE(SUM(CASE WHEN u.model_type = 'embedding' THEN 1 ELSE 0 END), 0) AS embedding_requests,
            COALESCE(SUM(CASE WHEN u.status = 'success' THEN 1 ELSE 0 END), 0) AS successful_requests,
            COALESCE(SUM(CASE WHEN u.status = 'failed' THEN 1 ELSE 0 END), 0) AS failed_requests,
            COALESCE(SUM(u.prompt_tokens), 0) AS total_prompt_tokens,
            COALESCE(SUM(u.completion_tokens), 0) AS total_completion_tokens,
            COALESCE(SUM(u.total_tokens), 0) AS total_tokens,
            COALESCE(AVG(u.response_time_ms), 0) AS avg_latency_ms,
            COALESCE(SUM(CASE WHEN u.tokens_estimated = 1 THEN 1 ELSE 0 END), 0) AS estimated_rows,
            COALESCE(SUM(u.cost_usd), 0) AS sum_cost_usd
         FROM usage_logs u
         LEFT JOIN organizations o ON o.id = u.organization_id
         {$whereSql}"
    );
    $stmtStats->execute($params);
    $globalStats = $stmtStats->fetch(PDO::FETCH_ASSOC) ?: [];
    $totalReqs = (int) ($globalStats['total_requests'] ?? 0);
    $succReqs = (int) ($globalStats['successful_requests'] ?? 0);
    $globalStats['success_rate'] = $totalReqs > 0 ? round(($succReqs / $totalReqs) * 100, 1) : null;
    $globalStats['cost_configured'] = $costConfigured;
    $globalStats['total_cost_usd'] = $costConfigured ? round((float) ($globalStats['sum_cost_usd'] ?? 0), 6) : null;
    $globalStats['cost_type'] = $costConfigured ? 'estimated_infra' : 'not_configured';
    $globalStats['cost_display'] = $costConfigured
        ? ('$' . number_format((float) $globalStats['total_cost_usd'], 4) . ' (Est. Infra)')
        : 'Not Configured';

    // 1b. Component-level token attribution & cache telemetry (non-fabricated: only rows with measured/tracked components)
    $componentAnalytics = [
        'tracked_requests' => 0,
        'system_tokens' => 0,
        'rag_tokens' => 0,
        'history_tokens' => 0,
        'summary_tokens' => 0,
        'user_tokens' => 0,
        'cache_hits' => 0,
        'cache_hit_rate_pct' => null,
        'estimated_tokens_saved' => 0,
        'component_tokens_estimated' => true,
    ];
    try {
        $compWhere = !empty($where) ? ($whereSql . ' AND u.system_tokens IS NOT NULL') : 'WHERE u.system_tokens IS NOT NULL';
        $stmtComp = $pdo->prepare(
            "SELECT
                COUNT(*) AS tracked_requests,
                COALESCE(SUM(u.system_tokens), 0) AS system_tokens,
                COALESCE(SUM(u.rag_tokens), 0) AS rag_tokens,
                COALESCE(SUM(u.history_tokens), 0) AS history_tokens,
                COALESCE(SUM(u.summary_tokens), 0) AS summary_tokens,
                COALESCE(SUM(u.user_tokens), 0) AS user_tokens,
                COALESCE(SUM(u.cache_hit), 0) AS cache_hits,
                COALESCE(SUM(u.estimated_tokens_saved), 0) AS estimated_tokens_saved
             FROM usage_logs u
             LEFT JOIN organizations o ON o.id = u.organization_id
             {$compWhere}"
        );
        $stmtComp->execute($params);
        $compRow = $stmtComp->fetch(PDO::FETCH_ASSOC) ?: [];
        $trackedReqs = (int) ($compRow['tracked_requests'] ?? 0);
        $componentAnalytics['tracked_requests'] = $trackedReqs;
        $componentAnalytics['system_tokens'] = (int) ($compRow['system_tokens'] ?? 0);
        $componentAnalytics['rag_tokens'] = (int) ($compRow['rag_tokens'] ?? 0);
        $componentAnalytics['history_tokens'] = (int) ($compRow['history_tokens'] ?? 0);
        $componentAnalytics['summary_tokens'] = (int) ($compRow['summary_tokens'] ?? 0);
        $componentAnalytics['user_tokens'] = (int) ($compRow['user_tokens'] ?? 0);
        $componentAnalytics['cache_hits'] = (int) ($compRow['cache_hits'] ?? 0);
        $componentAnalytics['estimated_tokens_saved'] = (int) ($compRow['estimated_tokens_saved'] ?? 0);
        $componentAnalytics['cache_hit_rate_pct'] = $trackedReqs > 0
            ? round(($componentAnalytics['cache_hits'] / $trackedReqs) * 100, 1)
            : null;
    } catch (\Throwable $e) {
        // Leave defaults gracefully if schema columns are missing
    }

    // 2. Model-wise breakdown (Chat & Embedding)
    $stmtModels = $pdo->prepare(
        "SELECT
            COALESCE(NULLIF(u.model, ''), 'unknown') AS model_name,
            u.model_type,
            u.provider,
            COUNT(*) AS request_count,
            COALESCE(SUM(CASE WHEN u.status = 'success' THEN 1 ELSE 0 END), 0) AS success_count,
            COALESCE(SUM(CASE WHEN u.status = 'failed' THEN 1 ELSE 0 END), 0) AS failed_count,
            COALESCE(SUM(u.prompt_tokens), 0) AS prompt_tokens,
            COALESCE(SUM(u.completion_tokens), 0) AS completion_tokens,
            COALESCE(SUM(u.total_tokens), 0) AS total_tokens,
            COALESCE(AVG(u.response_time_ms), 0) AS avg_latency_ms,
            COALESCE(SUM(CASE WHEN u.tokens_estimated = 1 THEN 1 ELSE 0 END), 0) AS estimated_count,
            COALESCE(SUM(u.cost_usd), 0) AS sum_cost_usd
         FROM usage_logs u
         LEFT JOIN organizations o ON o.id = u.organization_id
         {$whereSql}
         GROUP BY model_name, u.model_type, u.provider
         ORDER BY request_count DESC, model_name ASC"
    );
    $stmtModels->execute($params);
    $modelBreakdown = $stmtModels->fetchAll(PDO::FETCH_ASSOC);
    foreach ($modelBreakdown as &$mRow) {
        $mRow['cost_display'] = $costConfigured
            ? ('$' . number_format((float) ($mRow['sum_cost_usd'] ?? 0), 4) . ' (Est. Infra)')
            : 'Not Configured';
    }
    unset($mRow);

    // 3. Daily inference & token trends
    $stmtTrends = $pdo->prepare(
        "SELECT
            DATE(u.created_at) AS day,
            COUNT(*) AS total_requests,
            COALESCE(SUM(CASE WHEN u.model_type = 'chat' THEN 1 ELSE 0 END), 0) AS chat_requests,
            COALESCE(SUM(CASE WHEN u.model_type = 'embedding' THEN 1 ELSE 0 END), 0) AS embedding_requests,
            COALESCE(SUM(CASE WHEN u.status = 'failed' THEN 1 ELSE 0 END), 0) AS failed_requests,
            COALESCE(SUM(u.prompt_tokens), 0) AS prompt_tokens,
            COALESCE(SUM(u.completion_tokens), 0) AS completion_tokens,
            COALESCE(SUM(u.total_tokens), 0) AS total_tokens,
            COALESCE(AVG(u.response_time_ms), 0) AS avg_latency_ms
         FROM usage_logs u
         LEFT JOIN organizations o ON o.id = u.organization_id
         {$whereSql}
         GROUP BY DATE(u.created_at)
         ORDER BY day DESC
         LIMIT 31"
    );
    $stmtTrends->execute($params);
    $dailyTrends = array_reverse($stmtTrends->fetchAll(PDO::FETCH_ASSOC));

    // 4. Plan Distribution
    $planDistribution = $pdo->query('
        SELECT
            COALESCE(p.name, "No Plan") as plan_name,
            p.slug as plan_slug,
            COUNT(o.id) as organization_count
        FROM organizations o
        LEFT JOIN organization_subscriptions sub ON sub.organization_id = o.id
        LEFT JOIN plans p ON p.id = sub.plan_id
        WHERE o.status != "deleted"
        GROUP BY p.name, p.slug
        ORDER BY organization_count DESC
    ')->fetchAll(PDO::FETCH_ASSOC);

    // 5. Tenant-level quota consumption breakdown (aggregated JOINs — avoids N+1 correlated subqueries)
    $stmtTenantsUsage = $pdo->query('
        SELECT
            o.id AS organization_id,
            o.name AS organization_name,
            o.slug AS organization_slug,
            o.status AS organization_status,
            p.name AS plan_name,
            sub.status AS subscription_status,
            p.monthly_messages_quota,
            p.kb_storage_limit_mb,
            COALESCE(msg_agg.messages_last_30d, 0) AS messages_last_30d,
            COALESCE(ul_agg.ai_requests_last_30d, 0) AS ai_requests_last_30d,
            COALESCE(ul_agg.tokens_last_30d, 0) AS tokens_last_30d,
            COALESCE(doc_agg.documents_count, 0) AS documents_count,
            COALESCE(bot_agg.total_bots, 0) AS total_bots
        FROM organizations o
        LEFT JOIN organization_subscriptions sub ON sub.organization_id = o.id
        LEFT JOIN plans p ON p.id = sub.plan_id
        LEFT JOIN (
            SELECT b.organization_id, COUNT(*) AS messages_last_30d
            FROM messages m
            INNER JOIN conversations c ON c.id = m.conversation_id
            INNER JOIN bots b ON b.id = c.bot_id
            WHERE m.role = "user"
              AND m.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            GROUP BY b.organization_id
        ) msg_agg ON msg_agg.organization_id = o.id
        LEFT JOIN (
            SELECT ul.organization_id, COUNT(*) AS ai_requests_last_30d, COALESCE(SUM(ul.total_tokens), 0) AS tokens_last_30d
            FROM usage_logs ul
            WHERE ul.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            GROUP BY ul.organization_id
        ) ul_agg ON ul_agg.organization_id = o.id
        LEFT JOIN (
            SELECT b.organization_id, COUNT(*) AS documents_count
            FROM documents d
            INNER JOIN bots b ON b.id = d.bot_id
            GROUP BY b.organization_id
        ) doc_agg ON doc_agg.organization_id = o.id
        LEFT JOIN (
            SELECT b.organization_id, COUNT(*) AS total_bots
            FROM bots b
            GROUP BY b.organization_id
        ) bot_agg ON bot_agg.organization_id = o.id
        WHERE o.status != "deleted"
        ORDER BY messages_last_30d DESC, ai_requests_last_30d DESC, o.id DESC
    ');
    $tenantsUsage = $stmtTenantsUsage->fetchAll(PDO::FETCH_ASSOC);

    foreach ($tenantsUsage as &$tu) {
        $hasQuota = ($tu['monthly_messages_quota'] !== null);
        $quota = $hasQuota ? (int) $tu['monthly_messages_quota'] : 0;
        $used = (int) ($tu['messages_last_30d'] ?? 0);

        if (!$hasQuota) {
            $tu['quota_limit'] = null;
            $tu['remaining_quota'] = null;
            $tu['quota_pct'] = 0;
            $tu['quota_status'] = 'no_plan';
        } elseif ($quota <= 0) {
            // 0 or -1 indicates unlimited on configured enterprise tiers
            $tu['quota_limit'] = -1;
            $tu['remaining_quota'] = null;
            $tu['quota_pct'] = 0;
            $tu['quota_status'] = 'unlimited';
        } else {
            $tu['quota_limit'] = $quota;
            $tu['remaining_quota'] = max(0, $quota - $used);
            $tu['quota_pct'] = round(($used / $quota) * 100, 1);
            if ($used >= $quota) {
                $tu['quota_status'] = 'exceeded';
            } elseif ($tu['quota_pct'] >= 80) {
                $tu['quota_status'] = 'warning';
            } else {
                $tu['quota_status'] = 'normal';
            }
        }
    }
    unset($tu);

    // 6. Searchable, paginated AI request history (sanitized metadata only — never prompts/secrets)
    $stmtCount = $pdo->prepare(
        "SELECT COUNT(*) FROM usage_logs u LEFT JOIN organizations o ON o.id = u.organization_id {$whereSql}"
    );
    $stmtCount->execute($params);
    $historyTotal = (int) $stmtCount->fetchColumn();
    $totalPages = max(1, (int) ceil($historyTotal / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
        $offset = ($page - 1) * $perPage;
    }

    $stmtHistory = $pdo->prepare(
        "SELECT
            u.id,
            u.request_id,
            u.organization_id,
            COALESCE(o.name, 'Platform / System') AS organization_name,
            u.bot_id,
            COALESCE(b.name, CASE WHEN u.bot_id IS NULL THEN '-' ELSE CONCAT('Bot #', u.bot_id) END) AS bot_name,
            u.conversation_id,
            u.provider,
            u.model,
            u.model_type,
            u.request_source,
            u.prompt_tokens,
            u.completion_tokens,
            u.total_tokens,
            u.tokens_estimated,
            u.system_tokens,
            u.history_tokens,
            u.summary_tokens,
            u.rag_tokens,
            u.user_tokens,
            u.cache_hit,
            u.cache_layer,
            u.estimated_tokens_saved,
            u.component_tokens_estimated,
            u.response_time_ms,
            u.status,
            u.error_category,
            u.cost_usd,
            u.cost_type,
            u.created_at
         FROM usage_logs u
         LEFT JOIN organizations o ON o.id = u.organization_id
         LEFT JOIN bots b ON b.id = u.bot_id
         {$whereSql}
         ORDER BY u.id DESC
         LIMIT " . (int) $perPage . ' OFFSET ' . (int) $offset
    );
    $stmtHistory->execute($params);
    $historyItems = $stmtHistory->fetchAll(PDO::FETCH_ASSOC);

    // 7. Filter dropdown options (actual tenants & models)
    $filterTenants = $pdo->query('SELECT id, name FROM organizations WHERE status != "deleted" ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
    $filterModels = $pdo->query('SELECT DISTINCT model FROM usage_logs WHERE model IS NOT NULL AND model != "" ORDER BY model ASC')->fetchAll(PDO::FETCH_COLUMN);

    // 8. Live infrastructure health
    $infrastructure = AIUsageTracker::getInfrastructureHealth($pdo);

    // 9. Error Statistics (from error_logs for legacy section compatibility)
    $totalErrors = (int) $pdo->query('SELECT COUNT(*) FROM error_logs')->fetchColumn();
    $recentErrors = $pdo->query('SELECT id, bot_id, error_type, error_message, created_at FROM error_logs ORDER BY id DESC LIMIT 10')->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'global_stats' => $globalStats,
        'component_analytics' => $componentAnalytics,
        'models' => $modelBreakdown,
        'daily_trends' => $dailyTrends,
        'plan_distribution' => $planDistribution,
        'tenants_usage' => $tenantsUsage,
        'history' => [
            'items' => $historyItems,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $historyTotal,
                'total_pages' => $totalPages,
            ],
        ],
        'filter_options' => [
            'tenants' => $filterTenants,
            'models' => $filterModels,
        ],
        'infrastructure' => $infrastructure,
        'errors' => [
            'total_errors' => $totalErrors,
            'recent' => $recentErrors,
        ],
    ]);
} catch (\Throwable $e) {
    error_log('Admin usage API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to load usage telemetry: ' . $e->getMessage()]);
}
