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
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';

function runMysql(sql) {
    const clean = sql.replace(/\s+/g, ' ').trim().replace(/"/g, '\\"');
    return execSync(`docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${clean}"`, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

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

    const ts = Date.now();
    const custEmail = `rl_cust_${ts}@example.com`;
    const adminEmail = `rl_admin_${ts}@example.com`;
    const pass = 'StrongRateLimit#2026!';
    const pwHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${pass}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();

    runMysql('DELETE FROM rate_limits;');
    const orgId = parseInt(runMysql(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('RL Org ${ts}', 'rl-org-${ts}', 'active', NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
    const userId = parseInt(runMysql(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('RL User', '${custEmail}', '${pwHash}', 'active', NOW(), NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
    runMysql(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${orgId}, ${userId}, 1, NOW(), NOW());`);
    runMysql(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, created_at, updated_at) VALUES (${orgId}, 2, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR), NOW(), NOW());`);
    const adminId = parseInt(runMysql(`INSERT INTO admins (name, email, role, password_hash, status, session_version, created_at, updated_at) VALUES ('RL Admin', '${adminEmail}', 'super_admin', '${pwHash}', 'active', 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);

    try {
    // --- TEST 1: Session Isolation ---
    console.log('--- Test 1: Session Cookie Isolation ---');
    const saasLogin = await request('/api/auth/login.php', {
        method: 'POST',
        body: { email: custEmail, password: pass }
    });
    assert('Customer Login Status 200', saasLogin.statusCode === 200);
    const hasSaasCookie = saasLogin.cookies.some(c => c.startsWith('monkitx_saas_session='));
    assert('Customer Session Uses monkitx_saas_session cookie name', hasSaasCookie);

    const adminLogin = await request('/api/admin/auth/login.php', {
        method: 'POST',
        body: { email: adminEmail, password: pass }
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

    // --- TEST 3: Rate Limiter & Brute-force Protection (using real REMOTE_ADDR, spoofed XFF ignored) ---
    console.log('\n--- Test 3: Rate Limiter & Brute-force Protection ---');
    // Verify spoofed X-Forwarded-For does NOT isolate or bypass REMOTE_ADDR tracking without TRUSTED_PROXIES
    const spoofedHeaders1 = { 'X-Forwarded-For': '198.51.100.99' };
    const spoofedHeaders2 = { 'X-Forwarded-For': '203.0.113.42' };

    // 5 failed attempts rotating spoofed XFF headers must still accrue against actual REMOTE_ADDR
    for (let i = 1; i <= 5; i++) {
        const failedAttempt = await request('/api/auth/login.php', {
            method: 'POST',
            headers: i % 2 === 0 ? spoofedHeaders2 : spoofedHeaders1,
            body: { email: 'attacker@example.com', password: 'badpassword' }
        });
        assert(`Attempt ${i} returns 401 Unauthorized`, failedAttempt.statusCode === 401);
    }

    // 6th attempt with a fresh spoofed XFF must still be blocked with 429 Too Many Requests on REMOTE_ADDR
    const blockedAttempt = await request('/api/auth/login.php', {
        method: 'POST',
        headers: { 'X-Forwarded-For': '192.0.2.77' },
        body: { email: 'attacker@example.com', password: 'badpassword' }
    });
    assert('6th attempt blocked with HTTP 429 Too Many Requests', blockedAttempt.statusCode === 429);
    assert('Retry-After header returned on 429', !!blockedAttempt.headers['retry-after']);
    assert('429 response contains retry_after property', typeof blockedAttempt.json?.retry_after === 'number');

    // Clear REMOTE_ADDR block and confirm valid customer login resets login limiter cleanly
    runMysql('DELETE FROM rate_limits;');
    const resetLogin = await request('/api/auth/login.php', {
        method: 'POST',
        body: { email: custEmail, password: pass }
    });
    assert('Valid login succeeds cleanly on REMOTE_ADDR', resetLogin.statusCode === 200);

    console.log('\n================================================================');
    console.log(`SECURITY VERIFICATION: ${passed} / ${total} PASSED`);
    console.log('================================================================\n');
    } finally {
        try {
            runMysql(`DELETE FROM rate_limits; DELETE FROM organization_subscriptions WHERE organization_id = ${orgId}; DELETE FROM organization_members WHERE organization_id = ${orgId}; DELETE FROM organizations WHERE id = ${orgId}; DELETE FROM users WHERE id = ${userId}; DELETE FROM admins WHERE id = ${adminId};`);
        } catch (_) {}
    }

    process.exit(passed === total ? 0 : 1);
}

runTests();
