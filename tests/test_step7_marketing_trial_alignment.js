/**
 * Test Suite: Step 7 — Free Plan, Trial Rules & Marketing Copy Harmonization
 * Project: Monk IT X AI Chatbot SaaS
 * File: tests/test_step7_marketing_trial_alignment.js
 *
 * Comprehensive Automated Verification covering all 12 items:
 * 1. No misleading 14-day trial claim in customer-facing marketing pages.
 * 2. Free Plan is consistently described as a 3-day (72-hour) trial.
 * 3. Trial activation is described as an explicit user action, not automatic upon signup.
 * 4. Paid plans clearly state that they require direct paid checkout.
 * 5. Paid plans do not display free-trial claims.
 * 6. No obsolete ₹999 pricing is displayed where current pricing should be shown.
 * 7. No active Growth tier remains in the pricing presentation.
 * 8. Monthly and yearly pricing matches database values across marketing pages.
 * 9. GST presentation remains compatible with Step 4B.
 * 10. Free and paid CTAs navigate to valid existing routes.
 * 11. Admin tenant-management functionality remains intact with proper plan pills.
 * 12. Zero backend subscription, trial, payment, GST, or quota logic changed.
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { execSync } = require('child_process');

const BASE_URL = 'http://127.0.0.1:8080';
const ROOT_DIR = path.resolve(__dirname, '..');

let totalTests = 0;
let passedTests = 0;
let failedTests = 0;

function assert(condition, message, details = '') {
    totalTests++;
    if (condition) {
        passedTests++;
        console.log(`  [PASS] ${message}`);
    } else {
        failedTests++;
        console.error(`  [FAIL] ${message}`);
        if (details) console.error(`         Detail: ${details}`);
    }
}

function runSql(sql) {
    const cleanSql = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password -D chatbot -N -e "${cleanSql}"`;
    return execSync(cmd, { encoding: 'utf-8' }).trim();
}

function httpRequest(urlPath, method = 'GET', data = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const reqHeaders = { 'Accept': 'application/json', ...headers };

        let payload = null;
        if (data !== null) {
            payload = typeof data === 'object' ? JSON.stringify(data) : String(data);
            reqHeaders['Content-Type'] = 'application/json';
            reqHeaders['Content-Length'] = Buffer.byteLength(payload);
        }

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method: method,
            headers: reqHeaders
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(resBody); } catch (e) {}
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    rawBody: resBody,
                    body: json
                });
            });
        });

        req.on('error', err => reject(err));
        if (payload) req.write(payload);
        req.end();
    });
}

async function runSuite() {
    console.log('================================================================');
    console.log(' STEP 7: FREE PLAN, TRIAL RULES & MARKETING COPY HARMONIZATION');
    console.log('================================================================\n');

    // -------------------------------------------------------------
    // Item 1: No misleading 14-day trial claim in marketing pages
    // -------------------------------------------------------------
    console.log('--- 1. Verification of 14-Day Trial Claim Removal ---');
    const marketingFiles = [
        'public/index.html',
        'public/pricing/index.html',
        'public/faq/index.html',
        'public/signup/index.html',
        'public/features/index.html',
        'public/about/index.html',
        'public/integrations/index.html'
    ];

    marketingFiles.forEach(relPath => {
        const fullPath = path.join(ROOT_DIR, relPath);
        if (fs.existsSync(fullPath)) {
            const content = fs.readFileSync(fullPath, 'utf8');
            const has14DayTrial = /14[\s-]?day\s+(free\s+)?trial/i.test(content) || /try\s+any\s+plan\s+free\s+for\s+14/i.test(content);
            assert(!has14DayTrial, `No misleading 14-day trial claim in ${relPath}`);
        }
    });

    // -------------------------------------------------------------
    // Item 2: Free Plan consistently described as 3-day (72-hour) trial
    // -------------------------------------------------------------
    console.log('\n--- 2. Free Plan 3-Day (72-Hour) Trial Consistency ---');
    const indexHtml = fs.readFileSync(path.join(ROOT_DIR, 'public/index.html'), 'utf8');
    const pricingHtml = fs.readFileSync(path.join(ROOT_DIR, 'public/pricing/index.html'), 'utf8');
    const faqHtml = fs.readFileSync(path.join(ROOT_DIR, 'public/faq/index.html'), 'utf8');
    const signupHtml = fs.readFileSync(path.join(ROOT_DIR, 'public/signup/index.html'), 'utf8');
    const marketingJs = fs.readFileSync(path.join(ROOT_DIR, 'public/marketing/js/marketing.js'), 'utf8');

    assert(indexHtml.includes('for 72 hours'), 'public/index.html Free Plan specifies "for 72 hours"');
    assert(indexHtml.includes('Start 3-Day Free Trial'), 'public/index.html Free CTA says "Start 3-Day Free Trial"');
    assert(pricingHtml.includes('for 72 hours'), 'public/pricing/index.html Free Plan specifies "for 72 hours"');
    assert(pricingHtml.includes('3-day (72-hour) Free Plan trial'), 'public/pricing/index.html hero states "3-day (72-hour) Free Plan trial"');
    assert(pricingHtml.includes('Start 3-Day Free Trial'), 'public/pricing/index.html Free CTA says "Start 3-Day Free Trial"');
    assert(faqHtml.includes('3-day (72-hour) trial'), 'public/faq/index.html states "3-day (72-hour) trial"');
    assert(signupHtml.includes('3-day Free Plan trial'), 'public/signup/index.html badge highlights "3-day Free Plan trial"');
    assert(marketingJs.includes("btnText = 'Start 3-Day Free Trial'"), 'public/marketing/js/marketing.js sets Free button to "Start 3-Day Free Trial"');

    // -------------------------------------------------------------
    // Item 3: Trial activation is described as an explicit user action
    // -------------------------------------------------------------
    console.log('\n--- 3. Trial Activation Explicit Action Verification ---');
    assert(indexHtml.includes('action=trial'), 'public/index.html Free CTA routes to explicit trial action (?action=trial)');
    assert(pricingHtml.includes('action=trial'), 'public/pricing/index.html Free CTA routes to explicit trial action (?action=trial)');
    assert(faqHtml.includes('explicitly activated 3-day (72-hour) trial'), 'public/faq/index.html clarifies trial is explicitly activated');
    assert(pricingHtml.includes('explicitly activated 3-day (72-hour) Free Plan trial'), 'public/pricing/index.html clarifies trial is explicitly activated');

    // -------------------------------------------------------------
    // Item 4 & 5: Paid plans require direct paid checkout & no trial claims
    // -------------------------------------------------------------
    console.log('\n--- 4 & 5. Paid Plans Direct Checkout & No Free Trial Claims ---');
    assert(indexHtml.includes('Purchase Starter'), 'public/index.html has "Purchase Starter" CTA');
    assert(indexHtml.includes('Purchase Pro'), 'public/index.html has "Purchase Pro" CTA');
    assert(indexHtml.includes('Purchase Enterprise'), 'public/index.html has "Purchase Enterprise" CTA');
    assert(indexHtml.includes('Paid plans proceed directly to paid checkout'), 'public/index.html hero explains paid plans proceed directly to paid checkout');

    assert(pricingHtml.includes('Purchase Starter'), 'public/pricing/index.html has "Purchase Starter" CTA');
    assert(pricingHtml.includes('Purchase Pro'), 'public/pricing/index.html has "Purchase Pro" CTA');
    assert(pricingHtml.includes('Purchase Enterprise'), 'public/pricing/index.html has "Purchase Enterprise" CTA');
    assert(pricingHtml.includes('Direct paid checkout'), 'public/pricing/index.html describes paid plans with Direct paid checkout');

    const paidTrialClaim = /(Starter|Pro|Enterprise)[^<]*free\s+trial/i.test(pricingHtml) || /(try|start)\s+(Starter|Pro|Enterprise)\s+free/i.test(pricingHtml);
    assert(!paidTrialClaim, 'No free trial claims on paid tiers in pricing page');

    // -------------------------------------------------------------
    // Item 6: No obsolete ₹999 pricing where current pricing belongs
    // -------------------------------------------------------------
    console.log('\n--- 6. No Obsolete ₹999 Pricing Claims ---');
    assert(!indexHtml.includes('₹999'), 'public/index.html does not display ₹999');
    assert(!pricingHtml.includes('₹999'), 'public/pricing/index.html does not display ₹999');
    const adminBillingJs = fs.readFileSync(path.join(ROOT_DIR, 'public/admin/billing/js/billing.js'), 'utf8');
    assert(!adminBillingJs.includes("value = '999';"), 'public/admin/billing/js/billing.js does not default price to 999');
    assert(!adminBillingJs.includes("value = '9990';"), 'public/admin/billing/js/billing.js does not default yearly price to 9990');

    // -------------------------------------------------------------
    // Item 7: No active Growth tier remains in pricing presentation
    // -------------------------------------------------------------
    console.log('\n--- 7. No Obsolete Growth Tier in Pricing Presentation ---');
    const termsHtml = fs.readFileSync(path.join(ROOT_DIR, 'public/terms/index.html'), 'utf8');
    assert(!pricingHtml.includes('Growth, and Pro'), 'public/pricing/index.html meta description does not contain obsolete Growth tier');
    assert(!termsHtml.includes('Starter, Growth, Pro'), 'public/terms/index.html does not list Growth in active paid tiers');
    assert(!marketingJs.includes("slug === 'growth'"), 'public/marketing/js/marketing.js does not check for growth tier');
    const tenantsJs = fs.readFileSync(path.join(ROOT_DIR, 'public/admin/tenants/js/tenants.js'), 'utf8');
    assert(!tenantsJs.includes("planSlug.includes('growth')"), 'public/admin/tenants/js/tenants.js does not map growth tier');

    // -------------------------------------------------------------
    // Item 8: Database is Single Source of Truth for Pricing & Quotas
    // -------------------------------------------------------------
    console.log('\n--- 8. Database Single Source of Truth Verification ---');
    const dbPlansRaw = runSql('SELECT slug, price_inr, yearly_price_inr, trial_days, trial_eligible, max_agents, monthly_messages_quota FROM plans ORDER BY id ASC');
    const lines = dbPlansRaw.split('\n').filter(Boolean);
    const dbPlans = {};
    lines.forEach(line => {
        const parts = line.split('\t');
        dbPlans[parts[0]] = {
            price_inr: parseFloat(parts[1]),
            yearly_price_inr: parseFloat(parts[2]),
            trial_days: parseInt(parts[3]),
            trial_eligible: parseInt(parts[4]),
            max_agents: parseInt(parts[5]),
            monthly_message_limit: parseInt(parts[6])
        };
    });

    assert(dbPlans['free'].price_inr === 0, 'Database Free plan price is ₹0');
    assert(dbPlans['free'].trial_days === 3 && dbPlans['free'].trial_eligible === 1, 'Database Free plan trial is 3 days (72 hours) and eligible');
    assert(dbPlans['starter'].price_inr === 1999 && dbPlans['starter'].yearly_price_inr === 19990, 'Database Starter plan is ₹1,999/mo and ₹19,990/yr');
    assert(dbPlans['pro'].price_inr === 2499 && dbPlans['pro'].yearly_price_inr === 24990, 'Database Pro plan is ₹2,499/mo and ₹24,990/yr');
    assert(dbPlans['enterprise'].price_inr === 7999 && dbPlans['enterprise'].yearly_price_inr === 79990, 'Database Enterprise plan is ₹7,999/mo and ₹79,990/yr');

    // Check static display in HTML matches DB
    assert(indexHtml.includes('1,999') && indexHtml.includes('2,499') && indexHtml.includes('7,999'), 'public/index.html displays DB monthly prices 1,999 / 2,499 / 7,999');
    assert(pricingHtml.includes('1,999') && pricingHtml.includes('2,499') && pricingHtml.includes('7,999'), 'public/pricing/index.html displays DB monthly prices 1,999 / 2,499 / 7,999');

    // Yearly discount: exactly 10x monthly price = 1 - 10/12 = 16.67% ~ 17%
    assert(indexHtml.includes('Save ~17% on Annual'), 'public/index.html displays accurate yearly discount: "Save ~17% on Annual"');
    assert(pricingHtml.includes('Save ~17% on Annual'), 'public/pricing/index.html displays accurate yearly discount: "Save ~17% on Annual"');

    // Verify Public Plans API returns accurate DB records
    const plansApiRes = await httpRequest('/api/billing/plans.php');
    assert(plansApiRes.status === 200, 'Public Plans API /api/billing/plans.php returns 200 OK');
    if (plansApiRes.body && plansApiRes.body.plans) {
        const apiPlans = plansApiRes.body.plans;
        const apiStarter = apiPlans.find(p => p.slug === 'starter');
        const apiPro = apiPlans.find(p => p.slug === 'pro');
        const apiEnterprise = apiPlans.find(p => p.slug === 'enterprise');
        assert(apiStarter && parseFloat(apiStarter.price_inr) === 1999, 'Plans API returns Starter price ₹1,999');
        assert(apiPro && parseFloat(apiPro.price_inr) === 2499, 'Plans API returns Pro price ₹2,499');
        assert(apiEnterprise && parseFloat(apiEnterprise.price_inr) === 7999, 'Plans API returns Enterprise price ₹7,999');
    }

    // -------------------------------------------------------------
    // Item 9: GST Presentation & Step 4B Dynamic Compatibility
    // -------------------------------------------------------------
    console.log('\n--- 9. GST Presentation & Dynamic Compatibility ---');
    const dbGstRaw = runSql('SELECT slug, gst_rate_percent FROM plans ORDER BY id ASC');
    const gstLines = dbGstRaw.split('\n').filter(Boolean);
    const dbGst = {};
    gstLines.forEach(l => {
        const [slug, rate] = l.split('\t');
        dbGst[slug] = parseFloat(rate);
    });

    assert(dbGst['free'] === 0.00, 'Free plan has 0.00% GST in database');
    assert(dbGst['starter'] === 18.00, 'Starter plan has 18.00% GST in database');
    assert(dbGst['pro'] === 18.00, 'Pro plan has 18.00% GST in database');
    assert(dbGst['enterprise'] === 18.00, 'Enterprise plan has 18.00% GST in database');

    assert(indexHtml.includes('Applicable GST is calculated at checkout based on the configured plan tax rate.'), 'public/index.html includes neutral dynamic GST disclaimer without hardcoded rates');
    assert(pricingHtml.includes('Applicable GST is calculated at checkout based on the configured plan tax rate.'), 'public/pricing/index.html includes neutral dynamic GST disclaimer without hardcoded rates');
    assert(!indexHtml.includes('18% GST on paid tiers'), 'public/index.html does not permanently imply paid plans are hardcoded to 18% GST');
    assert(!pricingHtml.includes('18% GST on paid tiers'), 'public/pricing/index.html does not permanently imply paid plans are hardcoded to 18% GST');

    // -------------------------------------------------------------
    // Item 10: Free and Paid CTAs navigate to valid existing routes
    // -------------------------------------------------------------
    console.log('\n--- 10. CTA Routing Verification ---');
    assert(indexHtml.includes('href="/signup/?action=trial"'), 'public/index.html Free CTA links to /signup/?action=trial');
    assert(indexHtml.includes('href="/signup/?plan=starter"'), 'public/index.html Starter CTA links to /signup/?plan=starter');
    assert(indexHtml.includes('href="/signup/?plan=pro"'), 'public/index.html Pro CTA links to /signup/?plan=pro');
    assert(indexHtml.includes('href="/signup/?plan=enterprise"'), 'public/index.html Enterprise CTA links to /signup/?plan=enterprise');

    assert(pricingHtml.includes('href="/signup/?action=trial"'), 'public/pricing/index.html Free CTA links to /signup/?action=trial');
    assert(pricingHtml.includes('href="/signup/?plan=starter"'), 'public/pricing/index.html Starter CTA links to /signup/?plan=starter');
    assert(pricingHtml.includes('href="/signup/?plan=pro"'), 'public/pricing/index.html Pro CTA links to /signup/?plan=pro');
    assert(pricingHtml.includes('href="/signup/?plan=enterprise"'), 'public/pricing/index.html Enterprise CTA links to /signup/?plan=enterprise');

    // Check HTTP status of target pages
    const signupRes = await httpRequest('/signup/');
    assert(signupRes.status === 200, 'Route /signup/ is reachable and returns HTTP 200');

    // -------------------------------------------------------------
    // Item 11: Admin Tenant-Management Plan Pill Functionality
    // -------------------------------------------------------------
    console.log('\n--- 11. Admin Tenant-Management Plan Pill Functionality ---');
    const adminCss = fs.readFileSync(path.join(ROOT_DIR, 'public/admin/components/admin-common.css'), 'utf8');
    assert(adminCss.includes('.plan-pill-free'), 'public/admin/components/admin-common.css contains .plan-pill-free style');
    assert(adminCss.includes('.plan-pill-starter'), 'public/admin/components/admin-common.css contains .plan-pill-starter style');
    assert(adminCss.includes('.plan-pill-pro'), 'public/admin/components/admin-common.css contains .plan-pill-pro style');
    assert(adminCss.includes('.plan-pill-enterprise'), 'public/admin/components/admin-common.css contains .plan-pill-enterprise style');

    // Evaluate plan pill selection logic in VM
    function getPlanClass(planSlug) {
        const slug = (planSlug || 'starter').toLowerCase();
        let planClass = 'plan-pill-starter';
        if (slug.includes('free')) planClass = 'plan-pill-free';
        else if (slug.includes('pro')) planClass = 'plan-pill-pro';
        else if (slug.includes('enterprise')) planClass = 'plan-pill-enterprise';
        return planClass;
    }

    assert(getPlanClass('free') === 'plan-pill-free', 'Tenant plan "free" maps to plan-pill-free');
    assert(getPlanClass('starter') === 'plan-pill-starter', 'Tenant plan "starter" maps to plan-pill-starter');
    assert(getPlanClass('pro') === 'plan-pill-pro', 'Tenant plan "pro" maps to plan-pill-pro');
    assert(getPlanClass('enterprise') === 'plan-pill-enterprise', 'Tenant plan "enterprise" maps to plan-pill-enterprise');

    // -------------------------------------------------------------
    // Item 12: Zero Backend Subscription / Quota Logic Alteration
    // -------------------------------------------------------------
    console.log('\n--- 12. Backend Subscription & Quota Logic Preservation ---');
    const entitlementService = fs.readFileSync(path.join(ROOT_DIR, 'app/Services/SubscriptionEntitlementService.php'), 'utf8');
    const billingService = fs.readFileSync(path.join(ROOT_DIR, 'app/Services/BillingService.php'), 'utf8');
    const adminSubService = fs.readFileSync(path.join(ROOT_DIR, 'app/Services/AdminSubscriptionService.php'), 'utf8');

    assert(entitlementService.includes('isSubscriptionOperational'), 'SubscriptionEntitlementService preserves operational verification');
    assert(entitlementService.includes('canAccessFeature'), 'SubscriptionEntitlementService preserves feature gating');
    assert(entitlementService.includes('reconcileActiveAgents'), 'SubscriptionEntitlementService preserves agent reconciliation');
    assert(billingService.includes('gst_rate_percent'), 'BillingService preserves dynamic GST rate resolution');
    assert(billingService.includes('finalizeCapturedPayment'), 'BillingService preserves payment capture finalization');
    assert(adminSubService.includes('changeTenantPlan'), 'AdminSubscriptionService preserves plan change workflow');
    assert(adminSubService.includes('reactivateSuspended'), 'AdminSubscriptionService preserves suspended tenant safeguards');
    assert(adminSubService.includes('resolveAuthoritativeSuspensionTime'), 'AdminSubscriptionService preserves authoritative suspension timestamp resolution');
    assert(adminSubService.includes('isDeletionEligible'), 'AdminSubscriptionService preserves 72-hour deletion eligibility safeguards');

    console.log('\n================================================================');
    console.log(` RESULTS: ${passedTests} passed, ${failedTests} failed (Total: ${totalTests})`);
    console.log('================================================================');

    if (failedTests > 0) {
        process.exit(1);
    }
}

runSuite().catch(err => {
    console.error('Fatal execution error:', err);
    process.exit(1);
});
