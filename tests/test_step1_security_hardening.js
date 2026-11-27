/**
 * Step 1 — Critical Security Hardening & Secret Management Verification Suite
 *
 * Tests all Step 1 requirements cleanly using disposable test accounts/orgs and cleans up on exit.
 */

const http = require('http');
const crypto = require('crypto');
const { execSync } = require('child_process');

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8080';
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

const fs = require('fs');
const path = require('path');

function sqlExec(sql) {
    const clean = sql.replace(/\s+/g, ' ').trim();
    return execSync(
        `docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${clean.replace(/"/g, '\\"')}"`,
        { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }
    ).trim();
}

function sqlQueryScalar(sql) {
    const clean = sql.replace(/\s+/g, ' ').trim();
    const out = execSync(
        `docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${clean.replace(/"/g, '\\"')}"`,
        { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }
    ).trim();
    return out.split('\n')[0].trim();
}

function phpEval(code) {
    const tmpName = `_step1_eval_${process.pid}.php`;
    const hostPath = path.join(__dirname, tmpName);
    const fullPhp = `<?php\nrequire '/var/www/html/vendor/autoload.php';\ntry {\n${code}\n} catch (\\Throwable $e) {\n  fwrite(STDERR, $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\\n");\n  exit(1);\n}\n`;
    fs.writeFileSync(hostPath, fullPhp, 'utf8');
    try {
        return execSync(
            `docker exec ai-chatbot-php-1 php /var/www/html/tests/${tmpName}`,
            { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }
        ).trim();
    } catch (err) {
        throw new Error(`phpEval failed (${err.status}): ${(err.stderr || err.stdout || err.message).toString().trim()}`);
    } finally {
        try { fs.unlinkSync(hostPath); } catch (_) {}
    }
}

function requestRaw(method, pathUrl, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, BASE_URL);
        const reqHeaders = { Accept: 'application/json', ...headers };
        let bodyStr = null;
        if (body !== null) {
            bodyStr = typeof body === 'string' ? body : JSON.stringify(body);
            if (!reqHeaders['Content-Type']) {
                reqHeaders['Content-Type'] = 'application/json';
            }
            reqHeaders['Content-Length'] = Buffer.byteLength(bodyStr);
        }

        const req = http.request(url, { method, headers: reqHeaders }, (res) => {
            let data = '';
            res.on('data', c => { data += c; });
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(data); } catch (_) {}
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies: res.headers['set-cookie'] || [],
                    body: json,
                    raw: data
                });
            });
        });
        req.on('error', reject);
        if (bodyStr !== null) req.write(bodyStr);
        req.end();
    });
}

function cookieStr(cookies) {
    return (cookies || []).map(c => c.split(';')[0]).join('; ');
}

