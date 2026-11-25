/**
 * Marketing Website Plan Button State & Entitlements Verification Suite
 *
 * Tests both live HTTP billing APIs (/api/billing/plans.php, /api/billing/entitlements.php,
 * /api/billing/trial.php, /api/billing/create-order.php) and client-side marketing.js
 * state resolution & DOM rendering across every subscription & trial lifecycle scenario:
 *  1. Logged-out visitor -> Start 3-Day Free Trial + Purchase <Plan>
 *  2. Logged-in user with no_plan -> Start 3-Day Free Trial + Purchase <Plan>
 *  3. Logged-in user with active 3-Day Free Trial -> Current Plan (disabled) on free, Upgrade on paid, API rejects duplicate trial (409)
 *  4. Logged-in user with expired 3-Day Free Trial (and logout -> re-login persistence) -> Already Used (disabled) on free, API rejects (409 TRIAL_ALREADY_USED)
 *  5. Logged-in user with active paid plan (Starter Monthly, with and without prior trial) -> Current Plan (disabled) on Starter, Upgrade on Pro/Enterprise, Already Used / Paid Plan Active on free, API rejects duplicate purchase (409)
 *  6. Logged-in user with active yearly paid plan viewed in Monthly tab -> Current Plan (disabled) on owned plan
 *  7. Logged-in user with expired paid plan -> Renew <Plan> on expired plan, Already Used on free
 *  8. Client-side loading guard (no Purchase flash), entitlements API error fail-safe, and immediate logout reset
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';
let total = 0;
let passed = 0;

function assert(cond, msg) {
    total++;
    if (cond) {
        passed++;
        console.log(`  [PASS] ${msg}`);
    } else {
        console.error(`  [FAIL] ${msg}`);
        throw new Error(`Assertion failed: ${msg}`);
    }
}

function requestRaw(method, pathUrl, body = null, headers = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, BASE_URL);
        const reqHeaders = { ...headers };
        let bodyStr = null;
        if (body !== null && body !== undefined) {
            bodyStr = typeof body === 'string' ? body : JSON.stringify(body);
            if (!reqHeaders['Content-Type']) {
                reqHeaders['Content-Type'] = 'application/json';
            }
            reqHeaders['Content-Length'] = Buffer.byteLength(bodyStr);
        }

        const req = http.request(url, { method, headers: reqHeaders }, (res) => {
            let data = '';
            res.on('data', (chunk) => { data += chunk; });
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(data);
                } catch (_) {
                    json = data;
                }
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies: res.headers['set-cookie'] || [],
                    body: json,
                    rawText: data
                });
            });
        });

        req.on('error', reject);
        if (bodyStr) req.write(bodyStr);
        req.end();
    });
}

function extractSessionCookie(cookies) {
    if (!Array.isArray(cookies)) return '';
    for (const c of cookies) {
        const kv = c.split(';')[0].trim();
        const name = kv.split('=')[0].trim();
        if (['monkitx_saas_session', 'saas_session', 'PHPSESSID'].includes(name)) {
            return kv;
        }
    }
    return '';
}

function queryDb(sql) {
    const oneLine = sql.replace(/\r?\n/g, ' ').replace(/\s+/g, ' ').trim();
    const escaped = oneLine.replace(/"/g, '\\"');
    const cmd = `docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${escaped}"`;
    return execSync(cmd).toString().trim();
}

async function createVerifiedCustomer(email, name, orgName, password = 'Password123!', cleanupTracker = null) {
    const signupRes = await requestRaw('POST', '/api/auth/signup.php', {
        name,
        email,
        password,
        organization_name: orgName
    });
    if (cleanupTracker && signupRes.body) {
        if (signupRes.body.organization && signupRes.body.organization.id) {
            cleanupTracker.orgIds.push(signupRes.body.organization.id);
        }
        if (signupRes.body.user && signupRes.body.user.id) {
            cleanupTracker.userIds.push(signupRes.body.user.id);
        }
    }
    assert((signupRes.status === 200 || signupRes.status === 201) && signupRes.body && signupRes.body.success, `Signup succeeded for ${email}`);

    let otpCode = signupRes.body ? signupRes.body.mock_otp : null;
    if (!otpCode) {
        otpCode = queryDb(`SELECT otp_code FROM email_verifications WHERE email = '${email}' ORDER BY id DESC LIMIT 1`);
    }
    const verifyRes = await requestRaw('POST', '/api/auth/verify-otp.php', {
        email,
        otp_code: otpCode,
        type: 'signup_otp'
    });
    assert(verifyRes.status === 200 && verifyRes.body && verifyRes.body.success, `OTP verified for ${email}`);

    const cookie = extractSessionCookie(verifyRes.cookies);
    assert(Boolean(cookie), `Session cookie issued for ${email}`);

    const sessionRes = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: cookie });
    return {
        cookie,
        password,
        email,
        userId: sessionRes.body.user.id,
        organizationId: sessionRes.body.organization.id,
        csrfToken: sessionRes.body.csrf_token
    };
}

function findPlan(plansPayload, slug) {
    return (plansPayload.plans || []).find((p) => p.slug === slug);
}

/**
 * Load public/marketing/js/marketing.js in a minimal browser-like VM sandbox
 * to test DOM loading guard, CTA rendering, fail-safe error behavior, and logout refresh.
 */
