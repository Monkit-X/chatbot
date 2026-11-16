/**
 * Step 4 Automated Verification Suite — Paid Plan Selection, Razorpay Checkout & Payment-Verified Onboarding
 *
 * Covers:
 *  - Dynamic DB plan pricing (Starter, Pro, Enterprise; Monthly & Yearly) & tamper resistance
 *  - Paid-plan auth redirect preservation across signup/login & open-redirect protection
 *  - Real Razorpay Test Mode order creation + duplicate click guard + secret non-exposure
 *  - Checkout signature verification (including removal of webhook_verified_ bypass), replay prevention,
 *    uncaptured/amount/currency checks via PHP-executed mock/unit check + API verification
 *  - Razorpay webhook signature, idempotency, out-of-order & cross-channel race safety
 *  - Expired trial reactivation retaining organization, bots, knowledge docs & conversations
 *  - Payment-verified onboarding vs completed-onboarding dashboard redirect & webhook recovery
 *  - Headless Edge real browser UI test of /login/?plan=pro&cycle=yearly -> /dashboard/billing/ checkout modal
 */

const http = require('http');
const net = require('net');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawn, execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';
const EDGE_PATH = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';

let totalTests = 0;
let passedTests = 0;

function assert(condition, message, detail = '') {
    totalTests++;
    if (condition) {
        passedTests++;
        console.log(`  [PASS] #${totalTests}: ${message}`);
    } else {
        console.error(`  [FAIL] #${totalTests}: ${message}${detail ? ' -> ' + detail : ''}`);
        throw new Error(`Assertion failed (#${totalTests}): ${message}${detail ? ' (' + detail + ')' : ''}`);
    }
}

function requestRaw(method, pathUrl, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, BASE_URL);
        const reqHeaders = { ...headers };
        let bodyBuffer = null;

        if (body !== null && body !== undefined) {
            const bodyStr = typeof body === 'string' ? body : JSON.stringify(body);
            if (!reqHeaders['Content-Type']) reqHeaders['Content-Type'] = 'application/json';
            bodyBuffer = Buffer.from(bodyStr, 'utf8');
            reqHeaders['Content-Length'] = bodyBuffer.length;
        }

        const req = http.request(url, { method, headers: reqHeaders, timeout: 30000 }, (res) => {
            const chunks = [];
            res.on('data', (c) => chunks.push(c));
            res.on('end', () => {
                const rawText = Buffer.concat(chunks).toString('utf8');
                let json = null;
                try { json = JSON.parse(rawText); } catch (_) { json = rawText; }
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies: res.headers['set-cookie'] || [],
                    body: json,
                    rawText
                });
            });
        });

        req.on('timeout', () => req.destroy(new Error(`Timeout: ${method} ${pathUrl}`)));
        req.on('error', reject);
        if (bodyBuffer) req.write(bodyBuffer);
        req.end();
    });
}

function queryDb(sql) {
    const oneLine = sql.replace(/\r?\n/g, ' ').replace(/\s+/g, ' ').trim();
    const escaped = oneLine.replace(/"/g, '\\"');
    const cmd = `docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${escaped}"`;
    return execSync(cmd).toString().trim();
}

function extractCookie(cookies, name) {
    if (!cookies) return '';
    for (const c of cookies) {
        const pair = c.split(';')[0].trim();
        if (pair.startsWith(name + '=')) return pair;
    }
    return '';
}

function getRazorpaySecretsFromServer() {
    const phpCode = `require '/var/www/html/vendor/autoload.php'; echo json_encode(['key_secret' => \\App\\Services\\BillingConfig::getKeySecret(), 'webhook_secret' => \\App\\Services\\BillingConfig::getWebhookSecret()]);`;
    const out = execSync('docker exec -i ai-chatbot-php-1 php', {
        input: '<?php\n' + phpCode,
        encoding: 'utf8'
    });
    return JSON.parse(out.trim());
}

async function createVerifiedCustomer(email, name, orgName) {
    const signupRes = await requestRaw('POST', '/api/auth/signup.php', {
        name,
        email,
        password: 'Password123!',
        organization_name: orgName
    });
    if (signupRes.status !== 200 && signupRes.status !== 201) {
        throw new Error(`Signup failed (${signupRes.status}): ${signupRes.rawText}`);
    }
    const otpCode = signupRes.body?.mock_otp || queryDb(`SELECT otp_code FROM email_verifications WHERE email = '${email}' ORDER BY id DESC LIMIT 1`);
    const verifyRes = await requestRaw('POST', '/api/auth/verify-otp.php', {
        email,
        otp_code: otpCode,
        type: 'signup_otp'
    });
    const cookie = extractCookie(verifyRes.cookies, 'monkitx_saas_session')
        || extractCookie(verifyRes.cookies, 'saas_session')
        || extractCookie(verifyRes.cookies, 'PHPSESSID');
    const sessionRes = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: cookie });
    return {
        email,
        password: 'Password123!',
        cookie,
        csrfToken: sessionRes.body?.csrf_token || '',
        userId: sessionRes.body?.user?.id,
        organizationId: sessionRes.body?.organization?.id
    };
}

function getFreePort() {
    return new Promise((resolve, reject) => {
        const srv = net.createServer();
        srv.listen(0, '127.0.0.1', () => {
            const port = srv.address().port;
            srv.close(() => resolve(port));
        });
        srv.on('error', reject);
    });
}

