const { spawnSync } = require('child_process');

console.log('================================================================');
console.log('🔬 STEP 2.6C — PHASE 3: VERIFY DATABASE CHANGES');
console.log('================================================================\n');

let passed = 0;
let failed = 0;

function assert(cond, msg) {
    if (cond) {
        console.log(`  ✔ PASS: ${msg}`);
        passed++;
    } else {
        console.error(`  ✖ FAIL: ${msg}`);
        failed++;
    }
}

const phpCode = `
require 'app/Database/Database.php';
$pdo = App\\Database\\Database::getConnection();

// 1. Columns and types
$cols = $pdo->query("DESCRIBE organization_settings")->fetchAll(PDO::FETCH_ASSOC);

// 2. Constraints & Keys
$keys = $pdo->query("SHOW INDEX FROM organization_settings")->fetchAll(PDO::FETCH_ASSOC);
$fks = $pdo->query("
    SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = 'chatbot' 
      AND TABLE_NAME = 'organization_settings' 
      AND REFERENCED_TABLE_NAME IS NOT NULL
")->fetchAll(PDO::FETCH_ASSOC);

$fkActions = $pdo->query("
    SELECT CONSTRAINT_NAME, DELETE_RULE, UPDATE_RULE
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = 'chatbot'
      AND TABLE_NAME = 'organization_settings'
")->fetchAll(PDO::FETCH_ASSOC);

// 3. Seeded rows
$rows = $pdo->query("SELECT * FROM organization_settings ORDER BY organization_id ASC")->fetchAll(PDO::FETCH_ASSOC);

// 4. Parity check on existing tables to ensure zero data modified
$counts = [
    'organizations' => (int)$pdo->query('SELECT COUNT(*) FROM organizations')->fetchColumn(),
    'users' => (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    'organization_members' => (int)$pdo->query('SELECT COUNT(*) FROM organization_members')->fetchColumn(),
    'organization_subscriptions' => (int)$pdo->query('SELECT COUNT(*) FROM organization_subscriptions')->fetchColumn(),
    'organization_invitations' => (int)$pdo->query('SELECT COUNT(*) FROM organization_invitations')->fetchColumn(),
    'plans' => (int)$pdo->query('SELECT COUNT(*) FROM plans')->fetchColumn(),
    'billing_payments' => (int)$pdo->query('SELECT COUNT(*) FROM billing_payments')->fetchColumn(),
    'billing_invoices' => (int)$pdo->query('SELECT COUNT(*) FROM billing_invoices')->fetchColumn(),
    'roles' => (int)$pdo->query('SELECT COUNT(*) FROM roles')->fetchColumn(),
    'permissions' => (int)$pdo->query('SELECT COUNT(*) FROM permissions')->fetchColumn(),
    'bots' => (int)$pdo->query('SELECT COUNT(*) FROM bots')->fetchColumn(),
    'conversations' => (int)$pdo->query('SELECT COUNT(*) FROM conversations')->fetchColumn(),
    'messages' => (int)$pdo->query('SELECT COUNT(*) FROM messages')->fetchColumn(),
    'leads' => (int)$pdo->query('SELECT COUNT(*) FROM leads')->fetchColumn(),
    'contacts' => (int)$pdo->query('SELECT COUNT(*) FROM contacts')->fetchColumn(),
    'webhooks' => (int)$pdo->query('SELECT COUNT(*) FROM webhooks')->fetchColumn(),
    'automation_rules' => (int)$pdo->query('SELECT COUNT(*) FROM automation_rules')->fetchColumn()
];

// 5. Test idempotency of re-running the seed query
// First, update a setting to a custom value to verify it won't be overwritten
$pdo->exec("UPDATE organization_settings SET support_email = 'custom@monkitx.com' WHERE organization_id = 1");

$seedSql = "
INSERT INTO \`organization_settings\` (
    \`organization_id\`, \`support_email\`, \`website\`, \`timezone\`, \`date_format\`, \`notification_preferences\`
)
SELECT o.id, NULL, NULL, 'UTC', 'YYYY-MM-DD', JSON_OBJECT('lead_alerts', true, 'conversation_alerts', true, 'quota_alerts', true)
FROM \`organizations\` o
LEFT JOIN \`organization_settings\` os ON os.organization_id = o.id
WHERE os.id IS NULL;
";
$seedRes = $pdo->exec($seedSql); // Should insert 0 rows

$countAfterSeed = (int)$pdo->query('SELECT COUNT(*) FROM organization_settings')->fetchColumn();
$customValuePreserved = $pdo->query("SELECT support_email FROM organization_settings WHERE organization_id = 1")->fetchColumn();

// Restore back to NULL
$pdo->exec("UPDATE organization_settings SET support_email = NULL WHERE organization_id = 1");

echo json_encode([
    'columns' => $cols,
    'indices' => $keys,
    'foreign_keys' => $fks,
    'fk_actions' => $fkActions,
    'rows' => $rows,
    'counts' => $counts,
    'idempotency' => [
        'rows_inserted_on_re_seed' => $seedRes,
        'count_after_re_seed' => $countAfterSeed,
        'custom_value_preserved' => ($customValuePreserved === 'custom@monkitx.com')
    ]
]);
`;

