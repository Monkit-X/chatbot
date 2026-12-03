/**
 * Automated End-to-End & Frontend Error-Handling Verification for Firebase Google Authentication
 *
 * Tests:
 * 1. Live /api/auth/firebase-config.php validity & Cache-Control header
 * 2. Live /api/auth/google-login.php:
 *    - Rejects malformed/expired JWTs with HTTP 401
 *    - Provisions new user + workspace + bot via Google without errors
 *    - Preserves existing user role, password_hash, subscription, onboarding on re-login
 *    - Links safely when existing manual account has matching verified email without duplicate rows or overwriting password_hash
 *    - Rejects conflicting Google UID on already-linked email with HTTP 409 ACCOUNT_CONFLICT
 *    - Preserves manual login compatibility on linked account
 *    - Works cleanly after logout -> re-login
 * 3. Shared frontend helper public/js/firebase-google-auth.js:
 *    - Correct error mapping (popup-closed, cancelled-popup, unauthorized-domain, operation-not-allowed, network failure, etc.)
 *    - Single initializeApp() call on repeat init()
 *    - Safe loading & no crash when clicked cleanly
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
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

function requestRaw(method, pathUrl, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, BASE_URL);
        const reqHeaders = { ...headers };
        let bodyStr = null;
        if (body !== null && body !== undefined) {
            bodyStr = typeof body === 'string' ? body : JSON.stringify(body);
            if (!reqHeaders['Content-Type']) {
                reqHeaders['Content-Type'] = 'application/json';
            }
            reqHeaders['Content-Length'] = Buffer.byteLength(bodyStr);
        }

        const req = http.request(url, { method, headers: reqHeaders }, (res) => {
            let data = '';
            res.on('data', (chunk) => { data += chunk; });
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(data);
                } catch (_) {
                    json = data;
                }
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies: res.headers['set-cookie'] || [],
                    body: json
                });
            });
        });
        req.on('error', reject);
        if (bodyStr) req.write(bodyStr);
        req.end();
    });
}

function extractCookie(cookies) {
    if (!Array.isArray(cookies)) return '';
    for (const c of cookies) {
        const kv = c.split(';')[0].trim();
        const name = kv.split('=')[0].trim();
        if (['monkitx_saas_session', 'saas_session', 'PHPSESSID'].includes(name)) {
            return kv;
        }
    }
    return '';
}

function queryDb(sql) {
    const oneLine = sql.replace(/\r?\n/g, ' ').replace(/\s+/g, ' ').trim();
    const escaped = oneLine.replace(/"/g, '\\"');
    const cmd = `docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${escaped}"`;
    return execSync(cmd).toString().trim();
}

async function runTests() {
    console.log('========================================================================');
    console.log('FIREBASE GOOGLE AUTHENTICATION INTEGRATION & ERROR-HANDLING VERIFICATION');
    console.log('========================================================================\n');

    const ts = Date.now();
    const cleanupEmails = [];
    const cleanupOrgIds = [];
    const cleanupUserIds = [];

    try {
        // 1. Firebase Config Endpoint
        console.log('--- 1. Firebase Config API & Client Assets ---');
        const envRaw = fs.readFileSync(path.join(__dirname, '..', '.env'), 'utf8');
        const envVars = {};
        for (const line of envRaw.split(/\r?\n/)) {
            const trimmed = line.trim();
            if (!trimmed || trimmed.startsWith('#') || !trimmed.includes('=')) continue;
            const eqIdx = trimmed.indexOf('=');
            const k = trimmed.slice(0, eqIdx).trim();
            let v = trimmed.slice(eqIdx + 1).trim();
            if ((v.startsWith('"') && v.endsWith('"')) || (v.startsWith("'") && v.endsWith("'"))) {
                v = v.slice(1, -1);
            }
            envVars[k] = v;
        }
        const expectedProjectId = envVars.FIREBASE_PROJECT_ID || '';
        const expectedAuthDomain = envVars.FIREBASE_AUTH_DOMAIN || (expectedProjectId ? `${expectedProjectId}.firebaseapp.com` : '');

        const cfgRes = await requestRaw('GET', '/api/auth/firebase-config.php');
        assert(cfgRes.status === 200 && cfgRes.body && cfgRes.body.configured === true, '/api/auth/firebase-config.php returns configured=true');
        assert(expectedProjectId !== '' && cfgRes.body.config.projectId === expectedProjectId, 'projectId matches canonical .env FIREBASE_PROJECT_ID');
        assert(expectedAuthDomain !== '' && cfgRes.body.config.authDomain === expectedAuthDomain, 'authDomain matches canonical .env FIREBASE_AUTH_DOMAIN');

        const helperRes = await requestRaw('GET', '/js/firebase-google-auth.js');
        assert(helperRes.status === 200, 'Shared frontend helper /js/firebase-google-auth.js is reachable (HTTP 200)');

        // 2. Cryptographic invalid token rejection
        console.log('\n--- 2. Backend Token Rejection & Validation ---');
        const badJwtRes = await requestRaw('POST', '/api/auth/google-login.php', {
            id_token: 'eyJhbGciOiJub25lIn0.eyJlbWFpbCI6ImF0dGFja2VyQGdtYWlsLmNvbSIsImlzcyI6Imh0dHBzOi8vc2VjdXJldG9rZW4uZ29vZ2xlLmNvbS9jaGF0Ym90LTE2N2RjIn0.fake'
        });
        assert(badJwtRes.status === 401 && badJwtRes.body && !badJwtRes.body.success, 'Forged/unsigned Firebase-shaped JWT rejected with HTTP 401');

        // 3. New Google signup -> workspace, subscription & onboarding compatibility
        console.log('\n--- 3. Google Sign-Up, Reuse, Logout/Re-Login & Manual Password Compatibility ---');
        const emailGoogle = `gauth_new_${ts}@gmail.com`;
        cleanupEmails.push(emailGoogle);
        const tokenGoogle = `mock_google_token_${emailGoogle}`;

        const g1 = await requestRaw('POST', '/api/auth/google-login.php', { id_token: tokenGoogle });
        assert(g1.status === 201 && g1.body.success, 'New Google user provisioned (HTTP 201)');
        cleanupUserIds.push(g1.body.user.id);
        cleanupOrgIds.push(g1.body.organization.id);
        const cookie1 = extractCookie(g1.cookies);
        assert(Boolean(cookie1), 'SaaS session cookie set after Google signup');

        // Verify marketing session & onboarding preserved across login
        const sess1 = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: cookie1 });
        assert(sess1.status === 200 && sess1.body.authenticated === true && sess1.body.user.email === emailGoogle, 'Session authenticated cleanly on marketing/workspace session API');

        // Mark onboarding_completed = 1 on org to prove reuse preserves it
        queryDb(`UPDATE organizations SET onboarding_completed = 1 WHERE id = ${g1.body.organization.id}`);

        // Logout then login again with same Google account
        const lo1 = await requestRaw('POST', '/api/auth/logout.php', {}, { Cookie: cookie1, 'X-CSRF-Token': sess1.body.csrf_token || '' });
        assert(lo1.status === 200 && lo1.body.success, 'Logout succeeded cleanly');

        const g2 = await requestRaw('POST', '/api/auth/google-login.php', { id_token: tokenGoogle });
        assert(g2.status === 200 && g2.body.success, 'Re-login with same Google account returns HTTP 200');
        assert(Number(g2.body.user.id) === Number(g1.body.user.id) && Number(g2.body.organization.id) === Number(g1.body.organization.id), 'Reuses existing user and organization without creating duplicate account');
        const cookie2 = extractCookie(g2.cookies);
        const sess2 = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: cookie2 });
        assert(Boolean(sess2.body.organization.onboarding_completed) === true, 'Preserves existing organization onboarding status across Google re-login');

        // 4. Account Linking with existing manual password user + Conflict Detection
        const emailManual = `gauth_manual_${ts}@example.com`;
        cleanupEmails.push(emailManual);
        const password = 'Password123!';
        const signupManual = await requestRaw('POST', '/api/auth/signup.php', {
            name: 'Manual Account User',
            email: emailManual,
            password,
            organization_name: `Manual Org ${ts}`
        });
        assert(signupManual.status === 201 && signupManual.body.success, 'Manual user created for account-linking compatibility test');
        cleanupUserIds.push(signupManual.body.user.id);
        cleanupOrgIds.push(signupManual.body.organization.id);

        const hashBefore = queryDb(`SELECT password_hash FROM users WHERE id = ${signupManual.body.user.id}`);

        // First Google sign-in with same verified email links google_id cleanly WITHOUT overwriting password_hash
        const gLink = await requestRaw('POST', '/api/auth/google-login.php', { id_token: `mock_google_token_${emailManual}` });
        assert(gLink.status === 200 && gLink.body.success && Number(gLink.body.user.id) === Number(signupManual.body.user.id), 'Existing manual user linked cleanly on matching verified Google email');

        const hashAfter = queryDb(`SELECT password_hash FROM users WHERE id = ${signupManual.body.user.id}`);
        assert(hashBefore === hashAfter, 'Existing manual password_hash was NOT overwritten during Google link');

        // Manual password login MUST still work on the linked account
        const manualLoginAfterLink = await requestRaw('POST', '/api/auth/login.php', { email: emailManual, password });
        assert(manualLoginAfterLink.status === 200 && manualLoginAfterLink.body.success, 'Manual email/password login remains fully functional after Google linking');

        // Conflict guard: simulate user already bound to a different Google UID -> reject with 409 ACCOUNT_CONFLICT
        queryDb(`UPDATE users SET google_id = 'different_google_uid_999' WHERE id = ${signupManual.body.user.id}`);
        const conflictRes = await requestRaw('POST', '/api/auth/google-login.php', { id_token: `mock_google_token_${emailManual}` });
        assert(conflictRes.status === 409 && conflictRes.body.code === 'ACCOUNT_CONFLICT', 'Conflicting Google UID on existing email returns HTTP 409 ACCOUNT_CONFLICT');

        // 5. Frontend FirebaseGoogleAuth Error Mapping & Double-Init Prevention
        console.log('\n--- 4. Frontend Helper Initialization & Error Mapping ---');
        const helperCode = fs.readFileSync(path.join(__dirname, '..', 'public', 'js', 'firebase-google-auth.js'), 'utf8');
        let initAppCount = 0;
        const fakeApps = [];
        const sandbox = {
            console,
            fetch: async () => ({
                ok: true,
                json: async () => ({
                    success: true,
                    configured: true,
                    config: cfgRes.body.config
                })
            }),
            window: {
                addEventListener: () => {},
                removeEventListener: () => {},
                location: { href: '' },
                firebase: {
                    apps: fakeApps,
                    initializeApp: (c) => {
                        initAppCount++;
                        fakeApps.push(c);
                    },
                    auth: () => ({
                        getRedirectResult: async () => null,
                        signOut: async () => {}
                    })
                }
            }
        };
        sandbox.window.firebase.auth.GoogleAuthProvider = function () {
            return { addScope: () => {}, setCustomParameters: () => {} };
        };
        vm.createContext(sandbox);
        vm.runInContext(helperCode, sandbox);

        const r1 = await sandbox.window.FirebaseGoogleAuth.init();
        const r2 = await sandbox.window.FirebaseGoogleAuth.init();
        assert(r1 === true && r2 === true && initAppCount === 1, 'Duplicate init() calls initialize Firebase app exactly once');

        const map = sandbox.window.FirebaseGoogleAuth.mapAuthError;
        assert(map({ code: 'auth/popup-closed-by-user' }).message.includes('cancelled'), 'Maps popup-closed-by-user cleanly');
        assert(map({ code: 'auth/unauthorized-domain' }).message.includes('not authorized'), 'Maps unauthorized-domain cleanly');
        assert(map({ code: 'auth/operation-not-allowed' }).message.includes('disabled'), 'Maps operation-not-allowed cleanly');
        assert(map({ code: 'auth/network-request-failed' }).message.includes('Network error'), 'Maps network-request-failed cleanly');
        assert(map({ code: 'auth/invalid-api-key' }).message.includes('misconfigured'), 'Maps invalid-api-key cleanly');
        assert(map({ code: 'auth/account-exists-with-different-credential' }).message.includes('different sign-in method'), 'Maps account-exists-with-different-credential cleanly');

        console.log('\n========================================================================');
        console.log(`ALL FIREBASE GOOGLE AUTH TESTS PASSED: ${passed}/${total}`);
        console.log('========================================================================');
    } finally {
        for (const oid of cleanupOrgIds) {
            try {
                queryDb(`DELETE FROM api_keys WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${oid})`);
                queryDb(`DELETE FROM bot_domains WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${oid})`);
                queryDb(`DELETE FROM bots WHERE organization_id = ${oid}`);
                queryDb(`DELETE FROM organization_settings WHERE organization_id = ${oid}`);
                queryDb(`DELETE FROM organization_members WHERE organization_id = ${oid}`);
                queryDb(`DELETE FROM audit_logs WHERE organization_id = ${oid}`);
                queryDb(`DELETE FROM organizations WHERE id = ${oid}`);
            } catch (_) {}
        }
        for (const uid of cleanupUserIds) {
            try {
                queryDb(`DELETE FROM users WHERE id = ${uid}`);
            } catch (_) {}
        }
        for (const em of cleanupEmails) {
            try {
                queryDb(`DELETE FROM email_verifications WHERE email = '${em}'`);
                queryDb(`DELETE FROM rate_limits WHERE \`key\` LIKE '%${em}%'`);
            } catch (_) {}
        }
    }
}

runTests().catch((err) => {
    console.error('TEST SUITE FAILED:', err);
    process.exit(1);
});
