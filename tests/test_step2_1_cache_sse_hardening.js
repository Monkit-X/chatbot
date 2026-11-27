/**
 * Step 2.1 Automated Security & Reliability Suite — Settings Cache & SSE Concurrency Hardening
 *
 * Tests all TASK 4 requirements:
 *  1. Cache permissions & ownership (0770 dir, 0640 files, www-data:www-data, zero world access)
 *  2. Cache secret exclusion (zero plaintext, zero enc:v1 ciphertext, zero env keys; DB decryption unaffected)
 *  3. PHP-FPM <-> CLI cross-process shared cache coherence & atomic updates (no stale tmp files)
 *  4. Cache invalidation propagation
 *  5. Corrupted, symlinked, and world-writable cache recovery
 *  6. SSE lock directory & lock file permissions (0770 / 0660, www-data:www-data, zero world access)
 *  7. Multiple concurrent PHP worker SSE locking, capacity enforcement & clean release
 *  8. Tenant isolation on live HTTP /api/chat-stream.php (Tenant A saturation does NOT block Tenant B)
 *  9. Fail-closed behavior on unwritable lock storage (CLI unit + live HTTP 503 STREAM_CONCURRENCY_UNAVAILABLE)
 * 10. Symlink lock manipulation attack prevention (refuses follow, canary untouched)
 * 11. Stale lock cleanup (unlinks inactive aged locks, preserves active aged flock)
 * 12. Existing SSE auth (401) & valid SSE stream operation preserved
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const { execSync, spawn } = require('child_process');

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

function phpEval(code, user = null) {
    const tmpName = `_step21_eval_${process.pid}_${Math.floor(Math.random() * 1e6)}.php`;
    const hostPath = path.join(__dirname, tmpName);
    const fullPhp = `<?php\nrequire '/var/www/html/vendor/autoload.php';\nif (!function_exists('ok')) { function ok($c, $m = 'assertion failed') { if (!$c) throw new \\RuntimeException((string)$m); } }\ntry {\n${code}\n} catch (\\Throwable $e) {\n  fwrite(STDERR, $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\\n");\n  exit(1);\n}\n`;
    fs.writeFileSync(hostPath, fullPhp, 'utf8');
    const userFlag = user ? `-u ${user} ` : '';
    try {
        return execSync(`docker exec ${userFlag}ai-chatbot-php-1 php /var/www/html/tests/${tmpName}`, {
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
        }).trim();
    } catch (err) {
        throw new Error(`phpEval(${user || 'root'}) failed (${err.status}): ${(err.stderr || err.stdout || err.message).toString().trim()}`);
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
    console.log('STEP 2.1 SETTINGS CACHE & SSE CONCURRENCY HARDENING VERIFICATION SUITE');
    console.log('========================================================================\n');

    const ts = Date.now();
    const pass = 'Step21#StrongPass!';
    const pwHash = phpEval(`echo password_hash('${pass}', PASSWORD_DEFAULT);`);

    // Seed temporary Super Admin + 2 isolated test organizations + active bots + API keys
    let adminId = 0, orgAId = 0, orgBId = 0, userAId = 0, userBId = 0, botAId = 0, botBId = 0;
    const superEmail = `s21_admin_${ts}@example.com`;
    const botKeyA = `pk_s21_a_${ts}`;
    const botKeyB = `pk_s21_b_${ts}`;

    const origTagline = sqlExec("SELECT setting_value FROM system_settings WHERE setting_key='platform_tagline' LIMIT 1;");
    const origMaxStreams = sqlExec("SELECT setting_value FROM system_settings WHERE setting_key='max_concurrent_streams' LIMIT 1;");

    try {
        adminId = parseInt(sqlExec(`INSERT INTO admins (name, email, role, password_hash, status, session_version, created_at, updated_at) VALUES ('S21 Super', '${superEmail}', 'super_admin', '${pwHash}', 'active', 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);

        // Tenant A
        orgAId = parseInt(sqlExec(`INSERT INTO organizations (name, slug, status, trial_used, created_at, updated_at) VALUES ('S21 Org A ${ts}', 's21-org-a-${ts}', 'active', 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        sqlExec(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, created_at, updated_at) VALUES (${orgAId}, 4, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(), NOW());`);
        botAId = parseInt(sqlExec(`INSERT INTO bots (organization_id, name, slug, status, system_prompt, model, welcome_message, widget_settings, created_at, updated_at) VALUES (${orgAId}, 'Bot A ${ts}', 's21-bot-a-${ts}', 'active', 'Helpful', 'qwen3:0.6b', 'Hi', '{}', NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        sqlExec(`INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (${botAId}, '${botKeyA}', 'active', NOW());`);
        sqlExec(`INSERT INTO bot_domains (bot_id, domain, verified, created_at) VALUES (${botAId}, 'localhost', 1, NOW()), (${botAId}, '127.0.0.1', 1, NOW());`);

        // Tenant B
        orgBId = parseInt(sqlExec(`INSERT INTO organizations (name, slug, status, trial_used, created_at, updated_at) VALUES ('S21 Org B ${ts}', 's21-org-b-${ts}', 'active', 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        sqlExec(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, created_at, updated_at) VALUES (${orgBId}, 4, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(), NOW());`);
        botBId = parseInt(sqlExec(`INSERT INTO bots (organization_id, name, slug, status, system_prompt, model, welcome_message, widget_settings, created_at, updated_at) VALUES (${orgBId}, 'Bot B ${ts}', 's21-bot-b-${ts}', 'active', 'Helpful', 'qwen3:0.6b', 'Hi', '{}', NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        sqlExec(`INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (${botBId}, '${botKeyB}', 'active', NOW());`);
        sqlExec(`INSERT INTO bot_domains (bot_id, domain, verified, created_at) VALUES (${botBId}, 'localhost', 1, NOW()), (${botBId}, '127.0.0.1', 1, NOW());`);

        // Login Super Admin
        const loginRes = await requestRaw('POST', '/api/admin/auth/login.php', { email: superEmail, password: pass });
        assert(loginRes.status === 200 && loginRes.body?.csrf_token, 'Super Admin authenticated');
        const superCookie = cookieStr(loginRes.cookies);
        const superCsrf = loginRes.body.csrf_token;

        // =====================================================================
        // SECTION 1: SETTINGS CACHE SECURITY, PERMISSIONS & CROSS-PROCESS ACCESS
        // =====================================================================
        console.log('--- Section 1: Settings Cache Security & Permissions ---');

        // Clean cache completely, then trigger PHP-FPM (www-data) cache write via API
        execSync('docker exec ai-chatbot-php-1 sh -c "rm -rf /var/www/html/storage/cache/*.json /tmp/monkitx_sse_slots"');
        const snapRes = await requestRaw('GET', '/api/admin/settings/index.php', null, { Cookie: superCookie });
        assert(snapRes.status === 200, 'Admin settings API warmed file cache cleanly');

        // Trigger CLI root & www-data reads + Ollama cache population
        const cacheInspect = phpEval(`
            App\\Services\\SystemSettingsService::get('platform_name');
            App\\Services\\SystemSettingsService::getInstalledOllamaModels(true);
            $dir = '/var/www/html/storage/cache';
            $setCache = $dir . '/system_settings_cache.json';
            $ollCache = $dir . '/ollama_models_cache.json';
            clearstatcache(true);
            $stDir = stat($dir);
            $stSet = stat($setCache);
            $stOll = stat($ollCache);
            $dirMode = $stDir['mode'] & 0777;
            $setMode = $stSet['mode'] & 0777;
            $ollMode = $stOll['mode'] & 0777;
            $www = posix_getpwnam('www-data');
            ok(($dirMode & 0007) === 0 && $dirMode === 0770, 'storage/cache dir mode expected 0770, got ' . decoct($dirMode));
            ok(($setMode & 0007) === 0 && $setMode === 0640, 'system_settings_cache.json mode expected 0640, got ' . decoct($setMode));
            ok(($ollMode & 0007) === 0 && $ollMode === 0640, 'ollama_models_cache.json mode expected 0640, got ' . decoct($ollMode));
            ok($stDir['uid'] === $www['uid'] && $stDir['gid'] === $www['gid'], 'storage/cache owned by www-data:www-data');
            ok($stSet['uid'] === $www['uid'] && $stSet['gid'] === $www['gid'], 'system_settings_cache.json owned by www-data:www-data');
            ok($stOll['uid'] === $www['uid'] && $stOll['gid'] === $www['gid'], 'ollama_models_cache.json owned by www-data:www-data');
            $tmps = glob($dir . '/.*.tmp');
            ok(empty($tmps), 'No leftover .tmp cache files exist');
            echo 'PERMS_OK';
        `);
        assert(cacheInspect === 'PERMS_OK', 'Cache directory (0770) and files (0640) strictly non-world-accessible and owned by www-data:www-data');

        // CLI as www-data user can read & reuse cache directly
        const wwwCliOut = phpEval(`
            App\\Services\\SystemSettingsService::get('platform_name');
            $diag = App\\Services\\SystemSettingsService::getDiagnostics();
            ok($diag['cache']['last_layer'] === 'request' || $diag['cache']['last_layer'] === 'file', 'Expected cache layer hit, got ' . $diag['cache']['last_layer']);
            ok($diag['cache']['file_cache_present'] === true, 'file_cache_present=true');
            echo 'WWW_CLI_OK';
        `, 'www-data');
        assert(wwwCliOut === 'WWW_CLI_OK', 'CLI executing as www-data shares file cache cleanly with PHP-FPM and root CLI');

        // Secret exclusion check on raw JSON files on disk
        const secretCheck = phpEval(`
            $raw = file_get_contents('/var/www/html/storage/cache/system_settings_cache.json');
            ok($raw !== false && strlen($raw) > 10, 'Cache JSON readable');
            ok(strpos($raw, 'enc:v1:') === false, 'Zero enc:v1 ciphertext stored in shared file cache');
            $envKey = (string) App\\Config\\Config::get('APP_ENCRYPTION_KEY', '');
            if ($envKey !== '') {
                ok(strpos($raw, $envKey) === false, 'APP_ENCRYPTION_KEY absent from file cache');
            }
            $rzpEnvSec = (string) App\\Config\\Config::get('RAZORPAY_KEY_SECRET', '');
            if ($rzpEnvSec !== '') {
                ok(strpos($raw, $rzpEnvSec) === false, 'RAZORPAY_KEY_SECRET absent from file cache');
            }
            $decoded = json_decode($raw, true);
            $rows = $decoded['rows'] ?? [];
            foreach (['razorpay_key_secret', 'razorpay_webhook_secret', 'smtp_password', 'slack_webhook_url'] as $sk) {
                if (isset($rows[$sk])) {
                    $v = (string) ($rows[$sk]['value'] ?? '');
                    ok($v === '' || $v === '__REDACTED_SECRET__', "Secret key {$sk} redacted in cache");
                }
            }
            foreach (array_keys(App\\Config\\SystemSettingsRegistry::infrastructureKeys()) as $ik) {
                ok(!isset($rows[$ik]), "Infrastructure key {$ik} excluded from cache");
            }
            echo 'SECRETS_EXCLUDED';
        `);
        assert(secretCheck === 'SECRETS_EXCLUDED', 'Shared cache completely excludes plaintext secrets, ciphertext, env secrets, and infra keys');

        // Atomic update + invalidation across HTTP API -> CLI www-data
        const newTagline = `Step 2.1 Hardened Platform ${ts}`;
        const updTag = await requestRaw('POST', '/api/admin/settings/index.php', {
            settings: { platform_tagline: newTagline }
        }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
        assert(updTag.status === 200, 'Updated platform_tagline via Super Admin API');
        const cliSawUpdate = phpEval(`
            $val = App\\Services\\SystemSettingsService::getString('platform_tagline', '');
            ok($val === '${newTagline}', 'CLI immediately reads updated setting after cache invalidation');
            echo 'INVALIDATION_OK';
        `, 'www-data');
        assert(cliSawUpdate === 'INVALIDATION_OK', 'Settings update invalidates stale cache and propagates across FPM and CLI');

        // Corrupted cache, symlink cache attack, & world-writable cache recovery
        const corruptTest = phpEval(`
            $path = '/var/www/html/storage/cache/system_settings_cache.json';
            file_put_contents($path, '{corrupt_json_bytes!!!');
            chown($path, 'www-data');
            $v1 = App\\Services\\SystemSettingsService::getString('platform_tagline', '');
            ok($v1 === '${newTagline}', 'Corrupted JSON recovered cleanly from MySQL');
            clearstatcache(true, $path);
            ok((stat($path)['mode'] & 0777) === 0640, 'Recovered cache rewritten atomically with mode 0640');

            // Symlink attack setup on L2 cache file (tested in fresh www-data process below so L1 is cold)
            @unlink($path);
            $symCreated = @symlink('/etc/hosts', $path);
            ok($symCreated === true || is_link($path), 'Prepared test symlink at cache path');
            echo 'PREP_SYM_OK';
        `);
        assert(corruptTest === 'PREP_SYM_OK', 'Corrupted cache recovery and symlink attack fixture prepared');

        const symVerify = phpEval(`
            $path = '/var/www/html/storage/cache/system_settings_cache.json';
            $v2 = App\\Services\\SystemSettingsService::getString('platform_name', '');
            clearstatcache(true, $path);
            ok(!is_link($path) && is_file($path), 'Symlink at cache path rejected and replaced safely');
            ok(strlen($v2) > 0, 'System loaded real config despite symlink attack');
            // Now plant tampered world-writable 0666 cache for next process to reject
            file_put_contents($path, json_encode(['v' => 2, 'ts' => time(), 'rows' => ['platform_name' => ['value' => 'HACKED_NAME', 'is_encrypted' => 0, 'group_name' => 'general']]]));
            chmod($path, 0666);
            echo 'SYM_VERIFIED_OK';
        `, 'www-data');
        assert(symVerify === 'SYM_VERIFIED_OK', 'Symlink cache attack rejected and replaced cleanly in fresh worker');

        const wwReject = phpEval(`
            $v3 = App\\Services\\SystemSettingsService::getString('platform_name', '');
            ok($v3 !== 'HACKED_NAME', 'World-writable 0666 cache rejected safely');
            clearstatcache(true, '/var/www/html/storage/cache/system_settings_cache.json');
            ok((stat('/var/www/html/storage/cache/system_settings_cache.json')['mode'] & 0777) === 0640, 'Regenerated cache restored 0640 mode');
            echo 'WW_REJECTED';
        `, 'www-data');
        assert(wwReject === 'WW_REJECTED', 'Tampered world-writable cache rejected and regenerated safely');

        // =====================================================================
        // SECTION 2: SSE CONCURRENCY LOCK HARDENING & TENANT ISOLATION
        // =====================================================================
        console.log('\n--- Section 2: SSE Concurrency Lock Security & Concurrency Tests ---');

        // Test lock permissions + multi-worker concurrent acquisition (as www-data!)
        const slotPermOut = phpEval(`
            $res = App\\Security\\RateLimiter::tryAcquireStreamSlot('s21_perm_${ts}', 2);
            ok($res['acquired'] === true && is_resource($res['handle']), 'Acquired SSE slot 1');
            $dir = App\\Security\\RateLimiter::getDefaultStreamSlotDirectory();
            clearstatcache(true);
            $dSt = stat($dir);
            $dMode = $dSt['mode'] & 0777;
            $www = posix_getpwnam('www-data');
            ok($dMode === 0770 && ($dMode & 0007) === 0, 'SSE lock dir expected 0770, got ' . decoct($dMode));
            ok($dSt['uid'] === $www['uid'] && $dSt['gid'] === $www['gid'], 'SSE lock dir owned by www-data:www-data');
            $files = glob($dir . '/sse_*.lock');
            ok(!empty($files), 'At least one SSE lock file exists');
            foreach ($files as $f) {
                $fSt = stat($f);
                $fMode = $fSt['mode'] & 0777;
                ok($fMode === 0660 && ($fMode & 0007) === 0, 'Lock file mode expected 0660, got ' . decoct($fMode));
                ok($fSt['uid'] === $www['uid'] && $fSt['gid'] === $www['gid'], 'Lock file owned by www-data:www-data');
            }
            App\\Security\\RateLimiter::releaseStreamSlot($res['handle']);
            echo 'SSE_PERM_OK';
        `, 'www-data');
        assert(slotPermOut === 'SSE_PERM_OK', 'SSE lock directory (0770) and lock files (0660) owned by www-data:www-data with zero world permissions');

        // Parallel real OS workers holding max_concurrent_streams=2 cleanly
        const holdScriptName = `_step21_hold_${ts}.php`;
        const holdScriptHost = path.join(__dirname, holdScriptName);
        fs.writeFileSync(holdScriptHost, `<?php
require '/var/www/html/vendor/autoload.php';
$bucket = $argv[1] ?? 'test';
$max = (int)($argv[2] ?? 2);
$holdMs = (int)($argv[3] ?? 1500);
$res = App\\Security\\RateLimiter::tryAcquireStreamSlot($bucket, $max);
if (!$res['acquired']) {
    echo "DENIED:" . $res['reason'] . "\\n";
    exit(2);
}
echo "ACQUIRED\\n";
flush();
usleep($holdMs * 1000);
App\\Security\\RateLimiter::releaseStreamSlot($res['handle']);
exit(0);
`, 'utf8');

        try {
            const concBucket = `conc_workers_${ts}`;
            const spawnWorker = (holdMs) => new Promise((resolve) => {
                const p = spawn('docker', ['exec', '-u', 'www-data', 'ai-chatbot-php-1', 'php', `/var/www/html/tests/${holdScriptName}`, concBucket, '2', String(holdMs)]);
                let out = '';
                let resolved = false;
                const done = new Promise((resExit) => {
                    p.on('close', (code) => resExit({ code, out: out.trim() }));
                });
                p.stdout.on('data', (d) => {
                    out += d.toString();
                    if (!resolved && (out.includes('ACQUIRED') || out.includes('DENIED'))) {
                        resolved = true;
                        resolve({ status: out.trim(), done });
                    }
                });
                p.stderr.on('data', (d) => { out += d.toString(); });
                p.on('close', (code) => {
                    if (!resolved) {
                        resolved = true;
                        resolve({ status: out.trim() || `EXIT_${code}`, done });
                    }
                });
            });

            const [w1, w2] = await Promise.all([spawnWorker(6000), spawnWorker(6000)]);
            assert(w1.status === 'ACQUIRED' && w2.status === 'ACQUIRED', 'Two concurrent www-data workers both acquired SSE slots (max=2)');

            const w3 = await spawnWorker(200);
            assert(w3.status === 'DENIED:capacity_exhausted', `3rd concurrent worker blocked with capacity_exhausted (got ${w3.status})`);
            await w3.done;

            // Wait for w1 and w2 to finish and release cleanly
            await Promise.all([w1.done, w2.done]);
            const w4 = await spawnWorker(100);
            assert(w4.status === 'ACQUIRED', 'After workers exited, released slot was immediately reusable (w4 ACQUIRED)');
            await w4.done;

            // Live HTTP tenant isolation + unwritable fail-closed test on /api/chat-stream.php
            const setMaxOne = await requestRaw('POST', '/api/admin/settings/index.php', {
                settings: { max_concurrent_streams: 1 }
            }, { Cookie: superCookie, 'X-CSRF-Token': superCsrf });
            assert(setMaxOne.status === 200, 'Temporarily set max_concurrent_streams=1 for live HTTP isolation test');

            // Hold Tenant A's sole slot using an external www-data PHP worker (8s hold to outlive HTTP chat-stream roundtrip)
            const holdA = spawn('docker', ['exec', '-u', 'www-data', 'ai-chatbot-php-1', 'php', `/var/www/html/tests/${holdScriptName}`, `tenant:${orgAId}`, '1', '8000']);
            await new Promise((resolve, reject) => {
                let buf = '';
                const timer = setTimeout(() => reject(new Error('Timed out waiting for Tenant A slot hold: ' + buf)), 5000);
                holdA.stdout.on('data', (d) => {
                    buf += d.toString();
                    if (buf.includes('ACQUIRED')) {
                        clearTimeout(timer);
                        resolve();
                    }
                });
                holdA.on('error', (e) => { clearTimeout(timer); reject(e); });
            });

            // Hit /api/chat-stream.php for Tenant A -> MUST get 429
            const httpA = await requestRaw('POST', '/api/chat-stream.php', { api_key: botKeyA, message: 'hello A' });
            assert(httpA.status === 429 && (httpA.raw || '').includes('Too many concurrent chat streams'), `Tenant A saturated gets HTTP 429 (got ${httpA.status})`);

            // Simultaneously hit /api/chat-stream.php for Tenant B -> MUST NOT get 429 (isolated tenant accounting!)
            const httpB = await requestRaw('POST', '/api/chat-stream.php', { api_key: botKeyB, message: 'hello B' });
            assert(httpB.status !== 429 && httpB.status !== 503, `Tenant B unaffected by Tenant A saturation (got HTTP ${httpB.status})`);

            await new Promise((r) => holdA.on('close', r));

            // After holdA exits, Tenant A is unblocked again (verifies live release + SSE operation)
            const httpAAfter = await requestRaw('POST', '/api/chat-stream.php', { api_key: botKeyA, message: 'hello A after release' });
            assert(httpAAfter.status === 200 && (httpAAfter.raw || '').includes('"type":"done"'), `Tenant A SSE stream succeeds after release (got ${httpAAfter.status})`);
        } finally {
            try { fs.unlinkSync(holdScriptHost); } catch (_) {}
        }

        // Unauth check on /api/chat-stream.php still 401
        const unauthSse = await requestRaw('POST', '/api/chat-stream.php', { api_key: 'pk_invalid_none', message: 'hi' });
        assert(unauthSse.status === 401, `Unauthenticated chat-stream.php preserves 401 rejection (got ${unauthSse.status})`);

        // Unwritable lock directory MUST fail closed (CLI unit + live HTTP 503)
        const unwritableOut = phpEval(`
            $roDir = '/tmp/monkitx_ro_test_${ts}';
            @mkdir($roDir, 0770, true);
            @chmod($roDir, 0555);
            // Note: running as www-data so kernel enforces read-only directory
            $res = App\\Security\\RateLimiter::tryAcquireStreamSlot('test_ro', 2, $roDir);
            ok($res['acquired'] === false && $res['reason'] === 'lock_unavailable', 'Expected lock_unavailable on unwritable dir, got ' . $res['reason']);
            ok(App\\Security\\RateLimiter::acquireStreamSlot('test_ro', 2, $roDir) === null, 'acquireStreamSlot returns null instead of php://temp fail-open');
            ok(App\\Security\\RateLimiter::getLastStreamSlotError() === 'lock_unavailable', 'Error reason recorded as lock_unavailable');
            echo 'UNWRITABLE_FAIL_CLOSED_OK';
        `, 'www-data');
        assert(unwritableOut === 'UNWRITABLE_FAIL_CLOSED_OK', 'Unwritable lock storage fails closed as www-data without php://temp fallback');
        execSync(`docker exec ai-chatbot-php-1 rm -rf /tmp/monkitx_ro_test_${ts}`);

        // Live HTTP 503 test when /tmp/monkitx_sse_slots is temporarily made non-writable for www-data
        try {
            execSync('docker exec ai-chatbot-php-1 chmod 0555 /tmp/monkitx_sse_slots');
            const httpFailClosed = await requestRaw('POST', '/api/chat-stream.php', { api_key: botKeyB, message: 'test fail closed 503' });
            assert(
                httpFailClosed.status === 503 && (httpFailClosed.raw || '').includes('STREAM_CONCURRENCY_UNAVAILABLE'),
                `Live HTTP /api/chat-stream.php returns 503 STREAM_CONCURRENCY_UNAVAILABLE when locking is unavailable (got ${httpFailClosed.status}: ${httpFailClosed.raw.slice(0, 140)})`
            );
        } finally {
            execSync('docker exec ai-chatbot-php-1 sh -c "chown www-data:www-data /tmp/monkitx_sse_slots && chmod 0770 /tmp/monkitx_sse_slots"');
        }

        // Symlink lock attack test (refuses symlink target and leaves canary untouched)
        const symlinkAttackOut = phpEval(`
            $isoDir = '/tmp/monkitx_sym_test_${ts}';
            @mkdir($isoDir, 0770, true);
            chown($isoDir, 'www-data');
            chgrp($isoDir, 'www-data');
            $canary = '/tmp/monkitx_canary_${ts}.txt';
            file_put_contents($canary, 'UNTOUCHED_CANARY');
            $hash = substr(hash('sha256', 'sym_bucket'), 0, 32);
            $symLock = $isoDir . '/sse_' . $hash . '_0.lock';
            @symlink($canary, $symLock);

            $res = App\\Security\\RateLimiter::tryAcquireStreamSlot('sym_bucket', 1, $isoDir);
            ok($res['acquired'] === false && $res['reason'] === 'lock_unavailable', 'Symlink lock file failed closed with lock_unavailable');
            ok(file_get_contents($canary) === 'UNTOUCHED_CANARY', 'Canary file was never modified or truncated via symlink');
            echo 'SYMLINK_BLOCKED_OK';
        `, 'www-data');
        assert(symlinkAttackOut === 'SYMLINK_BLOCKED_OK', 'Symlink lock manipulation attempt blocked and fail-closed cleanly');
        execSync(`docker exec ai-chatbot-php-1 rm -rf /tmp/monkitx_sym_test_${ts} /tmp/monkitx_canary_${ts}.txt`);

        // Stale lock cleanup test (inactive aged deleted, actively locked aged preserved)
        const staleOut = phpEval(`
            $stDir = '/tmp/monkitx_stale_test_${ts}';
            @mkdir($stDir, 0770, true);
            chown($stDir, 'www-data');
            chgrp($stDir, 'www-data');

            $active = App\\Security\\RateLimiter::tryAcquireStreamSlot('stale_active', 1, $stDir);
            ok($active['acquired'] === true, 'Acquired active slot');
            $idle = App\\Security\\RateLimiter::tryAcquireStreamSlot('stale_idle', 1, $stDir);
            ok($idle['acquired'] === true, 'Acquired idle slot');
            App\\Security\\RateLimiter::releaseStreamSlot($idle['handle']);

            $activePath = $stDir . '/sse_' . substr(hash('sha256', 'stale_active'), 0, 32) . '_0.lock';
            $idlePath = $stDir . '/sse_' . substr(hash('sha256', 'stale_idle'), 0, 32) . '_0.lock';
            touch($activePath, time() - 7200);
            touch($idlePath, time() - 7200);

            $removed = App\\Security\\RateLimiter::cleanupStaleStreamSlots(3600, $stDir);
            ok($removed === 1, 'Expected exactly 1 stale inactive lock removed, got ' . $removed);
            ok(file_exists($activePath) === true, 'Actively locked file preserved despite old mtime');
            ok(file_exists($idlePath) === false, 'Inactive stale lock file cleanly unlinked');

            App\\Security\\RateLimiter::releaseStreamSlot($active['handle']);
            echo 'STALE_CLEANUP_OK';
        `, 'www-data');
        assert(staleOut === 'STALE_CLEANUP_OK', 'Stale lock cleanup removed inactive aged locks while preserving active stream locks');
        execSync(`docker exec ai-chatbot-php-1 rm -rf /tmp/monkitx_stale_test_${ts}`);

    } finally {
        // Restore original platform settings & clean all test DB rows
        sqlExec(`DELETE FROM rate_limits;`);
        if (origTagline) {
            const safeTag = origTagline.replace(/'/g, "\\'");
            sqlExec(`UPDATE system_settings SET setting_value='${safeTag}', updated_at=NOW() WHERE setting_key='platform_tagline';`);
        }
        if (origMaxStreams) {
            sqlExec(`UPDATE system_settings SET setting_value='${origMaxStreams}', updated_at=NOW() WHERE setting_key='max_concurrent_streams';`);
        }
        phpEval(`App\\Services\\SystemSettingsService::invalidateCache();`);

        if (botAId) sqlExec(`DELETE FROM bot_domains WHERE bot_id=${botAId};`);
        if (botBId) sqlExec(`DELETE FROM bot_domains WHERE bot_id=${botBId};`);
        if (botAId) sqlExec(`DELETE FROM api_keys WHERE bot_id=${botAId};`);
        if (botBId) sqlExec(`DELETE FROM api_keys WHERE bot_id=${botBId};`);
        if (botAId) sqlExec(`DELETE m FROM messages m INNER JOIN conversations c ON c.id=m.conversation_id WHERE c.bot_id=${botAId};`);
        if (botBId) sqlExec(`DELETE m FROM messages m INNER JOIN conversations c ON c.id=m.conversation_id WHERE c.bot_id=${botBId};`);
        if (botAId) sqlExec(`DELETE FROM conversations WHERE bot_id=${botAId};`);
        if (botBId) sqlExec(`DELETE FROM conversations WHERE bot_id=${botBId};`);
        if (orgAId) sqlExec(`DELETE FROM visitor_sessions WHERE organization_id=${orgAId};`);
        if (orgBId) sqlExec(`DELETE FROM visitor_sessions WHERE organization_id=${orgBId};`);
        if (botAId) sqlExec(`DELETE FROM bots WHERE id=${botAId};`);
        if (botBId) sqlExec(`DELETE FROM bots WHERE id=${botBId};`);
        if (orgAId) sqlExec(`DELETE FROM organization_subscriptions WHERE organization_id=${orgAId};`);
        if (orgBId) sqlExec(`DELETE FROM organization_subscriptions WHERE organization_id=${orgBId};`);
        if (orgAId) sqlExec(`DELETE FROM organizations WHERE id=${orgAId};`);
        if (orgBId) sqlExec(`DELETE FROM organizations WHERE id=${orgBId};`);
        if (adminId) sqlExec(`DELETE FROM admins WHERE id=${adminId};`);
        sqlExec(`DELETE FROM audit_logs WHERE JSON_EXTRACT(metadata, '$.admin_id') = ${adminId || -1};`);
        execSync('docker exec ai-chatbot-php-1 sh -c "chown www-data:www-data /tmp/monkitx_sse_slots 2>/dev/null || true; chmod 0770 /tmp/monkitx_sse_slots 2>/dev/null || true"');
    }

    console.log('\n========================================================================');
    console.log(`STEP 2.1 CACHE & SSE HARDENING SUITE: ${passed} / ${total} PASSED`);
    console.log('========================================================================');
}

main().catch((err) => {
    console.error('\nTEST SUITE FAILED:', err.message);
    process.exit(1);
});
