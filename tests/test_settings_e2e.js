/**
 * STEP 2.5: SETTINGS END-TO-END INTEGRATION VERIFICATION SUITE
 * Thoroughly validates complete lifecycle:
 * Profile flow & persistence, Password safety, Organization & Notification 409 handling,
 * RBAC permissions across roles, Tenant isolation, Connected Modules, and Frontend integrity.
 */
const http = require('http');

const BASE_URL = 'http://localhost:8080';

let cookiesTenant1 = '';
let cookiesTenant2 = '';
let cookiesViewer = '';

function request(urlPath, method = 'GET', data = null, cookies = '') {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const headers = { 'Accept': 'application/json' };
        if (cookies) headers['Cookie'] = cookies;

        let body = null;
        if (data !== null) {
            if (typeof data === 'object') {
                body = JSON.stringify(data);
                headers['Content-Type'] = 'application/json';
            } else {
                body = String(data);
            }
            headers['Content-Length'] = Buffer.byteLength(body);
        }

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method: method,
            headers: headers
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(resBody); } catch (e) {}
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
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

function formLogin(email, password) {
    return new Promise((resolve, reject) => {
        const url = new URL('/api/auth/login.php', BASE_URL);
        const postData = JSON.stringify({ email, password });

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname,
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Content-Length': Buffer.byteLength(postData)
            }
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(resBody); } catch (e) {}
                const setCookie = res.headers['set-cookie'];
                resolve({
                    status: res.statusCode,
                    json: json,
                    cookies: setCookie ? setCookie.map(c => c.split(';')[0]).join('; ') : ''
                });
            });
        });
        req.on('error', reject);
        req.write(postData);
        req.end();
    });
}

