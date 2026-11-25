/**
 * STEP 4A VERIFICATION TEST SUITE
 * monk-it-x-ai-chatbot / SaaS Platform
 * 
 * Verifies Plan Features, Resource Quotas, API Responses,
 * Super Admin Management, Marketing Consistency, and Backend Enforcement.
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const { execSync } = require('child_process');

let passedTests = 0;
let totalTests = 0;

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

function request(options, data = null) {
    return new Promise((resolve, reject) => {
        const req = http.request(options, (res) => {
            let body = '';
            res.on('data', chunk => body += chunk);
            res.on('end', () => {
                let parsed = null;
                try {
                    parsed = JSON.parse(body);
                } catch (_) {
                    parsed = body;
                }
                resolve({ status: res.statusCode, headers: res.headers, body: parsed });
            });
        });
        req.on('error', reject);
        if (data) {
            req.write(typeof data === 'string' ? data : JSON.stringify(data));
        }
        req.end();
    });
}

function queryDb(sql) {
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password -N -e "${sql}" chatbot`;
    return execSync(cmd, { encoding: 'utf8' }).trim();
}

async function runTests() {
    console.log('========================================================================');
    console.log('STEP 4A: PLAN FEATURES & RESOURCE QUOTA VERIFICATION SUITE');
    console.log('========================================================================\n');

    // -------------------------------------------------------------
    // Section 1: Database plans Table Authoritative State
    // -------------------------------------------------------------
    console.log('--- Section 1: Database plans Table Verification ---');
    const plansRaw = queryDb('SELECT id, slug, max_agents, monthly_messages_quota, max_team_members, kb_storage_limit_mb, features FROM plans ORDER BY id ASC;');
    const lines = plansRaw.split('\n').filter(l => l.trim().length > 0);

    assert(lines.length === 4, 'Exactly 4 plans exist in the database (Free, Starter, Pro, Enterprise)');

    const plans = lines.map(line => {
        const parts = line.split('\t');
        return {
            id: parseInt(parts[0], 10),
            slug: parts[1],
            max_agents: parseInt(parts[2], 10),
            monthly_messages_quota: parseInt(parts[3], 10),
            max_team_members: parseInt(parts[4], 10),
            kb_storage_limit_mb: parseInt(parts[5], 10),
            features: JSON.parse(parts[6])
        };
    });

    const freePlan = plans.find(p => p.slug === 'free');
    const starterPlan = plans.find(p => p.slug === 'starter');
    const proPlan = plans.find(p => p.slug === 'pro');
    const enterprisePlan = plans.find(p => p.slug === 'enterprise');

    // Free
    assert(freePlan.max_agents === 1, 'Free plan max_agents is 1');
    assert(freePlan.monthly_messages_quota === 200, 'Free plan monthly_messages_quota is 200');
    assert(freePlan.max_team_members === 1, 'Free plan max_team_members is 1');
    assert(freePlan.kb_storage_limit_mb === 1, 'Free plan kb_storage_limit_mb is 1');
    assert(freePlan.features.includes('1 AI Chatbot Agent'), 'Free features list includes 1 AI Chatbot Agent');
    assert(freePlan.features.includes('1 MB Knowledge Base Storage'), 'Free features list includes 1 MB Knowledge Base Storage');

    // Starter
    assert(starterPlan.max_agents === 2, 'Starter plan max_agents is 2');
    assert(starterPlan.monthly_messages_quota === 5000, 'Starter plan monthly_messages_quota is 5,000');
    assert(starterPlan.max_team_members === 3, 'Starter plan max_team_members is 3');
    assert(starterPlan.kb_storage_limit_mb === 25, 'Starter plan kb_storage_limit_mb is 25');
    assert(starterPlan.features.includes('2 AI Chatbot Agents'), 'Starter features list includes 2 AI Chatbot Agents');
    assert(starterPlan.features.includes('5,000 AI Messages/month'), 'Starter features list includes 5,000 AI Messages/month');
    assert(starterPlan.features.includes('3 Team Members'), 'Starter features list includes 3 Team Members');
    assert(starterPlan.features.includes('25 MB Knowledge Base Storage'), 'Starter features list includes 25 MB Knowledge Base Storage');

    // Pro
    assert(proPlan.max_agents === 10, 'Pro plan max_agents is 10');
    assert(proPlan.monthly_messages_quota === 25000, 'Pro plan monthly_messages_quota is 25,000');
    assert(proPlan.max_team_members === 15, 'Pro plan max_team_members is 15');
    assert(proPlan.kb_storage_limit_mb === 250, 'Pro plan kb_storage_limit_mb is 250');
    assert(proPlan.features.includes('10 AI Chatbot Agents'), 'Pro features list includes 10 AI Chatbot Agents');
    assert(proPlan.features.includes('25,000 AI Messages/month'), 'Pro features list includes 25,000 AI Messages/month');
    assert(proPlan.features.includes('15 Team Members'), 'Pro features list includes 15 Team Members');
    assert(proPlan.features.includes('250 MB Knowledge Base Storage'), 'Pro features list includes 250 MB Knowledge Base Storage');

    // Enterprise (Proposed Verification Target)
    assert(enterprisePlan.max_agents === 50, 'Enterprise plan max_agents is 50');
    assert(enterprisePlan.monthly_messages_quota === 50000, 'Enterprise plan monthly_messages_quota is 50,000');
    assert(enterprisePlan.max_team_members === -1, 'Enterprise plan max_team_members is -1 (Unlimited)');
    assert(enterprisePlan.kb_storage_limit_mb === 1024, 'Enterprise plan kb_storage_limit_mb is 1024 (1 GB)');
    assert(enterprisePlan.features.includes('50 AI Chatbot Agents'), 'Enterprise features list includes 50 AI Chatbot Agents');
    assert(enterprisePlan.features.includes('50,000 AI Messages/month'), 'Enterprise features list includes 50,000 AI Messages/month');
    assert(enterprisePlan.features.includes('Unlimited Team Members'), 'Enterprise features list includes Unlimited Team Members');
    assert(enterprisePlan.features.includes('1 GB Knowledge Base Storage'), 'Enterprise features list includes 1 GB Knowledge Base Storage');

    // Quota Strict Hierarchy Check
    assert(freePlan.max_agents < starterPlan.max_agents, 'Agent hierarchy: Free (1) < Starter (2)');
    assert(starterPlan.max_agents < proPlan.max_agents, 'Agent hierarchy: Starter (2) < Pro (10)');
    assert(proPlan.max_agents < enterprisePlan.max_agents, 'Agent hierarchy: Pro (10) < Enterprise (50)');

    assert(freePlan.monthly_messages_quota < starterPlan.monthly_messages_quota, 'Message hierarchy: Free (200) < Starter (5,000)');
    assert(starterPlan.monthly_messages_quota < proPlan.monthly_messages_quota, 'Message hierarchy: Starter (5,000) < Pro (25,000)');
    assert(proPlan.monthly_messages_quota < enterprisePlan.monthly_messages_quota, 'Message hierarchy: Pro (25,000) < Enterprise (50,000)');

    assert(starterPlan.max_team_members < proPlan.max_team_members, 'Team hierarchy: Starter (3) < Pro (15)');
    assert(enterprisePlan.max_team_members === -1, 'Team hierarchy: Enterprise is Unlimited');

    assert(freePlan.kb_storage_limit_mb < starterPlan.kb_storage_limit_mb, 'Storage hierarchy: Free (1 MB) < Starter (25 MB)');
    assert(starterPlan.kb_storage_limit_mb < proPlan.kb_storage_limit_mb, 'Storage hierarchy: Starter (25 MB) < Pro (250 MB)');
    assert(proPlan.kb_storage_limit_mb < enterprisePlan.kb_storage_limit_mb, 'Storage hierarchy: Pro (250 MB) < Enterprise (1,024 MB / 1 GB)');

    // -------------------------------------------------------------
    // Section 2: Customer Public Billing API (/api/billing/plans.php)
    // -------------------------------------------------------------
    console.log('\n--- Section 2: Customer Public Billing API (/api/billing/plans.php) ---');
    const plansRes = await request({
        hostname: '127.0.0.1',
        port: 8080,
        path: '/api/billing/plans.php',
        method: 'GET'
    });

    assert(plansRes.status === 200, 'GET /api/billing/plans.php returns HTTP 200');
    assert(plansRes.body.success === true, 'Billing plans API returns success: true');
    assert(Array.isArray(plansRes.body.plans), 'Billing plans API returns plans array');

    const apiEnt = plansRes.body.plans.find(p => p.slug === 'enterprise');
    assert(apiEnt.max_agents === 50, 'API returns Enterprise max_agents = 50');
    assert(apiEnt.monthly_messages_quota === 50000, 'API returns Enterprise monthly_messages_quota = 50,000');
    assert(apiEnt.max_team_members === -1, 'API returns Enterprise max_team_members = -1');
    assert(apiEnt.kb_storage_limit_mb === 1024, 'API returns Enterprise kb_storage_limit_mb = 1024');
    assert(apiEnt.features.includes('50 AI Chatbot Agents'), 'API Enterprise features includes 50 AI Chatbot Agents');
    assert(apiEnt.features.includes('Unlimited Team Members'), 'API Enterprise features includes Unlimited Team Members');
    assert(apiEnt.features.includes('1 GB Knowledge Base Storage'), 'API Enterprise features includes 1 GB Knowledge Base Storage');

    // -------------------------------------------------------------
    // Section 3: Customer Protected Overview API (/api/billing/overview.php)
    // -------------------------------------------------------------
    console.log('\n--- Section 3: Customer Overview API (/api/billing/overview.php) ---');
    const loginPayload = JSON.stringify({ email: 'taruun93@gmail.com', password: 'Password123!' });
    const loginRes = await request({
        hostname: '127.0.0.1',
        port: 8080,
        path: '/api/auth/login.php',
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(loginPayload) }
    }, loginPayload);

    assert(loginRes.status === 200, 'Customer Login returns HTTP 200');
    const userCookie = loginRes.headers['set-cookie'] ? loginRes.headers['set-cookie'][0] : '';

    const overviewRes = await request({
        hostname: '127.0.0.1',
        port: 8080,
        path: '/api/billing/overview.php',
        method: 'GET',
        headers: { 'Cookie': userCookie }
    });

    assert(overviewRes.status === 200, 'GET /api/billing/overview.php returns HTTP 200');
    assert(overviewRes.body.success === true, 'Overview response returns success: true');
    assert(overviewRes.body.data.subscription.plan_name === 'Enterprise', 'Org 1 is on Enterprise plan');

    const quotas = overviewRes.body.data.quotas;
    assert(quotas.agents.limit === 50, 'Overview quotas reflect 50 agent limit');
    assert(quotas.messages.limit === 50000, 'Overview quotas reflect 50,000 message limit');
    assert(quotas.team.is_unlimited === true, 'Overview quotas reflect Unlimited team members');
    assert(quotas.storage.limit === 1024, 'Overview quotas reflect 1,024 MB (1 GB) storage limit');

    const modalPlans = overviewRes.body.data.plans;
    const modalEnt = modalPlans.find(p => p.slug === 'enterprise');
    const modalPro = modalPlans.find(p => p.slug === 'pro');
    const modalStarter = modalPlans.find(p => p.slug === 'starter');

    assert(modalEnt.features.slice(0, 5).includes('50 AI Chatbot Agents'), 'Modal Enterprise card shows 50 AI Chatbot Agents in top 5');
    assert(modalEnt.features.slice(0, 5).includes('Unlimited Team Members'), 'Modal Enterprise card shows Unlimited Team Members in top 5');
    assert(modalEnt.features.slice(0, 5).includes('1 GB Knowledge Base Storage'), 'Modal Enterprise card shows 1 GB Knowledge Base Storage in top 5');

    assert(modalPro.features.slice(0, 5).includes('10 AI Chatbot Agents'), 'Modal Pro card shows 10 AI Chatbot Agents in top 5');
    assert(modalPro.features.slice(0, 5).includes('15 Team Members'), 'Modal Pro card shows 15 Team Members in top 5');
    assert(modalPro.features.slice(0, 5).includes('250 MB Knowledge Base Storage'), 'Modal Pro card shows 250 MB Knowledge Base Storage in top 5');

    assert(modalStarter.features.slice(0, 5).includes('2 AI Chatbot Agents'), 'Modal Starter card shows 2 AI Chatbot Agents in top 5');
    assert(modalStarter.features.slice(0, 5).includes('3 Team Members'), 'Modal Starter card shows 3 Team Members in top 5');
    assert(modalStarter.features.slice(0, 5).includes('25 MB Knowledge Base Storage'), 'Modal Starter card shows 25 MB Knowledge Base Storage in top 5');

    // -------------------------------------------------------------
    // Section 4: Super Admin Plans API (/api/admin/subscriptions/plans.php)
    // -------------------------------------------------------------
    console.log('\n--- Section 4: Super Admin Plans API (/api/admin/subscriptions/plans.php) ---');
    const adminLoginPayload = JSON.stringify({ email: 'taruun93@gmail.com', password: 'Password123!' });
    const adminLoginRes = await request({
        hostname: '127.0.0.1',
        port: 8080,
        path: '/api/admin/auth/login.php',
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(adminLoginPayload) }
    }, adminLoginPayload);

    assert(adminLoginRes.status === 200, 'Super Admin Login returns HTTP 200');
    const adminCookie = adminLoginRes.headers['set-cookie'] ? adminLoginRes.headers['set-cookie'][0] : '';

    const adminPlansRes = await request({
        hostname: '127.0.0.1',
        port: 8080,
        path: '/api/admin/subscriptions/plans.php',
        method: 'GET',
        headers: { 'Cookie': adminCookie }
    });

    assert(adminPlansRes.status === 200, 'GET /api/admin/subscriptions/plans.php returns HTTP 200');
    assert(adminPlansRes.body.success === true, 'Admin plans API returns success: true');
    const adminEnt = adminPlansRes.body.plans.find(p => p.slug === 'enterprise');
    assert(adminEnt.max_agents === 50, 'Admin API returns Enterprise max_agents = 50');
    assert(adminEnt.max_team_members === -1, 'Admin API returns Enterprise max_team_members = -1 (Unlimited)');
    assert(adminEnt.kb_storage_limit_mb === 1024, 'Admin API returns Enterprise kb_storage_limit_mb = 1024 (1 GB)');

    // -------------------------------------------------------------
    // Section 5: Backend Quota Enforcement (SubscriptionEntitlementService)
    // -------------------------------------------------------------
    console.log('\n--- Section 5: Backend Quota Enforcement Verification ---');

    // Test formatStorageSize PHP logic
    const fmt1Gb = execSync("docker exec ai-chatbot-php-1 php -r \"require '/var/www/html/vendor/autoload.php'; echo App\\Services\\SubscriptionEntitlementService::formatStorageSize(1073741824);\"", { encoding: 'utf8' }).trim();
    assert(fmt1Gb === '1 GB', `formatStorageSize(1073741824 bytes) formats to '1 GB' (got '${fmt1Gb}')`);

    const fmt250Mb = execSync("docker exec ai-chatbot-php-1 php -r \"require '/var/www/html/vendor/autoload.php'; echo App\\Services\\SubscriptionEntitlementService::formatStorageSize(262144000);\"", { encoding: 'utf8' }).trim();
    assert(fmt250Mb === '250 MB', `formatStorageSize(250 MB bytes) formats to '250 MB' (got '${fmt250Mb}')`);

    // Verify team member unlimited logic in PHP
    const teamCheck = execSync("docker exec ai-chatbot-php-1 php -r \"require '/var/www/html/vendor/autoload.php'; $pdo=App\\Database\\Database::getConnection(); $res=App\\Services\\SubscriptionEntitlementService::canInviteTeamMember($pdo, 1); echo json_encode($res);\"", { encoding: 'utf8' }).trim();
    const parsedTeamCheck = JSON.parse(teamCheck);
    assert(parsedTeamCheck.allowed === true, 'Enterprise organization 1 is allowed to invite team members');
    assert(parsedTeamCheck.is_unlimited === true, 'Enterprise organization team capacity is flagged as is_unlimited: true');

    // Verify storage capacity limit in PHP
    const storageCheck = execSync("docker exec ai-chatbot-php-1 php -r \"require '/var/www/html/vendor/autoload.php'; $pdo=App\\Database\\Database::getConnection(); $res=App\\Services\\SubscriptionEntitlementService::canUploadStorage($pdo, 1, 10485760); echo json_encode($res);\"", { encoding: 'utf8' }).trim();
    const parsedStorageCheck = JSON.parse(storageCheck);
    assert(parsedStorageCheck.allowed === true, 'Enterprise organization 1 allows 10 MB file upload');
    assert(parsedStorageCheck.limit_mb === 1024, 'Enterprise storage limit_mb is 1024');
    assert(parsedStorageCheck.limit_formatted === '1 GB', 'Enterprise storage limit_formatted is 1 GB');

    // -------------------------------------------------------------
    // Section 6: Marketing Pages Consistency (index.html & pricing/index.html)
    // -------------------------------------------------------------
    console.log('\n--- Section 6: Marketing Pages Consistency Verification ---');
    const indexHtml = fs.readFileSync('D:/projects/ai-chatbot/public/index.html', 'utf8');
    const pricingHtml = fs.readFileSync('D:/projects/ai-chatbot/public/pricing/index.html', 'utf8');

    // Check index.html
    assert(indexHtml.includes('50 AI Agents'), 'index.html includes 50 AI Agents for Enterprise');
    assert(indexHtml.includes('Unlimited Team Members'), 'index.html includes Unlimited Team Members for Enterprise');
    assert(indexHtml.includes('1 GB Knowledge Storage'), 'index.html includes 1 GB Knowledge Storage for Enterprise');
    assert(indexHtml.includes('10 AI Agents'), 'index.html includes 10 AI Agents for Pro');
    assert(indexHtml.includes('15 Team Members'), 'index.html includes 15 Team Members for Pro');
    assert(indexHtml.includes('250 MB Knowledge Storage'), 'index.html includes 250 MB Knowledge Storage for Pro');
    assert(indexHtml.includes('2 AI Agents'), 'index.html includes 2 AI Agents for Starter');
    assert(indexHtml.includes('5,000 Messages / month'), 'index.html includes 5,000 Messages for Starter');

    // Check pricing/index.html cards & table
    assert(pricingHtml.includes('50 AI Agents'), 'pricing/index.html includes 50 AI Agents for Enterprise');
    assert(pricingHtml.includes('Unlimited Team Members'), 'pricing/index.html includes Unlimited Team Members for Enterprise');
    assert(pricingHtml.includes('1 GB Knowledge Storage'), 'pricing/index.html includes 1 GB Knowledge Storage for Enterprise');
    assert(pricingHtml.includes('10 AI Agents'), 'pricing/index.html includes 10 AI Agents for Pro');
    assert(pricingHtml.includes('15 Team Members'), 'pricing/index.html includes 15 Team Members for Pro');
    assert(pricingHtml.includes('250 MB Knowledge Storage'), 'pricing/index.html includes 250 MB Knowledge Storage for Pro');
    assert(pricingHtml.includes('>10</td>'), 'pricing/index.html table includes Pro 10 agents');
    assert(pricingHtml.includes('>50</td>'), 'pricing/index.html table includes Enterprise 50 agents');
    assert(pricingHtml.includes('>Unlimited</td>'), 'pricing/index.html table includes Enterprise Unlimited team members');
    assert(pricingHtml.includes('>1 GB</td>'), 'pricing/index.html table includes Enterprise 1 GB storage');

    console.log('\n========================================================================');
    console.log(`STEP 4A VERIFICATION COMPLETE: ${passedTests}/${totalTests} TESTS PASSED (100%)`);
    console.log('========================================================================\n');
}

runTests().catch(err => {
    console.error('Test Suite Failed:', err);
    process.exit(1);
});
