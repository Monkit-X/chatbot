<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Config;
use App\Database\Database;
use App\Services\SystemSettingsService;

$options = getopt('', ['output-dir::', 'retention-days::', 'dry-run']);

$outputBaseDir = isset($options['output-dir']) ? (string)$options['output-dir'] : __DIR__ . '/../storage/backups';
$retentionDays = isset($options['retention-days'])
    ? max(1, (int)$options['retention-days'])
    : max(1, SystemSettingsService::getInteger('data_retention_days', 7));
$dryRun = isset($options['dry-run']);

$timestamp = date('Ymd_His');
$backupDirName = "backup_{$timestamp}";
$targetDir = rtrim($outputBaseDir, '/\\') . DIRECTORY_SEPARATOR . $backupDirName;

echo "[Monk IT X SaaS Backup Engine] Started at " . date('Y-m-d H:i:s') . "\n";
echo "Target directory: {$targetDir}\n";
echo "Retention policy: {$retentionDays} days\n";

if ($dryRun) {
    echo "Mode: DRY RUN (no files will be written or deleted)\n";
}

if (!$dryRun && !is_dir($targetDir)) {
    if (!mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
        fwrite(STDERR, "Error: Failed to create target backup directory: {$targetDir}\n");
        exit(1);
    }
}

$manifest = [
    'backup_id' => $backupDirName,
    'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
    'database' => [],
    'storage' => [],
    'checksums' => []
];

// 1. MySQL Database Backup
$dbDumpFile = $targetDir . DIRECTORY_SEPARATOR . 'database.sql';
$dbHost = Config::get('DB_HOST', 'mysql');
$dbPort = Config::getInt('DB_PORT', 3306);
$dbName = Config::get('DB_DATABASE', 'chatbot');
$dbUser = Config::get('DB_USERNAME', 'chatbot_user');
$dbPass = Config::get('DB_PASSWORD', 'chatbot_password');

echo "[1/3] Dumping MySQL database '{$dbName}'...\n";

