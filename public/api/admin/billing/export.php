<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../vendor/autoload.php';

use App\Auth\AdminAuth;
use App\Database\Database;
use App\Services\AdminBillingService;

AdminAuth::requireSuperAdmin();

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }

    $type = strtolower(trim((string) ($_GET['type'] ?? 'payments')));
    if (!in_array($type, ['payments', 'invoices'], true)) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Invalid export type. Use payments or invoices.']);
        exit;
    }

    $pdo = Database::getConnection();
    $sanitizeCell = static function ($value): string {
        $s = str_replace(["\r", "\n"], ' ', (string) ($value ?? ''));
        if ($s !== '' && preg_match('/^[=+\-@\t]/', $s)) {
            return "'" . $s;
        }
        return $s;
    };

    $filters = $_GET;
    $filters['page'] = 1;
    $filters['per_page'] = 100;

    $stmtAudit = $pdo->prepare('
        INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at)
        VALUES (NULL, NULL, "admin_export_billing", ?, NULL, ?, ?, NOW())
    ');
    $stmtAudit->execute([
        $type,
        json_encode(['admin_id' => AdminAuth::adminId(), 'type' => $type]),
        $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
    ]);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="admin-' . $type . '-' . date('Ymd-His') . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $out = fopen('php://output', 'w');
    if ($type === 'invoices') {
        $res = AdminBillingService::listInvoices($pdo, $filters);
        fputcsv($out, ['ID', 'Invoice Number', 'Organization', 'Plan', 'Billing Cycle', 'Amount', 'Tax', 'Total', 'Currency', 'Status', 'Razorpay Payment ID', 'Razorpay Order ID', 'Created At']);
        foreach ($res['invoices'] as $r) {
            fputcsv($out, [
                $r['id'],
                $sanitizeCell($r['invoice_number']),
                $sanitizeCell($r['organization_name']),
                $sanitizeCell($r['plan_name']),
                $sanitizeCell($r['billing_interval'] ?? ''),
                $r['amount_inr'],
                $r['tax_inr'],
                $r['total_inr'],
                $sanitizeCell($r['currency']),
                $sanitizeCell($r['status']),
                $sanitizeCell($r['razorpay_payment_id'] ?? ''),
                $sanitizeCell($r['razorpay_order_id'] ?? ''),
                $sanitizeCell($r['invoice_date'])
            ]);
        }
    } else {
        $res = AdminBillingService::listPayments($pdo, $filters);
        fputcsv($out, ['ID', 'Organization', 'Customer Email', 'Plan', 'Billing Cycle', 'Amount', 'Currency', 'Status', 'Razorpay Order ID', 'Razorpay Payment ID', 'Invoice Number', 'Verified At', 'Created At']);
        foreach ($res['payments'] as $r) {
            fputcsv($out, [
                $r['id'],
                $sanitizeCell($r['organization_name']),
                $sanitizeCell($r['customer_email'] ?? ''),
                $sanitizeCell($r['plan_name'] ?? ''),
                $sanitizeCell($r['billing_interval'] ?? ''),
                $r['amount'],
                $sanitizeCell($r['currency']),
                $sanitizeCell($r['status']),
                $sanitizeCell($r['razorpay_order_id'] ?? ''),
                $sanitizeCell($r['razorpay_payment_id'] ?? ''),
                $sanitizeCell($r['invoice_number'] ?? ''),
                $sanitizeCell($r['verified_at'] ?? ''),
                $sanitizeCell($r['created_at'])
            ]);
        }
    }
    fclose($out);
    exit;
} catch (\Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Failed to export billing records.']);
}
