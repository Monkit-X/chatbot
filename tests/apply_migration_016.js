const { spawnSync } = require('child_process');
const fs = require('fs');

console.log('================================================================');
console.log('🚀 STEP 2.6C — PHASE 2: APPLY MIGRATION 016');
console.log('================================================================\n');

const migrationPath = 'D:\\projects\\ai-chatbot\\database\\migrations\\016_settings_module.sql';
if (!fs.existsSync(migrationPath)) {
    console.error('FAIL: Migration file not found!');
    process.exit(1);
}

const migrationSql = fs.readFileSync(migrationPath, 'utf8');

console.log('Applying migration 016 to active database "chatbot" ...');

// Pipe migration SQL directly to MySQL inside container
const applyRes = spawnSync('docker', ['exec', '-i', 'ai-chatbot-mysql-1', 'sh', '-c', 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'], {
    input: migrationSql,
    encoding: 'utf8'
});

if (applyRes.status !== 0) {
    console.error('❌ MIGRATION EXECUTION FAILED:');
    console.error(applyRes.stderr || applyRes.stdout);
    process.exit(1);
}

console.log('✔ MySQL execution returned exit code 0.');

// Verify using app connection
const verifyCode = `
require 'app/Database/Database.php';
$pdo = App\\Database\\Database::getConnection();
$exists = (bool)$pdo->query("SHOW TABLES LIKE 'organization_settings'")->fetchColumn();
$count = $pdo->query('SELECT COUNT(*) FROM organization_settings')->fetchColumn();
echo json_encode(['table_exists' => $exists, 'row_count' => (int)$count]);
`;

const verifyRes = spawnSync('docker', ['exec', '-i', 'ai-chatbot-php-1', 'php', '-r', verifyCode], { encoding: 'utf8' });
if (verifyRes.status !== 0) {
    console.error('FAIL: Verification query failed:', verifyRes.stderr);
    process.exit(1);
}

const result = JSON.parse(verifyRes.stdout.trim());
console.log('Verification Result:', result);

if (!result.table_exists) {
    console.error('FAIL: organization_settings does not exist after migration!');
    process.exit(1);
}

if (result.row_count !== 2) {
    console.error(`FAIL: Expected 2 seeded rows, got ${result.row_count}!`);
    process.exit(1);
}

console.log('\n🎉 MIGRATION 016 APPLIED AND SEEDED SUCCESSFULLY!');
