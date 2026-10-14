/**
 * Comprehensive Dashboard Real Metrics & Database Calculations Verification Test Suite
 */
const http = require('http');

const BASE_URL = 'http://localhost:8080';

let cookiesTenant1 = '';
let cookiesTenant2 = '';

function request(urlPath, method = 'GET', data = null, cookies = '') {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const headers = { 'Accept': 'application/json' };
        if (cookies) headers['Cookie'] = cookies;

        let body = null;
        if (data !== null) {
            body = typeof data === 'object' ? JSON.stringify(data) : String(data);
            headers['Content-Type'] = 'application/json';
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
                try { json = JSON.parse(resBody); } catch (e) {}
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
    console.log('CUSTOMER DASHBOARD REAL METRICS RECONCILIATION SUITE');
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
        // Step 1: Login
        console.log('--- Step 1: Authentication ---');
        const loginT1 = await formLogin('taruun93@gmail.com', 'Password123!');
        assert(loginT1.status === 200 && loginT1.json?.success, 'Tenant 1 (Monk IT X Owner) Login');
        cookiesTenant1 = loginT1.cookies;

        const loginT2 = await formLogin('acme_admin@example.com', 'Password123!');
        assert(loginT2.status === 200 && loginT2.json?.success, 'Tenant 2 (Acme Corp Owner) Login');
        cookiesTenant2 = loginT2.cookies;

        // Step 2: Verification of All 6 KPI Cards against Database Truth
        console.log('\n--- Step 2: Reconciliation of 6 KPI Cards ---');
        const overviewRes = await request('/api/analytics/overview.php?range=30d', 'GET', null, cookiesTenant1);
        assert(overviewRes.status === 200 && overviewRes.json?.success, 'Fetch Tenant 1 Overview (30d)');
        const kpis = overviewRes.json.kpis;

        // KPI A: Conversations
        assert(kpis.conversations.value === 6, `KPI Conversations count equals real database conversations (expected 6, got ${kpis.conversations.value})`);
        assert(kpis.conversations.open === 5, `KPI Open conversations count equals real database records (expected 5, got ${kpis.conversations.open})`);
        assert(kpis.conversations.resolved === 1, `KPI Resolved conversations count equals real database records (expected 1, got ${kpis.conversations.resolved})`);

        // KPI B: Leads
        assert(kpis.leads_generated.value === 33, `KPI Leads count equals real database records (expected 33, got ${kpis.leads_generated.value})`);
        assert(kpis.qualified_leads.value === 25, `KPI Qualified + Converted leads equals database count (expected 25, got ${kpis.qualified_leads.value})`);

        // KPI C: AI Messages (Excluding Customer Messages)
        assert(kpis.ai_messages.value === 45, `KPI AI Messages count strictly equals role='assistant' (expected 45, got ${kpis.ai_messages.value})`);
        assert(kpis.ai_messages.user_messages === 58, `AI Messages breakdown verifies customer messages separated (expected 58 user msgs, got ${kpis.ai_messages.user_messages})`);
        assert(kpis.ai_messages.total_messages === 103, `Total messages sum reconciles (45 + 58 = 103, got ${kpis.ai_messages.total_messages})`);

        // KPI D: Resolution Rate
        // 1 resolved out of 6 conversations = 16.7%
        assert(kpis.resolution_rate.value_pct === 16.7, `KPI Resolution Rate formula (1 / 6 * 100 = 16.7%, got ${kpis.resolution_rate.value_pct}%)`);

        // KPI E: Active Users
        assert(kpis.active_users && typeof kpis.active_users.value === 'number', 'KPI Active Users metric present');
        assert(kpis.active_users.value === 6, `Active Users matches distinct active conversation sessions (expected 6, got ${kpis.active_users.value})`);
        assert(kpis.unique_users.value === 6, `unique_users backward compatibility retained (value 6)`);

        // KPI F: Total Usage
        assert(kpis.total_usage !== undefined, 'KPI Total Usage metric present');
        assert(kpis.total_usage.value === 0, `Total Usage shows actual tracked tokens (expected 0, got ${kpis.total_usage.value})`);
        assert(kpis.total_usage.formatted === '0 tokens', `Total Usage formatted correctly as '0 tokens' (got '${kpis.total_usage.formatted}')`);

        // Step 3: Zero Baseline & Division by Zero Safety
        console.log('\n--- Step 3: Zero Baseline & Division-by-Zero Safety ---');
        // Since previous 30-day period had 0 records:
        assert(kpis.conversations.change_pct === null, 'Conversations change_pct handles 0 previous baseline safely as null (N/A) without divide-by-zero');
        assert(kpis.ai_messages.change_pct === null, 'AI Messages change_pct handles 0 previous baseline safely as null (N/A)');

        // Step 4: Date Range Filtering & Timezone Boundaries
        console.log('\n--- Step 4: Date Range Filtering ---');
        const overviewToday = await request('/api/analytics/overview.php?range=today', 'GET', null, cookiesTenant1);
        assert(overviewToday.status === 200, 'Fetch Overview with range=today HTTP 200');
        assert(overviewToday.json.date_range.range === 'today', 'Date range reported as today');

        const overview7d = await request('/api/analytics/overview.php?range=7d', 'GET', null, cookiesTenant1);
        assert(overview7d.status === 200, 'Fetch Overview with range=7d HTTP 200');
        assert(overview7d.json.date_range.range === '7d', 'Date range reported as 7d');
        // Oct 9 conversations are within last 7 days from Oct 13: conversations 5 & 6 created Oct 9
        assert(overview7d.json.kpis.conversations.value === 2, `7-day window contains exactly the 2 conversations created in that range (got ${overview7d.json.kpis.conversations.value})`);

        // Step 5: Middle Row Charts Reconciliation
        console.log('\n--- Step 5: Chart Series Reconciliation ---');
        // Conversations Chart
        const convosTrends = await request('/api/analytics/conversations.php?range=30d', 'GET', null, cookiesTenant1);
        assert(convosTrends.status === 200 && convosTrends.json.success, 'Fetch Conversation Trends HTTP 200');
        const convosSum = convosTrends.json.series.reduce((acc, s) => acc + s.conversations, 0);
        assert(convosSum === kpis.conversations.value, `Conversations Chart bucket sum (${convosSum}) perfectly matches KPI Conversations (${kpis.conversations.value})`);

        // Trends alias endpoint verification
        const trendsAlias = await request('/api/analytics/trends.php?range=30d', 'GET', null, cookiesTenant1);
        assert(trendsAlias.status === 200 && trendsAlias.json.success, '/api/analytics/trends.php alias endpoint functions identically to conversations.php');
        assert(trendsAlias.json.series.length === convosTrends.json.series.length, 'Trends alias series length matches');

        // Leads Chart
        const leadsTrends = await request('/api/analytics/leads.php?range=30d', 'GET', null, cookiesTenant1);
        assert(leadsTrends.status === 200 && leadsTrends.json.success, 'Fetch Lead Trends HTTP 200');
        const leadsSum = leadsTrends.json.series.reduce((acc, s) => acc + s.leads, 0);
        assert(leadsSum === kpis.leads_generated.value, `Leads Chart bucket sum (${leadsSum}) perfectly matches KPI Leads (${kpis.leads_generated.value})`);

        // Step 6: Channel Distribution Reconciliation
        console.log('\n--- Step 6: Channel Distribution Reconciliation ---');
        const channelsRes = await request('/api/analytics/channels.php?range=30d', 'GET', null, cookiesTenant1);
        assert(channelsRes.status === 200 && channelsRes.json.success, 'Fetch Channel Performance HTTP 200');
        assert(channelsRes.json.total_conversations === 6, `Total channel conversations reconciles with KPI (expected 6, got ${channelsRes.json.total_conversations})`);
        const dist = channelsRes.json.distribution;
        assert(dist.website.count === 6, `Website widget conversations count is 6 (got ${dist.website.count})`);
        assert(dist.website.pct === 100.0, `Website widget percentage is 100.0% (got ${dist.website.pct}%)`);
        assert(dist.whatsapp.count === 0 && dist.whatsapp.pct === 0.0, 'WhatsApp conversations are 0 (0.0%)');
        assert(dist.instagram.count === 0 && dist.instagram.pct === 0.0, 'Instagram conversations are 0 (0.0%)');
        assert(dist.facebook.count === 0 && dist.facebook.pct === 0.0, 'Facebook conversations are 0 (0.0%)');
        assert(dist.others.count === 0 && dist.others.pct === 0.0, 'Others conversations are 0 (0.0%)');

        // Step 7: Recent Conversations Endpoint
        console.log('\n--- Step 7: Recent Conversations Endpoint ---');
        const recentRes = await request('/api/conversations/?limit=5', 'GET', null, cookiesTenant1);
        assert(recentRes.status === 200 && recentRes.json.success, 'Fetch Recent Conversations with limit=5');
        assert(Array.isArray(recentRes.json.conversations) && recentRes.json.conversations.length <= 5, 'Conversations array limited to 5 records max');
        const firstConvo = recentRes.json.conversations[0];
        assert(firstConvo.id && firstConvo.customer_name && firstConvo.channel, `Recent conversation has real id (${firstConvo.id}), customer_name (${firstConvo.customer_name}), channel (${firstConvo.channel})`);

        // Step 8: Multi-Tenant Isolation
        console.log('\n--- Step 8: Cross-Tenant Isolation ---');
        const t2Overview = await request('/api/analytics/overview.php?range=30d', 'GET', null, cookiesTenant2);
        assert(t2Overview.status === 200 && t2Overview.json.success, 'Tenant 2 fetches own overview');
        // Tenant 2 has 0 conversations
        assert(t2Overview.json.kpis.conversations.value === 0, `Tenant 2 has 0 conversations (no data leakage from Tenant 1)`);
        assert(t2Overview.json.kpis.ai_messages.value === 0, `Tenant 2 has 0 AI messages (no data leakage from Tenant 1)`);
        // Tenant 2 has 2 leads
        assert(t2Overview.json.kpis.leads_generated.value === 2, `Tenant 2 has exactly 2 leads belonging to Org 2 (got ${t2Overview.json.kpis.leads_generated.value})`);

        // Step 9: HTML File Integrity Check (No demo/fake numbers in initial HTML)
        console.log('\n--- Step 9: Frontend HTML Demo Numbers Audit ---');
        const fs = require('fs');
        const html = fs.readFileSync('public/dashboard/index.html', 'utf8');
        assert(!html.includes('12,340'), 'Hardcoded demo number 12,340 removed from index.html');
        assert(!html.includes('2,840'), 'Hardcoded demo number 2,840 removed from index.html');
        assert(!html.includes('85,420'), 'Hardcoded demo number 85,420 removed from index.html');
        assert(!html.includes('842.5K tokens'), 'Hardcoded demo number 842.5K tokens removed from index.html');
        assert(!html.includes('Rahul Sharma'), 'Fake user Rahul Sharma removed from index.html');
        assert(!html.includes('Priya Mehta'), 'Fake user Priya Mehta removed from index.html');
        assert(!html.includes('Amit Verma'), 'Fake user Amit Verma removed from index.html');
        assert(!html.includes('Neha Kapoor'), 'Fake user Neha Kapoor removed from index.html');

    } catch (e) {
        console.error('Unexpected error during test execution:', e);
        failed++;
    }

    console.log('\n====================================================');
    console.log(`TEST RESULTS: ${passed} PASSED, ${failed} FAILED`);
    console.log('====================================================');

    process.exit(failed === 0 ? 0 : 1);
}

runTests();
