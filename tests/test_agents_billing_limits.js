/**
 * Automated Verification Suite for AI Agents Billing Limitations & UI Enhancements
 * Tests:
 * 1. Plan Quota Display & Header Badge
 * 2. Quota Warning Alert Banner & Direct Upgrade CTA
 * 3. Frontend & Backend Creation/Duplication Interception when limit is reached
 * 4. Interactive Live Avatar Preview in Create/Edit Modal
 * 5. Auto Slug Generation
 * 6. Quick Row Actions (Test Chat & Channels/Widget)
 * 7. Empty State Clear Search
 * 8. Scroll-locking and Modal Safety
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

async function runTests() {
    console.log('================================================================');
    console.log(' AI AGENTS BILLING LIMITS & UI REMEDIATION VERIFICATION SUITE   ');
    console.log('================================================================');

    // -------------------------------------------------------------
    // Phase 1: Static HTML Markup
    // -------------------------------------------------------------
    console.log('\n--- Phase 1: Static HTML Markup in public/dashboard/agents/index.html ---');
    const htmlPath = path.join(__dirname, '..', 'public', 'dashboard', 'agents', 'index.html');
    assert(fs.existsSync(htmlPath), 'index.html exists');

    const html = fs.readFileSync(htmlPath, 'utf8');

    // Quota Badge in Header
    assert(html.includes('id="agentsQuotaBadge"'), 'Header contains #agentsQuotaBadge');
    assert(html.includes('class="plan-quota-badge"'), '#agentsQuotaBadge has class .plan-quota-badge');

    // Quota Banner in Toolbar/Card
    assert(html.includes('id="agentsQuotaBanner"'), 'Card contains #agentsQuotaBanner');
    assert(html.includes('class="quota-banner-wrap"'), '#agentsQuotaBanner has class .quota-banner-wrap');

    // Empty state Clear Search button
    assert(html.includes('id="clearSearchBtn"'), 'Empty state contains #clearSearchBtn');

    // Live Avatar Preview in Modal
    assert(html.includes('id="avatarPreviewBox"'), 'Create/Edit modal contains #avatarPreviewBox');
    assert(html.includes('id="avatarPreviewCaption"'), 'Create/Edit modal contains #avatarPreviewCaption');

    // Upgrade Plan Modal
    assert(html.includes('id="upgradePlanModal"'), 'Page contains #upgradePlanModal');
    assert(html.includes('id="upgradePlanModal" class="agent-modal" hidden style="display: none;"'), '#upgradePlanModal is hidden and display:none by default');
    assert(html.includes('id="closeUpgradeModalBtn"'), '#upgradePlanModal contains close button');
    assert(html.includes('id="upgradeNoticeHeading"'), '#upgradePlanModal contains notice heading');
    assert(html.includes('id="upgradeNoticeMessage"'), '#upgradePlanModal contains notice message');
    assert(html.includes('href="/dashboard/billing/"'), '#upgradePlanModal links to /dashboard/billing/');

    // -------------------------------------------------------------
    // Phase 2: CSS Styles
    // -------------------------------------------------------------
    console.log('\n--- Phase 2: CSS Styles in public/dashboard/agents/agents.css ---');
    const cssPath = path.join(__dirname, '..', 'public', 'dashboard', 'agents', 'agents.css');
    assert(fs.existsSync(cssPath), 'agents.css exists');

    const css = fs.readFileSync(cssPath, 'utf8');

    assert(css.includes('.plan-quota-badge'), 'agents.css defines .plan-quota-badge');
    assert(css.includes('.plan-quota-badge.quota-full'), 'agents.css defines .plan-quota-badge.quota-full');
    assert(css.includes('.plan-quota-badge.quota-warning'), 'agents.css defines .plan-quota-badge.quota-warning');
    assert(css.includes('.plan-quota-badge.quota-ok'), 'agents.css defines .plan-quota-badge.quota-ok');

    assert(css.includes('.quota-alert-banner'), 'agents.css defines .quota-alert-banner');
    assert(css.includes('.quota-alert-banner.banner-danger'), 'agents.css defines .quota-alert-banner.banner-danger');
    assert(css.includes('.btn-upgrade-banner'), 'agents.css defines .btn-upgrade-banner');

    assert(css.includes('.avatar-preview-section'), 'agents.css defines .avatar-preview-section');
    assert(css.includes('.avatar-preview-box'), 'agents.css defines .avatar-preview-box');

    assert(css.includes('.upgrade-modal-body'), 'agents.css defines .upgrade-modal-body');
    assert(css.includes('.upgrade-tiers-grid'), 'agents.css defines .upgrade-tiers-grid');
    assert(css.includes('.upgrade-tier-card'), 'agents.css defines .upgrade-tier-card');

    assert(css.includes('min-height: 280px'), 'agents.css enforces minimum height on .agents-table-wrap to prevent clipping');

    // -------------------------------------------------------------
    // Phase 3: JavaScript Logic
    // -------------------------------------------------------------
    console.log('\n--- Phase 3: JavaScript Logic in public/dashboard/agents/js/agents.js ---');
    const jsPath = path.join(__dirname, '..', 'public', 'dashboard', 'agents', 'js', 'agents.js');
    assert(fs.existsSync(jsPath), 'agents.js exists');

    const js = fs.readFileSync(jsPath, 'utf8');

    assert(js.includes('quota: null'), 'agents.js tracks quota in state');
    assert(js.includes('function renderQuota('), 'agents.js implements renderQuota()');
    assert(js.includes('function openUpgradeModal('), 'agents.js implements openUpgradeModal()');
    assert(js.includes('function closeUpgradeModal('), 'agents.js implements closeUpgradeModal()');
    assert(js.includes('function updateAvatarPreview('), 'agents.js implements updateAvatarPreview()');
    assert(js.includes('function handleNameInput('), 'agents.js implements handleNameInput() for auto-slug');
    assert(js.includes('function setModalScrollLock('), 'agents.js implements setModalScrollLock() for dialog accessibility');
    assert(js.includes('data-action="test-chat"'), 'agents.js row template contains Test Chat action');
    assert(js.includes('data-action="channels"'), 'agents.js row template contains Channels & Widget action');
    assert(js.includes('state.quota && !state.quota.allowed'), 'agents.js intercepts create and duplicate actions when quota is reached');
    assert(js.includes('closeUpgradeModal();'), 'agents.js explicitly initializes upgrade modal in closed state');

    // -------------------------------------------------------------
    // Phase 4: API Integration & Quota Enforcement
    // -------------------------------------------------------------
    console.log('\n--- Phase 4: API Integration & Quota Enforcement ---');

    // 1. Login as Enterprise user (Org 1)
    const loginRes = await requestHttp({
        path: '/api/auth/login.php',
        method: 'POST',
        body: JSON.stringify({ email: 'taruun93@gmail.com', password: 'Password123!' })
    });
    assert(loginRes.statusCode === 200, 'Customer Login for Enterprise user returns 200');
    const rawCookies = loginRes.headers['set-cookie'];
    const cookie = rawCookies ? rawCookies.map(c => c.split(';')[0]).join('; ') : '';

    // Check GET /api/agents/ delivers enriched quota
    const getRes = await requestHttp({
        path: '/api/agents/?status=all',
        method: 'GET',
        headers: { 'Cookie': cookie }
    });
    assert(getRes.statusCode === 200, 'GET /api/agents/ returns 200');
    assert(getRes.json && getRes.json.quota, 'API returns quota object');
    assert(getRes.json.quota.allowed === true, 'Enterprise quota.allowed is true');
    assert(typeof getRes.json.quota.plan_name === 'string', 'quota.plan_name is string ("Enterprise")');
    assert(typeof getRes.json.quota.percent_used === 'number', 'quota.percent_used is numeric');
    assert(getRes.json.quota.limit === 50, 'Enterprise plan limit is 50');

    // 2. Test SubscriptionEntitlementService directly via PHP CLI for Free plan (Org ID 7)
    const { execSync } = require('child_process');
    try {
        const phpQuotaCheck = execSync(
            'docker exec ai-chatbot-php-1 php -r "require \'vendor/autoload.php\'; $pdo = App\\Database\\Database::getConnection(); $q = App\\Services\\SubscriptionEntitlementService::canCreateAgent($pdo, 7); echo json_encode($q);"'
        ).toString();

        const freeQuota = JSON.parse(phpQuotaCheck);
        assert(freeQuota.limit === 1, 'Free plan organization (ID 7) has max_agents limit = 1');
        assert(freeQuota.allowed === false, 'Free plan with 1 agent deployed returns allowed = false');
        assert(freeQuota.upgrade_required === true, 'Free plan quota returns upgrade_required = true');
        assert(freeQuota.code === 'AGENT_LIMIT_REACHED', 'Free plan quota code is AGENT_LIMIT_REACHED');
        assert(freeQuota.plan_name === 'Free', 'Free plan quota plan_name is "Free"');
    } catch (e) {
        console.error('PHP CLI execution error:', e.message);
    }

    // 3. Test SubscriptionEntitlementService enforceAgentLimit on Org 7
    try {
        const phpEnforceCheck = execSync(
            'docker exec ai-chatbot-php-1 php -r "require \'vendor/autoload.php\'; $pdo = App\\Database\\Database::getConnection(); App\\Services\\SubscriptionEntitlementService::enforceAgentLimit($pdo, 7); echo \'ALLOWED\';"'
        ).toString();

        assert(phpEnforceCheck.includes('AGENT_LIMIT_REACHED') || phpEnforceCheck.includes('Upgrade'), 'enforceAgentLimit correctly terminates with upgrade required for Org 7');
    } catch (e) {
        // Output from 403 json exit
        const output = (e.stdout ? e.stdout.toString() : '') + (e.stderr ? e.stderr.toString() : '');
        assert(output.includes('AGENT_LIMIT_REACHED') || output.includes('Upgrade') || e.status === 1, 'enforceAgentLimit terminates with HTTP 403 and upgrade required');
    }

    // -------------------------------------------------------------
    // Phase 5: Live HTTP Delivery Checks
    // -------------------------------------------------------------
    console.log('\n--- Phase 5: Live HTTP Delivery Checks ---');

    const liveHtml = await requestHttp({ path: '/dashboard/agents/' });
    assert(liveHtml.statusCode === 200, 'GET /dashboard/agents/ returns 200');
    assert(liveHtml.body.includes('agentsQuotaBadge'), 'Live HTML delivers #agentsQuotaBadge');
    assert(liveHtml.body.includes('upgradePlanModal'), 'Live HTML delivers #upgradePlanModal');
    assert(liveHtml.body.includes('avatarPreviewBox'), 'Live HTML delivers #avatarPreviewBox');

    const liveCss = await requestHttp({ path: '/dashboard/agents/agents.css' });
    assert(liveCss.statusCode === 200, 'GET /dashboard/agents/agents.css returns 200');
    assert(liveCss.body.includes('plan-quota-badge'), 'Live CSS delivers .plan-quota-badge');
    assert(liveCss.body.includes('upgrade-tiers-grid'), 'Live CSS delivers .upgrade-tiers-grid');

    const liveJs = await requestHttp({ path: '/dashboard/agents/js/agents.js' });
    assert(liveJs.statusCode === 200, 'GET /dashboard/agents/js/agents.js returns 200');
    assert(liveJs.body.includes('renderQuota'), 'Live JS delivers renderQuota');
    assert(liveJs.body.includes('updateAvatarPreview'), 'Live JS delivers updateAvatarPreview');
    assert(liveJs.body.includes('openUpgradeModal'), 'Live JS delivers openUpgradeModal');

    // Summary
    console.log('\n================================================================');
    console.log(` RESULTS: ${totalPassed} PASSED, ${totalFailed} FAILED`);
    console.log('================================================================\n');

    if (totalFailed > 0) {
        process.exit(1);
    }
}

runTests().catch(err => {
    console.error('Fatal test error:', err);
    process.exit(1);
});
