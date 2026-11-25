<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Super Admin Billing Query & Metrics Service
 *
 * Centralizes authoritative database-derived financial metrics, server-side
 * filtered/paginated payment & invoice views, payment/invoice detail inspection,
 * and centralized organization subscription classification.
 */
class AdminBillingService
{
    private const PAYMENT_STATUSES = ['created', 'authorized', 'captured', 'failed', 'cancelled', 'refunded'];
    private const INVOICE_STATUSES = ['paid', 'pending', 'void'];

    /**
     * Escape SQL LIKE wildcard metacharacters safely for parameterized LIKE queries.
     */
    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Validate YYYY-MM-DD date parameter.
     */
    private static function normalizeDate(?string $date): ?string
    {
        $val = trim((string) $date);
        if ($val === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
            return null;
        }
        return $val;
    }

    /**
     * Classify an organization's authoritative billing state using centralized subscription rules.
     */
    public static function classifyOrganizationBillingState(array $row): array
    {
        $subStatus = strtolower((string) ($row['sub_status'] ?? ''));
        $planPricePaise = (int) ($row['plan_price_paise'] ?? 0);
        $planSlug = strtolower((string) ($row['plan_slug'] ?? ''));
        $billingCycle = strtolower((string) ($row['billing_cycle'] ?? 'monthly'));
        $trialEndsAt = $row['trial_ends_at'] ?? null;
        $periodEnd = $row['current_period_end'] ?? null;
        $latestPayStatus = strtolower((string) ($row['latest_payment_status'] ?? ''));

        if ($subStatus === '') {
            if (in_array($latestPayStatus, ['created', 'authorized'], true)) {
                return ['code' => 'pending_payment', 'label' => 'Pending Payment', 'badge' => 'warning', 'is_paid' => false, 'is_trial' => false];
            }
            return ['code' => 'no_plan', 'label' => 'No Active Plan', 'badge' => 'neutral', 'is_paid' => false, 'is_trial' => false];
        }

        if ($subStatus === 'trialing') {
            if ($trialEndsAt && strtotime((string) $trialEndsAt) <= time()) {
                return ['code' => 'expired_trial', 'label' => 'Expired Trial', 'badge' => 'danger', 'is_paid' => false, 'is_trial' => true];
            }
            return ['code' => 'trialing', 'label' => 'Active 72h Trial', 'badge' => 'info', 'is_paid' => false, 'is_trial' => true];
        }

        if ($subStatus === 'expired') {
            $isTrialSub = !empty($row['trial_activated_at']) || $planSlug === 'free' || $planPricePaise <= 0;
            if ($isTrialSub) {
                return ['code' => 'expired_trial', 'label' => 'Expired Trial', 'badge' => 'danger', 'is_paid' => false, 'is_trial' => true];
            }
            return ['code' => 'expired_paid', 'label' => 'Expired Paid', 'badge' => 'danger', 'is_paid' => true, 'is_trial' => false];
        }

        if (in_array($subStatus, ['suspended', 'canceled'], true)) {
            return ['code' => 'suspended', 'label' => $subStatus === 'suspended' ? 'Suspended' : 'Canceled', 'badge' => 'danger', 'is_paid' => $planPricePaise > 0, 'is_trial' => false];
        }

        if (in_array($subStatus, ['past_due', 'incomplete'], true)) {
            return ['code' => 'pending_payment', 'label' => 'Pending Payment', 'badge' => 'warning', 'is_paid' => $planPricePaise > 0, 'is_trial' => false];
        }

        if ($subStatus === 'active') {
            if ($planPricePaise > 0 && $periodEnd && strtotime((string) $periodEnd) < time()) {
                return ['code' => 'expired_paid', 'label' => 'Expired Paid', 'badge' => 'danger', 'is_paid' => true, 'is_trial' => false];
            }
            if ($planPricePaise > 0) {
                return [
                    'code' => 'active_paid',
                    'label' => $billingCycle === 'yearly' ? 'Active Paid (Yearly)' : 'Active Paid (Monthly)',
                    'badge' => 'success',
                    'is_paid' => true,
                    'is_trial' => false
                ];
            }
            return ['code' => 'active_paid', 'label' => 'Active Free Tier', 'badge' => 'neutral', 'is_paid' => false, 'is_trial' => false];
        }

        return ['code' => 'no_plan', 'label' => ucfirst($subStatus), 'badge' => 'neutral', 'is_paid' => false, 'is_trial' => false];
    }

