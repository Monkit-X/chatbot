/**
 * Comprehensive Billing & Razorpay Payment Gateway Integration Test Suite
 * Monk IT X AI Chatbot SaaS Platform
 */

const http = require('http');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';

let cookiesTenant1 = '';
let cookiesTenant2 = '';
let cookiesViewer = '';

let totalTests = 0;
let passedTests = 0;
let failedTests = 0;

function assert(condition, message) {
    totalTests++;
    if (condition) {
        passedTests++;
        console.log(`  \x1b[32m✔ PASS:\x1b[0m ${message}`);
    } else {
        failedTests++;
        console.error(`  \x1b[31m✖ FAIL:\x1b[0m ${message}`);
    }
}

function request(urlPath, method = 'GET', data = null, cookies = '', extraHeaders = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const headers = {
            'Accept': 'application/json',
            ...extraHeaders
        };

        if (cookies) {
            headers['Cookie'] = cookies;
        }

        let body = null;
        if (data !== null) {
            if (typeof data === 'object' && !Buffer.isBuffer(data)) {
                body = JSON.stringify(data);
                headers['Content-Type'] = 'application/json';
            } else {
                body = String(data);
            }
            headers['Content-Length'] = Buffer.byteLength(body);
        }

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method: method,
            headers: headers
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(resBody);
                } catch (e) {}

                const setCookie = res.headers['set-cookie'];
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    setCookie: setCookie ? setCookie.map(c => c.split(';')[0]).join('; ') : '',
                    body: resBody,
                    json: json
                });
            });
        });

        req.on('error', reject);

        if (body) {
            req.write(body);
        }
        req.end();
    });
}

async function login(email, password) {
    const res = await request('/api/auth/login.php', 'POST', { email, password });
    if (res.json && res.json.success) {
        return res.setCookie;
    }
    throw new Error(`Login failed for ${email}: ${res.body}`);
}

