/**
 * Step 5 Verification Suite — Super Admin Knowledge Module Removal (UI Only)
 *
 * Covers:
 *  1. Static & codebase checks (sidebar removal, obsolete HTML/JS removal, zero migrations added)
 *  2. Direct route access & Super Admin authorization (302 for unauth/customer, 404 safe state for admin)
 *  3. Real headless Microsoft Edge CDP verification (desktop & mobile nav, active highlight, 404 route, 0 JS errors, screenshots)
 *  4. Full customer Knowledge Base runtime regression (listing, manual text, file upload, crawl, retry, Qdrant, SSE RAG, citations, delete, tenant isolation, plan quota)
 *  5. Pre/post DB & Qdrant baseline data integrity checks
 */

const fs = require('fs');
const path = require('path');
const http = require('http');
const os = require('os');
const { execSync, spawn } = require('child_process');

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8080';
const QDRANT_URL = process.env.QDRANT_URL || 'http://127.0.0.1:6333';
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
    for (let attempt = 1; attempt <= 5; attempt++) {
        try {
            return execSync(cmd, { encoding: 'utf8', timeout: 15000, stdio: ['ignore', 'pipe', 'pipe'] }).trim();
        } catch (err) {
            if (attempt === 5) throw err;
            try { Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 800); } catch (_) {}
        }
    }
}

function requestRaw(method, pathUrl, body = null, headers = {}, customBaseUrl = BASE_URL) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, customBaseUrl);
        const reqHeaders = { ...headers };
        let payload = null;
        if (body !== null && body !== undefined) {
            if (Buffer.isBuffer(body)) {
                payload = body;
            } else if (typeof body === 'string') {
                payload = Buffer.from(body, 'utf8');
                if (!reqHeaders['Content-Type']) reqHeaders['Content-Type'] = 'application/json';
            } else {
                payload = Buffer.from(JSON.stringify(body), 'utf8');
                if (!reqHeaders['Content-Type']) reqHeaders['Content-Type'] = 'application/json';
            }
            reqHeaders['Content-Length'] = payload.length;
        }
        let finished = false;
        const req = http.request(url, { method, headers: reqHeaders, timeout: 60000 }, (res) => {
            const chunks = [];
            function finish() {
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
            }
            res.on('data', c => {
                chunks.push(c);
                if (pathUrl.includes('chat-stream') && c.toString().includes('"type":"done"')) {
                    setTimeout(() => { finish(); try { req.destroy(); } catch (_) {} }, 50);
                }
            });
            res.on('close', finish);
            res.on('end', finish);
        });
        req.on('timeout', () => { req.destroy(new Error('Request timeout on ' + pathUrl)); });
        req.on('error', (err) => {
            if (finished) return;
            reject(err);
        });
        if (payload) req.write(payload);
        req.end();
    });
}

function buildMultipart(fields, files) {
    const boundary = '----Step5Boundary' + Date.now() + Math.floor(Math.random() * 10000);
    const parts = [];
    for (const [k, v] of Object.entries(fields || {})) {
        parts.push(Buffer.from(`--${boundary}\r\nContent-Disposition: form-data; name="${k}"\r\n\r\n${v}\r\n`));
    }
    for (const f of (files || [])) {
        parts.push(Buffer.from(`--${boundary}\r\nContent-Disposition: form-data; name="${f.field}"; filename="${f.filename}"\r\nContent-Type: ${f.contentType || 'application/octet-stream'}\r\n\r\n`));
        parts.push(Buffer.isBuffer(f.content) ? f.content : Buffer.from(f.content, 'utf8'));
        parts.push(Buffer.from('\r\n'));
    }
    parts.push(Buffer.from(`--${boundary}--\r\n`));
    return { boundary, buffer: Buffer.concat(parts) };
}

function extractCookie(cookies, name) {
    for (const c of (cookies || [])) {
        const kv = c.split(';')[0].trim();
        const eq = kv.indexOf('=');
        if (eq > 0 && kv.slice(0, eq).trim() === name) {
            return kv.slice(eq + 1);
        }
    }
    return '';
}

