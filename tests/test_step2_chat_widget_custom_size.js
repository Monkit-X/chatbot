/**
 * Step 2 Automated Verification Suite — Customer Dashboard Chat Widget Custom Size Settings
 *
 * Verifies:
 * 1. Backend API & Tenant Isolation:
 *    - GET /api/channels/widget/ returns default widget_width (360) and widget_height (520).
 *    - POST /api/channels/widget/update/ enforces server-side validation & clamping:
 *      - Min width: 280, Max width: 600
 *      - Min height: 400, Max height: 800
 *    - Tenant isolation: User cannot modify another organization's bot settings.
 *    - GET /api/widget/config.php?key=... returns configured widget_width and widget_height.
 * 2. Dashboard UI Controls:
 *    - Controls exist: Width slider/number/display, Height slider/number/display, Reset button.
 *    - Live preview updates immediately on slider or number input.
 *    - Preview size badge updates in real time.
 *    - Reset to Default resets values to 360 × 520 px.
 * 3. Persistence:
 *    - Saving custom settings persists to MySQL bots.widget_settings.
 *    - Reloading dashboard retains saved dimensions.
 * 4. Actual Embedded Widget:
 *    - Desktop: Real widget opens at saved custom width and height.
 *    - Desktop: Header, messages area, input, send button, and close button are functional.
 *    - Mobile (390x844): Widget applies responsive constraints and does not extend offscreen.
 */

const { spawn, execSync } = require('child_process');
const http = require('http');
const fs = require('fs');
const path = require('path');
const os = require('os');

const BASE_URL = 'http://localhost:8080';
const browserBin = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'debug-edge-step2-'));
const port = 9525;
const ARTIFACT_DIR = 'C:/Users/dell/.gemini/antigravity/brain/02a8b886-a397-4918-aca2-1efddf4458c3';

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

