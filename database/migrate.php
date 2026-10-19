<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Config\Config;

// CLI check
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "This script can only be run via CLI.\n";
    exit(1);
}

$action = $argv[1] ?? 'migrate';

echo "====================================================\n";
echo "MONK IT X — DATABASE MIGRATION RUNNER\n";
echo "====================================================\n";

try {
    $pdo = Database::getConnection();

    // Ensure schema_migrations tracking table exists
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `migration` VARCHAR(255) NOT NULL UNIQUE,
            `executed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"
    );

    // Fetch applied migrations
    $stmt = $pdo->query("SELECT `migration`, `executed_at` FROM `schema_migrations` ORDER BY `id` ASC");
    $appliedRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $appliedMap = [];
    foreach ($appliedRows as $row) {
        $appliedMap[$row['migration']] = $row['executed_at'];
    }

    // Scan available migrations
    $migrationsDir = __DIR__ . '/migrations';
    $files = glob($migrationsDir . '/*.sql');
    sort($files);

    // Auto-detect existing schema baseline if schema_migrations is brand new
    if (empty($appliedMap)) {
        $tablesStmt = $pdo->query("SHOW TABLES");
        $existingTables = $tablesStmt->fetchAll(PDO::FETCH_COLUMN);

        // If core tables already exist, mark baseline migrations 001-019 as applied
        if (in_array('organizations', $existingTables, true) && in_array('rate_limits', $existingTables, true)) {
            echo "[INFO] Existing database tables detected. Initializing schema_migrations baseline...\n";
            $baselineStmt = $pdo->prepare("INSERT IGNORE INTO `schema_migrations` (`migration`, `executed_at`) VALUES (?, NOW())");
            foreach ($files as $file) {
                $filename = basename($file);
                $baselineStmt->execute([$filename]);
                $appliedMap[$filename] = date('Y-m-d H:i:s');
                echo "  [BASELINE] {$filename} marked as applied\n";
            }
            echo "[INFO] Baseline initialized successfully.\n\n";
        }
    }

    if ($action === 'status') {
        echo "Migration Status:\n";
        echo str_repeat('-', 70) . "\n";
        printf("%-35s | %-10s | %-20s\n", "Migration File", "Status", "Executed At");
        echo str_repeat('-', 70) . "\n";

        foreach ($files as $file) {
            $filename = basename($file);
            $isApplied = isset($appliedMap[$filename]);
            $status = $isApplied ? "APPLIED" : "PENDING";
            $time = $isApplied ? $appliedMap[$filename] : "-";
            printf("%-35s | %-10s | %-20s\n", $filename, $status, $time);
        }
        echo str_repeat('-', 70) . "\n";
        exit(0);
    }

    if ($action === 'migrate') {
        $pending = [];
        foreach ($files as $file) {
            $filename = basename($file);
            if (!isset($appliedMap[$filename])) {
                $pending[] = $file;
            }
        }

        if (empty($pending)) {
            echo "[SUCCESS] No pending migrations. Database is up to date.\n";
            exit(0);
        }

        echo "Found " . count($pending) . " pending migration(s):\n";

        foreach ($pending as $file) {
            $filename = basename($file);
            echo "  [MIGRATING] {$filename} ... ";

            $sql = file_get_contents($file);
            if ($sql === false || trim($sql) === '') {
                echo "SKIPPED (empty file)\n";
                continue;
            }

            // Split into individual SQL queries
            $rawQueries = explode(';', $sql);

            foreach ($rawQueries as $query) {
                // Strip SQL comments and whitespace
                $lines = explode("\n", $query);
                $cleanLines = [];
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '#')) {
                        continue;
                    }
                    $cleanLines[] = $line;
                }
                $cleanQuery = trim(implode("\n", $cleanLines));
                if ($cleanQuery === '') {
                    continue;
                }

                $pdo->exec($cleanQuery);
            }

            $recordStmt = $pdo->prepare("INSERT INTO `schema_migrations` (`migration`, `executed_at`) VALUES (?, NOW())");
            $recordStmt->execute([$filename]);

            echo "DONE\n";
        }

        echo "\n[SUCCESS] All pending migrations executed successfully.\n";
        exit(0);
    }

    echo "[ERROR] Unknown action '{$action}'. Supported: migrate, status\n";
    exit(1);

} catch (Throwable $e) {
    echo "\n[ERROR] Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
