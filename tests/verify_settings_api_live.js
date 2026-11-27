/**
 * STEP 2.6C — PHASE 4: API AND APPLICATION VERIFICATION
 * Tests live endpoints against active migrated database with real authentication cookies.
 */

const http = require('http');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';

let cookiesTenant1 = '';
let csrfTenant1 = '';
let cookiesTenant2 = '';
let cookiesViewer = '';
let csrfViewer = '';

function runMysql(sql) {
    const clean = sql.replace(/\s+/g, ' ').trim().replace(/"/g, '\\"');
    return execSync(`docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${clean}"`, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

function request(urlPath, method = 'GET', data = null, cookies = '', csrfToken = '') {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const headers = { 'Accept': 'application/json' };
        if (cookies) headers['Cookie'] = cookies;
        if (csrfToken) headers['X-CSRF-Token'] = csrfToken;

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

async function run() {
    console.log('================================================================');
    console.log('🌐 STEP 2.6C — PHASE 4: LIVE API & APPLICATION VERIFICATION');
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

    const ts = Date.now();
    const pass = 'StrongSettings#2026!';
    const pwHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${pass}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();
    const t1OwnerEmail = `vset_t1_owner_${ts}@example.com`;
    const t1ViewerEmail = `vset_t1_viewer_${ts}@example.com`;
    const t2OwnerEmail = `vset_t2_owner_${ts}@example.com`;
    let org1Id = 0, org2Id = 0, u1Id = 0, uvId = 0, u2Id = 0;

    runMysql('DELETE FROM rate_limits;');

    try {
        // Seed isolated Tenant 1 & Tenant 2 fixtures
        org1Id = parseInt(runMysql(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('Monk IT X', 'vset-org1-${ts}', 'active', NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        org2Id = parseInt(runMysql(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('Acme Corp', 'vset-org2-${ts}', 'active', NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        runMysql(`INSERT INTO organization_settings (organization_id, timezone, date_format, notification_preferences, created_at, updated_at) VALUES (${org1Id}, 'UTC', 'YYYY-MM-DD', '{"lead_alerts":true,"conversation_alerts":true,"quota_alerts":true}', NOW(), NOW()), (${org2Id}, 'UTC', 'YYYY-MM-DD', '{"lead_alerts":true,"conversation_alerts":true,"quota_alerts":true}', NOW(), NOW());`);
        u1Id = parseInt(runMysql(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('T1 Owner', '${t1OwnerEmail}', '${pwHash}', 'active', NOW(), NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        uvId = parseInt(runMysql(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('T1 Viewer', '${t1ViewerEmail}', '${pwHash}', 'active', NOW(), NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        u2Id = parseInt(runMysql(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('T2 Owner', '${t2OwnerEmail}', '${pwHash}', 'active', NOW(), NOW(), NOW()); SELECT LAST_INSERT_ID();`), 10);
        runMysql(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${org1Id}, ${u1Id}, 1, NOW(), NOW()), (${org1Id}, ${uvId}, 4, NOW(), NOW()), (${org2Id}, ${u2Id}, 1, NOW(), NOW());`);
        runMysql(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, created_at, updated_at) VALUES (${org1Id}, 2, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR), NOW(), NOW()), (${org2Id}, 2, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR), NOW(), NOW());`);

        // Authenticate
        console.log('--- 1. Authenticating Test Sessions ---');
        const loginT1 = await formLogin(t1OwnerEmail, pass);
        assert(loginT1.status === 200 && loginT1.json.success, 'Tenant 1 Owner authenticated');
        cookiesTenant1 = loginT1.cookies;
        csrfTenant1 = loginT1.json.csrf_token || '';

        const loginT2 = await formLogin(t2OwnerEmail, pass);
        assert(loginT2.status === 200 && loginT2.json.success, 'Tenant 2 Owner authenticated');
        cookiesTenant2 = loginT2.cookies;

        const loginViewer = await formLogin(t1ViewerEmail, pass);
        assert(loginViewer.status === 200 && loginViewer.json.success, 'Tenant 1 Viewer authenticated');
        cookiesViewer = loginViewer.cookies;
        csrfViewer = loginViewer.json.csrf_token || '';

        // 1. GET /api/settings/organization.php
        console.log('\n--- 2. GET Organization Settings from Migrated DB ---');
        const orgGetT1 = await request('/api/settings/organization.php', 'GET', null, cookiesTenant1);
        assert(orgGetT1.status === 200 && orgGetT1.json.success, 'GET /api/settings/organization.php returns 200 OK');
        assert(orgGetT1.json.settings.organization_id === org1Id, 'Returns Tenant 1 settings');
        assert(orgGetT1.json.settings.name === 'Monk IT X', 'Returns organization name "Monk IT X"');
        assert(orgGetT1.json.settings.timezone === 'UTC', 'Returns seeded timezone "UTC"');
        assert(orgGetT1.json.settings.date_format === 'YYYY-MM-DD', 'Returns seeded date format "YYYY-MM-DD"');
        assert(orgGetT1.json.settings.notification_preferences.lead_alerts === true, 'Returns notification preferences with lead_alerts: true');

        // Capture initial values for restoration
        const initialOrg = {
            name: orgGetT1.json.settings.name,
            support_email: orgGetT1.json.settings.support_email,
            website: orgGetT1.json.settings.website,
            timezone: orgGetT1.json.settings.timezone,
            date_format: orgGetT1.json.settings.date_format
        };
        const initialNotif = {
            lead_alerts: orgGetT1.json.settings.notification_preferences.lead_alerts,
            conversation_alerts: orgGetT1.json.settings.notification_preferences.conversation_alerts,
            quota_alerts: orgGetT1.json.settings.notification_preferences.quota_alerts
        };

        // 2. POST /api/settings/organization/update.php (with CSRF token)
        console.log('\n--- 3. POST Organization Update & Persistence ---');
        const updatePayload = {
            name: 'Monk IT X Live',
            support_email: 'support@monkitx.com',
            website: 'https://monkitx.com',
            timezone: 'Asia/Kolkata',
            date_format: 'DD/MM/YYYY'
        };

        const updateRes = await request('/api/settings/organization/update.php', 'POST', updatePayload, cookiesTenant1, csrfTenant1);
        assert(updateRes.status === 200 && updateRes.json.success, 'POST organization/update.php succeeds (200 OK, no 409!)');
        assert(updateRes.json.settings.support_email === 'support@monkitx.com', 'Response reflects updated support_email');
        assert(updateRes.json.settings.timezone === 'Asia/Kolkata', 'Response reflects updated timezone');
        assert(updateRes.json.settings.date_format === 'DD/MM/YYYY', 'Response reflects updated date_format');

        // Confirm persistence via fresh GET request
        const freshGet = await request('/api/settings/organization.php', 'GET', null, cookiesTenant1);
        assert(freshGet.status === 200 && freshGet.json.settings.support_email === 'support@monkitx.com', 'Fresh GET confirms support_email is persisted');
        assert(freshGet.json.settings.timezone === 'Asia/Kolkata', 'Fresh GET confirms timezone is persisted');
        assert(freshGet.json.settings.date_format === 'DD/MM/YYYY', 'Fresh GET confirms date_format is persisted');

        // 3. POST /api/settings/notifications/update.php
        console.log('\n--- 4. POST Notifications Update & Persistence ---');
        const notifPayload = {
            lead_alerts: false,
            conversation_alerts: true,
            quota_alerts: false
        };

        const notifRes = await request('/api/settings/notifications/update.php', 'POST', notifPayload, cookiesTenant1, csrfTenant1);
        assert(notifRes.status === 200 && notifRes.json.success, 'POST notifications/update.php succeeds (200 OK)');
        assert(notifRes.json.preferences.lead_alerts === false, 'lead_alerts updated to false');
        assert(notifRes.json.preferences.quota_alerts === false, 'quota_alerts updated to false');
        assert(notifRes.json.preferences.conversation_alerts === true, 'conversation_alerts preserved as true');

        // Confirm notification persistence via fresh GET request
        const freshNotifGet = await request('/api/settings/organization.php', 'GET', null, cookiesTenant1);
        assert(freshNotifGet.json.settings.notification_preferences.lead_alerts === false, 'Fresh GET confirms lead_alerts is false');
        assert(freshNotifGet.json.settings.notification_preferences.quota_alerts === false, 'Fresh GET confirms quota_alerts is false');

        // 4. Input validation rejections (400 Bad Request)
        console.log('\n--- 5. Input Validation Rejections ---');
        const invalidEmailRes = await request('/api/settings/organization/update.php', 'POST', {
            name: 'Monk IT X',
            support_email: 'not-an-email'
        }, cookiesTenant1, csrfTenant1);
        assert(invalidEmailRes.status === 400 && invalidEmailRes.json.error.includes('support email'), 'Invalid support_email rejected with 400');

        const invalidUrlRes = await request('/api/settings/organization/update.php', 'POST', {
            name: 'Monk IT X',
            website: 'invalid-url'
        }, cookiesTenant1, csrfTenant1);
        assert(invalidUrlRes.status === 400 && invalidUrlRes.json.error.includes('website URL'), 'Invalid website URL rejected with 400');

        const invalidTzRes = await request('/api/settings/organization/update.php', 'POST', {
            name: 'Monk IT X',
            timezone: 'Mars/Phobos'
        }, cookiesTenant1, csrfTenant1);
        assert(invalidTzRes.status === 400 && invalidTzRes.json.error.includes('timezone'), 'Invalid timezone rejected with 400');

        const invalidDateRes = await request('/api/settings/organization/update.php', 'POST', {
            name: 'Monk IT X',
            date_format: 'UNSUPPORTED-FORMAT'
        }, cookiesTenant1, csrfTenant1);
        assert(invalidDateRes.status === 400 && invalidDateRes.json.error.includes('date format'), 'Unsupported date format rejected with 400');

        // 5. RBAC Enforcement (Viewer cannot modify)
        console.log('\n--- 6. RBAC Enforcement on Migrated Tables ---');
        const viewerOrgGet = await request('/api/settings/organization.php', 'GET', null, cookiesViewer);
        assert(viewerOrgGet.status === 403, 'Viewer GET /api/settings/organization.php rejected (403 Forbidden)');

        const viewerOrgUp = await request('/api/settings/organization/update.php', 'POST', { name: 'Viewer Hack' }, cookiesViewer, csrfViewer);
        assert(viewerOrgUp.status === 403, 'Viewer POST /api/settings/organization/update.php rejected (403 Forbidden)');

        const viewerNotifUp = await request('/api/settings/notifications/update.php', 'POST', { lead_alerts: false }, cookiesViewer, csrfViewer);
        assert(viewerNotifUp.status === 403, 'Viewer POST /api/settings/notifications/update.php rejected (403 Forbidden)');

        // 6. Cross-Tenant Isolation
        console.log('\n--- 7. Cross-Tenant Isolation ---');
        const t2OrgGet = await request('/api/settings/organization.php', 'GET', null, cookiesTenant2);
        assert(t2OrgGet.status === 200 && t2OrgGet.json.settings.organization_id === org2Id, 'Tenant 2 receives Org 2 settings');
        assert(t2OrgGet.json.settings.name === 'Acme Corp', 'Tenant 2 name is Acme Corp');
        assert(t2OrgGet.json.settings.timezone === 'UTC', 'Tenant 2 timezone remains UTC (Unchanged by Tenant 1 updates)');

        // Cross-tenant write attempt: Tenant 1 passes Tenant 2 organization_id
        const crossTenantAttempt = await request('/api/settings/organization/update.php', 'POST', {
            organization_id: org2Id,
            name: 'Attempted Hijack'
        }, cookiesTenant1, csrfTenant1);
        assert(crossTenantAttempt.status === 200 && crossTenantAttempt.json.settings.organization_id === org1Id, 'Spoofed organization_id ignored; applies solely to session tenant 1');

        // 7. Restoration of Initial Values
        console.log('\n--- 8. Safe Restoration of Original Settings ---');
        const restoreOrgRes = await request('/api/settings/organization/update.php', 'POST', initialOrg, cookiesTenant1, csrfTenant1);
        assert(restoreOrgRes.status === 200 && restoreOrgRes.json.settings.name === initialOrg.name, 'Restored original organization settings');

        const restoreNotifRes = await request('/api/settings/notifications/update.php', 'POST', initialNotif, cookiesTenant1, csrfTenant1);
        assert(restoreNotifRes.status === 200 && restoreNotifRes.json.preferences.lead_alerts === initialNotif.lead_alerts, 'Restored original notification preferences');

        // Final verification of restoration
        const finalCheck = await request('/api/settings/organization.php', 'GET', null, cookiesTenant1);
        assert(finalCheck.json.settings.name === 'Monk IT X', 'Final verification: name restored to "Monk IT X"');
        assert(finalCheck.json.settings.timezone === 'UTC', 'Final verification: timezone restored to "UTC"');
        assert(finalCheck.json.settings.date_format === 'YYYY-MM-DD', 'Final verification: date_format restored to "YYYY-MM-DD"');
        assert(finalCheck.json.settings.support_email === null, 'Final verification: support_email restored to null');
        assert(finalCheck.json.settings.notification_preferences.lead_alerts === true, 'Final verification: notification alerts restored to true');

    } catch (e) {
        console.error('Fatal API test error:', e);
        failed++;
    } finally {
        try {
            runMysql('DELETE FROM rate_limits;');
            if (org1Id || org2Id) {
                runMysql(`DELETE FROM organization_settings WHERE organization_id IN (${org1Id}, ${org2Id}); DELETE FROM organization_subscriptions WHERE organization_id IN (${org1Id}, ${org2Id}); DELETE FROM organization_members WHERE organization_id IN (${org1Id}, ${org2Id}); DELETE FROM organizations WHERE id IN (${org1Id}, ${org2Id});`);
            }
            if (u1Id || uvId || u2Id) {
                runMysql(`DELETE FROM users WHERE id IN (${u1Id}, ${uvId}, ${u2Id});`);
            }
        } catch (_) {}
    }

    console.log('\n================================================================');
    console.log(`📊 PHASE 4 VERIFICATION SUMMARY: ${passed} PASSED, ${failed} FAILED`);
    console.log('================================================================\n');

    if (failed > 0) process.exit(1);
}

run();
