<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;

try {
    $pdo = Database::getConnection();

    // 1. Current Database & MySQL Version
    $dbName = $pdo->query('SELECT DATABASE()')->fetchColumn();
    $version = $pdo->query('SELECT VERSION()')->fetchColumn();

    // 2. Organizations Schema
    $orgColsStmt = $pdo->query('DESCRIBE organizations');
    $orgCols = $orgColsStmt->fetchAll(PDO::FETCH_ASSOC);

    // 3. Check for organization_settings table
    $orgSettingsTableStmt = $pdo->query("SHOW TABLES LIKE 'organization_settings'");
    $orgSettingsTableExists = (bool) $orgSettingsTableStmt->fetchColumn();

    // 4. Migration tracking tables
    $migrationTablesStmt = $pdo->query("SHOW TABLES LIKE '%migration%'");
    $migrationTables = $migrationTablesStmt->fetchAll(PDO::FETCH_COLUMN);

    // 5. Existing Organizations
    $orgsStmt = $pdo->query('SELECT id, name, slug, created_at FROM organizations ORDER BY id ASC');
    $orgs = $orgsStmt->fetchAll(PDO::FETCH_ASSOC);

    // 6. Counts across existing core tables to establish baseline
    $counts = [
        'organizations' => (int) $pdo->query('SELECT COUNT(*) FROM organizations')->fetchColumn(),
        'users' => (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
        'organization_members' => (int) $pdo->query('SELECT COUNT(*) FROM organization_members')->fetchColumn(),
        'organization_subscriptions' => (int) $pdo->query('SELECT COUNT(*) FROM organization_subscriptions')->fetchColumn(),
        'webhooks' => (int) $pdo->query('SELECT COUNT(*) FROM webhooks')->fetchColumn(),
        'ai_agents' => (int) $pdo->query('SELECT COUNT(*) FROM bots')->fetchColumn(),
    ];

    $preflight = [
        'database_name' => $dbName,
        'mysql_version' => $version,
        'organizations_columns' => array_map(function ($col) {
            return [
                'Field' => $col['Field'],
                'Type' => $col['Type'],
                'Null' => $col['Null'],
                'Key' => $col['Key'],
                'Extra' => $col['Extra']
            ];
        }, $orgCols),
        'organization_settings_table_exists' => $orgSettingsTableExists,
        'migration_tracking_tables' => $migrationTables,
        'existing_organizations' => $orgs,
        'baseline_table_counts' => $counts
    ];

    echo json_encode($preflight, JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    echo json_encode([
        'error' => $e->getMessage()
    ], JSON_PRETTY_PRINT);
    exit(1);
}
