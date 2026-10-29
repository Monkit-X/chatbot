/**
 * Automated Verification Suite: Platform Responsiveness
 * Covers: Marketing Website, Customer Dashboard, Super Admin Dashboard
 */

const http = require('http');
const fs = require('fs');
const path = require('path');

const PORT = 8080;
const BASE_URL = `http://localhost:${PORT}`;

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
            res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, body: data }));
        }).on('error', reject);
    });
}

async function runTestSuite() {
    console.log('================================================================');
    console.log(' RESPONSIVE DESIGN VERIFICATION SUITE — ALL THREE TIERS        ');
    console.log('================================================================\n');

    // =========================================================================
    // Tier 1: Super Admin Dashboard Responsiveness
    // =========================================================================
    console.log('--- Tier 1: Super Admin Dashboard Responsive Architecture ---');
    const adminShellPath = path.join(__dirname, '..', 'public', 'admin', 'components', 'admin-shell.js');
    const adminCssPath = path.join(__dirname, '..', 'public', 'admin', 'components', 'admin-common.css');

    const adminShellContent = fs.readFileSync(adminShellPath, 'utf8');
    const adminCssContent = fs.readFileSync(adminCssPath, 'utf8');

    assert(adminShellContent.includes('id="adminSidebarToggle"'), 'Admin shell topbar contains #adminSidebarToggle button');
    assert(adminShellContent.includes('adminSidebarBackdrop'), 'Admin shell initializes and manages #adminSidebarBackdrop overlay');
    assert(adminShellContent.includes('closeSidebar'), 'Admin shell implements closeSidebar callback');
    assert(adminShellContent.includes('Escape'), 'Admin shell closes mobile sidebar on Escape key');

    assert(adminCssContent.includes('.btn-admin-sidebar-toggle'), 'admin-common.css defines .btn-admin-sidebar-toggle');
    assert(adminCssContent.includes('.admin-sidebar-backdrop'), 'admin-common.css defines .admin-sidebar-backdrop overlay');
    assert(adminCssContent.includes('.admin-sidebar.open'), 'admin-common.css defines .admin-sidebar.open state');
    assert(adminCssContent.includes('-webkit-overflow-scrolling: touch'), 'admin-common.css enables smooth touch scrolling on .admin-table-wrap');
    assert(adminCssContent.includes('min-width: 920px'), 'admin-common.css ensures .admin-table maintains minimum readable width');
    assert(adminCssContent.includes('@media (max-width: 640px)'), 'admin-common.css includes 640px mobile breakpoint');
    assert(adminCssContent.includes('@media (max-width: 440px)'), 'admin-common.css includes 440px small phone breakpoint');

    // =========================================================================
    // Tier 2: Customer Dashboard Responsiveness
    // =========================================================================
    console.log('\n--- Tier 2: Customer Dashboard Responsive Architecture ---');
    const dashSidebarPath = path.join(__dirname, '..', 'public', 'dashboard', 'components', 'sidebar.js');
    const dashCssPath = path.join(__dirname, '..', 'public', 'dashboard', 'css', 'dashboard.css');
    const convoCssPath = path.join(__dirname, '..', 'public', 'dashboard', 'conversations', 'conversations.css');
    const convoJsPath = path.join(__dirname, '..', 'public', 'dashboard', 'conversations', 'js', 'conversations.js');
    const leadsCssPath = path.join(__dirname, '..', 'public', 'dashboard', 'leads', 'leads.css');

    const dashSidebarContent = fs.readFileSync(dashSidebarPath, 'utf8');
    const dashCssContent = fs.readFileSync(dashCssPath, 'utf8');
    const convoCssContent = fs.readFileSync(convoCssPath, 'utf8');
    const convoJsContent = fs.readFileSync(convoJsPath, 'utf8');
    const leadsCssContent = fs.readFileSync(leadsCssPath, 'utf8');

    assert(dashSidebarContent.includes('sidebarBackdrop'), 'Customer sidebar script manages #sidebarBackdrop element');
    assert(dashSidebarContent.includes('closeSidebar'), 'Customer sidebar script implements closeSidebar handler');
    assert(dashSidebarContent.includes('Escape'), 'Customer sidebar closes on Escape key');

    assert(dashCssContent.includes('.sidebar-backdrop'), 'dashboard.css defines .sidebar-backdrop overlay');
    assert(dashCssContent.includes('.table-responsive'), 'dashboard.css defines global .table-responsive utility');
    assert(dashCssContent.includes('min-width: 0'), 'dashboard.css ensures #main has min-width: 0 to prevent flex expansion');
    assert(dashCssContent.includes('#datePickerBtn #dateRangeText'), 'dashboard.css collapses date range text on mobile');
    assert(dashCssContent.includes('@media (max-width: 640px)'), 'dashboard.css includes 640px mobile breakpoint');
    assert(dashCssContent.includes('@media (max-width: 400px)'), 'dashboard.css includes 400px compact mobile breakpoint');

    assert(convoCssContent.includes('.btn-conversations-back'), 'conversations.css defines .btn-conversations-back for mobile');
    assert(convoCssContent.includes('.conversations-layout.mobile-active'), 'conversations.css handles .mobile-active split-pane collapse');
    assert(convoJsContent.includes("layout.classList.add('mobile-active')"), 'conversations.js triggers mobile-active on thread select');
    assert(convoJsContent.includes('btnConversationsBack'), 'conversations.js attaches back button click listener');

    assert(leadsCssContent.includes('min-width: 1040px'), 'leads.css enforces 1040px minimum table width for clean 100% zoom display');
    assert(leadsCssContent.includes('.lead-agent') && leadsCssContent.includes('white-space: nowrap'), 'leads.css prevents lead-agent text wrapping across lines');
    assert(leadsCssContent.includes('#leadsPageContent') && leadsCssContent.includes('padding: 24px 28px'), 'leads.css aligns page header and table container seamlessly');

    // =========================================================================
    // Tier 3: Marketing Website Responsiveness
    // =========================================================================
    console.log('\n--- Tier 3: Marketing Website Responsive Architecture ---');
    const mktCssPath = path.join(__dirname, '..', 'public', 'marketing', 'css', 'marketing.css');
    const mktJsPath = path.join(__dirname, '..', 'public', 'marketing', 'js', 'marketing.js');
    const pricingHtmlPath = path.join(__dirname, '..', 'public', 'pricing', 'index.html');

    const mktCssContent = fs.readFileSync(mktCssPath, 'utf8');
    const mktJsContent = fs.readFileSync(mktJsPath, 'utf8');
    const pricingHtmlContent = fs.readFileSync(pricingHtmlPath, 'utf8');

    assert(mktJsContent.includes("classList.toggle('mobile-open')"), 'marketing.js toggles .mobile-open CSS class instead of inline styles');
    assert(mktJsContent.includes('mobileMenuBackdrop'), 'marketing.js manages #mobileMenuBackdrop overlay');
    assert(mktJsContent.includes('nav-locked'), 'marketing.js locks body scroll when drawer is open');
    assert(mktJsContent.includes('Escape'), 'marketing.js closes mobile navigation on Escape key');

    assert(mktCssContent.includes('overflow-x: clip'), 'marketing.css enforces overflow-x: clip for zero horizontal jitter');
    assert(mktCssContent.includes('.mobile-menu-backdrop'), 'marketing.css defines .mobile-menu-backdrop overlay');
    assert(mktCssContent.includes('.nav-links.mobile-open'), 'marketing.css defines .nav-links.mobile-open slide-in drawer');
    assert(mktCssContent.includes('clamp('), 'marketing.css uses clamp() responsive typography');
    assert(mktCssContent.includes('.comparison-table-wrapper'), 'marketing.css defines .comparison-table-wrapper');
    assert(pricingHtmlContent.includes('comparison-table-wrapper'), 'Pricing page uses comparison-table-wrapper container');

    // =========================================================================
    // Tier 4: Live HTTP Asset Delivery
    // =========================================================================
    console.log('\n--- Tier 4: Live HTTP Server Delivery Checks ---');
    const assetsToCheck = [
        { path: '/marketing/css/marketing.css', check: 'comparison-table-wrapper' },
        { path: '/marketing/js/marketing.js', check: 'mobileMenuBackdrop' },
        { path: '/dashboard/css/dashboard.css', check: 'sidebar-backdrop' },
        { path: '/dashboard/components/sidebar.js', check: 'sidebarBackdrop' },
        { path: '/dashboard/conversations/conversations.css', check: 'mobile-active' },
        { path: '/admin/components/admin-common.css', check: 'admin-sidebar-backdrop' },
        { path: '/admin/components/admin-shell.js', check: 'adminSidebarToggle' }
    ];

    for (const asset of assetsToCheck) {
        const res = await fetchHttp(asset.path);
        assert(res.status === 200, `GET ${asset.path} returns HTTP 200 OK`);
        assert(res.body.includes(asset.check), `Live ${asset.path} delivers responsive code ("${asset.check}")`);
    }

    // =========================================================================
    // Final Summary
    // =========================================================================
    console.log('\n================================================================');
    console.log(`RESULTS: ${totalPassed} PASSED, ${totalFailed} FAILED`);
    console.log('================================================================');

    if (totalFailed > 0) {
        process.exit(1);
    }
}

runTestSuite().catch(err => {
    console.error('Test suite failed with unexpected error:', err);
    process.exit(1);
});