const res = spawnSync('docker', ['exec', '-i', 'ai-chatbot-php-1', 'php', '-r', phpCode], { encoding: 'utf8' });
if (res.status !== 0) {
    console.error('FAIL: Script failed:', res.stderr || res.stdout);
    process.exit(1);
}

const data = JSON.parse(res.stdout.trim());

// Verify Columns
const colMap = {};
data.columns.forEach(c => { colMap[c.Field] = c.Type; });
assert('id' in colMap && colMap['id'].includes('bigint'), 'Column `id` is BIGINT');
assert('organization_id' in colMap && colMap['organization_id'].includes('bigint'), 'Column `organization_id` is BIGINT');
assert('support_email' in colMap && colMap['support_email'].includes('varchar(255)'), 'Column `support_email` is VARCHAR(255)');
assert('website' in colMap && colMap['website'].includes('varchar(255)'), 'Column `website` is VARCHAR(255)');
assert('timezone' in colMap && colMap['timezone'].includes('varchar(100)'), 'Column `timezone` is VARCHAR(100)');
assert('date_format' in colMap && colMap['date_format'].includes('varchar(50)'), 'Column `date_format` is VARCHAR(50)');
assert('notification_preferences' in colMap && colMap['notification_preferences'].toLowerCase().includes('json'), 'Column `notification_preferences` is JSON');
assert('created_at' in colMap && colMap['created_at'].includes('timestamp'), 'Column `created_at` is TIMESTAMP');
assert('updated_at' in colMap && colMap['updated_at'].includes('timestamp'), 'Column `updated_at` is TIMESTAMP');

// Verify Unique Index on organization_id
const hasUniqueOrg = data.indices.some(idx => idx.Key_name === 'uq_org_settings_organization' && idx.Non_unique === 0);
assert(hasUniqueOrg, 'Unique constraint `uq_org_settings_organization` on `organization_id` exists');

// Verify Foreign Key & Cascade Action
const fk = data.foreign_keys.find(f => f.COLUMN_NAME === 'organization_id');
assert(fk && fk.REFERENCED_TABLE_NAME === 'organizations' && fk.REFERENCED_COLUMN_NAME === 'id', 'Foreign key references `organizations(id)`');

const fkAction = data.fk_actions.find(a => a.CONSTRAINT_NAME === 'fk_org_settings_organization');
assert(fkAction && fkAction.DELETE_RULE === 'CASCADE', 'Foreign key DELETE rule is CASCADE');

// Verify Seeded Rows
assert(data.rows.length === 2, `Exactly 2 settings rows exist (found ${data.rows.length})`);

const org1Row = data.rows.find(r => String(r.organization_id) === '1');
assert(org1Row !== undefined, 'Settings row exists for Organization 1');
assert(org1Row.timezone === 'UTC', 'Org 1 default timezone is UTC');
assert(org1Row.date_format === 'YYYY-MM-DD', 'Org 1 default date_format is YYYY-MM-DD');
const np1 = typeof org1Row.notification_preferences === 'string' ? JSON.parse(org1Row.notification_preferences) : org1Row.notification_preferences;
assert(np1.lead_alerts === true && np1.conversation_alerts === true && np1.quota_alerts === true, 'Org 1 default notification alerts are all true');

const org2Row = data.rows.find(r => String(r.organization_id) === '2');
assert(org2Row !== undefined, 'Settings row exists for Organization 2');
assert(org2Row.timezone === 'UTC', 'Org 2 default timezone is UTC');
assert(org2Row.date_format === 'YYYY-MM-DD', 'Org 2 default date_format is YYYY-MM-DD');
const np2 = typeof org2Row.notification_preferences === 'string' ? JSON.parse(org2Row.notification_preferences) : org2Row.notification_preferences;
assert(np2.lead_alerts === true && np2.conversation_alerts === true && np2.quota_alerts === true, 'Org 2 default notification alerts are all true');

// Verify Pre-Existing Table Counts Unchanged
console.log('\n--- Checking Baseline Table Counts (Parity Check) ---');
const baseline = {
    organizations: 2,
    users: 10,
    organization_members: 5,
    organization_subscriptions: 2,
    organization_invitations: 22,
    plans: 4,
    billing_payments: 12,
    billing_invoices: 3,
    roles: 5,
    permissions: 29,
    bots: 3,
    conversations: 6,
    messages: 103,
    leads: 26,
    contacts: 10,
    webhooks: 3,
    automation_rules: 3
};

for (const [tbl, expectedCount] of Object.entries(baseline)) {
    const actual = data.counts[tbl];
    assert(actual === expectedCount, `Table \`${tbl}\`: ${actual} === ${expectedCount} (Zero modified)`);
}

// Verify Idempotency of Seed Query
console.log('\n--- Checking Seed Statement Idempotency ---');
assert(data.idempotency.rows_inserted_on_re_seed === 0, 'Re-running seed inserted 0 new rows');
assert(data.idempotency.count_after_re_seed === 2, 'Total row count remained exactly 2');
assert(data.idempotency.custom_value_preserved === true, 'Existing custom values were preserved and not overwritten');

console.log('\n================================================================');
console.log(`📊 PHASE 3 VERIFICATION SUMMARY: ${passed} PASSED, ${failed} FAILED`);
console.log('================================================================\n');

if (failed > 0) process.exit(1);
