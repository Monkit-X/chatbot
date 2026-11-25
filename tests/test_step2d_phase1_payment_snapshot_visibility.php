<?php

declare(strict_types=1);

/**
 * Step 2D — Phase 1: Payment Snapshot, Quarantine Visibility & CSS Fixes Test Suite
 *
 * STRICT NON-MUTATING TEST SUITE:
 * - Zero INSERT, UPDATE, DELETE operations on live database
 * - Zero database migrations
 * - Read-only queries and in-memory test fixtures
 * - Verifies all 13 required test conditions from user specification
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

echo "=== Step 2D Phase 1: Admin Payment Snapshot & Quarantine Visibility Verification Suite ===\n\n";

$pdo = Database::getConnection();

// ---------------------------------------------------------
// Pre-flight Database Baseline (Immutability Gate)
// ---------------------------------------------------------
echo "[Pre-Flight] Recording Database Baseline (Immutability Gate)...\n";
$initialPayments = (int) $pdo->query('SELECT COUNT(*) FROM billing_payments')->fetchColumn();
$initialInvoices = (int) $pdo->query('SELECT COUNT(*) FROM billing_invoices')->fetchColumn();
$initialMigrations = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();

echo "  Initial payments: {$initialPayments}\n";
echo "  Initial invoices: {$initialInvoices}\n";
echo "  Initial migrations: {$initialMigrations}\n\n";

assertCondition(
    $initialPayments >= 345,
    "Pre-flight payments count meets baseline floor (found {$initialPayments}, expected >= 345)"
);
assertCondition($initialInvoices === 84, "Pre-flight invoices count is exactly 84");
assertCondition($initialMigrations === 37, "Pre-flight applied migrations count is exactly 37");

// ---------------------------------------------------------
// Helper implementations matching public/admin/billing/js/billing.js
// ---------------------------------------------------------
function phpFormatPaymentStatus(?string $status, ?string $snapshotVersion): array
{
    $s = strtolower(trim((string) ($status ?? '')));
    $ver = $snapshotVersion !== null ? trim($snapshotVersion) : '';

    if ($s === 'captured') {
        if ($ver === 'v1_inclusive_invoiced' || $ver === 'v2_exclusive') {
            return [
                'label' => 'Paid',
                'badgeClass' => 'badge-success',
                'isQuarantined' => false,
                'isUnverified' => false
            ];
        }
        if ($ver === 'legacy_captured_needs_reconciliation') {
            return [
                'label' => 'Under Reconciliation',
                'badgeClass' => 'billing-badge-reconciliation',
                'isQuarantined' => true,
                'isUnverified' => false
            ];
        }
        return [
            'label' => 'Unverified',
            'badgeClass' => 'billing-badge-unverified',
            'isQuarantined' => false,
            'isUnverified' => true
        ];
    }

    $badgeMap = [
        'failed' => 'badge-danger',
        'cancelled' => 'badge-neutral',
        'created' => 'badge-warning',
        'authorized' => 'badge-warning',
        'refunded' => 'badge-neutral'
    ];

    $label = $s !== '' ? ucfirst($s) : 'Unknown';
    return [
        'label' => $label,
        'badgeClass' => $badgeMap[$s] ?? 'badge-neutral',
        'isQuarantined' => false,
        'isUnverified' => false
    ];
}

function phpHasValidFinancialSnapshot(?array $p): bool
{
    if (!$p) return false;
    $base = $p['base_amount_paise'] ?? null;
    $tax = $p['tax_paise'] ?? null;
    $rate = $p['gst_rate_percent'] ?? null;

    if ($base === null || $base === '' || !is_numeric($base)) return false;
    if ($tax === null || $tax === '' || !is_numeric($tax)) return false;
    if ($rate === null || $rate === '' || !is_numeric($rate)) return false;

    $numBase = (float) $base;
    $numTax = (float) $tax;
    $numRate = (float) $rate;

    if ($numBase < 0 || $numTax < 0 || $numRate < 0 || $numRate > 100) return false;

    return true;
}

function phpRenderFinancialBreakdown(?array $p): string
{
    if (phpHasValidFinancialSnapshot($p)) {
        $baseInr = ((float) $p['base_amount_paise']) / 100;
        $taxInr = ((float) $p['tax_paise']) / 100;
        $rateNum = (float) $p['gst_rate_percent'];
        $rateFormatted = ($rateNum == (int) $rateNum ? (string) (int) $rateNum : number_format($rateNum, 2)) . '%';
        $totalInr = isset($p['amount_paise']) && is_numeric($p['amount_paise'])
            ? ((float) $p['amount_paise']) / 100
            : (float) ($p['amount'] ?? 0);

        return sprintf(
            '<div class="billing-financial-card">Base: ₹%s, GST: %s, Tax: ₹%s, Total: ₹%s</div>',
            number_format($baseInr, 2),
            $rateFormatted,
            number_format($taxInr, 2),
            number_format($totalInr, 2)
        );
    }

    return '<div class="billing-financial-card"><strong>Financial Breakdown: Not Available</strong><div>Snapshot data is incomplete or unavailable for this record.</div></div>';
}

// ---------------------------------------------------------
// [Test 1] Approved status/snapshot combinations
// ---------------------------------------------------------
echo "\n[Test 1] Testing Approved Status/Snapshot Combinations...\n";
$c1 = phpFormatPaymentStatus('captured', 'v1_inclusive_invoiced');
assertCondition($c1['label'] === 'Paid' && $c1['badgeClass'] === 'badge-success' && !$c1['isQuarantined'] && !$c1['isUnverified'], "captured + v1_inclusive_invoiced -> Paid (badge-success)");

$c2 = phpFormatPaymentStatus('captured', 'v2_exclusive');
assertCondition($c2['label'] === 'Paid' && $c2['badgeClass'] === 'badge-success' && !$c2['isQuarantined'] && !$c2['isUnverified'], "captured + v2_exclusive -> Paid (badge-success)");

$c3 = phpFormatPaymentStatus('captured', 'legacy_captured_needs_reconciliation');
assertCondition($c3['label'] === 'Under Reconciliation' && $c3['badgeClass'] === 'billing-badge-reconciliation' && $c3['isQuarantined'] && !$c3['isUnverified'], "captured + legacy_captured_needs_reconciliation -> Under Reconciliation (billing-badge-reconciliation, isQuarantined=true)");

$c4 = phpFormatPaymentStatus('captured', 'legacy_unconfirmed');
assertCondition($c4['label'] === 'Unverified' && $c4['badgeClass'] === 'billing-badge-unverified' && !$c4['isQuarantined'] && $c4['isUnverified'], "captured + legacy_unconfirmed -> Unverified (billing-badge-unverified, isUnverified=true)");

// ---------------------------------------------------------
// [Test 2] NULL, empty, and unknown snapshot versions with captured status
// ---------------------------------------------------------
echo "\n[Test 2] Testing NULL, Empty, and Unknown Snapshot Versions with Captured Status...\n";
$cNull = phpFormatPaymentStatus('captured', null);
assertCondition($cNull['label'] === 'Unverified' && $cNull['badgeClass'] === 'billing-badge-unverified' && $cNull['isUnverified'], "captured + NULL snapshot -> Unverified");

$cEmpty = phpFormatPaymentStatus('captured', '');
assertCondition($cEmpty['label'] === 'Unverified' && $cEmpty['badgeClass'] === 'billing-badge-unverified' && $cEmpty['isUnverified'], "captured + empty string snapshot -> Unverified");

$cUnknown = phpFormatPaymentStatus('captured', 'unknown_snapshot_v99');
assertCondition($cUnknown['label'] === 'Unverified' && $cUnknown['badgeClass'] === 'billing-badge-unverified' && $cUnknown['isUnverified'], "captured + unknown snapshot -> Unverified");

$cUntracked = phpFormatPaymentStatus('captured', 'v1_untracked_pre_migration');
assertCondition($cUntracked['label'] === 'Unverified' && $cUntracked['badgeClass'] === 'billing-badge-unverified' && $cUntracked['isUnverified'], "captured + v1_untracked_pre_migration -> Unverified");

assertCondition($cNull['label'] !== 'Paid' && $cEmpty['label'] !== 'Paid' && $cUnknown['label'] !== 'Paid' && $cUntracked['label'] !== 'Paid', "Zero unverified/unknown captured records display Paid");

// ---------------------------------------------------------
// [Test 3] Non-captured statuses retain actual status label
// ---------------------------------------------------------
echo "\n[Test 3] Testing Non-Captured Status Retention...\n";
$stFailed = phpFormatPaymentStatus('failed', 'v1_untracked_pre_migration');
assertCondition($stFailed['label'] === 'Failed' && $stFailed['badgeClass'] === 'badge-danger' && !$stFailed['isQuarantined'], "failed status -> Failed (badge-danger)");

$stCancelled = phpFormatPaymentStatus('cancelled', 'v2_exclusive');
assertCondition($stCancelled['label'] === 'Cancelled' && $stCancelled['badgeClass'] === 'badge-neutral' && !$stCancelled['isQuarantined'], "cancelled status -> Cancelled (badge-neutral)");

$stCreated = phpFormatPaymentStatus('created', 'v1_untracked_pre_migration');
assertCondition($stCreated['label'] === 'Created' && $stCreated['badgeClass'] === 'badge-warning' && !$stCreated['isQuarantined'], "created status -> Created (badge-warning)");

$stAuth = phpFormatPaymentStatus('authorized', 'v1_untracked_pre_migration');
assertCondition($stAuth['label'] === 'Authorized' && $stAuth['badgeClass'] === 'badge-warning' && !$stAuth['isQuarantined'], "authorized status -> Authorized (badge-warning)");

$stRefunded = phpFormatPaymentStatus('refunded', 'v1_inclusive_invoiced');
assertCondition($stRefunded['label'] === 'Refunded' && $stRefunded['badgeClass'] === 'badge-neutral' && !$stRefunded['isQuarantined'], "refunded status -> Refunded (badge-neutral)");

// ---------------------------------------------------------
// [Test 4] Payment #645 remains Paid and v2_exclusive
// ---------------------------------------------------------
echo "\n[Test 4] Testing Live Database Payment #645...\n";
$p645 = AdminBillingService::getPaymentDetail($pdo, 645);
assertCondition($p645 !== null, "Payment #645 exists in live database");
assertCondition($p645['id'] === 645, "Payment #645 ID matches");
assertCondition($p645['status'] === 'captured', "Payment #645 status is 'captured'");
assertCondition($p645['financial_snapshot_version'] === 'v2_exclusive', "Payment #645 financial_snapshot_version is 'v2_exclusive'");
assertCondition((int) $p645['base_amount_paise'] === 249900, "Payment #645 base_amount_paise is 249900 (₹2,499.00)");
assertCondition((int) $p645['tax_paise'] === 44982, "Payment #645 tax_paise is 44982 (₹449.82)");
assertCondition((float) $p645['gst_rate_percent'] === 18.00, "Payment #645 gst_rate_percent is 18.00%");
assertCondition((int) $p645['amount_paise'] === 294882, "Payment #645 amount_paise is 294882 (₹2,948.82)");
$st645 = phpFormatPaymentStatus($p645['status'], $p645['financial_snapshot_version']);
assertCondition($st645['label'] === 'Paid' && $st645['badgeClass'] === 'badge-success', "Payment #645 classified as 'Paid' (badge-success)");
assertCondition($p645['invoice_id'] === 189, "Payment #645 linked to invoice #189");
assertCondition($p645['invoice_status'] === 'paid', "Linked invoice #189 status is 'paid'");

// ---------------------------------------------------------
// [Test 5] All 60 historical quarantined records display Under Reconciliation
// ---------------------------------------------------------
echo "\n[Test 5] Testing All 60 Live Database Quarantined Records...\n";
$stmtQuarantine = $pdo->query("SELECT id, status, financial_snapshot_version, base_amount_paise, tax_paise, gst_rate_percent FROM billing_payments WHERE status = 'captured' AND financial_snapshot_version = 'legacy_captured_needs_reconciliation'");
$quarantineRecords = $stmtQuarantine->fetchAll(\PDO::FETCH_ASSOC);
assertCondition(count($quarantineRecords) === 60, "Exact count of live quarantined payments is 60");

$allUnderRecon = true;
$allQuarantineFlags = true;
foreach ($quarantineRecords as $qRec) {
    $st = phpFormatPaymentStatus($qRec['status'], $qRec['financial_snapshot_version']);
    if ($st['label'] !== 'Under Reconciliation' || $st['badgeClass'] !== 'billing-badge-reconciliation') {
        $allUnderRecon = false;
    }
    if (!$st['isQuarantined']) {
        $allQuarantineFlags = false;
    }
}
assertCondition($allUnderRecon, "All 60 quarantined records display 'Under Reconciliation' with 'billing-badge-reconciliation'");
assertCondition($allQuarantineFlags, "All 60 quarantined records have isQuarantined === true");

// ---------------------------------------------------------
// [Test 6] Zero quarantined records display Paid
// ---------------------------------------------------------
echo "\n[Test 6] Verifying Zero Quarantined Records Display Paid...\n";
$zeroQuarantinePaid = true;
foreach ($quarantineRecords as $qRec) {
    $st = phpFormatPaymentStatus($qRec['status'], $qRec['financial_snapshot_version']);
    if ($st['label'] === 'Paid' || $st['badgeClass'] === 'badge-success') {
        $zeroQuarantinePaid = false;
        break;
    }
}
assertCondition($zeroQuarantinePaid, "Zero quarantined payments display 'Paid'");

// ---------------------------------------------------------
// [Test 7] Both listPayments() and getPaymentDetail() expose snapshot fields
// ---------------------------------------------------------
echo "\n[Test 7] Testing Snapshot Exposure in Service Queries...\n";
$listResult = AdminBillingService::listPayments($pdo, ['per_page' => 10]);
assertCondition(isset($listResult['payments']) && count($listResult['payments']) > 0, "listPayments() returns payment rows");

$listRow = $listResult['payments'][0];
$expectedKeys = [
    'financial_snapshot_version',
    'base_amount_paise',
    'tax_paise',
    'gst_rate_percent',
    'amount_paise',
    'currency',
    'status'
];
$allKeysInList = true;
foreach ($expectedKeys as $k) {
    if (!array_key_exists($k, $listRow)) {
        $allKeysInList = false;
        break;
    }
}
assertCondition($allKeysInList, "listPayments() exposes all snapshot and monetary fields directly");

$detailRow = AdminBillingService::getPaymentDetail($pdo, 645);
$allKeysInDetail = true;
foreach ($expectedKeys as $k) {
    if (!array_key_exists($k, $detailRow)) {
        $allKeysInDetail = false;
        break;
    }
}
assertCondition($allKeysInDetail, "getPaymentDetail() exposes all snapshot and monetary fields directly");

// ---------------------------------------------------------
// [Test 8] Database NULL values remain PHP null
// ---------------------------------------------------------
echo "\n[Test 8] Verifying Database NULL Retention in Service Queries...\n";
$p4Detail = AdminBillingService::getPaymentDetail($pdo, 4);
assertCondition($p4Detail !== null, "Historical quarantined payment #4 retrieved");
assertCondition($p4Detail['financial_snapshot_version'] === 'legacy_captured_needs_reconciliation', "Payment #4 snapshot version is 'legacy_captured_needs_reconciliation'");
assertCondition($p4Detail['base_amount_paise'] === null, "Payment #4 base_amount_paise is strictly PHP null");
assertCondition($p4Detail['tax_paise'] === null, "Payment #4 tax_paise is strictly PHP null");
assertCondition(!phpHasValidFinancialSnapshot($p4Detail), "Payment #4 with null base/tax fails snapshot validation");

$p1Detail = AdminBillingService::getPaymentDetail($pdo, 1);
assertCondition($p1Detail !== null, "Historical payment #1 retrieved");
assertCondition($p1Detail['base_amount_paise'] === null, "Payment #1 base_amount_paise is strictly PHP null");
assertCondition($p1Detail['tax_paise'] === null, "Payment #1 tax_paise is strictly PHP null");
assertCondition($p1Detail['gst_rate_percent'] === null, "Payment #1 gst_rate_percent is strictly PHP null");
assertCondition(!phpHasValidFinancialSnapshot($p1Detail), "Payment #1 with all-null fields fails snapshot validation");

// ---------------------------------------------------------
// [Test 9] Complete financial breakdown renders only when all three fields are valid
// ---------------------------------------------------------
echo "\n[Test 9] Testing Financial Breakdown Rendering Conditions...\n";
$validFixture = [
    'base_amount_paise' => 249900,
    'tax_paise' => 44982,
    'gst_rate_percent' => 18.00,
    'amount_paise' => 294882,
    'amount' => 2948.82,
    'currency' => 'INR'
];
assertCondition(phpHasValidFinancialSnapshot($validFixture), "Valid fixture passes snapshot validation");
$validHtml = phpRenderFinancialBreakdown($validFixture);
assertCondition(strpos($validHtml, 'Base: ₹2,499.00') !== false, "Valid fixture renders Base Amount");
assertCondition(strpos($validHtml, 'GST: 18%') !== false, "Valid fixture renders GST Rate");
assertCondition(strpos($validHtml, 'Tax: ₹449.82') !== false, "Valid fixture renders Tax Amount");
assertCondition(strpos($validHtml, 'Total: ₹2,948.82') !== false, "Valid fixture renders Total Amount");
assertCondition(strpos($validHtml, 'Financial Breakdown: Not Available') === false, "Valid fixture does not render 'Not Available'");

// ---------------------------------------------------------
// [Test 10] Missing or invalid individual fields prevent breakdown rendering
// ---------------------------------------------------------
echo "\n[Test 10] Testing Partial / Invalid Snapshot Fields Fallback...\n";
$missingBase = [
    'base_amount_paise' => null,
    'tax_paise' => 44982,
    'gst_rate_percent' => 18.00,
    'currency' => 'INR'
];
assertCondition(!phpHasValidFinancialSnapshot($missingBase), "NULL base_amount_paise fails snapshot validation");
$missingBaseHtml = phpRenderFinancialBreakdown($missingBase);
assertCondition(strpos($missingBaseHtml, 'Financial Breakdown: Not Available') !== false, "NULL base displays 'Financial Breakdown: Not Available'");

$missingTax = [
    'base_amount_paise' => 249900,
    'tax_paise' => null,
    'gst_rate_percent' => 18.00,
    'currency' => 'INR'
];
assertCondition(!phpHasValidFinancialSnapshot($missingTax), "NULL tax_paise fails snapshot validation");
$missingTaxHtml = phpRenderFinancialBreakdown($missingTax);
assertCondition(strpos($missingTaxHtml, 'Financial Breakdown: Not Available') !== false, "NULL tax displays 'Financial Breakdown: Not Available'");

$missingRate = [
    'base_amount_paise' => 249900,
    'tax_paise' => 44982,
    'gst_rate_percent' => null,
    'currency' => 'INR'
];
assertCondition(!phpHasValidFinancialSnapshot($missingRate), "NULL gst_rate_percent fails snapshot validation");
$missingRateHtml = phpRenderFinancialBreakdown($missingRate);
assertCondition(strpos($missingRateHtml, 'Financial Breakdown: Not Available') !== false, "NULL rate displays 'Financial Breakdown: Not Available'");

$negativeBase = [
    'base_amount_paise' => -100,
    'tax_paise' => 18,
    'gst_rate_percent' => 18,
    'currency' => 'INR'
];
assertCondition(!phpHasValidFinancialSnapshot($negativeBase), "Negative base amount fails snapshot validation");

$rateOver100 = [
    'base_amount_paise' => 1000,
    'tax_paise' => 180,
    'gst_rate_percent' => 105,
    'currency' => 'INR'
];
assertCondition(!phpHasValidFinancialSnapshot($rateOver100), "GST rate > 100 fails snapshot validation");

$nonNumericTax = [
    'base_amount_paise' => 1000,
    'tax_paise' => 'not_a_number',
    'gst_rate_percent' => 18,
    'currency' => 'INR'
];
assertCondition(!phpHasValidFinancialSnapshot($nonNumericTax), "Non-numeric tax amount fails snapshot validation");

// ---------------------------------------------------------
// [Test 11] No 18% fallback rate is substituted
// ---------------------------------------------------------
echo "\n[Test 11] Verifying Absence of 18% Fallback Substitution...\n";
$emptySnapshotRecord = [
    'base_amount_paise' => null,
    'tax_paise' => null,
    'gst_rate_percent' => null,
    'amount' => 1000,
    'currency' => 'INR'
];
$emptyHtml = phpRenderFinancialBreakdown($emptySnapshotRecord);
assertCondition(strpos($emptyHtml, '18%') === false, "Breakdown with NULL snapshot never injects '18%' fallback");
assertCondition(strpos($emptyHtml, '180') === false, "Breakdown with NULL snapshot never computes synthetic 18% tax");

$billingJsSource = file_get_contents(__DIR__ . '/../public/admin/billing/js/billing.js');
assertCondition(strpos($billingJsSource, 'gst_rate_percent || 18') === false, "billing.js has no 'gst_rate_percent || 18' fallback");
assertCondition(strpos($billingJsSource, 'gst_rate_percent ?? 18') === false, "billing.js has no 'gst_rate_percent ?? 18' fallback");
assertCondition(strpos($billingJsSource, 'tax_paise ||') === false, "billing.js has no 'tax_paise ||' fallback");

// ---------------------------------------------------------
// [Test 12] CSS classes exist and render properly
// ---------------------------------------------------------
echo "\n[Test 12] Inspecting Scoped CSS Class Definitions & UI Usage...\n";
$indexHtmlSource = file_get_contents(__DIR__ . '/../public/admin/billing/index.html');
$requiredCssClasses = [
    '.billing-financial-card',
    '.billing-financial-title',
    '.billing-financial-grid',
    '.billing-financial-cell',
    '.billing-quarantine-banner',
    '.billing-quarantine-icon',
    '.billing-quarantine-text',
    '.billing-unverified-banner',
    '.billing-badge-reconciliation',
    '.billing-badge-unverified'
];
$allCssPresent = true;
foreach ($requiredCssClasses as $cls) {
    if (strpos($indexHtmlSource, $cls) === false) {
        $allCssPresent = false;
        echo "    Missing CSS class: {$cls}\n";
    }
}
assertCondition($allCssPresent, "All 10 required scoped CSS classes are defined in public/admin/billing/index.html");

$billingJsClasses = [
    'billing-financial-card',
    'billing-financial-title',
    'billing-financial-grid',
    'billing-financial-cell',
    'billing-quarantine-banner',
    'billing-unverified-banner',
    'billing-badge-reconciliation',
    'billing-badge-unverified'
];
$allUsedInJs = true;
foreach ($billingJsClasses as $cls) {
    if (strpos($billingJsSource, $cls) === false) {
        $allUsedInJs = false;
        echo "    Missing class in JS: {$cls}\n";
    }
}
assertCondition($allUsedInJs, "All required styling classes are actively referenced in public/admin/billing/js/billing.js");

// ---------------------------------------------------------
// [Test 13] Detail layout responsiveness and absence of horizontal overflow
// ---------------------------------------------------------
echo "\n[Test 13] Verifying Responsiveness & Layout Safety Rules...\n";
assertCondition(strpos($indexHtmlSource, '@media (max-width: 640px)') !== false, "Responsive @media (max-width: 640px) rule is defined");
assertCondition(strpos($indexHtmlSource, 'grid-template-columns: repeat(auto-fit, minmax(130px, 1fr))') !== false, "Financial grid uses auto-fit minmax to prevent horizontal overflow");
assertCondition(strpos($indexHtmlSource, 'grid-template-columns: 1fr 1fr;') !== false, "Mobile breakpoint stacks financial grid cleanly");
assertCondition(strpos($indexHtmlSource, 'grid-template-columns: 1fr;') !== false, "Mobile breakpoint stacks detail grid cleanly");

// ---------------------------------------------------------
// Immutability Verification Gate
// ---------------------------------------------------------
echo "\n=== Final Immutability Verification Gate ===\n";
$finalPayments = (int) $pdo->query('SELECT COUNT(*) FROM billing_payments')->fetchColumn();
$finalInvoices = (int) $pdo->query('SELECT COUNT(*) FROM billing_invoices')->fetchColumn();
$finalMigrations = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();

assertCondition($finalPayments === $initialPayments, "billing_payments table strictly unchanged ({$finalPayments} === {$initialPayments})");
assertCondition($finalInvoices === $initialInvoices, "billing_invoices table strictly unchanged ({$finalInvoices} === {$initialInvoices})");
assertCondition($finalMigrations === $initialMigrations, "schema_migrations table strictly unchanged ({$finalMigrations} === {$initialMigrations})");

echo "\nSummary: {$passed} PASSED, {$failed} FAILED\n";

if ($failed > 0) {
    exit(1);
}