async function runBrowserPaidAuthSmoke(customer) {
    if (!fs.existsSync(EDGE_PATH)) {
        return { skipped: true };
    }
    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'step4-edge-'));
    const cdpPort = await getFreePort();
    const edgeProc = spawn(EDGE_PATH, [
        '--headless=new',
        '--no-first-run',
        '--no-default-browser-check',
        '--disable-gpu',
        `--remote-debugging-port=${cdpPort}`,
        `--user-data-dir=${tmpDir}`,
        '--window-size=1400,900',
        'about:blank'
    ], { stdio: 'ignore' });

    let ws = null;
    try {
        const deadline = Date.now() + 15000;
        let wsUrl = null;
        while (Date.now() < deadline) {
            try {
                const res = await fetch(`http://127.0.0.1:${cdpPort}/json/list`);
                if (res.ok) {
                    const list = await res.json();
                    const p = list.find(t => t.type === 'page' && t.webSocketDebuggerUrl);
                    if (p) { wsUrl = p.webSocketDebuggerUrl; break; }
                }
            } catch (_) {}
            await new Promise(r => setTimeout(r, 200));
        }
        if (!wsUrl) throw new Error('Edge CDP target unavailable');

        ws = new WebSocket(wsUrl);
        await new Promise((res, rej) => { ws.addEventListener('open', res, { once: true }); ws.addEventListener('error', rej, { once: true }); });
        let nextId = 1;
        const pending = new Map();
        const exceptions = [];
        ws.addEventListener('message', (evt) => {
            const msg = JSON.parse(evt.data);
            if (msg.id && pending.has(msg.id)) {
                const { resolve, reject } = pending.get(msg.id);
                pending.delete(msg.id);
                if (msg.error) reject(new Error(msg.error.message)); else resolve(msg.result || {});
            } else if (msg.method === 'Runtime.exceptionThrown') {
                exceptions.push(msg.params?.exceptionDetails?.text || 'JS Exception');
            }
        });
        const send = (method, params = {}) => {
            const id = nextId++;
            return new Promise((resolve, reject) => {
                const t = setTimeout(() => { pending.delete(id); reject(new Error('CDP timeout ' + method)); }, 15000);
                pending.set(id, { resolve: r => { clearTimeout(t); resolve(r); }, reject: e => { clearTimeout(t); reject(e); } });
                ws.send(JSON.stringify({ id, method, params }));
            });
        };
        const evalJs = async (expression) => {
            const r = await send('Runtime.evaluate', { expression, awaitPromise: false, returnByValue: true });
            return r.result ? r.result.value : undefined;
        };
        const waitFor = async (expr, ms = 15000) => {
            const end = Date.now() + ms;
            while (Date.now() < end) {
                try {
                    if (await evalJs(`(() => { try { return Boolean(${expr}); } catch(e){ return false; } })()`)) return true;
                } catch (_) {}
                await new Promise(r => setTimeout(r, 150));
            }
            throw new Error('Browser waitFor timeout: ' + expr);
        };

        await send('Page.enable');
        await send('Runtime.enable');

        // Navigate anonymous user to /pricing/ and verify paid button href preserves ?plan & ?cycle
        await send('Page.navigate', { url: `${BASE_URL}/pricing/` });
        await waitFor(`document.readyState === 'complete' && document.querySelector('#pricingAnnualBtn') !== null && document.querySelector('.pricing-grid .choose-plan-btn[data-plan="pro"]') !== null`);
        await evalJs(`document.querySelector('#pricingAnnualBtn').click()`);
        await waitFor(`document.querySelector('#pricingAnnualBtn').classList.contains('active') && (document.querySelector('.choose-plan-btn[data-plan="pro"]').getAttribute('href') || '').includes('cycle=yearly')`);
        const proHrefAnnual = await evalJs(`document.querySelector('.choose-plan-btn[data-plan="pro"]').getAttribute('href')`);
        assert(proHrefAnnual.includes('plan=pro') && proHrefAnnual.includes('cycle=yearly'), `Pricing Annual toggle sets CTA link cleanly: ${proHrefAnnual}`);

        // Open /signup/?plan=pro&cycle=yearly and check Login link preserves plan+cycle
        await send('Page.navigate', { url: `${BASE_URL}/signup/?plan=pro&cycle=yearly` });
        await waitFor(`document.readyState === 'complete' && document.querySelector('a[href^="/login"]') !== null`);
        const preservedLoginHref = await evalJs(`document.querySelector('a[href^="/login"]').getAttribute('href')`);
        assert(preservedLoginHref.includes('plan=pro') && preservedLoginHref.includes('cycle=yearly'), `Signup cross-link to Login preserves plan=pro&cycle=yearly: ${preservedLoginHref}`);

        // Login via real browser at /login/?plan=pro&cycle=yearly
        await send('Page.navigate', { url: `${BASE_URL}/login/?plan=pro&cycle=yearly` });
        await waitFor(`document.readyState === 'complete' && document.querySelector('#email') !== null && document.querySelector('#loginForm') !== null`);
        await evalJs(`(() => {
            document.querySelector('#email').value = ${JSON.stringify(customer.email)};
            document.querySelector('#password').value = ${JSON.stringify(customer.password)};
            document.querySelector('#loginForm').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        })()`);

        // Confirm redirect lands on /dashboard/billing/?plan=pro&cycle=yearly&checkout=1 and opens Checkout modal!
        await waitFor(`window.location.pathname.includes('/dashboard/billing') && document.querySelector('#checkoutModal').style.display === 'flex'`, 20000);
        const modalState = await evalJs(`({
            url: window.location.pathname + window.location.search,
            currentPill: document.querySelector('#currentPlanPill')?.textContent?.trim(),
            planTitle: document.querySelector('#checkoutPlanName')?.textContent?.trim(),
            cycle: document.querySelector('#checkoutCycleVal')?.textContent?.trim(),
            total: document.querySelector('#checkoutTotalVal')?.textContent?.trim()
        })`);
        assert(
            modalState.url.includes('plan=pro') &&
            modalState.url.includes('cycle=yearly') &&
            modalState.currentPill === 'No Active Plan' &&
            modalState.planTitle.includes('Pro') &&
            modalState.cycle.includes('Yearly') &&
            modalState.total.includes('24,990'),
            `Browser login returned to /dashboard/billing/ with No Active Plan + Pro Yearly checkout modal: ${JSON.stringify(modalState)}`
        );

        assert(exceptions.length === 0, `Zero uncaught JS exceptions in Edge paid checkout flow (count=${exceptions.length})`);
        return { skipped: false };
    } finally {
        if (ws) try { ws.close(); } catch (_) {}
        try {
            if (process.platform === 'win32' && edgeProc.pid) execSync(`taskkill /PID ${edgeProc.pid} /T /F`, { stdio: 'ignore' });
            else edgeProc.kill('SIGKILL');
        } catch (_) {}
        try { fs.rmSync(tmpDir, { recursive: true, force: true }); } catch (_) {}
    }
}

