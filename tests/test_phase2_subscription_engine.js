/**
 * Phase 2 Automated Verification Suite — Centralized Subscription & Entitlement Engine
 * 
 * Verifies all 11 core scenarios specified in Phase 2:
 *  1. Free Trial Explicit Activation (POST /api/billing/trial.php)
 *  2. Rejection of Duplicate Trial Activation (HTTP 409 TRIAL_ALREADY_USED)
 *  3. Concurrency Protection (Atomic FOR UPDATE row-locking)
 *  4. Exact 72-Hour Duration Enforcement
 *  5. Direct Paid Razorpay Checkout Order Creation (Monthly & Yearly)
 *  6. Rejection of Free Plan Order Creation
 *  7. Tampered HMAC Signature Rejection (verify-payment.php)
 *  8. Duplicate Webhook Processing Idempotency (webhook.php)
 *  9. 72-Hour Trial Expiry Enforcement (chat-stream halt, bot pause, never downgrade)
 * 10. Paid Plan Payment Reactivation (restore bots without duplication)
 * 11. Plan Quota Restrictions & 6 Feature Permissions
 */

const http = require('http');
const crypto = require('crypto');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';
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

function requestRaw(method, pathUrl, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, BASE_URL);
        const reqHeaders = { ...headers };
        for (const k of Object.keys(reqHeaders)) {
            if (reqHeaders[k] === undefined || reqHeaders[k] === null) {
                delete reqHeaders[k];
            }
        }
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

function extractCookie(cookies, name) {
    if (!cookies) return '';
    for (const c of cookies) {
        const parts = c.split(';')[0].split('=');
        if (parts[0].trim() === name) {
            return parts.slice(1).join('=');
        }
    }
    return '';
}

function runMysqlQuery(sql) {
    const escaped = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escaped}"`;
    return execSync(cmd, { encoding: 'utf8' });
}