    /**
     * Fetch plans catalog with normalized MRR contribution (yearly normalized to yearly_price_inr / 12,
     * excluding free/trial/expired records so recurring revenue is never inflated or double-counted).
     */
    public static function getPlansWithNormalizedMrr(PDO $pdo): array
    {
        $stmtPlans = $pdo->query('
            SELECT 
                p.id,
                p.name, 
                p.slug,
                p.description,
                p.price_inr, 
                p.yearly_price_inr,
                p.price_paise,
                p.yearly_price_paise,
                p.billing_interval,
                p.trial_days,
                p.trial_eligible,
                p.monthly_messages_quota,
                p.max_agents,
                p.max_team_members,
                p.kb_storage_limit_mb,
                p.features,
                p.allow_widget_customization,
                p.allow_lead_capture,
                p.allow_human_handover,
                p.allow_support_tickets,
                p.allow_chat_translation,
                p.allow_advanced_analytics,
                p.is_active,
                p.sort_order,
                COUNT(s.id) AS active_subscribers,
                COALESCE(SUM(
                    CASE
                        WHEN s.status = "active"
                             AND p.price_paise > 0
                             AND (s.current_period_end IS NULL OR s.current_period_end >= NOW())
                        THEN CASE
                            WHEN s.billing_cycle = "yearly"
                            THEN COALESCE(NULLIF(p.yearly_price_inr, 0), p.price_inr * 10) / 12
                            ELSE p.price_inr
                        END
                        ELSE 0
                    END
                ), 0) AS total_revenue_contribution
            FROM plans p
            LEFT JOIN organization_subscriptions s ON s.plan_id = p.id AND s.status = "active"
            GROUP BY 
                p.id, p.name, p.slug, p.description, p.price_inr, p.yearly_price_inr,
                p.price_paise, p.yearly_price_paise, p.billing_interval, p.trial_days, p.trial_eligible,
                p.monthly_messages_quota, p.max_agents, p.max_team_members, p.kb_storage_limit_mb,
                p.features, p.allow_widget_customization, p.allow_lead_capture, p.allow_human_handover,
                p.allow_support_tickets, p.allow_chat_translation, p.allow_advanced_analytics,
                p.is_active, p.sort_order
            ORDER BY p.price_inr ASC
        ');

        $plans = $stmtPlans->fetchAll(PDO::FETCH_ASSOC);
        foreach ($plans as &$p) {
            if (isset($p['features']) && is_string($p['features'])) {
                $p['features'] = json_decode($p['features'], true) ?: [];
            }
            $p['total_revenue_contribution'] = round((float) ($p['total_revenue_contribution'] ?? 0), 2);
        }
        unset($p);

        return $plans;
    }

    /**
     * Compute authoritative financial overview metrics from MySQL billing tables.
     */
    public static function getOverviewMetrics(PDO $pdo, ?array $plans = null): array
    {
        $plans = $plans ?? self::getPlansWithNormalizedMrr($pdo);

        $mrr = 0.0;
        $activeSubsCount = 0;
        foreach ($plans as $p) {
            $mrr += (float) ($p['total_revenue_contribution'] ?? 0);
            $activeSubsCount += (int) ($p['active_subscribers'] ?? 0);
        }
        $mrr = round($mrr, 2);
        $arr = round($mrr * 12, 2);

        $payAgg = $pdo->query('
            SELECT
                COUNT(*) AS total_attempts,
                SUM(CASE WHEN status = "captured" THEN 1 ELSE 0 END) AS successful_payments,
                SUM(CASE WHEN status IN ("created", "authorized") THEN 1 ELSE 0 END) AS pending_payments,
                SUM(CASE WHEN status = "failed" THEN 1 ELSE 0 END) AS failed_payments,
                SUM(CASE WHEN status = "cancelled" THEN 1 ELSE 0 END) AS cancelled_payments,
                SUM(CASE WHEN status = "refunded" THEN 1 ELSE 0 END) AS refunded_payments,
                COALESCE(SUM(CASE WHEN status = "captured" THEN amount_paise ELSE 0 END), 0) AS collected_paise,
                COALESCE(SUM(CASE WHEN status IN ("created", "authorized") THEN amount_paise ELSE 0 END), 0) AS pending_paise,
                COALESCE(SUM(CASE WHEN status = "refunded" THEN amount_paise ELSE 0 END), 0) AS refunded_paise,
                COALESCE(SUM(CASE WHEN status = "captured" AND billing_interval = "yearly" THEN amount_paise ELSE 0 END), 0) AS yearly_collected_paise,
                COALESCE(SUM(CASE WHEN status = "captured" AND billing_interval = "monthly" THEN amount_paise ELSE 0 END), 0) AS monthly_collected_paise
            FROM billing_payments
        ')->fetch(PDO::FETCH_ASSOC) ?: [];

        $invAgg = $pdo->query('
            SELECT
                COUNT(*) AS total_invoices,
                SUM(CASE WHEN status = "paid" THEN 1 ELSE 0 END) AS paid_invoices,
                SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) AS pending_invoices,
                SUM(CASE WHEN status = "void" THEN 1 ELSE 0 END) AS void_invoices
            FROM billing_invoices
        ')->fetch(PDO::FETCH_ASSOC) ?: [];

        $subAgg = $pdo->query('
            SELECT
                SUM(CASE WHEN s.status = "active" AND p.price_paise > 0 AND (s.current_period_end IS NULL OR s.current_period_end >= NOW()) THEN 1 ELSE 0 END) AS active_paid_subscriptions,
                SUM(CASE WHEN s.status = "trialing" AND (s.trial_ends_at IS NULL OR s.trial_ends_at > NOW()) THEN 1 ELSE 0 END) AS active_trials,
                SUM(CASE WHEN s.status = "expired" AND (s.trial_activated_at IS NOT NULL OR p.price_paise <= 0)
                         OR (s.status = "trialing" AND s.trial_ends_at IS NOT NULL AND s.trial_ends_at <= NOW()) THEN 1 ELSE 0 END) AS expired_trials,
                SUM(CASE WHEN (s.status = "expired" AND s.trial_activated_at IS NULL AND p.price_paise > 0)
                         OR (s.status = "active" AND p.price_paise > 0 AND s.current_period_end IS NOT NULL AND s.current_period_end < NOW()) THEN 1 ELSE 0 END) AS expired_paid_subscriptions,
                SUM(CASE WHEN s.status IN ("suspended", "canceled") THEN 1 ELSE 0 END) AS suspended_subscriptions,
                SUM(CASE WHEN s.status IN ("canceled", "past_due") THEN 1 ELSE 0 END) AS churned_subscriptions
            FROM organization_subscriptions s
            JOIN plans p ON p.id = s.plan_id
        ')->fetch(PDO::FETCH_ASSOC) ?: [];

        $collectedInr = round(((int) ($payAgg['collected_paise'] ?? 0)) / 100, 2);
        $refundedInr = round(((int) ($payAgg['refunded_paise'] ?? 0)) / 100, 2);
        $pendingInr = round(((int) ($payAgg['pending_paise'] ?? 0)) / 100, 2);

        return [
            'mrr' => $mrr,
            'arr' => $arr,
            'active_subscriptions' => $activeSubsCount,
            'active_paid_subscriptions' => (int) ($subAgg['active_paid_subscriptions'] ?? 0),
            'active_trials' => (int) ($subAgg['active_trials'] ?? 0),
            'expired_trials' => (int) ($subAgg['expired_trials'] ?? 0),
            'expired_paid_subscriptions' => (int) ($subAgg['expired_paid_subscriptions'] ?? 0),
            'suspended_subscriptions' => (int) ($subAgg['suspended_subscriptions'] ?? 0),
            'churned_subscriptions' => (int) ($subAgg['churned_subscriptions'] ?? 0),
            'total_revenue_collected' => $collectedInr,
            'yearly_billing_total' => round(((int) ($payAgg['yearly_collected_paise'] ?? 0)) / 100, 2),
            'monthly_billing_total' => round(((int) ($payAgg['monthly_collected_paise'] ?? 0)) / 100, 2),
            'successful_payments' => (int) ($payAgg['successful_payments'] ?? 0),
            'pending_payments' => (int) ($payAgg['pending_payments'] ?? 0),
            'pending_amount_inr' => $pendingInr,
            'failed_payments' => (int) ($payAgg['failed_payments'] ?? 0),
            'cancelled_payments' => (int) ($payAgg['cancelled_payments'] ?? 0),
            'refunded_payments' => (int) ($payAgg['refunded_payments'] ?? 0),
            'refunded_amount_inr' => $refundedInr,
            'total_payment_attempts' => (int) ($payAgg['total_attempts'] ?? 0),
            'total_invoices' => (int) ($invAgg['total_invoices'] ?? 0),
            'paid_invoices' => (int) ($invAgg['paid_invoices'] ?? 0),
            'pending_invoices' => (int) ($invAgg['pending_invoices'] ?? 0),
            'void_invoices' => (int) ($invAgg['void_invoices'] ?? 0),
            'calculation_notes' => 'Collected revenue sums captured payments only (excluding created, authorized, failed, cancelled, and refunded rows). MRR normalizes active non-expired paid yearly plans by yearly_price_inr / 12 and excludes Free trials.'
        ];
    }

    /**
     * Build shared WHERE clause & parameters for payment filtering (reused by list + CSV export).
     */
    private static function buildPaymentsWhere(array $filters): array
    {
        $where = ' WHERE 1=1 ';
        $params = [];

        $status = strtolower(trim((string) ($filters['status'] ?? $filters['payment_status'] ?? '')));
        if ($status === 'pending') {
            $where .= ' AND pay.status IN ("created", "authorized") ';
        } elseif ($status !== '' && in_array($status, self::PAYMENT_STATUSES, true)) {
            $where .= ' AND pay.status = ? ';
            $params[] = $status;
        }

        $planId = (int) ($filters['plan_id'] ?? 0);
        if ($planId > 0) {
            $where .= ' AND pay.plan_id = ? ';
            $params[] = $planId;
        }

        $interval = strtolower(trim((string) ($filters['billing_interval'] ?? $filters['cycle'] ?? '')));
        if ($interval !== '' && in_array($interval, ['monthly', 'yearly'], true)) {
            $where .= ' AND pay.billing_interval = ? ';
            $params[] = $interval;
        }

        $orgId = (int) ($filters['organization_id'] ?? 0);
        if ($orgId > 0) {
            $where .= ' AND pay.organization_id = ? ';
            $params[] = $orgId;
        }

        $startDate = self::normalizeDate($filters['start_date'] ?? null);
        $endDate = self::normalizeDate($filters['end_date'] ?? null);
        if ($startDate !== null) {
            $where .= ' AND pay.created_at >= ? ';
            $params[] = "{$startDate} 00:00:00";
        }
        if ($endDate !== null) {
            $where .= ' AND pay.created_at <= ? ';
            $params[] = "{$endDate} 23:59:59";
        }

        $q = trim((string) ($filters['q'] ?? $filters['search'] ?? ''));
        if ($q !== '') {
            $like = '%' . self::escapeLike($q) . '%';
            $numericId = ctype_digit(ltrim($q, '#')) ? (int) ltrim($q, '#') : 0;
            if ($numericId > 0) {
                $where .= ' AND (pay.id = ? OR pay.razorpay_payment_id LIKE ? ESCAPE "\\\\" OR pay.razorpay_order_id LIKE ? ESCAPE "\\\\" OR o.name LIKE ? ESCAPE "\\\\" OR o.slug LIKE ? ESCAPE "\\\\" OR u.email LIKE ? ESCAPE "\\\\") ';
                array_push($params, $numericId, $like, $like, $like, $like, $like);
            } else {
                $where .= ' AND (pay.razorpay_payment_id LIKE ? ESCAPE "\\\\" OR pay.razorpay_order_id LIKE ? ESCAPE "\\\\" OR o.name LIKE ? ESCAPE "\\\\" OR o.slug LIKE ? ESCAPE "\\\\" OR u.email LIKE ? ESCAPE "\\\\") ';
                array_push($params, $like, $like, $like, $like, $like);
            }
        }

        return [$where, $params];
    }

    /**
     * Paginated, searchable, filterable, sorted payment ledger.
     */
    public static function listPayments(PDO $pdo, array $filters): array
    {
        [$where, $params] = self::buildPaymentsWhere($filters);

        $sortMap = [
            'id' => 'pay.id',
            'created_at' => 'pay.created_at',
            'amount' => 'pay.amount_paise',
            'amount_paise' => 'pay.amount_paise',
            'status' => 'pay.status',
            'organization_name' => 'o.name',
            'plan_name' => 'p.name',
            'billing_interval' => 'pay.billing_interval',
            'verified_at' => 'pay.verified_at'
        ];
        $sortKey = strtolower(trim((string) ($filters['sort_by'] ?? 'id')));
        $orderExpr = $sortMap[$sortKey] ?? 'pay.id';
        $sortDir = strtoupper(trim((string) ($filters['sort_dir'] ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $offset = ($page - 1) * $perPage;

        $countSql = "
            SELECT COUNT(*)
            FROM billing_payments pay
            JOIN organizations o ON o.id = pay.organization_id
            LEFT JOIN plans p ON p.id = pay.plan_id
            LEFT JOIN users u ON u.id = pay.user_id
            {$where}
        ";
        $stmtCount = $pdo->prepare($countSql);
        $stmtCount->execute($params);
        $total = (int) $stmtCount->fetchColumn();

        $sql = "
            SELECT
                pay.id,
                pay.organization_id,
                pay.plan_id,
                pay.user_id,
                pay.razorpay_order_id,
                pay.razorpay_payment_id,
                pay.amount_paise,
                ROUND(pay.amount_paise / 100, 2) AS amount,
                pay.currency,
                pay.base_amount_paise,
                pay.tax_paise,
                pay.gst_rate_percent,
                pay.financial_snapshot_version,
                pay.status,
                pay.billing_interval,
                pay.error_code,
                pay.error_description,
                pay.verified_at,
                pay.created_at,
                o.name AS organization_name,
                o.slug AS organization_slug,
                p.name AS plan_name,
                p.slug AS plan_slug,
                u.name AS customer_name,
                u.email AS customer_email,
                inv.id AS invoice_id,
                inv.invoice_number AS invoice_number,
                inv.status AS invoice_status
            FROM billing_payments pay
            JOIN organizations o ON o.id = pay.organization_id
            LEFT JOIN plans p ON p.id = pay.plan_id
            LEFT JOIN users u ON u.id = pay.user_id
            LEFT JOIN billing_invoices inv ON inv.payment_id = pay.id
            {$where}
            ORDER BY {$orderExpr} {$sortDir}, pay.id DESC
            LIMIT {$perPage} OFFSET {$offset}
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'payments' => $rows,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $perPage))
            ]
        ];
    }

    /**
     * Authoritative payment detail record with associated org, customer, plan, invoice & redacted audit logs.
     */
    public static function getPaymentDetail(PDO $pdo, int $paymentId): ?array
    {
        if ($paymentId <= 0) {
            return null;
        }

        $stmt = $pdo->prepare('
            SELECT
                pay.id,
                pay.organization_id,
                pay.plan_id,
                pay.user_id,
                pay.razorpay_order_id,
                pay.razorpay_payment_id,
                pay.amount_paise,
                ROUND(pay.amount_paise / 100, 2) AS amount,
                pay.currency,
                pay.base_amount_paise,
                pay.tax_paise,
                pay.gst_rate_percent,
                pay.financial_snapshot_version,
                pay.status,
                pay.billing_interval,
                pay.error_code,
                pay.error_description,
                pay.verified_at,
                pay.created_at,
                pay.updated_at,
                (pay.razorpay_signature IS NOT NULL AND pay.razorpay_signature != "") AS has_signature,
                o.name AS organization_name,
                o.slug AS organization_slug,
                o.status AS organization_status,
                p.name AS plan_name,
                p.slug AS plan_slug,
                u.name AS customer_name,
                u.email AS customer_email,
                inv.id AS invoice_id,
                inv.invoice_number,
                inv.status AS invoice_status,
                inv.total_inr AS invoice_total_inr,
                inv.created_at AS invoice_created_at
            FROM billing_payments pay
            JOIN organizations o ON o.id = pay.organization_id
            LEFT JOIN plans p ON p.id = pay.plan_id
            LEFT JOIN users u ON u.id = pay.user_id
            LEFT JOIN billing_invoices inv ON inv.payment_id = pay.id
            WHERE pay.id = ?
            LIMIT 1
        ');
        $stmt->execute([$paymentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $row['has_signature'] = (bool) ($row['has_signature'] ?? false);

        // Related sanitized audit logs
        $auditStmt = $pdo->prepare('
            SELECT id, action, resource_type, resource_id, metadata, ip_address, created_at
            FROM audit_logs
            WHERE (resource_type = "billing_payments" AND resource_id = ?)
               OR (organization_id = ? AND action LIKE "billing.%")
            ORDER BY id DESC
            LIMIT 15
        ');
        $auditStmt->execute([$paymentId, (int) $row['organization_id']]);
        $audits = [];
        foreach ($auditStmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $meta = json_decode((string) ($a['metadata'] ?? '{}'), true);
            if (is_array($meta)) {
                $a['metadata'] = self::redactSensitiveMeta($meta);
            } else {
                $a['metadata'] = [];
            }
            $audits[] = $a;
        }

        $row['audit_events'] = $audits;
        return $row;
    }

    /**
     * Paginated, searchable, filterable, sorted invoice listing.
     */
    public static function listInvoices(PDO $pdo, array $filters): array
    {
        $where = ' WHERE 1=1 ';
        $params = [];

        $status = strtolower(trim((string) ($filters['status'] ?? '')));
        if ($status !== '' && in_array($status, self::INVOICE_STATUSES, true)) {
            $where .= ' AND i.status = ? ';
            $params[] = $status;
        }

        $orgId = (int) ($filters['organization_id'] ?? 0);
        if ($orgId > 0) {
            $where .= ' AND i.organization_id = ? ';
            $params[] = $orgId;
        }

        $startDate = self::normalizeDate($filters['start_date'] ?? null);
        $endDate = self::normalizeDate($filters['end_date'] ?? null);
        if ($startDate !== null) {
            $where .= ' AND i.created_at >= ? ';
            $params[] = "{$startDate} 00:00:00";
        }
        if ($endDate !== null) {
            $where .= ' AND i.created_at <= ? ';
            $params[] = "{$endDate} 23:59:59";
        }

        $q = trim((string) ($filters['q'] ?? $filters['search'] ?? ''));
        if ($q !== '') {
            $like = '%' . self::escapeLike($q) . '%';
            $where .= ' AND (i.invoice_number LIKE ? ESCAPE "\\\\" OR o.name LIKE ? ESCAPE "\\\\" OR o.slug LIKE ? ESCAPE "\\\\" OR pay.razorpay_order_id LIKE ? ESCAPE "\\\\" OR pay.razorpay_payment_id LIKE ? ESCAPE "\\\\") ';
            array_push($params, $like, $like, $like, $like, $like);
        }

        $sortMap = [
            'id' => 'i.id',
            'created_at' => 'i.created_at',
            'invoice_date' => 'i.created_at',
            'invoice_number' => 'i.invoice_number',
            'total_inr' => 'i.total_inr',
            'amount' => 'i.total_inr',
            'status' => 'i.status'
        ];
        $sortKey = strtolower(trim((string) ($filters['sort_by'] ?? 'id')));
        $orderExpr = $sortMap[$sortKey] ?? 'i.id';
        $sortDir = strtoupper(trim((string) ($filters['sort_dir'] ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $offset = ($page - 1) * $perPage;

        $countSql = "
            SELECT COUNT(*)
            FROM billing_invoices i
            JOIN organizations o ON o.id = i.organization_id
            LEFT JOIN billing_payments pay ON pay.id = i.payment_id
            {$where}
        ";
        $stmtCount = $pdo->prepare($countSql);
        $stmtCount->execute($params);
        $total = (int) $stmtCount->fetchColumn();

        $sql = "
            SELECT
                i.id,
                i.organization_id,
                i.payment_id,
                i.invoice_number,
                i.plan_name,
                i.plan_name AS billing_reason,
                i.amount_inr,
                i.tax_inr,
                i.total_inr,
                i.total_inr AS amount,
                i.currency,
                i.status,
                i.billing_period_start,
                i.billing_period_end,
                i.pdf_url,
                i.created_at AS invoice_date,
                o.name AS organization_name,
                o.slug AS organization_slug,
                pay.razorpay_payment_id,
                pay.razorpay_order_id,
                pay.billing_interval,
                pay.status AS payment_status
            FROM billing_invoices i
            JOIN organizations o ON o.id = i.organization_id
            LEFT JOIN billing_payments pay ON pay.id = i.payment_id
            {$where}
            ORDER BY {$orderExpr} {$sortDir}, i.id DESC
            LIMIT {$perPage} OFFSET {$offset}
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'invoices' => $rows,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $perPage))
            ]
        ];
    }

    /**
     * Authoritative single invoice detail without fabricated tax or PDF links.
     */
    public static function getInvoiceDetail(PDO $pdo, int $invoiceId): ?array
    {
        if ($invoiceId <= 0) {
            return null;
        }

        $stmt = $pdo->prepare('
            SELECT
                i.id,
                i.organization_id,
                i.payment_id,
                i.invoice_number,
                i.plan_name,
                i.amount_inr,
                i.tax_inr,
                i.tax_rate_percent,
                i.total_inr,
                i.currency,
                i.status,
                i.billing_period_start,
                i.billing_period_end,
                i.pdf_url,
                i.created_at,
                i.updated_at,
                o.name AS organization_name,
                o.slug AS organization_slug,
                pay.razorpay_order_id,
                pay.razorpay_payment_id,
                pay.status AS payment_status,
                pay.financial_snapshot_version,
                pay.base_amount_paise,
                pay.tax_paise,
                pay.gst_rate_percent AS payment_gst_rate_percent,
                pay.billing_interval,
                pay.amount_paise AS payment_amount_paise,
                pay.verified_at AS payment_verified_at,
                u.name AS customer_name,
                u.email AS customer_email
            FROM billing_invoices i
            JOIN organizations o ON o.id = i.organization_id
            LEFT JOIN billing_payments pay ON pay.id = i.payment_id
            LEFT JOIN users u ON u.id = pay.user_id
            WHERE i.id = ?
            LIMIT 1
        ');
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            return null;
        }

        $pdfRel = trim((string) ($inv['pdf_url'] ?? ''));
        $hasPdf = false;
        if ($pdfRel !== '' && str_starts_with($pdfRel, '/')) {
            $diskPath = '/var/www/html/public' . $pdfRel;
            $hasPdf = is_file($diskPath);
        }
        $inv['has_stored_pdf'] = $hasPdf;
        if (!$hasPdf) {
            $inv['pdf_url'] = null;
        }

        return $inv;
    }

    /**
     * Per-organization billing relationship view (distinguishing Paid vs Trial vs Expired vs Suspended vs No Plan vs Pending).
     */
    public static function listOrganizationBilling(PDO $pdo, array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $stateFilter = strtolower(trim((string) ($filters['billing_state'] ?? '')));
        $q = trim((string) ($filters['q'] ?? $filters['search'] ?? ''));

        $where = ' WHERE 1=1 ';
        $params = [];
        if ($q !== '') {
            $like = '%' . self::escapeLike($q) . '%';
            $where .= ' AND (o.name LIKE ? ESCAPE "\\\\" OR o.slug LIKE ? ESCAPE "\\\\" OR p.name LIKE ? ESCAPE "\\\\") ';
            array_push($params, $like, $like, $like);
        }

        // Correlated subqueries for latest payment ID & latest invoice ID avoid ONLY_FULL_GROUP_BY issues cleanly
        $sql = "
            SELECT
                o.id AS organization_id,
                o.name AS organization_name,
                o.slug AS organization_slug,
                o.status AS organization_status,
                o.trial_used,
                o.created_at AS organization_created_at,
                s.id AS subscription_id,
                s.status AS sub_status,
                s.billing_cycle,
                s.current_period_start,
                s.current_period_end,
                s.trial_activated_at,
                s.trial_ends_at,
                p.id AS plan_id,
                p.name AS plan_name,
                p.slug AS plan_slug,
                p.price_paise AS plan_price_paise,
                lp.id AS latest_payment_id,
                lp.razorpay_order_id AS latest_razorpay_order_id,
                lp.razorpay_payment_id AS latest_razorpay_payment_id,
                ROUND(lp.amount_paise / 100, 2) AS latest_payment_amount,
                lp.currency AS latest_payment_currency,
                lp.status AS latest_payment_status,
                lp.created_at AS latest_payment_at,
                li.id AS latest_invoice_id,
                li.invoice_number AS latest_invoice_number,
                li.status AS latest_invoice_status
            FROM organizations o
            LEFT JOIN organization_subscriptions s ON s.organization_id = o.id
            LEFT JOIN plans p ON p.id = s.plan_id
            LEFT JOIN billing_payments lp ON lp.id = (
                SELECT bp.id FROM billing_payments bp
                WHERE bp.organization_id = o.id
                ORDER BY bp.id DESC LIMIT 1
            )
            LEFT JOIN billing_invoices li ON li.id = (
                SELECT bi.id FROM billing_invoices bi
                WHERE bi.organization_id = o.id
                ORDER BY bi.id DESC LIMIT 1
            )
            {$where}
            ORDER BY o.id DESC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $allRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $filtered = [];
        foreach ($allRows as $row) {
            $classification = self::classifyOrganizationBillingState($row);
            $row['billing_state'] = $classification['code'];
            $row['billing_state_label'] = $classification['label'];
            $row['billing_state_badge'] = $classification['badge'];
            $row['is_paid_subscription'] = $classification['is_paid'];
            $row['is_trial_subscription'] = $classification['is_trial'];

            if ($stateFilter !== '' && $classification['code'] !== $stateFilter) {
                continue;
            }
            $filtered[] = $row;
        }

        $total = count($filtered);
        $offset = ($page - 1) * $perPage;
        $paged = array_slice($filtered, $offset, $perPage);

        return [
            'organizations' => $paged,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $perPage))
            ]
        ];
    }

    /**
     * Redact any sensitive secret/token/signature keys inside audit metadata.
     */
    private static function redactSensitiveMeta(array $meta): array
    {
        $out = [];
        foreach ($meta as $k => $v) {
            $kLower = strtolower((string) $k);
            if (preg_match('/secret|token|signature|password|hash|key_secret/', $kLower)) {
                $out[$k] = '***REDACTED***';
            } elseif (is_array($v)) {
                $out[$k] = self::redactSensitiveMeta($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /**
     * Pure invoice status transition validator.
     * Evaluates whether an administrative invoice status transition is permitted.
     * Rejects all invalid, illegal, or unsupported transitions with HTTP-compatible codes.
     *
     * @param array|null $invoice Invoice row including linked payment details (or null if not found)
     * @param string $newStatus The requested new invoice status
     * @return array ['allowed' => bool, 'http_code' => int, 'error' => ?string]
     */
    public static function validateInvoiceStatusTransition(?array $invoice, string $newStatus): array
    {
        if ($invoice === null) {
            return ['allowed' => false, 'http_code' => 404, 'error' => 'Invoice record not found.'];
        }

        $allowed = ['paid', 'pending', 'void'];
        $newStatus = strtolower(trim($newStatus));
        if (!in_array($newStatus, $allowed, true)) {
            return ['allowed' => false, 'http_code' => 400, 'error' => 'Valid invoice status (paid, pending, void) are required.'];
        }

        $currentStatus = strtolower(trim((string) ($invoice['status'] ?? '')));
        if ($newStatus === $currentStatus) {
            return ['allowed' => false, 'http_code' => 400, 'error' => "Invoice is already {$currentStatus}."];
        }

        if ($currentStatus === 'paid') {
            return ['allowed' => false, 'http_code' => 422, 'error' => 'Paid invoices are immutable accounting records and cannot be modified.'];
        }

        $paymentStatus = strtolower(trim((string) ($invoice['payment_status'] ?? '')));
        if ($paymentStatus === 'captured') {
            return ['allowed' => false, 'http_code' => 422, 'error' => 'Invoices linked to captured payments cannot be modified.'];
        }

        if ($currentStatus === 'void') {
            return ['allowed' => false, 'http_code' => 422, 'error' => 'Voided invoices are terminal documents and cannot be modified.'];
        }

        // Explicit snapshot protection: reject quarantined and unconfirmed records independently
        $snapshotVersion = strtolower(trim((string) ($invoice['financial_snapshot_version'] ?? '')));
        if ($snapshotVersion === 'legacy_captured_needs_reconciliation') {
            return ['allowed' => false, 'http_code' => 422, 'error' => 'Invoices linked to quarantined payments requiring reconciliation cannot be modified.'];
        }
        if ($snapshotVersion === 'legacy_unconfirmed') {
            return ['allowed' => false, 'http_code' => 422, 'error' => 'Invoices linked to unconfirmed payments cannot be modified.'];
        }

        // Generic fail-closed fallback
        return ['allowed' => false, 'http_code' => 422, 'error' => 'Administrative status transitions are not permitted for this invoice.'];
    }
}
