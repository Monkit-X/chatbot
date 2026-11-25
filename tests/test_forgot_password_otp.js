/**
 * Comprehensive Verification Suite: Forgot Password Email OTP Flow
 *
 * Tests all security, functional, and UI/API requirements:
 * 1. OTP generation, bcrypt hashed DB storage (zero plaintext OTPs), 5-min expiry, max 3 attempts.
 * 2. Non-enumerating confirmation response; zero OTPs/tokens returned in API or written to mail logs.
 * 3. Immediate resend cooldown (60s -> HTTP 429) & uniform cooldown on nonexistent emails.
 * 4. Wrong OTP attempt tracking (3 max) + automatic lockout on 3rd failed attempt.
 * 5. Expired OTP rejection (5-minute TTL).
 * 6. Unauthorized reset rejection before OTP verification (HTTP 401).
 * 7. Valid OTP verification -> single-use consumption -> server-side verified session state.
 * 8. Password matching & policy rules (length, letter, number, special char).
 * 9. Successful reset -> bcrypt password update -> cross-session invalidation (session_version) -> login with new password.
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

function request(method, pathUrl, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, BASE_URL);
        const reqHeaders = { Accept: 'application/json', ...headers };
        let bodyStr = null;
        if (body !== null) {
            bodyStr = typeof body === 'string' ? body : JSON.stringify(body);
            reqHeaders['Content-Type'] = 'application/json';
            reqHeaders['Content-Length'] = Buffer.byteLength(bodyStr);
        }

        const req = http.request(url, { method, headers: reqHeaders }, (res) => {
            let data = '';
            res.on('data', chunk => { data += chunk; });
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(data); } catch (_) { json = data; }
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    body: json,
                    rawText: data
                });
            });
        });

        req.on('error', reject);
        if (bodyStr !== null) req.write(bodyStr);
        req.end();
    });
}

function execMysql(sql) {
    const escaped = sql.replace(/"/g, '\\"');
    return execSync(`docker exec ai-chatbot-mysql-1 mysql -N -B -u chatbot_user -pchatbot_password chatbot -e "${escaped}"`, {
        encoding: 'utf8'
    }).trim();
}

function cookieFromHeaders(headers) {
    const setCookies = headers['set-cookie'] || [];
    return setCookies.map(c => c.split(';')[0]).join('; ');
}

function sha256(str) {
    return require('crypto').createHash('sha256').update(str).digest('hex');
}

async function runTests() {
    console.log('================================================================');
    console.log('FORGOT PASSWORD EMAIL OTP SECURITY & LIFECYCLE SUITE');
    console.log('================================================================\n');

    const runId = Date.now().toString().slice(-6) + '_' + Math.floor(Math.random() * 1000);
    const email = `otp_test_${runId}@monkitx-test.local`;
    const nonexistentEmail = `nonexistent_${runId}@monkitx-test.local`;
    const oldPass = 'InitialPass!2026';
    const newPass = 'UpdatedPass!2026';
    const mailLogPath = path.resolve(__dirname, '../storage/logs/mail.log');

    try {
        // 0. Provision isolated test user
        console.log('--- 0. Provisioning isolated test user ---');
        const signupRes = await request('POST', '/api/auth/signup.php', {
            name: 'OTP Reset Tester',
            email,
            password: oldPass,
            organization_name: `OTP Test Org ${runId}`
        });
        assert(signupRes.status === 201, 'Test user created (HTTP 201)');
        execMysql(`UPDATE users SET email_verified_at = NOW(), status = 'active' WHERE email = '${email}';`);

        // Clear any existing rate limits for clean run
        execMysql(`DELETE FROM rate_limits WHERE \`key\` LIKE 'forgot_pwd_%' OR \`key\` LIKE 'verify_reset_otp%';`);

        // Establish an existing logged-in session for cross-session invalidation test later
        const loginRes = await request('POST', '/api/auth/login.php', {
            email,
            password: oldPass
        });
        assert(loginRes.status === 200, 'Pre-reset login succeeds (HTTP 200)');
        const preResetCookie = cookieFromHeaders(loginRes.headers);
        const sessionCheckBefore = await request('GET', '/api/auth/session.php', null, { Cookie: preResetCookie });
        assert(sessionCheckBefore.status === 200 && sessionCheckBefore.body.authenticated === true, 'Existing session is active before reset');

        // 1. Step 1: Request OTP & Check Non-Enumeration + Hashed Storage + Cooldown
        console.log('\n--- 1. Testing OTP Generation, Hash Storage, Non-Enumeration & Cooldown ---');
        const logSizeBefore = fs.existsSync(mailLogPath) ? fs.statSync(mailLogPath).size : 0;

        const reqOtpExisting = await request('POST', '/api/auth/forgot-password.php', { email });
        assert(reqOtpExisting.status === 200 && reqOtpExisting.body.success === true, 'Forgot password returns HTTP 200 for existing user');
        assert(reqOtpExisting.body.message === 'If an account exists with this email, an OTP has been sent.', 'Returns non-enumerating confirmation message');
        assert(reqOtpExisting.body.mock_otp === undefined && reqOtpExisting.body.mock_reset_token === undefined, 'Never returns OTP or token in API response');
        assert(reqOtpExisting.body.expires_in_minutes === 5, 'Reports 5-minute OTP expiry');

        const reqOtpNonexistent = await request('POST', '/api/auth/forgot-password.php', { email: nonexistentEmail });
        assert(reqOtpNonexistent.status === 200 && reqOtpNonexistent.body.message === reqOtpExisting.body.message, 'Nonexistent email returns identical generic HTTP 200 confirmation');

        // Verify hashed storage & schema fields in DB
        const dbRow = execMysql(`SELECT COALESCE(otp_code, 'NULL'), token, max_attempts, TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM email_verifications WHERE email = '${email}' AND type = 'password_reset' ORDER BY id DESC LIMIT 1;`);
        const [storedOtpCode, storedTokenHash, storedMaxAttempts, ttlSec] = dbRow.split('\t');
        assert(storedOtpCode === 'NULL', 'Plaintext otp_code column is NULL');
        assert(storedTokenHash.startsWith('$2y$') && storedTokenHash.length === 60, 'OTP is stored as bcrypt hash in token column');
        assert(parseInt(storedMaxAttempts, 10) === 3, 'max_attempts is set to 3');
        assert(parseInt(ttlSec, 10) >= 240 && parseInt(ttlSec, 10) <= 305, `OTP expires in ~5 minutes (observed ${ttlSec}s)`);

        // Ensure mail logs never leaked a 6-digit OTP in newly appended bytes
        if (fs.existsSync(mailLogPath)) {
            const appended = fs.readFileSync(mailLogPath, 'utf8').slice(logSizeBefore);
            assert(!/\b\d{6}\b/.test(appended), 'Mail log contains zero plaintext 6-digit OTPs');
        }

        // Immediate resend cooldown (both existing and nonexistent get 429)
        const cooldownExisting = await request('POST', '/api/auth/forgot-password.php', { email });
        assert(cooldownExisting.status === 429 && cooldownExisting.body.cooldown_seconds > 0, 'Immediate OTP resend triggers 60s cooldown (HTTP 429)');
        const cooldownMissing = await request('POST', '/api/auth/forgot-password.php', { email: nonexistentEmail });
        assert(cooldownMissing.status === 429, 'Nonexistent email also triggers identical cooldown (HTTP 429, zero enumeration)');

        // 2. Step 2: Unauthorized Reset Gate & Wrong OTP Attempt Limits (Max 3)
        console.log('\n--- 2. Testing Reset Gate & Max 3 Incorrect OTP Attempts ---');
        const bypassReset = await request('POST', '/api/auth/reset-password.php', {
            password: newPass,
            confirm_password: newPass
        });
        assert(bypassReset.status === 401, 'Reset endpoint blocks requests prior to OTP verification (HTTP 401)');

        // Seed known bcrypt hash for deterministic attempt/expiry verification
        const otp1 = '194827';
        const otp1Hash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${otp1}', PASSWORD_BCRYPT);"`).toString().trim();
        execMysql(`UPDATE email_verifications SET token = '${otp1Hash}', attempts = 0, used_at = NULL, expires_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE) WHERE email = '${email}' AND type = 'password_reset' ORDER BY id DESC LIMIT 1;`);

        const fail1 = await request('POST', '/api/auth/verify-reset-otp.php', { email, otp_code: '000001' });
        assert(fail1.status === 400 && fail1.body.attempts_remaining === 2, '1st wrong OTP returns HTTP 400 with 2 attempts remaining');

        const fail2 = await request('POST', '/api/auth/verify-reset-otp.php', { email, otp_code: '000002' });
        assert(fail2.status === 400 && fail2.body.attempts_remaining === 1, '2nd wrong OTP returns HTTP 400 with 1 attempt remaining');

        const fail3 = await request('POST', '/api/auth/verify-reset-otp.php', { email, otp_code: '000003' });
        assert(fail3.status === 400 && fail3.body.attempts_remaining === 0, '3rd wrong OTP returns HTTP 400 with 0 attempts remaining (locked out)');

        // Even the formerly correct OTP must now fail because 3rd attempt invalidated the row
        const afterLock = await request('POST', '/api/auth/verify-reset-otp.php', { email, otp_code: otp1 });
        assert(afterLock.status === 400, 'Correct OTP rejected after 3 incorrect attempts exhausted');

        // 3. Expired OTP Rejection (5-minute TTL)
        console.log('\n--- 3. Testing Expired OTP Rejection ---');
        execMysql(`DELETE FROM rate_limits WHERE \`key\` = 'forgot_pwd_cd:${sha256(email)}';`);
        const resendRes = await request('POST', '/api/auth/forgot-password.php', { email });
        assert(resendRes.status === 200, 'Resend OTP succeeds after cooldown expires');

        const otp2 = '735192';
        const otp2Hash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${otp2}', PASSWORD_BCRYPT);"`).toString().trim();
        execMysql(`UPDATE email_verifications SET token = '${otp2Hash}', attempts = 0, used_at = NULL, expires_at = DATE_SUB(NOW(), INTERVAL 5 SECOND) WHERE email = '${email}' AND type = 'password_reset' ORDER BY id DESC LIMIT 1;`);

        const expiredAttempt = await request('POST', '/api/auth/verify-reset-otp.php', { email, otp_code: otp2 });
        assert(expiredAttempt.status === 400, 'Expired OTP (>5 min) is rejected with HTTP 400');

        // 4. Valid OTP Verification, Single-Use, Password Mismatch, Reset & Cross-Session Invalidation
        console.log('\n--- 4. Testing Valid OTP -> Password Validation -> Reset -> Session Invalidation ---');
        execMysql(`DELETE FROM rate_limits WHERE \`key\` = 'forgot_pwd_cd:${sha256(email)}';`);
        const reqFresh = await request('POST', '/api/auth/forgot-password.php', { email });
        assert(reqFresh.status === 200, 'Fresh OTP requested after expiry');

        const otp3 = '826405';
        const otp3Hash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${otp3}', PASSWORD_BCRYPT);"`).toString().trim();
        execMysql(`UPDATE email_verifications SET token = '${otp3Hash}', attempts = 0, used_at = NULL, expires_at = DATE_ADD(NOW(), INTERVAL 5 MINUTE) WHERE email = '${email}' AND type = 'password_reset' ORDER BY id DESC LIMIT 1;`);

        const verifyValid = await request('POST', '/api/auth/verify-reset-otp.php', { email, otp_code: otp3 });
        assert(verifyValid.status === 200 && verifyValid.body.verified === true, 'Valid OTP accepted and verified');
        const resetCookie = cookieFromHeaders(verifyValid.headers);
        assert(resetCookie.includes('monkitx_saas_session='), 'Server-side OTP-verified session cookie issued');

        // Replay same OTP must fail
        const replayOtp = await request('POST', '/api/auth/verify-reset-otp.php', { email, otp_code: otp3 });
        assert(replayOtp.status === 400, 'Same OTP cannot be verified twice (single-use enforced)');

        // GET reset-password session check
        const getValid = await request('GET', '/api/auth/reset-password.php', null, { Cookie: resetCookie });
        assert(getValid.status === 200 && getValid.body.valid === true, 'GET /api/auth/reset-password.php confirms active verified session');

        // Password mismatch must be rejected
        const mismatchRes = await request('POST', '/api/auth/reset-password.php', {
            password: newPass,
            confirm_password: 'DifferentPassword!99'
        }, { Cookie: resetCookie });
        assert(mismatchRes.status === 400, 'Mismatched confirmation password rejected (HTTP 400)');

        // Weak password must be rejected
        const weakRes = await request('POST', '/api/auth/reset-password.php', {
            password: 'weak',
            confirm_password: 'weak'
        }, { Cookie: resetCookie });
        assert(weakRes.status === 400, 'Weak password rejected (HTTP 400)');

        // Valid password reset
        const resetSuccess = await request('POST', '/api/auth/reset-password.php', {
            password: newPass,
            confirm_password: newPass
        }, { Cookie: resetCookie });
        assert(resetSuccess.status === 200 && resetSuccess.body.success === true, 'Password reset succeeded (HTTP 200)');
        assert(resetSuccess.body.message === 'Password reset successfully. Please log in with your new password.', 'Returns exact required success message');
        assert(resetSuccess.body.redirect === '/login/', 'Returns /login/ redirect target');

        // Reset session cannot be replayed
        const replayReset = await request('POST', '/api/auth/reset-password.php', {
            password: 'AnotherPass!2026',
            confirm_password: 'AnotherPass!2026'
        }, { Cookie: resetCookie });
        assert(replayReset.status === 401, 'Verification session invalidated after reset (replay blocked HTTP 401)');

        // Existing pre-reset session MUST be invalidated
        const sessionAfterReset = await request('GET', '/api/auth/session.php', null, { Cookie: preResetCookie });
        assert(sessionAfterReset.status === 401, 'Existing pre-reset authenticated session invalidated (HTTP 401)');

        // Old password fails, new password succeeds
        const oldLogin = await request('POST', '/api/auth/login.php', { email, password: oldPass });
        assert(oldLogin.status === 401, 'Old password rejected after reset (HTTP 401)');

        const newLogin = await request('POST', '/api/auth/login.php', { email, password: newPass });
        assert(newLogin.status === 200 && newLogin.body.success === true, 'New password login succeeds (HTTP 200)');

        console.log('\n================================================================');
        console.log(`RESULTS: ${passedTests}/${totalTests} TESTS PASSED (0 FAILED)`);
        console.log('================================================================');
    } finally {
        // Clean up synthetic test records and rate limits
        try {
            execMysql(`DELETE FROM email_verifications WHERE email IN ('${email}', '${nonexistentEmail}');`);
            execMysql(`DELETE FROM organizations WHERE name = 'OTP Test Org ${runId}';`);
            execMysql(`DELETE FROM users WHERE email = '${email}';`);
            execMysql(`DELETE FROM rate_limits WHERE \`key\` LIKE '%${sha256(email)}%' OR \`key\` LIKE '%${sha256(nonexistentEmail)}%';`);
        } catch (_) {}
    }
}

runTests().catch(err => {
    console.error('Suite failed:', err);
    process.exit(1);
});
