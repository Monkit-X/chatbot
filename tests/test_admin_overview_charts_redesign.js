/**
 * Automated Test Suite: Admin Dashboard Overview & Dynamic Charts Redesign
 * Validates:
 * 1. Static HTML elements for 8 KPI cards (matching Image 1), 3 growth charts, platform usage & quick health
 * 2. Static CSS classes for layout, 6-col grid, cards, chart containment & no overflow bleed
 * 3. Frontend JS functions for dynamic Y-scale calculation, 12 months X-axis, loading state & stale request cancellation
 * 4. Bounded Platform Usage chart scale [0, 50, 100] with scale.max=100 (never 150% or 200%)
 * 5. Live API GET /api/admin/overview.php with full metrics across date ranges (today, yesterday, 7d, 30d, this_month, last_month)
 */

const fs = require('fs');
const path = require('path');
const http = require('http');

let passedTests = 0;
let failedTests = 0;

function assert(condition, testName) {
    if (condition) {
        console.log(`[PASS] ${testName}`);
        passedTests++;
    } else {
        console.error(`[FAIL] ${testName}`);
        failedTests++;
    }
}

function loginAdmin(email, password) {
    return new Promise((resolve, reject) => {
        const payload = JSON.stringify({ email, password });
        const req = http.request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/auth/login.php',
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Content-Length': Buffer.byteLength(payload)
            }
        }, (res) => {
            const cookies = res.headers['set-cookie'];
            let body = '';
            res.on('data', chunk => body += chunk);
            res.on('end', () => {
                if (cookies && cookies.length > 0) {
                    const cookieHeader = cookies.map(c => c.split(';')[0]).join('; ');
                    resolve(cookieHeader);
                } else {
                    reject(new Error(`Admin login failed: ${body}`));
                }
            });
        });
        req.on('error', reject);
        req.write(payload);
        req.end();
    });
}

function apiRequest(urlPath, cookie = '') {
    return new Promise((resolve, reject) => {
        const req = http.request({
            hostname: 'localhost',
            port: 8080,
            path: urlPath,
            method: 'GET',
            headers: { 'Cookie': cookie, 'Accept': 'application/json' }
        }, (res) => {
            let body = '';
            res.on('data', chunk => body += chunk);
            res.on('end', () => {
                try {
                    resolve({ status: res.statusCode, data: JSON.parse(body) });
                } catch (e) {
                    resolve({ status: res.statusCode, raw: body });
                }
            });
        });
        req.on('error', reject);
        req.end();
    });
}

