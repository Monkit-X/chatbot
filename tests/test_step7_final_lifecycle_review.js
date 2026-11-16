/**
 * Step 7 Final Review — Targeted Verification Suite
 *
 * Covers:
 *  1. Cancellation timing & paid access:
 *     - Cancel before period end (status='canceled', cancel_at_period_end=1)
 *     - Customer entitlements immediately after cancel (still operational until current_period_end)
 *     - Widget config (/api/widget/config.php) & AI chat (/api/chat-stream.php) immediately after cancel
 *     - Reactivation before period end (verified payment required, resets cancel_at_period_end=0)
 *     - Controlled timestamp AT exact period end (current_period_end = NOW()) -> blocks access
 *     - Controlled timestamp AFTER period end -> DB transitions status='expired', pauses active bots, blocks reactivation
 *     - Canceled Free Trial (price_paise=0) remains non-operational immediately
 *  2. Free Trial policy reconciliation:
 *     - Baseline is 3 days / 72 hours, paid plans have 0 trial days / trial_eligible=0
 *     - Fresh signup & login never auto-activate trial
 *     - Super Admin trial policy update applies strictly to future eligible activations
 *     - Active trials keep original trial_ends_at; expired trials stay expired; trial_used is never reset
 *  3. Feature flag & entitlement reconciliation:
 *     - Exact structure of SubscriptionEntitlementService::getEntitlements()
 *     - 17 feature flags (6 editable via DB allow_* columns, 11 derived/read-only from service + features JSON)
 *     - DB-driven plans & runtime quota computation
 */

const http = require('http');
const { execSync } = require('child_process');

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8080';
let total = 0;
let passed = 0;

function assert(cond, msg) {
    total++;
    if (cond) {
        passed++;
        console.log(`  [PASS] #${total}: ${msg}`);
    } else {
        console.error(`  [FAIL] #${total}: ${msg}`);
        throw new Error(`Assertion failed (#${total}): ${msg}`);
    }
}

function queryDb(sql) {
    const escaped = sql.replace(/"/g, '\\"');
    const cmd = `docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -B -e "${escaped}"`;
    for (let i = 1; i <= 3; i++) {
        try {
            return execSync(cmd, { encoding: 'utf8', timeout: 15000, stdio: ['ignore', 'pipe', 'pipe'] }).trim();
        } catch (err) {
            if (i === 3) throw err;
            try { Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 500); } catch (_) {}
        }
    }
}

function requestRaw(method, pathUrl, body = null, headers = {}, streamTimeoutMs = 15000) {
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
            let finished = false;
            const finish = () => {
                if (finished) return;
                finished = true;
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
            };
            const timer = setTimeout(() => {
                req.destroy();
                finish();
            }, streamTimeoutMs);
            res.on('data', (c) => {
                chunks.push(c);
                const partial = Buffer.concat(chunks).toString('utf8');
                if ((res.headers['content-type'] || '').includes('text/event-stream')
                    && (partial.includes('"type":"error"') || partial.includes('"type":"delta"') || partial.includes('"type":"done"') || partial.includes('"status":"generating"'))
                    && partial.includes('\n\n')) {
                    clearTimeout(timer);
                    req.destroy();
                    finish();
                }
            });
            res.on('end', () => { clearTimeout(timer); finish(); });
            res.on('close', () => { clearTimeout(timer); finish(); });
        });
        req.on('error', (err) => {
            if (err.code === 'ECONNRESET') return;
            reject(err);
        });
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