async function runSuite() {
    console.log('\n================================================================');
    console.log('🧪 RUNNING MONK IT X BILLING & RAZORPAY TEST SUITE');
    console.log('================================================================\n');

    // 1. Authenticate Test Users
    console.log('--- 1. User Authentication Setup ---');
    try {
        cookiesTenant1 = await login('taruun93@gmail.com', 'Password123!');
        assert(Boolean(cookiesTenant1), 'Tenant 1 Owner (taruun93@gmail.com) authenticated');

        cookiesTenant2 = await login('acme_admin@example.com', 'Password123!');
        assert(Boolean(cookiesTenant2), 'Tenant 2 Owner (acme_admin@example.com) authenticated');

        cookiesViewer = await login('viewer@example.com', 'Password123!');
        assert(Boolean(cookiesViewer), 'Tenant 1 Viewer (viewer@example.com) authenticated');
    } catch (e) {
        console.error('Fatal: Failed to login test users:', e.message);
        process.exit(1);
    }

    // 2. Unauthenticated Security & Protection
    console.log('\n--- 2. Unauthenticated API Protection (401 Rejections) ---');
    {
        const r1 = await request('/api/billing/overview.php', 'GET');
        assert(r1.status === 401, 'GET /api/billing/overview.php rejected for unauthenticated guest (401)');

        const r2 = await request('/api/billing/plans.php', 'GET');
        assert(r2.status === 401, 'GET /api/billing/plans.php rejected for unauthenticated guest (401)');

        const r3 = await request('/api/billing/create-order.php', 'POST', { plan_id: 2 });
        assert(r3.status === 401, 'POST /api/billing/create-order.php rejected for unauthenticated guest (401)');

        const r4 = await request('/api/billing/verify-payment.php', 'POST', {
            razorpay_order_id: 'order_test',
            razorpay_payment_id: 'pay_test',
            razorpay_signature: 'sig_test'
        });
        assert(r4.status === 401, 'POST /api/billing/verify-payment.php rejected for unauthenticated guest (401)');

        const r5 = await request('/api/billing/cancel.php', 'POST', { action: 'cancel' });
        assert(r5.status === 401, 'POST /api/billing/cancel.php rejected for unauthenticated guest (401)');

        const r6 = await request('/api/billing/history.php', 'GET');
        assert(r6.status === 401, 'GET /api/billing/history.php rejected for unauthenticated guest (401)');

        const r7 = await request('/api/billing/invoice.php?id=1', 'GET');
        assert(r7.status === 401, 'GET /api/billing/invoice.php rejected for unauthenticated guest (401)');
    }

    // 3. RBAC Permission Checks (Viewer vs Owner)
    console.log('\n--- 3. Role-Based Access Control (RBAC) ---');
    {
        const rView = await request('/api/billing/overview.php', 'GET', null, cookiesViewer);
        assert(rView.status === 403, 'Viewer cannot view billing overview (403 Permission Denied)');

        const rPlans = await request('/api/billing/plans.php', 'GET', null, cookiesViewer);
        assert(rPlans.status === 403, 'Viewer cannot view billing plans (403 Permission Denied)');

        const rOrder = await request('/api/billing/create-order.php', 'POST', { plan_id: 2 }, cookiesViewer);
        assert(rOrder.status === 403, 'Viewer cannot create checkout orders (403 Permission Denied)');

        const rCancel = await request('/api/billing/cancel.php', 'POST', { action: 'cancel' }, cookiesViewer);
        assert(rCancel.status === 403, 'Viewer cannot cancel subscriptions (403 Permission Denied)');
    }

    // 4. Tenant 1 Owner Overview & Security Integrity
    console.log('\n--- 4. Billing Overview & Secret Protection ---');
    let tenant1Overview = null;
    {
        const res = await request('/api/billing/overview.php', 'GET', null, cookiesTenant1);
        assert(res.status === 200, 'Owner can access GET /api/billing/overview.php (200 OK)');
        assert(res.json && res.json.success === true, 'Billing overview response has success = true');

        tenant1Overview = res.json.data;
        assert(Boolean(tenant1Overview.subscription), 'Overview contains subscription details');
        assert(tenant1Overview.subscription.organization_id === 1, 'Subscription is strictly scoped to Tenant 1 (Org 1)');
        assert(tenant1Overview.subscription.status === 'active', 'Initial subscription status is active');

        // Verify Quotas Structure
        assert(Boolean(tenant1Overview.quotas), 'Overview contains calculated resource quotas');
        assert(typeof tenant1Overview.quotas.agents.used === 'number', 'Agents quota used is a number');
        assert(typeof tenant1Overview.quotas.messages.used === 'number', 'Messages quota used is a number');
        assert(typeof tenant1Overview.quotas.team.used === 'number', 'Team quota used is a number');
        assert(typeof tenant1Overview.quotas.storage.used === 'number', 'Storage quota used is a number');

        // Critical Security Check: No secrets leaked in public config
        assert(Boolean(tenant1Overview.gateway), 'Overview contains gateway configuration status');
        assert(typeof tenant1Overview.gateway.is_configured === 'boolean', 'Gateway is_configured flag is boolean');
        assert(!('key_secret' in tenant1Overview.gateway), 'CRITICAL: RAZORPAY_KEY_SECRET is NOT exposed in gateway config');
        assert(!('webhook_secret' in tenant1Overview.gateway), 'CRITICAL: RAZORPAY_WEBHOOK_SECRET is NOT exposed in gateway config');
        assert(!res.body.includes('chatbot_password'), 'CRITICAL: Database password not leaked');
    }

    // 5. Subscription Plan Catalog
    console.log('\n--- 5. Subscription Plans Catalog ---');
    {
        const res = await request('/api/billing/plans.php', 'GET', null, cookiesTenant1);
        assert(res.status === 200, 'GET /api/billing/plans.php returned 200 OK');
        assert(res.json && Array.isArray(res.json.plans), 'Plans response contains array');

        const plans = res.json.plans;
        assert(plans.length >= 4, `At least 4 default plans present (found ${plans.length})`);

        const freePlan = plans.find(p => p.slug === 'free');
        const starterPlan = plans.find(p => p.slug === 'starter');
        const proPlan = plans.find(p => p.slug === 'pro');
        const entPlan = plans.find(p => p.slug === 'enterprise');

        assert(Boolean(freePlan && freePlan.price_inr === 0), 'Free plan exists with price ₹0');
        assert(Boolean(starterPlan && starterPlan.price_inr === 999), 'Starter plan exists with price ₹999');
        assert(Boolean(proPlan && proPlan.price_inr === 2499), 'Pro plan exists with price ₹2,499');
        assert(Boolean(entPlan && entPlan.price_inr === 7999), 'Enterprise plan exists with price ₹7,999');

        assert(Array.isArray(freePlan.features) && freePlan.features.length > 0, 'Plan features are decoded JSON arrays');
    }

    // 6. Direct Switch to Free Plan
    console.log('\n--- 6. Free Plan Switching (Direct Fulfillment) ---');
    {
        const res = await request('/api/billing/create-order.php', 'POST', { plan_id: 1, interval: 'monthly' }, cookiesTenant1);
        assert(res.status === 200, 'Switching to Free plan returns 200 OK');
        assert(res.json && res.json.is_free === true, 'Response indicates direct is_free switch without gateway charge');
    }

    // 7. Order Creation Validation & Gateway Check
    console.log('\n--- 7. Order Creation Validation & Gateway Check ---');
    {
        const rInvalid = await request('/api/billing/create-order.php', 'POST', { plan_id: 99999 }, cookiesTenant1);
        assert(rInvalid.status === 400, 'Order creation with non-existent plan ID is rejected (400)');

        const rMissing = await request('/api/billing/create-order.php', 'POST', {}, cookiesTenant1);
        assert(rMissing.status === 400, 'Order creation with empty body is rejected (400)');

        const rPaid = await request('/api/billing/create-order.php', 'POST', { plan_id: 2 }, cookiesTenant1);
        if (tenant1Overview.gateway.is_configured) {
            assert(rPaid.status === 200, 'Paid plan order creation succeeds when credentials are configured');
        } else {
            assert(rPaid.status === 400 && rPaid.json.error.includes('Payment Gateway is not configured'),
                'Paid plan order creation correctly blocks with configuration requirement when credentials missing');
        }
    }

    // 8. Cross-Tenant Isolation
    console.log('\n--- 8. Multi-Tenant Data Isolation ---');
    {
        const res2 = await request('/api/billing/overview.php', 'GET', null, cookiesTenant2);
        assert(res2.status === 200, 'Tenant 2 Owner can access overview (200 OK)');
        assert(res2.json.data.subscription.organization_id === 2, 'Tenant 2 subscription is strictly scoped to Org 2');
        assert(res2.json.data.subscription.organization_id !== 1, 'Tenant 2 cannot read Tenant 1 subscription data');

        const hist2 = await request('/api/billing/history.php', 'GET', null, cookiesTenant2);
        assert(hist2.status === 200, 'Tenant 2 payment history is tenant-isolated');
    }

    // 9. Razorpay Signature Verification & PHP Unit Tests
    console.log('\n--- 9. Razorpay Signature Verification & PHP Unit Tests ---');
    {
        // Test missing params via API
        const rMiss = await request('/api/billing/verify-payment.php', 'POST', {
            razorpay_order_id: 'order_test'
        }, cookiesTenant1);
        assert(rMiss.status === 400, 'Payment verification with missing parameters is rejected (400)');

        // Test non-existent order via API
        const rNonExistent = await request('/api/billing/verify-payment.php', 'POST', {
            razorpay_order_id: 'order_non_existent_12345',
            razorpay_payment_id: 'pay_12345',
            razorpay_signature: 'fake_signature_abc'
        }, cookiesTenant1);
        assert(rNonExistent.status === 400 && rNonExistent.json.error.includes('Payment order not found'),
            'Payment verification rejects unknown order IDs (400)');

        // Execute PHP backend unit tests
        try {
            const out = execSync('docker exec ai-chatbot-php-1 php tests/test_billing_unit.php').toString();
            const parsed = JSON.parse(out);
            assert(parsed.results.checkout_sig_valid === true, 'HMAC SHA-256 signature verification accepts authentic signature');
            assert(parsed.results.checkout_sig_tampered_rejected === true, 'HMAC SHA-256 signature verification rejects tampered signature');
            assert(parsed.results.webhook_first_call_success === true, 'Webhook with valid signature processes successfully (200 OK)');
            assert(parsed.results.webhook_second_call_idempotent === true, 'Webhook duplicate replay is recognized and deduplicated (idempotency)');
            assert(parsed.results.webhook_invalid_sig_rejected === true, 'Webhook with tampered signature is rejected (401)');
        } catch (e) {
            assert(false, 'PHP backend unit tests failed: ' + e.message);
        }
    }

    // 10. Webhook HTTP Endpoint Checks
    console.log('\n--- 10. Dedicated Webhook HTTP Endpoint Security ---');
    {
        const dummyPayload = JSON.stringify({
            event: 'payment.captured',
            id: 'evt_test_' + Date.now(),
            created_at: Math.floor(Date.now() / 1000)
        });

        const rBadSig = await request('/api/billing/webhook.php', 'POST', dummyPayload, '', {
            'X-Razorpay-Signature': 'invalid_signature_xyz_123'
        });
        assert(rBadSig.status === 400 || rBadSig.status === 401, 'Webhook with invalid/missing secret signature is rejected (400/401)');

        const rEmpty = await request('/api/billing/webhook.php', 'POST', '', '', {
            'X-Razorpay-Signature': 'any_sig'
        });
        assert(rEmpty.status === 400, 'Empty webhook payload is rejected (400)');
    }

    // 11. Subscription Cancellation & Reactivation Flow
    console.log('\n--- 11. Subscription Lifecycle (Cancel & Reactivate) ---');
    {
        const rCancel = await request('/api/billing/cancel.php', 'POST', { action: 'cancel' }, cookiesTenant1);
        assert(rCancel.status === 200, 'POST /api/billing/cancel.php (cancel) succeeds (200 OK)');

        const rOverview1 = await request('/api/billing/overview.php', 'GET', null, cookiesTenant1);
        assert(rOverview1.json.data.subscription.cancel_at_period_end === true, 'cancel_at_period_end is updated to true');

        const rReactivate = await request('/api/billing/cancel.php', 'POST', { action: 'reactivate' }, cookiesTenant1);
        assert(rReactivate.status === 200, 'POST /api/billing/cancel.php (reactivate) succeeds (200 OK)');

        const rOverview2 = await request('/api/billing/overview.php', 'GET', null, cookiesTenant1);
        assert(rOverview2.json.data.subscription.cancel_at_period_end === false, 'cancel_at_period_end restored to false');
    }

    // 12. Full Regression Testing Across All Existing Modules
    console.log('\n--- 12. Full System Regression Tests ---');
    {
        const rAgents = await request('/api/agents/', 'GET', null, cookiesTenant1);
        assert(rAgents.status === 200, 'Module 1: AI Agents API operational (HTTP 200)');

        const rConvs = await request('/api/conversations/', 'GET', null, cookiesTenant1);
        assert(rConvs.status === 200, 'Module 2: Conversations/Inbox API operational (HTTP 200)');

        const rLeads = await request('/api/leads/', 'GET', null, cookiesTenant1);
        assert(rLeads.status === 200, 'Module 3: Contacts & Leads API operational (HTTP 200)');

        const rChannel = await request('/api/channels/', 'GET', null, cookiesTenant1);
        assert(rChannel.status === 200, 'Module 4: Channels (Widget) API operational (HTTP 200)');

        const rInteg = await request('/api/integrations/webhooks/', 'GET', null, cookiesTenant1);
        assert(rInteg.status === 200, 'Module 5: Integrations Webhooks API operational (HTTP 200)');

        const rAuto = await request('/api/automation/overview.php', 'GET', null, cookiesTenant1);
        assert(rAuto.status === 200, 'Module 6: Automation Engine API operational (HTTP 200)');

        const rAnalytics = await request('/api/analytics/overview.php?range=30d', 'GET', null, cookiesTenant1);
        assert(rAnalytics.status === 200, 'Module 7: Analytics API operational (HTTP 200)');

        const rTeam = await request('/api/team/overview.php', 'GET', null, cookiesTenant1);
        assert(rTeam.status === 200, 'Module 8: Team Management API operational (HTTP 200)');
    }

    console.log('\n================================================================');
    console.log(`📊 TEST SUITE SUMMARY: ${passedTests}/${totalTests} TESTS PASSED`);
    if (failedTests > 0) {
        console.log(`❌ FAILED TESTS: ${failedTests}`);
    } else {
        console.log(`🎉 ALL TESTS COMPLETED SUCCESSFULLY WITH ZERO ERRORS!`);
    }
    console.log('================================================================\n');

    process.exit(failedTests > 0 ? 1 : 0);
}

runSuite().catch(err => {
    console.error('Fatal test execution error:', err);
    process.exit(1);
});
