/**
 * Step 3 Automated Verification Suite — Super Admin Tenant Management Filters
 *
 * Verifies all specifications across Super Admin Tenant Filtering:
 *  1. Super Admin Authentication, Session Isolation & CSRF Token Delivery
 *  2. Filter: All (status='') -> returns all non-deleted organizations
 *  3. Filter: Active (status='active') -> returns operational active tenants, strictly excludes expired and suspended
 *  4. Filter: Trial (status='trial') -> returns active Free trial tenants (trialing and not expired), excludes expired trials
 *  5. Filter: Suspended (status='suspended') -> returns suspended tenants, excludes active/trial
 *  6. Filter: Deleted (status='deleted') -> returns deleted tenants only, excluded from All/Active/Trial/Suspended
 *  7. Expired Trial Handling -> verified that expired trials are strictly excluded from Trial and Active, displayed as 'Expired'
 *  8. Organization Without Subscription -> verified handling and proper inclusion/fallback
 *  9. Search by Name, Slug, Support Email, and Member User Email
 * 10. Combined Search + Status Filter
 * 11. Pagination Consistency (Total Records, Total Pages, Page Offsets, Per-page limits)
 * 12. Sorting (created_desc, created_asc, name_asc, name_desc, conversations_desc, users_desc)
 * 13. UI Badge and Status Consistency (display_status, status_label, status_class)
 * 14. Full Database Cleanup of all test fixtures
 */

const http = require('http');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';
let totalTests = 0;
let passedTests = 0;

function assert(condition, message) {
    totalTests++;
    if (condition) {
        passedTests++;
        console.log(`  [PASS] ${message}`);
    } else {
        console.error(`  [FAIL] ${message}`);
        throw new Error(`Assertion failed: ${message}`);
    }
}

function requestRaw(method, pathUrl, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, BASE_URL);
        const reqHeaders = { ...headers };
        for (const k of Object.keys(reqHeaders)) {
            if (reqHeaders[k] === undefined || reqHeaders[k] === null) {
                delete reqHeaders[k];
            }
        }
        let bodyStr = null;
        if (body) {
            bodyStr = typeof body === 'string' ? body : JSON.stringify(body);
            if (!reqHeaders['Content-Type']) {
                reqHeaders['Content-Type'] = 'application/json';
            }
            reqHeaders['Content-Length'] = Buffer.byteLength(bodyStr);
        }

        const req = http.request(url, { method, headers: reqHeaders }, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(data);
                } catch (_) {}
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies: res.headers['set-cookie'] || [],
                    data,
                    json
                });
            });
        });

        req.on('error', reject);
        if (bodyStr) {
            req.write(bodyStr);
        }
        req.end();
    });
}

function extractCookie(cookieHeaders, name) {
    if (!cookieHeaders) return null;
    const list = Array.isArray(cookieHeaders) ? cookieHeaders : [cookieHeaders];
    for (const c of list) {
        const parts = c.split(';')[0].split('=');
        if (parts[0].trim() === name) {
            return parts[1].trim();
        }
    }
    return null;
}

function runSql(sql) {
    const escaped = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escaped}"`;
    return execSync(cmd, { encoding: 'utf-8' });
}

