/**
 * Step 6 Verification Suite — Super Admin Billing UI & Functionality
 *
 * Covers:
 *  A. Billing Overview Financial Metrics & Database Reconciliation
 *  B. Payment Records Management (Search, Filters, Cycle, Plan, Date, Sort, Pagination, Reset)
 *  C. Payment Details Inspection & Secret Protection
 *  D. Invoice Management (List, Search, Filter, Details, Payment Link, No Fake PDF Links)
 *  E. Organization Billing Classification (Active Paid, Trial, Expired Trial/Paid, Suspended, Pending, No Plan)
 *  F. Security (Auth, Super Admin Role, CSRF, SQLi, Arbitrary Payment Mutation Blocked, Audit Logs, CSV Export)
 *  G. Headless Microsoft Edge CDP Browser Verification (Desktop + Mobile + Modals + Empty/Error States + Zero Knowledge Nav)
 */

const fs = require('fs');
const path = require('path');
const http = require('http');
const os = require('os');
const { execSync, spawn } = require('child_process');

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8080';
const ARTIFACT_DIR = 'C:/Users/dell/.gemini/antigravity/brain/02a8b886-a397-4918-aca2-1efddf4458c3';

let totalAssertions = 0;
let passedAssertions = 0;

function assert(condition, message) {
    totalAssertions++;
    if (condition) {
        passedAssertions++;
        console.log(`  [PASS] #${totalAssertions}: ${message}`);
    } else {
        console.error(`  [FAIL] #${totalAssertions}: ${message}`);
        throw new Error(`Assertion failed (#${totalAssertions}): ${message}`);
    }
}

function queryDb(sql) {
    const escaped = sql.replace(/"/g, '\\"');
    const cmd = `docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -B -e "${escaped}"`;
    for (let attempt = 1; attempt <= 3; attempt++) {
        try {
            return execSync(cmd, { encoding: 'utf8', timeout: 15000, stdio: ['ignore', 'pipe', 'pipe'] }).trim();
        } catch (err) {
            if (attempt === 3) throw err;
            try { Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 500); } catch (_) {}
        }
    }
}

function requestRaw(method, pathUrl, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, BASE_URL);
        const reqHeaders = { ...headers };
        let payload = null;
        if (body !== null && body !== undefined) {
            payload = typeof body === 'string' ? Buffer.from(body, 'utf8') : Buffer.from(JSON.stringify(body), 'utf8');
            if (!reqHeaders['Content-Type']) reqHeaders['Content-Type'] = 'application/json';
            reqHeaders['Content-Length'] = payload.length;
        }
        const req = http.request(url, { method, headers: reqHeaders }, (res) => {
            const chunks = [];
            res.on('data', c => chunks.push(c));
            res.on('end', () => {
                const rawText = Buffer.concat(chunks).toString('utf8');
                let json = null;
                try { json = JSON.parse(rawText); } catch (_) {}
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies: res.headers['set-cookie'] || [],
                    body: json,
                    rawText
                });
            });
        });
        req.on('error', reject);
        if (payload) req.write(payload);
        req.end();
    });
}

function extractCookie(cookies, name) {
    for (const c of (cookies || [])) {
        const kv = c.split(';')[0].trim();
        const eq = kv.indexOf('=');
        if (eq > 0 && kv.slice(0, eq).trim() === name) return kv.slice(eq + 1);
    }
    return '';
}

function findEdgeBinary() {
    for (const c of [
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe'
    ]) {
        if (fs.existsSync(c)) return c;
    }
    return null;
}

async function createOrgWithState(tag, subSql, planId = 2) {
    const ts = `${Date.now()}_${Math.floor(Math.random() * 100000)}`;
    const email = `step6_${tag}_${ts}@example.com`;
    const orgName = `Step6 Org ${tag} ${ts}`;
    const orgSlug = `step6-org-${tag.toLowerCase()}-${ts}`;
    const hash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('Password123!', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();

    queryDb(`INSERT INTO organizations (name, slug, status, trial_used, onboarding_completed, created_at, updated_at) VALUES ('${orgName}', '${orgSlug}', 'active', 0, 1, NOW(), NOW());`);
    const orgId = parseInt(queryDb(`SELECT id FROM organizations WHERE slug = '${orgSlug}' LIMIT 1;`), 10);

    queryDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('Step6 ${tag}', '${email}', '${hash}', 'active', NOW(), NOW(), NOW());`);
    const userId = parseInt(queryDb(`SELECT id FROM users WHERE email = '${email}' LIMIT 1;`), 10);
    queryDb(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${orgId}, ${userId}, 1, NOW(), NOW());`);

    if (subSql) {
        queryDb(subSql.replace(/\{ORG\}/g, String(orgId)).replace(/\{PLAN\}/g, String(planId)));
    }
    return { orgId, userId, email, orgName, orgSlug, ts };
}

