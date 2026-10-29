const http = require('http');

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

async function runTests() {
    console.log('================================================================');
    console.log('SUPER ADMIN DATA TABLES & ACTIONS SUITE TEST');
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
        // Step 1: Admin Login
        console.log('--- 1. Authenticate Super Admin ---');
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

        assert(loginRes.statusCode === 200, 'Admin login HTTP 200');
        assert(loginRes.json && loginRes.json.success === true, 'Admin login success = true');

        const rawCookies = loginRes.headers['set-cookie'];
        if (rawCookies && rawCookies.length > 0) {
            adminCookie = rawCookies.map(c => c.split(';')[0]).join('; ');
        }
        assert(adminCookie.length > 0, `Captured admin session cookie: ${adminCookie.substring(0, 20)}...`);

        // Step 2: Tenant Management API & Table
        console.log('\n--- 2. Tenant Management API Verification ---');
        const tenantsRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php?page=1&per_page=10',
            method: 'GET',
            headers: { 'Cookie': adminCookie, 'Accept': 'application/json' }
        });

        assert(tenantsRes.statusCode === 200, 'Tenants API returns HTTP 200');
        assert(tenantsRes.json && tenantsRes.json.success === true, 'Tenants API success = true');
        assert(Array.isArray(tenantsRes.json.tenants), 'Tenants is an array');
        assert(tenantsRes.json.pagination && tenantsRes.json.pagination.total > 0, `Tenants total count = ${tenantsRes.json?.pagination?.total}`);
        assert(Array.isArray(tenantsRes.json.plans) && tenantsRes.json.plans.length > 0, `Available plans returned (${tenantsRes.json.plans.length} plans)`);

        const firstTenant = tenantsRes.json.tenants[0];
        assert(firstTenant && firstTenant.name, `First tenant has name: '${firstTenant?.name}'`);
        assert(firstTenant && typeof firstTenant.usage_percent === 'number', `First tenant has calculated usage_percent: ${firstTenant?.usage_percent}%`);
        assert(firstTenant && firstTenant.plan_name, `First tenant has plan_name: '${firstTenant?.plan_name}'`);
        assert(firstTenant && firstTenant.avatar_initial, `First tenant has avatar_initial: '${firstTenant?.avatar_initial}'`);

        // Test filtering by status
        const activeTenantsRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php?status=active',
            method: 'GET',
            headers: { 'Cookie': adminCookie }
        });
        assert(activeTenantsRes.json?.success === true, 'Tenants filter status=active works');

        // Test POST toggle status
        const toggleRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'update_status',
            organization_id: firstTenant.id,
            status: firstTenant.status === 'suspended' ? 'active' : 'suspended'
        });
        assert(toggleRes.json?.success === true, `Tenant status toggle action working: ${toggleRes.json?.message}`);

        // Revert back
        await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/tenants/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'update_status',
            organization_id: firstTenant.id,
            status: firstTenant.status
        });

        // Step 3: User Management API & Table
        console.log('\n--- 3. User Management API Verification ---');
        const usersRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/users/index.php?page=1&per_page=10',
            method: 'GET',
            headers: { 'Cookie': adminCookie, 'Accept': 'application/json' }
        });

        assert(usersRes.statusCode === 200, 'Users API returns HTTP 200');
        assert(usersRes.json && usersRes.json.success === true, 'Users API success = true');
        assert(Array.isArray(usersRes.json.users), 'Users is an array');
        assert(usersRes.json.pagination && usersRes.json.pagination.total > 0, `Users total count = ${usersRes.json?.pagination?.total}`);
        assert(Array.isArray(usersRes.json.roles) && usersRes.json.roles.length > 0, `Available roles returned (${usersRes.json.roles.length} roles)`);

        const firstUser = usersRes.json.users[0];
        assert(firstUser && firstUser.name && firstUser.email, `First user: '${firstUser?.name}' <${firstUser?.email}>`);
        assert(firstUser && firstUser.last_login_human, `First user last_login_human: '${firstUser?.last_login_human}'`);
        assert(firstUser && firstUser.role_name, `First user role_name: '${firstUser?.role_name}'`);
        assert(firstUser && firstUser.avatar_initial, `First user avatar_initial: '${firstUser?.avatar_initial}'`);

        // Test user login history action
        const historyRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/users/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'get_login_history',
            user_id: firstUser.id
        });
        assert(historyRes.json?.success === true, 'User login history action working');

        // Step 4: AI Agents Fleet API & Table
        console.log('\n--- 4. AI Agents Fleet API Verification ---');
        const agentsRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/agents/index.php?page=1&per_page=10',
            method: 'GET',
            headers: { 'Cookie': adminCookie, 'Accept': 'application/json' }
        });

        assert(agentsRes.statusCode === 200, 'Agents API returns HTTP 200');
        assert(agentsRes.json && agentsRes.json.success === true, 'Agents API success = true');
        assert(Array.isArray(agentsRes.json.agents), 'Agents is an array');
        assert(agentsRes.json.pagination && agentsRes.json.pagination.total > 0, `Agents total count = ${agentsRes.json?.pagination?.total}`);

        const firstAgent = agentsRes.json.agents[0];
        assert(firstAgent && firstAgent.name, `First agent name: '${firstAgent?.name}'`);
        assert(firstAgent && firstAgent.model_label, `First agent model_label: '${firstAgent?.model_label}'`);
        assert(firstAgent && Array.isArray(firstAgent.channels) && firstAgent.channels.includes('web'), `First agent channels contains web: [${firstAgent?.channels?.join(', ')}]`);
        assert(firstAgent && firstAgent.last_activity_human, `First agent last_activity_human: '${firstAgent?.last_activity_human}'`);

        // Test manage channels action
        const chanRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/agents/index.php',
            method: 'POST',
            headers: { 'Cookie': adminCookie, 'Content-Type': 'application/json' }
        }, {
            action: 'manage_channels',
            bot_id: firstAgent.id,
            channels: { whatsapp: true, telegram: false }
        });
        assert(chanRes.json?.success === true, `Agent channel update working: ${chanRes.json?.message}`);

        // Verify updated channels
        const recheckAgentRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: `/api/admin/agents/index.php?search=${encodeURIComponent(firstAgent.name)}`,
            method: 'GET',
            headers: { 'Cookie': adminCookie }
        });
        const updatedAgent = recheckAgentRes.json?.agents?.find(a => a.id === firstAgent.id);
        assert(updatedAgent && updatedAgent.channels?.includes('whatsapp'), 'Agent channels list includes newly activated whatsapp channel');

        // Step 5: Frontend Views Delivery
        console.log('\n--- 5. Frontend HTML Views Delivery ---');
        const viewTenants = await request({ hostname: 'localhost', port: 8080, path: '/admin/tenants/', method: 'GET' });
        assert(viewTenants.statusCode === 200 && viewTenants.data.includes('tenantActionDropdown'), 'GET /admin/tenants/ serves action dropdown and matching UI');

        const viewUsers = await request({ hostname: 'localhost', port: 8080, path: '/admin/users/', method: 'GET' });
        assert(viewUsers.statusCode === 200 && viewUsers.data.includes('userActionDropdown'), 'GET /admin/users/ serves user action dropdown and matching UI');

        const viewAgents = await request({ hostname: 'localhost', port: 8080, path: '/admin/agents/', method: 'GET' });
        assert(viewAgents.statusCode === 200 && viewAgents.data.includes('agentActionDropdown'), 'GET /admin/agents/ serves fleet action dropdown and matching UI');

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

