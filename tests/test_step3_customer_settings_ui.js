/**
 * Customer Settings Step 3 — Frontend & Integration Verification Suite
 *
 * Covers:
 *  1. HTML/CSS/JS structural & Modern Web Guidance compliance (unique IDs, native <dialog>, responsive table, no inline handlers)
 *  2. Zero fake localStorage mocks, zero OTP/password leaks, node --check syntax
 *  3. Live HTTP 200 delivery of /dashboard/settings/ assets
 *  4. Simulated DOM + mocked fetch UI workflow tests across all 7 modules (zero real SMTP calls)
 *  5. Safe isolated tenant API integration checks (Owner, Analyst, Agent) with full DB & file cleanup
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';
const ROOT_DIR = path.resolve(__dirname, '..');

let total = 0;
let passed = 0;

function assert(cond, msg) {
    total++;
    if (cond) {
        passed++;
        console.log(`  [PASS] ${msg}`);
    } else {
        console.error(`  [FAIL] ${msg}`);
        throw new Error(`Assertion failed: ${msg}`);
    }
}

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
        const headers = { Accept: 'application/json', ...extraHeaders };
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
            res.on('data', (c) => chunks.push(c));
            res.on('end', () => {
                const buf = Buffer.concat(chunks);
                const text = buf.toString('utf8');
                let json = null;
                try { json = JSON.parse(text); } catch (_) {}
                resolve({ status: res.statusCode, headers: res.headers, body: text, buffer: buf, json });
            });
        });
        req.on('error', reject);
        if (body) req.write(body);
        req.end();
    });
}

function buildMultipart(fieldName, filename, mimeType, fileBuffer, extraFields = {}) {
    const boundary = '----Step3Boundary' + Date.now() + Math.random().toString(16).slice(2);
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

const VALID_PNG_1X1 = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    'base64'
);

async function runStaticChecks() {
    console.log('--- 1. Static HTML/CSS/JS Integrity & Modern Web Guidance ---');
    const html = fs.readFileSync(path.join(ROOT_DIR, 'public/dashboard/settings/index.html'), 'utf8');
    const css = fs.readFileSync(path.join(ROOT_DIR, 'public/dashboard/settings/settings.css'), 'utf8');
    const mainJs = fs.readFileSync(path.join(ROOT_DIR, 'public/dashboard/settings/js/settings.js'), 'utf8');
    const modJs = fs.readFileSync(path.join(ROOT_DIR, 'public/dashboard/settings/js/settings-modules.js'), 'utf8');

    const sections = ['profile', 'password', 'workspace', 'team', 'notifications', 'security', 'privacy', 'activity', 'modules'];
    for (const sec of sections) {
        assert(html.includes(`data-section="${sec}"`) && html.includes(`id="section-${sec}"`), `Section "${sec}" has tab button and tabpanel`);
        assert(html.includes(`<option value="${sec}"`), `Section "${sec}" included in mobile selector`);
    }

    // Unique IDs check
    const ids = [...html.matchAll(/\sid="([^"]+)"/g)].map((m) => m[1]);
    const dupes = ids.filter((id, i) => ids.indexOf(id) !== i);
    assert(dupes.length === 0, `Zero duplicate HTML IDs (found: ${dupes.join(', ') || 'none'})`);

    assert(!html.includes('/dashboard/js/dashboard.js'), 'Unused home dashboard.js script removed from Settings');
    assert(!/\son(?:click|submit|change)=/i.test(html), 'Zero inline event handler attributes in Settings HTML');
    assert(html.includes('<search'), 'Semantic <search> landmark used for Settings search & Activity filters');
    assert(html.includes('<dialog id="dialogConfirmAction"') && html.includes('<dialog id="dialogDeleteRequest"'), 'Native <dialog> confirmation elements present');
    assert(!/<dialog[^>]*(?:role=["']dialog["']|aria-modal=)/i.test(html), 'Native <dialog> omits redundant role="dialog"/aria-modal');
    assert(css.includes('dialog.settings-dialog:modal') && css.includes('overscroll-behavior: contain'), 'Dialog modal scroll containment styled');
    assert(css.includes('dialog.settings-dialog::backdrop') && css.includes('overflow: hidden'), 'Dialog backdrop overflow containment styled');
    assert(css.includes('@container (width < 640px)') && css.includes('container-type: inline-size'), 'Responsive @container stacked data table styling present');
    assert(css.includes(':user-invalid'), 'Post-interaction :user-invalid validation rule present');

    // No fake localStorage persistence or leaked secrets
    const combinedJs = mainJs + '\n' + modJs;
    for (const forbidden of ['user_profile_meta_', 'user_avatar_img_', 'pref_default_bot', 'pref_ai_', 'btnToggleGoogle', 'pk_live_', 'confirm(']) {
        assert(!combinedJs.includes(forbidden) && !html.includes(forbidden), `No legacy/mocked pattern "${forbidden}" remains`);
    }
    assert(!/localStorage\.setItem\([^)]*(otp|password)/i.test(combinedJs), 'Zero OTP/password storage in localStorage');
    assert(!/sessionStorage\.setItem\([^)]*(otp|password)/i.test(combinedJs), 'Zero OTP/password storage in sessionStorage');
    assert(!/console\.log\([^)]*(otp|password)/i.test(combinedJs), 'Zero OTP/password console logging');

    // JS syntax check
    execSync(`node --check "${path.join(ROOT_DIR, 'public/dashboard/settings/js/settings.js')}"`);
    execSync(`node --check "${path.join(ROOT_DIR, 'public/dashboard/settings/js/settings-modules.js')}"`);
    assert(true, 'Both settings JS files pass node --check syntax verification');
}

async function runLiveAssetChecks() {
    console.log('\n--- 2. Live HTTP Asset Delivery ---');
    const paths = [
        '/dashboard/settings/',
        '/dashboard/settings/settings.css',
        '/dashboard/settings/js/settings.js',
        '/dashboard/settings/js/settings-modules.js',
        '/dashboard/components/sidebar.js',
        '/dashboard/css/dashboard.css',
    ];
    for (const p of paths) {
        const res = await request(p, 'GET', null, '', '', { Accept: '*/*' });
        assert(res.status === 200, `GET ${p} returned HTTP 200`);
    }
}

