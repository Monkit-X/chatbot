
/**
 * Test Suite: Customer and Admin Dashboard Sidebar Icons Verification
 * Validates:
 * 1. Customer Dashboard sidebar menu icons (all 12 items, Lucide SVGs, no emojis, sizing & styling)
 * 2. Admin Dashboard sidebar nav icons (all 12 items + brand + external links, Lucide SVGs, no emojis, sizing & styling)
 * 3. CSS rules in dashboard.css and admin-common.css (.sidebar-icon, .admin-nav-icon, flex alignment, gap)
 * 4. HTTP endpoint delivery and syntax validation
 */

const fs = require('fs');
const path = require('path');
const http = require('http');

const BASE_URL = 'http://localhost:8080';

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

function fetchHttp(urlPath) {
    return new Promise((resolve, reject) => {
        http.get(`${BASE_URL}${urlPath}`, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => resolve({ statusCode: res.statusCode, body: data, headers: res.headers }));
        }).on('error', reject);
    });
}

async function runTests() {
    console.log('================================================================');
    console.log(' SIDEBAR MENU ICONS VERIFICATION — CUSTOMER & ADMIN DASHBOARDS  ');
    console.log('================================================================\n');

    // --- PHASE 1: Customer Dashboard Icons Inspection ---
    console.log('--- Phase 1: Customer Dashboard Sidebar Script & Icons ---');

    const customerSidebarPath = path.join(__dirname, '../public/dashboard/components/sidebar.js');
    assert(fs.existsSync(customerSidebarPath), 'public/dashboard/components/sidebar.js exists');

    const customerSidebarCode = fs.readFileSync(customerSidebarPath, 'utf8');

    // Syntax validation via Node vm module
    const vm = require('vm');
    try {
        new vm.Script(customerSidebarCode);
        assert(true, 'public/dashboard/components/sidebar.js has valid JavaScript syntax');
    } catch (e) {
        assert(false, `public/dashboard/components/sidebar.js syntax error: ${e.message}`);
    }

    const expectedCustomerItems = [
        { page: 'dashboard', label: 'Dashboard', iconKey: 'dashboard' },
        { page: 'agents', label: 'AI Agents', iconKey: 'agents' },
        { page: 'knowledge', label: 'Knowledge Base', iconKey: 'knowledge' },
        { page: 'conversations', label: 'Conversations', iconKey: 'conversations' },
        { page: 'leads', label: 'Contacts & Leads', iconKey: 'leads' },
        { page: 'channels', label: 'Channels', iconKey: 'channels' },
        { page: 'integrations', label: 'Integrations', iconKey: 'integrations' },
        { page: 'automation', label: 'Automation', iconKey: 'automation' },
        { page: 'analytics', label: 'Analytics', iconKey: 'analytics' },
        { page: 'team', label: 'Team', iconKey: 'team' },
        { page: 'billing', label: 'Billing', iconKey: 'billing' },
        { page: 'settings', label: 'Settings', iconKey: 'settings' }
    ];

    expectedCustomerItems.forEach(item => {
        const itemMatch = customerSidebarCode.includes(`page: '${item.page}'`);
        assert(itemMatch, `Customer menu item "${item.label}" (page: ${item.page}) is configured`);
    });

    // Check SVG standardization in customer sidebar
    assert(!/[\u{1F300}-\u{1FAFF}]/u.test(customerSidebarCode), 'Customer sidebar script contains no emoji icons');
    assert(customerSidebarCode.includes('viewBox="0 0 24 24"'), 'Customer icons use standard viewBox="0 0 24 24"');
    assert(customerSidebarCode.includes('stroke="currentColor"'), 'Customer icons use stroke="currentColor"');
    assert(customerSidebarCode.includes('stroke-width="2"'), 'Customer icons use stroke-width="2"');
    assert(customerSidebarCode.includes('fill="none"'), 'Customer icons use fill="none"');
    assert(customerSidebarCode.includes('aria-hidden="true"'), 'Customer icons have aria-hidden="true" for accessibility');

    // Check CSS in dashboard.css
    console.log('\n--- Phase 2: Customer Dashboard CSS Sizing & Alignment ---');
    const customerCssPath = path.join(__dirname, '../public/dashboard/css/dashboard.css');
    assert(fs.existsSync(customerCssPath), 'public/dashboard/css/dashboard.css exists');

    const customerCss = fs.readFileSync(customerCssPath, 'utf8');
    assert(customerCss.includes('.sidebar-icon'), '.sidebar-icon class is defined in dashboard.css');
    assert(customerCss.includes('.sidebar-icon svg'), '.sidebar-icon svg styling is defined in dashboard.css');
    assert(customerCss.includes('width: 20px') || customerCss.includes('width: 18px'), '.sidebar-icon has standardized width (18-20px)');
    assert(customerCss.includes('height: 20px') || customerCss.includes('height: 18px'), '.sidebar-icon has standardized height (18-20px)');
    assert(/#sidebar-nav a\s*\{[^}]*gap:\s*12px/s.test(customerCss), '#sidebar-nav a has gap: 12px for consistent icon-text spacing');

    // --- PHASE 3: Admin Dashboard Icons Inspection ---
    console.log('\n--- Phase 3: Admin Dashboard Sidebar Script & Icons ---');

    const adminShellPath = path.join(__dirname, '../public/admin/components/admin-shell.js');
    assert(fs.existsSync(adminShellPath), 'public/admin/components/admin-shell.js exists');

    const adminShellCode = fs.readFileSync(adminShellPath, 'utf8');

    // Check syntax
    try {
        new vm.Script(adminShellCode);
        assert(true, 'public/admin/components/admin-shell.js has valid JavaScript syntax');
    } catch (e) {
        assert(false, `public/admin/components/admin-shell.js syntax error: ${e.message}`);
    }

    const expectedAdminItems = [
        { id: 'overview', label: 'Overview' },
        { id: 'tenants', label: 'Tenant Management' },
        { id: 'users', label: 'User Management' },
        { id: 'agents', label: 'AI Agent' },
        { id: 'usage', label: 'Usage & Cost' },
        { id: 'billing', label: 'Billing & Subscriptions' },
        { id: 'conversations', label: 'Conversations' },
        { id: 'integrations', label: 'Integrations' },
        { id: 'support', label: 'Support Tickets' },
        { id: 'team', label: 'Admin Team & Staff' },
        { id: 'settings', label: 'System Settings' },
        { id: 'audit', label: 'Audit Logs' }
    ];

    expectedAdminItems.forEach(item => {
        const itemMatch = adminShellCode.includes(`id: '${item.id}'`) && adminShellCode.includes(item.label);
        assert(itemMatch, `Admin menu item "${item.label}" (id: ${item.id}) is configured`);
    });

    // Check emojis removed from admin sidebar
    const rawEmojisFound = /['"][📊🏢👥🤖⚡💳💬🔌🎫🛡️🚀🌐]['"]/.test(adminShellCode);
    assert(!rawEmojisFound, 'Admin sidebar nav items no longer use raw system emojis');

    // Check brand icon and external links have SVGs
    assert(adminShellCode.includes('class="admin-brand-icon"') && adminShellCode.includes('<svg'), 'Admin brand icon uses inline SVG');
    assert(adminShellCode.includes('Customer Portal') && adminShellCode.includes('<svg'), 'Admin Customer Portal external link uses inline SVG');
    assert(adminShellCode.includes('Marketing Site') && adminShellCode.includes('<svg'), 'Admin Marketing Site external link uses inline SVG');

    // Check SVG standardization in admin shell
    assert(adminShellCode.includes('viewBox="0 0 24 24"'), 'Admin icons use standard viewBox="0 0 24 24"');
    assert(adminShellCode.includes('stroke="currentColor"'), 'Admin icons use stroke="currentColor"');
    assert(adminShellCode.includes('stroke-width="2"'), 'Admin icons use stroke-width="2"');
    assert(adminShellCode.includes('fill="none"'), 'Admin icons use fill="none"');
    assert(adminShellCode.includes('aria-hidden="true"'), 'Admin icons have aria-hidden="true"');

    // Check CSS in admin-common.css
    console.log('\n--- Phase 4: Admin Dashboard CSS Sizing & Alignment ---');
    const adminCssPath = path.join(__dirname, '../public/admin/components/admin-common.css');
    assert(fs.existsSync(adminCssPath), 'public/admin/components/admin-common.css exists');

    const adminCss = fs.readFileSync(adminCssPath, 'utf8');
    assert(adminCss.includes('.admin-nav-icon'), '.admin-nav-icon class is defined in admin-common.css');
    assert(adminCss.includes('.admin-nav-icon svg'), '.admin-nav-icon svg styling is defined in admin-common.css');
    assert(adminCss.includes('.admin-brand-icon svg'), '.admin-brand-icon svg styling is defined in admin-common.css');
    assert(/width:\s*20px/.test(adminCss), '.admin-nav-icon has standardized width (20px)');
    assert(/height:\s*20px/.test(adminCss), '.admin-nav-icon has standardized height (20px)');

    // --- PHASE 5: Live HTTP Delivery Checks ---
    console.log('\n--- Phase 5: Live HTTP Asset Delivery ---');
    try {
        const resCustomerJs = await fetchHttp('/dashboard/components/sidebar.js');
        assert(resCustomerJs.statusCode === 200, 'GET /dashboard/components/sidebar.js returns HTTP 200');
        assert(resCustomerJs.body.includes('svgIcon'), 'Live sidebar.js serves updated SVG icon generator');

        const resCustomerCss = await fetchHttp('/dashboard/css/dashboard.css');
        assert(resCustomerCss.statusCode === 200, 'GET /dashboard/css/dashboard.css returns HTTP 200');
        assert(resCustomerCss.body.includes('.sidebar-icon'), 'Live dashboard.css serves .sidebar-icon styles');

        const resAdminJs = await fetchHttp('/admin/components/admin-shell.js');
        assert(resAdminJs.statusCode === 200, 'GET /admin/components/admin-shell.js returns HTTP 200');
        assert(resAdminJs.body.includes('svgIcon'), 'Live admin-shell.js serves updated SVG icons');

        const resAdminCss = await fetchHttp('/admin/components/admin-common.css');
        assert(resAdminCss.statusCode === 200, 'GET /admin/components/admin-common.css returns HTTP 200');
        assert(resAdminCss.body.includes('.admin-nav-icon svg'), 'Live admin-common.css serves .admin-nav-icon svg styles');
    } catch (e) {
        assert(false, `HTTP delivery test failed: ${e.message}`);
    }

    console.log('\n================================================================');
    console.log(` RESULTS: ${totalPassed} PASSED, ${totalFailed} FAILED`);
    console.log('================================================================');

    if (totalFailed > 0) {
        process.exit(1);
    }
}

runTests();
