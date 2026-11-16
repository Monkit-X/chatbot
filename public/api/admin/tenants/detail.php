<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Services\SubscriptionEntitlementService;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // ---------------------------------------------------------
    // POST REQUESTS: Update Profile, Change Plan, Toggle Status
    // ---------------------------------------------------------
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        // Enforce CSRF token verification for all mutating requests
        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $action = (string) ($input['action'] ?? '');
        $orgId = (int) ($input['organization_id'] ?? ($_GET['id'] ?? 0));

        if ($orgId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid tenant organization ID is required']);
            exit;
        }

        // Action 1: Update Profile (Name, Slug, Support Email, Website, Timezone)
        if ($action === 'update_profile') {
            $name = trim((string) ($input['name'] ?? ''));
            $slug = trim((string) ($input['slug'] ?? ''));
            $supportEmail = trim((string) ($input['support_email'] ?? ''));
            $website = trim((string) ($input['website'] ?? ''));
            $timezone = trim((string) ($input['timezone'] ?? 'UTC'));

            if ($name === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Organization name is required']);
                exit;
            }

            if ($slug === '') {
                $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
                $slug = trim($slug, '-');
            }

            // Verify unique slug excluding current organization
            $stmtSlug = $pdo->prepare('SELECT id FROM organizations WHERE slug = ? AND id != ? LIMIT 1');
            $stmtSlug->execute([$slug, $orgId]);
            if ($stmtSlug->fetch()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Organization slug is already in use by another tenant']);
                exit;
            }

            // Update organizations table
            $stmtOrg = $pdo->prepare('UPDATE organizations SET name = ?, slug = ?, updated_at = NOW() WHERE id = ?');
            $stmtOrg->execute([$name, $slug, $orgId]);

            // Update or insert organization_settings
            $stmtSetCheck = $pdo->prepare('SELECT id FROM organization_settings WHERE organization_id = ? LIMIT 1');
            $stmtSetCheck->execute([$orgId]);
            if ($stmtSetCheck->fetch()) {
                $stmtSet = $pdo->prepare('
                    UPDATE organization_settings 
                    SET support_email = ?, website = ?, timezone = ?, updated_at = NOW() 
                    WHERE organization_id = ?
                ');
                $stmtSet->execute([
                    $supportEmail !== '' ? $supportEmail : null,
                    $website !== '' ? $website : null,
                    $timezone !== '' ? $timezone : 'UTC',
                    $orgId
                ]);
            } else {
                $stmtSet = $pdo->prepare('
                    INSERT INTO organization_settings (organization_id, support_email, website, timezone, created_at, updated_at)
                    VALUES (?, ?, ?, ?, NOW(), NOW())
                ');
                $stmtSet->execute([
                    $orgId,
                    $supportEmail !== '' ? $supportEmail : null,
                    $website !== '' ? $website : null,
                    $timezone !== '' ? $timezone : 'UTC'
                ]);
            }

            // Record audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, ?, "admin_tenant_update_profile", "organization", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $orgId,
                null,
                $orgId,
                json_encode([
                    'admin_id' => AdminAuth::adminId(),
                    'name' => $name,
                    'slug' => $slug,
                    'support_email' => $supportEmail,
                    'website' => $website,
                    'timezone' => $timezone
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => 'Tenant profile updated successfully'
            ]);
            exit;
        }

        // Action 2: Update Status (Active / Suspended) (Super Admin only)
        if ($action === 'update_status') {
            AdminAuth::requireSuperAdmin();
            $newStatus = (string) ($input['status'] ?? '');
            if (!in_array($newStatus, ['active', 'suspended'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid status']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE organizations SET status = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$newStatus, $orgId]);

            $reason = trim((string) ($input['reason'] ?? ''));

            if ($newStatus === 'suspended') {
                $stmtSub = $pdo->prepare('UPDATE organization_subscriptions SET status = "suspended", suspended_at = NOW(), suspension_reason = ?, updated_at = NOW() WHERE organization_id = ?');
                $stmtSub->execute([$reason !== '' ? $reason : 'Suspended by Super Admin', $orgId]);
            } elseif ($newStatus === 'active') {
                $stmtSub = $pdo->prepare('UPDATE organization_subscriptions SET status = "active", suspended_at = NULL, suspension_reason = NULL, updated_at = NOW() WHERE organization_id = ?');
                $stmtSub->execute([$orgId]);
            }

            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, ?, ?, "organization", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $orgId,
                null,
                'admin_tenant_' . $newStatus,
                $orgId,
                json_encode(['admin_id' => AdminAuth::adminId(), 'new_status' => $newStatus]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Tenant status updated to {$newStatus}"
            ]);
            exit;
        }

        // Action 3: Change Subscription Plan (Super Admin only)
        if ($action === 'change_plan') {
            AdminAuth::requireSuperAdmin();
            $planId = (int) ($input['plan_id'] ?? 0);
            $stmtPlan = $pdo->prepare('SELECT id, name FROM plans WHERE id = ? LIMIT 1');
            $stmtPlan->execute([$planId]);
            $plan = $stmtPlan->fetch();
            if (!$plan) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid plan ID']);
                exit;
            }

            $stmtCheck = $pdo->prepare('SELECT id FROM organization_subscriptions WHERE organization_id = ? LIMIT 1');
            $stmtCheck->execute([$orgId]);
            if ($stmtCheck->fetch()) {
                $stmtSub = $pdo->prepare('
                    UPDATE organization_subscriptions 
                    SET plan_id = ?, status = "active", updated_at = NOW() 
                    WHERE organization_id = ?
                ');
                $stmtSub->execute([$planId, $orgId]);
            } else {
                $stmtSub = $pdo->prepare('
                    INSERT INTO organization_subscriptions (organization_id, plan_id, status, current_period_start, current_period_end, created_at, updated_at)
                    VALUES (?, ?, "active", NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR), NOW(), NOW())
                ');
                $stmtSub->execute([$orgId, $planId]);
            }

            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, ?, "admin_tenant_change_plan", "organization_subscriptions", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $orgId,
                null,
                $orgId,
                json_encode(['admin_id' => AdminAuth::adminId(), 'plan_id' => $planId, 'plan_name' => $plan['name']]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Tenant plan changed to {$plan['name']}"
            ]);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unsupported action']);
        exit;
    }

    // ---------------------------------------------------------
    // GET REQUEST: Tenant Profile, Real Quotas & Usage, Tabs
    // ---------------------------------------------------------
    $orgId = (int) ($_GET['id'] ?? 0);

    if ($orgId <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Valid tenant organization ID is required']);
        exit;
    }

    // 1. Organization profile & Subscription & Plan
    $stmtOrg = $pdo->prepare('
        SELECT 
            o.*,
            p.id as plan_id,
            p.name as plan_name,
            p.slug as plan_slug,
            p.price_inr as plan_price,
            p.max_agents,
            p.monthly_messages_quota,
            p.max_team_members,
            p.kb_storage_limit_mb,
            sub.status as subscription_status,
            sub.current_period_start,
            sub.current_period_end,
            sub.cancel_at_period_end,
            sub.razorpay_subscription_id,
            os.support_email,
            os.website,
            os.timezone,
            os.date_format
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

    // 2. Organization Owner
    $stmtOwner = $pdo->prepare('
        SELECT u.id, u.name, u.email, r.name as role_name
        FROM users u
        JOIN organization_members om ON om.user_id = u.id
        JOIN roles r ON r.id = om.role_id
        WHERE om.organization_id = ?
        ORDER BY (CASE WHEN LOWER(r.name) = "owner" THEN 0 ELSE 1 END), om.role_id ASC, u.id ASC
        LIMIT 1
    ');
    $stmtOwner->execute([$orgId]);
    $owner = $stmtOwner->fetch() ?: null;

    // 3. Real Usage & Quotas (Image 1 Column 2)
    $planMaxAgents = (int) ($tenant['max_agents'] ?? 1);
    $planMsgQuota = (int) ($tenant['monthly_messages_quota'] ?? 500);
    $planTeamQuota = (int) ($tenant['max_team_members'] ?? 2);
    $planStorageMb = (int) ($tenant['kb_storage_limit_mb'] ?? 10);

    // AI Messages used in current billing period
    $periodStart = !empty($tenant['current_period_start']) ? $tenant['current_period_start'] : date('Y-m-01 00:00:00');
    $periodEnd = !empty($tenant['current_period_end']) ? $tenant['current_period_end'] : date('Y-m-t 23:59:59');

    $stmtMsgs = $pdo->prepare('
        SELECT COUNT(m.id)
        FROM messages m
        JOIN conversations c ON c.id = m.conversation_id
        JOIN bots b ON b.id = c.bot_id
        WHERE b.organization_id = ?
          AND m.created_at >= ?
          AND m.created_at <= ?
    ');
    $stmtMsgs->execute([$orgId, $periodStart, $periodEnd]);
    $usedMessages = (int) $stmtMsgs->fetchColumn();

    // Total Conversations count
    $stmtAllConvs = $pdo->prepare('
        SELECT COUNT(c.id)
        FROM conversations c
        JOIN bots b ON b.id = c.bot_id
        WHERE b.organization_id = ?
    ');
    $stmtAllConvs->execute([$orgId]);
    $totalConversations = (int) $stmtAllConvs->fetchColumn();

    // Monthly Conversations count (within billing period)
    $stmtMonthConvs = $pdo->prepare('
        SELECT COUNT(c.id)
        FROM conversations c
        JOIN bots b ON b.id = c.bot_id
        WHERE b.organization_id = ?
          AND c.created_at >= ?
          AND c.created_at <= ?
    ');
    $stmtMonthConvs->execute([$orgId, $periodStart, $periodEnd]);
    $monthConversations = (int) $stmtMonthConvs->fetchColumn();

    // AI Agents count
    $stmtAgents = $pdo->prepare('SELECT COUNT(*) FROM bots WHERE organization_id = ?');
    $stmtAgents->execute([$orgId]);
    $usedAgents = (int) $stmtAgents->fetchColumn();

    // Team Members count (active members + pending invitations)
    $stmtMembers = $pdo->prepare('SELECT COUNT(*) FROM organization_members WHERE organization_id = ?');
    $stmtMembers->execute([$orgId]);
    $activeMembers = (int) $stmtMembers->fetchColumn();

    $stmtInvites = $pdo->prepare('
        SELECT COUNT(*) 
        FROM organization_invitations 
        WHERE organization_id = ? AND status = "pending" AND expires_at > NOW()
    ');
    $stmtInvites->execute([$orgId]);
    $pendingInvites = (int) $stmtInvites->fetchColumn();
    $usedTeamMembers = $activeMembers + $pendingInvites;

    // Actual Knowledge Storage in MB
    $stmtDocPaths = $pdo->prepare('
        SELECT d.file_path
        FROM documents d
        JOIN bots b ON b.id = d.bot_id
        WHERE b.organization_id = ?
    ');
    $stmtDocPaths->execute([$orgId]);
    $docPaths = $stmtDocPaths->fetchAll(PDO::FETCH_COLUMN);

    $totalBytes = 0;
    foreach ($docPaths as $filePath) {
        if (!empty($filePath) && file_exists((string) $filePath)) {
            $totalBytes += (int) filesize((string) $filePath);
        }
    }
    $usedStorageMb = round($totalBytes / (1024 * 1024), 2);

    // Leads Generated count
    $stmtLeadsCount = $pdo->prepare('
        SELECT COUNT(l.id)
        FROM leads l
        JOIN bots b ON b.id = l.bot_id
        WHERE b.organization_id = ?
    ');
    $stmtLeadsCount->execute([$orgId]);
    $totalLeads = (int) $stmtLeadsCount->fetchColumn();

    // Helper functions for percentages and display strings
    $calcPct = static function(int|float $used, int $limit): int {
        if ($limit <= 0) return 0;
        return (int) min(100, max(0, round(($used / $limit) * 100)));
    };

    $formatStorageStr = static function(float $mb): string {
        if ($mb >= 1024) {
            return round($mb / 1024, 1) . ' GB';
        }
        return ($mb < 0.1 && $mb > 0 ? '0.1' : round($mb, 1)) . ' MB';
    };

    $quotas = [
        'messages' => [
            'used' => $usedMessages,
            'limit' => $planMsgQuota,
            'is_unlimited' => ($planMsgQuota === -1),
            'percentage' => $planMsgQuota === -1 ? 0 : $calcPct($usedMessages, $planMsgQuota),
            'display' => $planMsgQuota === -1 
                ? number_format($usedMessages) . ' / Unlimited'
                : number_format($usedMessages) . ' / ' . number_format($planMsgQuota) . ' (' . $calcPct($usedMessages, $planMsgQuota) . '%)'
        ],
        'conversations' => [
            'used' => $monthConversations > 0 ? $monthConversations : $totalConversations,
            'total_all_time' => $totalConversations,
            // For conversations, if unlimited or baseline, calculate against message quota ratio (~5 msgs/conv)
            'limit' => $planMsgQuota === -1 ? -1 : (int) max(50, round($planMsgQuota / 5)),
            'is_unlimited' => ($planMsgQuota === -1),
            'percentage' => $planMsgQuota === -1 ? 0 : $calcPct($totalConversations, max(50, (int) round($planMsgQuota / 5))),
            'display' => $planMsgQuota === -1
                ? number_format($totalConversations) . ' / Unlimited'
                : number_format($totalConversations) . ' / ' . number_format(max(50, (int) round($planMsgQuota / 5))) . ' (' . $calcPct($totalConversations, max(50, (int) round($planMsgQuota / 5))) . '%)'
        ],
        'storage' => [
            'used_mb' => $usedStorageMb,
            'limit_mb' => $planStorageMb,
            'is_unlimited' => ($planStorageMb === -1),
            'percentage' => $planStorageMb === -1 ? 0 : (int) min(100, round(($usedStorageMb / max(1, $planStorageMb)) * 100)),
            'display' => $planStorageMb === -1
                ? $formatStorageStr($usedStorageMb) . ' / Unlimited'
                : $formatStorageStr($usedStorageMb) . ' / ' . $formatStorageStr((float) $planStorageMb) . ' (' . (int) min(100, round(($usedStorageMb / max(1, $planStorageMb)) * 100)) . '%)'
        ],
        'team' => [
            'used' => $usedTeamMembers,
            'limit' => $planTeamQuota,
            'is_unlimited' => ($planTeamQuota === -1),
            'percentage' => $planTeamQuota === -1 ? 0 : $calcPct($usedTeamMembers, $planTeamQuota),
            'display' => $planTeamQuota === -1
                ? $usedTeamMembers . ' / Unlimited'
                : $usedTeamMembers . ' / ' . $planTeamQuota . ' (' . $calcPct($usedTeamMembers, $planTeamQuota) . '%)'
        ],
        'agents' => [
            'used' => $usedAgents,
            'limit' => $planMaxAgents,
            'is_unlimited' => ($planMaxAgents === -1),
            'percentage' => $planMaxAgents === -1 ? 0 : $calcPct($usedAgents, $planMaxAgents),
            'display' => $planMaxAgents === -1
                ? $usedAgents . ' / Unlimited'
                : $usedAgents . ' / ' . $planMaxAgents . ' (' . $calcPct($usedAgents, $planMaxAgents) . '%)'
        ]
    ];

    // Summary Statistics (Image 1 Bottom Row)
    $summaryStats = [
        'total_users' => $activeMembers,
        'total_agents' => $usedAgents,
        'total_conversations' => $totalConversations,
        'leads_generated' => $totalLeads
    ];

    // 4. Users and Roles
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

    // 5. AI Agents / Bots with API Keys and Domains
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

    // 6. Knowledge Base Documents
    $stmtDocs = $pdo->prepare('
        SELECT d.id, d.bot_id, d.name as filename, d.file_type, d.status, d.file_path, d.created_at, b.name as bot_name
        FROM documents d
        JOIN bots b ON b.id = d.bot_id
        WHERE b.organization_id = ?
        ORDER BY d.id DESC
    ');
    $stmtDocs->execute([$orgId]);
    $documents = $stmtDocs->fetchAll();
    foreach ($documents as &$doc) {
        $doc['file_size_bytes'] = (!empty($doc['file_path']) && file_exists((string) $doc['file_path'])) ? (int) filesize((string) $doc['file_path']) : 0;
    }
    unset($doc);

    // 7. Recent Conversations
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
        LIMIT 20
    ');
    $stmtConvs->execute([$orgId]);
    $conversations = $stmtConvs->fetchAll();

    // 8. Recent Leads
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
        LIMIT 20
    ');
    $stmtLeads->execute([$orgId]);
    $leads = $stmtLeads->fetchAll();

    // 9. Invoices & Billing History
    $stmtInvoices = $pdo->prepare('
        SELECT id, invoice_number, total_inr as amount, currency, status, plan_name as billing_reason, created_at as invoice_date
        FROM billing_invoices
        WHERE organization_id = ?
        ORDER BY id DESC
        LIMIT 20
    ');
    $stmtInvoices->execute([$orgId]);
    $invoices = $stmtInvoices->fetchAll();

    // 10. Integrations / Webhooks
    $stmtWebhooks = $pdo->prepare('
        SELECT id, name, url as target_url, events, status, created_at
        FROM webhooks
        WHERE organization_id = ?
        ORDER BY id DESC
    ');
    $stmtWebhooks->execute([$orgId]);
    $webhooks = $stmtWebhooks->fetchAll();

    // 11. Tenant API Tokens (for Security & Developer tab)
    $apiTokens = [];
    try {
        $stmtTokens = $pdo->prepare('
            SELECT id, name, token_prefix, scopes, status, last_used_at, expires_at, created_at
            FROM tenant_api_tokens
            WHERE organization_id = ?
            ORDER BY id DESC
        ');
        $stmtTokens->execute([$orgId]);
        $apiTokens = $stmtTokens->fetchAll();
    } catch (\Throwable $tokenErr) {
        $apiTokens = [];
    }

    // 12. Recent Audit Logs
    $stmtAudit = $pdo->prepare('
        SELECT id, action, resource_type, resource_id, metadata, ip_address, created_at
        FROM audit_logs
        WHERE organization_id = ?
        ORDER BY id DESC
        LIMIT 25
    ');
    $stmtAudit->execute([$orgId]);
    $auditLogs = $stmtAudit->fetchAll();

    // 13. Available Plans for Modal
    $availablePlans = $pdo->query('
        SELECT id, name, slug, price_inr, max_agents, monthly_messages_quota, max_team_members, kb_storage_limit_mb 
        FROM plans 
        WHERE is_active = 1 
        ORDER BY price_inr ASC
    ')->fetchAll();

    echo json_encode([
        'success' => true,
        'tenant' => $tenant,
        'owner' => $owner,
        'quotas' => $quotas,
        'summary_stats' => $summaryStats,
        'available_plans' => $availablePlans,
        'users' => $users,
        'bots' => $bots,
        'documents' => $documents,
        'conversations' => $conversations,
        'leads' => $leads,
        'invoices' => $invoices,
        'webhooks' => $webhooks,
        'api_tokens' => $apiTokens,
        'audit_logs' => $auditLogs
    ]);

} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Admin tenant detail error: ' . $e->getMessage());
    http_response_code(500);
    $isDev = in_array(getenv('APP_ENV'), ['local', 'testing'], true);
    echo json_encode([
        'success' => false,
        'error' => $isDev ? $e->getMessage() : 'An internal server error occurred'
    ]);
}