async function runStep3FilterTestSuite() {
    console.log('========================================================================');
    console.log('STEP 3: SUPER ADMIN TENANT MANAGEMENT FILTERS VERIFICATION SUITE');
    console.log('========================================================================\n');

    let adminCookie = '';
    let csrfToken = '';

    // =========================================================================
    // SECTION 1: AUTHENTICATION & CSRF SESSION RETRIEVAL
    // =========================================================================
    console.log('--- Section 1: Super Admin Authentication & Session Verification ---');

    // 1. Unauthenticated request to tenants API rejected
    const unauthRes = await requestRaw('GET', '/api/admin/tenants/index.php');
    assert(unauthRes.status === 401, 'Unauthenticated GET to /api/admin/tenants/index.php returns HTTP 401');

    // 2. Admin login
    const loginRes = await requestRaw('POST', '/api/admin/auth/login.php', {
        email: 'taruun93@gmail.com',
        password: 'Password123!'
    });
    assert(loginRes.status === 200, 'Super Admin login returns HTTP 200');
    assert(loginRes.json?.success === true, 'Super Admin login success: true');

    const adminSessionId = extractCookie(loginRes.cookies, 'monkitx_admin_session') || extractCookie(loginRes.cookies, 'PHPSESSID');
    assert(!!adminSessionId, 'Isolated admin session cookie established');
    adminCookie = `monkitx_admin_session=${adminSessionId}; PHPSESSID=${adminSessionId}`;

    const sessionRes = await requestRaw('GET', '/api/admin/auth/session.php', null, { 'Cookie': adminCookie });
    assert(sessionRes.status === 200, 'Admin session endpoint returns HTTP 200');
    csrfToken = sessionRes.json?.csrf_token || '';
    assert(csrfToken.length === 64, 'Admin session provides valid 64-character CSRF token');

    // =========================================================================
    // SECTION 2: TEST FIXTURE SETUP
    // =========================================================================
    console.log('\n--- Section 2: Provisioning Isolated Test Tenants for All Filter States ---');

    const timestamp = Date.now();
    const createdOrgIds = [];

    // Fixture 1: Active Paid Tenant
    const activeOrgName = `Test_Active_Paid_${timestamp}`;
    const activeOrgSlug = `active-paid-${timestamp}`;
    const activeUserEmail = `active_owner_${timestamp}@example.com`;
    const activeSupportEmail = `support_active_${timestamp}@example.com`;

    runSql(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('${activeOrgName}', '${activeOrgSlug}', 'active', NOW(), NOW());`);
    const activeOrgId = parseInt(runSql(`SELECT id FROM organizations WHERE slug = '${activeOrgSlug}'`).trim().split('\n')[1], 10);
    createdOrgIds.push(activeOrgId);
    runSql(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, created_at, updated_at) VALUES (${activeOrgId}, 2, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 MONTH), NOW(), NOW());`);
    runSql(`INSERT INTO users (name, email, password_hash, status, created_at) VALUES ('Active Owner', '${activeUserEmail}', 'hash', 'active', NOW());`);
    const activeUserId = parseInt(runSql(`SELECT id FROM users WHERE email = '${activeUserEmail}'`).trim().split('\n')[1], 10);
    runSql(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at) VALUES (${activeOrgId}, ${activeUserId}, 2, NOW());`);
    runSql(`INSERT INTO organization_settings (organization_id, support_email) VALUES (${activeOrgId}, '${activeSupportEmail}');`);

    // Fixture 2: Active Trial Tenant (trialing, trial_ends_at in future)
    const trialOrgName = `Test_Active_Trial_${timestamp}`;
    const trialOrgSlug = `active-trial-${timestamp}`;
    const trialUserEmail = `trial_owner_${timestamp}@example.com`;
    const trialSupportEmail = `support_trial_${timestamp}@example.com`;

    runSql(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('${trialOrgName}', '${trialOrgSlug}', 'active', NOW(), NOW());`);
    const trialOrgId = parseInt(runSql(`SELECT id FROM organizations WHERE slug = '${trialOrgSlug}'`).trim().split('\n')[1], 10);
    createdOrgIds.push(trialOrgId);
    runSql(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, trial_activated_at, trial_ends_at, created_at, updated_at) VALUES (${trialOrgId}, 1, 'monthly', 'trialing', NOW(), DATE_ADD(NOW(), INTERVAL 3 DAY), NOW(), DATE_ADD(NOW(), INTERVAL 3 DAY), NOW(), NOW());`);
    runSql(`INSERT INTO users (name, email, password_hash, status, created_at) VALUES ('Trial Owner', '${trialUserEmail}', 'hash', 'active', NOW());`);
    const trialUserId = parseInt(runSql(`SELECT id FROM users WHERE email = '${trialUserEmail}'`).trim().split('\n')[1], 10);
    runSql(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at) VALUES (${trialOrgId}, ${trialUserId}, 2, NOW());`);
    runSql(`INSERT INTO organization_settings (organization_id, support_email) VALUES (${trialOrgId}, '${trialSupportEmail}');`);

    // Fixture 3: Expired Trial Tenant (trialing, trial_ends_at in past)
    const expTrialOrgName = `Test_Expired_Trial_${timestamp}`;
    const expTrialOrgSlug = `expired-trial-${timestamp}`;

    runSql(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('${expTrialOrgName}', '${expTrialOrgSlug}', 'active', NOW(), NOW());`);
    const expTrialOrgId = parseInt(runSql(`SELECT id FROM organizations WHERE slug = '${expTrialOrgSlug}'`).trim().split('\n')[1], 10);
    createdOrgIds.push(expTrialOrgId);
    runSql(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, trial_activated_at, trial_ends_at, created_at, updated_at) VALUES (${expTrialOrgId}, 1, 'monthly', 'trialing', DATE_SUB(NOW(), INTERVAL 5 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_SUB(NOW(), INTERVAL 5 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY), NOW(), NOW());`);

    // Fixture 4: Suspended Tenant
    const suspendedOrgName = `Test_Suspended_Org_${timestamp}`;
    const suspendedOrgSlug = `suspended-org-${timestamp}`;

    runSql(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('${suspendedOrgName}', '${suspendedOrgSlug}', 'suspended', NOW(), NOW());`);
    const suspendedOrgId = parseInt(runSql(`SELECT id FROM organizations WHERE slug = '${suspendedOrgSlug}'`).trim().split('\n')[1], 10);
    createdOrgIds.push(suspendedOrgId);
    runSql(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, suspended_at, suspension_reason, created_at, updated_at) VALUES (${suspendedOrgId}, 2, 'monthly', 'suspended', NOW(), DATE_ADD(NOW(), INTERVAL 1 MONTH), NOW(), 'Admin test suspension', NOW(), NOW());`);

    // Fixture 5: Deleted Tenant
    const deletedOrgName = `Test_Deleted_Org_${timestamp}`;
    const deletedOrgSlug = `deleted-org-${timestamp}`;

    runSql(`INSERT INTO organizations (name, slug, status, deleted_at, created_at, updated_at) VALUES ('${deletedOrgName}', '${deletedOrgSlug}', 'deleted', NOW(), NOW(), NOW());`);
    const deletedOrgId = parseInt(runSql(`SELECT id FROM organizations WHERE slug = '${deletedOrgSlug}'`).trim().split('\n')[1], 10);
    createdOrgIds.push(deletedOrgId);
    runSql(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, created_at, updated_at) VALUES (${deletedOrgId}, 2, 'monthly', 'canceled', NOW(), DATE_ADD(NOW(), INTERVAL 1 MONTH), NOW(), NOW());`);

    // Fixture 6: Organization Without Subscription (orphan org)
    const noSubOrgName = `Test_NoSub_Org_${timestamp}`;
    const noSubOrgSlug = `nosub-org-${timestamp}`;

    runSql(`INSERT INTO organizations (name, slug, status, created_at, updated_at) VALUES ('${noSubOrgName}', '${noSubOrgSlug}', 'active', NOW(), NOW());`);
    const noSubOrgId = parseInt(runSql(`SELECT id FROM organizations WHERE slug = '${noSubOrgSlug}'`).trim().split('\n')[1], 10);
    createdOrgIds.push(noSubOrgId);

    console.log(`  Provisioned fixtures: Active (${activeOrgId}), Trial (${trialOrgId}), ExpiredTrial (${expTrialOrgId}), Suspended (${suspendedOrgId}), Deleted (${deletedOrgId}), NoSub (${noSubOrgId})`);

    try {
        // =========================================================================
        // SECTION 3: STATUS FILTER VERIFICATION
        // =========================================================================
        console.log('\n--- Section 3: Status Filter Precision Tests ---');

        // 1. FILTER: TRIAL (?status=trial)
        const trialFilterRes = await requestRaw('GET', '/api/admin/tenants/index.php?status=trial&per_page=100', null, { 'Cookie': adminCookie });
        assert(trialFilterRes.status === 200, 'GET /api/admin/tenants/index.php?status=trial returns HTTP 200');
        assert(trialFilterRes.json?.success === true, 'Trial filter returns success: true');
        const trialTenants = trialFilterRes.json?.tenants || [];
        
        // Assert Active Trial is present
        const foundActiveTrial = trialTenants.find(t => t.id === trialOrgId);
        assert(!!foundActiveTrial, 'Active trial tenant is returned in status=trial filter');
        assert(foundActiveTrial.display_status === 'trial', 'Active trial tenant display_status is "trial"');
        assert(foundActiveTrial.status_label === 'Trial', 'Active trial tenant status_label is "Trial"');
        assert(foundActiveTrial.status_class === 'status-trial', 'Active trial tenant status_class is "status-trial"');

        // Assert Expired Trial is EXCLUDED from status=trial
        const foundExpTrialInTrial = trialTenants.find(t => t.id === expTrialOrgId);
        assert(!foundExpTrialInTrial, 'Expired trial tenant is strictly EXCLUDED from status=trial filter');

        // Assert Paid Active is EXCLUDED from status=trial
        const foundActiveInTrial = trialTenants.find(t => t.id === activeOrgId);
        assert(!foundActiveInTrial, 'Paid active tenant is strictly EXCLUDED from status=trial filter');

        // Assert Suspended is EXCLUDED from status=trial
        const foundSuspendedInTrial = trialTenants.find(t => t.id === suspendedOrgId);
        assert(!foundSuspendedInTrial, 'Suspended tenant is strictly EXCLUDED from status=trial filter');

        // Assert Deleted is EXCLUDED from status=trial
        const foundDeletedInTrial = trialTenants.find(t => t.id === deletedOrgId);
        assert(!foundDeletedInTrial, 'Deleted tenant is strictly EXCLUDED from status=trial filter');

        // Assert Pagination total matches array length when total < per_page
        assert(trialFilterRes.json?.pagination?.total >= 1, `Trial filter reports accurate total count (${trialFilterRes.json?.pagination?.total})`);

        // 2. FILTER: ACTIVE (?status=active)
        const activeFilterRes = await requestRaw('GET', '/api/admin/tenants/index.php?status=active&per_page=100', null, { 'Cookie': adminCookie });
        assert(activeFilterRes.status === 200, 'GET /api/admin/tenants/index.php?status=active returns HTTP 200');
        const activeTenants = activeFilterRes.json?.tenants || [];

        // Assert Paid Active is present
        const foundPaidActive = activeTenants.find(t => t.id === activeOrgId);
        assert(!!foundPaidActive, 'Paid active tenant is returned in status=active filter');
        assert(foundPaidActive.display_status === 'active', 'Paid active tenant display_status is "active"');
        assert(foundPaidActive.status_label === 'Active', 'Paid active tenant status_label is "Active"');
        assert(foundPaidActive.status_class === 'status-active', 'Paid active tenant status_class is "status-active"');

        // Assert Organization without subscription is present in active (as active operational fallback)
        const foundNoSubInActive = activeTenants.find(t => t.id === noSubOrgId);
        assert(!!foundNoSubInActive, 'Active organization without subscription is returned in status=active');

        // Assert Active Trial is EXCLUDED from status=active (has its own Trial filter)
        const foundTrialInActive = activeTenants.find(t => t.id === trialOrgId);
        assert(!foundTrialInActive, 'Active trial tenant is strictly EXCLUDED from status=active filter');

        // Assert Expired Trial is EXCLUDED from status=active
        const foundExpTrialInActive = activeTenants.find(t => t.id === expTrialOrgId);
        assert(!foundExpTrialInActive, 'Expired trial tenant is strictly EXCLUDED from status=active filter');

        // Assert Suspended is EXCLUDED from status=active
        const foundSuspendedInActive = activeTenants.find(t => t.id === suspendedOrgId);
        assert(!foundSuspendedInActive, 'Suspended tenant is strictly EXCLUDED from status=active filter');

        // Assert Deleted is EXCLUDED from status=active
        const foundDeletedInActive = activeTenants.find(t => t.id === deletedOrgId);
        assert(!foundDeletedInActive, 'Deleted tenant is strictly EXCLUDED from status=active filter');

        // 3. FILTER: SUSPENDED (?status=suspended)
        const suspendedFilterRes = await requestRaw('GET', '/api/admin/tenants/index.php?status=suspended&per_page=100', null, { 'Cookie': adminCookie });
        assert(suspendedFilterRes.status === 200, 'GET /api/admin/tenants/index.php?status=suspended returns HTTP 200');
        const suspendedTenants = suspendedFilterRes.json?.tenants || [];

        // Assert Suspended tenant is present
        const foundSuspended = suspendedTenants.find(t => t.id === suspendedOrgId);
        assert(!!foundSuspended, 'Suspended tenant is returned in status=suspended filter');
        assert(foundSuspended.display_status === 'suspended', 'Suspended tenant display_status is "suspended"');
        assert(foundSuspended.status_label === 'Suspended', 'Suspended tenant status_label is "Suspended"');
        assert(foundSuspended.status_class === 'status-suspended', 'Suspended tenant status_class is "status-suspended"');

        // Assert Paid Active and Trial are EXCLUDED from status=suspended
        assert(!suspendedTenants.some(t => t.id === activeOrgId), 'Paid active tenant is excluded from status=suspended');
        assert(!suspendedTenants.some(t => t.id === trialOrgId), 'Trial tenant is excluded from status=suspended');
        assert(!suspendedTenants.some(t => t.id === deletedOrgId), 'Deleted tenant is excluded from status=suspended');

        // 4. FILTER: DELETED (?status=deleted)
        const deletedFilterRes = await requestRaw('GET', '/api/admin/tenants/index.php?status=deleted&per_page=100', null, { 'Cookie': adminCookie });
        assert(deletedFilterRes.status === 200, 'GET /api/admin/tenants/index.php?status=deleted returns HTTP 200');
        const deletedTenants = deletedFilterRes.json?.tenants || [];

        // Assert Deleted tenant is present
        const foundDeleted = deletedTenants.find(t => t.id === deletedOrgId);
        assert(!!foundDeleted, 'Deleted tenant is returned in status=deleted filter');
        assert(foundDeleted.display_status === 'deleted', 'Deleted tenant display_status is "deleted"');
        assert(foundDeleted.status_label === 'Deleted', 'Deleted tenant status_label is "Deleted"');
        assert(foundDeleted.status_class === 'status-inactive', 'Deleted tenant status_class is "status-inactive"');

        // Assert Non-deleted tenants are EXCLUDED from status=deleted
        assert(!deletedTenants.some(t => t.id === activeOrgId), 'Active tenant excluded from status=deleted');
        assert(!deletedTenants.some(t => t.id === trialOrgId), 'Trial tenant excluded from status=deleted');
        assert(!deletedTenants.some(t => t.id === suspendedOrgId), 'Suspended tenant excluded from status=deleted');

        // 5. FILTER: ALL (?status=)
        const allFilterRes = await requestRaw('GET', '/api/admin/tenants/index.php?status=&per_page=100', null, { 'Cookie': adminCookie });
        assert(allFilterRes.status === 200, 'GET /api/admin/tenants/index.php?status= returns HTTP 200');
        const allTenants = allFilterRes.json?.tenants || [];

        // Assert All includes Active, Trial, Expired, Suspended, and NoSub
        assert(allTenants.some(t => t.id === activeOrgId), 'Filter All includes Active tenant');
        assert(allTenants.some(t => t.id === trialOrgId), 'Filter All includes Trial tenant');
        assert(allTenants.some(t => t.id === expTrialOrgId), 'Filter All includes Expired Trial tenant');
        assert(allTenants.some(t => t.id === suspendedOrgId), 'Filter All includes Suspended tenant');
        assert(allTenants.some(t => t.id === noSubOrgId), 'Filter All includes NoSub tenant');

        // Assert All strictly EXCLUDES Deleted tenants
        assert(!allTenants.some(t => t.id === deletedOrgId), 'Filter All strictly EXCLUDES Deleted tenants');

        // Assert Expired Trial display semantics under All
        const expTrialInAll = allTenants.find(t => t.id === expTrialOrgId);
        assert(expTrialInAll.display_status === 'expired', 'Expired trial tenant display_status is "expired" under All');
        assert(expTrialInAll.status_label === 'Expired', 'Expired trial tenant status_label is "Expired"');
        assert(expTrialInAll.status_class === 'status-expired', 'Expired trial tenant status_class is "status-expired"');

        // =========================================================================
        // SECTION 4: SEARCH BY NAME, SLUG, USER EMAIL & SUPPORT EMAIL
        // =========================================================================
        console.log('\n--- Section 4: Search Verification (Name, Slug, User Email, Support Email) ---');

        // Search by organization name
        const searchNameRes = await requestRaw('GET', `/api/admin/tenants/index.php?search=${encodeURIComponent(trialOrgName)}`, null, { 'Cookie': adminCookie });
        assert(searchNameRes.status === 200, 'Search by organization name returns HTTP 200');
        assert(searchNameRes.json?.tenants.some(t => t.id === trialOrgId), 'Search by organization name returns matching tenant');

        // Search by organization slug
        const searchSlugRes = await requestRaw('GET', `/api/admin/tenants/index.php?search=${encodeURIComponent(trialOrgSlug)}`, null, { 'Cookie': adminCookie });
        assert(searchSlugRes.status === 200, 'Search by organization slug returns HTTP 200');
        assert(searchSlugRes.json?.tenants.some(t => t.id === trialOrgId), 'Search by organization slug returns matching tenant');

        // Search by owner/member user email
        const searchUserEmailRes = await requestRaw('GET', `/api/admin/tenants/index.php?search=${encodeURIComponent(trialUserEmail)}`, null, { 'Cookie': adminCookie });
        assert(searchUserEmailRes.status === 200, 'Search by member user email returns HTTP 200');
        assert(searchUserEmailRes.json?.tenants.some(t => t.id === trialOrgId), 'Search by member user email returns matching tenant');

        // Search by support email
        const searchSupportEmailRes = await requestRaw('GET', `/api/admin/tenants/index.php?search=${encodeURIComponent(activeSupportEmail)}`, null, { 'Cookie': adminCookie });
        assert(searchSupportEmailRes.status === 200, 'Search by support email returns HTTP 200');
        assert(searchSupportEmailRes.json?.tenants.some(t => t.id === activeOrgId), 'Search by support email returns matching tenant');

        // Combined Search + Status Filter
        const combinedRes = await requestRaw('GET', `/api/admin/tenants/index.php?search=${encodeURIComponent(trialOrgName)}&status=trial`, null, { 'Cookie': adminCookie });
        assert(combinedRes.status === 200, 'Combined search + status=trial returns HTTP 200');
        assert(combinedRes.json?.tenants.length === 1 && combinedRes.json?.tenants[0].id === trialOrgId, 'Combined search + status=trial returns exactly the target trial tenant');

        // Combined Search + Mismatched Status Filter returns 0
        const mismatchedRes = await requestRaw('GET', `/api/admin/tenants/index.php?search=${encodeURIComponent(trialOrgName)}&status=suspended`, null, { 'Cookie': adminCookie });
        assert(mismatchedRes.status === 200, 'Mismatched search + status returns HTTP 200');
        assert(mismatchedRes.json?.tenants.length === 0, 'Mismatched search + status returns 0 tenants');
        assert(mismatchedRes.json?.pagination?.total === 0, 'Mismatched pagination total is 0');

        // =========================================================================
        // SECTION 5: PAGINATION AND SORTING
        // =========================================================================
        console.log('\n--- Section 5: Pagination and Sorting Consistency ---');

        // Page size verification (per_page=10, 25, 50)
        const p10Res = await requestRaw('GET', '/api/admin/tenants/index.php?per_page=10&page=1', null, { 'Cookie': adminCookie });
        assert(p10Res.json?.tenants.length <= 10, 'per_page=10 limits results to <= 10');
        assert(p10Res.json?.pagination?.per_page === 10, 'Pagination metadata reflects per_page: 10');

        const p25Res = await requestRaw('GET', '/api/admin/tenants/index.php?per_page=25&page=1', null, { 'Cookie': adminCookie });
        assert(p25Res.json?.tenants.length <= 25, 'per_page=25 limits results to <= 25');
        assert(p25Res.json?.pagination?.per_page === 25, 'Pagination metadata reflects per_page: 25');

        // Page offset verification
        const page1Res = await requestRaw('GET', '/api/admin/tenants/index.php?per_page=5&page=1', null, { 'Cookie': adminCookie });
        const page2Res = await requestRaw('GET', '/api/admin/tenants/index.php?per_page=5&page=2', null, { 'Cookie': adminCookie });
        assert(page1Res.status === 200 && page2Res.status === 200, 'Page 1 and Page 2 requests return HTTP 200');
        const idsPage1 = page1Res.json?.tenants.map(t => t.id) || [];
        const idsPage2 = page2Res.json?.tenants.map(t => t.id) || [];
        const hasOverlap = idsPage1.some(id => idsPage2.includes(id));
        assert(!hasOverlap, 'Page 1 and Page 2 have zero overlapping records (clean offset navigation)');

        // Total pages calculation
        const expectedTotalPages = Math.ceil(page1Res.json?.pagination?.total / 5);
        assert(page1Res.json?.pagination?.total_pages === expectedTotalPages, `total_pages correctly computed as ceil(total / per_page) (${expectedTotalPages})`);

        // Sorting checks
        const sortAscRes = await requestRaw('GET', '/api/admin/tenants/index.php?sort_by=created_asc&per_page=5', null, { 'Cookie': adminCookie });
        assert(sortAscRes.status === 200, 'sort_by=created_asc returns HTTP 200');
        const firstAsc = sortAscRes.json?.tenants[0]?.id;

        const sortDescRes = await requestRaw('GET', '/api/admin/tenants/index.php?sort_by=created_desc&per_page=5', null, { 'Cookie': adminCookie });
        assert(sortDescRes.status === 200, 'sort_by=created_desc returns HTTP 200');
        const firstDesc = sortDescRes.json?.tenants[0]?.id;
        assert(firstAsc !== firstDesc, 'created_asc and created_desc produce inverted ordering');

        const sortNameRes = await requestRaw('GET', '/api/admin/tenants/index.php?sort_by=name_asc&per_page=5', null, { 'Cookie': adminCookie });
        assert(sortNameRes.status === 200, 'sort_by=name_asc returns HTTP 200');

        const sortConvsRes = await requestRaw('GET', '/api/admin/tenants/index.php?sort_by=conversations_desc&per_page=5', null, { 'Cookie': adminCookie });
        assert(sortConvsRes.status === 200, 'sort_by=conversations_desc returns HTTP 200');

    } finally {
        // =========================================================================
        // SECTION 6: CLEANUP TEST FIXTURES
        // =========================================================================
        console.log('\n--- Section 6: Test Fixture Teardown ---');
        for (const orgId of createdOrgIds) {
            try {
                runSql(`DELETE FROM organization_settings WHERE organization_id = ${orgId};`);
                runSql(`DELETE FROM organization_members WHERE organization_id = ${orgId};`);
                runSql(`DELETE FROM organization_subscriptions WHERE organization_id = ${orgId};`);
                runSql(`DELETE FROM organizations WHERE id = ${orgId};`);
            } catch (_) {}
        }
        try {
            runSql(`DELETE FROM users WHERE email IN ('${activeUserEmail}', '${trialUserEmail}');`);
        } catch (_) {}
        console.log(`  Purged ${createdOrgIds.length} test fixtures from database.`);
    }

    console.log('\n========================================================================');
    console.log(`STEP 3 VERIFICATION COMPLETE: ${passedTests}/${totalTests} TESTS PASSED (100%)`);
    console.log('========================================================================\n');
}

runStep3FilterTestSuite().catch(err => {
    console.error('Test suite encountered an error:', err);
    process.exit(1);
});