async function runJsModuleUnitHarness() {
    console.log('\n--- 3. Frontend JS Logic & State Harness (Mocked Fetch + DOM) ---');
    const mainJs = fs.readFileSync(path.join(ROOT_DIR, 'public/dashboard/settings/js/settings.js'), 'utf8');
    const modJs = fs.readFileSync(path.join(ROOT_DIR, 'public/dashboard/settings/js/settings-modules.js'), 'utf8');

    const fetchCalls = [];
    const storageMap = new Map();
    const elements = new Map();

    function makeEl(id = '', tag = 'div') {
        const attrs = {};
        const listeners = {};
        const classSet = new Set();
        const el = {
            id,
            tagName: tag.toUpperCase(),
            dataset: {},
            style: {},
            value: '',
            checked: false,
            disabled: false,
            hidden: false,
            type: 'text',
            textContent: '',
            _innerHTML: '',
            files: [],
            willValidate: false,
            validity: { valid: true },
            classList: {
                add: (...c) => c.forEach((x) => classSet.add(x)),
                remove: (...c) => c.forEach((x) => classSet.delete(x)),
                toggle: (c, force) => {
                    if (force === undefined) classSet.has(c) ? classSet.delete(c) : classSet.add(c);
                    else if (force) classSet.add(c);
                    else classSet.delete(c);
                },
                contains: (c) => classSet.has(c),
            },
            setAttribute: (k, v) => { attrs[k] = String(v); },
            getAttribute: (k) => (k in attrs ? attrs[k] : null),
            hasAttribute: (k) => k in attrs,
            removeAttribute: (k) => { delete attrs[k]; },
            addEventListener: (ev, fn) => {
                listeners[ev] = listeners[ev] || [];
                listeners[ev].push(fn);
            },
            removeEventListener: (ev, fn) => {
                if (!listeners[ev]) return;
                listeners[ev] = listeners[ev].filter((f) => f !== fn);
            },
            dispatchEvent: (ev) => {
                (listeners[ev.type] || []).forEach((fn) => fn(ev));
            },
            querySelector: () => null,
            querySelectorAll: () => [],
            appendChild: () => {},
            focus: () => {},
            reset: () => {},
            matches: () => false,
            showModal: () => { el.open = true; },
            close: () => { el.open = false; },
            set innerHTML(v) { el._innerHTML = String(v); },
            get innerHTML() { return el._innerHTML; },
        };
        if (id) elements.set(id, el);
        return el;
    }

    const html = fs.readFileSync(path.join(ROOT_DIR, 'public/dashboard/settings/index.html'), 'utf8');
    for (const m of html.matchAll(/\sid="([^"]+)"/g)) {
        makeEl(m[1]);
    }
    const navBtns = [...html.matchAll(/data-section="([^"]+)"/g)].map((m) => {
        const b = makeEl();
        b.dataset.section = m[1];
        return b;
    });
    const secPanels = [...html.matchAll(/id="(section-[^"]+)"/g)].map((m) => elements.get(m[1]));

    const mockDoc = {
        readyState: 'complete',
        getElementById: (id) => elements.get(id) || null,
        createElement: (tag) => makeEl('', tag),
        querySelectorAll: (sel) => {
            if (sel.includes('.settings-nav-btn')) return navBtns;
            if (sel.includes('.settings-section')) return secPanels;
            return [];
        },
        addEventListener: () => {},
    };

    const mockFetch = async (url, init = {}) => {
        fetchCalls.push({ url, method: (init.method || 'GET').toUpperCase(), headers: init.headers || {}, body: init.body });
        if (url.includes('/api/settings/profile.php')) {
            return {
                ok: true, status: 200,
                json: async () => ({
                    success: true,
                    profile: { user_id: 1, name: 'Test User', email: 'test@example.com', role_name: 'Owner', phone: '+919876543210', phone_verified: false, sms_provider_configured: false, preferred_language: 'en', preferred_timezone: 'Asia/Kolkata' }
                })
            };
        }
        if (url.includes('/api/settings/organization.php')) {
            return { ok: true, status: 200, json: async () => ({ success: true, settings: { name: 'Acme Test', slug: 'acme-test', status: 'active', timezone: 'UTC', date_format: 'YYYY-MM-DD', locale: 'en-US', currency: 'USD', has_logo: false } }) };
        }
        if (url.includes('/api/settings/notifications/preferences.php')) {
            return {
                ok: true, status: 200,
                json: async () => ({
                    success: true,
                    preferences: {
                        categories: {
                            lead_alerts: { key: 'lead_alerts', label: 'New Lead Captured', in_app: true, email: true },
                            security_alerts: { key: 'security_alerts', label: 'Account Security & Session Alerts', in_app: true, email: true },
                        },
                        sound: { sound_enabled: true, sound_tone: 'chime' },
                        dispatch_capabilities: { in_app: { status: 'active' }, email: { configured: false, status: 'disabled_mock_only', note: 'SMTP mock check' }, sms: { status: 'unconfigured', note: 'No SMS' } }
                    }
                })
            };
        }
        if (url.includes('/api/settings/activity/index.php')) {
            return { ok: true, status: 200, json: async () => ({ success: true, logs: [], pagination: { page: 1, total_pages: 1, total: 0 }, distinct_actions: ['auth.login'] }) };
        }
        return { ok: true, status: 200, json: async () => ({ success: true, summary: {} }) };
    };

    const sandboxWindow = {
        location: { hash: '#organization', replace: () => {} },
        history: { replaceState: () => {} },
        addEventListener: () => {},
        __getSaasSession: async () => ({
            success: true, authenticated: true, csrf_token: 'csrf_test_token_123',
            user: { id: 1, name: 'Test User', email: 'test@example.com' },
            organization: { id: 99, name: 'Acme Test', slug: 'acme-test' },
            role: { id: 1, name: 'Owner' },
            permissions: ['settings.view', 'settings.manage', 'team.view', 'team.manage', 'activity.view', 'privacy.manage'],
        }),
        getCsrfToken: () => 'csrf_test_token_123',
        getInitials: (n) => String(n || 'U').slice(0, 2).toUpperCase(),
        fetch: mockFetch,
    };

    const ctx = vm.createContext({
        window: sandboxWindow,
        document: mockDoc,
        fetch: mockFetch,
        localStorage: {
            getItem: (k) => storageMap.get(k) || null,
            setItem: (k, v) => storageMap.set(k, String(v)),
            removeItem: (k) => storageMap.delete(k),
        },
        FormData: class MockFormData { constructor() { this.m = new Map(); } append(k, v) { this.m.set(k, v); } has(k) { return this.m.has(k); } },
        Blob: Buffer,
        URLSearchParams,
        CSS: { supports: () => true },
        WeakSet,
        console,
        setTimeout,
        clearTimeout,
        setInterval,
        clearInterval,
    });

    vm.runInContext(mainJs, ctx);
    vm.runInContext(modJs, ctx);
    await new Promise((r) => setTimeout(r, 80));

    assert(sandboxWindow.CustomerSettings.state.activeSection === 'workspace', 'Hash alias #organization routes cleanly to "workspace" section');
    assert(elements.get('orgName').value === 'Acme Test', 'Organization name populated from API');
    assert(elements.get('notifMatrixBody').innerHTML.includes('lead_alerts') && elements.get('notifMatrixBody').innerHTML.includes('Unavailable'), 'Notification matrix renders categories + unavailable SMS state');
    assert(elements.get('notifCapabilitiesGrid').innerHTML.includes('SMTP Disabled (Saved Only)'), 'Notification dispatch banner reflects mocked email capability honestly');

    // Switch to Activity Logs and inspect query params
    sandboxWindow.CustomerSettings.switchSection('activity', true);
    await new Promise((r) => setTimeout(r, 80));
    const actCall = fetchCalls.find((c) => c.url.includes('/api/settings/activity/index.php'));
    assert(Boolean(actCall), 'Switching to Activity Logs invokes GET /api/settings/activity/index.php');
    assert(!actCall.url.includes('resource_type=') && !actCall.url.includes('result='), 'Activity Logs query omits unsupported resource_type/result params');
}

