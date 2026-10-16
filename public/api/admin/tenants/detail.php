<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();
    $orgId = (int) ($_GET['id'] ?? 0);

    if ($orgId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid tenant organization ID is required']);
        exit;
    }

    // 1. Organization profile & Subscription
    $stmtOrg = $pdo->prepare('
        SELECT 
            o.*,
            p.id as plan_id,
            p.name as plan_name,
            p.price_inr as plan_price,
            sub.status as subscription_status,
            sub.current_period_start,
            sub.current_period_end,
            sub.razorpay_subscription_id,
            os.support_email,
            os.website,
            os.timezone
        FROM organizations o
        LEFT JOIN organization_subscriptions sub ON sub.organization_id = o.id
        LEFT JOIN plans p ON p.id = sub.plan_id
        LEFT JOIN organization_settings os ON os.organization_id = o.id
        WHERE o.id = ?
        LIMIT 1
    ');
    $stmtOrg->execute([$orgId]);
    $tenant = $stmtOrg->fetch();

    if (!$tenant) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Tenant not found']);
        exit;
    }

    // 2. Users and Roles
    $stmtUsers = $pdo->prepare('
        SELECT 
            u.id,
            u.name,
            u.email,
            u.status,
            u.last_login_at,
            u.created_at,
            r.id as role_id,
            r.name as role_name
        FROM users u
        JOIN organization_members om ON om.user_id = u.id
        JOIN roles r ON r.id = om.role_id
        WHERE om.organization_id = ?
        ORDER BY om.role_id ASC, u.id ASC
    ');
    $stmtUsers->execute([$orgId]);
    $users = $stmtUsers->fetchAll();

    // 3. AI Agents / Bots with API Keys and Domains
    $stmtBots = $pdo->prepare('
        SELECT 
            b.*,
            (SELECT public_key FROM api_keys ak WHERE ak.bot_id = b.id AND ak.status = "active" LIMIT 1) as public_key,
            (SELECT COUNT(*) FROM bot_domains bd WHERE bd.bot_id = b.id) as domain_count,
            (SELECT COUNT(*) FROM conversations c WHERE c.bot_id = b.id) as conversation_count
        FROM bots b
        WHERE b.organization_id = ?
        ORDER BY b.id ASC
    ');
    $stmtBots->execute([$orgId]);
    $bots = $stmtBots->fetchAll();

    // 4. Knowledge Base Documents
    $stmtDocs = $pdo->prepare('
        SELECT d.id, d.bot_id, d.name as filename, d.file_type, d.status, d.created_at
        FROM documents d
        JOIN bots b ON b.id = d.bot_id
        WHERE b.organization_id = ?
        ORDER BY d.id DESC
    ');
    $stmtDocs->execute([$orgId]);
    $documents = $stmtDocs->fetchAll();

    // 5. Recent Conversations
    $stmtConvs = $pdo->prepare('
        SELECT 
            c.id,
            c.bot_id,
            c.status,
            c.assigned_user_id,
            c.created_at,
            c.updated_at,
            (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) as message_count,
            b.name as bot_name
        FROM conversations c
        JOIN bots b ON b.id = c.bot_id
        WHERE b.organization_id = ?
        ORDER BY c.id DESC
        LIMIT 10
    ');
    $stmtConvs->execute([$orgId]);
    $conversations = $stmtConvs->fetchAll();

    // 6. Recent Leads
    $stmtLeads = $pdo->prepare('
        SELECT 
            l.id,
            l.name,
            l.email,
            l.phone,
            l.lead_score as score,
            l.status,
            l.created_at,
            b.name as bot_name
        FROM leads l
        JOIN bots b ON b.id = l.bot_id
        WHERE b.organization_id = ?
        ORDER BY l.id DESC
        LIMIT 10
    ');
    $stmtLeads->execute([$orgId]);
    $leads = $stmtLeads->fetchAll();

    // 7. Invoices & Billing History
    $stmtInvoices = $pdo->prepare('
        SELECT id, invoice_number, total_inr as amount, currency, status, plan_name as billing_reason, created_at as invoice_date
        FROM billing_invoices
        WHERE organization_id = ?
        ORDER BY id DESC
        LIMIT 10
    ');
    $stmtInvoices->execute([$orgId]);
    $invoices = $stmtInvoices->fetchAll();

    // 8. Integrations / Webhooks
    $stmtWebhooks = $pdo->prepare('
        SELECT id, name, url as target_url, events, status, created_at
        FROM webhooks
        WHERE organization_id = ?
        ORDER BY id DESC
    ');
    $stmtWebhooks->execute([$orgId]);
    $webhooks = $stmtWebhooks->fetchAll();

    // 9. Recent Audit Logs
    $stmtAudit = $pdo->prepare('
        SELECT id, action, resource_type, resource_id, metadata, ip_address, created_at
        FROM audit_logs
        WHERE organization_id = ?
        ORDER BY id DESC
        LIMIT 15
    ');
    $stmtAudit->execute([$orgId]);
    $auditLogs = $stmtAudit->fetchAll();

    echo json_encode([
        'success' => true,
        'tenant' => $tenant,
        'users' => $users,
        'bots' => $bots,
        'documents' => $documents,
        'conversations' => $conversations,
        'leads' => $leads,
        'invoices' => $invoices,
        'webhooks' => $webhooks,
        'audit_logs' => $auditLogs
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
