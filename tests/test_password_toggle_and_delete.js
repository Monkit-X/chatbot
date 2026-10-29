const http = require('http');
const fs = require('fs');
const path = require('path');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';
let adminCookie = '';

function request(options, body = null) {
    return new Promise((resolve, reject) => {
        const req = http.request(options, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(data); } catch (_) {}
                resolve({
                    statusCode: res.statusCode,
                    headers: res.headers,
                    data,
                    json
                });
            });
        });
        req.on('error', reject);
        if (body) {
            req.write(typeof body === 'string' ? body : JSON.stringify(body));
        }
        req.end();
    });
}

function queryDb(sql) {
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -s -N -e "${sql}"`;
    try {
        const out = execSync(cmd, { encoding: 'utf8' }).trim();
        return out;
    } catch (err) {
        return null;
    }
}

async function runTests() {
    console.log('================================================================');
    console.log('TEST SUITE: PASSWORD EYE TOGGLE & ACTUAL DELETE FUNCTIONALITY');
    console.log('================================================================\n');

    let passed = 0;
    let failed = 0;

    function assert(cond, msg) {
        if (cond) {
            console.log(`[PASS] ${msg}`);
            passed++;
        } else {
            console.error(`[FAIL] ${msg}`);
            failed++;
        }
    }

    try {
        // -------------------------------------------------------------
        // PART 1: PASSWORD VISIBILITY TOGGLE TESTS
        // -------------------------------------------------------------
        console.log('--- 1. Customer Login Password Eye Toggle ---');
        const custHtml = fs.readFileSync(path.join(__dirname, '../public/login/index.html'), 'utf8');
        assert(custHtml.includes('id="togglePasswordBtn"'), 'Customer login HTML includes togglePasswordBtn');
        assert(custHtml.includes('type="button"'), 'Customer toggle button has type="button" to prevent form submission');
        assert(custHtml.includes('class="eye-icon"') && custHtml.includes('class="eye-off-icon"'), 'Customer toggle button has eye and eye-off SVG icons');

        const custCss = fs.readFileSync(path.join(__dirname, '../public/login/css/login.css'), 'utf8');
        assert(custCss.includes('.password-input-wrap') && custCss.includes('.password-toggle-btn'), 'Customer login.css defines .password-input-wrap and .password-toggle-btn');

        const custJs = fs.readFileSync(path.join(__dirname, '../public/login/js/login.js'), 'utf8');
        assert(custJs.includes('togglePasswordBtn.addEventListener') && custJs.includes('passwordInput.type = isPassword ? \'text\' : \'password\''), 'Customer login.js handles password visibility toggle');

        const liveCustLogin = await request({ hostname: 'localhost', port: 8080, path: '/login/', method: 'GET' });
        assert(liveCustLogin.statusCode === 200 && liveCustLogin.data.includes('togglePasswordBtn'), 'Live GET /login/ serves password eye toggle markup');

        console.log('\n--- 2. Super Admin Login Password Eye Toggle ---');
        const adminHtml = fs.readFileSync(path.join(__dirname, '../public/admin/login/index.html'), 'utf8');
        assert(adminHtml.includes('id="toggleAdminPasswordBtn"'), 'Super Admin login HTML includes toggleAdminPasswordBtn');
        assert(adminHtml.includes('type="button"'), 'Admin toggle button has type="button" to prevent form submission');
        assert(adminHtml.includes('class="eye-icon"') && adminHtml.includes('class="eye-off-icon"'), 'Admin toggle button has eye and eye-off SVG icons');

        const adminCss = fs.readFileSync(path.join(__dirname, '../public/admin/components/admin-common.css'), 'utf8');
        assert(adminCss.includes('.password-input-wrap') && adminCss.includes('.password-toggle-btn'), 'admin-common.css defines .password-input-wrap and .password-toggle-btn');

        const adminJs = fs.readFileSync(path.join(__dirname, '../public/admin/login/js/login.js'), 'utf8');
        assert(adminJs.includes('togglePasswordBtn.addEventListener') && adminJs.includes('passwordInput.type = isPassword ? \'text\' : \'password\''), 'Admin login.js handles password visibility toggle');

        const liveAdminLogin = await request({ hostname: 'localhost', port: 8080, path: '/admin/login/', method: 'GET' });
        assert(liveAdminLogin.statusCode === 200 && liveAdminLogin.data.includes('toggleAdminPasswordBtn'), 'Live GET /admin/login/ serves password eye toggle markup');

        // -------------------------------------------------------------
        // PART 2: AUTHENTICATE SUPER ADMIN
        // -------------------------------------------------------------
        console.log('\n--- 3. Authenticate Super Admin Session ---');
        const loginRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/auth/login.php',
            method: 'POST',
            headers: { 'Content-Type': 'application/json' }
        }, {
            email: 'taruun93@gmail.com',
            password: 'Password123!'
        });

        assert(loginRes.statusCode === 200 && loginRes.json?.success === true, 'Super Admin login successful');
        const rawCookies = loginRes.headers['set-cookie'];
        if (rawCookies && rawCookies.length > 0) {
            adminCookie = rawCookies.map(c => c.split(';')[0]).join('; ');
        }
        assert(adminCookie.length > 0, 'Admin session cookie captured');

        // -------------------------------------------------------------
        // PART 3: TENANT SUSPEND vs ACTUAL PERMANENT DELETE
        // -------------------------------------------------------------
        console.log('\n--- 4. Tenant Suspend vs Actual Permanent Delete ---');

        // A. Verify Root Platform Tenant Protected
        const protTenantRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'delete_tenant',
            organization_id: 1
        });
        assert(protTenantRes.statusCode === 403, `Root organization (ID 1) deletion protected (HTTP 403: ${protTenantRes.json?.error})`);

        // B. Create isolated test tenant
        const testSlug = `isolated-tenant-${Date.now()}`;
        const createTenantRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'create_tenant',
            name: 'Isolated Deletion Test Tenant',
            slug: testSlug,
            plan_id: 1,
            admin_name: 'Test Tenant Admin',
            admin_email: `${testSlug}@example.test`,
            admin_password: 'Password123!'
        });

        assert(createTenantRes.statusCode === 200 && createTenantRes.json?.success === true, `Isolated test tenant created: ID ${createTenantRes.json?.organization_id}`);
        const testOrgId = createTenantRes.json?.organization_id;

        // Verify in DB
        let dbOrg = queryDb(`SELECT id, status FROM organizations WHERE id = ${testOrgId}`);
        assert(dbOrg && dbOrg.includes('active'), 'Tenant initially has status active in database');

        // C. Test SUSPEND -> Does NOT delete the record
        const suspendTenantRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'update_status',
            organization_id: testOrgId,
            status: 'suspended'
        });
        assert(suspendTenantRes.json?.success === true, 'Tenant suspend action returned success');
        dbOrg = queryDb(`SELECT id, status FROM organizations WHERE id = ${testOrgId}`);
        assert(dbOrg && dbOrg.includes('suspended'), 'Tenant status in DB is now suspended (RECORD STILL EXISTS, NOT DELETED)');

        // D. Test ACTUAL PERMANENT DELETE
        const deleteTenantRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'delete_tenant',
            organization_id: testOrgId
        });
        assert(deleteTenantRes.statusCode === 200 && deleteTenantRes.json?.success === true, `Delete action returned success: ${deleteTenantRes.json?.message}`);

        // Verify record is permanently removed from DB
        const countOrg = queryDb(`SELECT COUNT(*) FROM organizations WHERE id = ${testOrgId}`);
        assert(countOrg === '0', 'Tenant record is PERMANENTLY REMOVED from organizations table in DB (Count = 0)');

        // -------------------------------------------------------------
        // PART 4: USER DEACTIVATE vs ACTUAL PERMANENT DELETE
        // -------------------------------------------------------------
        console.log('\n--- 5. User Deactivate vs Actual Permanent Delete ---');

        // A. Verify Protected Admin User Protected
        const protUserRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/users/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'delete',
            user_id: 1
        });
        assert(protUserRes.statusCode === 403, `Primary admin user (ID 1) deletion protected (HTTP 403: ${protUserRes.json?.error})`);

        // B. Create isolated test user
        const testUserEmail = `isolated.user.${Date.now()}@example.test`;
        const createUserRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/users/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'create',
            name: 'Isolated Deletion Test User',
            email: testUserEmail,
            organization_id: 2, // Acme Corp
            role_id: 4, // Agent
            password: 'Password123!'
        });

        assert(createUserRes.statusCode === 200 && createUserRes.json?.success === true, `Isolated test user created: ID ${createUserRes.json?.user_id}`);
        const testUserId = createUserRes.json?.user_id;

        // Verify in DB
        let dbUser = queryDb(`SELECT id, status FROM users WHERE id = ${testUserId}`);
        assert(dbUser && dbUser.includes('active'), 'User initially has status active in database');

        // C. Test DEACTIVATE -> Does NOT delete the record
        const deactUserRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/users/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'update_status',
            user_id: testUserId,
            status: 'inactive'
        });
        assert(deactUserRes.json?.success === true, 'User deactivate action returned success');
        dbUser = queryDb(`SELECT id, status FROM users WHERE id = ${testUserId}`);
        assert(dbUser && dbUser.includes('inactive'), 'User status in DB is now inactive (RECORD STILL EXISTS, NOT DELETED)');

        // D. Test ACTUAL PERMANENT DELETE
        const deleteUserRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/users/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'delete',
            user_id: testUserId
        });
        assert(deleteUserRes.statusCode === 200 && deleteUserRes.json?.success === true, `Delete user action returned success: ${deleteUserRes.json?.message}`);

        // Verify record is permanently removed from DB
        const countUser = queryDb(`SELECT COUNT(*) FROM users WHERE id = ${testUserId}`);
        assert(countUser === '0', 'User record is PERMANENTLY REMOVED from users table in DB (Count = 0)');

        // -------------------------------------------------------------
        // PART 5: AI AGENT PAUSE vs ACTUAL PERMANENT DELETE
        // -------------------------------------------------------------
        console.log('\n--- 6. AI Agent Pause vs Actual Permanent Delete ---');

        // A. Verify Protected Root Bot Protected
        const protBotRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/agents/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'delete_agent',
            bot_id: 1
        });
        assert(protBotRes.statusCode === 403, `Root platform bot (ID 1) deletion protected (HTTP 403: ${protBotRes.json?.error})`);

        // B. Create isolated test bot
        const createBotRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/agents/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'create_agent',
            organization_id: 2, // Acme Corp
            name: `Isolated Bot For Deletion ${Date.now()}`,
            model: 'qwen3:1.7b',
            system_prompt: 'Test prompt',
            welcome_message: 'Test welcome'
        });

        assert(createBotRes.statusCode === 200 && createBotRes.json?.success === true, `Isolated test agent created: ID ${createBotRes.json?.bot_id}`);
        const testBotId = createBotRes.json?.bot_id;

        // Verify in DB
        let dbBot = queryDb(`SELECT id, status FROM bots WHERE id = ${testBotId}`);
        assert(dbBot && dbBot.includes('active'), 'Agent initially has status active in database');

        // C. Test PAUSE -> Does NOT delete the record
        const pauseBotRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/agents/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'toggle_status',
            bot_id: testBotId,
            status: 'paused'
        });
        assert(pauseBotRes.json?.success === true, 'Agent pause action returned success');
        dbBot = queryDb(`SELECT id, status FROM bots WHERE id = ${testBotId}`);
        assert(dbBot && dbBot.includes('paused'), 'Agent status in DB is now paused (RECORD STILL EXISTS, NOT DELETED)');

        // D. Test ACTUAL PERMANENT DELETE
        const deleteBotRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/agents/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'delete_agent',
            bot_id: testBotId
        });
        assert(deleteBotRes.statusCode === 200 && deleteBotRes.json?.success === true, `Delete agent action returned success: ${deleteBotRes.json?.message}`);

        // Verify record is permanently removed from DB
        const countBot = queryDb(`SELECT COUNT(*) FROM bots WHERE id = ${testBotId}`);
        assert(countBot === '0', 'Agent record is PERMANENTLY REMOVED from bots table in DB (Count = 0)');

    } catch (err) {
        console.error('Test execution error:', err);
        failed++;
    }

    console.log('\n================================================================');
    console.log(`RESULTS: ${passed} PASSED, ${failed} FAILED`);
    console.log('================================================================');

    process.exit(failed > 0 ? 1 : 0);
}

runTests();