async function main() {
    console.log('========================================================================');
    console.log('STEP 1 SECURITY HARDENING & SECRET MANAGEMENT VERIFICATION SUITE');
    console.log('========================================================================\n');

    const ts = Date.now();
    const pass = 'StrongPass#1234';
    const hash = phpEval(`echo password_hash('${pass}', PASSWORD_DEFAULT);`);

    const ids = {
        superAdminId: 0,
        subAdminId: 0,
        orgAId: 0,
        orgBId: 0,
        ownerAId: 0,
        agentAId: 0,
        viewerAId: 0,
        ownerBId: 0,
        botAId: 0,
        botBId: 0,
        webhookAId: 0,
        convoAId: 0,
        convoBId: 0,
        msgAId: 0,
        leadAId: 0
    };

    const superEmail = `s1_super_${ts}@example.com`;
    const subEmail = `s1_sub_${ts}@example.com`;
    const ownerAEmail = `s1_ownera_${ts}@example.com`;
    const agentAEmail = `s1_agenta_${ts}@example.com`;
    const viewerAEmail = `s1_viewera_${ts}@example.com`;
    const ownerBEmail = `s1_ownerb_${ts}@example.com`;
    const keyA = `pk_live_s1a_${ts}`;
    const keyB = `pk_live_s1b_${ts}`;

    sqlExec("DELETE FROM rate_limits;");

    try {
        // Seed isolated test entities
        sqlExec(`INSERT INTO admins (name, email, role, password_hash, status, session_version, created_at, updated_at) VALUES ('S1 Super', '${superEmail}', 'super_admin', '${hash}', 'active', 1, NOW(), NOW()), ('S1 Sub', '${subEmail}', 'sub_admin', '${hash}', 'active', 1, NOW(), NOW());`);
        ids.superAdminId = Number(sqlQueryScalar(`SELECT id FROM admins WHERE email='${superEmail}' LIMIT 1;`));
        ids.subAdminId = Number(sqlQueryScalar(`SELECT id FROM admins WHERE email='${subEmail}' LIMIT 1;`));

        sqlExec(`INSERT INTO organizations (name, slug, status, onboarding_completed, trial_used, created_at, updated_at) VALUES ('S1 Org A', 's1-org-a-${ts}', 'active', 1, 1, NOW(), NOW()), ('S1 Org B', 's1-org-b-${ts}', 'active', 1, 1, NOW(), NOW());`);
        ids.orgAId = Number(sqlQueryScalar(`SELECT id FROM organizations WHERE slug='s1-org-a-${ts}' LIMIT 1;`));
        ids.orgBId = Number(sqlQueryScalar(`SELECT id FROM organizations WHERE slug='s1-org-b-${ts}' LIMIT 1;`));

        sqlExec(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at) VALUES (${ids.orgAId}, 4, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), 0, NOW(), NOW()), (${ids.orgBId}, 4, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), 0, NOW(), NOW());`);

        sqlExec(`INSERT INTO users (name, email, password_hash, status, email_verified_at, session_version, created_at, updated_at) VALUES ('Owner A', '${ownerAEmail}', '${hash}', 'active', NOW(), 1, NOW(), NOW()), ('Agent A', '${agentAEmail}', '${hash}', 'active', NOW(), 1, NOW(), NOW()), ('Viewer A', '${viewerAEmail}', '${hash}', 'active', NOW(), 1, NOW(), NOW()), ('Owner B', '${ownerBEmail}', '${hash}', 'active', NOW(), 1, NOW(), NOW());`);
        ids.ownerAId = Number(sqlQueryScalar(`SELECT id FROM users WHERE email='${ownerAEmail}' LIMIT 1;`));
        ids.agentAId = Number(sqlQueryScalar(`SELECT id FROM users WHERE email='${agentAEmail}' LIMIT 1;`));
        ids.viewerAId = Number(sqlQueryScalar(`SELECT id FROM users WHERE email='${viewerAEmail}' LIMIT 1;`));
        ids.ownerBId = Number(sqlQueryScalar(`SELECT id FROM users WHERE email='${ownerBEmail}' LIMIT 1;`));

        // Roles: 1=Owner, 4=Agent, 5=Viewer
        sqlExec(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${ids.orgAId}, ${ids.ownerAId}, 1, NOW(), NOW()), (${ids.orgAId}, ${ids.agentAId}, 4, NOW(), NOW()), (${ids.orgAId}, ${ids.viewerAId}, 5, NOW(), NOW()), (${ids.orgBId}, ${ids.ownerBId}, 1, NOW(), NOW());`);
        // Note: make ownerAId also assigned on an Org B conversation to test analytics cross-tenant leak!
        sqlExec(`INSERT INTO bots (organization_id, user_id, name, slug, status, created_at, updated_at) VALUES (${ids.orgAId}, ${ids.ownerAId}, 'S1 Bot A', 's1-bota-${ts}', 'active', NOW(), NOW()), (${ids.orgBId}, ${ids.ownerBId}, 'S1 Bot B', 's1-botb-${ts}', 'active', NOW(), NOW());`);
        ids.botAId = Number(sqlQueryScalar(`SELECT id FROM bots WHERE slug='s1-bota-${ts}' LIMIT 1;`));
        ids.botBId = Number(sqlQueryScalar(`SELECT id FROM bots WHERE slug='s1-botb-${ts}' LIMIT 1;`));

        sqlExec(`INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (${ids.botAId}, '${keyA}', 'active', NOW()), (${ids.botBId}, '${keyB}', 'active', NOW());`);
        sqlExec(`INSERT INTO bot_domains (bot_id, domain, verified, created_at) VALUES (${ids.botAId}, 'allowed-partner.example', 1, NOW());`);

        sqlExec(`INSERT INTO conversations (bot_id, channel, session_id, title, status, assigned_user_id, created_at, updated_at) VALUES (${ids.botAId}, 'website', 's1_sess_a_${ts}', 'Test A', 'open', NULL, NOW(), NOW()), (${ids.botBId}, 'website', 's1_sess_b_${ts}', 'Test B Cross', 'resolved', ${ids.ownerAId}, NOW(), NOW());`);
        ids.convoAId = Number(sqlQueryScalar(`SELECT id FROM conversations WHERE session_id='s1_sess_a_${ts}' LIMIT 1;`));
        ids.convoBId = Number(sqlQueryScalar(`SELECT id FROM conversations WHERE session_id='s1_sess_b_${ts}' LIMIT 1;`));

        sqlExec(`INSERT INTO messages (conversation_id, role, content, created_at) VALUES (${ids.convoAId}, 'user', 'Hello security test', NOW());`);
        ids.msgAId = Number(sqlQueryScalar(`SELECT id FROM messages WHERE conversation_id=${ids.convoAId} LIMIT 1;`));

        sqlExec(`INSERT INTO leads (bot_id, name, email, phone, status, created_at) VALUES (${ids.botAId}, '=CMD() Lead', 's1_lead_${ts}@example.com', '1234567890', 'NEW', NOW());`);
        ids.leadAId = Number(sqlQueryScalar(`SELECT id FROM leads WHERE bot_id=${ids.botAId} LIMIT 1;`));

        sqlExec(`INSERT INTO contacts (organization_id, name, normalized_email, email, phone, source, created_at) VALUES (${ids.orgAId}, '=2+2', 'csv_${ts}@example.com', 'csv_${ts}@example.com', '+1234', 'api', NOW());`);

        sqlExec(`INSERT INTO webhooks (organization_id, name, url, secret, events, status) VALUES (${ids.orgAId}, 'S1 Webhook', 'https://93.184.216.34/hook', 'whsec_test_1234567890', '["*"]', 'active');`);
        ids.webhookAId = Number(sqlQueryScalar(`SELECT id FROM webhooks WHERE organization_id=${ids.orgAId} LIMIT 1;`));

        sqlExec(`INSERT INTO channel_integrations (organization_id, bot_id, channel_type, status, credentials, webhook_secret) VALUES (${ids.orgAId}, ${ids.botAId}, 'whatsapp', 'active', '{"phone_number_id":"999000111","access_token":"secret_wa_tok_123","verify_token":"wa_verify_secret_xyz"}', 'wa_verify_secret_xyz');`);

        // Authenticate Sessions
        const ownerALogin = await requestRaw('POST', '/api/auth/login.php', { email: ownerAEmail, password: pass });
        assert(ownerALogin.status === 200, 'Owner A logged in');
        const ownerACookie = cookieStr(ownerALogin.cookies);
        const ownerACsrf = ownerALogin.body.csrf_token;

        const agentALogin = await requestRaw('POST', '/api/auth/login.php', { email: agentAEmail, password: pass });
        assert(agentALogin.status === 200, 'Agent A logged in');
        const agentACookie = cookieStr(agentALogin.cookies);
        const agentACsrf = agentALogin.body.csrf_token;

        const viewerALogin = await requestRaw('POST', '/api/auth/login.php', { email: viewerAEmail, password: pass });
        assert(viewerALogin.status === 200, 'Viewer A logged in');
        const viewerACookie = cookieStr(viewerALogin.cookies);
        const viewerACsrf = viewerALogin.body.csrf_token;

        const superLogin = await requestRaw('POST', '/api/admin/auth/login.php', { email: superEmail, password: pass });
        assert(superLogin.status === 200, 'Super Admin logged in');
        const superCookie = cookieStr(superLogin.cookies);
        const superCsrf = superLogin.body.csrf_token;

        const subLogin = await requestRaw('POST', '/api/admin/auth/login.php', { email: subEmail, password: pass });
        assert(subLogin.status === 200, 'Sub Admin logged in');
        const subCookie = cookieStr(subLogin.cookies);
        const subCsrf = subLogin.body.csrf_token;

        // =====================================================================
        // TASK A: CSRF ENFORCEMENT & HEADER BYPASS REMOVAL
        // =====================================================================
        console.log('--- Task A: CSRF Enforcement & Header Bypass Removal ---');
        const csrfTargets = [
            { m: 'POST', u: '/api/settings/organization/update.php', b: { name: 'X' } },
            { m: 'POST', u: '/api/channels/config.php', b: { channel_type: 'telegram', bot_id: ids.botAId, credentials: { bot_token: 't' } } },
            { m: 'POST', u: '/api/integrations/webhooks/create.php', b: { name: 'W', url: 'https://example.com', events: ['*'] } },
            { m: 'POST', u: '/api/conversations/translate.php', b: { message_id: ids.msgAId, target_language: 'es' } },
            { m: 'POST', u: '/api/leads/scoring/calculate.php', b: { lead_id: ids.leadAId } },
            { m: 'POST', u: '/api/agents/', b: { name: 'Blocked', system_prompt: 'hi' } },
            { m: 'POST', u: '/api/notifications/', b: { action: 'mark_all_read' } },
            { m: 'POST', u: '/api/auth/logout.php', b: {} },
        ];
        for (const t of csrfTargets) {
            const noCsrf = await requestRaw(t.m, t.u, t.b, { Cookie: ownerACookie });
            assert(noCsrf.status === 403, `Customer ${t.u} without CSRF rejected (403)`);
            const bypassBearer = await requestRaw(t.m, t.u, t.b, { Cookie: ownerACookie, Authorization: 'Bearer fake_token_bypass' });
            assert(bypassBearer.status === 403, `Customer ${t.u} with Authorization header bypass rejected (403)`);
            const bypassApiKey = await requestRaw(t.m, t.u, t.b, { Cookie: ownerACookie, 'X-API-Key': 'fake_key_bypass' });
            assert(bypassApiKey.status === 403, `Customer ${t.u} with X-API-Key header bypass rejected (403)`);
        }

        const adminCsrfTargets = [
            { m: 'POST', u: '/api/admin/settings/index.php', b: { settings: { platform_tagline: 'Test' } } },
            { m: 'POST', u: '/api/admin/team/index.php', b: { action: 'toggle_status', admin_id: ids.subAdminId, status: 'active' } },
            { m: 'POST', u: '/api/admin/tenants/deletion-queue.php', b: { action: 'reject_deletion', organization_id: ids.orgAId } },
            { m: 'POST', u: '/api/admin/notifications/', b: { action: 'mark_all_read' } },
            { m: 'DELETE', u: '/api/admin-bot.php', b: { id: 999999 } },
            { m: 'PATCH', u: '/api/admin-api-key.php', b: { id: 999999, status: 'inactive' } },
            { m: 'POST', u: '/api/admin/update-lead-status.php', b: { lead_id: ids.leadAId, status: 'CONTACTED' } },
            { m: 'POST', u: '/api/admin/auth/logout.php', b: {} },
        ];
        for (const t of adminCsrfTargets) {
            const noCsrf = await requestRaw(t.m, t.u, t.b, { Cookie: superCookie });
            assert(noCsrf.status === 403, `Admin ${t.u} without CSRF rejected (403, got ${noCsrf.status}: ${noCsrf.raw.slice(0, 120)})`);
            const bypassBearer = await requestRaw(t.m, t.u, t.b, { Cookie: superCookie, Authorization: 'Bearer bypass' });
            assert(bypassBearer.status === 403, `Admin ${t.u} with Authorization bypass rejected (403, got ${bypassBearer.status})`);
        }

        // Verify /api/v1/* uses tenant bearer auth cleanly without CSRF
        const createV1 = await requestRaw('POST', '/api/integrations/api-tokens/create.php', {
            name: 'S1 V1 Key',
            scopes: ['contacts.read', 'contacts.write']
        }, { Cookie: ownerACookie, 'X-CSRF-Token': ownerACsrf });
        assert(createV1.status === 200 && createV1.body?.token?.raw_token, `API token created cleanly with valid CSRF (got ${createV1.status}: ${createV1.raw})`);
        const v1TokenPlain = createV1.body.token.raw_token;
        const v1Me = await requestRaw('GET', '/api/v1/me.php', null, { Authorization: `Bearer ${v1TokenPlain}` });
        assert(v1Me.status === 200 && v1Me.body.tenant.organization_id === ids.orgAId, '/api/v1/me.php works via bearer token without CSRF');

        // =====================================================================
        // TASK B: PUBLIC CHAT ENDPOINT, PREVIEW TOKEN, ORIGIN & WIDGET CORS
        // =====================================================================
        console.log('\n--- Task B: Public AI Chat & Widget Origin/CORS ---');
        const unauthChat = await requestRaw('POST', '/api/chat.php', { bot_id: ids.botAId, message: 'hi' });
        assert(unauthChat.status === 401, 'POST /api/chat.php unauthenticated bare bot_id returns 401');

        const forgedTs = Math.floor(Date.now() / 1000);
        const forgedSig = crypto.createHmac('sha256', 'monkitx-secret-key-32chars-min-len').update(`preview:${ids.botAId}:${forgedTs}`).digest('hex');
        const forgedPreview = `${forgedTs}.${forgedSig}`;
        const forgedChat = await requestRaw('POST', '/api/chat.php', { bot_id: ids.botAId, preview_token: forgedPreview, message: 'hi' });
        assert(forgedChat.status === 401, 'POST /api/chat.php forged hardcoded APP_KEY preview_token rejected (401)');

        const forgedStream = await requestRaw('POST', '/api/chat-stream.php', { bot_id: ids.botAId, preview_token: forgedPreview, message: 'hi' });
        assert(forgedStream.status === 401, 'POST /api/chat-stream.php forged hardcoded APP_KEY preview_token rejected (401)');

        const evilOriginChat = await requestRaw('POST', '/api/chat.php', { api_key: keyA, message: 'hi' }, { Origin: 'https://evil-attacker.example' });
        assert(evilOriginChat.status === 403 && !evilOriginChat.headers['access-control-allow-origin'], 'POST /api/chat.php blocks unauthorized Origin with 403 and no ACAO header');

        for (const wUrl of [`/api/widget/config.php?key=${keyA}`, `/api/widget/messages.php?key=${keyA}&session_id=s1_sess_a_${ts}`]) {
            const badW = await requestRaw('GET', wUrl, null, { Origin: 'https://evil-attacker.example' });
            assert(badW.status === 403 && !badW.headers['access-control-allow-origin'], `GET ${wUrl.split('?')[0]} blocks unauthorized Origin with 403`);
            const okW = await requestRaw('GET', wUrl, null, { Origin: 'https://allowed-partner.example' });
            assert(okW.status === 200 && okW.headers['access-control-allow-origin'] === 'https://allowed-partner.example', `GET ${wUrl.split('?')[0]} allows verified bot_domain with explicit ACAO`);
        }

        const okPresence = await requestRaw('POST', '/api/widget/presence.php', { key: keyA, session_id: `pres_${ts}` }, { Origin: 'https://allowed-partner.example' });
        assert(okPresence.status === 200 && okPresence.headers['access-control-allow-origin'] === 'https://allowed-partner.example', 'POST /api/widget/presence.php enforces explicit CORS origin');

        // =====================================================================
        // TASK C: CRYPTO SERVICE & SECRET LEAKAGE PREVENTION
        // =====================================================================
        console.log('\n--- Task C: CryptoService, Tamper Detection & Secret Masking ---');
        const cryptoTestOut = phpEval(`
            putenv('APP_ENCRYPTION_KEY=invalid_format_key');
            assert(App\\Security\\CryptoService::isConfigured() === false, 'invalid key format returns false');
            $threwInvalid = false;
            try { App\\Security\\CryptoService::encrypt('secret'); } catch (RuntimeException $e) { $threwInvalid = true; }
            assert($threwInvalid, 'encrypt throws when key is invalid');

            $key = 'base64:' . base64_encode(random_bytes(32));
            putenv('APP_ENCRYPTION_KEY=' . $key);
            assert(App\\Security\\CryptoService::isConfigured() === true, 'valid key configures true');
            $c1 = App\\Security\\CryptoService::encrypt('my-api-secret-value');
            $c2 = App\\Security\\CryptoService::encrypt('my-api-secret-value');
            assert(str_starts_with($c1, 'enc:v1:'), 'prefix enc:v1:');
            assert($c1 !== $c2, 'unique IV per encryption');
            assert(App\\Security\\CryptoService::decrypt($c1) === 'my-api-secret-value', 'decrypt roundtrip');

            // Tamper test
            $raw = base64_decode(substr($c1, 7), true);
            $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0xFF);
            $tampered = 'enc:v1:' . base64_encode($raw);
            $threwTamper = false;
            try { App\\Security\\CryptoService::decryptValue($tampered); } catch (RuntimeException $e) { $threwTamper = true; }
            assert($threwTamper, 'tampered enc:v1: fails closed');

            // Wrong key test
            putenv('APP_ENCRYPTION_KEY=' . ('base64:' . base64_encode(random_bytes(32))));
            $threwWrong = false;
            try { App\\Security\\CryptoService::decryptValue($c1); } catch (RuntimeException $e) { $threwWrong = true; }
            assert($threwWrong, 'wrong key fails closed');

            // encryptFields / decryptFields + WebhookService encrypted secret verification
            putenv('APP_ENCRYPTION_KEY=' . $key);
            $encRow = App\\Security\\CryptoService::encryptFields(['access_token' => 'tok-123', 'phone_id' => '999'], ['access_token']);
            assert(App\\Security\\CryptoService::isEncrypted($encRow['access_token']) === true, 'encryptFields encrypts target key');
            assert($encRow['phone_id'] === '999', 'encryptFields leaves non-secret keys untouched');
            $decRow = App\\Security\\CryptoService::decryptFields($encRow, ['access_token']);
            assert($decRow['access_token'] === 'tok-123', 'decryptFields restores target key');

            $whRes = App\\Services\\WebhookService::sendPayload(0, 0, 'http://127.0.0.1/blocked', $c1, 'test.event', ['k' => 'v']);
            assert(($whRes['success'] ?? true) === false && str_contains((string) ($whRes['error'] ?? ''), 'SSRF'), 'WebhookService::sendPayload decrypts valid enc:v1 secret before SSRF/delivery');
            $whTamperedThrew = false;
            try { App\\Services\\WebhookService::sendPayload(0, 0, 'https://example.com/hook', $tampered, 'test.event', []); } catch (RuntimeException $e) { $whTamperedThrew = true; }
            assert($whTamperedThrew, 'WebhookService::sendPayload fails closed on tampered encrypted secret');

            echo 'CRYPTO_OK';
        `);
        assert(cryptoTestOut === 'CRYPTO_OK', 'CryptoService encryptFields/decryptFields, IV uniqueness, WebhookService secret decryption, and tamper/wrong-key checks pass');

        const migInvalidExit = (() => {
            try {
                execSync('docker exec -e APP_ENCRYPTION_KEY=invalid_key_override ai-chatbot-php-1 php bin/migrate-encrypt-secrets.php --check', { stdio: 'pipe' });
                return 0;
            } catch (e) {
                return e.status;
            }
        })();
        assert(migInvalidExit === 2, 'bin/migrate-encrypt-secrets.php --check exits cleanly with status 2 when APP_ENCRYPTION_KEY is invalid');

        const migLiveCheckOut = execSync('docker exec ai-chatbot-php-1 php bin/migrate-encrypt-secrets.php --check', { encoding: 'utf8' });
        assert(migLiveCheckOut.includes('to_encrypt/encrypted=0') && migLiveCheckOut.includes('[OK]'), 'bin/migrate-encrypt-secrets.php --check exits cleanly with status 0 and 0 unencrypted secrets');

        const migDryRunOut = execSync(
            'docker exec -e APP_ENCRYPTION_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= ai-chatbot-php-1 php bin/migrate-encrypt-secrets.php --dry-run',
            { encoding: 'utf8' }
        );
        assert(migDryRunOut.includes('DRY RUN (no DB writes)'), 'bin/migrate-encrypt-secrets.php --dry-run executes cleanly with ephemeral test key without writing DB');

        const chGet = await requestRaw('GET', '/api/channels/config.php', null, { Cookie: ownerACookie });
        assert(chGet.status === 200 && chGet.body.configurations.whatsapp.webhook_secret === undefined, 'GET /api/channels/config.php does not leak raw webhook_secret');
        const waStat = await requestRaw('GET', '/api/channels/whatsapp/status.php', null, { Cookie: ownerACookie });
        assert(waStat.status === 200 && waStat.body.verify_token === undefined && waStat.body.has_verify_token === true, 'GET /api/channels/whatsapp/status.php hides raw verify_token');

        // =====================================================================
        // TASK D: CUSTOMER & SUPER ADMIN RBAC
        // =====================================================================
        console.log('\n--- Task D: Customer & Admin RBAC ---');
        assert((await requestRaw('POST', '/api/conversations/sentiment.php', { conversation_id: ids.convoAId, use_llm: false }, { Cookie: viewerACookie, 'X-CSRF-Token': viewerACsrf })).status === 403, 'Viewer blocked on conversations/sentiment.php (403)');
        assert((await requestRaw('POST', '/api/conversations/translate.php', { message_id: ids.msgAId, target_language: 'es' }, { Cookie: viewerACookie, 'X-CSRF-Token': viewerACsrf })).status === 403, 'Viewer blocked on conversations/translate.php (403)');
        assert((await requestRaw('POST', '/api/leads/scoring/calculate.php', { lead_id: ids.leadAId }, { Cookie: viewerACookie, 'X-CSRF-Token': viewerACsrf })).status === 403, 'Viewer blocked on leads/scoring/calculate.php (403)');
        assert((await requestRaw('POST', '/api/integrations/webhooks/test.php', { id: ids.webhookAId }, { Cookie: viewerACookie, 'X-CSRF-Token': viewerACsrf })).status === 403, 'Viewer blocked on webhooks/test.php (403)');
        assert((await requestRaw('POST', '/api/integrations/webhooks/test.php', { id: ids.webhookAId }, { Cookie: agentACookie, 'X-CSRF-Token': agentACsrf })).status === 403, 'Agent blocked on webhooks/test.php (403)');
        assert((await requestRaw('GET', '/api/settings/shortcuts-summary.php', null, { Cookie: agentACookie })).status === 403, 'Agent blocked on settings/shortcuts-summary.php (403)');
        assert((await requestRaw('POST', '/api/support/index.php', { action: 'create_ticket', subject: 'x', message: 'y' }, { Cookie: viewerACookie, 'X-CSRF-Token': viewerACsrf })).status === 403, 'Viewer blocked on POST support/index.php (403)');
        assert((await requestRaw('GET', '/api/onboarding/state.php', null, { Cookie: viewerACookie })).status === 403, 'Viewer blocked on onboarding/state.php (403)');

        // Sub-admin blocks
        assert((await requestRaw('GET', '/api/admin/audit/index.php', null, { Cookie: subCookie })).status === 403, 'Sub-admin blocked from admin/audit/index.php (403)');
        assert((await requestRaw('POST', '/api/admin/tenants/index.php', { action: 'update_tenant', organization_id: ids.orgAId, name: 'Hacked' }, { Cookie: subCookie, 'X-CSRF-Token': subCsrf })).status === 403, 'Sub-admin blocked from tenants update_tenant (403)');
        assert((await requestRaw('POST', '/api/admin/tenants/detail.php', { action: 'update_profile', organization_id: ids.orgAId, name: 'Hacked' }, { Cookie: subCookie, 'X-CSRF-Token': subCsrf })).status === 403, 'Sub-admin blocked from tenants update_profile (403)');
        assert((await requestRaw('POST', '/api/admin/users/index.php', { action: 'revoke_sessions', user_id: ids.ownerAId }, { Cookie: subCookie, 'X-CSRF-Token': subCsrf })).status === 403, 'Sub-admin blocked from users revoke_sessions (403)');
        assert((await requestRaw('POST', '/api/admin/agents/index.php', { action: 'toggle_status', bot_id: ids.botAId, status: 'paused' }, { Cookie: subCookie, 'X-CSRF-Token': subCsrf })).status === 403, 'Sub-admin blocked from agents toggle_status (403)');
        assert((await requestRaw('DELETE', '/api/admin-bot.php', { id: ids.botAId }, { Cookie: subCookie, 'X-CSRF-Token': subCsrf })).status === 403, 'Sub-admin blocked from legacy admin-bot.php DELETE (403)');
        assert((await requestRaw('PATCH', '/api/admin-api-key.php', { id: 1, status: 'inactive' }, { Cookie: subCookie, 'X-CSRF-Token': subCsrf })).status === 403, 'Sub-admin blocked from legacy admin-api-key.php PATCH (403)');
        assert((await requestRaw('POST', '/api/admin/update-lead-status.php', { lead_id: ids.leadAId, status: 'QUALIFIED' }, { Cookie: subCookie, 'X-CSRF-Token': subCsrf })).status === 403, 'Sub-admin blocked from admin/update-lead-status.php (403)');

        // =====================================================================
        // TASK E: SESSION INVALIDATION
        // =====================================================================
        console.log('\n--- Task E: Session Invalidation ---');
        // 1. Customer revoke-sessions invalidates old session
        const agentLogin2 = await requestRaw('POST', '/api/auth/login.php', { email: agentAEmail, password: pass });
        const agentOldCookie = cookieStr(agentLogin2.cookies);
        const revokeRes = await requestRaw('POST', '/api/settings/security/revoke-sessions.php', { keep_current: true }, { Cookie: agentACookie, 'X-CSRF-Token': agentACsrf });
        assert(revokeRes.status === 200 && revokeRes.body.success === true, 'Customer revoke-sessions succeeds while keeping current session');
        assert((await requestRaw('GET', '/api/auth/session.php', null, { Cookie: agentOldCookie })).status === 401, 'Old customer session immediately rejected (401) after revoke-sessions');
        assert((await requestRaw('GET', '/api/auth/session.php', null, { Cookie: agentACookie })).status === 200, 'Current customer session stays valid after refreshSessionVersion');

        // 2. Super Admin revoke_sessions bumps users.session_version & invalidates customer session
        const superRevoke = await requestRaw('POST', '/api/admin/users/index.php', { action: 'revoke_sessions', user_id: ids.agentAId }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(superRevoke.status === 200, 'Super Admin revoke_sessions succeeds');
        assert((await requestRaw('GET', '/api/auth/session.php', null, { Cookie: agentACookie })).status === 401, 'Customer session invalidated (401) by Super Admin revoke_sessions');

        // 3. Super Admin deactivating sub_admin invalidates sub_admin session immediately
        const deactSub = await requestRaw('POST', '/api/admin/team/index.php', { action: 'toggle_status', admin_id: ids.subAdminId, status: 'inactive' }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(deactSub.status === 200, 'Super Admin deactivated sub_admin');
        const subAfter = await requestRaw('GET', '/api/admin/auth/session.php', null, { Cookie: subCookie });
        assert(subAfter.status === 200 && subAfter.body.authenticated === false, 'Deactivated sub_admin session immediately invalidated');

        // 4. Admin change-password bumps admins.session_version & invalidates other session
        const superLogin2 = await requestRaw('POST', '/api/admin/auth/login.php', { email: superEmail, password: pass });
        const superOldCookie = cookieStr(superLogin2.cookies);
        const chPw = await requestRaw('POST', '/api/admin/auth/change-password.php', { current_password: pass, new_password: 'NewStrongPass#5678', confirm_password: 'NewStrongPass#5678' }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(chPw.status === 200, 'Super Admin password changed cleanly');
        const oldSuperSess = await requestRaw('GET', '/api/admin/auth/session.php', null, { Cookie: superOldCookie });
        assert(oldSuperSess.body.authenticated === false, 'Old Super Admin session invalidated after password change');
        const curSuperSess = await requestRaw('GET', '/api/admin/auth/session.php', null, { Cookie: superCookie });
        assert(curSuperSess.body.authenticated === true, 'Current Super Admin session stays active after password change');

        // =====================================================================
        // TASK F & G & SECTION 9
        // =====================================================================
        console.log('\n--- Tasks F, G & Section 9 Verification ---');
        const rlOut = phpEval(`
            putenv('TRUSTED_PROXIES');
            unset(\$_ENV['TRUSTED_PROXIES']);
            \$_SERVER['REMOTE_ADDR'] = '198.51.100.2';
            \$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
            \$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.88';
            assert(App\\Security\\RateLimiter::getClientIp() === '198.51.100.2', 'Spoofed headers ignored without TRUSTED_PROXIES');
            putenv('TRUSTED_PROXIES=172.18.0.0/16');
            assert(App\\Security\\RateLimiter::getClientIp() === '198.51.100.2', 'Untrusted peer still ignored');
            \$_SERVER['REMOTE_ADDR'] = '172.18.0.5';
            assert(App\\Security\\RateLimiter::getClientIp() === '203.0.113.88', 'Trusted proxy honors CF/XFF');
            echo 'RL_OK';
        `);
        assert(rlOut === 'RL_OK', 'RateLimiter proxy-header trust rules verified');

        // Analytics cross-org leak fix
        const advAnalytics = await requestRaw('GET', '/api/analytics/advanced.php', null, { Cookie: ownerACookie });
        assert(advAnalytics.status === 200, 'GET /api/analytics/advanced.php succeeds');
        const ownerARow = (advAnalytics.body.team_performance || []).find(r => r.user_id === ids.ownerAId);
        assert(ownerARow && ownerARow.conversations_handled === 0, 'Org A analytics team_performance does NOT include Owner A conversations from Org B');

        // CSV formula injection escaping
        const csvRes = await requestRaw('GET', '/api/contacts/export.php', null, { Cookie: ownerACookie });
        assert(csvRes.status === 200 && csvRes.raw.includes("'=2+2"), 'CSV export neutralizes formula injection (=2+2 -> \'=2+2)');

        // Audit metadata secret redaction
        sqlExec(`INSERT INTO audit_logs (organization_id, user_id, action, resource_type, resource_id, metadata, ip_address, created_at) VALUES (${ids.orgAId}, ${ids.ownerAId}, 'test_secret_redact_${ts}', 'webhook', ${ids.webhookAId}, '{"api_key":"TOP_SECRET_VALUE","safe":"ok"}', '127.0.0.1', NOW());`);
        const auditRes = await requestRaw('GET', `/api/admin/audit/index.php?action=test_secret_redact_${ts}`, null, { Cookie: superCookie });
        assert(auditRes.status === 200 && JSON.stringify(auditRes.body.logs).includes('***REDACTED***') && !JSON.stringify(auditRes.body.logs).includes('TOP_SECRET_VALUE'), 'Admin audit log API redacts sensitive metadata keys');

        // WhatsApp & Telegram subscription/quota enforcement before AI call + AdminAuth inactivity timeout
        sqlExec(`INSERT INTO channel_integrations (organization_id, bot_id, channel_type, status, credentials, webhook_secret) VALUES (${ids.orgAId}, ${ids.botAId}, 'telegram', 'active', '{"bot_token":"tg_tok_${ts}","secret_token":"tg_sec_${ts}"}', 'tg_wh_${ts}');`);
        sqlExec(`UPDATE organization_subscriptions SET status='expired' WHERE organization_id=${ids.orgAId};`);
        const chQuotaOut = phpEval(`
            $wa = App\\Services\\WhatsAppService::handleMessage(['phone_number_id'=>'999000111','from'=>'1555000111','text'=>'hi','sender_name'=>'T']);
            if (empty($wa['blocked'])) { throw new RuntimeException('WhatsApp not blocked: ' . json_encode($wa)); }

            $tg = App\\Services\\TelegramService::handleUpdate(['chat_id'=>'123456','from_id'=>'123456','text'=>'hi','first_name'=>'T'], 'tg_sec_${ts}');
            if (empty($tg['blocked'])) { throw new RuntimeException('Telegram not blocked: ' . json_encode($tg)); }

            $sv = (int) App\\Database\\Database::getConnection()->query('SELECT session_version FROM admins WHERE id = ${ids.superAdminId}')->fetchColumn();
            App\\Auth\\AdminAuth::login(${ids.superAdminId}, 'Super Admin', '${superEmail}', 'super_admin', $sv);
            if (!App\\Auth\\AdminAuth::check()) { throw new RuntimeException('Fresh AdminAuth session invalid'); }
            $_SESSION['admin_last_activity'] = time() - (60 * 60 * 24 * 31);
            App\\Auth\\AdminAuth::clearSessionValidationCache();
            if (App\\Auth\\AdminAuth::check()) { throw new RuntimeException('Stale AdminAuth session did not expire'); }

            echo 'CH_OK';
        `);
        assert(chQuotaOut === 'CH_OK', 'WhatsAppService & TelegramService block processing on expired subscription and AdminAuth enforces inactivity timeout');

        // Signup password min 8 enforcement
        const shortSignup = await requestRaw('POST', '/api/auth/signup.php', { name: 'Short Pw', email: `short_${ts}@example.com`, password: '1234567' });
        assert(shortSignup.status === 400 && shortSignup.body.error.includes('8'), 'Signup rejects passwords shorter than 8 characters');

        // Brute-force rate limit on legacy /api/admin-login.php
        for (let i = 0; i < 5; i++) {
            await requestRaw('POST', '/api/admin-login.php', { email: superEmail, password: 'wrong' });
        }
        const blockedAdminLogin = await requestRaw('POST', '/api/admin-login.php', { email: superEmail, password: 'wrong' });
        assert(blockedAdminLogin.status === 429, 'POST /api/admin-login.php rate limits after 5 failures (429)');

        console.log(`\n========================================================================`);
        console.log(`STEP 1 SECURITY HARDENING SUITE: ${passed} / ${total} PASSED`);
        console.log('========================================================================\n');
    } finally {
        sqlExec(`DELETE FROM rate_limits;`);
        if (ids.orgAId || ids.orgBId) {
            sqlExec(`DELETE FROM audit_logs WHERE organization_id IN (${ids.orgAId}, ${ids.orgBId}) OR action = 'test_secret_redact_${ts}';`);
            sqlExec(`DELETE FROM contacts WHERE organization_id IN (${ids.orgAId}, ${ids.orgBId});`);
            sqlExec(`DELETE FROM webhooks WHERE organization_id IN (${ids.orgAId}, ${ids.orgBId});`);
            sqlExec(`DELETE FROM channel_integrations WHERE organization_id IN (${ids.orgAId}, ${ids.orgBId});`);
            sqlExec(`DELETE FROM tenant_api_tokens WHERE organization_id IN (${ids.orgAId}, ${ids.orgBId});`);
            sqlExec(`DELETE FROM bots WHERE organization_id IN (${ids.orgAId}, ${ids.orgBId});`);
            sqlExec(`DELETE FROM organization_members WHERE organization_id IN (${ids.orgAId}, ${ids.orgBId});`);
            sqlExec(`DELETE FROM organization_subscriptions WHERE organization_id IN (${ids.orgAId}, ${ids.orgBId});`);
            sqlExec(`DELETE FROM organizations WHERE id IN (${ids.orgAId}, ${ids.orgBId});`);
        }
        sqlExec(`DELETE FROM users WHERE email IN ('${ownerAEmail}', '${agentAEmail}', '${viewerAEmail}', '${ownerBEmail}');`);
        sqlExec(`DELETE FROM admins WHERE email IN ('${superEmail}', '${subEmail}');`);
    }
}

main().catch((err) => {
    console.error('Fatal Step 1 test failure:', err);
    process.exit(1);
});
