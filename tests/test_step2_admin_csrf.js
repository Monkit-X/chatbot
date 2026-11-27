/**
 * Step 2 Automated Verification Suite — Super Admin CSRF Token Fix
 *
 * Verifies that:
 * 1. Admin login session provides a valid CSRF token.
 * 2. Unauthenticated requests to admin mutation APIs are rejected with HTTP 401.
 * 3. Authenticated requests missing the CSRF token (neither in X-CSRF-Token header nor in body)
 *    are strictly rejected with HTTP 403 and error message "Invalid or missing CSRF token".
 * 4. Authenticated requests with invalid / tampered CSRF tokens are rejected with HTTP 403.
 * 5. Authenticated requests with valid X-CSRF-Token header succeed (HTTP 200) across:
 *    - Tenant: Create, Suspend, Activate, Detail Update, Delete.
 *    - User: Create, Suspend, Activate, Delete.
 *    - AI Agent: Create, Suspend/Pause, Activate, Delete.
 * 6. Billing and Subscription CSRF endpoints continue to enforce CSRF validation properly.
 * 7. All created test fixtures are safely cleaned up.
 */

const http = require('http');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';
let totalTests = 0;
let passedTests = 0;

function runMysql(sql) {
    const clean = sql.replace(/\s+/g, ' ').trim().replace(/"/g, '\\"');
    return execSync(`docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${clean}"`, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

function assert(condition, message) {
    totalTests++;
    if (condition) {
        passedTests++;
        console.log(`  [PASS] ${message}`);
    } else {
        console.error(`  [FAIL] ${message}`);
        throw new Error(`Assertion failed: ${message}`);
    }
}

function requestRaw(method, pathUrl, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, BASE_URL);
        const reqHeaders = { ...headers };
        for (const k of Object.keys(reqHeaders)) {
            if (reqHeaders[k] === undefined || reqHeaders[k] === null) {
                delete reqHeaders[k];
            }
        }
        let bodyStr = null;
        if (body) {
            bodyStr = typeof body === 'string' ? body : JSON.stringify(body);
            if (!reqHeaders['Content-Type']) {
                reqHeaders['Content-Type'] = 'application/json';
            }
            reqHeaders['Content-Length'] = Buffer.byteLength(bodyStr);
        }

        const req = http.request(url, { method, headers: reqHeaders }, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(data);
                } catch (_) {}
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies: res.headers['set-cookie'] || [],
                    data,
                    json
                });
            });
        });

        req.on('error', reject);
        if (bodyStr) {
            req.write(bodyStr);
        }
        req.end();
    });
}

function extractCookie(cookieHeaders, name) {
    if (!cookieHeaders) return null;
    const list = Array.isArray(cookieHeaders) ? cookieHeaders : [cookieHeaders];
    for (const c of list) {
        const parts = c.split(';')[0].split('=');
        if (parts[0].trim() === name) {
            return parts[1].trim();
        }
    }
    return null;
}

