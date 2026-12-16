/**
 * Phase 5 Verification Suite:
 * 1. Omnichannel Connectors (WhatsApp & Telegram)
 * 2. Channel Configuration CRUD (/api/channels/config.php)
 * 3. Channel Status Updates in Overview (/api/channels/)
 * 4. WhatsApp Webhook Hub Verification & Security
 * 5. Telegram Webhook Handling & Resiliency
 * 6. Channel Disconnection & Cleanup
 */

const http = require('http');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8080';
const TEST_EMAIL = process.env.OMNICHANNEL_TEST_EMAIL || '';
const TEST_PASSWORD = process.env.OMNICHANNEL_TEST_PASSWORD || '';

function request(path, options = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(path, BASE_URL);
        const headers = Object.assign({}, options.headers || {});
        let body = null;

        if (options.body) {
            body = typeof options.body === 'string' ? options.body : JSON.stringify(options.body);
            if (!headers['Content-Type']) {
                headers['Content-Type'] = 'application/json';
            }
            headers['Content-Length'] = Buffer.byteLength(body);
        }

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method: options.method || 'GET',
            headers: headers
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(resBody); } catch (e) {}
                resolve({
                    statusCode: res.statusCode,
                    headers: res.headers,
                    cookies: res.headers['set-cookie'] || [],
                    body: resBody,
                    json: json
                });
            });
        });

        req.on('error', reject);
        if (body) req.write(body);
        req.end();
    });
}

function extractCookie(res, cookieName) {
    const raw = res.cookies.find(c => c.startsWith(`${cookieName}=`));
    if (!raw) return null;
    return raw.split(';')[0];
}

