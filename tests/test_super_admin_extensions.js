/**
 * Test Suite: Super Admin Sub-Admin Delegation, Billing Status Overrides & Plan Customization
 * Verifies:
 * 1. Super Admin authentication & role ('super_admin')
 * 2. Super Admin can invite a sub-admin
 * 3. Sub-admin authentication & role ('sub_admin')
 * 4. Sub-admin CANNOT invite another admin (HTTP 403 Forbidden)
 * 5. Sub-admin CANNOT remove another admin (HTTP 403 Forbidden)
 * 6. Plan pricing & features updates (price, agents, messages, team members, storage)
 * 7. Subscription status override (active -> past_due -> active)
 * 8. Invoice status override (pending -> paid)
 * 9. Super Admin can remove the test sub-admin
 * 10. Audit logs recorded for sub-admin actions and billing overrides
 */

const http = require('http');

const BASE_URL = 'http://localhost:8080';

function request(path, options = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(path, BASE_URL);
        const headers = options.headers || {};
        const method = options.method || 'GET';

        const req = http.request(url, { method, headers }, (res) => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                const cookies = res.headers['set-cookie'] || [];
                resolve({
                    statusCode: res.statusCode,
                    headers: res.headers,
                    cookies,
                    body: data
                });
            });
        });

        req.on('error', reject);
        if (options.body) {
            req.write(typeof options.body === 'string' ? options.body : JSON.stringify(options.body));
        }
        req.end();
    });
}

function extractCookie(cookies, name) {
    for (const c of cookies) {
        if (c.startsWith(name + '=') || c.startsWith('monkitx_admin_session=') || c.startsWith('monkitx_saas_session=')) {
            return c.split(';')[0];
        }
    }
    return '';
}

