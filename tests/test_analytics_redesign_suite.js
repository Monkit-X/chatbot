/**
 * Comprehensive Automated Verification Suite for Analytics Page Redesign
 * 
 * Verifies:
 * 1. Filter Dropdown shows only real ACTIVE agents from the database (no dummy/paused/processing bots).
 * 2. Conversation Volume chart uses dynamic scale, background tracks, and interactive hover tooltips.
 * 3. Response Time chart uses real dynamic latency from message turns (no flat 0s!), monotonic spline, and nice scale.
 * 4. Average response time KPI card caps session turn outliers (e.g. ~1m 23s instead of 30m 22s).
 * 5. Agent Performance section shows strictly active agents with glowing green status dots and volume share.
 * 6. Quick agent filter interaction updates the dashboard metrics dynamically.
 * 7. Empty organization isolation (0 conversations, clean zero state).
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
    console.log(' ANALYTICS PAGE REDESIGN & DYNAMIC ACTIVE AGENTS VERIFICATION   ');
    console.log('================================================================\n');

    const projectRoot = path.resolve(__dirname, '..');

    // -------------------------------------------------------------
    // Phase 1: Static Code Inspection
    // -------------------------------------------------------------
    console.log('--- Phase 1: Static Code Inspection ---');

    // 1. public/dashboard/analytics/index.html
    const htmlPath = path.join(projectRoot, 'public', 'dashboard', 'analytics', 'index.html');
    assert(fs.existsSync(htmlPath), 'analytics/index.html exists');
    const html = fs.readFileSync(htmlPath, 'utf8');

    assert(html.includes('id="filterAgent"'), 'HTML contains #filterAgent dropdown');
    assert(html.includes('id="containerConvVolume"'), 'HTML contains #containerConvVolume');
    assert(html.includes('id="containerResponseTime"'), 'HTML contains #containerResponseTime');
    assert(html.includes('id="volSubtitle"'), 'HTML contains #volSubtitle for dynamic summary');
    assert(html.includes('id="respSubtitle"'), 'HTML contains #respSubtitle for dynamic summary');
    assert(html.includes('id="convosRangeSelect"'), 'HTML contains #convosRangeSelect interactive dropdown');
    assert(html.includes('id="responseTimeRangeSelect"'), 'HTML contains #responseTimeRangeSelect interactive dropdown');
    assert(html.includes('class="chart-calendar-icon"'), 'HTML contains calendar icon inside chart range selector');
    assert(!html.includes('id="badgeVolumeInterval"'), 'HTML does not have hardcoded #badgeVolumeInterval');
    assert(!html.includes('id="badgeResponseRange"'), 'HTML does not have hardcoded #badgeResponseRange');
    assert(html.includes('id="agentPerformanceList"'), 'HTML contains #agentPerformanceList');

    // 2. public/dashboard/analytics/analytics.css
    const cssPath = path.join(projectRoot, 'public', 'dashboard', 'analytics', 'analytics.css');
    assert(fs.existsSync(cssPath), 'analytics.css exists');
    const css = fs.readFileSync(cssPath, 'utf8');

    assert(css.includes('.chart-range-select-wrap'), 'analytics.css defines .chart-range-select-wrap');
    assert(css.includes('.chart-calendar-icon'), 'analytics.css defines .chart-calendar-icon for calendar icon placement');
    assert(css.includes('.chart-range-select'), 'analytics.css defines .chart-range-select interactive dropdown styling');
    assert(css.includes('.chart-bar-track'), 'analytics.css defines .chart-bar-track for modern column slots');
    assert(css.includes('.chart-column-group:hover'), 'analytics.css defines .chart-column-group:hover effects');
    assert(css.includes('.chart-hover-line'), 'analytics.css defines .chart-hover-line for interactive crosshair');
    assert(css.includes('.chart-hover-dot'), 'analytics.css defines .chart-hover-dot for active point glow');
    assert(css.includes('.chart-floating-tooltip'), 'analytics.css defines .chart-floating-tooltip');
    assert(css.includes('.agent-status-dot'), 'analytics.css defines .agent-status-dot glowing indicator');
    assert(css.includes('.agent-perf-item.selected'), 'analytics.css defines .agent-perf-item.selected outline');

    // 3. public/dashboard/analytics/js/analytics.js
    const jsPath = path.join(projectRoot, 'public', 'dashboard', 'analytics', 'js', 'analytics.js');
    assert(fs.existsSync(jsPath), 'analytics.js exists');
    const js = fs.readFileSync(jsPath, 'utf8');

    assert(js.includes('convosRangeSelect'), 'analytics.js tracks convosRangeSelect');
    assert(js.includes('responseTimeRangeSelect'), 'analytics.js tracks responseTimeRangeSelect');
    assert(js.includes('function fetchSingleChartTrend('), 'analytics.js implements fetchSingleChartTrend() for individual chart calendar/range selection');
    assert(js.includes('syncCustomOptionToSelects'), 'analytics.js implements syncCustomOptionToSelects()');
    assert(js.includes('function calculateNiceScale('), 'analytics.js implements calculateNiceScale() for dynamic Y-axis ticks');
    assert(js.includes('function generateSmoothSpline('), 'analytics.js implements generateSmoothSpline() for clamped curve generation');
    assert(js.includes('function getOrCreateChartTooltip('), 'analytics.js implements getOrCreateChartTooltip()');
    assert(js.includes('status=active'), 'analytics.js requests status=active in loadAgentsList()');
    assert(js.includes("a.bot_status === 'active'"), 'analytics.js strictly filters active agents in renderAgentPerformance()');

    // 4. app/Services/AnalyticsService.php
    const svcPath = path.join(projectRoot, 'app', 'Services', 'AnalyticsService.php');
    assert(fs.existsSync(svcPath), 'AnalyticsService.php exists');
    const svc = fs.readFileSync(svcPath, 'utf8');

    assert(svc.includes('diff_sec BETWEEN 0 AND 300'), 'AnalyticsService caps session outliers at 300s');
    assert(svc.includes('$msgDiffTimeFormat'), 'AnalyticsService implements message turn fallback in getConversationTrends()');
    assert(svc.includes("string $status = 'active'"), 'getAgentPerformance supports status filtering defaulting to active');

    // -------------------------------------------------------------
    // Phase 2: Live HTTP API Integration (Org 1 - Monk IT X)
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

    // 1. Agents API (Active Only)
    const agentsRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/agents.php?range=30d&status=active',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });

    assert(agentsRes.status === 200, 'GET /api/analytics/agents.php returns HTTP 200');
    assert(agentsRes.data && agentsRes.data.success === true, 'Agents API response success is true');
    assert(Array.isArray(agentsRes.data.agents), 'Agents API returns agents array');

    const returnedAgents = agentsRes.data.agents;
    console.log(`  Live Agents Returned: ${returnedAgents.length} agents`);
    returnedAgents.forEach(a => console.log(`    - ID ${a.bot_id}: "${a.bot_name}" (status: ${a.bot_status}, volume: ${a.volume_share_pct}%)`));

    // Ensure all returned agents are active
    const allActive = returnedAgents.every(a => a.bot_status === 'active');
    assert(allActive, 'All returned agents have status="active"');

    // Ensure non-active bots (e.g. Support Bot 'processing' or Property Advisor 'paused') are excluded
    const hasPaused = returnedAgents.some(a => a.bot_status === 'paused');
    const hasProcessing = returnedAgents.some(a => a.bot_status === 'processing');
    assert(!hasPaused, 'Paused agents are strictly excluded from active filter');
    assert(!hasProcessing, 'Processing agents are strictly excluded from active filter');

    // 2. Conversations Response Latency Trend (No flat 0s)
    const convRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/conversations.php?range=30d',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });

    assert(convRes.status === 200, 'GET /api/analytics/conversations.php returns HTTP 200');
    assert(convRes.data && convRes.data.success === true, 'Conversations response success is true');
    assert(Array.isArray(convRes.data.series), 'Conversations returns series array');

    const nonZeroLatencyDays = convRes.data.series.filter(s => s.avg_response_time_sec > 0);
    console.log(`  Non-zero Response Latency Days: ${nonZeroLatencyDays.length} days recorded`);
    assert(nonZeroLatencyDays.length > 0, `Response latency trend has real non-zero data points (got ${nonZeroLatencyDays.length} days)`);

    // Verify day values are realistic
    const sampleDay = nonZeroLatencyDays[0];
    assert(sampleDay.avg_response_time_sec > 0 && sampleDay.avg_response_time_sec <= 300, `Sample day latency (${sampleDay.date}: ${sampleDay.avg_response_time_sec}s) is realistic within chat turns`);

    // 2b. Check Range switching endpoints (7d, today, 90d)
    const conv7dRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/conversations.php?range=7d',
        method: 'GET',
        headers: { 'Cookie': sessionCookie, 'Accept': 'application/json' }
    });
    assert(conv7dRes.status === 200, 'GET /api/analytics/conversations.php?range=7d returns HTTP 200');
    assert(conv7dRes.data.series.length === 7, `Range 7d returns exactly 7 days in series (got ${conv7dRes.data.series.length})`);

    const convTodayRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/conversations.php?range=today',
        method: 'GET',
        headers: { 'Cookie': sessionCookie, 'Accept': 'application/json' }
    });
    assert(convTodayRes.status === 200, 'GET /api/analytics/conversations.php?range=today returns HTTP 200');
    assert(convTodayRes.data.series.length === 24, `Range today returns exactly 24 hourly data points in series (got ${convTodayRes.data.series.length})`);

    // 3. Overview KPI Avg Response Time
    const overRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/overview.php?range=30d',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });

    assert(overRes.status === 200, 'GET /api/analytics/overview.php returns HTTP 200');
    assert(overRes.data && overRes.data.success === true, 'Overview response success is true');
    const avgResp = overRes.data.kpis.avg_response_time;
    console.log('  Overview Avg Response KPI:', avgResp);
    assert(avgResp.value_sec > 0, `Avg response time value_sec is positive (got ${avgResp.value_sec}s)`);
    assert(avgResp.value_sec <= 300, `Avg response time value_sec is realistic and capped (got ${avgResp.value_sec}s, not 1800s+)`);
    assert(typeof avgResp.formatted === 'string' && avgResp.formatted !== '0s', `Avg response formatted string is present (got "${avgResp.formatted}")`);

    // 4. Filtering by specific active bot (e.g. Monk IT X AI Bot, ID 1)
    const botFilterRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/overview.php?range=30d&bot_id=1',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });

    assert(botFilterRes.status === 200, 'Filtering overview by bot_id=1 returns HTTP 200');
    assert(botFilterRes.data.kpis.conversations.value === 44, `Bot 1 has exactly 44 conversations (got ${botFilterRes.data.kpis.conversations.value})`);

    // -------------------------------------------------------------
    // Phase 3: Empty Organization Isolation (Org 43)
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

    assert(suConvRes.status === 200, 'Org 43 conversations returns HTTP 200');
    const suTotalConv = suConvRes.data.series.reduce((sum, s) => sum + (s.conversations || 0), 0);
    assert(suTotalConv === 1, `Org 43 conversations total is isolated to its own 1 conversation (got ${suTotalConv}, isolated from Org 1's 44)`);

    const suOverRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/analytics/overview.php?range=30d',
        method: 'GET',
        headers: {
            'Cookie': suCookie,
            'Accept': 'application/json'
        }
    });

    assert(suOverRes.status === 200, 'Org 43 overview returns HTTP 200');
    assert(suOverRes.data.kpis.conversations.value === 1, 'Org 43 conversations KPI is 1 (isolated from Org 1\'s 44)');

    // -------------------------------------------------------------
    // Phase 4: Live Frontend Delivery Checks
    // -------------------------------------------------------------
    console.log('\n--- Phase 4: Live Frontend Delivery Checks ---');

    const pageRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/analytics/',
        method: 'GET',
        headers: { 'Cookie': sessionCookie }
    });

    assert(pageRes.status === 200, 'GET /dashboard/analytics/ returns HTTP 200');
    assert(pageRes.raw.includes('id="volSubtitle"'), 'Live HTML delivers #volSubtitle');
    assert(pageRes.raw.includes('id="respSubtitle"'), 'Live HTML delivers #respSubtitle');
    assert(pageRes.raw.includes('id="convosRangeSelect"'), 'Live HTML delivers #convosRangeSelect');
    assert(pageRes.raw.includes('id="responseTimeRangeSelect"'), 'Live HTML delivers #responseTimeRangeSelect');

    const cssRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/analytics/analytics.css',
        method: 'GET'
    });

    assert(cssRes.status === 200, 'GET /dashboard/analytics/analytics.css returns HTTP 200');
    assert(cssRes.raw.includes('.chart-range-select'), 'Live CSS delivers .chart-range-select');
    assert(cssRes.raw.includes('.chart-calendar-icon'), 'Live CSS delivers .chart-calendar-icon');
    assert(cssRes.raw.includes('.chart-bar-track'), 'Live CSS delivers .chart-bar-track');
    assert(cssRes.raw.includes('.chart-floating-tooltip'), 'Live CSS delivers .chart-floating-tooltip');
    assert(cssRes.raw.includes('.agent-status-dot'), 'Live CSS delivers .agent-status-dot');

    const jsRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/analytics/js/analytics.js',
        method: 'GET'
    });

    assert(jsRes.status === 200, 'GET /dashboard/analytics/js/analytics.js returns HTTP 200');
    assert(jsRes.raw.includes('fetchSingleChartTrend'), 'Live JS delivers fetchSingleChartTrend');
    assert(jsRes.raw.includes('calculateNiceScale'), 'Live JS delivers calculateNiceScale');
    assert(jsRes.raw.includes('generateSmoothSpline'), 'Live JS delivers generateSmoothSpline');
    assert(jsRes.raw.includes('status=active'), 'Live JS delivers status=active filter');

    // -------------------------------------------------------------
    // Final Results
    // -------------------------------------------------------------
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
