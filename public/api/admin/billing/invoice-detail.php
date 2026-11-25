<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Services\AdminBillingService;

AdminAuth::requireSuperAdmin();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $rawId = $_GET['id'] ?? '';
    if (!ctype_digit((string) $rawId) || (int) $rawId <= 0) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Valid numeric invoice ID is required.']);
        exit;
    }

    $pdo = Database::getConnection();
    $inv = AdminBillingService::getInvoiceDetail($pdo, (int) $rawId);

    if (!$inv) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Invoice record not found.']);
        exit;
    }

    $format = strtolower(trim((string) ($_GET['format'] ?? 'json')));
    if ($format === 'html') {
        header('Content-Type: text/html; charset=utf-8');
        $esc = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $cur = strtoupper((string) ($inv['currency'] ?? 'INR'));
        $sym = $cur === 'INR' ? '₹' : ($cur . ' ');
        $taxLabel = (isset($inv['tax_rate_percent']) && $inv['tax_rate_percent'] !== null && $inv['tax_rate_percent'] !== '')
            ? ('Tax (' . (float) $inv['tax_rate_percent'] . '% GST)')
            : 'Tax (Rate Unavailable)';
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Invoice ' . $esc($inv['invoice_number']) . '</title>'
            . '<style>body{font-family:Inter,system-ui,sans-serif;color:#0f172a;padding:36px;max-width:740px;margin:auto;background:#fff;}'
            . '.head{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #e2e8f0;padding-bottom:18px;margin-bottom:24px;}'
            . '.box{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:16px;margin-bottom:20px;}'
            . 'table{width:100%;border-collapse:collapse;}th,td{padding:10px 12px;border-bottom:1px solid #e2e8f0;text-align:left;}'
            . '.right{text-align:right;}.badge{padding:3px 9px;border-radius:999px;font-size:12px;font-weight:700;background:#eef2ff;color:#4338ca;text-transform:uppercase;}'
            . '</style></head><body>'
            . '<div class="head"><div><h1 style="margin:0;font-size:1.35rem;">Monk IT X — Billing Invoice</h1>'
            . '<div style="color:#64748b;font-size:0.875rem;margin-top:4px;">Invoice #' . $esc($inv['invoice_number']) . '</div></div>'
            . '<div><span class="badge">' . $esc($inv['status']) . '</span></div></div>'
            . '<div class="box"><strong>Billed Organization:</strong> ' . $esc($inv['organization_name']) . ' (' . $esc($inv['organization_slug']) . ')<br>'
            . '<strong>Customer:</strong> ' . $esc($inv['customer_name'] ?: '—') . ($inv['customer_email'] ? ' &lt;' . $esc($inv['customer_email']) . '&gt;' : '') . '<br>'
            . '<strong>Issue Date:</strong> ' . $esc($inv['created_at']) . '<br>'
            . '<strong>Razorpay Order ID:</strong> ' . $esc($inv['razorpay_order_id'] ?: '—') . ' | <strong>Payment ID:</strong> ' . $esc($inv['razorpay_payment_id'] ?: '—') . '</div>'
            . '<table><thead><tr><th>Plan / Item</th><th>Cycle</th><th class="right">Amount</th><th class="right">' . $esc($taxLabel) . '</th><th class="right">Total</th></tr></thead>'
            . '<tbody><tr><td>' . $esc($inv['plan_name']) . '</td><td>' . $esc($inv['billing_interval'] ?: '—') . '</td>'
            . '<td class="right">' . $sym . number_format((float) $inv['amount_inr'], 2) . '</td>'
            . '<td class="right">' . $sym . number_format((float) $inv['tax_inr'], 2) . '</td>'
            . '<td class="right"><strong>' . $sym . number_format((float) $inv['total_inr'], 2) . '</strong></td></tr></tbody></table>'
            . '<p style="margin-top:24px;color:#64748b;font-size:0.8rem;">Authoritative Super Admin billing statement rendered directly from stored database records.</p>'
            . '</body></html>';
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => true,
        'invoice' => $inv
    ]);
} catch (\Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Unable to load invoice details.']);
}
