/**
 * Verify All 12 Customer Dashboard Modules
 */
const http = require('http');

const routes = [
    { name: '1. Dashboard', path: '/dashboard/' },
    { name: '2. AI Agents', path: '/dashboard/agents/' },
    { name: '3. Knowledge Base', path: '/dashboard/knowledge/' },
    { name: '4. Conversations', path: '/dashboard/conversations/' },
    { name: '5. Contacts & Leads', path: '/dashboard/leads/' },
    { name: '6. Analytics', path: '/dashboard/analytics/' },
    { name: '7. Channels', path: '/dashboard/channels/' },
    { name: '8. Integrations', path: '/dashboard/integrations/' },
    { name: '9. Automation', path: '/dashboard/automation/' },
    { name: '10. Team', path: '/dashboard/team/' },
    { name: '11. Billing', path: '/dashboard/billing/' },
    { name: '12. Settings', path: '/dashboard/settings/' }
];

function checkRoute(item) {
    return new Promise((resolve) => {
        http.get('http://localhost:8080' + item.path, (res) => {
            let body = '';
            res.on('data', chunk => { body += chunk; });
            res.on('end', () => {
                const hasSidebar = body.includes('sidebar-container') && body.includes('sidebar.js');
                const hasTopbar = body.includes('topbar');
                const hasContent = body.length > 1000;
                resolve({
                    name: item.name,
                    path: item.path,
                    status: res.statusCode,
                    hasSidebar,
                    hasTopbar,
                    hasContent,
                    bytes: body.length
                });
            });
        }).on('error', (err) => {
            resolve({
                name: item.name,
                path: item.path,
                status: 0,
                error: err.message
            });
        });
    });
}

async function run() {
    console.log('====================================================');
    console.log('CUSTOMER DASHBOARD - 12 MODULES VERIFICATION');
    console.log('====================================================\n');

    let allPassed = true;

    for (const item of routes) {
        const result = await checkRoute(item);
        const passed = result.status === 200 && result.hasSidebar && result.hasTopbar && result.hasContent;

        if (!passed) {
            allPassed = false;
        }

        console.log(`[${passed ? 'PASS' : 'FAIL'}] ${result.name.padEnd(20)} ${result.path.padEnd(28)} Status: ${result.status} | Sidebar: ${result.hasSidebar ? 'YES' : 'NO'} | Topbar: ${result.hasTopbar ? 'YES' : 'NO'} | Size: ${result.bytes}B`);
    }

    console.log('\n====================================================');
    console.log(`ALL 12 MODULES OPERATIONAL: ${allPassed ? 'YES (12/12 PASSED)' : 'NO (SOME FAILED)'}`);
    console.log('====================================================\n');

    process.exit(allPassed ? 0 : 1);
}

run();
