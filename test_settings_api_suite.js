/**
 * Comprehensive Settings Module API Test Suite
 * Validates authentication, RBAC, tenant isolation, input validation,
 * error handling, and migration-safety on live HTTP endpoints.
 */
const http = require('http');

const BASE_URL = 'http://localhost:8080';

let cookiesTenant1 = '';
let cookiesTenant2 = '';
let cookiesViewer = '';

function request(urlPath, method = 'GET', data = null, cookies = '') {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const headers = {
            'Accept': 'application/json'
        };

        if (cookies) {
            headers['Cookie'] = cookies;
        }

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
                try {
                    json = JSON.parse(resBody);
                } catch (e) {}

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

async function runTests() {
    console.log('================================================================');
    console.log('🧪 SETTINGS MODULE HTTP API TEST SUITE');
    console.log('================================================================\n');

    let passed = 0;
    let failed = 0;

    function assert(condition, message) {
        if (condition) {
            console.log(`  ✔ PASS: ${message}`);
            passed++;
        } else {
            console.error(`  ✖ FAIL: ${message}`);
            failed++;
        }
    }

    try {
        // --- 1. Authentication Setup ---
        console.log('--- 1. User Authentication Setup ---');
        const loginT1 = await formLogin('taruun93@gmail.com', 'Password123!');
        assert(loginT1.status === 200 && loginT1.json && loginT1.json.success, 'Tenant 1 (Monk IT X Owner) Login');
        cookiesTenant1 = loginT1.cookies;

        const loginT2 = await formLogin('acme_admin@example.com', 'Password123!');
        assert(loginT2.status === 200 && loginT2.json && loginT2.json.success, 'Tenant 2 (Acme Corp Owner) Login');
        cookiesTenant2 = loginT2.cookies;

        const loginViewer = await formLogin('viewer@example.com', 'Password123!');
        assert(loginViewer.status === 200 && loginViewer.json && loginViewer.json.success, 'Tenant 1 (Viewer) Login');
        cookiesViewer = loginViewer.cookies;

        // --- 2. Unauthenticated Access Protection (401) ---
        console.log('\n--- 2. Unauthenticated API Protection (HTTP 401) ---');
        const r1 = await request('/api/settings/profile.php', 'GET');
        assert(r1.status === 401 && !r1.json.success, 'GET /api/settings/profile.php rejected for guest (401)');

        const r2 = await request('/api/settings/profile/update.php', 'POST', { name: 'Test' });
        assert(r2.status === 401 && !r2.json.success, 'POST /api/settings/profile/update.php rejected for guest (401)');

        const r3 = await request('/api/settings/security/change-password.php', 'POST', { current_password: 'x' });
        assert(r3.status === 401 && !r3.json.success, 'POST /api/settings/security/change-password.php rejected for guest (401)');

        const r4 = await request('/api/settings/organization.php', 'GET');
        assert(r4.status === 401 && !r4.json.success, 'GET /api/settings/organization.php rejected for guest (401)');

        const r5 = await request('/api/settings/organization/update.php', 'POST', { name: 'Test' });
        assert(r5.status === 401 && !r5.json.success, 'POST /api/settings/organization/update.php rejected for guest (401)');

        const r6 = await request('/api/settings/notifications/update.php', 'POST', { lead_alerts: true });
        assert(r6.status === 401 && !r6.json.success, 'POST /api/settings/notifications/update.php rejected for guest (401)');

        const r7 = await request('/api/settings/shortcuts-summary.php', 'GET');
        assert(r7.status === 401 && !r7.json.success, 'GET /api/settings/shortcuts-summary.php rejected for guest (401)');

        // --- 3. Method Not Allowed Protection (405) ---
        console.log('\n--- 3. HTTP Method Enforcement (HTTP 405) ---');
        const m1 = await request('/api/settings/profile.php', 'POST', {}, cookiesTenant1);
        assert(m1.status === 405, 'POST /api/settings/profile.php rejected with 405 Method Not Allowed');

        const m2 = await request('/api/settings/profile/update.php', 'GET', null, cookiesTenant1);
        assert(m2.status === 405, 'GET /api/settings/profile/update.php rejected with 405 Method Not Allowed');

        const m3 = await request('/api/settings/security/change-password.php', 'GET', null, cookiesTenant1);
        assert(m3.status === 405, 'GET /api/settings/security/change-password.php rejected with 405 Method Not Allowed');

        const m4 = await request('/api/settings/organization.php', 'POST', {}, cookiesTenant1);
        assert(m4.status === 405, 'POST /api/settings/organization.php rejected with 405 Method Not Allowed');

        const m5 = await request('/api/settings/organization/update.php', 'GET', null, cookiesTenant1);
        assert(m5.status === 405, 'GET /api/settings/organization/update.php rejected with 405 Method Not Allowed');

        const m6 = await request('/api/settings/notifications/update.php', 'GET', null, cookiesTenant1);
        assert(m6.status === 405, 'GET /api/settings/notifications/update.php rejected with 405 Method Not Allowed');

        const m7 = await request('/api/settings/shortcuts-summary.php', 'POST', {}, cookiesTenant1);
        assert(m7.status === 405, 'POST /api/settings/shortcuts-summary.php rejected with 405 Method Not Allowed');

        // --- 4. Role-Based Access Control (RBAC) Enforcement ---
        console.log('\n--- 4. Role-Based Access Control (RBAC) Permissions ---');
        // Viewer can read own profile & shortcuts summary
        const vProf = await request('/api/settings/profile.php', 'GET', null, cookiesViewer);
        assert(vProf.status === 200 && vProf.json.success, 'Viewer can read own personal profile (200 OK)');
        assert(vProf.json.profile.role_name === 'Viewer', 'Viewer profile indicates role Viewer');

        const vSum = await request('/api/settings/shortcuts-summary.php', 'GET', null, cookiesViewer);
        assert(vSum.status === 200 && vSum.json.success, 'Viewer can view shortcuts summary (200 OK)');

        // Viewer CANNOT access organization or notification management (needs settings.view / settings.manage)
        const vOrg = await request('/api/settings/organization.php', 'GET', null, cookiesViewer);
        assert(vOrg.status === 403, 'Viewer CANNOT view organization settings (403 Permission Denied)');

        const vOrgUp = await request('/api/settings/organization/update.php', 'POST', { name: 'Hacked' }, cookiesViewer);
        assert(vOrgUp.status === 403, 'Viewer CANNOT update organization settings (403 Permission Denied)');

        const vNotifUp = await request('/api/settings/notifications/update.php', 'POST', { lead_alerts: false }, cookiesViewer);
        assert(vNotifUp.status === 403, 'Viewer CANNOT update notification preferences (403 Permission Denied)');

        // --- 5. Profile Operations & Secret Protection ---
        console.log('\n--- 5. Profile Operations & Secret Protection ---');
        const p1 = await request('/api/settings/profile.php', 'GET', null, cookiesTenant1);
        assert(p1.status === 200 && p1.json.success, 'Owner GET /api/settings/profile.php succeeds (200 OK)');
        assert(p1.json.profile.email === 'taruun93@gmail.com', 'Profile matches authenticated user');
        assert(p1.json.profile.role_name === 'Owner', 'Profile role is Owner');
        assert(!('password_hash' in p1.json.profile) && !('password' in p1.json.profile), 'CRITICAL: Profile never exposes password_hash or passwords');

        // Update profile with short name
        const pShort = await request('/api/settings/profile/update.php', 'POST', { name: 'X' }, cookiesTenant1);
        assert(pShort.status === 400 && !pShort.json.success, 'Profile update with name < 2 chars rejected (400)');

        // Update profile with valid name
        const pValid = await request('/api/settings/profile/update.php', 'POST', { name: 'Tarun Owner' }, cookiesTenant1);
        assert(pValid.status === 200 && pValid.json.success, 'Valid profile update succeeds (200 OK)');
        assert(pValid.json.profile.name === 'Tarun Owner', 'Profile name correctly updated and returned');

        // --- 6. Password Security Validation ---
        console.log('\n--- 6. Password Security Validation ---');
        const pwWrong = await request('/api/settings/security/change-password.php', 'POST', {
            current_password: 'WrongPassword999!',
            new_password: 'NewValidPassword123!',
            confirm_password: 'NewValidPassword123!'
        }, cookiesTenant1);
        assert(pwWrong.status === 400 && pwWrong.json.error.includes('Current password is incorrect'), 'Wrong current password rejected (400)');

        const pwMismatch = await request('/api/settings/security/change-password.php', 'POST', {
            current_password: 'Password123!',
            new_password: 'NewValidPassword123!',
            confirm_password: 'DifferentPassword123!'
        }, cookiesTenant1);
        assert(pwMismatch.status === 400 && pwMismatch.json.error.includes('do not match'), 'Mismatched password confirmation rejected (400)');

        const pwShort = await request('/api/settings/security/change-password.php', 'POST', {
            current_password: 'Password123!',
            new_password: 'Short1!',
            confirm_password: 'Short1!'
        }, cookiesTenant1);
        assert(pwShort.status === 400 && pwShort.json.error.includes('at least 8 characters'), 'Short password (< 8 chars) rejected (400)');

        const pwSame = await request('/api/settings/security/change-password.php', 'POST', {
            current_password: 'Password123!',
            new_password: 'Password123!',
            confirm_password: 'Password123!'
        }, cookiesTenant1);
        assert(pwSame.status === 400 && pwSame.json.error.includes('different from current'), 'New password identical to current rejected (400)');

        // --- 7. Organization Settings & Tenant Isolation ---
        console.log('\n--- 7. Organization Settings & Tenant Isolation ---');
        const orgT1 = await request('/api/settings/organization.php', 'GET', null, cookiesTenant1);
        assert(orgT1.status === 200 && orgT1.json.success, 'Tenant 1 Owner GET /api/settings/organization.php succeeds (200 OK)');
        assert(orgT1.json.settings.organization_id === 1 && orgT1.json.settings.name === 'Monk IT X', 'Tenant 1 receives Org 1 settings');
        assert(orgT1.json.settings.timezone === 'UTC', 'Fallback timezone is UTC when table not migrated');
        assert(!('db_password' in orgT1.json.settings), 'CRITICAL: Organization settings never leak database secrets');

        const orgT2 = await request('/api/settings/organization.php', 'GET', null, cookiesTenant2);
        assert(orgT2.status === 200 && orgT2.json.success, 'Tenant 2 Owner GET /api/settings/organization.php succeeds (200 OK)');
        assert(orgT2.json.settings.organization_id === 2 && orgT2.json.settings.name === 'Acme Corp', 'Tenant 2 receives Org 2 settings (Tenant Isolation)');

        // --- 8. Organization & Notification Settings Write Handling ---
        console.log('\n--- 8. Organization & Notification Settings Write Handling ---');
        const orgUpT1 = await request('/api/settings/organization/update.php', 'POST', {
            name: 'Monk IT X Updated',
            timezone: 'Asia/Kolkata',
            date_format: 'YYYY-MM-DD'
        }, cookiesTenant1);
        if (orgUpT1.status === 200) {
            assert(orgUpT1.json.success, 'Organization update succeeds (200 OK) on migrated database');
            // Restore
            await request('/api/settings/organization/update.php', 'POST', { name: 'Monk IT X', timezone: 'UTC', date_format: 'YYYY-MM-DD' }, cookiesTenant1);
        } else {
            assert(orgUpT1.status === 409 && orgUpT1.json.error.includes('migration 016'), 'Organization update returns 409 Conflict indicating migration 016 is required');
        }

        const notifUpT1 = await request('/api/settings/notifications/update.php', 'POST', {
            lead_alerts: true,
            conversation_alerts: false
        }, cookiesTenant1);
        if (notifUpT1.status === 200) {
            assert(notifUpT1.json.success, 'Notification update succeeds (200 OK) on migrated database');
            // Restore
            await request('/api/settings/notifications/update.php', 'POST', { lead_alerts: true, conversation_alerts: true, quota_alerts: true }, cookiesTenant1);
        } else {
            assert(notifUpT1.status === 409 && notifUpT1.json.error.includes('migration 016'), 'Notification update returns 409 Conflict indicating migration 016 is required');
        }

        // Invalid input still rejected with 400 even before migration check
        const orgInvalidT1 = await request('/api/settings/organization/update.php', 'POST', {
            name: 'M', // Too short
            timezone: 'Invalid/Zone'
        }, cookiesTenant1);
        assert(orgInvalidT1.status === 400 && orgInvalidT1.json.error.includes('Organization name must be between 2 and 255'), 'Validation error (400) occurs before migration check');

        // --- 9. Shortcuts Summary API ---
        console.log('\n--- 9. Shortcuts Summary API ---');
        const sumT1 = await request('/api/settings/shortcuts-summary.php', 'GET', null, cookiesTenant1);
        assert(sumT1.status === 200 && sumT1.json.success, 'GET /api/settings/shortcuts-summary.php succeeds (200 OK)');
        assert(typeof sumT1.json.summary.subscription.plan_name === 'string', 'Summary contains plan_name');
        assert(typeof sumT1.json.summary.team.total_members === 'number', 'Summary contains total_members count');
        assert(typeof sumT1.json.summary.integrations.active_webhooks === 'number', 'Summary contains active_webhooks count');

        // --- 10. Regression Checks on Existing Modules ---
        console.log('\n--- 10. Regression Checks on Existing Modules ---');
        const rTeam = await request('/api/team/overview.php', 'GET', null, cookiesTenant1);
        assert(rTeam.status === 200 && rTeam.json.success, 'Existing Team Overview API remains operational (200 OK)');

        const rBill = await request('/api/billing/overview.php', 'GET', null, cookiesTenant1);
        assert(rBill.status === 200 && rBill.json.success, 'Existing Billing Overview API remains operational (200 OK)');

        const rAgents = await request('/api/agents/', 'GET', null, cookiesTenant1);
        assert(rAgents.status === 200, 'Existing AI Agents API remains operational (200 OK)');

    } catch (e) {
        console.error('Test execution error:', e);
        failed++;
    }

    console.log('\n================================================================');
    console.log(`📊 SETTINGS API TEST SUMMARY: ${passed} PASSED, ${failed} FAILED`);
    console.log('================================================================\n');

    if (failed > 0) {
        process.exit(1);
    }
}

runTests();