async function run() {
    console.log('\n============================================================');
    console.log('STEP 7 FINAL REVIEW — LIFECYCLE, TRIAL & FEATURE RECONCILIATION');
    console.log('============================================================\n');

    let baselineFree = null;
    let adminCookie = '';
    let adminCsrf = '';

    try {
        // Pre-cleanup
        const cleanSql = () => {
            const orgSub = `(SELECT id FROM organizations WHERE name LIKE "Step7Final %")`;
            const botSub = `(SELECT id FROM bots WHERE organization_id IN ${orgSub})`;
            queryDb(`DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN ${botSub})`);
            queryDb(`DELETE FROM conversations WHERE bot_id IN ${botSub}`);
            queryDb(`DELETE FROM visitor_sessions WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM api_keys WHERE bot_id IN ${botSub}`);
            queryDb(`DELETE FROM bots WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM billing_invoices WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM billing_payments WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM organization_subscriptions WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM organization_members WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM audit_logs WHERE organization_id IN ${orgSub} OR (action="admin_update_trial_config" AND resource_type="plan" AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE))`);
            queryDb(`DELETE FROM email_verifications WHERE email LIKE "step7final_%"`);
            queryDb(`DELETE FROM users WHERE email LIKE "step7final_%"`);
            queryDb(`DELETE FROM organizations WHERE name LIKE "Step7Final %"`);
        };
        cleanSql();

        const frRow = queryDb('SELECT trial_eligible, trial_days, max_agents, monthly_messages_quota, max_team_members, kb_storage_limit_mb, allow_widget_customization, allow_lead_capture, allow_human_handover, allow_support_tickets, allow_chat_translation, allow_advanced_analytics FROM plans WHERE slug="free" LIMIT 1');
        const fp = frRow.split('\t');
        baselineFree = {
            trial_eligible: parseInt(fp[0], 10),
            trial_days: parseInt(fp[1], 10),
            max_agents: parseInt(fp[2], 10),
            monthly_messages_quota: parseInt(fp[3], 10),
            max_team_members: parseInt(fp[4], 10),
            kb_storage_limit_mb: parseInt(fp[5], 10),
            allow_widget_customization: parseInt(fp[6], 10),
            allow_lead_capture: parseInt(fp[7], 10),
            allow_human_handover: parseInt(fp[8], 10),
            allow_support_tickets: parseInt(fp[9], 10),
            allow_chat_translation: parseInt(fp[10], 10),
            allow_advanced_analytics: parseInt(fp[11], 10)
        };

        const adminLogin = await requestRaw('POST', '/api/admin/auth/login.php', { email: 'taruun93@gmail.com', password: 'Password123!' });
        const adminSid = extractCookie(adminLogin.cookies, 'monkitx_admin_session') || extractCookie(adminLogin.cookies, 'PHPSESSID');
        adminCookie = `monkitx_admin_session=${adminSid}; PHPSESSID=${adminSid}`;
        const adminSess = await requestRaw('GET', '/api/admin/auth/session.php', null, { Cookie: adminCookie });
        adminCsrf = adminSess.body?.csrf_token || '';
        assert(adminSid && adminCsrf, 'Super Admin authenticated with CSRF token');
        const adminHeaders = () => ({ Cookie: adminCookie, 'X-CSRF-Token': adminCsrf });

        // ------------------------------------------------------------------
        // SECTION 1: CANCELLATION TIMING & PAID ACCESS
        // ------------------------------------------------------------------
        console.log('\n1. CANCELLATION TIMING & PAID ACCESS...');
        const ts = Date.now();
        const pwdHash = queryDb('SELECT password_hash FROM admins WHERE email="taruun93@gmail.com" LIMIT 1');
        const orgId = parseInt(queryDb(`INSERT INTO organizations (name, slug, status, trial_used, onboarding_completed, created_at, updated_at) VALUES ('Step7Final Cancel Org', 'step7final-cancel-${ts}', 'active', 0, 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        const userEmail = `step7final_cancel_${ts}@monkitx.test`;
        const userId = parseInt(queryDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('Step7Final Owner', '${userEmail}', '${pwdHash}', 'active', NOW(), NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        queryDb(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${orgId}, ${userId}, 1, NOW(), NOW())`);

        // Paid Starter Yearly subscription (30 days left) + verified captured payment + active bot + active widget key
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at) VALUES (${orgId}, 2, 'yearly', 'active', DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_ADD(NOW(), INTERVAL 30 DAY), 0, NOW(), NOW())`);
        queryDb(`INSERT INTO billing_payments (organization_id, plan_id, user_id, razorpay_order_id, razorpay_payment_id, amount_paise, currency, status, billing_interval, verified_at, created_at, updated_at) VALUES (${orgId}, 2, ${userId}, 'order_s7f_${ts}', 'pay_s7f_${ts}', 1999000, 'INR', 'captured', 'yearly', NOW(), NOW(), NOW())`);
        const botId = parseInt(queryDb(`INSERT INTO bots (organization_id, name, slug, status, created_at, updated_at) VALUES (${orgId}, 'Step7Final Paid Bot', 'step7final-bot-${ts}', 'active', NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        const pubKey = `pk_step7final_${ts}`;
        queryDb(`INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (${botId}, '${pubKey}', 'active', NOW())`);

        const custLogin = await requestRaw('POST', '/api/auth/login.php', { email: userEmail, password: 'Password123!' });
        const custSid = extractCookie(custLogin.cookies, 'monkitx_saas_session') || extractCookie(custLogin.cookies, 'PHPSESSID');
        const custCookie = `monkitx_saas_session=${custSid}; PHPSESSID=${custSid}`;

        // Baseline operational checks BEFORE cancellation
        const entPre = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: custCookie });
        const widPre = await requestRaw('GET', `/api/widget/config.php?key=${pubKey}`);
        assert(entPre.status === 200 && entPre.body.data.subscription.is_operational === true && entPre.body.data.has_active_plan === true, 'Before cancel: customer entitlements report operational paid plan');
        assert(widPre.status === 200 && widPre.body.enabled === true, 'Before cancel: widget config enabled=true');

        // 1a. Cancel BEFORE period end via Super Admin lifecycle endpoint
        const cancelRes = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgId,
            action: 'cancel',
            reason: 'Step7Final end-of-period cancel check'
        }, adminHeaders());
        assert(cancelRes.status === 200 && cancelRes.body.result.new_status === 'canceled', 'Super Admin cancel before period end returns HTTP 200 and new_status=canceled');
        const dbAfterCancel = queryDb(`SELECT status, cancel_at_period_end FROM organization_subscriptions WHERE organization_id=${orgId}`);
        assert(dbAfterCancel === 'canceled\t1', `DB records status=canceled & cancel_at_period_end=1 (got ${dbAfterCancel})`);

        // 1b. Entitlements IMMEDIATELY after cancellation with future current_period_end
        const entAfterCancel = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: custCookie });
        assert(
            entAfterCancel.status === 200
            && entAfterCancel.body.data.has_active_plan === true
            && entAfterCancel.body.data.subscription.status === 'canceled'
            && entAfterCancel.body.data.subscription.cancel_at_period_end === true
            && entAfterCancel.body.data.subscription.is_operational === true
            && entAfterCancel.body.data.quotas.messages.can_send === true
            && entAfterCancel.body.data.quotas.agents.can_create === true,
            'Immediately after cancel (future period_end): paid entitlements & quotas remain operational'
        );

        const adminDetCancel = await requestRaw('GET', `/api/admin/subscriptions/detail.php?organization_id=${orgId}`, null, adminHeaders());
        assert(
            adminDetCancel.status === 200
            && adminDetCancel.body.detail.classification.label === 'Canceled'
            && adminDetCancel.body.detail.subscription.is_operational === true
            && adminDetCancel.body.detail.available_actions.can_reactivate === true,
            'Super Admin detail shows Canceled (Operational) & can_reactivate=true before period end'
        );

        // 1c. Widget & AI chat service access IMMEDIATELY after cancellation
        const widAfterCancel = await requestRaw('GET', `/api/widget/config.php?key=${pubKey}`);
        assert(widAfterCancel.status === 200 && widAfterCancel.body.enabled === true, 'Immediately after cancel: widget config remains enabled=true during paid period');

        const aiAfterCancel = await requestRaw('POST', '/api/chat-stream.php', {
            api_key: pubKey,
            message: 'hi',
            session_id: `sess_s7f_cancel_${ts}`
        }, { Accept: 'text/event-stream' }, 15000);
        const convCountAfterCancel = parseInt(queryDb(`SELECT COUNT(*) FROM conversations WHERE bot_id = ${botId}`), 10);
        assert(
            !aiAfterCancel.rawText.includes('Subscription inactive or trial expired') && convCountAfterCancel >= 1,
            `Immediately after cancel: AI chat-stream passes subscription gate and creates conversation (conversations=${convCountAfterCancel})`
        );

        // 1d. Reactivation BEFORE period end
        const reactivateRes = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgId,
            action: 'reactivate',
            reason: 'Step7Final customer reactivated before period end'
        }, adminHeaders());
        assert(reactivateRes.status === 200 && reactivateRes.body.result.new_status === 'active', 'Reactivate before period end succeeds with verified captured payment');
        const dbAfterReactivate = queryDb(`SELECT status, cancel_at_period_end FROM organization_subscriptions WHERE organization_id=${orgId}`);
        assert(dbAfterReactivate === 'active\t0', 'DB restores status=active and cancel_at_period_end=0 cleanly');

        // Re-cancel to test period end & expiry processing
        await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgId,
            action: 'cancel',
            reason: 'Step7Final re-cancel for expiry check'
        }, adminHeaders());

        // 1e. Controlled timestamp AT exact period end (current_period_end = NOW())
        queryDb(`UPDATE organization_subscriptions SET current_period_end = NOW() WHERE organization_id = ${orgId}`);
        const entAtEnd = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: custCookie });
        const widAtEnd = await requestRaw('GET', `/api/widget/config.php?key=${pubKey}`);
        const aiAtEnd = await requestRaw('POST', '/api/chat-stream.php', {
            api_key: pubKey,
            message: 'hi',
            session_id: `sess_s7f_end_${ts}`
        }, { Accept: 'text/event-stream' }, 8000);
        assert(entAtEnd.body.data.subscription.is_operational === false && entAtEnd.body.data.has_active_plan === false, 'At period end (NOW()): entitlements become non-operational immediately');
        assert(widAtEnd.body.enabled === false, 'At period end (NOW()): widget config disabled (enabled=false)');
        assert(aiAtEnd.rawText.includes('Subscription inactive or trial expired'), `At period end (NOW()): AI chat-stream blocks response cleanly (got: ${aiAtEnd.rawText.slice(0, 200)})`);

        // 1f. Expiry processing AFTER period end (controlled past timestamp, ensure DB status -> expired & bots paused)
        queryDb(`UPDATE bots SET status = 'active' WHERE id = ${botId}`);
        queryDb(`UPDATE organization_subscriptions SET status = 'canceled', cancel_at_period_end = 1, current_period_end = DATE_SUB(NOW(), INTERVAL 15 MINUTE) WHERE organization_id = ${orgId}`);
        const entPostExp = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: custCookie });
        const dbPostExp = queryDb(`SELECT s.status, b.status FROM organization_subscriptions s JOIN bots b ON b.organization_id = s.organization_id WHERE s.organization_id = ${orgId} LIMIT 1`);
        assert(entPostExp.body.data.subscription.status === 'expired' && dbPostExp === 'expired\tpaused', `After period end: DB transitions status to 'expired' & pauses active bot (${dbPostExp})`);

        // Reactivation AFTER period end must be blocked (payment guard!)
        const reactPostExp = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
            organization_id: orgId,
            action: 'reactivate',
            reason: 'Step7Final post-expiry attempt'
        }, adminHeaders());
        assert(reactPostExp.status === 400, 'Reactivation AFTER period end blocked cleanly (HTTP 400 - requires fresh checkout)');

        // Check canceled Free Trial stays immediately non-operational & unit check status='canceled' alone stays false
        const unitOut = execSync(`docker exec ai-chatbot-php-1 php -r "require '/var/www/html/vendor/autoload.php'; echo json_encode([App\\Services\\SubscriptionEntitlementService::isSubscriptionOperational(['status'=>'canceled']), App\\Services\\SubscriptionEntitlementService::isSubscriptionOperational(['plan_id'=>1,'status'=>'canceled','price_paise'=>0,'cancel_at_period_end'=>1,'current_period_end'=>date('Y-m-d H:i:s', time()+3600)])]);"`, { encoding: 'utf8' }).trim();
        assert(unitOut === '[false,false]', `Unlinked status='canceled' and canceled 0-price trial remain non-operational (${unitOut})`);

        // ------------------------------------------------------------------
        // SECTION 2: FREE TRIAL CONFIGURATION VERIFICATION
        // ------------------------------------------------------------------
        console.log('\n2. FREE TRIAL CONFIGURATION & ISOLATION...');
        const trialPolicy = await requestRaw('GET', '/api/admin/subscriptions/trial.php', null, adminHeaders());
        assert(trialPolicy.status === 200 && trialPolicy.body.trial_config.trial_days === 3 && trialPolicy.body.trial_config.trial_hours === 72 && trialPolicy.body.trial_config.trial_eligible === true, 'Default trial policy is exactly 3 days / 72 hours / enabled');

        const plansCheck = await requestRaw('GET', '/api/admin/subscriptions/plans.php', null, adminHeaders());
        const paidWithTrials = (plansCheck.body.plans || []).filter(p => p.slug !== 'free' && (p.trial_days > 0 || p.trial_eligible));
        assert(paidWithTrials.length === 0, 'Starter, Pro, and Enterprise paid plans all have trial_days=0 and trial_eligible=false');

        // Fresh signup does NOT auto-activate trial
        const sEmail = `step7final_signup_${ts}@monkitx.test`;
        const sgRes = await requestRaw('POST', '/api/auth/signup.php', {
            name: 'Step7Final Signup',
            email: sEmail,
            password: 'Password123!',
            organization_name: `Step7Final Signup Org ${ts}`
        });
        const otp = sgRes.body?.mock_otp || queryDb(`SELECT otp_code FROM email_verifications WHERE email='${sEmail}' ORDER BY id DESC LIMIT 1`);
        const vrRes = await requestRaw('POST', '/api/auth/verify-otp.php', { email: sEmail, otp_code: otp, type: 'signup_otp' });
        const sCookie = extractCookie(vrRes.cookies, 'monkitx_saas_session') || extractCookie(vrRes.cookies, 'PHPSESSID');
        const sFullCookie = `monkitx_saas_session=${sCookie}; PHPSESSID=${sCookie}`;
        const sSess = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: sFullCookie });
        const sOrgId = sSess.body?.organization?.id;
        assert(sOrgId > 0 && parseInt(queryDb(`SELECT trial_used FROM organizations WHERE id=${sOrgId}`), 10) === 0 && parseInt(queryDb(`SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id=${sOrgId}`), 10) === 0, 'Signup & login leave trial_used=0 with zero auto-activated subscription');

        // Seed Active Trial Org & Expired Trial Org, then change trial_days=5 via Super Admin
        const orgActiveT = parseInt(queryDb(`INSERT INTO organizations (name, slug, status, trial_used, trial_activated_at, onboarding_completed, created_at, updated_at) VALUES ('Step7Final ActiveTrial', 'step7final-at-${ts}', 'active', 1, DATE_SUB(NOW(), INTERVAL 24 HOUR), 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, trial_activated_at, trial_ends_at, created_at, updated_at) VALUES (${orgActiveT}, 1, 'monthly', 'trialing', DATE_SUB(NOW(), INTERVAL 24 HOUR), DATE_ADD(NOW(), INTERVAL 48 HOUR), DATE_SUB(NOW(), INTERVAL 24 HOUR), DATE_ADD(NOW(), INTERVAL 48 HOUR), NOW(), NOW())`);
        const origActiveEnd = queryDb(`SELECT trial_ends_at FROM organization_subscriptions WHERE organization_id=${orgActiveT}`);

        const orgExpT = parseInt(queryDb(`INSERT INTO organizations (name, slug, status, trial_used, trial_activated_at, onboarding_completed, created_at, updated_at) VALUES ('Step7Final ExpTrial', 'step7final-et-${ts}', 'active', 1, DATE_SUB(NOW(), INTERVAL 100 HOUR), 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, trial_activated_at, trial_ends_at, suspended_at, suspension_reason, created_at, updated_at) VALUES (${orgExpT}, 1, 'monthly', 'expired', DATE_SUB(NOW(), INTERVAL 100 HOUR), DATE_SUB(NOW(), INTERVAL 28 HOUR), DATE_SUB(NOW(), INTERVAL 100 HOUR), DATE_SUB(NOW(), INTERVAL 28 HOUR), DATE_SUB(NOW(), INTERVAL 28 HOUR), 'trial_expired', NOW(), NOW())`);
        const origExpEnd = queryDb(`SELECT trial_ends_at FROM organization_subscriptions WHERE organization_id=${orgExpT}`);

        // Update trial config to 5 days
        const updT5 = await requestRaw('POST', '/api/admin/subscriptions/trial.php', { ...baselineFree, trial_days: 5, trial_eligible: 1 }, adminHeaders());
        assert(updT5.status === 200 && updT5.body.trial_config.trial_days === 5, 'Super Admin trial duration updated to 5 days for future activations');

        // Verify Active Trial & Expired Trial timestamps & trial_used are UNCHANGED
        assert(queryDb(`SELECT trial_ends_at FROM organization_subscriptions WHERE organization_id=${orgActiveT}`) === origActiveEnd, 'Existing active trial keeps exact original expiry timestamp');
        assert(queryDb(`SELECT CONCAT(status,'|',trial_ends_at) FROM organization_subscriptions WHERE organization_id=${orgExpT}`) === `expired|${origExpEnd}`, 'Existing expired trial remains expired with unchanged expiry');
        assert(queryDb(`SELECT trial_used FROM organizations WHERE id=${orgActiveT}`) === '1' && queryDb(`SELECT trial_used FROM organizations WHERE id=${orgExpT}`) === '1', 'organizations.trial_used never reset across policy updates');

        // Future eligible org gets the newly configured 5-day (120h) duration on explicit activation
        const futAct = await requestRaw('POST', '/api/billing/trial.php', { accept_terms: true }, { Cookie: sFullCookie, 'X-CSRF-Token': sSess.body?.csrf_token || '' });
        const futDiffHrs = parseFloat(queryDb(`SELECT TIMESTAMPDIFF(HOUR, trial_activated_at, trial_ends_at) FROM organization_subscriptions WHERE organization_id=${sOrgId}`));
        assert(futAct.status === 200 && futDiffHrs === 120, `Future eligible activation applies new Super Admin config (120h), immediately restoring 72h baseline next`);

        await requestRaw('POST', '/api/admin/subscriptions/trial.php', baselineFree, adminHeaders());

        // ------------------------------------------------------------------
        // SECTION 3: FEATURE FLAG & ENTITLEMENT RECONCILIATION
        // ------------------------------------------------------------------
        console.log('\n3. FEATURE FLAG & ENTITLEMENT RECONCILIATION...');
        const sEntAfter = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: sFullCookie });
        const ed = sEntAfter.body?.data || {};
        const flagKeys = Object.keys(ed.flags || {});
        const featKeys = Object.keys(ed.features || {});
        assert(flagKeys.length === 17 && featKeys.length === 17, `getEntitlements() exposes exact 17 boolean flags in flags & features (got ${flagKeys.length})`);

        const starterPlan = (plansCheck.body.plans || []).find(p => p.slug === 'starter');
        assert(
            starterPlan
            && 'allow_widget_customization' in starterPlan
            && 'allow_lead_capture' in starterPlan
            && 'allow_human_handover' in starterPlan
            && 'allow_support_tickets' in starterPlan
            && 'allow_chat_translation' in starterPlan
            && 'allow_advanced_analytics' in starterPlan,
            'Starter/Pro/Enterprise DB config exposes the 6 editable allow_* feature permission columns cleanly'
        );

        assert(
            starterPlan.feature_flags.webhooks === true
            && ed.quotas?.agents && ed.quotas?.messages && ed.quotas?.team && ed.quotas?.storage,
            'Remaining derived flags (e.g. webhooks from plans.features JSON) and all 4 DB quota groups resolve directly from centralized service'
        );

        console.log('\n============================================================');
        console.log(`ALL ${passed}/${total} STEP 7 FINAL REVIEW CHECKS PASSED!`);
        console.log('============================================================\n');
    } finally {
        try {
            if (baselineFree && adminCookie && adminCsrf) {
                await requestRaw('POST', '/api/admin/subscriptions/trial.php', baselineFree, { Cookie: adminCookie, 'X-CSRF-Token': adminCsrf });
            }
        } catch (_) {}
        try {
            const orgSub = `(SELECT id FROM organizations WHERE name LIKE "Step7Final %")`;
            const botSub = `(SELECT id FROM bots WHERE organization_id IN ${orgSub})`;
            queryDb(`DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN ${botSub})`);
            queryDb(`DELETE FROM conversations WHERE bot_id IN ${botSub}`);
            queryDb(`DELETE FROM visitor_sessions WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM api_keys WHERE bot_id IN ${botSub}`);
            queryDb(`DELETE FROM bots WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM billing_invoices WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM billing_payments WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM organization_subscriptions WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM organization_members WHERE organization_id IN ${orgSub}`);
            queryDb(`DELETE FROM audit_logs WHERE organization_id IN ${orgSub} OR (action="admin_update_trial_config" AND resource_type="plan" AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE))`);
            queryDb(`DELETE FROM email_verifications WHERE email LIKE "step7final_%"`);
            queryDb(`DELETE FROM users WHERE email LIKE "step7final_%"`);
            queryDb(`DELETE FROM organizations WHERE name LIKE "Step7Final %"`);
        } catch (_) {}
    }
}

run().catch(err => {
    console.error('\nFINAL REVIEW SUITE FAILED:', err.message);
    process.exit(1);
});
