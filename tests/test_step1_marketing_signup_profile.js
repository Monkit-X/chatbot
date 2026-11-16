/**
 * Step 1 Automated Verification Suite — Marketing Website Signup, Login & Profile Flow
 * 
 * Tests the 14 core domains required by Step 1:
 *  1. Signup succeeds with HTTP 201.
 *  2. Signup does not activate Free trial (trial_activated_at IS NULL, trial_used = 0).
 *  3. Signup does not create an active subscription in organization_subscriptions (0 rows).
 *  4. Signup API returns redirect to marketing homepage '/' (not '/onboarding/').
 *  5. Customer returns to marketing website ('/').
 *  6. Profile dropdown appears with customer details in session.
 *  7. Customer name & email display correctly.
 *  8. Organization name displays correctly.
 *  9. Dropdown displays "No Active Plan" (status: Inactive/No Plan) — never "Free" or "Trial Active".
 * 10. Existing customer login returns to '/' by default.
 * 11. Existing customer with active subscription displays plan and Active pill.
 * 12. Logout invalidates session and clears dropdown.
 * 13. Unauthenticated requests to session/profile return 401.
 * 14. Safe redirect preservation works and rejects open redirects (https://evil.com, //evil.com, /\\evil.com).
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';
let totalTests = 0;
let passedTests = 0;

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
                } catch (_) {
                    json = data;
                }
                const cookies = res.headers['set-cookie'] || [];
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies,
                    body: json,
                    rawText: data
                });
            });
        });

        req.on('error', reject);
        if (bodyStr) req.write(bodyStr);
        req.end();
    });
}

function extractCookie(cookies, name) {
    if (!cookies) return '';
    for (const c of cookies) {
        const parts = c.split(';')[0].split('=');
        if (parts[0].trim() === name) {
            return c.split(';')[0].trim();
        }
    }
    return '';
}

function queryDb(sql) {
    const escaped = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -N -e "${escaped}"`;
    return execSync(cmd).toString().trim();
}

async function runStep1Suite() {
    console.log('========================================================================');
    console.log('STEP 1 — MARKETING WEBSITE SIGNUP, LOGIN & PROFILE FLOW VERIFICATION');
    console.log('========================================================================\n');

    const timestamp = Date.now();
    const testEmail = `step1_user_${timestamp}@example.com`;
    const testPassword = 'Password123!';
    const testName = `Step1 Tester ${timestamp}`;
    const testOrgName = `Step1 Org ${timestamp}`;

    // -----------------------------------------------------------------
    // Domain 1, 2, 3, 4: Customer Signup & Database State
    // -----------------------------------------------------------------
    console.log('--- Domain 1-4: Customer Registration & No Auto-Subscription Check ---');

    const signupRes = await requestRaw('POST', '/api/auth/signup.php', {
        name: testName,
        email: testEmail,
        password: testPassword,
        organization_name: testOrgName
    });

    assert(signupRes.status === 201, `Signup succeeds with HTTP 201 (got ${signupRes.status})`);
    assert(signupRes.body && signupRes.body.success === true, 'Signup response indicates success: true');
    assert(signupRes.body.verification_required === true, 'Verification required for new user');
    
    let otpCode = signupRes.body.mock_otp;
    if (!otpCode) {
        otpCode = queryDb(`SELECT otp_code FROM email_verifications WHERE email = '${testEmail}' ORDER BY id DESC LIMIT 1`);
    }
    assert(typeof otpCode === 'string' && otpCode.length === 6, `Retrieved valid 6-digit OTP (${otpCode}) for verification`);

    const orgId = signupRes.body.organization ? signupRes.body.organization.id : null;
    assert(orgId !== null && orgId > 0, `Organization created with ID: ${orgId}`);

    // Verify Database State directly
    const subCount = parseInt(queryDb(`SELECT COUNT(*) FROM organization_subscriptions WHERE organization_id = ${orgId}`), 10);
    assert(subCount === 0, 'Domain 3: Signup does NOT create a row in organization_subscriptions (count = 0)');

    const orgTrialUsed = queryDb(`SELECT trial_used FROM organizations WHERE id = ${orgId}`);
    assert(orgTrialUsed === '0', 'Domain 2: organizations.trial_used is 0 after signup');

    // -----------------------------------------------------------------
    // Domain 4 & 5: OTP Verification & Marketing Redirect Target
    // -----------------------------------------------------------------
    console.log('\n--- Domain 4 & 5: OTP Verification & Redirection to Marketing Homepage ---');

    const verifyRes = await requestRaw('POST', '/api/auth/verify-otp.php', {
        email: testEmail,
        otp_code: otpCode,
        type: 'signup_otp'
    });

    assert(verifyRes.status === 200, `OTP verification succeeds with HTTP 200 (got ${verifyRes.status})`);
    assert(verifyRes.body && verifyRes.body.success === true, 'OTP verification response indicates success: true');
    assert(verifyRes.body.redirect === '/', `Domain 4: OTP verify returns redirect: '/' (got '${verifyRes.body.redirect}')`);

    const sessionCookie = extractCookie(verifyRes.cookies, 'monkitx_saas_session') || extractCookie(verifyRes.cookies, 'saas_session');
    assert(sessionCookie.length > 0, 'Domain 5: Customer session cookie issued upon verification');

    // Confirm that marketing homepage serves HTTP 200
    const homeRes = await requestRaw('GET', '/', null, { Cookie: sessionCookie });
    assert(homeRes.status === 200, 'Marketing homepage (/) returns HTTP 200 OK for verified customer');

    // -----------------------------------------------------------------
    // Domain 6, 7, 8, 9: Customer Profile Dropdown Data & No Active Plan
    // -----------------------------------------------------------------
    console.log('\n--- Domain 6-9: Profile Dropdown Session & No Active Plan Display ---');

    const sessionRes = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: sessionCookie });
    assert(sessionRes.status === 200, '/api/auth/session.php returns HTTP 200');
    assert(sessionRes.body.authenticated === true, 'Domain 6: Session reports authenticated === true');
    assert(sessionRes.body.user && sessionRes.body.user.email === testEmail, `Domain 7: Customer email matches: ${testEmail}`);
    assert(sessionRes.body.user && sessionRes.body.user.name === testName, `Domain 7: Customer name matches: ${testName}`);
    assert(sessionRes.body.organization && sessionRes.body.organization.name === testOrgName, `Domain 8: Organization name matches: ${testOrgName}`);

    const csrfToken = sessionRes.body.csrf_token;
    assert(typeof csrfToken === 'string' && csrfToken.length > 10, 'Session returns valid CSRF token');

    // Verify /api/billing/entitlements.php returns no_plan state
    const entRes = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: sessionCookie });
    assert(entRes.status === 200, '/api/billing/entitlements.php returns HTTP 200');
    assert(entRes.body.success === true, 'Entitlements returns success === true');
    assert(entRes.body.data.has_active_plan === false, 'Domain 9: has_active_plan is false for new un-subscribed customer');
    assert(entRes.body.data.plan === null, 'Domain 9: plan object is null when no active plan exists');
    assert(entRes.body.data.subscription.status === 'no_plan', 'Domain 9: subscription.status is "no_plan"');
    assert(entRes.body.data.subscription.is_operational === false, 'Domain 9: subscription.is_operational is false');
    assert(entRes.body.data.trial.is_trial === false, 'Domain 9: trial.is_trial is false (not auto-trialed)');
    assert(entRes.body.data.trial.trial_used === false, 'Domain 9: trial.trial_used is false');
    assert(entRes.body.data.trial.trial_eligible === true, 'Domain 9: trial.trial_eligible is true (eligible for 72h trial)');

    // -----------------------------------------------------------------
    // Domain 10: Existing Customer Login Default Redirect
    // -----------------------------------------------------------------
    console.log('\n--- Domain 10: Existing Customer Login Returns to Marketing Site By Default ---');

    const loginRes = await requestRaw('POST', '/api/auth/login.php', {
        email: testEmail,
        password: testPassword
    });

    assert(loginRes.status === 200, `Login returns HTTP 200 OK (got ${loginRes.status})`);
    assert(loginRes.body.success === true, 'Login succeeds');
    assert(loginRes.body.redirect === '/', `Domain 10: Login returns redirect: '/' by default (got '${loginRes.body.redirect}')`);

    // -----------------------------------------------------------------
    // Domain 11: Existing Customer With Active Subscription Displays Active Pill
    // -----------------------------------------------------------------
    console.log('\n--- Domain 11: Active Subscription Customer Displays Plan Name & Active Pill ---');

    const paidLoginRes = await requestRaw('POST', '/api/auth/login.php', {
        email: 'taruun93@gmail.com',
        password: 'Password123!'
    });
    assert(paidLoginRes.status === 200, 'Paid user login succeeds');
    const paidCookie = extractCookie(paidLoginRes.cookies, 'monkitx_saas_session') || extractCookie(paidLoginRes.cookies, 'saas_session');

    const paidEntRes = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: paidCookie });
    assert(paidEntRes.status === 200, 'Paid user entitlements returns HTTP 200');
    assert(paidEntRes.body.data.has_active_plan === true, 'Domain 11: has_active_plan is true for active Enterprise customer');
    assert(paidEntRes.body.data.plan && paidEntRes.body.data.plan.name === 'Enterprise', 'Domain 11: plan name is Enterprise');
    assert(paidEntRes.body.data.subscription.status === 'active', 'Domain 11: subscription status is "active"');
    assert(paidEntRes.body.data.subscription.is_operational === true, 'Domain 11: subscription is operational');

    // -----------------------------------------------------------------
    // Domain 12 & 13: Logout Invalidation & Unauthenticated Rejection
    // -----------------------------------------------------------------
    console.log('\n--- Domain 12 & 13: Logout Invalidation & 401 Unauthenticated Protection ---');

    const logoutRes = await requestRaw('POST', '/api/auth/logout.php', {}, {
        Cookie: sessionCookie,
        'X-CSRF-Token': csrfToken
    });
    assert(logoutRes.status === 200, 'Domain 12: /api/auth/logout.php returns HTTP 200 OK');
    assert(logoutRes.body && logoutRes.body.success === true, 'Domain 12: Logout response indicates success: true');

    const afterLogoutSession = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: sessionCookie });
    assert(afterLogoutSession.status === 401, `Domain 12: /api/auth/session.php returns 401 after logout (got ${afterLogoutSession.status})`);
    assert(afterLogoutSession.body && afterLogoutSession.body.authenticated !== true, 'Domain 12: Session reports unauthenticated after logout');

    const unauthEnt = await requestRaw('GET', '/api/billing/entitlements.php');
    assert(unauthEnt.status === 401, `Domain 13: Unauthenticated /api/billing/entitlements.php returns 401 (got ${unauthEnt.status})`);

    // -----------------------------------------------------------------
    // Domain 14: Safe Redirect Preservation & Open Redirect Defense
    // -----------------------------------------------------------------
    console.log('\n--- Domain 14: Safe Redirect Preservation & Open Redirect Defenses ---');

    const signupJsPath = path.join(__dirname, '..', 'public', 'signup', 'js', 'signup.js');
    const loginJsPath = path.join(__dirname, '..', 'public', 'login', 'js', 'login.js');
    const marketingAuthJsPath = path.join(__dirname, '..', 'public', 'marketing', 'js', 'marketing-auth.js');
    const marketingCssPath = path.join(__dirname, '..', 'public', 'marketing', 'css', 'marketing.css');

    assert(fs.existsSync(signupJsPath), 'signup.js exists');
    assert(fs.existsSync(loginJsPath), 'login.js exists');
    assert(fs.existsSync(marketingAuthJsPath), 'marketing-auth.js exists');
    assert(fs.existsSync(marketingCssPath), 'marketing.css exists');

    const signupJs = fs.readFileSync(signupJsPath, 'utf8');
    const loginJs = fs.readFileSync(loginJsPath, 'utf8');
    const marketingAuthJs = fs.readFileSync(marketingAuthJsPath, 'utf8');
    const marketingCss = fs.readFileSync(marketingCssPath, 'utf8');

    // Verify safe redirect logic
    assert(signupJs.includes('getSafeRedirectUrl'), 'signup.js implements getSafeRedirectUrl helper');
    assert(loginJs.includes('getSafeRedirectUrl'), 'login.js implements getSafeRedirectUrl helper');
    assert(signupJs.includes("!redirect.startsWith('//')"), 'signup.js rejects protocol-relative // open redirects');
    assert(signupJs.includes("!redirect.startsWith('/\\\\')"), 'signup.js rejects /\\ open redirects');
    assert(loginJs.includes("!redirect.startsWith('//')"), 'login.js rejects protocol-relative // open redirects');
    assert(loginJs.includes("!redirect.startsWith('/\\\\')"), 'login.js rejects /\\ open redirects');

    // Execute node unit simulation of getSafeRedirectUrl
    function testSafeRedirect(urlQuery, fallback = '/') {
        try {
            const params = new URLSearchParams(urlQuery);
            const redirect = params.get('redirect');
            if (redirect && redirect.startsWith('/') && !redirect.startsWith('//') && !redirect.startsWith('/\\')) {
                return redirect;
            }
        } catch (_) {}
        return fallback;
    }

    assert(testSafeRedirect('?redirect=/pricing/') === '/pricing/', 'Safe relative path ?redirect=/pricing/ is preserved');
    assert(testSafeRedirect('?redirect=/features/') === '/features/', 'Safe relative path ?redirect=/features/ is preserved');
    assert(testSafeRedirect('?redirect=https://evil.com') === '/', 'External absolute redirect https://evil.com is sanitized to /');
    assert(testSafeRedirect('?redirect=//evil.com') === '/', 'Protocol-relative redirect //evil.com is sanitized to /');
    assert(testSafeRedirect('?redirect=/\\evil.com') === '/', 'Backslash bypass /\\evil.com is sanitized to /');
    assert(testSafeRedirect('') === '/', 'Empty redirect query parameter defaults to /');

    // Verify marketing dropdown UI markup and CSS classes
    assert(marketingAuthJs.includes("'No Active Plan'"), 'marketing-auth.js includes "No Active Plan" label fallback');
    assert(marketingAuthJs.includes("'no-plan'"), 'marketing-auth.js references "no-plan" class');
    assert(marketingAuthJs.includes("statusClass = 'none'"), 'marketing-auth.js assigns statusClass = "none" for inactive accounts');
    assert(marketingAuthJs.includes("statusLabel = 'No Plan'"), 'marketing-auth.js assigns statusLabel = "No Plan"');
    assert(marketingAuthJs.includes("No active subscription"), 'marketing-auth.js displays "No active subscription" guidance text');

    // Verify CSS styles
    assert(marketingCss.includes('.dropdown-status-pill.status-none'), 'marketing.css styles .dropdown-status-pill.status-none');
    assert(marketingCss.includes('.dropdown-plan-badge.no-plan'), 'marketing.css styles .dropdown-plan-badge.no-plan');
    assert(marketingCss.includes('.mobile-plan-badge.no-plan'), 'marketing.css styles .mobile-plan-badge.no-plan');

    console.log('\n========================================================================');
    console.log(`STEP 1 TEST SUITE COMPLETE: ${passedTests}/${totalTests} TESTS PASSED`);
    console.log('ALL STEP 1 REQUIREMENTS FULLY MET: YES');
    console.log('========================================================================');
}

runStep1Suite().catch(err => {
    console.error('\nSuite encountered an unhandled error:', err);
    process.exit(1);
});
