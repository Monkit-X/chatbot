<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Services\MailService;
use DateTime;
use Exception;
use PDO;
use RuntimeException;
use Throwable;

class BillingService
{
    /**
     * Get all active subscription plans ordered by sort_order
     */
    public static function getPlans(PDO $pdo): array
    {
        $stmt = $pdo->query('
            SELECT
                id,
                name,
                slug,
                description,
                price_inr,
                price_paise,
                billing_interval,
                max_agents,
                monthly_messages_quota,
                max_team_members,
                kb_storage_limit_mb,
                features,
                is_active,
                sort_order
            FROM plans
            WHERE is_active = 1
            ORDER BY sort_order ASC, id ASC
        ');

        $plans = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($plans as &$plan) {
            $plan['id'] = (int) $plan['id'];
            $plan['price_inr'] = (float) $plan['price_inr'];
            $plan['price_paise'] = (int) $plan['price_paise'];
            $plan['max_agents'] = (int) $plan['max_agents'];
            $plan['monthly_messages_quota'] = (int) $plan['monthly_messages_quota'];
            $plan['max_team_members'] = (int) $plan['max_team_members'];
            $plan['kb_storage_limit_mb'] = (int) $plan['kb_storage_limit_mb'];
            $plan['is_active'] = (bool) $plan['is_active'];
            $plan['sort_order'] = (int) $plan['sort_order'];

            if (!empty($plan['features']) && is_string($plan['features'])) {
                $decoded = json_decode($plan['features'], true);
                $plan['features'] = is_array($decoded) ? $decoded : [];
            } else {
                $plan['features'] = [];
            }
        }

        return $plans;
    }

    /**
     * Get single plan by ID
     */
    public static function getPlanById(PDO $pdo, int $planId): ?array
    {
        $stmt = $pdo->prepare('
            SELECT *
            FROM plans
            WHERE id = :id AND is_active = 1
            LIMIT 1
        ');
        $stmt->execute([':id' => $planId]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$plan) {
            return null;
        }

        $plan['id'] = (int) $plan['id'];
        $plan['price_inr'] = (float) $plan['price_inr'];
        $plan['price_paise'] = (int) $plan['price_paise'];
        $plan['max_agents'] = (int) $plan['max_agents'];
        $plan['monthly_messages_quota'] = (int) $plan['monthly_messages_quota'];
        $plan['max_team_members'] = (int) $plan['max_team_members'];
        $plan['kb_storage_limit_mb'] = (int) $plan['kb_storage_limit_mb'];

        if (!empty($plan['features']) && is_string($plan['features'])) {
            $decoded = json_decode($plan['features'], true);
            $plan['features'] = is_array($decoded) ? $decoded : [];
        } else {
            $plan['features'] = [];
        }

        return $plan;
    }

    /**
     * Get or initialize current subscription for an organization
     */
    public static function getOrganizationSubscription(PDO $pdo, int $organizationId): array
    {
        $stmt = $pdo->prepare('
            SELECT
                os.id AS subscription_id,
                os.organization_id,
                os.plan_id,
                os.status,
                os.current_period_start,
                os.current_period_end,
                os.cancel_at_period_end,
                os.razorpay_subscription_id,
                os.created_at,
                os.updated_at,
                p.name AS plan_name,
                p.slug AS plan_slug,
                p.description AS plan_description,
                p.price_inr,
                p.price_paise,
                p.billing_interval,
                p.max_agents,
                p.monthly_messages_quota,
                p.max_team_members,
                p.kb_storage_limit_mb,
                p.features
            FROM organization_subscriptions os
            JOIN plans p ON p.id = os.plan_id
            WHERE os.organization_id = :org_id
            LIMIT 1
        ');
        $stmt->execute([':org_id' => $organizationId]);
        $sub = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$sub) {
            // Auto-assign Free plan for 1 year if not present
            $freePlanStmt = $pdo->query('SELECT id FROM plans WHERE slug = "free" LIMIT 1');
            $freePlanId = (int) $freePlanStmt->fetchColumn() ?: 1;

            $now = date('Y-m-d H:i:s');
            $periodEnd = date('Y-m-d H:i:s', strtotime('+1 year'));

            $insertStmt = $pdo->prepare('
                INSERT INTO organization_subscriptions (
                    organization_id, plan_id, status, current_period_start, current_period_end, cancel_at_period_end
                ) VALUES (
                    :org_id, :plan_id, "active", :period_start, :period_end, 0
                ) ON DUPLICATE KEY UPDATE updated_at = NOW()
            ');
            $insertStmt->execute([
                ':org_id' => $organizationId,
                ':plan_id' => $freePlanId,
                ':period_start' => $now,
                ':period_end' => $periodEnd
            ]);

            return self::getOrganizationSubscription($pdo, $organizationId);
        }

        $sub['subscription_id'] = (int) $sub['subscription_id'];
        $sub['organization_id'] = (int) $sub['organization_id'];
        $sub['plan_id'] = (int) $sub['plan_id'];
        $sub['price_inr'] = (float) $sub['price_inr'];
        $sub['price_paise'] = (int) $sub['price_paise'];
        $sub['max_agents'] = (int) $sub['max_agents'];
        $sub['monthly_messages_quota'] = (int) $sub['monthly_messages_quota'];
        $sub['max_team_members'] = (int) $sub['max_team_members'];
        $sub['kb_storage_limit_mb'] = (int) $sub['kb_storage_limit_mb'];
        $sub['cancel_at_period_end'] = (bool) $sub['cancel_at_period_end'];

        if (!empty($sub['features']) && is_string($sub['features'])) {
            $decoded = json_decode($sub['features'], true);
            $sub['features'] = is_array($decoded) ? $decoded : [];
        } else {
            $sub['features'] = [];
        }

        // Check if subscription has expired and mark as past_due if end date is in the past
        if (strtotime($sub['current_period_end']) < time() && $sub['status'] === 'active' && $sub['price_paise'] > 0) {
            $sub['status'] = 'past_due';
        }

        return $sub;
    }

    /**
     * Calculate current real usage metrics for the organization
     */
    public static function calculateUsage(PDO $pdo, int $organizationId, ?string $periodStart = null, ?string $periodEnd = null): array
    {
        // 1. Active AI Agents
        $stmtAgents = $pdo->prepare('
            SELECT COUNT(*) AS active_agents
            FROM bots
            WHERE organization_id = :org_id AND status = "active"
        ');
        $stmtAgents->execute([':org_id' => $organizationId]);
        $activeAgents = (int) $stmtAgents->fetchColumn();

        // 2. Monthly AI Messages (within period or current calendar month)
        if (!$periodStart) {
            $periodStart = date('Y-m-01 00:00:00');
        }
        if (!$periodEnd) {
            $periodEnd = date('Y-m-t 23:59:59');
        }

        $stmtMsgs = $pdo->prepare('
            SELECT COUNT(m.id) AS message_count
            FROM messages m
            JOIN conversations c ON c.id = m.conversation_id
            JOIN bots b ON b.id = c.bot_id
            WHERE b.organization_id = :org_id
              AND m.created_at >= :start_time
              AND m.created_at <= :end_time
        ');
        $stmtMsgs->execute([
            ':org_id' => $organizationId,
            ':start_time' => $periodStart,
            ':end_time' => $periodEnd
        ]);
        $monthlyMessages = (int) $stmtMsgs->fetchColumn();

        // 3. Team Members / Seats
        $stmtMembers = $pdo->prepare('
            SELECT COUNT(*) AS team_members
            FROM organization_members
            WHERE organization_id = :org_id
        ');
        $stmtMembers->execute([':org_id' => $organizationId]);
        $teamMembers = (int) $stmtMembers->fetchColumn();

        // 4. Knowledge Base Storage (MB)
        $stmtDocs = $pdo->prepare('
            SELECT d.file_path
            FROM documents d
            JOIN bots b ON b.id = d.bot_id
            WHERE b.organization_id = :org_id
        ');
        $stmtDocs->execute([':org_id' => $organizationId]);
        $docPaths = $stmtDocs->fetchAll(PDO::FETCH_COLUMN);

        $totalBytes = 0;
        foreach ($docPaths as $p) {
            if (!empty($p) && file_exists($p)) {
                $totalBytes += (int) filesize($p);
            }
        }
        $kbStorageMb = round($totalBytes / (1024 * 1024), 2);

        return [
            'active_agents' => $activeAgents,
            'monthly_messages' => $monthlyMessages,
            'team_members' => $teamMembers,
            'kb_storage_mb' => $kbStorageMb,
            'period_start' => $periodStart,
            'period_end' => $periodEnd
        ];
    }

    /**
     * Get complete billing overview (subscription, usage vs limits, plans, gateway config)
     */
    public static function getOverview(PDO $pdo, int $organizationId): array
    {
        $subscription = self::getOrganizationSubscription($pdo, $organizationId);
        $usage = self::calculateUsage(
            $pdo,
            $organizationId,
            $subscription['current_period_start'] ?? null,
            $subscription['current_period_end'] ?? null
        );
        $plans = self::getPlans($pdo);
        $gatewayConfig = BillingConfig::getPublicConfig();

        // Calculate Quota Percentages and Warnings
        $quotas = [
            'agents' => [
                'used' => $usage['active_agents'],
                'limit' => $subscription['max_agents'],
                'is_unlimited' => $subscription['max_agents'] === -1,
                'percentage' => $subscription['max_agents'] === -1 ? 0 : min(100, round(($usage['active_agents'] / max(1, $subscription['max_agents'])) * 100, 1)),
                'is_exceeded' => $subscription['max_agents'] !== -1 && $usage['active_agents'] >= $subscription['max_agents']
            ],
            'messages' => [
                'used' => $usage['monthly_messages'],
                'limit' => $subscription['monthly_messages_quota'],
                'is_unlimited' => $subscription['monthly_messages_quota'] === -1,
                'percentage' => $subscription['monthly_messages_quota'] === -1 ? 0 : min(100, round(($usage['monthly_messages'] / max(1, $subscription['monthly_messages_quota'])) * 100, 1)),
                'is_exceeded' => $subscription['monthly_messages_quota'] !== -1 && $usage['monthly_messages'] >= $subscription['monthly_messages_quota']
            ],
            'team' => [
                'used' => $usage['team_members'],
                'limit' => $subscription['max_team_members'],
                'is_unlimited' => $subscription['max_team_members'] === -1,
                'percentage' => $subscription['max_team_members'] === -1 ? 0 : min(100, round(($usage['team_members'] / max(1, $subscription['max_team_members'])) * 100, 1)),
                'is_exceeded' => $subscription['max_team_members'] !== -1 && $usage['team_members'] >= $subscription['max_team_members']
            ],
            'storage' => [
                'used' => $usage['kb_storage_mb'],
                'limit' => $subscription['kb_storage_limit_mb'],
                'is_unlimited' => $subscription['kb_storage_limit_mb'] === -1,
                'percentage' => $subscription['kb_storage_limit_mb'] === -1 ? 0 : min(100, round(($usage['kb_storage_mb'] / max(1, $subscription['kb_storage_limit_mb'])) * 100, 1)),
                'is_exceeded' => $subscription['kb_storage_limit_mb'] !== -1 && $usage['kb_storage_mb'] >= $subscription['kb_storage_limit_mb']
            ]
        ];

        return [
            'subscription' => $subscription,
            'usage' => $usage,
            'quotas' => $quotas,
            'plans' => $plans,
            'gateway' => $gatewayConfig
        ];
    }

    /**
     * Create checkout order for plan upgrade
     */
    public static function createCheckoutOrder(
        PDO $pdo,
        int $organizationId,
        int $userId,
        int $planId,
        string $interval = 'monthly'
    ): array {
        $plan = self::getPlanById($pdo, $planId);
        if (!$plan) {
            throw new RuntimeException('Selected plan does not exist or is inactive.');
        }

        // Free plan switch: handle directly without Razorpay
        if ($plan['price_paise'] === 0 || $plan['slug'] === 'free') {
            return self::switchToFreePlan($pdo, $organizationId, $userId, $plan);
        }

        // Paid plan check: verify gateway is configured
        if (!BillingConfig::isConfigured()) {
            throw new RuntimeException('Payment Gateway is not configured. Please contact the administrator to provide Razorpay API credentials.');
        }

        $interval = in_array(strtolower($interval), ['monthly', 'yearly'], true) ? strtolower($interval) : 'monthly';
        $amountPaise = $interval === 'yearly'
            ? ($plan['price_paise'] * 10) // 2 months discount on yearly
            : $plan['price_paise'];

        $currency = BillingConfig::getCurrency();
        $receipt = 'rcpt_org' . $organizationId . '_p' . $planId . '_' . time();

        // 1. Create local pending payment record
        $stmtPayment = $pdo->prepare('
            INSERT INTO billing_payments (
                organization_id, plan_id, user_id, amount_paise, currency, status, billing_interval
            ) VALUES (
                :org_id, :plan_id, :user_id, :amount, :currency, "created", :interval
            )
        ');
        $stmtPayment->execute([
            ':org_id' => $organizationId,
            ':plan_id' => $planId,
            ':user_id' => $userId,
            ':amount' => $amountPaise,
            ':currency' => $currency,
            ':interval' => $interval
        ]);
        $localPaymentId = (int) $pdo->lastInsertId();

        // 2. Call Razorpay API to create official order
        try {
            $client = new RazorpayClient();
            $rzpOrder = $client->createOrder([
                'amount' => $amountPaise,
                'currency' => $currency,
                'receipt' => $receipt,
                'notes' => [
                    'organization_id' => (string) $organizationId,
                    'plan_id' => (string) $planId,
                    'plan_slug' => $plan['slug'],
                    'user_id' => (string) $userId,
                    'local_payment_id' => (string) $localPaymentId,
                    'interval' => $interval
                ]
            ]);

            $rzpOrderId = $rzpOrder['id'];

            // 3. Update local payment with Razorpay order ID
            $stmtUpdate = $pdo->prepare('
                UPDATE billing_payments
                SET razorpay_order_id = :order_id
                WHERE id = :id
            ');
            $stmtUpdate->execute([
                ':order_id' => $rzpOrderId,
                ':id' => $localPaymentId
            ]);

            // Fetch user info for checkout prefill
            $userStmt = $pdo->prepare('SELECT name, email FROM users WHERE id = :id LIMIT 1');
            $userStmt->execute([':id' => $userId]);
            $userData = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];

            return [
                'success' => true,
                'is_free' => false,
                'order_id' => $rzpOrderId,
                'local_payment_id' => $localPaymentId,
                'amount_paise' => $amountPaise,
                'amount_inr' => round($amountPaise / 100, 2),
                'currency' => $currency,
                'key_id' => BillingConfig::getKeyId(),
                'plan_id' => $planId,
                'plan_name' => $plan['name'],
                'interval' => $interval,
                'prefill' => [
                    'name' => $userData['name'] ?? '',
                    'email' => $userData['email'] ?? ''
                ]
            ];
        } catch (Throwable $e) {
            // Update local payment record to failed
            $stmtFail = $pdo->prepare('
                UPDATE billing_payments
                SET status = "failed", error_code = "ORDER_CREATION_FAILED", error_description = :err
                WHERE id = :id
            ');
            $stmtFail->execute([
                ':err' => mb_substr($e->getMessage(), 0, 500),
                ':id' => $localPaymentId
            ]);

            throw new RuntimeException('Failed to create Razorpay payment order: ' . $e->getMessage());
        }
    }

    /**
     * Switch organization to Free plan directly without payment gateway
     */
    private static function switchToFreePlan(PDO $pdo, int $organizationId, int $userId, array $freePlan): array
    {
        $pdo->beginTransaction();
        try {
            $now = date('Y-m-d H:i:s');
            $periodEnd = date('Y-m-d H:i:s', strtotime('+1 year'));

            $stmt = $pdo->prepare('
                INSERT INTO organization_subscriptions (
                    organization_id, plan_id, status, current_period_start, current_period_end, cancel_at_period_end
                ) VALUES (
                    :org_id, :plan_id, "active", :p_start, :p_end, 0
                ) ON DUPLICATE KEY UPDATE
                    plan_id = VALUES(plan_id),
                    status = "active",
                    current_period_start = VALUES(current_period_start),
                    current_period_end = VALUES(current_period_end),
                    cancel_at_period_end = 0,
                    updated_at = NOW()
            ');
            $stmt->execute([
                ':org_id' => $organizationId,
                ':plan_id' => $freePlan['id'],
                ':p_start' => $now,
                ':p_end' => $periodEnd
            ]);

            self::logAudit($pdo, $organizationId, $userId, 'billing.plan_switched_free', 'plans', (int)$freePlan['id'], [
                'plan_name' => $freePlan['name'],
                'plan_slug' => $freePlan['slug']
            ]);

            $pdo->commit();

            // Reconcile active agents so active count conforms to Free plan limits
            SubscriptionEntitlementService::reconcileActiveAgents($pdo, $organizationId);

            // Email receipt dispatched safely after commit (failures must never roll back payment)
            try {
                $userStmt = $pdo->prepare('SELECT name, email FROM users WHERE id = :id LIMIT 1');
                $userStmt->execute([':id' => $userId]);
                $userData = $userStmt->fetch(PDO::FETCH_ASSOC);
                if ($userData && !empty($userData['email'])) {
                    MailService::sendBillingInvoice(
                        $userData['email'],
                        $userData['name'] ?? 'Customer',
                        $invoiceNumber,
                        $payment['plan_name'],
                        $amountInr,
                        $payment['currency'] ?? 'INR'
                    );
                }
            } catch (Throwable $mailEx) {
                // Email failure silently absorbed; payment remains successfully activated
            }

            return [
                'success' => true,
                'is_free' => true,
                'message' => 'Switched to Free plan successfully.',
                'plan' => $freePlan
            ];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw new RuntimeException('Failed to switch to Free plan: ' . $e->getMessage());
        }
    }

    /**
     * Authoritatively verify checkout signature and activate subscription
     */
    public static function verifyAndActivatePayment(
        PDO $pdo,
        int $organizationId,
        int $userId,
        string $razorpayOrderId,
        string $razorpayPaymentId,
        string $razorpaySignature
    ): array {
        if (empty($razorpayOrderId) || empty($razorpayPaymentId) || empty($razorpaySignature)) {
            throw new RuntimeException('Missing required checkout verification parameters.');
        }

        // 1. Locate local payment record by organization and Razorpay order ID
        $stmt = $pdo->prepare('
            SELECT
                p.id AS payment_id,
                p.organization_id,
                p.plan_id,
                p.amount_paise,
                p.currency,
                p.status,
                p.billing_interval,
                pl.name AS plan_name,
                pl.slug AS plan_slug
            FROM billing_payments p
            JOIN plans pl ON pl.id = p.plan_id
            WHERE p.organization_id = :org_id AND p.razorpay_order_id = :order_id
            LIMIT 1
        ');
        $stmt->execute([
            ':org_id' => $organizationId,
            ':order_id' => $razorpayOrderId
        ]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$payment) {
            throw new RuntimeException('Payment order not found for this organization.');
        }

        // Idempotency check: if already captured, return success without duplicate activation
        if ($payment['status'] === 'captured') {
            $existingInvoice = self::getInvoiceByPaymentId($pdo, (int) $payment['payment_id']);
            return [
                'success' => true,
                'already_verified' => true,
                'message' => 'Payment already verified and subscription is active.',
                'payment_id' => $payment['payment_id'],
                'invoice' => $existingInvoice
            ];
        }

        // 2. Authoritatively verify HMAC SHA-256 Signature
        $client = new RazorpayClient();
        $isValidSignature = $client->verifyCheckoutSignature(
            $razorpayOrderId,
            $razorpayPaymentId,
            $razorpaySignature
        );

        if (!$isValidSignature) {
            // Update local payment record to failed
            $stmtFail = $pdo->prepare('
                UPDATE billing_payments
                SET status = "failed",
                    razorpay_payment_id = :payment_id,
                    razorpay_signature = :signature,
                    error_code = "BAD_SIGNATURE",
                    error_description = "HMAC SHA256 checkout signature mismatch"
                WHERE id = :id
            ');
            $stmtFail->execute([
                ':payment_id' => $razorpayPaymentId,
                ':signature' => $razorpaySignature,
                ':id' => $payment['payment_id']
            ]);

            self::logAudit($pdo, $organizationId, $userId, 'billing.payment_signature_failed', 'billing_payments', (int)$payment['payment_id'], [
                'order_id' => $razorpayOrderId,
                'payment_id' => $razorpayPaymentId
            ]);

            throw new RuntimeException('Invalid payment signature. Payment cannot be verified.');
        }

        // 3. Signature is valid — Execute activation in a transaction
        $pdo->beginTransaction();
        try {
            $now = date('Y-m-d H:i:s');
            $periodInterval = ($payment['billing_interval'] === 'yearly') ? '+1 year' : '+1 month';
            $periodEnd = date('Y-m-d H:i:s', strtotime($periodInterval));

            // a. Mark payment as captured
            $stmtCap = $pdo->prepare('
                UPDATE billing_payments
                SET status = "captured",
                    razorpay_payment_id = :payment_id,
                    razorpay_signature = :signature,
                    verified_at = NOW(),
                    error_code = NULL,
                    error_description = NULL
                WHERE id = :id
            ');
            $stmtCap->execute([
                ':payment_id' => $razorpayPaymentId,
                ':signature' => $razorpaySignature,
                ':id' => $payment['payment_id']
            ]);

            // b. Upsert active subscription
            $stmtSub = $pdo->prepare('
                INSERT INTO organization_subscriptions (
                    organization_id, plan_id, status, current_period_start, current_period_end, cancel_at_period_end
                ) VALUES (
                    :org_id, :plan_id, "active", :p_start, :p_end, 0
                ) ON DUPLICATE KEY UPDATE
                    plan_id = VALUES(plan_id),
                    status = "active",
                    current_period_start = VALUES(current_period_start),
                    current_period_end = VALUES(current_period_end),
                    cancel_at_period_end = 0,
                    updated_at = NOW()
            ');
            $stmtSub->execute([
                ':org_id' => $organizationId,
                ':plan_id' => $payment['plan_id'],
                ':p_start' => $now,
                ':p_end' => $periodEnd
            ]);

            // c. Generate Invoice record
            $amountInr = round((int)$payment['amount_paise'] / 100, 2);
            $taxInr = round($amountInr * 0.18, 2); // 18% GST calculation
            $invoiceNumber = 'INV-' . date('Ym') . '-' . strtoupper(bin2hex(random_bytes(3)));

            $stmtInv = $pdo->prepare('
                INSERT INTO billing_invoices (
                    organization_id, payment_id, invoice_number, plan_name,
                    amount_inr, tax_inr, total_inr, currency, status,
                    billing_period_start, billing_period_end
                ) VALUES (
                    :org_id, :payment_id, :inv_num, :plan_name,
                    :amt, :tax, :tot, :curr, "paid",
                    :p_start, :p_end
                )
            ');
            $stmtInv->execute([
                ':org_id' => $organizationId,
                ':payment_id' => $payment['payment_id'],
                ':inv_num' => $invoiceNumber,
                ':plan_name' => $payment['plan_name'] . ' (' . ucfirst($payment['billing_interval']) . ')',
                ':amt' => $amountInr,
                ':tax' => $taxInr,
                ':tot' => $amountInr,
                ':curr' => $payment['currency'] ?? 'INR',
                ':p_start' => $now,
                ':p_end' => $periodEnd
            ]);
            $invoiceId = (int) $pdo->lastInsertId();

            // d. Audit log
            self::logAudit($pdo, $organizationId, $userId, 'billing.subscription_upgraded', 'organization_subscriptions', (int)$payment['plan_id'], [
                'plan_name' => $payment['plan_name'],
                'amount_inr' => $amountInr,
                'razorpay_payment_id' => $razorpayPaymentId,
                'invoice_number' => $invoiceNumber
            ]);

            $pdo->commit();

            // Reconcile active agents so active count conforms to Free plan limits
            SubscriptionEntitlementService::reconcileActiveAgents($pdo, $organizationId);

            // Email receipt dispatched safely after commit (failures must never roll back payment)
            try {
                $userStmt = $pdo->prepare('SELECT name, email FROM users WHERE id = :id LIMIT 1');
                $userStmt->execute([':id' => $userId]);
                $userData = $userStmt->fetch(PDO::FETCH_ASSOC);
                if ($userData && !empty($userData['email'])) {
                    MailService::sendBillingInvoice(
                        $userData['email'],
                        $userData['name'] ?? 'Customer',
                        $invoiceNumber,
                        $payment['plan_name'],
                        $amountInr,
                        $payment['currency'] ?? 'INR'
                    );
                }
            } catch (Throwable $mailEx) {
                // Email failure silently absorbed; payment remains successfully activated
            }

            return [
                'success' => true,
                'message' => 'Payment verified successfully. Subscription is now active.',
                'plan_name' => $payment['plan_name'],
                'invoice_number' => $invoiceNumber,
                'current_period_end' => $periodEnd
            ];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw new RuntimeException('Failed to activate subscription after payment verification: ' . $e->getMessage());
        }
    }

    /**
     * Process incoming Razorpay webhook with signature verification and replay prevention
     */
    public static function processWebhook(PDO $pdo, string $rawBody, string $signatureHeader): array
    {
        $webhookSecret = BillingConfig::getWebhookSecret();
        if (empty($webhookSecret)) {
            return [
                'status' => 400,
                'success' => false,
                'message' => 'Webhook secret not configured in server environment.'
            ];
        }

        // 1. Verify HMAC SHA-256 Webhook Signature
        if (!RazorpayClient::verifyWebhookSignature($rawBody, $signatureHeader, $webhookSecret)) {
            return [
                'status' => 401,
                'success' => false,
                'message' => 'Invalid webhook signature.'
            ];
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || empty($payload['event'])) {
            return [
                'status' => 400,
                'success' => false,
                'message' => 'Invalid webhook payload structure.'
            ];
        }

        $eventType = (string) $payload['event'];
        $eventId = (string) ($payload['event_id'] ?? ($payload['id'] ?? md5($rawBody)));

        // 2. Check Idempotency / Duplicate Webhook Log
        $stmtCheck = $pdo->prepare('SELECT id, status FROM billing_webhook_logs WHERE event_id = :event_id LIMIT 1');
        $stmtCheck->execute([':event_id' => $eventId]);
        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            return [
                'status' => 200,
                'success' => true,
                'message' => 'Webhook already received and processed (idempotent duplicate).'
            ];
        }

        // 3. Process supported events
        $outcomeStatus = 'processed';
        $errorMessage = null;

        try {
            switch ($eventType) {
                case 'payment.captured':
                case 'order.paid':
                    self::handleWebhookPaymentCaptured($pdo, $payload);
                    break;

                case 'payment.failed':
                    self::handleWebhookPaymentFailed($pdo, $payload);
                    break;

                case 'subscription.charged':
                case 'subscription.cancelled':
                case 'subscription.halted':
                    self::handleWebhookSubscriptionEvent($pdo, $eventType, $payload);
                    break;

                default:
                    // Supported ignore for unhandled provider event types
                    $outcomeStatus = 'ignored';
                    break;
            }
        } catch (Throwable $e) {
            $outcomeStatus = 'failed';
            $errorMessage = $e->getMessage();
            error_log('Razorpay webhook processing error: ' . $e->getMessage());
        }

        // 4. Log event in billing_webhook_logs
        $stmtLog = $pdo->prepare('
            INSERT INTO billing_webhook_logs (
                event_id, event_type, payload, signature, status, error_message
            ) VALUES (
                :event_id, :event_type, :payload, :sig, :status, :err
            )
        ');
        $stmtLog->execute([
            ':event_id' => $eventId,
            ':event_type' => $eventType,
            ':payload' => $rawBody,
            ':sig' => $signatureHeader,
            ':status' => $outcomeStatus,
            ':err' => $errorMessage
        ]);

        return [
            'status' => 200,
            'success' => $outcomeStatus !== 'failed',
            'message' => 'Webhook received: ' . $outcomeStatus
        ];
    }

    /**
     * Handle payment.captured webhook
     */
    private static function handleWebhookPaymentCaptured(PDO $pdo, array $payload): void
    {
        $paymentEntity = $payload['payload']['payment']['entity'] ?? [];
        $orderId = $paymentEntity['order_id'] ?? ($payload['payload']['order']['entity']['id'] ?? null);
        $paymentId = $paymentEntity['id'] ?? null;

        if (!$orderId || !$paymentId) {
            return;
        }

        // Find payment record
        $stmt = $pdo->prepare('
            SELECT id, organization_id, user_id, plan_id, status, billing_interval
            FROM billing_payments
            WHERE razorpay_order_id = :order_id
            LIMIT 1
        ');
        $stmt->execute([':order_id' => $orderId]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$payment) {
            return;
        }

        if ($payment['status'] === 'captured') {
            return; // Already captured
        }

        // Activate payment and subscription
        $fakeSig = 'webhook_verified_' . hash('sha256', $orderId . '|' . $paymentId);
        self::verifyAndActivatePayment(
            $pdo,
            (int) $payment['organization_id'],
            (int) ($payment['user_id'] ?? 1),
            $orderId,
            $paymentId,
            $fakeSig
        );
    }

    /**
     * Handle payment.failed webhook
     */
    private static function handleWebhookPaymentFailed(PDO $pdo, array $payload): void
    {
        $paymentEntity = $payload['payload']['payment']['entity'] ?? [];
        $orderId = $paymentEntity['order_id'] ?? null;
        $paymentId = $paymentEntity['id'] ?? null;
        $errorCode = $paymentEntity['error_code'] ?? 'PAYMENT_FAILED';
        $errorDesc = $paymentEntity['error_description'] ?? 'Payment failed on Razorpay checkout.';

        if (!$orderId) {
            return;
        }

        $stmt = $pdo->prepare('
            UPDATE billing_payments
            SET status = "failed",
                razorpay_payment_id = :payment_id,
                error_code = :err_code,
                error_description = :err_desc
            WHERE razorpay_order_id = :order_id AND status != "captured"
        ');
        $stmt->execute([
            ':payment_id' => $paymentId,
            ':err_code' => $errorCode,
            ':err_desc' => $errorDesc,
            ':order_id' => $orderId
        ]);
    }

    /**
     * Handle recurring subscription webhooks if configured
     */
    private static function handleWebhookSubscriptionEvent(PDO $pdo, string $eventType, array $payload): void
    {
        $subEntity = $payload['payload']['subscription']['entity'] ?? [];
        $rzpSubId = $subEntity['id'] ?? null;

        if (!$rzpSubId) {
            return;
        }

        if ($eventType === 'subscription.cancelled') {
            $stmt = $pdo->prepare('
                UPDATE organization_subscriptions
                SET status = "canceled", cancel_at_period_end = 1
                WHERE razorpay_subscription_id = :sub_id
            ');
            $stmt->execute([':sub_id' => $rzpSubId]);
        } elseif ($eventType === 'subscription.halted') {
            $stmt = $pdo->prepare('
                UPDATE organization_subscriptions
                SET status = "past_due"
                WHERE razorpay_subscription_id = :sub_id
            ');
            $stmt->execute([':sub_id' => $rzpSubId]);
        }
    }

    /**
     * Cancel subscription at end of billing period
     */
    public static function cancelSubscription(PDO $pdo, int $organizationId, int $userId): array
    {
        $stmt = $pdo->prepare('
            UPDATE organization_subscriptions
            SET cancel_at_period_end = 1
            WHERE organization_id = :org_id
        ');
        $stmt->execute([':org_id' => $organizationId]);

        self::logAudit($pdo, $organizationId, $userId, 'billing.subscription_cancel_requested', 'organization_subscriptions', $organizationId);

        return [
            'success' => true,
            'message' => 'Your subscription has been scheduled to cancel at the end of the current billing period.'
        ];
    }

    /**
     * Reactivate subscription
     */
    public static function reactivateSubscription(PDO $pdo, int $organizationId, int $userId): array
    {
        $stmt = $pdo->prepare('
            UPDATE organization_subscriptions
            SET cancel_at_period_end = 0
            WHERE organization_id = :org_id
        ');
        $stmt->execute([':org_id' => $organizationId]);

        self::logAudit($pdo, $organizationId, $userId, 'billing.subscription_reactivated', 'organization_subscriptions', $organizationId);

        return [
            'success' => true,
            'message' => 'Subscription renewal has been restored.'
        ];
    }

    /**
     * Get payment and invoice history for organization
     */
    public static function getPaymentHistory(PDO $pdo, int $organizationId): array
    {
        $stmt = $pdo->prepare('
            SELECT
                p.id AS payment_id,
                p.razorpay_order_id,
                p.razorpay_payment_id,
                p.amount_paise,
                p.currency,
                p.status AS payment_status,
                p.billing_interval,
                p.error_description,
                p.verified_at,
                p.created_at,
                pl.name AS plan_name,
                i.id AS invoice_id,
                i.invoice_number,
                i.amount_inr,
                i.tax_inr,
                i.total_inr,
                i.status AS invoice_status,
                i.billing_period_start,
                i.billing_period_end
            FROM billing_payments p
            JOIN plans pl ON pl.id = p.plan_id
            LEFT JOIN billing_invoices i ON i.payment_id = p.id
            WHERE p.organization_id = :org_id
            ORDER BY p.created_at DESC
            LIMIT 50
        ');
        $stmt->execute([':org_id' => $organizationId]);
        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($history as &$row) {
            $row['payment_id'] = (int) $row['payment_id'];
            $row['amount_inr'] = round((int)$row['amount_paise'] / 100, 2);
            $row['invoice_id'] = $row['invoice_id'] ? (int) $row['invoice_id'] : null;
        }

        return $history;
    }

    /**
     * Get single invoice record by payment ID
     */
    public static function getInvoiceByPaymentId(PDO $pdo, int $paymentId): ?array
    {
        $stmt = $pdo->prepare('
            SELECT *
            FROM billing_invoices
            WHERE payment_id = :payment_id
            LIMIT 1
        ');
        $stmt->execute([':payment_id' => $paymentId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);

        return $inv ?: null;
    }

    /**
     * Get invoice details by invoice ID with organization validation
     */
    public static function getInvoiceDetails(PDO $pdo, int $organizationId, int $invoiceId): ?array
    {
        $stmt = $pdo->prepare('
            SELECT
                i.*,
                o.name AS organization_name,
                o.slug AS organization_slug,
                p.razorpay_order_id,
                p.razorpay_payment_id,
                p.billing_interval
            FROM billing_invoices i
            JOIN organizations o ON o.id = i.organization_id
            LEFT JOIN billing_payments p ON p.id = i.payment_id
            WHERE i.id = :id AND i.organization_id = :org_id
            LIMIT 1
        ');
        $stmt->execute([':id' => $invoiceId, ':org_id' => $organizationId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$invoice) {
            return null;
        }

        $invoice['id'] = (int) $invoice['id'];
        $invoice['organization_id'] = (int) $invoice['organization_id'];
        $invoice['amount_inr'] = (float) $invoice['amount_inr'];
        $invoice['tax_inr'] = (float) $invoice['tax_inr'];
        $invoice['total_inr'] = (float) $invoice['total_inr'];

        return $invoice;
    }

    /**
     * Helper to write structured audit log entries
     */
    private static function logAudit(
        PDO $pdo,
        int $organizationId,
        int $userId,
        string $action,
        ?string $resourceType = null,
        ?int $resourceId = null,
        ?array $metadata = null
    ): void {
        try {
            $stmt = $pdo->prepare('
                INSERT INTO audit_logs (
                    organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, user_agent
                ) VALUES (
                    :org_id, :user_id, :action, :res_type, :res_id, :meta, :ip, :ua
                )
            ');
            $stmt->execute([
                ':org_id' => $organizationId,
                ':user_id' => $userId > 0 ? $userId : null,
                ':action' => $action,
                ':res_type' => $resourceType,
                ':res_id' => $resourceId,
                ':meta' => $metadata ? json_encode($metadata) : null,
                ':ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                ':ua' => $_SERVER['HTTP_USER_AGENT'] ?? 'CLI/System'
            ]);
        } catch (Throwable $e) {
            error_log('Failed to write audit log: ' . $e->getMessage());
        }
    }
}
