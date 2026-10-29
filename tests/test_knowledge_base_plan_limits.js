const fs = require('fs');
const path = require('path');
const http = require('http');
const { execSync } = require('child_process');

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
    console.log(' KNOWLEDGE BASE PLAN LIMITS & DOCUMENT VIEWER VERIFICATION SUITE');
    console.log('================================================================\n');

    const projectRoot = path.resolve(__dirname, '..');

    // -------------------------------------------------------------
    // Phase 1: Static Code Inspection
    // -------------------------------------------------------------
    console.log('--- Phase 1: Static Code Inspection ---');

    const htmlPath = path.join(projectRoot, 'public', 'dashboard', 'knowledge', 'index.html');
    const cssPath = path.join(projectRoot, 'public', 'dashboard', 'knowledge', 'knowledge.css');
    const jsPath = path.join(projectRoot, 'public', 'dashboard', 'knowledge', 'js', 'knowledge.js');
    const entitlementPath = path.join(projectRoot, 'app', 'Services', 'SubscriptionEntitlementService.php');
    const viewApiPath = path.join(projectRoot, 'public', 'api', 'knowledge', 'view.php');
    const uploadApiPath = path.join(projectRoot, 'public', 'api', 'knowledge', 'upload.php');
    const indexApiPath = path.join(projectRoot, 'public', 'api', 'knowledge', 'index.php');

    assert(fs.existsSync(htmlPath), 'index.html exists');
    assert(fs.existsSync(cssPath), 'knowledge.css exists');
    assert(fs.existsSync(jsPath), 'knowledge.js exists');
    assert(fs.existsSync(viewApiPath), 'view.php API endpoint exists');

    const htmlContent = fs.readFileSync(htmlPath, 'utf8');
    const cssContent = fs.readFileSync(cssPath, 'utf8');
    const jsContent = fs.readFileSync(jsPath, 'utf8');
    const entitlementContent = fs.readFileSync(entitlementPath, 'utf8');
    const uploadApiContent = fs.readFileSync(uploadApiPath, 'utf8');
    const indexApiContent = fs.readFileSync(indexApiPath, 'utf8');

    // HTML Checks
    assert(htmlContent.includes('id="viewDocumentModal"'), 'HTML contains #viewDocumentModal');
    assert(htmlContent.includes('id="viewDocumentModalTitle"'), 'HTML contains #viewDocumentModalTitle');
    assert(htmlContent.includes('id="viewDocumentMeta"'), 'HTML contains #viewDocumentMeta');
    assert(htmlContent.includes('id="viewDocumentContent"'), 'HTML contains #viewDocumentContent');
    assert(htmlContent.includes('id="copyDocContentBtn"'), 'HTML contains #copyDocContentBtn');
    assert(htmlContent.includes('id="downloadDocFileBtn"'), 'HTML contains #downloadDocFileBtn');
    assert(htmlContent.includes('knowledge.css?v='), 'HTML uses cache-busting query on knowledge.css');

    // CSS Checks
    assert(cssContent.includes('.document-actions-cell'), 'CSS defines .document-actions-cell');
    assert(cssContent.includes('.document-view-btn'), 'CSS defines .document-view-btn');
    assert(cssContent.includes('.document-delete-btn'), 'CSS defines .document-delete-btn');
    assert(cssContent.includes('.document-size-badge'), 'CSS defines .document-size-badge');
    assert(cssContent.includes('.view-document-meta-pills'), 'CSS defines .view-document-meta-pills');

    // JS Checks: No Mojibake / Corrupted characters
    assert(!jsContent.includes('ï¿½'), 'JS contains NO corrupted characters (ï¿½)');
    assert(!htmlContent.includes('ï¿½'), 'HTML contains NO corrupted characters (ï¿½)');
    assert(!cssContent.includes('ï¿½'), 'CSS contains NO corrupted characters (ï¿½)');

    // JS Checks: SVG Icons instead of ?
    assert(!jsContent.includes('<div class="knowledge-upload-icon" aria-hidden="true">\n                            ?\n                        </div>'), 'Drop zone upload icon replaced literal ? with SVG');
    assert(jsContent.includes('knowledge-upload-icon') && jsContent.includes('<svg'), 'Drop zone renders SVG icon');
    assert(jsContent.includes('knowledge-search-icon') && jsContent.includes('<svg'), 'Search bar renders SVG icon');

    // JS Checks: Dynamic limits and View modal
    assert(jsContent.includes('openViewDocumentModal'), 'JS implements openViewDocumentModal');
    assert(jsContent.includes('initViewDocumentModal'), 'JS implements initViewDocumentModal');
    assert(jsContent.includes('data-action="view"'), 'JS table rows contain View button with data-action="view"');
    assert(jsContent.includes('<th>Size</th>'), 'JS table headers contain Size column');
    assert(jsContent.includes('currentStorageQuota.max_file_size_bytes'), 'JS checks file size against currentStorageQuota.max_file_size_bytes');
    assert(jsContent.includes('currentStorageQuota.remaining_bytes'), 'JS checks file size against currentStorageQuota.remaining_bytes');
    assert(entitlementContent.includes('formatStorageSize'), 'Entitlement service implements formatStorageSize');

    // Backend PHP Checks
    assert(uploadApiContent.includes('SubscriptionEntitlementService::enforceStorageLimit'), 'upload.php calls SubscriptionEntitlementService::enforceStorageLimit');
    assert(!uploadApiContent.includes('$maxFileSize = 10 * 1024 * 1024;'), 'upload.php removed hardcoded 10 MB limit');
    assert(indexApiContent.includes('file_size_formatted'), 'index.php computes file_size_formatted for documents');

    // -------------------------------------------------------------
    // Phase 2: Entitlement Service Logic via Docker PHP CLI
    // -------------------------------------------------------------
    console.log('\n--- Phase 2: PHP Entitlement Unit Checks ---');

    try {
        const phpResultRaw = execSync('docker exec ai-chatbot-php-1 php /var/www/html/tests/test_storage_unit.php', { encoding: 'utf8' });
        const phpRes = JSON.parse(phpResultRaw.trim());

        assert(phpRes.s0 === '0 KB' || phpRes.s0 === '0 MB', `formatStorageSize(0) returns '${phpRes.s0}'`);
        assert(phpRes.s256k === '256 KB', `formatStorageSize(262144) returns '256 KB' (got '${phpRes.s256k}')`);
        assert(phpRes.s1m === '1 MB', `formatStorageSize(1048576) returns '1 MB' (got '${phpRes.s1m}')`);
        assert(phpRes.free_limit_mb === 1, `Free plan organization limit_mb is 1 (got ${phpRes.free_limit_mb})`);
        assert(phpRes.free_limit_formatted === '1 MB', `Free plan limit_formatted is '1 MB' (got '${phpRes.free_limit_formatted}')`);
        assert(phpRes.free_max_file_formatted === '1 MB', `Free plan max_file_size_formatted is '1 MB' (got '${phpRes.free_max_file_formatted}')`);
        assert(phpRes.too_big_allowed === false, 'Free plan rejects 2 MB file upload');
        assert(phpRes.too_big_code === 'FILE_SIZE_LIMIT_EXCEEDED', `Rejection code is FILE_SIZE_LIMIT_EXCEEDED (got '${phpRes.too_big_code}')`);
        assert(phpRes.too_big_reason.includes('exceeds your Free plan limit of 1 MB'), `Rejection message clearly mentions Free plan limit: "${phpRes.too_big_reason}"`);
        assert(phpRes.fit_allowed === true, 'Free plan permits 256 KB file upload when quota has capacity');
    } catch (e) {
        assert(false, `PHP Entitlement unit test execution failed: ${e.message}`);
    }

    // -------------------------------------------------------------
    // Phase 3: Live HTTP API Integration
    // -------------------------------------------------------------
    console.log('\n--- Phase 3: Live HTTP API Integration ---');

    // Login as Customer Admin
    let loginCookie = '';
    try {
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
        if (setCookie) {
            loginCookie = Array.isArray(setCookie) ? setCookie.map(c => c.split(';')[0]).join('; ') : setCookie.split(';')[0];
        }
        assert(!!loginCookie, 'Session cookie captured');

        // Test GET /api/knowledge/?bot_id=1
        const kbListRes = await request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/knowledge/?bot_id=1',
            method: 'GET',
            headers: {
                'Cookie': loginCookie,
                'Accept': 'application/json'
            }
        });

        assert(kbListRes.status === 200, 'GET /api/knowledge/?bot_id=1 returns HTTP 200');
        assert(kbListRes.data && kbListRes.data.success === true, 'Response has success = true');
        assert(kbListRes.data.storage_quota !== undefined, 'Response includes storage_quota');
        assert(kbListRes.data.storage_quota.used_formatted !== undefined, `storage_quota has used_formatted: "${kbListRes.data.storage_quota.used_formatted}"`);
        assert(kbListRes.data.storage_quota.limit_formatted !== undefined, `storage_quota has limit_formatted: "${kbListRes.data.storage_quota.limit_formatted}"`);
        assert(kbListRes.data.storage_quota.percent_used !== undefined, `storage_quota has percent_used: ${kbListRes.data.storage_quota.percent_used}%`);
        assert(Array.isArray(kbListRes.data.documents), 'Response includes documents array');

        if (kbListRes.data.documents.length > 0) {
            const firstDoc = kbListRes.data.documents[0];
            assert(firstDoc.file_size_formatted !== undefined, `Document contains file_size_formatted: "${firstDoc.file_size_formatted}"`);
            assert(typeof firstDoc.file_size_bytes === 'number', `Document contains file_size_bytes: ${firstDoc.file_size_bytes}`);

            // Test GET /api/knowledge/view.php?document_id=...
            const viewRes = await request({
                hostname: 'localhost',
                port: 8080,
                path: `/api/knowledge/view.php?document_id=${firstDoc.id}`,
                method: 'GET',
                headers: {
                    'Cookie': loginCookie,
                    'Accept': 'application/json'
                }
            });

            assert(viewRes.status === 200, `GET /api/knowledge/view.php?document_id=${firstDoc.id} returns HTTP 200`);
            assert(viewRes.data && viewRes.data.success === true, 'View API response has success = true');
            assert(viewRes.data.document.id === Number(firstDoc.id), 'View API returned requested document');
            assert(viewRes.data.document.file_size_formatted !== undefined, `View API provides file_size_formatted: "${viewRes.data.document.file_size_formatted}"`);
            assert(viewRes.data.document.content !== undefined, 'View API provides text content');
            assert(viewRes.data.document.download_url !== undefined, `View API provides download_url: "${viewRes.data.document.download_url}"`);
        } else {
            console.log('  [INFO] No documents exist for bot 1, skipping document-specific view check');
        }

    } catch (err) {
        assert(false, `HTTP API integration failed: ${err.message}`);
    }

    console.log('\n================================================================');
    console.log(` RESULTS: ${passed} PASSED, ${failed} FAILED`);
    console.log('================================================================');

    if (failed > 0) {
        process.exit(1);
    }
}

runTests();