if (!$dryRun) {
    // Attempt mysqldump if available in environment
    $dumpCommand = sprintf(
        'mysqldump --host=%s --port=%d --user=%s --password=%s --single-transaction --quick --routines --triggers %s > %s 2>/dev/null',
        escapeshellarg($dbHost),
        $dbPort,
        escapeshellarg($dbUser),
        escapeshellarg($dbPass),
        escapeshellarg($dbName),
        escapeshellarg($dbDumpFile)
    );

    $execOutput = [];
    $exitCode = 1;
    @exec($dumpCommand, $execOutput, $exitCode);

    // If mysqldump CLI is not installed in the current container, fall back to native PHP PDO table dump
    if ($exitCode !== 0 || !file_exists($dbDumpFile) || filesize($dbDumpFile) === 0) {
        echo "  Notice: mysqldump CLI unavailable or returned code {$exitCode}. Falling back to PHP PDO SQL dumper...\n";
        $pdo = Database::getConnection();

        $dumpHandle = fopen($dbDumpFile, 'w');
        fwrite($dumpHandle, "-- Monk IT X Database Dump\n-- Generated: " . date('Y-m-d H:i:s') . "\n\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        $tablesStmt = $pdo->query('SHOW TABLES');
        $tables = $tablesStmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($tables as $table) {
            $createStmt = $pdo->query("SHOW CREATE TABLE `{$table}`");
            $createRow = $createStmt->fetch(PDO::FETCH_NUM);
            fwrite($dumpHandle, "DROP TABLE IF EXISTS `{$table}`;\n" . $createRow[1] . ";\n\n");

            $rowsStmt = $pdo->query("SELECT * FROM `{$table}`");
            while ($row = $rowsStmt->fetch(PDO::FETCH_ASSOC)) {
                $cols = array_map(fn($c) => "`{$c}`", array_keys($row));
                $vals = array_map(function ($v) use ($pdo) {
                    if ($v === null) return 'NULL';
                    return $pdo->quote((string)$v);
                }, array_values($row));
                fwrite($dumpHandle, "INSERT INTO `{$table}` (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ");\n");
            }
            fwrite($dumpHandle, "\n");
        }
        fwrite($dumpHandle, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($dumpHandle);
    }

    $dbSize = filesize($dbDumpFile) ?: 0;
    $dbHash = hash_file('sha256', $dbDumpFile) ?: '';
    $manifest['database'] = [
        'file' => 'database.sql',
        'size_bytes' => $dbSize,
        'sha256' => $dbHash
    ];
    $manifest['checksums']['database.sql'] = $dbHash;
    echo "  MySQL backup complete: " . number_format($dbSize / 1024, 2) . " KB (SHA-256: " . substr($dbHash, 0, 12) . "...)\n";
} else {
    echo "  [DRY-RUN] Skipped MySQL dump.\n";
}

// 2. Storage Documents Backup
echo "[2/3] Archiving storage documents...\n";
$sourceStorageDir = __DIR__ . '/../storage/documents';
$storageArchiveFile = $targetDir . DIRECTORY_SEPARATOR . 'storage_documents.zip';

if (!$dryRun) {
    if (is_dir($sourceStorageDir) && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($storageArchiveFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($sourceStorageDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );

            $fileCount = 0;
            foreach ($files as $name => $file) {
                if (!$file->isDir()) {
                    $filePath = $file->getRealPath();
                    $relativePath = substr($filePath, strlen(realpath($sourceStorageDir)) + 1);
                    $zip->addFile($filePath, $relativePath);
                    $fileCount++;
                }
            }
            $zip->close();
            $zipSize = file_exists($storageArchiveFile) ? filesize($storageArchiveFile) : 0;
            $zipHash = file_exists($storageArchiveFile) ? hash_file('sha256', $storageArchiveFile) : '';

            $manifest['storage'] = [
                'file' => 'storage_documents.zip',
                'files_count' => $fileCount,
                'size_bytes' => $zipSize,
                'sha256' => $zipHash
            ];
            $manifest['checksums']['storage_documents.zip'] = $zipHash;
            echo "  Storage archive complete: {$fileCount} files, " . number_format($zipSize / 1024, 2) . " KB\n";
        }
    } else {
        echo "  Notice: Storage documents directory empty or ZipArchive unavailable. Skipped zip.\n";
    }
} else {
    echo "  [DRY-RUN] Skipped storage archiving.\n";
}

// 3. Generate SHA-256 Checksum file & Manifest
if (!$dryRun) {
    $checksumContent = "";
    foreach ($manifest['checksums'] as $filename => $hash) {
        $checksumContent .= "{$hash}  {$filename}\n";
    }
    file_put_contents($targetDir . DIRECTORY_SEPARATOR . 'CHECKSUMS.sha256', $checksumContent);
    file_put_contents($targetDir . DIRECTORY_SEPARATOR . 'manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    echo "[3/3] Manifest & CHECKSUMS.sha256 written successfully.\n";
}

// 4. Retention Policy Pruning
echo "[Pruning] Checking for backups older than {$retentionDays} days...\n";
if (is_dir($outputBaseDir)) {
    $cutoff = time() - ($retentionDays * 86400);
    $dirs = scandir($outputBaseDir);
    $prunedCount = 0;

    foreach ($dirs as $dir) {
        if ($dir === '.' || $dir === '..' || !str_starts_with($dir, 'backup_')) {
            continue;
        }

        $fullPath = $outputBaseDir . DIRECTORY_SEPARATOR . $dir;
        if (is_dir($fullPath)) {
            $mtime = filemtime($fullPath);
            if ($mtime < $cutoff) {
                echo "  Pruning expired backup: {$dir}\n";
                if (!$dryRun) {
                    $iterator = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($fullPath, RecursiveDirectoryIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($iterator as $item) {
                        $item->isDir() ? rmdir($item->getRealPath()) : unlink($item->getRealPath());
                    }
                    rmdir($fullPath);
                }
                $prunedCount++;
            }
        }
    }
    echo "  Pruned {$prunedCount} old backup(s).\n";
}

echo "[Monk IT X SaaS Backup Engine] Completed successfully at " . date('Y-m-d H:i:s') . "\n";
exit(0);