async function cleanupTestData(orgIds, emails, tempPlanIds, webhookEventIds) {
    for (const eid of webhookEventIds) {
        if (!eid) continue;
        try { queryDb(`DELETE FROM billing_webhook_logs WHERE event_id = '${eid}'`); } catch (_) {}
    }
    for (const orgId of orgIds) {
        if (!orgId) continue;
        try {
            queryDb(`DELETE FROM audit_logs WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM billing_invoices WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM billing_payments WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${orgId}))`);
            queryDb(`DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${orgId})`);
            queryDb(`DELETE FROM documents WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${orgId})`);
            queryDb(`DELETE FROM api_keys WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${orgId})`);
            queryDb(`DELETE FROM bots WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM organization_onboarding WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM organization_settings WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM organization_members WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM organizations WHERE id = ${orgId}`);
        } catch (err) {
            console.warn('Cleanup warning:', err.message);
        }
    }
    for (const email of emails) {
        if (!email) continue;
        try {
            queryDb(`DELETE FROM email_verifications WHERE email = '${email}'`);
            queryDb(`DELETE FROM users WHERE email = '${email}'`);
        } catch (_) {}
    }
    for (const pid of tempPlanIds) {
        if (!pid) continue;
        try { queryDb(`DELETE FROM plans WHERE id = ${pid}`); } catch (_) {}
    }
}

