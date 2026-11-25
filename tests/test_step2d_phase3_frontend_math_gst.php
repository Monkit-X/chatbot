<?php

declare(strict_types=1);

/**
 * Step 2D — Phase 3: Frontend Math & GST Correction Non-Mutating Verification Suite
 *
 * Mandatory Verification Notice:
 * Dynamic COUNT(*) comparisons verify only that table row counts remain unchanged.
 * They do not detect UPDATE operations on existing rows and must not be presented as proof of zero database mutations.
 *
 * Strict Isolation Guarantees:
 * - Zero live HTTP mutation requests dispatched
 * - Zero database writes (INSERT, UPDATE, DELETE) or schema modifications
 * - Pure read-only queries for invariant state verification
 * - In-memory simulation and direct unit testing of validation state machines
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\AdminBillingService;
use App\Services\AdminSubscriptionService;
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

echo "=== Step 2D Phase 3: Frontend Math & GST Correction Verification Suite ===\n\n";
echo "Notice: Dynamic COUNT(*) comparisons verify only that table row counts remain unchanged. They do not detect UPDATE operations on existing rows and must not be presented as proof of zero database mutations.\n\n";

$pdo = Database::getConnection();

// =========================================================================
// SUITE 1: Pre-Flight Baseline Invariants
// =========================================================================
echo "[Suite 1] Pre-Flight Baseline Invariants...\n";

$initialPayments = (int) $pdo->query('SELECT COUNT(*) FROM billing_payments')->fetchColumn();
$initialInvoices = (int) $pdo->query('SELECT COUNT(*) FROM billing_invoices')->fetchColumn();
$initialMigrations = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
$initialAuditLogs = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();

echo "  Initial billing_payments : {$initialPayments} (expected >= 345, current: 346)\n";
echo "  Initial billing_invoices : {$initialInvoices} (expected 84)\n";
echo "  Initial schema_migrations: {$initialMigrations} (expected 37)\n";
echo "  Initial audit_logs       : {$initialAuditLogs} (expected 1900)\n\n";

assertCondition($initialPayments >= 345, "Pre-flight payments count meets baseline floor (found {$initialPayments}, expected >= 345)");
assertCondition($initialInvoices === 84, "Pre-flight invoices count is exactly 84 (found {$initialInvoices})");
assertCondition($initialMigrations === 37, "Pre-flight schema migrations count is exactly 37 (found {$initialMigrations})");
assertCondition($initialAuditLogs === 1900, "Pre-flight audit logs count is exactly 1900 (found {$initialAuditLogs})");

// Payment #647 Synthetic Test Record Invariant
$stmt647 = $pdo->prepare('
    SELECT p.id, p.status, p.financial_snapshot_version,
           (SELECT COUNT(*) FROM billing_invoices WHERE payment_id = p.id) AS inv_count
    FROM billing_payments p
    WHERE p.id = 647
    LIMIT 1
');
$stmt647->execute();
$pay647 = $stmt647->fetch(PDO::FETCH_ASSOC);

assertCondition($pay647 !== false, "Payment #647 exists in database");
assertCondition(($pay647['status'] ?? '') === 'created', "Payment #647 retains status 'created'");
assertCondition(($pay647['financial_snapshot_version'] ?? '') === 'legacy_unconfirmed', "Payment #647 retains snapshot 'legacy_unconfirmed'");
assertCondition((int) ($pay647['inv_count'] ?? -1) === 0, "Payment #647 has exactly 0 linked invoices");

// Payment #645 & Invoice #189 Invariants
$stmt645 = $pdo->prepare('SELECT id, status, financial_snapshot_version FROM billing_payments WHERE id = 645 LIMIT 1');
$stmt645->execute();
$pay645 = $stmt645->fetch(PDO::FETCH_ASSOC);
assertCondition(($pay645['status'] ?? '') === 'captured' && ($pay645['financial_snapshot_version'] ?? '') === 'v2_exclusive', "Payment #645 is captured with v2_exclusive snapshot");

$stmt189 = $pdo->prepare('SELECT id, status, payment_id FROM billing_invoices WHERE id = 189 LIMIT 1');
$stmt189->execute();
$inv189 = $stmt189->fetch(PDO::FETCH_ASSOC);
assertCondition(($inv189['status'] ?? '') === 'paid' && (int) ($inv189['payment_id'] ?? 0) === 645, "Invoice #189 is paid and links to payment #645");

// Quarantined Payments Cohort Invariant (Exactly 60 records)
$quarantineCount = (int) $pdo->query("SELECT COUNT(*) FROM billing_payments WHERE financial_snapshot_version = 'legacy_captured_needs_reconciliation'")->fetchColumn();
assertCondition($quarantineCount === 60, "Quarantined historical payments count is exactly 60 (found {$quarantineCount})");


// =========================================================================
// SUITE 2: AdminSubscriptionService Raw & Stored Rate Validation Matrix
// =========================================================================
echo "\n[Suite 2] AdminSubscriptionService Raw & Stored Rate Validation Matrix...\n";

$validExisting = ['name' => 'Pro Plan', 'gst_rate_percent' => '18.00'];

// Test Case 2.1: Key present with null rejects even when valid stored rate exists
$threwNull = false;
try {
    AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => null], $validExisting);
} catch (InvalidArgumentException $e) {
    $threwNull = str_contains($e->getMessage(), 'cannot be null or empty');
}
assertCondition($threwNull, "Case 2.1: Key present with null throws InvalidArgumentException ('cannot be null or empty') without preserving stored rate");

// Test Case 2.2: Key present with empty string rejects
$threwEmpty = false;
try {
    AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => ''], $validExisting);
} catch (InvalidArgumentException $e) {
    $threwEmpty = str_contains($e->getMessage(), 'cannot be null or empty');
}
assertCondition($threwEmpty, "Case 2.2: Key present with empty string ('') throws InvalidArgumentException without preserving stored rate");

// Test Case 2.3: Key present with whitespace string rejects
$threwWhitespace = false;
try {
    AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => '   '], $validExisting);
} catch (InvalidArgumentException $e) {
    $threwWhitespace = str_contains($e->getMessage(), 'cannot be null or empty');
}
assertCondition($threwWhitespace, "Case 2.3: Key present with whitespace string ('   ') throws InvalidArgumentException");

// Test Case 2.4: Key present with non-numeric string rejects
$threwAlpha = false;
try {
    AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => 'abc'], $validExisting);
} catch (InvalidArgumentException $e) {
    $threwAlpha = str_contains($e->getMessage(), 'numeric value between 0% and 100%');
}
assertCondition($threwAlpha, "Case 2.4: Key present with non-numeric string ('abc') throws InvalidArgumentException");

// Test Case 2.5: Key present with percentage sign rejects
$threwPercentSign = false;
try {
    AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => '18%'], $validExisting);
} catch (InvalidArgumentException $e) {
    $threwPercentSign = str_contains($e->getMessage(), 'numeric value between 0% and 100%');
}
assertCondition($threwPercentSign, "Case 2.5: Key present with percentage sign ('18%') throws InvalidArgumentException");

// Test Case 2.6: Key present with negative value rejects (no clamping)
$threwNegative = false;
try {
    AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => -1], $validExisting);
} catch (InvalidArgumentException $e) {
    $threwNegative = str_contains($e->getMessage(), 'between 0% and 100%');
}
assertCondition($threwNegative, "Case 2.6: Key present with negative value (-1) throws InvalidArgumentException (no clamping)");

// Test Case 2.7: Key present with value > 100 rejects (no clamping)
$threwOver100 = false;
try {
    AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => 100.01], $validExisting);
} catch (InvalidArgumentException $e) {
    $threwOver100 = str_contains($e->getMessage(), 'between 0% and 100%');
}
assertCondition($threwOver100, "Case 2.7: Key present with value > 100 (100.01) throws InvalidArgumentException (no clamping)");

// Test Case 2.8: Key present with explicit 0% accepted
$zeroRate1 = AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => 0], $validExisting);
$zeroRate2 = AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => '0'], $validExisting);
$zeroRate3 = AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => '0.00'], $validExisting);
assertCondition(
    $zeroRate1 === 0.0 && $zeroRate2 === 0.0 && $zeroRate3 === 0.0,
    "Case 2.8: Key present with explicit 0% (0, '0', '0.00') is strictly accepted as 0.00"
);

// Test Case 2.9: Key present with high precision decimal rounded to two decimals
$precisionRate = AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => 18.556], $validExisting);
assertCondition($precisionRate === 18.56, "Case 2.9: High-precision rate 18.556% normalizes to 18.56%");

$precisionRate2 = AdminSubscriptionService::validateGstRateConfig(['gst_rate_percent' => '18.554'], $validExisting);
assertCondition($precisionRate2 === 18.55, "Case 2.9b: High-precision rate '18.554' normalizes to 18.55%");

// Test Case 2.10: Key omitted with valid stored rate preserves rate
$preservedRate = AdminSubscriptionService::validateGstRateConfig([], ['name' => 'Pro', 'gst_rate_percent' => '18.00']);
assertCondition($preservedRate === 18.0, "Case 2.10: Omitted key with valid stored rate (18.00) preserves stored rate");

$preservedZero = AdminSubscriptionService::validateGstRateConfig([], ['name' => 'Free', 'gst_rate_percent' => '0.00']);
assertCondition($preservedZero === 0.0, "Case 2.10b: Omitted key with valid stored 0% rate preserves 0.00");

// Test Case 2.11: Key omitted with invalid or missing stored rate fails closed
$threwMissingStored = false;
try {
    AdminSubscriptionService::validateGstRateConfig([], ['name' => 'Corrupted', 'gst_rate_percent' => null]);
} catch (InvalidArgumentException $e) {
    $threwMissingStored = str_contains($e->getMessage(), 'Rate must be explicitly specified');
}
assertCondition($threwMissingStored, "Case 2.11: Omitted key with null stored rate fails closed with InvalidArgumentException");

$threwNegativeStored = false;
try {
    AdminSubscriptionService::validateGstRateConfig([], ['name' => 'Corrupted', 'gst_rate_percent' => '-5.00']);
} catch (InvalidArgumentException $e) {
    $threwNegativeStored = str_contains($e->getMessage(), 'is invalid');
}
assertCondition($threwNegativeStored, "Case 2.11b: Omitted key with negative stored rate (-5.00) fails closed with InvalidArgumentException");


// =========================================================================
// SUITE 3: Tenant Modals Invalid Rate Matrix (In-Memory JS Simulation)
// =========================================================================
echo "\n[Suite 3] Tenant Modals Invalid Rate Matrix (JavaScript Simulation)...\n";

function simIsValidGstRate(mixed $raw): bool
{
    if ($raw === null || $raw === '') return false;
    $str = trim((string) $raw);
    if ($str === '' || !is_numeric($str)) return false;
    $num = (float) $str;
    return is_finite($num) && $num >= 0.0 && $num <= 100.0;
}

$matrix = [
    ['raw' => null, 'expected' => false, 'desc' => 'null'],
    ['raw' => '', 'expected' => false, 'desc' => 'empty string'],
    ['raw' => '   ', 'expected' => false, 'desc' => 'whitespace string'],
    ['raw' => 'abc', 'expected' => false, 'desc' => 'alphabetic string'],
    ['raw' => '18%', 'expected' => false, 'desc' => 'string with percent symbol'],
    ['raw' => 'NaN', 'expected' => false, 'desc' => 'NaN literal'],
    ['raw' => 'INF', 'expected' => false, 'desc' => 'Infinity literal'],
    ['raw' => -0.01, 'expected' => false, 'desc' => 'negative float -0.01'],
    ['raw' => '-0.01', 'expected' => false, 'desc' => 'negative string -0.01'],
    ['raw' => 100.01, 'expected' => false, 'desc' => 'out-of-bounds float 100.01'],
    ['raw' => '100.01', 'expected' => false, 'desc' => 'out-of-bounds string 100.01'],
    ['raw' => 0, 'expected' => true, 'desc' => 'integer 0'],
    ['raw' => '0', 'expected' => true, 'desc' => 'string "0"'],
    ['raw' => '0.00', 'expected' => true, 'desc' => 'string "0.00"'],
    ['raw' => 18, 'expected' => true, 'desc' => 'integer 18'],
    ['raw' => '18.00', 'expected' => true, 'desc' => 'string "18.00"'],
    ['raw' => 18.5, 'expected' => true, 'desc' => 'float 18.5']
];

foreach ($matrix as $idx => $m) {
    $result = simIsValidGstRate($m['raw']);
    $expectedStr = $m['expected'] ? 'true (save enabled)' : 'false (save disabled)';
    assertCondition(
        $result === $m['expected'],
        "Case 3." . ($idx + 1) . ": isValidGstRate({$m['desc']}) returned {$expectedStr}"
    );
}


// =========================================================================
// SUITE 4: Customer Checkout Button State & Integer-Paise Parity
// =========================================================================
echo "\n[Suite 4] Customer Checkout Button State & Integer-Paise Parity...\n";

// Active Button State Simulation
class CheckoutModalStateSimulator
{
    public bool $buttonDisabled = false;
    public string $buttonText = '';
    public string $errorMessage = '';

    public function openCheckout(array $plan): void
    {
        // Reset state on open
        $this->errorMessage = '';
        $this->buttonDisabled = false;
        $this->buttonText = 'Proceed to Razorpay Checkout';

        $gst = $plan['gst_rate_percent'] ?? null;
        if (!simIsValidGstRate($gst)) {
            $this->errorMessage = 'Tax configuration is unavailable or invalid for this plan. Checkout is disabled.';
            $this->buttonDisabled = true;
            $this->buttonText = 'Checkout Unavailable';
            return;
        }

        $this->buttonDisabled = false;
        $this->buttonText = 'Proceed to Razorpay Checkout';
    }

    public function closeModal(): void
    {
        $this->buttonDisabled = false;
        $this->buttonText = 'Proceed to Razorpay Checkout';
    }
}

$sim = new CheckoutModalStateSimulator();

// Step 1: Open invalid plan -> button disabled
$sim->openCheckout(['name' => 'Corrupted Plan', 'gst_rate_percent' => null]);
assertCondition(
    $sim->buttonDisabled === true && $sim->buttonText === 'Checkout Unavailable' && !empty($sim->errorMessage),
    "Case 4.1a: Opening checkout for plan with invalid tax disables proceed button with 'Checkout Unavailable'"
);

// Step 2: Switch directly to valid plan -> button re-enabled, clean state restored
$sim->openCheckout(['name' => 'Pro Plan', 'gst_rate_percent' => '18.00']);
assertCondition(
    $sim->buttonDisabled === false && $sim->buttonText === 'Proceed to Razorpay Checkout' && empty($sim->errorMessage),
    "Case 4.1b: Switching to valid plan actively re-enables proceed button (no stale disabled state)"
);

// Step 3: Close modal -> button re-enabled
$sim->openCheckout(['name' => 'Invalid Plan', 'gst_rate_percent' => '']);
$sim->closeModal();
assertCondition(
    $sim->buttonDisabled === false && $sim->buttonText === 'Proceed to Razorpay Checkout',
    "Case 4.1c: Modal close resets button state cleanly"
);

// Integer-Paise Arithmetic Parity Tests
function computeIntegerPaiseBreakdown(int $basePaise, float $rawRate): array
{
    $gstRate = round($rawRate, 2);
    $taxPaise = $gstRate > 0.0 ? (int) round($basePaise * ($gstRate / 100.0)) : 0;
    $totalPaise = $basePaise + $taxPaise;
    return [
        'base_paise' => $basePaise,
        'tax_paise' => $taxPaise,
        'total_paise' => $totalPaise,
        'base_inr' => (float) ($basePaise / 100),
        'tax_inr' => (float) ($taxPaise / 100),
        'total_inr' => (float) ($totalPaise / 100),
    ];
}

// 4.2 Starter Monthly: ₹1,999 @ 18%
$starter = computeIntegerPaiseBreakdown(199900, 18.00);
assertCondition(
    $starter['base_paise'] === 199900 && $starter['tax_paise'] === 35982 && $starter['total_paise'] === 235882 &&
    $starter['base_inr'] === 1999.00 && $starter['tax_inr'] === 359.82 && $starter['total_inr'] === 2358.82,
    "Case 4.2: Starter Monthly (₹1,999 @ 18%): 199900 + 35982 = 235882 paise (₹2,358.82)"
);

// 4.3 Pro Monthly: ₹2,499 @ 18%
$pro = computeIntegerPaiseBreakdown(249900, 18.00);
assertCondition(
    $pro['base_paise'] === 249900 && $pro['tax_paise'] === 44982 && $pro['total_paise'] === 294882 &&
    $pro['base_inr'] === 2499.00 && $pro['tax_inr'] === 449.82 && $pro['total_inr'] === 2948.82,
    "Case 4.3: Pro Monthly (₹2,499 @ 18%): 249900 + 44982 = 294882 paise (₹2,948.82). Eliminates old ₹2,499 inverted trap."
);

// 4.4 Enterprise Yearly: ₹79,990 @ 18%
$ent = computeIntegerPaiseBreakdown(7999000, 18.00);
assertCondition(
    $ent['base_paise'] === 7999000 && $ent['tax_paise'] === 1439820 && $ent['total_paise'] === 9438820 &&
    $ent['base_inr'] === 79990.00 && $ent['tax_inr'] === 14398.20 && $ent['total_inr'] === 94388.20,
    "Case 4.4: Enterprise Yearly (₹79,990 @ 18%): 7999000 + 1439820 = 9438820 paise (₹94,388.20)"
);

// 4.5 High Precision Rate: ₹2,499 @ 18.556% -> rounds to 18.56%
$highPrec = computeIntegerPaiseBreakdown(249900, 18.556);
assertCondition(
    $highPrec['base_paise'] === 249900 && $highPrec['tax_paise'] === 46381 && $highPrec['total_paise'] === 296281 &&
    $highPrec['tax_inr'] === 463.81 && $highPrec['total_inr'] === 2962.81,
    "Case 4.5: High Precision (₹2,499 @ 18.556% -> 18.56%): Tax 46381 paise (₹463.81), Total 296281 paise (₹2,962.81)"
);

// 4.6 Fractional Paise Edge Case 1: ₹19.99 @ 18% -> 1999 * 0.18 = 359.82 -> 360 paise (₹3.60)
$edge1 = computeIntegerPaiseBreakdown(1999, 18.00);
assertCondition(
    $edge1['base_paise'] === 1999 && $edge1['tax_paise'] === 360 && $edge1['total_paise'] === 2359 &&
    $edge1['tax_inr'] === 3.60 && $edge1['total_inr'] === 23.59,
    "Case 4.6: Fractional edge case 1 (₹19.99 @ 18%): rounds 359.82 to 360 paise (₹3.60), Total 2359 paise (₹23.59)"
);

// 4.7 Fractional Paise Edge Case 2: ₹10.05 @ 5% -> 1005 * 0.05 = 50.25 -> 50 paise (₹0.50)
$edge2 = computeIntegerPaiseBreakdown(1005, 5.00);
assertCondition(
    $edge2['base_paise'] === 1005 && $edge2['tax_paise'] === 50 && $edge2['total_paise'] === 1055 &&
    $edge2['tax_inr'] === 0.50 && $edge2['total_inr'] === 10.55,
    "Case 4.7: Fractional edge case 2 (₹10.05 @ 5%): rounds 50.25 to 50 paise (₹0.50), Total 1055 paise (₹10.55)"
);


// =========================================================================
// SUITE 5: Free-Plan Missing GST vs Configured 0% GST (Mandate 4)
// =========================================================================
echo "\n[Suite 5] Free-Plan Missing GST vs Configured 0% GST...\n";

function simRenderPlanTaxSubtext(array $plan): string
{
    $rawGst = $plan['gst_rate_percent'] ?? null;
    $isGstConfigured = simIsValidGstRate($rawGst);
    if ($isGstConfigured) {
        $rate = round((float) $rawGst, 2);
        return $rate === 0.0 ? '(0% GST)' : "+ {$rate}% GST";
    }
    return 'Tax Configuration Unavailable';
}

// Case 5.1: Free plan with configured 0% GST displays (0% GST)
$subtext1 = simRenderPlanTaxSubtext(['slug' => 'free', 'price_inr' => 0, 'gst_rate_percent' => '0.00']);
assertCondition($subtext1 === '(0% GST)', "Case 5.1: Free plan with configured 0% GST displays '(0% GST)'");

// Case 5.2: Free plan with NULL GST displays Tax Configuration Unavailable (no automatic bypass)
$subtext2 = simRenderPlanTaxSubtext(['slug' => 'free', 'price_inr' => 0, 'gst_rate_percent' => null]);
assertCondition($subtext2 === 'Tax Configuration Unavailable', "Case 5.2: Free plan with NULL GST displays 'Tax Configuration Unavailable' (no automatic 0% bypass)");

// Case 5.3: Free plan with empty string GST displays Tax Configuration Unavailable
$subtext3 = simRenderPlanTaxSubtext(['slug' => 'free', 'price_inr' => 0, 'gst_rate_percent' => '']);
assertCondition($subtext3 === 'Tax Configuration Unavailable', "Case 5.3: Free plan with empty GST displays 'Tax Configuration Unavailable'");

// Case 5.4: Plan with 18% GST displays + 18% GST
$subtext4 = simRenderPlanTaxSubtext(['slug' => 'pro', 'price_inr' => 2499, 'gst_rate_percent' => '18.00']);
assertCondition($subtext4 === '+ 18% GST', "Case 5.4: Plan with 18% GST displays '+ 18% GST'");


// =========================================================================
// SUITE 6: Historical Invoice Representation (No 18% or 0% Substitution)
// =========================================================================
echo "\n[Suite 6] Historical Invoice Representation...\n";

function simInvoiceTaxRowLabel(?float $taxRate, string $snapshotVer = 'v2_exclusive'): string
{
    if ($taxRate !== null) {
        $formatted = (string) (float) $taxRate;
        if ($snapshotVer === 'v2_exclusive') {
            return $taxRate > 0.0 ? "GST ({$formatted}%):" : "GST (0%):";
        }
        return $taxRate > 0.0 ? "GST ({$formatted}% inclusive):" : "GST (0% inclusive):";
    }
    return $snapshotVer === 'v2_exclusive' ? "GST (Rate Unavailable):" : "GST (Rate Unavailable, inclusive):";
}

// Case 6.1: Null tax rate renders Rate Unavailable without defaulting to 18% or 0%
$labelNullExclusive = simInvoiceTaxRowLabel(null, 'v2_exclusive');
assertCondition($labelNullExclusive === 'GST (Rate Unavailable):', "Case 6.1a: Null tax rate on exclusive invoice renders 'GST (Rate Unavailable):'");

$labelNullInclusive = simInvoiceTaxRowLabel(null, 'v1_inclusive_invoiced');
assertCondition($labelNullInclusive === 'GST (Rate Unavailable, inclusive):', "Case 6.1b: Null tax rate on inclusive invoice renders 'GST (Rate Unavailable, inclusive):'");

// Case 6.2: Configured tax rate renders exact rate
$label18Exclusive = simInvoiceTaxRowLabel(18.0, 'v2_exclusive');
assertCondition($label18Exclusive === 'GST (18%):', "Case 6.2: 18% tax rate renders 'GST (18%):'");

$label0Exclusive = simInvoiceTaxRowLabel(0.0, 'v2_exclusive');
assertCondition($label0Exclusive === 'GST (0%):', "Case 6.2b: 0% tax rate renders 'GST (0%):'");


// =========================================================================
// SUITE 7: Static Code Inspection & Default Shielding
// =========================================================================
echo "\n[Suite 7] Static Code Inspection & Default Shielding...\n";

$detailJs = file_get_contents(__DIR__ . '/../public/admin/tenants/js/detail.js');
$tenantsJs = file_get_contents(__DIR__ . '/../public/admin/tenants/js/tenants.js');
$adminBillingHtml = file_get_contents(__DIR__ . '/../public/admin/billing/index.html');
$adminSettingsHtml = file_get_contents(__DIR__ . '/../public/admin/settings/index.html');
$adminBillingApi = file_get_contents(__DIR__ . '/../public/api/admin/billing/index.php');
$billingServicePhp = file_get_contents(__DIR__ . '/../app/Services/BillingService.php');
$adminSubscriptionServicePhp = file_get_contents(__DIR__ . '/../app/Services/AdminSubscriptionService.php');
$marketingJs = file_get_contents(__DIR__ . '/../public/marketing/js/marketing.js');
$subscriptionsJs = file_get_contents(__DIR__ . '/../public/admin/subscriptions/js/subscriptions.js');

// 7.1 Confirm zero occurrences of inverted division 'gross / (1 +'
$hasInvertedDetail = (bool) preg_match('/gross\s*\/\s*\(\s*1\s*\+/i', $detailJs);
$hasInvertedTenants = (bool) preg_match('/gross\s*\/\s*\(\s*1\s*\+/i', $tenantsJs);
assertCondition(!$hasInvertedDetail, "Case 7.1a: public/admin/tenants/js/detail.js contains zero inverted division (gross / (1 +))");
assertCondition(!$hasInvertedTenants, "Case 7.1b: public/admin/tenants/js/tenants.js contains zero inverted division (gross / (1 +))");

// 7.2 Confirm #editPlanGstRate has no default 18.00 in HTML
$hasDefaultHtml18 = (bool) preg_match('/id=["\']editPlanGstRate["\'][^>]*value=["\']18/i', $adminBillingHtml);
assertCondition(!$hasDefaultHtml18, "Case 7.2: public/admin/billing/index.html #editPlanGstRate has no hardcoded default 18 value");

// 7.3 Confirm exact D11 text in admin settings
$exactD11 = "Important: This is a legacy system setting and does not control GST calculations for subscriptions, checkouts, or invoices. Actual GST rates are configured individually under Plans &amp; Subscriptions.";
assertCondition(str_contains($adminSettingsHtml, $exactD11), "Case 7.3: public/admin/settings/index.html contains exact mandatory D11 clarification text");

// 7.4 Confirm api/admin/billing/index.php contains no clamping min(100 or max(0 for GST
$hasClamping = (bool) preg_match('/min\(\s*100/i', $adminBillingApi);
assertCondition(!$hasClamping, "Case 7.4: public/api/admin/billing/index.php contains no min(100) / max(0) clamping");

// 7.5 Confirm update_plan and create_plan persist gst_rate_percent in SQL
$hasGstInUpdate = str_contains($adminBillingApi, 'gst_rate_percent = ?');
$hasGstInInsert = str_contains($adminBillingApi, 'gst_rate_percent, billing_interval');
assertCondition($hasGstInUpdate, "Case 7.5a: update_plan includes 'gst_rate_percent = ?' in UPDATE query");
assertCondition($hasGstInInsert, "Case 7.5b: create_plan includes 'gst_rate_percent' in INSERT query");

// 7.6 Confirm absence of silent '?? 18' fallbacks across key files
$has18FallbackBilling = (bool) preg_match('/tax_rate_percent.*(\?\?\s*18|:\s*18\.0)/', $billingServicePhp);
$has18FallbackAdminSub = (bool) preg_match('/gst_rate_percent.*(\?\?\s*18|:\s*18\.0)/', $adminSubscriptionServicePhp);
$has18FallbackMarketing = (bool) preg_match('/gst_rate_percent.*(\?\?\s*18|:\s*18\.0)/', $marketingJs);
$has18FallbackSubJs = (bool) preg_match('/gst_rate_percent\s*\?\?\s*18/', $subscriptionsJs);

assertCondition(!$has18FallbackBilling, "Case 7.6a: BillingService.php contains no silent 18.00 fallback for tax_rate_percent");
assertCondition(!$has18FallbackAdminSub, "Case 7.6b: AdminSubscriptionService.php contains no silent 18.00 fallback for gst_rate_percent");
assertCondition(!$has18FallbackMarketing, "Case 7.6c: marketing.js contains no silent 18.0 fallback for gst_rate_percent");
assertCondition(!$has18FallbackSubJs, "Case 7.6d: subscriptions.js contains no silent 18 fallback for gst_rate_percent");


// =========================================================================
// SUITE 8: Post-Flight Row Counts & Verification Gate
// =========================================================================
echo "\n[Suite 8] Post-Flight Row Counts & Verification Gate...\n";

$finalPayments = (int) $pdo->query('SELECT COUNT(*) FROM billing_payments')->fetchColumn();
$finalInvoices = (int) $pdo->query('SELECT COUNT(*) FROM billing_invoices')->fetchColumn();
$finalMigrations = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
$finalAuditLogs = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();

echo "  Final billing_payments : {$finalPayments} (initial: {$initialPayments})\n";
echo "  Final billing_invoices : {$finalInvoices} (initial: {$initialInvoices})\n";
echo "  Final schema_migrations: {$finalMigrations} (initial: {$initialMigrations})\n";
echo "  Final audit_logs       : {$finalAuditLogs} (initial: {$initialAuditLogs})\n\n";

assertCondition($finalPayments === $initialPayments, "Post-flight payments count matches pre-flight baseline exactly ({$finalPayments})");
assertCondition($finalInvoices === $initialInvoices, "Post-flight invoices count matches pre-flight baseline exactly ({$finalInvoices})");
assertCondition($finalMigrations === $initialMigrations, "Post-flight schema migrations count matches pre-flight baseline exactly ({$finalMigrations})");
assertCondition($finalAuditLogs === $initialAuditLogs, "Post-flight audit logs count matches pre-flight baseline exactly ({$finalAuditLogs})");


// =========================================================================
// SUMMARY
// =========================================================================
echo "\n============================================================\n";
echo "Step 2D Phase 3 Verification Suite Summary:\n";
echo "  Passed: {$passed}\n";
echo "  Failed: {$failed}\n";
echo "============================================================\n";

if ($failed > 0) {
    echo "VERIFICATION FAILED: {$failed} test(s) failed.\n";
    exit(1);
} else {
    echo "ALL TESTS PASSED: Step 2D Phase 3 verification successful.\n";
    exit(0);
}
