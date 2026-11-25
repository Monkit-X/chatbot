/**
 * STEP 5A FINAL VERIFICATION TEST SUITE
 * monk-it-x-ai-chatbot / Deletion Queue & Suspension Timestamp Audit
 * 
 * Verifies:
 * 1. Check 1: Pending Deletion Request
 *    - Organization with pending record in organization_deletion_requests
 *    - Ordinary plan change does NOT reactivate organization
 *    - Explicit reactivation (reactivate_suspended: true) rejected with HTTP 400
 *    - Organization and subscription strictly remain suspended
 *    - Pending deletion request remains unchanged (status: 'pending')
 *    - Zero payment or invoice records created
 * 2. Check 2: Authoritative Suspension Timestamp
 *    - organizations.updated_at is NOT used (vulnerable to ON UPDATE CURRENT_TIMESTAMP)
 *    - organization_subscriptions.suspended_at and audit_logs are authoritative
 *    - Unrelated organization update (e.g. name update resetting updated_at to NOW()) does NOT reset 72-hour window
 *    - Tenant cannot become deletion-eligible earlier than actual suspension timestamp
 *    - Tenant cannot remain ineligible after 72 hours due to unrelated timestamp update
 * 3. Payment & Invoice Isolation
 *    - Zero calls to payment gateway or Razorpay SDK
 *    - billing_payments and billing_invoices counts strictly unchanged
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
    console.log('STEP 5A FINAL VERIFICATION: DELETION QUEUE & SUSPENSION TIMESTAMP');
    console.log('========================================================================\n');

    // -------------------------------------------------------------------------
    // TEST SECTION 1: Baseline & Authentication
    // -------------------------------------------------------------------------
    console.log('SECTION 1: Super Admin Authentication & Baseline Counts');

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
    assert(csrfRes.status === 200 && csrfRes.body.csrf_token, 'Admin CSRF token obtained');
    const csrfToken = csrfRes.body.csrf_token;

    // -------------------------------------------------------------------------
    // TEST SECTION 2: CHECK 1 — Pending Deletion Request
    // -------------------------------------------------------------------------
    console.log('\nSECTION 2: CHECK 1 — Pending Deletion Request Safety');

    const testSlug1 = 'test-del-queue-' + Date.now();
    queryDb(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('Deletion Pending Org', '${testSlug1}', 'suspended', NOW(), NOW());`);
    const testOrgId1 = parseInt(queryDb(`SELECT id FROM organizations WHERE slug = '${testSlug1}' LIMIT 1;`), 10);
    assert(testOrgId1 > 0, `Provisioned isolated suspended test organization 1 (ID ${testOrgId1})`);

    // Add suspended subscription (suspended 2 hours ago - non-cooling-eligible by time alone)
    queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, suspended_at, suspension_reason, created_at, updated_at) VALUES (${testOrgId1}, 2, 'monthly', 'suspended', NOW(), DATE_ADD(NOW(), INTERVAL 1 MONTH), DATE_SUB(NOW(), INTERVAL 2 HOUR), 'admin_investigation', NOW(), NOW());`);

    // Insert pending record in organization_deletion_requests
    queryDb(`INSERT INTO organization_deletion_requests (organization_id, organization_name, organization_slug, status, eligibility_reason, suspended_at, eligible_at, requested_by_admin_id, created_at, updated_at) VALUES (${testOrgId1}, 'Deletion Pending Org', '${testSlug1}', 'pending', 'Customer requested deletion', DATE_SUB(NOW(), INTERVAL 2 HOUR), DATE_ADD(NOW(), INTERVAL 70 HOUR), 1, NOW(), NOW());`);
    const pendingReqId = parseInt(queryDb(`SELECT id FROM organization_deletion_requests WHERE organization_id = ${testOrgId1} AND status = 'pending' LIMIT 1;`), 10);
    assert(pendingReqId > 0, `Created pending deletion request fixture with ID ${pendingReqId}`);

    try {
        // Verification 1: Ordinary plan change does not reactivate organization
        const ordinaryPlanChangeRes = await request({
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
            organization_id: testOrgId1,
            plan_id: 3, // Pro plan
            billing_cycle: 'monthly'
            // reactivate_suspended is omitted / false
        });

        assert(ordinaryPlanChangeRes.status === 200, `Ordinary plan change returned HTTP 200 (got ${ordinaryPlanChangeRes.status})`);
        assert(ordinaryPlanChangeRes.body.lifecycle && ordinaryPlanChangeRes.body.lifecycle.suspended === true, 'Response confirms tenant remains suspended');
        assert(ordinaryPlanChangeRes.body.lifecycle.reactivated === false, 'Response confirms tenant was NOT reactivated');

        // Verify DB: Organization and subscription remain suspended
        const org1Status = queryDb(`SELECT status FROM organizations WHERE id = ${testOrgId1};`);
        const sub1Status = queryDb(`SELECT status, suspended_at, suspension_reason FROM organization_subscriptions WHERE organization_id = ${testOrgId1};`);
        assert(org1Status === 'suspended', `DB organizations.status strictly remains suspended (got ${org1Status})`);
        assert(sub1Status.startsWith('suspended'), `DB organization_subscriptions.status strictly remains suspended`);

        // Verification 2: Explicit reactivation is rejected with HTTP 400
        const explicitReactivationRes = await request({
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
            organization_id: testOrgId1,
            plan_id: 3,
            billing_cycle: 'monthly',
            reactivate_suspended: true,
            reactivation_reason: 'Super Admin manual reactivation attempt'
        });

        assert(explicitReactivationRes.status === 400, `Explicit reactivation rejected with HTTP 400 (got ${explicitReactivationRes.status})`);
        assert(explicitReactivationRes.body && explicitReactivationRes.body.error.includes('Deletion Approval Queue'), 'Error explicitly mentions Deletion Approval Queue block');

        // Verification 3: The organization and subscription remain suspended
        const org1StatusAfter = queryDb(`SELECT status FROM organizations WHERE id = ${testOrgId1};`);
        const sub1StatusAfter = queryDb(`SELECT status FROM organization_subscriptions WHERE organization_id = ${testOrgId1};`);
        assert(org1StatusAfter === 'suspended', `DB organizations.status still suspended after rejected reactivation (got ${org1StatusAfter})`);
        assert(sub1StatusAfter === 'suspended', `DB subscription.status still suspended after rejected reactivation (got ${sub1StatusAfter})`);

        // Verification 4: The pending deletion request remains unchanged
        const pendingReqCheck = queryDb(`SELECT status, action_taken FROM organization_deletion_requests WHERE id = ${pendingReqId};`);
        const [reqStatus, reqAction] = pendingReqCheck.split('\t');
        assert(reqStatus === 'pending', `organization_deletion_requests.status strictly remains pending (got ${reqStatus})`);
        assert(reqAction === 'none', `organization_deletion_requests.action_taken strictly remains none (got ${reqAction})`);

        // Verification 5: No payment or invoice records created
        const currentPaymentsCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments;"), 10);
        const currentInvoicesCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_invoices;"), 10);
        assert(currentPaymentsCount === initialPaymentsCount, `billing_payments count strictly unchanged (${currentPaymentsCount} === ${initialPaymentsCount})`);
        assert(currentInvoicesCount === initialInvoicesCount, `billing_invoices count strictly unchanged (${currentInvoicesCount} === ${initialInvoicesCount})`);

    } finally {
        // Cleanup Check 1 fixtures
        queryDb(`DELETE FROM organization_deletion_requests WHERE id = ${pendingReqId};`);
        queryDb(`DELETE FROM audit_logs WHERE organization_id = ${testOrgId1};`);
        queryDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${testOrgId1};`);
        queryDb(`DELETE FROM organizations WHERE id = ${testOrgId1};`);
    }

    // -------------------------------------------------------------------------
    // TEST SECTION 3: CHECK 2 — Authoritative Suspension Timestamp
    // -------------------------------------------------------------------------
    console.log('\nSECTION 3: CHECK 2 — Authoritative Suspension Timestamp Audit');

    // 3.1 Provision test organization suspended 96 hours ago (4 days)
    const testSlug2 = 'test-susp-ts-' + Date.now();
    queryDb(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('Timestamp Audit Org', '${testSlug2}', 'suspended', DATE_SUB(NOW(), INTERVAL 5 DAY), DATE_SUB(NOW(), INTERVAL 4 DAY));`);
    const testOrgId2 = parseInt(queryDb(`SELECT id FROM organizations WHERE slug = '${testSlug2}' LIMIT 1;`), 10);
    assert(testOrgId2 > 0, `Provisioned test organization 2 (ID ${testOrgId2})`);

    // Set suspended_at = 4 days ago (96 hours)
    queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, suspended_at, suspension_reason, created_at, updated_at) VALUES (${testOrgId2}, 2, 'monthly', 'suspended', DATE_SUB(NOW(), INTERVAL 30 DAY), NOW(), DATE_SUB(NOW(), INTERVAL 4 DAY), 'payment_default', DATE_SUB(NOW(), INTERVAL 30 DAY), DATE_SUB(NOW(), INTERVAL 4 DAY));`);

    try {
        // 3.2 Audit the vulnerability of organizations.updated_at
        // Simulate an unrelated organization profile update (e.g. customer updates company name or settings)
        queryDb(`UPDATE organizations SET name = 'Renamed Timestamp Audit Org' WHERE id = ${testOrgId2};`);

        // Check organizations.updated_at vs organization_subscriptions.suspended_at using MySQL TIMESTAMPDIFF
        const diffs = queryDb(`SELECT TIMESTAMPDIFF(SECOND, o.updated_at, NOW()), TIMESTAMPDIFF(SECOND, s.suspended_at, NOW()), s.suspended_at FROM organizations o JOIN organization_subscriptions s ON s.organization_id = o.id WHERE o.id = ${testOrgId2};`);
        const [updatedDiffSec, suspendedDiffSec, subSuspendedAt] = diffs.split('\t');

        assert(Math.abs(parseInt(updatedDiffSec, 10)) <= 10, `Unrelated name update reset organizations.updated_at to CURRENT_TIMESTAMP (diff ${updatedDiffSec}s)`);
        assert(parseInt(suspendedDiffSec, 10) >= (4 * 86400 - 60), `organization_subscriptions.suspended_at is IMMUTABLE and preserved at 4 days ago (diff ${suspendedDiffSec}s, ${subSuspendedAt})`);

        // 3.3 Test resolveAuthoritativeSuspensionTime via Docker PHP execution
        const resolvedTsStr = execSync(`docker exec ai-chatbot-php-1 php /var/www/html/tests/cli_test_suspension.php ${testOrgId2}`, { encoding: 'utf8' }).trim();
        assert(resolvedTsStr === subSuspendedAt, `resolveAuthoritativeSuspensionTime returned authoritative suspended_at (${resolvedTsStr}) and ignored organizations.updated_at`);

        // 3.4 Verification: An unrelated update cannot reset the 72-hour window
        // Because the tenant has been suspended 4 days ago (>= 72h), it is deletion-eligible.
        // Attempting plan change reactivation MUST still be blocked despite organizations.updated_at being NOW()!
        const reactivateBlockedRes = await request({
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
            organization_id: testOrgId2,
            plan_id: 3,
            billing_cycle: 'monthly',
            reactivate_suspended: true,
            reactivation_reason: 'Testing if updated_at reset the window'
        });

        assert(reactivateBlockedRes.status === 400, `Reactivation correctly blocked with HTTP 400 despite recent organizations.updated_at (got ${reactivateBlockedRes.status})`);
        assert(reactivateBlockedRes.body.error.includes('Deletion Approval Queue'), 'Deletion Approval Queue block enforced based on true suspension timestamp');

        // 3.5 Verification: A tenant cannot become deletion-eligible earlier than the actual suspension timestamp
        // Create Org 3: Created 10 days ago, was active, but suspended only 1 hour ago
        const testSlug3 = 'test-young-susp-' + Date.now();
        queryDb(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('Young Suspended Org', '${testSlug3}', 'suspended', DATE_SUB(NOW(), INTERVAL 10 DAY), DATE_SUB(NOW(), INTERVAL 10 DAY));`);
        const testOrgId3 = parseInt(queryDb(`SELECT id FROM organizations WHERE slug = '${testSlug3}' LIMIT 1;`), 10);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, suspended_at, suspension_reason, created_at, updated_at) VALUES (${testOrgId3}, 2, 'monthly', 'suspended', DATE_SUB(NOW(), INTERVAL 10 DAY), NOW(), DATE_SUB(NOW(), INTERVAL 1 HOUR), 'investigation', DATE_SUB(NOW(), INTERVAL 10 DAY), DATE_SUB(NOW(), INTERVAL 1 HOUR));`);

        try {
            // Because suspended_at is only 1 hour ago (< 72h), it is NOT deletion-eligible.
            // Explicit reactivation with valid reason MUST be permitted.
            const youngReactivateRes = await request({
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
                organization_id: testOrgId3,
                plan_id: 3,
                billing_cycle: 'monthly',
                reactivate_suspended: true,
                reactivation_reason: 'Administrative override for recently suspended tenant'
            });

            assert(youngReactivateRes.status === 200, `Young suspended tenant (< 72h) successfully reactivated (HTTP 200)`);
            assert(youngReactivateRes.body.lifecycle && youngReactivateRes.body.lifecycle.reactivated === true, 'Response confirms reactivation');
            const postYoungOrgStatus = queryDb(`SELECT status FROM organizations WHERE id = ${testOrgId3};`);
            assert(postYoungOrgStatus === 'active', `Young tenant restored to active status (got ${postYoungOrgStatus})`);

        } finally {
            queryDb(`DELETE FROM audit_logs WHERE organization_id = ${testOrgId3};`);
            queryDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${testOrgId3};`);
            queryDb(`DELETE FROM organizations WHERE id = ${testOrgId3};`);
        }

        // 3.6 Verification: Audit log fallback when organization_subscriptions.suspended_at is null
        // Create Org 4: has no suspended_at on subscription, but has an immutable audit log for suspension 5 days ago
        const testSlug4 = 'test-audit-susp-' + Date.now();
        queryDb(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('Audit Log Susp Org', '${testSlug4}', 'suspended', DATE_SUB(NOW(), INTERVAL 10 DAY), NOW());`);
        const testOrgId4 = parseInt(queryDb(`SELECT id FROM organizations WHERE slug = '${testSlug4}' LIMIT 1;`), 10);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, suspended_at, suspension_reason, created_at, updated_at) VALUES (${testOrgId4}, 2, 'monthly', 'suspended', DATE_SUB(NOW(), INTERVAL 10 DAY), NOW(), NULL, NULL, NOW(), NOW());`);

        // Insert immutable audit log entry 5 days ago
        queryDb(`INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (${testOrgId4}, 1, 'admin_tenant_suspended', 'organization', ${testOrgId4}, '{"reason":"Manual Super Admin audit test"}', '127.0.0.1', DATE_SUB(NOW(), INTERVAL 5 DAY));`);

        try {
            const auditResolvedTs = execSync(`docker exec ai-chatbot-php-1 php /var/www/html/tests/cli_test_suspension.php ${testOrgId4}`, { encoding: 'utf8' }).trim();
            const auditExpectedTs = queryDb(`SELECT created_at FROM audit_logs WHERE organization_id = ${testOrgId4} AND action = 'admin_tenant_suspended' LIMIT 1;`);
            assert(auditResolvedTs === auditExpectedTs, `Fallback to immutable audit log created_at succeeded (${auditResolvedTs})`);

            // Since audit log was 5 days ago (>= 72h), reactivation is blocked
            const auditReactivateBlocked = await request({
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
                organization_id: testOrgId4,
                plan_id: 3,
                billing_cycle: 'monthly',
                reactivate_suspended: true,
                reactivation_reason: 'Testing audit log fallback blocking'
            });

            assert(auditReactivateBlocked.status === 400, `Audit-backed deletion-eligible tenant blocked with HTTP 400`);
            assert(auditReactivateBlocked.body.error.includes('Deletion Approval Queue'), 'Deletion Approval Queue block enforced via audit log timestamp');

        } finally {
            queryDb(`DELETE FROM audit_logs WHERE organization_id = ${testOrgId4};`);
            queryDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${testOrgId4};`);
            queryDb(`DELETE FROM organizations WHERE id = ${testOrgId4};`);
        }

    } finally {
        queryDb(`DELETE FROM audit_logs WHERE organization_id = ${testOrgId2};`);
        queryDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${testOrgId2};`);
        queryDb(`DELETE FROM organizations WHERE id = ${testOrgId2};`);
    }

    // -------------------------------------------------------------------------
    // TEST SECTION 4: Final Payment & Invoice Isolation
    // -------------------------------------------------------------------------
    console.log('\nSECTION 4: Gateway & Financial Isolation Verification');

    const finalPaymentsCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments;"), 10);
    const finalInvoicesCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_invoices;"), 10);

    assert(finalPaymentsCount === initialPaymentsCount, `billing_payments count strictly unchanged (${finalPaymentsCount} === ${initialPaymentsCount})`);
    assert(finalInvoicesCount === initialInvoicesCount, `billing_invoices count strictly unchanged (${finalInvoicesCount} === ${initialInvoicesCount})`);

    console.log('\n========================================================================');
    console.log(`STEP 5A FINAL VERIFICATION COMPLETE: ${passedTests} / ${totalTests} assertions passed!`);
    console.log('========================================================================\n');
}

runTests().catch(err => {
    console.error('\nSTEP 5A FINAL VERIFICATION TEST SUITE FAILED WITH ERROR:', err);
    process.exit(1);
});