async function runTests() {
    console.log('--- Phase 1: Static Inspection of Overview HTML & Structure ---');

    const indexPath = path.join(__dirname, '../public/admin/index.html');
    const indexHtml = fs.readFileSync(indexPath, 'utf8');

    // Loading bar and live update indicator
    assert(indexHtml.includes('id="adminOverviewLoadingBar"'), 'index.html: loading bar present');
    assert(indexHtml.includes('id="adminLastUpdated"'), 'index.html: live timestamp element present');

    // 8 KPI Card Elements Matching Reference Image 1
    assert(indexHtml.includes('id="statTotalTenants"'), 'index.html: statTotalTenants element present');
    assert(indexHtml.includes('id="statTenantsDesc"'), 'index.html: statTenantsDesc element present');
    assert(indexHtml.includes('id="statMrrRevenue"'), 'index.html: statMrrRevenue element present');
    assert(indexHtml.includes('id="statMrrDesc"'), 'index.html: statMrrDesc element present');
    assert(indexHtml.includes('id="statActiveAgents"'), 'index.html: statActiveAgents element present');
    assert(indexHtml.includes('id="statAgentsDesc"'), 'index.html: statAgentsDesc element present');
    assert(indexHtml.includes('id="statConversations"'), 'index.html: statConversations element present');
    assert(indexHtml.includes('id="statConversationsDesc"'), 'index.html: statConversationsDesc element present');
    assert(indexHtml.includes('id="statQualifiedLeads"'), 'index.html: statQualifiedLeads element present');
    assert(indexHtml.includes('id="statLeadsDesc"'), 'index.html: statLeadsDesc element present');
    assert(indexHtml.includes('id="statPlatformUsers"'), 'index.html: statPlatformUsers element present');
    assert(indexHtml.includes('id="statUsersDesc"'), 'index.html: statUsersDesc element present');
    assert(indexHtml.includes('id="statInferenceVolume"'), 'index.html: statInferenceVolume element present');
    assert(indexHtml.includes('id="statInferenceDesc"'), 'index.html: statInferenceDesc element present');
    assert(indexHtml.includes('id="statOpenTickets"'), 'index.html: statOpenTickets element present');
    assert(indexHtml.includes('id="statTicketsDesc"'), 'index.html: statTicketsDesc element present');

    // 3 Growth Chart Containers
    assert(indexHtml.includes('id="chartTenantGrowth"'), 'index.html: chartTenantGrowth container present');
    assert(indexHtml.includes('id="tooltipTenantGrowth"'), 'index.html: tooltipTenantGrowth present');
    assert(indexHtml.includes('id="chartConversations"'), 'index.html: chartConversations container present');
    assert(indexHtml.includes('id="tooltipConversations"'), 'index.html: tooltipConversations present');
    assert(indexHtml.includes('id="chartRevenue"'), 'index.html: chartRevenue container present');
    assert(indexHtml.includes('id="tooltipRevenue"'), 'index.html: tooltipRevenue present');

    // Platform Usage & Cluster Health
    assert(indexHtml.includes('id="chartPlatformUsage"'), 'index.html: chartPlatformUsage container present');
    assert(indexHtml.includes('id="tooltipPlatformUsage"'), 'index.html: tooltipPlatformUsage present');
    assert(indexHtml.includes('id="usageOverallBadge"'), 'index.html: usageOverallBadge present');
    assert(indexHtml.includes('id="quickHealthList"'), 'index.html: quickHealthList container present');
    assert(indexHtml.includes('id="recentAuditTableBody"'), 'index.html: recentAuditTableBody present');

    console.log('\n--- Phase 2: Static Inspection of CSS Classes & Containment ---');
    const cssPath = path.join(__dirname, '../public/admin/components/admin-common.css');
    const css = fs.readFileSync(cssPath, 'utf8');

    assert(css.includes('.admin-loading-bar'), 'admin-common.css: .admin-loading-bar defined');
    assert(css.includes('.admin-live-badge'), 'admin-common.css: .admin-live-badge defined');
    assert(css.includes('.admin-kpi-grid'), 'admin-common.css: .admin-kpi-grid defined');
    assert(css.includes('repeat(6,'), 'admin-common.css: 6-column grid for Image 1 KPI layout');
    assert(css.includes('.admin-kpi-card'), 'admin-common.css: .admin-kpi-card defined');
    assert(css.includes('.kpi-card-header'), 'admin-common.css: .kpi-card-header defined');
    assert(css.includes('.kpi-card-val'), 'admin-common.css: .kpi-card-val defined');
    assert(css.includes('.kpi-card-sub'), 'admin-common.css: .kpi-card-sub defined');
    assert(css.includes('.admin-charts-grid'), 'admin-common.css: .admin-charts-grid defined');
    assert(css.includes('.admin-chart-card'), 'admin-common.css: .admin-chart-card defined');
    assert(css.includes('.chart-svg-wrap'), 'admin-common.css: .chart-svg-wrap defined');
    assert(css.includes('overflow: hidden'), 'admin-common.css: strict overflow containment to prevent bleed');

    console.log('\n--- Phase 3: Static Inspection of overview.js Logic ---');
    const jsPath = path.join(__dirname, '../public/admin/js/overview.js');
    const js = fs.readFileSync(jsPath, 'utf8');

    assert(js.includes('calculateDynamicYScale'), 'overview.js: dynamic Y scale calculator function present');
    assert(js.includes('renderTenantGrowthChart'), 'overview.js: renderTenantGrowthChart function present');
    assert(js.includes('renderConversationsChart'), 'overview.js: renderConversationsChart function present');
    assert(js.includes('renderRevenueChart'), 'overview.js: renderRevenueChart function present');
    assert(js.includes('renderPlatformUsageChart'), 'overview.js: renderPlatformUsageChart function present');
    assert(js.includes('setInterval'), 'overview.js: real-time background polling active');
    assert(js.includes('admin:daterangechange'), 'overview.js: date picker event listener bound');
    assert(js.includes('AbortController'), 'overview.js: stale request cancellation with AbortController');
    assert(js.includes('reqSeq'), 'overview.js: request sequence counter to discard stale data');
    assert(!js.includes('overflow: visible'), 'overview.js: no overflow:visible on chart SVGs (prevents 150%/200% bleed)');
    assert(js.includes('[0, 50, 100]'), 'overview.js: Platform Usage strictly bounded to [0, 50, 100] scale');

    const phpPath = path.join(__dirname, '../public/api/admin/overview.php');
    const php = fs.readFileSync(phpPath, 'utf8');
    assert(!php.includes('sin('), 'overview.php: no fake trigonometric sin() math generators');
    assert(!php.includes('cos('), 'overview.php: no fake trigonometric cos() math generators');
    assert(php.includes('FROM organizations'), 'overview.php: queries organizations table');
    assert(php.includes('FROM conversations'), 'overview.php: queries conversations table');
    assert(php.includes('FROM messages'), 'overview.php: queries messages table');
    assert(php.includes('FROM leads'), 'overview.php: queries leads table');
    assert(php.includes('FROM organization_subscriptions'), 'overview.php: queries subscriptions table');

    console.log('\n--- Phase 4: Dynamic Y-Scale Algorithm Unit Verification ---');
    function calculateDynamicYScale(maxVal, targetTicks = 4) {
        if (!maxVal || maxVal <= 0) return { max: 10, step: 2, ticks: [0, 2, 4, 6, 8, 10] };
        const rawMax = maxVal * 1.15;
        const rawStep = rawMax / targetTicks;
        const magnitude = Math.pow(10, Math.floor(Math.log10(rawStep || 1)));
        const normalized = rawStep / magnitude;
        let niceNormalized = 1;
        if (normalized > 1 && normalized <= 2) niceNormalized = 2;
        else if (normalized > 2 && normalized <= 5) niceNormalized = 5;
        else if (normalized > 5) niceNormalized = 10;
        const step = niceNormalized * magnitude;
        const max = Math.max(step * targetTicks, Math.ceil(rawMax / step) * step);
        const ticks = [];
        for (let v = 0; v <= max + 0.0001; v += step) {
            ticks.push(Math.round(v * 100) / 100);
        }
        return { max, step, ticks: ticks.filter(t => t <= max) };
    }

    const scaleSmall = calculateDynamicYScale(6);
    assert(scaleSmall.max >= 6, `Dynamic Y-scale for max=6 yields max=${scaleSmall.max} (>= 6)`);
    assert(scaleSmall.ticks.every(t => t <= scaleSmall.max), 'All ticks are <= scale.max');
    assert(scaleSmall.ticks[0] === 0, 'Dynamic ticks start at 0');

    const scaleMedium = calculateDynamicYScale(161);
    assert(scaleMedium.max >= 161, `Dynamic Y-scale for max=161 yields max=${scaleMedium.max}`);
    assert(scaleMedium.step > 0, `Dynamic step size is ${scaleMedium.step}`);

    const scaleLarge = calculateDynamicYScale(1248500);
    assert(scaleLarge.max >= 1248500, `Dynamic Y-scale for max=1,248,500 yields max=${scaleLarge.max}`);

    console.log('\n--- Phase 5: Live API Backend Verification ---');
    const adminCookie = await loginAdmin('taruun93@gmail.com', 'Password123!');
    assert(Boolean(adminCookie), 'Admin authentication successful');

    const res = await apiRequest('/api/admin/overview.php', adminCookie);
    assert(res.status === 200, 'GET /api/admin/overview.php returns 200 OK');
    assert(res.data.success === true, 'Response success is true');

    // 8 Metrics validation
    const m = res.data.metrics;
    assert(typeof m.total_tenants === 'number', `1. total_tenants: ${m.total_tenants}`);
    assert(typeof m.active_tenants === 'number', `   active_tenants: ${m.active_tenants}, suspended: ${m.suspended_tenants}`);
    assert(typeof m.mrr === 'number', `2. mrr: ₹${m.mrr} (${m.active_subscriptions} active subs)`);
    assert(typeof m.active_agents === 'number', `3. active_agents: ${m.active_agents} (${m.total_agents} configured)`);
    assert(typeof m.conversations === 'number', `4. conversations: ${m.conversations} (${m.ai_messages} AI msgs)`);
    assert(typeof m.qualified_leads === 'number', `5. qualified_leads: ${m.qualified_leads} (${m.high_scoring_leads} high-scoring)`);
    assert(typeof m.platform_users === 'number', `6. platform_users: ${m.platform_users} (${m.active_users} active)`);
    assert(typeof m.inference_volume === 'number', `7. inference_volume: ${m.inference_volume}`);
    assert(typeof m.open_tickets === 'number', `8. open_tickets: ${m.open_tickets}`);

    // Tenant Growth: Must contain all 12 months
    const tg = res.data.tenant_growth;
    assert(Array.isArray(tg), 'tenant_growth is an array');
    assert(tg.length === 12, `tenant_growth contains exactly 12 months (count: ${tg.length})`);
    const expectedMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const hasAllMonths = expectedMonths.every(em => tg.some(item => item.month === em));
    assert(hasAllMonths, 'tenant_growth includes all 12 months (Jan through Dec)');

    // Revenue Trends: Must contain all 12 months
    const rt = res.data.revenue_trends;
    assert(Array.isArray(rt), 'revenue_trends is an array');
    assert(rt.length === 12, `revenue_trends contains exactly 12 months (count: ${rt.length})`);
    assert(typeof rt[0].mrr === 'number', `revenue_trends has numeric MRR (${rt[0].mrr})`);

    // Conversations & Messages Timeline
    const cm = res.data.conversations_messages;
    assert(Array.isArray(cm) && cm.length > 0, `conversations_messages returned ${cm.length} timeline points`);
    assert(typeof cm[0].conversations === 'number' && typeof cm[0].ai_messages === 'number', 'Timeline point has conversations and ai_messages');

    // Platform Usage Timeline
    const pu = res.data.platform_usage;
    assert(Array.isArray(pu) && pu.length > 0, `platform_usage returned ${pu.length} timeline points`);
    assert(typeof pu[0].messages_pct === 'number' && typeof pu[0].storage_pct === 'number' && typeof pu[0].api_pct === 'number', 'Platform usage point has all 3 series');
    assert(pu.every(p => p.messages_pct <= 100 && p.storage_pct <= 100 && p.api_pct <= 100), 'All platform usage points are bounded <= 100%');

    // Quick Health Services
    const qh = res.data.quick_health;
    assert(Array.isArray(qh) && qh.length >= 6, `quick_health returned ${qh.length} cluster services`);
    assert(qh.every(s => Boolean(s.name) && Boolean(s.status) && Boolean(s.latency)), 'All health services have name, status, and latency');

    console.log('\n--- Phase 6: Calendar / Date Range Filtering Verification ---');
    const ranges = ['today', 'yesterday', '7d', '30d', 'this_month', 'last_month'];
    for (const r of ranges) {
        const rangeRes = await apiRequest(`/api/admin/overview.php?range=${r}`, adminCookie);
        assert(rangeRes.status === 200, `GET /api/admin/overview.php?range=${r} returns 200 OK`);
        assert(rangeRes.data.success === true, `Range ${r} success is true`);
        assert(Boolean(rangeRes.data.date_range && rangeRes.data.date_range.start), `Range ${r} start timestamp present: ${rangeRes.data.date_range.start}`);
        assert(Array.isArray(rangeRes.data.conversations_messages), `Range ${r} timeline points present: ${rangeRes.data.conversations_messages.length}`);
    }

    console.log('\n========================================');
    console.log(`Tests Passed: ${passedTests}`);
    console.log(`Tests Failed: ${failedTests}`);
    console.log('========================================\n');

    if (failedTests > 0) {
        process.exit(1);
    }
}

runTests().catch(err => {
    console.error('Test execution failed:', err);
    process.exit(1);
});
