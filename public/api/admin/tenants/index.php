<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Services\AdminSubscriptionService;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $status = trim((string) ($_GET['status'] ?? ''));
        $search = trim((string) ($_GET['search'] ?? ''));
        $planId = (int) ($_GET['plan_id'] ?? 0);
        $sortBy = trim((string) ($_GET['sort_by'] ?? 'created_desc'));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($_GET['per_page'] ?? 10)));
        $offset = ($page - 1) * $perPage;

        $where = ' WHERE 1=1 ';
        $params = [];

        if ($status === 'trial') {
            // Active Trial: trialing status or trial organization, trial not expired, not suspended, not deleted
            $where .= " AND o.status != 'deleted' AND o.status != 'suspended' AND (sub.status != 'suspended' OR sub.status IS NULL) AND (sub.status = 'trialing' OR o.status = 'trial') AND (sub.trial_ends_at IS NULL OR sub.trial_ends_at > NOW())";
        } elseif ($status === 'active') {
            // Active: organization must be active, not suspended, not deleted.
            // Excludes expired subscriptions/trials, excludes active trials (filtered under 'trial'), excludes suspended.
            $where .= " AND o.status = 'active' AND (sub.status IS NULL OR sub.status = 'active') AND (sub.status != 'suspended' OR sub.status IS NULL) AND (sub.status != 'expired' OR sub.status IS NULL) AND (sub.current_period_end IS NULL OR sub.current_period_end >= NOW() OR p.price_paise = 0 OR p.price_paise IS NULL)";
        } elseif ($status === 'suspended') {
            // Suspended: either organization is suspended or subscription is suspended, not deleted
            $where .= " AND o.status != 'deleted' AND (o.status = 'suspended' OR sub.status = 'suspended')";
        } elseif ($status === 'deleted') {
            // Deleted: deleted organizations only
            $where .= " AND o.status = 'deleted'";
        } else {
            // All: all non-deleted organizations
            $where .= " AND o.status != 'deleted'";
        }

        if ($planId > 0) {
            $where .= ' AND sub.plan_id = ?';
            $params[] = $planId;
        }

        if ($search !== '') {
            $like = "%{$search}%";
            $where .= ' AND (o.name LIKE ? OR o.slug LIKE ? OR EXISTS (SELECT 1 FROM organization_settings os WHERE os.organization_id = o.id AND os.support_email LIKE ?) OR EXISTS (SELECT 1 FROM organization_members om JOIN users u ON u.id = om.user_id WHERE om.organization_id = o.id AND u.email LIKE ?))';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        // Count total for pagination
        $countQuery = "
            SELECT COUNT(DISTINCT o.id) as total
            FROM organizations o
            LEFT JOIN organization_subscriptions sub ON sub.organization_id = o.id
            LEFT JOIN plans p ON p.id = sub.plan_id
            {$where}
        ";
        $stmtCount = $pdo->prepare($countQuery);
        $stmtCount->execute($params);
        $totalRecords = (int) ($stmtCount->fetchColumn() ?: 0);

        // Sorting mapping
        $orderBy = match ($sortBy) {
            'created_asc' => 'o.id ASC',
            'name_asc' => 'o.name ASC',
            'name_desc' => 'o.name DESC',
            'conversations_desc' => 'conversations_count DESC, o.id DESC',
            'users_desc' => 'users_count DESC, o.id DESC',
            default => 'o.id DESC' // created_desc
        };

        $query = "
            SELECT 
                o.id,
                o.name,
                o.slug,
                o.status,
                o.created_at,
                p.id as plan_id,
                p.name as plan_name,
                p.slug as plan_slug,
                p.price_inr as plan_price,
                COALESCE(p.monthly_messages_quota, 1000) as monthly_messages_quota,
                sub.status as subscription_status,
                sub.billing_cycle as subscription_billing_cycle,
                sub.trial_ends_at,
                sub.current_period_end,
                (SELECT COUNT(*) FROM organization_members om WHERE om.organization_id = o.id) as users_count,
                (SELECT COUNT(*) FROM bots b WHERE b.organization_id = o.id) as bots_count,
                (SELECT COUNT(*) FROM conversations c 
                 JOIN bots b ON b.id = c.bot_id 
                 WHERE b.organization_id = o.id) as conversations_count,
                (SELECT COUNT(*) FROM usage_logs u JOIN bots b ON b.id = u.bot_id WHERE b.organization_id = o.id) as usage_count
            FROM organizations o
            LEFT JOIN organization_subscriptions sub ON sub.organization_id = o.id
            LEFT JOIN plans p ON p.id = sub.plan_id
            {$where}
            ORDER BY {$orderBy}
            LIMIT {$perPage} OFFSET {$offset}
        ";

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $tenants = $stmt->fetchAll();

        // Calculate usage percentages and avatar metadata for each tenant
        foreach ($tenants as &$t) {
            $quota = max(1, (int) ($t['monthly_messages_quota'] ?? 1000));
            $usage = (int) ($t['usage_count'] ?? 0);
            $t['usage_percent'] = min(100, (int) round(($usage / $quota) * 100));

            // Plan display name fallback
            if (empty($t['plan_name'])) {
                $t['plan_name'] = 'Starter';
                $t['plan_slug'] = 'starter';
            }

            // Derive authoritative status labels and classes
            $subStatus = strtolower((string) ($t['subscription_status'] ?? ''));
            $trialEndsAt = !empty($t['trial_ends_at']) ? strtotime($t['trial_ends_at']) : null;
            $periodEnd = !empty($t['current_period_end']) ? strtotime($t['current_period_end']) : null;
            $planPrice = (float) ($t['plan_price'] ?? 0.0);

            $isDeleted = ($t['status'] === 'deleted');
            $isSuspended = ($t['status'] === 'suspended' || $subStatus === 'suspended');
            $isTrialActive = !$isDeleted && !$isSuspended && ($subStatus === 'trialing' || $t['status'] === 'trial') && ($trialEndsAt === null || $trialEndsAt > time());
            $isTrialExpired = !$isDeleted && !$isSuspended && (($subStatus === 'trialing' && $trialEndsAt !== null && $trialEndsAt <= time()) || ($subStatus === 'expired' && $planPrice <= 0));
            $isPaidExpired = !$isDeleted && !$isSuspended && (($subStatus === 'expired' && $planPrice > 0) || ($subStatus === 'past_due') || ($subStatus === 'active' && $periodEnd !== null && $periodEnd < time() && $planPrice > 0));

            if ($isDeleted) {
                $t['display_status'] = 'deleted';
                $t['status_label'] = 'Deleted';
                $t['status_class'] = 'status-inactive';
            } elseif ($isSuspended) {
                $t['display_status'] = 'suspended';
                $t['status_label'] = 'Suspended';
                $t['status_class'] = 'status-suspended';
            } elseif ($isTrialActive) {
                $t['display_status'] = 'trial';
                $t['status_label'] = 'Trial';
                $t['status_class'] = 'status-trial';
            } elseif ($isTrialExpired || $isPaidExpired) {
                $t['display_status'] = 'expired';
                $t['status_label'] = 'Expired';
                $t['status_class'] = 'status-expired';
            } else {
                $t['display_status'] = 'active';
                $t['status_label'] = 'Active';
                $t['status_class'] = 'status-active';
            }

            // Generate deterministic avatar initial and background hue
            $initial = mb_strtoupper(mb_substr(trim((string) $t['name']), 0, 1));
            $t['avatar_initial'] = $initial !== '' ? $initial : 'O';
            $t['avatar_hue'] = abs(crc32((string) $t['name'])) % 360;
        }
        unset($t);

        // Fetch all available plans for the filter and modals
        $plans = $pdo->query('SELECT id, name, slug, price_inr, yearly_price_inr, price_paise, yearly_price_paise, gst_rate_percent FROM plans WHERE is_active = 1 ORDER BY price_inr ASC')->fetchAll();

        echo json_encode([
            'success' => true,
            'tenants' => $tenants,
            'plans' => $plans,
            'pagination' => [
                'total' => $totalRecords,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => max(1, (int) ceil($totalRecords / $perPage))
            ]
        ]);
        exit;
    }

    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        // Enforce CSRF token verification for all mutating requests
        AdminAuth::requireCsrfToken($input['_csrf_token'] ?? ($input['csrf_token'] ?? null));

        $action = (string) ($input['action'] ?? '');
        $orgId = (int) ($input['organization_id'] ?? 0);

        // Action 1: Create New Tenant (Super Admin only)
        if ($action === 'create_tenant') {
            AdminAuth::requireSuperAdmin();
            $name = trim((string) ($input['name'] ?? ''));
            $slug = trim((string) ($input['slug'] ?? ''));
            $planId = (int) ($input['plan_id'] ?? 0);
            $adminEmail = trim(strtolower((string) ($input['admin_email'] ?? '')));
            $adminName = trim((string) ($input['admin_name'] ?? ''));
            $adminPassword = (string) ($input['admin_password'] ?? '');

            if ($name === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Company / Organization name is required']);
                exit;
            }

            if ($adminPassword !== '' && strlen($adminPassword) < 8) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Administrator password must be at least 8 characters']);
                exit;
            }

            if ($slug === '') {
                $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
                $slug = trim($slug, '-');
            }

            // Ensure unique slug
            $stmtSlug = $pdo->prepare('SELECT id FROM organizations WHERE slug = ? LIMIT 1');
            $stmtSlug->execute([$slug]);
            if ($stmtSlug->fetch()) {
                $slug .= '-' . substr(md5(uniqid((string) mt_rand(), true)), 0, 4);
            }

            $pdo->beginTransaction();

            // Insert organization
            $stmtOrg = $pdo->prepare('INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES (?, ?, "active", NOW(), NOW())');
            $stmtOrg->execute([$name, $slug]);
            $newOrgId = (int) $pdo->lastInsertId();

            // Associate plan
            if ($planId <= 0) {
                $firstPlan = $pdo->query('SELECT id FROM plans ORDER BY id ASC LIMIT 1')->fetch();
                $planId = $firstPlan ? (int) $firstPlan['id'] : 1;
            }
            $stmtSub = $pdo->prepare('
                INSERT INTO organization_subscriptions (organization_id, plan_id, status, current_period_start, current_period_end, created_at, updated_at)
                VALUES (?, ?, "active", NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR), NOW(), NOW())
            ');
            $stmtSub->execute([$newOrgId, $planId]);

            // Create admin user if provided
            if ($adminEmail !== '' && filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                $stmtCheckUser = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                $stmtCheckUser->execute([$adminEmail]);
                $existingUser = $stmtCheckUser->fetch();

                if ($existingUser) {
                    $adminUserId = (int) $existingUser['id'];
                } else {
                    $rawPassword = $adminPassword !== '' ? $adminPassword : bin2hex(random_bytes(16));
                    $adminPassHash = password_hash($rawPassword, PASSWORD_BCRYPT);
                    $stmtNewUser = $pdo->prepare('INSERT INTO users (name, email, password_hash, status, created_at, updated_at) VALUES (?, ?, ?, "active", NOW(), NOW())');
                    $stmtNewUser->execute([$adminName !== '' ? $adminName : $name . ' Admin', $adminEmail, $adminPassHash]);
                    $adminUserId = (int) $pdo->lastInsertId();
                }

                // Add to organization members with Admin role (role_id 2 or 1)
                $roleStmt = $pdo->query('SELECT id FROM roles WHERE name = "Admin" LIMIT 1');
                $adminRole = $roleStmt->fetch();
                $roleId = $adminRole ? (int) $adminRole['id'] : 2;

                $stmtMem = $pdo->prepare('INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())');
                $stmtMem->execute([$newOrgId, $adminUserId, $roleId]);
            }

            // Log action in audit logs
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, ?, "admin_tenant_create", "organization", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $newOrgId,
                null,
                $newOrgId,
                json_encode(['admin_id' => AdminAuth::adminId(), 'name' => $name, 'slug' => $slug]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => "Tenant '{$name}' created successfully",
                'organization_id' => $newOrgId
            ]);
            exit;
        }

        if ($orgId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid organization ID is required']);
            exit;
        }

        // Action 2: Update Tenant Info (Super Admin only)
        if ($action === 'update_tenant') {
            AdminAuth::requireSuperAdmin();
            $name = trim((string) ($input['name'] ?? ''));
            $slug = trim((string) ($input['slug'] ?? ''));
            $supportEmail = trim((string) ($input['support_email'] ?? ''));
            $website = trim((string) ($input['website'] ?? ''));

            if ($name === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Organization name is required']);
                exit;
            }

            if ($slug !== '') {
                $stmtSlug = $pdo->prepare('SELECT id FROM organizations WHERE slug = ? AND id != ? LIMIT 1');
                $stmtSlug->execute([$slug, $orgId]);
                if ($stmtSlug->fetch()) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Organization slug is already in use']);
                    exit;
                }
            }

            $stmtOrg = $pdo->prepare('UPDATE organizations SET name = ?, slug = COALESCE(NULLIF(?, ""), slug), updated_at = NOW() WHERE id = ?');
            $stmtOrg->execute([$name, $slug, $orgId]);

            // Update or insert organization_settings
            $stmtSetCheck = $pdo->prepare('SELECT id FROM organization_settings WHERE organization_id = ? LIMIT 1');
            $stmtSetCheck->execute([$orgId]);
            if ($stmtSetCheck->fetch()) {
                $stmtSet = $pdo->prepare('UPDATE organization_settings SET support_email = ?, website = ?, updated_at = NOW() WHERE organization_id = ?');
                $stmtSet->execute([$supportEmail !== '' ? $supportEmail : null, $website !== '' ? $website : null, $orgId]);
            } else {
                $stmtSet = $pdo->prepare('INSERT INTO organization_settings (organization_id, support_email, website, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())');
                $stmtSet->execute([$orgId, $supportEmail !== '' ? $supportEmail : null, $website !== '' ? $website : null]);
            }

            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, NULL, "admin_tenant_update", "organization", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $orgId,
                $orgId,
                json_encode(['admin_id' => AdminAuth::adminId(), 'name' => $name, 'slug' => $slug]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode(['success' => true, 'message' => "Tenant details updated successfully"]);
            exit;
        }

        // Action 3: Update Status (Active / Suspended / Trial) (Super Admin only)
        if ($action === 'update_status') {
            AdminAuth::requireSuperAdmin();
            $newStatus = (string) ($input['status'] ?? '');
            if (!in_array($newStatus, ['active', 'suspended', 'trial'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid status']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE organizations SET status = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$newStatus, $orgId]);

            $reason = trim((string) ($input['reason'] ?? ''));

            // Sync organization_subscriptions
            if ($newStatus === 'trial') {
                $stmtSub = $pdo->prepare('UPDATE organization_subscriptions SET status = "trialing", updated_at = NOW() WHERE organization_id = ?');
                $stmtSub->execute([$orgId]);
            } elseif ($newStatus === 'suspended') {
                $stmtSub = $pdo->prepare('UPDATE organization_subscriptions SET status = "suspended", suspended_at = NOW(), suspension_reason = ?, updated_at = NOW() WHERE organization_id = ?');
                $stmtSub->execute([$reason !== '' ? $reason : 'Suspended by Super Admin', $orgId]);
                $pdo->prepare('UPDATE users u INNER JOIN organization_members om ON om.user_id = u.id SET u.session_version = u.session_version + 1 WHERE om.organization_id = ?')
                    ->execute([$orgId]);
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

        // Action 4: Change Plan (Super Admin only)
        if ($action === 'change_plan') {
            AdminAuth::requireSuperAdmin();
            $planId = (int) ($input['plan_id'] ?? 0);
            $billingCycle = (string) ($input['billing_cycle'] ?? 'monthly');
            $reactivateSuspended = !empty($input['reactivate_suspended']);
            $reactivationReason = (string) ($input['reactivation_reason'] ?? '');

            $res = AdminSubscriptionService::changeTenantPlan(
                $pdo,
                AdminAuth::adminId(),
                $orgId,
                $planId,
                $billingCycle,
                $reactivateSuspended,
                $reactivationReason
            );

            echo json_encode($res);
            exit;
        }

        // Action 5: Permanent Delete Tenant (Super Admin Approval with Financial Preservation)
        if ($action === 'delete_tenant' || $action === 'delete') {
            AdminAuth::requireSuperAdmin();

            $stmtOrg = $pdo->prepare('SELECT id, name, slug, status FROM organizations WHERE id = ? LIMIT 1');
            $stmtOrg->execute([$orgId]);
            $org = $stmtOrg->fetch();
            if (!$org) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Tenant not found']);
                exit;
            }

            // Protect root platform organization
            if ($orgId === 1 || strtolower((string) $org['slug']) === 'monkitx') {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'The system root organization is protected and cannot be deleted']);
                exit;
            }

            $confirm = (bool) ($input['confirm'] ?? false);
            if (!$confirm) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Explicit confirmation is required to delete an organization']);
                exit;
            }

            $reason = trim((string) ($input['reason'] ?? 'Super Admin manual deletion'));

            $pdo->beginTransaction();

            // 1. Vector and file cleanup
            $stmtBots = $pdo->prepare('SELECT id FROM bots WHERE organization_id = ?');
            $stmtBots->execute([$orgId]);
            $botIds = $stmtBots->fetchAll(PDO::FETCH_COLUMN);

            try {
                if (class_exists('\QdrantService')) {
                    $qdrantService = new \QdrantService();
                    foreach ($botIds as $bId) {
                        $qdrantService->deleteByBot((int) $bId);
                    }
                }
            } catch (\Throwable $_) {}

            // 2. Clean non-financial dependent workspace resources
            $pdo->prepare('DELETE FROM usage_logs WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$orgId]);
            $pdo->prepare('DELETE FROM error_logs WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)')->execute([$orgId]);
            $pdo->prepare('DELETE FROM bots WHERE organization_id = ?')->execute([$orgId]);
            $pdo->prepare('DELETE FROM channel_integrations WHERE organization_id = ?')->execute([$orgId]);
            $pdo->prepare('DELETE FROM webhooks WHERE organization_id = ?')->execute([$orgId]);
            $pdo->prepare('DELETE FROM automation_rules WHERE organization_id = ?')->execute([$orgId]);
            $pdo->prepare('DELETE FROM contacts WHERE organization_id = ?')->execute([$orgId]);
            $pdo->prepare('DELETE FROM tenant_api_tokens WHERE organization_id = ?')->execute([$orgId]);
            $pdo->prepare('DELETE FROM organization_invitations WHERE organization_id = ?')->execute([$orgId]);
            $pdo->prepare('DELETE FROM organization_members WHERE organization_id = ?')->execute([$orgId]);
            $pdo->prepare('DELETE FROM organization_onboarding WHERE organization_id = ?')->execute([$orgId]);

            // 3. Mark organization deleted (preserving billing_payments and billing_invoices for tax/audit compliance)
            $stmtDel = $pdo->prepare('
                UPDATE organizations 
                SET status = "deleted", deleted_at = NOW(), deletion_approved_by = ?, updated_at = NOW() 
                WHERE id = ?
            ');
            $stmtDel->execute([AdminAuth::adminId(), $orgId]);

            $pdo->prepare('UPDATE organization_subscriptions SET status = "canceled", updated_at = NOW() WHERE organization_id = ?')->execute([$orgId]);

            // 4. Audit log platform record
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_tenant_permanent_delete", "organization", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $orgId,
                json_encode([
                    'admin_id' => AdminAuth::adminId(),
                    'deleted_tenant_id' => $orgId,
                    'deleted_tenant_name' => $org['name'],
                    'deleted_tenant_slug' => $org['slug'],
                    'reason' => $reason,
                    'financial_records_preserved' => true
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => "Tenant '{$org['name']}' workspace resources purged. Financial and audit records preserved.",
                'organization_id' => $orgId
            ]);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unsupported action']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\InvalidArgumentException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (\RuntimeException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $code = $e->getCode() === 404 ? 404 : 400;
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Admin tenants error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'An internal server error occurred'
    ]);
}
