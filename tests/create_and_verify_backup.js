/**
 * STEP 2.6B — CREATE AND VERIFY DATABASE BACKUP
 * Safely generates and verifies a complete logical backup of the active `chatbot` database.
 */

const { spawnSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const CONTAINER_NAME = 'ai-chatbot-mysql-1';
const TARGET_DB = 'chatbot';
const DISPOSABLE_DB = 'chatbot_backup_verify_disposable';
const HOST_BACKUP_PATH = path.join(__dirname, '..', 'chatbot-backup-pre-migration-016.sql');
const CONTAINER_BACKUP_PATH = '/tmp/chatbot-backup-pre-migration-016.sql';

console.log('================================================================');
console.log('🔒 STEP 2.6B: CREATE AND VERIFY DATABASE BACKUP');
console.log('================================================================\n');

let passed = 0;
let failed = 0;

function assert(condition, message) {
    if (condition) {
        console.log(`  ✔ PASS: ${message}`);
        passed++;
    } else {
        console.error(`  ✖ FAIL: ${message}`);
        failed++;
        throw new Error(`Assertion failed: ${message}`);
    }
}

function runDocker(args, options = {}) {
    const res = spawnSync('docker', args, {
        encoding: 'utf8',
        ...options
    });
    return res;
}

function runInContainer(scriptContent) {
    // Pipe script via stdin to container sh to avoid all quoting and CLI credential leaks
    const res = spawnSync('docker', ['exec', '-i', CONTAINER_NAME, 'sh'], {
        input: scriptContent,
        encoding: 'utf8'
    });
    if (res.status !== 0) {
        throw new Error(`Container command failed (exit ${res.status}):\n${res.stderr || res.stdout}`);
    }
    return (res.stdout || '').trim();
}

async function run() {
    try {
        // --- PHASE 1: PREFLIGHT & BACKUP CREATION ---
        console.log('--- Phase 1: Preflight & Safe Backup Generation ---');

        // 1. Confirm MySQL container is running
        const psRes = runDocker(['ps', '--filter', `name=${CONTAINER_NAME}`, '--format', '{{.Names}}']);
        const psCheck = psRes.stdout.trim();
        assert(psCheck === CONTAINER_NAME, `MySQL container "${CONTAINER_NAME}" is running`);

        // 2. Confirm target database inside container
        const dbCheck = runInContainer('echo "$MYSQL_DATABASE"');
        assert(dbCheck === TARGET_DB, `Target database is confirmed to be "${TARGET_DB}"`);

        // 3. Generate logical backup using mysqldump inside the container
        console.log('\n  ... Executing mysqldump inside container using container environment variables ...');
        const dumpScript = [
            'set -e',
            `mysqldump --single-transaction --quick -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" > "${CONTAINER_BACKUP_PATH}"`,
            'echo "DUMP_SUCCESS"'
        ].join('\n');

        const dumpOutput = runInContainer(dumpScript);
        assert(dumpOutput.includes('DUMP_SUCCESS'), `mysqldump executed successfully without error`);

        // Check container dump file size
        const containerFileSizeStr = runInContainer(`stat -c%s "${CONTAINER_BACKUP_PATH}"`);
        const containerFileSize = parseInt(containerFileSizeStr, 10);
        assert(!isNaN(containerFileSize) && containerFileSize > 10000, `Container backup file exists and has valid size: ${containerFileSize.toLocaleString()} bytes`);

        // 4. Copy completed backup from container to host destination
        console.log(`  ... Copying backup to host: ${HOST_BACKUP_PATH} ...`);
        const cpRes = runDocker(['cp', `${CONTAINER_NAME}:${CONTAINER_BACKUP_PATH}`, HOST_BACKUP_PATH]);
        assert(cpRes.status === 0, `docker cp completed successfully with exit code 0`);

        // --- PHASE 2: VERIFICATION OF HOST BACKUP ---
        console.log('\n--- Phase 2: Backup Verification & Inspection ---');

        // 1. File existence and size check on host
        assert(fs.existsSync(HOST_BACKUP_PATH), `Host destination file exists at ${HOST_BACKUP_PATH}`);
        const hostStats = fs.statSync(HOST_BACKUP_PATH);
        assert(hostStats.size === containerFileSize, `Host file size matches container dump exactly: ${hostStats.size.toLocaleString()} bytes`);

        // Read file contents for semantic verification
        const dumpContent = fs.readFileSync(HOST_BACKUP_PATH, 'utf8');

        // 2. Verify completion marker at the end of the dump
        const hasCompletionMarker = dumpContent.includes('-- Dump completed on ');
        assert(hasCompletionMarker, 'Dump contains successful-completion marker ("-- Dump completed on ...")');

        // Extract the completion marker timestamp
        const markerMatch = dumpContent.match(/-- Dump completed on (.+)/);
        const dumpCompletionTimestamp = markerMatch ? markerMatch[1].trim() : 'Unknown';
        console.log(`      Dump completion timestamp: ${dumpCompletionTimestamp}`);

        // 3. Verify presence of current SaaS tables schema (NOT just old pre-SaaS schema)
        const expectedTables = [
            'organizations',
            'organization_members',
            'organization_subscriptions',
            'organization_invitations',
            'plans',
            'billing_payments',
            'billing_invoices',
            'roles',
            'permissions',
            'role_permissions',
            'contacts',
            'webhooks',
            'automation_rules',
            'automation_executions',
            'bots',
            'conversations',
            'messages',
            'leads',
            'users',
            'audit_logs'
        ];

        for (const tbl of expectedTables) {
            const tableCreatePresent = dumpContent.includes(`CREATE TABLE \`${tbl}\``);
            assert(tableCreatePresent, `Schema contains table: \`${tbl}\``);
        }

        // 4. Verify presence of data insert statements for active tables
        const tablesWithData = [
            'organizations',
            'users',
            'organization_members',
            'organization_subscriptions',
            'plans',
            'roles',
            'permissions',
            'bots'
        ];

        for (const tbl of tablesWithData) {
            const insertPresent = dumpContent.includes(`INSERT INTO \`${tbl}\``);
            assert(insertPresent, `Data rows present for active table: \`${tbl}\``);
        }

        // --- PHASE 3: RESTORATION TEST IN DISPOSABLE DATABASE ---
        console.log('\n--- Phase 3: Disposable Database Restoration & Parity Test ---');

        // Ensure disposable database is clean
        console.log(`  ... Creating disposable database "${DISPOSABLE_DB}" inside MySQL ...`);
        runInContainer(`mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "DROP DATABASE IF EXISTS ${DISPOSABLE_DB}; CREATE DATABASE ${DISPOSABLE_DB};"`);

        // Restore the backup file into the disposable database
        console.log(`  ... Restoring backup into "${DISPOSABLE_DB}" (testing full SQL parseability) ...`);
        runInContainer(`mysql -uroot -p"$MYSQL_ROOT_PASSWORD" ${DISPOSABLE_DB} < "${CONTAINER_BACKUP_PATH}"`);
        assert(true, `Restoration into disposable database succeeded without error`);

        // Compare record counts between active "chatbot" and "chatbot_backup_verify_disposable"
        console.log('\n  ... Comparing row counts across key tables between active DB and restored backup ...');
        const tablesToVerify = [
            'organizations',
            'users',
            'organization_members',
            'organization_subscriptions',
            'organization_invitations',
            'plans',
            'billing_payments',
            'billing_invoices',
            'roles',
            'permissions',
            'role_permissions',
            'bots',
            'conversations',
            'messages',
            'leads',
            'contacts',
            'webhooks',
            'automation_rules',
            'audit_logs'
        ];

        const parityReport = [];

        for (const tbl of tablesToVerify) {
            const countActiveStr = runInContainer(`mysql -N -uroot -p"$MYSQL_ROOT_PASSWORD" ${TARGET_DB} -e "SELECT COUNT(*) FROM \\\`${tbl}\\\`;"`);
            const countRestoredStr = runInContainer(`mysql -N -uroot -p"$MYSQL_ROOT_PASSWORD" ${DISPOSABLE_DB} -e "SELECT COUNT(*) FROM \\\`${tbl}\\\`;"`);

            const countActive = parseInt(countActiveStr, 10);
            const countRestored = parseInt(countRestoredStr, 10);

            assert(countActive === countRestored, `Table \`${tbl}\`: active (${countActive}) === restored (${countRestored})`);
            parityReport.push({ table: tbl, active: countActive, restored: countRestored, match: true });
        }

        // Clean up disposable database
        console.log(`\n  ... Dropping disposable database "${DISPOSABLE_DB}" ...`);
        runInContainer(`mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "DROP DATABASE ${DISPOSABLE_DB};"`);
        console.log('  ✔ Cleaned up disposable database.');

        // Clean up temporary container dump file
        runInContainer(`rm -f "${CONTAINER_BACKUP_PATH}"`);
        console.log('  ✔ Cleaned up temporary dump file inside container.');

        // Final verification summary
        console.log('\n================================================================');
        console.log('🎉 BACKUP & VERIFICATION COMPLETED SUCCESSFULLY');
        console.log('================================================================');
        console.log(`Backup File:       ${HOST_BACKUP_PATH}`);
        console.log(`File Size:         ${hostStats.size.toLocaleString()} bytes (${(hostStats.size / 1024).toFixed(2)} KB)`);
        console.log(`Created At:        ${hostStats.mtime.toISOString()} (${dumpCompletionTimestamp})`);
        console.log(`Checks Passed:     ${passed} passed, ${failed} failed`);
        console.log(`Restore Verified:  YES (disposable database parity confirmed 100%)`);
        console.log('================================================================\n');

    } catch (err) {
        console.error('\n❌ BACKUP CREATION OR VERIFICATION FAILED:', err.message);
        process.exit(1);
    }
}

run();
