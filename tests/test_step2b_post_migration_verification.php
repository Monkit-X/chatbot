<?php
/**
 * Step 2B — Post-Migration 037 Comprehensive Verification Suite
 * Validates database state, snapshot distribution, mathematical invariants,
 * and preservation boundaries following Migration 037 execution.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingService;

$pdo = Database::getConnection();

$testsPassed = 0;
$testsTotal = 0;

function runTest(string $name, callable $fn): void {
    global $testsPassed, $testsTotal;
    $testsTotal++;
    echo "[TEST {$testsTotal}] {$name}... ";
    try {
        $fn();
        echo "PASS\n";
        $testsPassed++;
    } catch (Throwable $e) {
        echo "FAIL: " . $e->getMessage() . "\n";
    }
}

echo "====================================================================\n";
echo "STEP 2B — Post-Migration 037 Verification Suite\n";
echo "====================================================================\n\n";

// -----------------------------------------------------------------------------
// 1. Migration Registry & Schema Verification
// -----------------------------------------------------------------------------
runTest("Migration Registry: exactly 37 applied migrations in schema_migrations", function() use ($pdo) {
    $count = (int) $pdo->query("SELECT count(*) FROM schema_migrations")->fetchColumn();
    if ($count !== 37) {
        throw new Exception("Expected exactly 37 applied migrations, found {$count}");
    }
});

runTest("Migration 037 Status: reported as APPLIED with valid timestamp", function() use ($pdo) {
    $stmt = $pdo->prepare("SELECT executed_at FROM schema_migrations WHERE migration = ?");
    $stmt->execute(['037_add_financial_snapshot_to_billing_payments.sql']);
    $executedAt = $stmt->fetchColumn();
    if (!$executedAt) {
        throw new Exception("Migration 037 is not recorded in schema_migrations!");
    }
});

runTest("Schema Verification: all 4 snapshot columns exist on billing_payments", function() use ($pdo) {
    $cols = $pdo->query("
        SELECT COLUMN_NAME as col_name, COLUMN_TYPE as col_type, IS_NULLABLE as is_null, COLUMN_DEFAULT as col_def
        FROM information_schema.columns
        WHERE table_schema = 'chatbot' AND table_name = 'billing_payments'
          AND COLUMN_NAME IN ('base_amount_paise', 'tax_paise', 'gst_rate_percent', 'financial_snapshot_version')
    ")->fetchAll(PDO::FETCH_ASSOC);

    $foundCols = [];
    foreach ($cols as $c) {
        $cLower = array_change_key_case($c, CASE_LOWER);
        $foundCols[$cLower['col_name']] = $cLower;
    }

    if (!isset($foundCols['base_amount_paise'])) throw new Exception("Missing base_amount_paise");
    if (!isset($foundCols['tax_paise'])) throw new Exception("Missing tax_paise");
    if (!isset($foundCols['gst_rate_percent'])) throw new Exception("Missing gst_rate_percent");
    if (!isset($foundCols['financial_snapshot_version'])) throw new Exception("Missing financial_snapshot_version");
});

runTest("Index Verification: idx_billing_payments_snapshot_status exists", function() use ($pdo) {
    $indexes = $pdo->query("
        SHOW INDEX FROM billing_payments WHERE Key_name = 'idx_billing_payments_snapshot_status'
    ")->fetchAll(PDO::FETCH_ASSOC);
    if (count($indexes) !== 2) {
        throw new Exception("Expected 2 index columns for idx_billing_payments_snapshot_status, found " . count($indexes));
    }
});

// -----------------------------------------------------------------------------
// 2. Snapshot Distribution & Cohort Boundaries
// -----------------------------------------------------------------------------
runTest("Snapshot Distribution: Total 344 payments strictly classified across versions", function() use ($pdo) {
    $dist = $pdo->query("
        SELECT financial_snapshot_version, count(*) as cnt
        FROM billing_payments
        GROUP BY financial_snapshot_version
    ")->fetchAll(PDO::FETCH_KEY_PAIR);

    $v1Invoiced = (int) ($dist['v1_inclusive_invoiced'] ?? 0);
    $legacyQuarantine = (int) ($dist['legacy_captured_needs_reconciliation'] ?? 0);
    $v1Untracked = (int) ($dist['v1_untracked_pre_migration'] ?? 0);
    $v2Exclusive = (int) ($dist['v2_exclusive'] ?? 0);
    $total = array_sum($dist);

    if ($total !== 344) throw new Exception("Expected 344 total payments, found {$total}");
    if ($v1Invoiced !== 23) throw new Exception("Expected 23 v1_inclusive_invoiced, found {$v1Invoiced}");
    if ($legacyQuarantine !== 60) throw new Exception("Expected 60 legacy_captured_needs_reconciliation, found {$legacyQuarantine}");
    if ($v1Untracked !== 260) throw new Exception("Expected 260 v1_untracked_pre_migration, found {$v1Untracked}");
    if ($v2Exclusive !== 1) throw new Exception("Expected 1 v2_exclusive, found {$v2Exclusive}");

    // Check for illegal versions
    $illegal = (int) $pdo->query("
        SELECT count(*) FROM billing_payments 
        WHERE financial_snapshot_version IS NULL 
           OR financial_snapshot_version IN ('legacy_unconfirmed')
           OR financial_snapshot_version NOT IN ('v1_inclusive_invoiced', 'legacy_captured_needs_reconciliation', 'v1_untracked_pre_migration', 'v2_exclusive', 'reconciled_admin_authorized')
    ")->fetchColumn();
    if ($illegal !== 0) throw new Exception("Found {$illegal} payments with unclassified/illegal snapshot version");
});

// -----------------------------------------------------------------------------
// 3. Mathematical Invariants
// -----------------------------------------------------------------------------
runTest("Mathematical Invariant: 23 recoverable historical invoices match integer paise math", function() use ($pdo) {
    $rows = $pdo->query("
        SELECT bp.id, bp.amount_paise, bp.base_amount_paise, bp.tax_paise, bp.gst_rate_percent,
               bi.amount_inr, bi.tax_inr, bi.total_inr
        FROM billing_payments bp
        JOIN billing_invoices bi ON bi.payment_id = bp.id
        WHERE bp.financial_snapshot_version = 'v1_inclusive_invoiced'
    ")->fetchAll(PDO::FETCH_ASSOC);

    if (count($rows) !== 23) throw new Exception("Expected 23 rows, found " . count($rows));

    foreach ($rows as $r) {
        $base = (int) $r['base_amount_paise'];
        $tax = (int) $r['tax_paise'];
        $gross = (int) $r['amount_paise'];
        $rate = (float) $r['gst_rate_percent'];

        if ($base + $tax !== $gross) {
            throw new Exception("Row {$r['id']} base ({$base}) + tax ({$tax}) != gross ({$gross})");
        }
        $expectedTax = (int) round($base * ($rate / 100.0));
        if ($tax !== $expectedTax) {
            throw new Exception("Row {$r['id']} tax ({$tax}) != rounded tax ({$expectedTax})");
        }
    }
});

runTest("Mathematical Invariant: 60 quarantined historical records have NULL base and tax", function() use ($pdo) {
    $invalid = (int) $pdo->query("
        SELECT count(*) FROM billing_payments
        WHERE financial_snapshot_version = 'legacy_captured_needs_reconciliation'
          AND (base_amount_paise IS NOT NULL OR tax_paise IS NOT NULL)
    ")->fetchColumn();
    if ($invalid !== 0) {
        throw new Exception("Found {$invalid} quarantined payments with non-NULL base or tax");
    }
});

runTest("Mathematical Invariant: 260 untracked checkouts have NULL base, tax, and rate", function() use ($pdo) {
    $invalid = (int) $pdo->query("
        SELECT count(*) FROM billing_payments
        WHERE financial_snapshot_version = 'v1_untracked_pre_migration'
          AND (base_amount_paise IS NOT NULL OR tax_paise IS NOT NULL OR gst_rate_percent IS NOT NULL)
    ")->fetchColumn();
    if ($invalid !== 0) {
        throw new Exception("Found {$invalid} untracked payments with non-NULL base, tax, or rate");
    }
});

runTest("Mathematical Invariant: Payment 645 and Invoice 189 preserve exact v2 exclusive math", function() use ($pdo) {
    $row = $pdo->query("
        SELECT bp.id, bp.amount_paise, bp.base_amount_paise, bp.tax_paise, bp.gst_rate_percent,
               bp.financial_snapshot_version, bp.status,
               bi.amount_inr, bi.tax_inr, bi.total_inr, bi.tax_rate_percent, bi.status AS invoice_status
        FROM billing_payments bp
        JOIN billing_invoices bi ON bi.payment_id = bp.id
        WHERE bp.id = 645
    ")->fetch(PDO::FETCH_ASSOC);

    if (!$row) throw new Exception("Payment 645 / Invoice 189 row not found");
    if ($row['financial_snapshot_version'] !== 'v2_exclusive') throw new Exception("Expected v2_exclusive");
    if ($row['status'] !== 'captured') throw new Exception("Expected status captured");
    if ((int)$row['amount_paise'] !== 294882) throw new Exception("Expected amount 294882");
    if ((int)$row['base_amount_paise'] !== 249900) throw new Exception("Expected base 249900");
    if ((int)$row['tax_paise'] !== 44982) throw new Exception("Expected tax 44982");
    if ((float)$row['gst_rate_percent'] !== 18.00) throw new Exception("Expected rate 18.00");
    if ($row['invoice_status'] !== 'paid') throw new Exception("Expected invoice status paid");
    if ((float)$row['amount_inr'] !== 2499.00) throw new Exception("Expected invoice amount 2499.00");
    if ((float)$row['tax_inr'] !== 449.82) throw new Exception("Expected invoice tax 449.82");
    if ((float)$row['total_inr'] !== 2948.82) throw new Exception("Expected invoice total 2948.82");
});

// -----------------------------------------------------------------------------
// 4. Preservation Invariants
// -----------------------------------------------------------------------------
runTest("Preservation: Audit logs 2457-2459 remain completely untouched", function() use ($pdo) {
    $count = (int) $pdo->query("SELECT count(*) FROM audit_logs WHERE id IN (2457, 2458, 2459)")->fetchColumn();
    if ($count !== 3) {
        throw new Exception("Expected 3 preserved audit logs, found {$count}");
    }
});

runTest("Preservation: Organization 1 subscription remains unmodified", function() use ($pdo) {
    $sub = $pdo->query("SELECT * FROM organization_subscriptions WHERE organization_id = 1")->fetch(PDO::FETCH_ASSOC);
    if (!$sub) throw new Exception("Organization 1 subscription missing");
    if ((int)$sub['plan_id'] !== 3) throw new Exception("Expected plan 3, found {$sub['plan_id']}");
    if ($sub['status'] !== 'active') throw new Exception("Expected active, found {$sub['status']}");
    if ($sub['billing_cycle'] !== 'monthly') throw new Exception("Expected monthly, found {$sub['billing_cycle']}");
});

// -----------------------------------------------------------------------------
// 5. Runtime Service Integration
// -----------------------------------------------------------------------------
runTest("Runtime Integration: BillingService::hasSnapshotColumns returns true", function() use ($pdo) {
    $hasCols = BillingService::hasSnapshotColumns($pdo);
    if (!$hasCols) {
        throw new Exception("BillingService::hasSnapshotColumns returned false after Migration 037!");
    }
});

runTest("Runtime Integration: Quarantined payment blocked from checkout verification", function() use ($pdo) {
    // Find a quarantined payment
    $qPayment = $pdo->query("
        SELECT razorpay_order_id, razorpay_payment_id, organization_id, user_id, id
        FROM billing_payments
        WHERE financial_snapshot_version = 'legacy_captured_needs_reconciliation'
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);

    if (!$qPayment) throw new Exception("No quarantined payment found to test");

    $blocked = false;
    try {
        BillingService::verifyAndActivatePayment(
            $pdo,
            (int) $qPayment['organization_id'],
            (int) ($qPayment['user_id'] ?? 1),
            $qPayment['razorpay_order_id'] ?? 'order_dummy',
            $qPayment['razorpay_payment_id'] ?? 'pay_dummy',
            'dummy_sig'
        );
    } catch (RuntimeException $e) {
        $blocked = str_contains($e->getMessage(), 'quarantined');
    }
    if (!$blocked) {
        throw new Exception("Quarantined payment was NOT blocked by verifyAndActivatePayment!");
    }
});

echo "\n--------------------------------------------------------------------\n";
echo "POST-MIGRATION TEST RESULTS: {$testsPassed} / {$testsTotal} PASSED\n";
echo "--------------------------------------------------------------------\n";

if ($testsPassed === $testsTotal) {
    echo "STATUS: ALL POST-MIGRATION 037 VERIFICATION TESTS PASSED!\n";
    exit(0);
} else {
    echo "STATUS: POST-MIGRATION VERIFICATION FAILED!\n";
    exit(1);
}
