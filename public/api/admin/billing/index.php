<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        // 1. Subscription & Revenue Metrics
        $stmtPlans = $pdo->query('
            SELECT 
                p.id,
                p.name, 
                p.slug,
                p.description,
                p.price_inr, 
                p.price_paise,
                p.billing_interval,
                p.monthly_messages_quota,
                p.max_agents,
                p.max_team_members,
                p.kb_storage_limit_mb,
                p.features,
                p.is_active,
                p.sort_order,
                COUNT(s.id) as active_subscribers,
                COALESCE(SUM(CASE WHEN s.status = "active" THEN p.price_inr ELSE 0 END), 0) as total_revenue_contribution
            FROM plans p
            LEFT JOIN organization_subscriptions s ON s.plan_id = p.id AND s.status = "active"
            GROUP BY p.id, p.name, p.slug, p.description, p.price_inr, p.price_paise, p.billing_interval, p.monthly_messages_quota, p.max_agents, p.max_team_members, p.kb_storage_limit_mb, p.features, p.is_active, p.sort_order
            ORDER BY p.price_inr ASC
        ');
        $plans = $stmtPlans->fetchAll();

        foreach ($plans as &$p) {
            if (isset($p['features']) && is_string($p['features'])) {
                $p['features'] = json_decode($p['features'], true) ?: [];
            }
        }
        unset($p);

        $mrr = 0.0;
        $activeSubsCount = 0;
        foreach ($plans as $p) {
            $mrr += (float) $p['total_revenue_contribution'];
            $activeSubsCount += (int) $p['active_subscribers'];
        }
        $arr = $mrr * 12;

        $failedPaymentsCount = (int) $pdo->query("SELECT COUNT(*) FROM billing_payments WHERE status = 'failed'")->fetchColumn();
        $churnedSubsCount = (int) $pdo->query("SELECT COUNT(*) FROM organization_subscriptions WHERE status IN ('canceled', 'past_due')")->fetchColumn();
        $totalCollectedRevenue = (float) $pdo->query("SELECT COALESCE(SUM(amount_paise), 0) / 100 FROM billing_payments WHERE status = 'captured'")->fetchColumn();

        // 2. All Active & Historical Subscriptions
        $stmtSubs = $pdo->query('
            SELECT 
                s.id,
                s.organization_id,
                s.plan_id,
                s.status,
                s.current_period_start,
                s.current_period_end,
                s.cancel_at_period_end,
                s.razorpay_subscription_id,
                s.created_at,
                o.name as organization_name,
                o.slug as organization_slug,
                p.name as plan_name,
                p.price_inr as plan_price
            FROM organization_subscriptions s
            JOIN organizations o ON o.id = s.organization_id
            JOIN plans p ON p.id = s.plan_id
            ORDER BY s.id DESC
        ');
        $subscriptions = $stmtSubs->fetchAll();

        // 3. Recent Billing Invoices
        $stmtInvoices = $pdo->query('
            SELECT 
                i.id,
                i.organization_id,
                i.invoice_number,
                i.total_inr as amount,
                i.currency,
                i.status,
                i.plan_name as billing_reason,
                i.created_at as invoice_date,
                o.name as organization_name
            FROM billing_invoices i
            JOIN organizations o ON o.id = i.organization_id
            ORDER BY i.id DESC
            LIMIT 50
        ');
        $invoices = $stmtInvoices->fetchAll();

        // 4. Recent Billing Payments
        $stmtPayments = $pdo->query('
            SELECT 
                pay.id,
                pay.organization_id,
                pay.amount_paise / 100 as amount,
                pay.currency,
                pay.status,
                pay.billing_interval as payment_method,
                pay.razorpay_payment_id,
                pay.created_at,
                o.name as organization_name
            FROM billing_payments pay
            JOIN organizations o ON o.id = pay.organization_id
            ORDER BY pay.id DESC
            LIMIT 50
        ');
        $payments = $stmtPayments->fetchAll();

        echo json_encode([
            'success' => true,
            'metrics' => [
                'mrr' => $mrr,
                'arr' => $arr,
                'active_subscriptions' => $activeSubsCount,
                'churned_subscriptions' => $churnedSubsCount,
                'failed_payments' => $failedPaymentsCount,
                'total_revenue_collected' => $totalCollectedRevenue
            ],
            'plans' => $plans,
            'subscriptions' => $subscriptions,
            'invoices' => $invoices,
            'payments' => $payments
        ]);
        exit;
    }

    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        $action = (string) ($input['action'] ?? '');

        // 1. Update Plan Features & Pricing
        if ($action === 'update_plan') {
            $planId = (int) ($input['plan_id'] ?? 0);
            $name = trim((string) ($input['name'] ?? ''));
            $description = isset($input['description']) ? trim((string) $input['description']) : null;
            $priceInr = (float) ($input['price_inr'] ?? 0.0);
            $maxAgents = (int) ($input['max_agents'] ?? 1);
            $monthlyMessages = (int) ($input['monthly_messages_quota'] ?? 500);
            $maxTeamMembers = (int) ($input['max_team_members'] ?? 2);
            $kbStorageMb = (int) ($input['kb_storage_limit_mb'] ?? 10);
            $isActive = isset($input['is_active']) ? (int) (bool) $input['is_active'] : 1;

            if ($planId <= 0 || $name === '' || $priceInr < 0 || ($maxTeamMembers < 1 && $maxTeamMembers !== -1) || ($kbStorageMb < 0 && $kbStorageMb !== -1)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid plan configuration values provided']);
                exit;
            }

            $pricePaise = (int) round($priceInr * 100);

            // Process features if provided
            $featuresJson = null;
            if (isset($input['features'])) {
                $rawFeatures = $input['features'];
                if (is_string($rawFeatures)) {
                    $decoded = json_decode($rawFeatures, true);
                    if (is_array($decoded)) {
                        $rawFeatures = $decoded;
                    } else {
                        $rawFeatures = array_values(array_filter(array_map('trim', explode("\n", $rawFeatures))));
                    }
                }
                if (is_array($rawFeatures)) {
                    $featuresJson = json_encode($rawFeatures);
                }
            }

            if ($featuresJson !== null && $description !== null) {
                $stmtUpdate = $pdo->prepare('
                    UPDATE plans 
                    SET name = ?,
                        description = ?,
                        price_inr = ?,
                        price_paise = ?,
                        max_agents = ?,
                        monthly_messages_quota = ?,
                        max_team_members = ?,
                        kb_storage_limit_mb = ?,
                        features = ?,
                        is_active = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ');
                $stmtUpdate->execute([
                    $name,
                    $description,
                    $priceInr,
                    $pricePaise,
                    $maxAgents,
                    $monthlyMessages,
                    $maxTeamMembers,
                    $kbStorageMb,
                    $featuresJson,
                    $isActive,
                    $planId
                ]);
            } elseif ($description !== null) {
                $stmtUpdate = $pdo->prepare('
                    UPDATE plans 
                    SET name = ?,
                        description = ?,
                        price_inr = ?,
                        price_paise = ?,
                        max_agents = ?,
                        monthly_messages_quota = ?,
                        max_team_members = ?,
                        kb_storage_limit_mb = ?,
                        is_active = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ');
                $stmtUpdate->execute([
                    $name,
                    $description,
                    $priceInr,
                    $pricePaise,
                    $maxAgents,
                    $monthlyMessages,
                    $maxTeamMembers,
                    $kbStorageMb,
                    $isActive,
                    $planId
                ]);
            } else {
                $stmtUpdate = $pdo->prepare('
                    UPDATE plans 
                    SET name = ?,
                        price_inr = ?,
                        price_paise = ?,
                        max_agents = ?,
                        monthly_messages_quota = ?,
                        max_team_members = ?,
                        kb_storage_limit_mb = ?,
                        is_active = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ');
                $stmtUpdate->execute([
                    $name,
                    $priceInr,
                    $pricePaise,
                    $maxAgents,
                    $monthlyMessages,
                    $maxTeamMembers,
                    $kbStorageMb,
                    $isActive,
                    $planId
                ]);
            }

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_update_plan_features", "plan", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $planId,
                json_encode([
                    'admin_id' => AdminAuth::adminId(),
                    'plan_name' => $name,
                    'price_inr' => $priceInr,
                    'max_agents' => $maxAgents,
                    'monthly_messages_quota' => $monthlyMessages,
                    'max_team_members' => $maxTeamMembers,
                    'kb_storage_limit_mb' => $kbStorageMb,
                    'is_active' => $isActive
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Plan '{$name}' features and pricing updated successfully"
            ]);
            exit;
        }

        // 2. Create New Pricing Plan
        if ($action === 'create_plan') {
            $name = trim((string) ($input['name'] ?? ''));
            $slug = trim((string) ($input['slug'] ?? ''));
            if ($slug === '' && $name !== '') {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
                $slug = trim($slug, '-');
            }
            $description = trim((string) ($input['description'] ?? ''));
            $priceInr = (float) ($input['price_inr'] ?? 0.0);
            $maxAgents = (int) ($input['max_agents'] ?? 1);
            $monthlyMessages = (int) ($input['monthly_messages_quota'] ?? 500);
            $maxTeamMembers = (int) ($input['max_team_members'] ?? 2);
            $kbStorageMb = (int) ($input['kb_storage_limit_mb'] ?? 10);
            $isActive = isset($input['is_active']) ? (int) (bool) $input['is_active'] : 1;

            if ($name === '' || $slug === '' || $priceInr < 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid plan name, slug, and price are required']);
                exit;
            }

            $rawFeatures = $input['features'] ?? [];
            if (is_string($rawFeatures)) {
                $decoded = json_decode($rawFeatures, true);
                if (is_array($decoded)) {
                    $rawFeatures = $decoded;
                } else {
                    $rawFeatures = array_values(array_filter(array_map('trim', explode("\n", $rawFeatures))));
                }
            }

            $pricePaise = (int) round($priceInr * 100);

            $stmtInsert = $pdo->prepare('
                INSERT INTO plans (name, slug, description, price_inr, price_paise, billing_interval, max_agents, monthly_messages_quota, max_team_members, kb_storage_limit_mb, features, is_active, sort_order, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, "monthly", ?, ?, ?, ?, ?, ?, 99, NOW(), NOW())
            ');
            $stmtInsert->execute([
                $name,
                $slug,
                $description,
                $priceInr,
                $pricePaise,
                $maxAgents,
                $monthlyMessages,
                $maxTeamMembers,
                $kbStorageMb,
                json_encode($rawFeatures),
                $isActive
            ]);

            $newPlanId = (int) $pdo->lastInsertId();

            echo json_encode([
                'success' => true,
                'message' => "Plan '{$name}' created successfully",
                'plan_id' => $newPlanId
            ]);
            exit;
        }

        // 3. Override Subscription Status & Plan
        if ($action === 'update_subscription') {
            $subscriptionId = (int) ($input['subscription_id'] ?? 0);
            $newStatus = (string) ($input['status'] ?? '');
            $newPlanId = isset($input['plan_id']) && (int) $input['plan_id'] > 0 ? (int) $input['plan_id'] : null;

            $allowedStatuses = ['active', 'past_due', 'canceled', 'incomplete', 'trialing'];
            if ($subscriptionId <= 0 || !in_array($newStatus, $allowedStatuses, true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid subscription ID and status (active, past_due, canceled, incomplete, trialing) are required']);
                exit;
            }

            if ($newPlanId !== null) {
                // Verify plan exists
                $stmtCheckPlan = $pdo->prepare('SELECT id, name FROM plans WHERE id = ? LIMIT 1');
                $stmtCheckPlan->execute([$newPlanId]);
                if (!$stmtCheckPlan->fetch()) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Selected plan does not exist']);
                    exit;
                }

                $stmtUpdateSub = $pdo->prepare('
                    UPDATE organization_subscriptions 
                    SET status = ?, plan_id = ?, updated_at = NOW()
                    WHERE id = ?
                ');
                $stmtUpdateSub->execute([$newStatus, $newPlanId, $subscriptionId]);
            } else {
                $stmtUpdateSub = $pdo->prepare('
                    UPDATE organization_subscriptions 
                    SET status = ?, updated_at = NOW()
                    WHERE id = ?
                ');
                $stmtUpdateSub->execute([$newStatus, $subscriptionId]);
            }

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_override_subscription_status", "subscription", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $subscriptionId,
                json_encode([
                    'admin_id' => AdminAuth::adminId(),
                    'new_status' => $newStatus,
                    'new_plan_id' => $newPlanId
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Subscription status updated to {$newStatus}"
            ]);
            exit;
        }

        // 4. Override Invoice Status
        if ($action === 'update_invoice_status') {
            $invoiceId = (int) ($input['invoice_id'] ?? 0);
            $newStatus = (string) ($input['status'] ?? '');

            $allowedInvoiceStatuses = ['paid', 'pending', 'void'];
            if ($invoiceId <= 0 || !in_array($newStatus, $allowedInvoiceStatuses, true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid invoice ID and status (paid, pending, void) are required']);
                exit;
            }

            $stmtUpdateInv = $pdo->prepare('
                UPDATE billing_invoices 
                SET status = ?, updated_at = NOW()
                WHERE id = ?
            ');
            $stmtUpdateInv->execute([$newStatus, $invoiceId]);

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_override_invoice_status", "invoice", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $invoiceId,
                json_encode([
                    'admin_id' => AdminAuth::adminId(),
                    'new_status' => $newStatus
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Invoice status set to {$newStatus}"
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
