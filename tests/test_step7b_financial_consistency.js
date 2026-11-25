/**
 * Test Suite: Step 7B — Final GST & Yearly Pricing Consistency Audit
 * Project: Monk IT X AI Chatbot SaaS
 * File: tests/test_step7b_financial_consistency.js
 *
 * Verifies:
 * 1. GST Calculation Consistency across all components (approved Step 4B inclusive model).
 * 2. Razorpay Order Amount & Payment Verification consistency.
 * 3. Historical Invoice Immutability and Tax Breakdown rendering.
 * 4. Yearly Pricing Fallback: No fabricated `monthly * 10` pricing anywhere.
 * 5. Missing Yearly Price behavior in marketing, billing UI, and backend services.
 * 6. Valid Yearly Price rendering for all active database plans (Starter, Pro, Enterprise).
 * 7. Dynamic Annual Discount calculation strictly using database values.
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

function runPhp(scriptPath) {
    const cmd = `docker exec ai-chatbot-php-1 php ${scriptPath}`;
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
    console.log(' STEP 7B: FINAL GST & YEARLY PRICING CONSISTENCY AUDIT');
    console.log('========================================================================\n');

    // -------------------------------------------------------------
    // Area 1: Approved Step 4B GST Model Verification
    // -------------------------------------------------------------
    console.log('--- 1. Approved Step 4B GST Inclusive Model Verification ---');
    const plansApiRes = await httpRequest('/api/billing/plans.php');
    assert(plansApiRes.status === 200, 'GET /api/billing/plans.php returns HTTP 200');
    assert(plansApiRes.body && plansApiRes.body.success, 'Plans API returns success: true');

    const dbPlans = plansApiRes.body.plans;
    dbPlans.forEach(plan => {
        const gross = parseFloat(plan.price_inr);
        const gstRate = parseFloat(plan.gst_rate_percent || 0);

        if (gross > 0) {
            const baseAmount = +(gross / (1 + (gstRate / 100))).toFixed(2);
            const taxAmount = +(gross - baseAmount).toFixed(2);
            const sum = +(baseAmount + taxAmount).toFixed(2);

            assert(Math.abs(sum - gross) < 0.01, `${plan.name} inclusive tax math: Base (₹${baseAmount}) + Tax (₹${taxAmount}) === Gross (₹${gross})`);
            assert(gross === parseFloat(plan.price_paise) / 100, `${plan.name} gross price matches price_paise / 100`);
        } else {
            assert(gstRate === 0, `${plan.name} is zero price and has 0.00% GST`);
        }
    });

    // Verify BillingService inclusive calculation in code
    const billingServicePhp = fs.readFileSync(path.join(ROOT_DIR, 'app/Services/BillingService.php'), 'utf8');
    assert(billingServicePhp.includes('$baseInr = $gstRate > 0 ? round($grossInr / (1 + ($gstRate / 100)), 2) : $grossInr;'), 'BillingService uses inclusive tax formula $grossInr / (1 + ($gstRate / 100))');
    assert(billingServicePhp.includes('$taxInr = round($grossInr - $baseInr, 2);'), 'BillingService calculates tax as $grossInr - $baseInr');

    // Verify billing.js checkout modal inclusive calculation
    const billingJs = fs.readFileSync(path.join(ROOT_DIR, 'public/dashboard/billing/js/billing.js'), 'utf8');
    assert(billingJs.includes('const baseAmount = gstRate > 0 ? +(grossAmount / (1 + (gstRate / 100))).toFixed(2) : grossAmount;'), 'billing.js uses inclusive tax formula grossAmount / (1 + (gstRate / 100))');
    assert(billingJs.includes('const taxAmount = +(grossAmount - baseAmount).toFixed(2);'), 'billing.js calculates tax as grossAmount - baseAmount');

    // Verify AdminSubscriptionService inclusive calculation
    const adminSubServicePhp = fs.readFileSync(path.join(ROOT_DIR, 'app/Services/AdminSubscriptionService.php'), 'utf8');
    assert(adminSubServicePhp.includes('$baseAmount = $gstRate > 0 ? round($grossValue / (1 + ($gstRate / 100)), 2) : $grossValue;'), 'AdminSubscriptionService uses inclusive tax formula $grossValue / (1 + ($gstRate / 100))');
    assert(adminSubServicePhp.includes('$gstAmount = round($grossValue - $baseAmount, 2);'), 'AdminSubscriptionService calculates tax as $grossValue - $baseAmount');

    // -------------------------------------------------------------
    // Area 2: Live Payment Verification & Invoice Generation Math
    // -------------------------------------------------------------
    console.log('\n--- 2. Live Payment Verification & Invoice Generation Math ---');
    const invoiceVerifyRaw = runPhp('/var/www/html/tests/verify_invoice_gst.php');
    let invoiceVerify = null;
    try {
        invoiceVerify = JSON.parse(invoiceVerifyRaw);
    } catch (e) {
        console.error('Invoice test output:', invoiceVerifyRaw);
    }

    assert(invoiceVerify && invoiceVerify.success, 'tests/verify_invoice_gst.php executed successfully');
    if (invoiceVerify) {
        assert(invoiceVerify.total_inr === 2499.00, 'Invoice total_inr matches plan gross price (₹2,499.00)');
        assert(invoiceVerify.tax_rate_percent === 12.00, 'Invoice tax_rate_percent records configured rate (12.00%)');
        assert(invoiceVerify.amount_inr === 2231.25, 'Invoice amount_inr (base) is 2499 / 1.12 = ₹2,231.25');
        assert(invoiceVerify.tax_inr === 267.75, 'Invoice tax_inr is 2499 - 2231.25 = ₹267.75');
        assert(+(invoiceVerify.amount_inr + invoiceVerify.tax_inr).toFixed(2) === invoiceVerify.total_inr, 'Invoice Base + Tax strictly equals Total (2231.25 + 267.75 = 2499.00)');
        assert(invoiceVerify.after_plan_update.tax_rate_percent === 12.00, 'Invoice snapshot remains immutable at 12% after plan GST is updated');
    }

    // -------------------------------------------------------------
    // Area 3: Invoice Display Label Consistency
    // -------------------------------------------------------------
    console.log('\n--- 3. Invoice Display Label Consistency ---');
    const invoicePhp = fs.readFileSync(path.join(ROOT_DIR, 'public/api/billing/invoice.php'), 'utf8');
    assert(invoicePhp.includes('GST ({$taxRateFormatted}% inclusive):'), 'invoice.php labels tax line as "GST (...% inclusive):"');

    // -------------------------------------------------------------
    // Area 4: Elimination of Fabricated `monthly * 10` Fallback
    // -------------------------------------------------------------
    console.log('\n--- 4. Elimination of Fabricated `monthly * 10` Fallback ---');
    const marketingJs = fs.readFileSync(path.join(ROOT_DIR, 'public/marketing/js/marketing.js'), 'utf8');
    assert(!marketingJs.includes('rawPrice * 10'), 'marketing.js contains zero occurrences of "rawPrice * 10"');
    assert(!billingJs.includes('plan.price_inr * 10'), 'billing.js contains zero occurrences of "plan.price_inr * 10"');
    assert(!billingServicePhp.includes('price_paise * 10'), 'BillingService.php contains zero occurrences of "price_paise * 10"');

    // -------------------------------------------------------------
    // Area 5: Missing Yearly Price Safe Handling Verification
    // -------------------------------------------------------------
    console.log('\n--- 5. Missing Yearly Price Safe Handling Verification ---');
    // Test behavior when a plan has yearly_price_inr = 0
    assert(marketingJs.includes('Annual billing unavailable'), 'marketing.js specifies "Annual billing unavailable" when plan lacks yearly price');
    assert(billingJs.includes('Annual billing unavailable'), 'billing.js specifies "Annual billing unavailable" when plan lacks yearly price');
    assert(billingServicePhp.includes('Annual billing is not configured for the'), 'BillingService rejects yearly checkout order when plan has no yearly price');
    assert(adminSubServicePhp.includes('Annual billing is not configured for the'), 'AdminSubscriptionService rejects admin yearly plan change when plan has no yearly price');

    // -------------------------------------------------------------
    // Area 6: Valid Yearly Price Rendering for Active Paid Plans
    // -------------------------------------------------------------
    console.log('\n--- 6. Valid Yearly Price Rendering for Active Database Plans ---');
    const activePaid = dbPlans.filter(p => parseFloat(p.price_inr) > 0);
    assert(activePaid.length === 3, 'Found exactly 3 active paid plans (Starter, Pro, Enterprise)');

    const expectedYearly = {
        'starter': { monthly: 1999, yearly: 19990, effMonthly: 1666 },
        'pro': { monthly: 2499, yearly: 24990, effMonthly: 2083 },
        'enterprise': { monthly: 7999, yearly: 79990, effMonthly: 6666 }
    };

    activePaid.forEach(p => {
        const exp = expectedYearly[p.slug];
        assert(exp !== undefined, `Plan ${p.slug} has expected yearly benchmark`);
        if (exp) {
            assert(parseFloat(p.yearly_price_inr) === exp.yearly, `${p.name} yearly price in DB is ₹${exp.yearly.toLocaleString('en-IN')}`);
            assert(parseFloat(p.price_inr) === exp.monthly, `${p.name} monthly price in DB is ₹${exp.monthly.toLocaleString('en-IN')}`);

            const effMonthly = Math.round(parseFloat(p.yearly_price_inr) / 12);
            assert(effMonthly === exp.effMonthly, `${p.name} effective monthly price is ₹${exp.effMonthly.toLocaleString('en-IN')}`);
        }
    });

    // -------------------------------------------------------------
    // Area 7: Dynamic Annual Discount Calculation
    // -------------------------------------------------------------
    console.log('\n--- 7. Dynamic Annual Discount Calculation ---');
    activePaid.forEach(p => {
        const m = parseFloat(p.price_inr);
        const y = parseFloat(p.yearly_price_inr);
        const discountPct = Math.round((1 - (y / (m * 12))) * 100);
        assert(discountPct === 17, `${p.name} exact database annual discount is 17% (16.67%)`);
    });

    assert(marketingJs.includes('const discountPct = Math.round((1 - (yPrice / (mPrice * 12))) * 100);'), 'marketing.js dynamically computes discount percentage from database values');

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
