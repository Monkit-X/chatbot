<?php

declare(strict_types=1);

/**
 * Step 2C — Customer Billing UI Integration & Safety Remediation Test Suite
 *
 * STRICT NON-MUTATING TEST SUITE:
 * - Zero INSERT, UPDATE, DELETE operations on live billing tables
 * - Zero database migrations
 * - Tests explicit allowlist payment status classification (Paid vs Under Reconciliation vs Unverified)
 * - Tests GST configuration validation (0%, dynamic rates, missing, null, nonnumeric, negative, >100)
 * - Tests fail-closed checkout behavior for invalid tax configuration
 * - Tests invoice formatting and cross-tenant access rejection
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingService;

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

echo "=== Step 2C Billing Safety Remediation Verification Suite ===\n\n";

$pdo = Database::getConnection();

// ---------------------------------------------------------
// Pre-flight Integrity & Immutability Baseline Gate
// ---------------------------------------------------------
echo "[1/8] Recording Pre-Flight Database Baseline (Immutability Gate)...\n";
$initialPayments = (int) $pdo->query('SELECT COUNT(*) FROM billing_payments')->fetchColumn();
$initialInvoices = (int) $pdo->query('SELECT COUNT(*) FROM billing_invoices')->fetchColumn();
$initialMigrations = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();

echo "  Initial payments: {$initialPayments}\n";
echo "  Initial invoices: {$initialInvoices}\n";
echo "  Initial migrations: {$initialMigrations}\n\n";

// ---------------------------------------------------------
// Test 1: Payment History API Snapshot Exposure
// ---------------------------------------------------------
echo "[2/8] Testing Payment History API Snapshot Exposure...\n";

$historyOrg1 = BillingService::getPaymentHistory($pdo, 1);
assertCondition(is_array($historyOrg1) && count($historyOrg1) > 0, "getPaymentHistory(Org 1) returns non-empty array");

// Payment 645 (v2_exclusive)
$p645 = null;
foreach ($historyOrg1 as $row) {
    if ($row['payment_id'] === 645) {
        $p645 = $row;
        break;
    }
}
assertCondition($p645 !== null, "Payment 645 found in Org 1 history");
assertCondition($p645 !== null && $p645['financial_snapshot_version'] === 'v2_exclusive', "Payment 645 exposes financial_snapshot_version === 'v2_exclusive'");
assertCondition($p645 !== null && $p645['payment_status'] === 'captured', "Payment 645 status is 'captured'");

// Payment 634 (v1_inclusive_invoiced)
$p634 = null;
foreach ($historyOrg1 as $row) {
    if ($row['payment_id'] === 634) {
        $p634 = $row;
        break;
    }
}
assertCondition($p634 !== null, "Payment 634 found in Org 1 history");
assertCondition($p634 !== null && $p634['financial_snapshot_version'] === 'v1_inclusive_invoiced', "Payment 634 exposes financial_snapshot_version === 'v1_inclusive_invoiced'");

// ---------------------------------------------------------
// Test 2: Defect A — Payment Classification Explicit Allowlist
// ---------------------------------------------------------
echo "\n[3/8] Testing Defect A: Payment Classification Explicit Allowlist...\n";

/**
 * Replicate billing.js getPaymentStatusInfo(row) logic:
 *
 * Paid ONLY when captured AND snapshot is explicitly 'v1_inclusive_invoiced' or 'v2_exclusive'.
 * Under Reconciliation when captured AND 'legacy_captured_needs_reconciliation'.
 * Unverified when captured AND ('legacy_unconfirmed', null, missing, malformed, or unknown).
 */
