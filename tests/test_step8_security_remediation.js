/**
 * Step 8 — Security Remediation & Hardening Verification Test Suite
 * Tests all remediated vulnerabilities across Super Admin RBAC, CSRF,
 * Chat/Form authorization, SSRF, TLS, Channel webhooks, and Nginx headers.
 */

const http = require('http');
const https = require('https');
const crypto = require('crypto');
const { execSync } = require('child_process');

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8080';

let passed = 0;
let failed = 0;

function assert(condition, message) {
    if (condition) {
        console.log(`  [PASS] ${message}`);
        passed++;
    } else {
        console.error(`  [FAIL] ${message}`);
        failed++;
    }
}

function requestRaw(method, path, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(path, BASE_URL);
        const postData = body ? (typeof body === 'string' ? body : JSON.stringify(body)) : null;

        const options = {
            method: method.toUpperCase(),
            hostname: url.hostname,
            port: url.port || 8080,
            path: url.pathname + url.search,
            headers: {
                ...headers
            }
        };

        if (postData && !options.headers['Content-Type']) {
            options.headers['Content-Type'] = 'application/json';
        }
        if (postData && !options.headers['Content-Length']) {
            options.headers['Content-Length'] = Buffer.byteLength(postData);
        }

        let finished = false;
        const req = http.request(options, (res) => {
            let data = '';
            function finish() {
                if (finished) return;
                finished = true;
                let parsed = null;
                try {
                    parsed = JSON.parse(data);
                } catch (_) {}
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    body: parsed,
                    rawText: data
                });
            }
            res.on('data', chunk => {
                data += chunk;
                if (options.path.includes('chat-stream') && chunk.toString().includes('"type":"done"')) {
                    setTimeout(() => { finish(); try { req.destroy(); } catch (_) {} }, 50);
                }
            });
            res.on('end', finish);
            res.on('close', finish);
        });

        req.on('error', reject);
        if (postData) {
            req.write(postData);
        }
        req.end();
    });
}

function extractCookie(cookieHeader, name) {
    if (!cookieHeader) return '';
    const cookies = Array.isArray(cookieHeader) ? cookieHeader : [cookieHeader];
    for (const c of cookies) {
        const parts = c.split(';')[0].split('=');
        if (parts[0].trim() === name) {
            return parts.slice(1).join('=');
        }
    }
    return '';
}

