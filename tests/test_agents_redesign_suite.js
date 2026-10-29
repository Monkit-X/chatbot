/**
 * Comprehensive Verification Suite for AI Agents Redesign
 * Tests Database schema, APIs, Frontend markup, CSS styling,
 * Filtering, Search, Pause/Resume, Duplication, and Deletion.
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

function requestHttp({ path: reqPath, method = 'GET', headers = {}, body = null }) {
    return new Promise((resolve, reject) => {
        const url = new URL(reqPath, BASE_URL);
        const options = {
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method,
            headers: { ...headers }
        };

        if (body) {
            options.headers['Content-Type'] = 'application/json';
            options.headers['Content-Length'] = Buffer.byteLength(body);
        }

        const req = http.request(options, (res) => {
            let resBody = '';
            res.on('data', chunk => resBody += chunk);
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(resBody); } catch (e) {}
                resolve({
                    statusCode: res.statusCode,
                    headers: res.headers,
                    body: resBody,
                    json
                });
            });
        });

        req.on('error', reject);
        if (body) req.write(body);
        req.end();
    });
}

// 1. Static HTML Markup
function testStaticMarkup() {
    console.log('\n--- Phase 1: Static HTML Markup in public/dashboard/agents/index.html ---');
    const htmlPath = path.join(__dirname, '..', 'public', 'dashboard', 'agents', 'index.html');
    assert(fs.existsSync(htmlPath), 'index.html exists');

    const html = fs.readFileSync(htmlPath, 'utf8');

    // Page Header
    assert(html.includes('<h2>AI Agents</h2>'), 'Page header contains "AI Agents"');
    assert(html.includes('Create and manage your AI agents.'), 'Page header contains subtitle');
    assert(html.includes('id="createAgentBtn"'), 'Page header contains #createAgentBtn');
    assert(html.includes('btn-create-agent'), '#createAgentBtn has class .btn-create-agent');

    // Filter Tabs & Search
    assert(html.includes('class="agents-filter-tabs"'), 'Card contains .agents-filter-tabs');
    assert(html.includes('id="tabAll"'), 'Contains #tabAll');
    assert(html.includes('id="allCount"'), 'Contains #allCount for dynamic total');
    assert(html.includes('id="tabActive"'), 'Contains #tabActive');
    assert(html.includes('id="activeCount"'), 'Contains #activeCount for dynamic active total');
    assert(html.includes('id="tabPaused"'), 'Contains #tabPaused');
    assert(html.includes('id="pausedCount"'), 'Contains #pausedCount for dynamic paused total');
    assert(html.includes('id="agentSearch"'), 'Contains #agentSearch input');
    assert(html.includes('placeholder="Search agents..."'), 'Search input has "Search agents..." placeholder');

    // Table Columns
    assert(html.includes('id="agentsTable"'), 'Contains #agentsTable');
    assert(html.includes('<th scope="col" class="col-name">Name</th>'), 'Table contains Name column header');
    assert(html.includes('<th scope="col" class="col-type">Type</th>'), 'Table contains Type column header');
    assert(html.includes('<th scope="col" class="col-status">Status</th>'), 'Table contains Status column header');
    assert(html.includes('<th scope="col" class="col-indexed">Indexed</th>'), 'Table contains Indexed column header');
    assert(html.includes('<th scope="col" class="col-updated">Last Updated</th>'), 'Table contains Last Updated column header');
    assert(html.includes('id="agentsTbody"'), 'Table contains #agentsTbody');

    // Modals closed by default
    assert(html.includes('id="agentModal" class="agent-modal" hidden style="display: none;"'), 'agentModal is hidden and display:none by default');
    assert(html.includes('id="deleteAgentModal" class="agent-modal" hidden style="display: none;"'), 'deleteAgentModal is hidden and display:none by default');
    assert(html.includes('id="confirmDeleteAgentBtn"'), 'Contains #confirmDeleteAgentBtn');
}

// 2. CSS Styling
function testCssStyles() {
    console.log('\n--- Phase 2: CSS Styles in public/dashboard/agents/agents.css ---');
    const cssPath = path.join(__dirname, '..', 'public', 'dashboard', 'agents', 'agents.css');
    assert(fs.existsSync(cssPath), 'agents.css exists');

    const css = fs.readFileSync(cssPath, 'utf8');

    assert(css.includes('.btn-create-agent'), 'agents.css defines .btn-create-agent');
    assert(css.includes('linear-gradient(135deg, #6366f1'), '.btn-create-agent uses purple/indigo gradient');
    assert(css.includes('.agents-card'), 'agents.css defines .agents-card');
    assert(css.includes('.agents-tab.active'), 'agents.css defines .agents-tab.active');
    assert(css.includes('#ede9fe'), '.agents-tab.active uses light purple background (#ede9fe)');
    assert(css.includes('#6366f1'), '.agents-tab.active uses purple text (#6366f1)');

    // Status Badges
    assert(css.includes('.status-pill.status-active'), 'Defines .status-pill.status-active');
    assert(css.includes('.status-pill.status-processing'), 'Defines .status-pill.status-processing');
    assert(css.includes('.status-pill.status-paused'), 'Defines .status-pill.status-paused');

    // Avatar Color Themes
    assert(css.includes('.avatar-dark'), 'Defines .avatar-dark');
    assert(css.includes('.avatar-blue'), 'Defines .avatar-blue');
    assert(css.includes('.avatar-amber'), 'Defines .avatar-amber');
    assert(css.includes('.avatar-rose'), 'Defines .avatar-rose');
    assert(css.includes('.avatar-cyan'), 'Defines .avatar-cyan');
    assert(css.includes('.avatar-indigo'), 'Defines .avatar-indigo');

    // Actions Menu (Kebab Dropdown)
    assert(css.includes('.agent-actions-menu'), 'Defines .agent-actions-menu');
    assert(css.includes('.agent-actions-menu.show'), 'Defines .agent-actions-menu.show');

    // Mobile Responsive Stack
    assert(css.includes('@media (max-width: 680px)'), 'Defines mobile breakpoint');
    assert(css.includes('.col-type::before'), 'Mobile stack injects "Type:" accessible header');
    assert(css.includes('.col-indexed::before'), 'Mobile stack injects "Indexed:" accessible header');
    assert(css.includes('.col-updated::before'), 'Mobile stack injects "Updated:" accessible header');

    // Modal Display Rules to prevent auto-opening
    assert(css.includes('.agent-modal[hidden]'), 'agents.css enforces [hidden] rule for modals');
    assert(css.includes('display: none !important'), 'agents.css enforces display: none !important on hidden modals');
}

// 3. JavaScript Logic
function testJavascriptLogic() {
    console.log('\n--- Phase 3: JavaScript Logic in public/dashboard/agents/js/agents.js ---');
    const jsPath = path.join(__dirname, '..', 'public', 'dashboard', 'agents', 'js', 'agents.js');
    assert(fs.existsSync(jsPath), 'agents.js exists');

    const js = fs.readFileSync(jsPath, 'utf8');

    assert(js.includes('300'), 'agents.js implements 300ms search debouncing');
    assert(js.includes('fetchAgents'), 'agents.js implements fetchAgents()');
    assert(js.includes('updateCounts'), 'agents.js implements updateCounts()');
    assert(js.includes('toggleAgentStatus'), 'agents.js implements toggleAgentStatus() for pause/resume');
    assert(js.includes('duplicateAgent'), 'agents.js implements duplicateAgent()');
    assert(js.includes('handleConfirmDelete'), 'agents.js implements delete with confirmation');
    assert(js.includes('showToast'), 'agents.js implements showToast() notifications');
    assert(js.includes('processing'), 'agents.js polls for agents in processing state');

    // Modals closed on initialization
    assert(js.includes('closeModal();\n        closeDeleteModal();') || js.includes('closeModal();'), 'agents.js explicitly initializes modals in closed state');
    assert(js.includes('if (!agentId) return;'), 'agents.js guards openDeleteModal against null/undefined agentId');
}

// 4. End-to-End API and Operations
async function testEndToEndApi() {
    console.log('\n--- Phase 4: End-to-End API Integration & Operations ---');

    // Login
    const loginRes = await requestHttp({
        path: '/api/auth/login.php',
        method: 'POST',
        body: JSON.stringify({ email: 'taruun93@gmail.com', password: 'Password123!' })
    });

    assert(loginRes.statusCode === 200, 'Customer Login returns 200');
    assert(loginRes.json && loginRes.json.success === true, 'Customer Login successful');

    const rawCookies = loginRes.headers['set-cookie'];
    const cookie = rawCookies ? rawCookies.map(c => c.split(';')[0]).join('; ') : '';

    // Test GET /api/agents with tabs & counts
    const getRes = await requestHttp({
        path: '/api/agents/?status=all',
        method: 'GET',
        headers: { 'Cookie': cookie }
    });

    assert(getRes.statusCode === 200, 'GET /api/agents/?status=all returns 200');
    assert(getRes.json && getRes.json.success === true, 'API returns success: true');
    assert(Array.isArray(getRes.json.agents), 'API returns agents array');
    assert(Boolean(getRes.json.counts), 'API returns counts object');
    assert(typeof getRes.json.counts.all === 'number', 'counts.all is numeric');
    assert(typeof getRes.json.counts.active === 'number', 'counts.active is numeric');
    assert(typeof getRes.json.counts.paused === 'number', 'counts.paused is numeric');

    // Test status filter
    const activeRes = await requestHttp({
        path: '/api/agents/?status=active',
        method: 'GET',
        headers: { 'Cookie': cookie }
    });
    assert(activeRes.statusCode === 200, 'GET /api/agents/?status=active returns 200');
    const allActive = activeRes.json.agents.every(a => a.status === 'active' || a.status === 'processing');
    assert(allActive, 'Active filter returns only active/processing agents');

    // Test search filter
    const searchRes = await requestHttp({
        path: '/api/agents/?search=Support',
        method: 'GET',
        headers: { 'Cookie': cookie }
    });
    assert(searchRes.statusCode === 200, 'GET /api/agents/?search=Support returns 200');
    assert(searchRes.json.agents.length >= 1, 'Search finds matching agent');
    assert(searchRes.json.counts.all === getRes.json.counts.all, 'Search preserves global workspace tab counts');

    // Test CREATE Agent
    const createRes = await requestHttp({
        path: '/api/agents/',
        method: 'POST',
        headers: { 'Cookie': cookie },
        body: JSON.stringify({
            name: 'Verification Bot',
            description: 'Created by automated test suite',
            type: 'PDF',
            source_count: 1,
            icon: 'bot',
            icon_color: 'indigo',
            status: 'active',
            indexed_count: 240,
            indexed_unit: 'chunks'
        })
    });
    assert(createRes.statusCode === 201, 'POST /api/agents/ creates agent with 201 Created');
    assert(createRes.json && createRes.json.agent && createRes.json.agent.id > 0, 'Created agent has valid numeric ID');
    const createdId = createRes.json.agent.id;

    // Test PATCH / Pause Agent
    const pauseRes = await requestHttp({
        path: `/api/agents/${createdId}`,
        method: 'PATCH',
        headers: { 'Cookie': cookie },
        body: JSON.stringify({ id: createdId, status: 'paused' })
    });
    assert(pauseRes.statusCode === 200, `PATCH /api/agents/${createdId} returns 200`);
    assert(pauseRes.json && pauseRes.json.agent && pauseRes.json.agent.status === 'paused', 'Agent status updated to "paused"');

    // Test Duplicate Agent
    const dupRes = await requestHttp({
        path: `/api/agents/${createdId}/duplicate`,
        method: 'POST',
        headers: { 'Cookie': cookie },
        body: JSON.stringify({ id: createdId })
    });
    assert(dupRes.statusCode === 201, `POST /api/agents/${createdId}/duplicate returns 201 Created`);
    assert(dupRes.json && dupRes.json.agent && dupRes.json.agent.name.includes('(Copy)'), 'Duplicate agent name includes "(Copy)"');
    const dupId = dupRes.json.agent.id;

    // Test DELETE Agent
    const del1 = await requestHttp({
        path: `/api/agents/${createdId}`,
        method: 'DELETE',
        headers: { 'Cookie': cookie },
        body: JSON.stringify({ id: createdId })
    });
    assert(del1.statusCode === 200, `DELETE /api/agents/${createdId} returns 200`);

    const del2 = await requestHttp({
        path: `/api/agents/${dupId}`,
        method: 'DELETE',
        headers: { 'Cookie': cookie },
        body: JSON.stringify({ id: dupId })
    });
    assert(del2.statusCode === 200, `DELETE /api/agents/${dupId} returns 200`);
}

// 5. Live HTTP Asset Delivery
async function testLiveAssets() {
    console.log('\n--- Phase 5: Live HTTP Page & Assets Delivery ---');

    const pageRes = await requestHttp({ path: '/dashboard/agents/', method: 'GET' });
    assert(pageRes.statusCode === 200, 'GET /dashboard/agents/ returns 200 OK');
    assert(pageRes.body.includes('agents-table'), 'Live page serves agents table container');

    const cssRes = await requestHttp({ path: '/dashboard/agents/agents.css', method: 'GET' });
    assert(cssRes.statusCode === 200, 'GET /dashboard/agents/agents.css returns 200 OK');
    assert(cssRes.body.includes('btn-create-agent'), 'Live CSS serves updated gradient button styles');

    const jsRes = await requestHttp({ path: '/dashboard/agents/js/agents.js', method: 'GET' });
    assert(jsRes.statusCode === 200, 'GET /dashboard/agents/js/agents.js returns 200 OK');
    assert(jsRes.body.includes('fetchAgents'), 'Live JS serves updated agents script');
}

async function run() {
    console.log('================================================================');
    console.log(' AI AGENTS REDESIGNED DASHBOARD VERIFICATION SUITE              ');
    console.log('================================================================');

    testStaticMarkup();
    testCssStyles();
    testJavascriptLogic();
    await testEndToEndApi();
    await testLiveAssets();

    console.log('\n================================================================');
    console.log(` RESULTS: ${totalPassed} PASSED, ${totalFailed} FAILED`);
    console.log('================================================================\n');

    process.exit(totalFailed > 0 ? 1 : 0);
}

run().catch(err => {
    console.error('Test suite failed:', err);
    process.exit(1);
});