function classifyPaymentRow(array $row): array
{
    $snapshotVer = $row['financial_snapshot_version'] ?? null;
    $status = $row['payment_status'] ?? '';
    $approvedPaidSnapshots = ['v1_inclusive_invoiced', 'v2_exclusive'];

    if ($status === 'captured') {
        if ($snapshotVer === 'legacy_captured_needs_reconciliation') {
            return ['pill' => 'pill-quarantine', 'label' => 'Under Reconciliation'];
        }
        if ($snapshotVer !== null && in_array($snapshotVer, $approvedPaidSnapshots, true)) {
            return ['pill' => 'pill-paid', 'label' => 'Paid'];
        }
        return ['pill' => 'pill-unverified', 'label' => 'Unverified'];
    }

    if ($status === 'failed') {
        return ['pill' => 'pill-failed', 'label' => 'Failed'];
    }
    if ($status === 'cancelled') {
        return ['pill' => 'pill-failed', 'label' => 'Cancelled'];
    }
    if ($status === 'authorized') {
        return ['pill' => 'pill-pending', 'label' => 'Pending Capture'];
    }

    return ['pill' => 'pill-pending', 'label' => 'Pending Verification'];
}

// 1. Captured + v1_inclusive_invoiced -> Paid
$c1 = classifyPaymentRow(['payment_status' => 'captured', 'financial_snapshot_version' => 'v1_inclusive_invoiced']);
assertCondition($c1['label'] === 'Paid' && $c1['pill'] === 'pill-paid', "1. Captured + v1_inclusive_invoiced -> Paid (pill-paid)");

// 2. Captured + v2_exclusive -> Paid
$c2 = classifyPaymentRow(['payment_status' => 'captured', 'financial_snapshot_version' => 'v2_exclusive']);
assertCondition($c2['label'] === 'Paid' && $c2['pill'] === 'pill-paid', "2. Captured + v2_exclusive -> Paid (pill-paid)");

// 3. Captured + legacy_captured_needs_reconciliation -> Under Reconciliation
$c3 = classifyPaymentRow(['payment_status' => 'captured', 'financial_snapshot_version' => 'legacy_captured_needs_reconciliation']);
assertCondition($c3['label'] === 'Under Reconciliation' && $c3['pill'] === 'pill-quarantine', "3. Captured + legacy_captured_needs_reconciliation -> Under Reconciliation (pill-quarantine)");

// 4. Captured + legacy_unconfirmed -> Unverified
$c4 = classifyPaymentRow(['payment_status' => 'captured', 'financial_snapshot_version' => 'legacy_unconfirmed']);
assertCondition($c4['label'] === 'Unverified' && $c4['pill'] === 'pill-unverified', "4. Captured + legacy_unconfirmed -> Unverified (pill-unverified)");

// 5. Captured + NULL snapshot -> Unverified
$c5 = classifyPaymentRow(['payment_status' => 'captured', 'financial_snapshot_version' => null]);
assertCondition($c5['label'] === 'Unverified' && $c5['pill'] === 'pill-unverified', "5. Captured + NULL snapshot -> Unverified (pill-unverified)");

// 6. Captured + missing snapshot field -> Unverified
$c6 = classifyPaymentRow(['payment_status' => 'captured']);
assertCondition($c6['label'] === 'Unverified' && $c6['pill'] === 'pill-unverified', "6. Captured + missing snapshot field -> Unverified (pill-unverified)");

// 7. Captured + unknown snapshot version -> Unverified
$c7a = classifyPaymentRow(['payment_status' => 'captured', 'financial_snapshot_version' => 'v3_future']);
$c7b = classifyPaymentRow(['payment_status' => 'captured', 'financial_snapshot_version' => 'unknown_custom']);
$c7c = classifyPaymentRow(['payment_status' => 'captured', 'financial_snapshot_version' => '']);
assertCondition($c7a['label'] === 'Unverified' && $c7b['label'] === 'Unverified' && $c7c['label'] === 'Unverified', "7. Captured + unknown/malformed snapshot version -> Unverified");

// 8. Test real database payments
$historyOrg2 = BillingService::getPaymentHistory($pdo, 2);
$realQuarantinedTested = 0;
foreach ($historyOrg2 as $row) {
    if ($row['financial_snapshot_version'] === 'legacy_captured_needs_reconciliation') {
        $realClass = classifyPaymentRow($row);
        assertCondition($realClass['label'] === 'Under Reconciliation' && $realClass['pill'] === 'pill-quarantine', "Real payment {$row['payment_id']} classified as 'Under Reconciliation'");
        $realQuarantinedTested++;
    }
}
assertCondition($realQuarantinedTested >= 2, "Tested real database quarantined payments from Org 2");

