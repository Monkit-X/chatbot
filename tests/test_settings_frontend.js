/**
 * Settings Frontend Asset & HTML Integrity Verification
 */
const http = require('http');

const BASE_URL = 'http://localhost:8080';

function fetchAsset(path) {
    return new Promise((resolve, reject) => {
        http.get(BASE_URL + path, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    body: data
                });
            });
        }).on('error', reject);
    });
}

async function verifyFrontend() {
    console.log('================================================================');
    console.log('🧪 VERIFYING SETTINGS FRONTEND ASSETS & HTML STRUCTURE');
    console.log('================================================================\n');

    let passed = 0;
    let failed = 0;

    function assert(cond, msg) {
        if (cond) {
            console.log(`  ✔ PASS: ${msg}`);
            passed++;
        } else {
            console.error(`  ✖ FAIL: ${msg}`);
            failed++;
        }
    }

    // 1. Check HTML endpoint
    const htmlRes = await fetchAsset('/dashboard/settings/');
    assert(htmlRes.status === 200, 'GET /dashboard/settings/ returns HTTP 200 (No 404)');
    assert(htmlRes.body.includes('Settings & Workspace Preferences'), 'HTML contains Settings header');
    assert(htmlRes.body.includes('id="paneProfile"'), 'HTML contains My Profile section (paneProfile)');
    assert(htmlRes.body.includes('id="paneSecurity"'), 'HTML contains Security section (paneSecurity)');
    assert(htmlRes.body.includes('id="paneOrganization"'), 'HTML contains Organization section (paneOrganization)');
    assert(htmlRes.body.includes('id="paneNotifications"'), 'HTML contains Notifications section (paneNotifications)');
    assert(htmlRes.body.includes('id="paneModules"'), 'HTML contains Connected Modules section (paneModules)');

    // 2. Check CSS endpoint
    const cssRes = await fetchAsset('/dashboard/settings/settings.css');
    assert(cssRes.status === 200, 'GET /dashboard/settings/settings.css returns HTTP 200');
    assert(cssRes.body.includes('.settings-page'), 'CSS defines .settings-page layout');
    assert(cssRes.body.includes('.toggle-card'), 'CSS defines .toggle-card for accessible notification switches');
    assert(cssRes.body.includes('@media (max-width: 768px)'), 'CSS contains responsive breakpoint rules');

    // 3. Check JS endpoint
    const jsRes = await fetchAsset('/dashboard/settings/js/settings.js');
    assert(jsRes.status === 200, 'GET /dashboard/settings/js/settings.js returns HTTP 200');
    assert(jsRes.body.includes('loadSession'), 'JS implements session and permission bootstrap');
    assert(jsRes.body.includes('/api/settings/profile.php'), 'JS connects to profile API');
    assert(jsRes.body.includes('/api/settings/security/change-password.php'), 'JS connects to password change API');
    assert(jsRes.body.includes('/api/settings/organization.php'), 'JS connects to organization API');
    assert(jsRes.body.includes('/api/settings/notifications/update.php'), 'JS connects to notifications API');
    assert(jsRes.body.includes('/api/settings/shortcuts-summary.php'), 'JS connects to shortcuts summary API');
    assert(jsRes.body.includes('409'), 'JS safely handles HTTP 409 migration advisory');

    // 4. Check Sidebar Integration
    const sidebarRes = await fetchAsset('/dashboard/components/sidebar.js');
    assert(sidebarRes.status === 200 && sidebarRes.body.includes('/dashboard/settings/'), 'Sidebar component contains Settings route link');

    console.log('\n================================================================');
    console.log(`📊 FRONTEND VERIFICATION SUMMARY: ${passed} PASSED, ${failed} FAILED`);
    console.log('================================================================\n');

    if (failed > 0) process.exit(1);
}

verifyFrontend();
