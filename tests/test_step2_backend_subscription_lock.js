/**
 * Step 2 Automated Verification Suite — Backend Subscription Expiry Access Lock
 *
 * Verifies all 17 conditions:
 * 1. Active paid customer — protected APIs return normal HTTP 200 responses.
 * 2. Active trial customer — protected APIs return normal HTTP 200 responses.
 * 3. Expired paid customer — protected APIs return HTTP 403 (SUBSCRIPTION_EXPIRED).
 * 4. Expired trial customer — protected APIs return HTTP 403 (SUBSCRIPTION_EXPIRED).
 * 5. No-plan organization — protected APIs return HTTP 403 (SUBSCRIPTION_EXPIRED).
 * 6. Suspended organization — protected APIs return HTTP 403 (SUBSCRIPTION_EXPIRED).
 * 7. Deleted organization — protected APIs return HTTP 403 (SUBSCRIPTION_EXPIRED).
 * 8. Canceled paid subscription with future period end — access remains operational.
 * 9. Canceled paid subscription at period end — access is blocked.
 * 10. Failed payment — access remains blocked.
 * 11. Pending payment — access remains blocked.
 * 12. Verified payment — same organization becomes operational (HTTP 200).
 * 13. Billing APIs remain accessible while expired.
 * 14. Authentication and logout remain functional.
 * 15. Razorpay webhook remains functional.
 * 16. Cross-tenant requests remain rejected.
 * 17. Public widget behavior remains protected by existing entitlement checks.
 */

const http = require('http');
const { execSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const BASE_URL = 'http://127.0.0.1:8080';
let totalTests = 0;
let passedTests = 0;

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

function queryDb(sql) {
    const escapedSql = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escapedSql}"`;
    return execSync(cmd, { encoding: 'utf8' }).trim();
}

function execDb(sql) {
    const escapedSql = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escapedSql}"`;
    execSync(cmd, { stdio: 'ignore' });
}

function requestRaw(method, pathUrl, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, BASE_URL);
        const reqHeaders = { ...headers };
        let bodyStr = null;
        if (body) {
            bodyStr = typeof body === 'string' ? body : JSON.stringify(body);
            if (!reqHeaders['Content-Type']) {
                reqHeaders['Content-Type'] = 'application/json';
            }
            reqHeaders['Content-Length'] = Buffer.byteLength(bodyStr);
        }

        const req = http.request(url, { method, headers: reqHeaders }, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(data);
                } catch (_) {
                    json = data;
                }
                const cookies = res.headers['set-cookie'] || [];
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies,
                    body: json,
                    rawText: data
                });
            });
        });

        req.on('error', reject);
        if (bodyStr) req.write(bodyStr);
        req.end();
    });
}

async function loginUser(email, password = 'Password123!') {
    const res = await requestRaw('POST', '/api/auth/login.php', { email, password });
    if (res.status !== 200 || !res.body.success) {
        throw new Error(`Login failed for ${email}: ${JSON.stringify(res.body)}`);
    }
    const cookieHeader = res.cookies.map(c => c.split(';')[0]).join('; ');
    return { cookieHeader, user: res.body.user, org: res.body.organization, csrfToken: res.body.csrf_token || '' };
}

