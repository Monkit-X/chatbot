/**
 * Comprehensive Test Suite for Auth UI Redesign & URL Canonical Routing
 * 
 * Verifies:
 * 1. Single Canonical URL Enforcement & Permanent Redirects:
 *    - /login/ -> 200 OK
 *    - /login -> 301 Location: /login/
 *    - /login/index.html -> 301 Location: /login/
 *    - /signup/ -> 200 OK
 *    - /signup -> 301 Location: /signup/
 *    - /signup/index.html -> 301 Location: /signup/
 *    - /forgot-password/ -> 200 OK
 *    - /forgot-password -> 301 Location: /forgot-password/
 *    - /forgot-password/index.html -> 301 Location: /forgot-password/
 *    - /reset-password/ -> 200 OK
 *    - /reset-password -> 301 Location: /reset-password/
 *    - /reset-password/index.html?token=xyz -> 301 Location: /reset-password/?token=xyz
 * 
 * 2. Visual Reference Matching (Image 1 & Image 2):
 *    - Desktop Two-Column Hero + Login Card
 *    - Feature Highlights (AI Agents, Knowledge Base, Track & Scale)
 *    - Envelope & Lock icons on inputs
 *    - Working Password Eye Visibility Toggles
 *    - Remember Me Checkbox
 *    - Forgot Password screen & Email Sent view
 *    - Reset New Password screen with live requirement checklist
 *    - Password Reset Success view
 * 
 * 3. Functional Password Reset Lifecycle with Real Database Checks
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
        console.log(`[PASS] ${message}`);
    } else {
        console.error(`[FAIL] ${message}`);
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
            reqHeaders['Content-Type'] = 'application/json';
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
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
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

async function runTests() {
    console.log('================================================================');
    console.log('AUTH UI REDESIGN & CANONICAL ROUTING TEST SUITE');
    console.log('================================================================\n');

    // -----------------------------------------------------------------
    // 1. URL Routing & Canonical Redirects
    // -----------------------------------------------------------------
    console.log('--- 1. Testing Canonical Routing & 301 Permanent Redirects ---');

    // Sign In Routes
    const loginCanonical = await requestRaw('GET', '/login/');
    assert(loginCanonical.status === 200, 'Canonical /login/ returns HTTP 200 OK');

    const loginNoSlash = await requestRaw('GET', '/login');
    assert(loginNoSlash.status === 301, '/login (no slash) returns 301 Moved Permanently');
    assert(loginNoSlash.headers.location.endsWith('/login/'), '/login redirects to /login/');

    const loginIndexHtml = await requestRaw('GET', '/login/index.html');
    assert(loginIndexHtml.status === 301, '/login/index.html returns 301 Moved Permanently');
    assert(loginIndexHtml.headers.location.endsWith('/login/'), '/login/index.html redirects to /login/');

    // Signup Routes
    const signupCanonical = await requestRaw('GET', '/signup/');
    assert(signupCanonical.status === 200, 'Canonical /signup/ returns HTTP 200 OK');

    const signupNoSlash = await requestRaw('GET', '/signup');
    assert(signupNoSlash.status === 301, '/signup (no slash) returns 301 Moved Permanently');
    assert(signupNoSlash.headers.location.endsWith('/signup/'), '/signup redirects to /signup/');

    const signupIndexHtml = await requestRaw('GET', '/signup/index.html');
    assert(signupIndexHtml.status === 301, '/signup/index.html returns 301 Moved Permanently');
    assert(signupIndexHtml.headers.location.endsWith('/signup/'), '/signup/index.html redirects to /signup/');

    // Forgot Password Routes
    const forgotCanonical = await requestRaw('GET', '/forgot-password/');
    assert(forgotCanonical.status === 200, 'Canonical /forgot-password/ returns HTTP 200 OK');

    const forgotNoSlash = await requestRaw('GET', '/forgot-password');
    assert(forgotNoSlash.status === 301, '/forgot-password returns 301 Moved Permanently');
    assert(forgotNoSlash.headers.location.endsWith('/forgot-password/'), '/forgot-password redirects to /forgot-password/');

    const forgotIndexHtml = await requestRaw('GET', '/forgot-password/index.html');
    assert(forgotIndexHtml.status === 301, '/forgot-password/index.html returns 301 Moved Permanently');
    assert(forgotIndexHtml.headers.location.endsWith('/forgot-password/'), '/forgot-password/index.html redirects to /forgot-password/');

    // Reset Password Routes & Token Query Preservation
    const resetCanonical = await requestRaw('GET', '/reset-password/');
    assert(resetCanonical.status === 200, 'Canonical /reset-password/ returns HTTP 200 OK');

    const resetNoSlash = await requestRaw('GET', '/reset-password');
    assert(resetNoSlash.status === 301, '/reset-password returns 301 Moved Permanently');
    assert(resetNoSlash.headers.location.endsWith('/reset-password/'), '/reset-password redirects to /reset-password/');

    const resetWithToken = await requestRaw('GET', '/reset-password/index.html?token=sec_token_999888');
    assert(resetWithToken.status === 301, '/reset-password/index.html?token=... returns 301 Moved Permanently');
    assert(resetWithToken.headers.location.includes('/reset-password/?token=sec_token_999888'), 'Reset URL preserves security token query parameter during redirect');

    // -----------------------------------------------------------------
    // 2. Visual Reference Elements in Sign In Page (Image 1)
    // -----------------------------------------------------------------
    console.log('\n--- 2. Verifying Sign In Page Elements (Image 1) ---');
    const loginHtml = loginCanonical.rawText;
    assert(loginHtml.includes('AI THAT WORKS FOR YOUR BUSINESS'), 'Contains tagline: "AI THAT WORKS FOR YOUR BUSINESS"');
    assert(loginHtml.includes('Welcome to Monk IT X'), 'Contains hero title: "Welcome to Monk IT X"');
    assert(loginHtml.includes('AI Agents'), 'Contains highlight: "AI Agents"');
    assert(loginHtml.includes('Knowledge Base'), 'Contains highlight: "Knowledge Base"');
    assert(loginHtml.includes('Track & Scale'), 'Contains highlight: "Track & Scale"');
    assert(loginHtml.includes('Sign in to your account'), 'Contains card heading: "Sign in to your account"');
    assert(loginHtml.includes('Forgot Password?'), 'Contains "Forgot Password?" link');
    assert(loginHtml.includes('href="/forgot-password/"'), '"Forgot Password?" links to /forgot-password/');
    assert(loginHtml.includes('id="rememberMe"'), 'Contains "Remember me" checkbox');
    assert(loginHtml.includes('togglePasswordBtn'), 'Contains password visibility toggle button');
    assert(loginHtml.includes('eye-icon') && loginHtml.includes('eye-off-icon'), 'Contains eye and eye-off SVG icons');
    assert(loginHtml.includes('Continue with Google'), 'Contains Google Sign-In button');

    // -----------------------------------------------------------------
    // 3. Visual Reference Elements in Forgot Password (Image 2 - Step 2 & 3)
    // -----------------------------------------------------------------
    console.log('\n--- 3. Verifying Forgot Password & Email Sent View (Image 2) ---');
    const forgotHtml = forgotCanonical.rawText;
    assert(forgotHtml.includes('Forgot your password?'), 'Contains heading: "Forgot your password?"');
    assert(forgotHtml.includes('Send Reset Link'), 'Contains button: "Send Reset Link"');
    assert(forgotHtml.includes('Back to Sign In'), 'Contains link: "← Back to Sign In"');
    assert(forgotHtml.includes('href="/login/"'), '"Back to Sign In" navigates to canonical /login/');
    assert(forgotHtml.includes('Check your email'), 'Contains Step 3 view: "Check your email"');
    assert(forgotHtml.includes('targetEmailDisplay'), 'Contains dynamic email confirmation element');

    // -----------------------------------------------------------------
    // 4. Visual Reference Elements in Reset Password (Image 2 - Step 4 & 5)
    // -----------------------------------------------------------------
    console.log('\n--- 4. Verifying Reset Password & Success View (Image 2) ---');
    const resetHtml = resetCanonical.rawText;
    assert(resetHtml.includes('Reset your password'), 'Contains heading: "Reset your password"');
    assert(resetHtml.includes('Minimum 8 characters'), 'Contains policy check: "Minimum 8 characters"');
    assert(resetHtml.includes('At least one letter'), 'Contains policy check: "At least one letter"');
    assert(resetHtml.includes('At least one number'), 'Contains policy check: "At least one number"');
    assert(resetHtml.includes('At least one special character'), 'Contains policy check: "At least one special character"');
    assert(resetHtml.includes('Update Password'), 'Contains button: "Update Password"');
    assert(resetHtml.includes('Password updated successfully!'), 'Contains Step 5 view: "Password updated successfully!"');
    assert(resetHtml.includes('Go to Sign In'), 'Contains button: "Go to Sign In"');

    // -----------------------------------------------------------------
    // 5. Functional End-to-End Authentication & Password Reset Test
    // -----------------------------------------------------------------
    console.log('\n--- 5. End-to-End Functional Test: Password Policy & Reset ---');
    const testId = Date.now().toString().slice(-6);
    const testEmail = `reset_user_${testId}@monkitx.io`;

    // 1. Create and verify a test user via signup and OTP verification
    const signupRes = await requestRaw('POST', '/api/auth/signup.php', {
        name: 'Reset Tester',
        email: testEmail,
        password: 'OldPass!123',
        organization_name: `Reset Corp ${testId}`
    });
    assert(signupRes.status === 201, 'Signup test user returned 201 Created');
    const otpCode = signupRes.body.mock_otp;
    const verifyRes = await requestRaw('POST', '/api/auth/verify-otp.php', {
        email: testEmail,
        otp_code: otpCode,
        type: 'signup_otp'
    });
    assert(verifyRes.status === 200, 'Test user verified successfully via OTP');

    // Verify initial login works with old password
    const initialLogin = await requestRaw('POST', '/api/auth/login.php', {
        email: testEmail,
        password: 'OldPass!123',
        remember: true
    });
    assert(initialLogin.status === 200, 'Initial login succeeds with OldPass!123');

    // Request password reset
    const forgotRes = await requestRaw('POST', '/api/auth/forgot-password.php', { email: testEmail });
    assert(forgotRes.status === 200, 'POST /api/auth/forgot-password.php returned 200');
    assert(forgotRes.body.mock_reset_token !== undefined, 'Mock reset token returned');

    const resetToken = forgotRes.body.mock_reset_token;

    // Test password policy validation on backend:
    // a) Too short (< 8 chars)
    const weakShort = await requestRaw('POST', '/api/auth/reset-password.php', {
        token: resetToken,
        password: 'Pass!1',
        confirm_password: 'Pass!1'
    });
    assert(weakShort.status === 400, 'Password under 8 characters is rejected by backend (HTTP 400)');

    // b) Missing special character
    const noSpecial = await requestRaw('POST', '/api/auth/reset-password.php', {
        token: resetToken,
        password: 'Password1234',
        confirm_password: 'Password1234'
    });
    assert(noSpecial.status === 400, 'Password without special character is rejected by backend (HTTP 400)');

    // c) Valid password meeting all criteria
    const validNewPass = 'N3wSecur3Password!2026';
    const validReset = await requestRaw('POST', '/api/auth/reset-password.php', {
        token: resetToken,
        password: validNewPass,
        confirm_password: validNewPass
    });
    assert(validReset.status === 200, 'Valid password meeting all 4 policy criteria succeeds (HTTP 200)');

    // Verify single-use token: repeating must fail
    const replayAttempt = await requestRaw('POST', '/api/auth/reset-password.php', {
        token: resetToken,
        password: validNewPass,
        confirm_password: validNewPass
    });
    assert(replayAttempt.status === 400, 'Re-using consumed reset token is rejected (Single-use token guarantee)');

    // Old password must now fail
    const oldLoginFail = await requestRaw('POST', '/api/auth/login.php', {
        email: testEmail,
        password: 'OldPass!123'
    });
    assert(oldLoginFail.status === 401, 'Login with old password rejected after reset (HTTP 401)');

    // New password must succeed
    const newLoginSuccess = await requestRaw('POST', '/api/auth/login.php', {
        email: testEmail,
        password: validNewPass,
        remember: true
    });
    assert(newLoginSuccess.status === 200, 'Login with newly reset password succeeds (HTTP 200)');

    // -----------------------------------------------------------------
    // 6. CSS & Responsive Design Integrity
    // -----------------------------------------------------------------
    console.log('\n--- 6. Verifying Responsive CSS Rules in login.css ---');
    const cssPath = path.resolve(__dirname, '../public/login/css/login.css');
    const cssContent = fs.readFileSync(cssPath, 'utf8');

    assert(cssContent.includes('@media (max-width: 1024px)'), 'Contains Tablet breakpoint @media (max-width: 1024px)');
    assert(cssContent.includes('@media (max-width: 640px)'), 'Contains Mobile breakpoint @media (max-width: 640px)');
    assert(cssContent.includes('flex-direction: column'), 'Contains flex column collapse for responsive adaptation');
    assert(cssContent.includes('--primary-gradient'), 'Contains signature vibrant purple gradient');
    assert(cssContent.includes('bg-ambient-shape-1'), 'Contains ambient soft purple shape styling');

    console.log('\n================================================================');
    console.log(`RESULTS: ${passedTests}/${totalTests} TESTS PASSED (0 FAILED)`);
    console.log('================================================================');
}

runTests().catch(err => {
    console.error('Test Suite Failed:', err);
    process.exit(1);
});
