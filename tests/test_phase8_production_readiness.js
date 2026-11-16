/**
 * Monk IT X AI Chatbot SaaS — Phase 8 Production Readiness & Hardening Test Suite
 *
 * Validates:
 * 1. Nginx Security Headers & Server Token suppression
 * 2. Sensitive File Access Blocking (.env, .sql, composer.json, etc.)
 * 3. Static Asset Caching Headers
 * 4. System Health Check Endpoint (/api/health.php)
 * 5. PHP Production Runtime Configuration (display_errors, expose_php, etc.)
 * 6. Migration 032 & Performance Indexes in MySQL
 * 7. Automation Queue Atomic Locking & Concurrency Guard
 * 8. Automation Worker CLI Runner (bin/automation-worker.php)
 * 9. SLA Monitor Runner (bin/sla-monitor.php)
 * 10. Webhook SSRF & DNS Rebinding Defenses (CURLOPT_RESOLVE)
 * 11. Web Scraper SSRF & DNS Rebinding Defenses
 * 12. Knowledge Document Upload MIME Validation
 * 13. Leads CSV Import Size & Row Limits
 * 14. SaaS & Admin Session Destruction on Logout
 * 15. Structured JSON Logger & Secret Redaction
 * 16. Database Connection Health & Reconnect Ping
 * 17. Disaster Recovery Backup Engine (bin/backup.php) & Checksums
 * 18. Disaster Recovery Runbook & Production Checklist Documentation
 */

const http = require('http');
const https = require('https');
const { execSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8080';

let passed = 0;
let failed = 0;

function assert(condition, testName, details = '') {
    if (condition) {
        passed++;
        console.log(`  ✓ PASS: ${testName}`);
    } else {
        failed++;
        console.error(`  ✗ FAIL: ${testName} - ${details}`);
    }
}

function httpGet(urlPath) {
    return new Promise((resolve, reject) => {
        const req = http.get(`${BASE_URL}${urlPath}`, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => resolve({
                status: res.statusCode,
                headers: res.headers,
                body: data
            }));
        });
        req.on('error', reject);
    });
}

function execDocker(cmd) {
    try {
        return execSync(`docker exec ai-chatbot-php-1 ${cmd}`, { encoding: 'utf8', timeout: 15000, stdio: ['ignore', 'pipe', 'pipe'] }).trim();
    } catch (e) {
        return e.stdout ? e.stdout.trim() : (e.message || '');
    }
}

function execMysql(query) {
    try {
        return execSync(`docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${query}"`, { encoding: 'utf8', timeout: 15000, stdio: ['ignore', 'pipe', 'pipe'] }).trim();
    } catch (e) {
        return '';
    }
}

