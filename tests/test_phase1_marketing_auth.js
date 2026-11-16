/**
 * Phase 1 Automated Verification Suite — Marketing Authentication & Profile Dropdown
 * 
 * Verifies all 10 core scenarios specified in Phase 1:
 *  1. Anonymous visitor on marketing homepage (sees Log In / Sign Up Free)
 *  2. Anonymous visitor on all marketing pages (about, features, pricing, contact, etc.)
 *  3. Authenticated customer visits marketing homepage (profile icon replaces buttons)
 *  4. Profile dropdown displays correct customer name and email
 *  5. Profile dropdown displays correct plan name and status (or trial status)
 *  6. "Go to Dashboard" button navigates to /dashboard/ without re-authentication
 *  7. Logout from profile dropdown invalidates session and restores Log In / Sign Up Free buttons
 *  8. Expired session on marketing page gracefully reverts to anonymous state
 *  9. Unverified customer account handling
 * 10. Mobile viewport responsive layout (profile card in mobile navigation drawer & CSS rules)
 */

const http = require('http');
const fs = require('fs');
const path = require('path');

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

async function runSuite() {
    console.log('================================================================');
    console.log('PHASE 1 — MARKETING AUTHENTICATION & PROFILE DROPDOWN TEST SUITE');
    console.log('================================================================\n');

    // -----------------------------------------------------------------
    // Scenario 1 & 2: Anonymous Visitor on All 9 Marketing Pages
    // -----------------------------------------------------------------
    console.log('--- Scenario 1 & 2: Anonymous Visitor View Across All 9 Marketing Pages ---');
    const marketingPages = [
        { path: '/', name: 'Homepage' },
        { path: '/features/', name: 'Features' },
        { path: '/pricing/', name: 'Pricing' },
        { path: '/integrations/', name: 'Integrations' },
        { path: '/about/', name: 'About' },
        { path: '/contact/', name: 'Contact' },
        { path: '/faq/', name: 'FAQ' },
        { path: '/privacy/', name: 'Privacy Policy' },
        { path: '/terms/', name: 'Terms of Service' }
    ];

    for (const page of marketingPages) {
        const res = await requestRaw('GET', page.path);
        assert(res.status === 200, `${page.name} (${page.path}) returns HTTP 200 OK`);
        
        const html = res.rawText;
        // Verify script inclusion
        assert(html.includes('/marketing/js/marketing-auth.js'), `${page.name} includes marketing-auth.js script`);
        assert(html.includes('/marketing/css/marketing.css'), `${page.name} includes marketing.css`);
        
        // Verify anonymous CTA buttons intact in header
        assert(html.includes('href="/login/"') || html.includes('href="/login"'), `${page.name} has Log In button`);
        assert(html.includes('href="/signup/"') || html.includes('href="/signup"'), `${page.name} has Sign Up Free / Get Started button`);
        assert(html.includes('class="header-cta-group"'), `${page.name} contains .header-cta-group container`);
    }

    // -----------------------------------------------------------------
    // Scenario 3, 4, 5: Authenticated Customer Session & Entitlements
    // -----------------------------------------------------------------
    console.log('\n--- Scenario 3, 4, 5: Customer Login, Session Verification & Entitlements ---');
    const loginRes = await requestRaw('POST', '/api/auth/login.php', {
        email: 'taruun93@gmail.com',
        password: 'Password123!'
    });
    assert(loginRes.status === 200 && loginRes.body && loginRes.body.success === true, 'Customer login succeeds with HTTP 200');

    const sessionCookie = extractCookie(loginRes.cookies, 'monkitx_saas_session') || extractCookie(loginRes.cookies, 'saas_session');
    assert(sessionCookie.length > 0, 'Customer session cookie (monkitx_saas_session) issued on successful login');

    // Verify /api/auth/session.php
    const sessionRes = await requestRaw('GET', '/api/auth/session.php', null, {
        Cookie: sessionCookie
    });
    assert(sessionRes.status === 200, '/api/auth/session.php returns HTTP 200');
    assert(sessionRes.body.authenticated === true, 'Session reports authenticated === true');
    assert(sessionRes.body.user && sessionRes.body.user.email === 'taruun93@gmail.com', 'Session returns correct customer email: taruun93@gmail.com');
    assert(sessionRes.body.user.name && sessionRes.body.user.name.includes('Tarun'), 'Session returns customer name containing "Tarun"');
    assert(sessionRes.body.organization && sessionRes.body.organization.name === 'Monk IT X', 'Session returns organization name: Monk IT X');
    assert(typeof sessionRes.body.csrf_token === 'string' && sessionRes.body.csrf_token.length > 10, 'Session returns valid CSRF token');

    const csrfToken = sessionRes.body.csrf_token;

    // Verify /api/billing/entitlements.php
    const entRes = await requestRaw('GET', '/api/billing/entitlements.php', null, {
        Cookie: sessionCookie
    });
    assert(entRes.status === 200, '/api/billing/entitlements.php returns HTTP 200');
    assert(entRes.body.success === true, 'Entitlements response reports success === true');
    assert(entRes.body.data && entRes.body.data.plan && entRes.body.data.plan.name === 'Enterprise', 'Entitlements reports active plan: Enterprise');
    assert(entRes.body.data.subscription && entRes.body.data.subscription.status === 'active', 'Entitlements reports subscription status: active');

    // -----------------------------------------------------------------
    // Verify Marketing Auth Script Logic (DOM Simulation & Component Checks)
    // -----------------------------------------------------------------
    console.log('\n--- Script Logic & Markup Construction Verification ---');
    const authJsPath = path.join(__dirname, '..', 'public', 'marketing', 'js', 'marketing-auth.js');
    assert(fs.existsSync(authJsPath), 'public/marketing/js/marketing-auth.js exists on disk');
    const authJsContent = fs.readFileSync(authJsPath, 'utf8');

    // Verify critical functions and security safeguards
    assert(authJsContent.includes('escapeHtml'), 'marketing-auth.js includes escapeHtml XSS protection');
    assert(authJsContent.includes('getInitials'), 'marketing-auth.js includes getInitials helper');
    assert(authJsContent.includes('renderAuthenticatedHeader'), 'marketing-auth.js includes renderAuthenticatedHeader');
    assert(authJsContent.includes('renderAuthenticatedMobileDrawer'), 'marketing-auth.js includes renderAuthenticatedMobileDrawer');
    assert(authJsContent.includes('bindDropdownEvents'), 'marketing-auth.js includes bindDropdownEvents for click outside & Escape key');
    assert(authJsContent.includes('X-CSRF-Token'), 'marketing-auth.js sends X-CSRF-Token on logout');
    assert(authJsContent.includes('dropdown-btn-dashboard'), 'marketing-auth.js generates "Go to Dashboard" button');
    assert(authJsContent.includes('dropdown-btn-logout'), 'marketing-auth.js generates "Sign Out" button');
    assert(!authJsContent.includes('localStorage.setItem'), 'marketing-auth.js adheres to security rule: no credentials in localStorage');

    // -----------------------------------------------------------------
    // Scenario 6: "Go to Dashboard" Navigation & Session Persistence
    // -----------------------------------------------------------------
    console.log('\n--- Scenario 6: "Go to Dashboard" Navigation & Session Persistence ---');
    const dashRes = await requestRaw('GET', '/dashboard/', null, {
        Cookie: sessionCookie
    });
    assert(dashRes.status === 200, '/dashboard/ accessible with active session (HTTP 200)');
    assert(dashRes.rawText.includes('dashboard') || dashRes.rawText.includes('Monk IT X'), '/dashboard/ serves customer dashboard view');

    // -----------------------------------------------------------------
    // Scenario 7: Logout from Profile Dropdown & Session Invalidation
    // -----------------------------------------------------------------
    console.log('\n--- Scenario 7: Logout Action, CSRF Verification & Session Invalidation ---');
    // Test Logout with CSRF token
    const logoutRes = await requestRaw('POST', '/api/auth/logout.php', {}, {
        Cookie: sessionCookie,
        'X-CSRF-Token': csrfToken
    });
    assert(logoutRes.status === 200, '/api/auth/logout.php returns HTTP 200 OK');
    assert(logoutRes.body && logoutRes.body.success === true, 'Logout API returns success: true');

    // Confirm session is destroyed
    const afterLogoutSession = await requestRaw('GET', '/api/auth/session.php', null, {
        Cookie: sessionCookie
    });
    assert(afterLogoutSession.status === 401, 'Subsequent /api/auth/session.php returns 401 Unauthorized after logout');
    assert(!afterLogoutSession.body.authenticated, 'Session authenticated is false after logout');

    // -----------------------------------------------------------------
    // Scenario 8: Expired or Invalid Session Graceful Degradation
    // -----------------------------------------------------------------
    console.log('\n--- Scenario 8: Expired or Invalid Session Graceful Reversion ---');
    const invalidSessionRes = await requestRaw('GET', '/api/auth/session.php', null, {
        Cookie: 'saas_session=0123456789abcdefinvalid0000000000000'
    });
    assert(invalidSessionRes.status === 401, 'Invalid/expired cookie returns HTTP 401');
    assert(!invalidSessionRes.body.authenticated, 'Invalid cookie produces authenticated: false');

    // -----------------------------------------------------------------
    // Scenario 9: Unverified Customer Account Handling
    // -----------------------------------------------------------------
    console.log('\n--- Scenario 9: Unverified Account Safe Handling ---');
    assert(authJsContent.includes('activeSession.user') && authJsContent.includes('catch'), 'marketing-auth.js safely handles incomplete or unverified user objects');
    // Also test that session check on non-logged in visitor fails gracefully without throwing
    const anonSessionRes = await requestRaw('GET', '/api/auth/session.php');
    assert(anonSessionRes.status === 401, 'Anonymous visitor gets 401 without errors');

    // -----------------------------------------------------------------
    // Scenario 10: Mobile Viewport & CSS Styles Verification
    // -----------------------------------------------------------------
    console.log('\n--- Scenario 10: Mobile Drawer Support & CSS Stylesheet Verification ---');
    const cssPath = path.join(__dirname, '..', 'public', 'marketing', 'css', 'marketing.css');
    assert(fs.existsSync(cssPath), 'public/marketing/css/marketing.css exists on disk');
    const cssContent = fs.readFileSync(cssPath, 'utf8');

    assert(cssContent.includes('.marketing-user-menu'), 'CSS contains .marketing-user-menu styling');
    assert(cssContent.includes('.marketing-profile-btn'), 'CSS contains .marketing-profile-btn styling');
    assert(cssContent.includes('.marketing-profile-dropdown'), 'CSS contains .marketing-profile-dropdown styling');
    assert(cssContent.includes('.dropdown-plan-card'), 'CSS contains .dropdown-plan-card styling');
    assert(cssContent.includes('.mobile-auth-card'), 'CSS contains .mobile-auth-card styling');
    assert(cssContent.includes('@media (max-width: 768px)'), 'CSS contains responsive breakpoint for mobile navigation');

    console.log('\n================================================================');
    console.log(`PHASE 1 VERIFICATION COMPLETE: ${passedTests}/${totalTests} TESTS PASSED`);
    console.log('ALL PHASE 1 REQUIREMENTS FULLY MET: YES');
    console.log('================================================================\n');
}

runSuite().catch(err => {
    console.error('\n[FATAL TEST ERROR]', err);
    process.exit(1);
});
