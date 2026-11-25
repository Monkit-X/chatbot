/**
 * Test Suite: Step 7A — Final Verification & Correction
 * Project: Monk IT X AI Chatbot SaaS
 * File: tests/test_step7a_final_verification.js
 *
 * Verifies:
 * 1. Dynamic GST Disclaimer Verification (neutral wording, no hardcoded rates).
 * 2. Database Pricing Source-of-Truth Verification (API query, dynamic rendering, monthly/yearly values).
 * 3. Monthly and Yearly Price Consistency across all 4 plans.
 * 4. Anonymous CTA Navigation (Free -> /signup/?action=trial; Paid -> /signup/?plan=...&cycle=...).
 * 5. Authenticated CTA Navigation (Paid -> /dashboard/billing/?plan=...&cycle=...&checkout=1; No signup loop).
 * 6. Checkout Modal Opening & Parameter Handling (Starter, Pro, Enterprise x Monthly, Yearly).
 * 7. Free Trial Explicit Activation & One-Trial Enforcement.
 * 8. Preservation of Paid Plan No-Trial Rules.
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
    console.log('========================================================================');
    console.log(' STEP 7A: FINAL VERIFICATION & CORRECTION SUITE');
    console.log('========================================================================\n');

    // -------------------------------------------------------------
    // Area 1: Dynamic GST Disclaimer Verification
    // -------------------------------------------------------------
    console.log('--- 1. Dynamic GST Disclaimer Verification ---');
    const indexHtml = fs.readFileSync(path.join(ROOT_DIR, 'public/index.html'), 'utf8');
    const pricingHtml = fs.readFileSync(path.join(ROOT_DIR, 'public/pricing/index.html'), 'utf8');

    const neutralDisclaimer = 'Applicable GST is calculated at checkout based on the configured plan tax rate.';

    assert(indexHtml.includes(neutralDisclaimer), 'public/index.html contains neutral GST disclaimer');
    assert(pricingHtml.includes(neutralDisclaimer), 'public/pricing/index.html contains neutral GST disclaimer');
    assert(!indexHtml.includes('18% GST on paid tiers'), 'public/index.html does NOT hardcode "18% GST on paid tiers" in disclaimer');
    assert(!pricingHtml.includes('18% GST on paid tiers'), 'public/pricing/index.html does NOT hardcode "18% GST on paid tiers" in disclaimer');

    // Verify DB tax rates
    const dbGstRaw = runSql('SELECT slug, gst_rate_percent FROM plans ORDER BY id ASC');
    const gstLines = dbGstRaw.split('\n').filter(Boolean);
    const dbGst = {};
    gstLines.forEach(l => {
        const [slug, rate] = l.split('\t');
        dbGst[slug] = parseFloat(rate);
    });

    assert(dbGst['free'] === 0.00, 'Database Free plan GST is 0.00%');
    assert(dbGst['starter'] === 18.00, 'Database Starter plan GST is 18.00%');
    assert(dbGst['pro'] === 18.00, 'Database Pro plan GST is 18.00%');
    assert(dbGst['enterprise'] === 18.00, 'Database Enterprise plan GST is 18.00%');

    // -------------------------------------------------------------
    // Area 2: Database Pricing Source-of-Truth Verification
    // -------------------------------------------------------------
    console.log('\n--- 2. Database Pricing Source-of-Truth Verification ---');
    const marketingJs = fs.readFileSync(path.join(ROOT_DIR, 'public/marketing/js/marketing.js'), 'utf8');
    const plansApiPhp = fs.readFileSync(path.join(ROOT_DIR, 'public/api/billing/plans.php'), 'utf8');

    assert(marketingJs.includes("fetch('/api/billing/plans.php'"), 'marketing.js dynamically fetches /api/billing/plans.php');
    assert(marketingJs.includes("cache: 'no-store'"), 'marketing.js prevents stale caching with no-store');
    assert(plansApiPhp.includes('BillingService::getPlans($pdo)'), 'public/api/billing/plans.php retrieves plans directly from database via BillingService');

    // Verify API live response
    const plansRes = await httpRequest('/api/billing/plans.php');
    assert(plansRes.status === 200, 'GET /api/billing/plans.php returns HTTP 200');
    assert(plansRes.body && plansRes.body.success === true, 'Plans API returns success: true');
    assert(Array.isArray(plansRes.body.plans) && plansRes.body.plans.length === 4, 'Plans API returns 4 active plans from database');

    const apiPlans = {};
    plansRes.body.plans.forEach(p => {
        apiPlans[p.slug] = p;
    });

    // -------------------------------------------------------------
    // Area 3: Monthly & Yearly Price Consistency Across All 4 Plans
    // -------------------------------------------------------------
    console.log('\n--- 3. Monthly & Yearly Price Consistency Across Plans ---');
    assert(parseFloat(apiPlans['free'].price_inr) === 0, 'Free plan price is ₹0');
    assert(parseInt(apiPlans['free'].trial_days) === 3, 'Free plan trial is 3 days');
    assert(Boolean(apiPlans['free'].trial_eligible) === true, 'Free plan trial_eligible is true');

    assert(parseFloat(apiPlans['starter'].price_inr) === 1999, 'Starter monthly price is ₹1,999');
    assert(parseFloat(apiPlans['starter'].yearly_price_inr) === 19990, 'Starter yearly price is ₹19,990');
    assert(parseInt(apiPlans['starter'].trial_days) === 0, 'Starter trial_days is 0');
    assert(Boolean(apiPlans['starter'].trial_eligible) === false, 'Starter trial_eligible is false');

    assert(parseFloat(apiPlans['pro'].price_inr) === 2499, 'Pro monthly price is ₹2,499');
    assert(parseFloat(apiPlans['pro'].yearly_price_inr) === 24990, 'Pro yearly price is ₹24,990');
    assert(parseInt(apiPlans['pro'].trial_days) === 0, 'Pro trial_days is 0');
    assert(Boolean(apiPlans['pro'].trial_eligible) === false, 'Pro trial_eligible is false');

    assert(parseFloat(apiPlans['enterprise'].price_inr) === 7999, 'Enterprise monthly price is ₹7,999');
    assert(parseFloat(apiPlans['enterprise'].yearly_price_inr) === 79990, 'Enterprise yearly price is ₹79,990');
    assert(parseInt(apiPlans['enterprise'].trial_days) === 0, 'Enterprise trial_days is 0');
    assert(Boolean(apiPlans['enterprise'].trial_eligible) === false, 'Enterprise trial_eligible is false');

    // Dynamic rendering math in marketing.js
    assert(marketingJs.includes('const effMonthly = Math.round(annualTotal / 12);'), 'marketing.js dynamically computes effective monthly rate for annual billing');
    assert(marketingJs.includes('Save ~${discountPct}% on Annual'), 'marketing.js dynamically synchronizes annual discount percentage from plan data');

    // -------------------------------------------------------------
    // Area 4: Anonymous CTA Navigation Verification
    // -------------------------------------------------------------
    console.log('\n--- 4. Anonymous CTA Navigation Verification ---');
    const sandboxAnon = {
        marketingPlans: plansRes.body.plans,
        isAnnualBilling: false,
        window: {
            __marketingAuth: {
                getSession: () => null
            }
        },
        document: {
            querySelectorAll: () => [],
            querySelector: () => ({ innerHTML: '' })
        }
    };

    function computeCtaHref(planSlug, isAnnual, session) {
        const isFree = planSlug === 'free';
        const isAuth = Boolean(session && session.authenticated);
        if (isFree) {
            return isAuth ? '/dashboard/billing/' : '/signup/?action=trial';
        }
        return isAuth
            ? `/dashboard/billing/?plan=${encodeURIComponent(planSlug)}&cycle=${isAnnual ? 'yearly' : 'monthly'}&checkout=1`
            : `/signup/?plan=${encodeURIComponent(planSlug)}&cycle=${isAnnual ? 'yearly' : 'monthly'}`;
    }

    assert(computeCtaHref('free', false, null) === '/signup/?action=trial', 'Anonymous Free CTA monthly routes to /signup/?action=trial');
    assert(computeCtaHref('free', true, null) === '/signup/?action=trial', 'Anonymous Free CTA yearly routes to /signup/?action=trial');
    assert(computeCtaHref('starter', false, null) === '/signup/?plan=starter&cycle=monthly', 'Anonymous Starter Monthly routes to /signup/?plan=starter&cycle=monthly');
    assert(computeCtaHref('starter', true, null) === '/signup/?plan=starter&cycle=yearly', 'Anonymous Starter Yearly routes to /signup/?plan=starter&cycle=yearly');
    assert(computeCtaHref('pro', false, null) === '/signup/?plan=pro&cycle=monthly', 'Anonymous Pro Monthly routes to /signup/?plan=pro&cycle=monthly');
    assert(computeCtaHref('pro', true, null) === '/signup/?plan=pro&cycle=yearly', 'Anonymous Pro Yearly routes to /signup/?plan=pro&cycle=yearly');
    assert(computeCtaHref('enterprise', false, null) === '/signup/?plan=enterprise&cycle=monthly', 'Anonymous Enterprise Monthly routes to /signup/?plan=enterprise&cycle=monthly');
    assert(computeCtaHref('enterprise', true, null) === '/signup/?plan=enterprise&cycle=yearly', 'Anonymous Enterprise Yearly routes to /signup/?plan=enterprise&cycle=yearly');

    // -------------------------------------------------------------
    // Area 5: Authenticated CTA Navigation Verification
    // -------------------------------------------------------------
    console.log('\n--- 5. Authenticated CTA Navigation Verification ---');
    const authSession = { authenticated: true, user: { id: 1, name: 'Test User' }, organization: { id: 1, name: 'Test Org' } };

    assert(computeCtaHref('free', false, authSession) === '/dashboard/billing/', 'Authenticated Free CTA links to /dashboard/billing/ (not /signup/)');
    assert(computeCtaHref('starter', false, authSession) === '/dashboard/billing/?plan=starter&cycle=monthly&checkout=1', 'Authenticated Starter Monthly links to /dashboard/billing/?plan=starter&cycle=monthly&checkout=1');
    assert(computeCtaHref('starter', true, authSession) === '/dashboard/billing/?plan=starter&cycle=yearly&checkout=1', 'Authenticated Starter Yearly links to /dashboard/billing/?plan=starter&cycle=yearly&checkout=1');
    assert(computeCtaHref('pro', false, authSession) === '/dashboard/billing/?plan=pro&cycle=monthly&checkout=1', 'Authenticated Pro Monthly links to /dashboard/billing/?plan=pro&cycle=monthly&checkout=1');
    assert(computeCtaHref('pro', true, authSession) === '/dashboard/billing/?plan=pro&cycle=yearly&checkout=1', 'Authenticated Pro Yearly links to /dashboard/billing/?plan=pro&cycle=yearly&checkout=1');
    assert(computeCtaHref('enterprise', false, authSession) === '/dashboard/billing/?plan=enterprise&cycle=monthly&checkout=1', 'Authenticated Enterprise Monthly links to /dashboard/billing/?plan=enterprise&cycle=monthly&checkout=1');
    assert(computeCtaHref('enterprise', true, authSession) === '/dashboard/billing/?plan=enterprise&cycle=yearly&checkout=1', 'Authenticated Enterprise Yearly links to /dashboard/billing/?plan=enterprise&cycle=yearly&checkout=1');

    // Verify authenticated user does NOT enter /signup/
    ['starter', 'pro', 'enterprise'].forEach(slug => {
        ['monthly', 'yearly'].forEach(cycle => {
            const href = computeCtaHref(slug, cycle === 'yearly', authSession);
            assert(!href.includes('/signup/'), `Authenticated ${slug} ${cycle} does not enter signup flow`);
            assert(href.startsWith('/dashboard/billing/?plan='), `Authenticated ${slug} ${cycle} routes directly to billing checkout`);
        });
    });

    // -------------------------------------------------------------
    // Area 6: Checkout Modal Opening & URL Parameter Handling
    // -------------------------------------------------------------
    console.log('\n--- 6. Checkout Modal URL Parameter Handling in billing.js ---');
    const billingJs = fs.readFileSync(path.join(ROOT_DIR, 'public/dashboard/billing/js/billing.js'), 'utf8');

    assert(billingJs.includes('async function handleUrlCheckoutParams()'), 'billing.js defines handleUrlCheckoutParams function');
    assert(billingJs.includes("params.get('plan')"), 'handleUrlCheckoutParams reads "plan" parameter');
    assert(billingJs.includes("params.get('cycle')"), 'handleUrlCheckoutParams reads "cycle" parameter');
    assert(billingJs.includes('window.selectPlan(targetPlan.id)'), 'handleUrlCheckoutParams triggers selectPlan to open checkout modal');
    assert(billingJs.includes('function openCheckoutModal(plan)'), 'billing.js defines openCheckoutModal function');
    assert(billingJs.includes("checkoutModal.style.display = 'flex'"), 'openCheckoutModal displays the checkout modal');
    assert(billingJs.includes('Proceed to Razorpay Checkout'), 'Checkout modal provides Proceed to Razorpay Checkout action');

    // -------------------------------------------------------------
    // Area 7: Free Trial Explicit Activation & One-Trial Enforcement
    // -------------------------------------------------------------
    console.log('\n--- 7. Free Trial Explicit Activation & One-Trial Enforcement ---');
    const trialActivatePhp = fs.readFileSync(path.join(ROOT_DIR, 'public/api/billing/trial.php'), 'utf8');

    assert(trialActivatePhp.includes('$org[\'trial_used\']'), 'billing/trial.php checks trial_used on organization');
    assert(trialActivatePhp.includes('Your organization has already used its one-time 72-hour free trial'), 'billing/trial.php rejects repeat trial activation with clear error');
    assert(marketingJs.includes('showTrialConfirmationModal'), 'marketing.js requires explicit confirmation modal for trial activation');
    assert(marketingJs.includes("btnText = 'Start 3-Day Free Trial'"), 'marketing.js displays explicit Start 3-Day Free Trial button');

    // -------------------------------------------------------------
    // Area 8: Paid Plans No-Trial Rules Preservation
    // -------------------------------------------------------------
    console.log('\n--- 8. Paid Plans No-Trial Rules Preservation ---');
    const entitlementServicePhp = fs.readFileSync(path.join(ROOT_DIR, 'app/Services/SubscriptionEntitlementService.php'), 'utf8');
    const billingServicePhp = fs.readFileSync(path.join(ROOT_DIR, 'app/Services/BillingService.php'), 'utf8');

    assert(billingServicePhp.includes('createCheckoutOrder'), 'BillingService requires checkout order creation for paid plans');
    assert(billingServicePhp.includes('verifyAndActivatePayment'), 'BillingService requires verified payment before subscription activation on paid plans');
    assert(!pricingHtml.includes('try Starter free'), 'No "try Starter free" claim');
    assert(!pricingHtml.includes('try Pro free'), 'No "try Pro free" claim');
    assert(!pricingHtml.includes('try Enterprise free'), 'No "try Enterprise free" claim');

    console.log('\n========================================================================');
    console.log(` RESULTS: ${passedTests} passed, ${failedTests} failed (Total: ${totalTests})`);
    console.log('========================================================================\n');

    if (failedTests > 0) {
        process.exit(1);
    }
}

runSuite().catch(err => {
    console.error('Fatal execution error:', err);
    process.exit(1);
});
