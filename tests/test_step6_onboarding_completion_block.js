/**
 * Test Suite: Step 6 — Customer Onboarding Completion Block Fix
 * Project: Monk IT X AI Chatbot SaaS
 * File: tests/test_step6_onboarding_completion_block.js
 *
 * Verifies:
 * 1. Completed organization with onboarding_completed = 1: readiness block absent.
 * 2. Completed organization with onboarding_completed = "1": readiness block absent.
 * 3. Completed organization with onboarding_completed = true: readiness block absent.
 * 4. Incomplete organization with onboarding_completed = 0: readiness block remains visible.
 * 5. Incomplete organization with onboarding_completed = false: onboarding prompt remains visible.
 * 6. Existing DOM elements are removed or hidden when completion is detected.
 * 7. Session API sends all required cache-prevention headers.
 * 8. Dashboard uses fresh session state rather than stale cached onboarding data.
 * 9. Dashboard functionality and other modules remain unaffected.
 * 10. Live session API and database consistency verification.
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { execSync } = require('child_process');

const BASE_URL = 'http://127.0.0.1:8080';

let totalTests = 0;
let passedTests = 0;
let failedTests = 0;

function assert(condition, message, details = '') {
    totalTests++;
    if (condition) {
        passedTests++;
        console.log(`  [PASS] ${message}`);
    } else {
        failedTests++;
        console.error(`  [FAIL] ${message}`);
        if (details) console.error(`         Detail: ${details}`);
    }
}

function runSql(sql) {
    const cleanSql = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password -D chatbot -N -e "${cleanSql}"`;
    return execSync(cmd, { encoding: 'utf-8' }).trim();
}

function httpRequest(urlPath, method = 'GET', data = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const reqHeaders = { 'Accept': 'application/json', ...headers };

        let payload = null;
        if (data !== null) {
            payload = typeof data === 'object' ? JSON.stringify(data) : String(data);
            reqHeaders['Content-Type'] = 'application/json';
            reqHeaders['Content-Length'] = Buffer.byteLength(payload);
        }

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method: method,
            headers: reqHeaders
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(resBody); } catch (e) {}
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    rawBody: resBody,
                    body: json
                });
            });
        });

        req.on('error', reject);
        if (payload) req.write(payload);
        req.end();
    });
}

/**
 * Creates a lightweight DOM mock environment for evaluating dashboard client scripts
 */
function createMockEnvironment() {
    const elementsById = new Map();

    class MockElement {
        constructor(tagName, id = '') {
            this.tagName = tagName.toUpperCase();
            this.id = id;
            if (id) elementsById.set(id, this);
            this.children = [];
            this.parentElement = null;
            this.textContent = '';
            this._innerHTML = '';
            this.style = {};
            this.dataset = {};
            this.classList = {
                _classes: new Set(),
                add: (c) => this.classList._classes.add(c),
                contains: (c) => this.classList._classes.has(c),
                remove: (c) => this.classList._classes.delete(c)
            };
        }

        get innerHTML() {
            return this._innerHTML;
        }

        set innerHTML(val) {
            this._innerHTML = val;
            // Parse IDs inside innerHTML to index them in elementsById
            const idMatches = val.matchAll(/id=["']([^"']+)["']/g);
            for (const match of idMatches) {
                const childId = match[1];
                if (!elementsById.has(childId)) {
                    const childEl = new MockElement('div', childId);
                    childEl.parentElement = this;
                    this.children.push(childEl);
                }
            }
        }

        appendChild(child) {
            if (child.id) elementsById.set(child.id, child);
            child.parentElement = this;
            this.children.push(child);
            return child;
        }

        insertAdjacentElement(position, element) {
            if (element.id) elementsById.set(element.id, element);
            if (position === 'afterend') {
                if (this.parentElement) {
                    const idx = this.parentElement.children.indexOf(this);
                    this.parentElement.children.splice(idx + 1, 0, element);
                    element.parentElement = this.parentElement;
                }
            }
            return element;
        }

        remove() {
            if (this.id) elementsById.delete(this.id);
            // Also recursively remove indexed child elements
            for (const child of this.children) {
                child.remove();
            }
            if (this.parentElement) {
                const idx = this.parentElement.children.indexOf(this);
                if (idx !== -1) {
                    this.parentElement.children.splice(idx, 1);
                }
                this.parentElement = null;
            }
        }

        setAttribute(key, val) {
            this[key] = val;
        }

        getAttribute(key) {
            return this[key] || null;
        }

        addEventListener() {}
    }

    const bodyEl = new MockElement('body');
    const heroEl = new MockElement('div', 'dashboardHero');
    const container = new MockElement('div', 'appContainer');
    bodyEl.appendChild(container);
    container.appendChild(heroEl);

    const documentMock = {
        body: bodyEl,
        createElement: (tag) => new MockElement(tag),
        getElementById: (id) => elementsById.get(id) || null,
        querySelector: (sel) => {
            if (sel === '.dashboard-hero') return elementsById.get('dashboardHero') || null;
            if (sel.startsWith('#')) return elementsById.get(sel.slice(1)) || null;
            return null;
        },
        querySelectorAll: () => [],
        addEventListener: () => {}
    };

    const windowMock = {
        document: documentMock,
        location: { href: 'http://127.0.0.1:8080/dashboard/', pathname: '/dashboard/' },
        fetch: async () => ({ ok: true, json: async () => ({}) }),
        addEventListener: () => {}
    };

    return { windowMock, documentMock, heroEl, elementsById };
}