function createMarketingDomSandbox() {
    const marketingJsPath = path.join(__dirname, '..', 'public', 'marketing', 'js', 'marketing.js');
    const code = fs.readFileSync(marketingJsPath, 'utf8');

    const initialBtns = ['free', 'starter', 'pro', 'enterprise'].map((slug) => {
        const attrs = {};
        const classes = new Set(['btn', 'choose-plan-btn']);
        const btn = {
            dataset: { plan: slug },
            textContent: slug === 'free' ? 'Start 3-Day Free Trial' : `Purchase ${slug}`,
            href: slug === 'free' ? '/signup/?action=trial' : `/signup/?plan=${slug}`,
            disabled: false,
            classList: {
                add: (c) => classes.add(c),
                remove: (c) => classes.delete(c),
                contains: (c) => classes.has(c)
            },
            getAttribute: (k) => (k in attrs ? attrs[k] : null),
            removeAttribute: (k) => { delete attrs[k]; }
        };
        btn.setAttribute = (k, v) => {
            attrs[k] = String(v);
            if (k.startsWith('data-')) {
                const camel = k.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
                btn.dataset[camel] = String(v);
            }
        };
        return btn;
    });

    const pricingGrid = { innerHTML: '' };
    const docListeners = {};
    const sandbox = {
        console,
        URL,
        URLSearchParams,
        encodeURIComponent,
        fetch: async () => ({ ok: true, json: async () => ({ success: false }) }),
        window: {
            location: { pathname: '/', search: '', origin: 'http://localhost:8080', href: 'http://localhost:8080/' },
            addEventListener: () => {},
            scrollY: 0,
            innerWidth: 1280,
            __marketingAuth: {
                isAuthResolved: () => false,
                getSession: () => null,
                getEntitlements: () => null,
                hasEntitlementsError: () => false,
                waitUntilReady: () => new Promise(() => {})
            }
        },
        document: {
            addEventListener: (ev, fn) => {
                docListeners[ev] = docListeners[ev] || [];
                docListeners[ev].push(fn);
            },
            getElementById: () => null,
            querySelector: (sel) => (sel === '.pricing-grid' ? pricingGrid : null),
            querySelectorAll: (sel) => (sel === '.choose-plan-btn' ? initialBtns : []),
            body: { classList: { add: () => {}, remove: () => {} } }
        }
    };
    sandbox.window.document = sandbox.document;
    vm.createContext(sandbox);
    vm.runInContext(code, sandbox);

    return { sandbox, pricingGrid, initialBtns, docListeners };
}