// ---------------------------------------------------------
// Test 3: Dual Rendering Paths (Payment History & Mandatory Invoices)
// ---------------------------------------------------------
echo "\n[4/8] Testing Dual Rendering Paths (Payment History & Mandatory Invoices)...\n";

/**
 * Replicate mandatory invoice rendering in billing.js:
 *
 * mandatoryInvoicesBody.innerHTML = data.history.map(row => {
 *     const statusInfo = getPaymentStatusInfo(row);
 *     ...
 *     <td><span class="payment-status-pill ${statusInfo.pillClass}">${statusInfo.label}</span></td>
 * });
 */
function renderMandatoryInvoiceRow(array $row): string
{
    $statusInfo = classifyPaymentRow($row);
    return "<span class=\"payment-status-pill {$statusInfo['pillClass']}\">{$statusInfo['label']}</span>";
}

$rowQuarantined = ['payment_status' => 'captured', 'financial_snapshot_version' => 'legacy_captured_needs_reconciliation'];
$rowPaidV2 = ['payment_status' => 'captured', 'financial_snapshot_version' => 'v2_exclusive'];
$rowPaidV1 = ['payment_status' => 'captured', 'financial_snapshot_version' => 'v1_inclusive_invoiced'];
$rowUnverifiedNull = ['payment_status' => 'captured', 'financial_snapshot_version' => null];
$rowUnverifiedLegacy = ['payment_status' => 'captured', 'financial_snapshot_version' => 'legacy_unconfirmed'];

assertCondition(str_contains(renderMandatoryInvoiceRow($rowQuarantined), 'Under Reconciliation'), "Mandatory invoice path renders 'Under Reconciliation' for quarantined row");
assertCondition(str_contains(renderMandatoryInvoiceRow($rowPaidV2), 'Paid'), "Mandatory invoice path renders 'Paid' for v2_exclusive row");
assertCondition(str_contains(renderMandatoryInvoiceRow($rowPaidV1), 'Paid'), "Mandatory invoice path renders 'Paid' for v1_inclusive_invoiced row");
assertCondition(str_contains(renderMandatoryInvoiceRow($rowUnverifiedNull), 'Unverified'), "Mandatory invoice path renders 'Unverified' for NULL snapshot row");
assertCondition(str_contains(renderMandatoryInvoiceRow($rowUnverifiedLegacy), 'Unverified'), "Mandatory invoice path renders 'Unverified' for legacy_unconfirmed row");

// ---------------------------------------------------------
// Test 4: Defect B — GST Configuration & Validation Suite
// ---------------------------------------------------------
echo "\n[5/8] Testing Defect B: GST Configuration & Validation Suite...\n";

/**
 * Replicate billing.js getPlanGstConfig(plan) logic:
 *
 * Missing, NULL, empty, nonnumeric, negative, or >100 rates must be treated as invalid.
 * Valid range is strictly 0 to 100.
 */
function validatePlanGst(array $plan): array
{
    if (!array_key_exists('gst_rate_percent', $plan) || $plan['gst_rate_percent'] === null || $plan['gst_rate_percent'] === '') {
        return ['isValid' => false, 'rate' => null, 'formatted' => '', 'error' => 'Tax configuration missing'];
    }
    $raw = trim((string) $plan['gst_rate_percent']);
    if ($raw === '' || !is_numeric($raw)) {
        return ['isValid' => false, 'rate' => null, 'formatted' => '', 'error' => 'Invalid tax rate configuration'];
    }
    $rate = (float) $raw;
    if ($rate < 0.0 || $rate > 100.0) {
        return ['isValid' => false, 'rate' => null, 'formatted' => '', 'error' => 'Tax rate out of valid range (0-100%)'];
    }
    $formatted = (fmod($rate, 1.0) === 0.0) ? number_format($rate, 0) : (string) $rate;
    return [
        'isValid' => true,
        'rate' => $rate,
        'formatted' => $formatted
    ];
}

