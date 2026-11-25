<?php

declare(strict_types=1);

/**
 * Step 2E — Standalone Production Read-Only Verification Harness (Path C)
 *
 * Authored in Stage 0 (Pre-Flight Verification Script Preparation).
 * Executed independently via CLI ONLY in:
 * - Stage 1 (--mode=baseline): Pre-Flight Baseline Gate
 * - Stage 9 (--mode=postflight): Post-Flight Immutability Gate
 *
 * STRICT SAFETY INVARIANTS:
 * - Strictly SELECT-only queries via mandatory 5-parameter DB_RO_* credentials.
 * - Zero fallback to application write credentials (DB_USERNAME, DB_PASSWORD).
 * - Enforces SET SESSION transaction_read_only = 1 and asserts @@session.transaction_read_only === 1.
 * - Zero production mutations, zero business logic, zero writes to external vault.
 * - Stage 8 Exclusion: NEVER executed inside Stage 8 automated test runners.
 */

namespace Step2E\Verification;

use PDO;
use RuntimeException;
use Throwable;

final class ColumnDefaultNormalizer
{
    /**
     * Deterministically normalize MySQL 8.0 INFORMATION_SCHEMA.COLUMNS.COLUMN_DEFAULT
     * into domain-tagged canonical strings, preserving keyword vs. function semantics.
     */
    public static function normalize(?string $rawDefault): string
    {
        if ($rawDefault === null) {
            return '[SQL_NULL]';
        }

        // Category 2: Single-quoted string literal defaults ('...')
        if (strlen($rawDefault) >= 2 && $rawDefault[0] === "'" && substr($rawDefault, -1) === "'") {
            $parsed = self::tryParseSingleQuotedLiteral($rawDefault);
            if ($parsed !== null) {
                if (preg_match('/^(0|[1-9][0-9]*)(\.[0-9]+)?$/', $parsed)) {
                    return 'LITERAL_NUMERIC:' . $parsed;
                }
                return 'LITERAL_STRING:' . $parsed;
            }
        }

        // Category 3: Unquoted numeric literal defaults (0, 0.00, 18.00)
        if (preg_match('/^(0|[1-9][0-9]*)(\.[0-9]+)?$/', $rawDefault)) {
            return 'LITERAL_NUMERIC:' . $rawDefault;
        }

        // Category 4: Generated / functional expressions with conservative single outermost unwrap
        return 'EXPRESSION:' . self::normalizeExpression($rawDefault);
    }

    /**
     * Parse a strictly single-quoted MySQL default string, handling escaped quotes/backslashes.
     * Returns null if unescaped quotes split the string (e.g. 'a' + 'b').
     */
    private static function tryParseSingleQuotedLiteral(string $raw): ?string
    {
        $len = strlen($raw);
        $out = '';
        $i = 1;

        while ($i < $len - 1) {
            $ch = $raw[$i];
            if ($ch === '\\') {
                if ($i + 1 >= $len - 1) {
                    return null;
                }
                $next = $raw[$i + 1];
                $out .= match ($next) {
                    "'" => "'",
                    '\\' => '\\',
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    '"' => '"',
                    default => '\\' . $next,
                };
                $i += 2;
                continue;
            }
            if ($ch === "'") {
                if ($i + 1 < $len - 1 && $raw[$i + 1] === "'") {
                    $out .= "'";
                    $i += 2;
                    continue;
                }
                return null;
            }
            $out .= $ch;
            $i++;
        }

        return $out;
    }

    /**
     * Validate balance and perform at most one conservative outermost parenthesis unwrap.
     */
    private static function normalizeExpression(string $raw): string
    {
        $expr = trim($raw);
        if ($expr === '' || $expr !== $raw) {
            throw new RuntimeException(
                "FATAL_SCHEMA_DEFAULT_NORMALIZATION_FAILED: Blank or whitespace-padded expression '{$raw}'."
            );
        }

        $len = strlen($expr);
        $depth = 0;
        $inQuote = null;
        $firstZeroAt = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $expr[$i];

            if ($inQuote !== null) {
                if ($ch === '\\') {
                    if ($i + 1 >= $len) {
                        throw new RuntimeException(
                            "FATAL_SCHEMA_DEFAULT_NORMALIZATION_FAILED: Unterminated escape in '{$raw}'."
                        );
                    }
                    $i++;
                    continue;
                }
                if ($ch === $inQuote) {
                    if ($i + 1 < $len && $expr[$i + 1] === $inQuote) {
                        $i++;
                        continue;
                    }
                    $inQuote = null;
                }
                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $inQuote = $ch;
                continue;
            }

            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth < 0) {
                    throw new RuntimeException(
                        "FATAL_SCHEMA_DEFAULT_NORMALIZATION_FAILED: Unbalanced closing parenthesis in '{$raw}'."
                    );
                }
                if ($expr[0] === '(' && $depth === 0 && $firstZeroAt === null) {
                    $firstZeroAt = $i;
                }
            }
        }

        if ($inQuote !== null || $depth !== 0) {
            throw new RuntimeException(
                "FATAL_SCHEMA_DEFAULT_NORMALIZATION_FAILED: Unbalanced quotes or parentheses in '{$raw}'."
            );
        }

        if ($expr[0] === '(') {
            if ($firstZeroAt !== $len - 1) {
                throw new RuntimeException(
                    "FATAL_SCHEMA_DEFAULT_NORMALIZATION_FAILED: Compound or non-outer-wrapped expression '{$raw}'."
                );
            }
            $unwrapped = substr($expr, 1, -1);
            if ($unwrapped === '') {
                throw new RuntimeException(
                    "FATAL_SCHEMA_DEFAULT_NORMALIZATION_FAILED: Empty parenthesized expression '{$raw}'."
                );
            }
            return $unwrapped;
        }

        // Unwrapped expression: allow SQL keyword identifier (CURRENT_TIMESTAMP) or single function call (CURRENT_TIMESTAMP())
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $expr)) {
            return $expr;
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*\(/', $expr, $m)) {
            $openIdx = strlen($m[0]) - 1;
            $fnDepth = 0;
            $fnQuote = null;
            $fnEndAt = null;
            for ($i = $openIdx; $i < $len; $i++) {
                $ch = $expr[$i];
                if ($fnQuote !== null) {
                    if ($ch === '\\') {
                        $i++;
                        continue;
                    }
                    if ($ch === $fnQuote) {
                        if ($i + 1 < $len && $expr[$i + 1] === $fnQuote) {
                            $i++;
                            continue;
                        }
                        $fnQuote = null;
                    }
                    continue;
                }
                if ($ch === "'" || $ch === '"') {
                    $fnQuote = $ch;
                    continue;
                }
                if ($ch === '(') {
                    $fnDepth++;
                } elseif ($ch === ')') {
                    $fnDepth--;
                    if ($fnDepth === 0) {
                        $fnEndAt = $i;
                        break;
                    }
                }
            }
            if ($fnEndAt === $len - 1) {
                return $expr;
            }
        }

        throw new RuntimeException(
            "FATAL_SCHEMA_DEFAULT_NORMALIZATION_FAILED: Ambiguous or unsupported default expression '{$raw}'."
        );
    }
}

