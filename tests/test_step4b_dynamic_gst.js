/**
 * STEP 4B VERIFICATION TEST SUITE
 * monk-it-x-ai-chatbot / SaaS Platform
 * 
 * Verifies:
 * 1. Database schema (gst_rate_percent on plans, tax_rate_percent on billing_invoices)
 * 2. Zero hardcoding of GST percentages (no static 0.18 or 18% in billing/invoices)
 * 3. Super Admin Plan Configuration API (read, edit, bounds validation, persistence)
 * 4. Customer Billing Plans API dynamic GST exposure
 * 5. Dynamic inclusive tax calculations across multiple GST rates (18%, 12%, 5%, 0%)
 * 6. Backend Invoice Creation in BillingService (Base + Tax = Total)
 * 7. Historical Invoice Immutability (updating plan rate later does not mutate past invoices)
 * 8. Invoice HTML generation with dynamic tax percentage
 * 9. Super Admin Tenant Management Override context (informational financial breakdown)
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
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password -N -e "${sql}" chatbot`;
    return execSync(cmd, { encoding: 'utf8' }).trim();
}

async function runTests() {
    console.log('========================================================================');
    console.log('STEP 4B: DYNAMIC GST CONFIGURATION & INVOICE VERIFICATION SUITE');
    console.log('========================================================================\n');

    // -------------------------------------------------------------------------
    // TEST SECTION 1: Database Schema Verification
    // -------------------------------------------------------------------------
    console.log('SECTION 1: Database Schema & Column Assertions');
    
    const plansColumns = queryDb("SHOW COLUMNS FROM plans LIKE 'gst_rate_percent';");
    assert(plansColumns.includes('gst_rate_percent'), 'plans table has gst_rate_percent column');
    assert(plansColumns.toLowerCase().includes('decimal(5,2)'), 'plans.gst_rate_percent is DECIMAL(5,2)');

    const invoiceColumns = queryDb("SHOW COLUMNS FROM billing_invoices LIKE 'tax_rate_percent';");
    assert(invoiceColumns.includes('tax_rate_percent'), 'billing_invoices table has tax_rate_percent column');
    assert(invoiceColumns.toLowerCase().includes('decimal(5,2)'), 'billing_invoices.tax_rate_percent is DECIMAL(5,2)');

    const starterGst = queryDb("SELECT gst_rate_percent FROM plans WHERE slug = 'starter';");
    assert(parseFloat(starterGst) === 18.00, `Starter plan default GST rate is 18.00 (got ${starterGst})`);

    const proGst = queryDb("SELECT gst_rate_percent FROM plans WHERE slug = 'pro';");
    assert(parseFloat(proGst) === 18.00, `Pro plan default GST rate is 18.00 (got ${proGst})`);

    const enterpriseGst = queryDb("SELECT gst_rate_percent FROM plans WHERE slug = 'enterprise';");
    assert(parseFloat(enterpriseGst) === 18.00, `Enterprise plan default GST rate is 18.00 (got ${enterpriseGst})`);

    const freeGst = queryDb("SELECT gst_rate_percent FROM plans WHERE slug = 'free';");
    assert(parseFloat(freeGst) === 0.00, `Free plan default GST rate is 0.00 (got ${freeGst})`);

    // -------------------------------------------------------------------------
    // TEST SECTION 2: Codebase Static Audit for Hardcoded Rates
    // -------------------------------------------------------------------------
    console.log('\nSECTION 2: Codebase Static Zero-Hardcoding Audit');

    const billingServiceCode = fs.readFileSync(path.join(__dirname, '../app/Services/BillingService.php'), 'utf8');
    assert(!billingServiceCode.includes('* 0.18'), 'BillingService.php does NOT contain hardcoded "* 0.18"');
    assert(!billingServiceCode.includes('0.18, 2)'), 'BillingService.php does NOT contain hardcoded "0.18, 2)"');

    const billingJsCode = fs.readFileSync(path.join(__dirname, '../public/dashboard/billing/js/billing.js'), 'utf8');
    assert(!billingJsCode.includes('* 0.18'), 'billing.js does NOT contain hardcoded "* 0.18"');

    const invoicePhpCode = fs.readFileSync(path.join(__dirname, '../public/api/billing/invoice.php'), 'utf8');
    assert(!invoicePhpCode.includes('GST (18% inclusive)'), 'invoice.php does NOT contain static "GST (18% inclusive)"');

    // -------------------------------------------------------------------------
    // TEST SECTION 3: Customer Billing Plans API
    // -------------------------------------------------------------------------
    console.log('\nSECTION 3: Customer Billing Plans API (/api/billing/plans.php)');

    const plansRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/billing/plans.php',
        method: 'GET'
    });

    assert(plansRes.status === 200, `GET /api/billing/plans.php returned HTTP 200 (got ${plansRes.status})`);
    assert(plansRes.body && plansRes.body.success, 'Response indicates success');
    assert(Array.isArray(plansRes.body.plans), 'Returned plans array');

    const apiStarter = plansRes.body.plans.find(p => p.slug === 'starter');
    const apiPro = plansRes.body.plans.find(p => p.slug === 'pro');
    const apiEnterprise = plansRes.body.plans.find(p => p.slug === 'enterprise');

    assert(apiStarter && apiStarter.gst_rate_percent !== undefined, 'Starter plan includes gst_rate_percent');
    assert(parseFloat(apiStarter.gst_rate_percent) === 18.00, 'Starter API gst_rate_percent is 18.00');
    assert(apiPro && parseFloat(apiPro.gst_rate_percent) === 18.00, 'Pro API gst_rate_percent is 18.00');
    assert(apiEnterprise && parseFloat(apiEnterprise.gst_rate_percent) === 18.00, 'Enterprise API gst_rate_percent is 18.00');

    // -------------------------------------------------------------------------
    // TEST SECTION 4: Super Admin Plan Configuration API & GST Editing
    // -------------------------------------------------------------------------
    console.log('\nSECTION 4: Super Admin Edit Plan Modal & API (/api/admin/subscriptions/plans.php)');

    // 4.1 Login as Super Admin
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
    assert(setCookie && setCookie.length > 0, 'Session cookie received');
    const adminCookie = setCookie.map(c => c.split(';')[0]).join('; ');

    // 4.2 Fetch CSRF Token from session endpoint
    const csrfRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/auth/session.php',
        method: 'GET',
        headers: { 'Cookie': adminCookie }
    });
    assert(csrfRes.status === 200 && csrfRes.body.csrf_token, 'Admin CSRF token obtained');
    const csrfToken = csrfRes.body.csrf_token;

    // 4.3 GET Admin Plans
    const adminPlansRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/subscriptions/plans.php',
        method: 'GET',
        headers: { 'Cookie': adminCookie }
    });
    assert(adminPlansRes.status === 200 && adminPlansRes.body.success, 'Admin plans GET HTTP 200');
    const adminProPlan = adminPlansRes.body.plans.find(p => p.slug === 'pro');
    assert(adminProPlan && parseFloat(adminProPlan.gst_rate_percent) === 18.00, 'Admin Pro plan returns gst_rate_percent 18.00');

    // 4.4 Update Pro Plan GST Rate to 12.00%
    const update12Res = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/subscriptions/plans.php',
        method: 'POST',
        headers: {
            'Cookie': adminCookie,
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken
        }
    }, {
        plan_id: adminProPlan.id,
        name: adminProPlan.name,
        price_inr: adminProPlan.price_inr,
        yearly_price_inr: adminProPlan.yearly_price_inr,
        gst_rate_percent: 12.00,
        max_agents: adminProPlan.max_agents,
        monthly_messages_quota: adminProPlan.monthly_messages_quota,
        max_team_members: adminProPlan.max_team_members,
        kb_storage_limit_mb: adminProPlan.kb_storage_limit_mb,
        allow_widget_customization: 1,
        allow_lead_capture: 1,
        allow_human_handover: 1,
        allow_support_tickets: 1,
        allow_chat_translation: 1,
        allow_advanced_analytics: 1
    });

    assert(update12Res.status === 200, `Updating GST rate to 12% HTTP 200 (got ${update12Res.status})`);
    assert(update12Res.body.success, 'Update responded with success');
    assert(parseFloat(update12Res.body.plan.gst_rate_percent) === 12.00, 'Updated plan returns gst_rate_percent 12.00');

    // Check DB persistence
    const dbProGst12 = queryDb("SELECT gst_rate_percent FROM plans WHERE slug = 'pro';");
    assert(parseFloat(dbProGst12) === 12.00, `DB successfully saved pro.gst_rate_percent = 12.00 (got ${dbProGst12})`);

    // Verify Customer API immediately reflects the updated GST rate
    const plansCheckRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/billing/plans.php',
        method: 'GET'
    });
    const checkPro = plansCheckRes.body.plans.find(p => p.slug === 'pro');
    assert(parseFloat(checkPro.gst_rate_percent) === 12.00, 'Customer API immediately reflects dynamic 12.00% GST for Pro');

    // 4.5 Bounds Validation Tests: Negative Rate and Over 100% Rate
    const negativeRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/subscriptions/plans.php',
        method: 'POST',
        headers: {
            'Cookie': adminCookie,
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken
        }
    }, {
        plan_id: adminProPlan.id,
        name: adminProPlan.name,
        price_inr: adminProPlan.price_inr,
        yearly_price_inr: adminProPlan.yearly_price_inr,
        gst_rate_percent: -5.00,
        max_agents: adminProPlan.max_agents,
        monthly_messages_quota: adminProPlan.monthly_messages_quota,
        max_team_members: adminProPlan.max_team_members,
        kb_storage_limit_mb: adminProPlan.kb_storage_limit_mb
    });
    assert(negativeRes.status === 400, `Negative GST rate (-5%) rejected with HTTP 400 (got ${negativeRes.status})`);

    const over100Res = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/subscriptions/plans.php',
        method: 'POST',
        headers: {
            'Cookie': adminCookie,
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken
        }
    }, {
        plan_id: adminProPlan.id,
        name: adminProPlan.name,
        price_inr: adminProPlan.price_inr,
        yearly_price_inr: adminProPlan.yearly_price_inr,
        gst_rate_percent: 105.00,
        max_agents: adminProPlan.max_agents,
        monthly_messages_quota: adminProPlan.monthly_messages_quota,
        max_team_members: adminProPlan.max_team_members,
        kb_storage_limit_mb: adminProPlan.kb_storage_limit_mb
    });
    assert(over100Res.status === 400, `Over 100% GST rate (105%) rejected with HTTP 400 (got ${over100Res.status})`);

    // Reset Pro plan back to 18.00%
    await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/subscriptions/plans.php',
        method: 'POST',
        headers: {
            'Cookie': adminCookie,
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken
        }
    }, {
        plan_id: adminProPlan.id,
        name: adminProPlan.name,
        price_inr: adminProPlan.price_inr,
        yearly_price_inr: adminProPlan.yearly_price_inr,
        gst_rate_percent: 18.00,
        max_agents: adminProPlan.max_agents,
        monthly_messages_quota: adminProPlan.monthly_messages_quota,
        max_team_members: adminProPlan.max_team_members,
        kb_storage_limit_mb: adminProPlan.kb_storage_limit_mb,
        allow_widget_customization: 1,
        allow_lead_capture: 1,
        allow_human_handover: 1,
        allow_support_tickets: 1,
        allow_chat_translation: 1,
        allow_advanced_analytics: 1
    });
    const dbProGst18 = queryDb("SELECT gst_rate_percent FROM plans WHERE slug = 'pro';");
    assert(parseFloat(dbProGst18) === 18.00, 'Pro plan cleanly reset to 18.00%');

    // -------------------------------------------------------------------------
    // TEST SECTION 5: Dynamic Inclusive GST Calculation Formula
    // -------------------------------------------------------------------------
    console.log('\nSECTION 5: Mathematical Inclusive Tax Calculation Verification');

    function calculateInclusiveGst(gross, rate) {
        const base = rate > 0 ? +(gross / (1 + (rate / 100))).toFixed(2) : gross;
        const tax = +(gross - base).toFixed(2);
        const total = +(base + tax).toFixed(2);
        return { gross, rate, base, tax, total };
    }

    // 5.1 Pro plan at 18%: 2499.00
    const calcPro18 = calculateInclusiveGst(2499.00, 18.00);
    assert(calcPro18.base === 2117.80, `Pro 18% base amount is 2117.80 (got ${calcPro18.base})`);
    assert(calcPro18.tax === 381.20, `Pro 18% tax amount is 381.20 (got ${calcPro18.tax})`);
    assert(calcPro18.total === 2499.00, `Pro 18% Base + Tax equals Total (2117.80 + 381.20 = ${calcPro18.total})`);

    // 5.2 Pro plan at 12%: 2499.00
    const calcPro12 = calculateInclusiveGst(2499.00, 12.00);
    assert(calcPro12.base === 2231.25, `Pro 12% base amount is 2231.25 (got ${calcPro12.base})`);
    assert(calcPro12.tax === 267.75, `Pro 12% tax amount is 267.75 (got ${calcPro12.tax})`);
    assert(calcPro12.total === 2499.00, `Pro 12% Base + Tax equals Total (2231.25 + 267.75 = ${calcPro12.total})`);

    // 5.3 Pro plan at 5%: 2499.00
    const calcPro5 = calculateInclusiveGst(2499.00, 5.00);
    assert(calcPro5.base === 2380.00, `Pro 5% base amount is 2380.00 (got ${calcPro5.base})`);
    assert(calcPro5.tax === 119.00, `Pro 5% tax amount is 119.00 (got ${calcPro5.tax})`);
    assert(calcPro5.total === 2499.00, `Pro 5% Base + Tax equals Total (2380.00 + 119.00 = ${calcPro5.total})`);

    // 5.4 Free / Zero tax: 2499.00 at 0%
    const calcPro0 = calculateInclusiveGst(2499.00, 0.00);
    assert(calcPro0.base === 2499.00, `0% GST base amount equals gross (2499.00)`);
    assert(calcPro0.tax === 0.00, `0% GST tax amount is 0.00`);
    assert(calcPro0.total === 2499.00, `0% GST Base + Tax equals Total (2499.00)`);

    // 5.5 Starter plan at 18%: 1999.00
    const calcStarter18 = calculateInclusiveGst(1999.00, 18.00);
    assert(calcStarter18.base === 1694.07, `Starter 18% base amount is 1694.07 (got ${calcStarter18.base})`);
    assert(calcStarter18.tax === 304.93, `Starter 18% tax amount is 304.93 (got ${calcStarter18.tax})`);
    assert(calcStarter18.total === 1999.00, `Starter 18% Base + Tax equals Total (1694.07 + 304.93 = ${calcStarter18.total})`);

    // 5.6 Enterprise plan at 18%: 7999.00
    const calcEnterprise18 = calculateInclusiveGst(7999.00, 18.00);
    assert(calcEnterprise18.base === 6778.81, `Enterprise 18% base amount is 6778.81 (got ${calcEnterprise18.base})`);
    assert(calcEnterprise18.tax === 1220.19, `Enterprise 18% tax amount is 1220.19 (got ${calcEnterprise18.tax})`);
    assert(calcEnterprise18.total === 7999.00, `Enterprise 18% Base + Tax equals Total (6778.81 + 1220.19 = ${calcEnterprise18.total})`);

    // -------------------------------------------------------------------------
    // TEST SECTION 6: Backend Invoice Creation & Historical Immutability
    // -------------------------------------------------------------------------
    console.log('\nSECTION 6: Backend Invoice Generation & Historical Immutability');

    const phpRunOutput = execSync(`docker exec -i ai-chatbot-php-1 php /var/www/html/tests/verify_invoice_gst.php`, { encoding: 'utf8' }).trim();
    let invoiceTestResult = null;
    try {
        invoiceTestResult = JSON.parse(phpRunOutput);
    } catch (e) {
        console.error('PHP Output was not valid JSON:', phpRunOutput);
        throw e;
    }

    assert(invoiceTestResult.success, 'verifyPayment created invoice successfully');
    assert(invoiceTestResult.tax_rate_percent === 12.00, `Invoice saved configured tax_rate_percent = 12.00 (got ${invoiceTestResult.tax_rate_percent})`);
    assert(invoiceTestResult.amount_inr === 2231.25, `Invoice base amount_inr is 2231.25 (got ${invoiceTestResult.amount_inr})`);
    assert(invoiceTestResult.tax_inr === 267.75, `Invoice tax_inr is 267.75 (got ${invoiceTestResult.tax_inr})`);
    assert(invoiceTestResult.total_inr === 2499.00, `Invoice total_inr is 2499.00 (got ${invoiceTestResult.total_inr})`);
    assert(+(invoiceTestResult.amount_inr + invoiceTestResult.tax_inr).toFixed(2) === invoiceTestResult.total_inr, 'Base Amount + Tax Amount exactly equals Total Paid');

    // Historical immutability check
    assert(invoiceTestResult.after_plan_update.tax_rate_percent === 12.00, 'Historical invoice preserved 12% tax rate after plan was updated to 18%');
    assert(invoiceTestResult.after_plan_update.amount_inr === 2231.25, 'Historical invoice preserved base amount 2231.25');
    assert(invoiceTestResult.after_plan_update.tax_inr === 267.75, 'Historical invoice preserved tax amount 267.75');

    // -------------------------------------------------------------------------
    // TEST SECTION 7: Invoice HTML Render Dynamic Tax
    // -------------------------------------------------------------------------
    console.log('\nSECTION 7: Invoice HTML Rendering Dynamic Tax Label');

    // Need a customer session to view /api/billing/invoice.php?id=<invoice_id>
    // Login as a user of organization 1
    const userLoginRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/auth/login.php',
        method: 'POST',
        headers: { 'Content-Type': 'application/json' }
    }, {
        email: 'taruun93@gmail.com', // taruun93 is also user #1 of org #1
        password: 'Password123!'
    });

    assert(userLoginRes.status === 200, `Customer login HTTP 200 (got ${userLoginRes.status})`);
    const userCookie = userLoginRes.headers['set-cookie'].map(c => c.split(';')[0]).join('; ');

    // 7.1 Verify JSON format
    const invoiceJsonRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: `/api/billing/invoice.php?id=${invoiceTestResult.invoice_id}&format=json`,
        method: 'GET',
        headers: { 'Cookie': userCookie }
    });
    assert(invoiceJsonRes.status === 200 && invoiceJsonRes.body.success, 'GET invoice JSON format HTTP 200');
    assert(invoiceJsonRes.body.invoice.tax_rate_percent === 12.00, 'Invoice JSON includes tax_rate_percent = 12.00');
    assert(invoiceJsonRes.body.invoice.amount_inr === 2231.25, 'Invoice JSON includes base amount_inr = 2231.25');
    assert(invoiceJsonRes.body.invoice.tax_inr === 267.75, 'Invoice JSON includes tax_inr = 267.75');
    assert(invoiceJsonRes.body.invoice.total_inr === 2499.00, 'Invoice JSON includes total_inr = 2499.00');

    // 7.2 Verify HTML format
    const invoiceHtmlRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: `/api/billing/invoice.php?id=${invoiceTestResult.invoice_id}&format=html`,
        method: 'GET',
        headers: { 'Cookie': userCookie }
    });

    assert(invoiceHtmlRes.status === 200, `GET invoice HTML HTTP 200 (got ${invoiceHtmlRes.status})`);
    const invoiceHtml = invoiceHtmlRes.body;
    assert(typeof invoiceHtml === 'string', 'Invoice HTML response received');
    assert(invoiceHtml.includes('GST (12% inclusive):'), `Invoice HTML rendered dynamic "GST (12% inclusive):" label`);
    assert(invoiceHtml.includes('2,231.25'), 'Invoice HTML displays correct base subtotal ₹2,231.25');
    assert(invoiceHtml.includes('267.75'), 'Invoice HTML displays correct tax amount ₹267.75');
    assert(invoiceHtml.includes('2,499.00'), 'Invoice HTML displays total paid ₹2,499.00');

    // Clean up test invoice and payment
    queryDb(`DELETE FROM billing_invoices WHERE id = ${invoiceTestResult.invoice_id};`);
    queryDb(`DELETE FROM billing_payments WHERE id = ${invoiceTestResult.payment_id};`);

    // -------------------------------------------------------------------------
    // TEST SECTION 8: Super Admin Tenant Management Override Context
    // -------------------------------------------------------------------------
    console.log('\nSECTION 8: Super Admin Tenant Management Plan Override Context');

    const adminTenantsRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/tenants/index.php',
        method: 'GET',
        headers: { 'Cookie': adminCookie }
    });
    assert(adminTenantsRes.status === 200 && adminTenantsRes.body.success, 'Admin tenants GET HTTP 200');
    assert(Array.isArray(adminTenantsRes.body.plans), 'Admin tenants returns plans array');
    const tenantPlanPro = adminTenantsRes.body.plans.find(p => p.slug === 'pro');
    assert(tenantPlanPro && tenantPlanPro.gst_rate_percent !== undefined, 'Admin tenants plans array includes gst_rate_percent');

    const adminTenantDetailRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/admin/tenants/detail.php?id=1',
        method: 'GET',
        headers: { 'Cookie': adminCookie }
    });
    assert(adminTenantDetailRes.status === 200 && adminTenantDetailRes.body.success, 'Admin tenant detail GET HTTP 200');
    assert(Array.isArray(adminTenantDetailRes.body.available_plans), 'Admin tenant detail returns available_plans');
    const detailPlanPro = adminTenantDetailRes.body.available_plans.find(p => p.slug === 'pro');
    assert(detailPlanPro && detailPlanPro.gst_rate_percent !== undefined, 'Available plans in tenant detail includes gst_rate_percent');

    // -------------------------------------------------------------------------
    // SUMMARY
    // -------------------------------------------------------------------------
    console.log('\n========================================================================');
    console.log(`ALL TESTS COMPLETED: ${passedTests}/${totalTests} PASSED`);
    console.log('========================================================================\n');
}

runTests().catch(err => {
    console.error('\n[FATAL ERROR]:', err);
    process.exit(1);
});
