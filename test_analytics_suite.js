/**
 * Comprehensive Analytics Module End-to-End Test Suite
 */
const http = require('http');

const BASE_URL = 'http://localhost:8080';

let cookiesTenant1 = '';
let cookiesTenant2 = '';
let cookiesViewer = '';

function request(urlPath, method = 'GET', data = null, cookies = '') {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const headers = {
            'Accept': 'application/json'
        };

        if (cookies) {
            headers['Cookie'] = cookies;
        }

        let body = null;
        if (data !== null) {
            if (typeof data === 'object') {
                body = JSON.stringify(data);
                headers['Content-Type'] = 'application/json';
            } else {
                body = String(data);
            }
            headers['Content-Length'] = Buffer.byteLength(body);
        }

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method: method,
            headers: headers
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(resBody);
                } catch (e) {}

                const setCookie = res.headers['set-cookie'];
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    setCookie: setCookie ? setCookie.map(c => c.split(';')[0]).join('; ') : '',
                    body: resBody,
                    json: json
                });
            });
        });

        req.on('error', reject);
        if (body) req.write(body);
        req.end();
    });
}

function formLogin(email, password) {
    return new Promise((resolve, reject) => {
        const url = new URL('/api/auth/login.php', BASE_URL);
        const postData = JSON.stringify({ email, password });

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname,
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Content-Length': Buffer.byteLength(postData)
            }
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(resBody); } catch (e) {}
                const setCookie = res.headers['set-cookie'];
                resolve({
                    status: res.statusCode,
                    json: json,
                    cookies: setCookie ? setCookie.map(c => c.split(';')[0]).join('; ') : ''
                });
            });
        });

        req.on('error', reject);
        req.write(postData);
        req.end();
    });
}