async function runTests() {
    console.log('========================================================================');
    console.log('MARKETING PLAN BUTTONS & SUBSCRIPTION/TRIAL ENFORCEMENT VERIFICATION');
    console.log('========================================================================\n');

    const ts = Date.now();
    const createdOrgIds = [];
    const createdUserIds = [];
    const createdEmails = [];

    try {
        // ---------------------------------------------------------------------
        // PART A: Live Backend API State Verification
        // ---------------------------------------------------------------------
        console.log('--- PART A: Live API Plan & Entitlements State Matrix ---');

        // 1. Logged-out visitor
        const anonPlansRes = await requestRaw('GET', '/api/billing/plans.php');
        assert(anonPlansRes.status === 200 && anonPlansRes.body.success, 'Anonymous GET /api/billing/plans.php returns 200 OK');
        assert(anonPlansRes.body.authenticated === false, 'Anonymous plans.php marks authenticated=false');
        assert(anonPlansRes.body.user_id === null, 'Anonymous plans.php has user_id=null');

        const anonFree = findPlan(anonPlansRes.body, 'free');
        const anonStarter = findPlan(anonPlansRes.body, 'starter');
        assert(anonFree && anonFree.cta.monthly.state === 'start_trial', 'Anonymous Free plan CTA state is start_trial');
        assert(anonFree.cta.monthly.label === 'Start 3-Day Free Trial' && !anonFree.cta.monthly.disabled, 'Anonymous Free plan label is Start 3-Day Free Trial (enabled)');
        assert(anonStarter && anonStarter.cta.monthly.state === 'purchase' && anonStarter.cta.monthly.label === 'Purchase Starter', 'Anonymous Starter CTA is Purchase Starter');

        // Create isolated test user A (Trial lifecycle: no_plan -> trialing -> expired -> logout/login -> active paid -> expired paid)
        const cleanupTracker = { orgIds: createdOrgIds, userIds: createdUserIds };
        const emailA = `mkt_btn_a_${ts}@example.com`;
        createdEmails.push(emailA);
        const userA = await createVerifiedCustomer(emailA, 'Marketing Test User A', `Marketing Test Org A ${ts}`, 'Password123!', cleanupTracker);

        // 2. Logged-in eligible user with no_plan
        const noPlanRes = await requestRaw('GET', '/api/billing/plans.php', null, { Cookie: userA.cookie });
        const noPlanEntRes = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: userA.cookie });
        assert(noPlanRes.body.authenticated === true && Number(noPlanRes.body.user_id) === Number(userA.userId), 'Logged-in plans.php returns authenticated user_id');
        assert(Number(noPlanEntRes.body.user_id) === Number(userA.userId), 'entitlements.php exposes authenticated user_id');
        assert(noPlanRes.body.trial && noPlanRes.body.trial.trial_used === false, 'New logged-in user has trial_used=false');
        assert(findPlan(noPlanRes.body, 'free').cta.monthly.label === 'Start 3-Day Free Trial' && !findPlan(noPlanRes.body, 'free').cta.monthly.disabled, 'New logged-in user sees Start 3-Day Free Trial on Free plan');
        assert(findPlan(noPlanRes.body, 'starter').cta.monthly.label === 'Purchase Starter', 'New logged-in user sees Purchase Starter');

        // 3. Activate 3-Day Free Trial -> active trialing state
        const activateTrialRes = await requestRaw('POST', '/api/billing/trial.php', {}, {
            Cookie: userA.cookie,
            'X-CSRF-Token': userA.csrfToken
        });
        assert(activateTrialRes.status === 200 && activateTrialRes.body.success, 'User A activates 3-day free trial via /api/billing/trial.php');

        const activeTrialPlans = await requestRaw('GET', '/api/billing/plans.php', null, { Cookie: userA.cookie });
        const activeTrialFree = findPlan(activeTrialPlans.body, 'free');
        const activeTrialStarter = findPlan(activeTrialPlans.body, 'starter');
        assert(activeTrialPlans.body.has_active_plan === true && activeTrialPlans.body.active_plan_slug === 'free', 'Active trial reports has_active_plan=true, active_plan_slug=free');
        assert(activeTrialFree.cta.monthly.state === 'current_plan' && activeTrialFree.cta.monthly.label === 'Current Plan' && activeTrialFree.cta.monthly.disabled === true, 'Active 3-day trial Free CTA is "Current Plan" (disabled)');
        assert(activeTrialStarter.cta.monthly.state === 'upgrade' && activeTrialStarter.cta.monthly.label === 'Upgrade to Starter' && activeTrialStarter.cta.monthly.disabled === false, 'Active 3-day trial Starter CTA is "Upgrade to Starter" (enabled)');

        // Duplicate trial activation attempt while trialing -> rejected 409
        const dupTrialWhileActive = await requestRaw('POST', '/api/billing/trial.php', {}, {
            Cookie: userA.cookie,
            'X-CSRF-Token': userA.csrfToken
        });
        assert(dupTrialWhileActive.status === 409 && !dupTrialWhileActive.body.success, 'Backend rejects duplicate trial activation while trial is active (HTTP 409)');

        // 4. Simulate Trial Expiration + Logout & Fresh Login Persistence
        queryDb(`UPDATE organization_subscriptions SET status = 'expired', trial_ends_at = DATE_SUB(NOW(), INTERVAL 2 HOUR), current_period_end = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE organization_id = ${userA.organizationId}`);

        // Logout & Login with fresh cookie to confirm DB-backed persistence across sessions
        await requestRaw('POST', '/api/auth/logout.php', {}, { Cookie: userA.cookie });
        const reloginRes = await requestRaw('POST', '/api/auth/login.php', {
            email: userA.email,
            password: userA.password
        });
        assert(reloginRes.status === 200 && reloginRes.body.success, 'Fresh re-login succeeds after logout');
        const freshCookieA = extractSessionCookie(reloginRes.cookies);
        const freshSessA = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: freshCookieA });
        const freshCsrfA = freshSessA.body.csrf_token;

        const expiredTrialPlans = await requestRaw('GET', '/api/billing/plans.php', null, { Cookie: freshCookieA });
        const expiredTrialEnt = await requestRaw('GET', '/api/billing/entitlements.php', null, { Cookie: freshCookieA });
        assert(expiredTrialEnt.body.data.trial.trial_used === true, 'Entitlements preserves trial_used=true after expiry & re-login');
        assert(expiredTrialPlans.body.has_active_plan === false && expiredTrialPlans.body.trial.trial_used === true, 'plans.php reports has_active_plan=false, trial_used=true after trial expiration');

        const expFreeCta = findPlan(expiredTrialPlans.body, 'free').cta.monthly;
        assert(expFreeCta.state === 'already_used' && expFreeCta.label === 'Already Used' && expFreeCta.disabled === true, 'Expired trial Free plan shows "Already Used" (disabled)');
        assert(findPlan(expiredTrialPlans.body, 'starter').cta.monthly.label === 'Purchase Starter', 'Expired trial Starter plan shows "Purchase Starter"');

        // Backend duplicate trial check after expiry -> rejected 409 TRIAL_ALREADY_USED
        const reTrialAfterExpiry = await requestRaw('POST', '/api/billing/trial.php', {}, {
            Cookie: freshCookieA,
            'X-CSRF-Token': freshCsrfA
        });
        assert(reTrialAfterExpiry.status === 409 && reTrialAfterExpiry.body.code === 'TRIAL_ALREADY_USED', 'Backend rejects second trial after expiration with 409 TRIAL_ALREADY_USED');

        // 5. Active Paid Plan (Starter Monthly, with prior trial_used=1)
        const starterPlanId = findPlan(expiredTrialPlans.body, 'starter').id;
        queryDb(`UPDATE organization_subscriptions SET plan_id = ${starterPlanId}, billing_cycle = 'monthly', status = 'active', current_period_start = NOW(), current_period_end = DATE_ADD(NOW(), INTERVAL 30 DAY), suspended_at = NULL, suspension_reason = NULL, cancel_at_period_end = 0 WHERE organization_id = ${userA.organizationId}`);

        const activePaidPlans = await requestRaw('GET', '/api/billing/plans.php', null, { Cookie: freshCookieA });
        assert(activePaidPlans.body.has_active_plan === true && activePaidPlans.body.active_plan_slug === 'starter', 'Active paid subscription sets active_plan_slug=starter');
        assert(findPlan(activePaidPlans.body, 'starter').cta.monthly.state === 'current_plan' && findPlan(activePaidPlans.body, 'starter').cta.monthly.label === 'Current Plan' && findPlan(activePaidPlans.body, 'starter').cta.monthly.disabled === true, 'Active Starter monthly shows "Current Plan" (disabled)');
        assert(findPlan(activePaidPlans.body, 'free').cta.monthly.state === 'already_used' && findPlan(activePaidPlans.body, 'free').cta.monthly.label === 'Already Used' && findPlan(activePaidPlans.body, 'free').cta.monthly.disabled === true, 'Active Starter user with prior trial sees "Already Used" on Free plan');
        assert(findPlan(activePaidPlans.body, 'pro').cta.monthly.state === 'upgrade' && findPlan(activePaidPlans.body, 'pro').cta.monthly.label === 'Upgrade to Pro' && !findPlan(activePaidPlans.body, 'pro').cta.monthly.disabled, 'Active Starter user sees "Upgrade to Pro" (enabled)');
        assert(findPlan(activePaidPlans.body, 'enterprise').cta.monthly.state === 'upgrade' && findPlan(activePaidPlans.body, 'enterprise').cta.monthly.label === 'Upgrade to Enterprise', 'Active Starter user sees "Upgrade to Enterprise"');

        // Backend checkout rejects duplicate purchase of identical active Starter Monthly plan
        const dupOrderRes = await requestRaw('POST', '/api/billing/create-order.php', {
            plan_id: starterPlanId,
            interval: 'monthly'
        }, {
            Cookie: freshCookieA,
            'X-CSRF-Token': freshCsrfA
        });
        assert(dupOrderRes.status === 409 && !dupOrderRes.body.success, 'Backend create-order.php rejects duplicate purchase of currently active plan+cycle with HTTP 409');

        // Active Yearly Starter checked on default Monthly tab -> still Current Plan (disabled)
        queryDb(`UPDATE organization_subscriptions SET billing_cycle = 'yearly', current_period_end = DATE_ADD(NOW(), INTERVAL 365 DAY) WHERE organization_id = ${userA.organizationId}`);
        const yearlyPaidPlans = await requestRaw('GET', '/api/billing/plans.php', null, { Cookie: freshCookieA });
        assert(findPlan(yearlyPaidPlans.body, 'starter').cta.monthly.state === 'current_plan' && findPlan(yearlyPaidPlans.body, 'starter').cta.monthly.label === 'Current Plan' && findPlan(yearlyPaidPlans.body, 'starter').cta.monthly.disabled === true, 'Active Yearly Starter displays "Current Plan" even in Monthly view');

        // 6. Expired Paid Plan -> Renew option on expired plan, Purchase on other paid plans, Already Used on free
        queryDb(`UPDATE organization_subscriptions SET status = 'expired', billing_cycle = 'monthly', current_period_end = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE organization_id = ${userA.organizationId}`);
        const expiredPaidPlans = await requestRaw('GET', '/api/billing/plans.php', null, { Cookie: freshCookieA });
        assert(expiredPaidPlans.body.has_active_plan === false, 'Expired paid subscription reports has_active_plan=false');
        assert(findPlan(expiredPaidPlans.body, 'starter').cta.monthly.state === 'renew' && findPlan(expiredPaidPlans.body, 'starter').cta.monthly.label === 'Renew Starter' && !findPlan(expiredPaidPlans.body, 'starter').cta.monthly.disabled, 'Expired Starter paid plan shows "Renew Starter" (enabled)');
        assert(findPlan(expiredPaidPlans.body, 'pro').cta.monthly.state === 'purchase' && findPlan(expiredPaidPlans.body, 'pro').cta.monthly.label === 'Purchase Pro', 'Expired Starter user sees "Purchase Pro"');
        assert(findPlan(expiredPaidPlans.body, 'free').cta.monthly.state === 'already_used' && findPlan(expiredPaidPlans.body, 'free').cta.monthly.label === 'Already Used' && findPlan(expiredPaidPlans.body, 'free').cta.monthly.disabled === true, 'Expired Starter user with prior trial sees "Already Used" on Free');

        // 7. Separate user B: active paid plan WITHOUT prior trial -> Paid Plan Active (disabled) on free, not Start Free Trial
        const emailB = `mkt_btn_b_${ts}@example.com`;
        createdEmails.push(emailB);
        const userB = await createVerifiedCustomer(emailB, 'Marketing Test User B', `Marketing Test Org B ${ts}`, 'Password123!', cleanupTracker);
        const proPlanId = findPlan(anonPlansRes.body, 'pro').id;
        queryDb(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, cancel_at_period_end, created_at, updated_at) VALUES (${userB.organizationId}, ${proPlanId}, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY), 0, NOW(), NOW()) ON DUPLICATE KEY UPDATE plan_id=${proPlanId}, status='active', current_period_end=DATE_ADD(NOW(), INTERVAL 30 DAY)`);

        const userBPlans = await requestRaw('GET', '/api/billing/plans.php', null, { Cookie: userB.cookie });
        assert(findPlan(userBPlans.body, 'pro').cta.monthly.state === 'current_plan' && findPlan(userBPlans.body, 'pro').cta.monthly.label === 'Current Plan', 'User B on Pro sees "Current Plan" on Pro');
        assert(findPlan(userBPlans.body, 'free').cta.monthly.disabled === true && findPlan(userBPlans.body, 'free').cta.monthly.label !== 'Start 3-Day Free Trial', 'User B on active paid Pro cannot click Start Free Trial');
        assert(findPlan(userBPlans.body, 'starter').cta.monthly.state === 'switch_plan' && findPlan(userBPlans.body, 'starter').cta.monthly.label === 'Switch to Starter', 'User B on Pro sees "Switch to Starter" on lower tier');
        assert(findPlan(userBPlans.body, 'enterprise').cta.monthly.state === 'upgrade' && findPlan(userBPlans.body, 'enterprise').cta.monthly.label === 'Upgrade to Enterprise', 'User B on Pro sees "Upgrade to Enterprise" on higher tier');

        // ---------------------------------------------------------------------
        // PART B: Frontend marketing.js Client Rendering, Loading Guard & Safety
        // ---------------------------------------------------------------------
        console.log('\n--- PART B: Frontend marketing.js Rendering, Loading Flash Guard & Logout ---');

        const { sandbox, pricingGrid, initialBtns } = createMarketingDomSandbox();
        const samplePlans = anonPlansRes.body.plans.map((p) => ({
            id: p.id,
            name: p.name,
            slug: p.slug,
            description: p.description,
            price_inr: p.price_inr,
            yearly_price_inr: p.yearly_price_inr,
            price_paise: p.price_paise,
            yearly_price_paise: p.yearly_price_paise,
            gst_rate_percent: p.gst_rate_percent,
            trial_eligible: p.trial_eligible,
            is_active: p.is_active,
            display_features: p.display_features
        }));

        const { resolvePlanCtaState, renderDynamicPricing } = sandbox.window.__marketingPricing;

        // 1. Fail-safe on entitlements API error while authenticated -> NEVER grants Start 3-Day Free Trial
        const errFreeCta = resolvePlanCtaState(samplePlans.find((p) => p.slug === 'free'), {
            isAuthenticated: true,
            entitlements: null,
            billingContext: null,
            entitlementsError: true,
            plansError: false,
            isAnnualBilling: false,
            allPlans: samplePlans
        });
        assert(errFreeCta.disabled === true && errFreeCta.label === 'Unavailable', 'Frontend fail-safe disables buttons and denies trial when entitlements fail');

        // 2. Active paid Starter + trialUsed=true -> renders disabled <button> for Current Plan & Already Used, <a> for Upgrade
        const starterPlanObj = samplePlans.find((p) => p.slug === 'starter');
        let authState = {
            resolved: true,
            session: { authenticated: true, user: { id: 999 } },
            entitlements: {
                has_active_plan: true,
                plan: { id: starterPlanObj.id, slug: 'starter', name: 'Starter', price_inr: 1999 },
                subscription: { plan_id: starterPlanObj.id, plan_slug: 'starter', status: 'active', billing_cycle: 'monthly', is_operational: true },
                trial: { trial_used: true, is_trial: false, trial_eligible: false }
            }
        };

        sandbox.window.__marketingAuth = {
            isAuthResolved: () => authState.resolved,
            getSession: () => authState.session,
            getEntitlements: () => authState.entitlements,
            hasEntitlementsError: () => false,
            waitUntilReady: () => Promise.resolve(authState)
        };

        // Trigger initial DOMContentLoaded loading guard check via initDynamicPricing helper
        vm.runInContext(`
            marketingPlans = ${JSON.stringify(samplePlans)};
            plansLoaded = true;
            plansError = false;
            setInitialPricingLoadingState();
        `, sandbox);
        assert(
            initialBtns.every((b) => b.textContent === 'Checking plan...' && b.getAttribute('aria-disabled') === 'true'),
            'Initial loading guard prevents Purchase flash before resolution'
        );

        renderDynamicPricing();
        assert(pricingGrid.innerHTML.includes('data-plan="free"') && pricingGrid.innerHTML.includes('>Already Used</button>'), 'DOM renders disabled "Already Used" <button> on Free plan when trial_used=true');
        assert(pricingGrid.innerHTML.includes('data-plan="starter"') && pricingGrid.innerHTML.includes('>Current Plan</button>'), 'DOM renders disabled "Current Plan" <button> on owned Starter plan');
        assert(pricingGrid.innerHTML.includes('class="pricing-card is-current-plan"'), 'Current plan card receives is-current-plan highlight class');
        assert(pricingGrid.innerHTML.includes('>Upgrade to Pro</a>') && pricingGrid.innerHTML.includes('>Upgrade to Enterprise</a>'), 'DOM renders Upgrade links on Pro and Enterprise');
        assert(!pricingGrid.innerHTML.includes('>Purchase Starter<'), 'Current Starter plan never displays Purchase Starter');

        // 3. Logout state transition immediately resets pricing buttons to logged-out defaults
        authState.session = null;
        authState.entitlements = null;
        renderDynamicPricing();
        assert(pricingGrid.innerHTML.includes('>Start 3-Day Free Trial</a>') && pricingGrid.innerHTML.includes('>Purchase Starter</a>'), 'Logout immediately reverts buttons back to anonymous Start 3-Day Free Trial & Purchase CTAs');

        console.log('\n========================================================================');
        console.log(`ALL MARKETING PLAN BUTTON CHECKS PASSED: ${passed}/${total}`);
        console.log('========================================================================');
    } finally {
        // Guaranteed cleanup of synthetic test accounts so DB remains spotless
        for (const oid of createdOrgIds) {
            try {
                queryDb(`DELETE FROM billing_payments WHERE organization_id = ${oid}`);
                queryDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${oid}`);
                queryDb(`DELETE FROM audit_logs WHERE organization_id = ${oid}`);
                queryDb(`DELETE FROM bots WHERE organization_id = ${oid}`);
                queryDb(`DELETE FROM organizations WHERE id = ${oid}`);
            } catch (_) {}
        }
        for (const uid of createdUserIds) {
            try {
                queryDb(`DELETE FROM users WHERE id = ${uid}`);
            } catch (_) {}
        }
        for (const em of createdEmails) {
            try {
                queryDb(`DELETE FROM email_verifications WHERE email = '${em}'`);
                queryDb(`DELETE FROM rate_limits WHERE \`key\` LIKE '%${em}%'`);
            } catch (_) {}
        }
    }
}

runTests().catch((err) => {
    console.error('TEST SUITE FAILED:', err);
    process.exit(1);
});