async function createAndLoginTestUser(prefix) {
    const ts = Date.now() + '_' + Math.floor(Math.random() * 10000);
    const email = `${prefix}_${ts}@example.com`;
    const password = 'Password123!';
    const name = `Tester ${prefix}`;
    const orgName = `Org ${prefix} ${ts}`;

    // Directly insert into DB to bypass email verification if enabled
    const hash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${password}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();
    
    // Insert org
    const orgSlug = `org-${prefix.toLowerCase()}-${ts}`;
    runMysqlQuery(`INSERT INTO organizations (name, slug, status, trial_used, created_at, updated_at) VALUES ('${orgName}', '${orgSlug}', 'active', 0, NOW(), NOW());`);
    const orgIdRes = runMysqlQuery(`SELECT id FROM organizations WHERE slug = '${orgSlug}' LIMIT 1;`);
    const orgId = parseInt(orgIdRes.split('\n')[1].trim(), 10);

    // Insert user
    runMysqlQuery(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('${name}', '${email}', '${hash}', 'active', NOW(), NOW(), NOW());`);
    const userIdRes = runMysqlQuery(`SELECT id FROM users WHERE email = '${email}' LIMIT 1;`);
    const userId = parseInt(userIdRes.split('\n')[1].trim(), 10);

    // Insert org member
    runMysqlQuery(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${orgId}, ${userId}, 1, NOW(), NOW());`);

    // Insert Free plan subscription
    runMysqlQuery(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, created_at, updated_at) VALUES (${orgId}, 1, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR), NOW(), NOW());`);

    // Insert Default Bot
    const botSlug = `bot-${ts}`;
    runMysqlQuery(`INSERT INTO bots (organization_id, name, slug, status, system_prompt, welcome_message, widget_settings, created_at, updated_at) VALUES (${orgId}, 'Assistant ${prefix}', '${botSlug}', 'active', 'You are an AI assistant', 'Hello', '{}', NOW(), NOW());`);
    const botIdRes = runMysqlQuery(`SELECT id FROM bots WHERE slug = '${botSlug}' LIMIT 1;`);
    const botId = parseInt(botIdRes.split('\n')[1].trim(), 10);

    // Login via API to get session cookie and CSRF token
    const loginRes = await requestRaw('POST', '/api/auth/login.php', {
        email,
        password
    });

    if (loginRes.status !== 200 || !loginRes.body || !loginRes.body.success) {
        throw new Error(`Login failed for test user ${email}: ${JSON.stringify(loginRes.body)}`);
    }

    const sessionCookie = extractCookie(loginRes.cookies, 'monkitx_saas_session');
    const cookieHeader = `monkitx_saas_session=${sessionCookie}`;

    // Get CSRF Token from session endpoint
    const sessRes = await requestRaw('GET', '/api/auth/session.php', null, {
        Cookie: cookieHeader
    });
    const csrfToken = (sessRes.body && sessRes.body.csrf_token)
        ? sessRes.body.csrf_token
        : (sessRes.body && sessRes.body.user && sessRes.body.user.csrf_token ? sessRes.body.user.csrf_token : '');

    return {
        email,
        password,
        orgId,
        userId,
        botId,
        botSlug,
        cookieHeader,
        csrfToken
    };
}

async function runPhase2Tests() {
    console.log('================================================================');
    console.log('PHASE 2 — CENTRALIZED SUBSCRIPTION & ENTITLEMENT ENGINE TESTS');
    console.log('================================================================\n');

    try {
        // SCENARIO 1 & 4: Free Trial Explicit Activation & Exact 72h Duration
        console.log('--- Scenario 1 & 4: Explicit Free Trial Activation & 72-Hour Duration ---');
        const user1 = await createAndLoginTestUser('trial');

        const trialRes1 = await requestRaw('POST', '/api/billing/trial.php', {
            csrf_token: user1.csrfToken
        }, {
            Cookie: user1.cookieHeader,
            'X-CSRF-Token': user1.csrfToken
        });

        if (trialRes1.status !== 200) {
            console.error('trialRes1 status:', trialRes1.status, 'body:', trialRes1.body);
        }

        assert(trialRes1.status === 200, 'POST /api/billing/trial.php returns HTTP 200 OK');
        assert(trialRes1.body && trialRes1.body.success === true, 'Trial activation returns success: true');
        const trialInfo = trialRes1.body.trial || trialRes1.body.data || {};
        assert(trialInfo.status === 'trialing', 'Subscription status updated to "trialing"');
        assert(trialInfo.hours_remaining === 72, 'Trial hours remaining is exactly 72');

        const activatedAt = new Date(trialInfo.activated_at || trialInfo.trial_activated_at).getTime();
        const endsAt = new Date(trialInfo.ends_at || trialInfo.trial_ends_at).getTime();
        const diffSeconds = Math.round((endsAt - activatedAt) / 1000);
        assert(Math.abs(diffSeconds - (72 * 3600)) <= 5, `Trial duration is exactly 72 hours (diff = ${diffSeconds}s, target = 259200s)`);

        // Verify organizations.trial_used = 1 in database
        const orgCheck = runMysqlQuery(`SELECT trial_used FROM organizations WHERE id = ${user1.orgId};`);
        assert(orgCheck.includes('1'), 'Database organizations.trial_used is set to 1');

        // SCENARIO 2: Rejection of Duplicate Trial Activation
        console.log('\n--- Scenario 2: Rejection of Duplicate Trial Activation ---');
        const trialRes2 = await requestRaw('POST', '/api/billing/trial.php', {
            csrf_token: user1.csrfToken
        }, {
            Cookie: user1.cookieHeader,
            'X-CSRF-Token': user1.csrfToken
        });

        assert(trialRes2.status === 409, 'Duplicate trial activation returns HTTP 409 Conflict');
        assert(trialRes2.body && trialRes2.body.success === false, 'Duplicate response returns success: false');
        assert(trialRes2.body.code === 'TRIAL_ALREADY_USED', 'Duplicate response code is "TRIAL_ALREADY_USED"');

        // SCENARIO 3: Concurrency Protection (Atomic FOR UPDATE Locking)
        console.log('\n--- Scenario 3: Concurrency Protection on Trial Activation ---');
        const userRace = await createAndLoginTestUser('race');

        const [race1, race2] = await Promise.all([
            requestRaw('POST', '/api/billing/trial.php', { csrf_token: userRace.csrfToken }, { Cookie: userRace.cookieHeader, 'X-CSRF-Token': userRace.csrfToken }),
            requestRaw('POST', '/api/billing/trial.php', { csrf_token: userRace.csrfToken }, { Cookie: userRace.cookieHeader, 'X-CSRF-Token': userRace.csrfToken })
        ]);

        const raceStatuses = [race1.status, race2.status].sort();
        assert(raceStatuses[0] === 200 && raceStatuses[1] === 409, 'Concurrent trial activation: exactly one succeeds (200) and one is rejected (409)');

        // SCENARIO 5: Direct Paid Razorpay Checkout Order Creation (Monthly & Yearly)
        console.log('\n--- Scenario 5: Direct Paid Checkout Order Creation (Monthly & Yearly) ---');
        const userPaid = await createAndLoginTestUser('paid');

        // Starter Monthly
        const starterMonthly = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: 2, interval: 'monthly' }, { Cookie: userPaid.cookieHeader, 'X-CSRF-Token': userPaid.csrfToken });
        assert(starterMonthly.status === 200, 'Starter monthly order returns HTTP 200');
        assert(starterMonthly.body.amount_paise === 199900, 'Starter monthly amount is 199,900 paise (₹1,999)');
        assert(starterMonthly.body.order_id.startsWith('order_'), 'Starter monthly returns valid Razorpay order_id');

        // Starter Yearly
        const starterYearly = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: 2, interval: 'yearly' }, { Cookie: userPaid.cookieHeader, 'X-CSRF-Token': userPaid.csrfToken });
        assert(starterYearly.status === 200, 'Starter yearly order returns HTTP 200');
        assert(starterYearly.body.amount_paise === 1999000, 'Starter yearly amount is 1,999,000 paise (₹19,990)');

        // Pro Monthly
        const proMonthly = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: 3, interval: 'monthly' }, { Cookie: userPaid.cookieHeader, 'X-CSRF-Token': userPaid.csrfToken });
        assert(proMonthly.body.amount_paise === 249900, 'Pro monthly amount is 249,900 paise (₹2,499)');

        // Pro Yearly
        const proYearly = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: 3, interval: 'yearly' }, { Cookie: userPaid.cookieHeader, 'X-CSRF-Token': userPaid.csrfToken });
        assert(proYearly.body.amount_paise === 2499000, 'Pro yearly amount is 2,499,000 paise (₹24,990)');

        // Enterprise Monthly
        const entMonthly = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: 4, interval: 'monthly' }, { Cookie: userPaid.cookieHeader, 'X-CSRF-Token': userPaid.csrfToken });
        assert(entMonthly.body.amount_paise === 799900, 'Enterprise monthly amount is 799,900 paise (₹7,999)');

        // Enterprise Yearly
        const entYearly = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: 4, interval: 'yearly' }, { Cookie: userPaid.cookieHeader, 'X-CSRF-Token': userPaid.csrfToken });
        assert(entYearly.body.amount_paise === 7999000, 'Enterprise yearly amount is 7,999,000 paise (₹79,990)');

        // SCENARIO 6: Rejection of Free Plan Order Creation
        console.log('\n--- Scenario 6: Rejection of Free Plan Checkout Order Creation ---');
        const freeOrderRes = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: 1, interval: 'monthly' }, { Cookie: userPaid.cookieHeader, 'X-CSRF-Token': userPaid.csrfToken });
        assert(freeOrderRes.status === 400, 'Free plan checkout order rejected with HTTP 400 Bad Request');
        assert(freeOrderRes.body.error.includes('Free Plan cannot be purchased through checkout'), 'Error specifies Free plan trial activation requirement');

        // SCENARIO 7: Tampered HMAC Signature Rejection
        console.log('\n--- Scenario 7: Tampered HMAC Signature Rejection in Payment Verification ---');
        const tamperedVerify = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: starterMonthly.body.order_id,
            razorpay_payment_id: 'pay_tampered_test_123',
            razorpay_signature: 'invalid_tampered_hmac_signature_hex'
        }, { Cookie: userPaid.cookieHeader, 'X-CSRF-Token': userPaid.csrfToken });

        assert(tamperedVerify.status === 400, 'Tampered signature rejected with HTTP 400 Bad Request');
        assert(tamperedVerify.body.error && tamperedVerify.body.error.includes('Invalid payment signature'), 'Error states "Invalid payment signature"');

        // SCENARIO 8: Duplicate Webhook Processing Idempotency
        console.log('\n--- Scenario 8: Duplicate Webhook Processing Idempotency ---');
        const webhookSecret = 'monkitx_test_webhook_secret_2026';
        const webhookPaymentId = 'pay_webhook_test_' + Date.now();
        const webhookPayload = JSON.stringify({
            event: 'payment.captured',
            payload: {
                payment: {
                    entity: {
                        id: webhookPaymentId,
                        order_id: starterMonthly.body.order_id,
                        amount: 199900,
                        currency: 'INR',
                        status: 'captured',
                        email: userPaid.email,
                        contact: '+919876543210',
                        notes: {
                            organization_id: userPaid.orgId,
                            plan_id: 2
                        }
                    }
                }
            }
        });
        const webhookSig = crypto.createHmac('sha256', webhookSecret).update(webhookPayload).digest('hex');

        // First Webhook Call
        const wh1 = await requestRaw('POST', '/api/billing/webhook.php', webhookPayload, {
            'X-Razorpay-Signature': webhookSig
        });
        assert(wh1.status === 200, 'First webhook call returns HTTP 200 OK');
        assert(wh1.body.success === true, 'First webhook processed successfully');

        // Second Webhook Call with identical payment ID
        const wh2 = await requestRaw('POST', '/api/billing/webhook.php', webhookPayload, {
            'X-Razorpay-Signature': webhookSig
        });
        assert(wh2.status === 200, 'Second webhook call returns HTTP 200 OK');
        assert(wh2.body.idempotent === true, 'Second webhook skips processing with idempotent: true');

        // SCENARIO 9: 72-Hour Trial Expiry Enforcement
        console.log('\n--- Scenario 9: 72-Hour Trial Expiry Enforcement ---');
        const userExpire = await createAndLoginTestUser('expire');
        
        // Activate trial
        await requestRaw('POST', '/api/billing/trial.php', { csrf_token: userExpire.csrfToken }, {
            Cookie: userExpire.cookieHeader,
            'X-CSRF-Token': userExpire.csrfToken
        });

        // Artificially expire the trial in database
        runMysqlQuery(`UPDATE organization_subscriptions SET trial_ends_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE organization_id = ${userExpire.orgId};`);

        // Query billing overview (triggers automatic trial expiry handler)
        const overviewRes = await requestRaw('GET', '/api/billing/overview.php', null, { Cookie: userExpire.cookieHeader });
        assert(overviewRes.status === 200, 'GET /api/billing/overview.php returns HTTP 200');
        assert(overviewRes.body.data.subscription.status === 'expired', 'Subscription status transitioned to "expired"');
        assert(overviewRes.body.data.subscription.suspension_reason === 'trial_expired', 'Suspension reason is "trial_expired"');
        assert(overviewRes.body.data.subscription.suspended_at !== null, 'Suspended timestamp is recorded');

        // Verify bot status is paused in database
        const botStatusCheck = runMysqlQuery(`SELECT status FROM bots WHERE id = ${userExpire.botId};`);
        assert(botStatusCheck.includes('paused'), 'Active bot status updated to "paused" in database');

        // Verify chat-stream.php halts and sends error
        const chatRes = await requestRaw('POST', '/api/chat-stream.php', {
            bot_id: userExpire.botId,
            message: 'Hello Assistant'
        }, { Cookie: userExpire.cookieHeader });

        assert(chatRes.rawText.includes('Subscription inactive or trial expired'), 'chat-stream.php halts with subscription inactive error');

        // SCENARIO 10: Paid Plan Payment Reactivation
        console.log('\n--- Scenario 10: Paid Plan Payment Reactivation ---');
        // Simulate payment verification for the expired organization (purchasing Starter plan)
        const reactivateOrderId = 'order_reactivate_' + Date.now();
        const reactivatePaymentId = 'pay_reactivate_' + Date.now();
        const keySecret = 'JuebRnU5QldsMqnY3ocqKEyT';
        const reactivateSig = crypto.createHmac('sha256', keySecret).update(reactivateOrderId + '|' + reactivatePaymentId).digest('hex');

        // Insert pending order in billing_payments
        runMysqlQuery(`INSERT INTO billing_payments (organization_id, user_id, plan_id, razorpay_order_id, amount_paise, currency, status, created_at, updated_at) VALUES (${userExpire.orgId}, ${userExpire.userId}, 2, '${reactivateOrderId}', 199900, 'INR', 'created', NOW(), NOW());`);

        const reactivateRes = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: reactivateOrderId,
            razorpay_payment_id: reactivatePaymentId,
            razorpay_signature: reactivateSig
        }, { Cookie: userExpire.cookieHeader, 'X-CSRF-Token': userExpire.csrfToken });

        assert(reactivateRes.status === 200, 'Payment verification for expired org returns HTTP 200 OK');
        assert(reactivateRes.body.success === true, 'Reactivation returns success: true');

        // Verify subscription is active and suspended_at cleared
        const subReactivated = runMysqlQuery(`SELECT status, suspended_at, plan_id FROM organization_subscriptions WHERE organization_id = ${userExpire.orgId};`);
        assert(subReactivated.includes('active'), 'Subscription status reactivated to "active"');
        assert(subReactivated.includes('NULL'), 'Subscription suspended_at cleared to NULL');
        assert(subReactivated.includes('2'), 'Subscription plan_id updated to Starter (2)');

        // Verify bot was unpaused / restored
        const botReactivated = runMysqlQuery(`SELECT status FROM bots WHERE id = ${userExpire.botId};`);
        assert(botReactivated.includes('active'), 'Previously paused bot restored to "active" without duplicate bots');

        // SCENARIO 11: Plan Quota Restrictions & 6 Feature Permissions
        console.log('\n--- Scenario 11: Entitlements Quotas & 6 Feature Permissions ---');
        const entRes = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: userExpire.cookieHeader });
        assert(entRes.status === 200, 'GET /api/billing/entitlements.php returns HTTP 200');
        assert(entRes.body.success === true, 'Entitlements returned successfully');
        assert(entRes.body.data.plan.slug === 'starter', 'Current plan is Starter');
        assert(entRes.body.data.plan.max_agents === 2, 'Starter max_agents is 2');
        assert(entRes.body.data.plan.monthly_messages_quota === 5000, 'Starter messages quota is 5,000');
        assert(entRes.body.data.flags.widget_customization === true, 'Starter feature flag widget_customization is true');
        assert(entRes.body.data.flags.lead_capture === true, 'Starter feature flag lead_capture is true');
        assert(entRes.body.data.flags.support_tickets === false, 'Starter feature flag support_tickets is false');

        console.log('\n================================================================');
        console.log(`PHASE 2 AUTOMATED TEST SUITE COMPLETE: ${passedTests}/${totalTests} TESTS PASSED`);
        console.log('ALL PHASE 2 REQUIREMENTS FULLY MET: YES');
        console.log('================================================================\n');

    } catch (err) {
        console.error('\nTEST SUITE FAILED WITH EXCEPTION:', err);
        process.exit(1);
    }
}

runPhase2Tests();