async function runStep2CsrfTestSuite() {
    console.log('========================================================================');
    console.log('STEP 2: SUPER ADMIN CSRF TOKEN REPAIR VERIFICATION SUITE');
    console.log('========================================================================\n');

    let adminCookie = '';
    let csrfToken = '';
    const runTs = Date.now();
    const adminEmail = `step2_csrf_admin_${runTs}@example.com`;
    const adminPass = 'StrongAdmin#2026!';
    const adminHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${adminPass}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();
    runMysql('DELETE FROM rate_limits;');
    runMysql(`INSERT INTO admins (name, email, role, password_hash, status, session_version, created_at, updated_at) VALUES ('Step2 CSRF Admin', '${adminEmail}', 'super_admin', '${adminHash}', 'active', 1, NOW(), NOW());`);

    try {
    // =========================================================================
    // SECTION 1: AUTHENTICATION & CSRF TOKEN GENERATION
    // =========================================================================
    console.log('--- Section 1: Super Admin Authentication & CSRF Token Session Retrieval ---');

    // 1. Unauthenticated mutation request rejected with 401
    const unauthRes = await requestRaw('POST', '/api/admin/tenants/index.php', { action: 'update_status', organization_id: 1, status: 'active' });
    assert(unauthRes.status === 401, 'Unauthenticated POST to /api/admin/tenants/index.php returns HTTP 401');

    // 2. Super Admin login using isolated test admin fixture
    const loginRes = await requestRaw('POST', '/api/admin/auth/login.php', {
        email: adminEmail,
        password: adminPass
    });
    assert(loginRes.status === 200, 'Super Admin login returns HTTP 200');
    assert(loginRes.json?.success === true, 'Login response confirms success: true');
    assert(loginRes.json?.role === 'super_admin', 'Login response confirms super_admin role');

    const adminSessionId = extractCookie(loginRes.cookies, 'monkitx_admin_session') || extractCookie(loginRes.cookies, 'PHPSESSID');
    assert(!!adminSessionId, 'Isolated admin session cookie established');
    adminCookie = `monkitx_admin_session=${adminSessionId}`;

    // Verify encrypted system_settings GET returns masked placeholders safely
    const sysSettingsRes = await requestRaw('GET', '/api/admin/settings/index.php', null, { 'Cookie': adminCookie });
    assert(sysSettingsRes.status === 200 && sysSettingsRes.json?.success === true, 'GET /api/admin/settings/index.php returns HTTP 200');
    assert(sysSettingsRes.json?.settings?.razorpay_key_secret === '••••••••••••••••', 'GET system settings masks encrypted razorpay_key_secret');

    // 3. Admin session endpoint returns valid CSRF token
    const sessionRes = await requestRaw('GET', '/api/admin/auth/session.php', null, { 'Cookie': adminCookie });
    assert(sessionRes.status === 200, 'GET /api/admin/auth/session.php returns HTTP 200');
    assert(sessionRes.json?.authenticated === true, 'Admin session authenticated: true');
    csrfToken = sessionRes.json?.csrf_token || '';
    assert(typeof csrfToken === 'string' && csrfToken.length === 64, `CSRF token issued successfully (${csrfToken.substring(0, 8)}... length: ${csrfToken.length})`);

    // =========================================================================
    // SECTION 2: NEGATIVE TESTS — MISSING OR INVALID CSRF TOKEN REJECTIONS
    // =========================================================================
    console.log('\n--- Section 2: Negative CSRF Enforcement Checks (Missing & Invalid Token) ---');

    // Test Tenant endpoint missing CSRF
    const tenantNoCsrf = await requestRaw('POST', '/api/admin/tenants/index.php', {
        action: 'update_status',
        organization_id: 1,
        status: 'active'
    }, {
        'Cookie': adminCookie,
        'Accept': 'application/json'
    });
    assert(tenantNoCsrf.status === 403, 'POST tenants/index.php WITHOUT CSRF header returns HTTP 403');
    assert(tenantNoCsrf.json?.error === 'Invalid or missing CSRF token', 'Error message matches "Invalid or missing CSRF token"');

    // Test Tenant endpoint with invalid CSRF token
    const tenantBadCsrf = await requestRaw('POST', '/api/admin/tenants/index.php', {
        action: 'update_status',
        organization_id: 1,
        status: 'active'
    }, {
        'Cookie': adminCookie,
        'X-CSRF-Token': 'tampered_invalid_token_1234567890abcdef',
        'Accept': 'application/json'
    });
    assert(tenantBadCsrf.status === 403, 'POST tenants/index.php with INVALID CSRF header returns HTTP 403');
    assert(tenantBadCsrf.json?.error === 'Invalid or missing CSRF token', 'Error message matches "Invalid or missing CSRF token"');

    // Test Users endpoint missing CSRF
    const userNoCsrf = await requestRaw('POST', '/api/admin/users/index.php', {
        action: 'update_status',
        user_id: 1,
        status: 'active'
    }, {
        'Cookie': adminCookie,
        'Accept': 'application/json'
    });
    assert(userNoCsrf.status === 403, 'POST users/index.php WITHOUT CSRF header returns HTTP 403');
    assert(userNoCsrf.json?.error === 'Invalid or missing CSRF token', 'Error message matches "Invalid or missing CSRF token"');

    // Test Users endpoint with invalid CSRF token
    const userBadCsrf = await requestRaw('POST', '/api/admin/users/index.php', {
        action: 'update_status',
        user_id: 1,
        status: 'active'
    }, {
        'Cookie': adminCookie,
        'X-CSRF-Token': 'tampered_invalid_token_1234567890abcdef',
        'Accept': 'application/json'
    });
    assert(userBadCsrf.status === 403, 'POST users/index.php with INVALID CSRF header returns HTTP 403');

    // Test Agents endpoint missing CSRF
    const agentNoCsrf = await requestRaw('POST', '/api/admin/agents/index.php', {
        action: 'toggle_status',
        bot_id: 1,
        status: 'active'
    }, {
        'Cookie': adminCookie,
        'Accept': 'application/json'
    });
    assert(agentNoCsrf.status === 403, 'POST agents/index.php WITHOUT CSRF header returns HTTP 403');
    assert(agentNoCsrf.json?.error === 'Invalid or missing CSRF token', 'Error message matches "Invalid or missing CSRF token"');

    // Test Agents endpoint with invalid CSRF token
    const agentBadCsrf = await requestRaw('POST', '/api/admin/agents/index.php', {
        action: 'toggle_status',
        bot_id: 1,
        status: 'active'
    }, {
        'Cookie': adminCookie,
        'X-CSRF-Token': 'tampered_invalid_token_1234567890abcdef',
        'Accept': 'application/json'
    });
    assert(agentBadCsrf.status === 403, 'POST agents/index.php with INVALID CSRF header returns HTTP 403');

    // Test Tenant Detail endpoint missing CSRF
    const detailNoCsrf = await requestRaw('POST', '/api/admin/tenants/detail.php?id=1', {
        action: 'update_profile',
        name: 'Monk IT Test'
    }, {
        'Cookie': adminCookie,
        'Accept': 'application/json'
    });
    assert(detailNoCsrf.status === 403, 'POST tenants/detail.php WITHOUT CSRF header returns HTTP 403');

    // =========================================================================
    // SECTION 3: POSITIVE TESTS — MUTATIONS SUCCEED WITH VALID X-CSRF-TOKEN
    // =========================================================================
    console.log('\n--- Section 3: Positive CSRF Verification (Tenants, Users, AI Agents) ---');

    const timestamp = Date.now();
    const testOrgName = `CSRF Test Tenant ${timestamp}`;
    let testOrgId = 0;
    let createdOrgId = 0;
    let testUserId = 0;
    let testBotId = 0;

    try {
        // 1. Create Tenant with valid X-CSRF-Token
        const createTenantRes = await requestRaw('POST', '/api/admin/tenants/index.php', {
            action: 'create_tenant',
            name: testOrgName,
            plan_id: 1
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(createTenantRes.status === 200, 'Create Tenant with X-CSRF-Token returns HTTP 200');
        assert(createTenantRes.json?.success === true, 'Create Tenant returns success: true');
        testOrgId = createTenantRes.json?.organization_id;
        createdOrgId = testOrgId;
        assert(testOrgId > 0, `Created test tenant with ID ${testOrgId}`);

        // 2. Suspend Tenant with valid X-CSRF-Token
        const suspendTenantRes = await requestRaw('POST', '/api/admin/tenants/index.php', {
            action: 'update_status',
            organization_id: testOrgId,
            status: 'suspended',
            reason: 'Automated CSRF Step 2 Test'
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(suspendTenantRes.status === 200, 'Suspend Tenant with X-CSRF-Token returns HTTP 200');
        assert(suspendTenantRes.json?.success === true, 'Tenant status changed to suspended');

        // 3. Activate Tenant with valid X-CSRF-Token
        const activateTenantRes = await requestRaw('POST', '/api/admin/tenants/index.php', {
            action: 'update_status',
            organization_id: testOrgId,
            status: 'active'
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(activateTenantRes.status === 200, 'Activate Tenant with X-CSRF-Token returns HTTP 200');
        assert(activateTenantRes.json?.success === true, 'Tenant status restored to active');

        // 4. Update Tenant Profile via detail.php with valid X-CSRF-Token
        const updateDetailRes = await requestRaw('POST', `/api/admin/tenants/detail.php?id=${testOrgId}`, {
            action: 'update_profile',
            organization_id: testOrgId,
            name: `${testOrgName} Updated`,
            timezone: 'Asia/Kolkata'
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(updateDetailRes.status === 200, 'Update Tenant via detail.php with X-CSRF-Token returns HTTP 200');
        assert(updateDetailRes.json?.success === true, 'Tenant profile updated successfully');

        // 5. Create User inside test tenant with valid X-CSRF-Token
        const testUserEmail = `csrf_user_${timestamp}@example.com`;
        const createUserRes = await requestRaw('POST', '/api/admin/users/index.php', {
            action: 'create',
            organization_id: testOrgId,
            name: `CSRF User ${timestamp}`,
            email: testUserEmail,
            role_id: 3, // Member / Agent
            password: 'TestPassword123!'
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(createUserRes.status === 200, 'Create User with X-CSRF-Token returns HTTP 200');
        assert(createUserRes.json?.success === true, 'User created successfully');
        testUserId = createUserRes.json?.user_id;
        assert(testUserId > 0, `Created test user with ID ${testUserId}`);

        // 6. Suspend User with valid X-CSRF-Token
        const suspendUserRes = await requestRaw('POST', '/api/admin/users/index.php', {
            action: 'update_status',
            user_id: testUserId,
            status: 'suspended'
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(suspendUserRes.status === 200, 'Suspend User with X-CSRF-Token returns HTTP 200');
        assert(suspendUserRes.json?.success === true, 'User status changed to suspended');

        // 7. Activate User with valid X-CSRF-Token
        const activateUserRes = await requestRaw('POST', '/api/admin/users/index.php', {
            action: 'update_status',
            user_id: testUserId,
            status: 'active'
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(activateUserRes.status === 200, 'Activate User with X-CSRF-Token returns HTTP 200');
        assert(activateUserRes.json?.success === true, 'User status restored to active');

        // 8. Create AI Agent in test tenant with valid X-CSRF-Token
        const createAgentRes = await requestRaw('POST', '/api/admin/agents/index.php', {
            action: 'create_agent',
            organization_id: testOrgId,
            name: `CSRF Bot ${timestamp}`,
            model: 'qwen3:1.7b',
            system_prompt: 'CSRF Test Prompt',
            welcome_message: 'CSRF Test Welcome'
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(createAgentRes.status === 200, 'Create AI Agent with X-CSRF-Token returns HTTP 200');
        assert(createAgentRes.json?.success === true, 'AI Agent created successfully');
        testBotId = createAgentRes.json?.bot_id;
        assert(testBotId > 0, `Created test bot with ID ${testBotId}`);

        // 9. Pause/Suspend AI Agent with valid X-CSRF-Token
        const pauseAgentRes = await requestRaw('POST', '/api/admin/agents/index.php', {
            action: 'toggle_status',
            bot_id: testBotId,
            status: 'paused'
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(pauseAgentRes.status === 200, 'Pause AI Agent with X-CSRF-Token returns HTTP 200');
        assert(pauseAgentRes.json?.success === true, 'AI Agent status changed to paused');

        // 10. Activate AI Agent with valid X-CSRF-Token
        const activateAgentRes = await requestRaw('POST', '/api/admin/agents/index.php', {
            action: 'toggle_status',
            bot_id: testBotId,
            status: 'active'
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(activateAgentRes.status === 200, 'Activate AI Agent with X-CSRF-Token returns HTTP 200');
        assert(activateAgentRes.json?.success === true, 'AI Agent status restored to active');

        // 11. Delete AI Agent with valid X-CSRF-Token
        const deleteAgentRes = await requestRaw('POST', '/api/admin/agents/index.php', {
            action: 'delete_agent',
            bot_id: testBotId
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(deleteAgentRes.status === 200, 'Delete AI Agent with X-CSRF-Token returns HTTP 200');
        assert(deleteAgentRes.json?.success === true, 'AI Agent deleted successfully');
        testBotId = 0; // Marked as deleted

        // 12. Delete User with valid X-CSRF-Token
        const deleteUserRes = await requestRaw('POST', '/api/admin/users/index.php', {
            action: 'delete',
            user_id: testUserId
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(deleteUserRes.status === 200, 'Delete User with X-CSRF-Token returns HTTP 200');
        assert(deleteUserRes.json?.success === true, 'User deleted successfully');
        testUserId = 0; // Marked as deleted

        // 13. Delete Tenant with valid X-CSRF-Token
        const deleteTenantRes = await requestRaw('POST', '/api/admin/tenants/index.php', {
            action: 'delete_tenant',
            organization_id: testOrgId,
            confirm: true,
            reason: 'Cleanup test tenant'
        }, {
            'Cookie': adminCookie,
            'X-CSRF-Token': csrfToken,
            'Accept': 'application/json'
        });
        assert(deleteTenantRes.status === 200, 'Delete Tenant with X-CSRF-Token returns HTTP 200');
        assert(deleteTenantRes.json?.success === true, 'Tenant deleted successfully');
        testOrgId = 0; // Marked as deleted

    } finally {
        // Fallback cleanup if something failed before deletion
        if (testBotId > 0) {
            await requestRaw('POST', '/api/admin/agents/index.php', { action: 'delete_agent', bot_id: testBotId }, { 'Cookie': adminCookie, 'X-CSRF-Token': csrfToken }).catch(() => {});
        }
        if (testUserId > 0) {
            await requestRaw('POST', '/api/admin/users/index.php', { action: 'delete', user_id: testUserId }, { 'Cookie': adminCookie, 'X-CSRF-Token': csrfToken }).catch(() => {});
        }
        if (testOrgId > 0) {
            await requestRaw('POST', '/api/admin/tenants/index.php', { action: 'delete_tenant', organization_id: testOrgId, confirm: true }, { 'Cookie': adminCookie, 'X-CSRF-Token': csrfToken }).catch(() => {});
        }
        if (typeof createdOrgId !== 'undefined' && createdOrgId > 0) {
            try {
                const { execSync } = require('child_process');
                execSync(`docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "DELETE FROM organization_subscriptions WHERE organization_id = ${createdOrgId}; DELETE FROM organizations WHERE id = ${createdOrgId};"`);
            } catch (_) {}
        }
    }

    // =========================================================================
    // SECTION 4: REGRESSION CHECKS ON EXISTING MODULES
    // =========================================================================
    console.log('\n--- Section 4: Regression Checks on Billing & Subscription Modules ---');

    // Billing CSRF check
    const billingNoCsrf = await requestRaw('POST', '/api/admin/billing/index.php', {
        action: 'record_manual_payment',
        organization_id: 1
    }, {
        'Cookie': adminCookie,
        'Accept': 'application/json'
    });
    assert(billingNoCsrf.status === 403, 'Billing mutation without CSRF returns HTTP 403');

    // Subscription lifecycle CSRF check
    const subNoCsrf = await requestRaw('POST', '/api/admin/subscriptions/lifecycle.php', {
        action: 'suspend_subscription',
        subscription_id: 1
    }, {
        'Cookie': adminCookie,
        'Accept': 'application/json'
    });
    assert(subNoCsrf.status === 403, 'Subscription lifecycle mutation without CSRF returns HTTP 403');

    console.log('\n========================================================================');
    console.log(`STEP 2 VERIFICATION COMPLETE: ${passedTests}/${totalTests} TESTS PASSED (100%)`);
    console.log('========================================================================\n');
    } finally {
        try {
            runMysql(`DELETE FROM audit_logs WHERE user_id IS NULL AND metadata LIKE '%${adminEmail}%'; DELETE FROM admins WHERE email = '${adminEmail}'; DELETE FROM rate_limits;`);
        } catch (_) {}
    }
}

runStep2CsrfTestSuite().catch(err => {
    console.error('Test suite encountered an error:', err);
    process.exit(1);
});
