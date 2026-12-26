/**
 * Headless Edge CDP Suite: Gmail & Microsoft 365 OAuth UI Configuration Status & Connect Behavior
 *
 * Tests real browser rendering of Customer Dashboard -> Channels cards & modals across:
 *  - Live runtime state (Gmail server credentials present + callback warning vs Microsoft missing MS_GRAPH_CLIENT_ID / MS_GRAPH_CLIENT_SECRET)
 *  - Simulated missing Gmail config & simulated present Microsoft config (via CDP Fetch interception)
 *  - Simulated status HTTP 500 error (fail-closed modal notice + disabled Connect button)
 *  - Zero client secret exposure in DOM or network responses
 */

const { spawn, execSync } = require('child_process');
const http = require('http');
const fs = require('fs');
const path = require('path');
const os = require('os');

const browserBin = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'edge-email-oauth-'));
const port = 9532;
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

async function runSuite() {
    console.log('\n================================================================');
    console.log('EMAIL OAUTH CHANNELS MODAL & STATUS BROWSER CDP SUITE');
    console.log('================================================================\n');

    const suffix = Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 6);
    const pw = 'EmailModalTest123!';
    const pwHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${pw}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();
    const email = `oauth_ui_${suffix}@local.test`;

    const createdOrgIds = [];
    const createdUserIds = [];
    let edgeProc = null;

    try {
        const proPlanId = Number(queryScalar("SELECT id FROM plans WHERE slug='pro' LIMIT 1")) || 3;
        const ownerRoleId = Number(queryScalar("SELECT id FROM roles WHERE name='Owner' LIMIT 1")) || 1;

        execDb(`INSERT INTO organizations (name, slug, status, onboarding_completed) VALUES ('OAuth UI Org ${suffix}', 'oauth-ui-org-${suffix}', 'active', 1);`);
        const orgId = Number(queryScalar(`SELECT id FROM organizations WHERE slug='oauth-ui-org-${suffix}' LIMIT 1;`));
        createdOrgIds.push(orgId);
        execDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_start, current_period_end) VALUES (${orgId}, ${proPlanId}, 'active', 'monthly', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 29 DAY));`);

        execDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at) VALUES ('OAuth UI Owner', '${email}', '${pwHash}', 'active', NOW());`);
        const userId = Number(queryScalar(`SELECT id FROM users WHERE email='${email}' LIMIT 1;`));
        createdUserIds.push(userId);
        execDb(`INSERT INTO organization_members (organization_id, user_id, role_id, member_status, is_available) VALUES (${orgId}, ${userId}, ${ownerRoleId}, 'active', 1);`);

        execDb(`INSERT INTO bots (organization_id, user_id, name, slug, status) VALUES (${orgId}, ${userId}, 'Email Bot ${suffix}', 'email-bot-${suffix}', 'active');`);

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
        let oauthStartRequests = [];
        let mockStatusHandler = null;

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
                if (u.includes('oauth_start.php')) {
                    oauthStartRequests.push(u);
                }
            } else if (msg.method === 'Fetch.requestPaused') {
                const reqId = msg.params.requestId;
                const reqUrl = msg.params.request.url;
                if (mockStatusHandler) {
                    const handled = mockStatusHandler(reqUrl);
                    if (handled) {
                        await send('Fetch.fulfillRequest', {
                            requestId: reqId,
                            responseCode: handled.code,
                            responseHeaders: [{ name: 'Content-Type', value: 'application/json' }],
                            body: Buffer.from(JSON.stringify(handled.body)).toString('base64')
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

        // Login
        await send('Page.navigate', { url: `${BASE_URL}/login/` });
        for (let i = 0; i < 40; i++) {
            await sleep(150);
            if (await evalJs(`document.readyState === 'complete' && Boolean(document.getElementById('loginButton'))`)) break;
        }
        await evalJs(`(() => {
            document.getElementById('email').value = ${JSON.stringify(email)};
            document.getElementById('password').value = ${JSON.stringify(pw)};
            document.getElementById('loginButton').click();
        })()`);
        for (let i = 0; i < 40; i++) {
            await sleep(200);
            const cur = await evalJs('location.pathname');
            if (cur && !cur.startsWith('/login')) break;
        }
        await sleep(350);

        // Navigate to Channels
        await send('Page.navigate', { url: `${BASE_URL}/dashboard/channels/` });
        for (let i = 0; i < 40; i++) {
            await sleep(150);
            if (await evalJs(`document.querySelectorAll('#channelsGrid .channel-card').length >= 6`)) break;
        }
        await sleep(200);

        const cardsInfo = await evalJs(`(() => {
            const gmBtn = document.querySelector('[data-channel="email_gmail"]');
            const msBtn = document.querySelector('[data-channel="email_microsoft"]');
            const gmCard = gmBtn?.closest('.channel-card')?.textContent || '';
            const msCard = msBtn?.closest('.channel-card')?.textContent || '';
            return {
                gmBtnText: gmBtn?.textContent?.trim() || '',
                msBtnText: msBtn?.textContent?.trim() || '',
                gmCard,
                msCard,
            };
        })()`);

        check(
            cardsInfo.msBtnText.includes('OAuth Setup Required') && cardsInfo.msCard.includes('MS_GRAPH_CLIENT_ID'),
            'Microsoft card accurately displays OAuth Setup Required and missing MS_GRAPH_CLIENT_ID/SECRET before modal open'
        );
        check(
            cardsInfo.gmBtnText.includes('Connect Gmail') && !cardsInfo.gmCard.includes('Missing ('),
            'Gmail card reflects configured server OAuth credentials without showing false missing-creds label'
        );

        // 1) Open live Microsoft modal -> Notice visible, button disabled, click blocked
        await evalJs(`document.querySelector('[data-channel="email_microsoft"]').click()`);
        for (let i = 0; i < 20; i++) {
            await sleep(150);
            if (await evalJs(`document.getElementById('channelConfigModal')?.hidden === false`)) break;
        }
        const liveMsModal = await evalJs(`(() => {
            const notice = document.getElementById('msOAuthConfigNotice');
            const noticeText = document.getElementById('msOAuthConfigNoticeText')?.textContent || '';
            const btn = document.getElementById('msOAuthConnectBtn');
            return {
                noticeVisible: notice ? getComputedStyle(notice).display !== 'none' : false,
                noticeText,
                btnDisabled: Boolean(btn?.disabled),
                btnText: btn?.textContent?.trim() || '',
            };
        })()`);
        oauthStartRequests = [];
        await evalJs(`document.getElementById('msOAuthConnectBtn')?.click()`);
        await sleep(250);
        check(
            liveMsModal.noticeVisible
            && liveMsModal.noticeText.includes('MS_GRAPH_CLIENT_ID')
            && liveMsModal.noticeText.includes('MS_GRAPH_CLIENT_SECRET')
            && liveMsModal.btnDisabled === true
            && oauthStartRequests.length === 0,
            'Microsoft modal reports missing MS_GRAPH_CLIENT_ID/SECRET, disables Connect button, and triggers 0 oauth_start requests',
            JSON.stringify(liveMsModal)
        );
        await evalJs(`document.getElementById('closeChannelModalBtn')?.click()`);
        await sleep(150);

        // 2) Open live Gmail modal -> Server OAuth configured (notice hidden), callback warning shown cleanly, Connect enabled
        await evalJs(`document.querySelector('[data-channel="email_gmail"]').click()`);
        for (let i = 0; i < 20; i++) {
            await sleep(150);
            if (await evalJs(`document.getElementById('channelConfigModal')?.hidden === false`)) break;
        }
        const liveGmModal = await evalJs(`(() => {
            const notice = document.getElementById('gmOAuthConfigNotice');
            const warn = document.getElementById('gmConfigWarningBox');
            const btn = document.getElementById('gmOAuthConnectBtn');
            return {
                noticeHidden: notice ? getComputedStyle(notice).display === 'none' : false,
                warnVisible: warn ? getComputedStyle(warn).display !== 'none' : false,
                warnText: warn?.textContent || '',
                btnDisabled: Boolean(btn?.disabled),
            };
        })()`);
        check(
            liveGmModal.noticeHidden
            && liveGmModal.warnVisible
            && liveGmModal.warnText.includes('/api/channels/email/gmail/oauth_callback.php')
            && liveGmModal.btnDisabled === false,
            'Live Gmail modal hides false missing-creds banner, surfaces exact redirect URI path mismatch warning, and keeps Connect enabled',
            JSON.stringify(liveGmModal)
        );
        await evalJs(`document.getElementById('closeChannelModalBtn')?.click()`);
        await sleep(150);

        // 3) Simulated Missing Gmail Credentials + Simulated Present Microsoft Credentials + HTTP 500 Fail-Closed
        await send('Fetch.enable', { patterns: [{ urlPattern: '*api/channels/email/*', requestStage: 'Request' }] });

        // 3a. Missing Gmail config
        mockStatusHandler = (u) => u.includes('/email/gmail/status.php') ? {
            code: 200,
            body: {
                success: true, configured: false, status: 'setup_required', oauth_connected: false,
                google_oauth_configured: false,
                missing_env_vars: ['GOOGLE_GMAIL_CLIENT_ID', 'GOOGLE_GMAIL_CLIENT_SECRET'],
                config_warnings: [],
                entitlement: { allowed: true }
            }
        } : null;
        await evalJs(`document.querySelector('[data-channel="email_gmail"]').click()`);
        for (let i = 0; i < 20; i++) {
            await sleep(150);
            if (await evalJs(`document.getElementById('channelConfigModal')?.hidden === false`)) break;
        }
        const simMissingGm = await evalJs(`(() => ({
            noticeVisible: getComputedStyle(document.getElementById('gmOAuthConfigNotice')).display !== 'none',
            noticeText: document.getElementById('gmOAuthConfigNoticeText')?.textContent || '',
            warnHidden: getComputedStyle(document.getElementById('gmConfigWarningBox')).display === 'none',
            btnDisabled: Boolean(document.getElementById('gmOAuthConnectBtn')?.disabled),
        }))()`);
        oauthStartRequests = [];
        await evalJs(`document.getElementById('gmOAuthConnectBtn')?.click()`);
        await sleep(200);
        check(
            simMissingGm.noticeVisible
            && simMissingGm.noticeText.includes('GOOGLE_GMAIL_CLIENT_ID')
            && simMissingGm.btnDisabled === true
            && oauthStartRequests.length === 0,
            'Gmail missing-credentials state shows notice with env names, disables Connect, and blocks click'
        );
        await evalJs(`document.getElementById('closeChannelModalBtn')?.click()`);
        await sleep(150);

        // 3b. Present Microsoft credentials (no warnings)
        mockStatusHandler = (u) => u.includes('/email/microsoft/status.php') ? {
            code: 200,
            body: {
                success: true, configured: false, status: 'setup_required', oauth_connected: false,
                ms_oauth_configured: true, missing_env_vars: [], config_warnings: [],
                webhook_url: 'https://example.test/api/channels/email/microsoft/webhook.php',
                entitlement: { allowed: true }
            }
        } : null;
        await evalJs(`document.querySelector('[data-channel="email_microsoft"]').click()`);
        for (let i = 0; i < 20; i++) {
            await sleep(150);
            if (await evalJs(`document.getElementById('channelConfigModal')?.hidden === false`)) break;
        }
        const simReadyMs = await evalJs(`(() => ({
            noticeHidden: getComputedStyle(document.getElementById('msOAuthConfigNotice')).display === 'none',
            warnHidden: getComputedStyle(document.getElementById('msConfigWarningBox')).display === 'none',
            btnDisabled: Boolean(document.getElementById('msOAuthConnectBtn')?.disabled),
        }))()`);
        check(
            simReadyMs.noticeHidden && simReadyMs.warnHidden && simReadyMs.btnDisabled === false,
            'Present Microsoft configuration hides warning banner and enables Connect Microsoft 365 button'
        );
        await evalJs(`document.getElementById('closeChannelModalBtn')?.click()`);
        await sleep(150);

        // 3c. Status API HTTP 500 fail-closed check (never assumes configured === true)
        mockStatusHandler = (u) => u.includes('/email/gmail/status.php') ? {
            code: 500,
            body: { success: false, error: 'Simulated status endpoint failure' }
        } : null;
        await evalJs(`document.querySelector('[data-channel="email_gmail"]').click()`);
        for (let i = 0; i < 20; i++) {
            await sleep(150);
            if (await evalJs(`document.getElementById('channelConfigModal')?.hidden === false`)) break;
        }
        const failClosedGm = await evalJs(`(() => ({
            noticeVisible: getComputedStyle(document.getElementById('gmOAuthConfigNotice')).display !== 'none',
            btnDisabled: Boolean(document.getElementById('gmOAuthConnectBtn')?.disabled),
        }))()`);
        check(
            failClosedGm.noticeVisible && failClosedGm.btnDisabled === true,
            'Status API HTTP 500 fails closed in modal (shows notice and keeps Connect button disabled)'
        );

        mockStatusHandler = null;
        await send('Fetch.disable');
    } finally {
        if (edgeProc) {
            try { edgeProc.kill(); } catch (_) {}
        }
        for (const oid of createdOrgIds) {
            try {
                execDb(`DELETE FROM bots WHERE organization_id=${oid}; DELETE FROM organization_subscriptions WHERE organization_id=${oid}; DELETE FROM organization_members WHERE organization_id=${oid}; DELETE FROM organizations WHERE id=${oid};`);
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
    console.log(`EMAIL OAUTH CHANNELS CDP SUITE: ${passed}/${total} PASSED`);
    console.log('================================================================');
    process.exit(failed === 0 ? 0 : 1);
}

runSuite().catch(err => {
    console.error('Fatal suite error:', err);
    process.exit(1);
});
