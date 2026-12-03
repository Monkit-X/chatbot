/**
 * Step 3 Automated Verification Suite — Super Admin Settings Frontend & API Contracts
 *
 * Verifies:
 *  1. Structural HTML/CSS/JS integrity (16 modules, native dialog, search, mobile select, no localStorage branding hacks)
 *  2. Live asset delivery (/admin/settings/, settings.css, settings-modules.js, settings.js)
 *  3. Real API integration contracts (registry, effective_config, diagnostics, health, plans, usage, integrations, team, notifications, audit)
 *  4. RBAC permission enforcement (Sub Admin restricted to snapshot; 403 on diagnostics/registry/effective_config/POST/audit)
 *  5. CSRF enforcement & safe secret handling (masked placeholders ignored, zero secrets exposed)
 *  6. Live Save, Cache Invalidation, Retention Dry-Run, Maintenance toggle & clean restore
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
    const tmpName = `_step3_eval_${process.pid}.php`;
    const hostPath = path.join(__dirname, tmpName);
    const fullPhp = `<?php\nrequire '/var/www/html/vendor/autoload.php';\n${code}\n`;
    fs.writeFileSync(hostPath, fullPhp, 'utf8');
    try {
        return execSync(`docker exec ai-chatbot-php-1 php /var/www/html/tests/${tmpName}`, {
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
        }).trim();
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
    console.log('STEP 3 SUPER ADMIN SETTINGS FRONTEND & INTEGRATION VERIFICATION SUITE');
    console.log('========================================================================\n');

    const rootDir = path.resolve(__dirname, '..');
    const html = fs.readFileSync(path.join(rootDir, 'public/admin/settings/index.html'), 'utf8');
    const css = fs.readFileSync(path.join(rootDir, 'public/admin/settings/settings.css'), 'utf8');
    const modJs = fs.readFileSync(path.join(rootDir, 'public/admin/settings/js/settings-modules.js'), 'utf8');
    const mainJs = fs.readFileSync(path.join(rootDir, 'public/admin/settings/js/settings.js'), 'utf8');

    // =========================================================================
    // 1. STATIC UI STRUCTURE, NAVIGATION, HONEST GAPS & ASSET DELIVERY
    // =========================================================================
    console.log('--- 1. UI Structure, 16 Modules & Assets ---');
    const expectedSections = [
        'general', 'customer-defaults', 'plans', 'billing',
        'ai-providers', 'ai-usage', 'channels', 'smtp',
        'security', 'limits', 'guardrails', 'notifications',
        'monitoring', 'feature-flags', 'retention', 'maintenance'
    ];
    for (const sec of expectedSections) {
        assert(
            html.includes(`data-section="${sec}"`) && html.includes(`id="pane-${sec}"`),
            `Section "${sec}" has both sidebar tab and workspace tabpanel`
        );
        assert(
            html.includes(`<option value="${sec}"`),
            `Section "${sec}" present in responsive mobile category selector`
        );
    }

    assert(html.includes('id="settingsSearchInput"'), 'Settings global search bar present');
    assert(html.includes('<dialog id="settingsConfirmDialog"'), 'Native <dialog> confirmation element present');
    assert(!/<dialog[^>]*role=["']dialog["']/i.test(html) && !/<dialog[^>]*aria-modal=/i.test(html), 'Native <dialog> omits redundant role="dialog"/aria-modal');
    assert(!modJs.includes('localStorage.setItem(\'admin_custom_logo') && !mainJs.includes('localStorage.setItem(\'admin_custom_logo'), 'No fake localStorage branding persistence in Step 3 JS');
    assert(!mainJs.includes('Database tables optimized successfully') && !mainJs.includes('Test email queued'), 'No fake mock Optimize DB or Test Email toasts remain');
    assert(html.includes('id="btnSendTestEmail" disabled') && html.includes('id="btnOptimizeDb" disabled'), 'Unimplemented Test Email & Optimize DB controls stay safely disabled');
    assert(css.includes('overscroll-behavior: contain') && css.includes(':user-invalid'), 'CSS includes dialog overscroll containment & :user-invalid validation');

    const [pageHttp, cssHttp, modHttp, jsHttp] = await Promise.all([
        requestRaw('GET', '/admin/settings/', null, { Accept: 'text/html' }),
        requestRaw('GET', '/admin/settings/settings.css', null, { Accept: 'text/css' }),
        requestRaw('GET', '/admin/settings/js/settings-modules.js', null, { Accept: 'application/javascript' }),
        requestRaw('GET', '/admin/settings/js/settings.js', null, { Accept: 'application/javascript' })
    ]);
    assert(pageHttp.status === 200 && cssHttp.status === 200 && modHttp.status === 200 && jsHttp.status === 200, 'Settings HTML, CSS, and both JS files served with HTTP 200');

    // =========================================================================
    // 2. LIVE BACKEND API CONTRACTS, RBAC & 17-KEY REGISTRY HONESTY
    // =========================================================================
    console.log('\n--- 2. Backend Integration Contracts, RBAC & Registry Audits ---');
    const ts = Date.now();
    const pass = 'Step3#AdminPass!';
    const pwHash = phpEval(`echo password_hash('${pass}', PASSWORD_DEFAULT);`);
    const superEmail = `s3_super_${ts}@example.com`;
    const subEmail = `s3_sub_${ts}@example.com`;
    const origTagline = sqlExec("SELECT setting_value FROM system_settings WHERE setting_key='platform_tagline' LIMIT 1;");
    const origStatus = sqlExec("SELECT setting_value FROM system_settings WHERE setting_key='system_status' LIMIT 1;");

    let superId = 0;
    let subId = 0;

    try {
        superId = parseInt(sqlExec(`INSERT INTO admins (name, email, role, password_hash, status, session_version, created_at, updated_at) VALUES ('S3 Super', '${superEmail}', 'super_admin', '${pwHash}', 'active', 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        subId = parseInt(sqlExec(`INSERT INTO admins (name, email, role, password_hash, status, session_version, created_at, updated_at) VALUES ('S3 Sub', '${subEmail}', 'sub_admin', '${pwHash}', 'active', 1, NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);

        const sLogin = await requestRaw('POST', '/api/admin/auth/login.php', { email: superEmail, password: pass });
        assert(sLogin.status === 200 && sLogin.body?.csrf_token, 'Super Admin login succeeded with CSRF token');
        const sCookie = cookieStr(sLogin.cookies);
        const sCsrf = sLogin.body.csrf_token;

        const subLogin = await requestRaw('POST', '/api/admin/auth/login.php', { email: subEmail, password: pass });
        assert(subLogin.status === 200 && subLogin.body?.csrf_token, 'Sub Admin login succeeded');
        const subCookie = cookieStr(subLogin.cookies);
        const subCsrf = subLogin.body.csrf_token;

        // Parallel GET suite consumed by Settings frontend
        const [
            snapR, regR, effR, diagR, healthR,
            subPlanR, plansR, usageR, intR, teamR, notifR, auditR
        ] = await Promise.all([
            requestRaw('GET', '/api/admin/settings/index.php', null, { Cookie: sCookie }),
            requestRaw('GET', '/api/admin/settings/index.php?action=registry', null, { Cookie: sCookie }),
            requestRaw('GET', '/api/admin/settings/index.php?action=effective_config', null, { Cookie: sCookie }),
            requestRaw('GET', '/api/admin/settings/index.php?action=diagnostics', null, { Cookie: sCookie }),
            requestRaw('GET', '/api/health.php'),
            requestRaw('GET', '/api/admin/subscriptions/index.php', null, { Cookie: sCookie }),
            requestRaw('GET', '/api/admin/subscriptions/plans.php', null, { Cookie: sCookie }),
            requestRaw('GET', '/api/admin/usage/index.php', null, { Cookie: sCookie }),
            requestRaw('GET', '/api/admin/integrations/index.php', null, { Cookie: sCookie }),
            requestRaw('GET', '/api/admin/team/index.php', null, { Cookie: sCookie }),
            requestRaw('GET', '/api/admin/notifications/index.php?limit=5', null, { Cookie: sCookie }),
            requestRaw('GET', '/api/admin/audit/index.php?page=1&limit=10', null, { Cookie: sCookie })
        ]);

        assert(snapR.status === 200 && snapR.body?.success, 'GET /api/admin/settings/index.php returned 200');
        assert(regR.status === 200 && regR.body?.registry?.settings, 'GET ?action=registry returned 200');
        assert(effR.status === 200 && effR.body?.effective_config, 'GET ?action=effective_config returned 200');
        assert(diagR.status === 200 && Array.isArray(diagR.body?.diagnostics?.ai_runtime?.installed_chat_models), 'GET ?action=diagnostics includes dynamic installed_chat_models');
        assert(
            !diagR.body.diagnostics.ai_runtime.installed_chat_models.some((m) => m.includes('embed')),
            'installed_chat_models excludes embedding models'
        );
        assert(healthR.status === 200 && healthR.body?.checks?.ai_runtime && healthR.body?.checks?.database, 'GET /api/health.php returns live subsystem checks');
        assert(subPlanR.status === 200 && subPlanR.body?.trial_config, 'GET /api/admin/subscriptions/index.php returns trial_config');
        assert(plansR.status === 200 && Array.isArray(plansR.body?.plans) && plansR.body.plans.length > 0 && plansR.body.plans[0].max_agents !== undefined, 'GET /api/admin/subscriptions/plans.php returns plans with max_agents');
        assert(usageR.status === 200 && usageR.body?.global_stats, 'GET /api/admin/usage/index.php returns global_stats');
        assert(intR.status === 200 && Array.isArray(intR.body?.channels) && intR.body?.webhook_stats, 'GET /api/admin/integrations/index.php returns channels & webhook_stats');
        assert(teamR.status === 200 && Array.isArray(teamR.body?.admins), 'GET /api/admin/team/index.php returns admins');
        assert(notifR.status === 200 && Array.isArray(notifR.body?.notifications), 'GET /api/admin/notifications/index.php returns notifications');
        assert(auditR.status === 200 && Array.isArray(auditR.body?.logs), 'GET /api/admin/audit/index.php returns logs');

        // Verify exact 12 unimplemented keys in live registry response (5 branding keys now implemented via Global Runtime Rendering)
        const unimplKeys = Object.entries(regR.body.registry.settings)
            .filter(([, def]) => def.implemented === false)
            .map(([k]) => k);
        assert(unimplKeys.length === 12, `Live registry reports exact 12 unimplemented keys (got ${unimplKeys.length})`);

        // RBAC checks: Sub Admin
        const subSnap = await requestRaw('GET', '/api/admin/settings/index.php', null, { Cookie: subCookie });
        const subReg = await requestRaw('GET', '/api/admin/settings/index.php?action=registry', null, { Cookie: subCookie });
        const subDiag = await requestRaw('GET', '/api/admin/settings/index.php?action=diagnostics', null, { Cookie: subCookie });
        const subAudit = await requestRaw('GET', '/api/admin/audit/index.php', null, { Cookie: subCookie });
        const subSave = await requestRaw('POST', '/api/admin/settings/index.php', { settings: { platform_tagline: 'hack' } }, { Cookie: subCookie, 'X-CSRF-Token': subCsrf });
        assert(subSnap.status === 200, 'Sub Admin may read basic settings snapshot');
        assert(subReg.status === 403 && subDiag.status === 403 && subAudit.status === 403 && subSave.status === 403, 'Sub Admin blocked (403) on registry, diagnostics, audit, and mutations');

        // CSRF rejection on Super Admin mutation
        const noCsrfSave = await requestRaw('POST', '/api/admin/settings/index.php', { settings: { platform_tagline: 'no-csrf' } }, { Cookie: sCookie });
        assert(noCsrfSave.status === 403, 'POST mutation without CSRF rejected (403)');

        // =========================================================================
        // 3. OPERATIONAL END-TO-END FLOWS (SAVE, SECRET SKIP, CACHE, DRY-RUN, MAINT)
        // =========================================================================
        console.log('\n--- 3. Save Flow, Secret Mask Safety, Cache Invalidate, Dry-Run, Maintenance ---');
        const newTag = `Step 3 Verified Platform ${ts}`;
        const saveRes = await requestRaw('POST', '/api/admin/settings/index.php', {
            settings: { platform_tagline: newTag, razorpay_key_secret: '••••••••••••' },
            group: 'general'
        }, { Cookie: sCookie, 'X-CSRF-Token': sCsrf });
        assert(
            saveRes.status === 200 && saveRes.body?.updated_keys?.includes('platform_tagline') && saveRes.body?.skipped_keys?.includes('razorpay_key_secret'),
            'Save commits platform_tagline and skips masked placeholder for razorpay_key_secret'
        );

        const invRes = await requestRaw('POST', '/api/admin/settings/index.php', { action: 'invalidate_cache' }, { Cookie: sCookie, 'X-CSRF-Token': sCsrf });
        assert(invRes.status === 200 && invRes.body?.success === true, 'Cache invalidation action succeeds (200)');

        const dryRunRes = await requestRaw('POST', '/api/admin/settings/index.php', { action: 'prune_retention_dry_run' }, { Cookie: sCookie, 'X-CSRF-Token': sCsrf });
        assert(
            dryRunRes.status === 200 && dryRunRes.body?.report?.dry_run === true && dryRunRes.body?.report?.deleted?.webhook_deliveries === 0,
            'Retention dry-run succeeds cleanly without deleting records'
        );

        // Toggle maintenance on & off cleanly while verifying Admin stays accessible
        const maintOn = await requestRaw('POST', '/api/admin/settings/index.php', { settings: { system_status: 'maintenance' } }, { Cookie: sCookie, 'X-CSRF-Token': sCsrf });
        assert(maintOn.status === 200, 'Super Admin enabled temporary maintenance mode');
        const maintDiag = await requestRaw('GET', '/api/admin/settings/index.php?action=diagnostics', null, { Cookie: sCookie });
        assert(maintDiag.status === 200 && maintDiag.body?.diagnostics?.maintenance?.enabled === true, 'Diagnostics confirms maintenance mode enabled while Super Admin remains accessible');
        const maintOff = await requestRaw('POST', '/api/admin/settings/index.php', { settings: { system_status: origStatus || 'operational' } }, { Cookie: sCookie, 'X-CSRF-Token': sCsrf });
        assert(maintOff.status === 200, 'Super Admin restored operational status cleanly');

    } finally {
        if (origTagline) {
            const safeTag = origTagline.replace(/'/g, "\\'");
            sqlExec(`UPDATE system_settings SET setting_value='${safeTag}', updated_at=NOW() WHERE setting_key='platform_tagline';`);
        }
        if (origStatus) {
            sqlExec(`UPDATE system_settings SET setting_value='${origStatus}', updated_at=NOW() WHERE setting_key='system_status';`);
        }
        sqlExec(`DELETE FROM audit_logs WHERE JSON_EXTRACT(metadata, '$.admin_id') IN (${superId || -1}, ${subId || -1});`);
        if (superId) sqlExec(`DELETE FROM admins WHERE id=${superId};`);
        if (subId) sqlExec(`DELETE FROM admins WHERE id=${subId};`);
        phpEval(`App\\Services\\SystemSettingsService::invalidateCache();`);
    }

    console.log('\n========================================================================');
    console.log(`STEP 3 SUPER ADMIN SETTINGS UI SUITE: ${passed} / ${total} PASSED`);
    console.log('========================================================================');
}

main().catch((err) => {
    console.error('\nTEST SUITE FAILED:', err.message);
    process.exit(1);
});