async function runTests() {
    console.log('================================================================');
    console.log('PHASE 5: OMNICHANNEL CONNECTORS & CONFIGURATION VERIFICATION');
    console.log('================================================================\n');

    let total = 0;
    let passed = 0;

    function assert(name, condition, details = '') {
        total++;
        if (condition) {
            passed++;
            console.log(`  [PASS] Test ${total}: ${name}`);
        } else {
            console.error(`  [FAIL] Test ${total}: ${name} ${details}`);
        }
    }

    // 1. Login as Tenant Owner (environment-provided dedicated test credentials)
    console.log('[1/6] Authenticating as Tenant Owner...');
    if (!TEST_EMAIL || !TEST_PASSWORD) {
        throw new Error('OMNICHANNEL_TEST_EMAIL and OMNICHANNEL_TEST_PASSWORD environment variables are required.');
    }

    const loginRes = await request('/api/auth/login.php', {
        method: 'POST',
        body: {
            email: TEST_EMAIL,
            password: TEST_PASSWORD
        }
    });

    const saasCookie = extractCookie(loginRes, 'monkitx_saas_session') || extractCookie(loginRes, 'PHPSESSID');
    assert('Tenant Login Successful', loginRes.statusCode === 200 && saasCookie !== null);

    let csrfToken = '';
    if (saasCookie) {
        const sessRes = await request('/api/auth/session.php', {
            headers: { 'Cookie': saasCookie }
        });
        csrfToken = sessRes.json?.csrf_token || '';
    }

    const authHeaders = {
        'Cookie': saasCookie || '',
        'X-CSRF-Token': csrfToken
    };

    // 2. Fetch Active Agents to get a valid bot_id
    console.log('\n[2/6] Fetching Available AI Agents...');
    const agentsRes = await request('/api/agents/', { headers: authHeaders });
    assert('Fetched AI Agents successfully', agentsRes.statusCode === 200 && agentsRes.json?.success === true);
    const botId = agentsRes.json?.agents?.[0]?.id || agentsRes.json?.bots?.[0]?.id || agentsRes.json?.data?.[0]?.id || 0;
    console.log(`       Using Bot ID: ${botId}`);

    // 3. Channels Overview contains supported channels
    console.log('\n[3/6] Inspecting Channels Overview API...');
    const overviewRes = await request('/api/channels/', { headers: authHeaders });
    assert('Channels Overview returned 200', overviewRes.statusCode === 200 && overviewRes.json?.success === true);

    const channels = overviewRes.json?.channels || [];
    const waChannel = channels.find(c => c.id === 'whatsapp');
    const tgChannel = channels.find(c => c.id === 'telegram');

    assert('WhatsApp channel is supported', waChannel && waChannel.is_supported === true);
    assert('Telegram channel is supported', tgChannel && tgChannel.is_supported === true);

    // 4. Configure WhatsApp and Telegram
    console.log('\n[4/6] Testing Channel Configuration CRUD...');
    const waVerifySecret = 'wa_sec_test_' + Date.now();
    const configWaRes = await request('/api/channels/config.php', {
        method: 'POST',
        headers: authHeaders,
        body: {
            channel_type: 'whatsapp',
            bot_id: botId,
            credentials: {
                phone_number_id: '10987654321',
                access_token: 'EAABtest_token_whatsapp_super_secret_9988',
                verify_token: waVerifySecret
            }
        }
    });
    assert('WhatsApp Configured Successfully', configWaRes.statusCode === 200 && configWaRes.json?.success === true);

    const tgSecretToken = 'tg_sec_omni_' + Date.now();
    const configTgRes = await request('/api/channels/config.php', {
        method: 'POST',
        headers: authHeaders,
        body: {
            channel_type: 'telegram',
            bot_id: botId,
            credentials: {
                bot_token: 'mock_123456789:ABCdefGhIJKlmNoPQRsTUVwxyZ',
                secret_token: tgSecretToken
            }
        }
    });
    assert('Telegram Configured Successfully', configTgRes.statusCode === 200 && configTgRes.json?.success === true);

    // Verify GET /api/channels/config.php masks tokens
    const getConfigsRes = await request('/api/channels/config.php', { headers: authHeaders });
    assert('Fetched Channel Configurations', getConfigsRes.statusCode === 200 && getConfigsRes.json?.success === true);

    const configs = getConfigsRes.json?.configurations || {};
    assert('WhatsApp Configuration saved in DB', configs.whatsapp && configs.whatsapp.bot_id === botId);
    assert('WhatsApp Access Token is masked', configs.whatsapp?.credentials?.access_token === undefined && !!configs.whatsapp?.credentials?.access_token_masked);
    assert('Telegram Bot Token and secret token are masked', configs.telegram?.credentials?.bot_token === undefined && configs.telegram?.credentials?.secret_token === undefined && !!configs.telegram?.credentials?.bot_token_masked);

    // Verify GET /api/channels/ shows status 'active'
    const updatedOverview = await request('/api/channels/', { headers: authHeaders });
    const waUpdated = updatedOverview.json?.channels?.find(c => c.id === 'whatsapp');
    const tgUpdated = updatedOverview.json?.channels?.find(c => c.id === 'telegram');
    assert('Channels Overview shows WhatsApp is active', waUpdated?.status === 'active' && waUpdated?.is_connected === true);
    assert('Channels Overview shows Telegram is active', tgUpdated?.status === 'active' && tgUpdated?.is_connected === true);

    // 5. WhatsApp & Telegram Webhook Tests
    console.log('\n[5/6] Testing Webhook Endpoints...');
    // WhatsApp Meta Hub verification with valid token
    const waHubValid = await request(`/api/channels/whatsapp/webhook.php?hub.mode=subscribe&hub.verify_token=${encodeURIComponent(waVerifySecret)}&hub.challenge=challenge_token_8899`);
    assert('WhatsApp Hub Verification responds with challenge on valid token', waHubValid.statusCode === 200 && waHubValid.body === 'challenge_token_8899');

    // WhatsApp Meta Hub verification with invalid token
    const waHubInvalid = await request('/api/channels/whatsapp/webhook.php?hub.mode=subscribe&hub.verify_token=wrong_token&hub.challenge=challenge_token_8899');
    assert('WhatsApp Hub Verification rejects invalid token with 403', waHubInvalid.statusCode === 403);

    // Telegram Webhook pre-parse secret-token enforcement & authenticated empty update handling (SEC-05)
    const tgUnauth = await request('/api/channels/telegram/webhook.php', {
        method: 'POST',
        body: { update_id: 12345 }
    });
    const tgWrongSecret = await request('/api/channels/telegram/webhook.php', {
        method: 'POST',
        headers: { 'X-Telegram-Bot-Api-Secret-Token': 'wrong_tg_secret' },
        body: { update_id: 12345 }
    });
    const tgAuthEmpty = await request('/api/channels/telegram/webhook.php', {
        method: 'POST',
        headers: { 'X-Telegram-Bot-Api-Secret-Token': tgSecretToken },
        body: { update_id: 12345 }
    });
    assert(
        'Telegram Webhook rejects missing/invalid secrets (401/403) and handles authenticated non-message updates (200)',
        tgUnauth.statusCode === 401
        && tgWrongSecret.statusCode === 403
        && tgAuthEmpty.statusCode === 200
        && (tgAuthEmpty.json?.ok === true || tgAuthEmpty.json?.status === 'ignored')
    );

    // 6. Channel Disconnect
    console.log('\n[6/6] Testing Channel Disconnection...');
    const disconnectWaRes = await request('/api/channels/config.php', {
        method: 'DELETE',
        headers: authHeaders,
        body: { channel_type: 'whatsapp' }
    });
    assert('WhatsApp Disconnected Successfully', disconnectWaRes.statusCode === 200 && disconnectWaRes.json?.success === true);

    const disconnectTgRes = await request('/api/channels/config.php', {
        method: 'DELETE',
        headers: authHeaders,
        body: { channel_type: 'telegram' }
    });
    assert('Telegram Disconnected Successfully', disconnectTgRes.statusCode === 200 && disconnectTgRes.json?.success === true);

    const postDisconnectOverview = await request('/api/channels/', { headers: authHeaders });
    const waAfter = postDisconnectOverview.json?.channels?.find(c => c.id === 'whatsapp');
    const tgAfter = postDisconnectOverview.json?.channels?.find(c => c.id === 'telegram');
    assert('WhatsApp status returned to setup_required after disconnect', waAfter?.status === 'setup_required' && waAfter?.is_connected === false);
    assert('Telegram status returned to setup_required after disconnect', tgAfter?.status === 'setup_required' && tgAfter?.is_connected === false);

    // Summary
    console.log('\n================================================================');
    console.log(`PHASE 5 RESULTS: ${passed}/${total} PASSED (${Math.round((passed / total) * 100)}%)`);
    console.log('================================================================');

    if (passed === total) {
        process.exit(0);
    } else {
        process.exit(1);
    }
}

runTests().catch(err => {
    console.error('Test execution error:', err);
    process.exit(1);
});

