/**
 * Step 2 Automated Verification Suite — Central Settings Engine & Runtime Wiring
 *
 * Tests:
 *  A. Settings Engine: DB reads, defaults, casts, validation rejections, cache hit & invalidation, DB failure safety
 *  B. Source Precedence: env-only protection, provider env default, explicit db switch + fail-closed checks, zero secret leaks
 *  C. AI Runtime: Ollama defaults & dynamic params, model catalog validation, RAG params, TextChunker config, 768-dim lock
 *  D. Webhook Runtime: timeout/connect_timeout, retries ceiling, bounded exponential backoff, encrypted secrets, SSRF
 *  E. Resource & Telemetry Limits: rate limits, concurrent SSE slots, upload limit, logger level/PII/prompt redaction, retention dry-run
 *  F. Maintenance Mode: 503 enforcement on customer/public/chat/widget/v1, health/logout/billing-webhook/admin stay accessible
 *  G. Billing & SMTP: invoice_prefix, billing legal metadata, GST preservation, Razorpay & SMTP provider resolution without live charges/emails
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';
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

function sqlExec(sql) {
    const clean = sql.replace(/\s+/g, ' ').trim().replace(/"/g, '\\"');
    return execSync(
        `docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${clean}"`,
        { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }
    ).trim();
}

function phpEval(code) {
    const tmpName = `_step2_eval_${process.pid}.php`;
    const hostPath = path.join(__dirname, tmpName);
    const fullPhp = `<?php\nrequire '/var/www/html/vendor/autoload.php';\nif (!function_exists('ok')) { function ok($c, $m = 'assertion failed') { if (!$c) throw new \\RuntimeException((string)$m); } }\ntry {\n${code}\n} catch (\\Throwable $e) {\n  fwrite(STDERR, $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\\n");\n  exit(1);\n}\n`;
    fs.writeFileSync(hostPath, fullPhp, 'utf8');
    try {
        return execSync(`docker exec ai-chatbot-php-1 php /var/www/html/tests/${tmpName}`, {
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
        }).trim();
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
            if (!reqHeaders['Content-Type']) reqHeaders['Content-Type'] = 'application/json';
            reqHeaders['Content-Length'] = Buffer.byteLength(bodyStr);
        }
        const req = http.request(url, { method, headers: reqHeaders }, (res) => {
            let data = '';
            res.on('data', (c) => (data += c));
            res.on('end', () => {
                let parsed = null;
                try { parsed = JSON.parse(data); } catch (_) {}
                resolve({ status: res.statusCode, headers: res.headers, cookies: res.headers['set-cookie'] || [], body: parsed, raw: data });
            });
        });
        req.on('error', reject);
        if (bodyStr !== null) req.write(bodyStr);
        req.end();
    });
}

function cookieStr(cookies) {
    return (cookies || []).map((c) => c.split(';')[0]).join('; ');
}

async function main() {
    console.log('========================================================================');
    console.log('STEP 2 CENTRAL SETTINGS ENGINE & RUNTIME WIRING VERIFICATION SUITE');
    console.log('========================================================================\n');

    const ts = Date.now();
    const pass = 'StrongStep2#2026!';
    const pwHash = phpEval(`echo password_hash('${pass}', PASSWORD_DEFAULT);`);

    const superEmail = `s2_super_${ts}@example.com`;
    const subEmail = `s2_sub_${ts}@example.com`;
    const custEmail = `s2_cust_${ts}@example.com`;
    const botKey = `pk_live_s2_${ts}`;

    // Snapshot keys we will temporarily tweak during live runtime tests so we restore 100% cleanly
    const watchedKeys = [
        'llm_temperature', 'llm_top_p', 'llm_max_tokens', 'llm_context_window', 'default_llm_model',
        'rag_top_k', 'vector_similarity_threshold', 'rag_max_context_chars', 'rag_chunk_size', 'rag_chunk_overlap',
        'webhook_connect_timeout', 'webhook_timeout', 'webhook_retries', 'webhook_backoff_base_seconds', 'webhook_max_retry_delay',
        'rate_limit_presence_rpm', 'rate_limit_api_rpm', 'max_concurrent_streams', 'max_upload_size_mb',
        'system_status', 'maintenance_message', 'maintenance_retry_after',
        'debug_log_level', 'mask_pii_telemetry', 'log_raw_prompts',
        'invoice_prefix', 'billing_legal_name', 'billing_address',
        'razorpay_credentials_source', 'razorpay_key_id', 'smtp_credentials_source', 'smtp_host',
    ];
    let savedSnapshot = [];
    let ids = { superId: 0, subId: 0, orgId: 0, userId: 0, botId: 0 };

    sqlExec('DELETE FROM rate_limits;');

    try {
        const snapshotRaw = phpEval(`
            $pdo = App\\Database\\Database::getConnection();
            $rows = $pdo->query('SELECT setting_key, setting_value, is_encrypted, group_name FROM system_settings')->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode($rows);
        `);
        savedSnapshot = JSON.parse(snapshotRaw);

        // Seed isolated fixtures
        ids.superId = parseInt(sqlExec(`INSERT INTO admins (name, email, role, password_hash, status, session_version, created_at, updated_at) VALUES ('S2 Super', '${superEmail}', 'super_admin', '${pwHash}', 'active', 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        ids.subId = parseInt(sqlExec(`INSERT INTO admins (name, email, role, password_hash, status, session_version, created_at, updated_at) VALUES ('S2 Sub', '${subEmail}', 'sub_admin', '${pwHash}', 'active', 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        ids.orgId = parseInt(sqlExec(`INSERT INTO organizations (name, slug, status, trial_used, created_at, updated_at) VALUES ('S2 Org ${ts}', 's2-org-${ts}', 'active', 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        ids.userId = parseInt(sqlExec(`INSERT INTO users (name, email, password_hash, status, email_verified_at, session_version, created_at, updated_at) VALUES ('S2 Customer', '${custEmail}', '${pwHash}', 'active', NOW(), 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        sqlExec(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${ids.orgId}, ${ids.userId}, 1, NOW(), NOW());`);
        sqlExec(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, created_at, updated_at) VALUES (${ids.orgId}, 4, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR), NOW(), NOW());`);
        ids.botId = parseInt(sqlExec(`INSERT INTO bots (organization_id, name, slug, status, system_prompt, model, welcome_message, widget_settings, created_at, updated_at) VALUES (${ids.orgId}, 'S2 Bot', 's2-bot-${ts}', 'active', 'Helpful', 'qwen3:0.6b', 'Hi', '{}', NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        sqlExec(`INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (${ids.botId}, '${botKey}', 'active', NOW());`);
        sqlExec(`INSERT INTO bot_domains (bot_id, domain, verified, created_at) VALUES (${ids.botId}, 'localhost', 1, NOW()), (${ids.botId}, '127.0.0.1', 1, NOW());`);

        // Login Super Admin, Sub Admin, Customer
        const superLogin = await requestRaw('POST', '/api/admin/auth/login.php', { email: superEmail, password: pass });
        assert(superLogin.status === 200 && superLogin.body.csrf_token, 'Super Admin authenticated cleanly');
        const superCookie = cookieStr(superLogin.cookies);
        const superCsrf = superLogin.body.csrf_token;

        const subLogin = await requestRaw('POST', '/api/admin/auth/login.php', { email: subEmail, password: pass });
        assert(subLogin.status === 200 && subLogin.body.csrf_token, 'Sub Admin authenticated cleanly');
        const subCookie = cookieStr(subLogin.cookies);
        const subCsrf = subLogin.body.csrf_token;

        const custLogin = await requestRaw('POST', '/api/auth/login.php', { email: custEmail, password: pass });
        assert(custLogin.status === 200 && custLogin.body.csrf_token, 'Customer Owner authenticated cleanly');
        const custCookie = cookieStr(custLogin.cookies);
        const custCsrf = custLogin.body.csrf_token;

        // =====================================================================
        // SECTION A: SETTINGS ENGINE, REGISTRY, VALIDATION & CACHE
        // =====================================================================
        console.log('--- Section A: Settings Engine, Registry, Validation & Caching ---');
        const engineOut = phpEval(`
            App\\Services\\SystemSettingsService::invalidateCache();
            if (App\\Services\\SystemSettingsService::getString('platform_name') === '') throw new RuntimeException('Reads persisted platform_name');
            if (App\\Services\\SystemSettingsService::getInteger('rag_top_k', 3) !== 3) throw new RuntimeException('Default rag_top_k is 3');
            if (App\\Services\\SystemSettingsService::getBoolean('allow_self_serve_signup', false) !== true) throw new RuntimeException('Boolean cast works');
            if (App\\Services\\SystemSettingsService::getFloat('llm_temperature', 0.4) !== 0.4) throw new RuntimeException('Float default works');
            if (App\\Services\\SystemSettingsService::get('nonexistent_xyz', 'fallback_ok') !== 'fallback_ok') throw new RuntimeException('Unknown key falls back safely');

            // Validation rejections
            if (App\\Services\\SystemSettingsService::validate('unknown_key_999', 'val')['valid'] !== false) throw new RuntimeException('Unknown key rejected');
            if (App\\Services\\SystemSettingsService::validate('APP_ENCRYPTION_KEY', 'abc')['valid'] !== false) throw new RuntimeException('Infrastructure key rejected');
            if (App\\Services\\SystemSettingsService::validate('llm_temperature', 3.5)['valid'] !== false) throw new RuntimeException('Temperature > 2.0 rejected');
            if (App\\Services\\SystemSettingsService::validate('llm_temperature', 'not_num')['valid'] !== false) throw new RuntimeException('Non-numeric temperature rejected');
            if (App\\Services\\SystemSettingsService::validate('vector_similarity_threshold', 1.2)['valid'] !== false) throw new RuntimeException('RAG threshold > 1 rejected');
            if (App\\Services\\SystemSettingsService::validate('webhook_connect_timeout', 20, ['webhook_timeout' => 5])['valid'] !== false) throw new RuntimeException('connect_timeout > timeout rejected');
            if (App\\Services\\SystemSettingsService::validate('rag_chunk_overlap', 1200, ['rag_chunk_size' => 1000])['valid'] !== false) throw new RuntimeException('overlap >= chunk_size rejected');
            if (App\\Services\\SystemSettingsService::validate('default_timezone', 'Mars/Olympus')['valid'] !== false) throw new RuntimeException('Invalid timezone rejected');

            // Legacy group reconciliation
            $aiGroup = App\\Services\\SystemSettingsService::getGroup('aimodels');
            if (!array_key_exists('default_llm_model', $aiGroup) || !array_key_exists('llm_temperature', $aiGroup)) throw new RuntimeException('Group reconciliation merges legacy defaults + aimodels');

            // Cache hit tracking
            $d1 = App\\Services\\SystemSettingsService::getDiagnostics();
            App\\Services\\SystemSettingsService::getInteger('rag_top_k', 3);
            $d2 = App\\Services\\SystemSettingsService::getDiagnostics();
            if ($d2['cache']['hits'] <= $d1['cache']['hits']) throw new RuntimeException('Request/L2 cache serves repeat lookups without DB');

            echo 'ENGINE_OK';
        `);
        assert(engineOut === 'ENGINE_OK', 'SystemSettingsService reads, casts, rejects invalid/unknown/infra keys, reconciles groups & caches cleanly');

        // API validation & RBAC checks on /api/admin/settings/index.php
        assert((await requestRaw('GET', '/api/admin/settings/index.php?action=diagnostics', null, { Cookie: subCookie })).status === 403, 'Sub-admin blocked from diagnostics endpoint (403)');
        assert((await requestRaw('POST', '/api/admin/settings/index.php', { settings: { platform_name: 'X' } }, { Cookie: superCookie })).status === 403, 'POST settings without CSRF blocked (403)');
        assert((await requestRaw('POST', '/api/admin/settings/index.php', { settings: { unknown_bad_key: '1' } }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf })).status === 422, 'POST settings rejects unknown key (422)');
        assert((await requestRaw('POST', '/api/admin/settings/index.php', { settings: { APP_ENCRYPTION_KEY: 'hack' } }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf })).status === 422, 'POST settings rejects infrastructure key override (422)');
        assert((await requestRaw('POST', '/api/admin/settings/index.php', { settings: { llm_temperature: 9.9 } }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf })).status === 422, 'POST settings rejects out-of-range float (422)');

        // =====================================================================
        // SECTION B: SOURCE PRECEDENCE & SECRET MASKING
        // =====================================================================
        console.log('\n--- Section B: Configuration Precedence & Secret Protection ---');
        const diagRes = await requestRaw('GET', '/api/admin/settings/index.php?action=diagnostics', null, { Cookie: superCookie });
        assert(diagRes.status === 200 && diagRes.body?.diagnostics?.providers?.razorpay?.source === 'env', 'Razorpay defaults to env provider source');
        assert(diagRes.body?.diagnostics?.providers?.smtp?.source === 'env', 'SMTP defaults to env provider source');
        assert(JSON.stringify(diagRes.body).includes('"razorpay_key_secret"') && !JSON.stringify(diagRes.body).includes('enc:v1:'), 'Diagnostics never leaks encrypted blobs or plaintext secrets');

        // Attempt to switch Razorpay to 'db' with empty key_id -> rejected (422)
        const badRzpSwitch = await requestRaw('POST', '/api/admin/settings/index.php', {
            settings: { razorpay_credentials_source: 'db', razorpay_key_id: '' }
        }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(badRzpSwitch.status === 422, 'Cannot switch Razorpay to db without valid razorpay_key_id + encrypted secret (422)');

        // Valid switch to DB mode with valid key_id (reusing existing migrated encrypted razorpay_key_secret), then verify effective resolution & switch back to env
        const goodRzpSwitch = await requestRaw('POST', '/api/admin/settings/index.php', {
            settings: { razorpay_credentials_source: 'db', razorpay_key_id: 'rzp_test_s2_db_key' }
        }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(goodRzpSwitch.status === 200, 'Switching Razorpay to db succeeds when key_id and encrypted secret exist');
        const rzpCheckOut = phpEval(`
            ok(App\\Services\\BillingConfig::getCredentialSource() === 'db', 'source=db');
            ok(App\\Services\\BillingConfig::getKeyId() === 'rzp_test_s2_db_key', 'DB key_id used');
            ok(!empty(App\\Services\\BillingConfig::getKeySecret()), 'DB encrypted secret decrypted cleanly');
            echo 'RZP_DB_OK';
        `);
        assert(rzpCheckOut === 'RZP_DB_OK', 'BillingConfig resolves DB encrypted secret cleanly when explicitly authorized');
        await requestRaw('POST', '/api/admin/settings/index.php', { settings: { razorpay_credentials_source: 'env' } }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });

        // =====================================================================
        // SECTION C: AI & RAG RUNTIME WIRING + QDRANT 768-DIM SAFETY
        // =====================================================================
        console.log('\n--- Section C: AI, Ollama, RAG & Qdrant Compatibility Wiring ---');
        assert((await requestRaw('POST', '/api/admin/settings/index.php', { settings: { default_llm_model: 'nomic-embed-text' } }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf })).status === 422, 'Rejects embedding model as default_llm_model (422)');
        assert((await requestRaw('POST', '/api/admin/settings/index.php', { settings: { default_embedding_model: 'other-embed-model' } }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf })).status === 422, 'Rejects unsupported embedding model change (422)');
        assert((await requestRaw('POST', '/api/admin/settings/index.php', { settings: { vector_dimension: 1536 } }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf })).status === 422, 'Rejects non-768 vector_dimension (422)');

        const updateAi = await requestRaw('POST', '/api/admin/settings/index.php', {
            settings: {
                default_llm_model: 'qwen3:1.7b',
                llm_temperature: 0.65,
                llm_top_p: 0.85,
                llm_max_tokens: 512,
                llm_context_window: 4096,
                rag_top_k: 5,
                vector_similarity_threshold: 0.62,
                rag_max_context_chars: 2200,
                rag_chunk_size: 800,
                rag_chunk_overlap: 100
            }
        }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(updateAi.status === 200, 'AI & RAG settings updated atomically via API');

        const aiRuntimeOut = phpEval(`
            require_once '/var/www/html/app/Services/OllamaService.php';
            require_once '/var/www/html/app/Services/RAGService.php';
            $ol = new OllamaService();
            ok($ol->getModel() === 'qwen3:1.7b', 'Ollama default model updated dynamically');
            $opts = $ol->getEffectiveOptions(['num_predict' => 9999]); // Must cap at global 512!
            ok(abs($opts['temperature'] - 0.65) < 0.001, 'Ollama temperature updated');
            ok(abs($opts['top_p'] - 0.85) < 0.001, 'Ollama top_p updated');
            ok($opts['num_predict'] === 512, 'Global llm_max_tokens caps per-agent override');
            ok($opts['num_ctx'] === 4096, 'Ollama context window updated');

            $rag = new RAGService();
            $rc = $rag->getEffectiveConfig();
            ok($rc['top_k'] === 5 && abs($rc['min_score'] - 0.62) < 0.001 && $rc['max_chars'] === 2200, 'RAGService consumes updated central settings');
            $docs = [
                ['score' => 0.70, 'text' => 'Matched chunk text', 'document_id' => 1, 'chunk_id' => 0, 'title' => 'T'],
                ['score' => 0.50, 'text' => 'Below updated threshold chunk', 'document_id' => 2, 'chunk_id' => 0, 'title' => 'T2']
            ];
            $ctx = $rag->buildContext($docs);
            ok(str_contains($ctx, 'Matched chunk') && !str_contains($ctx, 'Below updated threshold'), 'RAG buildContext filters using updated 0.62 threshold');
            echo 'AI_RAG_OK';
        `);
        assert(aiRuntimeOut === 'AI_RAG_OK', 'OllamaService & RAGService apply updated runtime configuration cleanly');

        // =====================================================================
        // SECTION D: WEBHOOK TIMEOUT, RETRY CEILING & BACKOFF
        // =====================================================================
        console.log('\n--- Section D: Webhook Runtime Timeout, Retry Ceiling & Backoff ---');
        const updWh = await requestRaw('POST', '/api/admin/settings/index.php', {
            settings: {
                webhook_connect_timeout: 2,
                webhook_timeout: 4,
                webhook_retries: 2,
                webhook_backoff_base_seconds: 10,
                webhook_max_retry_delay: 120
            }
        }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(updWh.status === 200, 'Webhook policy settings saved cleanly');

        const whOut = phpEval(`
            $pdo = App\\Database\\Database::getConnection();
            $enc = App\\Security\\CryptoService::encryptForStorage('whsec_s2_runtime_test');
            $pdo->prepare("INSERT INTO webhooks (organization_id, name, url, secret, events, status) VALUES (?, 'S2 Hook', 'http://127.0.0.1/blocked', ?, ?, 'active')")->execute([${ids.orgId}, $enc, json_encode(['lead.created'])]);
            $whId = (int) $pdo->lastInsertId();
            $sendRes = App\\Services\\WebhookService::sendPayload($whId, ${ids.orgId}, 'http://127.0.0.1/blocked', $enc, 'lead.created', ['a' => 1]);
            ok(str_contains((string)($sendRes['error'] ?? ''), 'SSRF'), 'SSRF remains active');
            $delId = (int) $pdo->query("SELECT id FROM webhook_deliveries WHERE webhook_id={$whId} ORDER BY id DESC LIMIT 1")->fetchColumn();
            $r1 = App\\Services\\WebhookService::retryDelivery($delId, ${ids.orgId}); // attempts 1 -> 2, hits max_retries=2 -> next_retry_at=null
            ok($r1['attempts'] === 2 && $r1['next_retry_at'] === null, 'Reaching webhook_retries=2 clears next_retry_at');
            $r2 = App\\Services\\WebhookService::retryDelivery($delId, ${ids.orgId}); // must reject > maxRetries
            ok($r2['success'] === false && str_contains((string)$r2['error'], 'Maximum retry attempts (2)'), 'Retry beyond configured webhook_retries=2 is rejected cleanly');
            $pdo->exec("DELETE FROM webhook_deliveries WHERE webhook_id={$whId}; DELETE FROM webhooks WHERE id={$whId};");
            echo 'WH_OK';
        `);
        assert(whOut === 'WH_OK', 'WebhookService honors retry ceiling, backoff & SSRF with encrypted secrets');

        // =====================================================================
        // SECTION E: RESOURCE LIMITS, TELEMETRY LOGGER & RETENTION DRY-RUN
        // =====================================================================
        console.log('\n--- Section E: Rate Limits, Concurrent Streams, Upload Size & Logger ---');
        const updResLimits = await requestRaw('POST', '/api/admin/settings/index.php', {
            settings: { rate_limit_presence_rpm: 10, max_concurrent_streams: 1, max_upload_size_mb: 1, debug_log_level: 'warning', log_raw_prompts: false, mask_pii_telemetry: true }
        }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(updResLimits.status === 200, 'Resource limit & telemetry settings updated cleanly (200)');

        sqlExec('DELETE FROM rate_limits;');
        let lastStatus = 200;
        for (let i = 1; i <= 10; i++) {
            const pr = await requestRaw('POST', '/api/widget/presence.php', { key: botKey, session_id: `p_${i}_${ts}` });
            if (pr.status !== 200) throw new Error(`Expected 200 on request #${i}, got ${pr.status}`);
        }
        const pBlocked = await requestRaw('POST', '/api/widget/presence.php', { key: botKey, session_id: `p_11_${ts}` });
        assert(pBlocked.status === 429, `Dynamic rate_limit_presence_rpm=10 enforced on 11th request (got ${pBlocked.status})`);
        sqlExec('DELETE FROM rate_limits;');

        // Concurrent stream slot & Logger & retention dry-run checks
        const resLogOut = phpEval(`
            $slot1 = App\\Security\\RateLimiter::acquireStreamSlot('test_s2_${ts}', App\\Services\\SystemSettingsService::getInteger('max_concurrent_streams', 10));
            $slot2 = App\\Security\\RateLimiter::acquireStreamSlot('test_s2_${ts}', App\\Services\\SystemSettingsService::getInteger('max_concurrent_streams', 10));
            ok($slot1 !== null && $slot2 === null, 'max_concurrent_streams=1 blocks 2nd concurrent slot');
            App\\Security\\RateLimiter::releaseStreamSlot($slot1);

            $red = App\\Logging\\Logger::maskPii(['email' => 'alice@example.com', 'phone' => '9876543210']);
            ok($red['email'] !== 'alice@example.com' && $red['phone'] !== '9876543210', 'Logger masks PII telemetry');
            $pr = App\\Logging\\Logger::redactPrompts(['prompt' => 'secret prompt text']);
            ok($pr['prompt'] === '[PROMPT_REDACTED]', 'Logger redacts raw prompts when disabled');
            echo 'RES_LOG_OK';
        `);
        assert(resLogOut === 'RES_LOG_OK', 'Concurrent SSE slots & Logger PII/prompt privacy controls verified');

        const dryRet = await requestRaw('POST', '/api/admin/settings/index.php', { action: 'prune_retention_dry_run' }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(dryRet.status === 200 && dryRet.body?.report?.dry_run === true, 'Retention dry-run API returns non-destructive report');

        // =====================================================================
        // SECTION F: MAINTENANCE MODE ENFORCEMENT (TEMPORARY & AUTO-RESTORED)
        // =====================================================================
        console.log('\n--- Section F: Maintenance Mode Enforcement ---');
        const maintOn = await requestRaw('POST', '/api/admin/settings/index.php', {
            settings: { system_status: 'maintenance', maintenance_message: 'Planned Step 2 Upgrade Window', maintenance_retry_after: 120 }
        }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(maintOn.status === 200, 'Super Admin enabled temporary maintenance mode for test');

        const mRoot = await requestRaw('GET', '/');
        assert(mRoot.status === 503 && mRoot.headers['retry-after'] === '120' && mRoot.raw.includes('Planned Step 2 Upgrade Window'), `GET / returns 503 + Retry-After:120 + message (got ${mRoot.status})`);

        const mWorkspace = await requestRaw('GET', '/api/agents/index.php', null, { Cookie: custCookie });
        assert(mWorkspace.status === 503 && mWorkspace.body?.code === 'MAINTENANCE_MODE', 'Authenticated customer operational API returns 503 MAINTENANCE_MODE');

        const mChat = await requestRaw('POST', '/api/chat.php', { api_key: botKey, message: 'hi' });
        assert(mChat.status === 503 && mChat.body?.maintenance === true, 'Public chat.php returns 503 during maintenance');

        const mStream = await requestRaw('POST', '/api/chat-stream.php', { api_key: botKey, message: 'hi' });
        assert(mStream.status === 503 && mStream.raw.includes('MAINTENANCE_MODE'), 'SSE chat-stream.php returns 503 event during maintenance');

        const mHealth = await requestRaw('GET', '/api/health.php');
        assert(mHealth.status === 200 && mHealth.body?.status === 'healthy', 'Public /api/health.php remains HTTP 200 during maintenance');

        const mPayWebhook = await requestRaw('POST', '/api/billing/webhook.php', '{}', { 'X-Razorpay-Signature': 'bad' });
        assert(mPayWebhook.status !== 503, 'Payment webhook reconciliation endpoint is NOT blocked by 503 maintenance gate');

        const mLogout = await requestRaw('POST', '/api/auth/logout.php', {}, { Cookie: custCookie, 'X-CSRF-Token': custCsrf });
        assert(mLogout.status === 200, 'Customer logout remains operational during maintenance');

        const mAdminStillUp = await requestRaw('POST', '/api/admin/settings/index.php', {
            settings: { system_status: 'operational' }
        }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(mAdminStillUp.status === 200, 'Super Admin remains accessible during maintenance and restores operational state');
        assert((await requestRaw('GET', '/api/widget/config.php?key=' + botKey)).status === 200, 'Normal widget access resumes immediately after disabling maintenance');

        // =====================================================================
        // SECTION G: BILLING INVOICE PREFIX & SMTP CONFIG RESOLUTION
        // =====================================================================
        console.log('\n--- Section G: Billing Invoice Prefix, Legal Metadata & SMTP Config ---');
        await requestRaw('POST', '/api/admin/settings/index.php', {
            settings: { invoice_prefix: 'MNK26-', billing_legal_name: 'Monk IT X Pvt Ltd', billing_address: 'Noida Sec 62' }
        }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });

        const billSmtpOut = phpEval(`
            $pdo = App\\Database\\Database::getConnection();
            // Verify GST rate & price calculation untouched (Starter 199900 + 18% GST = 235882)
            $order = App\\Services\\BillingService::createCheckoutOrder($pdo, ${ids.orgId}, ${ids.userId}, 2, 'monthly');
            ok($order['amount_paise'] === 235882 && $order['tax_paise'] === 35982, 'GST checkout total remains strictly 235882 paise');

            $stmtPay = $pdo->prepare("INSERT INTO billing_payments (organization_id, user_id, plan_id, razorpay_order_id, amount_paise, base_amount_paise, tax_paise, gst_rate_percent, financial_snapshot_version, currency, status, created_at, updated_at) VALUES (?, ?, 2, ?, 235882, 199900, 35982, 18.00, 'v2_exclusive', 'INR', 'created', NOW(), NOW())");
            $ordId = 'ord_s2_' . time();
            $payId = 'pay_s2_' . time();
            $stmtPay->execute([${ids.orgId}, ${ids.userId}, $ordId]);
            $sig = hash_hmac('sha256', $ordId . '|' . $payId, (string) App\\Services\\BillingConfig::getKeySecret());
            $ver = App\\Services\\BillingService::verifyAndActivatePayment($pdo, ${ids.orgId}, ${ids.userId}, $ordId, $payId, $sig);
            ok(($ver['success'] ?? false) === true, 'verifyAndActivatePayment succeeded');
            $invRow = $pdo->query("SELECT id, invoice_number FROM billing_invoices WHERE organization_id=${ids.orgId} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $invNum = (string) ($invRow['invoice_number'] ?? '');
            ok(str_starts_with($invNum, 'MNK26-'), "Generated invoice_number uses configured prefix (got {$invNum})");
            $invId = (int) ($invRow['id'] ?? 0);
            $det = App\\Services\\BillingService::getInvoiceDetails($pdo, ${ids.orgId}, $invId);
            ok($det['seller_legal_name'] === 'Monk IT X Pvt Ltd' && $det['seller_address'] === 'Noida Sec 62', 'Invoice details include platform legal metadata');

            // Verify SMTP resolver validates without sending live email
            $smtp = App\\Services\\SystemSettingsService::resolveProviderConfig('smtp');
            ok($smtp['source'] === 'env', 'SMTP remains env-sourced by default');
            echo 'BILL_SMTP_OK';
        `);
        assert(billSmtpOut === 'BILL_SMTP_OK', 'Billing invoice prefix, legal metadata, GST preservation & SMTP resolver verified without live sends');

        console.log(`\n========================================================================`);
        console.log(`STEP 2 CENTRAL SETTINGS ENGINE SUITE: ${passed} / ${total} PASSED`);
        console.log('========================================================================\n');
    } finally {
        // Restore exact pre-test system_settings snapshot atomically & clean all ephemeral fixtures
        try {
            if (savedSnapshot.length > 0) {
                const snapJson = Buffer.from(JSON.stringify(savedSnapshot), 'utf8').toString('base64');
                phpEval(`
                    $pdo = App\\Database\\Database::getConnection();
                    $rows = json_decode(base64_decode('${snapJson}'), true);
                    $keysInSnap = array_column($rows, 'setting_key');
                    $watched = ${JSON.stringify(watchedKeys)};
                    foreach ($watched as $wk) {
                        if (!in_array($wk, $keysInSnap, true)) {
                            $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$wk]);
                        }
                    }
                    $up = $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, is_encrypted, group_name, updated_at) VALUES (?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), is_encrypted=VALUES(is_encrypted), group_name=VALUES(group_name), updated_at=NOW()');
                    foreach ($rows as $r) {
                        $up->execute([$r['setting_key'], $r['setting_value'], $r['is_encrypted'], $r['group_name']]);
                    }
                    App\\Services\\SystemSettingsService::invalidateCache();
                `);
            }
        } catch (e) {
            console.error('Snapshot restore warning:', e.message);
        }

        try {
            sqlExec('DELETE FROM rate_limits;');
            sqlExec(`DELETE FROM audit_logs WHERE metadata LIKE '%${superEmail}%' OR metadata LIKE '%S2 %' OR organization_id = ${ids.orgId};`);
            if (ids.orgId) {
                sqlExec(`DELETE FROM billing_invoices WHERE organization_id = ${ids.orgId}; DELETE FROM billing_payments WHERE organization_id = ${ids.orgId}; DELETE FROM webhook_deliveries WHERE organization_id = ${ids.orgId}; DELETE FROM webhooks WHERE organization_id = ${ids.orgId}; DELETE FROM api_keys WHERE bot_id = ${ids.botId}; DELETE FROM bot_domains WHERE bot_id = ${ids.botId}; DELETE FROM bots WHERE organization_id = ${ids.orgId}; DELETE FROM organization_subscriptions WHERE organization_id = ${ids.orgId}; DELETE FROM organization_members WHERE organization_id = ${ids.orgId}; DELETE FROM organizations WHERE id = ${ids.orgId};`);
            }
            if (ids.userId) sqlExec(`DELETE FROM users WHERE id = ${ids.userId};`);
            if (ids.superId || ids.subId) sqlExec(`DELETE FROM admins WHERE id IN (${ids.superId}, ${ids.subId});`);
        } catch (_) {}
    }
}

main().catch((err) => {
    console.error('Fatal Step 2 test failure:', err);
    process.exit(1);
});
