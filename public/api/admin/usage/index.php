<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();

    // 1. Platform-wide aggregated LLM statistics
    $stmtStats = $pdo->query('
        SELECT 
            COUNT(*) as total_requests,
            COALESCE(SUM(prompt_tokens), 0) as total_prompt_tokens,
            COALESCE(SUM(completion_tokens), 0) as total_completion_tokens,
            COALESCE(AVG(response_time_ms), 0) as avg_latency_ms
        FROM usage_logs
    ');
    $globalStats = $stmtStats->fetch();

    // 2. Model breakdown
    $stmtModels = $pdo->query('
        SELECT 
            COALESCE(model, "default") as model_name,
            COUNT(*) as request_count,
            COALESCE(SUM(prompt_tokens), 0) as prompt_tokens,
            COALESCE(SUM(completion_tokens), 0) as completion_tokens
        FROM usage_logs
        GROUP BY model_name
        ORDER BY request_count DESC
    ');
    $modelBreakdown = $stmtModels->fetchAll();

    // 3. Tenant-level quota consumption breakdown
    $stmtTenantsUsage = $pdo->query('
        SELECT 
            o.id as organization_id,
            o.name as organization_name,
            o.slug as organization_slug,
            o.status as organization_status,
            p.name as plan_name,
            p.monthly_messages_quota,
            p.kb_storage_limit_mb,
            (SELECT COUNT(*) FROM messages m 
             JOIN conversations c ON c.id = m.conversation_id 
             JOIN bots b ON b.id = c.bot_id 
             WHERE b.organization_id = o.id 
               AND m.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) as messages_last_30d,
            (SELECT COUNT(*) FROM documents d JOIN bots b ON b.id = d.bot_id WHERE b.organization_id = o.id) as documents_count,
            (SELECT COUNT(*) FROM bots b WHERE b.organization_id = o.id) as total_bots
        FROM organizations o
        LEFT JOIN organization_subscriptions sub ON sub.organization_id = o.id
        LEFT JOIN plans p ON p.id = sub.plan_id
        ORDER BY messages_last_30d DESC
    ');
    $tenantsUsage = $stmtTenantsUsage->fetchAll();

    foreach ($tenantsUsage as &$tu) {
        $quota = (int) ($tu['monthly_messages_quota'] ?? 500);
        $used = (int) ($tu['messages_last_30d'] ?? 0);
        $tu['quota_pct'] = $quota > 0 ? round(($used / $quota) * 100, 1) : 0;
        
        if ($quota > 0 && $used >= $quota) {
            $tu['quota_status'] = 'exceeded';
        } elseif ($quota > 0 && $tu['quota_pct'] >= 80) {
            $tu['quota_status'] = 'warning';
        } else {
            $tu['quota_status'] = 'normal';
        }
    }

    echo json_encode([
        'success' => true,
        'global_stats' => $globalStats,
        'models' => $modelBreakdown,
        'tenants_usage' => $tenantsUsage
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