async function runStep2TestSuite() {
    console.log('========================================================================');
    console.log('STEP 2 — BACKEND SUBSCRIPTION EXPIRY ACCESS LOCK TEST SUITE');
    console.log('========================================================================\n');

    // Setup dedicated test organization & user
    const testOrgName = 'Step2 Expiry Test Org';
    const testEmail = 'step2_expiry_tester@example.com';
    const testPassword = 'Password123!';
    const testPasswordHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${testPassword}', PASSWORD_BCRYPT);"`).toString().trim();

    // Clean up any previous test org/user
    execDb(`DELETE FROM users WHERE email = '${testEmail}';`);
    execDb(`DELETE FROM organizations WHERE name = '${testOrgName}';`);

    // Create test organization
    execDb(`INSERT INTO organizations (name, slug, status, trial_used, onboarding_completed, created_at, updated_at) VALUES ('${testOrgName}', 'step2-expiry-test', 'active', 0, 1, NOW(), NOW());`);
    const orgIdStr = queryDb(`SELECT id FROM organizations WHERE name = '${testOrgName}' LIMIT 1;`).split('\n')[1].trim();
    const testOrgId = parseInt(orgIdStr, 10);

    // Create test user
    execDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('Step2 Tester', '${testEmail}', '${testPasswordHash}', 'active', NOW(), NOW(), NOW());`);
    const userIdStr = queryDb(`SELECT id FROM users WHERE email = '${testEmail}' LIMIT 1;`).split('\n')[1].trim();
    const testUserId = parseInt(userIdStr, 10);

    // Link user as organization Owner (role_id = 1)
    execDb(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at) VALUES (${testOrgId}, ${testUserId}, 1, NOW());`);

    // Create test bot and active public API key for this organization
    const botSlug = 'step2-test-bot-' + Date.now();
    execDb(`INSERT INTO bots (organization_id, user_id, name, slug, status, created_at, updated_at) VALUES (${testOrgId}, ${testUserId}, 'Test Expiry Bot', '${botSlug}', 'active', NOW(), NOW());`);
    const botIdStr = queryDb(`SELECT id FROM bots WHERE organization_id = ${testOrgId} LIMIT 1;`).split('\n')[1].trim();
    const testBotId = parseInt(botIdStr, 10);
    const testBotApiKey = 'pk_live_step2_' + Date.now();
    execDb(`INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (${testBotId}, '${testBotApiKey}', 'active', NOW());`);

    console.log(`Initialized Test Environment: Org ID ${testOrgId}, User ID ${testUserId}, Bot ID ${testBotId}`);

    try {
        // Authenticate test user
        let session = await loginUser(testEmail);
        let authHeader = { 'Cookie': session.cookieHeader, 'X-CSRF-Token': session.csrfToken };

        // Helper to test protected endpoints
        async function testProtectedEndpoint(endpoint, method = 'GET', body = null) {
            return await requestRaw(method, endpoint, body, authHeader);
        }

        // -----------------------------------------------------------------
        // Condition 1: Active Paid Customer (Enterprise)
        // -----------------------------------------------------------------
        console.log('\n--- Condition 1: Active Paid Customer ---');
        execDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${testOrgId};`);
        execDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at) VALUES (${testOrgId}, 4, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), 0, NOW(), NOW());`);

        let resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 200, 'Active paid customer: GET /api/agents/ returns HTTP 200');
        assert(resAgents.body.success === true, 'Active paid customer: Agents listing returns success: true');

        let resConvos = await testProtectedEndpoint('/api/conversations/');
        assert(resConvos.status === 200, 'Active paid customer: GET /api/conversations/ returns HTTP 200');

        let resKnowledge = await testProtectedEndpoint(`/api/knowledge/?bot_id=${testBotId}`);
        assert(resKnowledge.status === 200, 'Active paid customer: GET /api/knowledge/ returns HTTP 200');

        let resAnalytics = await testProtectedEndpoint('/api/analytics/overview.php');
        assert(resAnalytics.status === 200, 'Active paid customer: GET /api/analytics/overview.php returns HTTP 200');

        // -----------------------------------------------------------------
        // Condition 2: Active Trial Customer (72-hour trial with future ends_at)
        // -----------------------------------------------------------------
        console.log('\n--- Condition 2: Active Trial Customer ---');
        execDb(`UPDATE organization_subscriptions SET plan_id = 1, status = 'trialing', trial_activated_at = NOW(), trial_ends_at = DATE_ADD(NOW(), INTERVAL 48 HOUR), cancel_at_period_end = 0 WHERE organization_id = ${testOrgId};`);
        execDb(`UPDATE organizations SET trial_used = 1 WHERE id = ${testOrgId};`);

        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 200, 'Active trial customer: GET /api/agents/ returns HTTP 200');

        resConvos = await testProtectedEndpoint('/api/conversations/');
        assert(resConvos.status === 200, 'Active trial customer: GET /api/conversations/ returns HTTP 200');

        // -----------------------------------------------------------------
        // Condition 3: Expired Paid Customer
        // -----------------------------------------------------------------
        console.log('\n--- Condition 3: Expired Paid Customer ---');
        execDb(`UPDATE organization_subscriptions SET plan_id = 3, status = 'expired', current_period_end = DATE_SUB(NOW(), INTERVAL 1 DAY), suspended_at = NOW(), suspension_reason = 'period_ended' WHERE organization_id = ${testOrgId};`);

        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 403, 'Expired paid customer: GET /api/agents/ returns HTTP 403');
        assert(resAgents.body.code === 'SUBSCRIPTION_EXPIRED', 'Expired paid customer: Returns code SUBSCRIPTION_EXPIRED');
        assert(resAgents.body.upgrade_required === true, 'Expired paid customer: Returns upgrade_required: true');
        assert(resAgents.body.upgrade_url === '/dashboard/billing/', 'Expired paid customer: Returns upgrade_url: /dashboard/billing/');
        assert(resAgents.body.error === 'Your subscription is expired or inactive. Please select a plan to restore dashboard access.', 'Expired paid customer: Exact error message matched');

        let resKnowledgeExpired = await testProtectedEndpoint(`/api/knowledge/?bot_id=${testBotId}`);
        assert(resKnowledgeExpired.status === 403, 'Expired paid customer: GET /api/knowledge/ returns HTTP 403');

        let resLeadsExpired = await testProtectedEndpoint('/api/leads/');
        assert(resLeadsExpired.status === 403, 'Expired paid customer: GET /api/leads/ returns HTTP 403');

        let resTeamExpired = await testProtectedEndpoint('/api/team/overview.php');
        assert(resTeamExpired.status === 403, 'Expired paid customer: GET /api/team/overview.php returns HTTP 403');

        let resSettingsExpired = await testProtectedEndpoint('/api/settings/organization.php');
        assert(resSettingsExpired.status === 403, 'Expired paid customer: GET /api/settings/organization.php returns HTTP 403');

        // -----------------------------------------------------------------
        // Condition 4: Expired Trial Customer
        // -----------------------------------------------------------------
        console.log('\n--- Condition 4: Expired Trial Customer ---');
        execDb(`UPDATE organization_subscriptions SET plan_id = 1, status = 'trialing', trial_activated_at = DATE_SUB(NOW(), INTERVAL 4 DAY), trial_ends_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE organization_id = ${testOrgId};`);

        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 403, 'Expired trial customer: GET /api/agents/ returns HTTP 403');
        assert(resAgents.body.code === 'SUBSCRIPTION_EXPIRED', 'Expired trial customer: Returns code SUBSCRIPTION_EXPIRED');

        // -----------------------------------------------------------------
        // Condition 5: No-Plan Organization
        // -----------------------------------------------------------------
        console.log('\n--- Condition 5: No-Plan Organization ---');
        execDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${testOrgId};`);

        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 403, 'No-plan organization: GET /api/agents/ returns HTTP 403');
        assert(resAgents.body.code === 'SUBSCRIPTION_EXPIRED', 'No-plan organization: Returns code SUBSCRIPTION_EXPIRED');

        // -----------------------------------------------------------------
        // Condition 6: Suspended Organization (Session Invalidated at Auth Layer)
        // -----------------------------------------------------------------
        console.log('\n--- Condition 6: Suspended Organization ---');
        execDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at) VALUES (${testOrgId}, 4, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), 0, NOW(), NOW());`);
        execDb(`UPDATE organizations SET status = 'suspended' WHERE id = ${testOrgId};`);

        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 401 || resAgents.status === 403, 'Suspended organization: GET /api/agents/ rejected with HTTP 401/403 (got ' + resAgents.status + ')');

        // -----------------------------------------------------------------
        // Condition 7: Deleted Organization (Session Invalidated at Auth Layer)
        // -----------------------------------------------------------------
        console.log('\n--- Condition 7: Deleted Organization ---');
        execDb(`UPDATE organizations SET status = 'deleted' WHERE id = ${testOrgId};`);

        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 401 || resAgents.status === 403, 'Deleted organization: GET /api/agents/ rejected with HTTP 401/403 (got ' + resAgents.status + ')');

        // Restore organization status to active and re-authenticate (previous session invalidated on suspension)
        execDb(`UPDATE organizations SET status = 'active' WHERE id = ${testOrgId};`);
        session = await loginUser(testEmail);
        authHeader = { 'Cookie': session.cookieHeader, 'X-CSRF-Token': session.csrfToken };

        // -----------------------------------------------------------------
        // Condition 8: Canceled Paid Subscription with Future Period End
        // -----------------------------------------------------------------
        console.log('\n--- Condition 8: Canceled Paid Subscription with Future Period End ---');
        execDb(`UPDATE organization_subscriptions SET plan_id = 3, status = 'canceled', cancel_at_period_end = 1, current_period_end = DATE_ADD(NOW(), INTERVAL 15 DAY) WHERE organization_id = ${testOrgId};`);

        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 200, 'Canceled paid sub (future end): GET /api/agents/ returns HTTP 200');

        resConvos = await testProtectedEndpoint('/api/conversations/');
        assert(resConvos.status === 200, 'Canceled paid sub (future end): GET /api/conversations/ returns HTTP 200');

        // -----------------------------------------------------------------
        // Condition 9: Canceled Paid Subscription at/past Period End
        // -----------------------------------------------------------------
        console.log('\n--- Condition 9: Canceled Paid Subscription at/past Period End ---');
        execDb(`UPDATE organization_subscriptions SET plan_id = 3, status = 'canceled', cancel_at_period_end = 1, current_period_end = DATE_SUB(NOW(), INTERVAL 10 SECOND) WHERE organization_id = ${testOrgId};`);

        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 403, 'Canceled paid sub (past end): GET /api/agents/ returns HTTP 403');
        assert(resAgents.body.code === 'SUBSCRIPTION_EXPIRED', 'Canceled paid sub (past end): Returns code SUBSCRIPTION_EXPIRED');

        // -----------------------------------------------------------------
        // Condition 10: Failed Payment (remains locked)
        // -----------------------------------------------------------------
        console.log('\n--- Condition 10: Failed Payment ---');
        // Expired subscription remains expired
        execDb(`UPDATE organization_subscriptions SET status = 'expired' WHERE organization_id = ${testOrgId};`);
        execDb(`INSERT INTO billing_payments (organization_id, user_id, plan_id, amount_paise, currency, billing_interval, status, razorpay_order_id, razorpay_payment_id, error_code, error_description, created_at, updated_at) VALUES (${testOrgId}, ${testUserId}, 3, 249900, 'INR', 'monthly', 'failed', 'order_failed_test_10', 'pay_failed_test_10', 'BAD_SIGNATURE', 'Signature mismatch', NOW(), NOW());`);

        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 403, 'Failed payment: Protected API remains locked (HTTP 403)');
        assert(resAgents.body.code === 'SUBSCRIPTION_EXPIRED', 'Failed payment: Returns code SUBSCRIPTION_EXPIRED');

        // -----------------------------------------------------------------
        // Condition 11: Pending Payment (order created, not captured)
        // -----------------------------------------------------------------
        console.log('\n--- Condition 11: Pending Payment ---');
        execDb(`INSERT INTO billing_payments (organization_id, user_id, plan_id, amount_paise, currency, billing_interval, status, razorpay_order_id, created_at, updated_at) VALUES (${testOrgId}, ${testUserId}, 3, 249900, 'INR', 'monthly', 'created', 'order_pending_test_11', NOW(), NOW());`);

        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 403, 'Pending payment: Protected API remains locked (HTTP 403)');
        assert(resAgents.body.code === 'SUBSCRIPTION_EXPIRED', 'Pending payment: Returns code SUBSCRIPTION_EXPIRED');

        // -----------------------------------------------------------------
        // Condition 12: Verified Payment (Restores Operational Access to Same Org)
        // -----------------------------------------------------------------
        console.log('\n--- Condition 12: Verified Payment ---');
        // Create an order via API first
        const csrfToken = (await requestRaw('GET', '/api/auth/session.php', null, authHeader)).body.csrf_token;
        const createOrderRes = await requestRaw('POST', '/api/billing/create-order.php', {
            plan_id: 3, // Pro
            interval: 'monthly'
        }, {
            ...authHeader,
            'X-CSRF-Token': csrfToken
        });
        assert(createOrderRes.status === 200, 'POST /api/billing/create-order.php returns HTTP 200');
        const razorpayOrderId = createOrderRes.body.order_id;
        assert(Boolean(razorpayOrderId), 'Order ID received from Razorpay order creation');

        // Load Razorpay keys from .env
        const envContent = fs.readFileSync(path.join(__dirname, '../.env'), 'utf8');
        const keySecretMatch = envContent.match(/RAZORPAY_KEY_SECRET=([^\r\n]+)/);
        const keySecret = keySecretMatch ? keySecretMatch[1].trim() : 'JuebRnU5QldsMqnY3ocqKEyT';

        const fakePaymentId = 'pay_step2_verified_' + Date.now();
        const sigPayload = razorpayOrderId + '|' + fakePaymentId;
        const validSignature = require('crypto').createHmac('sha256', keySecret).update(sigPayload).digest('hex');

        // Verify payment via verify-payment.php
        const verifyRes = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: razorpayOrderId,
            razorpay_payment_id: fakePaymentId,
            razorpay_signature: validSignature
        }, {
            ...authHeader,
            'X-CSRF-Token': csrfToken
        });
        assert(verifyRes.status === 200, 'POST /api/billing/verify-payment.php returns HTTP 200');
        assert(verifyRes.body.success === true, 'Payment verification returns success: true');
        assert(verifyRes.body.subscription_status === 'active', 'Subscription status updated to active');

        // Now verify protected API access is immediately unlocked on the exact same organization
        resAgents = await testProtectedEndpoint('/api/agents/');
        assert(resAgents.status === 200, 'Verified payment: GET /api/agents/ unlocked and returns HTTP 200');
        assert(resAgents.body.success === true, 'Verified payment: Agents list returns success: true');

        const dbOrgName = queryDb(`SELECT name FROM organizations WHERE id = ${testOrgId};`).split('\n')[1].trim();
        assert(dbOrgName === testOrgName, 'Reactivation preserved same organization name and ID');

        // -----------------------------------------------------------------
        // Condition 13: Billing APIs Remain Accessible While Expired
        // -----------------------------------------------------------------
        console.log('\n--- Condition 13: Billing APIs Accessible While Expired ---');
        // Force organization back to expired
        execDb(`UPDATE organization_subscriptions SET status = 'expired', current_period_end = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE organization_id = ${testOrgId};`);

        const resBillingOverview = await testProtectedEndpoint('/api/billing/overview.php');
        assert(resBillingOverview.status === 200, 'Expired: GET /api/billing/overview.php returns HTTP 200');

        const resBillingPlans = await testProtectedEndpoint('/api/billing/plans.php');
        assert(resBillingPlans.status === 200, 'Expired: GET /api/billing/plans.php returns HTTP 200');

        const resBillingEntitlements = await testProtectedEndpoint('/api/billing/entitlements.php');
        assert(resBillingEntitlements.status === 200, 'Expired: GET /api/billing/entitlements.php returns HTTP 200');
        assert(resBillingEntitlements.body.data.subscription.is_operational === false, 'Expired: Entitlements reports is_operational: false');

        const resBillingHistory = await testProtectedEndpoint('/api/billing/history.php');
        assert(resBillingHistory.status === 200, 'Expired: GET /api/billing/history.php returns HTTP 200');

        const resBillingOrder = await requestRaw('POST', '/api/billing/create-order.php', {
            plan_id: 2, // Starter
            interval: 'monthly'
        }, {
            ...authHeader,
            'X-CSRF-Token': csrfToken
        });
        assert(resBillingOrder.status === 200, 'Expired: POST /api/billing/create-order.php returns HTTP 200 (order can be created)');

        // -----------------------------------------------------------------
        // Condition 14: Authentication & Logout Remain Functional While Expired
        // -----------------------------------------------------------------
        console.log('\n--- Condition 14: Authentication & Logout Functional ---');
        const resSession = await testProtectedEndpoint('/api/auth/session.php');
        assert(resSession.status === 200, 'Expired: GET /api/auth/session.php returns HTTP 200');
        assert(resSession.body.authenticated === true, 'Expired: Session reports authenticated: true');
        assert(resSession.body.user.email === testEmail, 'Expired: User email preserved in session');

        // Unauthenticated request returns HTTP 401
        const resUnauth = await requestRaw('GET', '/api/agents/');
        assert(resUnauth.status === 401, 'Unauthenticated request returns HTTP 401 (not 403)');
        assert(resUnauth.body.error === 'Authentication required', 'Unauthenticated request returns Authentication required');

        // Logout works cleanly
        const resLogout = await requestRaw('POST', '/api/auth/logout.php', {}, {
            ...authHeader,
            'X-CSRF-Token': csrfToken
        });
        assert(resLogout.status === 200, 'Expired: POST /api/auth/logout.php returns HTTP 200');

        // Re-login
        session = await loginUser(testEmail);
        authHeader = { 'Cookie': session.cookieHeader, 'X-CSRF-Token': session.csrfToken };

        // -----------------------------------------------------------------
        // Condition 15: Razorpay Webhook Functional (Independent of Session)
        // -----------------------------------------------------------------
        console.log('\n--- Condition 15: Razorpay Webhook Functional ---');
        const webhookSecretMatch = envContent.match(/RAZORPAY_WEBHOOK_SECRET=([^\r\n]+)/);
        const webhookSecret = webhookSecretMatch ? webhookSecretMatch[1].trim() : 'monkitx_test_webhook_secret_2026';
        const webhookPayload = JSON.stringify({
            event: 'payment.authorized',
            event_id: 'evt_test_step2_' + Date.now(),
            payload: {
                payment: {
                    entity: {
                        id: 'pay_webhook_test_15',
                        order_id: 'order_webhook_test_15',
                        status: 'authorized',
                        amount: 249900
                    }
                }
            }
        });
        const webhookSignature = require('crypto').createHmac('sha256', webhookSecret).update(webhookPayload).digest('hex');
        const resWebhook = await requestRaw('POST', '/api/billing/webhook.php', webhookPayload, {
            'X-Razorpay-Signature': webhookSignature,
            'Content-Type': 'application/json'
        });
        assert(resWebhook.status === 200, 'POST /api/billing/webhook.php with valid HMAC returns HTTP 200');
        assert(resWebhook.body.success === true, 'Webhook response indicates success: true');

        // -----------------------------------------------------------------
        // Condition 16: Cross-Tenant Requests Remain Rejected (Tenant Isolation)
        // -----------------------------------------------------------------
        console.log('\n--- Condition 16: Cross-Tenant Requests Rejected ---');
        // Ensure subscription is active so operational check passes and bot ownership is tested
        execDb(`UPDATE organization_subscriptions SET status = 'active', current_period_end = DATE_ADD(NOW(), INTERVAL 30 DAY) WHERE organization_id = ${testOrgId};`);

        // Bot 10 belongs to Acme Corp (Org 2), test user belongs to Org testOrgId
        const resCrossTenant = await testProtectedEndpoint('/api/channels/widget/update/', 'POST', {
            bot_id: 10,
            bot_name: 'Hacked Bot',
            widget_width: 400,
            widget_height: 500
        });
        assert(resCrossTenant.status === 403, 'Cross-tenant bot update rejected with HTTP 403');
        assert(resCrossTenant.body.error === 'Bot access denied', 'Cross-tenant attempt reports Bot access denied');

        // -----------------------------------------------------------------
        // Condition 17: Public Widget Chat Protected by Existing Entitlements
        // -----------------------------------------------------------------
        console.log('\n--- Condition 17: Public Widget Chat Protection ---');
        // Test bot is on an expired organization
        execDb(`UPDATE organization_subscriptions SET status = 'expired' WHERE organization_id = ${testOrgId};`);
        execDb(`UPDATE bots SET status = 'active' WHERE id = ${testBotId};`);

        const resChatUnauth = await requestRaw('POST', '/api/chat.php', {
            bot_id: testBotId,
            message: 'Hello'
        });
        assert(resChatUnauth.status === 401, 'Public chat request with bare bot_id and no key rejected with HTTP 401 (got ' + resChatUnauth.status + ')');

        const resChat = await requestRaw('POST', '/api/chat.php', {
            api_key: testBotApiKey,
            message: 'Hello'
        });
        assert(resChat.status === 403, 'Public chat request with valid key for expired org bot rejected with HTTP 403 (got ' + resChat.status + ')');
        assert(resChat.body.error && resChat.body.error.includes('expired'), 'Error message indicates inactive or expired subscription');

    } finally {
        // Clean up test environment
        console.log('\nCleaning up test environment...');
        execDb(`DELETE FROM bots WHERE organization_id = ${testOrgId};`);
        execDb(`DELETE FROM organization_members WHERE organization_id = ${testOrgId};`);
        execDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${testOrgId};`);
        execDb(`DELETE FROM billing_payments WHERE organization_id = ${testOrgId};`);
        execDb(`DELETE FROM billing_invoices WHERE organization_id = ${testOrgId};`);
        execDb(`DELETE FROM organizations WHERE id = ${testOrgId};`);
        execDb(`DELETE FROM users WHERE id = ${testUserId};`);
        console.log('Test environment cleaned up cleanly.');
    }

    console.log('\n========================================================================');
    console.log(`STEP 2 VERIFICATION COMPLETE: ${passedTests}/${totalTests} TESTS PASSED`);
    console.log(`ALL 17 VERIFICATION CONDITIONS SATISFIED: ${passedTests === totalTests ? 'YES' : 'NO'}`);
    console.log('========================================================================\n');
}

runStep2TestSuite().catch(err => {
    console.error('Fatal test error:', err);
    process.exit(1);
});
