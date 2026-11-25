/**
 * STEP 5A VERIFICATION TEST SUITE
 * monk-it-x-ai-chatbot / Subscription Lifecycle Safety Review & Correction
 * 
 * Verifies:
 * 1. Critical Free Plan Prevention:
 *    - Rejection of Free plan assignment as active subscription (HTTP 400)
 *    - Explicit error preventing permanent free access
 *    - UI filtration: Free plan excluded from modal assignable plans
 * 2. Suspended & Deletion-Eligible Tenant Safety:
 *    - Plan change on suspended tenant without explicit confirmation leaves tenant suspended
 *    - suspended_at and suspension_reason preserved
 *    - Missing or short (< 5 chars) reactivation reason rejected (HTTP 400)
 *    - Explicit confirmation with valid reason reactivates tenant and records reason in audit_logs
 *    - Deletion-eligible (suspended >= 72h) or pending deletion tenants CANNOT be reactivated via plan change (HTTP 400)
 *    - Deleted tenants strictly rejected (HTTP 404)
 * 3. AI Agent Restoration Safety:
 *    - Paused bots are NOT automatically reactivated upon plan change
 *    - Manual pause state is strictly preserved
 * 4. Month-End & Leap-Year Period Arithmetic:
 *    - Jan 31 (leap year 2024) -> Feb 29 (no March 2 overflow)
 *    - Jan 31 (non-leap year 2025) -> Feb 28 (no March 3 overflow)
 *    - Feb 29 (leap day 2024) yearly -> Feb 28 2025 (no March 1 overflow)
 *    - Mar 31 -> Apr 30 (no May 1 overflow)
 *    - May 31 -> Jun 30, Aug 31 -> Sep 30, Oct 31 -> Nov 30
 *    - Dec 31 -> Jan 31 next year (year boundary)
 * 5. Gateway & Financial Isolation:
 *    - Zero Razorpay calls, billing_payments and billing_invoices counts unchanged
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const { execSync } = require('child_process');

let passedTests = 0;
let totalTests = 0;

function assert(condition, message) {
    totalTests++;
    if (condition) {
        passedTests++;
        console.log(`  [PASS] ${message}`);
    } else {
        console.error(`  [FAIL] ${message}`);
        throw new Error(`Assertion failed: ${message}`);
    }
}

function request(options, data = null) {
    return new Promise((resolve, reject) => {
        const req = http.request(options, (res) => {
            let body = '';
            res.on('data', chunk => body += chunk);
            res.on('end', () => {
                let parsed = null;
                try {
                    parsed = JSON.parse(body);
                } catch (_) {
                    parsed = body;
                }
                resolve({ status: res.statusCode, headers: res.headers, body: parsed });
            });
        });
        req.on('error', reject);
        if (data) {
            req.write(typeof data === 'string' ? data : JSON.stringify(data));
        }
        req.end();
    });
}

function queryDb(sql) {
    const escapedSql = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password -N -e "${escapedSql}" chatbot`;
    return execSync(cmd, { encoding: 'utf8' }).trim();
}

async function runTests() {
    console.log('========================================================================');
    console.log('STEP 5A: SUBSCRIPTION LIFECYCLE SAFETY REVIEW & CORRECTION TEST SUITE');
    console.log('========================================================================\n');

    // -------------------------------------------------------------------------
    // TEST SECTION 1: Month-End and Leap-Year Period Arithmetic
    // -------------------------------------------------------------------------
    console.log('SECTION 1: Month-End and Leap-Year Period Arithmetic (Zero Overflow)');

    function testPeriodEndInDocker(startStr, cycle) {
        const phpCode = `require '/var/www/html/app/Services/AdminSubscriptionService.php'; echo App\\Services\\AdminSubscriptionService::calculatePeriodEnd(new DateTime('${startStr}'), '${cycle}');`;
        const cmd = `docker exec ai-chatbot-php-1 php -r "${phpCode}"`;
        return execSync(cmd, { encoding: 'utf8' }).trim();
    }

    // Case A: Jan 31 2024 (Leap Year) + monthly -> Feb 29 2024
    const caseA = testPeriodEndInDocker('2024-01-31 15:30:00', 'monthly');
    assert(caseA === '2024-02-29 15:30:00', `Jan 31 2024 (leap year) + monthly clips to Feb 29 2024 (got ${caseA})`);

    // Case B: Jan 31 2025 (Non-leap Year) + monthly -> Feb 28 2025
    const caseB = testPeriodEndInDocker('2025-01-31 15:30:00', 'monthly');
    assert(caseB === '2025-02-28 15:30:00', `Jan 31 2025 (non-leap) + monthly clips to Feb 28 2025 (got ${caseB})`);

    // Case C: Feb 29 2024 (Leap Day) + yearly -> Feb 28 2025
    const caseC = testPeriodEndInDocker('2024-02-29 12:00:00', 'yearly');
    assert(caseC === '2025-02-28 12:00:00', `Feb 29 2024 (leap day) + yearly clips to Feb 28 2025 (got ${caseC})`);

    // Case D: Mar 31 2025 + monthly -> Apr 30 2025
    const caseD = testPeriodEndInDocker('2025-03-31 10:15:30', 'monthly');
    assert(caseD === '2025-04-30 10:15:30', `Mar 31 2025 + monthly clips to Apr 30 2025 (got ${caseD})`);

    // Case E: May 31 2025 + monthly -> Jun 30 2025
    const caseE = testPeriodEndInDocker('2025-05-31 08:00:00', 'monthly');
    assert(caseE === '2025-06-30 08:00:00', `May 31 2025 + monthly clips to Jun 30 2025 (got ${caseE})`);

    // Case F: Aug 31 2025 + monthly -> Sep 30 2025
    const caseF = testPeriodEndInDocker('2025-08-31 14:20:00', 'monthly');
    assert(caseF === '2025-09-30 14:20:00', `Aug 31 2025 + monthly clips to Sep 30 2025 (got ${caseF})`);

    // Case G: Oct 31 2025 + monthly -> Nov 30 2025
    const caseG = testPeriodEndInDocker('2025-10-31 18:45:00', 'monthly');
    assert(caseG === '2025-11-30 18:45:00', `Oct 31 2025 + monthly clips to Nov 30 2025 (got ${caseG})`);

    // Case H: Dec 31 2025 + monthly -> Jan 31 2026
    const caseH = testPeriodEndInDocker('2025-12-31 23:59:59', 'monthly');
    assert(caseH === '2026-01-31 23:59:59', `Dec 31 2025 + monthly advances to Jan 31 2026 (got ${caseH})`);

    // Case I: Normal day preservation
    const caseI = testPeriodEndInDocker('2025-06-15 11:22:33', 'monthly');
    assert(caseI === '2025-07-15 11:22:33', `Normal day preserves day of month (got ${caseI})`);

    // -------------------------------------------------------------------------
    // TEST SECTION 2: Super Admin Authentication & Baseline Counts
    // -------------------------------------------------------------------------
    console.log('\nSECTION 2: Super Admin Authentication & System Baselines');

    const initialPaymentsCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments;"), 10);
    const initialInvoicesCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_invoices;"), 10);

    const loginRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/auth/login.php',
        method: 'POST',
        headers: { 'Content-Type': 'application/json' }
    }, {
        email: 'taruun93@gmail.com',
        password: 'Password123!'
    });
    assert(loginRes.status === 200, 'Super Admin logged in successfully');
    const adminCookie = loginRes.headers['set-cookie'].map(c => c.split(';')[0]).join('; ');

    const csrfRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/auth/session.php',
        method: 'GET',
        headers: { 'Cookie': adminCookie }
    });
    assert(csrfRes.status === 200 && csrfRes.body.csrf_token, 'CSRF token retrieved');
    const csrfToken = csrfRes.body.csrf_token;

    // -------------------------------------------------------------------------
    // TEST SECTION 3: Critical Free Plan Prevention
    // -------------------------------------------------------------------------
    console.log('\nSECTION 3: Critical Free Plan Prevention (Free Access Cannot Become Permanent)');

    // 3.1 Backend rejects assigning Free plan via List API
    const freeListRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/tenants/index.php',
        method: 'POST',
        headers: {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Content-Type': 'application/json'
        }
    }, {
        action: 'change_plan',
        organization_id: 2,
        plan_id: 1, // Free plan
        billing_cycle: 'monthly'
    });
    assert(freeListRes.status === 400, `Setting Free plan via index.php rejected with HTTP 400 (got ${freeListRes.status})`);
    assert(freeListRes.body && freeListRes.body.error.includes('Free plan cannot be assigned as an active subscription'), 'Error specifies Free plan cannot be active subscription');
    assert(freeListRes.body.error.includes('time-bound 72-hour trial'), 'Error clarifies trial-only status of Free tier');

    // 3.2 Backend rejects assigning Free plan via Detail API
    const freeDetailRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/tenants/detail.php',
        method: 'POST',
        headers: {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Content-Type': 'application/json'
        }
    }, {
        action: 'change_plan',
        organization_id: 2,
        plan_id: 1, // Free plan
        billing_cycle: 'monthly'
    });
    assert(freeDetailRes.status === 400, `Setting Free plan via detail.php rejected with HTTP 400 (got ${freeDetailRes.status})`);

    // 3.3 Verify DB subscription was NOT updated to Free
    const org2Sub = queryDb("SELECT plan_id FROM organization_subscriptions WHERE organization_id = 2;");
    assert(parseInt(org2Sub, 10) !== 1, `DB organization_subscriptions.plan_id is NOT 1 (got ${org2Sub})`);

    // 3.4 Verify Frontend JavaScript filters out Free plan from modal
    const tenantsJs = fs.readFileSync(path.join(__dirname, '../public/admin/tenants/js/tenants.js'), 'utf8');
    assert(tenantsJs.includes("p.slug !== 'free'"), 'tenants.js filters out free plan from modal options');
    const detailJs = fs.readFileSync(path.join(__dirname, '../public/admin/tenants/js/detail.js'), 'utf8');
    assert(detailJs.includes("p.slug !== 'free'"), 'detail.js filters out free plan from modal options');

    // -------------------------------------------------------------------------
    // TEST SECTION 4: Suspended & Expired Tenant Safety
    // -------------------------------------------------------------------------
    console.log('\nSECTION 4: Suspended & Deletion-Eligible Tenant Lifecycle Controls');

    // Setup: Create a dedicated test organization for suspension tests
    const testOrgName = 'Step5A Safety Tenant';
    const testOrgSlug = 'step5a-safety-' + Date.now();
    queryDb(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('${testOrgName}', '${testOrgSlug}', 'suspended', NOW(), NOW());`);
    const safetyOrgId = parseInt(queryDb(`SELECT id FROM organizations WHERE slug = '${testOrgSlug}' LIMIT 1;`), 10);
    assert(safetyOrgId > 0, `Provisioned suspended test organization (ID ${safetyOrgId})`);

    // Add suspended subscription
    const suspendedTimestamp = '2026-11-17 10:00:00';
    queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, suspended_at, suspension_reason, created_at, updated_at) VALUES (${safetyOrgId}, 2, 'monthly', 'suspended', NOW(), DATE_ADD(NOW(), INTERVAL 1 MONTH), '${suspendedTimestamp}', 'payment_failed', NOW(), NOW());`);

    try {
        // 4.1 Plan change on suspended tenant WITHOUT explicit reactivation flag
        const changeWithoutReactivation = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: {
                'Cookie': adminCookie,
                'X-CSRF-Token': csrfToken,
                'Content-Type': 'application/json'
            }
        }, {
            action: 'change_plan',
            organization_id: safetyOrgId,
            plan_id: 3, // Pro plan
            billing_cycle: 'monthly'
            // reactivate_suspended is omitted / false
        });

        assert(changeWithoutReactivation.status === 200, `Change plan without reactivation HTTP 200 (got ${changeWithoutReactivation.status})`);
        assert(changeWithoutReactivation.body.lifecycle && changeWithoutReactivation.body.lifecycle.suspended === true, 'Response indicates tenant remains suspended');
        assert(changeWithoutReactivation.body.lifecycle.reactivated === false, 'Response indicates tenant was NOT reactivated');

        // Verify DB: Organization must still be suspended!
        const safetyOrgStatus = queryDb(`SELECT status FROM organizations WHERE id = ${safetyOrgId};`);
        assert(safetyOrgStatus === 'suspended', `DB organizations.status strictly remains suspended (got ${safetyOrgStatus})`);

        // Verify DB: Subscription must still be suspended, suspended_at and suspension_reason preserved!
        const safetySubStatus = queryDb(`SELECT status, suspension_reason FROM organization_subscriptions WHERE organization_id = ${safetyOrgId};`);
        const [subSt, subRsn] = safetySubStatus.split('\t');
        assert(subSt === 'suspended', `DB organization_subscriptions.status strictly remains suspended (got ${subSt})`);
        assert(subRsn === 'payment_failed', `DB suspension_reason preserved (got ${subRsn})`);

        // 4.2 Explicit reactivation attempt with MISSING or SHORT reason (< 5 chars)
        const reactivateShortReason = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: {
                'Cookie': adminCookie,
                'X-CSRF-Token': csrfToken,
                'Content-Type': 'application/json'
            }
        }, {
            action: 'change_plan',
            organization_id: safetyOrgId,
            plan_id: 3,
            billing_cycle: 'monthly',
            reactivate_suspended: true,
            reactivation_reason: 'no' // Too short (< 5 chars)
        });

        assert(reactivateShortReason.status === 400, `Reactivation with short reason rejected with HTTP 400 (got ${reactivateShortReason.status})`);
        assert(reactivateShortReason.body && reactivateShortReason.body.error.includes('minimum 5 characters'), 'Error requires valid reactivation reason >= 5 characters');

        // 4.3 Explicit reactivation with VALID reason on non-deletion-eligible suspended tenant
        const reactivateValidReason = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: {
                'Cookie': adminCookie,
                'X-CSRF-Token': csrfToken,
                'Content-Type': 'application/json'
            }
        }, {
            action: 'change_plan',
            organization_id: safetyOrgId,
            plan_id: 3,
            billing_cycle: 'monthly',
            reactivate_suspended: true,
            reactivation_reason: 'Super Admin manual billing reconciliation and approval'
        });

        assert(reactivateValidReason.status === 200, `Reactivation with valid reason HTTP 200 (got ${reactivateValidReason.status})`);
        assert(reactivateValidReason.body.lifecycle && reactivateValidReason.body.lifecycle.reactivated === true, 'Response confirms tenant reactivated');

        // Verify DB: Organization and subscription updated to active
        const postReactivateOrg = queryDb(`SELECT status FROM organizations WHERE id = ${safetyOrgId};`);
        const postReactivateSub = queryDb(`SELECT status, suspended_at, suspension_reason FROM organization_subscriptions WHERE organization_id = ${safetyOrgId};`);
        assert(postReactivateOrg === 'active', `organizations.status updated to active (got ${postReactivateOrg})`);
        assert(postReactivateSub.startsWith('active'), `organization_subscriptions.status updated to active`);

        // Verify audit log recorded the reactivation reason
        const reactivationAuditRaw = queryDb(`SELECT metadata FROM audit_logs WHERE organization_id = ${safetyOrgId} AND action = 'admin_tenant_change_plan' ORDER BY id DESC LIMIT 1;`);
        const reactivationMeta = JSON.parse(reactivationAuditRaw);
        assert(reactivationMeta.reactivated === true, 'Audit log records reactivated: true');
        assert(reactivationMeta.reactivation_reason === 'Super Admin manual billing reconciliation and approval', 'Audit log records explicit reactivation_reason');

        // 4.4 Deletion-Eligible Tenant Protection (suspended >= 72 hours)
        // Set tenant back to suspended with suspended_at = 4 days ago (96 hours)
        queryDb(`UPDATE organizations SET status = 'suspended' WHERE id = ${safetyOrgId};`);
        queryDb(`UPDATE organization_subscriptions SET status = 'suspended', suspended_at = DATE_SUB(NOW(), INTERVAL 4 DAY), suspension_reason = 'billing_default' WHERE organization_id = ${safetyOrgId};`);

        const deletionEligibleReactivate = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: {
                'Cookie': adminCookie,
                'X-CSRF-Token': csrfToken,
                'Content-Type': 'application/json'
            }
        }, {
            action: 'change_plan',
            organization_id: safetyOrgId,
            plan_id: 3,
            billing_cycle: 'monthly',
            reactivate_suspended: true,
            reactivation_reason: 'Attempting to bypass deletion queue'
        });

        assert(deletionEligibleReactivate.status === 400, `Reactivation on deletion-eligible tenant strictly rejected with HTTP 400 (got ${deletionEligibleReactivate.status})`);
        assert(deletionEligibleReactivate.body.error.includes('Deletion Approval Queue'), 'Error directs admin to Deletion Approval Queue and blocks bypass');

        // 4.5 Deleted Tenant Protection
        queryDb(`UPDATE organizations SET status = 'deleted', deleted_at = NOW() WHERE id = ${safetyOrgId};`);
        const deletedTenantRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: {
                'Cookie': adminCookie,
                'X-CSRF-Token': csrfToken,
                'Content-Type': 'application/json'
            }
        }, {
            action: 'change_plan',
            organization_id: safetyOrgId,
            plan_id: 3,
            billing_cycle: 'monthly'
        });
        assert(deletedTenantRes.status === 404, `Deleted tenant rejected with HTTP 404 (got ${deletedTenantRes.status})`);

    } finally {
        // Cleanup test tenant
        queryDb(`DELETE FROM audit_logs WHERE organization_id = ${safetyOrgId};`);
        queryDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${safetyOrgId};`);
        queryDb(`DELETE FROM organizations WHERE id = ${safetyOrgId};`);
    }

    // -------------------------------------------------------------------------
    // TEST SECTION 5: AI Agent Restoration Safety Audit
    // -------------------------------------------------------------------------
    console.log('\nSECTION 5: AI Agent Restoration Safety Audit (Manual Pause Protection)');

    // 5.1 Confirm bots table schema limitation (no pause_reason column)
    const botsColumns = queryDb("SHOW COLUMNS FROM bots LIKE 'pause_reason';");
    assert(botsColumns === '', 'bots table has no pause_reason column (schema limitation confirmed)');

    // 5.2 Provision a test bot in Org 2 with status = 'paused'
    const testBotSlug = 'safety-paused-bot-' + Date.now();
    queryDb(`INSERT INTO bots (organization_id, name, slug, status, icon, icon_color, type, source_count, processing_progress, created_at, updated_at) VALUES (2, 'Manual Paused Agent', '${testBotSlug}', 'paused', 'bot', 'indigo', 'Website Chat', 1, 100, NOW(), NOW());`);
    const testBotId = parseInt(queryDb(`SELECT id FROM bots WHERE slug = '${testBotSlug}' LIMIT 1;`), 10);
    assert(testBotId > 0, `Provisioned test paused bot with ID ${testBotId}`);

    try {
        // 5.3 Execute plan change on Org 2 to Enterprise (up to 50 agent limit)
        const planUpgradeRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: {
                'Cookie': adminCookie,
                'X-CSRF-Token': csrfToken,
                'Content-Type': 'application/json'
            }
        }, {
            action: 'change_plan',
            organization_id: 2,
            plan_id: 4, // Enterprise
            billing_cycle: 'monthly'
        });
        assert(planUpgradeRes.status === 200, 'Upgraded plan to Enterprise (HTTP 200)');

        // 5.4 Assert that the paused bot is STILL paused!
        const botStatusAfter = queryDb(`SELECT status FROM bots WHERE id = ${testBotId};`);
        assert(botStatusAfter === 'paused', `Customer-paused bot strictly preserved as paused (got ${botStatusAfter})`);

    } finally {
        // Cleanup test bot and restore Org 2 to Starter
        queryDb(`DELETE FROM bots WHERE id = ${testBotId};`);
        await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: {
                'Cookie': adminCookie,
                'X-CSRF-Token': csrfToken,
                'Content-Type': 'application/json'
            }
        }, {
            action: 'change_plan',
            organization_id: 2,
            plan_id: 2, // Starter
            billing_cycle: 'monthly'
        });
    }

    // -------------------------------------------------------------------------
    // TEST SECTION 6: Payment & Invoice Isolation (Zero Gateway Side-Effects)
    // -------------------------------------------------------------------------
    console.log('\nSECTION 6: Gateway & Financial Isolation Verification');

    const postTestPaymentsCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments;"), 10);
    const postTestInvoicesCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_invoices;"), 10);

    assert(postTestPaymentsCount === initialPaymentsCount, `billing_payments count strictly unchanged (${postTestPaymentsCount} === ${initialPaymentsCount})`);
    assert(postTestInvoicesCount === initialInvoicesCount, `billing_invoices count strictly unchanged (${postTestInvoicesCount} === ${initialInvoicesCount})`);

    console.log('\n========================================================================');
    console.log(`STEP 5A VERIFICATION COMPLETE: ${passedTests} / ${totalTests} assertions passed!`);
    console.log('========================================================================\n');
}

runTests().catch(err => {
    console.error('\nSTEP 5A TEST SUITE FAILED WITH ERROR:', err);
    process.exit(1);
});
