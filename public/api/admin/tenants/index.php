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

        $query = '
            SELECT 
                o.id,
                o.name,
                o.slug,
                o.status,
                o.created_at,
                p.name as plan_name,
                p.price_inr as plan_price,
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
            WHERE 1=1
        ';
        $params = [];

        if ($status !== '' && in_array($status, ['active', 'suspended'])) {
            $query .= ' AND o.status = ?';
            $params[] = $status;
        }

        if ($search !== '') {
            $query .= ' AND (o.name LIKE ? OR o.slug LIKE ?)';
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        $query .= ' ORDER BY o.id DESC';

        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $tenants = $stmt->fetchAll();

        // Also fetch all available plans for changing plan dropdown
        $plans = $pdo->query('SELECT id, name, price_inr, slug FROM plans ORDER BY price_inr ASC')->fetchAll();

        echo json_encode([
            'success' => true,
            'tenants' => $tenants,
            'plans' => $plans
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

        if ($orgId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Valid organization ID is required']);
            exit;
        }

        if ($action === 'update_status') {
            $newStatus = (string) ($input['status'] ?? '');
            if (!in_array($newStatus, ['active', 'suspended'], true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid status']);
                exit;
            }

            $stmt = $pdo->prepare('UPDATE organizations SET status = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([$newStatus, $orgId]);

            // Log action in audit logs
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

            // Update or insert subscription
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

        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Unsupported action']);
        exit;
    }

    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