async function createCustomer(prefix, planId = 2) {
    const ts = `${Date.now()}_${Math.floor(Math.random() * 100000)}`;
    const email = `step5_${prefix}_${ts}@example.com`;
    const password = 'Password123!';
    const orgName = `Step5 Org ${prefix} ${ts}`;
    const orgSlug = `step5-org-${prefix}-${ts}`;
    const hash = '$2y$10$bwLJAUvrqVCZv4WAE.eEo.Tbm8zYvAgxAdtccHDVBm/EDQlhCKCC2';

    queryDb(`INSERT INTO organizations (name, slug, status, trial_used, onboarding_completed, created_at, updated_at) VALUES ('${orgName}', '${orgSlug}', 'active', 0, 1, NOW(), NOW());`);
    const orgId = parseInt(queryDb(`SELECT id FROM organizations WHERE slug = '${orgSlug}' LIMIT 1;`), 10);

    queryDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('Step5 ${prefix}', '${email}', '${hash}', 'active', NOW(), NOW(), NOW());`);
    const userId = parseInt(queryDb(`SELECT id FROM users WHERE email = '${email}' LIMIT 1;`), 10);

    queryDb(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${orgId}, ${userId}, 1, NOW(), NOW());`);
    queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at) VALUES (${orgId}, ${planId}, 'active', 'monthly', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), 0, NOW(), NOW());`);

    const loginRes = await requestRaw('POST', '/api/auth/login.php', { email, password });
    const sid = extractCookie(loginRes.cookies, 'monkitx_saas_session') || extractCookie(loginRes.cookies, 'PHPSESSID');
    const cookie = `monkitx_saas_session=${sid}; PHPSESSID=${sid}`;
    const sessRes = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: cookie });
    return { orgId, userId, email, password, cookie, csrfToken: sessRes.body?.csrf_token || '' };
}

async function getQdrantCollectionPoints() {
    try {
        const res = await requestRaw('GET', '/collections/chatbot_knowledge', null, {}, QDRANT_URL);
        if (res.status === 200 && res.body && res.body.result) {
            return Number(res.body.result.points_count ?? 0);
        }
    } catch (_) {}
    return -1;
}

async function deleteQdrantPointsForBot(botId) {
    try {
        await requestRaw('POST', '/collections/chatbot_knowledge/points/delete?wait=true', {
            filter: { must: [{ key: 'bot_id', match: { value: botId } }] }
        }, {}, QDRANT_URL);
    } catch (_) {}
}

function findEdgeBinary() {
    const candidates = [
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe'
    ];
    for (const c of candidates) {
        if (fs.existsSync(c)) return c;
    }
    return null;
}

async function runBrowserSuperAdminChecks(custEmail, custPassword) {
    const browserBin = findEdgeBinary();
    if (!browserBin) {
        throw new Error('No Chromium/Edge browser binary found on host for Step 5 UI browser verification');
    }

    const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'step5-edge-'));
    const port = 9325 + Math.floor(Math.random() * 200);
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
        assert(Boolean(pageTarget && pageTarget.webSocketDebuggerUrl), 'Connected to headless Edge CDP page target');

        ws = new WebSocket(pageTarget.webSocketDebuggerUrl);
        await new Promise((resolve, reject) => {
            ws.addEventListener('open', resolve);
            ws.addEventListener('error', reject);
        });

        let msgId = 0;
        const pending = new Map();
        const exceptions = [];
        ws.addEventListener('message', (ev) => {
            const msg = JSON.parse(ev.data);
            if (msg.id && pending.has(msg.id)) {
                const { resolve, reject } = pending.get(msg.id);
                pending.delete(msg.id);
                if (msg.error) reject(new Error(msg.error.message));
                else resolve(msg.result);
            } else if (msg.method === 'Runtime.exceptionThrown') {
                exceptions.push(msg.params?.exceptionDetails?.text || 'Runtime exception');
            }
        });

        const send = (method, params = {}) => {
            const id = ++msgId;
            return new Promise((resolve, reject) => {
                const t = setTimeout(() => { pending.delete(id); reject(new Error('CDP timeout ' + method)); }, 30000);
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
            const dbg = await evalJs(`(() => ({ href: location.href, readyState: document.readyState, title: document.title }))()`).catch(() => ({}));
            throw new Error(`Browser waitFor timeout: ${expr} | state=${JSON.stringify(dbg)}`);
        };
        const saveShot = async (filename) => {
            try {
                if (fs.existsSync(ARTIFACT_DIR)) {
                    const shot = await send('Page.captureScreenshot', { format: 'png' });
                    if (shot && shot.data) {
                        fs.writeFileSync(path.join(ARTIFACT_DIR, filename), Buffer.from(shot.data, 'base64'));
                    }
                }
            } catch (_) {}
        };

        await send('Page.enable');
        await send('Runtime.enable');
        await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });
        await new Promise(r => setTimeout(r, 250));

        // 1. Login at /admin/login/
        await send('Page.navigate', { url: `${BASE_URL}/admin/login/` });
        const navReady = await waitFor(`location.href !== 'about:blank' && document.readyState !== 'loading'`, 6000).catch(() => false);
        if (!navReady) {
            await send('Page.navigate', { url: `${BASE_URL}/admin/login/` });
        }
        await waitFor(`document.readyState !== 'loading' && document.querySelector('#adminEmail') !== null && document.querySelector('#adminLoginForm') !== null`);
        await evalJs(`(() => {
            document.querySelector('#adminEmail').value = 'taruun93@gmail.com';
            document.querySelector('#adminPassword').value = 'Password123!';
            document.querySelector('#adminLoginForm').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        })()`);

        // 2. Verify Super Admin Overview at Desktop 1440x900
        await waitFor(`window.location.pathname === '/admin/' && document.querySelectorAll('#adminSidebar .admin-nav-item').length >= 12`, 20000);
        await waitFor(`document.querySelector('#statTotalTenants')?.textContent?.trim() !== '—'`, 15000);

        const overviewDom = await evalJs(`(() => {
            const links = Array.from(document.querySelectorAll('#adminSidebar .admin-nav-item')).map(a => ({
                text: (a.textContent || '').trim(),
                href: a.getAttribute('href') || '',
                active: a.classList.contains('active')
            }));
            const kpis = Array.from(document.querySelectorAll('.admin-kpi-card .kpi-card-title')).map(el => el.textContent.trim());
            const rects = Array.from(document.querySelectorAll('#adminSidebar .admin-nav-item')).map(a => a.getBoundingClientRect().height);
            return { links, kpis, minHeight: Math.min(...rects), bodyText: document.body.innerText };
        })()`);

        assert(
            !overviewDom.links.some(l => l.href.toLowerCase().includes('knowledge') || l.text.toLowerCase().includes('knowledge')),
            'Desktop Super Admin sidebar contains zero Knowledge Base links/entries'
        );
        const expectedAdminLinks = [
            '/admin/', '/admin/tenants/', '/admin/users/', '/admin/agents/',
            '/admin/usage/', '/admin/billing/', '/admin/conversations/',
            '/admin/integrations/', '/admin/support/', '/admin/team/',
            '/admin/settings/', '/admin/audit/'
        ];
        assert(
            expectedAdminLinks.every(u => overviewDom.links.some(l => l.href === u)),
            `All 12 remaining Super Admin navigation links are preserved (${overviewDom.links.length} total nav links incl external)`
        );
        assert(
            overviewDom.links.find(l => l.href === '/admin/')?.active === true,
            'Overview nav item correctly retains active highlight'
        );
        assert(overviewDom.minHeight > 0, 'All Super Admin sidebar items render visibly without broken layout');
        assert(
            overviewDom.kpis.length === 8 && !overviewDom.kpis.some(k => k.toLowerCase().includes('knowledge')),
            `Super Admin dashboard retains all 8 KPI cards with zero Knowledge shortcuts (${overviewDom.kpis.join(', ')})`
        );
        await saveShot('step5_admin_overview_desktop.png');

        // 3. Check Billing module navigation & active menu highlight
        await send('Page.navigate', { url: `${BASE_URL}/admin/billing/` });
        await waitFor(`document.readyState === 'complete' && document.querySelectorAll('#adminSidebar .admin-nav-item').length >= 12`);
        const billingActive = await evalJs(`(() => {
            const links = Array.from(document.querySelectorAll('#adminSidebar .admin-nav-item')).map(a => ({
                href: a.getAttribute('href'),
                active: a.classList.contains('active'),
                text: (a.textContent || '').trim()
            }));
            return {
                hasKnow: links.some(l => l.href.includes('knowledge') || l.text.toLowerCase().includes('knowledge')),
                billingActive: links.find(l => l.href === '/admin/billing/')?.active === true
            };
        })()`);
        assert(!billingActive.hasKnow && billingActive.billingActive, 'Super Admin Billing module preserves active nav state without Knowledge entry');

        // 4. Check Mobile viewport (390x844) & sidebar drawer toggle
        await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });
        await waitFor(`document.querySelector('#adminSidebarToggle') !== null`);
        await evalJs(`document.querySelector('#adminSidebarToggle').click()`);
        await waitFor(`document.querySelector('#adminSidebar').classList.contains('open')`);
        const mobileState = await evalJs(`(() => {
            const items = Array.from(document.querySelectorAll('#adminSidebar .admin-nav-item')).map(a => a.textContent.trim());
            return {
                open: document.querySelector('#adminSidebar').classList.contains('open'),
                count: items.length,
                hasKnow: items.some(t => t.toLowerCase().includes('knowledge'))
            };
        })()`);
        assert(mobileState.open && !mobileState.hasKnow && mobileState.count >= 12, `Mobile Super Admin navigation drawer works cleanly without Knowledge entry (${mobileState.count} items)`);
        await saveShot('step5_admin_mobile_sidebar.png');

        // Restore desktop viewport & test direct obsolete URL in browser
        await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });
        await send('Page.navigate', { url: `${BASE_URL}/admin/knowledge.html` });
        await waitFor(`document.readyState === 'complete' && document.querySelector('#adminSidebar .admin-nav-item') !== null`);
        const direct404Dom = await evalJs(`({
            title: document.title,
            h1: (document.querySelector('h1')?.textContent || '').trim(),
            hasUploadForm: document.querySelector('#uploadForm') !== null,
            hasKnowNav: Array.from(document.querySelectorAll('#adminSidebar .admin-nav-item')).some(a => (a.getAttribute('href') || '').includes('knowledge')),
            returnHref: document.querySelector('a[href="/admin/"]')?.getAttribute('href') || ''
        })`);
        assert(
            direct404Dom.h1.includes('Module Unavailable') && !direct404Dom.hasUploadForm && !direct404Dom.hasKnowNav && direct404Dom.returnHref === '/admin/',
            `Direct browser navigation to /admin/knowledge.html displays safe 404 Unavailable state cleanly: ${JSON.stringify(direct404Dom)}`
        );
        await saveShot('step5_admin_knowledge_404.png');

        // 5. Verify customer session navigating to /dashboard/knowledge/ works normally without redirect!
        await send('Page.navigate', { url: `${BASE_URL}/login/` });
        await waitFor(`document.readyState === 'complete' && document.querySelector('#email') !== null`);
        await evalJs(`(() => {
            document.querySelector('#email').value = ${JSON.stringify(custEmail)};
            document.querySelector('#password').value = ${JSON.stringify(custPassword)};
            document.querySelector('#loginForm').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        })()`);
        await waitFor(`window.location.pathname === '/' || window.location.pathname.includes('/dashboard')`, 15000);
        await send('Page.navigate', { url: `${BASE_URL}/dashboard/knowledge/` });
        await waitFor(`document.readyState === 'complete' && window.location.pathname.includes('/dashboard/knowledge')`, 15000);
        const custKnowTitle = await evalJs(`document.title`);
        assert(custKnowTitle.toLowerCase().includes('knowledge'), `Customer /dashboard/knowledge/ renders normally without redirect (title="${custKnowTitle}")`);

        assert(exceptions.length === 0, `Zero uncaught JS exceptions across Edge Super Admin & Customer verification (count=${exceptions.length})`);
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
    console.log('STEP 5 — SUPER ADMIN KNOWLEDGE MODULE REMOVAL (UI ONLY) TEST SUITE');
    console.log('========================================================================\n');

    const createdOrgIds = [];
    const createdBotIds = [];
    const baselineDocsCount = parseInt(queryDb('SELECT COUNT(*) FROM documents;'), 10);
    const baselineBotsCount = parseInt(queryDb('SELECT COUNT(*) FROM bots;'), 10);
    const baselineMigCount = parseInt(queryDb('SELECT COUNT(*) FROM schema_migrations;'), 10);
    const baselineQdrantCount = await getQdrantCollectionPoints();

    let custA = null;
    let custB = null;

    try {
        // SECTION 1: Static Filesystem & Migration Checks
        console.log('--- Section 1: Codebase, Navigation & Migration Integrity ---');
        const adminShell = fs.readFileSync(path.join(__dirname, '../public/admin/components/admin-shell.js'), 'utf8');
        assert(!adminShell.includes("id: 'knowledge'") && !adminShell.includes('/admin/knowledge.html'), 'admin-shell.js navItems no longer contains knowledge entry');
        assert(!fs.existsSync(path.join(__dirname, '../public/admin/knowledge.html')), 'Obsolete public/admin/knowledge.html removed');
        assert(!fs.existsSync(path.join(__dirname, '../public/admin/js/knowledge.js')), 'Obsolete public/admin/js/knowledge.js removed');

        const migFiles = fs.readdirSync(path.join(__dirname, '../database/migrations')).filter(f => /^\d{3}_/.test(f)).sort();
        assert(migFiles[migFiles.length - 1] === '034_step4_payment_hardening.sql', `Zero database migrations added in Step 5 (latest: ${migFiles[migFiles.length - 1]})`);

        // Verify untouched customer KB services exist cleanly
        for (const rel of ['app/Services/DocumentIngestionService.php', 'app/Services/WebScraperService.php', 'app/Services/QdrantService.php', 'public/api/knowledge/upload.php', 'public/api/knowledge/crawl.php', 'public/api/knowledge/delete.php', 'public/api/knowledge/retry.php']) {
            assert(fs.existsSync(path.join(__dirname, '..', rel)), `Customer KB core file preserved intact: ${rel}`);
        }

        // SECTION 2: Direct Routes & Authorization Guards
        console.log('\n--- Section 2: Direct Route Access & Authorization Guards ---');
        custA = await createCustomer('custA', 2); // Starter plan
        custB = await createCustomer('custB', 2);
        createdOrgIds.push(custA.orgId, custB.orgId);

        const adminLoginRes = await requestRaw('POST', '/api/admin/auth/login.php', {
            email: 'taruun93@gmail.com',
            password: 'Password123!'
        });
        assert(adminLoginRes.status === 200 && adminLoginRes.body?.is_super_admin === true, 'Super Admin authentication still works cleanly');
        const adminSid = extractCookie(adminLoginRes.cookies, 'monkitx_admin_session') || extractCookie(adminLoginRes.cookies, 'PHPSESSID');
        const adminCookie = `monkitx_admin_session=${adminSid}; PHPSESSID=${adminSid}`;

        for (const p of ['/admin/knowledge.html', '/admin/knowledge/', '/admin/knowledge']) {
            const unauth = await requestRaw('GET', p);
            assert(unauth.status === 302 && (unauth.headers.location || '').includes('/admin/login'), `Unauthenticated GET ${p} safely redirects to /admin/login/ (HTTP ${unauth.status})`);

            const nonAdmin = await requestRaw('GET', p, null, { Cookie: custA.cookie });
            assert(nonAdmin.status === 302 && (nonAdmin.headers.location || '').includes('/admin/login') && !nonAdmin.rawText.includes('Upload Document'), `Non-admin customer GET ${p} rejected/redirected without exposing admin UI`);

            const adminDirect = await requestRaw('GET', p, null, { Cookie: adminCookie });
            assert(adminDirect.status === 404 && adminDirect.rawText.includes('Module Unavailable') && !adminDirect.rawText.includes('id="uploadForm"'), `Authenticated Super Admin GET ${p} returns safe 404 unavailable page`);
        }

        const deadJs = await requestRaw('GET', '/admin/js/knowledge.js', null, { Cookie: adminCookie });
        assert(deadJs.status === 404, 'Obsolete /admin/js/knowledge.js returns HTTP 404');

        const nonAdminApi = await requestRaw('GET', '/api/admin/overview.php', null, { Cookie: custA.cookie });
        assert(nonAdminApi.status === 401, 'Non-admin session still rejected from Super Admin APIs (HTTP 401)');

        for (const modPath of ['/admin/', '/admin/billing/', '/admin/agents/', '/admin/tenants/', '/admin/settings/']) {
            const r = await requestRaw('GET', modPath, null, { Cookie: adminCookie });
            assert(r.status === 200, `Other Super Admin module ${modPath} remains accessible (HTTP 200)`);
        }

        const custKnowPage = await requestRaw('GET', '/dashboard/knowledge/', null, { Cookie: custA.cookie });
        assert(custKnowPage.status === 200 && custKnowPage.rawText.includes('Knowledge Base'), 'Customer /dashboard/knowledge/ remains accessible with HTTP 200');

        // SECTION 3: Real Browser Super Admin UI Checks
        console.log('\n--- Section 3: Headless Edge Super Admin UI & Navigation Verification ---');
        await runBrowserSuperAdminChecks(custA.email, custA.password);

        // SECTION 4: Full Customer Knowledge Base Functional & Security Regression
        console.log('\n--- Section 4: Customer Knowledge Base Regression (Qdrant + RAG + Tenant Isolation) ---');
        const createBotRes = await requestRaw('POST', '/api/agents/', {
            name: 'Step5 Regression Bot',
            system_prompt: 'Answer strictly from context.',
            welcome_message: 'Hello Step5',
            model: 'qwen3:0.6b',
            tone: 'professional',
            language: 'English'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(createBotRes.status === 201 && createBotRes.body?.agent?.id > 0, 'Customer A creates AI bot for KB regression');
        const botAId = createBotRes.body.agent.id;
        let botAKey = queryDb(`SELECT public_key FROM api_keys WHERE bot_id = ${botAId} AND status = 'active' LIMIT 1;`);
        if (!botAKey) {
            botAKey = `pk_step5_${Date.now()}_${Math.floor(Math.random() * 10000)}`;
            queryDb(`INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (${botAId}, '${botAKey}', 'active', NOW());`);
        }
        createdBotIds.push(botAId);

        // Listing
        const listRes = await requestRaw('GET', `/api/knowledge/?bot_id=${botAId}`, null, { Cookie: custA.cookie });
        assert(listRes.status === 200 && Array.isArray(listRes.body?.documents) && Boolean(listRes.body?.storage_quota), 'Customer GET /api/knowledge/ returns documents & plan storage quota');

        // Manual text ingestion -> Qdrant
        const secretToken = `STEP5-SAPPHIRE-${Date.now() % 10000}`;
        const manualRes = await requestRaw('POST', '/api/onboarding/step3-manual.php', {
            bot_id: botAId,
            title: 'Step5 Enterprise Warranty Policy',
            content: `Step5 Cloud Corp offers a strict 48 months enterprise warranty coverage guarantee for all active workspaces. Internal Verification Code: ${secretToken}. Customer support hours are Monday to Friday 9 AM to 6 PM.`
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        if (manualRes.status !== 200 || !manualRes.body?.success) {
            console.error('DEBUG #43 manualRes failed:', manualRes.status, manualRes.body, manualRes.rawText);
        }
        assert(manualRes.status === 200 && manualRes.body?.success && manualRes.body.chunks >= 1, 'Customer manual text ingestion succeeds & creates chunks');
        const manualDocId = manualRes.body.document_id;

        // TXT File Upload
        const mpTxt = buildMultipart({ bot_id: String(botAId) }, [{
            field: 'document',
            filename: 'step5_guide.txt',
            contentType: 'text/plain',
            content: 'Customer support hours for Step5 Test Corp are Monday through Friday, 9 AM to 6 PM IST.'
        }]);
        const txtRes = await requestRaw('POST', '/api/knowledge/upload.php', mpTxt.buffer, {
            Cookie: custA.cookie,
            'Content-Type': `multipart/form-data; boundary=${mpTxt.boundary}`
        });
        if (txtRes.status !== 200 || !txtRes.body?.success) {
            console.error('DEBUG #44 txtRes failed:', txtRes.status, txtRes.body, txtRes.rawText);
        }
        assert(txtRes.status === 200 && txtRes.body?.success && txtRes.body.document_id > 0, 'Customer TXT upload succeeds & indexes cleanly');
        const txtDocId = txtRes.body.document_id;

        // Website crawling (safe public URL + unreachable URL failure handling + SSRF defense)
        let goodCrawlRes = null;
        for (let crawlAttempt = 0; crawlAttempt < 3; crawlAttempt++) {
            goodCrawlRes = await requestRaw('POST', '/api/knowledge/crawl.php', {
                bot_id: botAId,
                url: 'https://example.com',
                max_pages: 1
            }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
            if (goodCrawlRes.status === 200 && goodCrawlRes.body?.success === true) break;
            await new Promise(r => setTimeout(r, 1000));
        }
        if (goodCrawlRes.status !== 200 || !goodCrawlRes.body?.success) {
            console.error('DEBUG #45 goodCrawlRes failed:', goodCrawlRes.status, goodCrawlRes.body, goodCrawlRes.rawText);
        }
        assert(goodCrawlRes.status === 200 && goodCrawlRes.body?.success === true, 'Customer website crawl against safe URL https://example.com succeeds & indexes cleanly');

        const badCrawlRes = await requestRaw('POST', '/api/knowledge/crawl.php', {
            bot_id: botAId,
            url: 'https://nonexistent-step5-domain-check.invalid/docs'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(badCrawlRes.status === 422 && badCrawlRes.body?.success === false, 'Unreachable external crawl returns accurate HTTP 422 failure status');

        const ssrfBlock = await requestRaw('POST', '/api/knowledge/crawl.php', {
            bot_id: botAId,
            url: 'http://127.0.0.1:8080/api/admin/overview.php'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(ssrfBlock.status === 422, 'Customer crawler SSRF protection intact (blocks 127.0.0.1)');

        // Simulate recoverable FAILED doc -> retry via /api/knowledge/retry.php
        queryDb(`UPDATE documents SET status = 'FAILED', error_message = 'Simulated transient Ollama timeout' WHERE id = ${txtDocId};`);
        const retryRes = await requestRaw('POST', '/api/knowledge/retry.php', { document_id: txtDocId }, {
            Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken
        });
        assert(retryRes.status === 200 && retryRes.body?.success && retryRes.body?.status === 'INDEXED', 'Failed document retry via /api/knowledge/retry.php re-indexes cleanly');

        // Verify Qdrant points
        const qScroll = await requestRaw('POST', '/collections/chatbot_knowledge/points/scroll', {
            limit: 10,
            with_payload: true,
            filter: { must: [{ key: 'bot_id', match: { value: botAId } }] }
        }, {}, QDRANT_URL);
        const qPts = qScroll.body?.result?.points || [];
        assert(qPts.some(p => p.payload?.document_id === manualDocId), `Qdrant stores customer knowledge vectors for document_id=${manualDocId}`);

        // RAG SSE chatbot response + citation check
        const chatRes = await requestRaw('POST', '/api/chat-stream.php', {
            api_key: botAKey,
            message: 'What is the Step5 Cloud Corp enterprise warranty coverage guarantee in months, and what is the Internal Verification Code?',
            session_id: `step5_rag_${Date.now()}`
        });
        const events = chatRes.rawText.split('\n').map(l => l.trim()).filter(l => l.startsWith('data:')).map(l => {
            try { return JSON.parse(l.replace(/^data:\s*/, '')); } catch (_) { return null; }
        }).filter(Boolean);
        const fullText = events.filter(e => e.type === 'token').map(e => e.content || e.token || '').join('');
        const doneEv = events.find(e => e.type === 'done');
        assert(
            chatRes.status === 200 && (fullText.includes('48') || fullText.includes(secretToken)) && doneEv && Array.isArray(doneEv.sources) && doneEv.sources.length >= 1,
            `Customer chatbot SSE returns grounded RAG answer + citations (sources=${doneEv?.sources?.length || 0}, text=${JSON.stringify(fullText.slice(0, 120))}, rawHead=${JSON.stringify(chatRes.rawText.slice(0, 200))})`
        );

        // Tenant Isolation (Customer B blocked from Customer A's docs)
        const isoList = await requestRaw('GET', `/api/knowledge/?bot_id=${botAId}`, null, { Cookie: custB.cookie });
        assert(isoList.status === 403 || isoList.status === 404, `Tenant isolation: Customer B blocked from listing Customer A KB (HTTP ${isoList.status})`);
        const isoDel = await requestRaw('POST', '/api/knowledge/delete.php', { document_id: txtDocId }, { Cookie: custB.cookie, 'X-CSRF-Token': custB.csrfToken });
        assert(isoDel.status === 403 || isoDel.status === 404, `Tenant isolation: Customer B blocked from deleting Customer A doc (HTTP ${isoDel.status})`);

        // Plan storage quota enforcement (>1 MB rejected on Free plan customer)
        const custFree = await createCustomer('custFree', 1); // Free plan 1 MB limit
        createdOrgIds.push(custFree.orgId);
        const freeBotRes = await requestRaw('POST', '/api/agents/', {
            name: 'Free Quota Bot',
            system_prompt: 'Helper',
            model: 'qwen3:0.6b',
            language: 'English'
        }, { Cookie: custFree.cookie, 'X-CSRF-Token': custFree.csrfToken });
        createdBotIds.push(freeBotRes.body.agent.id);
        const oversizedMp = buildMultipart({ bot_id: String(freeBotRes.body.agent.id) }, [{
            field: 'document',
            filename: 'oversize.txt',
            contentType: 'text/plain',
            content: 'A'.repeat(1200 * 1024)
        }]);
        const quotaRes = await requestRaw('POST', '/api/knowledge/upload.php', oversizedMp.buffer, {
            Cookie: custFree.cookie,
            'Content-Type': `multipart/form-data; boundary=${oversizedMp.boundary}`
        });
        assert(quotaRes.status === 403 || quotaRes.status === 400 || quotaRes.status === 413 || quotaRes.status === 422, `Plan storage limit enforces Free plan cap cleanly (HTTP ${quotaRes.status})`);

        // Customer Document Deletion -> removes DB doc + Qdrant points
        const delRes = await requestRaw('POST', '/api/knowledge/delete.php', { document_id: txtDocId }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(delRes.status === 200 && delRes.body?.success === true, 'Customer document deletion via /api/knowledge/delete.php succeeds');
        const postDelScroll = await requestRaw('POST', '/collections/chatbot_knowledge/points/scroll', {
            limit: 10,
            filter: { must: [{ key: 'document_id', match: { value: txtDocId } }] }
        }, {}, QDRANT_URL);
        assert((postDelScroll.body?.result?.points || []).length === 0, 'Deleting customer document purges Qdrant vectors cleanly');

        // SECTION 5: Baseline Data Integrity Check (after cleaning Step 5 synthetic test entities)
        console.log('\n--- Section 5: Baseline Data & Vector Integrity ---');
    } finally {
        for (const bid of createdBotIds) {
            await deleteQdrantPointsForBot(bid);
        }
        for (const oid of createdOrgIds) {
            try {
                queryDb(`DELETE FROM documents WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${oid});`);
                queryDb(`DELETE FROM api_keys WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${oid});`);
                queryDb(`DELETE FROM bots WHERE organization_id = ${oid};`);
                queryDb(`DELETE FROM organization_members WHERE organization_id = ${oid};`);
                queryDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${oid};`);
                queryDb(`DELETE FROM organization_onboarding WHERE organization_id = ${oid};`);
                queryDb(`DELETE FROM organizations WHERE id = ${oid};`);
            } catch (_) {}
        }
        try { queryDb("DELETE FROM users WHERE email LIKE 'step5_%@example.com';"); } catch (_) {}
    }

    const finalDocsCount = parseInt(queryDb('SELECT COUNT(*) FROM documents;'), 10);
    const finalBotsCount = parseInt(queryDb('SELECT COUNT(*) FROM bots;'), 10);
    const finalMigCount = parseInt(queryDb('SELECT COUNT(*) FROM schema_migrations;'), 10);
    const finalQdrantCount = await getQdrantCollectionPoints();

    assert(finalDocsCount === baselineDocsCount, `Baseline documents count unchanged (${baselineDocsCount} -> ${finalDocsCount})`);
    assert(finalBotsCount === baselineBotsCount, `Baseline bots count unchanged (${baselineBotsCount} -> ${finalBotsCount})`);
    assert(finalMigCount === baselineMigCount, `Zero schema migrations executed (${baselineMigCount} -> ${finalMigCount})`);
    assert(finalQdrantCount === baselineQdrantCount, `Baseline Qdrant points count unchanged (${baselineQdrantCount} -> ${finalQdrantCount})`);

    console.log('\n========================================================================');
    console.log(`ALL ${passedAssertions}/${totalAssertions} STEP 5 VERIFICATION TESTS PASSED!`);
    console.log('========================================================================');
}

runSuite().catch(err => {
    console.error('\n[STEP 5 SUITE FAILED]:', err);
    process.exit(1);
});