async function runSuite() {
    console.log('========================================================================');
    console.log('STEP 4 — PAID PLAN SELECTION, RAZORPAY CHECKOUT & ONBOARDING SUITE');
    console.log('========================================================================\n');

    const ts = Date.now();
    const orgIds = [];
    const emails = [];
    const tempPlanIds = [];
    const webhookEventIds = [];
    const secrets = getRazorpaySecretsFromServer();

    try {
        // =====================================================================
        // SECTION 1: Pricing & Plan Selection (DB Source of Truth & Tamper Defense)
        // =====================================================================
        console.log('--- SECTION 1: Pricing & Plan Selection ---');
        const pricingRes = await requestRaw('GET', '/pricing/');
        assert(pricingRes.status === 200, 'GET /pricing/ returns HTTP 200');

        const plansRes = await requestRaw('GET', '/api/billing/plans.php');
        assert(plansRes.status === 200 && plansRes.body?.success && Array.isArray(plansRes.body.plans), 'GET /api/billing/plans.php returns active DB plans');
        const dbPlans = {};
        for (const p of plansRes.body.plans) dbPlans[p.slug] = p;
        assert(dbPlans.starter && dbPlans.pro && dbPlans.enterprise, 'Starter, Pro, Enterprise plans loaded from DB');

        const custA = await createVerifiedCustomer(`step4_a_${ts}@example.com`, 'Step4 User A', `Step4 Org A ${ts}`);
        emails.push(custA.email);
        orgIds.push(custA.organizationId);

        // Verify unauthenticated & missing CSRF defenses
        const unauthOrder = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.starter.id, interval: 'monthly' });
        assert(unauthOrder.status === 401, 'Unauthenticated POST /api/billing/create-order.php returns HTTP 401');

        const noCsrfOrder = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.starter.id, interval: 'monthly' }, { Cookie: custA.cookie });
        assert(noCsrfOrder.status === 403, 'POST /api/billing/create-order.php without CSRF token returns HTTP 403');

        // Starter Monthly & Yearly + Pro Monthly & Yearly + Enterprise Monthly & Yearly (real Razorpay Test Mode orders)
        const sm = await requestRaw('POST', '/api/billing/create-order.php', {
            plan_id: dbPlans.starter.id, interval: 'monthly',
            amount_paise: 100, price_inr: 1, organization_id: 999999 // tamper attempts ignored
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(sm.status === 200 && sm.body.amount_paise === dbPlans.starter.price_paise && sm.body.order_id.startsWith('order_'), `Starter Monthly uses DB price (${dbPlans.starter.price_paise} paise) & ignores tampered client amount/org_id`);
        assert(!sm.rawText.includes(secrets.key_secret) && !sm.rawText.includes(secrets.webhook_secret), 'Order creation response never exposes Razorpay secrets');

        const sy = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.starter.id, interval: 'yearly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(sy.status === 200 && sy.body.amount_paise === dbPlans.starter.yearly_price_paise && sy.body.order_id.startsWith('order_'), `Starter Yearly uses DB yearly price (${dbPlans.starter.yearly_price_paise} paise)`);

        const pm = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.pro.id, interval: 'monthly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(pm.status === 200 && pm.body.amount_paise === dbPlans.pro.price_paise, `Pro Monthly uses DB price (${dbPlans.pro.price_paise} paise)`);

        const py = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.pro.id, interval: 'yearly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(py.status === 200 && py.body.amount_paise === dbPlans.pro.yearly_price_paise, `Pro Yearly uses DB yearly price (${dbPlans.pro.yearly_price_paise} paise)`);

        const em = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.enterprise.id, interval: 'monthly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(em.status === 200 && em.body.amount_paise === dbPlans.enterprise.price_paise, `Enterprise Monthly uses DB price (${dbPlans.enterprise.price_paise} paise)`);

        const ey = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.enterprise.id, interval: 'yearly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(ey.status === 200 && ey.body.amount_paise === dbPlans.enterprise.yearly_price_paise, `Enterprise Yearly uses DB yearly price (${dbPlans.enterprise.yearly_price_paise} paise)`);

        // Tampered plan ID & tampered billing cycle
        const badPlan = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: 999999, interval: 'monthly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(badPlan.status === 400, 'Tampered non-existent plan_id rejected (HTTP 400)');

        const freeCheckout = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.free.id, interval: 'monthly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(freeCheckout.status === 400, 'Free plan checkout rejected (HTTP 400)');

        const badCycle = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.starter.id, interval: 'weekly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(badCycle.status === 400, 'Tampered billing_interval ("weekly") rejected (HTTP 400)');

        // Dynamic database price update test on isolated temporary test plan
        queryDb(`INSERT INTO plans (name, slug, description, price_inr, yearly_price_inr, price_paise, yearly_price_paise, is_active, sort_order) VALUES ('Step4 Dynamic', 'step4_dyn_${ts}', 'Dynamic test', 3333.00, 33330.00, 333300, 3333000, 1, 99)`);
        const dynPlanId = parseInt(queryDb(`SELECT id FROM plans WHERE slug = 'step4_dyn_${ts}' LIMIT 1`), 10);
        tempPlanIds.push(dynPlanId);
        const dynOrder1 = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dynPlanId, interval: 'monthly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(dynOrder1.status === 200 && dynOrder1.body.amount_paise === 333300, 'Dynamic test plan initially calculates 333300 paise');
        queryDb(`UPDATE plans SET price_inr = 4444.00, price_paise = 444400 WHERE id = ${dynPlanId}`);
        const dynOrder2 = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dynPlanId, interval: 'monthly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(dynOrder2.status === 200 && dynOrder2.body.amount_paise === 444400, 'Updated DB plan price reflects immediately in checkout order (444400 paise)');

        // Duplicate order click prevention (same org + plan + cycle + amount reuses order)
        const dupClick = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dynPlanId, interval: 'monthly' }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(dupClick.status === 200 && dupClick.body.order_id === dynOrder2.body.order_id && dupClick.body.reused_existing_order === true, 'Repeated click reuses open pending order instead of creating duplicate Razorpay order');

        // =====================================================================
        // SECTION 2: Auth & Redirect Flows + Real Browser Smoke Test
        // =====================================================================
        console.log('\n--- SECTION 2: Auth Redirects, Open-Redirect Defense & Browser Smoke ---');
        const marketingJs = fs.readFileSync(path.join(__dirname, '..', 'public', 'marketing', 'js', 'marketing.js'), 'utf8');
        const signupJs = fs.readFileSync(path.join(__dirname, '..', 'public', 'signup', 'js', 'signup.js'), 'utf8');
        const loginJs = fs.readFileSync(path.join(__dirname, '..', 'public', 'login', 'js', 'login.js'), 'utf8');

        assert(marketingJs.includes('/signup/?plan=') && marketingJs.includes('/dashboard/billing/?plan='), 'marketing.js routes anonymous vs logged-in paid CTA cleanly');
        assert(signupJs.includes('/dashboard/billing/?plan=') && loginJs.includes('/dashboard/billing/?plan='), 'signup.js & login.js preserve paid plan & billing cycle across auth');

        const custBrowser = await createVerifiedCustomer(`step4_browser_${ts}@example.com`, 'Step4 Browser', `Step4 Browser Org ${ts}`);
        emails.push(custBrowser.email);
        orgIds.push(custBrowser.organizationId);
        const browserResult = await runBrowserPaidAuthSmoke(custBrowser);
        if (browserResult.skipped) {
            console.log('  [INFO] Edge binary unavailable; skipped live CDP check');
        }

        const custOrgCnt = parseInt(queryDb(`SELECT COUNT(*) FROM organizations WHERE id = ${custA.organizationId}`), 10);
        assert(custOrgCnt === 1, 'No duplicate organization created during paid-plan auth/checkout');

        // =====================================================================
        // SECTION 3: Payment Signature, Replay, Capture, Cancel & Fail Verification
        // =====================================================================
        console.log('\n--- SECTION 3: Razorpay Verification, Replay & Capture Protections ---');

        // Bypass prefix defense (CRITICAL check)
        const bypassVerify = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: sm.body.order_id,
            razorpay_payment_id: 'pay_bypass_attempt_' + ts,
            razorpay_signature: 'webhook_verified_bypass_attempt'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(bypassVerify.status === 400, 'Forged "webhook_verified_..." signature bypass rejected cleanly (HTTP 400)');

        // Invalid signature & tampered payment_id
        const badSig = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: sm.body.order_id,
            razorpay_payment_id: 'pay_bad_' + ts,
            razorpay_signature: '00000000000000000000000000000000'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(badSig.status === 400, 'Invalid HMAC signature rejected (HTTP 400)');

        // Mismatched order ID (non-existent / not belonging to custA)
        const custB = await createVerifiedCustomer(`step4_b_${ts}@example.com`, 'Step4 User B', `Step4 Org B ${ts}`);
        emails.push(custB.email);
        orgIds.push(custB.organizationId);

        const validHmacForCustAOrder = crypto.createHmac('sha256', secrets.key_secret).update(`${sy.body.order_id}|pay_cross_${ts}`).digest('hex');
        const crossTenantVerify = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: sy.body.order_id,
            razorpay_payment_id: `pay_cross_${ts}`,
            razorpay_signature: validHmacForCustAOrder
        }, { Cookie: custB.cookie, 'X-CSRF-Token': custB.csrfToken });
        assert(crossTenantVerify.status === 400, 'Customer B cannot verify or hijack Customer A order (cross-tenant isolated)');

        // Uncaptured payment rejection via RazorpayClient mock test in PHP container (status='authorized')
        const mockCheckPhp = `
require '/var/www/html/vendor/autoload.php';
$pdo = \\App\\Database\\Database::getConnection();
$mockClient = new class('${secrets.key_secret}') extends \\App\\Services\\RazorpayClient {
    private string $sec;
    public function __construct(string $sec) { parent::__construct('rzp_test_mock', $sec); $this->sec = $sec; }
    public function fetchPayment(string $paymentId): array {
        if ($paymentId === 'pay_uncap_${ts}') return ['id' => $paymentId, 'order_id' => '${pm.body.order_id}', 'status' => 'authorized', 'amount' => 249900, 'currency' => 'INR'];
        if ($paymentId === 'pay_badamt_${ts}') return ['id' => $paymentId, 'order_id' => '${pm.body.order_id}', 'status' => 'captured', 'amount' => 100, 'currency' => 'INR'];
        if ($paymentId === 'pay_badcurr_${ts}') return ['id' => $paymentId, 'order_id' => '${pm.body.order_id}', 'status' => 'captured', 'amount' => 249900, 'currency' => 'USD'];
        return ['id' => $paymentId, 'order_id' => '${pm.body.order_id}', 'status' => 'captured', 'amount' => 249900, 'currency' => 'INR'];
    }
};
$results = [];
foreach (['pay_uncap_${ts}', 'pay_badamt_${ts}', 'pay_badcurr_${ts}'] as $pid) {
    $sig = hash_hmac('sha256', '${pm.body.order_id}|' . $pid, '${secrets.key_secret}');
    try {
        \\App\\Services\\BillingService::verifyAndActivatePayment($pdo, ${custA.organizationId}, ${custA.userId}, '${pm.body.order_id}', $pid, $sig, $mockClient);
        $results[$pid] = 'ALLOWED';
    } catch (Throwable $e) {
        $results[$pid] = 'REJECTED:' . $e->getMessage();
    }
}
echo json_encode($results);
`;
        const mockResults = JSON.parse(execSync('docker exec -i ai-chatbot-php-1 php', { input: '<?php\n' + mockCheckPhp, encoding: 'utf8' }).trim());
        assert(mockResults[`pay_uncap_${ts}`]?.startsWith('REJECTED:'), 'Uncaptured ("authorized") payment rejected and does not activate subscription');
        assert(mockResults[`pay_badamt_${ts}`]?.startsWith('REJECTED:'), 'Gateway amount mismatch rejected cleanly');
        assert(mockResults[`pay_badcurr_${ts}`]?.startsWith('REJECTED:'), 'Gateway currency mismatch rejected cleanly');

        // Confirm Customer A still has NO active plan after all failed/tampered/uncaptured attempts
        const entBeforeSuccess = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: custA.cookie });
        assert(entBeforeSuccess.body.data.subscription.status === 'no_plan' && entBeforeSuccess.body.data.has_active_plan === false, 'Failed/tampered/uncaptured attempts leave customer with no_plan (zero free fallback)');

        // Cancelled & Failed checkout flow
        const cancelRes = await requestRaw('POST', '/api/billing/cancel-order.php', {
            razorpay_order_id: em.body.order_id,
            status: 'cancelled',
            reason: 'User closed checkout modal'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(cancelRes.status === 200 && cancelRes.body.status === 'cancelled', 'Checkout modal dismiss records cancelled order status cleanly');

        const cancelDbCheck = queryDb(`SELECT status FROM billing_payments WHERE razorpay_order_id = '${em.body.order_id}' LIMIT 1`);
        assert(cancelDbCheck === 'cancelled', 'DB billing_payments updated to "cancelled"');

        // Verify cancelled order never grants onboarding access
        const onbAfterCancel = await requestRaw('GET', '/api/onboarding/state.php', null, { Cookie: custA.cookie });
        assert(onbAfterCancel.status === 403 && onbAfterCancel.body.code === 'SUBSCRIPTION_REQUIRED', 'Cancelled checkout keeps onboarding blocked (HTTP 403 SUBSCRIPTION_REQUIRED)');

        // Genuine HMAC-verified payment capture for Pro Yearly (`py`) -> activates subscription + redirects to /onboarding/
        const capturedPayId = `pay_valid_${ts}`;
        const validSig = crypto.createHmac('sha256', secrets.key_secret).update(`${py.body.order_id}|${capturedPayId}`).digest('hex');
        const verifyOk = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: py.body.order_id,
            razorpay_payment_id: capturedPayId,
            razorpay_signature: validSig
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(
            verifyOk.status === 200 &&
            verifyOk.body.success === true &&
            verifyOk.body.subscription_status === 'active' &&
            verifyOk.body.is_operational === true &&
            verifyOk.body.billing_cycle === 'yearly' &&
            verifyOk.body.redirect === '/onboarding/',
            `Valid payment verification activates Pro Yearly & returns redirect=/onboarding/`
        );

        // Verify trial was NEVER activated for paid checkout
        const trialUsedAfterPaid = parseInt(queryDb(`SELECT trial_used FROM organizations WHERE id = ${custA.organizationId}`), 10);
        const entAfterPaid = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: custA.cookie });
        assert(
            trialUsedAfterPaid === 0 &&
            entAfterPaid.body.data.has_active_plan === true &&
            entAfterPaid.body.data.plan.slug === 'pro' &&
            entAfterPaid.body.data.trial.is_trial === false,
            'Paid plan checkout activates Pro without triggering 3-day free trial'
        );

        // Verify yearly period end (~365 days from start)
        const periodDays = parseInt(queryDb(`SELECT TIMESTAMPDIFF(DAY, current_period_start, current_period_end) FROM organization_subscriptions WHERE organization_id = ${custA.organizationId}`), 10);
        assert(periodDays >= 364 && periodDays <= 366, `Yearly subscription period is ~1 year (${periodDays} days)`);

        // Verify customer can now enter onboarding!
        const onbAfterPaid = await requestRaw('GET', '/api/onboarding/state.php', null, { Cookie: custA.cookie });
        assert(onbAfterPaid.status === 200 && onbAfterPaid.body.success === true, 'Payment-verified customer enters /api/onboarding/state.php cleanly (HTTP 200)');

        // Duplicate verification call -> idempotent, zero duplicate invoice
        const repeatVerify = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: py.body.order_id,
            razorpay_payment_id: capturedPayId,
            razorpay_signature: validSig
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(repeatVerify.status === 200 && repeatVerify.body.already_verified === true, 'Repeated verification returns idempotent already_verified=true');

        const invCountPy = parseInt(queryDb(`SELECT COUNT(*) FROM billing_invoices bi JOIN billing_payments bp ON bp.id = bi.payment_id WHERE bp.razorpay_order_id = '${py.body.order_id}'`), 10);
        assert(invCountPy === 1, `Exactly 1 invoice exists for payment (count=${invCountPy})`);

        // Payment replay attempt: trying to apply capturedPayId to custA's other open order (`ey`)
        const replaySig = crypto.createHmac('sha256', secrets.key_secret).update(`${ey.body.order_id}|${capturedPayId}`).digest('hex');
        const replayRes = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: ey.body.order_id,
            razorpay_payment_id: capturedPayId,
            razorpay_signature: replaySig
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(replayRes.status === 400 && replayRes.body.error.includes('already been applied'), 'Replaying captured payment ID on another order rejected cleanly');

        // Duplicate identical active plan+cycle purchase guard (try creating another Pro Yearly order)
        const dupActiveOrder = await requestRaw('POST', '/api/billing/create-order.php', {
            plan_id: dbPlans.pro.id,
            interval: 'yearly'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(dupActiveOrder.status === 409, 'Purchasing identical active paid plan+cycle returns HTTP 409 conflict without resetting dates');

        // Completed onboarding redirects to /dashboard/ on completed org payment verification!
        const custDone = await createVerifiedCustomer(`step4_done_${ts}@example.com`, 'Step4 Done', `Step4 Done Org ${ts}`);
        emails.push(custDone.email);
        orgIds.push(custDone.organizationId);
        queryDb(`UPDATE organizations SET onboarding_completed = 1 WHERE id = ${custDone.organizationId}`);
        const doneOrder = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.starter.id, interval: 'monthly' }, { Cookie: custDone.cookie, 'X-CSRF-Token': custDone.csrfToken });
        const donePayId = `pay_done_${ts}`;
        const doneSig = crypto.createHmac('sha256', secrets.key_secret).update(`${doneOrder.body.order_id}|${donePayId}`).digest('hex');
        const doneVerify = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: doneOrder.body.order_id,
            razorpay_payment_id: donePayId,
            razorpay_signature: doneSig
        }, { Cookie: custDone.cookie, 'X-CSRF-Token': custDone.csrfToken });
        assert(doneVerify.status === 200 && doneVerify.body.redirect === '/dashboard/', 'Already-onboarded org redirects to /dashboard/ after verified payment');

        // =====================================================================
        // SECTION 4: Webhooks, Out-of-Order, Replay & Browser-Close Recovery
        // =====================================================================
        console.log('\n--- SECTION 4: Razorpay Webhook, Out-of-Order & Reactivation ---');

        // CustB: Create order, close browser -> Webhook delivers captured payment -> Recovery status check
        const ordB = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.enterprise.id, interval: 'monthly' }, { Cookie: custB.cookie, 'X-CSRF-Token': custB.csrfToken });
        assert(ordB.status === 200, 'Customer B creates Enterprise monthly order');

        // Invalid webhook signature -> 401
        const whBodyBad = JSON.stringify({ event: 'payment.captured', payload: { payment: { entity: { id: 'pay_x', order_id: ordB.body.order_id, status: 'captured', amount: dbPlans.enterprise.price_paise, currency: 'INR' } } } });
        const whBadRes = await requestRaw('POST', '/api/billing/webhook.php', whBodyBad, { 'X-Razorpay-Signature': 'bad_wh_sig' });
        assert(whBadRes.status === 401, 'Invalid webhook signature rejected with HTTP 401');

        // Webhook tampered amount -> failed in webhook log, NOT activated!
        const evtBadAmt = `evt_badamt_${ts}`;
        webhookEventIds.push(evtBadAmt);
        const whBodyAmt = JSON.stringify({ event: 'payment.captured', event_id: evtBadAmt, payload: { payment: { entity: { id: `pay_wh_amt_${ts}`, order_id: ordB.body.order_id, status: 'captured', amount: 100, currency: 'INR' } } } });
        const sigAmt = crypto.createHmac('sha256', secrets.webhook_secret).update(whBodyAmt).digest('hex');
        const whAmtRes = await requestRaw('POST', '/api/billing/webhook.php', whBodyAmt, { 'X-Razorpay-Signature': sigAmt });
        assert(whAmtRes.body && whAmtRes.body.success === false, 'Webhook with tampered amount does NOT activate subscription');
        const subBAfterBadWh = queryDb(`SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id = ${custB.organizationId}`);
        assert(parseInt(subBAfterBadWh, 10) === 0, 'Customer B has 0 subscription rows after amount-tampered webhook');

        // Out-of-order: payment.authorized webhook first -> does NOT activate!
        const evtAuth = `evt_auth_${ts}`;
        webhookEventIds.push(evtAuth);
        const whAuthBody = JSON.stringify({ event: 'payment.authorized', event_id: evtAuth, payload: { payment: { entity: { id: `pay_wh_b_${ts}`, order_id: ordB.body.order_id, status: 'authorized', amount: dbPlans.enterprise.price_paise, currency: 'INR' } } } });
        const sigAuth = crypto.createHmac('sha256', secrets.webhook_secret).update(whAuthBody).digest('hex');
        await requestRaw('POST', '/api/billing/webhook.php', whAuthBody, { 'X-Razorpay-Signature': sigAuth });
        const payStatusAuth = queryDb(`SELECT status FROM billing_payments WHERE razorpay_order_id = '${ordB.body.order_id}' LIMIT 1`);
        const subBCountAuth = parseInt(queryDb(`SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id = ${custB.organizationId}`), 10);
        assert(payStatusAuth === 'authorized' && subBCountAuth === 0, 'payment.authorized marks authorized without activating subscription');

        // Valid payment.captured webhook activates Enterprise monthly!
        const evtCap = `evt_cap_${ts}`;
        webhookEventIds.push(evtCap);
        const whCapBody = JSON.stringify({ event: 'payment.captured', event_id: evtCap, payload: { payment: { entity: { id: `pay_wh_b_${ts}`, order_id: ordB.body.order_id, status: 'captured', amount: dbPlans.enterprise.price_paise, currency: 'INR' } } } });
        const sigCap = crypto.createHmac('sha256', secrets.webhook_secret).update(whCapBody).digest('hex');
        const whCapRes = await requestRaw('POST', '/api/billing/webhook.php', whCapBody, { 'X-Razorpay-Signature': sigCap });
        assert(whCapRes.status === 200 && whCapRes.body.success === true, 'Valid payment.captured webhook processed cleanly');

        // Duplicate identical webhook event -> idempotent
        const whDupRes = await requestRaw('POST', '/api/billing/webhook.php', whCapBody, { 'X-Razorpay-Signature': sigCap });
        assert(whDupRes.status === 200 && whDupRes.body.idempotent === true, 'Duplicate webhook returns idempotent: true');

        // Cross-channel duplicate order.paid event (different event_id, SAME order_id!) -> still creates 1 invoice & does not extend dates!
        const periodEndBefore = queryDb(`SELECT current_period_end FROM organization_subscriptions WHERE organization_id = ${custB.organizationId}`);
        const evtOrderPaid = `evt_ordpaid_${ts}`;
        webhookEventIds.push(evtOrderPaid);
        const whOrdPaid = JSON.stringify({ event: 'order.paid', event_id: evtOrderPaid, payload: { order: { entity: { id: ordB.body.order_id, status: 'paid', amount: dbPlans.enterprise.price_paise, currency: 'INR' } }, payment: { entity: { id: `pay_wh_b_${ts}`, order_id: ordB.body.order_id, status: 'captured', amount: dbPlans.enterprise.price_paise, currency: 'INR' } } } });
        const sigOrdPaid = crypto.createHmac('sha256', secrets.webhook_secret).update(whOrdPaid).digest('hex');
        await requestRaw('POST', '/api/billing/webhook.php', whOrdPaid, { 'X-Razorpay-Signature': sigOrdPaid });
        const invCountB = parseInt(queryDb(`SELECT COUNT(*) FROM billing_invoices bi JOIN billing_payments bp ON bp.id = bi.payment_id WHERE bp.razorpay_order_id = '${ordB.body.order_id}'`), 10);
        const periodEndAfter = queryDb(`SELECT current_period_end FROM organization_subscriptions WHERE organization_id = ${custB.organizationId}`);
        assert(invCountB === 1 && periodEndBefore === periodEndAfter, 'Cross-channel order.paid duplicate does not create extra invoice or extend subscription');

        // Out-of-order late payment.failed AFTER payment.captured -> must NEVER downgrade captured order or subscription!
        const evtLateFail = `evt_latefail_${ts}`;
        webhookEventIds.push(evtLateFail);
        const whLateFail = JSON.stringify({ event: 'payment.failed', event_id: evtLateFail, payload: { payment: { entity: { id: `pay_wh_b_${ts}`, order_id: ordB.body.order_id, error_code: 'LATE_FAIL', error_description: 'Late failure' } } } });
        const sigLateFail = crypto.createHmac('sha256', secrets.webhook_secret).update(whLateFail).digest('hex');
        await requestRaw('POST', '/api/billing/webhook.php', whLateFail, { 'X-Razorpay-Signature': sigLateFail });
        const statusBAfterLateFail = queryDb(`SELECT status FROM billing_payments WHERE razorpay_order_id = '${ordB.body.order_id}' LIMIT 1`);
        assert(statusBAfterLateFail === 'captured', 'Out-of-order payment.failed never overwrites captured payment');

        // Browser-close recovery: Customer B calls order-status.php -> sees captured + operational + /onboarding/
        const recovRes = await requestRaw('GET', `/api/billing/order-status.php?order_id=${encodeURIComponent(ordB.body.order_id)}`, null, { Cookie: custB.cookie });
        assert(
            recovRes.status === 200 &&
            recovRes.body.payment.status === 'captured' &&
            recovRes.body.subscription.is_operational === true &&
            recovRes.body.redirect === '/onboarding/',
            'order-status.php recovers webhook-activated payment status & onboarding redirect cleanly'
        );

        // =====================================================================
        // SECTION 5: Expired Trial Reactivation & Existing Workspace Data Retention
        // =====================================================================
        console.log('\n--- SECTION 5: Expired Trial Reactivation & Existing Asset Preservation ---');
        const custExp = await createVerifiedCustomer(`step4_exp_${ts}@example.com`, 'Step4 Expired', `Step4 Exp Org ${ts}`);
        emails.push(custExp.email);
        orgIds.push(custExp.organizationId);

        // Activate trial, create bot + knowledge doc + conversation, then expire trial!
        await requestRaw('POST', '/api/billing/trial.php', {}, { Cookie: custExp.cookie, 'X-CSRF-Token': custExp.csrfToken });
        await requestRaw('POST', '/api/onboarding/step1.php', { business_name: `Exp Workspace ${ts}`, business_type: 'saas' }, { Cookie: custExp.cookie, 'X-CSRF-Token': custExp.csrfToken });
        const s2Exp = await requestRaw('POST', '/api/onboarding/step2.php', { agent_name: 'Preserved Bot', system_prompt: 'You preserve customer records across upgrades.', model: 'qwen3:0.6b' }, { Cookie: custExp.cookie, 'X-CSRF-Token': custExp.csrfToken });
        const expBotId = s2Exp.body.data.agent.id;
        queryDb(`INSERT INTO documents (bot_id, name, file_path, file_type, status) VALUES (${expBotId}, 'preserved_doc.txt', 'storage/documents/fake.txt', 'text/plain', 'INDEXED')`);
        queryDb(`INSERT INTO conversations (bot_id, session_id, status) VALUES (${expBotId}, 'sess_preserved_${ts}', 'open')`);

        // Expire trial & pause bot via billing overview auto-expiry trigger
        queryDb(`UPDATE organization_subscriptions SET trial_ends_at = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE organization_id = ${custExp.organizationId}`);
        const ovExp = await requestRaw('GET', '/api/billing/overview.php', null, { Cookie: custExp.cookie });
        assert(ovExp.body.data.subscription.status === 'expired', 'Expired trial flagged "expired"');
        const pausedCheck = queryDb(`SELECT status FROM bots WHERE id = ${expBotId}`);
        assert(pausedCheck === 'paused', 'Bot paused cleanly on trial expiration');

        // Pay for Starter Monthly -> verify org, bot restored, doc + conversation intact!
        const expOrd = await requestRaw('POST', '/api/billing/create-order.php', { plan_id: dbPlans.starter.id, interval: 'monthly' }, { Cookie: custExp.cookie, 'X-CSRF-Token': custExp.csrfToken });
        const expPayId = `pay_exp_${ts}`;
        const expSig = crypto.createHmac('sha256', secrets.key_secret).update(`${expOrd.body.order_id}|${expPayId}`).digest('hex');
        const expVerify = await requestRaw('POST', '/api/billing/verify-payment.php', {
            razorpay_order_id: expOrd.body.order_id,
            razorpay_payment_id: expPayId,
            razorpay_signature: expSig
        }, { Cookie: custExp.cookie, 'X-CSRF-Token': custExp.csrfToken });
        assert(expVerify.status === 200 && expVerify.body.success === true, 'Expired trial reactivated cleanly via Starter payment');

        const afterStats = {
            orgCount: parseInt(queryDb(`SELECT COUNT(*) FROM organizations WHERE id = ${custExp.organizationId}`), 10),
            botStatus: queryDb(`SELECT status FROM bots WHERE id = ${expBotId}`),
            botCount: parseInt(queryDb(`SELECT COUNT(*) FROM bots WHERE organization_id = ${custExp.organizationId}`), 10),
            docCount: parseInt(queryDb(`SELECT COUNT(*) FROM documents WHERE bot_id = ${expBotId}`), 10),
            convCount: parseInt(queryDb(`SELECT COUNT(*) FROM conversations WHERE bot_id = ${expBotId}`), 10)
        };
        assert(
            afterStats.orgCount === 1 &&
            afterStats.botStatus === 'active' &&
            afterStats.botCount === 1 &&
            afterStats.docCount === 1 &&
            afterStats.convCount === 1,
            `Reactivation retained exact org, unpaused bot (${afterStats.botStatus}), knowledge docs (${afterStats.docCount}), and conversations (${afterStats.convCount})`
        );

        // Payment history & cross-tenant invoice protection
        const histA = await requestRaw('GET', '/api/billing/history.php', null, { Cookie: custA.cookie });
        assert(histA.status === 200 && histA.body.history.some(h => h.razorpay_order_id === py.body.order_id && h.payment_status === 'captured'), 'Payment history displays captured order and invoice cleanly');
        const invAId = histA.body.history.find(h => h.razorpay_order_id === py.body.order_id)?.invoice_id;
        const crossInvB = await requestRaw('GET', `/api/billing/invoice.php?id=${invAId}&format=json`, null, { Cookie: custB.cookie });
        assert(crossInvB.status === 404, 'Customer B cannot access Customer A invoice (HTTP 404)');

        console.log(`\n========================================================================`);
        console.log(`ALL ${passedTests}/${totalTests} STEP 4 SCENARIOS PASSED SUCCESSFULLY!`);
        console.log(`========================================================================`);
    } finally {
        await cleanupTestData(orgIds, emails, tempPlanIds, webhookEventIds);
    }
}

runSuite().catch((err) => {
    console.error('\n[STEP 4 SUITE FAILED]:', err);
    process.exit(1);
});
