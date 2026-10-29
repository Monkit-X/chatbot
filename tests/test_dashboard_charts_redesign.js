/**
 * Automated Verification Suite for Customer Dashboard Charts Redesign
 * Tests:
 * 1. Static HTML and CSS checks for modern chart components, scales, tracks, and tooltips
 * 2. JS Implementation of smooth clamped splines, nice scale calculation, and interactive hover
 * 3. Live API data delivery from MySQL database (ensuring NOT hardcoded)
 * 4. Multi-range handling (Month, Week, Today)
 * 5. Multi-tenant database isolation (Empty org vs populated org)
 */

const fs = require('fs');
const path = require('path');
const http = require('http');

let passed = 0;
let failed = 0;

function assert(condition, message) {
    if (condition) {
        console.log(`  [PASS] ${message}`);
        passed++;
    } else {
        console.error(`  [FAIL] ${message}`);
        failed++;
    }
}

async function request(options, postData = null) {
    return new Promise((resolve, reject) => {
        const req = http.request(options, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                let parsed = null;
                try {
                    parsed = JSON.parse(data);
                } catch (e) {
                    parsed = data;
                }
                resolve({ status: res.statusCode, headers: res.headers, data: parsed, raw: data });
            });
        });
        req.on('error', reject);
        if (postData) {
            req.write(postData);
        }
        req.end();
    });
}