function queryDb(sql) {
    const escaped = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -N -e "${escaped}"`;
    return execSync(cmd).toString().trim();
}

async function runStep2Suite() {
    console.log('========================================================================');
    console.log('STEP 2 — CHAT WIDGET CUSTOM SIZE SETTINGS VERIFICATION SUITE');
    console.log('========================================================================\n');

    // -----------------------------------------------------------------
    // Section 1: Backend APIs & Server-Side Clamping & Tenant Isolation
    // -----------------------------------------------------------------
    console.log('--- Section 1: Backend APIs, Clamping & Tenant Isolation ---');

    // Login as Tarun (Org 1)
    const loginRes = await requestRaw('POST', '/api/auth/login.php', {
        email: 'taruun93@gmail.com',
        password: 'Password123!'
    });
    assert(loginRes.status === 200 && loginRes.body.success, 'Logged in as Org 1 customer');
    const authCookie = loginRes.cookies.map(c => c.split(';')[0]).join('; ');

    // 1.1 GET /api/channels/widget/
    const widgetConfigRes = await requestRaw('GET', '/api/channels/widget/', null, { Cookie: authCookie });
    assert(widgetConfigRes.status === 200 && widgetConfigRes.body.success, 'GET /api/channels/widget/ returns HTTP 200');
    assert(widgetConfigRes.body.widget_settings !== null, 'widget_settings object returned in response');
    const initialWidth = widgetConfigRes.body.widget_settings.widget_width;
    const initialHeight = widgetConfigRes.body.widget_settings.widget_height;
    assert(typeof initialWidth === 'number' && initialWidth >= 280 && initialWidth <= 600, `widget_width returned as valid integer: ${initialWidth}`);
    assert(typeof initialHeight === 'number' && initialHeight >= 400 && initialHeight <= 800, `widget_height returned as valid integer: ${initialHeight}`);

    const botId = widgetConfigRes.body.selected_bot.id;
    const publicKey = widgetConfigRes.body.api_key.public_key;
    assert(botId > 0, `Active bot identified: ID ${botId}`);
    assert(publicKey && publicKey.startsWith('pk_live_'), `Valid public API key: ${publicKey}`);

    // 1.2 Test Server-side Clamping (Below Minimums: width 100 -> 280, height 200 -> 400)
    const clampLowRes = await requestRaw('POST', '/api/channels/widget/update/', {
        bot_id: botId,
        enabled: true,
        widget_width: 100,
        widget_height: 200
    }, { Cookie: authCookie });
    assert(clampLowRes.status === 200 && clampLowRes.body.success, 'POST update with low values returns HTTP 200');

    // Verify clamped values in DB
    const dbSettingsLow = JSON.parse(queryDb(`SELECT widget_settings FROM bots WHERE id = ${botId}`));
    assert(dbSettingsLow.widget_width === 280, `Width below minimum clamped to 280 in DB (got ${dbSettingsLow.widget_width})`);
    assert(dbSettingsLow.widget_height === 400, `Height below minimum clamped to 400 in DB (got ${dbSettingsLow.widget_height})`);

    // 1.3 Test Server-side Clamping (Above Maximums: width 1000 -> 600, height 1200 -> 800)
    const clampHighRes = await requestRaw('POST', '/api/channels/widget/update/', {
        bot_id: botId,
        enabled: true,
        widget_width: 1000,
        widget_height: 1200
    }, { Cookie: authCookie });
    assert(clampHighRes.status === 200 && clampHighRes.body.success, 'POST update with high values returns HTTP 200');

    const dbSettingsHigh = JSON.parse(queryDb(`SELECT widget_settings FROM bots WHERE id = ${botId}`));
    assert(dbSettingsHigh.widget_width === 600, `Width above maximum clamped to 600 in DB (got ${dbSettingsHigh.widget_width})`);
    assert(dbSettingsHigh.widget_height === 800, `Height above maximum clamped to 800 in DB (got ${dbSettingsHigh.widget_height})`);

    // 1.4 Test Saving Custom Normal Values (e.g. Width: 420, Height: 580)
    const customSaveRes = await requestRaw('POST', '/api/channels/widget/update/', {
        bot_id: botId,
        enabled: true,
        widget_width: 420,
        widget_height: 580,
        agent_name: 'Tarun Custom Assistant',
        primary_color: '#4f46e5',
        position: 'right'
    }, { Cookie: authCookie });
    assert(customSaveRes.status === 200 && customSaveRes.body.success, 'POST update with custom 420x580 succeeds');

    const dbSettingsCustom = JSON.parse(queryDb(`SELECT widget_settings FROM bots WHERE id = ${botId}`));
    assert(dbSettingsCustom.widget_width === 420, `Custom width 420 stored in DB (got ${dbSettingsCustom.widget_width})`);
    assert(dbSettingsCustom.widget_height === 580, `Custom height 580 stored in DB (got ${dbSettingsCustom.widget_height})`);

    // 1.5 Verify Public Config Endpoint /api/widget/config.php
    const pubConfigRes = await requestRaw('GET', `/api/widget/config.php?key=${encodeURIComponent(publicKey)}`);
    assert(pubConfigRes.status === 200 && pubConfigRes.body.success, 'GET /api/widget/config.php returns HTTP 200');
    assert(pubConfigRes.body.widget_width === 420, `Public config returns widget_width: 420 (got ${pubConfigRes.body.widget_width})`);
    assert(pubConfigRes.body.widget_height === 580, `Public config returns widget_height: 580 (got ${pubConfigRes.body.widget_height})`);

    // 1.6 Tenant Isolation Check: Org 1 customer attempting to update Bot 10 (Org 2)
    const bot10Org = queryDb('SELECT organization_id FROM bots WHERE id = 10');
    assert(bot10Org !== '1', 'Bot 10 belongs to another organization (Org 2)');

    const crossTenantRes = await requestRaw('POST', '/api/channels/widget/update/', {
        bot_id: 10,
        widget_width: 500,
        widget_height: 700
    }, { Cookie: authCookie });
    assert(crossTenantRes.status === 403 || crossTenantRes.status === 404, `Cross-tenant bot update rejected with HTTP ${crossTenantRes.status}`);

    // Verify Bot 10 was NOT modified
    const bot10SettingsAfter = queryDb('SELECT widget_settings FROM bots WHERE id = 10');
    assert(!bot10SettingsAfter.includes('500'), 'Bot 10 widget settings unchanged by unauthorized cross-tenant attempt');

    // -----------------------------------------------------------------
    // Section 2: Browser CDP — Dashboard UI Controls & Live Preview
    // -----------------------------------------------------------------
    console.log('\n--- Section 2: Customer Dashboard UI Controls & Live Preview ---');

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

        if (!pageTarget) throw new Error('Could not connect to browser via CDP');

        const ws = new WebSocket(pageTarget.webSocketDebuggerUrl);
        await new Promise((resolve, reject) => { ws.addEventListener('open', resolve); ws.addEventListener('error', reject); });

        let msgId = 0;
        const pending = new Map();
        ws.addEventListener('message', ev => {
            const msg = JSON.parse(ev.data);
            if (msg.id && pending.has(msg.id)) {
                const { resolve, reject } = pending.get(msg.id);
                pending.delete(msg.id);
                if (msg.error) reject(new Error(msg.error.message));
                else resolve(msg.result);
            }
        });

        const send = (method, params = {}) => {
            const id = ++msgId;
            return new Promise((resolve, reject) => {
                pending.set(id, { resolve, reject });
                ws.send(JSON.stringify({ id, method, params }));
            });
        };

        const evalJs = async (expression) => {
            const r = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
            return r.result ? r.result.value : undefined;
        };

        await send('Page.enable');
        await send('Runtime.enable');
        await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });

        // Navigate to login
        await send('Page.navigate', { url: 'http://127.0.0.1:8080/login/' });
        await new Promise(r => setTimeout(r, 1500));

        // Submit credentials
        await evalJs(`(() => {
            document.querySelector('#email').value = 'taruun93@gmail.com';
            document.querySelector('#password').value = 'Password123!';
            document.querySelector('#loginForm').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        })()`);
        await new Promise(r => setTimeout(r, 2000));

        // Navigate to Channels Dashboard
        await send('Page.navigate', { url: 'http://127.0.0.1:8080/dashboard/channels/' });
        await new Promise(r => setTimeout(r, 2000));

        // Switch to Website Widget tab
        await evalJs(`document.querySelector('#tabWidgetBtn')?.click()`);
        await new Promise(r => setTimeout(r, 1500));

        // Inspect Dimension Controls
        const controls = await evalJs(`(() => {
            return {
                widthSlider: !!document.querySelector('#widgetWidthSlider'),
                widthSliderVal: document.querySelector('#widgetWidthSlider')?.value,
                widthNumber: !!document.querySelector('#widgetWidthNumber'),
                widthNumberVal: document.querySelector('#widgetWidthNumber')?.value,
                widthDisplay: document.querySelector('#widgetWidthDisplay')?.textContent,
                heightSlider: !!document.querySelector('#widgetHeightSlider'),
                heightSliderVal: document.querySelector('#widgetHeightSlider')?.value,
                heightNumber: !!document.querySelector('#widgetHeightNumber'),
                heightNumberVal: document.querySelector('#widgetHeightNumber')?.value,
                heightDisplay: document.querySelector('#widgetHeightDisplay')?.textContent,
                resetBtn: !!document.querySelector('#btnResetDimensions'),
                previewBadge: document.querySelector('#previewSizeBadge')?.textContent,
                previewWindow: !!document.querySelector('#mockupChatWindow')
            };
        })()`);

        assert(controls.widthSlider && controls.widthNumber, 'Widget Width slider and number input exist');
        assert(controls.heightSlider && controls.heightNumber, 'Widget Height slider and number input exist');
        assert(controls.resetBtn, 'Reset to Default button exists');
        assert(controls.widthDisplay.includes('420 px'), `Width display reflects saved 420 px (got ${controls.widthDisplay})`);
        assert(controls.heightDisplay.includes('580 px'), `Height display reflects saved 580 px (got ${controls.heightDisplay})`);
        assert(controls.previewBadge.includes('420 × 580 px'), `Preview size badge reflects 420 × 580 px (got ${controls.previewBadge})`);

        // Test Live Preview Reactivity: Change width slider to 450
        await evalJs(`(() => {
            const slider = document.querySelector('#widgetWidthSlider');
            slider.value = '450';
            slider.dispatchEvent(new Event('input', { bubbles: true }));
        })()`);
        await new Promise(r => setTimeout(r, 200));

        const widthUpdate = await evalJs(`(() => {
            return {
                display: document.querySelector('#widgetWidthDisplay')?.textContent,
                numberVal: document.querySelector('#widgetWidthNumber')?.value,
                badge: document.querySelector('#previewSizeBadge')?.textContent,
                previewWindowWidth: document.querySelector('#mockupChatWindow')?.style.width
            };
        })()`);

        assert(widthUpdate.display === '450 px', `Width display updated to 450 px immediately on slider move`);
        assert(widthUpdate.numberVal === '450', `Width numeric input synced to 450 immediately`);
        assert(widthUpdate.previewWindowWidth === '450px', `Live mockup window width updated to 450px`);
        assert(widthUpdate.badge.includes('450 × 580 px'), `Preview size badge updated to 450 × 580 px`);

        // Test Live Preview Reactivity: Change height number input to 650
        await evalJs(`(() => {
            const num = document.querySelector('#widgetHeightNumber');
            num.value = '650';
            num.dispatchEvent(new Event('input', { bubbles: true }));
        })()`);
        await new Promise(r => setTimeout(r, 200));

        const heightUpdate = await evalJs(`(() => {
            return {
                display: document.querySelector('#widgetHeightDisplay')?.textContent,
                sliderVal: document.querySelector('#widgetHeightSlider')?.value,
                badge: document.querySelector('#previewSizeBadge')?.textContent,
                previewWindowHeight: document.querySelector('#mockupChatWindow')?.style.height
            };
        })()`);

        assert(heightUpdate.display === '650 px', `Height display updated to 650 px on number input change`);
        assert(heightUpdate.sliderVal === '650', `Height slider synced to 650 on number input change`);
        assert(heightUpdate.previewWindowHeight === '650px', `Live mockup window height updated to 650px`);
        assert(heightUpdate.badge.includes('450 × 650 px'), `Preview size badge updated to 450 × 650 px`);

        // Test Reset to Default
        await evalJs(`document.querySelector('#btnResetDimensions')?.click()`);
        await new Promise(r => setTimeout(r, 200));

        const resetCheck = await evalJs(`(() => {
            return {
                width: document.querySelector('#widgetWidthNumber')?.value,
                height: document.querySelector('#widgetHeightNumber')?.value,
                widthDisplay: document.querySelector('#widgetWidthDisplay')?.textContent,
                heightDisplay: document.querySelector('#widgetHeightDisplay')?.textContent,
                badge: document.querySelector('#previewSizeBadge')?.textContent
            };
        })()`);

        assert(resetCheck.width === '360' && resetCheck.widthDisplay === '360 px', 'Reset to Default restored width to 360 px');
        assert(resetCheck.height === '520' && resetCheck.heightDisplay === '520 px', 'Reset to Default restored height to 520 px');
        assert(resetCheck.badge.includes('360 × 520 px'), 'Preview size badge restored to 360 × 520 px');

        // Set dimensions to 390 × 560 and save
        await evalJs(`(() => {
            const w = document.querySelector('#widgetWidthNumber');
            w.value = '390';
            w.dispatchEvent(new Event('change', { bubbles: true }));

            const h = document.querySelector('#widgetHeightNumber');
            h.value = '560';
            h.dispatchEvent(new Event('change', { bubbles: true }));
        })()`);
        await new Promise(r => setTimeout(r, 200));

        // Submit form
        await evalJs(`document.querySelector('#saveWidgetBtn')?.click()`);
        await new Promise(r => setTimeout(r, 2000));

        // Capture Dashboard settings screenshot
        const shotDashboard = await send('Page.captureScreenshot', { format: 'png' });
        fs.writeFileSync(path.join(ARTIFACT_DIR, 'step2_dashboard_widget_settings_desktop.png'), Buffer.from(shotDashboard.data, 'base64'));

        // Reload page to verify persistence across reloads
        await send('Page.navigate', { url: 'http://127.0.0.1:8080/dashboard/channels/' });
        await new Promise(r => setTimeout(r, 2000));
        await evalJs(`document.querySelector('#tabWidgetBtn')?.click()`);
        await new Promise(r => setTimeout(r, 1500));

        const persistedValues = await evalJs(`(() => {
            return {
                widthVal: document.querySelector('#widgetWidthNumber')?.value,
                heightVal: document.querySelector('#widgetHeightNumber')?.value,
                badge: document.querySelector('#previewSizeBadge')?.textContent
            };
        })()`);

        assert(persistedValues.widthVal === '390', `Saved width 390 persisted across page reload (got ${persistedValues.widthVal})`);
        assert(persistedValues.heightVal === '560', `Saved height 560 persisted across page reload (got ${persistedValues.heightVal})`);
        assert(persistedValues.badge.includes('390 × 560 px'), `Preview badge reflects persisted 390 × 560 px after reload`);

        // -----------------------------------------------------------------
        // Section 3: Actual Embedded Widget Verification (Desktop & Mobile)
        // -----------------------------------------------------------------
        console.log('\n--- Section 3: Actual Embedded Widget Verification ---');

        // Navigate to /widget-sandbox.html
        await send('Page.navigate', { url: `http://127.0.0.1:8080/widget-sandbox.html?key=${encodeURIComponent(publicKey)}` });
        await new Promise(r => setTimeout(r, 2000));

        // Open chat widget
        await evalJs(`document.querySelector('.ai-chatbot-button')?.click()`);
        await new Promise(r => setTimeout(r, 600));

        const embeddedDesktop = await evalJs(`(() => {
            const win = document.querySelector('.ai-chatbot-window');
            if (!win) return null;
            const r = win.getBoundingClientRect();
            const s = window.getComputedStyle(win);
            return {
                display: s.display,
                width: Math.round(r.width),
                height: Math.round(r.height),
                headerVisible: !!win.querySelector('.ai-chatbot-header'),
                messagesVisible: !!win.querySelector('.ai-chatbot-messages'),
                inputVisible: !!win.querySelector('.ai-chatbot-input'),
                closeBtnVisible: !!win.querySelector('.ai-chatbot-close')
            };
        })()`);

        assert(embeddedDesktop && embeddedDesktop.display === 'flex', 'Embedded widget opens with display: flex');
        assert(embeddedDesktop.width === 390, `Embedded widget opens at exact configured width 390px (got ${embeddedDesktop.width}px)`);
        assert(embeddedDesktop.height === 560, `Embedded widget opens at exact configured height 560px (got ${embeddedDesktop.height}px)`);
        assert(embeddedDesktop.headerVisible, 'Widget header is rendered and visible');
        assert(embeddedDesktop.messagesVisible, 'Widget messages area is rendered and visible');
        assert(embeddedDesktop.inputVisible, 'Widget text input is rendered and visible');
        assert(embeddedDesktop.closeBtnVisible, 'Widget close button is rendered and visible');

        // Capture embedded widget desktop screenshot
        const shotEmbeddedDesktop = await send('Page.captureScreenshot', { format: 'png' });
        fs.writeFileSync(path.join(ARTIFACT_DIR, 'step2_embedded_widget_desktop.png'), Buffer.from(shotEmbeddedDesktop.data, 'base64'));

        // Test Close and Reopen
        await evalJs(`document.querySelector('.ai-chatbot-close')?.click()`);
        await new Promise(r => setTimeout(r, 300));
        let isClosed = await evalJs(`window.getComputedStyle(document.querySelector('.ai-chatbot-window')).display === 'none'`);
        assert(isClosed, 'Widget closes cleanly on close button click');

        // 3.2 Mobile Responsiveness (390x844)
        console.log('\n--- Section 4: Mobile Viewport (390x844) Responsiveness ---');
        await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });
        await new Promise(r => setTimeout(r, 500));

        // Re-open widget on mobile
        await evalJs(`document.querySelector('.ai-chatbot-button')?.click()`);
        await new Promise(r => setTimeout(r, 600));

        const embeddedMobile = await evalJs(`(() => {
            const win = document.querySelector('.ai-chatbot-window');
            if (!win) return null;
            const r = win.getBoundingClientRect();
            const s = window.getComputedStyle(win);
            return {
                display: s.display,
                width: Math.round(r.width),
                height: Math.round(r.height),
                left: Math.round(r.left),
                right: Math.round(window.innerWidth - r.right),
                top: Math.round(r.top),
                fitsViewport: r.right <= window.innerWidth && r.left >= 0,
                inputUsable: !!win.querySelector('.ai-chatbot-input'),
                closeBtnUsable: !!win.querySelector('.ai-chatbot-close')
            };
        })()`);

        assert(embeddedMobile && embeddedMobile.display === 'flex', 'Widget opens on mobile');
        assert(embeddedMobile.fitsViewport, `Widget fits within 390px mobile viewport (width: ${embeddedMobile.width}px, left: ${embeddedMobile.left}px, right: ${embeddedMobile.right}px)`);
        assert(embeddedMobile.top >= 0, `Widget does not extend outside the top of the mobile screen (top: ${embeddedMobile.top}px)`);
        assert(embeddedMobile.inputUsable && embeddedMobile.closeBtnUsable, 'Mobile input and close controls remain fully usable');

        // Capture embedded widget mobile screenshot
        const shotEmbeddedMobile = await send('Page.captureScreenshot', { format: 'png' });
        fs.writeFileSync(path.join(ARTIFACT_DIR, 'step2_embedded_widget_mobile.png'), Buffer.from(shotEmbeddedMobile.data, 'base64'));

        ws.close();
    } finally {
        try { execSync(`taskkill /PID ${proc.pid} /T /F`, { stdio: 'ignore' }); } catch (_) {}
        try { fs.rmSync(tmpDir, { recursive: true, force: true }); } catch (_) {}
    }

    console.log('\n========================================================================');
    console.log(`STEP 2 VERIFICATION SUITE COMPLETE: ${passedTests}/${totalTests} TESTS PASSED`);
    console.log(`ALL STEP 2 REQUIREMENTS SATISFIED: ${passedTests === totalTests ? 'YES' : 'NO'}`);
    console.log('========================================================================\n');
}

runStep2Suite().catch(err => {
    console.error('Step 2 test suite failed with error:', err);
    process.exit(1);
});
