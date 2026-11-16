/**
 * Comprehensive End-to-End Platform Verification Script
 * Validates Tier 1 (Marketing Website), Tier 2 (Customer Onboarding & Workspace),
 * and Tier 3 (Super Admin Portal & 12 Management Modules).
 */

const http = require('http');

const BASE_URL = 'http://localhost:8080';

function request(path, options = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(path, BASE_URL);
        const headers = options.headers || {};
        const method = options.method || 'GET';

        const req = http.request(url, { method, headers }, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                const cookies = res.headers['set-cookie'] || [];
                resolve({
                    statusCode: res.statusCode,
                    headers: res.headers,
                    cookies,
                    body: data
                });
            });
        });

        req.on('error', reject);
        if (options.body) {
            req.write(typeof options.body === 'string' ? options.body : JSON.stringify(options.body));
        }
        req.end();
    });
}

function extractCookie(cookies, name) {
    for (const c of cookies) {
        if (c.startsWith(name + '=')) {
            return c.split(';')[0];
        }
    }
    return '';
}

async function runVerification() {
    console.log('================================================================');
    console.log('MONK IT X — 3-TIER PLATFORM COMPREHENSIVE VERIFICATION');
    console.log('================================================================\n');

    let totalTests = 0;
    let passedTests = 0;

    function assert(name, condition, extra = '') {
        totalTests++;
        if (condition) {
            passedTests++;
            console.log(`[PASS] ${name} ${extra}`);
        } else {
            console.error(`[FAIL] ${name} ${extra}`);
        }
    }

    // -------------------------------------------------------------------------
    // TIER 1: MARKETING WEBSITE
    // -------------------------------------------------------------------------
    console.log('--- TIER 1: MARKETING WEBSITE ROUTES ---');
    const marketingRoutes = [
        ['Home Page (with embedded widget)', '/'],
        ['Features Deep Dive', '/features/'],
        ['Pricing Plans (Razorpay aligned)', '/pricing/'],
        ['Integrations & API Showcase', '/integrations/'],
        ['About Us & Mission', '/about/'],
        ['Contact Form & Inquiry SLA', '/contact/'],
        ['Categorized FAQ Accordion', '/faq/'],
        ['Privacy Policy & Tenant Isolation', '/privacy/'],
        ['Terms of Service', '/terms/']
    ];

    for (const [name, path] of marketingRoutes) {
        const res = await request(path);
        assert(`Route: ${name}`, res.statusCode === 200, `(${path})`);
    }

    // -------------------------------------------------------------------------
    // TIER 2: CUSTOMER ONBOARDING & WORKSPACE
    // -------------------------------------------------------------------------
    console.log('\n--- TIER 2: CUSTOMER ONBOARDING & WORKSPACE ---');
    const signupPage = await request('/signup/');
    assert('Customer Signup Page UI', signupPage.statusCode === 200);

    const loginPage = await request('/login/');
    assert('Customer Login Page UI', loginPage.statusCode === 200);

    // Test Self-Serve Registration API
    const testEmail = `auto_founder_${Date.now()}@example.com`;
    const signupRes = await request('/api/auth/signup.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: {
            name: 'Verification Bot',
            email: testEmail,
            organization_name: 'Nexus Tech Systems',
            password: 'StrongPassword2026!'
        }
    });

    let customerCookie = '';
    if (signupRes.cookies && signupRes.cookies.length > 0) {
        customerCookie = signupRes.cookies[0].split(';')[0];
    }

    let signupData = {};
    try { signupData = JSON.parse(signupRes.body); } catch (_) {}

    assert('Customer Self-Serve Signup API', signupRes.statusCode === 201 && signupData.success === true,
        `Org: ${signupData.organization ? signupData.organization.name : ''} (ID: ${signupData.organization ? signupData.organization.id : ''})`);

    assert('Auto-Provisioned AI Agent & Key', !!(signupData.bot && signupData.bot.public_key));

    // If email verification is enabled, complete OTP verification to establish customer session
    if (signupData.verification_required) {
        let otpCode = signupData.mock_otp;
        if (!otpCode) {
            try {
                const { execSync } = require('child_process');
                const out = execSync(`docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -s -N -e "SELECT otp_code FROM email_verifications WHERE email='${testEmail}' AND used_at IS NULL ORDER BY id DESC LIMIT 1"`, { encoding: 'utf8' }).trim();
                if (out) otpCode = out;
            } catch (_) {}
        }
        if (otpCode) {
            const verifyRes = await request('/api/auth/verify-otp.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: {
                    email: testEmail,
                    otp_code: otpCode,
                    type: 'signup_otp'
                }
            });
            if (verifyRes.cookies && verifyRes.cookies.length > 0) {
                customerCookie = verifyRes.cookies[0].split(';')[0];
            }
        }
    }

    // Verify session established for customer
    const sessionRes = await request('/api/auth/session.php', {
        headers: { Cookie: customerCookie }
    });
    let sessData = {};
    try { sessData = JSON.parse(sessionRes.body); } catch (_) {}
    assert('Customer Workspace Session Established', sessData.authenticated === true);

    // -------------------------------------------------------------------------
    // TIER 3: SUPER ADMIN PLATFORM PORTAL
    // -------------------------------------------------------------------------
    console.log('\n--- TIER 3: SUPER ADMIN PORTAL (ISOLATED AUTH & 12 MODULES) ---');
    const adminLoginPage = await request('/admin/login/');
    assert('Super Admin Login Page UI', adminLoginPage.statusCode === 200);

    // Test Admin Login API
    const adminLoginRes = await request('/api/admin/auth/login.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: {
            email: 'taruun93@gmail.com',
            password: 'Password123!'
        }
    });

    let adminCookie = '';
    if (adminLoginRes.cookies && adminLoginRes.cookies.length > 0) {
        adminCookie = adminLoginRes.cookies[0].split(';')[0];
    }

    let adminLoginData = {};
    try { adminLoginData = JSON.parse(adminLoginRes.body); } catch (_) {}
    assert('Super Admin Login API', adminLoginRes.statusCode === 200 && adminLoginData.success === true,
        `Logged in as: ${adminLoginData.admin ? adminLoginData.admin.name : ''}`);

    const adminSessionRes = await request('/api/admin/auth/session.php', {
        headers: { Cookie: adminCookie }
    });
    let adminSessData = {};
    try { adminSessData = JSON.parse(adminSessionRes.body); } catch (_) {}
    assert('AdminAuth Session Active', adminSessData.authenticated === true);

    // Test All 12 Admin Frontend UIs
    console.log('\n--- SUPER ADMIN 12 FRONTEND VIEWS ---');
    const adminViews = [
        ['1. Overview & MRR', '/admin/'],
        ['2. Tenant Management', '/admin/tenants/'],
        ['3. Tenant Detail 360°', '/admin/tenants/detail.html?id=1'],
        ['4. User Management', '/admin/users/'],
        ['5. AI Agent Fleet', '/admin/agents/'],
        ['6. Usage & Cost Controls', '/admin/usage/'],
        ['7. Billing & Subscriptions', '/admin/billing/'],
        ['8. Conversations Inspector', '/admin/conversations/'],
        ['9. Integrations Infrastructure', '/admin/integrations/'],
        ['10. Support Tickets', '/admin/support/'],
        ['11. System Settings', '/admin/settings/'],
        ['12. Audit Logs', '/admin/audit/']
    ];

    for (const [name, path] of adminViews) {
        const res = await request(path, { headers: { Cookie: adminCookie } });
        assert(`Admin UI: ${name}`, res.statusCode === 200, `(${path})`);
    }

    // Test All 12 Admin Backend APIs
    console.log('\n--- SUPER ADMIN 12 BACKEND APIS ---');
    const adminApis = [
        ['1. Overview API (MRR & Health)', '/api/admin/overview.php'],
        ['2. Tenants List API', '/api/admin/tenants/index.php'],
        ['3. Tenant 360° Detail API', '/api/admin/tenants/detail.php?id=1'],
        ['4. Users Management API', '/api/admin/users/index.php'],
        ['5. Agent Fleet API', '/api/admin/agents/index.php'],
        ['6. Usage & Telemetry API', '/api/admin/usage/index.php'],
        ['7. Billing & Plans API', '/api/admin/billing/index.php'],
        ['8. Conversations Inspector API', '/api/admin/conversations/index.php'],
        ['9. Integrations Status API', '/api/admin/integrations/index.php'],
        ['10. Support Tickets API', '/api/admin/support/index.php'],
        ['11. System Settings API', '/api/admin/settings/index.php'],
        ['12. Audit Trail API', '/api/admin/audit/index.php']
    ];

    for (const [name, path] of adminApis) {
        const res = await request(path, { headers: { Cookie: adminCookie } });
        let data = {};
        try { data = JSON.parse(res.body); } catch (_) {}
        assert(`Admin API: ${name}`, res.statusCode === 200 && data.success === true, `(${path})`);
    }

    console.log('\n================================================================');
    console.log(`VERIFICATION SUMMARY: ${passedTests}/${totalTests} TESTS PASSED`);
    console.log(`ALL 3 TIERS (MARKETING, CUSTOMER, SUPER ADMIN) FULLY OPERATIONAL: ${passedTests === totalTests ? 'YES' : 'NO'}`);
    console.log('================================================================\n');

    process.exit(passedTests === totalTests ? 0 : 1);
}

runVerification().catch(err => {
    console.error('Fatal Verification Error:', err);
    process.exit(1);
});