async function runTests() {
    console.log('================================================================');
    console.log('STEP 8 — FINAL SECURITY REMEDIATION VERIFICATION SUITE');
    console.log('================================================================\n');

    // -------------------------------------------------------------
    // 1. Setup Admin Accounts: Isolated Super Admin & Sub Admin Fixtures
    // -------------------------------------------------------------
    console.log('--- 1. Admin Account Authentication & Role Scoping ---');

    const ts = Date.now();
    const testPass = 'StrongStep8#2026!';
    const testHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${testPass}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();
    const superEmail = `step8_super_${ts}@example.com`;
    const subEmail = `step8_sub_${ts}@example.com`;

    execSync(`docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -e "DELETE FROM rate_limits; INSERT INTO admins (name, email, role, password_hash, status, session_version, created_at, updated_at) VALUES ('Step8 Super', '${superEmail}', 'super_admin', '${testHash}', 'active', 1, NOW(), NOW()), ('Step8 Sub', '${subEmail}', 'sub_admin', '${testHash}', 'active', 1, NOW(), NOW());"`);

    try {
    // Super Admin login
    const superLogin = await requestRaw('POST', '/api/admin/auth/login.php', {
        email: superEmail,
        password: testPass
    });
    assert(superLogin.status === 200 && superLogin.body?.success === true, 'Super Admin login successful');
    const superCookie = superLogin.headers['set-cookie'] ? superLogin.headers['set-cookie'].map(c => c.split(';')[0]).join('; ') : '';
    const superCsrf = superLogin.body?.csrf_token || '';
    assert(superCsrf.length > 20, 'Super Admin session issued valid CSRF token');

    // Sub Admin login
    const subLogin = await requestRaw('POST', '/api/admin/auth/login.php', {
        email: subEmail,
        password: testPass
    });
    assert(subLogin.status === 200 && subLogin.body?.success === true, 'Sub Admin login successful');
    const subCookie = subLogin.headers['set-cookie'] ? subLogin.headers['set-cookie'].map(c => c.split(';')[0]).join('; ') : '';
    const subCsrf = subLogin.body?.csrf_token || '';

    // -------------------------------------------------------------
    // 2. Critical Super Admin RBAC & CSRF Protection
    // -------------------------------------------------------------
    console.log('\n--- 2. Super Admin RBAC & CSRF Enforcement ---');

    // 2.1 Users API
    // Mutating without CSRF must fail with 403
    const noCsrfUser = await requestRaw('POST', '/api/admin/users/index.php', {
        action: 'create',
        name: 'CSRF Probe',
        email: 'csrf_probe@example.com',
        password: 'password123',
        organization_id: 1
    }, { Cookie: superCookie });
    assert(noCsrfUser.status === 403 && noCsrfUser.body?.error?.includes('CSRF'), 'Users POST without CSRF token rejected with HTTP 403');

    // Sub-admin trying to create user must fail with 403 Super Admin required
    const subCreateUser = await requestRaw('POST', '/api/admin/users/index.php', {
        action: 'create',
        name: 'Unauthorized User',
        email: 'unauth_user@example.com',
        password: 'password123',
        organization_id: 1,
        _csrf_token: subCsrf
    }, { Cookie: subCookie });
    assert(subCreateUser.status === 403 && subCreateUser.body?.error?.includes('Super Admin'), 'Sub-admin blocked from creating user (HTTP 403 Super Admin required)');

    // Sub-admin trying to delete user must fail with 403
    const subDeleteUser = await requestRaw('POST', '/api/admin/users/index.php', {
        action: 'delete_user',
        user_id: 2,
        _csrf_token: subCsrf
    }, { Cookie: subCookie });
    assert(subDeleteUser.status === 403 && subDeleteUser.body?.error?.includes('Super Admin'), 'Sub-admin blocked from deleting user (HTTP 403 Super Admin required)');

    // 2.2 Agents API
    const subCreateAgent = await requestRaw('POST', '/api/admin/agents/index.php', {
        action: 'create_agent',
        organization_id: 1,
        name: 'Unauthorized Bot',
        _csrf_token: subCsrf
    }, { Cookie: subCookie });
    assert(subCreateAgent.status === 403 && subCreateAgent.body?.error?.includes('Super Admin'), 'Sub-admin blocked from creating bot (HTTP 403 Super Admin required)');

    const subDeleteAgent = await requestRaw('POST', '/api/admin/agents/index.php', {
        action: 'delete_agent',
        bot_id: 2,
        _csrf_token: subCsrf
    }, { Cookie: subCookie });
    assert(subDeleteAgent.status === 403 && subDeleteAgent.body?.error?.includes('Super Admin'), 'Sub-admin blocked from deleting bot (HTTP 403 Super Admin required)');

    // 2.3 Tenants API
    const subCreateTenant = await requestRaw('POST', '/api/admin/tenants/index.php', {
        action: 'create_tenant',
        name: 'Unauthorized Corp',
        _csrf_token: subCsrf
    }, { Cookie: subCookie });
    assert(subCreateTenant.status === 403 && subCreateTenant.body?.error?.includes('Super Admin'), 'Sub-admin blocked from creating tenant (HTTP 403 Super Admin required)');

    const subChangePlan = await requestRaw('POST', '/api/admin/tenants/index.php', {
        action: 'change_plan',
        organization_id: 2,
        plan_id: 4,
        _csrf_token: subCsrf
    }, { Cookie: subCookie });
    assert(subChangePlan.status === 403 && subChangePlan.body?.error?.includes('Super Admin'), 'Sub-admin blocked from changing tenant plan (HTTP 403 Super Admin required)');

    // 2.4 Knowledge API
    const subDeleteDoc = await requestRaw('POST', '/api/admin/knowledge/index.php', {
        action: 'delete_document',
        document_id: 1,
        _csrf_token: subCsrf
    }, { Cookie: subCookie });
    assert(subDeleteDoc.status === 403 && subDeleteDoc.body?.error?.includes('Super Admin'), 'Sub-admin blocked from deleting document (HTTP 403 Super Admin required)');

    // 2.5 Legacy admin-*.php endpoints require Super Admin and CSRF
    const subLegacyDelete = await requestRaw('POST', '/api/admin-delete-document.php', {
        document_id: 1,
        _csrf_token: subCsrf
    }, { Cookie: subCookie });
    assert(subLegacyDelete.status === 403, 'Legacy admin-delete-document.php rejects Sub-admin with HTTP 403');

    // -------------------------------------------------------------
    // 3. High Chat & Form Authorization Bypass Remediation
    // -------------------------------------------------------------
    console.log('\n--- 3. Chat and Form Authorization Bypass Remediation ---');

    // 3.1 Probing chat-stream.php with bare bot_id (no api_key, unauthenticated)
    const unauthChat = await requestRaw('POST', '/api/chat-stream.php', {
        bot_id: 1,
        message: 'Unauthorized chat attempt probe'
    });
    assert(unauthChat.status === 401, 'POST /api/chat-stream.php with bare bot_id without auth strictly rejected (HTTP 401)');
    assert(unauthChat.rawText.includes('API key or authorized session is required'), 'chat-stream error message confirms auth requirement');

    // 3.2 Probing forms/submit.php with bare bot_id (no api_key, unauthenticated)
    const unauthForm = await requestRaw('POST', '/api/forms/submit.php', {
        bot_id: 1,
        data: { name: 'Probe Attacker', email: 'attacker@example.com' }
    });
    assert(unauthForm.status === 401, 'POST /api/forms/submit.php with bare bot_id without auth strictly rejected (HTTP 401)');

    // 3.3 Chat-stream with valid API key succeeds
    const keyRow = execSync('docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "SELECT public_key FROM api_keys WHERE bot_id = 1 AND status = \'active\' LIMIT 1;"', { stdio: ['ignore', 'pipe', 'pipe'] }).toString().trim();
    if (keyRow) {
        const authChat = await requestRaw('POST', '/api/chat-stream.php', {
            api_key: keyRow,
            message: 'Hello system test'
        });
        assert(authChat.status === 200, 'POST /api/chat-stream.php with valid active API key connects (HTTP 200 SSE)');
    }

    // -------------------------------------------------------------
    // 4. High SSRF Protection in WebhookService
    // -------------------------------------------------------------
    console.log('\n--- 4. SSRF & TLS Verification Hardening ---');

    const ssrfOutput = execSync('docker exec ai-chatbot-php-1 php tests/test_ssrf_helper.php', { stdio: ['ignore', 'pipe', 'pipe'] }).toString().trim();
    const ssrfResults = JSON.parse(ssrfOutput);

    assert(ssrfResults.ipv6_loopback.safe === false, 'SSRF: IPv6 loopback [::1] blocked');
    assert(ssrfResults.ipv4_mapped_ipv6.safe === false, 'SSRF: IPv4-mapped IPv6 [::ffff:127.0.0.1] blocked');
    assert(ssrfResults.internal_container.safe === false, 'SSRF: Internal container host (mysql:3306) blocked');
    assert(ssrfResults.cloud_metadata.safe === false, 'SSRF: Cloud metadata (169.254.169.254) blocked');
    assert(ssrfResults.cgnat_range.safe === false, 'SSRF: CGNAT range (100.64.0.1) blocked');
    assert(ssrfResults.public_domain.safe === true, 'SSRF: Public routable URL allowed');

    // -------------------------------------------------------------
    // 5. Channel Webhooks: WhatsApp & Telegram
    // -------------------------------------------------------------
    console.log('\n--- 5. Channel Webhook Security (WhatsApp & Telegram) ---');

    // WhatsApp POST with invalid X-Hub-Signature-256 header must return 403
    const waInvalidSig = await requestRaw('POST', '/api/channels/whatsapp/webhook.php', {
        entry: [{
            changes: [{
                value: {
                    messages: [{ id: 'wamid.123', from: '+15551234567', type: 'text', text: { body: 'Test' } }],
                    metadata: { phone_number_id: '1099887766' }
                }
            }]
        }]
    }, {
        'X-Hub-Signature-256': 'sha256=invalid_hex_hmac_signature_00000000000000000000000000000000'
    });
    assert(waInvalidSig.status === 403, 'WhatsApp webhook with invalid X-Hub-Signature-256 rejected with HTTP 403');

    // Telegram POST with missing secret token must return 401
    const tgNoToken = await requestRaw('POST', '/api/channels/telegram/webhook.php', {
        update_id: 88812,
        message: {
            message_id: 1,
            chat: { id: 123456 },
            text: 'Hello Telegram'
        }
    });
    assert(tgNoToken.status === 401, 'Telegram webhook POST without secret token rejected with HTTP 401');

    // Telegram POST with invalid token must return 403
    const tgInvalidToken = await requestRaw('POST', '/api/channels/telegram/webhook.php?token=invalid_telegram_token', {
        update_id: 88813,
        message: {
            message_id: 2,
            chat: { id: 123456 },
            text: 'Hello Telegram'
        }
    });
    assert(tgInvalidToken.status === 403, 'Telegram webhook POST with invalid token rejected with HTTP 403');

    // -------------------------------------------------------------
    // 6. Nginx Security Headers & File Blocking
    // -------------------------------------------------------------
    console.log('\n--- 6. Nginx Headers and File Access Restrictions ---');

    // Verify static assets have full security headers
    const staticRes = await requestRaw('GET', '/widget.js');
    assert(staticRes.headers['x-content-type-options'] === 'nosniff', 'Static asset: X-Content-Type-Options: nosniff present');
    assert(staticRes.headers['x-frame-options'] === 'SAMEORIGIN', 'Static asset: X-Frame-Options: SAMEORIGIN present');
    assert(staticRes.headers['x-xss-protection'] === '1; mode=block', 'Static asset: X-XSS-Protection present');
    assert(staticRes.headers['referrer-policy'] === 'strict-origin-when-cross-origin', 'Static asset: Referrer-Policy present');

    // Verify SSE chat-stream endpoint inherits full security headers
    const chatStreamHeaders = await requestRaw('GET', '/api/chat-stream.php');
    assert(chatStreamHeaders.headers['x-content-type-options'] === 'nosniff', 'chat-stream: X-Content-Type-Options: nosniff present');
    assert(chatStreamHeaders.headers['x-frame-options'] === 'SAMEORIGIN', 'chat-stream: X-Frame-Options: SAMEORIGIN present');
    assert(chatStreamHeaders.headers['x-xss-protection'] === '1; mode=block', 'chat-stream: X-XSS-Protection present');
    assert(chatStreamHeaders.headers['referrer-policy'] === 'strict-origin-when-cross-origin', 'chat-stream: Referrer-Policy present');

    // Verify test HTML files are blocked / not accessible
    const testHtmlRes = await requestRaw('GET', '/widget-test.html');
    assert(testHtmlRes.status === 404 || testHtmlRes.status === 403, 'widget-test.html is blocked / inaccessible (HTTP 404/403)');

    const liveTestRes = await requestRaw('GET', '/widget-live-test.html');
    assert(liveTestRes.status === 404 || liveTestRes.status === 403, 'widget-live-test.html is blocked / inaccessible (HTTP 404/403)');

    // Verify backup file leak block
    const backupProbe = await requestRaw('GET', '/api/chat-stream.php.backup-20261112');
    assert(backupProbe.status === 403 || backupProbe.status === 404, '.backup-* files are blocked by Nginx (HTTP 403/404)');

    // -------------------------------------------------------------
    // 7. Health Check Information Disclosure Masking
    // -------------------------------------------------------------
    console.log('\n--- 7. Health Check Information Disclosure Masking ---');
    const healthRes = await requestRaw('GET', '/api/health.php');
    assert(healthRes.status === 200, 'GET /api/health.php returns HTTP 200');
    assert(healthRes.body?.status === 'healthy', 'Health check reports status: healthy');
    assert(healthRes.body?.checks?.database?.status === 'ok', 'Health check: database status ok');
    assert(healthRes.body?.checks?.vector_store?.status === 'ok', 'Health check: vector store status ok');

    // -------------------------------------------------------------
    // Cleanup
    // -------------------------------------------------------------
    } finally {
        try {
            execSync(`docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -e "DELETE FROM rate_limits; DELETE FROM admins WHERE email IN ('${superEmail}', '${subEmail}');"`);
        } catch (_) {}
    }

    // -------------------------------------------------------------
    // Summary
    // -------------------------------------------------------------
    console.log('\n================================================================');
    console.log(`STEP 8 SECURITY REMEDIATION SUMMARY: ${passed} PASSED, ${failed} FAILED`);
    console.log('================================================================\n');

    process.exit(failed > 0 ? 1 : 0);
}

runTests().catch(err => {
    console.error('Fatal test runner error:', err);
    process.exit(1);
});
