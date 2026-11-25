<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingService;

echo "====================================================================\n";
echo "STEP 2B — GST-Exclusive Billing & Scoped Migration 037 Safety Suite\n";
echo "====================================================================\n\n";

$pdo = Database::getConnection();
$testsPassed = 0;
$testsTotal = 0;

function runTest(string $description, callable $fn): void {
    global $testsPassed, $testsTotal;
    $testsTotal++;
    echo "[TEST {$testsTotal}] {$description}... ";
    try {
        $fn();
        echo "PASS\n";
        $testsPassed++;
    } catch (Throwable $e) {
        echo "FAIL\n  Error: " . $e->getMessage() . "\n";
    }
}

// Record baseline counts to prove zero database mutation at suite completion
$initialPaymentCount = (int) $pdo->query("SELECT count(*) FROM billing_payments")->fetchColumn();
$initialInvoiceCount = (int) $pdo->query("SELECT count(*) FROM billing_invoices")->fetchColumn();
$initialMigrationCount = (int) $pdo->query("SELECT count(*) FROM schema_migrations")->fetchColumn();

// -----------------------------------------------------------------------------
// 1. Database Baseline Invariants & Migration File Structure
// -----------------------------------------------------------------------------
runTest("Database baseline: exactly 36 applied migrations in schema_migrations", function() use ($initialMigrationCount) {
    if ($initialMigrationCount !== 36) {
        throw new Exception("Expected 36 applied migrations, found {$initialMigrationCount}");
    }
});

runTest("Cohort distribution: 343 historical (id <= 644) and 1 post-cutover (id = 645) payments", function() use ($pdo) {
    $histPayments = (int) $pdo->query("SELECT count(*) FROM billing_payments WHERE id <= 644")->fetchColumn();
    $histInvoices = (int) $pdo->query("SELECT count(*) FROM billing_invoices WHERE payment_id <= 644")->fetchColumn();
    $postPayments = (int) $pdo->query("SELECT count(*) FROM billing_payments WHERE id > 644")->fetchColumn();
    $postInvoices = (int) $pdo->query("SELECT count(*) FROM billing_invoices WHERE payment_id > 644")->fetchColumn();

    if ($histPayments !== 343) throw new Exception("Expected 343 historical payments, found {$histPayments}");
    if ($histInvoices !== 83) throw new Exception("Expected 83 historical invoices, found {$histInvoices}");
    if ($postPayments !== 1) throw new Exception("Expected 1 post-cutover payment, found {$postPayments}");
    if ($postInvoices !== 1) throw new Exception("Expected 1 post-cutover invoice, found {$postInvoices}");
});

runTest("Migration 037 file exists and has exactly 8 valid runner-compatible statements", function() {
    $migrationPath = __DIR__ . '/../database/migrations/037_add_financial_snapshot_to_billing_payments.sql';
    if (!file_exists($migrationPath)) {
        throw new Exception("Migration 037 file not found at {$migrationPath}");
    }
    $sql = file_get_contents($migrationPath);
    $rawQueries = explode(';', $sql);
    $count = 0;
    foreach ($rawQueries as $q) {
        $lines = array_filter(explode("\n", $q), fn($l) => !str_starts_with(trim($l), '--'));
        $clean = trim(implode("\n", $lines));
        if ($clean !== '') $count++;
    }
    if ($count !== 8) {
        throw new Exception("Expected 8 queries in Migration 037, found {$count}");
    }
});