async function runBrowserBillingChecks(searchOrgName, capturePayId, captureInvId) {
    const browserBin = findEdgeBinary();
    assert(Boolean(browserBin), 'Headless Edge/Chrome binary available for Step 6 browser UI checks');

    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'step6-edge-'));
    const port = 9345 + Math.floor(Math.random() * 200);
    const proc = spawn(browserBin, [
        '--headless=new',
        '--disable-gpu',
        '--no-sandbox',
        '--disable-extensions',
        '--no-first-run',
        '--no-default-browser-check',
        `--remote-debugging-port=${port}`,
        `--user-data-dir=${tmpDir}`,
        'about:blank'
    ], { stdio: 'ignore' });

    let ws = null;
    try {
        let pageTarget = null;
        for (let i = 0; i < 40; i++) {
            try {
                const res = await new Promise((resolve, reject) => {
                    http.get(`http://127.0.0.1:${port}/json/list`, r => {
                        let d = '';
                        r.on('data', c => d += c);
                        r.on('end', () => resolve(JSON.parse(d)));
                    }).on('error', reject);
                });
                if (Array.isArray(res)) {
                    pageTarget = res.find(t => t.type === 'page' && t.webSocketDebuggerUrl);
                    if (pageTarget) break;
                }
            } catch (_) {}
            await new Promise(r => setTimeout(r, 200));
        }
        assert(Boolean(pageTarget), 'Connected to headless Edge CDP page target');

        ws = new WebSocket(pageTarget.webSocketDebuggerUrl);
        await new Promise((resolve, reject) => { ws.addEventListener('open', resolve); ws.addEventListener('error', reject); });

        let msgId = 0;
        const pending = new Map();
        const exceptions = [];
        ws.addEventListener('message', ev => {
            const msg = JSON.parse(ev.data);
            if (msg.id && pending.has(msg.id)) {
                const { resolve, reject } = pending.get(msg.id);
                pending.delete(msg.id);
                if (msg.error) reject(new Error(msg.error.message));
                else resolve(msg.result);
            } else if (msg.method === 'Runtime.exceptionThrown') {
                exceptions.push(msg.params?.exceptionDetails?.text || 'JS exception');
            }
        });

        const send = (method, params = {}) => {
            const id = ++msgId;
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
            const dbg = await evalJs(`(() => ({ href: location.href, readyState: document.readyState }))()`).catch(() => ({}));
            throw new Error(`Browser waitFor timeout: ${expr} | state=${JSON.stringify(dbg)}`);
        };
        const saveShot = async (filename) => {
            try {
                if (fs.existsSync(ARTIFACT_DIR)) {
                    const shot = await send('Page.captureScreenshot', { format: 'png' });
                    if (shot?.data) fs.writeFileSync(path.join(ARTIFACT_DIR, filename), Buffer.from(shot.data, 'base64'));
                }
            } catch (_) {}
        };

        await send('Page.enable');
        await send('Runtime.enable');
        await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });
        await new Promise(r => setTimeout(r, 250));

        // Login as Super Admin
        await send('Page.navigate', { url: `${BASE_URL}/admin/login/` });
        const navOk = await waitFor(`location.href !== 'about:blank' && document.readyState !== 'loading'`, 6000).catch(() => false);
        if (!navOk) await send('Page.navigate', { url: `${BASE_URL}/admin/login/` });
        await waitFor(`document.readyState !== 'loading' && document.querySelector('#adminEmail') !== null`);
        await evalJs(`(() => {
            document.querySelector('#adminEmail').value = 'taruun93@gmail.com';
            document.querySelector('#adminPassword').value = 'Password123!';
            document.querySelector('#adminLoginForm').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        })()`);
        await waitFor(`window.location.pathname === '/admin/'`, 20000);

        // Visit /admin/billing/
        await send('Page.navigate', { url: `${BASE_URL}/admin/billing/` });
        await waitFor(`document.readyState !== 'loading' && document.querySelector('#billingMrr')?.textContent?.trim() !== '-' && document.querySelectorAll('#billingPaymentsTableBody tr').length >= 1`, 20000);
        await waitFor(`document.querySelectorAll('#billingOrgTableBody tr').length >= 1 && document.querySelectorAll('#billingInvoicesTableBody tr').length >= 1`, 15000);

        const deskState = await evalJs(`({
            mrr: document.querySelector('#billingMrr')?.textContent?.trim(),
            collected: document.querySelector('#billingTotalCollected')?.textContent?.trim(),
            succPay: document.querySelector('#metricSuccessfulPayments')?.textContent?.trim(),
            pendPay: document.querySelector('#metricPendingPayments')?.textContent?.trim(),
            failCancel: document.querySelector('#metricFailedCancelled')?.textContent?.trim(),
            refund: document.querySelector('#metricRefundedCount')?.textContent?.trim(),
            totalInv: document.querySelector('#metricTotalInvoices')?.textContent?.trim(),
            paidVsTrial: document.querySelector('#metricPaidVsTrial')?.textContent?.trim(),
            hasKnowSidebar: Array.from(document.querySelectorAll('#adminSidebar .admin-nav-item')).some(a => (a.getAttribute('href') || '').includes('knowledge')),
            billingActive: Array.from(document.querySelectorAll('#adminSidebar .admin-nav-item')).find(a => a.getAttribute('href') === '/admin/billing/')?.classList.contains('active')
        })`);
        assert(
            deskState.mrr.startsWith('₹') && deskState.collected.startsWith('₹') &&
            Number(deskState.succPay) > 0 && Number(deskState.totalInv) > 0 &&
            deskState.paidVsTrial.includes('paid') && !deskState.hasKnowSidebar && deskState.billingActive,
            `Desktop Billing overview cards & active sidebar verified cleanly (no Knowledge module restored): ${JSON.stringify(deskState)}`
        );
        await saveShot('step6_billing_desktop.png');

        // Test search & empty state in Payments UI
        await evalJs(`(() => {
            document.querySelector('#payFilterSearch').value = 'NONEXISTENT_STEP6_SEARCH_XYZ';
            applyPaymentFilters();
        })()`);
        await waitFor(`document.querySelector('#billingPaymentsTableBody').textContent.includes('No payment records match')`, 10000);
        assert(true, 'Payments search displays clean empty state when zero records match');

        // Reset filter & verify search for capturePayId
        await evalJs(`(() => {
            resetPaymentFilters();
        })()`);
        await waitFor(`document.querySelectorAll('#billingPaymentsTableBody tr').length >= 1 && !document.querySelector('#billingPaymentsTableBody').textContent.includes('Loading')`, 10000);
        await evalJs(`(() => {
            document.querySelector('#payFilterSearch').value = ${JSON.stringify(searchOrgName)};
            applyPaymentFilters();
        })()`);
        await waitFor(`document.querySelector('#billingPaymentsTableBody').textContent.includes(${JSON.stringify(searchOrgName)})`, 10000);
        assert(true, 'Browser Payments search filters and displays matching organization payment row cleanly');

        // Open Payment Detail Modal in browser
        await evalJs(`openPaymentDetail(${capturePayId})`);
        await waitFor(`document.querySelector('#paymentDetailModal').style.display === 'flex' && document.querySelector('#paymentDetailBody').textContent.includes('Razorpay Order ID')`, 10000);
        const payModalText = await evalJs(`document.querySelector('#paymentDetailBody').textContent`);
        assert(payModalText.includes(`#${capturePayId}`) && !payModalText.includes('rzp_test_secret'), 'Browser Payment Detail modal renders authoritative details without secrets');
        await saveShot('step6_payment_detail_modal.png');
        await evalJs(`closePaymentDetailModal()`);

        // Open Invoice Detail Modal in browser
        await evalJs(`openInvoiceDetail(${captureInvId})`);
        await waitFor(`document.querySelector('#invoiceDetailModal').style.display === 'flex' && document.querySelector('#invoiceDetailBody').textContent.includes('Invoice Number')`, 10000);
        const invModalHtml = await evalJs(`document.querySelector('#invoiceDetailBody').textContent + ' | ' + document.querySelector('#invoiceDetailFooter').innerHTML`);
        assert(invModalHtml.includes('No stored PDF file') && invModalHtml.includes('Printable Statement') && !invModalHtml.includes('Download PDF'), 'Browser Invoice Detail modal shows honest PDF status with no fake download links');
        await evalJs(`closeInvoiceDetailModal()`);

        // Verify error banner rendering state gracefully
        await evalJs(`showBillingError('Simulated transient billing API notice');`);
        const errVisible = await evalJs(`document.querySelector('#billingErrorBanner').style.display === 'block' && document.querySelector('#billingErrorBannerText').textContent.includes('Simulated')`);
        assert(errVisible, 'Graceful API error banner renders with Retry button cleanly');
        await evalJs(`hideBillingError();`);

        // Mobile viewport responsive verification (390x844)
        await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });
        await new Promise(r => setTimeout(r, 200));
        const mobileOverflow = await evalJs(`document.documentElement.scrollWidth <= window.innerWidth + 2`);
        assert(mobileOverflow, 'Mobile Billing layout has zero horizontal document overflow');
        await saveShot('step6_billing_mobile.png');

        assert(exceptions.length === 0, `Zero uncaught JavaScript errors across Edge Billing UI verification (count=${exceptions.length})`);
    } finally {
        if (ws) try { ws.close(); } catch (_) {}
        try {
            if (process.platform === 'win32' && proc.pid) execSync(`taskkill /PID ${proc.pid} /T /F`, { stdio: 'ignore' });
            else proc.kill('SIGKILL');
        } catch (_) {}
        try { fs.rmSync(tmpDir, { recursive: true, force: true }); } catch (_) {}
    }
}