final class CanonicalSerializer
{
    public const VERSION = '1.0';

    /**
     * Encode a row primary key ID safely across full 64-bit unsigned range.
     * Enforces strictly positive (> 0) IDs.
     *
     * @param mixed $rawId
     */
    public static function encodeRowId($rawId): string
    {
        if (is_int($rawId)) {
            if ($rawId <= 0) {
                throw new RuntimeException("FATAL_SERIALIZATION_NON_POSITIVE_ID: Row ID must be positive (> 0).");
            }
            return (string) $rawId;
        }
        if (is_string($rawId)) {
            if (!preg_match('/^[1-9][0-9]{0,19}$/', $rawId)) {
                throw new RuntimeException(
                    "FATAL_SERIALIZATION_INVALID_ID: Row ID must be a positive digit string without leading zeros."
                );
            }
            if (strlen($rawId) === 20 && strcmp($rawId, '18446744073709551615') > 0) {
                throw new RuntimeException(
                    "FATAL_SERIALIZATION_OVERSIZED_ID: Row ID exceeds maximum 64-bit unsigned integer."
                );
            }
            return $rawId;
        }
        throw new RuntimeException("FATAL_SERIALIZATION_INVALID_ID_TYPE: Row ID must be int or digit string.");
    }

    /**
     * Length-prefixed canonical field encoding preventing delimiter collisions.
     * Rejects floats, bools, arrays, and objects fail-closed.
     *
     * @param mixed $val
     */
    public static function encodeField(string $colName, $val): string
    {
        if ($val === null) {
            return $colName . ':N:0:|';
        }
        if (is_float($val)) {
            throw new RuntimeException(
                "FATAL_SERIALIZATION_FLOAT_FORBIDDEN: Float value encountered in column '{$colName}'."
            );
        }
        if (is_int($val)) {
            $str = (string) $val;
            return $colName . ':i:' . strlen($str) . ':' . $str . '|';
        }
        if (is_string($val)) {
            return $colName . ':s:' . strlen($val) . ':' . $val . '|';
        }
        throw new RuntimeException(
            "FATAL_SERIALIZATION_UNSUPPORTED_TYPE: Unsupported type '" . gettype($val) . "' for column '{$colName}'."
        );
    }

    /**
     * Compute incremental SHA-256 digest over ordered rows and alphabetically sorted columns.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, string> $alphabeticalColumns
     */
    public static function digestRows(string $tableName, array $rows, array $alphabeticalColumns): string
    {
        $sortedCols = $alphabeticalColumns;
        sort($sortedCols, SORT_STRING);

        $ctx = hash_init('sha256');
        foreach ($rows as $row) {
            if (!array_key_exists('id', $row)) {
                throw new RuntimeException(
                    "FATAL_SERIALIZATION_MISSING_COLUMN: Column 'id' missing in fetched row for '{$tableName}'."
                );
            }
            $rowBytes = 'ROW:' . self::encodeRowId($row['id']) . '|';
            foreach ($sortedCols as $col) {
                if (!array_key_exists($col, $row)) {
                    throw new RuntimeException(
                        "FATAL_SERIALIZATION_MISSING_COLUMN: Column '{$col}' was missing or unselected in fetched row for table '{$tableName}'. Silent NULL fallback strictly forbidden."
                    );
                }
                $rowBytes .= self::encodeField($col, $row[$col]);
            }
            $rowBytes .= "\n";
            hash_update($ctx, $rowBytes);
        }
        return hash_final($ctx);
    }
}

final class SchemaContract
{
    public const EXPECTED_TABLE_COLLATION = 'utf8mb4_unicode_ci';

