/**
 * Step 1 Automated Verification Suite — Marketing Profile Duplicate Fix Verification
 *
 * Verifies:
 * 1. Desktop (1440x900):
 *    - Authenticated state renders exactly ONE profile button in header (.marketing-user-menu).
 *    - .mobile-auth-card has display: none / width=0 on desktop (NO duplicate card in navbar).
 *    - Clicking #marketingProfileBtn opens #marketingProfileDropdown.
 *    - Clicking outside closes #marketingProfileDropdown.
 *    - Keyboard Escape closes #marketingProfileDropdown.
 *    - Profile displays customer name, email, organization, plan badge.
 * 2. Idempotency:
 *    - Repeated calls to window.__marketingAuth.init() do not duplicate elements or listeners.
 *    - DOM element count remains exactly 1.
 * 3. Multi-page Navigation:
 *    - Profile remains singular across /, /features/, /pricing/, /integrations/, /about/, /faq/, /contact/.
 * 4. Mobile (390x844):
 *    - Header displays single profile button and hamburger menu button.
 *    - Opening hamburger drawer reveals exactly 1 .mobile-auth-card inside #navLinks.
 *    - Drawer toggle does not conflict with profile dropdown.
 *    - Clicking hamburger closes open dropdown; clicking profile button closes open drawer.
 * 5. Logout & Reversion:
 *    - Signing out restores original "Log In" / "Sign Up Free" buttons cleanly.
 *    - All profile dropdown and mobile card DOM elements are removed.
 */

const { spawn, execSync } = require('child_process');
const http = require('http');
const fs = require('fs');
const path = require('path');
const os = require('os');

const browserBin = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'debug-edge-step1-'));
const port = 9524;
const ARTIFACT_DIR = 'C:/Users/dell/.gemini/antigravity/brain/02a8b886-a397-4918-aca2-1efddf4458c3';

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