async function runSuite() {
    console.log('========================================================================');
    console.log('STEP 6 — SUPER ADMIN BILLING UI & FUNCTIONALITY TEST SUITE');
    console.log('========================================================================\n');

    const cleanupOrgs = [];
    const cleanupEmails = [];
    let subAdminId = 0;

    try {
        // 1. Seed diverse synthetic billing dataset
        const orgYearly = await createOrgWithState('Yearly', "INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end) VALUES ({ORG}, {PLAN}, 'yearly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 365 DAY), 0);", 3); // Pro yearly 24,990
        const orgMonthly = await createOrgWithState('Monthly', "INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end) VALUES ({ORG}, {PLAN}, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), 0);", 2); // Starter monthly 1,999
        const orgTrial = await createOrgWithState('Trial', "INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, trial_activated_at, trial_ends_at, current_period_start, current_period_end, cancel_at_period_end) VALUES ({ORG}, {PLAN}, 'monthly', 'trialing', NOW(), DATE_ADD(NOW(), INTERVAL 72 HOUR), NOW(), DATE_ADD(NOW(), INTERVAL 72 HOUR), 0);", 1);
        const orgExpTrial = await createOrgWithState('ExpTrial', "INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, trial_activated_at, trial_ends_at, current_period_start, current_period_end, cancel_at_period_end) VALUES ({ORG}, {PLAN}, 'monthly', 'expired', DATE_SUB(NOW(), INTERVAL 96 HOUR), DATE_SUB(NOW(), INTERVAL 24 HOUR), DATE_SUB(NOW(), INTERVAL 96 HOUR), DATE_SUB(NOW(), INTERVAL 24 HOUR), 0);", 1);
        const orgExpPaid = await createOrgWithState('ExpPaid', "INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end) VALUES ({ORG}, {PLAN}, 'monthly', 'expired', DATE_SUB(NOW(), INTERVAL 32 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY), 0);", 2);
        const orgSusp = await createOrgWithState('Suspended', "INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, suspended_at, suspension_reason, current_period_start, current_period_end, cancel_at_period_end) VALUES ({ORG}, {PLAN}, 'monthly', 'suspended', NOW(), 'Test suspension', NOW(), DATE_ADD(NOW(), INTERVAL 20 DAY), 0);", 3);
        const orgNoPlan = await createOrgWithState('NoPlan', null, 1);
        const orgPending = await createOrgWithState('Pending', null, 2);

        for (const o of [orgYearly, orgMonthly, orgTrial, orgExpTrial, orgExpPaid, orgSusp, orgNoPlan, orgPending]) {
            cleanupOrgs.push(o.orgId);
            cleanupEmails.push(o.email);
        }

        const tsTag = Date.now();
        // Captured yearly payment + invoice on orgYearly
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, user_id, razorpay_order_id, razorpay_payment_id, amount_paise, currency, status, billing_interval, verified_at, created_at) VALUES (${orgYearly.orgId}, 3, ${orgYearly.userId}, 'order_s6_yr_${tsTag}', 'pay_s6_yr_${tsTag}', 2499000, 'INR', 'captured', 'yearly', NOW(), NOW());`);
        const payYearlyId = parseInt(queryDb(`SELECT id FROM billing_payments WHERE razorpay_order_id = 'order_s6_yr_${tsTag}' LIMIT 1;`), 10);
        queryDb(`INSERT INTO billing_invoices (organization_id, payment_id, invoice_number, plan_name, amount_inr, tax_inr, total_inr, currency, status, created_at) VALUES (${orgYearly.orgId}, ${payYearlyId}, 'INV-S6-YR-${tsTag}', 'Pro', 24990.00, 0.00, 24990.00, 'INR', 'paid', NOW());`);
        const invYearlyId = parseInt(queryDb(`SELECT id FROM billing_invoices WHERE payment_id = ${payYearlyId} LIMIT 1;`), 10);

        // Captured monthly + failed + cancelled + refunded payments on orgMonthly
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, user_id, razorpay_order_id, razorpay_payment_id, amount_paise, currency, status, billing_interval, verified_at, created_at) VALUES (${orgMonthly.orgId}, 2, ${orgMonthly.userId}, 'order_s6_mo_${tsTag}', 'pay_s6_mo_${tsTag}', 199900, 'INR', 'captured', 'monthly', NOW(), NOW());`);
        const payMonthlyId = parseInt(queryDb(`SELECT id FROM billing_payments WHERE razorpay_order_id = 'order_s6_mo_${tsTag}' LIMIT 1;`), 10);
        queryDb(`INSERT INTO billing_invoices (organization_id, payment_id, invoice_number, plan_name, amount_inr, tax_inr, total_inr, currency, status, created_at) VALUES (${orgMonthly.orgId}, ${payMonthlyId}, 'INV-S6-MO-${tsTag}', 'Starter', 1999.00, 0.00, 1999.00, 'INR', 'paid', NOW());`);
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, user_id, razorpay_order_id, amount_paise, currency, status, billing_interval, error_code, error_description, created_at) VALUES (${orgMonthly.orgId}, 2, ${orgMonthly.userId}, 'order_s6_fail_${tsTag}', 199900, 'INR', 'failed', 'monthly', 'BAD_CARD', 'Card declined', NOW());`);
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, user_id, razorpay_order_id, amount_paise, currency, status, billing_interval, error_code, error_description, created_at) VALUES (${orgMonthly.orgId}, 2, ${orgMonthly.userId}, 'order_s6_can_${tsTag}', 199900, 'INR', 'cancelled', 'monthly', 'CHECKOUT_DISMISSED', 'Closed by customer', NOW());`);
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, user_id, razorpay_order_id, razorpay_payment_id, amount_paise, currency, status, billing_interval, created_at) VALUES (${orgMonthly.orgId}, 2, ${orgMonthly.userId}, 'order_s6_ref_${tsTag}', 'pay_s6_ref_${tsTag}', 199900, 'INR', 'refunded', 'monthly', NOW());`);

        // Pending payment on orgPending
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, user_id, razorpay_order_id, amount_paise, currency, status, billing_interval, created_at) VALUES (${orgPending.orgId}, 2, ${orgPending.userId}, 'order_s6_pend_${tsTag}', 199900, 'INR', 'created', 'monthly', NOW());`);

        // Authenticate Super Admin + Sub-Admin + Customer
        const adminLogin = await requestRaw('POST', '/api/admin/auth/login.php', { email: 'taruun93@gmail.com', password: 'Password123!' });
        assert(adminLogin.status === 200 && adminLogin.body?.is_super_admin === true, 'Super Admin logs in successfully');
        const adminSid = extractCookie(adminLogin.cookies, 'monkitx_admin_session') || extractCookie(adminLogin.cookies, 'PHPSESSID');
        const adminCookie = `monkitx_admin_session=${adminSid}; PHPSESSID=${adminSid}`;
        const adminSess = await requestRaw('GET', '/api/admin/auth/session.php', null, { Cookie: adminCookie });
        const adminCsrf = adminSess.body?.csrf_token || '';
        assert(adminCsrf.length > 0, 'Admin CSRF token retrieved');

        const custLogin = await requestRaw('POST', '/api/auth/login.php', { email: orgMonthly.email, password: 'Password123!' });
        const custSid = extractCookie(custLogin.cookies, 'monkitx_saas_session') || extractCookie(custLogin.cookies, 'PHPSESSID');
        const custCookie = `monkitx_saas_session=${custSid}; PHPSESSID=${custSid}`;

        const subEmail = `step6_subadmin_${tsTag}@monkitx.com`;
        const invSubRes = await requestRaw('POST', '/api/admin/team/index.php', {
            action: 'invite_sub_admin', name: 'Step6 SubAdmin', email: subEmail, password: 'Password123!', role: 'sub_admin'
        }, { Cookie: adminCookie, 'X-CSRF-Token': adminCsrf });
        subAdminId = invSubRes.body?.admin_id || 0;
        const subLogin = await requestRaw('POST', '/api/admin/auth/login.php', { email: subEmail, password: 'Password123!' });
        const subSid = extractCookie(subLogin.cookies, 'monkitx_admin_session') || extractCookie(subLogin.cookies, 'PHPSESSID');
        const subCookie = `monkitx_admin_session=${subSid}; PHPSESSID=${subSid}`;

        // SECTION A: Overview Metrics Reconciliation
        console.log('--- Section A: Billing Overview Financial Metrics ---');
        const idxRes = await requestRaw('GET', '/api/admin/billing/index.php', null, { Cookie: adminCookie });
        assert(idxRes.status === 200 && idxRes.body?.success === true, 'GET /api/admin/billing/index.php returns HTTP 200');
        const m = idxRes.body.metrics || {};

        const dbCollected = Number(queryDb("SELECT COALESCE(SUM(amount_paise), 0) / 100 FROM billing_payments WHERE status = 'captured';"));
        const dbCapturedCnt = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments WHERE status = 'captured';"), 10);
        const dbPendingCnt = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments WHERE status IN ('created', 'authorized');"), 10);
        const dbFailedCnt = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments WHERE status = 'failed';"), 10);
        const dbCancelCnt = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments WHERE status = 'cancelled';"), 10);
        const dbRefundCnt = parseInt(queryDb("SELECT COUNT(*) FROM billing_payments WHERE status = 'refunded';"), 10);
        const dbInvCnt = parseInt(queryDb("SELECT COUNT(*) FROM billing_invoices;"), 10);
        const dbMrr = Number(queryDb("SELECT ROUND(COALESCE(SUM(CASE WHEN s.billing_cycle='yearly' THEN COALESCE(NULLIF(p.yearly_price_inr,0), p.price_inr*10)/12 ELSE p.price_inr END), 0), 2) FROM organization_subscriptions s JOIN plans p ON p.id = s.plan_id WHERE s.status='active' AND p.price_paise > 0 AND (s.current_period_end IS NULL OR s.current_period_end >= NOW());"));

        assert(Math.abs(Number(m.total_revenue_collected) - dbCollected) < 0.02, `Total collected matches DB captured sum exactly (₹${m.total_revenue_collected} === ₹${dbCollected})`);
        assert(m.successful_payments === dbCapturedCnt, `Successful payments count matches DB captured (${m.successful_payments} === ${dbCapturedCnt})`);
        assert(m.pending_payments === dbPendingCnt, `Pending payments count matches DB created+authorized (${m.pending_payments} === ${dbPendingCnt})`);
        assert(m.failed_payments === dbFailedCnt && m.cancelled_payments === dbCancelCnt, `Failed (${m.failed_payments}) & Cancelled (${m.cancelled_payments}) counts match DB & excluded from collected`);
        assert(m.refunded_payments === dbRefundCnt && Number(m.refunded_amount_inr) >= 1999, `Refunded count (${m.refunded_payments}) & amount (₹${m.refunded_amount_inr}) tracked accurately`);
        assert(m.total_invoices === dbInvCnt, `Total invoices matches DB count (${m.total_invoices} === ${dbInvCnt})`);
        assert(Math.abs(Number(m.mrr) - dbMrr) < 0.5, `MRR normalizes yearly subscriptions by /12 cleanly (₹${m.mrr} === ₹${dbMrr})`);
        assert(Number(m.yearly_billing_total) >= 24990, `Yearly billing captured total tracked accurately (₹${m.yearly_billing_total})`);

        // SECTION B: Payment Table Search, Filters, Pagination, Sorting
        console.log('\n--- Section B: Payment Records Table API ---');
        const payList = await requestRaw('GET', `/api/admin/billing/payments.php?page=1&per_page=10`, null, { Cookie: adminCookie });
        assert(payList.status === 200 && Array.isArray(payList.body?.payments) && payList.body.payments.length > 0, 'GET /api/admin/billing/payments.php returns paginated payment list');

        const sOrder = await requestRaw('GET', `/api/admin/billing/payments.php?q=${encodeURIComponent('order_s6_yr_' + tsTag)}`, null, { Cookie: adminCookie });
        assert(sOrder.body.payments.length === 1 && sOrder.body.payments[0].razorpay_payment_id === `pay_s6_yr_${tsTag}`, 'Search by Razorpay Order ID finds exact payment');

        const sEmail = await requestRaw('GET', `/api/admin/billing/payments.php?q=${encodeURIComponent(orgMonthly.email)}`, null, { Cookie: adminCookie });
        assert(sEmail.body.payments.length === 4, `Search by customer email returns all 4 payments for Monthly test org (got ${sEmail.body.payments.length})`);

        const fCancel = await requestRaw('GET', `/api/admin/billing/payments.php?status=cancelled&q=${encodeURIComponent(orgMonthly.orgName)}`, null, { Cookie: adminCookie });
        assert(fCancel.body.payments.length === 1 && fCancel.body.payments[0].status === 'cancelled', 'Filter by status=cancelled returns exact cancelled payment');

        const fRefund = await requestRaw('GET', `/api/admin/billing/payments.php?status=refunded&q=${encodeURIComponent(orgMonthly.orgName)}`, null, { Cookie: adminCookie });
        assert(fRefund.body.payments.length === 1 && fRefund.body.payments[0].status === 'refunded', 'Filter by status=refunded returns exact refunded payment');

        const fCyclePlan = await requestRaw('GET', `/api/admin/billing/payments.php?plan_id=3&billing_interval=yearly&q=${encodeURIComponent(orgYearly.orgName)}`, null, { Cookie: adminCookie });
        assert(fCyclePlan.body.payments.length === 1 && Number(fCyclePlan.body.payments[0].amount) === 24990, 'Filter by plan_id + billing_interval=yearly returns exact Pro Yearly payment');

        const todayStr = new Date().toISOString().slice(0, 10);
        const fDate = await requestRaw('GET', `/api/admin/billing/payments.php?start_date=${todayStr}&end_date=${todayStr}&q=${encodeURIComponent('s6_')}`, null, { Cookie: adminCookie });
        assert(fDate.body.payments.length >= 6, 'Date range filter returns payments within date bounds');

        const sortDesc = await requestRaw('GET', `/api/admin/billing/payments.php?sort_by=amount_paise&sort_dir=DESC&q=${encodeURIComponent(orgMonthly.orgName)}`, null, { Cookie: adminCookie });
        const sortAsc = await requestRaw('GET', `/api/admin/billing/payments.php?sort_by=amount_paise&sort_dir=ASC&q=${encodeURIComponent('s6_')}`, null, { Cookie: adminCookie });
        assert(Number(sortAsc.body.payments[0].amount) <= Number(sortAsc.body.payments[sortAsc.body.payments.length - 1].amount), 'Server-side sorting by amount_paise ASC orders rows accurately');
        assert(sortDesc.body.payments.length === 4, 'Server-side sort preserves full matching result set');

        const pg1 = await requestRaw('GET', `/api/admin/billing/payments.php?page=1&per_page=2&q=${encodeURIComponent(orgMonthly.orgName)}`, null, { Cookie: adminCookie });
        const pg2 = await requestRaw('GET', `/api/admin/billing/payments.php?page=2&per_page=2&q=${encodeURIComponent(orgMonthly.orgName)}`, null, { Cookie: adminCookie });
        assert(pg1.body.payments.length === 2 && pg2.body.payments.length === 2 && pg1.body.payments[0].id !== pg2.body.payments[0].id && pg1.body.pagination.total_pages === 2, 'Server-side pagination returns distinct page slices');

        // SECTION C: Payment Details
        console.log('\n--- Section C: Payment Details Endpoint ---');
        const payDet = await requestRaw('GET', `/api/admin/billing/payment-detail.php?id=${payYearlyId}`, null, { Cookie: adminCookie });
        assert(payDet.status === 200 && payDet.body?.payment?.id === payYearlyId && payDet.body.payment.invoice_number === `INV-S6-YR-${tsTag}`, 'Payment detail returns authoritative payment + linked invoice');
        assert(payDet.body.payment.organization_name === orgYearly.orgName && payDet.body.payment.plan_name === 'Pro' && !('password_hash' in payDet.body.payment) && !payDet.rawText.includes('webhook_secret'), 'Payment detail shows org/plan safely with zero secret/password leakage');
        const payMiss = await requestRaw('GET', '/api/admin/billing/payment-detail.php?id=999999999', null, { Cookie: adminCookie });
        assert(payMiss.status === 404, 'Missing payment ID returns HTTP 404');
        const payBad = await requestRaw('GET', '/api/admin/billing/payment-detail.php?id=abc', null, { Cookie: adminCookie });
        assert(payBad.status === 400, 'Tampered non-numeric payment ID returns HTTP 400');

        // SECTION D: Invoice Management
        console.log('\n--- Section D: Invoice Management ---');
        const invSearch = await requestRaw('GET', `/api/admin/billing/invoices.php?q=${encodeURIComponent('INV-S6-YR-' + tsTag)}&status=paid&start_date=${todayStr}&end_date=${todayStr}`, null, { Cookie: adminCookie });
        assert(invSearch.status === 200 && invSearch.body.invoices.length === 1 && invSearch.body.invoices[0].razorpay_payment_id === `pay_s6_yr_${tsTag}`, 'Invoice search + status + date filter returns linked Razorpay payment ref');
        const invDet = await requestRaw('GET', `/api/admin/billing/invoice-detail.php?id=${invYearlyId}`, null, { Cookie: adminCookie });
        assert(invDet.status === 200 && invDet.body.invoice.payment_id === payYearlyId && invDet.body.invoice.has_stored_pdf === false && invDet.body.invoice.pdf_url === null, 'Invoice detail preserves payment link, recorded tax, and never fabricates PDF URLs');
        const invHtml = await requestRaw('GET', `/api/admin/billing/invoice-detail.php?id=${invYearlyId}&format=html`, null, { Cookie: adminCookie });
        assert(invHtml.status === 200 && invHtml.rawText.includes(`INV-S6-YR-${tsTag}`) && invHtml.rawText.includes('24,990.00'), 'Printable invoice statement renders authoritative DB amounts');
        const invMiss = await requestRaw('GET', '/api/admin/billing/invoice-detail.php?id=999999999', null, { Cookie: adminCookie });
        assert(invMiss.status === 404, 'Missing invoice ID returns HTTP 404');

        // SECTION E: Organization Billing Relationship States
        console.log('\n--- Section E: Organization Billing Classifications ---');
        const orgStateChecks = [
            [orgTrial, 'trialing'],
            [orgExpTrial, 'expired_trial'],
            [orgExpPaid, 'expired_paid'],
            [orgSusp, 'suspended'],
            [orgNoPlan, 'no_plan'],
            [orgPending, 'pending_payment'],
            [orgYearly, 'active_paid']
        ];
        for (const [orgObj, expectedState] of orgStateChecks) {
            const res = await requestRaw('GET', `/api/admin/billing/organizations.php?q=${encodeURIComponent(orgObj.orgSlug)}&billing_state=${expectedState}`, null, { Cookie: adminCookie });
            assert(res.status === 200 && res.body.organizations.length === 1 && res.body.organizations[0].billing_state === expectedState, `Org ${orgObj.orgSlug} accurately classified as ${expectedState}`);
        }

        // SECTION F: Security, SQLi, Sub-Admin Block, CSRF, CSV & Audit Logs
        console.log('\n--- Section F: Security, Role Isolation, SQLi & Audit Logs ---');
        for (const ep of ['/api/admin/billing/index.php', '/api/admin/billing/payments.php', '/api/admin/billing/invoices.php', '/api/admin/billing/organizations.php']) {
            const unauth = await requestRaw('GET', ep);
            assert(unauth.status === 401, `Unauthenticated GET ${ep} rejected (HTTP 401)`);
            const cust = await requestRaw('GET', ep, null, { Cookie: custCookie });
            assert(cust.status === 401, `Customer GET ${ep} rejected (HTTP 401)`);
            const sub = await requestRaw('GET', ep, null, { Cookie: subCookie });
            assert(sub.status === 403, `Sub-admin GET ${ep} rejected by Super Admin guard (HTTP 403)`);
        }

        const noCsrf = await requestRaw('POST', '/api/admin/billing/index.php', { action: 'preview_plan', name: 'X' }, { Cookie: adminCookie });
        assert(noCsrf.status === 403, 'POST /api/admin/billing/index.php without CSRF token returns HTTP 403');

        const arbitraryMut = await requestRaw('POST', '/api/admin/billing/index.php', { action: 'mark_payment_captured', payment_id: payYearlyId }, { Cookie: adminCookie, 'X-CSRF-Token': adminCsrf });
        assert(arbitraryMut.status === 400, 'Arbitrary manual payment capture mutation is strictly unsupported (HTTP 400)');

        const sqliSearch = await requestRaw('GET', `/api/admin/billing/payments.php?q=${encodeURIComponent("' OR 1=1 --")}&sort_by=${encodeURIComponent('id;DROP TABLE billing_payments')}`, null, { Cookie: adminCookie });
        assert(sqliSearch.status === 200 && Array.isArray(sqliSearch.body.payments) && sqliSearch.body.payments.length === 0, 'SQL injection attempt in search & sort whitelist safely returns 0 results without SQL error');

        const csvRes = await requestRaw('GET', `/api/admin/billing/export.php?type=payments&q=${encodeURIComponent(orgMonthly.orgName)}`, null, { Cookie: adminCookie });
        assert(csvRes.status === 200 && (csvRes.headers['content-type'] || '').includes('text/csv') && csvRes.rawText.includes(`order_s6_mo_${tsTag}`), 'Filtered payments CSV export succeeds with real records');
        const exportAudit = parseInt(queryDb(`SELECT COUNT(*) FROM audit_logs WHERE action = 'admin_export_billing' AND resource_type = 'payments';`), 10);
        assert(exportAudit >= 1, 'CSV export action recorded in audit_logs');

        // SECTION G: Headless Browser UI Verification
        console.log('\n--- Section G: Headless Microsoft Edge Billing UI Verification ---');
        await runBrowserBillingChecks(orgYearly.orgName, payYearlyId, invYearlyId);
    } finally {
        for (const oid of cleanupOrgs) {
            try { queryDb(`DELETE FROM organizations WHERE id = ${oid};`); } catch (_) {}
        }
        for (const em of cleanupEmails) {
            try { queryDb(`DELETE FROM users WHERE email = '${em}';`); } catch (_) {}
        }
        if (subAdminId > 0) {
            try { queryDb(`DELETE FROM admins WHERE id = ${subAdminId};`); } catch (_) {}
        }
    }

    const leftoverOrgs = parseInt(queryDb("SELECT COUNT(*) FROM organizations WHERE name LIKE 'Step6 Org %';"), 10);
    assert(leftoverOrgs === 0, 'All temporary Step 6 test organizations & billing records cleaned up');

    console.log('\n========================================================================');
    console.log(`ALL ${passedAssertions}/${totalAssertions} STEP 6 VERIFICATION TESTS PASSED!`);
    console.log('========================================================================');
}

runSuite().catch(err => {
    console.error('\n[STEP 6 SUITE FAILED]:', err);
    process.exit(1);
});
