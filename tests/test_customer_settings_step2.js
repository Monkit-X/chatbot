/**
 * CUSTOMER SETTINGS — STEP 2 COMPREHENSIVE BACKEND VERIFICATION SUITE
 *
 * Tests all 6 Customer Settings Modules across:
 *   - All 7 RBAC roles independently: Owner, Admin, Manager, Developer, Agent, Analyst, Viewer
 *   - 2 completely isolated tenants (Tenant A vs Tenant B)
 *   - Functional persistence, file upload security, OTP 5-min expiry & 3-attempt lock,
 *     session tracking/revocation, login history, 10 notification prefs, non-destructive
 *     exports & deletion requests, and immutable redacted customer activity logs.
 *
 * Safety:
 *   - Never alters .env, MAIL_ENABLED, or Super Admin settings.
 *   - Never touches frontend HTML/CSS/JS.
 *   - Cleans up all temporary test DB rows & uploaded test files cleanly in finally{}.
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';

function runMysql(sql) {
    const clean = sql.replace(/\s+/g, ' ').trim();
    return execSync(
        'docker exec -i -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N',
        { input: clean, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] }
    ).trim();
}

function request(urlPath, method = 'GET', data = null, cookies = '', csrfToken = '', extraHeaders = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const headers = Object.assign({ Accept: 'application/json' }, extraHeaders);
        if (cookies) headers['Cookie'] = cookies;
        if (csrfToken) headers['X-CSRF-Token'] = csrfToken;

        let body = null;
        if (data !== null) {
            if (Buffer.isBuffer(data)) {
                body = data;
            } else if (typeof data === 'object') {
                body = Buffer.from(JSON.stringify(data), 'utf8');
                if (!headers['Content-Type']) headers['Content-Type'] = 'application/json';
            } else {
                body = Buffer.from(String(data), 'utf8');
            }
            headers['Content-Length'] = body.length;
        }

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method,
            headers,
        }, (res) => {
            const chunks = [];
            res.on('data', chunk => chunks.push(chunk));
            res.on('end', () => {
                const rawBuf = Buffer.concat(chunks);
                const text = rawBuf.toString('utf8');
                let json = null;
                try { json = JSON.parse(text); } catch (_) {}
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    body: text,
                    buffer: rawBuf,
                    json,
                });
            });
        });
        req.on('error', reject);
        if (body) req.write(body);
        req.end();
    });
}

function buildMultipart(fieldName, filename, mimeType, fileBuffer, extraFields = {}) {
    const boundary = '----MonkItXTestBoundary' + Date.now() + Math.random().toString(16).slice(2);
    const parts = [];
    for (const [k, v] of Object.entries(extraFields)) {
        parts.push(Buffer.from(`--${boundary}\r\nContent-Disposition: form-data; name="${k}"\r\n\r\n${v}\r\n`));
    }
    parts.push(Buffer.from(
        `--${boundary}\r\nContent-Disposition: form-data; name="${fieldName}"; filename="${filename}"\r\nContent-Type: ${mimeType}\r\n\r\n`
    ));
    parts.push(fileBuffer);
    parts.push(Buffer.from(`\r\n--${boundary}--\r\n`));
    return {
        body: Buffer.concat(parts),
        contentType: `multipart/form-data; boundary=${boundary}`,
    };
}

async function loginAs(email, password) {
    const res = await request('/api/auth/login.php', 'POST', { email, password });
    const setCookie = res.headers['set-cookie'];
    return {
        status: res.status,
        json: res.json,
        cookies: setCookie ? setCookie.map(c => c.split(';')[0]).join('; ') : '',
        csrf: res.json && res.json.csrf_token ? res.json.csrf_token : '',
    };
}

// Valid minimal 1x1 PNG buffer
const VALID_PNG_1X1 = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    'base64'
);

async function run() {
    console.log('======================================================================');
    console.log('🧪 CUSTOMER SETTINGS STEP 2 — FULL BACKEND ACCEPTANCE SUITE');
    console.log('======================================================================\n');

    let passed = 0;
    let failed = 0;
    const failures = [];

    function assert(cond, label, detail = '') {
        if (cond) {
            console.log(`  ✔ PASS: ${label}`);
            passed++;
        } else {
            const msg = detail ? `${label} — ${detail}` : label;
            console.error(`  ✖ FAIL: ${msg}`);
            failures.push(msg);
            failed++;
        }
    }

    const ts = Date.now();
    const pw = 'Step2Cust#Strong2026!';
    const pwHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${pw}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();

    let orgA = 0, orgB = 0;
    let botA1 = 0, botA2 = 0, botB1 = 0;
    const userIds = {};
    const sessions = {};
    let createdExportIds = [];

    runMysql('DELETE FROM rate_limits;');

    try {
        // ------------------------------------------------------------------
        // 0. SEED TWO ISOLATED TENANTS + ALL 7 ROLES IN TENANT A + OWNER IN B
        // ------------------------------------------------------------------
        console.log('--- 0. Seeding Tenant A (7 Roles) & Tenant B (Isolation) ---');
        const rolesRaw = runMysql('SELECT id, name, hierarchy_rank FROM roles ORDER BY hierarchy_rank DESC;');
        const roleIdByName = {};
        for (const line of rolesRaw.split('\n').filter(Boolean)) {
            const [rid, rname] = line.split('\t');
            roleIdByName[rname.trim().toLowerCase()] = parseInt(rid, 10);
        }
        assert(
            ['owner', 'admin', 'manager', 'developer', 'agent', 'analyst', 'viewer'].every(r => roleIdByName[r] > 0),
            'All 7 target roles exist in database (Owner, Admin, Manager, Developer, Agent, Analyst, Viewer)'
        );

        orgA = parseInt(runMysql(`INSERT INTO organizations (name, slug, status, onboarding_completed) VALUES ('Tenant Alpha QA', 'cs2-alpha-${ts}', 'active', 1); SELECT LAST_INSERT_ID();`), 10);
        orgB = parseInt(runMysql(`INSERT INTO organizations (name, slug, status, onboarding_completed) VALUES ('Tenant Beta QA', 'cs2-beta-${ts}', 'active', 1); SELECT LAST_INSERT_ID();`), 10);

        runMysql(`INSERT INTO organization_settings (organization_id, timezone, date_format) VALUES (${orgA}, 'UTC', 'YYYY-MM-DD'), (${orgB}, 'UTC', 'YYYY-MM-DD');`);
        // Enterprise plan (id=4) so team invitations & API tokens are allowed by plan entitlement
        runMysql(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end) VALUES (${orgA}, 4, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR)), (${orgB}, 4, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR));`);

        botA1 = parseInt(runMysql(`INSERT INTO bots (organization_id, name, slug, status) VALUES (${orgA}, 'Alpha Bot 1', 'cs2-bot-a1-${ts}', 'active'); SELECT LAST_INSERT_ID();`), 10);
        botA2 = parseInt(runMysql(`INSERT INTO bots (organization_id, name, slug, status) VALUES (${orgA}, 'Alpha Bot 2', 'cs2-bot-a2-${ts}', 'active'); SELECT LAST_INSERT_ID();`), 10);
        botB1 = parseInt(runMysql(`INSERT INTO bots (organization_id, name, slug, status) VALUES (${orgB}, 'Beta Bot 1', 'cs2-bot-b1-${ts}', 'active'); SELECT LAST_INSERT_ID();`), 10);

        const seedRoles = ['owner', 'admin', 'manager', 'developer', 'agent', 'analyst', 'viewer'];
        for (const rName of seedRoles) {
            const email = `cs2_a_${rName}_${ts}@example.com`;
            const uid = parseInt(runMysql(`INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES ('Alpha ${rName}', '${email}', '${pwHash}', 'active', NOW()); SELECT LAST_INSERT_ID();`), 10);
            userIds[`a_${rName}`] = { id: uid, email };
            runMysql(`INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (${orgA}, ${uid}, ${roleIdByName[rName]}, 'active');`);
            sessions[`a_${rName}`] = await loginAs(email, pw);
            assert(sessions[`a_${rName}`].status === 200 && sessions[`a_${rName}`].csrf, `Tenant A ${rName} login succeeds with CSRF token`);
        }

        const bOwnerEmail = `cs2_b_owner_${ts}@example.com`;
        const bUid = parseInt(runMysql(`INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES ('Beta Owner', '${bOwnerEmail}', '${pwHash}', 'active', NOW()); SELECT LAST_INSERT_ID();`), 10);
        userIds.b_owner = { id: bUid, email: bOwnerEmail };
        runMysql(`INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (${orgB}, ${bUid}, ${roleIdByName.owner}, 'active');`);
        sessions.b_owner = await loginAs(bOwnerEmail, pw);
        assert(sessions.b_owner.status === 200 && sessions.b_owner.csrf, 'Tenant B Owner login succeeds');

        // Insert a fake Super Admin audit log row ALSO tagged with orgA to verify Customer Activity Logs exclude admin* actions!
        runMysql(`INSERT INTO audit_logs (organization_id, user_id, action, resource_type, metadata) VALUES (${orgA}, NULL, 'admin_internal_secret_audit', 'system', '{"secret_token":"LEAK_CHECK_ADMIN"}');`);

        // ------------------------------------------------------------------
        // 1. MODULE 1: WORKSPACE SETTINGS & SECURE LOGO UPLOAD
        // ------------------------------------------------------------------
        console.log('\n--- 1. Module 1: Workspace Settings & Logo Upload Security ---');
        const wsUpdate = await request('/api/settings/organization/update.php', 'POST', {
            name: 'Alpha Updated Workspace',
            support_email: 'support@alpha.example.com',
            billing_email: 'billing@alpha.example.com',
            website: 'https://alpha.example.com',
            timezone: 'Asia/Kolkata',
            date_format: 'DD/MM/YYYY',
            locale: 'en-IN',
            currency: 'INR',
            industry: 'SaaS Software',
            company_size: '11-50',
            brand_primary_color: '#4F46E5',
            business_description: 'Enterprise AI support workspace',
        }, sessions.a_owner.cookies, sessions.a_owner.csrf);
        assert(wsUpdate.status === 200 && wsUpdate.json?.settings?.currency === 'INR' && wsUpdate.json?.settings?.industry === 'SaaS Software', 'Owner updates extended workspace settings');

        // Developer can READ org settings (settings.view) but CANNOT update (403)
        const devOrgGet = await request('/api/settings/organization.php', 'GET', null, sessions.a_developer.cookies);
        assert(devOrgGet.status === 200 && devOrgGet.json?.settings?.locale === 'en-IN', 'Developer can GET organization settings (settings.view)');
        const devOrgPost = await request('/api/settings/organization/update.php', 'POST', { name: 'Dev Hack' }, sessions.a_developer.cookies, sessions.a_developer.csrf);
        assert(devOrgPost.status === 403, 'Developer cannot POST organization settings (403)');

        // Missing CSRF rejected
        const noCsrfWs = await request('/api/settings/organization/update.php', 'POST', { name: 'No CSRF' }, sessions.a_owner.cookies);
        assert(noCsrfWs.status === 403, 'Missing CSRF rejected on organization update (403)');

        // SVG XSS upload blocked
        const svgMp = buildMultipart('logo', 'evil.svg', 'image/svg+xml', Buffer.from('<svg><script>alert(1)</script></svg>'), { _csrf_token: sessions.a_owner.csrf });
        const svgRes = await request('/api/settings/organization/logo.php', 'POST', svgMp.body, sessions.a_owner.cookies, sessions.a_owner.csrf, { 'Content-Type': svgMp.contentType });
        assert(svgRes.status === 400, 'Malicious SVG logo upload blocked with 400');

        // PHP disguised as PNG blocked
        const phpPngMp = buildMultipart('logo', 'shell.png', 'image/png', Buffer.from('<?php system($_GET["c"]); ?>'), { _csrf_token: sessions.a_owner.csrf });
        const phpPngRes = await request('/api/settings/organization/logo.php', 'POST', phpPngMp.body, sessions.a_owner.cookies, sessions.a_owner.csrf, { 'Content-Type': phpPngMp.contentType });
        assert(phpPngRes.status === 400, 'Fake PNG PHP payload blocked with 400');

        // Valid PNG logo upload succeeds & hides disk path
        const pngMp = buildMultipart('logo', '../../logo.png', 'image/png', VALID_PNG_1X1, { _csrf_token: sessions.a_owner.csrf });
        const pngRes = await request('/api/settings/organization/logo.php', 'POST', pngMp.body, sessions.a_owner.cookies, sessions.a_owner.csrf, { 'Content-Type': pngMp.contentType });
        assert(pngRes.status === 200 && pngRes.json?.settings?.has_logo === true, 'Valid PNG workspace logo upload succeeds');
        assert(
            !JSON.stringify(pngRes.json).includes('/var/www/html') && !JSON.stringify(pngRes.json).includes('storage/uploads'),
            'Organization settings API never leaks internal storage paths'
        );

        // Fetch logo authenticated in Tenant A vs cross-tenant
        const logoGetA = await request('/api/settings/organization/logo.php', 'GET', null, sessions.a_viewer.cookies);
        assert(logoGetA.status === 200 && logoGetA.headers['content-type'] === 'image/png', 'Tenant A Viewer can stream workspace logo cleanly');
        const logoCrossTenant = await request(`/api/settings/organization/logo.php?organization_id=${orgA}`, 'GET', null, sessions.b_owner.cookies);
        assert(logoCrossTenant.status === 403, 'Tenant B blocked from Tenant A workspace logo (403)');
        const logoUnauth = await request('/api/settings/organization/logo.php', 'GET');
        assert(logoUnauth.status === 401, 'Unauthenticated logo access rejected (401)');

        // Remove logo
        const logoDel = await request('/api/settings/organization/logo.php', 'DELETE', {}, sessions.a_owner.cookies, sessions.a_owner.csrf);
        assert(logoDel.status === 200 && logoDel.json?.settings?.has_logo === false, 'Workspace logo removed cleanly');

        // ------------------------------------------------------------------
        // 2. MODULE 2: PROFILE, AVATAR, PHONE, EMAIL CHANGE OTP (5M / 3 ATTEMPTS)
        // ------------------------------------------------------------------
        console.log('\n--- 2. Module 2: Profile, Avatar, Phone & Hardened Email Change OTP ---');
        const profUp = await request('/api/settings/profile/update.php', 'POST', {
            name: 'Alpha Agent Renamed',
            job_title: 'Senior Support Specialist',
            bio: 'Handles tier-2 tickets',
            preferred_language: 'en',
            preferred_timezone: 'Asia/Kolkata',
        }, sessions.a_agent.cookies, sessions.a_agent.csrf);
        assert(profUp.status === 200 && profUp.json?.profile?.job_title === 'Senior Support Specialist', 'Agent updates own extended profile fields');

        // Avatar upload & cross-tenant rejection
        const avMp = buildMultipart('avatar', 'avatar.png', 'image/png', VALID_PNG_1X1, { _csrf_token: sessions.a_agent.csrf });
        const avUp = await request('/api/settings/profile/avatar.php', 'POST', avMp.body, sessions.a_agent.cookies, sessions.a_agent.csrf, { 'Content-Type': avMp.contentType });
        assert(avUp.status === 200 && avUp.json?.profile?.has_uploaded_avatar === true, 'Agent avatar upload succeeds');
        const avCross = await request(`/api/settings/profile/avatar.php?user_id=${userIds.a_agent.id}`, 'GET', null, sessions.b_owner.cookies);
        assert(avCross.status === 403, 'Tenant B blocked from Tenant A user avatar (403)');
        const avDel = await request('/api/settings/profile/avatar.php', 'DELETE', {}, sessions.a_agent.cookies, sessions.a_agent.csrf);
        assert(avDel.status === 200 && avDel.json?.profile?.has_uploaded_avatar === false, 'Agent avatar removal succeeds');

        // Phone update + honest unconfigured SMS provider check
        const phoneBad = await request('/api/settings/profile/phone.php', 'POST', { phone: 'not-e164' }, sessions.a_agent.cookies, sessions.a_agent.csrf);
        assert(phoneBad.status === 400, 'Invalid non-E.164 phone rejected (400)');
        const phoneOk = await request('/api/settings/profile/phone.php', 'POST', { phone: '+919876543210' }, sessions.a_agent.cookies, sessions.a_agent.csrf);
        assert(phoneOk.status === 200 && phoneOk.json?.profile?.phone === '+919876543210' && phoneOk.json?.sms_provider_configured === false, 'Phone update succeeds and honestly reports SMS provider unconfigured');
        const phoneSms = await request('/api/settings/profile/phone.php', 'POST', { action: 'request_verification' }, sessions.a_agent.cookies, sessions.a_agent.csrf);
        assert(phoneSms.status === 501 && phoneSms.json?.code === 'SMS_PROVIDER_UNCONFIGURED', 'Phone SMS OTP verification returns 501 SMS_PROVIDER_UNCONFIGURED (never faked)');

        // Email Change OTP: wrong password blocked
        const newAnalystEmail = `cs2_a_analyst_new_${ts}@example.com`;
        const ecBadPw = await request('/api/settings/profile/request-email-change.php', 'POST', {
            new_email: newAnalystEmail,
            current_password: 'WrongPassword!',
        }, sessions.a_analyst.cookies, sessions.a_analyst.csrf);
        assert(ecBadPw.status === 400, 'Email change rejected with incorrect current password');

        // Email Change OTP: duplicate email check without leaking target user ID
        const ecDup = await request('/api/settings/profile/request-email-change.php', 'POST', {
            new_email: bOwnerEmail,
            current_password: pw,
        }, sessions.a_analyst.cookies, sessions.a_analyst.csrf);
        assert(ecDup.status === 400 && !ecDup.body.includes(String(bUid)), 'Duplicate email rejected safely without user enumeration');

        // Email Change OTP: valid request -> check bcrypt stored, no OTP in response or mail.log, 5-min expiry, max 3 attempts
        const ecReq = await request('/api/settings/profile/request-email-change.php', 'POST', {
            new_email: newAnalystEmail,
            current_password: pw,
        }, sessions.a_analyst.cookies, sessions.a_analyst.csrf);
        assert(ecReq.status === 200 && ecReq.json?.max_attempts === 3 && ecReq.json?.expires_in_minutes === 5, 'Email change OTP requested (5-min expiry, max 3 attempts)');
        assert(!ecReq.body.includes('mock_otp') && !ecReq.body.includes('otp_code'), 'Email change API response never contains OTP');

        const evRowRaw = runMysql(`SELECT id, COALESCE(otp_code,'NULL'), token, TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM email_verifications WHERE user_id = ${userIds.a_analyst.id} AND type = 'email_change' AND used_at IS NULL ORDER BY id DESC LIMIT 1;`);
        const [evId, evPlain, evHash, evTtlSec] = evRowRaw.split('\t');
        assert(evPlain === 'NULL' && evHash.startsWith('$2y$'), 'Email change OTP stored ONLY as bcrypt hash (otp_code IS NULL)');
        assert(parseInt(evTtlSec, 10) > 200 && parseInt(evTtlSec, 10) <= 305, 'Email change OTP TTL is ~5 minutes');

        // Cooldown enforced on immediate retry
        const ecCooldown = await request('/api/settings/profile/request-email-change.php', 'POST', {
            new_email: `other_${ts}@example.com`,
            current_password: pw,
        }, sessions.a_analyst.cookies, sessions.a_analyst.csrf);
        assert(ecCooldown.status === 429, '60-second resend cooldown enforced on email change OTP (429)');

        // Attempt limit test: 3 incorrect guesses lock OTP
        for (let i = 1; i <= 3; i++) {
            const badOtp = await request('/api/settings/profile/verify-email-change.php', 'POST', { otp_code: '00000' + i }, sessions.a_analyst.cookies, sessions.a_analyst.csrf);
            assert(badOtp.status === 400, `Email change invalid OTP attempt ${i}/3 rejected (400)`);
        }
        const usedAfter3 = runMysql(`SELECT used_at IS NOT NULL FROM email_verifications WHERE id = ${evId};`);
        assert(usedAfter3 === '1', 'Email change OTP permanently locked after 3 failed attempts');

        // Expired OTP test: seed fresh test hash expired 1 minute ago
        const testOtp = '654321';
        const testOtpHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${testOtp}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();
        runMysql(`INSERT INTO email_verifications (user_id, email, target_value, otp_code, token, type, attempts, max_attempts, resend_available_at, expires_at) VALUES (${userIds.a_analyst.id}, '${userIds.a_analyst.email}', '${newAnalystEmail}', NULL, '${testOtpHash}', 'email_change', 0, 3, NOW(), DATE_SUB(NOW(), INTERVAL 1 MINUTE));`);
        const expVerify = await request('/api/settings/profile/verify-email-change.php', 'POST', { otp_code: testOtp }, sessions.a_analyst.cookies, sessions.a_analyst.csrf);
        assert(expVerify.status === 400 && expVerify.json?.error?.toLowerCase().includes('expired'), 'Expired email change OTP rejected (5-min expiry enforced)');

        // Valid OTP verification updates email & keeps active session valid via refreshSessionVersion
        runMysql(`INSERT INTO email_verifications (user_id, email, target_value, otp_code, token, type, attempts, max_attempts, resend_available_at, expires_at) VALUES (${userIds.a_analyst.id}, '${userIds.a_analyst.email}', '${newAnalystEmail}', NULL, '${testOtpHash}', 'email_change', 0, 3, NOW(), DATE_ADD(NOW(), INTERVAL 5 MINUTE));`);
        const okVerify = await request('/api/settings/profile/verify-email-change.php', 'POST', { otp_code: testOtp }, sessions.a_analyst.cookies, sessions.a_analyst.csrf);
        assert(okVerify.status === 200 && okVerify.json?.profile?.email === newAnalystEmail, 'Valid email change OTP updates user email and keeps active session');
        const replayVerify = await request('/api/settings/profile/verify-email-change.php', 'POST', { otp_code: testOtp }, sessions.a_analyst.cookies, sessions.a_analyst.csrf);
        assert(replayVerify.status === 400, 'Replaying consumed email change OTP rejected');

        // ------------------------------------------------------------------
        // 3. MODULE 3: 7-ROLE RBAC MATRIX, TEAM INVITES, BOT ASSIGNMENT & SUSPENSION
        // ------------------------------------------------------------------
        console.log('\n--- 3. Module 3: 7-Role RBAC Matrix, Escalation & Bot Assignment ---');
        const rolesEndpoint = await request('/api/team/roles.php', 'GET', null, sessions.a_owner.cookies);
        const roleNamesReturned = (rolesEndpoint.json?.roles || []).map(r => r.name);
        assert(
            rolesEndpoint.status === 200 && ['Owner', 'Admin', 'Manager', 'Developer', 'Agent', 'Analyst', 'Viewer'].every(r => roleNamesReturned.includes(r)),
            'GET /api/team/roles.php returns all 7 RBAC roles cleanly'
        );

        // Role permission checks across all 7 roles:
        // Billing manage -> Owner ONLY; Admin denied; Developer/Manager/Agent/Analyst/Viewer denied
        const billOwner = await request('/api/billing/overview.php', 'GET', null, sessions.a_owner.cookies);
        const billAdmin = await request('/api/billing/overview.php', 'GET', null, sessions.a_admin.cookies);
        const billDev = await request('/api/billing/overview.php', 'GET', null, sessions.a_developer.cookies);
        const billViewer = await request('/api/billing/overview.php', 'GET', null, sessions.a_viewer.cookies);
        assert(billOwner.status === 200 && billAdmin.status === 200, 'Owner & Admin have billing.view');
        assert(billDev.status === 403 && billViewer.status === 403, 'Developer & Viewer denied billing.view (403)');
        const billManageAdmin = await request('/api/billing/create-order.php', 'POST', {}, sessions.a_admin.cookies, sessions.a_admin.csrf);
        assert(billManageAdmin.status === 403, 'Admin denied billing.manage (403)');

        // API Tokens -> Developer CAN access integrations, Analyst/Agent/Viewer CANNOT
        const apiDev = await request('/api/integrations/api-tokens/index.php', 'GET', null, sessions.a_developer.cookies);
        const apiAnalyst = await request('/api/integrations/api-tokens/index.php', 'GET', null, sessions.a_analyst.cookies);
        assert(apiDev.status === 200 && apiAnalyst.status === 403, 'Developer has integrations.view while Analyst is denied (403)');

        // Analytics export -> Analyst & Viewer CAN view analytics; Agent CANNOT export; Developer cannot export
        const anAnalyst = await request('/api/analytics/overview.php', 'GET', null, sessions.a_analyst.cookies);
        const anAgent = await request('/api/analytics/overview.php', 'GET', null, sessions.a_agent.cookies);
        assert(anAnalyst.status === 200 && anAgent.status === 403, 'Analyst has analytics.view while Agent is denied (403)');

        // Escalation & Last-Owner guards:
        // Admin cannot invite Owner or another Admin
        const escInviteOwner = await request('/api/team/invite.php', 'POST', { email: `esc_own_${ts}@example.com`, role_id: roleIdByName.owner }, sessions.a_admin.cookies, sessions.a_admin.csrf);
        const escInviteAdmin = await request('/api/team/invite.php', 'POST', { email: `esc_adm_${ts}@example.com`, role_id: roleIdByName.admin }, sessions.a_admin.cookies, sessions.a_admin.csrf);
        assert(escInviteOwner.status === 400 && escInviteAdmin.status === 400, 'Admin cannot invite Owner or Admin (privilege escalation blocked)');

        // Admin CAN invite Developer & Analyst
        const okInviteDev = await request('/api/team/invite.php', 'POST', { email: `inv_dev_${ts}@example.com`, role_id: roleIdByName.developer }, sessions.a_admin.cookies, sessions.a_admin.csrf);
        assert(okInviteDev.status === 200 && okInviteDev.json?.invitation?.role_name === 'Developer', 'Admin can invite Developer');
        // Cleanup invite
        if (okInviteDev.json?.invitation?.invitation_id) {
            await request('/api/team/invitations/revoke.php', 'POST', { invitation_id: okInviteDev.json.invitation.invitation_id }, sessions.a_admin.cookies, sessions.a_admin.csrf);
        }

        // Last Owner cannot be demoted, suspended, or removed
        const demoteOwner = await request('/api/team/members/update-role.php', 'POST', { user_id: userIds.a_owner.id, role_id: roleIdByName.viewer }, sessions.a_owner.cookies, sessions.a_owner.csrf);
        const suspendSelfOwner = await request('/api/team/members/update-status.php', 'POST', { user_id: userIds.a_owner.id, status: 'suspended' }, sessions.a_owner.cookies, sessions.a_owner.csrf);
        const removeSelfOwner = await request('/api/team/members/remove.php', 'POST', { user_id: userIds.a_owner.id }, sessions.a_owner.cookies, sessions.a_owner.csrf);
        assert(demoteOwner.status === 400 && suspendSelfOwner.status === 400 && removeSelfOwner.status === 400, 'Last Owner cannot be demoted, self-suspended, or removed');

        // Bot/Agent assignment: cross-tenant bot_id rejected, same-tenant bot assignment works
        const crossBotAssign = await request('/api/team/members/assign-bots.php', 'POST', {
            user_id: userIds.a_agent.id,
            bot_ids: [botA1, botB1],
        }, sessions.a_admin.cookies, sessions.a_admin.csrf);
        assert(crossBotAssign.status === 400, 'Cross-tenant bot assignment rejected (400)');

        const okBotAssign = await request('/api/team/members/assign-bots.php', 'POST', {
            user_id: userIds.a_agent.id,
            bot_ids: [botA1, botA2],
            can_manage: true,
        }, sessions.a_admin.cookies, sessions.a_admin.csrf);
        assert(okBotAssign.status === 200 && (okBotAssign.json?.bots || []).filter(b => b.assigned).length === 2, 'Same-tenant bots assigned cleanly to Agent');

        // Cross-tenant team isolation: Tenant B cannot inspect or modify Tenant A members
        const crossBotsGet = await request(`/api/team/members/bots.php?user_id=${userIds.a_agent.id}`, 'GET', null, sessions.b_owner.cookies);
        const crossStatusUp = await request('/api/team/members/update-status.php', 'POST', { user_id: userIds.a_viewer.id, status: 'suspended' }, sessions.b_owner.cookies, sessions.b_owner.csrf);
        assert(crossBotsGet.status === 400 && crossStatusUp.status === 400, 'Tenant B blocked from inspecting/suspending Tenant A members');

        // Member suspension immediately invalidates active session!
        const suspendViewer = await request('/api/team/members/update-status.php', 'POST', { user_id: userIds.a_viewer.id, status: 'suspended' }, sessions.a_admin.cookies, sessions.a_admin.csrf);
        assert(suspendViewer.status === 200 && suspendViewer.json?.member?.status === 'suspended', 'Admin suspends Viewer account');
        const viewerAfterSuspend = await request('/api/settings/profile.php', 'GET', null, sessions.a_viewer.cookies);
        assert(viewerAfterSuspend.status === 401, 'Suspended Viewer session immediately rejected (401)');
        // Reactivate Viewer for downstream checks
        await request('/api/team/members/update-status.php', 'POST', { user_id: userIds.a_viewer.id, status: 'active' }, sessions.a_admin.cookies, sessions.a_admin.csrf);
        sessions.a_viewer = await loginAs(userIds.a_viewer.email, pw);

        // ------------------------------------------------------------------
        // 4. MODULE 4: NOTIFICATION PREFERENCES (10 CATEGORIES, USER+TENANT)
        // ------------------------------------------------------------------
        console.log('\n--- 4. Module 4: User+Tenant Notification Preferences (All 10 Types) ---');
        const npGet = await request('/api/settings/notifications/preferences.php', 'GET', null, sessions.a_agent.cookies);
        const npKeys = Object.keys(npGet.json?.preferences?.categories || {});
        const emailCap = npGet.json?.preferences?.dispatch_capabilities?.email;
        const smsCap = npGet.json?.preferences?.dispatch_capabilities?.sms;
        assert(
            npGet.status === 200
            && npKeys.length === 10
            && ['live_smtp', 'disabled_mock_only'].includes(emailCap?.status)
            && smsCap?.status === 'unconfigured'
            && smsCap?.configured === false,
            'All 10 notification preference categories loaded with honest email & unconfigured SMS capabilities',
            `status=${npGet.status}, keys=${npKeys.length}, emailStatus=${emailCap?.status}, smsStatus=${smsCap?.status}`
        );

        const npSave = await request('/api/settings/notifications/preferences.php', 'POST', {
            categories: {
                conversation_assigned: { in_app: false, email: true },
                security_alerts: { in_app: true, email: false },
                weekly_digest: { in_app: true, email: true },
            },
            sound: { sound_enabled: false, sound_tone: 'bell' },
        }, sessions.a_agent.cookies, sessions.a_agent.csrf);
        assert(
            npSave.status === 200
            && npSave.json?.preferences?.categories?.conversation_assigned?.in_app === false
            && npSave.json?.preferences?.categories?.security_alerts?.email === false
            && npSave.json?.preferences?.sound?.sound_tone === 'bell',
            'Agent updates personal notification preferences across categories & channels'
        );

        // Ensure another user (Owner) retains untouched defaults
        const npOwnerGet = await request('/api/settings/notifications/preferences.php', 'GET', null, sessions.a_owner.cookies);
        assert(npOwnerGet.json?.preferences?.categories?.conversation_assigned?.in_app === true, 'Notification preferences are user-scoped (Owner untouched by Agent save)');

        // Invalid boolean rejected
        const npBad = await request('/api/settings/notifications/preferences.php', 'POST', {
            categories: { lead_alerts: { in_app: 'yes_please' } },
        }, sessions.a_agent.cookies, sessions.a_agent.csrf);
        assert(npBad.status === 400, 'Non-boolean notification preference rejected (400)');

        // ------------------------------------------------------------------
        // 5. MODULE 5: SESSIONS, LOGIN HISTORY, SECURITY EVENTS, EXPORTS & DELETION
        // ------------------------------------------------------------------
        console.log('\n--- 5. Module 5: Sessions, Login History, Exports & Non-Destructive Deletion ---');
        // Second login for Manager to test single-session revocation cleanly
        const mgrSession2 = await loginAs(userIds.a_manager.email, pw);
        const sessListRes = await request('/api/settings/security/sessions.php', 'GET', null, mgrSession2.cookies);
        assert(sessListRes.status === 200 && (sessListRes.json?.sessions || []).length >= 2, 'Active session list shows multiple Manager sessions');
        const otherSession = (sessListRes.json?.sessions || []).find(s => !s.is_current && !s.is_revoked);
        assert(!!otherSession && !JSON.stringify(sessListRes.json).includes('session_id_hash'), 'Sessions API flags current vs non-current without leaking session hash');

        // Cross-tenant session revoke attempt must fail
        const crossSessRevoke = await request('/api/settings/security/revoke-session.php', 'POST', { session_id: otherSession.id }, sessions.b_owner.cookies, sessions.b_owner.csrf);
        assert(crossSessRevoke.status === 404, 'Tenant B cannot revoke Tenant A Manager session (404)');

        // Manager revokes session 1 -> session 1 gets 401, session 2 remains 200
        const rev1 = await request('/api/settings/security/revoke-session.php', 'POST', { session_id: otherSession.id }, mgrSession2.cookies, mgrSession2.csrf);
        assert(rev1.status === 200 && rev1.json?.logged_out_current === false, 'Single session revocation succeeds');
        const s1Check = await request('/api/settings/profile.php', 'GET', null, sessions.a_manager.cookies);
        const s2Check = await request('/api/settings/profile.php', 'GET', null, mgrSession2.cookies);
        assert(s1Check.status === 401 && s2Check.status === 200, 'Revoked session 1 returns 401 while active session 2 stays logged in');
        sessions.a_manager = mgrSession2;

        // Failed login attempt recorded in login_history
        await loginAs(userIds.a_manager.email, 'DefinitelyWrongPass#123');
        const lhRes = await request('/api/settings/security/login-history.php', 'GET', null, sessions.a_manager.cookies);
        assert(
            lhRes.status === 200
            && lhRes.json?.history?.some(h => h.status === 'failed' && h.failure_reason === 'invalid_password')
            && lhRes.json?.history?.some(h => h.status === 'success'),
            'Login history accurately captures both success and failed login telemetry'
        );

        // Customer security events strictly exclude Super Admin actions
        const secEventsDev = await request('/api/settings/security/events.php?scope=organization', 'GET', null, sessions.a_developer.cookies);
        assert(secEventsDev.status === 200 && !JSON.stringify(secEventsDev.json).includes('admin_internal_secret_audit'), 'Customer security events exclude Super Admin actions');
        const secEventsAgentOrg = await request('/api/settings/security/events.php?scope=organization', 'GET', null, sessions.a_agent.cookies);
        assert(secEventsAgentOrg.status === 403, 'Agent denied organization-wide security history (403)');

        // Data Export: Viewer allowed personal export, DENIED workspace export (403)
        const expViewerWs = await request('/api/settings/privacy/exports.php', 'POST', { scope: 'workspace' }, sessions.a_viewer.cookies, sessions.a_viewer.csrf);
        assert(expViewerWs.status === 403, 'Viewer denied workspace data export (403)');
        const expViewerPersonal = await request('/api/settings/privacy/exports.php', 'POST', { scope: 'personal' }, sessions.a_viewer.cookies, sessions.a_viewer.csrf);
        assert(expViewerPersonal.status === 201 && expViewerPersonal.json?.export?.status === 'completed', 'Viewer personal data export created cleanly');
        if (expViewerPersonal.json?.export?.id) createdExportIds.push(expViewerPersonal.json.export.id);

        // Workspace export by Owner + download + verify secret redaction & cross-tenant isolation
        const expOwnerWs = await request('/api/settings/privacy/exports.php', 'POST', { scope: 'workspace' }, sessions.a_owner.cookies, sessions.a_owner.csrf);
        assert(expOwnerWs.status === 201 && !expOwnerWs.body.includes('/var/www/html'), 'Owner workspace export created without leaking server paths');
        const wsExpId = expOwnerWs.json?.export?.id;
        if (wsExpId) {
            createdExportIds.push(wsExpId);
            const dlOk = await request(`/api/settings/privacy/download-export.php?id=${wsExpId}`, 'GET', null, sessions.a_owner.cookies);
            assert(dlOk.status === 200 && dlOk.body.includes('Alpha Updated Workspace') && !dlOk.body.includes(pwHash) && !dlOk.body.includes('LEAK_CHECK_ADMIN'), 'Downloaded workspace export contains org data, redacts hashes, excludes admin logs');
            const dlCross = await request(`/api/settings/privacy/download-export.php?id=${wsExpId}`, 'GET', null, sessions.b_owner.cookies);
            assert(dlCross.status === 403, 'Tenant B blocked from downloading Tenant A export (403)');
        }

        // Deletion request: Non-Owner blocked from workspace deletion, Last Owner blocked from leaving org ownerless, valid workspace request is non-destructive + cancellable
        const delDevWs = await request('/api/settings/privacy/deletion-request.php', 'POST', {
            scope: 'organization_workspace',
            confirmation: 'DELETE',
            current_password: pw,
        }, sessions.a_developer.cookies, sessions.a_developer.csrf);
        assert(delDevWs.status === 403, 'Non-Owner blocked from organization workspace deletion request (403)');

        const delOwnerSelf = await request('/api/settings/privacy/deletion-request.php', 'POST', {
            scope: 'user_account',
            confirmation: 'DELETE',
            current_password: pw,
        }, sessions.a_owner.cookies, sessions.a_owner.csrf);
        assert(delOwnerSelf.status === 400, 'Last Owner blocked from deleting personal account without ownership transfer');

        const delOwnerWs = await request('/api/settings/privacy/deletion-request.php', 'POST', {
            scope: 'organization_workspace',
            confirmation: 'DELETE',
            current_password: pw,
            reason: 'Step 2 non-destructive verification',
        }, sessions.a_owner.cookies, sessions.a_owner.csrf);
        assert(delOwnerWs.status === 201 && delOwnerWs.json?.request?.status === 'pending', 'Owner submits non-destructive workspace deletion request (201 pending)');
        const orgStillActive = runMysql(`SELECT status FROM organizations WHERE id = ${orgA};`);
        assert(orgStillActive === 'active', 'Deletion request is strictly non-destructive (organization remains intact)');

        const delCancel = await request('/api/settings/privacy/cancel-deletion.php', 'POST', {
            request_id: delOwnerWs.json?.request?.id,
        }, sessions.a_owner.cookies, sessions.a_owner.csrf);
        assert(delCancel.status === 200 && delCancel.json?.request?.status === 'cancelled', 'Owner cancels pending deletion request cleanly');

        // ------------------------------------------------------------------
        // 6. MODULE 6: CUSTOMER ACTIVITY LOGS (IMMUTABLE, FILTERED, REDACTED)
        // ------------------------------------------------------------------
        console.log('\n--- 6. Module 6: Customer Activity Logs (Immutability, Scoping, Redaction) ---');
        // Access matrix: Analyst & Developer & Manager & Admin & Owner = 200; Agent & Viewer = 403
        const actOwner = await request('/api/settings/activity/index.php?limit=50', 'GET', null, sessions.a_owner.cookies);
        const actAnalyst = await request('/api/settings/activity/index.php?category=team', 'GET', null, sessions.a_analyst.cookies);
        const actDev = await request('/api/settings/activity/index.php?category=security', 'GET', null, sessions.a_developer.cookies);
        const actAgent = await request('/api/settings/activity/index.php', 'GET', null, sessions.a_agent.cookies);
        const actViewer = await request('/api/settings/activity/index.php', 'GET', null, sessions.a_viewer.cookies);
        assert(actOwner.status === 200 && actAnalyst.status === 200 && actDev.status === 200, 'Owner, Analyst & Developer can view scoped Customer Activity Logs');
        assert(actAgent.status === 403 && actViewer.status === 403, 'Agent & Viewer denied workspace Activity Logs (403)');

        // Excludes Super Admin entries & cross-tenant entries
        const actBody = JSON.stringify(actOwner.json);
        assert(!actBody.includes('admin_internal_secret_audit') && !actBody.includes('LEAK_CHECK_ADMIN'), 'Customer Activity Logs exclude Super Admin entries');
        assert((actOwner.json?.logs || []).every(l => l.organization_id === orgA), 'Every returned activity log strictly belongs to Tenant A');

        // Verify Tenant B does not see Tenant A logs
        const actB = await request('/api/settings/activity/index.php?limit=50', 'GET', null, sessions.b_owner.cookies);
        assert(actB.status === 200 && (actB.json?.logs || []).every(l => l.organization_id === orgB) && !JSON.stringify(actB.json).includes('Alpha Updated Workspace'), 'Tenant B sees zero Tenant A activity logs');

        // Immutability check: POST / PUT / DELETE rejected with 405
        const actPost = await request('/api/settings/activity/index.php', 'POST', { action: 'tamper' }, sessions.a_owner.cookies, sessions.a_owner.csrf);
        const actDel = await request('/api/settings/activity/index.php', 'DELETE', {}, sessions.a_owner.cookies, sessions.a_owner.csrf);
        assert(actPost.status === 405 && actDel.status === 405, 'Customer Activity Logs enforce strict immutability (405 on POST/DELETE)');

        // Check mail.log contains zero plaintext test OTP codes
        const mailLogPath = path.join(__dirname, '../storage/logs/mail.log');
        if (fs.existsSync(mailLogPath)) {
            const recentMailLog = fs.readFileSync(mailLogPath, 'utf8').slice(-4000);
            assert(!recentMailLog.includes('Your Monk IT X Email Change Verification Code:'), 'mail.log never contains OTP in email subject lines');
        }
    } catch (err) {
        console.error('Fatal suite error:', err);
        failed++;
        failures.push(err.message);
    } finally {
        // Full cleanup of test tenants, users, exports, and rate limits
        try {
            runMysql('DELETE FROM rate_limits;');
            if (orgA || orgB) {
                const orgList = [orgA, orgB].filter(Boolean).join(',');
                runMysql(`DELETE FROM audit_logs WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM account_deletion_requests WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM data_export_requests WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM login_history WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM user_sessions WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM user_notification_preferences WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM organization_member_bot_assignments WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM organization_invitations WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM organization_settings WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM organization_subscriptions WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM bots WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM organization_members WHERE organization_id IN (${orgList});`);
                runMysql(`DELETE FROM organizations WHERE id IN (${orgList});`);
            }
            const uids = Object.values(userIds).map(u => u.id).filter(Boolean);
            if (uids.length) {
                const uList = uids.join(',');
                runMysql(`DELETE FROM email_verifications WHERE user_id IN (${uList});`);
                runMysql(`DELETE FROM login_history WHERE user_id IN (${uList});`);
                runMysql(`DELETE FROM users WHERE id IN (${uList});`);
            }
            for (const dir of [
                orgA ? path.join(__dirname, `../storage/exports/${orgA}`) : null,
                orgB ? path.join(__dirname, `../storage/exports/${orgB}`) : null,
                orgA ? path.join(__dirname, `../storage/uploads/orgs/${orgA}`) : null,
                userIds.a_agent ? path.join(__dirname, `../storage/uploads/avatars/${userIds.a_agent.id}`) : null,
            ]) {
                if (dir && fs.existsSync(dir)) {
                    fs.rmSync(dir, { recursive: true, force: true });
                }
            }
        } catch (cleanupErr) {
            console.error('Cleanup warning:', cleanupErr.message);
        }
    }

    console.log('\n======================================================================');
    console.log(`📊 CUSTOMER SETTINGS STEP 2 SUMMARY: ${passed} PASSED, ${failed} FAILED`);
    console.log('======================================================================\n');

    if (failed > 0) {
        console.error('Failures:', failures);
        process.exit(1);
    }
}

run();
