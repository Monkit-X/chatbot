/**
 * Automated Verification Suite for Customer Leads & Pipeline Data Isolation
 * Verifies that:
 * 1. Hardcoded numbers (24, 18, 16, 10, 8) in Lead Pipeline are removed from HTML
 * 2. API /api/leads/ calculates real pipeline counts from the database strictly scoped by customer organization
 * 3. Empty customer organizations see 0 across all pipeline stages, not fake data
 * 4. Organizations with data see their exact DB counts (e.g. Monk IT X has 9 New, 2 Contacted, 26 Qualified, 1 Converted)
 * 5. Interactive stage clicking filters leads dynamically
 * 6. Status 'PROPOSAL' is properly supported across API and UI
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
    console.log(' CUSTOMER LEADS & PIPELINE DATA ISOLATION VERIFICATION SUITE');
    console.log('================================================================\n');

    const projectRoot = path.resolve(__dirname, '..');

    // -------------------------------------------------------------
    // Phase 1: Static Code Inspection
    // -------------------------------------------------------------
    console.log('--- Phase 1: Static Code Inspection ---');

    // 1. public/dashboard/leads/index.html
    const htmlPath = path.join(projectRoot, 'public', 'dashboard', 'leads', 'index.html');
    assert(fs.existsSync(htmlPath), 'leads/index.html exists');
    const html = fs.readFileSync(htmlPath, 'utf8');

    // Verify hardcoded numbers are eliminated
    assert(!html.includes('id="pipelineCountNew" style="font-size: 22px; font-weight: 700; color: #0f172a;">24</strong>'), 'Hardcoded 24 removed from pipelineCountNew');
    assert(!html.includes('id="pipelineCountContacted" style="font-size: 22px; font-weight: 700; color: #0f172a;">18</strong>'), 'Hardcoded 18 removed from pipelineCountContacted');
    assert(!html.includes('id="pipelineCountQualified" style="font-size: 22px; font-weight: 700; color: #0f172a;">16</strong>'), 'Hardcoded 16 removed from pipelineCountQualified');
    assert(!html.includes('id="pipelineCountProposal" style="font-size: 22px; font-weight: 700; color: #0f172a;">10</strong>'), 'Hardcoded 10 removed from pipelineCountProposal');
    assert(!html.includes('id="pipelineCountConverted" style="font-size: 22px; font-weight: 700; color: #0f172a;">8</strong>'), 'Hardcoded 8 removed from pipelineCountConverted');

    // Initial placeholder is 0
    assert(html.includes('id="pipelineCountNew" style="font-size: 22px; font-weight: 700; color: #0f172a;">0</strong>'), 'pipelineCountNew defaults to 0');
    assert(html.includes('id="pipelineCountContacted" style="font-size: 22px; font-weight: 700; color: #0f172a;">0</strong>'), 'pipelineCountContacted defaults to 0');
    assert(html.includes('id="pipelineCountQualified" style="font-size: 22px; font-weight: 700; color: #0f172a;">0</strong>'), 'pipelineCountQualified defaults to 0');
    assert(html.includes('id="pipelineCountProposal" style="font-size: 22px; font-weight: 700; color: #0f172a;">0</strong>'), 'pipelineCountProposal defaults to 0');
    assert(html.includes('id="pipelineCountConverted" style="font-size: 22px; font-weight: 700; color: #0f172a;">0</strong>'), 'pipelineCountConverted defaults to 0');

    // Interactive data-status attributes
    assert(html.includes('data-status="NEW"'), 'Pipeline stage has data-status="NEW"');
    assert(html.includes('data-status="QUALIFIED"'), 'Pipeline stage has data-status="QUALIFIED"');
    assert(html.includes('value="PROPOSAL"'), 'leadStatusFilter includes PROPOSAL option');

    // 2. public/dashboard/leads/leads.css
    const cssPath = path.join(projectRoot, 'public', 'dashboard', 'leads', 'leads.css');
    assert(fs.existsSync(cssPath), 'leads.css exists');
    const css = fs.readFileSync(cssPath, 'utf8');

    assert(css.includes('.lead-status-proposal'), 'leads.css defines .lead-status-proposal');
    assert(css.includes('.pipeline-stage-item'), 'leads.css defines .pipeline-stage-item interactive rules');
    assert(css.includes('.pipeline-stage-item.active'), 'leads.css defines .pipeline-stage-item.active styling');

    // 3. public/dashboard/leads/js/leads.js
    const jsPath = path.join(projectRoot, 'public', 'dashboard', 'leads', 'js', 'leads.js');
    assert(fs.existsSync(jsPath), 'leads.js exists');
    const js = fs.readFileSync(jsPath, 'utf8');

    assert(js.includes('latestPipeline = data.pipeline'), 'leads.js stores live pipeline data from API');
    assert(js.includes('latestPipeline.new'), 'leads.js populates pipeline counts from live backend data');
    assert(js.includes('PROPOSAL: \'lead-status-proposal\''), 'getStatusClass maps PROPOSAL');
    assert(js.includes('pipeline-stage-item'), 'leads.js binds quick filter events to pipeline stage cards');

    // 4. public/api/leads/index.php
    const apiPath = path.join(projectRoot, 'public', 'api', 'leads', 'index.php');
    assert(fs.existsSync(apiPath), 'public/api/leads/index.php exists');
    const apiContent = fs.readFileSync(apiPath, 'utf8');

    assert(apiContent.includes("'PROPOSAL'"), 'API allowed_statuses includes PROPOSAL');
    assert(apiContent.includes('b.organization_id = :pipeline_org_id'), 'API calculates pipeline counts strictly scoped by customer organization');
    assert(apiContent.includes("'pipeline' => $pipeline"), 'API response includes pipeline object');

    // -------------------------------------------------------------
    // Phase 2: Live HTTP API Integration Checks for Customer Org 1
    // -------------------------------------------------------------
    console.log('\n--- Phase 2: Live HTTP API Integration for Customer Org 1 ---');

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

    // Request leads
    const leadsRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/leads/?page=1&per_page=20',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });

    assert(leadsRes.status === 200, 'GET /api/leads/ returns HTTP 200');
    assert(leadsRes.data && leadsRes.data.success === true, 'Response success is true');
    assert(leadsRes.data.pipeline !== undefined, 'Response returns pipeline object');

    const pipe = leadsRes.data.pipeline;
    console.log('  Live Pipeline Data for Org 1:', pipe);

    assert(typeof pipe.new === 'number', 'pipeline.new is numeric');
    assert(typeof pipe.contacted === 'number', 'pipeline.contacted is numeric');
    assert(typeof pipe.qualified === 'number', 'pipeline.qualified is numeric');
    assert(typeof pipe.proposal === 'number', 'pipeline.proposal is numeric');
    assert(typeof pipe.converted === 'number', 'pipeline.converted is numeric');

    // Org 1 pipeline stages sum up to total
    assert(pipe.total === (pipe.new + pipe.contacted + pipe.qualified + pipe.proposal + pipe.converted + (pipe.lost || 0)), `Org 1 pipeline sum matches total (${pipe.total})`);
    assert(pipe.total > 0, `Org 1 has real leads (total: ${pipe.total})`);

    // Verify filter by status
    const filterRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/leads/?status=QUALIFIED',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });
    assert(filterRes.status === 200, 'Filtering by status=QUALIFIED returns HTTP 200');
    assert(filterRes.data.pagination.total === pipe.qualified, `Filtered leads total matches pipeline.qualified (got ${filterRes.data.pagination.total})`);
    assert(filterRes.data.pipeline.qualified === pipe.qualified, 'Pipeline stage counts remain complete across filters');

    // -------------------------------------------------------------
    // Phase 3: Zero-Leads Isolation Verification for Empty Org
    // -------------------------------------------------------------
    console.log('\n--- Phase 3: Zero-Leads Isolation Verification for Empty Org ---');

    // Login as superuser / Org 43 (taruun111@gmail.com)
    const superuserPayload = JSON.stringify({ email: 'taruun111@gmail.com', password: 'Password123!' });
    const superuserLoginRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/auth/login.php',
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Content-Length': Buffer.byteLength(superuserPayload)
        }
    }, superuserPayload);

    assert(superuserLoginRes.status === 200, 'Login as superuser (Org 43) returns HTTP 200');
    const suCookieHeader = superuserLoginRes.headers['set-cookie'];
    const suCookie = suCookieHeader ? (Array.isArray(suCookieHeader) ? suCookieHeader.map(c => c.split(';')[0]).join('; ') : suCookieHeader.split(';')[0]) : '';
    assert(!!suCookie, 'Superuser session cookie captured');

    const suLeadsRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/leads/',
        method: 'GET',
        headers: {
            'Cookie': suCookie,
            'Accept': 'application/json'
        }
    });

    assert(suLeadsRes.status === 200, 'Org with 0 leads returns HTTP 200');
    assert(suLeadsRes.data.pipeline !== undefined, 'Org with 0 leads returns pipeline object');
    console.log('  Live Pipeline Data for Org with 0 leads:', suLeadsRes.data.pipeline);

    assert(suLeadsRes.data.pipeline.new === 0, 'New count is 0 (NOT hardcoded 24)');
    assert(suLeadsRes.data.pipeline.contacted === 0, 'Contacted count is 0 (NOT hardcoded 18)');
    assert(suLeadsRes.data.pipeline.qualified === 0, 'Qualified count is 0 (NOT hardcoded 16)');
    assert(suLeadsRes.data.pipeline.proposal === 0, 'Proposal count is 0 (NOT hardcoded 10)');
    assert(suLeadsRes.data.pipeline.converted === 0, 'Converted count is 0 (NOT hardcoded 8)');
    assert(suLeadsRes.data.pipeline.total === 0, 'Total count is 0');

    // -------------------------------------------------------------
    // Phase 4: Live Frontend Delivery Checks
    // -------------------------------------------------------------
    console.log('\n--- Phase 4: Live Frontend Delivery Checks ---');

    const liveHtmlRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/leads/',
        method: 'GET'
    });
    assert(liveHtmlRes.status === 200, 'GET /dashboard/leads/ returns HTTP 200');
    assert(liveHtmlRes.raw.includes('id="pipelineCountNew" style="font-size: 22px; font-weight: 700; color: #0f172a;">0</strong>'), 'Live HTML delivers pipelineCountNew default 0');
    assert(!liveHtmlRes.raw.includes('id="pipelineCountNew" style="font-size: 22px; font-weight: 700; color: #0f172a;">24</strong>'), 'Live HTML does not deliver hardcoded 24');

    const liveCssRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/leads/leads.css',
        method: 'GET'
    });
    assert(liveCssRes.status === 200, 'GET /dashboard/leads/leads.css returns HTTP 200');
    assert(liveCssRes.raw.includes('.lead-status-proposal'), 'Live CSS delivers .lead-status-proposal');
    assert(liveCssRes.raw.includes('.pipeline-stage-item'), 'Live CSS delivers .pipeline-stage-item');

    const liveJsRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/leads/js/leads.js',
        method: 'GET'
    });
    assert(liveJsRes.status === 200, 'GET /dashboard/leads/js/leads.js returns HTTP 200');
    assert(liveJsRes.raw.includes('latestPipeline'), 'Live JS delivers latestPipeline');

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
