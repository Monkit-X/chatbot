/**
 * Global Topbar Regression Test Suite
 * Tests dynamic page titles, authenticated user names, avatar initials,
 * and multi-tenant session isolation across all 12 dashboard routes.
 */

const fs = require('fs');
const path = require('path');
const http = require('http');

const BASE_URL = 'http://localhost:8080';

const EXPECTED_ROUTES = [
    { route: '/dashboard/', key: 'dashboard', heading: 'Dashboard', file: 'public/dashboard/index.html' },
    { route: '/dashboard/agents/', key: 'agents', heading: 'AI Agents', file: 'public/dashboard/agents/index.html' },
    { route: '/dashboard/knowledge/', key: 'knowledge', heading: 'Knowledge Base', file: 'public/dashboard/knowledge/index.html' },
    { route: '/dashboard/conversations/', key: 'conversations', heading: 'Conversations', file: 'public/dashboard/conversations/index.html' },
    { route: '/dashboard/leads/', key: 'leads', heading: 'Contacts & Leads', file: 'public/dashboard/leads/index.html' },
    { route: '/dashboard/analytics/', key: 'analytics', heading: 'Analytics', file: 'public/dashboard/analytics/index.html' },
    { route: '/dashboard/channels/', key: 'channels', heading: 'Channels', file: 'public/dashboard/channels/index.html' },
    { route: '/dashboard/integrations/', key: 'integrations', heading: 'Integrations', file: 'public/dashboard/integrations/index.html' },
    { route: '/dashboard/automation/', key: 'automation', heading: 'Automation', file: 'public/dashboard/automation/index.html' },
    { route: '/dashboard/team/', key: 'team', heading: 'Team', file: 'public/dashboard/team/index.html' },
    { route: '/dashboard/billing/', key: 'billing', heading: 'Billing', file: 'public/dashboard/billing/index.html' },
    { route: '/dashboard/settings/', key: 'settings', heading: 'Settings', file: 'public/dashboard/settings/index.html' }
];

let totalPassed = 0;
let totalFailed = 0;

function assert(condition, message) {
    if (condition) {
        console.log(`  [PASS] ${message}`);
        totalPassed++;
    } else {
        console.error(`  [FAIL] ${message}`);
        totalFailed++;
    }
}

// Helper to make HTTP requests
function httpRequest({ path: reqPath, method = 'GET', headers = {}, body = null }) {
    return new Promise((resolve, reject) => {
        const url = new URL(reqPath, BASE_URL);
        const options = {
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method,
            headers: { ...headers }
        };

        if (body) {
            options.headers['Content-Type'] = 'application/json';
            options.headers['Content-Length'] = Buffer.byteLength(body);
        }

        const req = http.request(options, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(data); } catch (e) {}
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    data,
                    json
                });
            });
        });

        req.on('error', reject);
        if (body) req.write(body);
        req.end();
    });
}