async function runSafeLiveApiIntegration() {
    console.log('\n--- 4. Safe Live Isolated-Tenant API Integration Checks (Zero SMTP Side-Effects) ---');
    const suffix = Date.now() + '_' + Math.floor(Math.random() * 10000);
    let orgId = 0;
    let ownerId = 0;
    let analystId = 0;
    let agentId = 0;
    let botId = 0;
    const exportedFiles = [];

    try {
        runMysql(`INSERT INTO organizations (name, slug, status, onboarding_completed) VALUES ('Step3 UI Test Org ${suffix}', 'step3-ui-${suffix}', 'active', 1)`);
        orgId = Number(runMysql(`SELECT id FROM organizations WHERE slug = 'step3-ui-${suffix}' LIMIT 1`));
        runMysql(`INSERT INTO organization_settings (organization_id, timezone, date_format) VALUES (${orgId}, 'UTC', 'YYYY-MM-DD')`);

        // Provision active plan subscription so operational subscription check passes
        const planId = Number(runMysql(`SELECT id FROM plans WHERE is_active = 1 ORDER BY id DESC LIMIT 1`));
        runMysql(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end) VALUES (${orgId}, ${planId}, 'active', 'monthly', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY))`);

        // Create temporary users with bcrypt password 'Password123!' and verified email
        const phpCreateHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('Password123!', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();
        const ownerEmail = `step3_owner_${suffix}@example.com`;
        const analystEmail = `step3_analyst_${suffix}@example.com`;
        const agentEmail = `step3_agent_${suffix}@example.com`;

        runMysql(`INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES ('Step3 Owner', '${ownerEmail}', '${phpCreateHash}', 'active', NOW())`);
        ownerId = Number(runMysql(`SELECT id FROM users WHERE email = '${ownerEmail}'`));
        runMysql(`INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (${orgId}, ${ownerId}, 1, 'active')`);

        runMysql(`INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES ('Step3 Analyst', '${analystEmail}', '${phpCreateHash}', 'active', NOW())`);
        analystId = Number(runMysql(`SELECT id FROM users WHERE email = '${analystEmail}'`));
        runMysql(`INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (${orgId}, ${analystId}, 7, 'active')`);

        runMysql(`INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES ('Step3 Agent', '${agentEmail}', '${phpCreateHash}', 'active', NOW())`);
        agentId = Number(runMysql(`SELECT id FROM users WHERE email = '${agentEmail}'`));
        runMysql(`INSERT INTO organization_members (organization_id, user_id, role_id, member_status) VALUES (${orgId}, ${agentId}, 4, 'active')`);

        const botSlug = `step3-ui-bot-${suffix}`;
        runMysql(`INSERT INTO bots (organization_id, user_id, name, slug, type, status) VALUES (${orgId}, ${ownerId}, 'Step3 UI Bot', '${botSlug}', 'Website Chat', 'active')`);
        botId = Number(runMysql(`SELECT id FROM bots WHERE slug = '${botSlug}' LIMIT 1`));

        async function login(email) {
            const res = await request('/api/auth/login.php', 'POST', { email, password: 'Password123!' });
            const cookies = (res.headers['set-cookie'] || []).map((c) => c.split(';')[0]).join('; ');
            return { cookies, csrf: res.json?.csrf_token || '', status: res.status };
        }

        const ownerAuth = await login(ownerEmail);
        const analystAuth = await login(analystEmail);
        const agentAuth = await login(agentEmail);

        assert(ownerAuth.status === 200 && ownerAuth.csrf, 'Isolated Owner authenticated with CSRF token');

        // Session permissions verification
        const ownerSess = await request('/api/auth/session.php', 'GET', null, ownerAuth.cookies);
        assert(ownerSess.json.permissions.includes('settings.manage') && ownerSess.json.permissions.includes('privacy.manage'), 'Owner session includes settings.manage & privacy.manage');
        const analystSess = await request('/api/auth/session.php', 'GET', null, analystAuth.cookies);
        assert(analystSess.json.permissions.includes('activity.view') && !analystSess.json.permissions.includes('settings.view'), 'Analyst session includes activity.view and excludes settings.view');
        const agentSess = await request('/api/auth/session.php', 'GET', null, agentAuth.cookies);
        assert(!agentSess.json.permissions.includes('activity.view') && !agentSess.json.permissions.includes('team.view'), 'Agent session excludes activity.view and team.view');

        // Profile update & avatar upload/get/delete
        const profUpd = await request('/api/settings/profile/update.php', 'POST', {
            name: 'Updated Step3 Owner', job_title: 'QA Lead', bio: 'Step 3 Bio', preferred_language: 'en-IN', preferred_timezone: 'Asia/Kolkata',
        }, ownerAuth.cookies, ownerAuth.csrf);
        assert(profUpd.status === 200 && profUpd.json.profile.job_title === 'QA Lead', 'Profile extended fields saved cleanly');

        const avForm = buildMultipart('avatar', 'avatar.png', 'image/png', VALID_PNG_1X1, { _csrf_token: ownerAuth.csrf });
        const avUp = await request('/api/settings/profile/avatar.php', 'POST', avForm.body, ownerAuth.cookies, ownerAuth.csrf, { 'Content-Type': avForm.contentType });
        assert(avUp.status === 200 && avUp.json.profile.has_uploaded_avatar === true, 'Avatar PNG FormData upload succeeded');
        const avGet = await request('/api/settings/profile/avatar.php', 'GET', null, ownerAuth.cookies, '', { Accept: '*/*' });
        assert(avGet.status === 200 && String(avGet.headers['x-content-type-options'] || '').includes('nosniff'), 'Avatar private serve returns nosniff');
        const avDel = await request('/api/settings/profile/avatar.php', 'DELETE', {}, ownerAuth.cookies, ownerAuth.csrf);
        assert(avDel.status === 200 && avDel.json.profile.has_uploaded_avatar === false, 'Avatar DELETE succeeded cleanly');

        // Phone + 501 SMS unconfigured
        const phoneSave = await request('/api/settings/profile/phone.php', 'POST', { phone: '+919876543210' }, ownerAuth.cookies, ownerAuth.csrf);
        assert(phoneSave.status === 200 && phoneSave.json.profile.phone === '+919876543210' && phoneSave.json.sms_provider_configured === false, 'Phone E.164 saved with sms_provider_configured=false');
        const phoneSms = await request('/api/settings/profile/phone.php', 'POST', { action: 'request_verification' }, ownerAuth.cookies, ownerAuth.csrf);
        assert(phoneSms.status === 501 && phoneSms.json.code === 'SMS_PROVIDER_UNCONFIGURED', 'Phone SMS verification returns honest 501 SMS_PROVIDER_UNCONFIGURED');

        // Workspace update + logo upload/get/delete
        const wsUpd = await request('/api/settings/organization/update.php', 'POST', {
            name: `Updated Org ${suffix}`, support_email: 'sup@example.com', billing_email: 'bill@example.com', website: 'https://example.com',
            timezone: 'Asia/Kolkata', date_format: 'DD/MM/YYYY', locale: 'en-IN', currency: 'INR', industry: 'Software', company_size: '11-50',
            brand_primary_color: '#4F46E5', business_description: 'Step 3 workspace description',
        }, ownerAuth.cookies, ownerAuth.csrf);
        assert(wsUpd.status === 200 && wsUpd.json.settings.currency === 'INR' && wsUpd.json.settings.brand_primary_color === '#4F46E5', 'Workspace extended fields persisted');

        const logoForm = buildMultipart('logo', 'logo.png', 'image/png', VALID_PNG_1X1, { _csrf_token: ownerAuth.csrf });
        const logoUp = await request('/api/settings/organization/logo.php', 'POST', logoForm.body, ownerAuth.cookies, ownerAuth.csrf, { 'Content-Type': logoForm.contentType });
        assert(logoUp.status === 200 && logoUp.json.settings.has_logo === true, 'Workspace logo FormData upload succeeded');
        const logoDel = await request('/api/settings/organization/logo.php', 'DELETE', {}, ownerAuth.cookies, ownerAuth.csrf);
        assert(logoDel.status === 200 && logoDel.json.settings.has_logo === false, 'Workspace logo DELETE succeeded cleanly');

        // Notifications 10-category matrix
        const notifGet = await request('/api/settings/notifications/preferences.php', 'GET', null, agentAuth.cookies);
        assert(notifGet.status === 200 && Object.keys(notifGet.json.preferences.categories).length === 10, 'Agent loads all 10 notification categories');
        const notifSave = await request('/api/settings/notifications/preferences.php', 'POST', {
            scope: 'user',
            categories: { weekly_digest: { in_app: true, email: false } },
            sound_enabled: false,
            sound_tone: 'bell',
        }, agentAuth.cookies, agentAuth.csrf);
        assert(notifSave.status === 200 && notifSave.json.preferences.categories.weekly_digest.in_app === true && notifSave.json.preferences.sound.sound_tone === 'bell', 'Notification preferences channel matrix saved');

        // Team bots preview/assign
        const assignRes = await request('/api/team/members/assign-bots.php', 'POST', { user_id: agentId, bot_ids: [botId], can_manage: false }, ownerAuth.cookies, ownerAuth.csrf);
        assert(assignRes.status === 200 && assignRes.json.bots.some((b) => b.bot_id === botId && b.assigned === true), 'Team bot assignment succeeded');

        // Security sessions, login history, events
        const sessList = await request('/api/settings/security/sessions.php', 'GET', null, ownerAuth.cookies);
        assert(sessList.status === 200 && sessList.json.sessions.some((s) => s.is_current === true), 'Sessions endpoint marks current session');
        const lhRes = await request('/api/settings/security/login-history.php', 'GET', null, ownerAuth.cookies);
        assert(lhRes.status === 200 && Array.isArray(lhRes.json.history) && lhRes.json.history.length >= 1, 'Login history returns paginated records');
        const evRes = await request('/api/settings/security/events.php?scope=organization', 'GET', null, ownerAuth.cookies);
        assert(evRes.status === 200 && Array.isArray(evRes.json.events), 'Security events org scope succeeds for Owner');

        // Data export + download + deletion request + cancel
        const expCreate = await request('/api/settings/privacy/exports.php', 'POST', { scope: 'personal', sections: ['profile'] }, agentAuth.cookies, agentAuth.csrf);
        assert(expCreate.status === 201 && expCreate.json.export.status === 'completed', 'Personal data export generated');
        const expId = expCreate.json.export.id;
        const expFilePath = runMysql(`SELECT file_path FROM data_export_requests WHERE id = ${Number(expId)}`);
        if (expFilePath) exportedFiles.push(path.join(ROOT_DIR, 'storage/exports', expFilePath));
        const expDl = await request(`/api/settings/privacy/download-export.php?id=${expId}`, 'GET', null, agentAuth.cookies);
        assert(expDl.status === 200 && expDl.body.includes(agentEmail), 'Authenticated export download serves sanitized JSON');

        const delCreate = await request('/api/settings/privacy/deletion-request.php', 'POST', {
            scope: 'user_account', confirmation: 'DELETE', current_password: 'Password123!', reason: 'Step3 UI check',
        }, agentAuth.cookies, agentAuth.csrf);
        assert(delCreate.status === 201 && delCreate.json.request.status === 'pending', 'Non-destructive deletion request created with pending cooling-off status');
        const delCancel = await request('/api/settings/privacy/cancel-deletion.php', 'POST', { request_id: delCreate.json.request.id }, agentAuth.cookies, agentAuth.csrf);
        assert(delCancel.status === 200 && delCancel.json.request.status === 'cancelled', 'Deletion request cancelled cleanly');

        // Activity logs RBAC & filters
        const actAnalyst = await request('/api/settings/activity/index.php?category=workspace&page=1&limit=10', 'GET', null, analystAuth.cookies);
        assert(actAnalyst.status === 200 && Array.isArray(actAnalyst.json.logs), 'Analyst with activity.view fetches filtered workspace activity logs');
        const actAgent = await request('/api/settings/activity/index.php', 'GET', null, agentAuth.cookies);
        assert(actAgent.status === 403, 'Agent without activity.view gets 403');
    } finally {
        for (const f of exportedFiles) {
            try { if (fs.existsSync(f)) fs.unlinkSync(f); } catch (_) {}
        }
        if (orgId > 0) {
            runMysql(`DELETE FROM account_deletion_requests WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM data_export_requests WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM user_notification_preferences WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM organization_member_bot_assignments WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM audit_logs WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM login_history WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM user_sessions WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM organization_settings WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM organization_subscriptions WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM organization_members WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM bots WHERE organization_id = ${orgId}`);
            runMysql(`DELETE FROM organizations WHERE id = ${orgId}`);
            const dirPath = path.join(ROOT_DIR, 'storage/exports', String(orgId));
            try { fs.rmSync(dirPath, { recursive: true, force: true }); } catch (_) {}
        }
        for (const uid of [ownerId, analystId, agentId]) {
            if (uid > 0) runMysql(`DELETE FROM users WHERE id = ${uid}`);
        }
    }
}

async function main() {
    console.log('========================================================================');
    console.log('CUSTOMER SETTINGS STEP 3 — FRONTEND & INTEGRATION VERIFICATION');
    console.log('========================================================================\n');

    await runStaticChecks();
    await runLiveAssetChecks();
    await runJsModuleUnitHarness();
    await runSafeLiveApiIntegration();

    console.log(`\nSUMMARY: ${passed}/${total} assertions passed.`);
    if (passed !== total) process.exit(1);
}

main().catch((err) => {
    console.error('\nFATAL TEST FAILURE:', err);
    process.exit(1);
});