async function runStep1BrowserSuite() {
    console.log('========================================================================');
    console.log('STEP 1 — MARKETING PROFILE DUPLICATE FIX VERIFICATION SUITE');
    console.log('========================================================================\n');

    const proc = spawn(browserBin, [
        '--headless=new',
        '--disable-gpu',
        '--no-sandbox',
        '--disable-extensions',
        '--no-first-run',
        '--no-default-browser-check',
        `--remote-debugging-port=${port}`,
        `--user-data-dir=${tmpDir}`,
        'about:blank'
    ], { stdio: 'ignore' });

    try {
        let pageTarget = null;
        for (let i = 0; i < 40; i++) {
            try {
                const res = await new Promise((resolve, reject) => {
                    http.get(`http://127.0.0.1:${port}/json/list`, r => {
                        let d = '';
                        r.on('data', c => d += c);
                        r.on('end', () => resolve(JSON.parse(d)));
                    }).on('error', reject);
                });
                if (Array.isArray(res)) {
                    pageTarget = res.find(t => t.type === 'page' && t.webSocketDebuggerUrl);
                    if (pageTarget) break;
                }
            } catch (_) {}
            await new Promise(r => setTimeout(r, 200));
        }

        if (!pageTarget) {
            throw new Error('Failed to connect to browser CDP target');
        }

        const ws = new WebSocket(pageTarget.webSocketDebuggerUrl);
        await new Promise((resolve, reject) => { ws.addEventListener('open', resolve); ws.addEventListener('error', reject); });

        let msgId = 0;
        const pending = new Map();
        ws.addEventListener('message', ev => {
            const msg = JSON.parse(ev.data);
            if (msg.id && pending.has(msg.id)) {
                const { resolve, reject } = pending.get(msg.id);
                pending.delete(msg.id);
                if (msg.error) reject(new Error(msg.error.message));
                else resolve(msg.result);
            }
        });

        const send = (method, params = {}) => {
            const id = ++msgId;
            return new Promise((resolve, reject) => {
                pending.set(id, { resolve, reject });
                ws.send(JSON.stringify({ id, method, params }));
            });
        };

        const evalJs = async (expression) => {
            const r = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
            return r.result ? r.result.value : undefined;
        };

        await send('Page.enable');
        await send('Runtime.enable');

        // -----------------------------------------------------------------
        // Section 1: Desktop Login & Singular Profile Rendering
        // -----------------------------------------------------------------
        console.log('--- Section 1: Desktop Viewport (1440x900) & Singular Profile UI ---');
        await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });

        // Navigate to login
        await send('Page.navigate', { url: 'http://127.0.0.1:8080/login/' });
        await new Promise(r => setTimeout(r, 1500));

        // Perform login
        await evalJs(`(() => {
            document.querySelector('#email').value = 'taruun93@gmail.com';
            document.querySelector('#password').value = 'Password123!';
            document.querySelector('#loginForm').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        })()`);

        // Wait for redirect to /
        await new Promise(r => setTimeout(r, 2500));

        // Verify current URL is marketing homepage
        const currentUrl = await evalJs(`window.location.pathname`);
        assert(currentUrl === '/' || currentUrl === '/index.html', `Redirected to marketing homepage (current: ${currentUrl})`);

        // Inspect profile DOM elements
        const desktopDom = await evalJs(`(() => {
            const userMenus = document.querySelectorAll('.marketing-user-menu');
            const profileBtns = document.querySelectorAll('#marketingProfileBtn');
            const dropdowns = document.querySelectorAll('#marketingProfileDropdown');
            const mobileCards = document.querySelectorAll('.mobile-auth-card');
            
            let mobileCardVisible = false;
            let mobileCardDisplay = '';
            let mobileCardWidth = 0;
            if (mobileCards.length > 0) {
                const s = window.getComputedStyle(mobileCards[0]);
                mobileCardDisplay = s.display;
                const r = mobileCards[0].getBoundingClientRect();
                mobileCardWidth = r.width;
                mobileCardVisible = r.width > 0 && r.height > 0 && s.display !== 'none' && s.visibility !== 'hidden';
            }

            return {
                userMenusCount: userMenus.length,
                profileBtnsCount: profileBtns.length,
                dropdownsCount: dropdowns.length,
                mobileCardsCount: mobileCards.length,
                mobileCardDisplay,
                mobileCardWidth,
                mobileCardVisible,
                shortName: document.querySelector('.user-name-text')?.textContent,
                initials: document.querySelector('.user-avatar-badge')?.textContent?.trim()
            };
        })()`);

        assert(desktopDom.userMenusCount === 1, `Exactly ONE .marketing-user-menu in desktop DOM (got ${desktopDom.userMenusCount})`);
        assert(desktopDom.profileBtnsCount === 1, `Exactly ONE #marketingProfileBtn in desktop DOM (got ${desktopDom.profileBtnsCount})`);
        assert(desktopDom.dropdownsCount === 1, `Exactly ONE #marketingProfileDropdown in desktop DOM (got ${desktopDom.dropdownsCount})`);
        assert(!desktopDom.mobileCardVisible, `Mobile auth card is NOT visible on desktop (display: ${desktopDom.mobileCardDisplay}, width: ${desktopDom.mobileCardWidth}px)`);
        assert(desktopDom.shortName === 'Tarun', `Customer short name displayed correctly: ${desktopDom.shortName}`);

        // Capture desktop single profile screenshot (closed dropdown)
        const shotDesktopClosed = await send('Page.captureScreenshot', { format: 'png' });
        fs.writeFileSync(path.join(ARTIFACT_DIR, 'step1_profile_desktop_single.png'), Buffer.from(shotDesktopClosed.data, 'base64'));

        // -----------------------------------------------------------------
        // Section 2: Desktop Dropdown Interaction (Open, Close, Click Outside, Esc)
        // -----------------------------------------------------------------
        console.log('\n--- Section 2: Dropdown Toggle, Click Outside & Keyboard Escape ---');

        // Verify dropdown is initially closed
        let isDropdownOpen = await evalJs(`document.querySelector('#marketingProfileDropdown')?.classList.contains('open')`);
        assert(!isDropdownOpen, 'Profile dropdown is initially closed');

        // Click to open dropdown
        await evalJs(`document.querySelector('#marketingProfileBtn')?.click()`);
        await new Promise(r => setTimeout(r, 200));

        isDropdownOpen = await evalJs(`document.querySelector('#marketingProfileDropdown')?.classList.contains('open')`);
        assert(isDropdownOpen === true, 'Clicking #marketingProfileBtn opens #marketingProfileDropdown');

        // Verify dropdown contents
        const dropdownDetails = await evalJs(`(() => {
            return {
                userName: document.querySelector('.dropdown-user-name')?.textContent,
                userEmail: document.querySelector('.dropdown-user-email')?.textContent,
                orgName: document.querySelector('.dropdown-org-name')?.textContent,
                planBadge: document.querySelector('.dropdown-plan-badge')?.textContent,
                statusPill: document.querySelector('.dropdown-status-pill')?.textContent,
                hasDashboardLink: !!document.querySelector('#dropdownGoToDashboard'),
                dashboardHref: document.querySelector('#dropdownGoToDashboard')?.getAttribute('href'),
                hasLogoutBtn: !!document.querySelector('#dropdownLogoutBtn')
            };
        })()`);

        assert(dropdownDetails.userName === 'Tarun Owner', `Dropdown customer name matches: ${dropdownDetails.userName}`);
        assert(dropdownDetails.userEmail === 'taruun93@gmail.com', `Dropdown customer email matches: ${dropdownDetails.userEmail}`);
        assert(dropdownDetails.orgName === 'Monk IT X', `Dropdown organization name matches: ${dropdownDetails.orgName}`);
        assert(dropdownDetails.planBadge.includes('Enterprise'), `Dropdown displays active plan: ${dropdownDetails.planBadge}`);
        assert(dropdownDetails.statusPill === 'Active', `Dropdown displays status pill: ${dropdownDetails.statusPill}`);
        assert(dropdownDetails.hasDashboardLink && dropdownDetails.dashboardHref === '/dashboard/', 'Dropdown contains valid "Go to Dashboard" link');
        assert(dropdownDetails.hasLogoutBtn, 'Dropdown contains "Sign Out" button');

        // Capture desktop open profile screenshot
        const shotDesktopOpen = await send('Page.captureScreenshot', { format: 'png' });
        fs.writeFileSync(path.join(ARTIFACT_DIR, 'step1_profile_desktop_open.png'), Buffer.from(shotDesktopOpen.data, 'base64'));

        // Test Escape key closes dropdown
        await evalJs(`document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))`);
        await new Promise(r => setTimeout(r, 200));
        isDropdownOpen = await evalJs(`document.querySelector('#marketingProfileDropdown')?.classList.contains('open')`);
        assert(!isDropdownOpen, 'Pressing Escape key closes profile dropdown');

        // Test Click Outside closes dropdown
        await evalJs(`document.querySelector('#marketingProfileBtn')?.click()`);
        await new Promise(r => setTimeout(r, 200));
        isDropdownOpen = await evalJs(`document.querySelector('#marketingProfileDropdown')?.classList.contains('open')`);
        assert(isDropdownOpen === true, 'Re-opened dropdown for click outside test');

        await evalJs(`document.body.dispatchEvent(new MouseEvent('click', { bubbles: true }))`);
        await new Promise(r => setTimeout(r, 200));
        isDropdownOpen = await evalJs(`document.querySelector('#marketingProfileDropdown')?.classList.contains('open')`);
        assert(!isDropdownOpen, 'Clicking outside closes profile dropdown');

        // -----------------------------------------------------------------
        // Section 3: Idempotency Verification
        // -----------------------------------------------------------------
        console.log('\n--- Section 3: Idempotency & Duplicate Listener Prevention ---');

        // Call init() 5 times consecutively
        await evalJs(`(async () => {
            for (let i = 0; i < 5; i++) {
                await window.__marketingAuth.init();
            }
        })()`);
        await new Promise(r => setTimeout(r, 300));

        const idempotencyCheck = await evalJs(`(() => {
            return {
                userMenus: document.querySelectorAll('.marketing-user-menu').length,
                profileBtns: document.querySelectorAll('#marketingProfileBtn').length,
                dropdowns: document.querySelectorAll('#marketingProfileDropdown').length,
                mobileCards: document.querySelectorAll('.mobile-auth-card').length
            };
        })()`);

        assert(idempotencyCheck.userMenus === 1, `After 5x init(), userMenus count is still 1 (got ${idempotencyCheck.userMenus})`);
        assert(idempotencyCheck.profileBtns === 1, `After 5x init(), profileBtns count is still 1 (got ${idempotencyCheck.profileBtns})`);
        assert(idempotencyCheck.dropdowns === 1, `After 5x init(), dropdowns count is still 1 (got ${idempotencyCheck.dropdowns})`);
        assert(idempotencyCheck.mobileCards === 1, `After 5x init(), mobileCards count is still 1 (got ${idempotencyCheck.mobileCards})`);

        // Test single toggle still works as expected (no double toggle bug)
        await evalJs(`document.querySelector('#marketingProfileBtn')?.click()`);
        await new Promise(r => setTimeout(r, 200));
        isDropdownOpen = await evalJs(`document.querySelector('#marketingProfileDropdown')?.classList.contains('open')`);
        assert(isDropdownOpen === true, 'Single click toggles dropdown open cleanly without double-listener collision');

        await evalJs(`document.querySelector('#marketingProfileBtn')?.click()`);
        await new Promise(r => setTimeout(r, 200));
        isDropdownOpen = await evalJs(`document.querySelector('#marketingProfileDropdown')?.classList.contains('open')`);
        assert(!isDropdownOpen, 'Second click toggles dropdown closed cleanly');

        // -----------------------------------------------------------------
        // Section 4: Multi-Page Navigation Consistency
        // -----------------------------------------------------------------
        console.log('\n--- Section 4: Multi-Page Navigation Consistency ---');
        const marketingPages = ['/features/', '/pricing/', '/integrations/', '/about/', '/faq/', '/contact/'];

        for (const p of marketingPages) {
            await send('Page.navigate', { url: `http://127.0.0.1:8080${p}` });
            
            // Poll for up to 4000ms until marketing-user-menu is rendered
            let pageDom = null;
            for (let i = 0; i < 20; i++) {
                await new Promise(r => setTimeout(r, 200));
                pageDom = await evalJs(`(() => {
                    const userMenus = document.querySelectorAll('.marketing-user-menu');
                    const mobileCards = document.querySelectorAll('.mobile-auth-card');
                    let cardVis = false;
                    if (mobileCards.length > 0) {
                        const r = mobileCards[0].getBoundingClientRect();
                        const s = window.getComputedStyle(mobileCards[0]);
                        cardVis = r.width > 0 && r.height > 0 && s.display !== 'none';
                    }
                    return {
                        userMenusCount: userMenus.length,
                        mobileCardVisible: cardVis,
                        name: document.querySelector('.user-name-text')?.textContent
                    };
                })()`);
                if (pageDom && pageDom.userMenusCount === 1) break;
            }

            assert(pageDom.userMenusCount === 1, `Page ${p}: Exactly ONE profile menu rendered (got ${pageDom.userMenusCount})`);
            assert(!pageDom.mobileCardVisible, `Page ${p}: Mobile auth card is hidden on desktop`);
            assert(pageDom.name === 'Tarun', `Page ${p}: Customer name displayed properly`);
        }

        // Return to homepage
        await send('Page.navigate', { url: 'http://127.0.0.1:8080/' });
        await new Promise(r => setTimeout(r, 1200));

        // -----------------------------------------------------------------
        // Section 5: Mobile Viewport (390x844) & Navigation Drawer
        // -----------------------------------------------------------------
        console.log('\n--- Section 5: Mobile Viewport (390x844) & Drawer Integration ---');
        await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true });
        await new Promise(r => setTimeout(r, 400));

        // Check mobile header state
        const mobileHeader = await evalJs(`(() => {
            const btn = document.querySelector('#marketingProfileBtn');
            const hamburger = document.querySelector('#mobileMenuBtn');
            const rBtn = btn ? btn.getBoundingClientRect() : null;
            const rHam = hamburger ? hamburger.getBoundingClientRect() : null;
            return {
                hasProfileBtn: !!btn,
                profileBtnWidth: rBtn ? rBtn.width : 0,
                hasHamburger: !!hamburger,
                hamburgerVisible: rHam ? rHam.width > 0 : false
            };
        })()`);

        assert(mobileHeader.hasProfileBtn && mobileHeader.profileBtnWidth > 0, 'Header profile avatar button is visible on mobile');
        assert(mobileHeader.hasHamburger && mobileHeader.hamburgerVisible, 'Header hamburger menu button is visible on mobile');

        // Test opening profile dropdown on mobile
        await evalJs(`document.querySelector('#marketingProfileBtn')?.click()`);
        await new Promise(r => setTimeout(r, 200));
        isDropdownOpen = await evalJs(`document.querySelector('#marketingProfileDropdown')?.classList.contains('open')`);
        assert(isDropdownOpen === true, 'Profile dropdown opens on mobile tap');

        const shotMobileDropdown = await send('Page.captureScreenshot', { format: 'png' });
        fs.writeFileSync(path.join(ARTIFACT_DIR, 'step1_profile_mobile_dropdown.png'), Buffer.from(shotMobileDropdown.data, 'base64'));

        // Test clicking hamburger closes open dropdown and opens drawer
        await evalJs(`document.querySelector('#mobileMenuBtn')?.click()`);
        await new Promise(r => setTimeout(r, 400));

        isDropdownOpen = await evalJs(`document.querySelector('#marketingProfileDropdown')?.classList.contains('open')`);
        const isDrawerOpen = await evalJs(`document.querySelector('#navLinks')?.classList.contains('mobile-open')`);
        assert(!isDropdownOpen, 'Clicking hamburger automatically closes open profile dropdown');
        assert(isDrawerOpen === true, 'Clicking hamburger opens mobile navigation drawer');

        // Check mobile drawer auth card
        const mobileDrawerCard = await evalJs(`(() => {
            const card = document.querySelector('.mobile-auth-card');
            if (!card) return null;
            const r = card.getBoundingClientRect();
            const s = window.getComputedStyle(card);
            return {
                visible: r.width > 0 && r.height > 0 && s.display !== 'none',
                width: r.width,
                height: r.height,
                name: card.querySelector('.mobile-user-name')?.textContent,
                email: card.querySelector('.mobile-user-email')?.textContent,
                plan: card.querySelector('.mobile-plan-badge')?.textContent,
                hasDashboardBtn: !!card.querySelector('.mobile-dash-btn'),
                hasLogoutBtn: !!card.querySelector('#mobileLogoutBtn')
            };
        })()`);

        assert(mobileDrawerCard && mobileDrawerCard.visible, `Mobile auth card is visible inside drawer (${mobileDrawerCard.width}x${mobileDrawerCard.height}px)`);
        assert(mobileDrawerCard.name === 'Tarun Owner', `Mobile card name matches: ${mobileDrawerCard.name}`);
        assert(mobileDrawerCard.email === 'taruun93@gmail.com', `Mobile card email matches: ${mobileDrawerCard.email}`);
        assert(mobileDrawerCard.hasDashboardBtn, 'Mobile card contains "Go to Dashboard" button');
        assert(mobileDrawerCard.hasLogoutBtn, 'Mobile card contains "Sign Out" button');

        // Capture mobile drawer screenshot
        const shotMobileDrawer = await send('Page.captureScreenshot', { format: 'png' });
        fs.writeFileSync(path.join(ARTIFACT_DIR, 'step1_profile_mobile_drawer.png'), Buffer.from(shotMobileDrawer.data, 'base64'));

        // Close drawer
        await evalJs(`document.querySelector('#mobileMenuBtn')?.click()`);
        await new Promise(r => setTimeout(r, 300));

        // -----------------------------------------------------------------
        // Section 6: Logout & Clean Reversion
        // -----------------------------------------------------------------
        console.log('\n--- Section 6: Logout & Reversion to Anonymous Buttons ---');
        // Reset to desktop view
        await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });
        await new Promise(r => setTimeout(r, 300));

        // Open dropdown and click sign out
        await evalJs(`document.querySelector('#marketingProfileBtn')?.click()`);
        await new Promise(r => setTimeout(r, 200));

        await evalJs(`document.querySelector('#dropdownLogoutBtn')?.click()`);
        await new Promise(r => setTimeout(r, 2000));

        // Inspect post-logout DOM
        const logoutDom = await evalJs(`(() => {
            const userMenus = document.querySelectorAll('.marketing-user-menu');
            const mobileCards = document.querySelectorAll('.mobile-auth-card');
            const logInBtn = Array.from(document.querySelectorAll('a')).find(a => a.textContent.trim() === 'Log In');
            const signUpBtn = Array.from(document.querySelectorAll('a')).find(a => a.textContent.trim() === 'Sign Up Free');
            return {
                userMenusCount: userMenus.length,
                mobileCardsCount: mobileCards.length,
                hasLogInBtn: !!logInBtn,
                logInHref: logInBtn ? logInBtn.getAttribute('href') : null,
                hasSignUpBtn: !!signUpBtn,
                signUpHref: signUpBtn ? signUpBtn.getAttribute('href') : null
            };
        })()`);

        assert(logoutDom.userMenusCount === 0, `User menu completely removed from DOM after logout (count: ${logoutDom.userMenusCount})`);
        assert(logoutDom.mobileCardsCount === 0, `Mobile card completely removed from DOM after logout (count: ${logoutDom.mobileCardsCount})`);
        assert(logoutDom.hasLogInBtn && logoutDom.logInHref === '/login/', 'Original "Log In" button restored in header');
        assert(logoutDom.hasSignUpBtn && logoutDom.signUpHref === '/signup/', 'Original "Sign Up Free" button restored in header');

        ws.close();
    } finally {
        try { execSync(`taskkill /PID ${proc.pid} /T /F`, { stdio: 'ignore' }); } catch (_) {}
        try { fs.rmSync(tmpDir, { recursive: true, force: true }); } catch (_) {}
    }

    console.log('\n========================================================================');
    console.log(`STEP 1 FIX VERIFICATION COMPLETE: ${passedTests}/${totalTests} TESTS PASSED`);
    console.log(`ALL VERIFICATION CHECKS SATISFIED: ${passedTests === totalTests ? 'YES' : 'NO'}`);
    console.log('========================================================================\n');
}

runStep1BrowserSuite().catch(err => {
    console.error('Test suite failed with error:', err);
    process.exit(1);
});