async function runTests() {
    console.log('====================================================');
    console.log('ANALYTICS MODULE - COMPREHENSIVE TEST SUITE');
    console.log('====================================================\n');

    let passed = 0;
    let failed = 0;

    function assert(condition, message) {
        if (condition) {
            console.log(`[PASS] ${message}`);
            passed++;
        } else {
            console.error(`[FAIL] ${message}`);
            failed++;
        }
    }

    try {
        // Step 1: Authentication
        console.log('--- Step 1: Authentication ---');
        const loginT1 = await formLogin('taruun93@gmail.com', 'Password123!');
        assert(loginT1.status === 200 && loginT1.json && loginT1.json.success, 'Tenant 1 (Monk IT X Owner) Login');
        cookiesTenant1 = loginT1.cookies;

        const loginT2 = await formLogin('acme_admin@example.com', 'Password123!');
        assert(loginT2.status === 200 && loginT2.json && loginT2.json.success, 'Tenant 2 (Acme Corp Owner) Login');
        cookiesTenant2 = loginT2.cookies;

        const loginViewer = await formLogin('viewer@example.com', 'Password123!');
        assert(loginViewer.status === 200 && loginViewer.json && loginViewer.json.success, 'Tenant 1 Viewer Login');
        cookiesViewer = loginViewer.cookies;

        // Step 2: Overview Endpoint
        console.log('\n--- Step 2: Analytics Overview API ---');
        const overview30d = await request('/api/analytics/overview.php?range=30d', 'GET', null, cookiesTenant1);
        assert(overview30d.status === 200, 'Get 30d Overview HTTP 200');
        assert(overview30d.json && overview30d.json.success, 'Overview JSON success is true');
        assert(overview30d.json.kpis && typeof overview30d.json.kpis.conversations.value === 'number', 'Contains conversations metric');
        assert(overview30d.json.kpis.unique_users && typeof overview30d.json.kpis.unique_users.value === 'number', 'Contains unique_users metric');
        assert(overview30d.json.kpis.ai_messages && typeof overview30d.json.kpis.ai_messages.value === 'number', 'Contains ai_messages metric');
        assert(overview30d.json.kpis.avg_response_time && overview30d.json.kpis.avg_response_time.formatted, 'Contains avg_response_time metric');
        assert(overview30d.json.kpis.resolution_rate && typeof overview30d.json.kpis.resolution_rate.value_pct === 'number', 'Contains resolution_rate metric');
        assert(overview30d.json.kpis.leads_generated && typeof overview30d.json.kpis.leads_generated.value === 'number', 'Contains leads_generated metric');
        assert(overview30d.json.kpis.qualified_leads && typeof overview30d.json.kpis.qualified_leads.conversion_rate_pct === 'number', 'Contains qualified_leads conversion_rate_pct');
        assert(overview30d.json.status_breakdown && overview30d.json.status_breakdown.open, 'Contains status_breakdown');

        // Test other range presets
        const overview7d = await request('/api/analytics/overview.php?range=7d', 'GET', null, cookiesTenant1);
        assert(overview7d.status === 200 && overview7d.json.date_range.range === '7d', '7d preset returns 7d range');

        const overviewToday = await request('/api/analytics/overview.php?range=today', 'GET', null, cookiesTenant1);
        assert(overviewToday.status === 200 && overviewToday.json.date_range.range === 'today', 'Today preset returns today range');

        const overview90d = await request('/api/analytics/overview.php?range=90d', 'GET', null, cookiesTenant1);
        assert(overview90d.status === 200 && overview90d.json.date_range.range === '90d', '90d preset returns 90d range');

        const overviewCustom = await request('/api/analytics/overview.php?range=custom&start_date=2026-10-01&end_date=2026-10-09', 'GET', null, cookiesTenant1);
        assert(overviewCustom.status === 200 && overviewCustom.json.date_range.range === 'custom', 'Custom date range handled correctly');

        // Step 3: Conversation Trends API
        console.log('\n--- Step 3: Conversation Trends API ---');
        const trendsRes = await request('/api/analytics/conversations.php?range=30d', 'GET', null, cookiesTenant1);
        assert(trendsRes.status === 200 && trendsRes.json.success, 'Get Conversation Trends HTTP 200');
        assert(Array.isArray(trendsRes.json.series) && trendsRes.json.series.length === 30, 'Returns continuous 30-day timeline series');
        assert(trendsRes.json.series[0].label && typeof trendsRes.json.series[0].conversations === 'number', 'Series bucket structure valid');

        const trendsHourly = await request('/api/analytics/conversations.php?range=today', 'GET', null, cookiesTenant1);
        assert(trendsHourly.status === 200 && trendsHourly.json.grouping === 'hour', 'Today range groups by hour');
        assert(Array.isArray(trendsHourly.json.series) && trendsHourly.json.series.length === 24, 'Returns 24 hourly buckets for today');

        // Step 4: Lead Analytics & Funnel API
        console.log('\n--- Step 4: Lead Analytics & Funnel API ---');
        const leadsRes = await request('/api/analytics/leads.php?range=30d', 'GET', null, cookiesTenant1);
        assert(leadsRes.status === 200 && leadsRes.json.success, 'Get Lead Analytics HTTP 200');
        assert(Array.isArray(leadsRes.json.funnel) && leadsRes.json.funnel.length >= 4, 'Funnel contains 4 progression stages');
        assert(leadsRes.json.status_distribution && typeof leadsRes.json.status_distribution.QUALIFIED === 'number', 'Status distribution contains QUALIFIED count');
        assert(Array.isArray(leadsRes.json.assignments), 'Contains lead assignment distribution');

        // Step 5: Agent Performance API
        console.log('\n--- Step 5: Agent Performance API ---');
        const agentsRes = await request('/api/analytics/agents.php?range=30d', 'GET', null, cookiesTenant1);
        assert(agentsRes.status === 200 && agentsRes.json.success, 'Get Agent Performance HTTP 200');
        assert(Array.isArray(agentsRes.json.agents) && agentsRes.json.agents.length > 0, 'Tenant 1 has at least 1 agent returned');
        const firstAgent = agentsRes.json.agents[0];
        assert(firstAgent.bot_name && typeof firstAgent.volume_share_pct === 'number', 'Agent performance object has bot_name and volume_share_pct');
        assert(typeof firstAgent.resolution_rate_pct === 'number', 'Agent has resolution_rate_pct');

        // Step 6: Channel Performance API
        console.log('\n--- Step 6: Channel Performance API ---');
        const channelsRes = await request('/api/analytics/channels.php?range=30d', 'GET', null, cookiesTenant1);
        assert(channelsRes.status === 200 && channelsRes.json.success, 'Get Channel Performance HTTP 200');
        assert(Array.isArray(channelsRes.json.channels) && channelsRes.json.channels.length > 0, 'Channels array returned');
        assert(channelsRes.json.channels.some(c => c.channel_type === 'widget'), 'Website Widget channel present');

        // Step 7: CSV Export API
        console.log('\n--- Step 7: CSV Export API ---');
        const exportRes = await request('/api/analytics/export.php?range=30d', 'GET', null, cookiesTenant1);
        assert(exportRes.status === 200, 'CSV Export returns HTTP 200');
        assert(exportRes.headers['content-type'].includes('text/csv'), 'Content-Type header is text/csv');
        assert(exportRes.body.includes('Monk IT X AI Analytics Report'), 'CSV contains report header');
        assert(exportRes.body.includes('Total Conversations'), 'CSV contains KPI summary');
        assert(exportRes.body.includes('DAILY TIMELINE DATA'), 'CSV contains timeline section');
        assert(exportRes.body.includes('AGENT PERFORMANCE'), 'CSV contains agent performance section');

        // Step 8: Multi-Tenant Isolation & Security
        console.log('\n--- Step 8: Multi-Tenant Security & Isolation Tests ---');
        // Unauthenticated request
        const unauthRes = await request('/api/analytics/overview.php', 'GET', null, '');
        assert(unauthRes.status === 401, 'Unauthenticated request rejected with HTTP 401');

        // Tenant 2 isolation
        const t2Overview = await request('/api/analytics/overview.php?range=30d', 'GET', null, cookiesTenant2);
        assert(t2Overview.status === 200 && t2Overview.json.success, 'Tenant 2 can fetch own overview');

        // Tenant 2 cannot access Tenant 1 bot analytics
        const t2BotAccessDenied = await request(`/api/analytics/overview.php?bot_id=${firstAgent.bot_id}`, 'GET', null, cookiesTenant2);
        assert(t2BotAccessDenied.status === 403, 'Tenant 2 is FORBIDDEN from accessing Tenant 1 bot analytics (HTTP 403)');

        // Step 9: RBAC Enforcement
        console.log('\n--- Step 9: RBAC Enforcement ---');
        const viewerOverview = await request('/api/analytics/overview.php?range=30d', 'GET', null, cookiesViewer);
        assert(viewerOverview.status === 200 && viewerOverview.json.success, 'Viewer role CAN view analytics overview (analytics.view)');

        const viewerExport = await request('/api/analytics/export.php?range=30d', 'GET', null, cookiesViewer);
        assert(viewerExport.status === 200, 'Viewer role CAN export analytics CSV (analytics.export)');

        // Step 10: Regression Tests on Existing Modules
        console.log('\n--- Step 10: Regression Tests on Existing Modules ---');
        const agentsReg = await request('/api/agents/index.php', 'GET', null, cookiesTenant1);
        assert(agentsReg.status === 200, 'AI Agents API regression check HTTP 200');

        const convReg = await request('/api/conversations/index.php', 'GET', null, cookiesTenant1);
        assert(convReg.status === 200, 'Conversations API regression check HTTP 200');

        const leadsReg = await request('/api/leads/index.php', 'GET', null, cookiesTenant1);
        assert(leadsReg.status === 200, 'Contacts & Leads API regression check HTTP 200');

        const channelsReg = await request('/api/channels/index.php', 'GET', null, cookiesTenant1);
        assert(channelsReg.status === 200, 'Channels API regression check HTTP 200');

        const webhooksReg = await request('/api/integrations/webhooks/index.php', 'GET', null, cookiesTenant1);
        assert(webhooksReg.status === 200, 'Integrations API regression check HTTP 200');

        const autoReg = await request('/api/automation/overview.php', 'GET', null, cookiesTenant1);
        assert(autoReg.status === 200, 'Automation API regression check HTTP 200');

    } catch (err) {
        console.error('Test execution exception:', err);
        failed++;
    }

    console.log('\n====================================================');
    console.log(`TEST RESULTS: ${passed} PASSED, ${failed} FAILED`);
    console.log('====================================================');

    process.exit(failed > 0 ? 1 : 0);
}

runTests();
