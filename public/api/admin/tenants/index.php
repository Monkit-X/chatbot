<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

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

        if ($status !== '' && in_array($status, ['active', 'suspended', 'trial'], true)) {
            $where .= ' AND o.status = ?';
            $params[] = $status;
        }

        if ($planId > 0) {
            $where .= ' AND sub.plan_id = ?';
            $params[] = $planId;
        }

        if ($search !== '') {
            $where .= ' AND (o.name LIKE ? OR o.slug LIKE ?)';
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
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

            // Generate deterministic avatar initial and background hue
            $initial = mb_strtoupper(mb_substr(trim((string) $t['name']), 0, 1));
            $t['avatar_initial'] = $initial !== '' ? $initial : 'O';
            $t['avatar_hue'] = abs(crc32((string) $t['name'])) % 360;
        }

        // Fetch all available plans for the filter and modals
        $plans = $pdo->query('SELECT id, name, slug, price_inr FROM plans WHERE is_active = 1 ORDER BY price_inr ASC')->fetchAll();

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

        $action = (string) ($input['action'] ?? '');
        $orgId = (int) ($input['organization_id'] ?? 0);

        // Action 1: Create New Tenant
        if ($action === 'create_tenant') {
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
                    $adminPassHash = password_hash($adminPassword !== '' ? $adminPassword : 'Password123!', PASSWORD_BCRYPT);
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

        // Action 2: Update Tenant Info
        if ($action === 'update_tenant') {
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

            echo json_encode(['success' => true, 'message' => "Tenant details updated successfully"]);
            exit;
        }

        // Action 3: Update Status (Active / Suspended / Trial)
        if ($action === 'update_status') {
            $newStatus = (string) ($input['status'] ?? '');
            if (!in_array($newStatus, ['active', 'suspended', 'trial'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid status']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE organizations SET status = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$newStatus, $orgId]);

            // If trial, ensure subscription reflects trialing
            if ($newStatus === 'trial') {
                $stmtSub = $pdo->prepare('UPDATE organization_subscriptions SET status = "trialing", updated_at = NOW() WHERE organization_id = ?');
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

        // Action 4: Change Plan
        if ($action === 'change_plan') {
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

            echo json_encode([
                'success' => true,
                'message' => "Tenant plan changed to {$plan['name']}"
            ]);
            exit;
        }

        // Action 5: Permanent Delete Tenant
        if ($action === 'delete_tenant' || $action === 'delete') {
            $stmtOrg = $pdo->prepare('SELECT id, name, slug FROM organizations WHERE id = ? LIMIT 1');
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

            $pdo->beginTransaction();

            // 1. Clean non-FK dependent tables (usage_logs, error_logs)
            $stmtUsage = $pdo->prepare('DELETE FROM usage_logs WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)');
            $stmtUsage->execute([$orgId]);

            $stmtError = $pdo->prepare('DELETE FROM error_logs WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ?)');
            $stmtError->execute([$orgId]);

            // 2. Audit log platform record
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
                    'deleted_tenant_slug' => $org['slug']
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            // 3. Permanent cascade deletion via foreign keys
            $stmtDel = $pdo->prepare('DELETE FROM organizations WHERE id = ?');
            $stmtDel->execute([$orgId]);

            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => "Tenant '{$org['name']}' and all associated workspace resources permanently deleted"
            ]);
            exit;
        }

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unsupported action']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
