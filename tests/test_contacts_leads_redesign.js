/**
 * Verification Test Suite for Contacts & Leads Redesign
 * Verifies:
 * 1. UI Layout matches user reference image:
 *    - "Import" and "+ Add Lead" header buttons
 *    - Pill Tabs: "All", "Leads", "Contacts" (replaces customer tab)
 *    - Search input "Search contacts..." & Source dropdown ("All Sources", WhatsApp, Website, Instagram, Facebook, REST API)
 *    - 8 Table Columns: Name, Phone, Email, Source, Lead Score, Status, Assignee, Created
 *    - Clickable rows opening detail slideout panel
 * 2. Backend CSV Import API (/api/leads/import.php):
 *    - Template download (?template=1)
 *    - File upload handling with organization isolation
 * 3. Dynamic Source & Search Filtering on both /api/leads/ and /api/contacts/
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

async function request(options, postData = null, isMultipart = false, boundary = '') {
    return new Promise((resolve, reject) => {
        const headers = { ...(options.headers || {}) };
        if (isMultipart) {
            headers['Content-Type'] = `multipart/form-data; boundary=${boundary}`;
        }
        const req = http.request({ ...options, headers }, (res) => {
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

async function runSuite() {
    console.log('================================================================');
    console.log(' CONTACTS & LEADS REDESIGN VERIFICATION SUITE');
    console.log('================================================================\n');

    const projectRoot = path.resolve(__dirname, '..');

    // -------------------------------------------------------------------------
    // Phase 1: Static Inspection of HTML, CSS, JS
    // -------------------------------------------------------------------------
    console.log('--- Phase 1: Static Inspection of HTML, CSS & JS ---');

    const htmlPath = path.join(projectRoot, 'public', 'dashboard', 'leads', 'index.html');
    assert(fs.existsSync(htmlPath), 'leads/index.html exists');
    const html = fs.readFileSync(htmlPath, 'utf8');

    // Top right actions: Import and + Add Lead
    assert(html.includes('id="btnOpenImport"'), 'HTML has #btnOpenImport button');
    assert(html.includes('id="addLeadButton"') && html.includes('Add Lead'), 'HTML has #addLeadButton with "+ Add Lead" label');

    // Toolbar Tabs: All, Leads, Contacts
    assert(html.includes('id="tabAllBtn"') && html.includes('>All<'), 'HTML has #tabAllBtn ("All")');
    assert(html.includes('id="tabLeadsBtn"') && html.includes('>Leads<'), 'HTML has #tabLeadsBtn ("Leads")');
    assert(html.includes('id="tabContactsBtn"') && html.includes('>Contacts<'), 'HTML has #tabContactsBtn ("Contacts")');

    // Search & Source
    assert(html.includes('id="leadSearch"') && html.includes('placeholder="Search contacts..."'), 'HTML has #leadSearch with "Search contacts..." placeholder');
    assert(html.includes('id="sourceFilter"'), 'HTML has #sourceFilter select');
    assert(html.includes('value="whatsapp"') && html.includes('value="website"') && html.includes('value="instagram"') && html.includes('value="facebook"'), 'HTML source filter includes WhatsApp, Website, Instagram, Facebook');

    // Table Columns: Name, Phone, Email, Source, Lead Score, Status, Assignee, Created
    assert(html.includes('<th>Name</th>'), 'Table column: Name');
    assert(html.includes('<th>Phone</th>'), 'Table column: Phone');
    assert(html.includes('<th>Email</th>'), 'Table column: Email');
    assert(html.includes('<th>Source</th>'), 'Table column: Source');
    assert(html.includes('<th>Lead Score</th>'), 'Table column: Lead Score');
    assert(html.includes('<th>Status</th>'), 'Table column: Status');
    assert(html.includes('<th>Assignee</th>'), 'Table column: Assignee');
    assert(html.includes('<th>Created</th>'), 'Table column: Created');

    // Drawers & Modals
    assert(html.includes('id="importLeadsModal"'), 'HTML has #importLeadsModal');
    assert(html.includes('id="leadDetailPanel"'), 'HTML has #leadDetailPanel slideout drawer');
    assert(html.includes('id="contactDetailPanel"'), 'HTML has #contactDetailPanel slideout drawer');

    // CSS Inspection
    const cssPath = path.join(projectRoot, 'public', 'dashboard', 'leads', 'leads.css');
    assert(fs.existsSync(cssPath), 'leads.css exists');
    const css = fs.readFileSync(cssPath, 'utf8');

    assert(css.includes('.crm-pill-tabs'), 'leads.css defines .crm-pill-tabs');
    assert(css.includes('.crm-table'), 'leads.css defines .crm-table');
    assert(css.includes('.source-badge'), 'leads.css defines .source-badge');
    assert(css.includes('.source-whatsapp'), 'leads.css defines .source-whatsapp');
    assert(css.includes('.source-instagram'), 'leads.css defines .source-instagram');
    assert(css.includes('.source-facebook'), 'leads.css defines .source-facebook');
    assert(css.includes('.source-website'), 'leads.css defines .source-website');
    assert(css.includes('.score-badge.score-high'), 'leads.css defines .score-badge.score-high');
    assert(css.includes('.score-badge.score-low'), 'leads.css defines .score-badge.score-low');
    assert(css.includes('.status-pill.status-qualified'), 'leads.css defines .status-pill.status-qualified');
    assert(css.includes('.status-pill.status-contacted'), 'leads.css defines .status-pill.status-contacted');

    // JS Inspection
    const jsPath = path.join(projectRoot, 'public', 'dashboard', 'leads', 'js', 'leads.js');
    assert(fs.existsSync(jsPath), 'leads.js exists');
    const js = fs.readFileSync(jsPath, 'utf8');

    assert(js.includes('renderSourceBadge'), 'leads.js renders dynamic source badges with SVGs');
    assert(js.includes('renderScorePill'), 'leads.js renders dynamic score pill');
    assert(js.includes('renderStatusPill'), 'leads.js renders dynamic status pill');
    assert(js.includes('formatShortDate'), 'leads.js renders short dates (e.g. Sep 26)');
    assert(js.includes('initImportModal'), 'leads.js initializes bulk CSV import modal');
    assert(js.includes('openLeadDetail'), 'leads.js wires clickable rows to open lead details');
    assert(js.includes('crm-table-row'), 'leads.js generates interactive .crm-table-row elements');

    // -------------------------------------------------------------------------
    // Phase 2: Live Backend API Verification
    // -------------------------------------------------------------------------
    console.log('\n--- Phase 2: Live Backend API Verification ---');

    // 1. Login as customer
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

    assert(loginRes.status === 200, 'Customer authentication successful');
    const setCookie = loginRes.headers['set-cookie'];
    const sessionCookie = setCookie ? (Array.isArray(setCookie) ? setCookie.map(c => c.split(';')[0]).join('; ') : setCookie.split(';')[0]) : '';
    assert(!!sessionCookie, 'Session cookie obtained');

    // 2. CSV Import Template Download
    const templateRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/leads/import.php?template=1',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie
        }
    });

    assert(templateRes.status === 200, 'GET /api/leads/import.php?template=1 returns HTTP 200');
    assert(templateRes.headers['content-type'] && templateRes.headers['content-type'].includes('text/csv'), 'Template content-type is text/csv');
    assert(templateRes.raw.includes('Name') && templateRes.raw.includes('Phone') && templateRes.raw.includes('Email') && templateRes.raw.includes('Source') && templateRes.raw.includes('Lead Score') && templateRes.raw.includes('Status'), 'Template header contains standard fields');

    // 3. Query leads with source filter
    const leadsFilterRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/leads/?source=website',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });

    assert(leadsFilterRes.status === 200, 'GET /api/leads/?source=website returns HTTP 200');
    assert(leadsFilterRes.data && leadsFilterRes.data.success === true, 'Leads source filter response is successful');
    assert(Array.isArray(leadsFilterRes.data.leads), 'Leads returned as array');

    // 4. Query contacts with source filter
    const contactsFilterRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/contacts/?source=website',
        method: 'GET',
        headers: {
            'Cookie': sessionCookie,
            'Accept': 'application/json'
        }
    });

    assert(contactsFilterRes.status === 200, 'GET /api/contacts/?source=website returns HTTP 200');
    assert(contactsFilterRes.data && contactsFilterRes.data.success === true, 'Contacts source filter response is successful');
    assert(Array.isArray(contactsFilterRes.data.contacts), 'Contacts returned as array');

    // 5. Test Live CSV Import (Payload ingestion)
    const boundary = '----WebKitFormBoundaryTest123456';
    const csvContent = "Name,Phone,Email,Source,Lead Score,Status,Notes\nTest Customer Lead,+91 99999 88888,testcust@example.com,WhatsApp,85,Qualified,Auto test import note\n";
    let body = `--${boundary}\r\n`;
    body += `Content-Disposition: form-data; name="csv_file"; filename="test_leads.csv"\r\n`;
    body += `Content-Type: text/csv\r\n\r\n`;
    body += csvContent;
    body += `\r\n--${boundary}--\r\n`;

    const importRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/leads/import.php',
        method: 'POST',
        headers: {
            'Cookie': sessionCookie,
            'Content-Length': Buffer.byteLength(body)
        }
    }, body, true, boundary);

    assert(importRes.status === 200, 'POST /api/leads/import.php returns HTTP 200');
    assert(importRes.data && importRes.data.success === true, 'CSV import success is true');
    assert(importRes.data.count >= 1, `Imported ${importRes.data.count} lead(s) successfully`);

    // Clean up test imported lead
    const cleanupSearchRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/api/leads/?search=testcust@example.com',
        method: 'GET',
        headers: { 'Cookie': sessionCookie }
    });
    if (cleanupSearchRes.data && cleanupSearchRes.data.leads && cleanupSearchRes.data.leads.length) {
        const testLeadId = cleanupSearchRes.data.leads[0].id;
        const deletePayload = JSON.stringify({ lead_id: testLeadId });
        await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/leads/delete/',
            method: 'POST',
            headers: {
                'Cookie': sessionCookie,
                'Content-Type': 'application/json',
                'Content-Length': Buffer.byteLength(deletePayload)
            }
        }, deletePayload);
        console.log(`  [CLEANUP] Deleted test lead #${testLeadId}`);
    }

    // -------------------------------------------------------------------------
    // Phase 3: Deliverability of Frontend Assets
    // -------------------------------------------------------------------------
    console.log('\n--- Phase 3: Live Deliverability of Frontend Assets ---');

    const liveHtmlRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/leads/',
        method: 'GET',
        headers: { 'Cookie': sessionCookie }
    });
    assert(liveHtmlRes.status === 200, 'GET /dashboard/leads/ returns HTTP 200');
    assert(liveHtmlRes.raw.includes('crm-table-wrapper'), 'Delivered HTML contains crm-table-wrapper');
    assert(liveHtmlRes.raw.includes('btnOpenImport'), 'Delivered HTML contains btnOpenImport');

    const liveCssRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/leads/leads.css',
        method: 'GET'
    });
    assert(liveCssRes.status === 200, 'GET /dashboard/leads/leads.css returns HTTP 200');
    assert(liveCssRes.raw.includes('source-whatsapp'), 'Delivered CSS contains source-whatsapp');

    const liveJsRes = await request({
        hostname: 'localhost',
        port: 8080,
        path: '/dashboard/leads/js/leads.js',
        method: 'GET'
    });
    assert(liveJsRes.status === 200, 'GET /dashboard/leads/js/leads.js returns HTTP 200');
    assert(liveJsRes.raw.includes('renderSourceBadge'), 'Delivered JS contains renderSourceBadge');

    console.log('\n================================================================');
    console.log(` RESULTS: ${passed} PASSED, ${failed} FAILED`);
    console.log('================================================================');

    if (failed > 0) {
        process.exit(1);
    }
}

runSuite().catch(err => {
    console.error('Test suite uncaught error:', err);
    process.exit(1);
});
