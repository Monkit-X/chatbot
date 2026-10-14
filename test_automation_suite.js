/**
 * Comprehensive Automation Module End-to-End Test Suite
 */
const http = require('http');

const BASE_URL = 'http://localhost:8080';

// Cookie jars
let cookiesTenant1 = '';
let cookiesTenant2 = '';
let cookiesViewer = '';

function request(urlPath, method = 'GET', data = null, cookies = '') {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const headers = {
            'Accept': 'application/json'
        };

        if (cookies) {
            headers['Cookie'] = cookies;
        }

        let body = null;
        if (data !== null) {
            if (typeof data === 'object') {
                body = JSON.stringify(data);
                headers['Content-Type'] = 'application/json';
            } else {
                body = String(data);
            }
            headers['Content-Length'] = Buffer.byteLength(body);
        }

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method: method,
            headers: headers
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(resBody);
                } catch (e) {}

                const setCookie = res.headers['set-cookie'];
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    setCookie: setCookie ? setCookie.map(c => c.split(';')[0]).join('; ') : '',
                    body: resBody,
                    json: json
                });
            });
        });

        req.on('error', reject);
        if (body) {
            req.write(body);
        }
        req.end();
    });
}

async function login(email, password) {
    const res = await request('/api/auth/login.php', 'POST', { email, password });
    if (res.json && res.json.success) {
        return res.setCookie;
    }
    throw new Error(`Login failed for ${email}: ${res.body}`);
}

