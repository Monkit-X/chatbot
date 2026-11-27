<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../vendor/autoload.php';

use App\Auth\SaaSAuth;
use App\Database\Database;
use App\Services\BillingService;

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    SaaSAuth::requireLogin();
    SaaSAuth::requirePermission('billing.view');

    $invoiceId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    if ($invoiceId <= 0) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Valid Invoice ID is required']);
        exit;
    }

    $pdo = Database::getConnection();
    $organizationId = SaaSAuth::organizationId();

    $invoice = BillingService::getInvoiceDetails($pdo, $organizationId, $invoiceId);

    if (!$invoice) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Invoice not found or access denied']);
        exit;
    }

    $format = $_GET['format'] ?? 'json';

    if ($format === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => true,
            'invoice' => $invoice
        ]);
        exit;
    }

    // Render Printable HTML Invoice
    header('Content-Type: text/html; charset=utf-8');
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Invoice <?= htmlspecialchars($invoice['invoice_number']) ?> - Monk IT X</title>
        <style>
            * { box-sizing: border-box; margin: 0; padding: 0; }
            body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: #f8fafc; color: #1e293b; padding: 40px 20px; }
            .invoice-box { max-width: 800px; margin: auto; background: #ffffff; padding: 40px; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.06); border: 1px solid #e2e8f0; }
            .header { display: flex; justify-content: space-between; align-items: flex-start; padding-bottom: 24px; border-bottom: 2px solid #f1f5f9; }
            .brand h1 { font-size: 24px; font-weight: 800; color: #4f46e5; letter-spacing: -0.5px; }
            .brand p { font-size: 13px; color: #64748b; margin-top: 4px; }
            .invoice-meta { text-align: right; }
            .invoice-meta h2 { font-size: 20px; color: #0f172a; margin-bottom: 6px; }
            .badge-paid { display: inline-block; background: #dcfce7; color: #166534; font-size: 12px; font-weight: 700; padding: 4px 10px; border-radius: 9999px; text-transform: uppercase; margin-top: 6px; }
            .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin: 32px 0; }
            .info-col h3 { font-size: 12px; text-transform: uppercase; color: #94a3b8; letter-spacing: 0.5px; margin-bottom: 8px; }
            .info-col p { font-size: 14px; line-height: 1.5; color: #334155; }
            .table-wrap { margin-top: 24px; border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden; }
            table { width: 100%; border-collapse: collapse; text-align: left; }
            th { background: #f8fafc; padding: 12px 16px; font-size: 12px; text-transform: uppercase; color: #64748b; font-weight: 600; border-bottom: 1px solid #e2e8f0; }
            td { padding: 16px; font-size: 14px; border-bottom: 1px solid #f1f5f9; color: #1e293b; }
            .totals { margin-top: 24px; display: flex; justify-content: flex-end; }
            .totals-table { width: 280px; }
            .totals-row { display: flex; justify-content: space-between; padding: 8px 0; font-size: 14px; color: #64748b; }
            .totals-row.grand { border-top: 2px solid #e2e8f0; margin-top: 8px; padding-top: 12px; font-size: 18px; font-weight: 700; color: #0f172a; }
            .actions { margin-top: 40px; text-align: center; }
            .btn-print { background: #4f46e5; color: #fff; border: none; padding: 10px 24px; font-size: 14px; font-weight: 600; border-radius: 6px; cursor: pointer; }
            .btn-print:hover { background: #4338ca; }
            @media print {
                body { background: #fff; padding: 0; }
                .invoice-box { box-shadow: none; border: none; padding: 0; }
                .actions { display: none; }
            }
        </style>
    </head>
    <body>
        <div class="invoice-box">
            <div class="header">
                <div class="brand">
                    <h1><?= htmlspecialchars((string) ($invoice['seller_legal_name'] ?? 'Monk IT X')) ?></h1>
                    <p>AI Chatbot Platform & SaaS Solutions</p>
                    <?php if (!empty($invoice['seller_address'])): ?>
                    <p style="max-width:340px;"><?= htmlspecialchars((string) $invoice['seller_address']) ?></p>
                    <?php endif; ?>
                </div>
                <div class="invoice-meta">
                    <h2>INVOICE</h2>
                    <p style="font-size: 13px; color: #64748b;"><strong>Invoice #:</strong> <?= htmlspecialchars($invoice['invoice_number']) ?></p>
                    <p style="font-size: 13px; color: #64748b;"><strong>Date:</strong> <?= htmlspecialchars(date('M d, Y', strtotime($invoice['created_at']))) ?></p>
                    <span class="badge-paid">Paid</span>
                </div>
            </div>

            <div class="info-grid">
                <div class="info-col">
                    <h3>Billed To</h3>
                    <p><strong><?= htmlspecialchars($invoice['organization_name']) ?></strong></p>
                    <p>Organization Slug: <?= htmlspecialchars($invoice['organization_slug']) ?></p>
                </div>
                <div class="info-col" style="text-align: right;">
                    <h3>Billing Period</h3>
                    <p><?= htmlspecialchars(date('M d, Y', strtotime($invoice['billing_period_start']))) ?> — <?= htmlspecialchars(date('M d, Y', strtotime($invoice['billing_period_end']))) ?></p>
                    <?php if (!empty($invoice['razorpay_payment_id'])): ?>
                    <p style="margin-top: 4px; font-size: 12px; color: #64748b;">Ref: <?= htmlspecialchars($invoice['razorpay_payment_id']) ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Description</th>
                            <th>Cycle</th>
                            <th style="text-align: right;">Amount (<?= htmlspecialchars($invoice['currency']) ?>)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars($invoice['plan_name']) ?></strong>
                                <div style="font-size: 12px; color: #64748b; margin-top: 2px;">Multi-Tenant AI Chatbot SaaS Subscription</div>
                            </td>
                            <td><?= htmlspecialchars(ucfirst($invoice['billing_interval'] ?? 'Monthly')) ?></td>
                            <td style="text-align: right; font-weight: 600;">₹<?= number_format((float)$invoice['amount_inr'], 2) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="totals">
                <div class="totals-table">
                    <div class="totals-row">
                        <span>Subtotal:</span>
                        <span>₹<?= number_format((float)$invoice['amount_inr'], 2) ?></span>
                    </div>
                    <div class="totals-row">
                        <?php
                            $hasTaxRate = isset($invoice['tax_rate_percent']) && $invoice['tax_rate_percent'] !== null && $invoice['tax_rate_percent'] !== '';
                            $taxRate = $hasTaxRate ? (float) $invoice['tax_rate_percent'] : null;
                            $snapshotVer = (string) ($invoice['financial_snapshot_version'] ?? 'v1_inclusive_invoiced');
                            if ($taxRate !== null) {
                                $taxRateFormatted = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.');
                                if ($snapshotVer === 'v2_exclusive') {
                                    $taxRowLabel = $taxRate > 0 ? "GST ({$taxRateFormatted}%):" : "GST (0%):";
                                } else {
                                    $taxRowLabel = $taxRate > 0 ? "GST ({$taxRateFormatted}% inclusive):" : "GST (0% inclusive):";
                                }
                            } else {
                                $taxRowLabel = $snapshotVer === 'v2_exclusive' ? "GST (Rate Unavailable):" : "GST (Rate Unavailable, inclusive):";
                            }
                        ?>
                        <span><?= htmlspecialchars($taxRowLabel) ?></span>
                        <span>₹<?= number_format((float)$invoice['tax_inr'], 2) ?></span>
                    </div>
                    <div class="totals-row grand">
                        <span>Total Paid:</span>
                        <span>₹<?= number_format((float)$invoice['total_inr'], 2) ?></span>
                    </div>
                </div>
            </div>

            <div class="actions">
                <button class="btn-print" onclick="window.print()">Print or Save as PDF</button>
            </div>
        </div>
    </body>
    </html>
    <?php
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}
