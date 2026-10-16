<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();

    // 1. Tenants Metrics
    $totalTenants = (int) $pdo->query('SELECT COUNT(*) FROM organizations')->fetchColumn();
    $activeTenants = (int) $pdo->query("SELECT COUNT(*) FROM organizations WHERE status = 'active'")->fetchColumn();
    $suspendedTenants = (int) $pdo->query("SELECT COUNT(*) FROM organizations WHERE status = 'suspended'")->fetchColumn();

    // 2. Users Metrics
    $totalUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $activeUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn();

    // 3. AI Agents Metrics
    $totalAgents = (int) $pdo->query('SELECT COUNT(*) FROM bots')->fetchColumn();
    $activeAgents = (int) $pdo->query("SELECT COUNT(*) FROM bots WHERE status = 'active'")->fetchColumn();

    // 4. Conversations & Messages
    $totalConversations = (int) $pdo->query('SELECT COUNT(*) FROM conversations')->fetchColumn();
    $totalMessages = (int) $pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn();
    $totalAiMessages = (int) $pdo->query("SELECT COUNT(*) FROM messages WHERE role = 'assistant'")->fetchColumn();

    // 5. Leads
    $totalLeads = (int) $pdo->query('SELECT COUNT(*) FROM leads')->fetchColumn();
    $hotLeads = (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE lead_score >= 70 OR status = 'QUALIFIED'")->fetchColumn();

    // 6. MRR & Subscriptions
    $stmtPlans = $pdo->query('
        SELECT 
            p.name, 
            p.price_inr, 
            COUNT(s.id) as subscriber_count,
            SUM(p.price_inr) as plan_revenue
        FROM organization_subscriptions s
        JOIN plans p ON p.id = s.plan_id
        WHERE s.status = "active"
        GROUP BY p.id, p.name, p.price_inr
    ');
    $planBreakdown = $stmtPlans->fetchAll();
    
    $mrr = 0;
    foreach ($planBreakdown as $row) {
        $mrr += (float) ($row['plan_revenue'] ?? 0);
    }

    $activeSubscriptions = (int) $pdo->query("SELECT COUNT(*) FROM organization_subscriptions WHERE status = 'active'")->fetchColumn();
    $churnedSubscriptions = (int) $pdo->query("SELECT COUNT(*) FROM organization_subscriptions WHERE status IN ('canceled', 'past_due')")->fetchColumn();

    // 7. Usage Metrics
    $totalUsageRequests = (int) $pdo->query('SELECT COUNT(*) FROM usage_logs')->fetchColumn();

    // 8. Open Support Tickets
    $openTickets = (int) $pdo->query("SELECT COUNT(*) FROM support_tickets WHERE status IN ('open', 'in_progress')")->fetchColumn();

    // 9. System Health Checks
    $qdrantHealthy = false;
    try {
        $qdrantHost = getenv('QDRANT_HOST') ?: 'qdrant';
        $qdrantPort = getenv('QDRANT_PORT') ?: '6333';
        $ch = curl_init("http://{$qdrantHost}:{$qdrantPort}/healthz");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $qdrantHealthy = ($code === 200);
    } catch (\Throwable $_) {}

    $ollamaHealthy = false;
    try {
        $ollamaHost = getenv('OLLAMA_HOST') ?: 'ollama';
        $ollamaPort = getenv('OLLAMA_PORT') ?: '11434';
        $ch = curl_init("http://{$ollamaHost}:{$ollamaPort}/api/tags");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $ollamaHealthy = ($code === 200);
    } catch (\Throwable $_) {}

    // 10. Trend Data (Conversations by last 7 days)
    $stmtTrend = $pdo->query("
        SELECT DATE(created_at) as date, COUNT(*) as count 
        FROM conversations 
        WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
        GROUP BY DATE(created_at)
        ORDER BY DATE(created_at) ASC
    ");
    $conversationTrends = $stmtTrend->fetchAll();

    // 11. Recent Audit Activity
    $stmtRecentAudit = $pdo->query("
        SELECT a.id, a.action, a.resource_type, a.created_at, o.name as org_name, u.email as user_email
        FROM audit_logs a
        LEFT JOIN organizations o ON o.id = a.organization_id
        LEFT JOIN users u ON u.id = a.user_id
        ORDER BY a.id DESC
        LIMIT 8
    ");
    $recentActivity = $stmtRecentAudit->fetchAll();

    echo json_encode([
        'success' => true,
        'metrics' => [
            'total_tenants' => $totalTenants,
            'active_tenants' => $activeTenants,
            'suspended_tenants' => $suspendedTenants,
            'total_users' => $totalUsers,
            'active_users' => $activeUsers,
            'total_agents' => $totalAgents,
            'active_agents' => $activeAgents,
            'total_conversations' => $totalConversations,
            'total_messages' => $totalMessages,
            'total_ai_messages' => $totalAiMessages,
            'total_leads' => $totalLeads,
            'hot_leads' => $hotLeads,
            'mrr' => $mrr,
            'active_subscriptions' => $activeSubscriptions,
            'churned_subscriptions' => $churnedSubscriptions,
            'total_usage_requests' => $totalUsageRequests,
            'open_tickets' => $openTickets
        ],
        'system_health' => [
            'database' => 'operational',
            'qdrant' => $qdrantHealthy ? 'operational' : 'degraded',
            'ollama' => $ollamaHealthy ? 'operational' : 'degraded',
            'overall' => ($qdrantHealthy && $ollamaHealthy) ? 'healthy' : 'warning'
        ],
        'plans_breakdown' => $planBreakdown,
        'conversation_trends' => $conversationTrends,
        'recent_activity' => $recentActivity
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