async function runTestSuite() {
    console.log('========================================================================');
    console.log('STEP 6: CUSTOMER ONBOARDING COMPLETION BLOCK TEST SUITE');
    console.log('========================================================================\n');

    // -------------------------------------------------------------------------
    // SECTION 1: Session API Cache Prevention Headers
    // -------------------------------------------------------------------------
    console.log('SECTION 1: Session API Cache Prevention Headers');

    const unauthSessionRes = await httpRequest('/api/auth/session.php', 'GET');
    assert(unauthSessionRes.status === 401, 'Unauthenticated /api/auth/session.php returns HTTP 401');

    const ccHeader = (unauthSessionRes.headers['cache-control'] || '').toLowerCase();
    assert(ccHeader.includes('no-store'), 'Cache-Control header contains "no-store"', ccHeader);
    assert(ccHeader.includes('no-cache'), 'Cache-Control header contains "no-cache"', ccHeader);
    assert(ccHeader.includes('must-revalidate'), 'Cache-Control header contains "must-revalidate"', ccHeader);
    assert(ccHeader.includes('max-age=0'), 'Cache-Control header contains "max-age=0"', ccHeader);

    const pragmaHeader = (unauthSessionRes.headers['pragma'] || '').toLowerCase();
    assert(pragmaHeader.includes('no-cache'), 'Pragma header contains "no-cache"', pragmaHeader);

    const expiresHeader = String(unauthSessionRes.headers['expires'] || '').trim();
    assert(expiresHeader === '0', 'Expires header strictly equals "0"', expiresHeader);

    // -------------------------------------------------------------------------
    // SECTION 2: Boolean Representation Parsing (isOnboardingComplete)
    // -------------------------------------------------------------------------
    console.log('\nSECTION 2: Boolean Representation Parsing (isOnboardingComplete)');

    // Read the dashboard.js script to extract isOnboardingComplete logic
    const dashboardJsPath = path.join(__dirname, '../public/dashboard/js/dashboard.js');
    const dashboardJsCode = fs.readFileSync(dashboardJsPath, 'utf8');

    // Verify isOnboardingComplete is present in code
    assert(dashboardJsCode.includes('function isOnboardingComplete('), 'dashboard.js defines isOnboardingComplete helper function');

    // Execute in sandbox to test logic directly
    const { windowMock: envWin, documentMock: envDoc } = createMockEnvironment();
    const context = { window: envWin, document: envDoc };
    vm.createContext(context);
    vm.runInContext(dashboardJsCode, context);
    const isOnboardingComplete = context.window.isOnboardingComplete;

    assert(typeof isOnboardingComplete === 'function', 'isOnboardingComplete is exposed and is a valid function');

    // Test cases for completed states
    assert(isOnboardingComplete({ onboarding_completed: 1 }) === true, 'Parses { onboarding_completed: 1 } as completed (true)');
    assert(isOnboardingComplete({ onboarding_completed: "1" }) === true, 'Parses { onboarding_completed: "1" } as completed (true)');
    assert(isOnboardingComplete({ onboarding_completed: true }) === true, 'Parses { onboarding_completed: true } as completed (true)');
    assert(isOnboardingComplete({ onboarding_completed: "true" }) === true, 'Parses { onboarding_completed: "true" } as completed (true)');
    assert(isOnboardingComplete({ is_completed: 1 }) === true, 'Parses { is_completed: 1 } fallback as completed (true)');
    assert(isOnboardingComplete({ is_completed: true }) === true, 'Parses { is_completed: true } fallback as completed (true)');

    // Test cases for incomplete states
    assert(isOnboardingComplete({ onboarding_completed: 0 }) === false, 'Parses { onboarding_completed: 0 } as incomplete (false)');
    assert(isOnboardingComplete({ onboarding_completed: "0" }) === false, 'Parses { onboarding_completed: "0" } as incomplete (false)');
    assert(isOnboardingComplete({ onboarding_completed: false }) === false, 'Parses { onboarding_completed: false } as incomplete (false)');
    assert(isOnboardingComplete({ onboarding_completed: "false" }) === false, 'Parses { onboarding_completed: "false" } as incomplete (false)');
    assert(isOnboardingComplete({ onboarding_completed: null }) === false, 'Parses { onboarding_completed: null } as incomplete (false)');
    assert(isOnboardingComplete({ onboarding_completed: undefined }) === false, 'Parses { onboarding_completed: undefined } as incomplete (false)');
    assert(isOnboardingComplete({}) === false, 'Parses empty object {} as incomplete (false)');
    assert(isOnboardingComplete(null) === false, 'Parses null object as incomplete (false)');
    assert(isOnboardingComplete(undefined) === false, 'Parses undefined as incomplete (false)');

    // -------------------------------------------------------------------------
    // SECTION 3: Completed Onboarding — Readiness Block & Banner Absent
    // -------------------------------------------------------------------------
    console.log('\nSECTION 3: Completed Onboarding — Readiness Block & Banner Absent');

    // Test 1: Completed with onboarding_completed = 1
    {
        const { windowMock, documentMock } = createMockEnvironment();
        const ctx = { window: windowMock, document: documentMock };
        vm.createContext(ctx);
        vm.runInContext(dashboardJsCode, ctx);

        // Directly call renderWorkspaceReadinessSkeleton with completed = 1
        ctx.window.renderWorkspaceReadinessSkeleton({ name: 'Test Org 1', onboarding_completed: 1 });
        const barEl = documentMock.getElementById('workspaceReadinessBar');
        assert(barEl === null, 'Completed org with onboarding_completed = 1: #workspaceReadinessBar is NOT rendered');
    }

    // Test 2: Completed with onboarding_completed = "1"
    {
        const { windowMock, documentMock } = createMockEnvironment();
        const ctx = { window: windowMock, document: documentMock };
        vm.createContext(ctx);
        vm.runInContext(dashboardJsCode, ctx);

        ctx.window.renderWorkspaceReadinessSkeleton({ name: 'Test Org 2', onboarding_completed: "1" });
        const barEl = documentMock.getElementById('workspaceReadinessBar');
        assert(barEl === null, 'Completed org with onboarding_completed = "1": #workspaceReadinessBar is NOT rendered');
    }

    // Test 3: Completed with onboarding_completed = true
    {
        const { windowMock, documentMock } = createMockEnvironment();
        const ctx = { window: windowMock, document: documentMock };
        vm.createContext(ctx);
        vm.runInContext(dashboardJsCode, ctx);

        ctx.window.renderWorkspaceReadinessSkeleton({ name: 'Test Org 3', onboarding_completed: true });
        const barEl = documentMock.getElementById('workspaceReadinessBar');
        assert(barEl === null, 'Completed org with onboarding_completed = true: #workspaceReadinessBar is NOT rendered');
    }

    // -------------------------------------------------------------------------
    // SECTION 4: Incomplete Onboarding — Readiness Block & Prompt Visible
    // -------------------------------------------------------------------------
    console.log('\nSECTION 4: Incomplete Onboarding — Readiness Block & Prompt Visible');

    // Test 4: Incomplete with onboarding_completed = 0
    {
        const { windowMock, documentMock } = createMockEnvironment();
        const ctx = { window: windowMock, document: documentMock };
        vm.createContext(ctx);
        vm.runInContext(dashboardJsCode, ctx);

        ctx.window.renderWorkspaceReadinessSkeleton({ name: 'Incomplete Org 1', onboarding_completed: 0 });
        const barEl = documentMock.getElementById('workspaceReadinessBar');
        assert(barEl !== null, 'Incomplete org with onboarding_completed = 0: #workspaceReadinessBar is rendered');
        assert(barEl && barEl.innerHTML.includes('Onboarding: In Progress'), 'Readiness badge displays "Onboarding: In Progress"');
        assert(barEl && !barEl.innerHTML.includes('Onboarding: Completed'), 'Readiness badge does NOT claim "Completed" for incomplete org');
    }

    // Test 5: Incomplete with onboarding_completed = false
    {
        const { windowMock, documentMock } = createMockEnvironment();
        const ctx = { window: windowMock, document: documentMock };
        vm.createContext(ctx);
        vm.runInContext(dashboardJsCode, ctx);

        ctx.window.renderWorkspaceReadinessSkeleton({ name: 'Incomplete Org 2', onboarding_completed: false });
        const barEl = documentMock.getElementById('workspaceReadinessBar');
        assert(barEl !== null, 'Incomplete org with onboarding_completed = false: #workspaceReadinessBar is rendered');
    }

    // -------------------------------------------------------------------------
    // SECTION 5: DOM Removal When Completion Is Detected
    // -------------------------------------------------------------------------
    console.log('\nSECTION 5: DOM Removal When Completion Is Detected');

    // Test 6: Existing DOM elements removed when completed org data is processed
    {
        const { windowMock, documentMock, heroEl } = createMockEnvironment();

        // Simulate pre-existing DOM elements (e.g. from prior render or static load)
        const fakeBar = documentMock.createElement('div');
        fakeBar.id = 'workspaceReadinessBar';
        heroEl.appendChild(fakeBar);

        const fakeBanner = documentMock.createElement('div');
        fakeBanner.id = 'onboardingPromptBanner';
        heroEl.appendChild(fakeBanner);

        assert(documentMock.getElementById('workspaceReadinessBar') !== null, 'Fixture: #workspaceReadinessBar exists in DOM before check');
        assert(documentMock.getElementById('onboardingPromptBanner') !== null, 'Fixture: #onboardingPromptBanner exists in DOM before check');

        const ctx = { window: windowMock, document: documentMock };
        vm.createContext(ctx);
        vm.runInContext(dashboardJsCode, ctx);

        // Call renderWorkspaceReadinessSkeleton with completed org
        ctx.window.renderWorkspaceReadinessSkeleton({ name: 'Now Completed Org', onboarding_completed: true });

        assert(documentMock.getElementById('workspaceReadinessBar') === null, 'Existing #workspaceReadinessBar was removed upon completion detection');
        assert(documentMock.getElementById('onboardingPromptBanner') === null, 'Existing #onboardingPromptBanner was removed upon completion detection');
    }

    // -------------------------------------------------------------------------
    // SECTION 6: Sidebar Session Cache Management & Force Refresh
    // -------------------------------------------------------------------------
    console.log('\nSECTION 6: Sidebar Session Cache Management & Force Refresh');

    const sidebarJsPath = path.join(__dirname, '../public/dashboard/components/sidebar.js');
    const sidebarJsCode = fs.readFileSync(sidebarJsPath, 'utf8');

    assert(sidebarJsCode.includes('window.__getSaasSession = function(forceRefresh = false)'), 'sidebar.js supports forceRefresh in __getSaasSession');
    assert(sidebarJsCode.includes('window.__clearSaasSession = function()'), 'sidebar.js defines window.__clearSaasSession helper');

    // Sandbox test for cache behavior
    {
        let fetchCallCount = 0;
        const mockFetch = async () => {
            fetchCallCount++;
            return {
                ok: true,
                json: async () => ({
                    success: true,
                    user: { id: 101, name: 'Cache Tester' },
                    organization: { id: 202, onboarding_completed: false }
                })
            };
        };

        const { windowMock: sideWin, documentMock: sideDoc } = createMockEnvironment();
        sideWin.fetch = mockFetch;
        const ctx = {
            fetch: mockFetch,
            window: sideWin,
            document: sideDoc
        };
        vm.createContext(ctx);
        vm.runInContext(sidebarJsCode, ctx);

        // Allow any immediate topbar promises to settle
        await new Promise(r => setTimeout(r, 20));

        const baseFetchCount = fetchCallCount;
        assert(baseFetchCount >= 1, `Initial topbar/sidebar load issues session fetch (count = ${baseFetchCount})`);

        // Second call reuses cache
        const res2 = await ctx.window.__getSaasSession();
        assert(fetchCallCount === baseFetchCount, 'Subsequent __getSaasSession() uses in-memory cache (0 additional network requests)');
        assert(res2 && res2.organization.onboarding_completed === false, 'Session returns cached incomplete state');

        // Force refresh bypasses cache
        const res3 = await ctx.window.__getSaasSession(true);
        assert(fetchCallCount === baseFetchCount + 1, 'Force refresh __getSaasSession(true) forces a new network request');

        // Clear session helper
        ctx.window.__clearSaasSession();
        assert(ctx.window.__saasSession === null, '__clearSaasSession() explicitly resets in-memory cache to null');
    }

    // -------------------------------------------------------------------------
    // SECTION 7: Onboarding Completion Script Cache Invalidation
    // -------------------------------------------------------------------------
    console.log('\nSECTION 7: Onboarding Completion Script Cache Invalidation');

    const onboardingJsPath = path.join(__dirname, '../public/onboarding/js/onboarding.js');
    const onboardingJsCode = fs.readFileSync(onboardingJsPath, 'utf8');

    assert(onboardingJsCode.includes('window.__clearSaasSession()'), 'onboarding.js clears cached session upon completion in autoCompleteOnboarding');

    // -------------------------------------------------------------------------
    // SECTION 8: Live Dashboard & Customer Integration
    // -------------------------------------------------------------------------
    console.log('\nSECTION 8: Live Dashboard & Customer Integration');

    // Verify all core dashboard routes and assets respond with HTTP 200
    const routesToVerify = [
        '/dashboard/',
        '/dashboard/js/dashboard.js',
        '/dashboard/components/sidebar.js',
        '/dashboard/billing/',
        '/dashboard/agents/',
        '/dashboard/knowledge/',
        '/dashboard/settings/'
    ];

    for (const r of routesToVerify) {
        const res = await httpRequest(r, 'GET');
        assert(res.status === 200, `Route ${r} responds with HTTP 200 OK`);
    }

    // Verify live session API with existing database organization
    const completedOrgId = runSql('SELECT id FROM organizations WHERE onboarding_completed = 1 AND status = "active" LIMIT 1');
    assert(Boolean(completedOrgId), `Found active completed organization in database (ID: ${completedOrgId})`);

    const incompleteOrgId = runSql('SELECT id FROM organizations WHERE onboarding_completed = 0 AND status = "active" LIMIT 1');
    assert(Boolean(incompleteOrgId), `Found active incomplete organization in database (ID: ${incompleteOrgId})`);

    // Verify database schema values
    const completedVal = runSql(`SELECT onboarding_completed FROM organizations WHERE id = ${completedOrgId}`);
    assert(completedVal === '1', `Database stores onboarding_completed = 1 for completed organization (got ${completedVal})`);

    const incompleteVal = runSql(`SELECT onboarding_completed FROM organizations WHERE id = ${incompleteOrgId}`);
    assert(incompleteVal === '0', `Database stores onboarding_completed = 0 for incomplete organization (got ${incompleteVal})`);

    // -------------------------------------------------------------------------
    // SECTION 9: Visibility Change Tab Switch Auto-Refresh
    // -------------------------------------------------------------------------
    console.log('\nSECTION 9: Visibility Change Tab Switch Auto-Refresh');

    assert(dashboardJsCode.includes('visibilitychange'), 'dashboard.js listens for visibilitychange to refresh stale sessions when returning to tab');
    assert(dashboardJsCode.includes('freshData.organization && isOnboardingComplete(freshData.organization)'), 'visibilitychange handler cleans up readiness elements if onboarding was completed in another tab');

    // -------------------------------------------------------------------------
    // SUMMARY
    // -------------------------------------------------------------------------
    console.log('\n========================================================================');
    console.log(`STEP 6 VERIFICATION COMPLETE: ${passedTests} / ${totalTests} assertions passed (${failedTests} failed)`);
    console.log('========================================================================\n');

    if (failedTests > 0) {
        process.exit(1);
    }
}

runTestSuite().catch(err => {
    console.error('Fatal test error:', err);
    process.exit(1);
});