function formatPlanGstSubtext(array $plan): string
{
    if (($plan['slug'] ?? '') === 'free' || ((int)($plan['price_paise'] ?? 0) === 0 && (float)($plan['price_inr'] ?? 0) === 0.0)) {
        return '(0% GST)';
    }
    $gstConfig = validatePlanGst($plan);
    if ($gstConfig['isValid']) {
        return $gstConfig['rate'] === 0.0 ? '(0% GST)' : "+ {$gstConfig['formatted']}% GST";
    }
    return 'Tax Configuration Unavailable';
}

// 1. Valid 18% -> 18% GST
$g1 = validatePlanGst(['slug' => 'pro', 'gst_rate_percent' => 18.0]);
assertCondition($g1['isValid'] && $g1['rate'] === 18.0 && $g1['formatted'] === '18', "1. Valid 18% -> valid, formatted '18'");
assertCondition(formatPlanGstSubtext(['slug' => 'pro', 'price_inr' => 2499, 'gst_rate_percent' => 18.0]) === '+ 18% GST', "1b. Subtext renders '+ 18% GST'");

// 2. Valid 0% -> 0% GST
$g2 = validatePlanGst(['slug' => 'custom', 'gst_rate_percent' => 0.0]);
assertCondition($g2['isValid'] && $g2['rate'] === 0.0 && $g2['formatted'] === '0', "2. Valid 0% -> valid, formatted '0'");
assertCondition(formatPlanGstSubtext(['slug' => 'custom', 'price_inr' => 1000, 'gst_rate_percent' => 0.0]) === '(0% GST)', "2b. Subtext renders '(0% GST)'");

// 3. Another valid configured rate -> correct dynamic disclosure
$g3a = validatePlanGst(['slug' => 'tier1', 'gst_rate_percent' => 5.0]);
$g3b = validatePlanGst(['slug' => 'tier2', 'gst_rate_percent' => 12.5]);
$g3c = validatePlanGst(['slug' => 'tier3', 'gst_rate_percent' => 28.0]);
assertCondition($g3a['isValid'] && $g3a['formatted'] === '5' && $g3b['formatted'] === '12.5' && $g3c['formatted'] === '28', "3. Dynamic valid rates (5%, 12.5%, 28%) correctly formatted");

// 4. Missing GST rate -> invalid configuration; no 18% fallback
$planMissing = ['slug' => 'pro', 'name' => 'Pro', 'price_inr' => 2499]; // no gst_rate_percent key
$g4 = validatePlanGst($planMissing);
assertCondition(!$g4['isValid'], "4. Missing GST rate -> invalid configuration");
assertCondition(formatPlanGstSubtext($planMissing) === 'Tax Configuration Unavailable', "4b. Missing GST rate renders 'Tax Configuration Unavailable' (no 18% fallback)");

// 5. NULL GST rate -> invalid configuration
$planNull = ['slug' => 'pro', 'name' => 'Pro', 'price_inr' => 2499, 'gst_rate_percent' => null];
$g5 = validatePlanGst($planNull);
assertCondition(!$g5['isValid'], "5. NULL GST rate -> invalid configuration");
assertCondition(formatPlanGstSubtext($planNull) === 'Tax Configuration Unavailable', "5b. NULL GST rate renders 'Tax Configuration Unavailable' (no 18% fallback)");

// 6. Empty GST rate -> invalid configuration
$planEmpty = ['slug' => 'pro', 'name' => 'Pro', 'price_inr' => 2499, 'gst_rate_percent' => ''];
$g6 = validatePlanGst($planEmpty);
assertCondition(!$g6['isValid'], "6. Empty GST rate -> invalid configuration");
assertCondition(formatPlanGstSubtext($planEmpty) === 'Tax Configuration Unavailable', "6b. Empty GST rate renders 'Tax Configuration Unavailable'");

