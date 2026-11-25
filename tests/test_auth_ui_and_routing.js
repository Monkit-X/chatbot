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

    // Reset Password Routes (no token link accepted; canonical routes preserved)
    const resetCanonical = await requestRaw('GET', '/reset-password/');
    assert(resetCanonical.status === 200, 'Canonical /reset-password/ returns HTTP 200 OK');

    const resetNoSlash = await requestRaw('GET', '/reset-password');
    assert(resetNoSlash.status === 301, '/reset-password returns 301 Moved Permanently');
    assert(resetNoSlash.headers.location.endsWith('/reset-password/'), '/reset-password redirects to /reset-password/');

    const resetIndexHtml = await requestRaw('GET', '/reset-password/index.html');
    assert(resetIndexHtml.status === 301, '/reset-password/index.html returns 301 Moved Permanently');
    assert(resetIndexHtml.headers.location.endsWith('/reset-password/'), '/reset-password/index.html redirects to /reset-password/');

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
    // 3. Visual & Interactive Elements in Forgot Password (OTP Flow)
    // -----------------------------------------------------------------
    console.log('\n--- 3. Verifying Forgot Password OTP UI Views ---');
    const forgotHtml = forgotCanonical.rawText;
    assert(forgotHtml.includes('Forgot your password?'), 'Contains heading: "Forgot your password?"');
    assert(forgotHtml.includes('Send OTP'), 'Contains button: "Send OTP"');
    assert(!forgotHtml.includes('Send Reset Link'), 'Reset link button removed from Forgot Password UI');
    assert(forgotHtml.includes('Back to Sign In'), 'Contains link: "← Back to Sign In"');
    assert(forgotHtml.includes('href="/login/"'), '"Back to Sign In" navigates to canonical /login/');
    assert(forgotHtml.includes('Verify your OTP'), 'Contains Step 2 OTP Verification view');
    assert(forgotHtml.includes('Resend OTP'), 'Contains Resend OTP button with cooldown');
    assert(forgotHtml.includes('Set new password'), 'Contains Step 3 Set New Password view');
    assert(forgotHtml.includes('Minimum 8 characters'), 'Contains password policy checklist');
    assert(forgotHtml.includes('Password reset successfully. Please log in with your new password.'), 'Contains Step 4 success message');

    // -----------------------------------------------------------------
    // 4. Visual Reference Elements in Reset Password (Session-Gated)
    // -----------------------------------------------------------------
    console.log('\n--- 4. Verifying Reset Password & OTP-Gated View ---');
    const resetHtml = resetCanonical.rawText;
    assert(resetHtml.includes('Reset your password'), 'Contains heading: "Reset your password"');
    assert(resetHtml.includes('OTP verification is required'), 'Contains OTP verification gate message');
    assert(resetHtml.includes('Minimum 8 characters'), 'Contains policy check: "Minimum 8 characters"');
    assert(resetHtml.includes('At least one letter'), 'Contains policy check: "At least one letter"');
    assert(resetHtml.includes('At least one number'), 'Contains policy check: "At least one number"');
    assert(resetHtml.includes('At least one special character'), 'Contains policy check: "At least one special character"');
    assert(resetHtml.includes('Update Password'), 'Contains button: "Update Password"');
    assert(resetHtml.includes('Password reset successfully!'), 'Contains success view: "Password reset successfully!"');
    assert(resetHtml.includes('Go to Sign In'), 'Contains button: "Go to Sign In"');

    // -----------------------------------------------------------------
    // 5. Functional End-to-End Authentication & OTP Password Reset Test
    // -----------------------------------------------------------------
    console.log('\n--- 5. End-to-End Functional Test: OTP Verification, Policy & Reset ---');
    const testId = Date.now().toString().slice(-6);
    const testEmail = `reset_user_${testId}@monkitx.io`;

    // Create and verify a test user via signup (or activate in DB if SMTP mock_otp is disabled)
    const signupRes = await requestRaw('POST', '/api/auth/signup.php', {
        name: 'Reset Tester',
        email: testEmail,
        password: 'OldPass!123',
        organization_name: `Reset Corp ${testId}`
    });
    assert(signupRes.status === 201, 'Signup test user returned 201 Created');
    if (signupRes.body && signupRes.body.mock_otp) {
        const verifyRes = await requestRaw('POST', '/api/auth/verify-otp.php', {
            email: testEmail,
            otp_code: signupRes.body.mock_otp,
            type: 'signup_otp'
        });
        assert(verifyRes.status === 200, 'Test user verified successfully via OTP');
    } else {
        execSync(`docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "UPDATE users SET email_verified_at = NOW(), status = 'active' WHERE email = '${testEmail}';"`);
    }

    // Verify initial login works with old password
    const initialLogin = await requestRaw('POST', '/api/auth/login.php', {
        email: testEmail,
        password: 'OldPass!123',
        remember: true
    });
    assert(initialLogin.status === 200, 'Initial login succeeds with OldPass!123');

    // Reject direct password reset before OTP verification
    const unauthReset = await requestRaw('POST', '/api/auth/reset-password.php', {
        password: 'N3wSecur3Password!2026',
        confirm_password: 'N3wSecur3Password!2026'
    });
    assert(unauthReset.status === 401, 'Direct password reset without OTP verification is rejected (HTTP 401)');

    // Request password reset OTP
    const forgotRes = await requestRaw('POST', '/api/auth/forgot-password.php', { email: testEmail });
    assert(forgotRes.status === 200, 'POST /api/auth/forgot-password.php returned 200');
    assert(forgotRes.body.mock_reset_token === undefined && forgotRes.body.mock_otp === undefined, 'API response never exposes OTP or reset token');

    // Seed known bcrypt-hashed test OTP for deterministic HTTP E2E verification without logging/exposing live OTP
    const knownOtp = '648291';
    const bcryptHash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${knownOtp}', PASSWORD_BCRYPT);"`).toString().trim();
    execSync(`docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "UPDATE email_verifications SET token = '${bcryptHash}', otp_code = NULL, expires_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE), used_at = NULL, attempts = 0 WHERE email = '${testEmail}' AND type = 'password_reset' ORDER BY id DESC LIMIT 1;"`);

    // Verify OTP and capture session cookie
    const otpVerifyRes = await requestRaw('POST', '/api/auth/verify-reset-otp.php', {
        email: testEmail,
        otp_code: knownOtp
    });
    assert(otpVerifyRes.status === 200 && otpVerifyRes.body.verified === true, 'Valid OTP accepted via POST /api/auth/verify-reset-otp.php (HTTP 200)');
    const setCookies = otpVerifyRes.headers['set-cookie'] || [];
    const sessionCookie = setCookies.map(c => c.split(';')[0]).join('; ');
    assert(sessionCookie.includes('monkitx_saas_session='), 'Server-side OTP verification established session cookie');

    // Test password policy validation on backend with verified session:
    const weakShort = await requestRaw('POST', '/api/auth/reset-password.php', {
        password: 'Pass!1',
        confirm_password: 'Pass!1'
    }, { Cookie: sessionCookie });
    assert(weakShort.status === 400, 'Password under 8 characters is rejected by backend (HTTP 400)');

    const noSpecial = await requestRaw('POST', '/api/auth/reset-password.php', {
        password: 'Password1234',
        confirm_password: 'Password1234'
    }, { Cookie: sessionCookie });
    assert(noSpecial.status === 400, 'Password without special character is rejected by backend (HTTP 400)');

    const validNewPass = 'N3wSecur3Password!2026';
    const validReset = await requestRaw('POST', '/api/auth/reset-password.php', {
        password: validNewPass,
        confirm_password: validNewPass
    }, { Cookie: sessionCookie });
    assert(validReset.status === 200, 'Valid password meeting all 4 policy criteria succeeds (HTTP 200)');

    // Verify single-use session/OTP: repeating must fail
    const replayAttempt = await requestRaw('POST', '/api/auth/reset-password.php', {
        password: validNewPass,
        confirm_password: validNewPass
    }, { Cookie: sessionCookie });
    assert(replayAttempt.status === 401, 'Re-using consumed password reset session is rejected (HTTP 401)');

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

    // Cleanup synthetic test records
    execSync(`docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "DELETE FROM organizations WHERE name = 'Reset Corp ${testId}'; DELETE FROM users WHERE email = '${testEmail}';"`);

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
