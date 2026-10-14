const fs = require('fs');
const { spawnSync } = require('child_process');

console.log('================================================================');
console.log('🔍 STEP 2.6C — PHASE 1: FINAL PREFLIGHT CHECKS');
console.log('================================================================\n');

// 1. Confirm verified backup file exists and is non-empty
const backupPath = 'D:\\projects\\ai-chatbot\\chatbot-backup-pre-migration-016.sql';
const backupExists = fs.existsSync(backupPath);
const backupStats = backupExists ? fs.statSync(backupPath) : null;
console.log(`1. Verified Backup File:`);
console.log(`   - Exists: ${backupExists}`);
console.log(`   - Size: ${backupStats ? backupStats.size.toLocaleString() + ' bytes' : 'N/A'}`);
console.log(`   - Modified: ${backupStats ? backupStats.mtime.toISOString() : 'N/A'}`);

if (!backupExists || !backupStats || backupStats.size < 10000) {
    console.error('FAIL: Backup file is missing or invalid!');
    process.exit(1);
}

// 2. MySQL container check
const psRes = spawnSync('docker', ['ps', '--filter', 'name=ai-chatbot-mysql-1', '--format', '{{.Status}}'], { encoding: 'utf8' });
const containerStatus = psRes.stdout.trim();
console.log(`2. MySQL Container Health: ${containerStatus}`);
if (!containerStatus.startsWith('Up')) {
    console.error('FAIL: MySQL container is not running healthy!');
    process.exit(1);
}

// 3. Connect via PHP application's Database::getConnection()
const phpCode = `
require 'app/Database/Database.php';
$pdo = App\\Database\\Database::getConnection();
$db = $pdo->query('SELECT DATABASE()')->fetchColumn();
$tbl = (bool)$pdo->query("SHOW TABLES LIKE 'organization_settings'")->fetchColumn();
$orgs = $pdo->query('SELECT id, name FROM organizations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
echo json_encode([
    'database' => $db,
    'organization_settings_exists' => $tbl,
    'organizations' => $orgs
]);
`;

const phpRes = spawnSync('docker', ['exec', '-i', 'ai-chatbot-php-1', 'php', '-r', phpCode], { encoding: 'utf8' });
if (phpRes.status !== 0) {
    console.error('FAIL: PHP database query failed:', phpRes.stderr || phpRes.stdout);
    process.exit(1);
}

const dbInfo = JSON.parse(phpRes.stdout.trim());
console.log(`3. Database Name via App Connection: ${dbInfo.database}`);
if (dbInfo.database !== 'chatbot') {
    console.error('FAIL: Database is not chatbot!');
    process.exit(1);
}

console.log(`4. \`organization_settings\` Table Exists Prior to Migration: ${dbInfo.organization_settings_exists}`);
if (dbInfo.organization_settings_exists) {
    console.error('FAIL: organization_settings already exists!');
    process.exit(1);
}

console.log(`5. Existing Organizations in Database:`, dbInfo.organizations);
if (!dbInfo.organizations || dbInfo.organizations.length !== 2) {
    console.error('FAIL: Expected exactly 2 organizations!');
    process.exit(1);
}

// 6. Re-read migration file
const migrationPath = 'D:\\projects\\ai-chatbot\\database\\migrations\\016_settings_module.sql';
const migrationContent = fs.readFileSync(migrationPath, 'utf8');

const dangerousKeywords = ['DROP DATABASE', 'DROP TABLE', 'TRUNCATE', 'DELETE FROM', 'ALTER TABLE `users`', 'ALTER TABLE `organizations` DROP'];
for (const kw of dangerousKeywords) {
    if (migrationContent.toUpperCase().includes(kw)) {
        console.error(`FAIL: Migration file contains dangerous keyword: ${kw}`);
        process.exit(1);
    }
}

console.log('\n✔ ALL PREFLIGHT CHECKS PASSED PERFECTLY!');