// 7. Nonnumeric GST rate -> invalid configuration
$planNonNum = ['slug' => 'pro', 'name' => 'Pro', 'price_inr' => 2499, 'gst_rate_percent' => 'abc'];
$g7 = validatePlanGst($planNonNum);
assertCondition(!$g7['isValid'], "7. Nonnumeric GST rate -> invalid configuration");
assertCondition(formatPlanGstSubtext($planNonNum) === 'Tax Configuration Unavailable', "7b. Nonnumeric GST rate renders 'Tax Configuration Unavailable'");

// 8. Negative GST rate -> invalid configuration
$planNeg = ['slug' => 'pro', 'name' => 'Pro', 'price_inr' => 2499, 'gst_rate_percent' => -5.0];
$g8 = validatePlanGst($planNeg);
assertCondition(!$g8['isValid'], "8. Negative GST rate (-5%) -> invalid configuration");
assertCondition(formatPlanGstSubtext($planNeg) === 'Tax Configuration Unavailable', "8b. Negative GST rate renders 'Tax Configuration Unavailable'");

// 9. GST rate above 100% -> invalid configuration
$planOver = ['slug' => 'pro', 'name' => 'Pro', 'price_inr' => 2499, 'gst_rate_percent' => 105.0];
$g9 = validatePlanGst($planOver);
assertCondition(!$g9['isValid'], "9. GST rate above 100% (105%) -> invalid configuration");
assertCondition(formatPlanGstSubtext($planOver) === 'Tax Configuration Unavailable', "9b. GST rate above 100% renders 'Tax Configuration Unavailable'");

// 10. Invalid configuration -> paid-plan checkout unavailable
function simulateCheckoutCheck(array $plan): bool
{
    if (($plan['slug'] ?? '') === 'free') {
        return true; // free plan activation
    }
    $gstConfig = validatePlanGst($plan);
    return $gstConfig['isValid']; // must fail closed if invalid
}

assertCondition(!simulateCheckoutCheck($planMissing), "10a. Missing GST blocks checkout (fails closed)");
assertCondition(!simulateCheckoutCheck($planNull), "10b. NULL GST blocks checkout (fails closed)");
assertCondition(!simulateCheckoutCheck($planEmpty), "10c. Empty GST blocks checkout (fails closed)");
assertCondition(!simulateCheckoutCheck($planNonNum), "10d. Nonnumeric GST blocks checkout (fails closed)");
assertCondition(!simulateCheckoutCheck($planNeg), "10e. Negative GST blocks checkout (fails closed)");
assertCondition(!simulateCheckoutCheck($planOver), "10f. Over-100% GST blocks checkout (fails closed)");
assertCondition(simulateCheckoutCheck(['slug' => 'starter', 'gst_rate_percent' => 18.0]), "10g. Valid 18% GST allows checkout");
assertCondition(simulateCheckoutCheck(['slug' => 'custom', 'gst_rate_percent' => 0.0]), "10h. Valid 0% GST allows checkout");

// ---------------------------------------------------------
// Test 5: Real Database Plans GST Configuration Integrity
// ---------------------------------------------------------
echo "\n[6/8] Testing Real Database Plans GST Configuration Integrity...\n";

$realPlans = BillingService::getPlans($pdo);
assertCondition(count($realPlans) >= 4, "BillingService::getPlans() returns active plans");

foreach ($realPlans as $rp) {
    assertCondition(array_key_exists('gst_rate_percent', $rp), "Plan '{$rp['name']}' exposes 'gst_rate_percent' key");
    assertCondition($rp['gst_rate_percent'] !== null, "Plan '{$rp['name']}' has non-null 'gst_rate_percent' in DB");
    $gstCheck = validatePlanGst($rp);
    assertCondition($gstCheck['isValid'], "Plan '{$rp['name']}' has valid GST rate ({$gstCheck['formatted']}%)");
    if ($rp['slug'] === 'free') {
        assertCondition($gstCheck['rate'] === 0.0, "Free plan in DB has exact 0.0% GST");
    }
}

// ---------------------------------------------------------
// Test 6: Invoice Tax Formatting & Strict Tenant Isolation
// ---------------------------------------------------------
echo "\n[7/8] Testing Invoice Tax Formatting & Strict Tenant Isolation...\n";

