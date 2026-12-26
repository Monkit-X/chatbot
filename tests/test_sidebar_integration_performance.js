/**
 * Real Browser (Edge CDP) Network, Console & Performance Verification
 * Scenarios A, B, C, D, E for Sidebar, Topbar, Channels, Integrations & Slack Workspace
 */

const { spawn, execSync } = require('child_process');
const http = require('http');
const fs = require('fs');
const path = require('path');
const os = require('os');

const browserBin = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'edge-sidebar-perf-'));
const port = 9531;
const BASE_URL = 'http://127.0.0.1:8080';

let passed = 0;
let failed = 0;
let total = 0;

function check(cond, label, detail = '') {
    total++;
    if (cond) {
        passed++;
        console.log(`  [PASS] ${total}. ${label}`);
    } else {
        failed++;
        console.error(`  [FAIL] ${total}. ${label}${detail ? ` :: ${detail}` : ''}`);
    }
}

function execDb(sql) {
    const singleLine = sql.replace(/\r?\n\s*/g, ' ').trim();
    const escapedSql = singleLine.replace(/"/g, '\\"');
    execSync(`docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escapedSql}"`, { stdio: 'pipe' });
}

function queryDb(sql) {
    const singleLine = sql.replace(/\r?\n\s*/g, ' ').trim();
    const escapedSql = singleLine.replace(/"/g, '\\"');
    return execSync(`docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escapedSql}"`, { encoding: 'utf8' }).trim();
}

function queryScalar(sql) {
    const lines = queryDb(sql).split(/\r?\n/).map(s => s.trim()).filter(Boolean);
    return lines.length >= 2 ? lines[1] : '';
}

function sleep(ms) {
    return new Promise(r => setTimeout(r, ms));
}

function countMatching(requests, substr) {
    return requests.filter(r => r.url.includes(substr)).length;
}

async function runSuite() {
    console.log('\n================================================================');
    console.log('SIDEBAR, INTEGRATIONS, CHANNELS & SLACK BROWSER CDP SUITE');
    console.log('================================================================\n');

    const suffix = Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 6);
    const pw = 'PerfTest123!';
    const pwHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${pw}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();

    const emailA = `perf_a_${suffix}@local.test`;
    const emailB = `perf_b_${suffix}@local.test`;
    const emailC = `perf_c_${suffix}@local.test`;

    const createdOrgIds = [];
    const createdUserIds = [];
    let edgeProc = null;

    try {
        const proPlanId = Number(queryScalar("SELECT id FROM plans WHERE slug='pro' LIMIT 1")) || 3;
        const ownerRoleId = Number(queryScalar("SELECT id FROM roles WHERE name='Owner' LIMIT 1")) || 1;
        const agentRoleId = Number(queryScalar("SELECT id FROM roles WHERE name='Agent' LIMIT 1")) || 4;
        const viewerRoleId = Number(queryScalar("SELECT id FROM roles WHERE name='Viewer' LIMIT 1")) || 5;

        // Seed Org A + User A (Owner) + Bot + Webhook + Agent C
        execDb(`INSERT INTO organizations (name, slug, status, onboarding_completed) VALUES ('Perf Org A ${suffix}', 'perf-org-a-${suffix}', 'active', 1);`);
        const orgA = Number(queryScalar(`SELECT id FROM organizations WHERE slug='perf-org-a-${suffix}' LIMIT 1;`));
        createdOrgIds.push(orgA);
        execDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end) VALUES (${orgA}, ${proPlanId}, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY));`);

        execDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES ('Alice Owner', '${emailA}', '${pwHash}', 'active', NOW());`);
        const userA = Number(queryScalar(`SELECT id FROM users WHERE email='${emailA}' LIMIT 1;`));
        createdUserIds.push(userA);
        execDb(`INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available) VALUES (${orgA}, ${userA}, ${ownerRoleId}, 'active', 1);`);

        execDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES ('Charlie Member', '${emailC}', '${pwHash}', 'active', NOW());`);
        const userC = Number(queryScalar(`SELECT id FROM users WHERE email='${emailC}' LIMIT 1;`));
        createdUserIds.push(userC);
        execDb(`INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available) VALUES (${orgA}, ${userC}, ${agentRoleId}, 'active', 1);`);

        execDb(`INSERT INTO bots (organization_id, user_id, name, slug, status) VALUES (${orgA}, ${userA}, 'Perf Bot A', 'perf-bot-a-${suffix}', 'active');`);
        const botA = Number(queryScalar(`SELECT id FROM bots WHERE slug='perf-bot-a-${suffix}' LIMIT 1;`));
        execDb(`INSERT INTO api_keys (bot_id, public_key, status) VALUES (${botA}, 'pk_perf_${suffix}', 'active');`);
        execDb(`INSERT INTO webhooks (organization_id, name, url, secret, events, status) VALUES (${orgA}, 'Perf Webhook A', 'https://example.com/wh', 'sec_test', '["message.received"]', 'active');`);

        // Seed Org B + User B (Owner, 0 webhooks)
        execDb(`INSERT INTO organizations (name, slug, status, onboarding_completed) VALUES ('Perf Org B ${suffix}', 'perf-org-b-${suffix}', 'active', 1);`);
        const orgB = Number(queryScalar(`SELECT id FROM organizations WHERE slug='perf-org-b-${suffix}' LIMIT 1;`));
        createdOrgIds.push(orgB);
        execDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end) VALUES (${orgB}, ${proPlanId}, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY));`);

        execDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES ('Bob TenantB', '${emailB}', '${pwHash}', 'active', NOW());`);
        const userB = Number(queryScalar(`SELECT id FROM users WHERE email='${emailB}' LIMIT 1;`));
        createdUserIds.push(userB);
        execDb(`INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available) VALUES (${orgB}, ${userB}, ${ownerRoleId}, 'active', 1);`);

        edgeProc = spawn(browserBin, [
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

        let pageTarget = null;
        for (let i = 0; i < 40; i++) {
            try {
                const list = await new Promise((resolve, reject) => {
                    http.get(`http://127.0.0.1:${port}/json/list`, r => {
                        let d = '';
                        r.on('data', c => d += c);
                        r.on('end', () => resolve(JSON.parse(d)));
                    }).on('error', reject);
                });
                if (Array.isArray(list)) {
                    pageTarget = list.find(t => t.type === 'page' && t.webSocketDebuggerUrl);
                    if (pageTarget) break;
                }
            } catch (_) {}
            await sleep(200);
        }
        if (!pageTarget) throw new Error('Edge CDP target unavailable');

        const ws = new WebSocket(pageTarget.webSocketDebuggerUrl);
        await new Promise((resolve, reject) => { ws.addEventListener('open', resolve); ws.addEventListener('error', reject); });

        let msgId = 0;
        const pending = new Map();
        let capturedRequests = [];
        let badResponses = [];
        let pageErrors = [];
        let consoleErrors = [];
        let interceptRule = null;

        const send = (method, params = {}) => {
            const id = ++msgId;
            return new Promise((resolve, reject) => {
                pending.set(id, { resolve, reject });
                ws.send(JSON.stringify({ id, method, params }));
            });
        };

        ws.addEventListener('message', async (ev) => {
            const msg = JSON.parse(ev.data);
            if (msg.id && pending.has(msg.id)) {
                const { resolve, reject } = pending.get(msg.id);
                pending.delete(msg.id);
                if (msg.error) reject(new Error(msg.error.message));
                else resolve(msg.result);
                return;
            }
            if (msg.method === 'Network.requestWillBeSent') {
                const u = msg.params?.request?.url || '';
                if (u.startsWith(BASE_URL)) {
                    capturedRequests.push({
                        url: u.slice(BASE_URL.length),
                        method: msg.params.request.method,
                        ts: Date.now()
                    });
                }
            } else if (msg.method === 'Network.responseReceived') {
                const u = msg.params?.response?.url || '';
                const st = msg.params?.response?.status || 0;
                if (u.startsWith(BASE_URL) && st >= 400) {
                    badResponses.push({ url: u.slice(BASE_URL.length), status: st });
                }
            } else if (msg.method === 'Runtime.exceptionThrown') {
                const desc = msg.params?.exceptionDetails?.exception?.description || msg.params?.exceptionDetails?.text || 'Runtime exception';
                pageErrors.push(desc);
            } else if (msg.method === 'Runtime.consoleAPICalled' && msg.params?.type === 'error') {
                const txt = (msg.params.args || []).map(a => a.value || a.description || '').join(' ');
                consoleErrors.push(txt);
            } else if (msg.method === 'Fetch.requestPaused') {
                const reqId = msg.params.requestId;
                const reqUrl = msg.params.request.url;
                if (interceptRule && reqUrl.includes(interceptRule.match)) {
                    if (interceptRule.mode === 'fail500') {
                        await send('Fetch.fulfillRequest', {
                            requestId: reqId,
                            responseCode: 500,
                            responseHeaders: [{ name: 'Content-Type', value: 'application/json' }],
                            body: Buffer.from(JSON.stringify({ success: false, error: 'Simulated server error' })).toString('base64')
                        }).catch(() => {});
                        return;
                    }
                }
                await send('Fetch.continueRequest', { requestId: reqId }).catch(() => {});
            }
        });

        const evalJs = async (expression) => {
            const r = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
            return r.result ? r.result.value : undefined;
        };

        await send('Page.enable');
        await send('Runtime.enable');
        await send('Network.enable');
        await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });

        async function navigateAndMeasure(urlPath, readyExpr = 'true', settleMs = 300) {
            capturedRequests = [];
            badResponses = [];
            pageErrors = [];
            consoleErrors = [];
            const t0 = Date.now();
            await send('Page.navigate', { url: `${BASE_URL}${urlPath}` });
            for (let i = 0; i < 40; i++) {
                await sleep(150);
                const ready = await evalJs(`(() => {
                    if (document.readyState !== 'complete') return false;
                    if (location.pathname.startsWith('/login')) return true;
                    const userEl = document.getElementById('userName');
                    const userOk = Boolean(userEl && userEl.textContent && userEl.textContent.trim() !== '' && userEl.textContent.trim() !== 'Loading...');
                    if (!userOk) return false;
                    try { return Boolean(${readyExpr}); } catch (_) { return false; }
                })()`);
                if (ready) break;
            }
            await sleep(settleMs);
            const loadMs = Date.now() - t0;
            const domState = await evalJs(`(() => {
                const app = document.getElementById('app');
                const active = document.querySelector('#sidebar-nav a.active')?.getAttribute('data-page') || '';
                const userName = document.getElementById('userName')?.textContent?.trim() || '';
                const planName = document.getElementById('dashboardPlanName')?.textContent?.trim() || '';
                const topbarCount = document.querySelectorAll('#topbar').length;
                const sidebarLinks = document.querySelectorAll('#sidebar-nav a').length;
                return {
                    url: location.pathname,
                    appVis: app ? getComputedStyle(app).visibility : 'missing',
                    active,
                    userName,
                    planName,
                    topbarCount,
                    sidebarLinks
                };
            })()`);
            return { loadMs, requests: [...capturedRequests], bad: [...badResponses], errors: [...pageErrors], consoleErrors: [...consoleErrors], domState };
        }

        async function loginUi(email, password) {
            await send('Page.navigate', { url: `${BASE_URL}/login/` });
            for (let i = 0; i < 40; i++) {
                await sleep(150);
                const domReady = await evalJs(`document.readyState === 'complete' && Boolean(document.getElementById('loginButton'))`);
                if (domReady) break;
            }
            await sleep(250);
            await evalJs(`(() => {
                document.getElementById('email').value = ${JSON.stringify(email)};
                document.getElementById('password').value = ${JSON.stringify(password)};
                document.getElementById('loginButton').click();
            })()`);
            for (let i = 0; i < 40; i++) {
                await sleep(200);
                const cur = await evalJs('location.pathname');
                if (cur && !cur.startsWith('/login')) break;
            }
            for (let i = 0; i < 30; i++) {
                await sleep(150);
                const landed = await evalJs(`(() => {
                    if (document.readyState !== 'complete') return false;
                    const u = document.getElementById('userName')?.textContent?.trim() || '';
                    const p = document.getElementById('dashboardPlanName')?.textContent?.trim() || '';
                    return Boolean(u && u !== 'Loading...' && p);
                })()`);
                if (landed) break;
            }
            await sleep(250);
        }

        // =================================================================
        // SCENARIO A: Normal Dashboard Navigation Tour
        // =================================================================
        console.log('--- Scenario A: Normal Dashboard Navigation ---');
        await loginUi(emailA, pw);

        const navDash = await navigateAndMeasure('/dashboard/', `document.getElementById('dashboardPlanName') !== null`, 500);
        const navConv = await navigateAndMeasure('/dashboard/conversations/', `document.querySelector('#sidebar-nav a.active') !== null`);
        const navInt1 = await navigateAndMeasure('/dashboard/integrations/', `document.querySelectorAll('#integrationsGrid .integration-card').length > 0`);
        const navChan = await navigateAndMeasure('/dashboard/channels/', `document.querySelectorAll('#channelsGrid .channel-card').length > 0`);
        const navTeam = await navigateAndMeasure('/dashboard/team/', `document.querySelector('#sidebar-nav a.active') !== null`);
        const navInt2 = await navigateAndMeasure('/dashboard/integrations/', `document.querySelectorAll('#integrationsGrid .integration-card').length > 0`);

        const tourSteps = [navDash, navConv, navInt1, navChan, navTeam, navInt2];
        const ssKeys = await evalJs(`Object.keys(sessionStorage).map(k => ({ k, len: (sessionStorage.getItem(k)||'').length, parsedHead: (() => { try { const p = JSON.parse(sessionStorage.getItem(k)); return { ts: p.ts, epoch: p.epoch, scope: p.scope }; } catch(_) { return null; } })() }))`);
        console.log('  sessionStorage at end of tour:', JSON.stringify(ssKeys), 'epoch=', await evalJs(`localStorage.getItem('monk_dash_cache_epoch')`));
        tourSteps.forEach((s, i) => {
            console.log(`  Step ${i + 1}: url=${s.domState?.url} vis=${s.domState?.appVis} user="${s.domState?.userName}" active=${s.domState?.active} plan="${s.domState?.planName}" errs=${JSON.stringify(s.errors)} cerr=${JSON.stringify(s.consoleErrors)} bad=${JSON.stringify(s.bad)} reqs=${JSON.stringify(s.requests.map(r => r.url))}`);
        });
        const totalTopbarHtml = tourSteps.reduce((a, s) => a + countMatching(s.requests, '/dashboard/components/topbar.html'), 0);
        const totalSessionReqs = tourSteps.reduce((a, s) => a + countMatching(s.requests, '/api/auth/session.php'), 0);
        const totalEntReqs = tourSteps.reduce((a, s) => a + countMatching(s.requests, '/api/billing/entitlements.php'), 0);
        const totalFullNotifs = tourSteps.reduce((a, s) => a + s.requests.filter(r => r.url.startsWith('/api/notifications/') && r.url.includes('limit=5')).length, 0);

        console.log(`  Metrics across 6-page tour: topbar.html=${totalTopbarHtml}, session.php=${totalSessionReqs}, entitlements.php=${totalEntReqs}, closed-bell limit=5=${totalFullNotifs}`);
        console.log(`  Analytics calls on Integrations1=${countMatching(navInt1.requests, '/api/analytics/')}, Team=${countMatching(navTeam.requests, '/api/analytics/')}, Channels=${countMatching(navChan.requests, '/api/analytics/')}`);
        console.log(`  Integrations API calls: visit1=${countMatching(navInt1.requests, '/api/integrations/')}, visit2=${countMatching(navInt2.requests, '/api/integrations/')}`);

        check(totalTopbarHtml <= 1, `topbar.html fetched at most once across 6-page tour (actual: ${totalTopbarHtml})`);
        check(totalSessionReqs <= 1, `/api/auth/session.php reused across rapid 6-page tour without duplicate calls (actual: ${totalSessionReqs})`);
        check(totalEntReqs <= 1, `/api/billing/entitlements.php reused across rapid 6-page tour (actual: ${totalEntReqs})`);
        check(totalFullNotifs === 0, `Closed notification bell triggers 0 unnecessary 5-row fetches on navigation (actual: ${totalFullNotifs})`);
        check(
            countMatching(navInt1.requests, '/api/analytics/') === 0
                && countMatching(navTeam.requests, '/api/analytics/') === 0
                && countMatching(navChan.requests, '/api/analytics/') === 0
                && countMatching(navDash.requests, '/api/analytics/overview.php') === 1,
            'Analytics APIs execute strictly on Home Dashboard (0 wasted analytics calls on Integrations/Team/Channels)'
        );
        check(
            countMatching(navInt1.requests, '/api/integrations/') === 1 && countMatching(navInt2.requests, '/api/integrations/') === 0,
            'Integrations catalog fetched once on first visit and reused instantaneously on return'
        );
        check(
            navConv.domState.active === 'conversations'
                && navInt1.domState.active === 'integrations'
                && navChan.domState.active === 'channels'
                && navTeam.domState.active === 'team'
                && navInt2.domState.active === 'integrations'
                && tourSteps.every(s => s.domState.appVis === 'visible' && s.domState.userName === 'Alice Owner' && s.domState.planName.includes('Pro') && s.errors.length === 0),
            'All 6 pages show active sidebar state, Alice Owner profile, Pro plan card, visible #app, and zero JS runtime exceptions'
        );

        // =================================================================
        // SCENARIO B: Slack Workspace, Channels Tabs & Return Navigation
        // =================================================================
        console.log('--- Scenario B: Slack Workspace & Channels Tab Behavior ---');
        await navigateAndMeasure('/dashboard/channels/', `document.querySelectorAll('#channelsGrid .channel-card').length > 0`);
        const chanHasSlack = await evalJs(`(() => {
            const text = document.getElementById('channelsGrid')?.textContent || '';
            return text.includes('Slack Workspace App') && !document.getElementById('channelsGrid').hidden;
        })()`);
        capturedRequests = [];
        await evalJs(`document.getElementById('tabWidgetBtn').click()`);
        for (let i = 0; i < 30; i++) {
            await sleep(150);
            const widgetLoadedOk = await evalJs(`document.getElementById('widgetLoading')?.hidden === true && document.querySelectorAll('#widgetAgentSelect option').length > 0`);
            if (widgetLoadedOk) break;
        }
        await sleep(150);
        const widgetReqs1 = countMatching(capturedRequests, '/api/channels/widget/');
        capturedRequests = [];
        await evalJs(`document.getElementById('tabOverviewBtn').click()`);
        await sleep(300);
        const chanReqsBackToOverview = countMatching(capturedRequests, '/api/channels/');
        const spinnerHiddenBack = await evalJs(`document.getElementById('channelsLoading')?.hidden === true && !document.getElementById('channelsGrid')?.hidden`);
        capturedRequests = [];
        await evalJs(`document.getElementById('tabWidgetBtn').click()`);
        await sleep(300);
        const widgetReqs2List = capturedRequests.filter(r => r.url.includes('/api/channels/widget/')).map(r => r.url);
        const widgetReqs2 = widgetReqs2List.length;
        console.log('  Scenario B details:', JSON.stringify({ chanHasSlack, widgetReqs1, chanReqsBackToOverview, spinnerHiddenBack, widgetReqs2List }));

        check(chanHasSlack === true, 'Channels overview displays Slack Workspace App from cache/initial load without blocking spinner');
        check(
            widgetReqs1 === 1 && chanReqsBackToOverview === 0 && spinnerHiddenBack === true && widgetReqs2 === 0,
            `Tab switching reuses in-memory overview & widget state cleanly (widget1=${widgetReqs1}, backToOverview=${chanReqsBackToOverview}, widget2=${widgetReqs2})`
        );

        // =================================================================
        // SCENARIO C: Logout, User/Tenant Switch & Role Change Invalidation
        // =================================================================
        console.log('--- Scenario C: Logout, Tenant Switch & Role Change ---');
        await evalJs(`document.getElementById('logoutButton').click()`);
        for (let i = 0; i < 20; i++) {
            await sleep(250);
            const cur = await evalJs('location.pathname');
            if (cur === '/' || cur.startsWith('/login')) break;
        }
        await loginUi(emailB, pw);
        const navIntB = await navigateAndMeasure('/dashboard/integrations/', `document.querySelectorAll('#integrationsGrid .integration-card').length > 0`);
        const intSummaryB = await evalJs(`({
            activeWh: document.getElementById('statActiveWebhooks')?.textContent?.trim(),
            totalWh: document.getElementById('statTotalWebhooks')?.textContent?.trim(),
            userName: document.getElementById('userName')?.textContent?.trim()
        })`);
        check(
            intSummaryB.userName === 'Bob TenantB' && intSummaryB.activeWh === '0' && intSummaryB.totalWh === 'of 0 configured',
            `Switching to Tenant B shows Bob TenantB and Org B 0 webhooks (zero Alice/Org A leak): ${JSON.stringify(intSummaryB)}`
        );

        // Logout User B, login User C (Agent -> Viewer role change invalidation via cache epoch)
        await evalJs(`document.getElementById('logoutButton').click()`);
        await sleep(800);
        await loginUi(emailC, pw);
        await navigateAndMeasure('/dashboard/conversations/', `document.querySelector('.conversation-sticky-bottom') !== null`);
        const composerAsAgent = await evalJs(`getComputedStyle(document.querySelector('.conversation-sticky-bottom')).display`);

        // Change Charlie's role in DB from Agent -> Viewer AND simulate team cache epoch invalidation
        execDb(`UPDATE organization_members SET role_id=${viewerRoleId} WHERE organization_id=${orgA} AND user_id=${userC};`);
        await evalJs(`window.__invalidateSaasCache && window.__invalidateSaasCache('role')`);
        await navigateAndMeasure('/dashboard/conversations/', `document.querySelector('.conversation-sticky-bottom') !== null`);
        const viewerStateAfterRoleChange = await evalJs(`(async () => {
            const sess = await window.__getSaasSession();
            const composer = document.querySelector('.conversation-sticky-bottom');
            return { role: sess?.role?.name, composerDisplay: composer ? getComputedStyle(composer).display : 'missing' };
        })()`);
        check(
            composerAsAgent !== 'none' && viewerStateAfterRoleChange.role === 'Viewer' && viewerStateAfterRoleChange.composerDisplay === 'none',
            `Role change invalidates stale cached session/permissions (Agent composer=${composerAsAgent} -> Viewer role=${viewerStateAfterRoleChange.role}, composer=${viewerStateAfterRoleChange.composerDisplay})`
        );

        // =================================================================
        // SCENARIO D & E: Slow/Failed Network, Non-Blocking Sidebar & Retry
        // =================================================================
        console.log('--- Scenario D: Slow/Failed Integration Request & Retry ---');
        await evalJs(`document.getElementById('logoutButton').click()`);
        for (let i = 0; i < 20; i++) {
            await sleep(250);
            const cur = await evalJs('location.pathname');
            if (cur === '/' || cur.startsWith('/login')) break;
        }
        await loginUi(emailA, pw);
        await evalJs(`window.__invalidateSaasCache && window.__invalidateSaasCache('integrations')`);

        await send('Fetch.enable', { patterns: [{ urlPattern: '*api/integrations/*', requestStage: 'Request' }] });
        interceptRule = { match: '/api/integrations/', mode: 'fail500' };
        const navFailInt = await navigateAndMeasure('/dashboard/integrations/', `Boolean(document.getElementById('btnRetryIntegrationsLoad'))`);
        const failUi = await evalJs(`({
            sidebarVisible: document.getElementById('app') ? getComputedStyle(document.getElementById('app')).visibility : 'missing',
            sidebarCount: document.querySelectorAll('#sidebar-nav a').length,
            hasRetryBtn: Boolean(document.getElementById('btnRetryIntegrationsLoad'))
        })`);
        interceptRule = null;
        await send('Fetch.disable');
        if (failUi.hasRetryBtn) {
            await evalJs(`document.getElementById('btnRetryIntegrationsLoad').click()`);
            for (let i = 0; i < 30; i++) {
                await sleep(150);
                const c = await evalJs(`document.querySelectorAll('#integrationsGrid .integration-card').length`);
                if (c >= 5) break;
            }
        }
        const recoveredCards = await evalJs(`document.querySelectorAll('#integrationsGrid .integration-card').length`);

        check(
            failUi.sidebarVisible === 'visible' && failUi.sidebarCount === 13 && failUi.hasRetryBtn && recoveredCards >= 5,
            `Integrations API failure does not block sidebar, renders Retry button, and recovers cleanly (${recoveredCards} cards)`
        );

    } finally {
        if (edgeProc) {
            try { edgeProc.kill(); } catch (_) {}
        }
        for (const oid of createdOrgIds) {
            try {
                execDb(`DELETE FROM webhooks WHERE organization_id=${oid}; DELETE FROM api_keys WHERE bot_id IN (SELECT id FROM bots WHERE organization_id=${oid}); DELETE FROM bots WHERE organization_id=${oid}; DELETE FROM audit_logs WHERE organization_id=${oid}; DELETE FROM organization_subscriptions WHERE organization_id=${oid}; DELETE FROM organization_members WHERE organization_id=${oid}; DELETE FROM organizations WHERE id=${oid};`);
            } catch (_) {}
        }
        for (const uid of createdUserIds) {
            try {
                execDb(`DELETE FROM users WHERE id=${uid};`);
            } catch (_) {}
        }
        try { fs.rmSync(tmpDir, { recursive: true, force: true }); } catch (_) {}
    }

    console.log('\n================================================================');
    console.log(`BROWSER CDP PERFORMANCE SUITE: ${passed}/${total} PASSED`);
    console.log('================================================================');
    process.exit(failed === 0 ? 0 : 1);
}

runSuite().catch(err => {
    console.error('Fatal suite error:', err);
    process.exit(1);
});