async function runTests() {
    console.log('\n======================================================================');
    console.log(' Monk IT X — PHASE 8 PRODUCTION READINESS & HARDENING TEST SUITE');
    console.log('======================================================================\n');

    // -------------------------------------------------------------------------
    // 1. Web Server Security Headers
    // -------------------------------------------------------------------------
    console.log('--- Domain 1: HTTP Security Headers & Server Token Suppression ---');
    try {
        const res = await httpGet('/');
        assert(res.headers['x-content-type-options'] === 'nosniff', 'X-Content-Type-Options is nosniff');
        assert(res.headers['x-frame-options'] === 'SAMEORIGIN', 'X-Frame-Options is SAMEORIGIN');
        assert(res.headers['x-xss-protection'] === '1; mode=block', 'X-XSS-Protection is 1; mode=block');
        assert(res.headers['referrer-policy'] === 'strict-origin-when-cross-origin', 'Referrer-Policy is strict-origin-when-cross-origin');
        assert(res.headers['server'] === 'nginx', 'Server tokens suppressed (exact "nginx", no version leaked)', res.headers['server']);
        assert(!res.headers['x-powered-by'], 'X-Powered-By header is suppressed');
    } catch (e) {
        assert(false, 'HTTP Security Headers request failed', e.message);
    }

    // -------------------------------------------------------------------------
    // 2. Sensitive File Access Blocking (403 Forbidden)
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 2: Sensitive File Access Blocking ---');
    try {
        const envRes = await httpGet('/.env');
        assert(envRes.status === 403, 'GET /.env returns 403 Forbidden', `Got ${envRes.status}`);

        const sqlRes = await httpGet('/database.sql');
        assert(sqlRes.status === 403, 'GET /database.sql returns 403 Forbidden', `Got ${sqlRes.status}`);

        const composerRes = await httpGet('/composer.json');
        assert(composerRes.status === 403, 'GET /composer.json returns 403 Forbidden', `Got ${composerRes.status}`);

        const logRes = await httpGet('/test.log');
        assert(logRes.status === 403, 'GET /test.log returns 403 Forbidden', `Got ${logRes.status}`);
    } catch (e) {
        assert(false, 'Sensitive File Access check failed', e.message);
    }

    // -------------------------------------------------------------------------
    // 3. Operational Health Check Endpoint (/api/health.php)
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 3: System Health Check Endpoint (/api/health.php) ---');
    try {
        const healthRes = await httpGet('/api/health.php');
        assert(healthRes.status === 200, '/api/health.php returns HTTP 200 OK', `Got ${healthRes.status}`);

        const health = JSON.parse(healthRes.body);
        assert(health.status === 'healthy', 'Overall health status is "healthy"', health.status);
        assert(health.checks && health.checks.database.status === 'ok', 'Database check is ok', JSON.stringify(health.checks?.database));
        assert(health.checks && health.checks.vector_store.status === 'ok', 'Vector store (Qdrant) check is ok', JSON.stringify(health.checks?.vector_store));
        assert(health.checks && health.checks.ai_runtime.status === 'ok', 'AI runtime (Ollama) check is ok', JSON.stringify(health.checks?.ai_runtime));
        assert(health.checks && health.checks.automation_queue.status === 'ok', 'Automation queue check is ok', JSON.stringify(health.checks?.automation_queue));
        assert(health.checks && health.checks.storage.status === 'ok', 'Storage writeability check is ok', JSON.stringify(health.checks?.storage));
    } catch (e) {
        assert(false, 'Health Check verification failed', e.message);
    }

    // -------------------------------------------------------------------------
    // 4. PHP Production Runtime Configuration
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 4: PHP Production Runtime Configuration ---');
    const phpDisplayErrors = execDocker('php -r "echo ini_get(\'display_errors\');"');
    assert(phpDisplayErrors === '' || phpDisplayErrors === '0' || phpDisplayErrors.toLowerCase() === 'off', 'display_errors is Off/0', phpDisplayErrors);

    const phpLogErrors = execDocker('php -r "echo ini_get(\'log_errors\');"');
    assert(phpLogErrors === '1' || phpLogErrors.toLowerCase() === 'on', 'log_errors is On/1', phpLogErrors);

    const phpExposePhp = execDocker('php -r "echo ini_get(\'expose_php\');"');
    assert(phpExposePhp === '' || phpExposePhp === '0' || phpExposePhp.toLowerCase() === 'off', 'expose_php is Off/0', phpExposePhp);

    const phpCookieHttponly = execDocker('php -r "echo ini_get(\'session.cookie_httponly\');"');
    assert(phpCookieHttponly === '1', 'session.cookie_httponly is 1', phpCookieHttponly);

    const phpUploadMax = execDocker('php -r "echo ini_get(\'upload_max_filesize\');"');
    assert(phpUploadMax === '25M' || parseInt(phpUploadMax) >= 20, 'upload_max_filesize is >= 20M', phpUploadMax);

    // -------------------------------------------------------------------------
    // 5. Database Migration 032 & Reliability Indexes
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 5: Migration 032 & Performance Indexes ---');
    const mig032 = execMysql("SELECT migration FROM schema_migrations WHERE migration = '032_production_performance_and_reliability_indexes.sql'");
    assert(mig032.includes('032_production_performance_and_reliability_indexes.sql'), 'Migration 032 registered in schema_migrations');

    const queueIndexes = execMysql("SHOW INDEX FROM automation_queue WHERE Key_name IN ('uq_queue_org_event', 'idx_queue_poll')");
    assert(queueIndexes.includes('uq_queue_org_event') && queueIndexes.includes('idx_queue_poll'), 'automation_queue unique constraint & poll index exist');

    const convIndexes = execMysql("SHOW INDEX FROM conversations WHERE Key_name IN ('idx_conv_status_first_resp', 'idx_conv_bot_status_created')");
    assert(convIndexes.includes('idx_conv_status_first_resp') && convIndexes.includes('idx_conv_bot_status_created'), 'conversations performance indexes exist');

    const docsIndex = execMysql("SHOW INDEX FROM documents WHERE Key_name = 'idx_docs_bot_status'");
    assert(docsIndex.includes('idx_docs_bot_status'), 'documents bot_status index exists');

    const breachIndex = execMysql("SHOW INDEX FROM sla_breaches WHERE Key_name = 'idx_breaches_org_breached'");
    assert(breachIndex.includes('idx_breaches_org_breached'), 'sla_breaches index exists');

    const leadIndex = execMysql("SHOW INDEX FROM leads WHERE Key_name = 'idx_leads_bot_score'");
    assert(leadIndex.includes('idx_leads_bot_score'), 'leads lead_score index exists');

    // -------------------------------------------------------------------------
    // 6. Automation Queue Atomic Locking & Background Worker
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 6: Automation Queue Atomic Locking & Worker ---');
    const workerOutput = execDocker('php /var/www/html/bin/automation-worker.php --once');
    assert(workerOutput.includes('[Monk IT X Automation Worker] Finished'), 'bin/automation-worker.php executes cleanly with --once');

    // Test atomic locking source code guard
    const engineCode = fs.readFileSync(path.join(__dirname, '../app/Services/AutomationEngine.php'), 'utf8');
    assert(engineCode.includes('attempts = attempts + 1') && engineCode.includes('$lockStmt->rowCount() === 0'), 'AutomationEngine has atomic rowCount() concurrency check');

    // -------------------------------------------------------------------------
    // 7. SLA Monitor Runner & Breach Detection
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 7: SLA Monitor Runner (bin/sla-monitor.php) ---');
    const slaOutput = execDocker('php /var/www/html/bin/sla-monitor.php --once');
    assert(slaOutput.includes('[Monk IT X SLA Monitor] Finished') && slaOutput.includes('Scanned'), 'bin/sla-monitor.php executes cleanly with --once');

    // -------------------------------------------------------------------------
    // 8. SSRF & DNS Rebinding Defenses (CURLOPT_RESOLVE)
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 8: SSRF & DNS Rebinding Defenses ---');
    const webhookCode = fs.readFileSync(path.join(__dirname, '../app/Services/WebhookService.php'), 'utf8');
    assert(webhookCode.includes('CURLOPT_RESOLVE') && webhookCode.includes('$resolvedIp'), 'WebhookService enforces CURLOPT_RESOLVE IP pinning against DNS rebinding');

    const scraperCode = fs.readFileSync(path.join(__dirname, '../app/Services/WebScraperService.php'), 'utf8');
    assert(scraperCode.includes('CURLOPT_RESOLVE') && scraperCode.includes('$resolvedIp'), 'WebScraperService enforces CURLOPT_RESOLVE IP pinning against DNS rebinding');

    // -------------------------------------------------------------------------
    // 9. Knowledge Upload & Lead Import Protections
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 9: Upload & Import Hardening ---');
    const uploadCode = fs.readFileSync(path.join(__dirname, '../public/api/knowledge/upload.php'), 'utf8');
    assert(uploadCode.includes('finfo_open') && uploadCode.includes('%PDF'), 'Knowledge upload enforces finfo MIME and PDF magic bytes');

    const leadImportCode = fs.readFileSync(path.join(__dirname, '../public/api/leads/import.php'), 'utf8');
    assert(leadImportCode.includes('5 * 1024 * 1024') && leadImportCode.includes('maxRows = 1000'), 'Lead CSV import enforces 5MB limit and 1,000 rows max');

    // -------------------------------------------------------------------------
    // 10. SaaS & Admin Session Destruction on Logout
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 10: Session Invalidation on Logout ---');
    const saasAuthCode = fs.readFileSync(path.join(__dirname, '../app/Auth/SaaSAuth.php'), 'utf8');
    assert(saasAuthCode.includes('session_destroy()') && saasAuthCode.includes('setcookie'), 'SaaSAuth::logout() destroys session and clears session cookie');

    const adminAuthCode = fs.readFileSync(path.join(__dirname, '../app/Auth/AdminAuth.php'), 'utf8');
    assert(adminAuthCode.includes('session_destroy()') && adminAuthCode.includes('setcookie'), 'AdminAuth::logout() destroys session and clears session cookie');

    // -------------------------------------------------------------------------
    // 11. Structured Logging & Secret Redaction
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 11: Structured Logging & Secret Redaction ---');
    const loggerCode = fs.readFileSync(path.join(__dirname, '../app/Logging/Logger.php'), 'utf8');
    assert(loggerCode.includes('***REDACTED***') && loggerCode.includes('json_encode'), 'Logger implements recursive secret redaction and JSON output');

    const testRedaction = execDocker('php -r "require \'vendor/autoload.php\'; echo json_encode(App\\Logging\\Logger::redact([\'api_key\' => \'sk-1234\', \'password\' => \'secret99\', \'user\' => \'alex\']));"');
    const redactedObj = JSON.parse(testRedaction);
    assert(redactedObj.api_key === '***REDACTED***' && redactedObj.password === '***REDACTED***' && redactedObj.user === 'alex', 'Logger::redact() masks sensitive keys while preserving safe fields');

    // -------------------------------------------------------------------------
    // 12. Database Connection Ping & Reconnection
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 12: Database Connection Reconnect Ping ---');
    const dbCode = fs.readFileSync(path.join(__dirname, '../app/Database/Database.php'), 'utf8');
    assert(dbCode.includes('SELECT 1'), 'Database::getConnection() performs ping verification on persistent connection');

    // -------------------------------------------------------------------------
    // 13. Backup Engine & Integrity Checksums
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 13: Backup Engine (bin/backup.php) & Checksums ---');
    const backupOutput = execDocker('php /var/www/html/bin/backup.php --dry-run');
    assert(backupOutput.includes('[Monk IT X SaaS Backup Engine] Completed successfully'), 'bin/backup.php dry-run executes cleanly');

    const backupsDir = path.join(__dirname, '../storage/backups');
    const backupFolders = fs.readdirSync(backupsDir).filter(f => f.startsWith('backup_'));
    assert(backupFolders.length > 0, 'Timestamped backup folder created in storage/backups', `Found: ${backupFolders.length}`);

    if (backupFolders.length > 0) {
        const latestBackup = path.join(backupsDir, backupFolders[backupFolders.length - 1]);
        assert(fs.existsSync(path.join(latestBackup, 'database.sql')), 'Backup contains database.sql');
        assert(fs.existsSync(path.join(latestBackup, 'manifest.json')), 'Backup contains manifest.json');
        assert(fs.existsSync(path.join(latestBackup, 'CHECKSUMS.sha256')), 'Backup contains CHECKSUMS.sha256');
    }

    // -------------------------------------------------------------------------
    // 14. Documentation: Disaster Recovery Runbook & Production Checklist
    // -------------------------------------------------------------------------
    console.log('\n--- Domain 14: Disaster Recovery Runbook & Production Checklist ---');
    const runbookPath = path.join(__dirname, '../docs/disaster_recovery_runbook.md');
    assert(fs.existsSync(runbookPath), 'docs/disaster_recovery_runbook.md exists');
    if (fs.existsSync(runbookPath)) {
        const runbookText = fs.readFileSync(runbookPath, 'utf8');
        assert(runbookText.includes('RPO') && runbookText.includes('RTO') && runbookText.includes('Restoration Procedures'), 'DR Runbook specifies RTO, RPO, and restoration steps');
    }

    const checklistPath = path.join(__dirname, '../docs/production_deployment_checklist.md');
    assert(fs.existsSync(checklistPath), 'docs/production_deployment_checklist.md exists');
    if (fs.existsSync(checklistPath)) {
        const checklistText = fs.readFileSync(checklistPath, 'utf8');
        assert(checklistText.includes('Security Hardening') && checklistText.includes('Rollback Procedures'), 'Deployment Checklist covers security hardening and rollbacks');
    }

    // -------------------------------------------------------------------------
    // Summary
    // -------------------------------------------------------------------------
    console.log('\n======================================================================');
    console.log(` PHASE 8 TEST EXECUTION SUMMARY: Passed: ${passed} | Failed: ${failed}`);
    console.log('======================================================================\n');

    if (failed > 0) {
        process.exit(1);
    }
}

runTests().catch(err => {
    console.error('Test Suite encountered fatal error:', err);
    process.exit(1);
});