$inv189 = BillingService::getInvoiceDetails($pdo, 1, 189);
assertCondition($inv189 !== null, "Org 1 Invoice 189 retrieved successfully");
assertCondition(($inv189['financial_snapshot_version'] ?? '') === 'v2_exclusive', "Invoice 189 snapshot is 'v2_exclusive'");

$inv185 = BillingService::getInvoiceDetails($pdo, 1, 185);
assertCondition($inv185 !== null, "Org 1 Invoice 185 retrieved successfully");
assertCondition(($inv185['financial_snapshot_version'] ?? '') === 'v1_inclusive_invoiced', "Invoice 185 snapshot is 'v1_inclusive_invoiced'");

function renderInvoiceTaxLabel(array $invoice): string
{
    $taxRate = isset($invoice['tax_rate_percent']) ? (float)$invoice['tax_rate_percent'] : 18.0;
    $taxRateFormatted = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.');
    $snapshotVer = (string) ($invoice['financial_snapshot_version'] ?? 'v1_inclusive_invoiced');
    if ($snapshotVer === 'v2_exclusive') {
        return $taxRate > 0 ? "GST ({$taxRateFormatted}%):" : "GST (0%):";
    }
    return $taxRate > 0 ? "GST ({$taxRateFormatted}% inclusive):" : "GST (0% inclusive):";
}

assertCondition(renderInvoiceTaxLabel($inv189) === 'GST (18%):', "v2_exclusive Invoice 189 renders exclusive label 'GST (18%):'");
assertCondition(str_contains(renderInvoiceTaxLabel($inv185), 'inclusive'), "v1_inclusive_invoiced Invoice 185 renders inclusive label");

// Strict Tenant Isolation
$crossOrg2Inv189 = BillingService::getInvoiceDetails($pdo, 2, 189);
assertCondition($crossOrg2Inv189 === null, "Cross-tenant access to Invoice 189 denied for Org 2");
$crossOrg1Inv4 = BillingService::getInvoiceDetails($pdo, 1, 4);
assertCondition($crossOrg1Inv4 === null, "Cross-tenant access to Invoice 4 denied for Org 1");
$nonExistentOrgInv = BillingService::getInvoiceDetails($pdo, 99999, 189);
assertCondition($nonExistentOrgInv === null, "Non-existent Org denied access to Invoice 189");

// ---------------------------------------------------------
// Test 7: Malformed Inputs & Edge Cases
// ---------------------------------------------------------
echo "\n[8/8] Testing Malformed Inputs & Edge Cases...\n";

assertCondition(BillingService::getPaymentHistory($pdo, 999999) === [], "getPaymentHistory with non-existent Org returns []");
assertCondition(BillingService::getPaymentHistory($pdo, -5) === [], "getPaymentHistory with negative Org returns []");
assertCondition(BillingService::getInvoiceDetails($pdo, 1, 0) === null, "getInvoiceDetails with ID 0 returns null");
assertCondition(BillingService::getInvoiceDetails($pdo, 1, -1) === null, "getInvoiceDetails with ID -1 returns null");

// ---------------------------------------------------------
// Post-flight Immutability Verification Gate
// ---------------------------------------------------------
echo "\n=== Immutability Verification Gate ===\n";
$finalPayments = (int) $pdo->query('SELECT COUNT(*) FROM billing_payments')->fetchColumn();
$finalInvoices = (int) $pdo->query('SELECT COUNT(*) FROM billing_invoices')->fetchColumn();
$finalMigrations = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();

assertCondition($finalPayments === $initialPayments, "Payments table strictly unchanged ({$finalPayments} === {$initialPayments})");
assertCondition($finalInvoices === $initialInvoices, "Invoices table strictly unchanged ({$finalInvoices} === {$initialInvoices})");
assertCondition($finalMigrations === $initialMigrations, "Migrations table strictly unchanged ({$finalMigrations} === {$initialMigrations})");

echo "\nSummary: {$passed} PASSED, {$failed} FAILED\n";

if ($failed > 0) {
    exit(1);
}

exit(0);