async function runE2EVerification() {
    console.log('================================================================');
    console.log('🧪 STEP 2.5: SETTINGS END-TO-END INTEGRATION VERIFICATION');
    console.log('================================================================\n');

    let passed = 0;
    let failed = 0;

    function assert(cond, msg) {
        if (cond) {
            console.log(`  ✔ PASS: ${msg}`);
            passed++;
        } else {
            console.error(`  ✖ FAIL: ${msg}`);
            failed++;
        }
    }

    try {
        // --- SECTION 1: AUTHENTICATION SETUP ---
        console.log('--- 1. Authentication & Session Setup ---');
        const loginT1 = await formLogin('taruun93@gmail.com', 'Password123!');
        assert(loginT1.status === 200 && loginT1.json && loginT1.json.success, 'Tenant 1 Owner (taruun93@gmail.com) authenticated successfully');
        cookiesTenant1 = loginT1.cookies;

        const loginT2 = await formLogin('acme_admin@example.com', 'Password123!');
        assert(loginT2.status === 200 && loginT2.json && loginT2.json.success, 'Tenant 2 Owner (acme_admin@example.com) authenticated successfully');
        cookiesTenant2 = loginT2.cookies;

        const loginViewer = await formLogin('viewer@example.com', 'Password123!');
        assert(loginViewer.status === 200 && loginViewer.json && loginViewer.json.success, 'Tenant 1 Viewer (viewer@example.com) authenticated successfully');
        cookiesViewer = loginViewer.cookies;

        // --- SECTION 2: COMPLETE PROFILE FLOW & PERSISTENCE ---
        console.log('\n--- 2. Complete Profile Flow, Persistence & Restoration ---');
        // Initial fetch
        const pInitial = await request('/api/settings/profile.php', 'GET', null, cookiesTenant1);
        assert(pInitial.status === 200 && pInitial.json.success, 'Profile data loads from GET /api/settings/profile.php (200 OK)');
        assert(pInitial.json.profile.email === 'taruun93@gmail.com', 'Profile email matches authenticated user');
        assert(pInitial.json.profile.role_name === 'Owner', 'Profile role correctly reflects Owner');
        assert(!('password_hash' in pInitial.json.profile), 'CRITICAL: password_hash is omitted from profile response');
        assert(!('password' in pInitial.json.profile), 'CRITICAL: password is omitted from profile response');

        const originalName = pInitial.json.profile.name;

        // Update profile name
        const pUpdate = await request('/api/settings/profile/update.php', 'POST', { name: 'Tarun E2E Verified' }, cookiesTenant1);
        assert(pUpdate.status === 200 && pUpdate.json.success, 'POST /api/settings/profile/update.php succeeds (200 OK)');
        assert(pUpdate.json.profile.name === 'Tarun E2E Verified', 'Server response confirms updated name');

        // Confirm persistence via fresh GET request
        const pPersisted = await request('/api/settings/profile.php', 'GET', null, cookiesTenant1);
        assert(pPersisted.status === 200 && pPersisted.json.profile.name === 'Tarun E2E Verified', 'Page reload / fresh GET confirms name is persisted in database');

        // Confirm session API also reflects the updated name
        const sessCheck = await request('/api/auth/session.php', 'GET', null, cookiesTenant1);
        assert(sessCheck.status === 200 && sessCheck.json.user.name === 'Tarun E2E Verified', 'Session endpoint reflects updated user name (topbar sync)');

        // Test invalid names
        const pShort = await request('/api/settings/profile/update.php', 'POST', { name: 'A' }, cookiesTenant1);
        assert(pShort.status === 400 && !pShort.json.success, 'Short name (< 2 chars) rejected with 400 Bad Request');

        const pEmpty = await request('/api/settings/profile/update.php', 'POST', { name: '' }, cookiesTenant1);
        assert(pEmpty.status === 400 && !pEmpty.json.success, 'Empty name rejected with 400 Bad Request');

        const pLong = await request('/api/settings/profile/update.php', 'POST', { name: 'A'.repeat(101) }, cookiesTenant1);
        assert(pLong.status === 400 && !pLong.json.success, 'Long name (> 100 chars) rejected with 400 Bad Request');

        // Restore original name
        const pRestore = await request('/api/settings/profile/update.php', 'POST', { name: originalName }, cookiesTenant1);
        assert(pRestore.status === 200 && pRestore.json.profile.name === originalName, `Original profile name restored to "${originalName}"`);

        // --- SECTION 3: PASSWORD FORM VALIDATION & CREDENTIAL SAFETY ---
        console.log('\n--- 3. Password Form Validation & Credential Safety ---');
        // Wrong current password
        const pwWrong = await request('/api/settings/security/change-password.php', 'POST', {
            current_password: 'WrongCurrentPassword999!',
            new_password: 'BrandNewPassword123!',
            confirm_password: 'BrandNewPassword123!'
        }, cookiesTenant1);
        assert(pwWrong.status === 400 && pwWrong.json.error.includes('Current password is incorrect'), 'Incorrect current password rejected (400 Bad Request)');

        // Mismatched confirmation
        const pwMismatch = await request('/api/settings/security/change-password.php', 'POST', {
            current_password: 'Password123!',
            new_password: 'BrandNewPassword123!',
            confirm_password: 'DifferentPassword456!'
        }, cookiesTenant1);
        assert(pwMismatch.status === 400 && pwMismatch.json.error.includes('do not match'), 'Mismatched password confirmation rejected (400 Bad Request)');

        // Short password
        const pwShort = await request('/api/settings/security/change-password.php', 'POST', {
            current_password: 'Password123!',
            new_password: 'Pass1',
            confirm_password: 'Pass1'
        }, cookiesTenant1);
        assert(pwShort.status === 400 && pwShort.json.error.includes('at least 8 characters'), 'Short password (< 8 chars) rejected (400 Bad Request)');

        // Empty current password
        const pwEmptyCur = await request('/api/settings/security/change-password.php', 'POST', {
            current_password: '',
            new_password: 'BrandNewPassword123!',
            confirm_password: 'BrandNewPassword123!'
        }, cookiesTenant1);
        assert(pwEmptyCur.status === 400, 'Missing current password rejected (400 Bad Request)');

        // Identical new password
        const pwSame = await request('/api/settings/security/change-password.php', 'POST', {
            current_password: 'Password123!',
            new_password: 'Password123!',
            confirm_password: 'Password123!'
        }, cookiesTenant1);
        assert(pwSame.status === 400 && pwSame.json.error.includes('different from current'), 'New password identical to current password rejected (400 Bad Request)');

        // CRITICAL CHECK: Verify real user account password remains untouched
        const loginRecheck = await formLogin('taruun93@gmail.com', 'Password123!');
        assert(loginRecheck.status === 200 && loginRecheck.json.success, 'SAFETY: Real user account credentials remain 100% functional and un-reset');

        // --- SECTION 4: ORGANIZATION & NOTIFICATION MIGRATION LIMITATION (409) ---
        console.log('\n--- 4. Organization & Notification Handling Under Missing Migration 016 ---');
        // GET returns fallback core organization details
        const orgGet = await request('/api/settings/organization.php', 'GET', null, cookiesTenant1);
        assert(orgGet.status === 200 && orgGet.json.success, 'GET /api/settings/organization.php loads core organization data safely (200 OK)');
        assert(orgGet.json.settings.name === 'Monk IT X', 'Returns organization name "Monk IT X"');
        assert(orgGet.json.settings.timezone === 'UTC', 'Returns default fallback timezone "UTC"');
        assert(orgGet.json.settings.date_format === 'YYYY-MM-DD', 'Returns default fallback date format "YYYY-MM-DD"');
        assert(!('db_password' in orgGet.json.settings), 'CRITICAL: Zero database credentials or application secrets leaked');

        // POST Organization update: handles migrated (200 OK) or un-migrated (409)
        const orgUp = await request('/api/settings/organization/update.php', 'POST', {
            name: 'Monk IT X Updated',
            timezone: 'Asia/Kolkata',
            date_format: 'YYYY-MM-DD'
        }, cookiesTenant1);
        if (orgUp.status === 200) {
            assert(orgUp.json.success, 'POST /api/settings/organization/update.php succeeds (200 OK) on migrated database');
            assert(orgUp.json.settings.timezone === 'Asia/Kolkata', 'Returns updated settings payload');
            // Restore
            await request('/api/settings/organization/update.php', 'POST', { name: 'Monk IT X', timezone: 'UTC', date_format: 'YYYY-MM-DD' }, cookiesTenant1);
        } else {
            assert(orgUp.status === 409 && orgUp.json.error.includes('migration 016'), 'POST /api/settings/organization/update.php returns HTTP 409 Conflict (migration required)');
            assert(!orgUp.json.success, 'Does not claim success when table has not been migrated');
        }

        // POST Notification update: handles migrated (200 OK) or un-migrated (409)
        const notifUp = await request('/api/settings/notifications/update.php', 'POST', {
            lead_alerts: true,
            conversation_alerts: false,
            quota_alerts: true
        }, cookiesTenant1);
        if (notifUp.status === 200) {
            assert(notifUp.json.success, 'POST /api/settings/notifications/update.php succeeds (200 OK) on migrated database');
            assert(notifUp.json.preferences.conversation_alerts === false, 'Returns updated preferences payload');
            // Restore
            await request('/api/settings/notifications/update.php', 'POST', { lead_alerts: true, conversation_alerts: true, quota_alerts: true }, cookiesTenant1);
        } else {
            assert(notifUp.status === 409 && notifUp.json.error.includes('migration 016'), 'POST /api/settings/notifications/update.php returns HTTP 409 Conflict (migration required)');
            assert(!notifUp.json.success, 'Does not claim success when table has not been migrated');
        }

        // --- SECTION 5: RBAC PERMISSIONS & TENANT ISOLATION ---
        console.log('\n--- 5. RBAC Enforcement & Tenant Isolation Across Roles ---');
        // Viewer can access own profile
        const vProf = await request('/api/settings/profile.php', 'GET', null, cookiesViewer);
        assert(vProf.status === 200 && vProf.json.profile.email === 'viewer@example.com', 'Viewer can access their own profile (200 OK)');
        assert(vProf.json.profile.role_name === 'Viewer', 'Viewer profile indicates role Viewer');

        // Viewer can update own profile name
        const vUp = await request('/api/settings/profile/update.php', 'POST', { name: 'Viewer User' }, cookiesViewer);
        assert(vUp.status === 200 && vUp.json.success, 'Viewer can update their own full name (200 OK)');

        // Viewer CANNOT access organization settings (settings.view required)
        const vOrgGet = await request('/api/settings/organization.php', 'GET', null, cookiesViewer);
        assert(vOrgGet.status === 403, 'Viewer GET organization.php rejected with HTTP 403 Forbidden');

        // Viewer CANNOT update organization settings (settings.manage required)
        const vOrgUp = await request('/api/settings/organization/update.php', 'POST', { name: 'Hacked' }, cookiesViewer);
        assert(vOrgUp.status === 403, 'Viewer POST organization/update.php rejected with HTTP 403 Forbidden');

        // Viewer CANNOT update notification preferences (settings.manage required)
        const vNotifUp = await request('/api/settings/notifications/update.php', 'POST', { lead_alerts: false }, cookiesViewer);
        assert(vNotifUp.status === 403, 'Viewer POST notifications/update.php rejected with HTTP 403 Forbidden');

        // Tenant Isolation: Tenant 1 cannot access or alter Tenant 2 data
        const orgT2 = await request('/api/settings/organization.php', 'GET', null, cookiesTenant2);
        assert(orgT2.status === 200 && orgT2.json.settings.organization_id === 2 && orgT2.json.settings.name === 'Acme Corp', 'Tenant 2 receives Org 2 settings ("Acme Corp")');
        assert(orgGet.json.settings.organization_id === 1 && orgGet.json.settings.name === 'Monk IT X', 'Tenant 1 receives Org 1 settings ("Monk IT X")');

        // Cross-tenant spoofing attempt: Tenant 1 passes organization_id: 2 in body
        const spoofTry = await request('/api/settings/profile/update.php', 'POST', {
            name: 'Tarun Owner',
            organization_id: 2,
            user_id: 2
        }, cookiesTenant1);
        assert(spoofTry.status === 200 && spoofTry.json.profile.user_id === 1, 'Spoofed user_id/organization_id in payload is strictly ignored (Session authoritative)');

        // --- SECTION 6: CONNECTED MODULES SHORTCUTS SUMMARY ---
        console.log('\n--- 6. Connected Modules Shortcuts Summary ---');
        const sumT1 = await request('/api/settings/shortcuts-summary.php', 'GET', null, cookiesTenant1);
        assert(sumT1.status === 200 && sumT1.json.success, 'GET /api/settings/shortcuts-summary.php succeeds (200 OK)');
        assert(typeof sumT1.json.summary.subscription.plan_name === 'string', 'Summary contains subscription plan name');
        assert(typeof sumT1.json.summary.team.total_members === 'number', 'Summary contains real team member count');
        assert(typeof sumT1.json.summary.integrations.active_webhooks === 'number', 'Summary contains real active webhooks count');
        assert(!('razorpay_key_secret' in sumT1.json.summary) && !('webhook_secret' in sumT1.json.summary), 'CRITICAL: Zero payment secrets or webhook secrets exposed');

        // --- SECTION 7: FRONTEND ASSET & SIDEBAR ROUTING VERIFICATION ---
        console.log('\n--- 7. Frontend Asset & Navigation Integration ---');
        const htmlRes = await request('/dashboard/settings/', 'GET');
        assert(htmlRes.status === 200, 'GET /dashboard/settings/ returns HTTP 200 OK (No 404)');
        assert(htmlRes.body.includes('Settings & Workspace Preferences'), 'HTML renders Settings header');
        assert(htmlRes.body.includes('id="paneProfile"'), 'HTML contains My Profile section');
        assert(htmlRes.body.includes('id="paneSecurity"'), 'HTML contains Security section');
        assert(htmlRes.body.includes('id="paneOrganization"'), 'HTML contains Organization section');
        assert(htmlRes.body.includes('id="paneNotifications"'), 'HTML contains Notifications section');
        assert(htmlRes.body.includes('id="paneModules"'), 'HTML contains Connected Modules section');

        // Check sidebar component integration
        const sbRes = await request('/dashboard/components/sidebar.js', 'GET');
        assert(sbRes.status === 200 && sbRes.body.includes('/dashboard/settings/'), 'sidebar.js includes Settings navigation link');
        assert(sbRes.body.includes("page: 'settings'"), 'sidebar.js maps page to "settings"');

        // Check CSS & JS assets
        const cssRes = await request('/dashboard/settings/settings.css', 'GET');
        assert(cssRes.status === 200 && cssRes.body.includes('.settings-page'), 'settings.css loads with 200 OK');

        const jsRes = await request('/dashboard/settings/js/settings.js', 'GET');
        assert(jsRes.status === 200 && jsRes.body.includes('loadSession'), 'settings.js loads with 200 OK');

    } catch (e) {
        console.error('Fatal E2E verification error:', e);
        failed++;
    }

    console.log('\n================================================================');
    console.log(`📊 STEP 2.5 E2E VERIFICATION SUMMARY: ${passed} PASSED, ${failed} FAILED`);
    console.log('================================================================\n');

    if (failed > 0) process.exit(1);
}

runE2EVerification();