// 1. Static HTML & Markup Verification
function testHtmlFiles() {
    console.log('\n--- Test Phase 1: Static HTML Markup across All 12 Routes ---');

    EXPECTED_ROUTES.forEach(item => {
        const fullPath = path.join(__dirname, '..', item.file);
        assert(fs.existsSync(fullPath), `${item.file} exists on disk`);

        const content = fs.readFileSync(fullPath, 'utf8');

        // Check page title heading in HTML
        const pageTitleMatch = content.match(/<h1[^>]*id=["']pageTitle["'][^>]*>([\s\S]*?)<\/h1>/i);
        assert(pageTitleMatch !== null, `${item.file} contains <h1 id="pageTitle">`);
        if (pageTitleMatch) {
            const headingText = pageTitleMatch[1].trim();
            assert(headingText === item.heading, `${item.file} default pageTitle is "${item.heading}" (found: "${headingText}")`);
        }

        // Check userName element
        assert(/id=["']userName["']/i.test(content) || /class=["'][^"']*user-name[^"']*["']/i.test(content), `${item.file} contains userName container`);

        // Check userAvatar element
        assert(/id=["']userAvatar["']/i.test(content), `${item.file} contains userAvatar container`);

        // Check logout button
        assert(/id=["']logoutButton["']/i.test(content), `${item.file} contains logoutButton`);

        // Check sidebar script inclusion
        assert(content.includes('/dashboard/components/sidebar.js'), `${item.file} imports /dashboard/components/sidebar.js`);

        // Check no hardcoded Super admin
        assert(!content.includes('Super admin'), `${item.file} contains no hardcoded "Super admin"`);
    });
}

// 2. Unit Testing Initials and Route Resolution
function testInitialsAndRouting() {
    console.log('\n--- Test Phase 2: Initials Generation & Route Resolution Unit Tests ---');

    const sidebarCode = fs.readFileSync(path.join(__dirname, '..', 'public/dashboard/components/sidebar.js'), 'utf8');

    // Extract getInitials implementation
    const getInitialsFn = new Function(`
        ${sidebarCode.slice(sidebarCode.indexOf('function getInitials'), sidebarCode.indexOf('window.getDisplayName ='))}
        return getInitials;
    `)();

    // Extract getDisplayName implementation
    const getDisplayNameFn = new Function(`
        ${sidebarCode.slice(sidebarCode.indexOf('function getDisplayName'), sidebarCode.indexOf('function getInitials'))}
        return getDisplayName;
    `)();

    // Extract getCurrentRouteInfo implementation
    const getRouteFn = new Function(`
        const ROUTE_HEADINGS = {
            'dashboard': 'Dashboard',
            'agents': 'AI Agents',
            'knowledge': 'Knowledge Base',
            'conversations': 'Conversations',
            'leads': 'Contacts & Leads',
            'channels': 'Channels',
            'integrations': 'Integrations',
            'automation': 'Automation',
            'analytics': 'Analytics',
            'team': 'Team',
            'billing': 'Billing',
            'settings': 'Settings'
        };
        ${sidebarCode.slice(sidebarCode.indexOf('function getCurrentRouteInfo()'), sidebarCode.indexOf('function getDisplayName'))}
        return getCurrentRouteInfo;
    `)();

    // Test getInitials cases
    const initialCases = [
        { name: 'Tarun Owner', expected: 'TO' },
        { name: 'Amit Sharma', expected: 'AS' },
        { name: 'Priya', expected: 'P' },
        { name: 'Tarun', expected: 'T' },
        { name: 'Acme Admin', expected: 'AA' },
        { name: 'Viewer User', expected: 'VU' },
        { name: '   Multiple    Spaces   ', expected: 'MS' },
        { name: 'Single', expected: 'S' },
        { name: 'K', expected: 'K' },
        { name: '山田 太郎', expected: '山太' },
        { name: 'user@example.com', expected: 'U' },
        { name: '', expected: 'A' },
        { name: null, expected: 'A' },
        { name: undefined, expected: 'A' }
    ];

    initialCases.forEach(c => {
        const result = getInitialsFn(c.name);
        assert(result === c.expected, `getInitials("${c.name}") returns "${c.expected}" (got "${result}")`);
    });

    // Test getDisplayName cases
    assert(getDisplayNameFn({ name: 'Tarun Owner', email: 'taruun93@gmail.com' }) === 'Tarun Owner', 'getDisplayName returns user name if present');
    assert(getDisplayNameFn({ name: '', email: 'taruun93@gmail.com' }) === 'taruun93@gmail.com', 'getDisplayName falls back to email if name empty');
    assert(getDisplayNameFn({ name: null, email: null }) === 'Account', 'getDisplayName falls back to "Account" if name and email absent');

    // Test route resolution
    const routeCases = [
        { path: '/dashboard/', expectedPage: 'dashboard', expectedHeading: 'Dashboard' },
        { path: '/dashboard', expectedPage: 'dashboard', expectedHeading: 'Dashboard' },
        { path: '/dashboard/index.html', expectedPage: 'dashboard', expectedHeading: 'Dashboard' },
        { path: '/dashboard/agents/', expectedPage: 'agents', expectedHeading: 'AI Agents' },
        { path: '/dashboard/agents', expectedPage: 'agents', expectedHeading: 'AI Agents' },
        { path: '/dashboard/knowledge/', expectedPage: 'knowledge', expectedHeading: 'Knowledge Base' },
        { path: '/dashboard/conversations/', expectedPage: 'conversations', expectedHeading: 'Conversations' },
        { path: '/dashboard/leads/', expectedPage: 'leads', expectedHeading: 'Contacts & Leads' },
        { path: '/dashboard/analytics/', expectedPage: 'analytics', expectedHeading: 'Analytics' },
        { path: '/dashboard/channels/', expectedPage: 'channels', expectedHeading: 'Channels' },
        { path: '/dashboard/integrations/', expectedPage: 'integrations', expectedHeading: 'Integrations' },
        { path: '/dashboard/automation/', expectedPage: 'automation', expectedHeading: 'Automation' },
        { path: '/dashboard/team/', expectedPage: 'team', expectedHeading: 'Team' },
        { path: '/dashboard/billing/', expectedPage: 'billing', expectedHeading: 'Billing' },
        { path: '/dashboard/settings/', expectedPage: 'settings', expectedHeading: 'Settings' },
        { path: '/dashboard/settings/profile/', expectedPage: 'settings', expectedHeading: 'Settings' },
        { path: '/dashboard/settings/api-keys', expectedPage: 'settings', expectedHeading: 'Settings' },
        { path: '/dashboard/conversations/details/123', expectedPage: 'conversations', expectedHeading: 'Conversations' }
    ];

    routeCases.forEach(rc => {
        // Mock window.location.pathname
        global.window = { location: { pathname: rc.path } };
        const resolved = getRouteFn();
        assert(resolved.page === rc.expectedPage, `Path "${rc.path}" resolved page to "${rc.expectedPage}"`);
        assert(resolved.heading === rc.expectedHeading, `Path "${rc.path}" resolved heading to "${rc.expectedHeading}"`);
    });
}

// 3. HTTP Route Availability
async function testHttpRoutes() {
    console.log('\n--- Test Phase 3: HTTP Route Availability (All 12 Pages Return 200) ---');

    for (const item of EXPECTED_ROUTES) {
        const res = await httpRequest({ path: item.route });
        assert(res.status === 200, `GET ${item.route} returns HTTP 200 OK`);
        assert(res.data.includes('id="pageTitle"'), `GET ${item.route} response contains pageTitle heading`);
        assert(res.data.includes(item.heading), `GET ${item.route} response contains default heading "${item.heading}"`);
    }
}

// 4. Authenticated Sessions & Tenant Isolation
async function testAuthenticatedSessions() {
    console.log('\n--- Test Phase 4: Authenticated Sessions & Initials for Multiple Users ---');

    const testAccounts = [
        {
            email: 'taruun93@gmail.com',
            password: 'Password123!',
            expectedName: 'Tarun',
            expectedInitials: 'T',
            expectedRole: 'Owner'
        },
        {
            email: 'acme_admin@example.com',
            password: 'Password123!',
            expectedName: 'Acme Admin',
            expectedInitials: 'AA',
            expectedRole: 'Owner'
        },
        {
            email: 'viewer@example.com',
            password: 'Password123!',
            expectedName: 'Viewer User',
            expectedInitials: 'VU',
            expectedRole: 'Viewer'
        }
    ];

    const sidebarCode = fs.readFileSync(path.join(__dirname, '..', 'public/dashboard/components/sidebar.js'), 'utf8');
    const getInitialsFn = new Function(`
        ${sidebarCode.slice(sidebarCode.indexOf('function getInitials'), sidebarCode.indexOf('window.getDisplayName ='))}
        return getInitials;
    `)();

    for (const acc of testAccounts) {
        console.log(`\nTesting Account: ${acc.email}`);

        // Login
        const loginRes = await httpRequest({
            path: '/api/auth/login.php',
            method: 'POST',
            body: JSON.stringify({ email: acc.email, password: acc.password })
        });

        assert(loginRes.status === 200, `Login for ${acc.email} returns 200`);
        assert(loginRes.json && loginRes.json.success === true, `Login for ${acc.email} successful`);

        const rawCookies = loginRes.headers['set-cookie'];
        assert(Boolean(rawCookies && rawCookies.length), `Login set session cookies`);
        const cookieHeader = rawCookies ? rawCookies.map(c => c.split(';')[0]).join('; ') : '';

        // Get Session
        const sessionRes = await httpRequest({
            path: '/api/auth/session.php',
            method: 'GET',
            headers: {
                'Cookie': cookieHeader,
                'Accept': 'application/json'
            }
        });

        assert(sessionRes.status === 200, `Session endpoint returns 200 for ${acc.email}`);
        assert(sessionRes.json && sessionRes.json.authenticated === true, `Session is authenticated`);
        assert(sessionRes.json.user.name === acc.expectedName, `User display name is "${acc.expectedName}" (got "${sessionRes.json.user.name}")`);
        assert(sessionRes.json.role.name === acc.expectedRole, `User role is "${acc.expectedRole}" (got "${sessionRes.json.role.name}")`);

        // Initials calculation
        const initials = getInitialsFn(sessionRes.json.user.name);
        assert(initials === acc.expectedInitials, `Calculated initials for "${acc.expectedName}" is "${acc.expectedInitials}" (got "${initials}")`);

        // Check no Super admin returned
        assert(sessionRes.json.role.name !== 'Super admin', `Role is not "Super admin"`);
        assert(sessionRes.json.user.name !== 'Super admin', `Name is not "Super admin"`);
    }
}

async function run() {
    console.log('===============================================================');
    console.log(' MONK IT X AI CHATBOT — GLOBAL TOPBAR REGRESSION TEST SUITE   ');
    console.log('===============================================================');

    try {
        testHtmlFiles();
        testInitialsAndRouting();
        await testHttpRoutes();
        await testAuthenticatedSessions();

        console.log('\n===============================================================');
        console.log(` RESULTS: ${totalPassed} PASSED, ${totalFailed} FAILED`);
        console.log('===============================================================');

        if (totalFailed > 0) {
            process.exit(1);
        }
    } catch (e) {
        console.error('Test execution error:', e);
        process.exit(1);
    }
}

run();
