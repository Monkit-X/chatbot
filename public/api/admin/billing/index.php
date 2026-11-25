<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Services\AdminBillingService;

AdminAuth::requireSuperAdmin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try {
    $pdo = Database::getConnection();
    $method = $_SERVER['REQUEST_METHOD'];

    // =========================================================================
    // GET: Metrics, Plans, Subscriptions, Invoices, Payments
    // =========================================================================
    if ($method === 'GET') {
        // 1. Authoritative Plans (with normalized yearly MRR) & Overview Metrics
        $plans = AdminBillingService::getPlansWithNormalizedMrr($pdo);
        $metrics = AdminBillingService::getOverviewMetrics($pdo, $plans);

        // 2. Active & Historical Subscriptions with Lifecycle Data
        $stmtSubs = $pdo->query('
            SELECT 
                s.id,
                s.organization_id,
                s.plan_id,
                s.billing_cycle,
                s.status,
                s.current_period_start,
                s.current_period_end,
                s.cancel_at_period_end,
                s.trial_activated_at,
                s.trial_ends_at,
                s.suspended_at,
                s.suspension_reason,
                s.razorpay_subscription_id,
                s.created_at,
                o.name as organization_name,
                o.slug as organization_slug,
                p.name as plan_name,
                p.price_inr as plan_price,
                p.yearly_price_inr as plan_yearly_price
            FROM organization_subscriptions s
            JOIN organizations o ON o.id = s.organization_id
            JOIN plans p ON p.id = s.plan_id
            ORDER BY s.id DESC
        ');
        $subscriptions = $stmtSubs->fetchAll();

        // 3. Billing Invoices (filterable, newest first)
        $invResult = AdminBillingService::listInvoices($pdo, array_merge($_GET, ['per_page' => 50]));

        // 4. Billing Payments with Full Razorpay References and Filtering
        $payResult = AdminBillingService::listPayments($pdo, array_merge($_GET, ['per_page' => 100]));

        echo json_encode([
            'success' => true,
            'metrics' => $metrics,
            'plans' => $plans,
            'subscriptions' => $subscriptions,
            'invoices' => $invResult['invoices'],
            'payments' => $payResult['payments']
        ]);
        exit;
    }

    // =========================================================================
    // POST: Plan Updates, Creation, Lifecycle Actions, Invoices
    // =========================================================================
    if ($method === 'POST') {
        AdminAuth::requireCsrfToken();

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = [];
        }

        $action = (string) ($input['action'] ?? '');

        if (!function_exists('validateGstRateInput')) {
            function validateGstRateInput(mixed $rawInput, string $context = 'GST rate'): float {
                if ($rawInput === null || (is_string($rawInput) && trim($rawInput) === '')) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => "{$context} cannot be null or empty."]);
                    exit;
                }
                if (!is_numeric($rawInput)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => "{$context} must be a numeric value between 0% and 100%."]);
                    exit;
                }
                $num = (float) $rawInput;
                if (!is_finite($num) || $num < 0.0 || $num > 100.0) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => "{$context} must be a finite number between 0% and 100%."]);
                    exit;
                }
                return round($num, 2);
            }
        }

        // ---------------------------------------------------------------------
        // Action: Preview Plan (Dry Run without DB mutation)
        // ---------------------------------------------------------------------
        if ($action === 'preview_plan') {
            if (!array_key_exists('gst_rate_percent', $input)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'GST rate percentage is required for plan preview.']);
                exit;
            }
            $gstRate = validateGstRateInput($input['gst_rate_percent'], 'GST rate');

            $name = trim((string) ($input['name'] ?? 'Custom Plan'));
            $priceInr = max(0.0, (float) ($input['price_inr'] ?? 0.0));
            $yearlyPriceInr = max(0.0, (float) ($input['yearly_price_inr'] ?? 0.0));
            $trialDays = max(0, (int) ($input['trial_days'] ?? 0));
            $trialEligible = (int) (bool) ($input['trial_eligible'] ?? 0);

            $yearlySavings = max(0.0, ($priceInr * 12) - $yearlyPriceInr);
            $yearlyDiscountPct = ($priceInr > 0 && $yearlyPriceInr > 0)
                ? round((1 - ($yearlyPriceInr / ($priceInr * 12))) * 100, 1)
                : 0.0;

            echo json_encode([
                'success' => true,
                'preview' => [
                    'name' => $name,
                    'price_inr' => $priceInr,
                    'yearly_price_inr' => $yearlyPriceInr,
                    'gst_rate_percent' => $gstRate,
                    'yearly_savings_inr' => $yearlySavings,
                    'yearly_discount_percent' => $yearlyDiscountPct,
                    'trial_days' => $trialDays,
                    'trial_eligible' => $trialEligible,
                    'max_agents' => (int) ($input['max_agents'] ?? 1),
                    'monthly_messages_quota' => (int) ($input['monthly_messages_quota'] ?? 500),
                    'max_team_members' => (int) ($input['max_team_members'] ?? 2),
                    'kb_storage_limit_mb' => (int) ($input['kb_storage_limit_mb'] ?? 10),
                    'features_count' => is_array($input['features'] ?? null) ? count($input['features']) : 0,
                    'permissions' => [
                        'allow_widget_customization' => (bool) ($input['allow_widget_customization'] ?? true),
                        'allow_lead_capture' => (bool) ($input['allow_lead_capture'] ?? true),
                        'allow_human_handover' => (bool) ($input['allow_human_handover'] ?? false),
                        'allow_support_tickets' => (bool) ($input['allow_support_tickets'] ?? false),
                        'allow_chat_translation' => (bool) ($input['allow_chat_translation'] ?? false),
                        'allow_advanced_analytics' => (bool) ($input['allow_advanced_analytics'] ?? false)
                    ]
                ]
            ]);
            exit;
        }

        // ---------------------------------------------------------------------
        // Action: Update Plan Features, Pricing & Entitlements
        // ---------------------------------------------------------------------
        if ($action === 'update_plan') {
            $planId = (int) ($input['plan_id'] ?? 0);
            $name = trim((string) ($input['name'] ?? ''));
            $description = isset($input['description']) ? trim((string) $input['description']) : null;
            $priceInr = (float) ($input['price_inr'] ?? 0.0);
            $yearlyPriceInr = isset($input['yearly_price_inr']) ? (float) $input['yearly_price_inr'] : (float) round($priceInr * 10);
            $maxAgents = (int) ($input['max_agents'] ?? 1);
            $monthlyMessages = (int) ($input['monthly_messages_quota'] ?? 500);
            $maxTeamMembers = (int) ($input['max_team_members'] ?? 2);
            $kbStorageMb = (int) ($input['kb_storage_limit_mb'] ?? 10);
            $isActive = isset($input['is_active']) ? (int) (bool) $input['is_active'] : 1;

            $trialDays = isset($input['trial_days']) ? (int) $input['trial_days'] : 0;
            $trialEligible = isset($input['trial_eligible']) ? (int) (bool) $input['trial_eligible'] : 0;

            // 6 Configurable feature permission flags
            $allowWidgetCustomization = isset($input['allow_widget_customization']) ? (int) (bool) $input['allow_widget_customization'] : 1;
            $allowLeadCapture = isset($input['allow_lead_capture']) ? (int) (bool) $input['allow_lead_capture'] : 1;
            $allowHumanHandover = isset($input['allow_human_handover']) ? (int) (bool) $input['allow_human_handover'] : 0;
            $allowSupportTickets = isset($input['allow_support_tickets']) ? (int) (bool) $input['allow_support_tickets'] : 0;
            $allowChatTranslation = isset($input['allow_chat_translation']) ? (int) (bool) $input['allow_chat_translation'] : 0;
            $allowAdvancedAnalytics = isset($input['allow_advanced_analytics']) ? (int) (bool) $input['allow_advanced_analytics'] : 0;

            if ($planId <= 0 || $name === '' || $priceInr < 0 || ($maxTeamMembers < 1 && $maxTeamMembers !== -1) || ($kbStorageMb < 0 && $kbStorageMb !== -1)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Invalid plan configuration values provided']);
                exit;
            }

            // Verify plan exists and inspect slug, name, gst_rate_percent
            $stmtSlug = $pdo->prepare('SELECT id, slug, name, gst_rate_percent FROM plans WHERE id = ? LIMIT 1');
            $stmtSlug->execute([$planId]);
            $existingPlan = $stmtSlug->fetch();
            if (!$existingPlan) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Plan not found']);
                exit;
            }

            // Strict GST validation for update_plan
            if (array_key_exists('gst_rate_percent', $input)) {
                $gstRate = validateGstRateInput($input['gst_rate_percent'], 'GST rate');
            } else {
                // Key omitted: validate and preserve existing stored rate
                $storedRate = $existingPlan['gst_rate_percent'] ?? null;
                if ($storedRate === null || (is_string($storedRate) && trim($storedRate) === '') || !is_numeric($storedRate)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => "Plan '{$existingPlan['name']}' has no valid stored GST rate. An explicit valid GST rate between 0% and 100% is required."]);
                    exit;
                }
                $numStored = (float) $storedRate;
                if (!is_finite($numStored) || $numStored < 0.0 || $numStored > 100.0) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => "Stored GST rate for plan '{$existingPlan['name']}' is invalid. An explicit valid GST rate between 0% and 100% is required."]);
                    exit;
                }
                $gstRate = round($numStored, 2);
            }

            $planSlug = strtolower((string) $existingPlan['slug']);

            // Mandatory Business Rules Enforcement
            if ($planSlug === 'free') {
                $priceInr = 0.0;
                $yearlyPriceInr = 0.0;
                $trialDays = 3;
                $trialEligible = 1;
            } elseif (in_array($planSlug, ['starter', 'pro', 'enterprise'], true)) {
                // Starter, Pro, Enterprise: No free trial, direct checkout only
                $trialDays = 0;
                $trialEligible = 0;
            }

            $pricePaise = (int) round($priceInr * 100);
            $yearlyPricePaise = (int) round($yearlyPriceInr * 100);

            // Process features list if provided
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

            $stmtUpdate = $pdo->prepare('
                UPDATE plans 
                SET name = ?,
                    description = COALESCE(?, description),
                    price_inr = ?,
                    yearly_price_inr = ?,
                    price_paise = ?,
                    yearly_price_paise = ?,
                    gst_rate_percent = ?,
                    trial_days = ?,
                    trial_eligible = ?,
                    max_agents = ?,
                    monthly_messages_quota = ?,
                    max_team_members = ?,
                    kb_storage_limit_mb = ?,
                    features = COALESCE(?, features),
                    allow_widget_customization = ?,
                    allow_lead_capture = ?,
                    allow_human_handover = ?,
                    allow_support_tickets = ?,
                    allow_chat_translation = ?,
                    allow_advanced_analytics = ?,
                    is_active = ?,
                    updated_at = NOW()
                WHERE id = ?
            ');
            $stmtUpdate->execute([
                $name,
                $description,
                $priceInr,
                $yearlyPriceInr,
                $pricePaise,
                $yearlyPricePaise,
                $gstRate,
                $trialDays,
                $trialEligible,
                $maxAgents,
                $monthlyMessages,
                $maxTeamMembers,
                $kbStorageMb,
                $featuresJson,
                $allowWidgetCustomization,
                $allowLeadCapture,
                $allowHumanHandover,
                $allowSupportTickets,
                $allowChatTranslation,
                $allowAdvancedAnalytics,
                $isActive,
                $planId
            ]);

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
                    'yearly_price_inr' => $yearlyPriceInr,
                    'gst_rate_percent' => $gstRate,
                    'trial_days' => $trialDays,
                    'trial_eligible' => $trialEligible,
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
                'message' => "Plan '{$name}' features, pricing, and entitlements updated successfully"
            ]);
            exit;
        }

        // ---------------------------------------------------------------------
        // Action: Archive Plan (Deactivate from Customer surfaces)
        // ---------------------------------------------------------------------
        if ($action === 'archive_plan') {
            $planId = (int) ($input['plan_id'] ?? 0);
            if ($planId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid plan ID is required']);
                exit;
            }

            $stmtCheck = $pdo->prepare('SELECT id, name, slug FROM plans WHERE id = ? LIMIT 1');
            $stmtCheck->execute([$planId]);
            $plan = $stmtCheck->fetch();
            if (!$plan) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Plan not found']);
                exit;
            }

            $pdo->prepare('UPDATE plans SET is_active = 0, updated_at = NOW() WHERE id = ?')->execute([$planId]);

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_archive_plan", "plan", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $planId,
                json_encode(['admin_id' => AdminAuth::adminId(), 'plan_name' => $plan['name']]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Plan '{$plan['name']}' archived successfully"
            ]);
            exit;
        }

        // ---------------------------------------------------------------------
        // Action: Create New Pricing Plan
        // ---------------------------------------------------------------------
        if ($action === 'create_plan') {
            if (!array_key_exists('gst_rate_percent', $input)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'GST rate percentage is required to create a plan.']);
                exit;
            }
            $gstRate = validateGstRateInput($input['gst_rate_percent'], 'GST rate');

            $name = trim((string) ($input['name'] ?? ''));
            $slug = trim((string) ($input['slug'] ?? ''));
            if ($slug === '' && $name !== '') {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
                $slug = trim($slug, '-');
            }
            $description = trim((string) ($input['description'] ?? ''));
            $priceInr = (float) ($input['price_inr'] ?? 0.0);
            $yearlyPriceInr = isset($input['yearly_price_inr']) ? (float) $input['yearly_price_inr'] : (float) round($priceInr * 10);
            $maxAgents = (int) ($input['max_agents'] ?? 1);
            $monthlyMessages = (int) ($input['monthly_messages_quota'] ?? 500);
            $maxTeamMembers = (int) ($input['max_team_members'] ?? 2);
            $kbStorageMb = (int) ($input['kb_storage_limit_mb'] ?? 10);
            $isActive = isset($input['is_active']) ? (int) (bool) $input['is_active'] : 1;

            $trialDays = isset($input['trial_days']) ? (int) $input['trial_days'] : 0;
            $trialEligible = isset($input['trial_eligible']) ? (int) (bool) $input['trial_eligible'] : 0;

            $allowWidgetCustomization = isset($input['allow_widget_customization']) ? (int) (bool) $input['allow_widget_customization'] : 1;
            $allowLeadCapture = isset($input['allow_lead_capture']) ? (int) (bool) $input['allow_lead_capture'] : 1;
            $allowHumanHandover = isset($input['allow_human_handover']) ? (int) (bool) $input['allow_human_handover'] : 0;
            $allowSupportTickets = isset($input['allow_support_tickets']) ? (int) (bool) $input['allow_support_tickets'] : 0;
            $allowChatTranslation = isset($input['allow_chat_translation']) ? (int) (bool) $input['allow_chat_translation'] : 0;
            $allowAdvancedAnalytics = isset($input['allow_advanced_analytics']) ? (int) (bool) $input['allow_advanced_analytics'] : 0;

            if ($name === '' || $slug === '' || $priceInr < 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid plan name, slug, and price are required']);
                exit;
            }

            // Check slug uniqueness
            $stmtSlug = $pdo->prepare('SELECT id FROM plans WHERE slug = ? LIMIT 1');
            $stmtSlug->execute([$slug]);
            if ($stmtSlug->fetch()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => "Plan slug '{$slug}' already exists"]);
                exit;
            }

            // Enforce business rules
            if ($slug === 'free') {
                $priceInr = 0.0;
                $yearlyPriceInr = 0.0;
                $trialDays = 3;
                $trialEligible = 1;
            } elseif (in_array($slug, ['starter', 'pro', 'enterprise'], true)) {
                $trialDays = 0;
                $trialEligible = 0;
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
            $yearlyPricePaise = (int) round($yearlyPriceInr * 100);

            $stmtInsert = $pdo->prepare('
                INSERT INTO plans (
                    name, slug, description, price_inr, yearly_price_inr, price_paise, yearly_price_paise,
                    gst_rate_percent, billing_interval, trial_days, trial_eligible, max_agents, monthly_messages_quota,
                    max_team_members, kb_storage_limit_mb, features,
                    allow_widget_customization, allow_lead_capture, allow_human_handover,
                    allow_support_tickets, allow_chat_translation, allow_advanced_analytics,
                    is_active, sort_order, created_at, updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, "monthly", ?, ?, ?, ?,
                    ?, ?, ?,
                    ?, ?, ?,
                    ?, ?, ?,
                    ?, 99, NOW(), NOW()
                )
            ');
            $stmtInsert->execute([
                $name,
                $slug,
                $description,
                $priceInr,
                $yearlyPriceInr,
                $pricePaise,
                $yearlyPricePaise,
                $gstRate,
                $trialDays,
                $trialEligible,
                $maxAgents,
                $monthlyMessages,
                $maxTeamMembers,
                $kbStorageMb,
                json_encode($rawFeatures),
                $allowWidgetCustomization,
                $allowLeadCapture,
                $allowHumanHandover,
                $allowSupportTickets,
                $allowChatTranslation,
                $allowAdvancedAnalytics,
                $isActive
            ]);

            $newPlanId = (int) $pdo->lastInsertId();

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_create_plan", "plan", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $newPlanId,
                json_encode([
                    'admin_id' => AdminAuth::adminId(),
                    'plan_name' => $name,
                    'slug' => $slug,
                    'price_inr' => $priceInr,
                    'yearly_price_inr' => $yearlyPriceInr,
                    'gst_rate_percent' => $gstRate
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Plan '{$name}' created successfully",
                'plan_id' => $newPlanId
            ]);
            exit;
        }

        // ---------------------------------------------------------------------
        // Action: Suspend Customer Subscription (Lifecycle Control)
        // ---------------------------------------------------------------------
        if ($action === 'suspend_subscription') {
            $subscriptionId = (int) ($input['subscription_id'] ?? 0);
            $reason = trim((string) ($input['reason'] ?? 'Suspended by Super Admin'));

            if ($subscriptionId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid subscription ID is required']);
                exit;
            }

            $stmtSub = $pdo->prepare('SELECT id, organization_id, status FROM organization_subscriptions WHERE id = ? LIMIT 1');
            $stmtSub->execute([$subscriptionId]);
            $sub = $stmtSub->fetch();
            if (!$sub) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Subscription not found']);
                exit;
            }

            $orgId = (int) $sub['organization_id'];

            $pdo->prepare('
                UPDATE organization_subscriptions 
                SET status = "suspended", suspended_at = NOW(), suspension_reason = ?, updated_at = NOW() 
                WHERE id = ?
            ')->execute([$reason, $subscriptionId]);

            $pdo->prepare('UPDATE organizations SET status = "suspended", updated_at = NOW() WHERE id = ?')->execute([$orgId]);

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, NULL, "admin_suspend_subscription", "subscription", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $orgId,
                $subscriptionId,
                json_encode(['admin_id' => AdminAuth::adminId(), 'reason' => $reason]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Subscription suspended successfully. Organization marked suspended."
            ]);
            exit;
        }

        // ---------------------------------------------------------------------
        // Action: Reactivate Customer Subscription (Lifecycle Control)
        // ---------------------------------------------------------------------
        if ($action === 'reactivate_subscription') {
            $subscriptionId = (int) ($input['subscription_id'] ?? 0);
            if ($subscriptionId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid subscription ID is required']);
                exit;
            }

            $stmtSub = $pdo->prepare('SELECT id, organization_id, status FROM organization_subscriptions WHERE id = ? LIMIT 1');
            $stmtSub->execute([$subscriptionId]);
            $sub = $stmtSub->fetch();
            if (!$sub) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Subscription not found']);
                exit;
            }

            $orgId = (int) $sub['organization_id'];

            $pdo->prepare('
                UPDATE organization_subscriptions 
                SET status = "active", suspended_at = NULL, suspension_reason = NULL, updated_at = NOW() 
                WHERE id = ?
            ')->execute([$subscriptionId]);

            $pdo->prepare('UPDATE organizations SET status = "active", updated_at = NOW() WHERE id = ?')->execute([$orgId]);

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, NULL, "admin_reactivate_subscription", "subscription", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $orgId,
                $subscriptionId,
                json_encode(['admin_id' => AdminAuth::adminId()]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Subscription reactivated successfully. Organization marked active."
            ]);
            exit;
        }

        // ---------------------------------------------------------------------
        // Action: Extend Trial (Authorized Admin Lifecycle Override)
        // ---------------------------------------------------------------------
        if ($action === 'extend_trial') {
            $subscriptionId = (int) ($input['subscription_id'] ?? 0);
            $additionalDays = max(1, min(30, (int) ($input['days'] ?? 3)));

            if ($subscriptionId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid subscription ID is required']);
                exit;
            }

            $stmtSub = $pdo->prepare('SELECT id, organization_id, status, trial_ends_at FROM organization_subscriptions WHERE id = ? LIMIT 1');
            $stmtSub->execute([$subscriptionId]);
            $sub = $stmtSub->fetch();
            if (!$sub) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Subscription not found']);
                exit;
            }

            $stmtExtend = $pdo->prepare('
                UPDATE organization_subscriptions 
                SET trial_ends_at = DATE_ADD(COALESCE(trial_ends_at, NOW()), INTERVAL ? DAY),
                    status = "trialing",
                    updated_at = NOW()
                WHERE id = ?
            ');
            $stmtExtend->execute([$additionalDays, $subscriptionId]);

            // Audit log
            $stmtAudit = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, NULL, "admin_extend_trial", "subscription", ?, ?, ?, NOW())
            ');
            $stmtAudit->execute([
                $sub['organization_id'],
                $subscriptionId,
                json_encode(['admin_id' => AdminAuth::adminId(), 'additional_days' => $additionalDays]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            echo json_encode([
                'success' => true,
                'message' => "Trial extended by {$additionalDays} days"
            ]);
            exit;
        }

        // ---------------------------------------------------------------------
        // Action: Override Subscription Status & Plan
        // ---------------------------------------------------------------------
        if ($action === 'update_subscription') {
            $subscriptionId = (int) ($input['subscription_id'] ?? 0);
            $newStatus = (string) ($input['status'] ?? '');
            $newPlanId = isset($input['plan_id']) && (int) $input['plan_id'] > 0 ? (int) $input['plan_id'] : null;

            $allowedStatuses = ['active', 'past_due', 'canceled', 'incomplete', 'trialing', 'expired', 'suspended'];
            if ($subscriptionId <= 0 || !in_array($newStatus, $allowedStatuses, true)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid subscription ID and status (active, past_due, canceled, incomplete, trialing, expired, suspended) are required']);
                exit;
            }

            if ($newPlanId !== null) {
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

        // ---------------------------------------------------------------------
        // Action: Override Invoice Status (Strict Read-Only Fail-Closed Guard)
        // ---------------------------------------------------------------------
        if ($action === 'update_invoice_status') {
            AdminAuth::requireSuperAdmin();
            AdminAuth::requireCsrfToken();

            $invoiceId = (int) ($input['invoice_id'] ?? 0);
            $newStatus = (string) ($input['status'] ?? '');

            if ($invoiceId <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => 'Valid invoice ID is required']);
                exit;
            }

            $stmtInv = $pdo->prepare('
                SELECT i.*, p.status AS payment_status, p.financial_snapshot_version
                FROM billing_invoices i
                LEFT JOIN billing_payments p ON p.id = i.payment_id
                WHERE i.id = ?
                LIMIT 1
            ');
            $stmtInv->execute([$invoiceId]);
            $invoice = $stmtInv->fetch(PDO::FETCH_ASSOC);

            if (!$invoice) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Invoice record not found.']);
                exit;
            }

            $decision = AdminBillingService::validateInvoiceStatusTransition($invoice, $newStatus);
            http_response_code($decision['http_code'] ?? 422);
            echo json_encode([
                'success' => false,
                'error' => $decision['error'] ?? 'Administrative status transitions are not permitted for this invoice.'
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