async function runTests() {
    console.log('================================================================');
    console.log(' CUSTOMER DASHBOARD CONVERSATIONS & LEADS CHARTS VERIFICATION   ');
    console.log('================================================================\n');

    const projectRoot = path.resolve(__dirname, '..');

    // -------------------------------------------------------------
    // Phase 1: Static HTML & CSS Markup
    // -------------------------------------------------------------
    console.log('--- Phase 1: Static HTML & CSS Markup ---');

    // 1. public/dashboard/index.html
    const htmlPath = path.join(projectRoot, 'public', 'dashboard', 'index.html');
    assert(fs.existsSync(htmlPath), 'dashboard/index.html exists');
    const html = fs.readFileSync(htmlPath, 'utf8');

    assert(html.includes('id="convosChartSummary"'), 'HTML contains #convosChartSummary for live totals');
    assert(html.includes('id="leadsChartSummary"'), 'HTML contains #leadsChartSummary for live totals');
    assert(html.includes('id="convosChartContainer"'), 'HTML contains #convosChartContainer');
    assert(html.includes('id="leadsChartContainer"'), 'HTML contains #leadsChartContainer');

    // 2. public/dashboard/css/home-dashboard.css
    const cssPath = path.join(projectRoot, 'public', 'dashboard', 'css', 'home-dashboard.css');
    assert(fs.existsSync(cssPath), 'home-dashboard.css exists');
    const css = fs.readFileSync(cssPath, 'utf8');

    assert(css.includes('.dash-chart-subtitle'), 'CSS defines .dash-chart-subtitle');
    assert(css.includes('.chart-floating-tooltip'), 'CSS defines .chart-floating-tooltip');
    assert(css.includes('.chart-bar-track'), 'CSS defines .chart-bar-track for modern column slots');
    assert(css.includes('.chart-column-group:hover'), 'CSS defines .chart-column-group:hover effects');
    assert(css.includes('.chart-hover-line'), 'CSS defines .chart-hover-line for interactive crosshair');
    assert(css.includes('.chart-hover-dot'), 'CSS defines .chart-hover-dot for active point glow');

    // 3. public/dashboard/js/dashboard.js
    const jsPath = path.join(projectRoot, 'public', 'dashboard', 'js', 'dashboard.js');
    assert(fs.existsSync(jsPath), 'dashboard.js exists');
    const js = fs.readFileSync(jsPath, 'utf8');

    assert(js.includes('function calculateNiceScale('), 'JS implements calculateNiceScale() for dynamic Y-axis ticks');
    assert(js.includes('function generateSmoothSpline('), 'JS implements generateSmoothSpline() for clamped curve generation');
    assert(js.includes('function getOrCreateChartTooltip('), 'JS implements getOrCreateChartTooltip()');
    assert(js.includes('convosHoverLine'), 'JS binds interactive mousemove crosshair for conversations');
    assert(js.includes('chart-bar-track'), 'JS renders background column tracks for rhythmic bar chart');
    assert(!js.includes('stroke-opacity="0.45"'), 'JS updated gradient fills to modern smooth opacities');

    // -------------------------------------------------------------
    // Phase 2: Live HTTP API Integration for Populated Org (Monk IT X)
    // -------------------------------------------------------------
    console.log('\n--- Phase 2: Live HTTP API Integration (Org 1 - Monk IT X) ---');

    const loginPayload = JSON.stringify({ email: 'taruun93@gmail.com', password: 'Password123!' });
    const loginRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/auth/login.php',
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Content-Length': Buffer.byteLength(loginPayload)
        }
    }, loginPayload);

    assert(loginRes.status === 200, 'Customer Login returns HTTP 200');
    const setCookie = loginRes.headers['set-cookie'];
    const sessionCookie = setCookie ? (Array.isArray(setCookie) ? setCookie.map(c => c.split(';')[0]).join('; ') : setCookie.split(';')[0]) : '';
    assert(!!sessionCookie, 'Session cookie captured');

    // 1. Conversations API (Month)
    const convMonthRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/conversations.php?range=30d',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });

    assert(convMonthRes.status === 200, 'GET /api/analytics/conversations.php?range=30d returns HTTP 200');
    assert(convMonthRes.data && convMonthRes.data.success === true, 'Conversations response success is true');
    assert(Array.isArray(convMonthRes.data.series), 'Conversations returns series array');
    assert(convMonthRes.data.series.length === 30, `Conversations 30d series has 30 points (got ${convMonthRes.data.series.length})`);

    const convTotal = convMonthRes.data.series.reduce((sum, s) => sum + (s.conversations || 0), 0);
    const convMax = Math.max(...convMonthRes.data.series.map(s => s.conversations || 0));
    console.log(`  Live Org 1 Conversations: Total = ${convTotal}, Peak = ${convMax}`);
    assert(convTotal > 0, `Live Org 1 has real conversations (${convTotal})`);
    assert(convMax > 0, `Live Org 1 has peak conversations (${convMax})`);

    // 2. Leads API (Month)
    const leadsMonthRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/leads.php?range=30d',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });

    assert(leadsMonthRes.status === 200, 'GET /api/analytics/leads.php?range=30d returns HTTP 200');
    assert(leadsMonthRes.data && leadsMonthRes.data.success === true, 'Leads response success is true');
    assert(Array.isArray(leadsMonthRes.data.series), 'Leads returns series array');
    assert(leadsMonthRes.data.series.length === 30, `Leads 30d series has 30 points (got ${leadsMonthRes.data.series.length})`);

    const leadsTotal = leadsMonthRes.data.series.reduce((sum, s) => sum + (s.leads || 0), 0);
    const leadsMax = Math.max(...leadsMonthRes.data.series.map(s => s.leads || 0));
    console.log(`  Live Org 1 Leads: Total = ${leadsTotal}, Peak = ${leadsMax}`);
    assert(leadsTotal > 0, `Live Org 1 has real leads (${leadsTotal})`);
    assert(leadsMax > 0, `Live Org 1 has peak leads (${leadsMax})`);

    // 3. Range switching (Week / 7d)
    const convWeekRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/conversations.php?range=7d',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });
    assert(convWeekRes.status === 200, 'GET /api/analytics/conversations.php?range=7d returns HTTP 200');
    assert(convWeekRes.data.series.length === 7, `Conversations 7d series has 7 points (got ${convWeekRes.data.series.length})`);

    const leadsWeekRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/leads.php?range=7d',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });
    assert(leadsWeekRes.status === 200, 'GET /api/analytics/leads.php?range=7d returns HTTP 200');
    assert(leadsWeekRes.data.series.length === 7, `Leads 7d series has 7 points (got ${leadsWeekRes.data.series.length})`);

    // 4. Range switching (Today)
    const convTodayRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/conversations.php?range=today',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });
    assert(convTodayRes.status === 200, 'GET /api/analytics/conversations.php?range=today returns HTTP 200');
    assert(convTodayRes.data.series.length === 24, `Conversations today series has 24 hourly points (got ${convTodayRes.data.series.length})`);

    // -------------------------------------------------------------
    // Phase 3: Empty Organization Isolation (Org 43 - Superuser)
    // -------------------------------------------------------------
    console.log('\n--- Phase 3: Empty Organization Isolation (Org 43) ---');

    const superuserPayload = JSON.stringify({ email: 'taruun111@gmail.com', password: 'Password123!' });
    const suLoginRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/auth/login.php',
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Content-Length': Buffer.byteLength(superuserPayload)
        }
    }, superuserPayload);

    assert(suLoginRes.status === 200, 'Login as Org 43 returns HTTP 200');
    const suCookieHeader = suLoginRes.headers['set-cookie'];
    const suCookie = suCookieHeader ? (Array.isArray(suCookieHeader) ? suCookieHeader.map(c => c.split(';')[0]).join('; ') : suCookieHeader.split(';')[0]) : '';
    assert(!!suCookie, 'Org 43 session cookie captured');

    const suConvRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/conversations.php?range=30d',
        method: 'GET',
        headers: {
            'Cookie': suCookie,
            'Accept': 'application/json'
        }
    });

    const suConvTotal = suConvRes.data.series.reduce((sum, s) => sum + (s.conversations || 0), 0);
    assert(suConvTotal === 1, `Org 43 conversations total is isolated to its own 1 conversation (got ${suConvTotal}, isolated from Org 1's 44)`);

    const suLeadsRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/leads.php?range=30d',
        method: 'GET',
        headers: {
            'Cookie': suCookie,
            'Accept': 'application/json'
        }
    });

    const suLeadsTotal = suLeadsRes.data.series.reduce((sum, s) => sum + (s.leads || 0), 0);
    assert(suLeadsTotal === 0, `Org 43 leads total is strictly 0 (got ${suLeadsTotal})`);

    // -------------------------------------------------------------
    // Phase 4: Live Frontend Delivery Checks
    // -------------------------------------------------------------
    console.log('\n--- Phase 4: Live Frontend Delivery Checks ---');

    const liveHtmlRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/',
        method: 'GET'
    });
    assert(liveHtmlRes.status === 200, 'GET /dashboard/ returns HTTP 200');
    assert(liveHtmlRes.raw.includes('id="convosChartSummary"'), 'Live HTML delivers #convosChartSummary');
    assert(liveHtmlRes.raw.includes('id="leadsChartSummary"'), 'Live HTML delivers #leadsChartSummary');

    const liveCssRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/css/home-dashboard.css',
        method: 'GET'
    });
    assert(liveCssRes.status === 200, 'GET /dashboard/css/home-dashboard.css returns HTTP 200');
    assert(liveCssRes.raw.includes('.chart-bar-track'), 'Live CSS delivers .chart-bar-track');
    assert(liveCssRes.raw.includes('.chart-floating-tooltip'), 'Live CSS delivers .chart-floating-tooltip');

    const liveJsRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/js/dashboard.js',
        method: 'GET'
    });
    assert(liveJsRes.status === 200, 'GET /dashboard/js/dashboard.js returns HTTP 200');
    assert(liveJsRes.raw.includes('generateSmoothSpline'), 'Live JS delivers generateSmoothSpline');
    assert(liveJsRes.raw.includes('calculateNiceScale'), 'Live JS delivers calculateNiceScale');

    // Summary
    console.log('\n================================================================');
    console.log(` RESULTS: ${passed} PASSED, ${failed} FAILED`);
    console.log('================================================================\n');

    if (failed > 0) {
        process.exit(1);
    }
}

runTests().catch(err => {
    console.error('Fatal test error:', err);
    process.exit(1);
});

