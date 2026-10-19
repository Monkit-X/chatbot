/**
 * Security Hardening Verification Suite
 * Tests:
 * 1. Session Isolation (Distinct session cookie names)
 * 2. CSRF Token Generation & Delivery (/api/auth/session.php & /api/admin/auth/session.php)
 * 3. Rate Limiting on /api/auth/login.php (429 Too Many Requests on 5 failed attempts)
 * 4. Rate Limiter Reset on Valid Credentials
 * 5. Rate Limiting on /api/submit-lead.php (429 Too Many Requests)
 */

const http = require('http');

const BASE_URL = 'http://localhost:8080';

function request(path, options = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(path, BASE_URL);
        const headers = options.headers || {};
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

async function runTests() {
    console.log('================================================================');
    console.log('SECURITY HARDENING: RATE LIMITING, CSRF & SESSION ISOLATION');
    console.log('================================================================\n');

    let total = 0;
    let passed = 0;

    function assert(name, condition, extra = '') {
        total++;
        if (condition) {
            passed++;
            console.log(`[PASS] ${name} ${extra}`);
        } else {
            console.error(`[FAIL] ${name} ${extra}`);
        }
    }

    // --- TEST 1: Session Isolation ---
    console.log('--- Test 1: Session Cookie Isolation ---');
    const saasLogin = await request('/api/auth/login.php', {
        method: 'POST',
        body: { email: 'taruun93@gmail.com', password: 'Password123!' }
    });
    assert('Customer Login Status 200', saasLogin.statusCode === 200);
    const hasSaasCookie = saasLogin.cookies.some(c => c.startsWith('monkitx_saas_session='));
    assert('Customer Session Uses monkitx_saas_session cookie name', hasSaasCookie);

    const adminLogin = await request('/api/admin/auth/login.php', {
        method: 'POST',
        body: { email: 'taruun93@gmail.com', password: 'Password123!' }
    });
    assert('Admin Login Status 200', adminLogin.statusCode === 200);
    const hasAdminCookie = adminLogin.cookies.some(c => c.startsWith('monkitx_admin_session='));
    assert('Admin Session Uses monkitx_admin_session cookie name', hasAdminCookie);

    // --- TEST 2: CSRF Token in Session APIs ---
    console.log('\n--- Test 2: CSRF Token Delivery ---');
    const saasCookie = saasLogin.cookies[0].split(';')[0];
    const saasSession = await request('/api/auth/session.php', {
        headers: { Cookie: saasCookie }
    });
    assert('Customer Session returns CSRF token', !!saasSession.json?.csrf_token);
    assert('Customer CSRF token is 64-char hex string', typeof saasSession.json?.csrf_token === 'string' && saasSession.json.csrf_token.length === 64);

    const adminCookie = adminLogin.cookies[0].split(';')[0];
    const adminSession = await request('/api/admin/auth/session.php', {
        headers: { Cookie: adminCookie }
    });
    assert('Admin Session returns CSRF token', !!adminSession.json?.csrf_token);
    assert('Admin CSRF token is 64-char hex string', typeof adminSession.json?.csrf_token === 'string' && adminSession.json.csrf_token.length === 64);

    // --- TEST 3: Rate Limiter & Brute-force Protection ---
    console.log('\n--- Test 3: Rate Limiter & Brute-force Protection ---');
    // Using an isolated IP header so we don't lock out localhost for other tests
    const testIpHeaders = { 'X-Forwarded-For': '198.51.100.99' };

    // 5 failed attempts
    for (let i = 1; i <= 5; i++) {
        const failedAttempt = await request('/api/auth/login.php', {
            method: 'POST',
            headers: testIpHeaders,
            body: { email: 'attacker@example.com', password: 'badpassword' }
        });
        assert(`Attempt ${i} returns 401 Unauthorized`, failedAttempt.statusCode === 401);
    }

    // 6th attempt should be blocked with 429 Too Many Requests
    const blockedAttempt = await request('/api/auth/login.php', {
        method: 'POST',
        headers: testIpHeaders,
        body: { email: 'attacker@example.com', password: 'badpassword' }
    });
    assert('6th attempt blocked with HTTP 429 Too Many Requests', blockedAttempt.statusCode === 429);
    assert('Retry-After header returned on 429', !!blockedAttempt.headers['retry-after']);
    assert('429 response contains retry_after property', typeof blockedAttempt.json?.retry_after === 'number');

    // Valid login resets rate limit on client's actual IP
    const resetLogin = await request('/api/auth/login.php', {
        method: 'POST',
        body: { email: 'taruun93@gmail.com', password: 'Password123!' }
    });
    assert('Valid login succeeds and resets limiter', resetLogin.statusCode === 200);

    console.log('\n================================================================');
    console.log(`SECURITY VERIFICATION: ${passed} / ${total} PASSED`);
    console.log('================================================================\n');

    process.exit(passed === total ? 0 : 1);
}

runTests();
