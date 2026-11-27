<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Services\MailService;
use DateTime;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

class BillingService
{
    private static ?bool $hasSnapshotColumns = null;

    /**
     * Determine if Migration 037 snapshot columns exist on billing_payments
     */
    public static function hasSnapshotColumns(PDO $pdo): bool
    {
        if (self::$hasSnapshotColumns !== null) {
            return self::$hasSnapshotColumns;
        }
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM billing_payments LIKE 'financial_snapshot_version'");
            self::$hasSnapshotColumns = (bool) $stmt->fetch();
        } catch (Throwable $e) {
            self::$hasSnapshotColumns = false;
        }
        return self::$hasSnapshotColumns;
    }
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
                yearly_price_inr,
                price_paise,
                yearly_price_paise,
                billing_interval,
                trial_days,
                trial_eligible,
                max_agents,
                monthly_messages_quota,
                max_team_members,
                kb_storage_limit_mb,
                features,
                allow_widget_customization,
                allow_lead_capture,
                allow_human_handover,
                allow_support_tickets,
                allow_chat_translation,
                allow_advanced_analytics,
                gst_rate_percent,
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
            $plan['yearly_price_inr'] = (float) ($plan['yearly_price_inr'] ?? 0.0);
            $plan['price_paise'] = (int) $plan['price_paise'];
            $plan['yearly_price_paise'] = (int) ($plan['yearly_price_paise'] ?? 0);
            $plan['trial_days'] = (int) ($plan['trial_days'] ?? 0);
            $plan['trial_eligible'] = (bool) ($plan['trial_eligible'] ?? false);
            $plan['max_agents'] = (int) $plan['max_agents'];
            $plan['monthly_messages_quota'] = (int) $plan['monthly_messages_quota'];
            $plan['max_team_members'] = (int) $plan['max_team_members'];
            $plan['kb_storage_limit_mb'] = (int) $plan['kb_storage_limit_mb'];
            $plan['allow_widget_customization'] = (bool) ($plan['allow_widget_customization'] ?? true);
            $plan['allow_lead_capture'] = (bool) ($plan['allow_lead_capture'] ?? true);
            $plan['allow_human_handover'] = (bool) ($plan['allow_human_handover'] ?? false);
            $plan['allow_support_tickets'] = (bool) ($plan['allow_support_tickets'] ?? false);
            $plan['allow_chat_translation'] = (bool) ($plan['allow_chat_translation'] ?? false);
            $plan['allow_advanced_analytics'] = (bool) ($plan['allow_advanced_analytics'] ?? false);
            $plan['gst_rate_percent'] = ($plan['gst_rate_percent'] !== null && is_numeric($plan['gst_rate_percent']))
                ? (float) $plan['gst_rate_percent']
                : null;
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
        $plan['yearly_price_inr'] = (float) ($plan['yearly_price_inr'] ?? 0.0);
        $plan['price_paise'] = (int) $plan['price_paise'];
        $plan['yearly_price_paise'] = (int) ($plan['yearly_price_paise'] ?? 0);
        $plan['trial_days'] = (int) ($plan['trial_days'] ?? 0);
        $plan['trial_eligible'] = (bool) ($plan['trial_eligible'] ?? false);
        $plan['max_agents'] = (int) $plan['max_agents'];
        $plan['monthly_messages_quota'] = (int) $plan['monthly_messages_quota'];
        $plan['max_team_members'] = (int) $plan['max_team_members'];
        $plan['kb_storage_limit_mb'] = (int) $plan['kb_storage_limit_mb'];
        $plan['allow_widget_customization'] = (bool) ($plan['allow_widget_customization'] ?? true);
        $plan['allow_lead_capture'] = (bool) ($plan['allow_lead_capture'] ?? true);
        $plan['allow_human_handover'] = (bool) ($plan['allow_human_handover'] ?? false);
        $plan['allow_support_tickets'] = (bool) ($plan['allow_support_tickets'] ?? false);
        $plan['allow_chat_translation'] = (bool) ($plan['allow_chat_translation'] ?? false);
        $plan['allow_advanced_analytics'] = (bool) ($plan['allow_advanced_analytics'] ?? false);
        $plan['gst_rate_percent'] = (isset($plan['gst_rate_percent']) && $plan['gst_rate_percent'] !== null && is_numeric($plan['gst_rate_percent']))
            ? (float) $plan['gst_rate_percent']
            : null;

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
                os.billing_cycle,
                os.status,
                os.current_period_start,
                os.current_period_end,
                os.trial_activated_at,
                os.trial_ends_at,
                os.suspended_at,
                os.suspension_reason,
                os.cancel_at_period_end,
                os.razorpay_subscription_id,
                os.created_at,
                os.updated_at,
                o.status AS organization_status,
                o.trial_used,
                o.trial_activated_at AS org_trial_activated_at,
                p.name AS plan_name,
                p.slug AS plan_slug,
                p.description AS plan_description,
                p.price_inr,
                p.yearly_price_inr,
                p.price_paise,
                p.yearly_price_paise,
                p.billing_interval,
                p.trial_days,
                p.trial_eligible,
                p.max_agents,
                p.monthly_messages_quota,
                p.max_team_members,
                p.kb_storage_limit_mb,
                p.features,
                p.allow_widget_customization,
                p.allow_lead_capture,
                p.allow_human_handover,
                p.allow_support_tickets,
                p.allow_chat_translation,
                p.allow_advanced_analytics
            FROM organization_subscriptions os
            JOIN plans p ON p.id = os.plan_id
            JOIN organizations o ON o.id = os.organization_id
            WHERE os.organization_id = :org_id
            LIMIT 1
        ');
        $stmt->execute([':org_id' => $organizationId]);
        $sub = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$sub) {
            // Check organization persistent trial history
            $orgStmt = $pdo->prepare('SELECT trial_used, trial_activated_at, created_at FROM organizations WHERE id = :org_id LIMIT 1');
            $orgStmt->execute([':org_id' => $organizationId]);
            $org = $orgStmt->fetch(PDO::FETCH_ASSOC);
            $trialUsed = $org ? ((bool) $org['trial_used'] || !empty($org['trial_activated_at'])) : false;

            return [
                'subscription_id' => null,
                'organization_id' => $organizationId,
                'plan_id' => 0,
                'plan_name' => null,
                'plan_slug' => null,
                'plan_description' => null,
                'price_inr' => 0.0,
                'monthly_price_inr' => 0.0,
                'yearly_price_inr' => 0.0,
                'price_paise' => 0,
                'yearly_price_paise' => 0,
                'billing_interval' => 'monthly',
                'billing_cycle' => 'monthly',
                'status' => 'no_plan',
                'trial_activated_at' => null,
                'trial_ends_at' => null,
                'trial_days' => 0,
                'trial_eligible' => !$trialUsed,
                'trial_used' => $trialUsed,
                'suspended_at' => null,
                'suspension_reason' => null,
                'current_period_start' => null,
                'current_period_end' => null,
                'cancel_at_period_end' => false,
                'is_trial' => false,
                'trial_hours_remaining' => 0.0,
                'organization_status' => 'active',
                'is_operational' => false,
                'max_agents' => 0,
                'monthly_messages_quota' => 0,
                'max_team_members' => 1,
                'kb_storage_limit_mb' => 0,
                'features' => [],
                'allow_widget_customization' => false,
                'allow_lead_capture' => false,
                'allow_human_handover' => false,
                'allow_support_tickets' => false,
                'allow_chat_translation' => false,
                'allow_advanced_analytics' => false,
            ];
        }

        // Automatic 72-hour trial expiration enforcement
        if ($sub['status'] === 'trialing' && !empty($sub['trial_ends_at']) && strtotime($sub['trial_ends_at']) <= time()) {
            $expireStmt = $pdo->prepare('
                UPDATE organization_subscriptions
                SET status = "expired", suspended_at = NOW(), suspension_reason = "trial_expired", updated_at = NOW()
                WHERE id = :sub_id AND status = "trialing"
            ');
            $expireStmt->execute([':sub_id' => $sub['subscription_id']]);

            // Auto-pause active/processing bots for this organization
            $pauseStmt = $pdo->prepare('
                UPDATE bots
                SET status = "paused", updated_at = NOW()
                WHERE organization_id = :org_id AND status IN ("active", "processing")
            ');
            $pauseStmt->execute([':org_id' => $sub['organization_id']]);

            $sub['status'] = 'expired';
            $sub['suspended_at'] = date('Y-m-d H:i:s');
            $sub['suspension_reason'] = 'trial_expired';
        }

        // Automatic period-end expiry processing after cancellation (status='canceled' or cancel_at_period_end=1)
        if (
            ($sub['organization_status'] ?? 'active') === 'active'
            && !empty($sub['current_period_end'])
            && strtotime((string) $sub['current_period_end']) <= time()
            && ($sub['status'] === 'canceled' || ($sub['status'] === 'active' && !empty($sub['cancel_at_period_end'])))
        ) {
            $expireCancelStmt = $pdo->prepare('
                UPDATE organization_subscriptions
                SET status = "expired",
                    suspended_at = COALESCE(suspended_at, NOW()),
                    suspension_reason = COALESCE(NULLIF(suspension_reason, ""), "period_ended_after_cancel"),
                    updated_at = NOW()
                WHERE id = :sub_id AND status IN ("canceled", "active")
            ');
            $expireCancelStmt->execute([':sub_id' => $sub['subscription_id']]);

            $pauseCancelStmt = $pdo->prepare('
                UPDATE bots
                SET status = "paused", updated_at = NOW()
                WHERE organization_id = :org_id AND status IN ("active", "processing")
            ');
            $pauseCancelStmt->execute([':org_id' => $sub['organization_id']]);

            $sub['status'] = 'expired';
            if (empty($sub['suspended_at'])) {
                $sub['suspended_at'] = date('Y-m-d H:i:s');
            }
            if (empty($sub['suspension_reason'])) {
                $sub['suspension_reason'] = 'period_ended_after_cancel';
            }
        }

        $sub['subscription_id'] = (int) $sub['subscription_id'];
        $sub['organization_id'] = (int) $sub['organization_id'];
        $sub['plan_id'] = (int) $sub['plan_id'];
        $sub['price_inr'] = (float) $sub['price_inr'];
        $sub['yearly_price_inr'] = (float) ($sub['yearly_price_inr'] ?? 0.0);
        $sub['price_paise'] = (int) $sub['price_paise'];
        $sub['yearly_price_paise'] = (int) ($sub['yearly_price_paise'] ?? 0);
        $sub['trial_days'] = (int) ($sub['trial_days'] ?? 0);
        $trialUsed = (bool) ($sub['trial_used'] ?? false)
            || !empty($sub['org_trial_activated_at'])
            || !empty($sub['trial_activated_at'])
            || !empty($sub['trial_ends_at'])
            || (($sub['plan_slug'] ?? '') === 'free' && in_array(strtolower((string) ($sub['status'] ?? '')), ['trialing', 'expired', 'canceled', 'suspended'], true));
        $sub['trial_used'] = $trialUsed;
        $hasActivePaidSub = (int) ($sub['price_paise'] ?? 0) > 0 && (
            $sub['status'] === 'active'
            || ($sub['status'] === 'canceled' && !empty($sub['cancel_at_period_end']) && !empty($sub['current_period_end']) && strtotime((string) $sub['current_period_end']) > time())
        );
        $sub['trial_eligible'] = !$trialUsed && $sub['status'] !== 'trialing' && !$hasActivePaidSub;
        $sub['max_agents'] = (int) $sub['max_agents'];
        $sub['monthly_messages_quota'] = (int) $sub['monthly_messages_quota'];
        $sub['max_team_members'] = (int) $sub['max_team_members'];
        $sub['kb_storage_limit_mb'] = (int) $sub['kb_storage_limit_mb'];
        $sub['allow_widget_customization'] = (bool) ($sub['allow_widget_customization'] ?? true);
        $sub['allow_lead_capture'] = (bool) ($sub['allow_lead_capture'] ?? true);
        $sub['allow_human_handover'] = (bool) ($sub['allow_human_handover'] ?? false);
        $sub['allow_support_tickets'] = (bool) ($sub['allow_support_tickets'] ?? false);
        $sub['allow_chat_translation'] = (bool) ($sub['allow_chat_translation'] ?? false);
        $sub['allow_advanced_analytics'] = (bool) ($sub['allow_advanced_analytics'] ?? false);
        $sub['cancel_at_period_end'] = (bool) $sub['cancel_at_period_end'];

        $isTrial = ($sub['status'] === 'trialing');
        $trialHoursRemaining = 0.0;
        if (!empty($sub['trial_ends_at'])) {
            $remainingSeconds = strtotime($sub['trial_ends_at']) - time();
            $trialHoursRemaining = max(0.0, round($remainingSeconds / 3600, 1));
        }
        $sub['is_trial'] = $isTrial;
        $sub['trial_hours_remaining'] = $trialHoursRemaining;

        if (!empty($sub['features']) && is_string($sub['features'])) {
            $decoded = json_decode($sub['features'], true);
            $sub['features'] = is_array($decoded) ? $decoded : [];
        } else {
            $sub['features'] = [];
        }

        // Check if subscription has expired and mark as past_due if end date is in the past
        if (!empty($sub['current_period_end']) && strtotime((string) $sub['current_period_end']) < time() && $sub['status'] === 'active' && $sub['price_paise'] > 0) {
            $sub['status'] = 'past_due';
        }

        $sub['is_operational'] = SubscriptionEntitlementService::isSubscriptionOperational($sub);

        return $sub;
    }

    /**
     * Authoritatively determine the pricing CTA button state for a plan and billing cycle.
     */
    public static function computePlanCtaState(
        array $plan,
        ?array $sub,
        bool $isAuthenticated,
        string $selectedCycle = 'monthly'
    ): array {
        $planId = (int) ($plan['id'] ?? 0);
        $planSlug = strtolower((string) ($plan['slug'] ?? ''));
        $planName = (string) ($plan['name'] ?? 'Plan');
        $planPricePaise = (int) ($plan['price_paise'] ?? 0);
        $yearlyPaise = (int) ($plan['yearly_price_paise'] ?? 0);
        $hasValidYearlyPrice = $yearlyPaise > 0 || (float) ($plan['yearly_price_inr'] ?? 0) > 0.0;
        $isFree = ($planSlug === 'free' || $planPricePaise === 0);
        $effectiveCycle = ($selectedCycle === 'yearly' && $hasValidYearlyPrice) ? 'yearly' : 'monthly';

        if (!$isAuthenticated || $sub === null) {
            if ($isFree) {
                return [
                    'state' => 'start_trial',
                    'label' => 'Start 3-Day Free Trial',
                    'disabled' => false,
                    'is_current' => false,
                    'trial_used' => false,
                    'cycle' => 'monthly'
                ];
            }
            $label = ($selectedCycle === 'yearly' && !$hasValidYearlyPrice)
                ? "Purchase {$planName} (Monthly)"
                : "Purchase {$planName}";
            return [
                'state' => 'purchase',
                'label' => $label,
                'disabled' => false,
                'is_current' => false,
                'trial_used' => false,
                'cycle' => $effectiveCycle
            ];
        }

        $subStatus = strtolower((string) ($sub['status'] ?? 'no_plan'));
        $subPlanId = (int) ($sub['plan_id'] ?? 0);
        $subPlanSlug = strtolower((string) ($sub['plan_slug'] ?? ''));
        $subCycle = strtolower((string) ($sub['billing_cycle'] ?? 'monthly'));
        $subPricePaise = (int) ($sub['price_paise'] ?? 0);
        $isOperational = (bool) ($sub['is_operational'] ?? SubscriptionEntitlementService::isSubscriptionOperational($sub));
        $hasActivePlan = $subPlanId > 0 && $subStatus !== 'no_plan' && $isOperational;
        $trialUsed = (bool) ($sub['trial_used'] ?? false);

        if ($isFree) {
            if ($hasActivePlan && $subStatus === 'trialing' && ($subPlanId === $planId || $subPlanSlug === 'free')) {
                return [
                    'state' => 'current_plan',
                    'label' => 'Current Plan',
                    'disabled' => true,
                    'is_current' => true,
                    'trial_used' => true,
                    'cycle' => 'monthly'
                ];
            }

            if ($trialUsed || ($subStatus === 'expired' && $subPlanSlug === 'free')) {
                return [
                    'state' => 'already_used',
                    'label' => 'Already Used',
                    'disabled' => true,
                    'is_current' => false,
                    'trial_used' => true,
                    'cycle' => 'monthly'
                ];
            }

            if ($hasActivePlan && $subPricePaise > 0) {
                return [
                    'state' => 'paid_plan_active',
                    'label' => 'Paid Plan Active',
                    'disabled' => true,
                    'is_current' => false,
                    'trial_used' => false,
                    'cycle' => 'monthly'
                ];
            }

            if (!((bool) ($plan['trial_eligible'] ?? true))) {
                return [
                    'state' => 'unavailable',
                    'label' => 'Unavailable',
                    'disabled' => true,
                    'is_current' => false,
                    'trial_used' => false,
                    'cycle' => 'monthly'
                ];
            }

            return [
                'state' => 'start_trial',
                'label' => 'Start 3-Day Free Trial',
                'disabled' => false,
                'is_current' => false,
                'trial_used' => false,
                'cycle' => 'monthly'
            ];
        }

        $matchesOwnedPlan = ($subPlanId === $planId || ($subPlanSlug !== '' && $subPlanSlug === $planSlug));

        if ($hasActivePlan && $subPricePaise > 0) {
            if ($matchesOwnedPlan) {
                if ($subCycle === $effectiveCycle || $subCycle === 'yearly') {
                    return [
                        'state' => 'current_plan',
                        'label' => 'Current Plan',
                        'disabled' => true,
                        'is_current' => true,
                        'trial_used' => $trialUsed,
                        'cycle' => $subCycle
                    ];
                }
                return [
                    'state' => 'upgrade',
                    'label' => "Upgrade to {$planName} Annual",
                    'disabled' => false,
                    'is_current' => false,
                    'trial_used' => $trialUsed,
                    'cycle' => $effectiveCycle
                ];
            }

            if ($planPricePaise > $subPricePaise) {
                $label = ($selectedCycle === 'yearly' && !$hasValidYearlyPrice)
                    ? "Upgrade to {$planName} (Monthly)"
                    : "Upgrade to {$planName}";
                return [
                    'state' => 'upgrade',
                    'label' => $label,
                    'disabled' => false,
                    'is_current' => false,
                    'trial_used' => $trialUsed,
                    'cycle' => $effectiveCycle
                ];
            }

            $label = ($selectedCycle === 'yearly' && !$hasValidYearlyPrice)
                ? "Switch to {$planName} (Monthly)"
                : "Switch to {$planName}";
            return [
                'state' => 'switch_plan',
                'label' => $label,
                'disabled' => false,
                'is_current' => false,
                'trial_used' => $trialUsed,
                'cycle' => $effectiveCycle
            ];
        }

        if ($hasActivePlan && $subStatus === 'trialing') {
            $label = ($selectedCycle === 'yearly' && !$hasValidYearlyPrice)
                ? "Upgrade to {$planName} (Monthly)"
                : "Upgrade to {$planName}";
            return [
                'state' => 'upgrade',
                'label' => $label,
                'disabled' => false,
                'is_current' => false,
                'trial_used' => true,
                'cycle' => $effectiveCycle
            ];
        }

        if (
            !$hasActivePlan &&
            $subPricePaise > 0 &&
            $matchesOwnedPlan &&
            in_array($subStatus, ['expired', 'past_due', 'canceled', 'suspended'], true)
        ) {
            $label = ($selectedCycle === 'yearly' && !$hasValidYearlyPrice)
                ? "Renew {$planName} (Monthly)"
                : "Renew {$planName}";
            return [
                'state' => 'renew',
                'label' => $label,
                'disabled' => false,
                'is_current' => false,
                'trial_used' => $trialUsed,
                'cycle' => $effectiveCycle
            ];
        }

        $label = ($selectedCycle === 'yearly' && !$hasValidYearlyPrice)
            ? "Purchase {$planName} (Monthly)"
            : "Purchase {$planName}";
        return [
            'state' => 'purchase',
            'label' => $label,
            'disabled' => false,
            'is_current' => false,
            'trial_used' => $trialUsed,
            'cycle' => $effectiveCycle
        ];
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
     * Create checkout order for plan upgrade / paid subscription activation
     */
    public static function createCheckoutOrder(
        PDO $pdo,
        int $organizationId,
        int $userId,
        int $planId,
        string $interval = 'monthly'
    ): array {
        // 1. Validate organization exists (strictly session-derived, never creates duplicate org)
        $orgStmt = $pdo->prepare('SELECT id, name, status, onboarding_completed FROM organizations WHERE id = :id LIMIT 1');
        $orgStmt->execute([':id' => $organizationId]);
        $org = $orgStmt->fetch(PDO::FETCH_ASSOC);
        if (!$org || $org['status'] !== 'active') {
            throw new RuntimeException('Organization not found or inactive.');
        }

        // 2. Validate billing interval strictly
        $normalizedInterval = strtolower(trim($interval));
        if (!in_array($normalizedInterval, ['monthly', 'yearly'], true)) {
            throw new InvalidArgumentException('Invalid billing cycle. Only monthly or yearly billing cycles are supported.');
        }
        $interval = $normalizedInterval;

        // 3. Validate selected plan from database
        $plan = self::getPlanById($pdo, $planId);
        if (!$plan) {
            throw new InvalidArgumentException('Selected plan does not exist or is inactive.');
        }

        // Free plan requires explicit 72-hour trial activation (paid plans never get free trials)
        if ($plan['price_paise'] <= 0 || $plan['slug'] === 'free') {
            throw new InvalidArgumentException('Free Plan cannot be purchased through checkout. Please activate your 3-Day Free Trial using the Start Free Trial button.');
        }

        // 4. Prevent silent reset/duplicate purchase of identical already-active paid plan + cycle
        $currentSub = self::getOrganizationSubscription($pdo, $organizationId);
        if (
            SubscriptionEntitlementService::isSubscriptionOperational($currentSub) &&
            ($currentSub['status'] ?? '') === 'active' &&
            (int) ($currentSub['plan_id'] ?? 0) === $planId &&
            strtolower((string) ($currentSub['billing_cycle'] ?? 'monthly')) === $interval &&
            (int) ($currentSub['price_paise'] ?? 0) > 0
        ) {
            $validUntil = !empty($currentSub['current_period_end'])
                ? ' valid until ' . date('M j, Y', strtotime((string) $currentSub['current_period_end']))
                : '';
            throw new RuntimeException("Your organization already has an active {$plan['name']} ({$interval}) subscription{$validUntil}.", 409);
        }

        // 5. Paid plan check: verify gateway is configured
        if (!BillingConfig::isConfigured()) {
            throw new RuntimeException('Payment Gateway is not configured. Please contact the administrator to provide Razorpay API credentials.');
        }

        // Calculate base payable amount strictly from database pricing (GST-exclusive base)
        if ($interval === 'yearly') {
            $yearlyPaise = (int) ($plan['yearly_price_paise'] ?? 0);
            if ($yearlyPaise <= 0 && (float) ($plan['yearly_price_inr'] ?? 0) > 0) {
                $yearlyPaise = (int) round(((float) $plan['yearly_price_inr']) * 100);
            }
            if ($yearlyPaise <= 0) {
                throw new InvalidArgumentException("Annual billing is not configured for the {$plan['name']} plan. Please select monthly billing.");
            }
            $baseAmountPaise = $yearlyPaise;
        } else {
            $baseAmountPaise = (int) $plan['price_paise'];
        }

        if ($baseAmountPaise <= 0) {
            throw new RuntimeException('Invalid plan pricing configuration.');
        }

        // Validate GST rate strictly from database plan configuration
        // Missing, NULL, invalid, negative, or >100 GST configuration must fail safely. Never silently default to 18%.
        if (!array_key_exists('gst_rate_percent', $plan) || $plan['gst_rate_percent'] === null) {
            throw new RuntimeException("GST rate is not configured for plan '{$plan['name']}'. Cannot create checkout order.");
        }
        $gstRate = (float) $plan['gst_rate_percent'];
        if ($gstRate < 0.0 || $gstRate > 100.0) {
            throw new RuntimeException("Invalid GST rate ({$gstRate}%) configured for plan '{$plan['name']}'. Rate must be between 0% and 100%.");
        }

        // Strict integer paise arithmetic: taxPaise = round(basePaise * gstRate / 100)
        $taxPaise = (int) round($baseAmountPaise * ($gstRate / 100.0));
        $totalPayablePaise = $baseAmountPaise + $taxPaise;

        $currency = BillingConfig::getCurrency();

        // Fetch user info for checkout prefill
        $userStmt = $pdo->prepare('SELECT name, email FROM users WHERE id = :id LIMIT 1');
        $userStmt->execute([':id' => $userId]);
        $userData = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // 6. Prevent duplicate order creation on rapid/repeated clicks (reuse open 'created' order from last 10 mins)
        $reuseStmt = $pdo->prepare('
            SELECT id, razorpay_order_id, amount_paise, currency
            FROM billing_payments
            WHERE organization_id = :org_id
              AND plan_id = :plan_id
              AND billing_interval = :interval
              AND amount_paise = :amount
              AND currency = :currency
              AND status = "created"
              AND razorpay_order_id IS NOT NULL
              AND razorpay_order_id != ""
              AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
            ORDER BY id DESC
            LIMIT 1
        ');
        $reuseStmt->execute([
            ':org_id' => $organizationId,
            ':plan_id' => $planId,
            ':interval' => $interval,
            ':amount' => $totalPayablePaise,
            ':currency' => $currency
        ]);
        $reusable = $reuseStmt->fetch(PDO::FETCH_ASSOC);

        if ($reusable) {
            return [
                'success' => true,
                'is_free' => false,
                'reused_existing_order' => true,
                'order_id' => $reusable['razorpay_order_id'],
                'local_payment_id' => (int) $reusable['id'],
                'amount_paise' => $totalPayablePaise,
                'amount_inr' => round($totalPayablePaise / 100, 2),
                'base_amount_paise' => $baseAmountPaise,
                'base_amount_inr' => round($baseAmountPaise / 100, 2),
                'tax_paise' => $taxPaise,
                'tax_inr' => round($taxPaise / 100, 2),
                'gst_rate_percent' => $gstRate,
                'currency' => $currency,
                'key_id' => BillingConfig::getKeyId(),
                'plan_id' => $planId,
                'plan_slug' => $plan['slug'],
                'plan_name' => $plan['name'],
                'interval' => $interval,
                'prefill' => [
                    'name' => $userData['name'] ?? '',
                    'email' => $userData['email'] ?? ''
                ]
            ];
        }

        $receipt = 'rcpt_org' . $organizationId . '_p' . $planId . '_' . bin2hex(random_bytes(4));

        // 7. Create local pending payment record with immutable financial snapshot
        if (self::hasSnapshotColumns($pdo)) {
            $stmtPayment = $pdo->prepare('
                INSERT INTO billing_payments (
                    organization_id, plan_id, user_id, amount_paise, currency, status, billing_interval,
                    base_amount_paise, tax_paise, gst_rate_percent, financial_snapshot_version
                ) VALUES (
                    :org_id, :plan_id, :user_id, :amount, :currency, "created", :interval,
                    :base_amount, :tax, :gst_rate, "v2_exclusive"
                )
            ');
            $stmtPayment->execute([
                ':org_id' => $organizationId,
                ':plan_id' => $planId,
                ':user_id' => $userId,
                ':amount' => $totalPayablePaise,
                ':currency' => $currency,
                ':interval' => $interval,
                ':base_amount' => $baseAmountPaise,
                ':tax' => $taxPaise,
                ':gst_rate' => $gstRate
            ]);
        } else {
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
                ':amount' => $totalPayablePaise,
                ':currency' => $currency,
                ':interval' => $interval
            ]);
        }
        $localPaymentId = (int) $pdo->lastInsertId();

        // 8. Call Razorpay API to create official order with total payable amount
        try {
            $client = new RazorpayClient();
            $rzpOrder = $client->createOrder([
                'amount' => $totalPayablePaise,
                'currency' => $currency,
                'receipt' => $receipt,
                'notes' => [
                    'organization_id' => (string) $organizationId,
                    'plan_id' => (string) $planId,
                    'plan_slug' => $plan['slug'],
                    'user_id' => (string) $userId,
                    'local_payment_id' => (string) $localPaymentId,
                    'interval' => $interval,
                    'base_amount_paise' => (string) $baseAmountPaise,
                    'tax_paise' => (string) $taxPaise,
                    'gst_rate_percent' => (string) $gstRate
                ]
            ]);

            $rzpOrderId = $rzpOrder['id'];

            // 9. Update local payment with Razorpay order ID
            $stmtUpdate = $pdo->prepare('
                UPDATE billing_payments
                SET razorpay_order_id = :order_id
                WHERE id = :id
            ');
            $stmtUpdate->execute([
                ':order_id' => $rzpOrderId,
                ':id' => $localPaymentId
            ]);

            self::logAudit($pdo, $organizationId, $userId, 'billing.checkout_order_created', 'billing_payments', $localPaymentId, [
                'order_id' => $rzpOrderId,
                'plan_id' => $planId,
                'plan_slug' => $plan['slug'],
                'interval' => $interval,
                'amount_paise' => $totalPayablePaise,
                'base_amount_paise' => $baseAmountPaise,
                'tax_paise' => $taxPaise,
                'gst_rate_percent' => $gstRate,
                'currency' => $currency
            ]);

            return [
                'success' => true,
                'is_free' => false,
                'reused_existing_order' => false,
                'order_id' => $rzpOrderId,
                'local_payment_id' => $localPaymentId,
                'amount_paise' => $totalPayablePaise,
                'amount_inr' => round($totalPayablePaise / 100, 2),
                'base_amount_paise' => $baseAmountPaise,
                'base_amount_inr' => round($baseAmountPaise / 100, 2),
                'tax_paise' => $taxPaise,
                'tax_inr' => round($taxPaise / 100, 2),
                'gst_rate_percent' => $gstRate,
                'currency' => $currency,
                'key_id' => BillingConfig::getKeyId(),
                'plan_id' => $planId,
                'plan_slug' => $plan['slug'],
                'plan_name' => $plan['name'],
                'interval' => $interval,
                'prefill' => [
                    'name' => $userData['name'] ?? '',
                    'email' => $userData['email'] ?? ''
                ]
            ];
        } catch (Throwable $e) {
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
     * Record user cancellation or client checkout failure safely (never overrides captured orders)
     */
    public static function cancelCheckoutOrder(
        PDO $pdo,
        int $organizationId,
        int $userId,
        string $razorpayOrderId,
        string $targetStatus = 'cancelled',
        ?string $reason = null,
        ?string $errorCode = null
    ): array {
        $targetStatus = in_array($targetStatus, ['cancelled', 'failed'], true) ? $targetStatus : 'cancelled';

        $stmt = $pdo->prepare('
            SELECT id, status, plan_id
            FROM billing_payments
            WHERE organization_id = :org_id AND razorpay_order_id = :order_id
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

        if ($payment['status'] === 'captured') {
            return [
                'success' => true,
                'already_captured' => true,
                'status' => 'captured',
                'message' => 'Payment was already captured and verified.'
            ];
        }

        $errCode = $errorCode ?: ($targetStatus === 'cancelled' ? 'USER_CANCELLED' : 'CHECKOUT_FAILED');
        $errDesc = $reason ?: ($targetStatus === 'cancelled' ? 'Checkout cancelled by user.' : 'Payment failed on checkout.');

        $upd = $pdo->prepare('
            UPDATE billing_payments
            SET status = :status,
                error_code = :err_code,
                error_description = :err_desc,
                updated_at = NOW()
            WHERE id = :id AND status NOT IN ("captured", "refunded")
        ');
        $upd->execute([
            ':status' => $targetStatus,
            ':err_code' => mb_substr($errCode, 0, 100),
            ':err_desc' => mb_substr($errDesc, 0, 500),
            ':id' => $payment['id']
        ]);

        self::logAudit($pdo, $organizationId, $userId, 'billing.checkout_' . $targetStatus, 'billing_payments', (int) $payment['id'], [
            'order_id' => $razorpayOrderId,
            'reason' => $errDesc
        ]);

        return [
            'success' => true,
            'status' => $targetStatus,
            'order_id' => $razorpayOrderId,
            'message' => $errDesc
        ];
    }

    /**
     * Query current authoritative order, subscription, and onboarding redirect status
     */
    public static function getOrderStatus(PDO $pdo, int $organizationId, ?string $razorpayOrderId = null): array
    {
        if ($razorpayOrderId !== null && trim($razorpayOrderId) !== '') {
            $stmt = $pdo->prepare('
                SELECT p.*, pl.name AS plan_name, pl.slug AS plan_slug
                FROM billing_payments p
                JOIN plans pl ON pl.id = p.plan_id
                WHERE p.organization_id = :org_id AND p.razorpay_order_id = :order_id
                LIMIT 1
            ');
            $stmt->execute([
                ':org_id' => $organizationId,
                ':order_id' => trim($razorpayOrderId)
            ]);
        } else {
            $stmt = $pdo->prepare('
                SELECT p.*, pl.name AS plan_name, pl.slug AS plan_slug
                FROM billing_payments p
                JOIN plans pl ON pl.id = p.plan_id
                WHERE p.organization_id = :org_id
                ORDER BY p.id DESC
                LIMIT 1
            ');
            $stmt->execute([':org_id' => $organizationId]);
        }

        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($razorpayOrderId !== null && trim($razorpayOrderId) !== '' && !$payment) {
            throw new RuntimeException('Payment order not found for this organization.');
        }

        $sub = self::getOrganizationSubscription($pdo, $organizationId);
        $isOperational = SubscriptionEntitlementService::isSubscriptionOperational($sub);

        $orgStmt = $pdo->prepare('SELECT onboarding_completed FROM organizations WHERE id = :id LIMIT 1');
        $orgStmt->execute([':id' => $organizationId]);
        $onboardingCompleted = (bool) ($orgStmt->fetchColumn() ?: false);

        return [
            'success' => true,
            'payment' => $payment ? [
                'payment_id' => (int) $payment['id'],
                'order_id' => $payment['razorpay_order_id'],
                'razorpay_payment_id' => $payment['razorpay_payment_id'],
                'plan_id' => (int) $payment['plan_id'],
                'plan_name' => $payment['plan_name'],
                'plan_slug' => $payment['plan_slug'],
                'billing_interval' => $payment['billing_interval'],
                'amount_paise' => (int) $payment['amount_paise'],
                'amount_inr' => round((int) $payment['amount_paise'] / 100, 2),
                'currency' => $payment['currency'],
                'status' => $payment['status'],
                'error_description' => $payment['error_description'],
                'verified_at' => $payment['verified_at']
            ] : null,
            'subscription' => [
                'status' => $sub['status'] ?? 'no_plan',
                'plan_name' => $sub['plan_name'] ?? null,
                'plan_slug' => $sub['plan_slug'] ?? null,
                'billing_cycle' => $sub['billing_cycle'] ?? 'monthly',
                'is_operational' => $isOperational,
                'current_period_end' => $sub['current_period_end'] ?? null
            ],
            'onboarding_completed' => $onboardingCompleted,
            'redirect' => $isOperational ? ($onboardingCompleted ? '/dashboard/' : '/onboarding/') : null
        ];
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
     * Authoritatively verify checkout signature, payment capture state, amount, currency,
     * and activate subscription atomically.
     */
    public static function verifyAndActivatePayment(
        PDO $pdo,
        int $organizationId,
        int $userId,
        string $razorpayOrderId,
        string $razorpayPaymentId,
        string $razorpaySignature,
        ?RazorpayClient $clientOverride = null
    ): array {
        if (empty($razorpayOrderId) || empty($razorpayPaymentId) || empty($razorpaySignature)) {
            throw new RuntimeException('Missing required checkout verification parameters.');
        }

        // 1. Locate local payment record strictly scoped to organization and Razorpay order ID
        $hasSnapshot = self::hasSnapshotColumns($pdo);
        $snapshotFields = $hasSnapshot
            ? ', p.financial_snapshot_version, p.base_amount_paise, p.tax_paise, p.gst_rate_percent'
            : '';

        $stmt = $pdo->prepare("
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
                {$snapshotFields}
            FROM billing_payments p
            JOIN plans pl ON pl.id = p.plan_id
            WHERE p.organization_id = :org_id AND p.razorpay_order_id = :order_id
            LIMIT 1
        ");
        $stmt->execute([
            ':org_id' => $organizationId,
            ':order_id' => $razorpayOrderId
        ]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$payment) {
            throw new RuntimeException('Payment order not found for this organization.');
        }

        if ($payment['plan_slug'] === 'free' || (int) $payment['amount_paise'] <= 0) {
            throw new RuntimeException('Invalid payment amount or non-paid plan.');
        }

        // 1.2 Pre-flight snapshot guard (closes verify-payment early return bypass)
        if ($hasSnapshot) {
            $snapshotVersion = (string) ($payment['financial_snapshot_version'] ?? 'legacy_unconfirmed');

            if ($snapshotVersion === 'legacy_captured_needs_reconciliation') {
                throw new RuntimeException("Payment {$payment['payment_id']} is quarantined pending administrative reconciliation.");
            }

            if ($snapshotVersion === 'v1_untracked_pre_migration') {
                throw new RuntimeException("Payment {$payment['payment_id']} is from an expired pre-migration checkout session. Please initiate a new checkout.");
            }

            if (!in_array($snapshotVersion, ['v1_inclusive_invoiced', 'v2_exclusive', 'reconciled_admin_authorized'], true)) {
                throw new RuntimeException("Payment {$payment['payment_id']} has unrecognized financial snapshot version '{$snapshotVersion}'.");
            }
        }

        // 2. Idempotency check: if already captured, return truthful live status without duplicate activation
        if ($payment['status'] === 'captured') {
            $existingInvoice = self::getInvoiceByPaymentId($pdo, (int) $payment['payment_id']);
            $orgStmt = $pdo->prepare('SELECT onboarding_completed FROM organizations WHERE id = :id LIMIT 1');
            $orgStmt->execute([':id' => $organizationId]);
            $onboardingCompleted = (bool) ($orgStmt->fetchColumn() ?: false);

            $liveSub = SubscriptionEntitlementService::getSubscription($pdo, $organizationId);
            $isOperational = SubscriptionEntitlementService::isSubscriptionOperational($liveSub);

            return [
                'success' => true,
                'already_verified' => true,
                'message' => 'Payment already verified.',
                'payment_id' => (int) $payment['payment_id'],
                'plan_name' => $payment['plan_name'],
                'billing_cycle' => $payment['billing_interval'] ?: 'monthly',
                'subscription_status' => $liveSub['status'] ?? 'active',
                'is_operational' => $isOperational,
                'onboarding_completed' => $onboardingCompleted,
                'redirect' => $onboardingCompleted ? '/dashboard/' : '/onboarding/',
                'invoice' => $existingInvoice
            ];
        }

        // 3. Strictly verify Razorpay HMAC SHA-256 Signature (constant-time comparison, no bypass prefixes)
        // Verify signature before accepting or checking payment_id uniqueness so unverified inputs
        // never poison unique payment_id locks or act as a cross-tenant payment_id oracle.
        $client = $clientOverride ?? new RazorpayClient();
        $isValidSignature = $client->verifyCheckoutSignature(
            $razorpayOrderId,
            $razorpayPaymentId,
            $razorpaySignature
        );

        if (!$isValidSignature) {
            $stmtFail = $pdo->prepare('
                UPDATE billing_payments
                SET status = "failed",
                    razorpay_signature = :signature,
                    error_code = "BAD_SIGNATURE",
                    error_description = :err_desc
                WHERE id = :id AND status NOT IN ("captured", "refunded")
            ');
            $stmtFail->execute([
                ':signature' => $razorpaySignature,
                ':err_desc' => 'HMAC SHA256 checkout signature mismatch',
                ':id' => $payment['payment_id']
            ]);

            self::logAudit($pdo, $organizationId, $userId, 'billing.payment_signature_failed', 'billing_payments', (int) $payment['payment_id'], [
                'order_id' => $razorpayOrderId,
                'payment_id' => $razorpayPaymentId
            ]);

            throw new RuntimeException('Invalid payment signature. Payment cannot be verified.');
        }

        // 4. Payment replay prevention: reject if this razorpay_payment_id is already claimed by another order
        $replayStmt = $pdo->prepare('
            SELECT id FROM billing_payments
            WHERE razorpay_payment_id = :payment_id
              AND id != :cur_id
              AND status IN ("captured", "authorized", "refunded")
            LIMIT 1
        ');
        $replayStmt->execute([
            ':payment_id' => $razorpayPaymentId,
            ':cur_id' => $payment['payment_id']
        ]);
        if ($replayStmt->fetch()) {
            self::logAudit($pdo, $organizationId, $userId, 'billing.payment_replay_blocked', 'billing_payments', (int) $payment['payment_id'], [
                'order_id' => $razorpayOrderId,
                'payment_id' => $razorpayPaymentId
            ]);
            throw new RuntimeException('This payment ID has already been applied to another order.');
        }

        // 5. Verify remote payment capture status, order ID, amount, and currency with Razorpay API
        try {
            $remotePayment = $client->fetchPayment($razorpayPaymentId);
            $remoteStatus = strtolower((string) ($remotePayment['status'] ?? ''));
            $remoteOrderId = (string) ($remotePayment['order_id'] ?? '');
            $remoteAmount = (int) ($remotePayment['amount'] ?? -1);
            $remoteCurrency = strtoupper((string) ($remotePayment['currency'] ?? ''));

            if ($remoteOrderId !== '' && $remoteOrderId !== $razorpayOrderId) {
                throw new RuntimeException('Payment order ID mismatch reported by payment gateway.');
            }
            if ($remoteAmount !== (int) $payment['amount_paise']) {
                throw new RuntimeException('Verified payment amount does not match expected plan price.');
            }
            if ($remoteCurrency !== '' && $remoteCurrency !== strtoupper((string) $payment['currency'])) {
                throw new RuntimeException('Verified payment currency mismatch.');
            }
            if ($remoteStatus !== 'captured') {
                $localStatus = ($remoteStatus === 'authorized') ? 'authorized' : 'failed';
                $pdo->prepare('
                    UPDATE billing_payments
                    SET status = :st, razorpay_payment_id = :pid, razorpay_signature = :sig,
                        error_code = "PAYMENT_NOT_CAPTURED", error_description = :err
                    WHERE id = :id AND status NOT IN ("captured", "refunded")
                ')->execute([
                    ':st' => $localStatus,
                    ':pid' => $razorpayPaymentId,
                    ':sig' => $razorpaySignature,
                    ':err' => 'Payment is not captured yet (status: ' . ($remoteStatus ?: 'unknown') . ').',
                    ':id' => $payment['payment_id']
                ]);
                self::logAudit($pdo, $organizationId, $userId, 'billing.payment_not_captured', 'billing_payments', (int) $payment['payment_id'], [
                    'order_id' => $razorpayOrderId,
                    'payment_id' => $razorpayPaymentId,
                    'remote_status' => $remoteStatus
                ]);
                throw new RuntimeException('Payment has not been captured yet (status: ' . ($remoteStatus ?: 'unknown') . ').');
            }
        } catch (Throwable $fetchEx) {
            // Live mode MUST enforce live Razorpay API capture check;
            // Test mode allows HMAC-verified offline synthetic tests only when Razorpay returns HTTP 400 "does not exist"
            $msg = $fetchEx->getMessage();
            $isSyntheticMissingInTest = (
                BillingConfig::getMode() === 'test' &&
                $clientOverride === null &&
                (str_contains($msg, 'Razorpay API error [400]') || str_contains($msg, 'Razorpay API error [404]')) &&
                stripos($msg, 'does not exist') !== false
            );
            if (!$isSyntheticMissingInTest) {
                throw new RuntimeException($msg);
            }
        }

        // 6. Signature & capture verified — Execute atomic activation transaction
        return self::finalizeCapturedPayment(
            $pdo,
            $organizationId,
            $userId,
            (int) $payment['payment_id'],
            $razorpayOrderId,
            $razorpayPaymentId,
            $razorpaySignature,
            ['verification_channel' => 'checkout_callback']
        );
    }

    /**
     * Atomically finalize a verified payment, upsert active subscription, restore eligible bots,
     * create invoice idempotently, and return onboarding/dashboard redirect target.
     */
    private static function finalizeCapturedPayment(
        PDO $pdo,
        int $organizationId,
        int $userId,
        int $localPaymentId,
        string $razorpayOrderId,
        string $razorpayPaymentId,
        ?string $razorpaySignature = null,
        array $auditMeta = []
    ): array {
        $pdo->beginTransaction();
        try {
            // Lock payment row for concurrency & idempotency across checkout + webhook races
            $hasSnapshot = self::hasSnapshotColumns($pdo);
            $snapshotFields = $hasSnapshot
                ? ', p.financial_snapshot_version, p.base_amount_paise, p.tax_paise, p.gst_rate_percent AS payment_gst_rate_percent'
                : '';

            $lockStmt = $pdo->prepare("
                SELECT
                    p.id AS payment_id,
                    p.organization_id,
                    p.plan_id,
                    p.user_id,
                    p.amount_paise,
                    p.currency,
                    p.status,
                    p.billing_interval,
                    pl.name AS plan_name,
                    pl.slug AS plan_slug,
                    pl.max_agents,
                    pl.gst_rate_percent
                    {$snapshotFields}
                FROM billing_payments p
                JOIN plans pl ON pl.id = p.plan_id
                WHERE p.id = :id AND p.organization_id = :org_id
                LIMIT 1
                FOR UPDATE
            ");
            $lockStmt->execute([':id' => $localPaymentId, ':org_id' => $organizationId]);
            $payment = $lockStmt->fetch(PDO::FETCH_ASSOC);

            if (!$payment) {
                throw new RuntimeException('Payment order record locked or not found.');
            }

            if ($hasSnapshot) {
                $snapshotVersion = (string) ($payment['financial_snapshot_version'] ?? 'legacy_unconfirmed');

                // Hard quarantine guard: block quarantined payments from all finalization
                if ($snapshotVersion === 'legacy_captured_needs_reconciliation') {
                    throw new RuntimeException("Payment {$localPaymentId} is quarantined pending administrative reconciliation.");
                }

                // Pre-migration checkout guard: block expired v1 checkout sessions
                if ($snapshotVersion === 'v1_untracked_pre_migration') {
                    throw new RuntimeException("Payment {$localPaymentId} is from an expired pre-migration checkout session. Please initiate a new checkout.");
                }
            }

            // Lock organization row
            $orgStmt = $pdo->prepare('SELECT id, onboarding_completed FROM organizations WHERE id = :org_id LIMIT 1 FOR UPDATE');
            $orgStmt->execute([':org_id' => $organizationId]);
            $orgRow = $orgStmt->fetch(PDO::FETCH_ASSOC);
            if (!$orgRow) {
                throw new RuntimeException('Organization not found.');
            }
            $onboardingCompleted = (bool) ($orgRow['onboarding_completed'] ?? false);

            // Idempotent return if another worker/webhook already captured this order
            if ($payment['status'] === 'captured') {
                $existingInvoice = self::getInvoiceByPaymentId($pdo, (int) $payment['payment_id']);
                if ($existingInvoice) {
                    $pdo->commit();
                    $liveSub = SubscriptionEntitlementService::getSubscription($pdo, $organizationId);
                    $isOperational = SubscriptionEntitlementService::isSubscriptionOperational($liveSub);

                    return [
                        'success' => true,
                        'already_verified' => true,
                        'message' => 'Payment already verified.',
                        'payment_id' => (int) $payment['payment_id'],
                        'plan_name' => $payment['plan_name'],
                        'billing_cycle' => $payment['billing_interval'] ?: 'monthly',
                        'invoice_number' => $existingInvoice['invoice_number'] ?? null,
                        'subscription_status' => $liveSub['status'] ?? 'active',
                        'is_operational' => $isOperational,
                        'onboarding_completed' => $onboardingCompleted,
                        'redirect' => $onboardingCompleted ? '/dashboard/' : '/onboarding/',
                        'invoice' => $existingInvoice
                    ];
                }

                // If captured but invoice missing, historical legacy records must never create a new invoice
                if ($hasSnapshot && ($payment['financial_snapshot_version'] ?? '') !== 'v2_exclusive') {
                    throw new RuntimeException("Historical captured payment {$localPaymentId} is missing an invoice. Manual reconciliation required.");
                }
            }

            // Strict mutation gate: only modern v2_exclusive payments may activate subscriptions or mutate bots
            if ($hasSnapshot && ($payment['financial_snapshot_version'] ?? '') !== 'v2_exclusive') {
                throw new RuntimeException("Payment {$localPaymentId} with snapshot version '{$payment['financial_snapshot_version']}' is not authorized for subscription activation.");
            }

            $now = date('Y-m-d H:i:s');
            $billingCycle = ($payment['billing_interval'] === 'yearly') ? 'yearly' : 'monthly';
            $periodInterval = ($billingCycle === 'yearly') ? '+1 year' : '+1 month';
            $periodEnd = date('Y-m-d H:i:s', strtotime($periodInterval));

            // a. Mark payment as captured
            $stmtCap = $pdo->prepare('
                UPDATE billing_payments
                SET status = "captured",
                    razorpay_payment_id = :payment_id,
                    razorpay_signature = COALESCE(:signature, razorpay_signature),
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

            // b. Upsert active paid subscription (clears expired/suspended trial flags without touching org/bots/KB)
            $stmtSub = $pdo->prepare('
                INSERT INTO organization_subscriptions (
                    organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end
                ) VALUES (
                    :org_id, :plan_id, :cycle, "active", :p_start, :p_end, 0
                ) ON DUPLICATE KEY UPDATE
                    plan_id = VALUES(plan_id),
                    billing_cycle = VALUES(billing_cycle),
                    status = "active",
                    current_period_start = VALUES(current_period_start),
                    current_period_end = VALUES(current_period_end),
                    suspended_at = NULL,
                    suspension_reason = NULL,
                    cancel_at_period_end = 0,
                    updated_at = NOW()
            ');
            $stmtSub->execute([
                ':org_id' => $organizationId,
                ':plan_id' => $payment['plan_id'],
                ':cycle' => $billingCycle,
                ':p_start' => $now,
                ':p_end' => $periodEnd
            ]);

            // c. Restore eligible paused bots up to plan limits
            $planMaxAgents = (int) ($payment['max_agents'] ?: 1);
            $stmtPaused = $pdo->prepare('
                SELECT id FROM bots
                WHERE organization_id = :org_id AND status = "paused"
                ORDER BY id ASC
            ');
            $stmtPaused->execute([':org_id' => $organizationId]);
            $pausedBotIds = $stmtPaused->fetchAll(PDO::FETCH_COLUMN);

            if (!empty($pausedBotIds)) {
                $restoreLimit = ($planMaxAgents === -1) ? count($pausedBotIds) : max(0, $planMaxAgents);
                $idsToRestore = array_slice($pausedBotIds, 0, $restoreLimit);
                if (!empty($idsToRestore)) {
                    $inIds = implode(',', array_map('intval', $idsToRestore));
                    $pdo->exec("UPDATE bots SET status = 'active', updated_at = NOW() WHERE id IN ($inIds)");
                }
            }

            // d. Create invoice record idempotently (never duplicate invoice per payment)
            $existingInv = self::getInvoiceByPaymentId($pdo, (int) $payment['payment_id']);
            if ($existingInv) {
                $invoiceNumber = $existingInv['invoice_number'];
                $grossInr = round((int) $payment['amount_paise'] / 100, 2);
                $amountInr = $grossInr;
            } else {
                if ($hasSnapshot && ($payment['financial_snapshot_version'] ?? '') === 'v2_exclusive' && isset($payment['base_amount_paise'], $payment['tax_paise'])) {
                    $baseInr = round((int) $payment['base_amount_paise'] / 100, 2);
                    $taxInr = round((int) $payment['tax_paise'] / 100, 2);
                    $grossInr = round((int) $payment['amount_paise'] / 100, 2);
                    $gstRate = (isset($payment['payment_gst_rate_percent']) && $payment['payment_gst_rate_percent'] !== null && $payment['payment_gst_rate_percent'] !== '')
                        ? (float) $payment['payment_gst_rate_percent']
                        : ((isset($payment['gst_rate_percent']) && $payment['gst_rate_percent'] !== null && $payment['gst_rate_percent'] !== '') ? (float) $payment['gst_rate_percent'] : null);
                } else {
                    $grossInr = round((int) $payment['amount_paise'] / 100, 2);
                    $gstRate = (isset($payment['gst_rate_percent']) && $payment['gst_rate_percent'] !== null && $payment['gst_rate_percent'] !== '')
                        ? (float) $payment['gst_rate_percent']
                        : null;
                    if ($gstRate !== null) {
                        $baseInr = $gstRate > 0 ? round($grossInr / (1 + ($gstRate / 100)), 2) : $grossInr;
                        $taxInr = round($grossInr - $baseInr, 2);
                    } else {
                        $baseInr = $grossInr;
                        $taxInr = 0.0;
                    }
                }
                $amountInr = $grossInr;
                $rawPrefix = SystemSettingsService::getString('invoice_prefix', 'INV-');
                $cleanPrefix = preg_replace('/[^A-Za-z0-9_-]/', '', trim($rawPrefix));
                if ($cleanPrefix === '' || strlen($cleanPrefix) < 2) {
                    $cleanPrefix = 'INV-';
                } elseif (!str_ends_with($cleanPrefix, '-') && !str_ends_with($cleanPrefix, '_')) {
                    $cleanPrefix .= '-';
                }
                $invoiceNumber = $cleanPrefix . date('Ym') . '-' . strtoupper(bin2hex(random_bytes(3)));

                $stmtInv = $pdo->prepare('
                    INSERT INTO billing_invoices (
                        organization_id, payment_id, invoice_number, plan_name,
                        amount_inr, tax_rate_percent, tax_inr, total_inr, currency, status,
                        billing_period_start, billing_period_end
                    ) VALUES (
                        :org_id, :payment_id, :inv_num, :plan_name,
                        :amt, :tax_rate, :tax, :tot, :curr, "paid",
                        :p_start, :p_end
                    )
                ');
                $stmtInv->execute([
                    ':org_id' => $organizationId,
                    ':payment_id' => $payment['payment_id'],
                    ':inv_num' => $invoiceNumber,
                    ':plan_name' => $payment['plan_name'] . ' (' . ucfirst($billingCycle) . ')',
                    ':amt' => $baseInr,
                    ':tax_rate' => $gstRate,
                    ':tax' => $taxInr,
                    ':tot' => $grossInr,
                    ':curr' => $payment['currency'] ?? 'INR',
                    ':p_start' => $now,
                    ':p_end' => $periodEnd
                ]);
            }

            // e. Audit log
            self::logAudit($pdo, $organizationId, $userId, 'billing.subscription_activated', 'organization_subscriptions', (int) $payment['plan_id'], array_merge([
                'plan_name' => $payment['plan_name'],
                'billing_cycle' => $billingCycle,
                'amount_inr' => $grossInr,
                'tax_rate_percent' => isset($gstRate) ? $gstRate : null,
                'tax_inr' => isset($taxInr) ? $taxInr : null,
                'razorpay_order_id' => $razorpayOrderId,
                'razorpay_payment_id' => $razorpayPaymentId,
                'invoice_number' => $invoiceNumber
            ], $auditMeta));

            $pdo->commit();

            // Reconcile active agents cleanly against new plan limits
            SubscriptionEntitlementService::reconcileActiveAgents($pdo, $organizationId);

            // Email receipt dispatched safely after commit
            try {
                $notifyUserId = $userId > 0 ? $userId : (int) ($payment['user_id'] ?? 0);
                if ($notifyUserId > 0) {
                    $userStmt = $pdo->prepare('SELECT name, email FROM users WHERE id = :id LIMIT 1');
                    $userStmt->execute([':id' => $notifyUserId]);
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
                }
            } catch (Throwable $mailEx) {
                // Email failure silently absorbed; payment remains successfully activated
            }

            return [
                'success' => true,
                'message' => 'Payment verified successfully. Subscription is now active.',
                'payment_id' => (int) $payment['payment_id'],
                'plan_name' => $payment['plan_name'],
                'billing_cycle' => $billingCycle,
                'invoice_number' => $invoiceNumber,
                'current_period_end' => $periodEnd,
                'subscription_status' => 'active',
                'is_operational' => true,
                'onboarding_completed' => $onboardingCompleted,
                'redirect' => $onboardingCompleted ? '/dashboard/' : '/onboarding/'
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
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
        $headerEventId = $_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? '';
        $eventId = (string) ($headerEventId !== '' ? $headerEventId : ($payload['event_id'] ?? ($payload['id'] ?? hash('sha256', $rawBody))));
        $eventId = mb_substr($eventId, 0, 100);

        // 2. Check Idempotency / Duplicate Webhook Log
        $stmtCheck = $pdo->prepare('SELECT id, status FROM billing_webhook_logs WHERE event_id = :event_id LIMIT 1');
        $stmtCheck->execute([':event_id' => $eventId]);
        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            return [
                'status' => 200,
                'success' => true,
                'idempotent' => true,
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
                    self::handleWebhookPaymentCaptured($pdo, $eventType, $payload);
                    break;

                case 'payment.authorized':
                    self::handleWebhookPaymentAuthorized($pdo, $payload);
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
            $isQuarantined = str_contains($e->getMessage(), 'quarantined');
            $outcomeStatus = $isQuarantined ? 'ignored' : 'failed';
            $errorMessage = $e->getMessage();
            if ($isQuarantined) {
                error_log("[BillingWebhook] Quarantine event ignored: {$e->getMessage()}");
            } else {
                error_log('Razorpay webhook processing error: ' . $e->getMessage());
            }
        }

        // 4. Log event idempotently in billing_webhook_logs
        try {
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
                ':status' => in_array($outcomeStatus, ['processed', 'ignored', 'failed'], true) ? $outcomeStatus : 'ignored',
                ':err' => $errorMessage
            ]);
        } catch (PDOException $pdoEx) {
            $driverCode = (int) ($pdoEx->errorInfo[1] ?? 0);
            $driverMsg = (string) ($pdoEx->errorInfo[2] ?? $pdoEx->getMessage());

            // Only MySQL error 1062 on event_id represents genuine concurrent duplicate delivery
            if ($driverCode === 1062 && stripos($driverMsg, 'event_id') !== false) {
                return [
                    'status' => 200,
                    'success' => true,
                    'idempotent' => true,
                    'message' => 'Webhook already received and processed (idempotent duplicate).'
                ];
            }

            // All other database failures MUST emit retryable HTTP 500
            error_log("[BillingWebhook] Durable logging failed: {$pdoEx->getMessage()} (Code: {$driverCode})");
            return [
                'status' => 500,
                'success' => false,
                'message' => 'Database error recording webhook audit log.'
            ];
        } catch (Throwable $genEx) {
            error_log("[BillingWebhook] Fatal error during webhook logging: {$genEx->getMessage()}");
            return [
                'status' => 500,
                'success' => false,
                'message' => 'Internal server error recording webhook audit log.'
            ];
        }

        return [
            'status' => 200,
            'success' => $outcomeStatus !== 'failed',
            'message' => 'Webhook received: ' . $outcomeStatus
        ];
    }

    /**
     * Handle payment.authorized webhook (does NOT activate subscription until captured)
     */
    private static function handleWebhookPaymentAuthorized(PDO $pdo, array $payload): void
    {
        $paymentEntity = $payload['payload']['payment']['entity'] ?? [];
        $orderId = $paymentEntity['order_id'] ?? null;
        $paymentId = $paymentEntity['id'] ?? null;

        if (!$orderId || !$paymentId) {
            return;
        }

        $pdo->prepare('
            UPDATE billing_payments
            SET status = "authorized",
                razorpay_payment_id = COALESCE(razorpay_payment_id, :payment_id),
                error_code = NULL,
                error_description = "Payment authorized, awaiting capture."
            WHERE razorpay_order_id = :order_id AND status = "created"
        ')->execute([
            ':payment_id' => $paymentId,
            ':order_id' => $orderId
        ]);
    }

    /**
     * Handle payment.captured / order.paid webhook strictly validating status, amount, and currency
     */
    private static function handleWebhookPaymentCaptured(PDO $pdo, string $eventType, array $payload): void
    {
        $paymentEntity = $payload['payload']['payment']['entity'] ?? [];
        $orderEntity = $payload['payload']['order']['entity'] ?? [];

        $orderId = $paymentEntity['order_id'] ?? ($orderEntity['id'] ?? null);
        $paymentId = $paymentEntity['id'] ?? ($orderId ? ('pay_order_' . $orderId) : null);

        if (!$orderId || !$paymentId) {
            return;
        }

        // Find local order record
        $hasSnapshot = self::hasSnapshotColumns($pdo);
        $snapshotCol = $hasSnapshot ? ', financial_snapshot_version' : '';

        $stmt = $pdo->prepare("
            SELECT id, organization_id, user_id, plan_id, amount_paise, currency, status, billing_interval
                   {$snapshotCol}
            FROM billing_payments
            WHERE razorpay_order_id = :order_id
            LIMIT 1
        ");
        $stmt->execute([':order_id' => $orderId]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$payment) {
            return;
        }

        // Quarantined payment check before status check or early exit
        if ($hasSnapshot && ($payment['financial_snapshot_version'] ?? '') === 'legacy_captured_needs_reconciliation') {
            self::logAudit($pdo, (int) $payment['organization_id'], (int) ($payment['user_id'] ?? 0), 'billing.webhook_quarantined_payment_blocked', 'billing_payments', (int) $payment['id'], [
                'order_id' => $orderId,
                'payment_id' => $paymentId,
                'financial_snapshot_version' => $payment['financial_snapshot_version']
            ]);
            throw new RuntimeException("Payment {$payment['id']} is quarantined pending administrative reconciliation.");
        }

        if ($payment['status'] === 'captured') {
            return; // Already captured (idempotent)
        }

        // Verify captured/paid state from verified webhook payload
        if ($eventType === 'payment.captured') {
            $entityStatus = strtolower((string) ($paymentEntity['status'] ?? ''));
            if ($entityStatus !== 'captured') {
                throw new RuntimeException('Webhook payment.captured rejected: status is ' . ($entityStatus ?: 'missing'));
            }
        } elseif ($eventType === 'order.paid') {
            $orderStatus = strtolower((string) ($orderEntity['status'] ?? ''));
            $payStatus = strtolower((string) ($paymentEntity['status'] ?? ''));
            if ($orderStatus !== 'paid' && $payStatus !== 'captured') {
                throw new RuntimeException('Webhook order.paid rejected: order/payment not paid/captured.');
            }
        }

        // Verify expected amount & currency when included in payload
        $entityAmount = isset($paymentEntity['amount'])
            ? (int) $paymentEntity['amount']
            : (isset($orderEntity['amount']) ? (int) $orderEntity['amount'] : null);
        $entityCurrency = (string) ($paymentEntity['currency'] ?? ($orderEntity['currency'] ?? ''));

        if ($entityAmount !== null && $entityAmount !== (int) $payment['amount_paise']) {
            self::logAudit($pdo, (int) $payment['organization_id'], (int) ($payment['user_id'] ?? 0), 'billing.webhook_amount_mismatch', 'billing_payments', (int) $payment['id'], [
                'order_id' => $orderId,
                'expected_paise' => (int) $payment['amount_paise'],
                'received_paise' => $entityAmount
            ]);
            throw new RuntimeException('Webhook amount mismatch.');
        }

        if ($entityCurrency !== '' && strtoupper($entityCurrency) !== strtoupper((string) $payment['currency'])) {
            self::logAudit($pdo, (int) $payment['organization_id'], (int) ($payment['user_id'] ?? 0), 'billing.webhook_currency_mismatch', 'billing_payments', (int) $payment['id'], [
                'order_id' => $orderId,
                'expected_currency' => $payment['currency'],
                'received_currency' => $entityCurrency
            ]);
            throw new RuntimeException('Webhook currency mismatch.');
        }

        self::finalizeCapturedPayment(
            $pdo,
            (int) $payment['organization_id'],
            (int) ($payment['user_id'] ?? 0),
            (int) $payment['id'],
            $orderId,
            $paymentId,
            null,
            ['verification_channel' => 'razorpay_webhook', 'event_type' => $eventType]
        );
    }

    /**
     * Handle payment.failed webhook (out-of-order safe: never downgrades captured orders)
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
                razorpay_payment_id = COALESCE(:payment_id, razorpay_payment_id),
                error_code = :err_code,
                error_description = :err_desc
            WHERE razorpay_order_id = :order_id AND status NOT IN ("captured", "refunded")
        ');
        $stmt->execute([
            ':payment_id' => $paymentId,
            ':err_code' => mb_substr((string) $errorCode, 0, 100),
            ':err_desc' => mb_substr((string) $errorDesc, 0, 500),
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
        $hasSnapshot = self::hasSnapshotColumns($pdo);
        $snapshotCol = $hasSnapshot ? ', p.financial_snapshot_version' : '';

        $stmt = $pdo->prepare("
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
                i.tax_rate_percent,
                i.tax_inr,
                i.total_inr,
                i.status AS invoice_status,
                i.billing_period_start,
                i.billing_period_end{$snapshotCol}
            FROM billing_payments p
            JOIN plans pl ON pl.id = p.plan_id
            LEFT JOIN billing_invoices i ON i.payment_id = p.id
            WHERE p.organization_id = :org_id
            ORDER BY p.created_at DESC
            LIMIT 50
        ");
        $stmt->execute([':org_id' => $organizationId]);
        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($history as &$row) {
            $row['payment_id'] = (int) $row['payment_id'];
            $row['amount_inr'] = round((int)$row['amount_paise'] / 100, 2);
            $row['invoice_id'] = $row['invoice_id'] ? (int) $row['invoice_id'] : null;
            $row['financial_snapshot_version'] = (isset($row['financial_snapshot_version']) && $row['financial_snapshot_version'] !== null && $row['financial_snapshot_version'] !== '')
                ? (string) $row['financial_snapshot_version']
                : null;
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
        $hasSnapshot = self::hasSnapshotColumns($pdo);
        $snapshotCol = $hasSnapshot
            ? ', p.financial_snapshot_version, p.base_amount_paise, p.tax_paise, p.gst_rate_percent AS payment_gst_rate_percent'
            : '';

        $stmt = $pdo->prepare("
            SELECT
                i.*,
                o.name AS organization_name,
                o.slug AS organization_slug,
                p.razorpay_order_id,
                p.razorpay_payment_id,
                p.billing_interval
                {$snapshotCol}
            FROM billing_invoices i
            JOIN organizations o ON o.id = i.organization_id
            LEFT JOIN billing_payments p ON p.id = i.payment_id
            WHERE i.id = :id AND i.organization_id = :org_id
            LIMIT 1
        ");
        $stmt->execute([':id' => $invoiceId, ':org_id' => $organizationId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$invoice) {
            return null;
        }

        $invoice['id'] = (int) $invoice['id'];
        $invoice['organization_id'] = (int) $invoice['organization_id'];
        $invoice['amount_inr'] = (float) $invoice['amount_inr'];
        $invoice['tax_rate_percent'] = (isset($invoice['tax_rate_percent']) && $invoice['tax_rate_percent'] !== null && $invoice['tax_rate_percent'] !== '')
            ? (float) $invoice['tax_rate_percent']
            : null;
        $invoice['tax_inr'] = (float) $invoice['tax_inr'];
        $invoice['total_inr'] = (float) $invoice['total_inr'];
        $invoice['seller_legal_name'] = SystemSettingsService::getString('billing_legal_name', 'Monk IT X');
        $invoice['seller_address'] = SystemSettingsService::getString('billing_address', '');
        $invoice['support_email'] = SystemSettingsService::getString('support_email', '');

        return $invoice;
    }

    /**
     * Helper to write structured audit log entries
     */
    public static function logAudit(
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