async function runTests() {
    console.log('====================================================');
    console.log('AUTOMATION MODULE - COMPREHENSIVE TEST SUITE');
    console.log('====================================================\n');

    let passed = 0;
    let failed = 0;

    function assert(condition, testName, details = '') {
        if (condition) {
            console.log(`[PASS] ${testName}`);
            passed++;
        } else {
            console.error(`[FAIL] ${testName} - ${details}`);
            failed++;
        }
    }

    try {
        // Step 1: Authentication
        console.log('--- Step 1: Authentication ---');
        cookiesTenant1 = await login('taruun93@gmail.com', 'Password123!');
        assert(cookiesTenant1.length > 0, 'Tenant 1 (Monk IT X Owner) Login');

        cookiesTenant2 = await login('acme_admin@example.com', 'Password123!');
        assert(cookiesTenant2.length > 0, 'Tenant 2 (Acme Corp Owner) Login');

        cookiesViewer = await login('viewer@example.com', 'Password123!');
        assert(cookiesViewer.length > 0, 'Tenant 1 Viewer Login');

        // Step 2: Automation Overview API
        console.log('\n--- Step 2: Automation Overview API ---');
        const overviewRes = await request('/api/automation/overview.php', 'GET', null, cookiesTenant1);
        assert(overviewRes.status === 200 && overviewRes.json.success === true, 'Get Overview Stats (Tenant 1)');
        assert(typeof overviewRes.json.stats.total_rules === 'number', 'Overview contains total_rules metric');
        assert(typeof overviewRes.json.stats.total_executions === 'number', 'Overview contains total_executions metric');

        // Step 3: Eligible Team Members API
        console.log('\n--- Step 3: Eligible Team Members API ---');
        const teamRes = await request('/api/automation/team/index.php', 'GET', null, cookiesTenant1);
        assert(teamRes.status === 200 && Array.isArray(teamRes.json.members), 'Fetch Eligible Team Members');
        assert(teamRes.json.members.length > 0, 'Tenant 1 has at least 1 eligible team member');

        // Step 4: Business Hours Configuration
        console.log('\n--- Step 4: Business Hours Management ---');
        const bizGetRes = await request('/api/automation/business-hours/index.php', 'GET', null, cookiesTenant1);
        assert(bizGetRes.status === 200 && bizGetRes.json.success === true, 'Get Business Hours Config');

        const newBizConfig = {
            timezone: 'Asia/Kolkata',
            is_enabled: true,
            after_hours_message: 'Thanks for contacting Monk IT X! We are closed right now.',
            schedule: {
                monday: { enabled: true, start: '09:00', end: '18:00' },
                tuesday: { enabled: true, start: '09:00', end: '18:00' },
                wednesday: { enabled: true, start: '09:00', end: '18:00' },
                thursday: { enabled: true, start: '09:00', end: '18:00' },
                friday: { enabled: true, start: '09:00', end: '18:00' },
                saturday: { enabled: false, start: '10:00', end: '16:00' },
                sunday: { enabled: false, start: '10:00', end: '16:00' }
            }
        };

        const bizUpdateRes = await request('/api/automation/business-hours/update.php', 'POST', newBizConfig, cookiesTenant1);
        assert(bizUpdateRes.status === 200 && bizUpdateRes.json.success === true, 'Update Business Hours Config');
        assert(bizUpdateRes.json.config.timezone === 'Asia/Kolkata', 'Updated timezone persisted as Asia/Kolkata');
        assert(bizUpdateRes.json.config.is_enabled === true, 'Business hours enforcement enabled');

        // Step 5: Rule Lifecycle (Create, List, Toggle, Duplicate, Update, Delete)
        console.log('\n--- Step 5: Rule Lifecycle CRUD ---');
        const createRulePayload = {
            name: 'High-Score Lead Auto-Assignment & Qualification',
            description: 'Assigns leads with score >= 0 to active team via round-robin and qualifies them',
            trigger_type: 'lead.created',
            priority: 10,
            conditions: [
                { field: 'lead.score', operator: 'greater_than_or_equal', value: '0' }
            ],
            actions: [
                { type: 'assign_lead', config: { mode: 'round_robin' } },
                { type: 'update_lead_status', config: { status: 'QUALIFIED' } },
                { type: 'trigger_webhook', config: { event_name: 'lead.auto_assigned' } }
            ],
            is_active: 1
        };

        const createRes = await request('/api/automation/rules/create.php', 'POST', createRulePayload, cookiesTenant1);
        assert(createRes.status === 200 && createRes.json.success === true && createRes.json.id > 0, 'Create Automation Rule');
        const ruleId = createRes.json.id;

        // List rules
        const listRes = await request('/api/automation/rules/index.php', 'GET', null, cookiesTenant1);
        assert(listRes.status === 200 && listRes.json.success === true, 'List Automation Rules');
        const createdRule = listRes.json.rules.find(r => r.id === ruleId);
        assert(createdRule !== undefined, 'Newly created rule present in rule list');
        assert(createdRule.name === createRulePayload.name, 'Rule name matches');
        assert(createdRule.conditions.length === 1, 'Rule conditions properly structured');
        assert(createdRule.actions.length === 3, 'Rule actions properly structured');

        // Toggle rule
        const toggleOffRes = await request('/api/automation/rules/toggle.php', 'POST', { id: ruleId, is_active: 0 }, cookiesTenant1);
        assert(toggleOffRes.status === 200 && toggleOffRes.json.is_active === false, 'Toggle Rule to Inactive');

        const toggleOnRes = await request('/api/automation/rules/toggle.php', 'POST', { id: ruleId, is_active: 1 }, cookiesTenant1);
        assert(toggleOnRes.status === 200 && toggleOnRes.json.is_active === true, 'Toggle Rule back to Active');

        // Duplicate rule
        const dupRes = await request('/api/automation/rules/duplicate.php', 'POST', { id: ruleId }, cookiesTenant1);
        assert(dupRes.status === 200 && dupRes.json.success === true && dupRes.json.id > 0, 'Duplicate Automation Rule');
        const dupRuleId = dupRes.json.id;

        // Delete duplicate rule
        const delRes = await request('/api/automation/rules/delete.php', 'POST', { id: dupRuleId }, cookiesTenant1);
        assert(delRes.status === 200 && delRes.json.success === true, 'Delete Duplicated Rule');

        // Step 6: End-to-End Trigger Execution (Lead Created)
        console.log('\n--- Step 6: End-to-End Trigger Execution (Lead Created) ---');
        // Fetch Tenant 1 public API key for widget lead submission
        const widgetRes = await request('/api/channels/widget/index.php', 'GET', null, cookiesTenant1);
        assert(widgetRes.status === 200 && widgetRes.json.success === true && !!widgetRes.json.api_key, 'Fetch Tenant 1 Bot Public Key');
        const apiKey = widgetRes.json.api_key.public_key;

        const leadSubmission = {
            api_key: apiKey,
            name: 'Sarah Connor',
            email: 'sarah.connor@cyberdyne.test',
            phone: '+1 555-0199',
            message: 'Need help automating our customer support operations.',
            source: 'widget_automation_test'
        };

        const leadRes = await request('/api/submit-lead.php', 'POST', leadSubmission);
        if (!leadRes.json) {
            console.error('submit-lead.php raw response:', leadRes.status, leadRes.body);
        }
        assert(leadRes.status === 200 && leadRes.json && leadRes.json.success === true, 'Submit Lead via Public Widget API');
        const newLeadId = leadRes.json ? leadRes.json.lead_id : 0;

        // Wait brief moment for execution processing
        await new Promise(r => setTimeout(r, 200));

        // Verify Execution History Log
        const execsRes = await request(`/api/automation/executions/index.php?rule_id=${ruleId}`, 'GET', null, cookiesTenant1);
        assert(execsRes.status === 200 && execsRes.json.success === true, 'Fetch Execution History');
        assert(execsRes.json.executions.length > 0, 'Execution log recorded for lead.created');

        const latestExec = execsRes.json.executions[0];
        assert(latestExec.status === 'success', 'Execution outcome is SUCCESS');
        assert(latestExec.trigger_event === 'lead.created', 'Execution trigger_event is lead.created');
        assert(latestExec.entity_id === newLeadId, 'Execution entity_id matches new lead ID');
        assert(Array.isArray(latestExec.actions_taken) && latestExec.actions_taken.length === 3, 'All 3 actions recorded in execution trace');

        // Verify Lead Record updated in CRM database
        const leadCheckRes = await request('/api/leads/index.php', 'GET', null, cookiesTenant1);
        const leadInCrm = (leadCheckRes.json.leads || []).find(l => l.id === newLeadId);
        assert(leadInCrm !== undefined, 'Lead found in CRM leads list');
        assert(leadInCrm.status === 'QUALIFIED', 'Lead status automatically updated to QUALIFIED by automation rule');
        assert(leadInCrm.assigned_user_id !== null, 'Lead assigned to team member via round-robin action');

        // Step 7: Condition Non-Match Test
        console.log('\n--- Step 7: Condition Non-Match Test ---');
        const noMatchRulePayload = {
            name: 'Strict Score 999 Rule',
            trigger_type: 'lead.created',
            conditions: [
                { field: 'lead.score', operator: 'greater_than', value: '999' }
            ],
            actions: [
                { type: 'update_lead_status', config: { status: 'UNQUALIFIED' } }
            ],
            is_active: 1
        };
        const noMatchCreateRes = await request('/api/automation/rules/create.php', 'POST', noMatchRulePayload, cookiesTenant1);
        const noMatchRuleId = noMatchCreateRes.json.id;

        const lead2 = await request('/api/submit-lead.php', 'POST', {
            api_key: apiKey,
            name: 'John Doe',
            email: 'john.doe@test.com',
            message: 'Normal lead test'
        });
        const lead2Id = lead2.json.lead_id;

        // Check that noMatchRule did NOT execute
        const noMatchExecs = await request(`/api/automation/executions/index.php?rule_id=${noMatchRuleId}`, 'GET', null, cookiesTenant1);
        assert(noMatchExecs.json.executions.length === 0, 'Rule with non-matching condition did NOT execute');

        // Cleanup test rule
        await request('/api/automation/rules/delete.php', 'POST', { id: noMatchRuleId }, cookiesTenant1);

        // Step 8: Multi-Tenant Security & Isolation Tests
        console.log('\n--- Step 8: Multi-Tenant Security & Isolation Tests ---');
        // Tenant 2 attempts to list Tenant 1 rules
        const t2ListRes = await request('/api/automation/rules/index.php', 'GET', null, cookiesTenant2);
        assert(t2ListRes.status === 200, 'Tenant 2 lists own rules');
        const t1RuleFoundInT2 = (t2ListRes.json.rules || []).some(r => r.id === ruleId);
        assert(!t1RuleFoundInT2, 'Tenant 2 CANNOT see Tenant 1 rules');

        // Tenant 2 attempts to delete Tenant 1 rule
        const crossDeleteRes = await request('/api/automation/rules/delete.php', 'POST', { id: ruleId }, cookiesTenant2);
        assert(crossDeleteRes.status === 404, 'Tenant 2 CANNOT delete Tenant 1 rule (Returns 404)');

        // Tenant 2 attempts to fetch Tenant 1 executions
        const crossExecRes = await request(`/api/automation/executions/index.php?rule_id=${ruleId}`, 'GET', null, cookiesTenant2);
        assert(crossExecRes.json.executions.length === 0, 'Tenant 2 CANNOT view Tenant 1 execution logs');

        // Step 9: Role-Based Access Control (RBAC) Tests
        console.log('\n--- Step 9: RBAC Enforcement ---');
        // Viewer can view rules
        const viewerListRes = await request('/api/automation/rules/index.php', 'GET', null, cookiesViewer);
        assert(viewerListRes.status === 200 && viewerListRes.json.success === true, 'Viewer role CAN view rules (automation.view)');

        // Viewer CANNOT create rules
        const viewerCreateRes = await request('/api/automation/rules/create.php', 'POST', createRulePayload, cookiesViewer);
        assert(viewerCreateRes.status === 403, 'Viewer role is FORBIDDEN from creating rules (automation.manage required)');

        // Viewer CANNOT delete rules
        const viewerDeleteRes = await request('/api/automation/rules/delete.php', 'POST', { id: ruleId }, cookiesViewer);
        assert(viewerDeleteRes.status === 403, 'Viewer role is FORBIDDEN from deleting rules');

        // Viewer CANNOT update business hours
        const viewerBizRes = await request('/api/automation/business-hours/update.php', 'POST', newBizConfig, cookiesViewer);
        assert(viewerBizRes.status === 403, 'Viewer role is FORBIDDEN from updating business hours');

        // Step 10: Regression Tests on Existing Modules
        console.log('\n--- Step 10: Regression Tests on Existing Modules ---');
        // Knowledge Base
        const kbRes = await request('/api/knowledge/index.php?bot_id=1', 'GET', null, cookiesTenant1);
        assert(kbRes.status === 200 && kbRes.json.success === true, 'Knowledge Base module API regression check');

        // Conversations
        const convsRes = await request('/api/conversations/index.php', 'GET', null, cookiesTenant1);
        assert(convsRes.status === 200, 'Conversations / Inbox module API regression check');

        // Leads
        const leadsRes = await request('/api/leads/index.php', 'GET', null, cookiesTenant1);
        assert(leadsRes.status === 200, 'Contacts & Leads module API regression check');

        // Channels
        const chanRes = await request('/api/channels/index.php', 'GET', null, cookiesTenant1);
        assert(chanRes.status === 200, 'Channels module API regression check');

        // Integrations (Webhooks & API tokens)
        const integWhRes = await request('/api/integrations/webhooks/index.php', 'GET', null, cookiesTenant1);
        assert(integWhRes.status === 200, 'Integrations Webhooks API regression check');

        const integTokRes = await request('/api/integrations/api-tokens/index.php', 'GET', null, cookiesTenant1);
        assert(integTokRes.status === 200, 'Integrations REST API Tokens regression check');

        // Cleanup main test rule
        await request('/api/automation/rules/delete.php', 'POST', { id: ruleId }, cookiesTenant1);

        console.log('\n====================================================');
        console.log(`TEST RESULTS: ${passed} PASSED, ${failed} FAILED`);
        console.log('====================================================');

        process.exit(failed > 0 ? 1 : 0);
    } catch (e) {
        console.error('Fatal test error:', e);
        process.exit(1);
    }
}

runTests();
