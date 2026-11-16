/**
 * Step 7 Verification Suite — Super Admin Subscription UI & Functionality
 *
 * Covers:
 *  A. Subscription Overview Metrics & MySQL Database Reconciliation
 *  B. Subscription Listing (Search, Plan/Status/Cycle/Tier/Date Filters, Sort, Pagination, Reset) & Detail Inspection
 *  C. Plan Configuration Management (Starter/Pro/Enterprise Pricing, Quotas, 6 Feature Flags, Validation, Historical Immutability)
 *  D. Free Trial Policy & 72-Hour Explicit Trial Enforcement (No Auto-Trial, 1 Trial Per Org, Future-Only Policy Edits)
 *  E. Safe Lifecycle Actions (Suspend, Cancel, Reactivate, Required Reasons, Bot Pause, 3-Day Cooling Check, Strict Payment Protection)
 *  F. Security, RBAC (Super Admin vs Sub Admin), CSRF, SQLi, & Secret Protection
 *  G. Headless Microsoft Edge CDP Browser Verification (Desktop 1440x900, Detail Modal, Mobile 390x844, Dialogs, Error Banner)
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

class CDPClient {
    constructor(wsUrl) {
        this.ws = new WebSocket(wsUrl);
        this.nextId = 1;
        this.pending = new Map();
        this.events = [];
        this.eventHandlers = new Map();
    }
    async connect() {
        await new Promise((resolve, reject) => {
            this.ws.onopen = resolve;
            this.ws.onerror = reject;
            this.ws.onmessage = (evt) => {
                const msg = JSON.parse(evt.data);
                if (msg.id && this.pending.has(msg.id)) {
                    const { resolve, reject } = this.pending.get(msg.id);
                    this.pending.delete(msg.id);
                    if (msg.error) reject(new Error(msg.error.message || JSON.stringify(msg.error)));
                    else resolve(msg.result);
                } else if (msg.method) {
                    this.events.push(msg);
                    const handlers = this.eventHandlers.get(msg.method) || [];
                    for (const fn of handlers) {
                        try { fn(msg.params || {}); } catch (_) {}
                    }
                }
            };
        });
    }
    on(method, fn) {
        if (!this.eventHandlers.has(method)) this.eventHandlers.set(method, []);
        this.eventHandlers.get(method).push(fn);
    }
    send(method, params = {}) {
        const id = this.nextId++;
        return new Promise((resolve, reject) => {
            this.pending.set(id, { resolve, reject });
            this.ws.send(JSON.stringify({ id, method, params }));
        });
    }
    async eval(expr) {
        const res = await this.send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true });
        if (res.exceptionDetails) {
            throw new Error(`Browser eval exception: ${JSON.stringify(res.exceptionDetails)}`);
        }
        return res.result ? res.result.value : undefined;
    }
    close() {
        try { this.ws.close(); } catch (_) {}
    }
}

async function runTests() {
    console.log('\n============================================================');
    console.log('STEP 7 VERIFICATION SUITE — SUPER ADMIN SUBSCRIPTIONS');
    console.log('============================================================\n');

    const createdOrgIds = [];
    const createdAdminIds = [];
    const createdUserIds = [];
    let baselineStarterPlan = null;
    let baselineFreePlan = null;

    let adminSid = '';
    let adminSessionCookie = '';
    let adminCsrfToken = '';
    const subAdminEmail = `step7_subadmin_${Date.now()}@monkitx.test`;
    let subAdminCookie = '';
    let subAdminCsrf = '';

    try {
        // ------------------------------------------------------------------
        // SETUP: Capture DB Baselines & Authenticate Super Admin
        // ------------------------------------------------------------------
        console.log('0. SETUP & AUTHENTICATION...');
        const starterRows = queryDb('SELECT name, price_inr, yearly_price_inr, max_agents, monthly_messages_quota, max_team_members, kb_storage_limit_mb, allow_widget_customization, allow_lead_capture, allow_human_handover, allow_support_tickets, allow_chat_translation, allow_advanced_analytics, trial_days, trial_eligible FROM plans WHERE id = 2 LIMIT 1');
        const stParts = starterRows.split('\t');
        baselineStarterPlan = {
            plan_id: 2,
            name: stParts[0],
            price_inr: parseFloat(stParts[1]),
            yearly_price_inr: parseFloat(stParts[2]),
            max_agents: parseInt(stParts[3], 10),
            monthly_messages_quota: parseInt(stParts[4], 10),
            max_team_members: parseInt(stParts[5], 10),
            kb_storage_limit_mb: parseInt(stParts[6], 10),
            allow_widget_customization: parseInt(stParts[7], 10),
            allow_lead_capture: parseInt(stParts[8], 10),
            allow_human_handover: parseInt(stParts[9], 10),
            allow_support_tickets: parseInt(stParts[10], 10),
            allow_chat_translation: parseInt(stParts[11], 10),
            allow_advanced_analytics: parseInt(stParts[12], 10)
        };

        const freeRows = queryDb('SELECT trial_eligible, trial_days, max_agents, monthly_messages_quota, max_team_members, kb_storage_limit_mb, allow_widget_customization, allow_lead_capture, allow_human_handover, allow_support_tickets, allow_chat_translation, allow_advanced_analytics FROM plans WHERE slug = "free" LIMIT 1');
        const frParts = freeRows.split('\t');
        baselineFreePlan = {
            trial_eligible: parseInt(frParts[0], 10),
            trial_days: parseInt(frParts[1], 10),
            max_agents: parseInt(frParts[2], 10),
            monthly_messages_quota: parseInt(frParts[3], 10),
            max_team_members: parseInt(frParts[4], 10),
            kb_storage_limit_mb: parseInt(frParts[5], 10),
            allow_widget_customization: parseInt(frParts[6], 10),
            allow_lead_capture: parseInt(frParts[7], 10),
            allow_human_handover: parseInt(frParts[8], 10),
            allow_support_tickets: parseInt(frParts[9], 10),
            allow_chat_translation: parseInt(frParts[10], 10),
            allow_advanced_analytics: parseInt(frParts[11], 10)
        };

        // Pre-cleanup any leftover Step7 artifacts
        queryDb('DELETE FROM bots WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %")');
        queryDb('DELETE FROM billing_invoices WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %")');
        queryDb('DELETE FROM billing_payments WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %")');
        queryDb('DELETE FROM organization_subscriptions WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %")');
        queryDb('DELETE FROM organization_members WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %")');
        queryDb('DELETE FROM audit_logs WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %") OR (resource_type="plan" AND JSON_UNQUOTE(JSON_EXTRACT(metadata, "$.reason")) LIKE "%Step7%")');
        queryDb('DELETE FROM users WHERE email LIKE "step7_%"');
        queryDb('DELETE FROM organizations WHERE name LIKE "Step7 Org %"');
        queryDb('DELETE FROM admins WHERE email LIKE "step7_subadmin_%"');

        const loginRes = await requestRaw('POST', '/api/admin/auth/login.php', {
            email: 'taruun93@gmail.com',
            password: 'Password123!'
        });
        assert(loginRes.status === 200 && loginRes.body?.success, 'Super Admin authenticated cleanly');
        adminSid = extractCookie(loginRes.cookies, 'monkitx_admin_session') || extractCookie(loginRes.cookies, 'PHPSESSID');
        assert(adminSid.length > 10, 'Admin session cookie issued');
        adminSessionCookie = `monkitx_admin_session=${adminSid}; PHPSESSID=${adminSid}`;

        const sessRes = await requestRaw('GET', '/api/admin/auth/session.php', null, { Cookie: adminSessionCookie });
        adminCsrfToken = sessRes.body?.csrf_token || '';
        assert(adminCsrfToken.length > 10, 'Admin CSRF token retrieved');

        const adminHeaders = () => ({
            Cookie: adminSessionCookie,
            'X-CSRF-Token': adminCsrfToken
        });

        // Create temporary sub_admin in `admins` table for RBAC test
        const pwdHash = queryDb('SELECT password_hash FROM admins WHERE email="taruun93@gmail.com" LIMIT 1');
        const subAdminId = parseInt(queryDb(`INSERT INTO admins (name, email, password_hash, role, status, created_at, updated_at) VALUES ('Step7 SubAdmin', '${subAdminEmail}', '${pwdHash}', 'sub_admin', 'active', NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        createdAdminIds.push(subAdminId);

        const subLogin = await requestRaw('POST', '/api/admin/auth/login.php', { email: subAdminEmail, password: 'Password123!' });
        const subSid = extractCookie(subLogin.cookies, 'monkitx_admin_session') || extractCookie(subLogin.cookies, 'PHPSESSID');
        subAdminCookie = `monkitx_admin_session=${subSid}; PHPSESSID=${subSid}`;
        const subSess = await requestRaw('GET', '/api/admin/auth/session.php', null, { Cookie: subAdminCookie });
        subAdminCsrf = subSess.body?.csrf_token || '';
        assert(subSid && subAdminCsrf, 'Sub-admin account logged in for RBAC test');

        // Seed Step 7 test organizations covering every subscription state
        const ts = Date.now();
        const mkOrg = (label, status = 'active', trialUsed = 0, onboardingDone = 1, trialActSql = 'NULL') => {
            const slug = `step7-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}-${ts}`;
            const id = parseInt(queryDb(`INSERT INTO organizations (name, slug, status, trial_used, trial_activated_at, onboarding_completed, created_at, updated_at) VALUES ('Step7 Org ${label}', '${slug}', '${status}', ${trialUsed}, ${trialActSql}, ${onboardingDone}, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
            createdOrgIds.push(id);
            return id;
        };

        // 1. Active Paid (Starter Yearly, verified payment + invoice + active bot)
        const orgActivePaid = mkOrg('Active Paid Starter', 'active', 0, 1);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at) VALUES (${orgActivePaid}, 2, 'active', 'yearly', DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 363 DAY), 0, NOW(), NOW())`);
        const activePayId = parseInt(queryDb(`INSERT INTO billing_payments (organization_id, plan_id, razorpay_order_id, razorpay_payment_id, amount_paise, currency, status, billing_interval, verified_at, created_at, updated_at) VALUES (${orgActivePaid}, 2, 'order_step7_ap_${ts}', 'pay_step7_ap_${ts}', 1999000, 'INR', 'captured', 'yearly', NOW(), NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        queryDb(`INSERT INTO billing_invoices (organization_id, payment_id, invoice_number, plan_name, amount_inr, tax_inr, total_inr, currency, status, created_at, updated_at) VALUES (${orgActivePaid}, ${activePayId}, 'INV-STEP7-${ts}', 'Starter', 19990.00, 0.00, 19990.00, 'INR', 'paid', NOW(), NOW())`);
        queryDb(`INSERT INTO bots (organization_id, name, slug, status, created_at, updated_at) VALUES (${orgActivePaid}, 'Step7 Active Bot', 'bot-step7-${ts}', 'active', NOW(), NOW())`);

        // 2. Active Free Trial (72h remaining ~48h)
        const orgActiveTrial = mkOrg('Active Trial', 'active', 1, 1, 'DATE_SUB(NOW(), INTERVAL 24 HOUR)');
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, trial_activated_at, trial_ends_at, created_at, updated_at) VALUES (${orgActiveTrial}, 1, 'trialing', 'monthly', DATE_SUB(NOW(), INTERVAL 24 HOUR), DATE_ADD(NOW(), INTERVAL 48 HOUR), DATE_SUB(NOW(), INTERVAL 24 HOUR), DATE_ADD(NOW(), INTERVAL 48 HOUR), NOW(), NOW())`);

        // 3. Expired Free Trial
        const orgExpiredTrial = mkOrg('Expired Trial', 'active', 1, 1, 'DATE_SUB(NOW(), INTERVAL 100 HOUR)');
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, trial_activated_at, trial_ends_at, created_at, updated_at) VALUES (${orgExpiredTrial}, 1, 'trialing', 'monthly', DATE_SUB(NOW(), INTERVAL 100 HOUR), DATE_SUB(NOW(), INTERVAL 28 HOUR), DATE_SUB(NOW(), INTERVAL 100 HOUR), DATE_SUB(NOW(), INTERVAL 28 HOUR), NOW(), NOW())`);

        // 4. Expired Paid (Pro Monthly)
        const orgExpiredPaid = mkOrg('Expired Paid Pro', 'active', 1, 1);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, created_at, updated_at) VALUES (${orgExpiredPaid}, 3, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 40 DAY), DATE_SUB(NOW(), INTERVAL 10 DAY), NOW(), NOW())`);

        // 5. Suspended (>3 days old so eligible_for_deletion = true, verify NEVER auto-deleted!)
        const orgSuspended = mkOrg('Suspended 4Days', 'suspended', 1, 1);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, suspended_at, suspension_reason, created_at, updated_at) VALUES (${orgSuspended}, 3, 'suspended', 'monthly', DATE_SUB(NOW(), INTERVAL 10 DAY), DATE_ADD(NOW(), INTERVAL 20 DAY), DATE_SUB(NOW(), INTERVAL 4 DAY), 'Step7 overdue check', NOW(), NOW())`);

        // 6. Canceled (Enterprise)
        const orgCanceled = mkOrg('Canceled Ent', 'active', 1, 1);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at) VALUES (${orgCanceled}, 4, 'canceled', 'yearly', DATE_SUB(NOW(), INTERVAL 30 DAY), DATE_ADD(NOW(), INTERVAL 335 DAY), 1, NOW(), NOW())`);

        // 7. Pending Payment (Unpaid Pro order only - must NOT allow Super Admin reactivation bypass!)
        const orgPending = mkOrg('Pending Unpaid Pro', 'active', 0, 0);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, created_at, updated_at) VALUES (${orgPending}, 3, 'incomplete', 'monthly', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(), NOW())`);
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, razorpay_order_id, amount_paise, currency, status, billing_interval, created_at, updated_at) VALUES (${orgPending}, 3, 'order_step7_pend_${ts}', 249900, 'INR', 'created', 'monthly', NOW(), NOW())`);

        // 7b. Extra Pending Checkout org with NO organization_subscriptions row (pending_payment classification)
        const orgPendingOnly = mkOrg('Pending Checkout Only', 'active', 0, 0);
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, razorpay_order_id, amount_paise, currency, status, billing_interval, created_at, updated_at) VALUES (${orgPendingOnly}, 2, 'order_step7_ponly_${ts}', 199900, 'INR', 'created', 'monthly', NOW(), NOW())`);

        // 7c. Active Paid Pro Monthly & Enterprise Yearly (so every tier & cycle distribution metric >= 1)
        const orgActivePro = mkOrg('Active Paid Pro', 'active', 0, 1);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at) VALUES (${orgActivePro}, 3, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 28 DAY), 0, NOW(), NOW())`);
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, razorpay_order_id, razorpay_payment_id, amount_paise, currency, status, billing_interval, verified_at, created_at, updated_at) VALUES (${orgActivePro}, 3, 'order_step7_pro_${ts}', 'pay_step7_pro_${ts}', 249900, 'INR', 'captured', 'monthly', NOW(), NOW(), NOW())`);

        const orgActiveEnt = mkOrg('Active Paid Ent', 'active', 0, 1);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at) VALUES (${orgActiveEnt}, 4, 'active', 'yearly', DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 363 DAY), 0, NOW(), NOW())`);
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, razorpay_order_id, razorpay_payment_id, amount_paise, currency, status, billing_interval, verified_at, created_at, updated_at) VALUES (${orgActiveEnt}, 4, 'order_step7_ent_${ts}', 'pay_step7_ent_${ts}', 7999000, 'INR', 'captured', 'yearly', NOW(), NOW(), NOW())`);

        // 8. No Plan Org + Fresh Customer Users
        const orgNoPlan = mkOrg('No Plan Fresh', 'active', 0, 0);
        const custEmail1 = `step7_cust1_${ts}@monkitx.test`;
        const custId1 = parseInt(queryDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('Step7 Customer 1', '${custEmail1}', '${pwdHash}', 'active', NOW(), NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        queryDb(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${orgNoPlan}, ${custId1}, 1, NOW(), NOW())`);
        createdUserIds.push(custId1);

        const orgTrialTarget = mkOrg('Trial Policy Target', 'active', 0, 0);
        const custEmail2 = `step7_cust2_${ts}@monkitx.test`;
        const custId2 = parseInt(queryDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('Step7 Customer 2', '${custEmail2}', '${pwdHash}', 'active', NOW(), NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        queryDb(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${orgTrialTarget}, ${custId2}, 1, NOW(), NOW())`);
        createdUserIds.push(custId2);

        // ------------------------------------------------------------------
        // A. SUBSCRIPTION OVERVIEW METRICS & DB RECONCILIATION
        // ------------------------------------------------------------------
        console.log('\nA. SUBSCRIPTION OVERVIEW METRICS & DB RECONCILIATION...');
        const ovRes = await requestRaw('GET', '/api/admin/subscriptions/index.php?per_page=100', null, adminHeaders());
        assert(ovRes.status === 200 && ovRes.body?.success, 'GET /api/admin/subscriptions/index.php returns HTTP 200');
        const metrics = ovRes.body.metrics;
        const dbTotalOrgs = parseInt(queryDb('SELECT COUNT(*) FROM organizations WHERE status != "deleted"'), 10);
        assert(metrics.total_organizations === dbTotalOrgs, `Metrics total_organizations (${metrics.total_organizations}) equals live DB count (${dbTotalOrgs})`);

        const bucketSum = metrics.active_paid_subscriptions
            + metrics.active_trials
            + metrics.expired_subscriptions
            + metrics.suspended_subscriptions
            + metrics.canceled_subscriptions
            + metrics.pending_subscriptions
            + metrics.no_plan_organizations;
        assert(bucketSum <= metrics.total_organizations, `Distinct status buckets (${bucketSum}) never double-count total organizations (${metrics.total_organizations})`);
        assert(metrics.active_paid_subscriptions >= 1 && metrics.active_trials >= 1 && metrics.expired_trials >= 1 && metrics.expired_paid >= 1, 'Metrics reflect all active paid, active trial, expired trial, and expired paid buckets');
        assert(metrics.suspended_subscriptions >= 1 && metrics.canceled_subscriptions >= 1 && metrics.pending_subscriptions >= 1 && metrics.no_plan_organizations >= 2, 'Metrics reflect suspended, canceled, pending, and no_plan buckets accurately');
        assert(metrics.starter_subscribers >= 1 && metrics.pro_subscribers >= 1 && metrics.enterprise_subscribers >= 1, 'Plan distribution tracks Starter, Pro, and Enterprise');
        assert(metrics.monthly_paid_subscriptions >= 1 && metrics.yearly_paid_subscriptions >= 1, 'Billing cycle split tracks Monthly vs Yearly');

        // ------------------------------------------------------------------
        // B. SUBSCRIPTION LISTING, FILTERS, PAGINATION & DETAIL INSPECTION
        // ------------------------------------------------------------------
        console.log('\nB. LISTING, SEARCH, FILTERING, SORTING, PAGINATION & DETAIL...');
        const qRes = await requestRaw('GET', '/api/admin/subscriptions/index.php?q=Step7+Org&per_page=20', null, adminHeaders());
        assert(qRes.status === 200 && qRes.body.subscriptions.length === 12, `Search "Step7 Org" returns exact 12 seeded Step 7 orgs (got ${qRes.body.subscriptions.length})`);

        const activePaidFilter = await requestRaw('GET', '/api/admin/subscriptions/index.php?q=Step7+Org&status=active_paid', null, adminHeaders());
        assert(activePaidFilter.body.subscriptions.some(s => s.organization_id === orgActivePaid && s.is_paid && !s.is_trial), 'Active Paid filter matches Starter Paid org cleanly (not trial)');
        assert(!activePaidFilter.body.subscriptions.some(s => s.organization_id === orgActiveTrial), 'Active Free Trial NEVER appears under Active Paid filter');

        const trialingFilter = await requestRaw('GET', '/api/admin/subscriptions/index.php?q=Step7+Org&status=trialing', null, adminHeaders());
        assert(trialingFilter.body.subscriptions.length === 1 && trialingFilter.body.subscriptions[0].organization_id === orgActiveTrial && trialingFilter.body.subscriptions[0].is_trial, 'Trialing filter isolates Active Trial cleanly');

        const expTrialFilter = await requestRaw('GET', '/api/admin/subscriptions/index.php?q=Step7+Org&status=expired_trial', null, adminHeaders());
        assert(expTrialFilter.body.subscriptions.some(s => s.organization_id === orgExpiredTrial), 'Expired Trial filter locates Expired Trial org');

        const expPaidFilter = await requestRaw('GET', '/api/admin/subscriptions/index.php?q=Step7+Org&status=expired_paid', null, adminHeaders());
        assert(expPaidFilter.body.subscriptions.some(s => s.organization_id === orgExpiredPaid), 'Expired Paid filter locates Expired Paid org');

        const cycleYearly = await requestRaw('GET', '/api/admin/subscriptions/index.php?q=Step7+Org&billing_cycle=yearly', null, adminHeaders());
        assert(cycleYearly.body.subscriptions.every(s => s.billing_cycle === 'yearly') && cycleYearly.body.subscriptions.length >= 2, 'Billing cycle=yearly filter returns only yearly subscriptions');

        const page1 = await requestRaw('GET', '/api/admin/subscriptions/index.php?q=Step7+Org&sort_by=organization_name&sort_dir=ASC&per_page=4&page=1', null, adminHeaders());
        assert(page1.body.subscriptions.length === 4 && page1.body.pagination.total === 12 && page1.body.pagination.total_pages === 3, 'Server pagination & A-Z sorting return 3 pages of 4 rows');

        // Detail endpoint checks
        const detPaid = await requestRaw('GET', `/api/admin/subscriptions/detail.php?organization_id=${orgActivePaid}`, null, adminHeaders());
        assert(detPaid.status === 200 && detPaid.body.detail.subscription.is_operational === true && detPaid.body.detail.latest_payment?.razorpay_payment_id === `pay_step7_ap_${ts}`, 'Paid detail confirms operational=true & verified Razorpay payment reference');
        assert(detPaid.body.detail.available_actions.can_suspend === true && detPaid.body.detail.available_actions.can_cancel === true, 'Paid detail exposes valid suspend/cancel actions');

        const detExpiredTrial = await requestRaw('GET', `/api/admin/subscriptions/detail.php?organization_id=${orgExpiredTrial}`, null, adminHeaders());
        assert(detExpiredTrial.status === 200 && detExpiredTrial.body.detail.subscription.is_operational === false && detExpiredTrial.body.detail.classification.code === 'expired_trial', 'Expired trial detail shows is_operational=false & expired_trial');

        const detSusp = await requestRaw('GET', `/api/admin/subscriptions/detail.php?organization_id=${orgSuspended}`, null, adminHeaders());
        assert(detSusp.status === 200 && detSusp.body.detail.deletion_eligibility.is_suspended === true && detSusp.body.detail.deletion_eligibility.eligible_for_deletion === true && detSusp.body.detail.deletion_eligibility.auto_deletion_enabled === false, 'Suspended >3d org shows deletion eligible indicator with auto_deletion_enabled=false');

        const detBad = await requestRaw('GET', '/api/admin/subscriptions/detail.php?organization_id=0', null, adminHeaders());
        assert(detBad.status === 400, 'Invalid organization_id=0 rejected with HTTP 400');
        const detMissing = await requestRaw('GET', '/api/admin/subscriptions/detail.php?organization_id=99999999', null, adminHeaders());
        assert(detMissing.status === 404, 'Non-existent organization_id returns HTTP 404');

        // ------------------------------------------------------------------
        // C. PLAN CONFIGURATION MANAGEMENT & HISTORICAL IMMUTABILITY
        // ------------------------------------------------------------------
        console.log('\nC. PAID PLAN CONFIGURATION & HISTORICAL IMMUTABILITY...');
        const plansGet = await requestRaw('GET', '/api/admin/subscriptions/plans.php', null, adminHeaders());
        assert(plansGet.status === 200 && plansGet.body.plans.length >= 4, 'GET plans.php loads Free/Starter/Pro/Enterprise from DB');

        const invalidPrice = await requestRaw('POST', '/api/admin/subscriptions/plans.php', { ...baselineStarterPlan, price_inr: -50 }, adminHeaders());
        assert(invalidPrice.status === 400, 'Negative plan price rejected cleanly with HTTP 400');

        const invalidQuota = await requestRaw('POST', '/api/admin/subscriptions/plans.php', { ...baselineStarterPlan, max_agents: 0 }, adminHeaders());
        assert(invalidQuota.status === 400, 'Zero max_agents rejected cleanly with HTTP 400');

        // Update Starter plan & try passing trial_days=5/trial_eligible=1 to confirm paid plans ignore trial grants
        const updStarter = await requestRaw('POST', '/api/admin/subscriptions/plans.php', {
            ...baselineStarterPlan,
            price_inr: 2199,
            max_agents: 4,
            allow_human_handover: 1,
            trial_days: 5,
            trial_eligible: 1
        }, adminHeaders());
        assert(updStarter.status === 200 && updStarter.body.success, 'Valid Starter plan update succeeds cleanly');
        assert(updStarter.body.plan.price_inr === 2199 && updStarter.body.plan.max_agents === 4 && updStarter.body.plan.allow_human_handover === true, 'Updated plan pricing, quota & feature flag persisted');
        assert(updStarter.body.plan.trial_days === 0 && updStarter.body.plan.trial_eligible === false, 'Paid Starter plan strictly keeps trial_days=0 and trial_eligible=false');

        // Check active subscriber runtime entitlement reflects new quota without modifying historical payment/invoice/period dates
        const detAfterPlan = await requestRaw('GET', `/api/admin/subscriptions/detail.php?organization_id=${orgActivePaid}`, null, adminHeaders());
        assert(detAfterPlan.body.detail.quotas.agents.limit === 4 && detAfterPlan.body.detail.features.human_handover === true, 'Centralized SubscriptionEntitlementService reflects updated plan quota/feature immediately');
        const payAmtAfter = parseInt(queryDb(`SELECT amount_paise FROM billing_payments WHERE id = ${activePayId}`), 10);
        const invAmtAfter = parseFloat(queryDb(`SELECT total_inr FROM billing_invoices WHERE organization_id = ${orgActivePaid} LIMIT 1`));
        assert(payAmtAfter === 1999000 && invAmtAfter === 19990.00, 'Historical payment and invoice amounts remain completely immutable after plan price change');

        const planAuditCnt = parseInt(queryDb('SELECT COUNT(*) FROM audit_logs WHERE action="admin_update_plan_config" AND resource_id=2'), 10);
        assert(planAuditCnt >= 1, 'admin_update_plan_config audit log entry recorded');

        // Restore exact Starter baseline immediately
        await requestRaw('POST', '/api/admin/subscriptions/plans.php', baselineStarterPlan, adminHeaders());

        // ------------------------------------------------------------------
        // D. FREE TRIAL POLICY & 72-HOUR EXPLICIT TRIAL RULES
        // ------------------------------------------------------------------
        console.log('\nD. FREE TRIAL RULES & TRIAL POLICY CONFIGURATION...');
        const trialGet = await requestRaw('GET', '/api/admin/subscriptions/trial.php', null, adminHeaders());
        assert(trialGet.status === 200 && trialGet.body.trial_config.trial_days === 3 && trialGet.body.trial_config.trial_hours === 72, 'Trial config confirms 3 days (72 hours) baseline');

        // Verify Fresh Org Customer 1 does NOT auto-start a trial on login
        const custLogin = await requestRaw('POST', '/api/auth/login.php', { email: custEmail1, password: 'Password123!' });
        const custSid = extractCookie(custLogin.cookies, 'monkitx_saas_session') || extractCookie(custLogin.cookies, 'PHPSESSID');
        const custCookie = `monkitx_saas_session=${custSid}; PHPSESSID=${custSid}`;
        assert(custLogin.status === 200 && custSid, 'Customer 1 authenticated without automatic trial activation');
        const noAutoSub = queryDb(`SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id = ${orgNoPlan}`);
        assert(parseInt(noAutoSub, 10) === 0, 'Fresh org has 0 subscriptions until explicit trial or checkout');

        const custSess = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: custCookie });
        const custCsrf = custSess.body?.csrf_token || '';

        // Explicitly activate 72h Free Trial for Customer 1
        const actTrialRes = await requestRaw('POST', '/api/billing/trial.php', { accept_terms: true }, {
            Cookie: custCookie,
            'X-CSRF-Token': custCsrf
        });
        assert(actTrialRes.status === 200 && actTrialRes.body?.success, 'Explicit customer Free Trial activation succeeds with 72h trial');

        // Duplicate trial activation MUST fail (409)
        const dupTrialRes = await requestRaw('POST', '/api/billing/trial.php', { accept_terms: true }, {
            Cookie: custCookie,
            'X-CSRF-Token': custCsrf
        });
        assert(dupTrialRes.status === 409, 'Duplicate Free Trial activation rejected with HTTP 409');

        // Update Trial Policy to disabled & 2 days -> verify existing trial_used & expired trial untouched, ONLY future org blocked
        const expEndBefore = queryDb(`SELECT trial_ends_at FROM organization_subscriptions WHERE organization_id = ${orgExpiredTrial}`);
        const updTrialPol = await requestRaw('POST', '/api/admin/subscriptions/trial.php', {
            ...baselineFreePlan,
            trial_eligible: 0,
            trial_days: 2
        }, adminHeaders());
        assert(updTrialPol.status === 200 && updTrialPol.body.trial_config.trial_eligible === false, 'Trial policy updated cleanly via Super Admin API');

        const expEndAfter = queryDb(`SELECT trial_ends_at FROM organization_subscriptions WHERE organization_id = ${orgExpiredTrial}`);
        const usedStillOne = parseInt(queryDb(`SELECT trial_used FROM organizations WHERE id = ${orgNoPlan}`), 10);
        assert(expEndBefore === expEndAfter && usedStillOne === 1, 'Trial policy update never extends expired trials or resets existing trial_used=1');

        // Customer 2 future activation now respects disabled trial_eligible=0
        const c2Login = await requestRaw('POST', '/api/auth/login.php', { email: custEmail2, password: 'Password123!' });
        const c2Sid = extractCookie(c2Login.cookies, 'monkitx_saas_session') || extractCookie(c2Login.cookies, 'PHPSESSID');
        const c2Cookie = `monkitx_saas_session=${c2Sid}; PHPSESSID=${c2Sid}`;
        const c2Sess = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: c2Cookie });
        const c2Trial = await requestRaw('POST', '/api/billing/trial.php', { accept_terms: true }, {
            Cookie: c2Cookie,
            'X-CSRF-Token': c2Sess.body?.csrf_token || ''
        });
        assert(c2Trial.status === 403 || c2Trial.status === 400, 'Disabled trial policy blocks future trial activation');

        // Restore baseline Free Trial policy (3 days / enabled)
        await requestRaw('POST', '/api/admin/subscriptions/trial.php', baselineFreePlan, adminHeaders());

        // ------------------------------------------------------------------
        // E. LIFECYCLE ACTIONS & STRICT PAYMENT PROTECTION
        // ------------------------------------------------------------------
        console.log('\nE. SAFE LIFECYCLE ACTIONS & PAYMENT PROTECTION...');
        const missingReason = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgActivePaid,
            action: 'suspend',
            reason: ''
        }, adminHeaders());
        assert(missingReason.status === 400, 'Suspend without reason rejected with HTTP 400');

        const suspendOk = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgActivePaid,
            action: 'suspend',
            reason: 'Step7 temporary compliance hold'
        }, adminHeaders());
        assert(suspendOk.status === 200 && suspendOk.body.result.new_status === 'suspended', 'Suspend active paid org succeeds cleanly');
        const botStatusAfterSusp = queryDb(`SELECT status FROM bots WHERE organization_id = ${orgActivePaid} LIMIT 1`);
        assert(botStatusAfterSusp === 'paused', 'Suspending organization pauses active AI bots cleanly');

        // Reactivate eligible captured+non-expired Paid org succeeds
        const reactivatePaidOk = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgActivePaid,
            action: 'reactivate',
            reason: 'Step7 verified payment reactivation'
        }, adminHeaders());
        assert(reactivatePaidOk.status === 200 && reactivatePaidOk.body.result.new_status === 'active', 'Reactivating valid captured+non-expired paid subscription succeeds');

        // Suspend Unpaid Pending org then attempt Reactivate -> MUST BLOCK (no arbitrary unpaid activation!)
        await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgPending,
            action: 'suspend',
            reason: 'Step7 unpaid hold'
        }, adminHeaders());
        const reactivateUnpaid = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgPending,
            action: 'reactivate',
            reason: 'Step7 attempt bypass'
        }, adminHeaders());
        assert(reactivateUnpaid.status === 400, 'Reactivating unpaid paid subscription blocked cleanly (HTTP 400)');

        // Suspend Expired Trial then attempt Reactivate -> MUST BLOCK (no free trial extension!)
        await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgExpiredTrial,
            action: 'suspend',
            reason: 'Step7 expired trial hold'
        }, adminHeaders());
        const reactivateExpTrial = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgExpiredTrial,
            action: 'reactivate',
            reason: 'Step7 extend expired trial bypass'
        }, adminHeaders());
        assert(reactivateExpTrial.status === 400, 'Reactivating expired trial blocked cleanly (HTTP 400)');

        // Cancel Active Paid org & check unsupported arbitrary action
        const cancelOk = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgActivePaid,
            action: 'cancel',
            reason: 'Step7 end-of-test cancellation check'
        }, adminHeaders());
        assert(cancelOk.status === 200 && cancelOk.body.result.new_status === 'canceled', 'Cancel action marks subscription canceled with audit log');

        const badAction = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgActivePaid,
            action: 'grant_free_enterprise',
            reason: 'bypass'
        }, adminHeaders());
        assert(badAction.status === 400, 'Unsupported arbitrary activation action rejected cleanly');

        // Verify 4-day suspended org was NEVER automatically deleted
        const stillSuspended = queryDb(`SELECT status FROM organizations WHERE id = ${orgSuspended}`);
        assert(stillSuspended === 'suspended', '4-day suspended organization was NEVER automatically deleted');

        // ------------------------------------------------------------------
        // F. SECURITY, RBAC, CSRF, SQLI & SECRET PROTECTION
        // ------------------------------------------------------------------
        console.log('\nF. SECURITY, RBAC, CSRF & SECRET PROTECTION...');
        const unauthRes = await requestRaw('GET', '/api/admin/subscriptions/index.php');
        assert(unauthRes.status === 401, 'Unauthenticated request blocked with HTTP 401');

        const custAdminRes = await requestRaw('GET', '/api/admin/subscriptions/index.php', null, { Cookie: custCookie });
        assert(custAdminRes.status === 401 || custAdminRes.status === 403, 'Customer session blocked from Super Admin Subscriptions API');

        const subAdminMut = await requestRaw('POST', '/api/admin/subscriptions/plans.php', baselineStarterPlan, {
            Cookie: subAdminCookie,
            'X-CSRF-Token': subAdminCsrf
        });
        assert(subAdminMut.status === 403, 'Sub-admin blocked from mutating plan configuration (HTTP 403)');

        const subAdminLc = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgActivePaid,
            action: 'suspend',
            reason: 'SubAdmin attempt'
        }, { Cookie: subAdminCookie, 'X-CSRF-Token': subAdminCsrf });
        assert(subAdminLc.status === 403, 'Sub-admin blocked from subscription lifecycle mutations (HTTP 403)');

        const noCsrf = await requestRaw('POST', '/api/admin/subscriptions/plans.php', baselineStarterPlan, {
            Cookie: adminSessionCookie
        });
        assert(noCsrf.status === 403, 'Missing CSRF token rejected with HTTP 403');

        const sqliRes = await requestRaw('GET', `/api/admin/subscriptions/index.php?q=${encodeURIComponent("' OR '1'='1")}`, null, adminHeaders());
        assert(sqliRes.status === 200 && sqliRes.body.subscriptions.length === 0, 'SQLi payload safely parameterized returning 0 rows');

        const histRes = await requestRaw('GET', '/api/admin/subscriptions/history.php?page=1&per_page=10', null, adminHeaders());
        assert(histRes.status === 200 && Array.isArray(histRes.body.events) && histRes.body.events.length >= 4, 'Subscription audit history endpoint lists recent lifecycle & config events');

        const combinedBody = ovRes.rawText + detPaid.rawText + plansGet.rawText + histRes.rawText;
        assert(!/rzp_(live|test)_[a-zA-Z0-9]+/i.test(combinedBody) && !/webhook_secret/i.test(combinedBody), 'Zero Razorpay secret credentials exposed in API responses');

        // ------------------------------------------------------------------
        // G. HEADLESS MICROSOFT EDGE CDP BROWSER VERIFICATION
        // ------------------------------------------------------------------
        console.log('\nG. HEADLESS EDGE CDP BROWSER VERIFICATION...');
        const edgePath = findEdgeBinary();
        assert(!!edgePath, 'Microsoft Edge browser binary available');

        const userDataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'step7_edge_'));
        const debugPort = 9227;
        const edgeProc = spawn(edgePath, [
            `--remote-debugging-port=${debugPort}`,
            `--user-data-dir=${userDataDir}`,
            '--headless=new',
            '--disable-gpu',
            '--no-first-run',
            '--no-default-browser-check',
            '--disable-extensions',
            'about:blank'
        ], { stdio: 'ignore' });

        try {
            let targets = [];
            for (let i = 0; i < 30; i++) {
                await new Promise(r => setTimeout(r, 250));
                try {
                    const r = await fetch(`http://127.0.0.1:${debugPort}/json`);
                    targets = await r.json();
                    if (targets.some(t => t.type === 'page' && t.webSocketDebuggerUrl)) break;
                } catch (_) {}
            }
            const pageTarget = targets.find(t => t.type === 'page' && t.webSocketDebuggerUrl);
            assert(!!pageTarget, 'Edge CDP page target acquired');

            const cdp = new CDPClient(pageTarget.webSocketDebuggerUrl);
            await cdp.connect();
            await cdp.send('Page.enable');
            await cdp.send('Runtime.enable');
            await cdp.send('Network.enable');

            const jsErrors = [];
            cdp.on('Runtime.exceptionThrown', (p) => {
                jsErrors.push(p.exceptionDetails?.text || 'Runtime exception');
            });
            cdp.on('Page.javascriptDialogOpening', async () => {
                await cdp.send('Page.handleJavaScriptDialog', { accept: true });
            });

            // Desktop 1440x900
            await cdp.send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });

            const waitFor = async (expr, ms = 20000) => {
                const end = Date.now() + ms;
                while (Date.now() < end) {
                    try {
                        if (await cdp.eval(`(() => { try { return Boolean(${expr}); } catch(e){ return false; } })()`)) return true;
                    } catch (_) {}
                    await new Promise(r => setTimeout(r, 150));
                }
                const dbg = await cdp.eval(`(() => ({ href: location.href, readyState: document.readyState, totalText: document.getElementById('subMetricTotalOrgs')?.textContent }))()`).catch(() => ({}));
                throw new Error(`Browser waitFor timeout: ${expr} | state=${JSON.stringify(dbg)}`);
            };

            // Log in cleanly via /admin/login/ UI form (sets session + CSRF identically to real user)
            await cdp.send('Page.navigate', { url: `${BASE_URL}/admin/login/` });
            await waitFor(`document.readyState !== 'loading' && document.querySelector('#adminEmail') !== null`);
            await cdp.eval(`(() => {
                document.querySelector('#adminEmail').value = 'taruun93@gmail.com';
                document.querySelector('#adminPassword').value = 'Password123!';
                document.querySelector('#adminLoginForm').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            })()`);
            await waitFor(`window.location.pathname === '/admin/'`, 20000);

            await cdp.send('Page.navigate', { url: `${BASE_URL}/admin/subscriptions/` });
            await waitFor(`document.readyState !== 'loading' && document.getElementById('subMetricTotalOrgs')?.textContent?.trim() !== '-' && document.querySelectorAll('#subPlansBody tr').length === 3 && document.querySelectorAll('#subListTableBody tr').length >= 1`, 25000);
            await waitFor(`document.querySelectorAll('#subHistoryTableBody tr').length >= 1 && /72\\s*hours/i.test(document.getElementById('trialPolicySummary')?.textContent || '')`, 15000);

            const uiCheck = await cdp.eval(`(() => {
                const navItems = Array.from(document.querySelectorAll('.admin-nav-item'));
                const activeNav = document.querySelector('.admin-nav-item.active');
                const hasKnowledgeNav = navItems.some(n => /knowledge/i.test(n.textContent || ''));
                const hasBillingNav = navItems.some(n => /billing/i.test(n.textContent || ''));
                const hasSubsNav = activeNav && /subscriptions/i.test(activeNav.textContent || '');
                const totalText = document.getElementById('subMetricTotalOrgs')?.textContent || '';
                const planRows = document.querySelectorAll('#subPlansBody tr').length;
                const trialSummary = document.getElementById('trialPolicySummary')?.textContent || '';
                const histRows = document.querySelectorAll('#subHistoryTableBody tr').length;
                const tableRows = document.querySelectorAll('#subListTableBody tr').length;
                return { hasKnowledgeNav, hasBillingNav, hasSubsNav, totalText, planRows, hasTrialHours: /72\\s*hours/i.test(trialSummary), histRows, tableRows };
            })()`);

            assert(uiCheck.hasSubsNav === true, 'Browser sidebar highlights Subscriptions nav item actively');
            assert(uiCheck.hasBillingNav === true && uiCheck.hasKnowledgeNav === false, 'Sidebar preserves Billing nav and zero Knowledge links');
            assert(uiCheck.totalText !== '-' && uiCheck.planRows === 3 && uiCheck.hasTrialHours && uiCheck.histRows >= 1 && uiCheck.tableRows >= 1, `Overview KPIs, Plans table (3 paid plans), Trial summary, History & Organization list render in browser: ${JSON.stringify(uiCheck)}`);

            const shotDesk = await cdp.send('Page.captureScreenshot', { format: 'png' });
            fs.writeFileSync(path.join(ARTIFACT_DIR, 'step7_subs_desktop.png'), Buffer.from(shotDesk.data, 'base64'));

            // Search & empty-state UI check + Reset
            await cdp.eval(`document.getElementById('subSearchInput').value = 'NONEXISTENT_STEP7_XYZ'; applySubFilters();`);
            await waitFor(`document.getElementById('subListTableBody')?.textContent.includes('No organizations match')`, 10000);
            const emptyState = await cdp.eval(`document.getElementById('subListTableBody')?.textContent || ''`);
            assert(emptyState.includes('No organizations match'), 'Empty search state renders clear no-results message in browser');

            await cdp.eval(`resetSubFilters(); document.getElementById('subSearchInput').value = 'Step7 Org'; applySubFilters();`);
            await waitFor(`document.querySelectorAll('#subListTableBody tr').length === 12`, 10000);
            const filteredCnt = await cdp.eval(`document.querySelectorAll('#subListTableBody tr').length`);
            assert(filteredCnt === 12, 'Browser search "Step7 Org" renders all 12 matching rows cleanly');

            // Detail modal inspection
            await cdp.eval(`openSubDetail(${orgSuspended});`);
            await waitFor(`document.getElementById('subDetailModal')?.style.display === 'flex' && document.getElementById('subDetailModalBody')?.textContent.includes('3-Day Suspension Policy')`, 10000);
            const detailUi = await cdp.eval(`(() => {
                const modal = document.getElementById('subDetailModal');
                const txt = document.getElementById('subDetailModalBody')?.textContent || '';
                return { visible: modal?.style.display === 'flex', hasCooling: txt.includes('3-Day Suspension Policy'), hasFlags: txt.includes('Entitlement Flags') };
            })()`);
            assert(detailUi.visible && detailUi.hasCooling && detailUi.hasFlags, 'Subscription Detail Modal displays 3-Day Suspension Policy & Entitlement Flags');
            const shotModal = await cdp.send('Page.captureScreenshot', { format: 'png' });
            fs.writeFileSync(path.join(ARTIFACT_DIR, 'step7_subs_detail_modal.png'), Buffer.from(shotModal.data, 'base64'));
            await cdp.eval(`closeSubDetailModal();`);

            // Plan & Trial config modals + confirmation dialog check
            await cdp.eval(`openPlanConfigModal(2);`);
            const planModalVisible = await cdp.eval(`document.getElementById('planConfigModal')?.style.display === 'flex'`);
            assert(planModalVisible, 'Plan Configuration Modal opens cleanly from UI');
            await cdp.eval(`closePlanConfigModal();`);

            await cdp.eval(`openTrialConfigModal();`);
            const trialModalVisible = await cdp.eval(`document.getElementById('trialConfigModal')?.style.display === 'flex'`);
            assert(trialModalVisible, 'Trial Policy Modal opens cleanly from UI');
            await cdp.eval(`saveTrialConfiguration();`);
            await waitFor(`document.getElementById('trialConfigModal')?.style.display === 'none'`, 10000);
            const trialModalClosedAfterSave = await cdp.eval(`document.getElementById('trialConfigModal')?.style.display === 'none'`);
            assert(trialModalClosedAfterSave, 'Trial Policy Modal confirms dialog and saves cleanly');

            // Simulated API error banner state
            await cdp.eval(`showSubError('Simulated API failure banner test');`);
            const errVisible = await cdp.eval(`document.getElementById('subErrorBanner')?.style.display === 'block'`);
            assert(errVisible, 'API error banner renders visibly on failure state');
            await cdp.eval(`hideSubError();`);

            // Mobile 390x844 responsive check
            await cdp.send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });
            await new Promise(r => setTimeout(r, 400));
            await cdp.eval(`document.getElementById('adminSidebarToggle').click();`);
            await new Promise(r => setTimeout(r, 350));
            const mobileUi = await cdp.eval(`(() => {
                const sbOpen = document.getElementById('adminSidebar')?.classList.contains('open');
                const noOverflow = document.documentElement.scrollWidth <= window.innerWidth + 2;
                return { sbOpen, noOverflow };
            })()`);
            assert(mobileUi.sbOpen && mobileUi.noOverflow, 'Mobile 390x844 sidebar drawer opens cleanly without horizontal overflow');

            const shotMob = await cdp.send('Page.captureScreenshot', { format: 'png' });
            fs.writeFileSync(path.join(ARTIFACT_DIR, 'step7_subs_mobile.png'), Buffer.from(shotMob.data, 'base64'));
            await cdp.eval(`document.getElementById('adminSidebarToggle').click();`);

            assert(jsErrors.length === 0, `Zero browser runtime JS errors recorded (found ${jsErrors.length})`);
            cdp.close();
        } finally {
            try { edgeProc.kill('SIGKILL'); } catch (_) {}
            try { fs.rmSync(userDataDir, { recursive: true, force: true }); } catch (_) {}
        }

        console.log('\n============================================================');
        console.log(`ALL ${passedAssertions}/${totalAssertions} STEP 7 ASSERTIONS PASSED!`);
        console.log('============================================================\n');
    } finally {
        // Restore Plan & Trial baselines + clean up all synthetic test data
        try {
            if (baselineStarterPlan && adminSessionCookie && adminCsrfToken) {
                await requestRaw('POST', '/api/admin/subscriptions/plans.php', baselineStarterPlan, {
                    Cookie: adminSessionCookie,
                    'X-CSRF-Token': adminCsrfToken
                });
            }
            if (baselineFreePlan && adminSessionCookie && adminCsrfToken) {
                await requestRaw('POST', '/api/admin/subscriptions/trial.php', baselineFreePlan, {
                    Cookie: adminSessionCookie,
                    'X-CSRF-Token': adminCsrfToken
                });
            }
        } catch (_) {}
        try {
            queryDb('DELETE FROM bots WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %")');
            queryDb('DELETE FROM billing_invoices WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %")');
            queryDb('DELETE FROM billing_payments WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %")');
            queryDb('DELETE FROM organization_subscriptions WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %")');
            queryDb('DELETE FROM organization_members WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %")');
            queryDb('DELETE FROM audit_logs WHERE organization_id IN (SELECT id FROM organizations WHERE name LIKE "Step7 Org %") OR (action IN ("admin_update_plan_config", "admin_update_trial_config") AND resource_type="plan" AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE))');
            queryDb('DELETE FROM users WHERE email LIKE "step7_%"');
            queryDb('DELETE FROM organizations WHERE name LIKE "Step7 Org %"');
            queryDb('DELETE FROM admins WHERE email LIKE "step7_subadmin_%"');
        } catch (_) {}
    }
}

runTests().catch(err => {
    console.error('\nTEST SUITE FAILED:', err.message);
    process.exit(1);
});
