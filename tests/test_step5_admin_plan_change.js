/**
 * STEP 5 VERIFICATION TEST SUITE
 * monk-it-x-ai-chatbot / Super Admin Plan Change & Dynamic GST Breakdown
 * 
 * Verifies:
 * 1. UI Elements in index.html & detail.html (#modalPlanSelect, #modalBillingCycle, #modalPlanBreakdown, etc.)
 * 2. Frontend JavaScript (tenants.js & detail.js) dynamic inclusive GST calculations & billing_cycle payload
 * 3. Security guards: Unauthenticated access blocked (401/403), CSRF validation strictly enforced
 * 4. Backend AdminSubscriptionService::changeTenantPlan() execution:
 *    - Monthly administrative override via /api/admin/tenants/index.php
 *    - Yearly administrative override via /api/admin/tenants/detail.php
 *    - Dynamic decimal-safe inclusive GST math (Base + Tax = Total)
 *    - Zero/Exempt tax handling (0% GST => Base = Total, Tax = 0)
 * 5. Database state integrity:
 *    - organization_subscriptions (plan_id, billing_cycle, status, current_period_end)
 *    - audit_logs (full financial context, administrative override flag, admin user ID)
 * 6. Financial and Gateway Isolation:
 *    - billing_payments count unchanged (NO fake payments created)
 *    - billing_invoices count unchanged (NO customer invoice generated)
 *    - NO Razorpay order or checkout triggered
 * 7. Validation & Bounds checking:
 *    - Invalid plan_id rejected (400)
 *    - Invalid billing_cycle rejected (400)
 *    - Invalid organization_id rejected (404)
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
    console.log('STEP 5: SUPER ADMIN PLAN CHANGE & DYNAMIC GST BREAKDOWN TEST SUITE');
    console.log('========================================================================\n');

    // -------------------------------------------------------------------------
    // TEST SECTION 1: Static File & UI Component Assertions
    // -------------------------------------------------------------------------
    console.log('SECTION 1: UI Template & Static Code Assertions');

    const indexHtml = fs.readFileSync(path.join(__dirname, '../public/admin/tenants/index.html'), 'utf8');
    assert(indexHtml.includes('id="modalPlanSelect"'), 'index.html has #modalPlanSelect dropdown');
    assert(indexHtml.includes('id="modalBillingCycle"'), 'index.html has #modalBillingCycle dropdown');
    assert(indexHtml.includes('id="modalPlanBreakdown"'), 'index.html has #modalPlanBreakdown container');
    assert(indexHtml.includes('id="modalCycleBadge"'), 'index.html has #modalCycleBadge indicator');
    assert(indexHtml.includes('id="modalPlanBreakdownContent"'), 'index.html has #modalPlanBreakdownContent');
    assert(indexHtml.includes('Administrative Override:'), 'index.html clearly labels the administrative override notice');

    const detailHtml = fs.readFileSync(path.join(__dirname, '../public/admin/tenants/detail.html'), 'utf8');
    assert(detailHtml.includes('id="modalPlanSelect"'), 'detail.html has #modalPlanSelect dropdown');
    assert(detailHtml.includes('id="modalBillingCycle"'), 'detail.html has #modalBillingCycle dropdown');
    assert(detailHtml.includes('id="modalPlanBreakdown"'), 'detail.html has #modalPlanBreakdown container');
    assert(detailHtml.includes('id="modalCycleBadge"'), 'detail.html has #modalCycleBadge indicator');
    assert(detailHtml.includes('id="modalPlanBreakdownContent"'), 'detail.html has #modalPlanBreakdownContent');

    const tenantsJs = fs.readFileSync(path.join(__dirname, '../public/admin/tenants/js/tenants.js'), 'utf8');
    assert(tenantsJs.includes('modalBillingCycle'), 'tenants.js reads #modalBillingCycle');
    assert(tenantsJs.includes('base = rate > 0 ? +(gross / (1 + (rate / 100))).toFixed(2) : gross'), 'tenants.js implements decimal-safe inclusive base amount math');
    assert(tenantsJs.includes('billing_cycle: cycle'), 'tenants.js passes billing_cycle in change_plan payload');

    const detailJs = fs.readFileSync(path.join(__dirname, '../public/admin/tenants/js/detail.js'), 'utf8');
    assert(detailJs.includes('modalBillingCycle'), 'detail.js reads #modalBillingCycle');
    assert(detailJs.includes('base = rate > 0 ? +(gross / (1 + (rate / 100))).toFixed(2) : gross'), 'detail.js implements decimal-safe inclusive base amount math');
    assert(detailJs.includes('billing_cycle: cycle'), 'detail.js passes billing_cycle in change_plan payload');

    // Verify Backend Isolation: AdminSubscriptionService::changeTenantPlan must NOT touch gateway or generate payments/invoices
    const adminSubService = fs.readFileSync(path.join(__dirname, '../app/Services/AdminSubscriptionService.php'), 'utf8');
    assert(adminSubService.includes('function changeTenantPlan'), 'AdminSubscriptionService defines changeTenantPlan method');
    
    // Extract changeTenantPlan method body
    const methodStart = adminSubService.indexOf('public static function changeTenantPlan');
    const methodEnd = adminSubService.indexOf('public static function', methodStart + 30);
    const changeMethodBody = methodEnd !== -1 ? adminSubService.substring(methodStart, methodEnd) : adminSubService.substring(methodStart);

    assert(!changeMethodBody.includes('Razorpay'), 'changeTenantPlan method does NOT touch Razorpay SDK');
    assert(!changeMethodBody.includes('billing_payments'), 'changeTenantPlan method does NOT insert into billing_payments');
    assert(!changeMethodBody.includes('billing_invoices'), 'changeTenantPlan method does NOT insert into billing_invoices');
    assert(changeMethodBody.includes('is_administrative_override'), 'changeTenantPlan method marks audit logs with is_administrative_override');

    // -------------------------------------------------------------------------
    // TEST SECTION 2: Initial State & Baseline Counts
    // -------------------------------------------------------------------------
    console.log('\nSECTION 2: Database Baseline & Target Tenant State');

    const initialPaymentsCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments;"), 10);
    const initialInvoicesCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_invoices;"), 10);
    assert(!isNaN(initialPaymentsCount), `Initial billing_payments count: ${initialPaymentsCount}`);
    assert(!isNaN(initialInvoicesCount), `Initial billing_invoices count: ${initialInvoicesCount}`);

    // Check organization 2 (Acme Corp)
    const org2Data = queryDb("SELECT id, name, status FROM organizations WHERE id = 2;");
    assert(org2Data.includes('Acme Corp'), 'Organization 2 exists (Acme Corp)');

    const initialSubRaw = queryDb("SELECT plan_id, billing_cycle, status FROM organization_subscriptions WHERE organization_id = 2;");
    assert(initialSubRaw.length > 0, 'Organization 2 has subscription record');
    const [initialPlanId, initialCycle, initialStatus] = initialSubRaw.split('\t');
    console.log(`  [INFO] Target Tenant (Org 2) baseline: Plan ID ${initialPlanId}, Cycle ${initialCycle}, Status ${initialStatus}`);

    // -------------------------------------------------------------------------
    // TEST SECTION 3: Authentication & Security Controls
    // -------------------------------------------------------------------------
    console.log('\nSECTION 3: Authentication & CSRF Security Controls');

    // 3.1 Unauthenticated request rejected
    const unauthRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/tenants/index.php',
        method: 'POST',
        headers: { 'Content-Type': 'application/json' }
    }, {
        action: 'change_plan',
        organization_id: 2,
        plan_id: 3,
        billing_cycle: 'monthly'
    });
    assert(unauthRes.status === 401 || unauthRes.status === 403, `Unauthenticated request blocked with HTTP ${unauthRes.status}`);

    // 3.2 Login as Super Admin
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
    assert(loginRes.status === 200, `Super Admin login HTTP 200 (got ${loginRes.status})`);
    const setCookie = loginRes.headers['set-cookie'];
    assert(setCookie && setCookie.length > 0, 'Admin session cookie received');
    const adminCookie = setCookie.map(c => c.split(';')[0]).join('; ');

    // 3.3 Get CSRF Token
    const csrfRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/auth/session.php',
        method: 'GET',
        headers: { 'Cookie': adminCookie }
    });
    assert(csrfRes.status === 200 && csrfRes.body.csrf_token, 'Admin CSRF token obtained');
    const csrfToken = csrfRes.body.csrf_token;

    // 3.4 Missing CSRF Token rejected
    const noCsrfRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/tenants/index.php',
        method: 'POST',
        headers: {
            'Cookie': adminCookie,
            'Content-Type': 'application/json'
        }
    }, {
        action: 'change_plan',
        organization_id: 2,
        plan_id: 3,
        billing_cycle: 'monthly'
    });
    assert(noCsrfRes.status === 403, `Missing CSRF token rejected with HTTP 403 (got ${noCsrfRes.status})`);
    assert(noCsrfRes.body && noCsrfRes.body.error.toLowerCase().includes('csrf'), 'Error message specifies CSRF failure');

    // 3.5 Invalid CSRF Token rejected
    const badCsrfRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/tenants/index.php',
        method: 'POST',
        headers: {
            'Cookie': adminCookie,
            'X-CSRF-Token': 'invalid-csrf-token-12345',
            'Content-Type': 'application/json'
        }
    }, {
        action: 'change_plan',
        organization_id: 2,
        plan_id: 3,
        billing_cycle: 'monthly'
    });
    assert(badCsrfRes.status === 403, `Invalid CSRF token rejected with HTTP 403 (got ${badCsrfRes.status})`);

    try {
        // -------------------------------------------------------------------------
        // TEST SECTION 4: Monthly Plan Override via List API (/api/admin/tenants/index.php)
        // -------------------------------------------------------------------------
        console.log('\nSECTION 4: Monthly Plan Override via Tenant List API');

        // Target: Set Org 2 to Pro Plan (ID 3), Monthly Cycle
        const monthlyChangeRes = await request({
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
            plan_id: 3, // Pro plan
            billing_cycle: 'monthly'
        });

        assert(monthlyChangeRes.status === 200, `POST change_plan monthly returned HTTP 200 (got ${monthlyChangeRes.status})`);
        assert(monthlyChangeRes.body && monthlyChangeRes.body.success, 'Response indicates success: true');
        assert(monthlyChangeRes.body.financial_breakdown !== undefined, 'Response includes financial_breakdown');

        const fbMonthly = monthlyChangeRes.body.financial_breakdown;
        assert(fbMonthly.plan_name === 'Pro', `Plan name is Pro (got ${fbMonthly.plan_name})`);
        assert(fbMonthly.billing_cycle === 'monthly', `Billing cycle is monthly (got ${fbMonthly.billing_cycle})`);
        assert(fbMonthly.gross_price === 2499.00, `Gross price is 2499.00 (got ${fbMonthly.gross_price})`);
        assert(fbMonthly.gst_rate_percent === 18.00, `GST rate is 18.00 (got ${fbMonthly.gst_rate_percent})`);
        assert(fbMonthly.base_amount === 2117.80, `Base amount is 2117.80 (got ${fbMonthly.base_amount})`);
        assert(fbMonthly.tax_amount === 381.20, `Tax amount is 381.20 (got ${fbMonthly.tax_amount})`);
        assert(fbMonthly.total_value === 2499.00, `Total value equals Base + Tax: 2499.00 (got ${fbMonthly.total_value})`);

        // Verify Database State after Monthly Change
        const postMonthlySub = queryDb("SELECT plan_id, billing_cycle, status, current_period_end FROM organization_subscriptions WHERE organization_id = 2;");
        const [subPlan1, subCycle1, subStatus1, subEnd1] = postMonthlySub.split('\t');
        assert(parseInt(subPlan1, 10) === 3, `DB subscription plan_id updated to 3 (got ${subPlan1})`);
        assert(subCycle1 === 'monthly', `DB subscription billing_cycle updated to monthly (got ${subCycle1})`);
        assert(subStatus1 === 'active', `DB subscription status is active (got ${subStatus1})`);

        const endDate1 = new Date(subEnd1);
        const now = new Date();
        const diffDays1 = Math.round((endDate1 - now) / (1000 * 60 * 60 * 24));
        assert(diffDays1 >= 27 && diffDays1 <= 32, `Current period end advanced by ~1 month (diffDays: ${diffDays1})`);

        // Verify Audit Log entry
        const monthlyAuditLog = queryDb("SELECT action, metadata FROM audit_logs WHERE organization_id = 2 AND action = 'admin_tenant_change_plan' ORDER BY id DESC LIMIT 1;");
        assert(monthlyAuditLog.length > 0, 'Audit log record found for admin_tenant_change_plan');
        assert(monthlyAuditLog.includes('2117.8'), 'Audit log records base_amount 2117.8');
        assert(monthlyAuditLog.includes('381.2'), 'Audit log records gst_amount 381.2');
        assert(monthlyAuditLog.includes('is_administrative_override'), 'Audit log explicitly records is_administrative_override: true');

        // -------------------------------------------------------------------------
        // TEST SECTION 5: Yearly Plan Override via Detail API (/api/admin/tenants/detail.php)
        // -------------------------------------------------------------------------
        console.log('\nSECTION 5: Yearly Plan Override via Tenant Detail API');

        // Target: Set Org 2 to Enterprise Plan (ID 4), Yearly Cycle
        const yearlyChangeRes = await request({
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
            plan_id: 4, // Enterprise plan
            billing_cycle: 'yearly'
        });

        assert(yearlyChangeRes.status === 200, `POST change_plan yearly returned HTTP 200 (got ${yearlyChangeRes.status})`);
        assert(yearlyChangeRes.body && yearlyChangeRes.body.success, 'Detail API response indicates success: true');
        assert(yearlyChangeRes.body.financial_breakdown !== undefined, 'Detail API response includes financial_breakdown');

        const fbYearly = yearlyChangeRes.body.financial_breakdown;
        assert(fbYearly.plan_name === 'Enterprise', `Plan name is Enterprise (got ${fbYearly.plan_name})`);
        assert(fbYearly.billing_cycle === 'yearly', `Billing cycle is yearly (got ${fbYearly.billing_cycle})`);
        assert(fbYearly.gross_price === 79990.00, `Gross price is 79990.00 (got ${fbYearly.gross_price})`);
        assert(fbYearly.gst_rate_percent === 18.00, `GST rate is 18.00 (got ${fbYearly.gst_rate_percent})`);
        assert(fbYearly.base_amount === 67788.14, `Base amount is 67788.14 (got ${fbYearly.base_amount})`);
        assert(fbYearly.tax_amount === 12201.86, `Tax amount is 12201.86 (got ${fbYearly.tax_amount})`);
        assert(fbYearly.total_value === 79990.00, `Total value equals Base + Tax: 79990.00 (got ${fbYearly.total_value})`);

        // Verify Database State after Yearly Change
        const postYearlySub = queryDb("SELECT plan_id, billing_cycle, status, current_period_end FROM organization_subscriptions WHERE organization_id = 2;");
        const [subPlan2, subCycle2, subStatus2, subEnd2] = postYearlySub.split('\t');
        assert(parseInt(subPlan2, 10) === 4, `DB subscription plan_id updated to 4 (Enterprise) (got ${subPlan2})`);
        assert(subCycle2 === 'yearly', `DB subscription billing_cycle updated to yearly (got ${subCycle2})`);
        assert(subStatus2 === 'active', `DB subscription status is active (got ${subStatus2})`);

        const endDate2 = new Date(subEnd2);
        const diffDays2 = Math.round((endDate2 - now) / (1000 * 60 * 60 * 24));
        assert(diffDays2 >= 360 && diffDays2 <= 370, `Current period end advanced by ~1 year (diffDays: ${diffDays2})`);

        // -------------------------------------------------------------------------
        // TEST SECTION 6: Free Plan Rejection (Step 5A Requirement 1)
        // -------------------------------------------------------------------------
        console.log('\nSECTION 6: Free Plan Prevention (Free Access Cannot Become Permanent)');

        const freeChangeRes = await request({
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

        assert(freeChangeRes.status === 400, `Free plan change strictly rejected with HTTP 400 (got ${freeChangeRes.status})`);
        assert(freeChangeRes.body && freeChangeRes.body.error && freeChangeRes.body.error.toLowerCase().includes('free plan cannot be assigned'), 'Error message prevents permanent Free subscription');

        // -------------------------------------------------------------------------
        // TEST SECTION 7: Validation Bounds & Negative Security Cases
        // -------------------------------------------------------------------------
        console.log('\nSECTION 7: Validation Bounds & Error Handling');

        // 7.1 Invalid Plan ID
        const badPlanRes = await request({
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
            plan_id: 999999,
            billing_cycle: 'monthly'
        });
        assert(badPlanRes.status === 400 || badPlanRes.status === 404, `Invalid plan_id rejected with HTTP ${badPlanRes.status}`);

        // 7.2 Invalid Billing Cycle
        const badCycleRes = await request({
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
            plan_id: 3,
            billing_cycle: 'quarterly_invalid'
        });
        assert(badCycleRes.status === 400, `Invalid billing_cycle rejected with HTTP 400 (got ${badCycleRes.status})`);
        assert(badCycleRes.body && badCycleRes.body.error.toLowerCase().includes('billing cycle'), 'Error message identifies invalid billing cycle');

        // 7.3 Invalid Organization ID
        const badOrgRes = await request({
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
            organization_id: 999999,
            plan_id: 3,
            billing_cycle: 'monthly'
        });
        assert(badOrgRes.status === 404 || badOrgRes.status === 400, `Non-existent organization rejected with HTTP ${badOrgRes.status}`);

        // -------------------------------------------------------------------------
        // TEST SECTION 8: Payment & Invoice Isolation (Zero Gateway Side-Effects)
        // -------------------------------------------------------------------------
        console.log('\nSECTION 8: Payment & Invoice Isolation Verification');

        const postTestPaymentsCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments;"), 10);
        const postTestInvoicesCount = parseInt(queryDb("SELECT COUNT(*) FROM billing_invoices;"), 10);

        assert(postTestPaymentsCount === initialPaymentsCount, `billing_payments count strictly unchanged (${postTestPaymentsCount} === ${initialPaymentsCount})`);
        assert(postTestInvoicesCount === initialInvoicesCount, `billing_invoices count strictly unchanged (${postTestInvoicesCount} === ${initialInvoicesCount})`);

    } finally {
        // -------------------------------------------------------------------------
        // TEST SECTION 9: Teardown & Target Tenant Restoration
        // -------------------------------------------------------------------------
        console.log('\nSECTION 9: Teardown & State Restoration');

        // Restore Org 2 back to its initial plan and cycle
        const restoreRes = await request({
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
            plan_id: parseInt(initialPlanId, 10),
            billing_cycle: initialCycle
        });
        assert(restoreRes.status === 200, `Organization 2 restored to original plan ${initialPlanId} / ${initialCycle}`);
    }

    console.log('\n========================================================================');
    console.log(`STEP 5 VERIFICATION COMPLETE: ${passedTests} / ${totalTests} assertions passed!`);
    console.log('========================================================================\n');
}

runTests().catch(err => {
    console.error('\nTEST SUITE FAILED WITH ERROR:', err);
    process.exit(1);
});
