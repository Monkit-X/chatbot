<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Super Admin Subscription, Entitlement, Plan & Lifecycle Service
 *
 * Uses SubscriptionEntitlementService and AdminBillingService::classifyOrganizationBillingState()
 * as the single authoritative source of truth so Super Admin views, metrics, and actions never
 * diverge from customer runtime entitlements.
 */
class AdminSubscriptionService
{
    private const MAX_TRIAL_DAYS = 30;
    private const DELETION_COOLING_DAYS = 3;

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private static function normalizeDate(?string $date): ?string
    {
        $val = trim((string) $date);
        if ($val === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
            return null;
        }
        return $val;
    }

    /**
     * Authoritative subscription overview metrics across all non-deleted organizations.
     */
    public static function getOverviewMetrics(PDO $pdo): array
    {
        $rows = $pdo->query('
            SELECT
                o.id AS organization_id,
                o.status AS organization_status,
                s.id AS subscription_id,
                s.status AS sub_status,
                s.billing_cycle,
                s.current_period_end,
                s.trial_activated_at,
                s.trial_ends_at,
                p.slug AS plan_slug,
                p.price_paise AS plan_price_paise,
                (
                    SELECT bp.status
                    FROM billing_payments bp
                    WHERE bp.organization_id = o.id
                    ORDER BY bp.id DESC LIMIT 1
                ) AS latest_payment_status
            FROM organizations o
            LEFT JOIN organization_subscriptions s ON s.organization_id = o.id
            LEFT JOIN plans p ON p.id = s.plan_id
            WHERE o.status != "deleted"
        ')->fetchAll(PDO::FETCH_ASSOC);

        $metrics = [
            'total_organizations' => count($rows),
            'active_paid_subscriptions' => 0,
            'active_trials' => 0,
            'expired_subscriptions' => 0,
            'expired_trials' => 0,
            'expired_paid' => 0,
            'suspended_subscriptions' => 0,
            'canceled_subscriptions' => 0,
            'no_plan_organizations' => 0,
            'pending_subscriptions' => 0,
            'starter_subscribers' => 0,
            'pro_subscribers' => 0,
            'enterprise_subscribers' => 0,
            'monthly_paid_subscriptions' => 0,
            'yearly_paid_subscriptions' => 0
        ];

        foreach ($rows as $row) {
            $cls = AdminBillingService::classifyOrganizationBillingState($row);
            $code = $cls['code'];
            $slug = strtolower((string) ($row['plan_slug'] ?? ''));
            $cycle = strtolower((string) ($row['billing_cycle'] ?? 'monthly'));

            if ($code === 'active_paid' && $cls['is_paid']) {
                $metrics['active_paid_subscriptions']++;
                if ($slug === 'starter') {
                    $metrics['starter_subscribers']++;
                } elseif ($slug === 'pro') {
                    $metrics['pro_subscribers']++;
                } elseif ($slug === 'enterprise') {
                    $metrics['enterprise_subscribers']++;
                }
                if ($cycle === 'yearly') {
                    $metrics['yearly_paid_subscriptions']++;
                } else {
                    $metrics['monthly_paid_subscriptions']++;
                }
            } elseif ($code === 'trialing') {
                $metrics['active_trials']++;
            } elseif ($code === 'expired_trial') {
                $metrics['expired_subscriptions']++;
                $metrics['expired_trials']++;
            } elseif ($code === 'expired_paid') {
                $metrics['expired_subscriptions']++;
                $metrics['expired_paid']++;
            } elseif ($code === 'suspended') {
                if (strtolower((string) ($row['sub_status'] ?? '')) === 'canceled') {
                    $metrics['canceled_subscriptions']++;
                } else {
                    $metrics['suspended_subscriptions']++;
                }
            } elseif ($code === 'pending_payment') {
                $metrics['pending_subscriptions']++;
            } else {
                $metrics['no_plan_organizations']++;
            }
        }

        return $metrics;
    }

    /**
     * Fetch all plans (active and inactive) for Super Admin Plan Management, ordered logically.
     */
    public static function getAllPlans(PDO $pdo): array
    {
        $stmt = $pdo->query('
            SELECT
                p.*,
                (
                    SELECT COUNT(*)
                    FROM organization_subscriptions os
                    JOIN organizations o ON o.id = os.organization_id
                    WHERE os.plan_id = p.id
                      AND o.status != "deleted"
                      AND (
                          (os.status = "active" AND (os.current_period_end IS NULL OR os.current_period_end >= NOW()))
                          OR (os.status = "trialing" AND (os.trial_ends_at IS NULL OR os.trial_ends_at > NOW()))
                          OR (os.status = "canceled" AND os.cancel_at_period_end = 1 AND p.price_paise > 0 AND os.current_period_end IS NOT NULL AND os.current_period_end > NOW())
                      )
                ) AS operational_subscribers
            FROM plans p
            ORDER BY p.sort_order ASC, p.price_inr ASC, p.id ASC
        ');
        $plans = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($plans as &$p) {
            $p['id'] = (int) $p['id'];
            $p['price_inr'] = (float) $p['price_inr'];
            $p['yearly_price_inr'] = (float) ($p['yearly_price_inr'] ?? 0);
            $p['price_paise'] = (int) $p['price_paise'];
            $p['yearly_price_paise'] = (int) ($p['yearly_price_paise'] ?? 0);
            $p['trial_days'] = (int) ($p['trial_days'] ?? 0);
            $p['trial_eligible'] = (bool) ($p['trial_eligible'] ?? false);
            $p['max_agents'] = (int) $p['max_agents'];
            $p['monthly_messages_quota'] = (int) $p['monthly_messages_quota'];
            $p['max_team_members'] = (int) $p['max_team_members'];
            $p['kb_storage_limit_mb'] = (int) $p['kb_storage_limit_mb'];
            $p['allow_widget_customization'] = (bool) ($p['allow_widget_customization'] ?? true);
            $p['allow_lead_capture'] = (bool) ($p['allow_lead_capture'] ?? true);
            $p['allow_human_handover'] = (bool) ($p['allow_human_handover'] ?? false);
            $p['allow_support_tickets'] = (bool) ($p['allow_support_tickets'] ?? false);
            $p['allow_chat_translation'] = (bool) ($p['allow_chat_translation'] ?? false);
            $p['allow_advanced_analytics'] = (bool) ($p['allow_advanced_analytics'] ?? false);
            $p['is_active'] = (bool) ($p['is_active'] ?? true);
            $p['gst_rate_percent'] = (isset($p['gst_rate_percent']) && $p['gst_rate_percent'] !== null && $p['gst_rate_percent'] !== '') ? (float) $p['gst_rate_percent'] : null;
            $p['operational_subscribers'] = (int) ($p['operational_subscribers'] ?? 0);
            if (!empty($p['features']) && is_string($p['features'])) {
                $p['features'] = json_decode($p['features'], true) ?: [];
            } elseif (!is_array($p['features'])) {
                $p['features'] = [];
            }
            $p['feature_flags'] = SubscriptionEntitlementService::getFeatureFlags($p);
        }
        unset($p);

        return $plans;
    }

    /**
     * Authoritative Free Trial configuration & usage summary.
     */
    public static function getTrialConfiguration(PDO $pdo): array
    {
        $stmt = $pdo->query('SELECT * FROM plans WHERE slug = "free" LIMIT 1');
        $freePlan = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($freePlan && !empty($freePlan['features']) && is_string($freePlan['features'])) {
            $freePlan['features'] = json_decode($freePlan['features'], true) ?: [];
        }

        $stats = $pdo->query('
            SELECT
                SUM(CASE WHEN trial_used = 1 THEN 1 ELSE 0 END) AS total_trials_used,
                SUM(CASE WHEN trial_used = 0 AND status != "deleted" THEN 1 ELSE 0 END) AS eligible_orgs_remaining
            FROM organizations
        ')->fetch(PDO::FETCH_ASSOC) ?: [];

        $subStats = $pdo->query('
            SELECT
                SUM(CASE WHEN status = "trialing" AND (trial_ends_at IS NULL OR trial_ends_at > NOW()) THEN 1 ELSE 0 END) AS active_trials,
                SUM(CASE WHEN status = "expired" AND trial_activated_at IS NOT NULL
                         OR (status = "trialing" AND trial_ends_at IS NOT NULL AND trial_ends_at <= NOW()) THEN 1 ELSE 0 END) AS expired_trials
            FROM organization_subscriptions
        ')->fetch(PDO::FETCH_ASSOC) ?: [];

        $trialDays = (int) ($freePlan['trial_days'] ?? 3);

        return [
            'plan_id' => $freePlan ? (int) $freePlan['id'] : null,
            'trial_eligible' => $freePlan ? (bool) ($freePlan['trial_eligible'] ?? false) : false,
            'trial_days' => $trialDays,
            'trial_hours' => $trialDays * 24,
            'max_agents' => (int) ($freePlan['max_agents'] ?? 1),
            'monthly_messages_quota' => (int) ($freePlan['monthly_messages_quota'] ?? 500),
            'max_team_members' => (int) ($freePlan['max_team_members'] ?? 2),
            'kb_storage_limit_mb' => (int) ($freePlan['kb_storage_limit_mb'] ?? 1),
            'feature_flags' => $freePlan ? SubscriptionEntitlementService::getFeatureFlags($freePlan) : [],
            'stats' => [
                'total_trials_used' => (int) ($stats['total_trials_used'] ?? 0),
                'eligible_orgs_remaining' => (int) ($stats['eligible_orgs_remaining'] ?? 0),
                'active_trials' => (int) ($subStats['active_trials'] ?? 0),
                'expired_trials' => (int) ($subStats['expired_trials'] ?? 0)
            ]
        ];
    }

    /**
     * Paginated, filtered, sorted Organization Subscription list using centralized status classification.
     */
    public static function listSubscriptions(PDO $pdo, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));

        $where = ' WHERE o.status != "deleted" ';
        $params = [];

        $q = trim((string) ($filters['q'] ?? $filters['search'] ?? ''));
        if ($q !== '') {
            $like = '%' . self::escapeLike($q) . '%';
            if (ctype_digit(ltrim($q, '#'))) {
                $numId = (int) ltrim($q, '#');
                $where .= ' AND (o.id = ? OR o.name LIKE ? ESCAPE "\\\\" OR o.slug LIKE ? ESCAPE "\\\\") ';
                array_push($params, $numId, $like, $like);
            } else {
                $where .= ' AND (o.name LIKE ? ESCAPE "\\\\" OR o.slug LIKE ? ESCAPE "\\\\") ';
                array_push($params, $like, $like);
            }
        }

        $planSlug = strtolower(trim((string) ($filters['plan_slug'] ?? '')));
        if ($planSlug !== '') {
            $where .= ' AND LOWER(COALESCE(p.slug, "")) = ? ';
            $params[] = $planSlug;
        }

        $planId = (int) ($filters['plan_id'] ?? 0);
        if ($planId > 0) {
            $where .= ' AND s.plan_id = ? ';
            $params[] = $planId;
        }

        $cycle = strtolower(trim((string) ($filters['billing_cycle'] ?? '')));
        if (in_array($cycle, ['monthly', 'yearly'], true)) {
            $where .= ' AND COALESCE(s.billing_cycle, "monthly") = ? ';
            $params[] = $cycle;
        }

        $startDate = self::normalizeDate($filters['start_date'] ?? null);
        $endDate = self::normalizeDate($filters['end_date'] ?? null);
        if ($startDate !== null) {
            $where .= ' AND COALESCE(s.created_at, o.created_at) >= ? ';
            $params[] = "{$startDate} 00:00:00";
        }
        if ($endDate !== null) {
            $where .= ' AND COALESCE(s.created_at, o.created_at) <= ? ';
            $params[] = "{$endDate} 23:59:59";
        }

        $sortMap = [
            'organization_id' => 'o.id',
            'organization_name' => 'o.name',
            'plan_name' => 'COALESCE(p.name, "zzz")',
            'billing_cycle' => 'COALESCE(s.billing_cycle, "monthly")',
            'updated_at' => 'COALESCE(s.updated_at, o.updated_at)',
            'expiry_at' => 'COALESCE(s.trial_ends_at, s.current_period_end, "1970-01-01")',
            'created_at' => 'COALESCE(s.created_at, o.created_at)'
        ];
        $sortKey = strtolower(trim((string) ($filters['sort_by'] ?? 'organization_id')));
        $sortExpr = $sortMap[$sortKey] ?? 'o.id';
        $sortDir = strtoupper(trim((string) ($filters['sort_dir'] ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';

        $sql = "
            SELECT
                o.id AS organization_id,
                o.name AS organization_name,
                o.slug AS organization_slug,
                o.status AS organization_status,
                o.trial_used,
                o.onboarding_completed,
                o.trial_activated_at AS org_trial_activated_at,
                o.created_at AS organization_created_at,
                o.updated_at AS organization_updated_at,
                s.id AS subscription_id,
                s.plan_id,
                s.status AS sub_status,
                s.billing_cycle,
                s.current_period_start,
                s.current_period_end,
                s.cancel_at_period_end,
                s.trial_activated_at,
                s.trial_ends_at,
                s.suspended_at,
                s.suspension_reason,
                s.created_at AS subscription_created_at,
                s.updated_at AS subscription_updated_at,
                p.name AS plan_name,
                p.slug AS plan_slug,
                p.price_paise AS plan_price_paise,
                lp.id AS latest_payment_id,
                lp.razorpay_order_id AS latest_razorpay_order_id,
                lp.razorpay_payment_id AS latest_razorpay_payment_id,
                lp.status AS latest_payment_status,
                ROUND(lp.amount_paise / 100, 2) AS latest_payment_amount,
                lp.currency AS latest_payment_currency
            FROM organizations o
            LEFT JOIN organization_subscriptions s ON s.organization_id = o.id
            LEFT JOIN plans p ON p.id = s.plan_id
            LEFT JOIN billing_payments lp ON lp.id = (
                SELECT bp.id FROM billing_payments bp
                WHERE bp.organization_id = o.id
                ORDER BY bp.id DESC LIMIT 1
            )
            {$where}
            ORDER BY {$sortExpr} {$sortDir}, o.id DESC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $statusFilter = strtolower(trim((string) ($filters['status'] ?? '')));
        $tierFilter = strtolower(trim((string) ($filters['tier_type'] ?? '')));

        $filtered = [];
        foreach ($rawRows as $row) {
            $cls = AdminBillingService::classifyOrganizationBillingState($row);
            $tierType = $cls['is_trial'] ? 'trial' : ($cls['is_paid'] ? 'paid' : 'none');

            // Operational status aligns strictly with SubscriptionEntitlementService
            $isOperational = SubscriptionEntitlementService::isSubscriptionOperational([
                'plan_id' => (int) ($row['plan_id'] ?? 0),
                'status' => $row['sub_status'] ?? 'no_plan',
                'price_paise' => (int) ($row['plan_price_paise'] ?? 0),
                'cancel_at_period_end' => (bool) ($row['cancel_at_period_end'] ?? false),
                'organization_status' => $row['organization_status'] ?? 'active',
                'trial_ends_at' => $row['trial_ends_at'] ?? null,
                'current_period_end' => $row['current_period_end'] ?? null
            ]);

            $row['classification_code'] = $cls['code'];
            $row['classification_label'] = $cls['label'];
            $row['classification_badge'] = $cls['badge'];
            $row['tier_type'] = $tierType;
            $row['is_paid'] = $cls['is_paid'];
            $row['is_trial'] = $cls['is_trial'];
            $row['is_operational'] = $isOperational;
            $row['start_date'] = $row['trial_activated_at'] ?? $row['current_period_start'] ?? null;
            $row['expiry_date'] = $row['trial_ends_at'] ?? $row['current_period_end'] ?? null;
            $row['last_updated'] = $row['subscription_updated_at'] ?? $row['organization_updated_at'];

            if ($statusFilter !== '') {
                if ($statusFilter === 'expired') {
                    if (!in_array($cls['code'], ['expired_trial', 'expired_paid'], true)) {
                        continue;
                    }
                } elseif ($statusFilter === 'canceled') {
                    if (strtolower((string) ($row['sub_status'] ?? '')) !== 'canceled') {
                        continue;
                    }
                } elseif ($statusFilter === 'suspended') {
                    if (strtolower((string) ($row['sub_status'] ?? '')) !== 'suspended') {
                        continue;
                    }
                } elseif ($cls['code'] !== $statusFilter) {
                    continue;
                }
            }

            if ($tierFilter !== '' && $tierFilter !== $tierType) {
                continue;
            }

            $filtered[] = $row;
        }

        $total = count($filtered);
        $offset = ($page - 1) * $perPage;
        $paged = array_slice($filtered, $offset, $perPage);

        return [
            'subscriptions' => $paged,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $perPage))
            ]
        ];
    }

    /**
     * Full single organization subscription inspection (authoritative entitlements, quotas, lifecycle, 3-day deletion eligibility, history).
     */
    public static function getSubscriptionDetail(PDO $pdo, int $organizationId): ?array
    {
        if ($organizationId <= 0) {
            return null;
        }

        $orgStmt = $pdo->prepare('
            SELECT id, name, slug, status, trial_used, onboarding_completed, trial_activated_at, created_at, updated_at
            FROM organizations
            WHERE id = ? AND status != "deleted"
            LIMIT 1
        ');
        $orgStmt->execute([$organizationId]);
        $org = $orgStmt->fetch(PDO::FETCH_ASSOC);
        if (!$org) {
            return null;
        }

        $subStmt = $pdo->prepare('
            SELECT s.*, p.name AS plan_name, p.slug AS plan_slug, p.price_paise AS plan_price_paise, p.price_inr, p.yearly_price_inr
            FROM organization_subscriptions s
            JOIN plans p ON p.id = s.plan_id
            WHERE s.organization_id = ?
            LIMIT 1
        ');
        $subStmt->execute([$organizationId]);
        $subRow = $subStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $payStmt = $pdo->prepare('
            SELECT id, plan_id, razorpay_order_id, razorpay_payment_id, ROUND(amount_paise / 100, 2) AS amount,
                   currency, status, billing_interval, verified_at, created_at
            FROM billing_payments
            WHERE organization_id = ?
            ORDER BY id DESC LIMIT 1
        ');
        $payStmt->execute([$organizationId]);
        $latestPay = $payStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $entitlements = SubscriptionEntitlementService::getEntitlements($pdo, $organizationId);

        $clsRow = array_merge($subRow, [
            'sub_status' => $subRow['status'] ?? '',
            'latest_payment_status' => $latestPay['status'] ?? ''
        ]);
        $classification = AdminBillingService::classifyOrganizationBillingState($clsRow);

        $botsStmt = $pdo->prepare('
            SELECT
                COUNT(*) AS total_bots,
                SUM(CASE WHEN status IN ("active", "processing") THEN 1 ELSE 0 END) AS active_bots,
                SUM(CASE WHEN status IN ("paused", "inactive") THEN 1 ELSE 0 END) AS paused_bots
            FROM bots
            WHERE organization_id = ?
        ');
        $botsStmt->execute([$organizationId]);
        $botsSummary = $botsStmt->fetch(PDO::FETCH_ASSOC) ?: ['total_bots' => 0, 'active_bots' => 0, 'paused_bots' => 0];

        // 3-day deletion eligibility calculation (matching Admin Deletion Queue)
        $deletionEligibility = [
            'is_suspended' => ($org['status'] === 'suspended'),
            'cooling_days' => self::DELETION_COOLING_DAYS,
            'suspended_at' => $subRow['suspended_at'] ?? null,
            'eligible_for_deletion' => false,
            'eligible_at' => null,
            'auto_deletion_enabled' => false
        ];
        if ($org['status'] === 'suspended') {
            $suspStr = self::resolveAuthoritativeSuspensionTime($pdo, $organizationId, $subRow['suspended_at'] ?? null);
            $suspTs = $suspStr ? strtotime((string) $suspStr) : 0;
            $eligibleTs = $suspTs ? ($suspTs + (self::DELETION_COOLING_DAYS * 86400)) : null;
            $deletionEligibility['suspended_at'] = $suspStr ? date('Y-m-d H:i:s', $suspTs) : null;
            $deletionEligibility['eligible_at'] = $eligibleTs ? date('Y-m-d H:i:s', $eligibleTs) : null;
            $deletionEligibility['eligible_for_deletion'] = ($eligibleTs && time() >= $eligibleTs);
        }

        // Lifecycle capabilities (strict payment protection: no arbitrary unpaid paid activation!)
        $hasValidCapturedPaid = false;
        if (!empty($subRow['plan_price_paise']) && (int) $subRow['plan_price_paise'] > 0 && !empty($subRow['current_period_end']) && strtotime((string) $subRow['current_period_end']) > time()) {
            $capChk = $pdo->prepare('SELECT id FROM billing_payments WHERE organization_id = ? AND status = "captured" LIMIT 1');
            $capChk->execute([$organizationId]);
            $hasValidCapturedPaid = (bool) $capChk->fetchColumn();
        }
        $hasActiveNonExpiredTrial = !empty($subRow['trial_ends_at']) && strtotime((string) $subRow['trial_ends_at']) > time();

        $canSuspend = !empty($subRow['id']) && !in_array($subRow['status'] ?? '', ['suspended'], true);
        $canReactivate = !empty($subRow['id']) && in_array($subRow['status'] ?? '', ['suspended', 'canceled'], true) && ($hasValidCapturedPaid || $hasActiveNonExpiredTrial);
        $canCancel = !empty($subRow['id']) && in_array($subRow['status'] ?? '', ['active', 'trialing', 'past_due'], true);

        $history = self::listSubscriptionHistory($pdo, ['organization_id' => $organizationId, 'per_page' => 25]);

        return [
            'organization' => [
                'id' => (int) $org['id'],
                'name' => $org['name'],
                'slug' => $org['slug'],
                'status' => $org['status'],
                'trial_used' => (bool) $org['trial_used'],
                'onboarding_completed' => (bool) $org['onboarding_completed'],
                'trial_activated_at' => $org['trial_activated_at'],
                'created_at' => $org['created_at']
            ],
            'classification' => $classification,
            'subscription' => $entitlements['subscription'],
            'plan' => $subRow ? [
                'id' => (int) ($subRow['plan_id'] ?? 0),
                'name' => $subRow['plan_name'] ?? null,
                'slug' => $subRow['plan_slug'] ?? null,
                'price_inr' => (float) ($subRow['price_inr'] ?? 0),
                'yearly_price_inr' => (float) ($subRow['yearly_price_inr'] ?? 0)
            ] : null,
            'trial' => $entitlements['trial'],
            'quotas' => $entitlements['quotas'],
            'features' => $entitlements['features'],
            'bots' => [
                'total' => (int) ($botsSummary['total_bots'] ?? 0),
                'active' => (int) ($botsSummary['active_bots'] ?? 0),
                'paused' => (int) ($botsSummary['paused_bots'] ?? 0)
            ],
            'latest_payment' => $latestPay,
            'deletion_eligibility' => $deletionEligibility,
            'available_actions' => [
                'can_suspend' => $canSuspend,
                'can_reactivate' => $canReactivate,
                'can_cancel' => $canCancel,
                'reactivate_block_reason' => (!$canReactivate && in_array($subRow['status'] ?? '', ['suspended', 'canceled'], true))
                    ? 'Paid subscription requires a verified captured payment and non-expired period; expired trials require paid checkout.'
                    : null
            ],
            'history' => $history['events']
        ];
    }

    /**
     * Strict pre-cast validation for plan GST rate configuration.
     * Distinguishes between omitted key (preserves valid stored rate) vs invalid supplied value (fails closed).
     */
    public static function validateGstRateConfig(array $input, array $existing): float
    {
        if (array_key_exists('gst_rate_percent', $input)) {
            $rawInput = $input['gst_rate_percent'];
            if ($rawInput === null || (is_string($rawInput) && trim($rawInput) === '')) {
                throw new InvalidArgumentException('GST rate percentage cannot be null or empty.');
            }
            if (!is_numeric($rawInput)) {
                throw new InvalidArgumentException('GST rate must be a numeric value between 0% and 100%.');
            }
            $num = (float) $rawInput;
            if (!is_finite($num) || $num < 0.0 || $num > 100.0) {
                throw new InvalidArgumentException('GST rate must be a finite number between 0% and 100%.');
            }
            return round($num, 2);
        }

        // Key is completely omitted from payload: validate and preserve existing stored rate
        $storedRate = $existing['gst_rate_percent'] ?? null;
        if ($storedRate === null || (is_string($storedRate) && trim($storedRate) === '') || !is_numeric($storedRate)) {
            throw new InvalidArgumentException("GST rate is not configured for plan '{$existing['name']}'. Rate must be explicitly specified between 0% and 100%.");
        }
        $numStored = (float) $storedRate;
        if (!is_finite($numStored) || $numStored < 0.0 || $numStored > 100.0) {
            throw new InvalidArgumentException("Stored GST rate ({$storedRate}%) for plan '{$existing['name']}' is invalid. Rate must be between 0% and 100%.");
        }
        return round($numStored, 2);
    }

    /**
     * Transactionally update Starter/Pro/Enterprise/Free plan pricing, quotas & feature permissions.
     * Never modifies existing trial_used, historical invoices, historical payments, or existing period dates.
     */
    public static function updatePlanConfiguration(PDO $pdo, int $adminId, array $input): array
    {
        $planId = (int) ($input['plan_id'] ?? 0);
        if ($planId <= 0) {
            throw new InvalidArgumentException('Valid plan_id is required.');
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM plans WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([$planId]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                throw new RuntimeException('Plan not found.', 404);
            }

            $slug = strtolower((string) $existing['slug']);
            $name = isset($input['name']) ? trim((string) $input['name']) : (string) $existing['name'];
            $description = array_key_exists('description', $input) ? trim((string) $input['description']) : (string) ($existing['description'] ?? '');
            $priceInr = isset($input['price_inr']) ? (float) $input['price_inr'] : (float) $existing['price_inr'];
            $yearlyPriceInr = isset($input['yearly_price_inr']) ? (float) $input['yearly_price_inr'] : (float) $existing['yearly_price_inr'];
            $maxAgents = isset($input['max_agents']) ? (int) $input['max_agents'] : (int) $existing['max_agents'];
            $monthlyMessages = isset($input['monthly_messages_quota']) ? (int) $input['monthly_messages_quota'] : (int) $existing['monthly_messages_quota'];
            $maxTeamMembers = isset($input['max_team_members']) ? (int) $input['max_team_members'] : (int) $existing['max_team_members'];
            $kbStorageMb = isset($input['kb_storage_limit_mb']) ? (int) $input['kb_storage_limit_mb'] : (int) $existing['kb_storage_limit_mb'];
            // Strict pre-cast GST rate validation
            $gstRate = self::validateGstRateConfig($input, $existing);

            $isActive = array_key_exists('is_active', $input) ? (int) (bool) $input['is_active'] : (int) $existing['is_active'];

            if ($name === '' || mb_strlen($name) > 100) {
                throw new InvalidArgumentException('Plan name must be between 1 and 100 characters.');
            }
            if ($priceInr < 0 || $yearlyPriceInr < 0) {
                throw new InvalidArgumentException('Plan prices cannot be negative.');
            }
            if ($maxAgents < -1 || $maxAgents === 0 || $monthlyMessages < -1 || $maxTeamMembers < -1 || $maxTeamMembers === 0 || $kbStorageMb < -1) {
                throw new InvalidArgumentException('Invalid quota values. Use positive numbers or -1 for unlimited.');
            }

            if ($slug === 'free') {
                $priceInr = 0.0;
                $yearlyPriceInr = 0.0;
                $trialDays = isset($input['trial_days']) ? (int) $input['trial_days'] : (int) $existing['trial_days'];
                $trialEligible = array_key_exists('trial_eligible', $input) ? (int) (bool) $input['trial_eligible'] : (int) $existing['trial_eligible'];
                if ($trialDays < 1 || $trialDays > self::MAX_TRIAL_DAYS) {
                    throw new InvalidArgumentException('Trial duration must be between 1 and ' . self::MAX_TRIAL_DAYS . ' days.');
                }
            } else {
                // Paid Starter/Pro/Enterprise plans NEVER receive free trials
                $trialDays = 0;
                $trialEligible = 0;
            }

            $allowWidget = array_key_exists('allow_widget_customization', $input) ? (int) (bool) $input['allow_widget_customization'] : (int) $existing['allow_widget_customization'];
            $allowLead = array_key_exists('allow_lead_capture', $input) ? (int) (bool) $input['allow_lead_capture'] : (int) $existing['allow_lead_capture'];
            $allowHandover = array_key_exists('allow_human_handover', $input) ? (int) (bool) $input['allow_human_handover'] : (int) $existing['allow_human_handover'];
            $allowTickets = array_key_exists('allow_support_tickets', $input) ? (int) (bool) $input['allow_support_tickets'] : (int) $existing['allow_support_tickets'];
            $allowTranslation = array_key_exists('allow_chat_translation', $input) ? (int) (bool) $input['allow_chat_translation'] : (int) $existing['allow_chat_translation'];
            $allowAnalytics = array_key_exists('allow_advanced_analytics', $input) ? (int) (bool) $input['allow_advanced_analytics'] : (int) $existing['allow_advanced_analytics'];

            $featuresJson = null;
            if (array_key_exists('features', $input) && is_array($input['features'])) {
                $featuresJson = json_encode($input['features']);
            }

            $upd = $pdo->prepare('
                UPDATE plans
                SET name = ?,
                    description = ?,
                    price_inr = ?,
                    yearly_price_inr = ?,
                    price_paise = ?,
                    yearly_price_paise = ?,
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
                    gst_rate_percent = ?,
                    is_active = ?,
                    updated_at = NOW()
                WHERE id = ?
            ');
            $upd->execute([
                $name,
                $description,
                $priceInr,
                $yearlyPriceInr,
                (int) round($priceInr * 100),
                (int) round($yearlyPriceInr * 100),
                $trialDays,
                $trialEligible,
                $maxAgents,
                $monthlyMessages,
                $maxTeamMembers,
                $kbStorageMb,
                $featuresJson,
                $allowWidget,
                $allowLead,
                $allowHandover,
                $allowTickets,
                $allowTranslation,
                $allowAnalytics,
                $gstRate,
                $isActive,
                $planId
            ]);

            $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_update_plan_config", "plan", ?, ?, ?, NOW())
            ')->execute([
                $planId,
                json_encode([
                    'admin_id' => $adminId,
                    'plan_slug' => $slug,
                    'previous' => [
                        'price_inr' => (float) $existing['price_inr'],
                        'yearly_price_inr' => (float) $existing['yearly_price_inr'],
                        'gst_rate_percent' => (isset($existing['gst_rate_percent']) && $existing['gst_rate_percent'] !== null && $existing['gst_rate_percent'] !== '') ? (float) $existing['gst_rate_percent'] : null,
                        'max_agents' => (int) $existing['max_agents'],
                        'monthly_messages_quota' => (int) $existing['monthly_messages_quota'],
                        'kb_storage_limit_mb' => (int) $existing['kb_storage_limit_mb'],
                        'trial_days' => (int) $existing['trial_days'],
                        'trial_eligible' => (bool) $existing['trial_eligible']
                    ],
                    'new' => [
                        'price_inr' => $priceInr,
                        'yearly_price_inr' => $yearlyPriceInr,
                        'gst_rate_percent' => $gstRate,
                        'max_agents' => $maxAgents,
                        'monthly_messages_quota' => $monthlyMessages,
                        'kb_storage_limit_mb' => $kbStorageMb,
                        'trial_days' => $trialDays,
                        'trial_eligible' => (bool) $trialEligible
                    ]
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            $pdo->commit();
            foreach (self::getAllPlans($pdo) as $p) {
                if ((int) $p['id'] === $planId) {
                    return $p;
                }
            }
            return ['id' => $planId, 'plan_id' => $planId, 'slug' => $slug, 'name' => $name];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Update Free Trial eligibility/duration policy for future eligible activations only.
     * Strictly never modifies existing organizations.trial_used or extends active/expired trials.
     */
    public static function updateTrialConfiguration(PDO $pdo, int $adminId, array $input): array
    {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->query('SELECT * FROM plans WHERE slug = "free" LIMIT 1 FOR UPDATE');
            $freePlan = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$freePlan) {
                throw new RuntimeException('Free plan configuration not found.', 404);
            }

            $trialEligible = array_key_exists('trial_eligible', $input)
                ? (int) (bool) $input['trial_eligible']
                : (int) $freePlan['trial_eligible'];
            $trialDays = isset($input['trial_days']) ? (int) $input['trial_days'] : (int) $freePlan['trial_days'];

            if ($trialDays < 1 || $trialDays > self::MAX_TRIAL_DAYS) {
                throw new InvalidArgumentException('Trial duration must be between 1 and ' . self::MAX_TRIAL_DAYS . ' days.');
            }

            $maxAgents = isset($input['max_agents']) ? (int) $input['max_agents'] : (int) $freePlan['max_agents'];
            $monthlyMessages = isset($input['monthly_messages_quota']) ? (int) $input['monthly_messages_quota'] : (int) $freePlan['monthly_messages_quota'];
            $maxTeamMembers = isset($input['max_team_members']) ? (int) $input['max_team_members'] : (int) $freePlan['max_team_members'];
            $kbStorageMb = isset($input['kb_storage_limit_mb']) ? (int) $input['kb_storage_limit_mb'] : (int) $freePlan['kb_storage_limit_mb'];

            if ($maxAgents < -1 || $maxAgents === 0 || $monthlyMessages < 0 || $maxTeamMembers < 1 || $kbStorageMb < 0) {
                throw new InvalidArgumentException('Invalid trial quota values provided.');
            }

            $allowWidget = array_key_exists('allow_widget_customization', $input) ? (int) (bool) $input['allow_widget_customization'] : (int) $freePlan['allow_widget_customization'];
            $allowLead = array_key_exists('allow_lead_capture', $input) ? (int) (bool) $input['allow_lead_capture'] : (int) $freePlan['allow_lead_capture'];
            $allowHandover = array_key_exists('allow_human_handover', $input) ? (int) (bool) $input['allow_human_handover'] : (int) $freePlan['allow_human_handover'];
            $allowTickets = array_key_exists('allow_support_tickets', $input) ? (int) (bool) $input['allow_support_tickets'] : (int) $freePlan['allow_support_tickets'];
            $allowTranslation = array_key_exists('allow_chat_translation', $input) ? (int) (bool) $input['allow_chat_translation'] : (int) $freePlan['allow_chat_translation'];
            $allowAnalytics = array_key_exists('allow_advanced_analytics', $input) ? (int) (bool) $input['allow_advanced_analytics'] : (int) $freePlan['allow_advanced_analytics'];

            $pdo->prepare('
                UPDATE plans
                SET trial_eligible = ?,
                    trial_days = ?,
                    max_agents = ?,
                    monthly_messages_quota = ?,
                    max_team_members = ?,
                    kb_storage_limit_mb = ?,
                    allow_widget_customization = ?,
                    allow_lead_capture = ?,
                    allow_human_handover = ?,
                    allow_support_tickets = ?,
                    allow_chat_translation = ?,
                    allow_advanced_analytics = ?,
                    updated_at = NOW()
                WHERE id = ?
            ')->execute([
                $trialEligible,
                $trialDays,
                $maxAgents,
                $monthlyMessages,
                $maxTeamMembers,
                $kbStorageMb,
                $allowWidget,
                $allowLead,
                $allowHandover,
                $allowTickets,
                $allowTranslation,
                $allowAnalytics,
                (int) $freePlan['id']
            ]);

            $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (NULL, NULL, "admin_update_trial_config", "plan", ?, ?, ?, NOW())
            ')->execute([
                (int) $freePlan['id'],
                json_encode([
                    'admin_id' => $adminId,
                    'previous_trial_eligible' => (bool) $freePlan['trial_eligible'],
                    'new_trial_eligible' => (bool) $trialEligible,
                    'previous_trial_days' => (int) $freePlan['trial_days'],
                    'new_trial_days' => $trialDays,
                    'applies_to' => 'future_eligible_activations_only',
                    'existing_trial_used_preserved' => true
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            $pdo->commit();
            return self::getTrialConfiguration($pdo);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Perform safe audited subscription lifecycle mutations (suspend, reactivate, cancel) with strict payment guards.
     */
    public static function performLifecycleAction(PDO $pdo, int $adminId, array $input): array
    {
        $organizationId = (int) ($input['organization_id'] ?? 0);
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        $reason = trim((string) ($input['reason'] ?? ''));

        if ($organizationId <= 0) {
            throw new InvalidArgumentException('Valid organization_id is required.');
        }

        if (!in_array($action, ['suspend', 'reactivate', 'cancel'], true)) {
            throw new InvalidArgumentException('Unsupported lifecycle action. Arbitrary paid activation or trial reset is prohibited.');
        }

        if (in_array($action, ['suspend', 'cancel'], true) && mb_strlen($reason) < 3) {
            throw new InvalidArgumentException('Please provide an administrative reason (minimum 3 characters).');
        }

        $pdo->beginTransaction();
        try {
            $orgStmt = $pdo->prepare('SELECT id, name, status FROM organizations WHERE id = ? LIMIT 1 FOR UPDATE');
            $orgStmt->execute([$organizationId]);
            $org = $orgStmt->fetch(PDO::FETCH_ASSOC);
            if (!$org || $org['status'] === 'deleted') {
                throw new RuntimeException('Organization not found or already deleted.', 404);
            }

            $subStmt = $pdo->prepare('
                SELECT s.*, p.name AS plan_name, p.slug AS plan_slug, p.price_paise AS plan_price_paise
                FROM organization_subscriptions s
                JOIN plans p ON p.id = s.plan_id
                WHERE s.organization_id = ?
                LIMIT 1
                FOR UPDATE
            ');
            $subStmt->execute([$organizationId]);
            $sub = $subStmt->fetch(PDO::FETCH_ASSOC);
            if (!$sub) {
                throw new RuntimeException('Organization has no subscription record to modify.', 400);
            }

            $subId = (int) $sub['id'];
            $prevStatus = (string) $sub['status'];
            $newStatus = $prevStatus;

            if ($action === 'suspend') {
                if ($prevStatus === 'suspended') {
                    throw new RuntimeException('Subscription is already suspended.', 400);
                }
                $newStatus = 'suspended';
                $pdo->prepare('
                    UPDATE organization_subscriptions
                    SET status = "suspended", suspended_at = NOW(), suspension_reason = ?, updated_at = NOW()
                    WHERE id = ?
                ')->execute([$reason, $subId]);

                $pdo->prepare('UPDATE organizations SET status = "suspended", updated_at = NOW() WHERE id = ?')
                    ->execute([$organizationId]);

                // Pause active/processing bots safely while preserving all tenant data
                $pdo->prepare('UPDATE bots SET status = "paused", updated_at = NOW() WHERE organization_id = ? AND status IN ("active", "processing")')
                    ->execute([$organizationId]);

                $auditAction = 'admin_suspend_subscription';
            } elseif ($action === 'cancel') {
                if ($prevStatus === 'canceled') {
                    throw new RuntimeException('Subscription is already canceled.', 400);
                }
                $newStatus = 'canceled';
                $pdo->prepare('
                    UPDATE organization_subscriptions
                    SET status = "canceled", cancel_at_period_end = 1, suspension_reason = ?, updated_at = NOW()
                    WHERE id = ?
                ')->execute([$reason, $subId]);

                $auditAction = 'admin_cancel_subscription';
            } else {
                // reactivate: strictly enforce payment / non-expired trial eligibility
                if (!in_array($prevStatus, ['suspended', 'canceled'], true)) {
                    throw new RuntimeException("Cannot reactivate subscription from current status '{$prevStatus}'.", 400);
                }

                $isPaidPlan = ((int) $sub['plan_price_paise']) > 0;
                $periodValid = !empty($sub['current_period_end']) && strtotime((string) $sub['current_period_end']) > time();
                $trialValid = !empty($sub['trial_ends_at']) && strtotime((string) $sub['trial_ends_at']) > time();

                if ($isPaidPlan) {
                    $capStmt = $pdo->prepare('SELECT id FROM billing_payments WHERE organization_id = ? AND status = "captured" LIMIT 1');
                    $capStmt->execute([$organizationId]);
                    $hasCaptured = (bool) $capStmt->fetchColumn();
                    if (!$hasCaptured || !$periodValid) {
                        throw new RuntimeException('Cannot reactivate paid subscription without a verified captured payment and non-expired billing period.', 400);
                    }
                    $newStatus = 'active';
                } else {
                    if (!$trialValid) {
                        throw new RuntimeException('Cannot reactivate an expired free trial. Customer must complete paid plan checkout.', 400);
                    }
                    $newStatus = 'trialing';
                }

                $pdo->prepare('
                    UPDATE organization_subscriptions
                    SET status = ?, suspended_at = NULL, suspension_reason = NULL, cancel_at_period_end = 0, updated_at = NOW()
                    WHERE id = ?
                ')->execute([$newStatus, $subId]);

                $pdo->prepare('UPDATE organizations SET status = "active", updated_at = NOW() WHERE id = ?')
                    ->execute([$organizationId]);

                // Re-enable paused bots cleanly up to plan limit inside commit
                $pdo->prepare('UPDATE bots SET status = "active", updated_at = NOW() WHERE organization_id = ? AND status = "paused" ORDER BY id ASC')
                    ->execute([$organizationId]);

                $auditAction = 'admin_reactivate_subscription';
            }

            $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, NULL, ?, "organization_subscriptions", ?, ?, ?, NOW())
            ')->execute([
                $organizationId,
                $auditAction,
                $subId,
                json_encode([
                    'admin_id' => $adminId,
                    'plan_id' => (int) $sub['plan_id'],
                    'plan_name' => $sub['plan_name'],
                    'previous_status' => $prevStatus,
                    'new_status' => $newStatus,
                    'billing_cycle' => $sub['billing_cycle'],
                    'reason' => $reason !== '' ? $reason : 'Administrative lifecycle reactivation'
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            $pdo->commit();

            // Centralized agent quota reconciliation after commit
            if ($action === 'reactivate') {
                SubscriptionEntitlementService::reconcileActiveAgents($pdo, $organizationId);
            }

            return [
                'organization_id' => $organizationId,
                'subscription_id' => $subId,
                'previous_status' => $prevStatus,
                'new_status' => $newStatus
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Resolves the authoritative suspension timestamp for an organization.
     * 1. Primary: organization_subscriptions.suspended_at
     * 2. Secondary fallback: latest immutable audit_logs suspension record
     * Note: organizations.updated_at is strictly NOT used because MySQL ON UPDATE CURRENT_TIMESTAMP
     * causes unrelated profile edits to erroneously reset the 72-hour cooling-off window.
     */
    public static function resolveAuthoritativeSuspensionTime(PDO $pdo, int $organizationId, ?string $subSuspendedAt = null): ?string {
        if (!empty($subSuspendedAt)) {
            return $subSuspendedAt;
        }

        // Check subscription record if not passed
        $stmtSub = $pdo->prepare('SELECT suspended_at FROM organization_subscriptions WHERE organization_id = ? LIMIT 1');
        $stmtSub->execute([$organizationId]);
        $dbSuspAt = $stmtSub->fetchColumn();
        if (!empty($dbSuspAt)) {
            return (string)$dbSuspAt;
        }

        // Secondary fallback: Immutable audit_logs entry
        $stmtAudit = $pdo->prepare('
            SELECT created_at 
            FROM audit_logs 
            WHERE organization_id = ? AND (action = "admin_tenant_suspended" OR action = "admin_subscription_suspended" OR action LIKE "%suspend%")
            ORDER BY id DESC LIMIT 1
        ');
        $stmtAudit->execute([$organizationId]);
        $auditSuspAt = $stmtAudit->fetchColumn();
        if (!empty($auditSuspAt)) {
            return (string)$auditSuspAt;
        }

        return null;
    }

    /**
     * Safe period-end calculator that prevents month-end and leap-year date overflow.
     * Preserves exact start time and clips to the last valid day of the target month.
     * E.g. Jan 31 -> Feb 28 (or Feb 29 in leap year), Feb 29 -> Feb 28 (in non-leap year).
     */
    public static function calculatePeriodEnd(\DateTimeInterface $start, string $cycle): string {
        $y = (int)$start->format('Y');
        $m = (int)$start->format('n');
        $d = (int)$start->format('j');
        $time = $start->format('H:i:s');
        if ($cycle === 'yearly') {
            $targetY = $y + 1;
            $targetM = $m;
        } else {
            $targetY = ($m === 12) ? $y + 1 : $y;
            $targetM = ($m === 12) ? 1 : $m + 1;
        }
        $daysInTarget = (int)date('t', strtotime(sprintf('%04d-%02d-01', $targetY, $targetM)));
        $clippedDay = min($d, $daysInTarget);
        return sprintf('%04d-%02d-%02d %s', $targetY, $targetM, $clippedDay, $time);
    }

    /**
     * Administrative override to change a tenant's subscription plan and billing cycle.
     * Strictly administrative: does NOT process payment, invoke Razorpay, or issue a paid invoice.
     * Captures authoritative financial plan-value breakdown in audit logs for accounting transparency.
     */
    public static function changeTenantPlan(
        PDO $pdo,
        int $adminId,
        int $organizationId,
        int $planId,
        string $billingCycle = 'monthly',
        bool $reactivateSuspended = false,
        string $reactivationReason = ''
    ): array {
        if ($adminId <= 0) {
            throw new InvalidArgumentException('Valid admin ID is required.');
        }
        if ($organizationId <= 0) {
            throw new InvalidArgumentException('Valid organization ID is required.');
        }
        if ($planId <= 0) {
            throw new InvalidArgumentException('Valid plan ID is required.');
        }

        $cycle = strtolower(trim($billingCycle));
        if (!in_array($cycle, ['monthly', 'yearly'], true)) {
            throw new InvalidArgumentException('Invalid billing cycle. Must be monthly or yearly.');
        }

        // Authoritative plan lookup
        $stmtPlan = $pdo->prepare('
            SELECT id, name, slug, price_inr, yearly_price_inr, price_paise, yearly_price_paise, gst_rate_percent, max_agents, is_active
            FROM plans
            WHERE id = ?
            LIMIT 1
        ');
        $stmtPlan->execute([$planId]);
        $plan = $stmtPlan->fetch(PDO::FETCH_ASSOC);
        if (!$plan) {
            throw new InvalidArgumentException('Invalid plan ID.');
        }
        if (empty($plan['is_active'])) {
            throw new InvalidArgumentException('Selected plan is inactive.');
        }

        // Step 5A Requirement 1: Free plan must NEVER become permanent active access
        if ($plan['slug'] === 'free' || (float)$plan['price_inr'] <= 0) {
            throw new InvalidArgumentException('The Free plan cannot be assigned as an active subscription. Free access is available only as a time-bound 72-hour trial.');
        }

        if ($cycle === 'yearly' && (float)($plan['yearly_price_inr'] ?? 0) <= 0) {
            throw new InvalidArgumentException("Annual billing is not configured for the {$plan['name']} plan. Please select monthly billing.");
        }

        $pdo->beginTransaction();
        try {
            // Organization check with lock
            $stmtOrg = $pdo->prepare('SELECT id, name, slug, status, updated_at FROM organizations WHERE id = ? LIMIT 1 FOR UPDATE');
            $stmtOrg->execute([$organizationId]);
            $org = $stmtOrg->fetch(PDO::FETCH_ASSOC);
            if (!$org || $org['status'] === 'deleted') {
                throw new RuntimeException('Tenant organization not found or deleted.', 404);
            }

            // Existing subscription check with lock
            $stmtSub = $pdo->prepare('
                SELECT s.*, p.name AS prev_plan_name, p.slug AS prev_plan_slug
                FROM organization_subscriptions s
                LEFT JOIN plans p ON p.id = s.plan_id
                WHERE s.organization_id = ?
                LIMIT 1
                FOR UPDATE
            ');
            $stmtSub->execute([$organizationId]);
            $prevSub = $stmtSub->fetch(PDO::FETCH_ASSOC);

            // Step 5A Requirement 2: Suspended / Deletion-Eligible Tenant Safety
            $isOrgSuspended = ($org['status'] === 'suspended');
            $isSubSuspended = ($prevSub && $prevSub['status'] === 'suspended');
            $isSuspended = $isOrgSuspended || $isSubSuspended;

            // Check if tenant has pending deletion request
            $stmtPendingDel = $pdo->prepare('SELECT COUNT(*) FROM organization_deletion_requests WHERE organization_id = ? AND status = "pending"');
            $stmtPendingDel->execute([$organizationId]);
            $hasPendingDeletion = ((int)$stmtPendingDel->fetchColumn()) > 0;

            // Check if tenant is deletion-eligible (suspended for >= 72 hours)
            $suspendedAtStr = self::resolveAuthoritativeSuspensionTime($pdo, $organizationId, $prevSub['suspended_at'] ?? null);
            $secondsSuspended = ($isSuspended && $suspendedAtStr) ? (time() - strtotime($suspendedAtStr)) : 0;
            $isDeletionEligible = ($secondsSuspended >= 3 * 86400);

            if (($hasPendingDeletion || $isDeletionEligible) && $reactivateSuspended) {
                throw new RuntimeException('Tenant is currently in the Deletion Approval Queue. Account deletion must be resolved in the Deletion Approval Queue before reactivation.', 400);
            }

            // Clean reactivation reason if reactivation requested
            $cleanReactivationReason = trim($reactivationReason);
            if ($isSuspended && $reactivateSuspended) {
                if (strlen($cleanReactivationReason) < 5) {
                    throw new InvalidArgumentException('A valid reactivation reason (minimum 5 characters) is required to reactivate a suspended tenant.');
                }
            }

            // Compute authoritative financial breakdown (GST-exclusive base pricing)
            $grossValue = ($cycle === 'yearly') ? (float)$plan['yearly_price_inr'] : (float)$plan['price_inr'];
            if (!array_key_exists('gst_rate_percent', $plan) || $plan['gst_rate_percent'] === null) {
                throw new InvalidArgumentException("GST rate is not configured for plan '{$plan['name']}'.");
            }
            $gstRate = (float)$plan['gst_rate_percent'];
            if ($gstRate < 0.0 || $gstRate > 100.0) {
                throw new InvalidArgumentException("Invalid GST rate ({$gstRate}%) configured for plan '{$plan['name']}'. Rate must be between 0% and 100%.");
            }
            $baseAmount = $grossValue;
            $gstAmount = round($baseAmount * ($gstRate / 100), 2);
            $totalValue = round($baseAmount + $gstAmount, 2);

            $now = date('Y-m-d H:i:s');
            // Step 5A Requirement 4: Overflow-safe period calculation
            $periodEnd = self::calculatePeriodEnd(new \DateTime($now), $cycle);

            // Determine target statuses
            if ($isSuspended && !$reactivateSuspended) {
                // Tenant remains suspended; update plan and period but do NOT reactivate
                $targetSubStatus = 'suspended';
                $preserveSuspendedAt = true;
            } else {
                $targetSubStatus = 'active';
                $preserveSuspendedAt = false;
            }

            if ($prevSub) {
                if ($preserveSuspendedAt) {
                    $updStmt = $pdo->prepare('
                        UPDATE organization_subscriptions
                        SET plan_id = ?,
                            billing_cycle = ?,
                            status = "suspended",
                            current_period_start = ?,
                            current_period_end = ?,
                            cancel_at_period_end = 0,
                            updated_at = NOW()
                        WHERE organization_id = ?
                    ');
                    $updStmt->execute([$planId, $cycle, $now, $periodEnd, $organizationId]);
                } else {
                    $updStmt = $pdo->prepare('
                        UPDATE organization_subscriptions
                        SET plan_id = ?,
                            billing_cycle = ?,
                            status = "active",
                            current_period_start = ?,
                            current_period_end = ?,
                            suspended_at = NULL,
                            suspension_reason = NULL,
                            cancel_at_period_end = 0,
                            updated_at = NOW()
                        WHERE organization_id = ?
                    ');
                    $updStmt->execute([$planId, $cycle, $now, $periodEnd, $organizationId]);
                }
            } else {
                $insStmt = $pdo->prepare('
                    INSERT INTO organization_subscriptions (
                        organization_id, plan_id, billing_cycle, status,
                        current_period_start, current_period_end, created_at, updated_at
                    ) VALUES (
                        ?, ?, ?, ?, ?, ?, NOW(), NOW()
                    )
                ');
                $insStmt->execute([$organizationId, $planId, $cycle, $targetSubStatus, $now, $periodEnd]);
            }

            // Organization table status update
            $reactivated = false;
            if ($isSuspended) {
                if ($reactivateSuspended) {
                    $pdo->prepare('UPDATE organizations SET status = "active", updated_at = NOW() WHERE id = ?')->execute([$organizationId]);
                    $reactivated = true;
                }
                // If not reactivateSuspended, organization remains suspended
            } elseif ($org['status'] === 'inactive') {
                $pdo->prepare('UPDATE organizations SET status = "active", updated_at = NOW() WHERE id = ?')->execute([$organizationId]);
                $reactivated = true;
            }

            // Step 5A Requirement 3: Paused AI Agent Restoration
            // Database schema does not track pause_reason in bots table.
            // Automatic restoration is omitted to avoid inadvertently unpausing manually paused bots.

            // Structured audit log with full financial context & reactivation metadata
            $auditStmt = $pdo->prepare('
                INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
                VALUES (?, NULL, "admin_tenant_change_plan", "organization_subscriptions", ?, ?, ?, NOW())
            ');
            $auditStmt->execute([
                $organizationId,
                $organizationId,
                json_encode([
                    'admin_id' => $adminId,
                    'action' => 'admin_tenant_change_plan',
                    'previous_plan' => [
                        'plan_id' => $prevSub ? (int)$prevSub['plan_id'] : null,
                        'plan_name' => $prevSub ? $prevSub['prev_plan_name'] : null,
                        'plan_slug' => $prevSub ? $prevSub['prev_plan_slug'] : null,
                        'billing_cycle' => $prevSub ? $prevSub['billing_cycle'] : null,
                        'status' => $prevSub ? $prevSub['status'] : null
                    ],
                    'new_plan' => [
                        'plan_id' => (int)$plan['id'],
                        'plan_name' => $plan['name'],
                        'plan_slug' => $plan['slug']
                    ],
                    'billing_cycle' => $cycle,
                    'suspended_before' => $isSuspended,
                    'reactivated' => $reactivated,
                    'reactivation_reason' => $reactivated ? $cleanReactivationReason : null,
                    'financial_breakdown' => [
                        'base_amount' => $baseAmount,
                        'gst_rate_percent' => $gstRate,
                        'gst_amount' => $gstAmount,
                        'gross_plan_value' => $totalValue,
                        'currency' => 'INR',
                        'is_administrative_override' => true
                    ]
                ]),
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            $pdo->commit();

            return [
                'success' => true,
                'message' => "Tenant plan changed to {$plan['name']} (" . ucfirst($cycle) . ")" . ($reactivated ? ' and reactivated' : ($isSuspended ? ' (tenant remains suspended)' : '')),
                'financial_breakdown' => [
                    'plan_id' => (int)$plan['id'],
                    'plan_name' => $plan['name'],
                    'plan_slug' => $plan['slug'],
                    'billing_cycle' => $cycle,
                    'gross_price' => $grossValue,
                    'gross_plan_value' => $totalValue,
                    'base_amount' => $baseAmount,
                    'gst_rate_percent' => $gstRate,
                    'tax_amount' => $gstAmount,
                    'gst_amount' => $gstAmount,
                    'total_value' => $totalValue,
                    'currency' => 'INR'
                ],
                'plan' => [
                    'id' => (int)$plan['id'],
                    'name' => $plan['name'],
                    'slug' => $plan['slug'],
                    'billing_cycle' => $cycle,
                    'base_amount' => $baseAmount,
                    'gst_rate_percent' => $gstRate,
                    'gst_amount' => $gstAmount,
                    'total_value' => $totalValue
                ],
                'lifecycle' => [
                    'suspended' => $isSuspended && !$reactivated,
                    'reactivated' => $reactivated
                ]
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Immutable subscription, plan & trial audit history reader.
     */
    public static function listSubscriptionHistory(PDO $pdo, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $offset = ($page - 1) * $perPage;

        $where = ' WHERE (al.action LIKE "billing.%" OR al.action LIKE "admin_%subscription%" OR al.action LIKE "admin_%plan%" OR al.action LIKE "admin_%trial%") ';
        $params = [];

        $orgId = (int) ($filters['organization_id'] ?? 0);
        if ($orgId > 0) {
            $where .= ' AND al.organization_id = ? ';
            $params[] = $orgId;
        }

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs al {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "
            SELECT
                al.id,
                al.organization_id,
                o.name AS organization_name,
                al.user_id,
                u.email AS user_email,
                al.action,
                al.resource_type,
                al.resource_id,
                al.metadata,
                al.ip_address,
                al.created_at
            FROM audit_logs al
            LEFT JOIN organizations o ON o.id = al.organization_id
            LEFT JOIN users u ON u.id = al.user_id
            {$where}
            ORDER BY al.id DESC
            LIMIT {$perPage} OFFSET {$offset}
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $decoded = json_decode((string) ($r['metadata'] ?? '{}'), true);
            $r['metadata'] = is_array($decoded) ? self::redactMeta($decoded) : [];
        }
        unset($r);

        return [
            'events' => $rows,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $perPage))
            ]
        ];
    }

    private static function redactMeta(array $meta): array
    {
        $out = [];
        foreach ($meta as $k => $v) {
            if (preg_match('/secret|token|signature|password|hash|key_secret/i', (string) $k)) {
                $out[$k] = '***REDACTED***';
            } elseif (is_array($v)) {
                $out[$k] = self::redactMeta($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
