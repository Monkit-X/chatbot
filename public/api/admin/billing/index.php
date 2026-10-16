<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;

AdminAuth::requireLogin();

header('Content-Type: application/json');

try {
    $pdo = Database::getConnection();

    // 1. Subscription & Revenue Metrics
    $stmtPlans = $pdo->query('
        SELECT 
            p.id,
            p.name, 
            p.price_inr, 
            p.monthly_messages_quota,
            p.max_agents,
            COUNT(s.id) as active_subscribers,
            COALESCE(SUM(p.price_inr), 0) as total_revenue_contribution
        FROM plans p
        LEFT JOIN organization_subscriptions s ON s.plan_id = p.id AND s.status = "active"
        GROUP BY p.id, p.name, p.price_inr, p.monthly_messages_quota, p.max_agents
        ORDER BY p.price_inr ASC
    ');
    $plans = $stmtPlans->fetchAll();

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
        LIMIT 25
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
        LIMIT 25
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
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
