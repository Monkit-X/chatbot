const fs = require('fs');
const path = require('path');
const http = require('http');
const { spawn, execSync } = require('child_process');

const EDGE_PATH = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const BASE_URL = 'http://127.0.0.1:8080';

function queryDb(sql) {
    const singleLine = sql.replace(/\r?\n\s*/g, ' ').trim();
    const escapedSql = singleLine.replace(/"/g, '\\"');
    return execSync(`docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escapedSql}"`, { encoding: 'utf8' }).trim();
}
function execDb(sql) {
    const singleLine = sql.replace(/\r?\n\s*/g, ' ').trim();
    const escapedSql = singleLine.replace(/"/g, '\\"');
    execSync(`docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escapedSql}"`, { stdio: 'ignore' });
}

async function run() {
    const ts = Date.now();
    const orgName = 'Audit Org ' + ts;
    const userEmail = 'audit_' + ts + '@example.com';
    const userPass = 'Password123!';
    const hash = '$2y$10$kXy.P1ojPmnHoRBrsCtlnutNWhBLkFxiK2Ofzx.qv0MhNGAtHbXmm'; // Password123!

    execDb(`INSERT INTO organizations (name, slug, status, trial_used, onboarding_completed, created_at, updated_at) VALUES ('${orgName}', 'audit-${ts}', 'active', 1, 1, NOW(), NOW());`);
    const orgId = queryDb(`SELECT id FROM organizations WHERE slug = 'audit-${ts}';`).split('\n')[1].trim();

    execDb(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('Audit User', '${userEmail}', '${hash}', 'active', NOW(), NOW(), NOW());`);
    const userId = queryDb(`SELECT id FROM users WHERE email = '${userEmail}';`).split('\n')[1].trim();

    execDb(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${orgId}, ${userId}, 1, NOW(), NOW());`);
    execDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, status, billing_cycle, current_period_end) VALUES (${orgId}, 2, 'expired', 'monthly', DATE_SUB(NOW(), INTERVAL 2 DAY));`);

    // Login via curl to get cookie
    const loginPayload = JSON.stringify({ email: userEmail, password: userPass });
    const curlCmd = `curl -s -i -X POST -H "Content-Type: application/json" -d "${loginPayload.replace(/"/g, '\\"')}" ${BASE_URL}/api/auth/login.php`;
    const curlOut = execSync(curlCmd, { encoding: 'utf8' });
    const cookieMatch = curlOut.match(/Set-Cookie:\s*([^;]+)/i);
    const cookieHeader = cookieMatch ? cookieMatch[1] : '';

    // Launch Edge CDP
    const userDataDir = path.join(process.env.TEMP || 'C:\\temp', 'edge-audit-' + ts);
    const edgeProcess = spawn(EDGE_PATH, [
        '--remote-debugging-port=9222',
        '--headless=new',
        '--no-first-run',
        '--no-default-browser-check',
        '--disable-gpu',
        '--window-size=1440,900',
        `--user-data-dir=${userDataDir}`,
        'about:blank'
    ], { stdio: 'ignore' });

    await new Promise(r => setTimeout(r, 2000));

    let targets = null;
    for (let i = 0; i < 10; i++) {
        try {
            targets = await new Promise((res, rej) => {
                http.get('http://127.0.0.1:9222/json', resp => {
                    let data = '';
                    resp.on('data', c => data += c);
                    resp.on('end', () => res(JSON.parse(data)));
                }).on('error', rej);
            });
            if (targets && targets.length > 0) break;
        } catch (_) {
            await new Promise(r => setTimeout(r, 500));
        }
    }

    const pageTarget = targets.find(t => t.type === 'page') || targets[0];
    const ws = new WebSocket(pageTarget.webSocketDebuggerUrl);

    let idCounter = 1;
    const pending = new Map();
    const consoleLogs = [];
    const networkRequests = [];

    await new Promise(res => ws.addEventListener('open', res));
    ws.addEventListener('message', ev => {
        const msg = JSON.parse(ev.data);
        if (msg.method === 'Runtime.consoleAPICalled') {
            consoleLogs.push({ type: msg.params.type, args: msg.params.args.map(a => a.value || a.description) });
        }
        if (msg.method === 'Network.requestWillBeSent') {
            networkRequests.push({ url: msg.params.request.url, method: msg.params.request.method });
        }
        if (msg.id && pending.has(msg.id)) {
            const { resolve, reject } = pending.get(msg.id);
            pending.delete(msg.id);
            if (msg.error) reject(new Error(msg.error.message));
            else resolve(msg.result);
        }
    });

    function send(method, params = {}) {
        return new Promise((resolve, reject) => {
            const id = idCounter++;
            pending.set(id, { resolve, reject });
            ws.send(JSON.stringify({ id, method, params }));
        });
    }

    await send('Page.enable');
    await send('Runtime.enable');
    await send('Network.enable');

    const [cName, cVal] = cookieHeader.split('=');
    await send('Network.setCookie', { name: cName, value: cVal, domain: '127.0.0.1', path: '/' });

    await send('Page.navigate', { url: BASE_URL + '/dashboard/billing/?reason=expired' });
    await new Promise(r => setTimeout(r, 2000));

    const checkRzp = await send('Runtime.evaluate', {
        expression: 'typeof Razorpay',
        returnByValue: true
    });
    console.log('1. typeof Razorpay on page:', checkRzp.result.value);

    // Wait for plan buttons to be rendered
    console.log('2. Waiting for mandatoryPlanBtns...');
    for (let i = 0; i < 20; i++) {
        const hasBtns = await send('Runtime.evaluate', {
            expression: `document.querySelectorAll('#mandatoryPlansGrid .mandatory-plan-btn').length > 0`,
            returnByValue: true
        });
        if (hasBtns.result.value) break;
        await new Promise(r => setTimeout(r, 200));
    }

    console.log('2b. Clicking "Select Pro" in mandatoryPlansGrid...');
    const clickSuccess = await send('Runtime.evaluate', {
        expression: `(() => {
            const btn = Array.from(document.querySelectorAll('#mandatoryPlansGrid .mandatory-plan-btn')).find(b => b.textContent.includes('Pro'));
            if (!btn) return 'BUTTON_NOT_FOUND';
            btn.click();
            return 'BUTTON_CLICKED: ' + btn.textContent.trim();
        })()`,
        returnByValue: true
    });
    console.log('2c. Click execution:', clickSuccess.result.value);
    await new Promise(r => setTimeout(r, 500));

    const modalState = await send('Runtime.evaluate', {
        expression: `(() => {
            const m = document.getElementById('checkoutModal');
            return {
                display: m ? m.style.display : null,
                planTitle: document.getElementById('checkoutPlanName')?.textContent,
                amount: document.getElementById('checkoutAmountVal')?.textContent,
                proceedBtn: document.getElementById('btnProceedRazorpay')?.textContent
            };
        })()`,
        returnByValue: true
    });
    console.log('3. checkoutModal state after clicking Select Pro:', modalState.result.value);

    const centerCheck = await send('Runtime.evaluate', {
        expression: `(() => {
            const el = document.elementFromPoint(window.innerWidth / 2, window.innerHeight / 2);
            return {
                tag: el.tagName,
                id: el.id,
                className: el.className,
                parentModalId: el.closest('.modal-backdrop')?.id
            };
        })()`,
        returnByValue: true
    });
    console.log('3b. Element at center of screen:', centerCheck.result.value);

    // Now click Proceed to Razorpay Checkout
    console.log('4. Clicking "#btnProceedRazorpay"...');
    await send('Runtime.evaluate', {
        expression: `document.getElementById('btnProceedRazorpay')?.click()`
    });
    await new Promise(r => setTimeout(r, 2000));

    const postProceedState = await send('Runtime.evaluate', {
        expression: `(() => {
            const rzpFrames = Array.from(document.querySelectorAll('iframe.razorpay-checkout-frame, iframe[name^="rzp_"]')).length;
            const rzpContainers = Array.from(document.querySelectorAll('.razorpay-container')).length;
            const checkoutDisplay = document.getElementById('checkoutModal')?.style.display;
            const errorEl = document.getElementById('checkoutModalError');
            return {
                rzpFrames,
                rzpContainers,
                checkoutDisplay,
                errorVisible: errorEl ? errorEl.style.display !== 'none' : false,
                errorText: errorEl ? errorEl.textContent : null
            };
        })()`,
        returnByValue: true
    });
    console.log('5. State after clicking Proceed:', postProceedState.result.value);
    console.log('6. Recent network requests:', networkRequests.slice(-10));
    console.log('7. Console logs:', consoleLogs);

    ws.close();
    edgeProcess.kill();
}

run().catch(console.error);