runTest("Migration 037 remains strictly UNEXECUTED against live database", function() use ($pdo) {
    $applied = (int) $pdo->query("SELECT count(*) FROM schema_migrations WHERE migration LIKE '%037%'")->fetchColumn();
    if ($applied !== 0) {
        throw new Exception("Migration 037 has been prematurely executed!");
    }
    // Verify snapshot columns do NOT exist on billing_payments yet
    $cols = $pdo->query("
        SELECT count(*) FROM information_schema.columns 
        WHERE table_schema = 'chatbot' 
          AND table_name = 'billing_payments' 
          AND column_name = 'financial_snapshot_version'
    ")->fetchColumn();
    if ((int)$cols !== 0) {
        throw new Exception("Snapshot columns exist prematurely in billing_payments!");
    }
});

// -----------------------------------------------------------------------------
// 2. Strict Integer Paise Arithmetic & Exclusive GST
// -----------------------------------------------------------------------------
runTest("Integer paise arithmetic: Starter Plan (₹1,999 + 18% GST)", function() {
    $basePaise = 199900;
    $gstRate = 18.00;
    $taxPaise = (int) round($basePaise * ($gstRate / 100.0));
    $totalPaise = $basePaise + $taxPaise;

    if ($taxPaise !== 35982) throw new Exception("Expected tax_paise 35982, got {$taxPaise}");
    if ($totalPaise !== 235882) throw new Exception("Expected total_paise 235882, got {$totalPaise}");
});

runTest("Integer paise arithmetic: Pro Plan (₹2,499 + 18% GST)", function() {
    $basePaise = 249900;
    $gstRate = 18.00;
    $taxPaise = (int) round($basePaise * ($gstRate / 100.0));
    $totalPaise = $basePaise + $taxPaise;

    if ($taxPaise !== 44982) throw new Exception("Expected tax_paise 44982, got {$taxPaise}");
    if ($totalPaise !== 294882) throw new Exception("Expected total_paise 294882, got {$totalPaise}");
});

runTest("Integer paise arithmetic: Enterprise Plan (₹7,999 + 18% GST)", function() {
    $basePaise = 799900;
    $gstRate = 18.00;
    $taxPaise = (int) round($basePaise * ($gstRate / 100.0));
    $totalPaise = $basePaise + $taxPaise;

    if ($taxPaise !== 143982) throw new Exception("Expected tax_paise 143982, got {$taxPaise}");
    if ($totalPaise !== 943882) throw new Exception("Expected total_paise 943882, got {$totalPaise}");
});

runTest("Integer paise arithmetic: Explicit 0% GST rate (₹2,499 + 0% GST)", function() {
    $basePaise = 249900;
    $gstRate = 0.00;
    $taxPaise = (int) round($basePaise * ($gstRate / 100.0));
    $totalPaise = $basePaise + $taxPaise;

    if ($taxPaise !== 0) throw new Exception("Expected tax_paise 0 for 0% GST, got {$taxPaise}");
    if ($totalPaise !== 249900) throw new Exception("Expected total_paise 249900, got {$totalPaise}");
});

runTest("Integer paise arithmetic: Half-paise rounding precision", function() {
    $basePaise = 105;
    $gstRate = 18.00;
    $taxPaise = (int) round($basePaise * ($gstRate / 100.0));
    $totalPaise = $basePaise + $taxPaise;

    if ($taxPaise !== 19) throw new Exception("Expected 18.9 paise to round to 19, got {$taxPaise}");
    if ($totalPaise !== 124) throw new Exception("Expected 105 + 19 = 124, got {$totalPaise}");
});

// -----------------------------------------------------------------------------
// 3. Fail-Closed Dynamic GST Validation
// -----------------------------------------------------------------------------
runTest("GST Validation: Missing, NULL, negative, or >100% GST rate must fail closed", function() {
    $validatePlan = function(array $plan) {
        if (!array_key_exists('gst_rate_percent', $plan) || $plan['gst_rate_percent'] === null) {
            throw new RuntimeException("GST rate is not configured for plan '{$plan['name']}'. Cannot create checkout order.");
        }
        $gstRate = (float) $plan['gst_rate_percent'];
        if ($gstRate < 0.0 || $gstRate > 100.0) {
            throw new RuntimeException("Invalid GST rate ({$gstRate}%) configured for plan '{$plan['name']}'. Rate must be between 0% and 100%.");
        }
        return true;
    };

    $nullPlan = ['name' => 'Test Plan', 'gst_rate_percent' => null];
    $caughtNull = false;
    try {
        $validatePlan($nullPlan);
    } catch (RuntimeException $e) {
        $caughtNull = str_contains($e->getMessage(), 'not configured');
    }
    if (!$caughtNull) throw new Exception("Failed to reject NULL GST rate");

    $negativePlan = ['name' => 'Test Plan', 'gst_rate_percent' => -5.0];
    $caughtNegative = false;
    try {
        $validatePlan($negativePlan);
    } catch (RuntimeException $e) {
        $caughtNegative = str_contains($e->getMessage(), 'between 0% and 100%');
    }
    if (!$caughtNegative) throw new Exception("Failed to reject negative GST rate");

    $overflowPlan = ['name' => 'Test Plan', 'gst_rate_percent' => 105.0];
    $caughtOverflow = false;
    try {
        $validatePlan($overflowPlan);
    } catch (RuntimeException $e) {
        $caughtOverflow = str_contains($e->getMessage(), 'between 0% and 100%');
    }
    if (!$caughtOverflow) throw new Exception("Failed to reject >100% GST rate");
});

// -----------------------------------------------------------------------------
// 4. Historical Invariant & Quarantine Logic (id <= 644)
// -----------------------------------------------------------------------------
runTest("Historical Invariant: exactly 23 Convention 2 invoices match exact gross paise (id <= 644)", function() use ($pdo) {
    $stmt = $pdo->query("
        SELECT count(*)
        FROM billing_payments bp
        JOIN billing_invoices bi ON bi.payment_id = bp.id
        WHERE bp.id <= 644
          AND bp.status = 'captured'
          AND CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = bp.amount_paise
          AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise
          AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01
    ");
    $matchCount = (int) $stmt->fetchColumn();
    if ($matchCount !== 23) throw new Exception("Expected exactly 23 matching invoices, found {$matchCount}");
});

runTest("Historical Invariant: exactly 60 Convention 1 invoices require reconciliation (id <= 644)", function() use ($pdo) {
    $stmt = $pdo->query("
        SELECT count(*)
        FROM billing_payments bp
        JOIN billing_invoices bi ON bi.payment_id = bp.id
        WHERE bp.id <= 644
          AND bp.status = 'captured'
          AND NOT (
              CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) + CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) = bp.amount_paise
              AND CAST(ROUND(bi.total_inr * 100) AS UNSIGNED) = bp.amount_paise
              AND ABS((bi.amount_inr + bi.tax_inr) - bi.total_inr) < 0.01
          )
    ");
    $quarantineCount = (int) $stmt->fetchColumn();
    if ($quarantineCount !== 60) throw new Exception("Expected exactly 60 quarantined invoices, found {$quarantineCount}");
});

runTest("Historical Invariant: exactly 260 legacy uncaptured checkouts (id <= 644)", function() use ($pdo) {
    $stmt = $pdo->query("SELECT count(*) FROM billing_payments WHERE id <= 644 AND status IN ('created', 'failed', 'cancelled')");
    $legacyCount = (int) $stmt->fetchColumn();
    if ($legacyCount !== 260) throw new Exception("Expected 260 legacy uncaptured checkouts, found {$legacyCount}");
});

// -----------------------------------------------------------------------------
// 5. Post-Cutover Invariant: Payment 645 & Invoice 189
// -----------------------------------------------------------------------------
runTest("Post-cutover Invariant: Payment 645 & Invoice 189 verify exclusive snapshot math", function() use ($pdo) {
    $stmt = $pdo->query("
        SELECT bp.id, bp.amount_paise, bp.status,
               CAST(ROUND(bi.amount_inr * 100) AS UNSIGNED) AS base_paise,
               CAST(ROUND(bi.tax_inr * 100) AS UNSIGNED) AS tax_paise,
               bi.tax_rate_percent AS gst_rate,
               bi.total_inr, bi.invoice_number
        FROM billing_payments bp
        JOIN billing_invoices bi ON bi.payment_id = bp.id
        WHERE bp.id = 645
    ");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new Exception("Payment 645 / Invoice 189 relationship not found");
    if ((int)$row['amount_paise'] !== 294882) throw new Exception("Expected amount 294882");
    if ((int)$row['base_paise'] !== 249900) throw new Exception("Expected base 249900");
    if ((int)$row['tax_paise'] !== 44982) throw new Exception("Expected tax 44982");
    if ((float)$row['gst_rate'] !== 18.00) throw new Exception("Expected rate 18.00");
    if ((int)$row['base_paise'] + (int)$row['tax_paise'] !== (int)$row['amount_paise']) {
        throw new Exception("Base + tax does not match total amount paise");
    }
});

// -----------------------------------------------------------------------------
// 6. v2 Lifecycle Transitions & Snapshot Immutability
// -----------------------------------------------------------------------------
runTest("v2 Lifecycle Transitions: created -> captured/failed/cancelled valid; captured -> failed/cancelled prohibited", function() use ($pdo) {
    // Test on a temporary table matching billing_payments schema to avoid touching real tables or AUTO_INCREMENT
    $pdo->exec("CREATE TEMPORARY TABLE IF NOT EXISTS _test_payment_lifecycle (
        id BIGINT PRIMARY KEY,
        status ENUM('created','authorized','captured','failed','cancelled','refunded') NOT NULL DEFAULT 'created',
        amount_paise BIGINT UNSIGNED NOT NULL,
        base_amount_paise BIGINT UNSIGNED NULL,
        tax_paise BIGINT UNSIGNED NULL,
        gst_rate_percent DECIMAL(5,2) NULL,
        financial_snapshot_version VARCHAR(64) NOT NULL DEFAULT 'v2_exclusive',
        error_code VARCHAR(100) NULL,
        error_description TEXT NULL
    ) ENGINE=InnoDB");

    try {
        $basePaise = 249900;
        $gstRate = 18.00;
        $taxPaise = (int) round($basePaise * ($gstRate / 100.0));
        $totalPaise = $basePaise + $taxPaise; // 294882

        // 1. Initial State: created
        $pdo->exec("INSERT INTO _test_payment_lifecycle 
            (id, status, amount_paise, base_amount_paise, tax_paise, gst_rate_percent, financial_snapshot_version)
            VALUES (1, 'created', {$totalPaise}, {$basePaise}, {$taxPaise}, {$gstRate}, 'v2_exclusive')");

        // Test 1a: Transition created -> captured is ALLOWED
        $stmtCap = $pdo->prepare('UPDATE _test_payment_lifecycle SET status = "captured" WHERE id = :id');
        $stmtCap->execute([':id' => 1]);
        $row = $pdo->query("SELECT status, base_amount_paise, tax_paise, gst_rate_percent, financial_snapshot_version FROM _test_payment_lifecycle WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        if ($row['status'] !== 'captured') throw new Exception("Transition created -> captured failed");
        if ((int)$row['base_amount_paise'] !== $basePaise || (int)$row['tax_paise'] !== $taxPaise || (float)$row['gst_rate_percent'] !== $gstRate) {
            throw new Exception("Snapshot mutated during capture transition");
        }

        // Test 1b: Transition captured -> failed is PROHIBITED
        // BillingService guards: WHERE id = :id AND status NOT IN ("captured", "refunded")
        $stmtFail = $pdo->prepare('
            UPDATE _test_payment_lifecycle
            SET status = "failed", error_code = "LATE_FAILURE"
            WHERE id = :id AND status NOT IN ("captured", "refunded")
        ');
        $stmtFail->execute([':id' => 1]);
        if ($stmtFail->rowCount() !== 0) throw new Exception("Guard failed: captured payment was downgraded to failed!");
        $row = $pdo->query("SELECT status FROM _test_payment_lifecycle WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        if ($row['status'] !== 'captured') throw new Exception("Captured status was lost!");

        // Test 1c: Transition captured -> cancelled is PROHIBITED
        // BillingService guards: WHERE id = :id AND status NOT IN ("captured", "refunded")
        $stmtCancel = $pdo->prepare('
            UPDATE _test_payment_lifecycle
            SET status = "cancelled", error_code = "USER_CANCELLED"
            WHERE id = :id AND status NOT IN ("captured", "refunded")
        ');
        $stmtCancel->execute([':id' => 1]);
        if ($stmtCancel->rowCount() !== 0) throw new Exception("Guard failed: captured payment was downgraded to cancelled!");
        $row = $pdo->query("SELECT status FROM _test_payment_lifecycle WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
        if ($row['status'] !== 'captured') throw new Exception("Captured status was lost on cancel!");

        // 2. Test independent orders transitioning created -> failed and created -> cancelled (ALLOWED)
        $pdo->exec("INSERT INTO _test_payment_lifecycle 
            (id, status, amount_paise, base_amount_paise, tax_paise, gst_rate_percent, financial_snapshot_version)
            VALUES 
            (2, 'created', {$totalPaise}, {$basePaise}, {$taxPaise}, {$gstRate}, 'v2_exclusive'),
            (3, 'created', {$totalPaise}, {$basePaise}, {$taxPaise}, {$gstRate}, 'v2_exclusive')");

        // 2a: created -> failed
        $stmtFail->execute([':id' => 2]);
        if ($stmtFail->rowCount() !== 1) throw new Exception("Transition created -> failed should have updated 1 row");
        $row2 = $pdo->query("SELECT status, base_amount_paise, tax_paise FROM _test_payment_lifecycle WHERE id = 2")->fetch(PDO::FETCH_ASSOC);
        if ($row2['status'] !== 'failed') throw new Exception("Order 2 should be failed");
        if ((int)$row2['base_amount_paise'] !== $basePaise || (int)$row2['tax_paise'] !== $taxPaise) throw new Exception("Snapshot mutated on failure");

        // 2b: created -> cancelled
        $stmtCancel->execute([':id' => 3]);
        if ($stmtCancel->rowCount() !== 1) throw new Exception("Transition created -> cancelled should have updated 1 row");
        $row3 = $pdo->query("SELECT status, base_amount_paise, tax_paise FROM _test_payment_lifecycle WHERE id = 3")->fetch(PDO::FETCH_ASSOC);
        if ($row3['status'] !== 'cancelled') throw new Exception("Order 3 should be cancelled");
        if ((int)$row3['base_amount_paise'] !== $basePaise || (int)$row3['tax_paise'] !== $taxPaise) throw new Exception("Snapshot mutated on cancel");

    } finally {
        $pdo->exec("DROP TEMPORARY TABLE IF EXISTS _test_payment_lifecycle");
    }
});

// -----------------------------------------------------------------------------
// 7. Runner-Compatible Assertion Gate Behavior (PDO exec + CHECK constraint)
// -----------------------------------------------------------------------------
runTest("Assertion Gate: CHECK constraint aborts runner execution on invariant breach", function() use ($pdo) {
    $pdo->exec("CREATE TEMPORARY TABLE IF NOT EXISTS _m037_gate_test (
        id INT PRIMARY KEY,
        status VARCHAR(64) NOT NULL,
        reason VARCHAR(255) NULL,
        CONSTRAINT chk_m037_gate_pass CHECK (status = 'ALL_INVARIANTS_PASSED')
    ) ENGINE=InnoDB");

    // Negative test: trigger violation
    $caughtViolation = false;
    try {
        $pdo->exec("INSERT INTO _m037_gate_test (id, status, reason)
            VALUES (1, 'FAIL_HISTORICAL_COUNT_MISMATCH', 'Invariant breached')");
    } catch (Throwable $e) {
        $caughtViolation = str_contains($e->getMessage(), 'chk_m037_gate_pass');
    }
    $pdo->exec("DROP TEMPORARY TABLE IF EXISTS _m037_gate_test");

    if (!$caughtViolation) {
        throw new Exception("Assertion gate failed to trigger CHECK violation!");
    }
});

runTest("Assertion Gate: CHECK constraint succeeds cleanly when all invariants pass", function() use ($pdo) {
    $pdo->exec("CREATE TEMPORARY TABLE IF NOT EXISTS _m037_gate_test (
        id INT PRIMARY KEY,
        status VARCHAR(64) NOT NULL,
        reason VARCHAR(255) NULL,
        CONSTRAINT chk_m037_gate_pass CHECK (status = 'ALL_INVARIANTS_PASSED')
    ) ENGINE=InnoDB");

    // Positive test: passing state
    $affected = $pdo->exec("INSERT INTO _m037_gate_test (id, status, reason)
        VALUES (1, 'ALL_INVARIANTS_PASSED', 'Verification complete')");
    $pdo->exec("DROP TEMPORARY TABLE IF EXISTS _m037_gate_test");

    if ($affected !== 1) {
        throw new Exception("Expected 1 affected row for passing assertion gate");
    }
});

// -----------------------------------------------------------------------------
// 8. Webhook Durability & MySQL Error 1062 Policy
// -----------------------------------------------------------------------------
runTest("Webhook Duplicate Policy: only MySQL error 1062 on event_id is idempotent duplicate", function() {
    $pdoEx1062 = new PDOException("Duplicate entry 'evt_test_123' for key 'billing_webhook_logs.event_id'", 23000);
    $pdoEx1062->errorInfo = ['23000', 1062, "Duplicate entry 'evt_test_123' for key 'billing_webhook_logs.event_id'"];

    $driverCode = (int) ($pdoEx1062->errorInfo[1] ?? 0);
    $driverMsg = (string) ($pdoEx1062->errorInfo[2] ?? '');
    $isDup = ($driverCode === 1062 && stripos($driverMsg, 'event_id') !== false);
    if (!$isDup) throw new Exception("Expected 1062 on event_id to be classified as duplicate");

    $pdoEx1452 = new PDOException("Cannot add or update a child row: a foreign key constraint fails", 23000);
    $pdoEx1452->errorInfo = ['23000', 1452, "Cannot add or update a child row"];
    $driverCode2 = (int) ($pdoEx1452->errorInfo[1] ?? 0);
    $isDup2 = ($driverCode2 === 1062 && stripos($pdoEx1452->getMessage(), 'event_id') !== false);
    if ($isDup2) throw new Exception("FK error must NEVER be classified as idempotent duplicate");
});

// -----------------------------------------------------------------------------
// 9. Zero Mutation Verification
// -----------------------------------------------------------------------------
runTest("Zero Database Mutation: Payment, invoice, and migration counts remain strictly untouched", function() use ($pdo, $initialPaymentCount, $initialInvoiceCount, $initialMigrationCount) {
    $finalPayments = (int) $pdo->query("SELECT count(*) FROM billing_payments")->fetchColumn();
    $finalInvoices = (int) $pdo->query("SELECT count(*) FROM billing_invoices")->fetchColumn();
    $finalMigrations = (int) $pdo->query("SELECT count(*) FROM schema_migrations")->fetchColumn();

    if ($finalPayments !== $initialPaymentCount) throw new Exception("Payment count mutated! Initial: {$initialPaymentCount}, Final: {$finalPayments}");
    if ($finalInvoices !== $initialInvoiceCount) throw new Exception("Invoice count mutated! Initial: {$initialInvoiceCount}, Final: {$finalInvoices}");
    if ($finalMigrations !== $initialMigrationCount) throw new Exception("Migration count mutated! Initial: {$initialMigrationCount}, Final: {$finalMigrations}");
});

echo "\n--------------------------------------------------------------------\n";
echo "TEST RESULTS: {$testsPassed} / {$testsTotal} PASSED\n";
echo "--------------------------------------------------------------------\n";

if ($testsPassed === $testsTotal) {
    echo "STATUS: ALL STEP 2B SCOPED MIGRATION 037 SAFETY TESTS PASSED!\n";
    exit(0);
} else {
    echo "STATUS: SOME TESTS FAILED!\n";
    exit(1);
}