    /** @return array<string, array<string, mixed>> */
    public static function getPaymentsContract(): array
    {
        return [
            'amount_paise' => [
                'column_type' => 'bigint unsigned',
                'is_nullable' => 'NO',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 20,
                'num_scale' => 0,
                'charset' => null,
                'collation' => null,
            ],
            'base_amount_paise' => [
                'column_type' => 'bigint unsigned',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 20,
                'num_scale' => 0,
                'charset' => null,
                'collation' => null,
            ],
            'billing_interval' => [
                'column_type' => 'varchar(20)',
                'is_nullable' => 'NO',
                'normalized_default' => 'LITERAL_STRING:month',
                'extra' => '',
                'char_max_len' => 20,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'created_at' => [
                'column_type' => 'timestamp',
                'is_nullable' => 'YES',
                'normalized_default' => 'EXPRESSION:CURRENT_TIMESTAMP',
                'extra' => 'DEFAULT_GENERATED',
                'char_max_len' => null,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => null,
                'collation' => null,
            ],
            'currency' => [
                'column_type' => 'varchar(10)',
                'is_nullable' => 'NO',
                'normalized_default' => 'LITERAL_STRING:INR',
                'extra' => '',
                'char_max_len' => 10,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'error_code' => [
                'column_type' => 'varchar(100)',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => 100,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'error_description' => [
                'column_type' => 'text',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => 65535,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'financial_snapshot_version' => [
                'column_type' => 'varchar(64)',
                'is_nullable' => 'NO',
                'normalized_default' => 'LITERAL_STRING:legacy_unconfirmed',
                'extra' => '',
                'char_max_len' => 64,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'gst_rate_percent' => [
                'column_type' => 'decimal(5,2)',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 5,
                'num_scale' => 2,
                'charset' => null,
                'collation' => null,
            ],
            'id' => [
                'column_type' => 'bigint unsigned',
                'is_nullable' => 'NO',
                'normalized_default' => '[SQL_NULL]',
                'extra' => 'auto_increment',
                'char_max_len' => null,
                'num_precision' => 20,
                'num_scale' => 0,
                'charset' => null,
                'collation' => null,
            ],
            'organization_id' => [
                'column_type' => 'bigint unsigned',
                'is_nullable' => 'NO',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 20,
                'num_scale' => 0,
                'charset' => null,
                'collation' => null,
            ],
            'plan_id' => [
                'column_type' => 'bigint unsigned',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 20,
                'num_scale' => 0,
                'charset' => null,
                'collation' => null,
            ],
            'razorpay_order_id' => [
                'column_type' => 'varchar(100)',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => 100,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'razorpay_payment_id' => [
                'column_type' => 'varchar(100)',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => 100,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'razorpay_signature' => [
                'column_type' => 'varchar(255)',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => 255,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'status' => [
                'column_type' => 'varchar(30)',
                'is_nullable' => 'NO',
                'normalized_default' => 'LITERAL_STRING:created',
                'extra' => '',
                'char_max_len' => 30,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'tax_paise' => [
                'column_type' => 'bigint unsigned',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 20,
                'num_scale' => 0,
                'charset' => null,
                'collation' => null,
            ],
            'updated_at' => [
                'column_type' => 'timestamp',
                'is_nullable' => 'YES',
                'normalized_default' => 'EXPRESSION:CURRENT_TIMESTAMP',
                'extra' => 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP',
                'char_max_len' => null,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => null,
                'collation' => null,
            ],
            'user_id' => [
                'column_type' => 'bigint unsigned',
                'is_nullable' => 'NO',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 20,
                'num_scale' => 0,
                'charset' => null,
                'collation' => null,
            ],
            'verified_at' => [
                'column_type' => 'timestamp',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => null,
                'collation' => null,
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function getInvoicesContract(): array
    {
        return [
            'amount_inr' => [
                'column_type' => 'decimal(10,2)',
                'is_nullable' => 'NO',
                'normalized_default' => 'LITERAL_NUMERIC:0.00',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 10,
                'num_scale' => 2,
                'charset' => null,
                'collation' => null,
            ],
            'billing_period_end' => [
                'column_type' => 'timestamp',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => null,
                'collation' => null,
            ],
            'billing_period_start' => [
                'column_type' => 'timestamp',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => null,
                'collation' => null,
            ],
            'created_at' => [
                'column_type' => 'timestamp',
                'is_nullable' => 'YES',
                'normalized_default' => 'EXPRESSION:CURRENT_TIMESTAMP',
                'extra' => 'DEFAULT_GENERATED',
                'char_max_len' => null,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => null,
                'collation' => null,
            ],
            'currency' => [
                'column_type' => 'varchar(10)',
                'is_nullable' => 'NO',
                'normalized_default' => 'LITERAL_STRING:INR',
                'extra' => '',
                'char_max_len' => 10,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'id' => [
                'column_type' => 'bigint unsigned',
                'is_nullable' => 'NO',
                'normalized_default' => '[SQL_NULL]',
                'extra' => 'auto_increment',
                'char_max_len' => null,
                'num_precision' => 20,
                'num_scale' => 0,
                'charset' => null,
                'collation' => null,
            ],
            'invoice_number' => [
                'column_type' => 'varchar(50)',
                'is_nullable' => 'NO',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => 50,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'organization_id' => [
                'column_type' => 'bigint unsigned',
                'is_nullable' => 'NO',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 20,
                'num_scale' => 0,
                'charset' => null,
                'collation' => null,
            ],
            'payment_id' => [
                'column_type' => 'bigint unsigned',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 20,
                'num_scale' => 0,
                'charset' => null,
                'collation' => null,
            ],
            'pdf_url' => [
                'column_type' => 'varchar(255)',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => 255,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'plan_name' => [
                'column_type' => 'varchar(100)',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => 100,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'status' => [
                'column_type' => 'varchar(30)',
                'is_nullable' => 'NO',
                'normalized_default' => 'LITERAL_STRING:pending',
                'extra' => '',
                'char_max_len' => 30,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'tax_inr' => [
                'column_type' => 'decimal(10,2)',
                'is_nullable' => 'NO',
                'normalized_default' => 'LITERAL_NUMERIC:0.00',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 10,
                'num_scale' => 2,
                'charset' => null,
                'collation' => null,
            ],
            'tax_rate_percent' => [
                'column_type' => 'decimal(5,2)',
                'is_nullable' => 'YES',
                'normalized_default' => '[SQL_NULL]',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 5,
                'num_scale' => 2,
                'charset' => null,
                'collation' => null,
            ],
            'total_inr' => [
                'column_type' => 'decimal(10,2)',
                'is_nullable' => 'NO',
                'normalized_default' => 'LITERAL_NUMERIC:0.00',
                'extra' => '',
                'char_max_len' => null,
                'num_precision' => 10,
                'num_scale' => 2,
                'charset' => null,
                'collation' => null,
            ],
            'updated_at' => [
                'column_type' => 'timestamp',
                'is_nullable' => 'YES',
                'normalized_default' => 'EXPRESSION:CURRENT_TIMESTAMP',
                'extra' => 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP',
                'char_max_len' => null,
                'num_precision' => null,
                'num_scale' => null,
                'charset' => null,
                'collation' => null,
            ],
        ];
    }

    public static function verify(PDO $pdo, string $dbName): void
    {
        // Step A: Table-Level Collation Inspection
        $tblStmt = $pdo->prepare(
            "SELECT TABLE_NAME, TABLE_COLLATION
             FROM INFORMATION_SCHEMA.TABLES
             WHERE TABLE_SCHEMA = :db_name
               AND TABLE_NAME IN ('billing_payments', 'billing_invoices')"
        );
        $tblStmt->execute([':db_name' => $dbName]);
        $tblRows = $tblStmt->fetchAll();

        $collations = [];
        foreach ($tblRows as $row) {
            $r = array_change_key_case($row, CASE_UPPER);
            $collations[(string) $r['TABLE_NAME']] = (string) $r['TABLE_COLLATION'];
        }
        foreach (['billing_payments', 'billing_invoices'] as $expectedTbl) {
            if (($collations[$expectedTbl] ?? null) !== self::EXPECTED_TABLE_COLLATION) {
                $actual = $collations[$expectedTbl] ?? 'MISSING';
                throw new RuntimeException(
                    "FATAL_SCHEMA_CONTRACT_MISMATCH: Table '{$expectedTbl}' collation '{$actual}' does not match '" .
                    self::EXPECTED_TABLE_COLLATION . "'."
                );
            }
        }

        // Step B + C: Column-Level 10-Attribute Contract Verification (Option B Normalized Set)
        self::verifyTableColumns($pdo, $dbName, 'billing_payments', self::getPaymentsContract());
        self::verifyTableColumns($pdo, $dbName, 'billing_invoices', self::getInvoicesContract());
    }

    /**
     * @param array<string, array<string, mixed>> $expectedContract
     */
    private static function verifyTableColumns(
        PDO $pdo,
        string $dbName,
        string $tableName,
        array $expectedContract
    ): void {
        $stmt = $pdo->prepare(
            "SELECT
                 COLUMN_NAME,
                 COLUMN_TYPE,
                 IS_NULLABLE,
                 COLUMN_DEFAULT,
                 EXTRA,
                 CHARACTER_MAXIMUM_LENGTH,
                 NUMERIC_PRECISION,
                 NUMERIC_SCALE,
                 CHARACTER_SET_NAME,
                 COLLATION_NAME
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = :db_name AND TABLE_NAME = :table_name"
        );
        $stmt->execute([':db_name' => $dbName, ':table_name' => $tableName]);
        $actualRows = $stmt->fetchAll();

        $actualByCol = [];
        foreach ($actualRows as $row) {
            $r = array_change_key_case($row, CASE_UPPER);
            $colName = (string) $r['COLUMN_NAME'];
            $actualByCol[$colName] = [
                'column_type' => (string) $r['COLUMN_TYPE'],
                'is_nullable' => (string) $r['IS_NULLABLE'],
                'normalized_default' => ColumnDefaultNormalizer::normalize(
                    $r['COLUMN_DEFAULT'] === null ? null : (string) $r['COLUMN_DEFAULT']
                ),
                'extra' => (string) ($r['EXTRA'] ?? ''),
                'char_max_len' => $r['CHARACTER_MAXIMUM_LENGTH'] === null ? null : (int) $r['CHARACTER_MAXIMUM_LENGTH'],
                'num_precision' => $r['NUMERIC_PRECISION'] === null ? null : (int) $r['NUMERIC_PRECISION'],
                'num_scale' => $r['NUMERIC_SCALE'] === null ? null : (int) $r['NUMERIC_SCALE'],
                'charset' => $r['CHARACTER_SET_NAME'] === null ? null : (string) $r['CHARACTER_SET_NAME'],
                'collation' => $r['COLLATION_NAME'] === null ? null : (string) $r['COLLATION_NAME'],
            ];
        }

        ksort($actualByCol, SORT_STRING);
        ksort($expectedContract, SORT_STRING);

        $actualNames = array_keys($actualByCol);
        $expectedNames = array_keys($expectedContract);
        if ($actualNames !== $expectedNames) {
            $missing = array_diff($expectedNames, $actualNames);
            $extra = array_diff($actualNames, $expectedNames);
            throw new RuntimeException(
                "FATAL_SCHEMA_CONTRACT_MISMATCH: Column set mismatch on '{$tableName}'. Missing=[" .
                implode(',', $missing) . '] Unexpected=[' . implode(',', $extra) . '].'
            );
        }

        foreach ($expectedContract as $colName => $expectedAttrs) {
            $actualAttrs = $actualByCol[$colName];
            foreach ($expectedAttrs as $attrKey => $expectedVal) {
                if ($actualAttrs[$attrKey] !== $expectedVal) {
                    throw new RuntimeException(
                        "FATAL_SCHEMA_CONTRACT_MISMATCH: Column '{$tableName}.{$colName}' attribute '{$attrKey}' mismatch: expected " .
                        var_export($expectedVal, true) . ', got ' . var_export($actualAttrs[$attrKey], true) . '.'
                    );
                }
            }
        }
    }
}

final class ReadOnlyVerifier
{
    private const MANIFEST_PATH = __DIR__ . '/step2e_baseline_manifest.json';
    private const MANIFEST_SHA256_PATH = __DIR__ . '/step2e_baseline_manifest.json.sha256';

    private const EXPECTED_PAYMENTS_COUNT = 346;
    private const EXPECTED_INVOICES_COUNT = 84;
    private const EXPECTED_MIGRATIONS_COUNT = 37;
    private const EXPECTED_AUDIT_LOGS_COUNT = 1900;
    private const EXPECTED_QUARANTINED_COUNT = 60;

    /**
     * @param array<int, string> $argv
     */
    public static function runCli(array $argv): int
    {
        $options = self::parseCliArgs($argv);
        $mode = $options['mode'] ?? null;

        if ($mode !== 'baseline' && $mode !== 'postflight') {
            fwrite(
                STDERR,
                "Usage: php tests/verify_step2e_production_read_only.php --mode=baseline|postflight [--trusted-baseline-sha256=<64-hex>] [--trust-anchor-sig=<path>] [--supervisory-custody]\n"
            );
            return 2;
        }

        try {
            if ($mode === 'baseline') {
                self::runBaseline($options);
            } else {
                self::runPostflight($options);
            }
            return 0;
        } catch (Throwable $e) {
            fwrite(STDERR, "[ABORT] " . $e->getMessage() . "\n");
            return 1;
        }
    }

    /**
     * @param array<int, string> $argv
     * @return array<string, mixed>
     */
    private static function parseCliArgs(array $argv): array
    {
        $parsed = [];
        foreach (array_slice($argv, 1) as $arg) {
            if ($arg === '--supervisory-custody') {
                $parsed['supervisory_custody'] = true;
            } elseif (str_starts_with($arg, '--mode=')) {
                $parsed['mode'] = substr($arg, 7);
            } elseif (str_starts_with($arg, '--trusted-baseline-sha256=')) {
                $parsed['trusted_sha256'] = substr($arg, 26);
            } elseif (str_starts_with($arg, '--trust-anchor-sig=')) {
                $parsed['trust_anchor_sig'] = substr($arg, 19);
            } else {
                throw new RuntimeException("FATAL_CLI_ARGUMENT: Unrecognized CLI argument '{$arg}'.");
            }
        }
        return $parsed;
    }

    /**
     * Validate all 5 mandatory DB_RO_* variables without opening any connection.
     *
     * @return array{host:string,port:int,database:string,username:string,password:string}
     */
    private static function loadMandatoryReadOnlyConfig(): array
    {
        $required = ['DB_RO_HOST', 'DB_RO_PORT', 'DB_RO_DATABASE', 'DB_RO_USERNAME', 'DB_RO_PASSWORD'];
        $values = [];
        foreach ($required as $var) {
            $val = getenv($var);
            if ($val === false || trim($val) === '') {
                throw new RuntimeException(
                    "MANDATORY_DB_RO_CONFIG_MISSING: Environment variable {$var} is required for production verification. Execution aborted."
                );
            }
            if ($val !== trim($val)) {
                throw new RuntimeException(
                    "FATAL_DB_RO_SYNTAX: Environment variable {$var} contains leading or trailing whitespace."
                );
            }
            $values[$var] = $val;
        }

        $rawRoPort = $values['DB_RO_PORT'];
        if (!preg_match('/^[1-9][0-9]{0,4}$/', $rawRoPort)) {
            throw new RuntimeException(
                "FATAL_PORT_SYNTAX: DB_RO_PORT '{$rawRoPort}' contains invalid characters, whitespace, signs, decimals, or leading zeros."
            );
        }
        $roPortNum = (int) $rawRoPort;
        if ($roPortNum < 1 || $roPortNum > 65535 || (string) $roPortNum !== $rawRoPort) {
            throw new RuntimeException(
                "FATAL_PORT_RANGE: DB_RO_PORT '{$rawRoPort}' is outside valid TCP port range [1, 65535]."
            );
        }

        return [
            'host' => $values['DB_RO_HOST'],
            'port' => $roPortNum,
            'database' => $values['DB_RO_DATABASE'],
            'username' => $values['DB_RO_USERNAME'],
            'password' => $values['DB_RO_PASSWORD'],
        ];
    }

    /**
     * Connect strictly via DB_RO_* and enforce session-wide transaction_read_only = 1.
     *
     * @param array{host:string,port:int,database:string,username:string,password:string} $cfg
     */
    private static function openReadOnlyConnection(array $cfg): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $cfg['host'],
            $cfg['port'],
            $cfg['database']
        );

        $pdoOptions = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
        ];

        $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], $pdoOptions);
        $pdo->exec('SET SESSION transaction_read_only = 1');
        $roVal = $pdo->query('SELECT @@session.transaction_read_only')->fetchColumn();

        if ($roVal !== 1 && $roVal !== '1' && $roVal !== 'ON') {
            throw new RuntimeException(
                'FATAL_READ_ONLY_MODE_ENFORCEMENT_FAILED: @@session.transaction_read_only returned ' .
                var_export($roVal, true) . '.'
            );
        }

        return $pdo;
    }

    private static function fetchAndValidateServerUuid(PDO $pdo): string
    {
        $uuid = $pdo->query('SELECT @@server_uuid AS prod_uuid')->fetchColumn();
        if (!is_string($uuid)) {
            throw new RuntimeException('FATAL_PROD_UUID_UNAVAILABLE: @@server_uuid returned non-string.');
        }
        $uuid = trim($uuid);
        if (
            $uuid === '' ||
            strpos($uuid, '<') !== false ||
            stripos($uuid, 'placeholder') !== false ||
            !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid)
        ) {
            throw new RuntimeException(
                "FATAL_PROD_UUID_UNAVAILABLE: Invalid production server UUID '{$uuid}'."
            );
        }
        return strtolower($uuid);
    }

    /**
     * Collect row census counts, benchmark states, quarantined cohort IDs, and all 3 SHA-256 digests.
     *
     * @return array<string, mixed>
     */
    private static function collectSurveySnapshot(PDO $pdo): array
    {
        $paymentsCount = (int) $pdo->query('SELECT COUNT(*) FROM billing_payments')->fetchColumn();
        if ($paymentsCount !== self::EXPECTED_PAYMENTS_COUNT) {
            throw new RuntimeException(
                "FATAL_CENSUS_PAYMENTS_MISMATCH: Expected strictly " . self::EXPECTED_PAYMENTS_COUNT .
                " rows in billing_payments, got {$paymentsCount}."
            );
        }

        $invoicesCount = (int) $pdo->query('SELECT COUNT(*) FROM billing_invoices')->fetchColumn();
        if ($invoicesCount !== self::EXPECTED_INVOICES_COUNT) {
            throw new RuntimeException(
                "FATAL_CENSUS_INVOICES_MISMATCH: Expected strictly " . self::EXPECTED_INVOICES_COUNT .
                " rows in billing_invoices, got {$invoicesCount}."
            );
        }

        $migrationsCount = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
        if ($migrationsCount !== self::EXPECTED_MIGRATIONS_COUNT) {
            throw new RuntimeException(
                "FATAL_CENSUS_MIGRATIONS_MISMATCH: Expected strictly " . self::EXPECTED_MIGRATIONS_COUNT .
                " rows in schema_migrations, got {$migrationsCount}."
            );
        }

        $auditLogsCount = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn();
        if ($auditLogsCount !== self::EXPECTED_AUDIT_LOGS_COUNT) {
            throw new RuntimeException(
                "FATAL_CENSUS_AUDIT_LOGS_MISMATCH: Expected strictly " . self::EXPECTED_AUDIT_LOGS_COUNT .
                " rows in audit_logs, got {$auditLogsCount}."
            );
        }

        $paymentCols = array_keys(SchemaContract::getPaymentsContract());
        sort($paymentCols, SORT_STRING);
        $paymentSelectList = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $paymentCols));

        $invoiceCols = array_keys(SchemaContract::getInvoicesContract());
        sort($invoiceCols, SORT_STRING);
        $invoiceSelectList = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $invoiceCols));

        // Quarantined Cohort (strictly 60 rows)
        $cohortRows = $pdo->query(
            "SELECT {$paymentSelectList}
             FROM billing_payments
             WHERE financial_snapshot_version = 'legacy_captured_needs_reconciliation'
             ORDER BY id ASC"
        )->fetchAll();

        if (count($cohortRows) !== self::EXPECTED_QUARANTINED_COUNT) {
            throw new RuntimeException(
                "FATAL_CENSUS_QUARANTINED_MISMATCH: Expected strictly " . self::EXPECTED_QUARANTINED_COUNT .
                " quarantined payments, got " . count($cohortRows) . '.'
            );
        }

        $cohortIds = [];
        foreach ($cohortRows as $row) {
            $cohortIds[] = CanonicalSerializer::encodeRowId($row['id']);
        }

        // Benchmark Payments (#645, #646, #647)
        $benchPayRows = $pdo->query(
            "SELECT {$paymentSelectList}
             FROM billing_payments
             WHERE id IN (645, 646, 647)
             ORDER BY id ASC"
        )->fetchAll();

        $benchPayById = [];
        foreach ($benchPayRows as $row) {
            $benchPayById[CanonicalSerializer::encodeRowId($row['id'])] = $row;
        }

        $expectedBenchPayments = [
            '645' => ['status' => 'captured', 'financial_snapshot_version' => 'v2_exclusive'],
            '646' => ['status' => 'cancelled', 'financial_snapshot_version' => 'v2_exclusive'],
            '647' => ['status' => 'created', 'financial_snapshot_version' => 'legacy_unconfirmed'],
        ];
        foreach ($expectedBenchPayments as $idStr => $expectedFields) {
            if (!isset($benchPayById[$idStr])) {
                throw new RuntimeException("FATAL_BENCHMARK_MISSING: Benchmark payment #{$idStr} not found.");
            }
            foreach ($expectedFields as $k => $v) {
                if ($benchPayById[$idStr][$k] !== $v) {
                    throw new RuntimeException(
                        "FATAL_BENCHMARK_MISMATCH: Payment #{$idStr} field '{$k}' expected '{$v}', got " .
                        var_export($benchPayById[$idStr][$k], true) . '.'
                    );
                }
            }
        }

        // Benchmark Invoice (#189)
        $benchInvRows = $pdo->query(
            "SELECT {$invoiceSelectList}
             FROM billing_invoices
             WHERE id = 189
             ORDER BY id ASC"
        )->fetchAll();

        if (count($benchInvRows) !== 1) {
            throw new RuntimeException('FATAL_BENCHMARK_MISSING: Benchmark invoice #189 not found.');
        }
        $inv189 = $benchInvRows[0];
        if (
            $inv189['status'] !== 'paid' ||
            $inv189['total_inr'] !== '2948.82' ||
            $inv189['tax_rate_percent'] !== '18.00'
        ) {
            throw new RuntimeException(
                'FATAL_BENCHMARK_MISMATCH: Invoice #189 benchmark state mismatch: ' .
                json_encode([
                    'status' => $inv189['status'] ?? null,
                    'total_inr' => $inv189['total_inr'] ?? null,
                    'tax_rate_percent' => $inv189['tax_rate_percent'] ?? null,
                ])
            );
        }

        $cohortDigest = CanonicalSerializer::digestRows('billing_payments', $cohortRows, $paymentCols);
        $benchPayDigest = CanonicalSerializer::digestRows('billing_payments', $benchPayRows, $paymentCols);
        $benchInvDigest = CanonicalSerializer::digestRows('billing_invoices', $benchInvRows, $invoiceCols);

        return [
            'row_counts' => [
                'billing_payments' => $paymentsCount,
                'billing_invoices' => $invoicesCount,
                'schema_migrations' => $migrationsCount,
                'audit_logs' => $auditLogsCount,
                'quarantined_payments' => count($cohortRows),
            ],
            'schema_inventory' => [
                'billing_payments_column_count' => count($paymentCols),
                'billing_invoices_column_count' => count($invoiceCols),
                'billing_payments_columns' => $paymentCols,
                'billing_invoices_columns' => $invoiceCols,
            ],
            'cohort_payment_ids' => $cohortIds,
            'benchmark_records' => [
                'payment_645' => $expectedBenchPayments['645'],
                'payment_646' => $expectedBenchPayments['646'],
                'payment_647' => $expectedBenchPayments['647'],
                'invoice_189' => [
                    'status' => 'paid',
                    'total_inr' => '2948.82',
                    'tax_rate_percent' => '18.00',
                ],
            ],
            'cryptographic_digests' => [
                'cohort_payments_digest' => $cohortDigest,
                'benchmark_payments_digest' => $benchPayDigest,
                'benchmark_invoice_digest' => $benchInvDigest,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function runBaseline(array $options): void
    {
        $hasSupervisoryCustody = !empty($options['supervisory_custody']) ||
            getenv('STAGE1_SUPERVISORY_CUSTODY') === '1';
        $hasPublicKey = self::decodeOptionalPublicKey(getenv('STEP2E_TRUST_ANCHOR_PUBLIC_KEY')) !== null;

        if (!$hasSupervisoryCustody && !$hasPublicKey) {
            throw new RuntimeException(
                'FATAL_INDEPENDENT_TRUST_MECHANISM_UNAVAILABLE: Neither Mechanism 1 (--supervisory-custody / STAGE1_SUPERVISORY_CUSTODY=1) nor Mechanism 2 (STEP2E_TRUST_ANCHOR_PUBLIC_KEY) is configured. Aborting fail-closed before connection.'
            );
        }

        $cfg = self::loadMandatoryReadOnlyConfig();
        $pdo = self::openReadOnlyConnection($cfg);

        try {
            $prodUuid = self::fetchAndValidateServerUuid($pdo);
            SchemaContract::verify($pdo, $cfg['database']);
            $survey = self::collectSurveySnapshot($pdo);
        } finally {
            $pdo = null;
        }

        $manifest = [
            'schema_version' => '1.0',
            'canonical_serializer_version' => CanonicalSerializer::VERSION,
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'stage' => 'stage_1_baseline',
            'production_server_uuid' => $prodUuid,
            'row_counts' => $survey['row_counts'],
            'schema_inventory' => $survey['schema_inventory'],
            'cohort_payment_ids' => $survey['cohort_payment_ids'],
            'benchmark_records' => $survey['benchmark_records'],
            'cryptographic_digests' => $survey['cryptographic_digests'],
        ];

        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (file_put_contents(self::MANIFEST_PATH, $json, LOCK_EX) === false) {
            throw new RuntimeException('FATAL_ARTIFACT_WRITE_FAILED: Unable to write baseline manifest.');
        }

        $manifestSha256 = hash('sha256', $json);
        if (file_put_contents(self::MANIFEST_SHA256_PATH, $manifestSha256 . "\n", LOCK_EX) === false) {
            throw new RuntimeException('FATAL_ARTIFACT_WRITE_FAILED: Unable to write baseline manifest checksum.');
        }

        echo "[STAGE1] Baseline verification completed successfully (SELECT-only, transaction_read_only=1).\n";
        echo "[STAGE1] Local artifacts written: tests/step2e_baseline_manifest.json, tests/step2e_baseline_manifest.json.sha256\n";
        echo "[STAGE1_BASELINE_MANIFEST_SHA256: {$manifestSha256}]\n";
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function runPostflight(array $options): void
    {
        // 1. Validate local artifacts exist and are well-formed
        if (!is_file(self::MANIFEST_PATH) || !is_file(self::MANIFEST_SHA256_PATH)) {
            throw new RuntimeException(
                'FATAL_BASELINE_MANIFEST_MISSING: Baseline manifest or .sha256 file missing.'
            );
        }

        $manifestBytes = file_get_contents(self::MANIFEST_PATH);
        $localShaFile = file_get_contents(self::MANIFEST_SHA256_PATH);
        if ($manifestBytes === false || $localShaFile === false) {
            throw new RuntimeException(
                'FATAL_BASELINE_MANIFEST_MISSING: Unable to read local baseline artifacts.'
            );
        }

        $localShaExpected = strtolower(trim($localShaFile));
        if (!preg_match('/^[0-9a-f]{64}$/', $localShaExpected)) {
            throw new RuntimeException(
                'FATAL_BASELINE_MANIFEST_CORRUPT: Local .sha256 checksum file is malformed.'
            );
        }

        $actualManifestSha256 = hash('sha256', $manifestBytes);
        if (!hash_equals($localShaExpected, $actualManifestSha256)) {
            throw new RuntimeException(
                'FATAL_BASELINE_MANIFEST_CORRUPT: Local baseline manifest SHA-256 does not match .sha256 file.'
            );
        }

        // 2. Verify Independent Trust Anchor Gate (Mechanism 1 and/or Mechanism 2)
        $trustedArg = $options['trusted_sha256'] ?? getenv('STAGE1_TRUSTED_MANIFEST_SHA256');
        $hasMech1 = is_string($trustedArg) && trim($trustedArg) !== '';

        $pubKeyBin = self::decodeOptionalPublicKey(getenv('STEP2E_TRUST_ANCHOR_PUBLIC_KEY'));
        $sigPath = $options['trust_anchor_sig'] ?? getenv('STEP2E_TRUST_ANCHOR_SIG_PATH');
        $hasMech2 = $pubKeyBin !== null && is_string($sigPath) && trim($sigPath) !== '';

        if (!$hasMech1 && !$hasMech2) {
            throw new RuntimeException(
                'FATAL_INDEPENDENT_TRUST_MECHANISM_UNAVAILABLE: Neither supervisory SHA-256 (--trusted-baseline-sha256 / STAGE1_TRUSTED_MANIFEST_SHA256) nor external Ed25519 signature (STEP2E_TRUST_ANCHOR_PUBLIC_KEY + signature path) is configured.'
            );
        }

        if ($hasMech1) {
            $trustedHex = strtolower(trim((string) $trustedArg));
            if (!preg_match('/^[0-9a-f]{64}$/', $trustedHex) || !hash_equals($trustedHex, $actualManifestSha256)) {
                throw new RuntimeException(
                    'FATAL_BASELINE_TRUST_ANCHOR_MISMATCH: Local manifest SHA-256 failed supervisory trust anchor verification.'
                );
            }
        }

        if ($hasMech2) {
            if (!function_exists('sodium_crypto_sign_verify_detached')) {
                throw new RuntimeException(
                    'FATAL_INDEPENDENT_TRUST_MECHANISM_UNAVAILABLE: libsodium extension is required for Ed25519 verification.'
                );
            }
            if (!is_file((string) $sigPath)) {
                throw new RuntimeException(
                    'FATAL_BASELINE_TRUST_ANCHOR_MISMATCH: External Ed25519 signature file missing.'
                );
            }
            $rawSig = file_get_contents((string) $sigPath);
            $sigBin = self::decodeSignature($rawSig === false ? '' : $rawSig);
            if ($sigBin === null || !sodium_crypto_sign_verify_detached($sigBin, $actualManifestSha256, $pubKeyBin)) {
                throw new RuntimeException(
                    'FATAL_BASELINE_TRUST_ANCHOR_MISMATCH: External Ed25519 signature verification failed.'
                );
            }
        }

        // 3. Parse baseline manifest structure
        try {
            $baseline = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new RuntimeException(
                'FATAL_BASELINE_MANIFEST_MALFORMED: Invalid JSON in baseline manifest.'
            );
        }

        $requiredKeys = [
            'schema_version',
            'canonical_serializer_version',
            'production_server_uuid',
            'row_counts',
            'cohort_payment_ids',
            'cryptographic_digests',
        ];
        foreach ($requiredKeys as $k) {
            if (!is_array($baseline) || !array_key_exists($k, $baseline)) {
                throw new RuntimeException(
                    "FATAL_BASELINE_MANIFEST_MALFORMED: Missing required key '{$k}' in baseline manifest."
                );
            }
        }

        if ($baseline['canonical_serializer_version'] !== CanonicalSerializer::VERSION) {
            throw new RuntimeException(
                'FATAL_BASELINE_MANIFEST_MALFORMED: Incompatible canonical_serializer_version.'
            );
        }

        $baseDigests = $baseline['cryptographic_digests'];
        foreach (['cohort_payments_digest', 'benchmark_payments_digest', 'benchmark_invoice_digest'] as $dk) {
            if (!isset($baseDigests[$dk]) || !is_string($baseDigests[$dk]) || !preg_match('/^[0-9a-f]{64}$/', $baseDigests[$dk])) {
                throw new RuntimeException(
                    "FATAL_BASELINE_MANIFEST_MALFORMED: Invalid digest '{$dk}' in baseline manifest."
                );
            }
        }

        // 4. Connect strictly read-only to production and re-verify state
        $cfg = self::loadMandatoryReadOnlyConfig();
        $pdo = self::openReadOnlyConnection($cfg);

        try {
            $postUuid = self::fetchAndValidateServerUuid($pdo);
            if ($postUuid !== strtolower((string) $baseline['production_server_uuid'])) {
                throw new RuntimeException(
                    "FATAL_CRYPTOGRAPHIC_MUTATION_DETECTED: Production server_uuid changed between baseline and post-flight ({$baseline['production_server_uuid']} vs {$postUuid})."
                );
            }

            SchemaContract::verify($pdo, $cfg['database']);
            $postSurvey = self::collectSurveySnapshot($pdo);
        } finally {
            $pdo = null;
        }

        // Exact 60 quarantined ID set equality
        if ($postSurvey['cohort_payment_ids'] !== $baseline['cohort_payment_ids']) {
            throw new RuntimeException(
                'FATAL_CRYPTOGRAPHIC_MUTATION_DETECTED: Quarantined cohort_payment_ids set changed between baseline and post-flight.'
            );
        }

        // Cryptographic Final-State Equality Proof
        $postDigests = $postSurvey['cryptographic_digests'];
        foreach (['cohort_payments_digest', 'benchmark_payments_digest', 'benchmark_invoice_digest'] as $dk) {
            if (!hash_equals((string) $baseDigests[$dk], (string) $postDigests[$dk])) {
                throw new RuntimeException(
                    "FATAL_CRYPTOGRAPHIC_MUTATION_DETECTED: Post-flight digest '{$dk}' diverged from baseline snapshot."
                );
            }
        }

        echo "[STAGE9] Post-flight verification completed successfully (SELECT-only, transaction_read_only=1).\n";
        echo "[STAGE9] Census (346 payments, 84 invoices, 37 migrations, 1900 audits, 60 quarantined cohort IDs) & benchmarks verified.\n";
        echo "[STAGE9] Bit-for-bit cryptographic final-state equality confirmed across all three digests.\n";
    }

    /**
     * @param string|false $raw
     */
    private static function decodeOptionalPublicKey($raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $trimmed = trim($raw);
        if (preg_match('/^[0-9a-f]{64}$/i', $trimmed)) {
            $bin = hex2bin($trimmed);
            return $bin === false ? null : $bin;
        }
        $bin = base64_decode($trimmed, true);
        if ($bin !== false && strlen($bin) === 32) {
            return $bin;
        }
        return null;
    }

    private static function decodeSignature(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (strlen($raw) === 64) {
            return $raw;
        }
        if (preg_match('/^[0-9a-f]{128}$/i', $trimmed)) {
            $bin = hex2bin($trimmed);
            return $bin === false ? null : $bin;
        }
        $bin = base64_decode($trimmed, true);
        if ($bin !== false && strlen($bin) === 64) {
            return $bin;
        }
        return null;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(ReadOnlyVerifier::runCli($argv));
}
