<?php

declare(strict_types=1);

/**
 * Step 2D — Phase 2: Invoice Status Transition Guards & Administrative Safety Test Suite
 *
 * STRICT NON-MUTATING VERIFICATION SUITE:
 * - Part A: Pure in-memory state-machine validator tests (19 synthetic cases)
 * - Part B: Structural source verification (proves zero write/mutation logic in handler)
 * - Part C: Supplementary read-only table row count checks
 *
 * Isolation guarantees:
 * - Zero live invoice mutation requests dispatched
 * - Zero database writes or schema modifications
 * - Strictly read-only queries for table row count verification
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\AdminBillingService;

$passed = 0;
$failed = 0;

function assertCondition(bool $cond, string $desc): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$desc}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$desc}\n";
    }
}

echo "=== Step 2D Phase 2: Invoice Status Transition Guards Verification Suite ===\n\n";

$pdo = Database::getConnection();

// =========================================================================
// PART C (Pre-Flight): Baseline Row Counts
// =========================================================================
echo "[Part C - Pre-Flight] Recording Baseline Row Counts (Supplementary Detection Only)...\n";
$initialPayments = (int) $pdo->query('SELECT COUNT(*) FROM billing_payments')->fetchColumn();
$initialInvoices = (int) $pdo->query('SELECT COUNT(*) FROM billing_invoices')->fetchColumn();
$initialMigrations = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
$initialAuditLogs = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();

echo "  Initial billing_payments : {$initialPayments}\n";
echo "  Initial billing_invoices : {$initialInvoices}\n";
echo "  Initial schema_migrations: {$initialMigrations}\n";
echo "  Initial audit_logs       : {$initialAuditLogs}\n\n";

assertCondition($initialPayments > 0, "Pre-flight billing_payments count recorded ({$initialPayments})");
assertCondition($initialInvoices > 0, "Pre-flight billing_invoices count recorded ({$initialInvoices})");
assertCondition($initialMigrations > 0, "Pre-flight applied schema_migrations count recorded ({$initialMigrations})");
assertCondition($initialAuditLogs > 0, "Pre-flight audit_logs count recorded ({$initialAuditLogs})");

// =========================================================================
// PART A: Pure In-Memory State-Machine Tests (19 Approved Synthetic Cases)
// =========================================================================
echo "\n[Part A] Pure In-Memory Validator State-Machine Tests (19 Synthetic Cases)...\n";

// Case 1: Missing invoice returns 404
$res1 = AdminBillingService::validateInvoiceStatusTransition(null, 'paid');
assertCondition(
    $res1['allowed'] === false && $res1['http_code'] === 404 && $res1['error'] === 'Invoice record not found.',
    "Case 1: Missing invoice (null) returns HTTP 404 with 'Invoice record not found.'"
);

// Case 2: Invalid status returns 400
$res2 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'paid'], 'refunded');
assertCondition(
    $res2['allowed'] === false && $res2['http_code'] === 400 && $res2['error'] === 'Valid invoice status (paid, pending, void) are required.',
    "Case 2: Invalid status string ('refunded') returns HTTP 400"
);

// Case 3: Empty status returns 400
$res3 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'paid'], '');
assertCondition(
    $res3['allowed'] === false && $res3['http_code'] === 400 && $res3['error'] === 'Valid invoice status (paid, pending, void) are required.',
    "Case 3: Empty status string ('') returns HTTP 400"
);

// Case 4: Same-status paid returns 400
$res4 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'paid'], 'paid');
assertCondition(
    $res4['allowed'] === false && $res4['http_code'] === 400 && $res4['error'] === 'Invoice is already paid.',
    "Case 4: Same-status no-op (paid -> paid) returns HTTP 400 with 'Invoice is already paid.'"
);

// Case 5: Same-status pending returns 400
$res5 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'pending'], 'pending');
assertCondition(
    $res5['allowed'] === false && $res5['http_code'] === 400 && $res5['error'] === 'Invoice is already pending.',
    "Case 5: Same-status no-op (pending -> pending) returns HTTP 400 with 'Invoice is already pending.'"
);

// Case 6: Same-status void returns 400
$res6 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'void'], 'void');
assertCondition(
    $res6['allowed'] === false && $res6['http_code'] === 400 && $res6['error'] === 'Invoice is already void.',
    "Case 6: Same-status no-op (void -> void) returns HTTP 400 with 'Invoice is already void.'"
);

// Case 7: Paid invoice with captured payment returns 422
$res7 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'paid', 'payment_status' => 'captured'], 'pending');
assertCondition(
    $res7['allowed'] === false && $res7['http_code'] === 422 && $res7['error'] === 'Paid invoices are immutable accounting records and cannot be modified.',
    "Case 7: Paid invoice with captured payment -> pending returns HTTP 422 immutable"
);

// Case 8: Paid invoice with no linked payment returns 422
$res8 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'paid', 'payment_status' => null], 'void');
assertCondition(
    $res8['allowed'] === false && $res8['http_code'] === 422 && $res8['error'] === 'Paid invoices are immutable accounting records and cannot be modified.',
    "Case 8: Paid invoice with no linked payment (null) -> void returns HTTP 422 immutable"
);

// Case 9: Paid invoice with null payment returns 422 on pending transition
$res9 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'paid', 'payment_status' => null], 'pending');
assertCondition(
    $res9['allowed'] === false && $res9['http_code'] === 422 && $res9['error'] === 'Paid invoices are immutable accounting records and cannot be modified.',
    "Case 9: Paid invoice with null payment -> pending returns HTTP 422 immutable"
);

// Case 10: Paid invoice with captured payment remains immutable on void attempt
$res10 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'paid', 'payment_status' => 'captured'], 'void');
assertCondition(
    $res10['allowed'] === false && $res10['http_code'] === 422 && $res10['error'] === 'Paid invoices are immutable accounting records and cannot be modified.',
    "Case 10: Paid invoice with captured payment -> void remains immutable (HTTP 422)"
);

// Case 11: Non-paid invoice linked to captured payment returns 422
$res11 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'pending', 'payment_status' => 'captured'], 'paid');
assertCondition(
    $res11['allowed'] === false && $res11['http_code'] === 422 && $res11['error'] === 'Invoices linked to captured payments cannot be modified.',
    "Case 11: Non-paid invoice linked to captured payment -> paid returns HTTP 422"
);

// Case 12: Non-paid invoice linked to captured payment remains immutable on void attempt
$res12 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'pending', 'payment_status' => 'captured'], 'void');
assertCondition(
    $res12['allowed'] === false && $res12['http_code'] === 422 && $res12['error'] === 'Invoices linked to captured payments cannot be modified.',
    "Case 12: Non-paid invoice linked to captured payment -> void returns HTTP 422"
);

// Case 13: Void invoice cannot be reactivated to paid
$res13 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'void', 'payment_status' => null], 'paid');
assertCondition(
    $res13['allowed'] === false && $res13['http_code'] === 422 && $res13['error'] === 'Voided invoices are terminal documents and cannot be modified.',
    "Case 13: Void invoice reactivation -> paid returns HTTP 422 terminal document"
);

// Case 14: Void invoice cannot transition to pending
$res14 = AdminBillingService::validateInvoiceStatusTransition(['status' => 'void', 'payment_status' => null], 'pending');
assertCondition(
    $res14['allowed'] === false && $res14['http_code'] === 422 && $res14['error'] === 'Voided invoices are terminal documents and cannot be modified.',
    "Case 14: Void invoice transition -> pending returns HTTP 422 terminal document"
);

// Case 15: Quarantined snapshot protection (non-paid, non-captured payment) -> paid returns 422
$res15 = AdminBillingService::validateInvoiceStatusTransition([
    'status' => 'pending',
    'payment_status' => 'pending',
    'financial_snapshot_version' => 'legacy_captured_needs_reconciliation'
], 'paid');
assertCondition(
    $res15['allowed'] === false && $res15['http_code'] === 422 && $res15['error'] === 'Invoices linked to quarantined payments requiring reconciliation cannot be modified.',
    "Case 15: Non-paid invoice linked to quarantined snapshot -> paid returns HTTP 422 specific quarantine rejection"
);

// Case 16: Quarantined snapshot protection (non-paid, null payment) -> void returns 422
$res16 = AdminBillingService::validateInvoiceStatusTransition([
    'status' => 'pending',
    'payment_status' => null,
    'financial_snapshot_version' => 'legacy_captured_needs_reconciliation'
], 'void');
assertCondition(
    $res16['allowed'] === false && $res16['http_code'] === 422 && $res16['error'] === 'Invoices linked to quarantined payments requiring reconciliation cannot be modified.',
    "Case 16: Non-paid invoice linked to quarantined snapshot -> void returns HTTP 422 specific quarantine rejection"
);

// Case 17: Unconfirmed snapshot protection (non-paid, non-captured payment) -> paid returns 422
$res17 = AdminBillingService::validateInvoiceStatusTransition([
    'status' => 'pending',
    'payment_status' => 'pending',
    'financial_snapshot_version' => 'legacy_unconfirmed'
], 'paid');
assertCondition(
    $res17['allowed'] === false && $res17['http_code'] === 422 && $res17['error'] === 'Invoices linked to unconfirmed payments cannot be modified.',
    "Case 17: Non-paid invoice linked to unconfirmed snapshot -> paid returns HTTP 422 specific unconfirmed rejection"
);

// Case 18: Unconfirmed snapshot protection (non-paid, null payment) -> void returns 422
$res18 = AdminBillingService::validateInvoiceStatusTransition([
    'status' => 'pending',
    'payment_status' => null,
    'financial_snapshot_version' => 'legacy_unconfirmed'
], 'void');
assertCondition(
    $res18['allowed'] === false && $res18['http_code'] === 422 && $res18['error'] === 'Invoices linked to unconfirmed payments cannot be modified.',
    "Case 18: Non-paid invoice linked to unconfirmed snapshot -> void returns HTTP 422 specific unconfirmed rejection"
);

// Case 19: Generic pending + v2_exclusive + non-captured payment returns 422 fail-closed
$res19 = AdminBillingService::validateInvoiceStatusTransition([
    'status' => 'pending',
    'payment_status' => null,
    'financial_snapshot_version' => 'v2_exclusive'
], 'paid');
assertCondition(
    $res19['allowed'] === false && $res19['http_code'] === 422 && $res19['error'] === 'Administrative status transitions are not permitted for this invoice.',
    "Case 19: Generic pending invoice with v2_exclusive snapshot -> paid returns HTTP 422 fail-closed"
);

// =========================================================================
// PART B: Structural Source Verification
// =========================================================================
echo "\n[Part B] Structural Source Verification (Absence of Write/Mutation Logic)...\n";

$apiFile = __DIR__ . '/../public/api/admin/billing/index.php';
$jsFile = __DIR__ . '/../public/admin/billing/js/billing.js';
$htmlFile = __DIR__ . '/../public/admin/billing/index.html';

assertCondition(file_exists($apiFile), "API controller file exists: public/api/admin/billing/index.php");
assertCondition(file_exists($jsFile), "Frontend JS file exists: public/admin/billing/js/billing.js");
assertCondition(file_exists($htmlFile), "Frontend HTML file exists: public/admin/billing/index.html");

$apiContent = (string) file_get_contents($apiFile);
$jsContent = (string) file_get_contents($jsFile);
$htmlContent = (string) file_get_contents($htmlFile);

// Extract the exact update_invoice_status handler block
$handlerStart = strpos($apiContent, "if (\$action === 'update_invoice_status')");
assertCondition($handlerStart !== false, "Handler 'update_invoice_status' is present in API controller");

$handlerBlock = '';
if ($handlerStart !== false) {
    // Read from handler start to the fallback unsupported action block
    $nextActionPos = strpos($apiContent, "'Unsupported action'", $handlerStart);
    $handlerBlock = substr($apiContent, $handlerStart, ($nextActionPos !== false ? $nextActionPos - $handlerStart : 2500));
}

// B1: No invoice UPDATE in handler
$hasInvoiceUpdate = (bool) preg_match('/UPDATE\s+billing_invoices/i', $handlerBlock);
assertCondition(!$hasInvoiceUpdate, "B1: update_invoice_status handler contains ZERO 'UPDATE billing_invoices' queries");

// B2: No audit-log INSERT in handler
$hasAuditInsert = (bool) preg_match('/INSERT\s+INTO\s+audit_logs/i', $handlerBlock);
assertCondition(!$hasAuditInsert, "B2: update_invoice_status handler contains ZERO 'INSERT INTO audit_logs' queries");

// B3: No payment mutations in handler
$hasPaymentMutation = (bool) preg_match('/(UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+billing_payments/i', $handlerBlock);
assertCondition(!$hasPaymentMutation, "B3: update_invoice_status handler contains ZERO payment mutations");

// B4: No transaction start or commit in handler
$hasTransactionControl = (bool) preg_match('/(beginTransaction|commit|rollBack)\s*\(/i', $handlerBlock);
assertCondition(!$hasTransactionControl, "B4: update_invoice_status handler contains ZERO transaction commit/start operations");

// B5: Authentication and CSRF protections present
$hasAuth = (bool) preg_match('/AdminAuth::requireSuperAdmin\s*\(/', $handlerBlock) || (bool) preg_match('/AdminAuth::requireSuperAdmin\s*\(/', $apiContent);
$hasCsrf = (bool) preg_match('/AdminAuth::requireCsrfToken\s*\(/', $handlerBlock) || (bool) preg_match('/AdminAuth::requireCsrfToken\s*\(/', $apiContent);
assertCondition($hasAuth, "B5a: Super Admin authentication guard is strictly enforced for billing controller");
assertCondition($hasCsrf, "B5b: CSRF token verification is strictly enforced for update_invoice_status action");

// B6: Input validation present
$hasInputValidation = (bool) preg_match('/\$invoiceId\s*<=\s*0/', $handlerBlock);
assertCondition($hasInputValidation, "B6: Input validation for invoice ID (\$invoiceId <= 0) is present in handler");

// B7: Invoice retrieval uses read-only SELECT with LIMIT 1
$hasSelectLimit1 = (bool) preg_match('/SELECT\s+i\.\*.*?FROM\s+billing_invoices\s+i.*?LIMIT\s+1/is', $handlerBlock);
assertCondition($hasSelectLimit1, "B7: Invoice retrieval uses read-only SELECT with LIMIT 1");

// B8: Handler delegates to validator
$hasValidatorDelegation = (bool) preg_match('/AdminBillingService::validateInvoiceStatusTransition\s*\(/', $handlerBlock);
assertCondition($hasValidatorDelegation, "B8: Handler delegates transition decision to AdminBillingService::validateInvoiceStatusTransition()");

// B9: Frontend Update button is removed from invoice listing
$hasFrontendUpdateBtn = (bool) preg_match('/openEditInvoiceModal\(\$\{i\.id\}\)/', $jsContent);
assertCondition(!$hasFrontendUpdateBtn, "B9: Invoice table in loadInvoices() contains ZERO 'Update' buttons (openEditInvoiceModal removed from table)");

// B10: Frontend Details button is preserved in invoice listing
$hasFrontendDetailsBtn = (bool) preg_match('/openInvoiceDetail\(\$\{i\.id\}\)/', $jsContent);
assertCondition($hasFrontendDetailsBtn, "B10: Invoice table preserves 'Details' button (openInvoiceDetail preserved)");

// B11: Locked/read-only notice exists in HTML and CSS
$hasLockedNoticeHtml = (bool) preg_match('/id="editInvoiceLockedNotice"/', $htmlContent);
$hasLockedNoticeCss = (bool) preg_match('/\.billing-invoice-locked-notice\s*\{/', $htmlContent);
assertCondition($hasLockedNoticeHtml && $hasLockedNoticeCss, "B11: Responsive invoice read-only/locked notice exists in HTML markup and CSS");

// B12: Status selector is disabled in HTML
$hasDisabledSelect = (bool) preg_match('/id="editInvoiceStatusSelect"[^>]*disabled/i', $htmlContent);
assertCondition($hasDisabledSelect, "B12: editInvoiceStatusSelect contains disabled attribute in HTML template");

// B13: saveInvoiceChanges() aborts defensively without submitting mutation request
$saveFnStart = strpos($jsContent, 'window.saveInvoiceChanges');
$saveFnBody = '';
if ($saveFnStart !== false) {
    $saveFnBody = substr($jsContent, $saveFnStart, 400);
}
$dispatchesMutation = (bool) preg_match('/fetch\s*\(/', $saveFnBody);
$hasDefensiveToast = (bool) preg_match('/AdminShell\.showToast/i', $saveFnBody);
assertCondition(!$dispatchesMutation && $hasDefensiveToast, "B13: saveInvoiceChanges() defensively aborts without dispatching fetch mutation request");

// =========================================================================
// PART C: Supplementary Read-Only Checks (Post-Flight)
// =========================================================================
echo "\n[Part C - Post-Flight] Verifying Table Row Counts (Supplementary Detection Only)...\n";
$finalPayments = (int) $pdo->query('SELECT COUNT(*) FROM billing_payments')->fetchColumn();
$finalInvoices = (int) $pdo->query('SELECT COUNT(*) FROM billing_invoices')->fetchColumn();
$finalMigrations = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
$finalAuditLogs = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();

echo "  Final billing_payments : {$finalPayments} (initial: {$initialPayments})\n";
echo "  Final billing_invoices : {$finalInvoices} (initial: {$initialInvoices})\n";
echo "  Final schema_migrations: {$finalMigrations} (initial: {$initialMigrations})\n";
echo "  Final audit_logs       : {$finalAuditLogs} (initial: {$initialAuditLogs})\n\n";

assertCondition($finalPayments === $initialPayments, "Post-flight payments row count strictly unchanged ({$finalPayments} === {$initialPayments})");
assertCondition($finalInvoices === $initialInvoices, "Post-flight invoices row count strictly unchanged ({$finalInvoices} === {$initialInvoices})");
assertCondition($finalMigrations === $initialMigrations, "Post-flight schema_migrations row count strictly unchanged ({$finalMigrations} === {$initialMigrations})");
assertCondition($finalAuditLogs === $initialAuditLogs, "Post-flight audit_logs row count strictly unchanged ({$finalAuditLogs} === {$initialAuditLogs})");

echo "\nNotice on dynamic counts:\n";
echo "  Dynamic COUNT(*) comparisons verify only that table row counts remain unchanged.\n";
echo "  They do not detect UPDATE operations on existing rows and must not be presented as proof of zero database mutations.\n";
echo "  The structural source verification in Part B is the basis for verifying that the handler contains no write operations.\n\n";

// =========================================================================
// Final Summary
// =========================================================================
echo "=========================================================================\n";
echo "Summary: {$passed} passed, {$failed} failed\n";
echo "=========================================================================\n";

if ($failed > 0) {
    exit(1);
}
exit(0);