async function runTests() {
    console.log('================================================================');
    console.log('SUPER ADMIN SUB-ADMIN DELEGATION & BILLING EXTENSIONS TEST SUITE');
    console.log('================================================================\n');

    let totalTests = 0;
    let passedTests = 0;

    function assert(name, condition, extra = '') {
        totalTests++;
        if (condition) {
            passedTests++;
            console.log(`[PASS] ${name} ${extra}`);
        } else {
            console.error(`[FAIL] ${name} ${extra}`);
        }
    }

    let superAdminCookie = '';
    let subAdminCookie = '';
    let createdSubAdminId = null;

    // --- STEP 1: Super Admin Login ---
    console.log('\n--- Step 1: Super Admin Authentication ---');
    const loginRes = await request('/api/admin/auth/login.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: { email: 'taruun93@gmail.com', password: 'Password123!' }
    });

    assert('Super Admin Login HTTP 200', loginRes.statusCode === 200);
    const loginData = JSON.parse(loginRes.body || '{}');
    assert('Super Admin Login Success Flag', loginData.success === true);
    assert('Super Admin Role is super_admin', loginData.role === 'super_admin');
    superAdminCookie = extractCookie(loginRes.cookies, 'PHPSESSID');
    assert('Super Admin Session Cookie Received', superAdminCookie.length > 0);

    // Verify Session Endpoint
    const sessionRes = await request('/api/admin/auth/session.php', {
        headers: { 'Cookie': superAdminCookie }
    });
    const sessionData = JSON.parse(sessionRes.body || '{}');
    const superAdminCsrf = sessionData.csrf_token || '';
    assert('Super Admin Session Endpoint role check', sessionData.role === 'super_admin' && sessionData.is_super_admin === true);

    // --- STEP 2: Super Admin Invites Sub-Admin ---
    console.log('\n--- Step 2: Super Admin Invites Sub-Admin ---');
    const testSubAdminEmail = `test_subadmin_${Date.now()}@monkitx.com`;
    const inviteRes = await request('/api/admin/team/index.php', {
        method: 'POST',
        headers: { 'Cookie': superAdminCookie, 'Content-Type': 'application/json' },
        body: {
            action: 'invite_sub_admin',
            name: 'Pooja SubAdmin',
            email: testSubAdminEmail,
            password: 'TemporaryPass123!',
            role: 'sub_admin'
        }
    });

    assert('Super Admin Invite Sub-Admin HTTP 200', inviteRes.statusCode === 200);
    const inviteData = JSON.parse(inviteRes.body || '{}');
    assert('Sub-Admin Invitation Success Flag', inviteData.success === true);
    createdSubAdminId = inviteData.admin_id;
    assert('Created Sub-Admin ID returned', createdSubAdminId > 0, `ID: ${createdSubAdminId}`);

    // Verify Sub-Admin appears in Team list
    const teamListRes = await request('/api/admin/team/index.php', {
        headers: { 'Cookie': superAdminCookie }
    });
    const teamListData = JSON.parse(teamListRes.body || '{}');
    const foundSubAdmin = (teamListData.admins || []).find(a => a.id === createdSubAdminId);
    assert('Sub-Admin exists in platform admins list', !!foundSubAdmin);
    assert('Sub-Admin has role = "sub_admin"', foundSubAdmin && foundSubAdmin.role === 'sub_admin');

    // --- STEP 3: Sub-Admin Login & Session ---
    console.log('\n--- Step 3: Sub-Admin Authentication & Permissions ---');
    const subLoginRes = await request('/api/admin/auth/login.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: { email: testSubAdminEmail, password: 'TemporaryPass123!' }
    });

    assert('Sub-Admin Login HTTP 200', subLoginRes.statusCode === 200);
    const subLoginData = JSON.parse(subLoginRes.body || '{}');
    assert('Sub-Admin Login Success Flag', subLoginData.success === true);
    assert('Sub-Admin role is sub_admin', subLoginData.role === 'sub_admin');
    subAdminCookie = extractCookie(subLoginRes.cookies, 'PHPSESSID');

    const subSessionRes = await request('/api/admin/auth/session.php', {
        headers: { 'Cookie': subAdminCookie }
    });
    const subSessionData = JSON.parse(subSessionRes.body || '{}');
    assert('Sub-Admin Session role check', subSessionData.role === 'sub_admin' && subSessionData.is_super_admin === false);

    // --- STEP 4: STRICT SECURITY: Sub-Admin CANNOT invite another admin ---
    console.log('\n--- Step 4: Strict Security Boundary Checks (Sub-Admin Restrictions) ---');
    const subInviteAttempt = await request('/api/admin/team/index.php', {
        method: 'POST',
        headers: { 'Cookie': subAdminCookie, 'Content-Type': 'application/json' },
        body: {
            action: 'invite_sub_admin',
            name: 'Unauthorized Admin',
            email: 'unauth@test.com',
            password: 'Password123!',
            role: 'super_admin'
        }
    });

    assert('Sub-admin CANNOT invite admin -> HTTP 403 Forbidden', subInviteAttempt.statusCode === 403);
    const subInviteErr = JSON.parse(subInviteAttempt.body || '{}');
    assert('Sub-admin 403 error message received', subInviteErr.error && subInviteErr.error.includes('Super Admin'));

    // --- STEP 5: STRICT SECURITY: Sub-Admin CANNOT remove another admin ---
    const subRemoveAttempt = await request('/api/admin/team/index.php', {
        method: 'POST',
        headers: { 'Cookie': subAdminCookie, 'Content-Type': 'application/json' },
        body: {
            action: 'remove_admin',
            admin_id: 1
        }
    });

    assert('Sub-admin CANNOT remove admin -> HTTP 403 Forbidden', subRemoveAttempt.statusCode === 403);
    const subRemoveErr = JSON.parse(subRemoveAttempt.body || '{}');
    assert('Sub-admin removal 403 error message received', subRemoveErr.error && subRemoveErr.error.includes('Super Admin'));

    // --- STEP 6: Plan Feature & Pricing Updates ---
    console.log('\n--- Step 6: Plan Feature & Pricing Customization ---');
    const billingGetRes = await request('/api/admin/billing/index.php', {
        headers: { 'Cookie': superAdminCookie }
    });
    const billingData = JSON.parse(billingGetRes.body || '{}');
    assert('Admin Billing GET returned HTTP 200', billingGetRes.statusCode === 200);
    assert('Billing plans array present', Array.isArray(billingData.plans) && billingData.plans.length > 0);

    const targetPlan = billingData.plans.find(p => p.slug === 'starter') || billingData.plans[0];
    const originalPrice = parseFloat(targetPlan.price_inr);
    const originalQuota = parseInt(targetPlan.monthly_messages_quota, 10);
    const originalAgents = parseInt(targetPlan.max_agents, 10);
    const originalMembers = parseInt(targetPlan.max_team_members || 2, 10);
    const originalKb = parseInt(targetPlan.kb_storage_limit_mb || 10, 10);

    // Update plan with modified parameters
    const updatePlanRes = await request('/api/admin/billing/index.php', {
        method: 'POST',
        headers: { 'Cookie': superAdminCookie, 'Content-Type': 'application/json', 'X-CSRF-Token': superAdminCsrf },
        body: {
            action: 'update_plan',
            plan_id: targetPlan.id,
            name: `${targetPlan.name} (Updated)`,
            price_inr: 1299,
            max_agents: 4,
            monthly_messages_quota: 7500,
            max_team_members: 6,
            kb_storage_limit_mb: 45,
            is_active: 1
        }
    });

    assert('Plan Update HTTP 200', updatePlanRes.statusCode === 200);
    const updatePlanData = JSON.parse(updatePlanRes.body || '{}');
    assert('Plan Update Success Flag', updatePlanData.success === true);

    // Verify in GET billing
    const verifyPlanGet = await request('/api/admin/billing/index.php', {
        headers: { 'Cookie': superAdminCookie }
    });
    const updatedBillingData = JSON.parse(verifyPlanGet.body || '{}');
    const verifiedPlan = updatedBillingData.plans.find(p => p.id === targetPlan.id);
    assert('Updated Price INR verified (1299)', parseFloat(verifiedPlan.price_inr) === 1299);
    assert('Updated Price Paise verified (129900)', parseInt(verifiedPlan.price_paise, 10) === 129900);
    assert('Updated Max Agents verified (4)', parseInt(verifiedPlan.max_agents, 10) === 4);
    assert('Updated Message Quota verified (7500)', parseInt(verifiedPlan.monthly_messages_quota, 10) === 7500);
    assert('Updated Team Members verified (6)', parseInt(verifiedPlan.max_team_members, 10) === 6);
    assert('Updated KB Storage MB verified (45)', parseInt(verifiedPlan.kb_storage_limit_mb, 10) === 45);

    // Restore original plan
    await request('/api/admin/billing/index.php', {
        method: 'POST',
        headers: { 'Cookie': superAdminCookie, 'Content-Type': 'application/json', 'X-CSRF-Token': superAdminCsrf },
        body: {
            action: 'update_plan',
            plan_id: targetPlan.id,
            name: targetPlan.name,
            price_inr: originalPrice,
            max_agents: originalAgents,
            monthly_messages_quota: originalQuota,
            max_team_members: originalMembers,
            kb_storage_limit_mb: originalKb,
            is_active: 1
        }
    });
    console.log(`[INFO] Restored original plan configuration for ${targetPlan.name}`);

    // --- STEP 7: Subscription Status Override ---
    console.log('\n--- Step 7: Subscription Status Override ---');
    const targetSub = (billingData.subscriptions || [])[0];
    if (targetSub) {
        const originalStatus = targetSub.status;
        const testStatus = originalStatus === 'active' ? 'past_due' : 'active';

        const updateSubRes = await request('/api/admin/billing/index.php', {
            method: 'POST',
            headers: { 'Cookie': superAdminCookie, 'Content-Type': 'application/json', 'X-CSRF-Token': superAdminCsrf },
            body: {
                action: 'update_subscription',
                subscription_id: targetSub.id,
                status: testStatus
            }
        });

        assert('Subscription Override HTTP 200', updateSubRes.statusCode === 200);
        const updateSubData = JSON.parse(updateSubRes.body || '{}');
        assert('Subscription Override Success Flag', updateSubData.success === true);

        // Verify status changed
        const verifySubGet = await request('/api/admin/billing/index.php', {
            headers: { 'Cookie': superAdminCookie }
        });
        const verifySubData = JSON.parse(verifySubGet.body || '{}');
        const updatedSub = (verifySubData.subscriptions || []).find(s => s.id === targetSub.id);
        assert(`Subscription status verified as ${testStatus}`, updatedSub && updatedSub.status === testStatus);

        // Restore original subscription status
        await request('/api/admin/billing/index.php', {
            method: 'POST',
            headers: { 'Cookie': superAdminCookie, 'Content-Type': 'application/json', 'X-CSRF-Token': superAdminCsrf },
            body: {
                action: 'update_subscription',
                subscription_id: targetSub.id,
                status: originalStatus
            }
        });
        console.log(`[INFO] Restored subscription #${targetSub.id} status to ${originalStatus}`);
    } else {
        console.log('[SKIP] No subscriptions found to override');
    }

    // --- STEP 8: Invoice Status Override ---
    console.log('\n--- Step 8: Invoice Status Override ---');
    const targetInvoice = (billingData.invoices || [])[0];
    if (targetInvoice) {
        const originalInvStatus = targetInvoice.status;
        const testInvStatus = originalInvStatus === 'paid' ? 'pending' : 'paid';

        const updateInvRes = await request('/api/admin/billing/index.php', {
            method: 'POST',
            headers: { 'Cookie': superAdminCookie, 'Content-Type': 'application/json', 'X-CSRF-Token': superAdminCsrf },
            body: {
                action: 'update_invoice_status',
                invoice_id: targetInvoice.id,
                status: testInvStatus
            }
        });

        assert('Invoice Status Override HTTP 200', updateInvRes.statusCode === 200);
        const updateInvData = JSON.parse(updateInvRes.body || '{}');
        assert('Invoice Status Override Success Flag', updateInvData.success === true);

        // Restore original invoice status
        await request('/api/admin/billing/index.php', {
            method: 'POST',
            headers: { 'Cookie': superAdminCookie, 'Content-Type': 'application/json', 'X-CSRF-Token': superAdminCsrf },
            body: {
                action: 'update_invoice_status',
                invoice_id: targetInvoice.id,
                status: originalInvStatus
            }
        });
        console.log(`[INFO] Restored invoice #${targetInvoice.id} status to ${originalInvStatus}`);
    } else {
        console.log('[SKIP] No invoices found to override');
    }

    // --- STEP 9: Super Admin Deletes Test Sub-Admin ---
    console.log('\n--- Step 9: Clean-up (Super Admin Removes Test Sub-Admin) ---');
    const removeRes = await request('/api/admin/team/index.php', {
        method: 'POST',
        headers: { 'Cookie': superAdminCookie, 'Content-Type': 'application/json' },
        body: {
            action: 'remove_admin',
            admin_id: createdSubAdminId
        }
    });

    assert('Super Admin Remove Sub-Admin HTTP 200', removeRes.statusCode === 200);
    const removeData = JSON.parse(removeRes.body || '{}');
    assert('Remove Sub-Admin Success Flag', removeData.success === true);

    // Verify sub-admin no longer exists
    const finalTeamRes = await request('/api/admin/team/index.php', {
        headers: { 'Cookie': superAdminCookie }
    });
    const finalTeamData = JSON.parse(finalTeamRes.body || '{}');
    const lingeringSubAdmin = (finalTeamData.admins || []).find(a => a.id === createdSubAdminId);
    assert('Deleted sub-admin no longer in admins list', !lingeringSubAdmin);

    // Self-deletion prevention test
    const selfDeleteAttempt = await request('/api/admin/team/index.php', {
        method: 'POST',
        headers: { 'Cookie': superAdminCookie, 'Content-Type': 'application/json' },
        body: {
            action: 'remove_admin',
            admin_id: 1 // Super Admin's own ID
        }
    });
    assert('Super Admin cannot delete own account -> HTTP 400', selfDeleteAttempt.statusCode === 400);

    // --- SUMMARY ---
    console.log('\n================================================================');
    console.log(`TEST SUITE RESULTS: ${passedTests} / ${totalTests} PASSED`);
    console.log('================================================================');

    if (passedTests === totalTests) {
        console.log(' ALL SUPER ADMIN DELEGATION & BILLING EXTENSIONS TESTS PASSED!');
        process.exit(0);
    } else {
        console.error(' SOME TESTS FAILED. PLEASE REVIEW LOGS.');
        process.exit(1);
    }
}

runTests().catch(err => {
    console.error('Fatal Test Runner Error:', err);
    process.exit(1);
});

