/**
 * Phase 7 Automated Comprehensive Test Suite
 * Monk IT X AI Chatbot SaaS
 *
 * Scope:
 *  1. Module A: Visual Automation Workflow Builder & Meta API (CRUD, Triggers, 22 Condition Fields, 12 Action Types, AND/OR logic)
 *  2. Module B: Automation Execution Engine & Asynchronous Queue (queue worker, idempotency, event_id, execution locks, CLI worker)
 *  3. Module C: Keyword & Sentiment-Based Automation (Keyword matching with exact/any/all/excluded, SentimentService Ollama / fallback)
 *  4. Module D: Intelligent Lead Qualification & Assignment (Lead qualification rules, scoring breakdown, auto-qualification)
 *  5. Module E: Multi-Language Agent Assignment (route based on visitor language, spoken agent languages, fallback)
 *  6. Module F: Advanced Conversation Analytics (first response, resolution time, team performance, lead funnel, date range, timezone)
 *  7. Module G: SLA Monitoring & Operational Alerts (Policy management, business hours calculation, breach detection, alert event)
 *  8. Module H: Automation Logs & Monitoring (execution logs, retry endpoint, workflow trace)
 *  9. Module I: Centralized Plan Entitlement Gating (automations, sentiment_analysis, sla_monitoring, advanced_analytics)
 * 10. Module J: Multi-Tenant Data Isolation
 */

const http = require('http');
const crypto = require('crypto');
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

function runMysqlQuery(sql) {
    const singleLine = sql.replace(/[\r\n]+/g, ' ').trim();
    const escaped = singleLine.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escaped}"`;
    return execSync(cmd, { encoding: 'utf8' });
}

function runPhpInContainer(code) {
    const base64 = Buffer.from(code).toString('base64');
    const cmd = `docker exec ai-chatbot-php-1 php -r "eval(base64_decode('${base64}'));"`;
    return execSync(cmd, { encoding: 'utf8' });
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
            res.on('data', chunk => { data += chunk; });
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(data);
                } catch (_) {
                    json = null;
                }
                const cookies = res.headers['set-cookie'] || [];
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies,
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

function extractCookie(cookies, name) {
    if (!cookies) return '';
    for (const c of cookies) {
        const parts = c.split(';')[0].split('=');
        if (parts[0].trim() === name) {
            return parts.slice(1).join('=');
        }
    }
    return '';
}

function bin2hex(bytes) {
    let res = '';
    const chars = 'abcdef0123456789';
    for (let i = 0; i < bytes * 2; i++) {
        res += chars[Math.floor(Math.random() * chars.length)];
    }
    return res;
}

async function createAndLoginTestUser(prefix, planId = 4) {
    const ts = Date.now() + '_' + Math.floor(Math.random() * 100000);
    const email = `${prefix}_${ts}@example.com`;
    const password = 'Password123!';
    const name = `Tester ${prefix}`;
    const orgName = `Org ${prefix} ${ts}`;
    const orgSlug = `org-${prefix.toLowerCase()}-${ts}`;

    const hash = runPhpInContainer(`echo password_hash('${password}', PASSWORD_BCRYPT);`).trim();

    runMysqlQuery(`INSERT INTO organizations (name, slug, status, onboarding_completed, trial_used, created_at, updated_at) VALUES ('${orgName}', '${orgSlug}', 'active', 1, 1, NOW(), NOW());`);
    const orgIdRes = runMysqlQuery(`SELECT id FROM organizations WHERE slug = '${orgSlug}' LIMIT 1;`);
    const orgId = parseInt(orgIdRes.split('\n')[1].trim(), 10);

    runMysqlQuery(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('${name}', '${email}', '${hash}', 'active', NOW(), NOW(), NOW());`);
    const userIdRes = runMysqlQuery(`SELECT id FROM users WHERE email = '${email}' LIMIT 1;`);
    const userId = parseInt(userIdRes.split('\n')[1].trim(), 10);

    runMysqlQuery(`INSERT INTO organization_members (organization_id, user_id, role_id, languages, is_available, created_at, updated_at) VALUES (${orgId}, ${userId}, 1, '["en", "hi"]', 1, NOW(), NOW());`);
    runMysqlQuery(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, created_at, updated_at) VALUES (${orgId}, ${planId}, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR), NOW(), NOW());`);

    const botName = `Bot ${prefix}`;
    const botSlug = `bot-${prefix.toLowerCase()}-${ts}`;
    runMysqlQuery(`INSERT INTO bots (organization_id, name, slug, status, model, system_prompt, welcome_message, created_at, updated_at) VALUES (${orgId}, '${botName}', '${botSlug}', 'active', 'qwen3:0.6b', 'You are helpful.', 'Hello!', NOW(), NOW());`);
    const botIdRes = runMysqlQuery(`SELECT id FROM bots WHERE organization_id = ${orgId} ORDER BY id DESC LIMIT 1;`);
    const botId = parseInt(botIdRes.split('\n')[1].trim(), 10);

    const apiKey = 'monk_test_' + bin2hex(16);
    runMysqlQuery(`INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (${botId}, '${apiKey}', 'active', NOW());`);

    // Log in
    const loginRes = await requestRaw('POST', '/api/auth/login.php', { email, password });
    const cookie = extractCookie(loginRes.cookies, 'monkitx_saas_session') || extractCookie(loginRes.cookies, 'saas_session');
    const csrfToken = loginRes.body?.csrf_token || '';

    return {
        orgId,
        userId,
        email,
        botId,
        apiKey,
        cookie,
        cookieHeader: `monkitx_saas_session=${cookie}`,
        csrfToken
    };
}

async function addTeamMember(orgId, name, email, languages = ['en'], roleId = 2) {
    const password = 'Password123!';
    const hash = runPhpInContainer(`echo password_hash('${password}', PASSWORD_BCRYPT);`).trim();
    runMysqlQuery(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('${name}', '${email}', '${hash}', 'active', NOW(), NOW(), NOW());`);
    const userIdRes = runMysqlQuery(`SELECT id FROM users WHERE email = '${email}' LIMIT 1;`);
    const userId = parseInt(userIdRes.split('\n')[1].trim(), 10);
    const langsJson = JSON.stringify(languages);
    runMysqlQuery(`INSERT INTO organization_members (organization_id, user_id, role_id, languages, is_available, created_at, updated_at) VALUES (${orgId}, ${userId}, ${roleId}, '${langsJson}', 1, NOW(), NOW());`);
    return userId;
}

async function runTestSuite() {
    console.log('========================================================================');
    console.log('PHASE 7: AUTOMATIONS, CUSTOM TRIGGERS & ADVANCED ANALYTICS TEST SUITE');
    console.log('========================================================================\n');
    runMysqlQuery("DELETE FROM rate_limits;");

    // 0. Setup Test Tenants (Enterprise Plan User 1 & User 2, Free Plan User 3)
    console.log('--- 0. Setting up test tenants & multi-language team members ---');
    const user1 = await createAndLoginTestUser('Phase7_User1', 4); // Enterprise
    const user2 = await createAndLoginTestUser('Phase7_User2', 4); // Enterprise for tenant isolation
    const userFree = await createAndLoginTestUser('Phase7_UserFree', 1); // Free plan for entitlement checks

    // Add bilingual team members to user1 org
    const spanishAgentId = await addTeamMember(user1.orgId, 'Carlos Gomez', `carlos_${Date.now()}@example.com`, ['es', 'pt']);
    const frenchAgentId = await addTeamMember(user1.orgId, 'Amelie Dupont', `amelie_${Date.now()}@example.com`, ['fr', 'de']);

    assert(user1.orgId > 0 && user1.cookie !== '', 'User 1 created and logged in with active Enterprise session');
    assert(user2.orgId > 0 && user2.orgId !== user1.orgId, 'User 2 created for multi-tenant isolation');
    assert(userFree.orgId > 0, 'Free plan user created for plan entitlement gating tests');
    assert(spanishAgentId > 0 && frenchAgentId > 0, 'Multi-language team members provisioned in organization');

    // =========================================================================
    // MODULE A: Visual Automation Workflow Builder & Meta API
    // =========================================================================
    console.log('\n--- 1. Module A: Visual Automation Workflow Builder & Meta API ---');

    // 1.1 Meta API returns supported triggers, fields, operators, actions, channels
    const metaRes = await requestRaw('GET', '/api/automation/rules/meta.php', null, { Cookie: user1.cookieHeader });
    assert(metaRes.status === 200 && metaRes.body.success === true, 'Meta API returns 200 OK');
    assert(Object.keys(metaRes.body.data.triggers).length === 15, 'Meta API exposes all 15 supported triggers');
    assert(Object.keys(metaRes.body.data.condition_fields).length >= 22, `Meta API exposes all supported condition fields (${Object.keys(metaRes.body.data.condition_fields).length} fields)`);
    assert(Object.keys(metaRes.body.data.actions).length >= 12, `Meta API exposes all supported action types (${Object.keys(metaRes.body.data.actions).length} actions)`);
    assert(Array.isArray(metaRes.body.data.channels) && metaRes.body.data.channels.length === 3, 'Meta API exposes 3 supported channels (webchat, whatsapp, telegram)');
    assert(Array.isArray(metaRes.body.data.team_members) && metaRes.body.data.team_members.length >= 3, 'Meta API returns active team members with languages');

    // 1.2 Create Rule with AND Condition Logic
    const rule1Payload = {
        name: 'VIP Lead Qualification Workflow',
        description: 'Auto-qualifies leads with score >= 50 and tags contact as VIP',
        priority: 10,
        trigger_type: 'lead.created',
        condition_groups: {
            match_type: 'AND',
            conditions: [
                { field: 'lead.score', operator: 'greater_than_or_equal', value: '50' }
            ]
        },
        actions: [
            { type: 'qualify_lead', config: {} },
            { type: 'add_contact_tag', config: { tag: 'VIP' } }
        ],
        is_active: 1
    };
    const createRule1Res = await requestRaw('POST', '/api/automation/rules/create.php', rule1Payload, { Cookie: user1.cookieHeader });
    if (!createRule1Res.body || !createRule1Res.body.success) {
        console.error('CREATE RULE 1 ERROR:', createRule1Res.status, createRule1Res.body, createRule1Res.rawText);
    }
    assert(createRule1Res.status === 200 && createRule1Res.body.success === true, 'Rule 1 (AND Logic) created successfully');
    const rule1Id = createRule1Res.body.rule_id || createRule1Res.body.id;
    assert(rule1Id > 0, `Rule 1 assigned valid ID: ${rule1Id}`);

    // 1.3 Create Rule with OR Condition Logic
    const rule2Payload = {
        name: 'Urgent Message Escalation Workflow',
        description: 'Escalates on urgent sentiment OR pricing keyword',
        priority: 20,
        trigger_type: 'message.received',
        condition_groups: {
            match_type: 'OR',
            conditions: [
                { field: 'message.sentiment', operator: 'equals', value: 'urgent' },
                { field: 'message.keywords', operator: 'contains', value: 'emergency,asap,down' }
            ]
        },
        actions: [
            { type: 'change_conversation_status', config: { status: 'open' } },
            { type: 'send_notification', config: { title: 'Urgent Escalation', message: 'Urgent customer message detected' } },
            { type: 'apply_sla_policy', config: { priority: 'urgent' } }
        ],
        is_active: 1
    };
    const createRule2Res = await requestRaw('POST', '/api/automation/rules/create.php', rule2Payload, { Cookie: user1.cookieHeader });
    assert(createRule2Res.status === 200 && createRule2Res.body.success === true, 'Rule 2 (OR Logic) created successfully');
    const rule2Id = createRule2Res.body.rule_id || createRule2Res.body.id;

    // 1.4 Create Spanish Language Routing Rule
    const rule3Payload = {
        name: 'Spanish Visitor Routing',
        description: 'Routes Spanish chats to Spanish-speaking agent',
        priority: 5,
        trigger_type: 'conversation.created',
        condition_groups: {
            match_type: 'AND',
            conditions: [
                { field: 'conversation.language', operator: 'equals', value: 'es' }
            ]
        },
        actions: [
            { type: 'assign_conversation', config: { mode: 'language_match', fallback_user_id: user1.userId } }
        ],
        is_active: 1
    };
    const createRule3Res = await requestRaw('POST', '/api/automation/rules/create.php', rule3Payload, { Cookie: user1.cookieHeader });
    assert(createRule3Res.status === 200 && createRule3Res.body.success === true, 'Rule 3 (Language Matching) created successfully');
    const rule3Id = createRule3Res.body.rule_id || createRule3Res.body.id;

    // 1.5 Update Rule
    const updateRuleRes = await requestRaw('POST', '/api/automation/rules/update.php', {
        id: rule1Id,
        name: 'VIP Lead Qualification Workflow (Updated)',
        priority: 15,
        trigger_type: 'lead.created',
        condition_groups: {
            match_type: 'AND',
            conditions: [
                { field: 'lead.score', operator: 'greater_than_or_equal', value: '60' }
            ]
        },
        actions: [
            { type: 'qualify_lead', config: {} },
            { type: 'add_contact_tag', config: { tag: 'VIP-Gold' } }
        ],
        is_active: 1
    }, { Cookie: user1.cookieHeader });
    assert(updateRuleRes.status === 200 && updateRuleRes.body.success === true, 'Rule 1 updated successfully');

    // 1.6 Toggle Rule Active Status
    const toggleRes = await requestRaw('POST', '/api/automation/rules/toggle.php', { id: rule1Id, is_active: false }, { Cookie: user1.cookieHeader });
    assert(toggleRes.status === 200 && toggleRes.body.success === true && toggleRes.body.is_active === false, 'Rule 1 toggled to inactive');
    const toggleBackRes = await requestRaw('POST', '/api/automation/rules/toggle.php', { id: rule1Id, is_active: true }, { Cookie: user1.cookieHeader });
    assert(toggleBackRes.status === 200 && toggleBackRes.body.is_active === true, 'Rule 1 toggled back to active');

    // 1.7 List Rules
    const listRulesRes = await requestRaw('GET', '/api/automation/rules/index.php', null, { Cookie: user1.cookieHeader });
    assert(listRulesRes.status === 200 && listRulesRes.body.success === true, 'List rules returns 200 OK');
    assert(listRulesRes.body.rules.length >= 3, 'All 3 created rules listed');

    // =========================================================================
    // MODULE B: Automation Execution Engine & Asynchronous Queue
    // =========================================================================
    console.log('\n--- 2. Module B: Automation Execution Engine & Asynchronous Queue ---');

    // 2.1 Enqueue Event & Verify Idempotency via event_id
    const testEventId = 'evt_test_' + bin2hex(8);
    const enqueuePhp = `
        \\App\\Services\\AutomationEngine::enqueueEvent(
            'lead.created',
            ['lead_id' => 9999, 'score' => 85, 'name' => 'John Idempotent', 'email' => 'john@idempotent.com'],
            ${user1.orgId},
            '${testEventId}'
        );
    `;
    runPhpInContainer(`require '/var/www/html/vendor/autoload.php'; ${enqueuePhp}`);

    // Verify queue row exists
    const qCount1 = runMysqlQuery(`SELECT COUNT(*) FROM automation_queue WHERE event_id = '${testEventId}';`).split('\n')[1].trim();
    assert(qCount1 === '1', 'Event enqueued in automation_queue with event_id');

    // Try enqueuing exact same event_id (must be idempotent and deduplicated)
    runPhpInContainer(`require '/var/www/html/vendor/autoload.php'; ${enqueuePhp}`);
    const qCount2 = runMysqlQuery(`SELECT COUNT(*) FROM automation_queue WHERE event_id = '${testEventId}';`).split('\n')[1].trim();
    assert(qCount2 === '1', 'Duplicate event_id was cleanly deduplicated (idempotent enqueue)');

    // 2.2 Process Queue via API endpoint
    const processQueueRes = await requestRaw('POST', '/api/automation/queue/process.php', { limit: 10 }, { Cookie: user1.cookieHeader });
    assert(processQueueRes.status === 200 && processQueueRes.body.success === true, 'Queue processing API executed successfully');
    assert(typeof processQueueRes.body.processed === 'number', 'Queue API returned processed count');

    // 2.3 Verify queue status updated to completed
    const qStatus = runMysqlQuery(`SELECT status FROM automation_queue WHERE event_id = '${testEventId}' LIMIT 1;`).split('\n')[1].trim();
    assert(qStatus === 'completed', 'Queue row marked as completed');

    // 2.4 Test CLI Worker (bin/automation-worker.php --once)
    const cliOutput = execSync(`docker exec ai-chatbot-php-1 php /var/www/html/bin/automation-worker.php --once`, { encoding: 'utf8' });
    assert(cliOutput.includes('Automation Worker') && cliOutput.includes('Single-run batch'), 'CLI automation-worker executed successfully in batch mode');

    // =========================================================================
    // MODULE C: Keyword & Sentiment-Based Automation
    // =========================================================================
    console.log('\n--- 3. Module C: Keyword & Sentiment-Based Automation ---');

    // 3.1 Keyword matching tests
    const keywordAnyPhp = `
        echo (int)\\App\\Services\\KeywordService::matches(
            'I need a refund on my invoice please',
            ['refund', 'cancel', 'return'],
            'any'
        );
    `;
    const anyMatch = runPhpInContainer(`require '/var/www/html/vendor/autoload.php'; ${keywordAnyPhp}`).trim();
    assert(anyMatch === '1', 'KeywordService matched "any" rule keyword');

    const keywordAllPhp = `
        echo (int)\\App\\Services\\KeywordService::matches(
            'urgent please help with system error',
            ['urgent', 'help'],
            'all'
        );
    `;
    const allMatch = runPhpInContainer(`require '/var/www/html/vendor/autoload.php'; ${keywordAllPhp}`).trim();
    assert(allMatch === '1', 'KeywordService matched "all" required keywords');

    const keywordExclPhp = `
        echo (int)\\App\\Services\\KeywordService::matches(
            'urgent inquiry but do not refund',
            ['urgent'],
            'any',
            true,
            ['refund']
        );
    `;
    const exclMatch = runPhpInContainer(`require '/var/www/html/vendor/autoload.php'; ${keywordExclPhp}`).trim();
    assert(exclMatch === '0', 'KeywordService correctly rejected message with excluded keyword');

    // 3.2 Sentiment Analysis API
    const sentPositiveRes = await requestRaw('POST', '/api/conversations/sentiment.php', {
        text: 'I absolutely love this chatbot service, everything is fantastic and works great!'
    }, { Cookie: user1.cookieHeader });
    assert(sentPositiveRes.status === 200 && sentPositiveRes.body.success === true, 'Sentiment analysis API responded 200');
    assert(sentPositiveRes.body.sentiment === 'positive', `Positive sentiment recognized (got: ${sentPositiveRes.body.sentiment})`);

    const sentUrgentRes = await requestRaw('POST', '/api/conversations/sentiment.php', {
        text: 'EMERGENCY! Production system is down and completely failing, help ASAP!'
    }, { Cookie: user1.cookieHeader });
    assert(sentUrgentRes.status === 200 && sentUrgentRes.body.sentiment === 'urgent', `Urgent sentiment recognized (got: ${sentUrgentRes.body.sentiment})`);

    const sentNegativeRes = await requestRaw('POST', '/api/conversations/sentiment.php', {
        text: 'This is the worst experience ever, completely broken and useless garbage.'
    }, { Cookie: user1.cookieHeader });
    assert(sentNegativeRes.status === 200 && sentNegativeRes.body.sentiment === 'negative', `Negative sentiment recognized (got: ${sentNegativeRes.body.sentiment})`);

    // =========================================================================
    // MODULE D: Intelligent Lead Qualification & Assignment
    // =========================================================================
    console.log('\n--- 4. Module D: Intelligent Lead Qualification & Assignment ---');

    // 4.1 Create Custom Scoring Rules
    const createScoringRuleRes = await requestRaw('POST', '/api/leads/scoring/rules.php', {
        rule_name: 'Corporate Domain Bonus',
        criteria_key: 'email_domain',
        operator: 'not_in',
        criteria_value: 'gmail.com,yahoo.com,hotmail.com',
        score_delta: 30,
        is_active: 1
    }, { Cookie: user1.cookieHeader });
    assert(createScoringRuleRes.status === 200 && createScoringRuleRes.body.success === true, 'Custom lead scoring rule created');

    // 4.2 List Lead Scoring Rules
    const listScoringRulesRes = await requestRaw('GET', '/api/leads/scoring/rules.php', null, { Cookie: user1.cookieHeader });
    assert(listScoringRulesRes.status === 200 && Array.isArray(listScoringRulesRes.body.rules), 'Lead scoring rules listed successfully');
    assert(listScoringRulesRes.body.rules.length >= 1, 'Custom scoring rule returned in list');

    // 4.3 Calculate Lead Score with Breakdown
    const calcScoreRes = await requestRaw('POST', '/api/leads/scoring/calculate.php', {
        lead: {
            name: 'Sarah Connor',
            email: 'sarah@cyberdyne-enterprise.com',
            phone: '+15551234567',
            company: 'Cyberdyne Systems Inc',
            budget: 50000,
            message: 'We want to deploy 500 chatbots across our departments'
        }
    }, { Cookie: user1.cookieHeader });
    assert(calcScoreRes.status === 200 && calcScoreRes.body.success === true, 'Lead score calculation responded 200');
    assert(calcScoreRes.body.score >= 50, `Lead scored high qualification points (got: ${calcScoreRes.body.score})`);
    assert(Array.isArray(calcScoreRes.body.breakdown) && calcScoreRes.body.breakdown.length > 0, 'Transparent score breakdown provided');
    assert(calcScoreRes.body.is_qualified === true, 'Lead determined to be QUALIFIED');

    // 4.4 Insert test lead and verify qualification transition
    runMysqlQuery(`INSERT INTO leads (bot_id, name, email, lead_score, status, created_at) VALUES (${user1.botId}, 'Lead Auto Qual', 'autoqual@example.com', 20, 'NEW', NOW());`);
    const leadIdRes = runMysqlQuery(`SELECT id FROM leads WHERE bot_id = ${user1.botId} AND email = 'autoqual@example.com' ORDER BY id DESC LIMIT 1;`);
    const testLeadId = parseInt(leadIdRes.split('\n')[1].trim(), 10);

    // Trigger qualification rule
    runPhpInContainer(`require '/var/www/html/vendor/autoload.php'; \\App\\Services\\LeadQualificationService::qualifyAndAssign(${testLeadId}, ${user1.orgId});`);
    const qualStatus = runMysqlQuery(`SELECT status FROM leads WHERE id = ${testLeadId} LIMIT 1;`).split('\n')[1].trim();
    assert(qualStatus === 'QUALIFIED', 'Lead successfully transitioned to QUALIFIED status');

    // =========================================================================
    // MODULE E: Multi-Language Agent Assignment
    // =========================================================================
    console.log('\n--- 5. Module E: Multi-Language Agent Assignment ---');

    // 5.1 Team availability endpoint
    const availRes = await requestRaw('GET', '/api/team/availability.php', null, { Cookie: user1.cookieHeader });
    assert(availRes.status === 200 && availRes.body.success === true, 'Team availability endpoint responded 200');
    assert(Array.isArray(availRes.body.members) && availRes.body.members.length >= 3, 'Team members availability retrieved');

    // 5.2 Test Language Matching in AutomationEngine
    const routeSpanishPhp = `
        $assigneeId = \\App\\Services\\AutomationEngine::resolveAssignee([
            'mode' => 'language_match',
            'fallback_user_id' => ${user1.userId}
        ], [
            'language' => 'es'
        ], ${user1.orgId});
        echo $assigneeId;
    `;
    const resolvedSpanishAgent = runPhpInContainer(`require '/var/www/html/vendor/autoload.php'; ${routeSpanishPhp}`).trim();
    assert(parseInt(resolvedSpanishAgent, 10) === spanishAgentId, `Spanish visitor assigned to Spanish-speaking agent (${spanishAgentId})`);

    const routeFrenchPhp = `
        $assigneeId = \\App\\Services\\AutomationEngine::resolveAssignee([
            'mode' => 'language_match',
            'fallback_user_id' => ${user1.userId}
        ], [
            'language' => 'fr'
        ], ${user1.orgId});
        echo $assigneeId;
    `;
    const resolvedFrenchAgent = runPhpInContainer(`require '/var/www/html/vendor/autoload.php'; ${routeFrenchPhp}`).trim();
    assert(parseInt(resolvedFrenchAgent, 10) === frenchAgentId, `French visitor assigned to French-speaking agent (${frenchAgentId})`);

    // 5.3 Fallback to default user if no agent speaks language (e.g. Italian 'it')
    const routeItalianPhp = `
        $assigneeId = \\App\\Services\\AutomationEngine::resolveAssignee([
            'mode' => 'language_match',
            'fallback_user_id' => ${user1.userId}
        ], [
            'language' => 'it'
        ], ${user1.orgId});
        echo $assigneeId;
    `;
    const resolvedItalianAgent = runPhpInContainer(`require '/var/www/html/vendor/autoload.php'; ${routeItalianPhp}`).trim();
    assert(parseInt(resolvedItalianAgent, 10) === user1.userId, 'Italian visitor fell back cleanly to fallback agent ID');

    // =========================================================================
    // MODULE F: Advanced Conversation Analytics
    // =========================================================================
    console.log('\n--- 6. Module F: Advanced Conversation Analytics ---');

    // Seed test conversations with metrics
    runMysqlQuery(`
        INSERT INTO conversations (bot_id, session_id, title, channel, preferred_language, status, assigned_user_id, first_response_at, resolved_at, created_at, updated_at)
        VALUES 
        (${user1.botId}, 'sess_adv_1', 'Spanish Query', 'website', 'es', 'resolved', ${spanishAgentId}, DATE_SUB(NOW(), INTERVAL 50 MINUTE), DATE_SUB(NOW(), INTERVAL 20 MINUTE), DATE_SUB(NOW(), INTERVAL 60 MINUTE), NOW()),
        (${user1.botId}, 'sess_adv_2', 'French Query', 'whatsapp', 'fr', 'resolved', ${frenchAgentId}, DATE_SUB(NOW(), INTERVAL 30 MINUTE), DATE_SUB(NOW(), INTERVAL 10 MINUTE), DATE_SUB(NOW(), INTERVAL 40 MINUTE), NOW()),
        (${user1.botId}, 'sess_adv_3', 'English Query', 'telegram', 'en', 'open', ${user1.userId}, DATE_SUB(NOW(), INTERVAL 5 MINUTE), NULL, DATE_SUB(NOW(), INTERVAL 10 MINUTE), NOW());
    `);

    // 6.1 Advanced Analytics API call
    const advAnalyticsRes = await requestRaw('GET', '/api/analytics/advanced.php?range=30d', null, { Cookie: user1.cookieHeader });
    assert(advAnalyticsRes.status === 200 && advAnalyticsRes.body.success === true, 'Advanced Analytics API responded 200');
    assert(advAnalyticsRes.body.data.operational_metrics !== undefined, 'Operational metrics returned');
    assert(advAnalyticsRes.body.data.operational_metrics.avg_first_response_time_seconds > 0, 'Average first response latency calculated');
    assert(advAnalyticsRes.body.data.operational_metrics.avg_resolution_time_seconds > 0, 'Average resolution latency calculated');
    assert(Array.isArray(advAnalyticsRes.body.data.team_performance), 'Team performance metrics array returned');
    assert(advAnalyticsRes.body.data.team_performance.length >= 3, 'All active agents represented in team performance');
    assert(Array.isArray(advAnalyticsRes.body.data.channel_breakdown), 'Channel breakdown returned (widget, whatsapp, telegram)');
    assert(advAnalyticsRes.body.data.lead_funnel !== undefined, 'Lead conversion funnel returned');

    // 6.2 Timezone Accuracy
    const advTzRes = await requestRaw('GET', '/api/analytics/advanced.php?range=today&timezone=Asia/Kolkata', null, { Cookie: user1.cookieHeader });
    assert(advTzRes.status === 200 && advTzRes.body.data.date_range.timezone === 'Asia/Kolkata', 'Timezone parameter respected in date bounds');

    // =========================================================================
    // MODULE G: SLA Monitoring & Operational Alerts
    // =========================================================================
    console.log('\n--- 7. Module G: SLA Monitoring & Operational Alerts ---');

    // 7.1 Save SLA Policy
    const saveSlaRes = await requestRaw('POST', '/api/automation/slas/save.php', {
        name: 'Enterprise Response SLA',
        first_response_target_minutes: 15,
        resolution_target_minutes: 60,
        priority: 'urgent',
        use_business_hours: 1,
        is_active: 1
    }, { Cookie: user1.cookieHeader });
    assert(saveSlaRes.status === 200 && saveSlaRes.body.success === true, 'SLA policy saved successfully');
    assert(saveSlaRes.body.policy.first_response_target_minutes === 15, 'SLA first response target stored as 15 min');

    // 7.2 Retrieve SLA Policy
    const getSlaRes = await requestRaw('GET', '/api/automation/slas/index.php', null, { Cookie: user1.cookieHeader });
    assert(getSlaRes.status === 200 && getSlaRes.body.policy.name === 'Enterprise Response SLA', 'SLA policy retrieved correctly');

    // 7.3 Seed an overdue conversation that violates first response target
    runMysqlQuery(`
        INSERT INTO conversations (bot_id, session_id, title, status, first_response_at, created_at, updated_at)
        VALUES (${user1.botId}, 'sess_breach_test', 'Breach Trigger Convo', 'open', NULL, DATE_SUB(NOW(), INTERVAL 45 MINUTE), NOW());
    `);
    const breachConvoId = parseInt(runMysqlQuery(`SELECT id FROM conversations WHERE session_id = 'sess_breach_test' LIMIT 1;`).split('\n')[1].trim(), 10);

    // 7.4 Execute SLA check
    const checkSlaRes = await requestRaw('POST', '/api/automation/slas/check.php', null, { Cookie: user1.cookieHeader });
    assert(checkSlaRes.status === 200 && checkSlaRes.body.success === true, 'SLA audit check executed successfully');
    assert(checkSlaRes.body.breaches_detected >= 1, `SLA breach detected for overdue conversation (detected: ${checkSlaRes.body.breaches_detected})`);

    // 7.5 Verify SLA Breaches Log API
    const breachesRes = await requestRaw('GET', '/api/automation/slas/breaches.php', null, { Cookie: user1.cookieHeader });
    assert(breachesRes.status === 200 && breachesRes.body.success === true, 'SLA breaches log endpoint responded 200');
    assert(Array.isArray(breachesRes.body.breaches) && breachesRes.body.breaches.length >= 1, 'Audited breaches recorded and retrieved');

    // 7.6 Verify conversation record updated to breached
    const convoSlaStatus = runMysqlQuery(`SELECT sla_status FROM conversations WHERE id = ${breachConvoId} LIMIT 1;`).split('\n')[1].trim();
    assert(convoSlaStatus === 'breached', 'Conversation sla_status set to "breached"');

    // =========================================================================
    // MODULE H: Automation Logs & Monitoring
    // =========================================================================
    console.log('\n--- 8. Module H: Automation Logs & Monitoring ---');

    // 8.1 Execution history API
    const execLogsRes = await requestRaw('GET', '/api/automation/executions/index.php', null, { Cookie: user1.cookieHeader });
    assert(execLogsRes.status === 200 && execLogsRes.body.success === true, 'Execution logs API responded 200');
    assert(Array.isArray(execLogsRes.body.executions), 'Executions array returned');

    // 8.2 Insert a simulated failed execution to verify retry endpoint
    runMysqlQuery(`
        INSERT INTO automation_executions (organization_id, rule_id, trigger_event, entity_type, entity_id, status, error_message, latency_ms, attempts, created_at)
        VALUES (${user1.orgId}, ${rule1Id}, 'lead.created', 'lead', 8888, 'failed', 'Simulated downstream timeout', 120, 1, NOW());
    `);
    const failedExecId = parseInt(runMysqlQuery(`SELECT id FROM automation_executions WHERE organization_id = ${user1.orgId} AND status = 'failed' ORDER BY id DESC LIMIT 1;`).split('\n')[1].trim(), 10);
    assert(failedExecId > 0, `Failed execution created with ID: ${failedExecId}`);

    // 8.3 Retry Failed Execution
    const retryRes = await requestRaw('POST', '/api/automation/executions/retry.php', {
        execution_id: failedExecId
    }, { Cookie: user1.cookieHeader });
    assert(retryRes.status === 200 && retryRes.body.success === true, 'Retry endpoint accepted execution for reprocessing');
    assert(retryRes.body.attempts === 2, 'Execution attempts counter incremented');
    assert(retryRes.body.status === 'retrying', 'Execution status transitioned to "retrying"');

    // =========================================================================
    // MODULE I: Centralized Plan Entitlement Gating
    // =========================================================================
    console.log('\n--- 9. Module I: Centralized Plan Entitlement Gating ---');

    // Free plan user must be blocked with 403 on all Phase 7 gated features
    const freeRuleCreate = await requestRaw('POST', '/api/automation/rules/create.php', rule1Payload, { Cookie: userFree.cookieHeader });
    assert(freeRuleCreate.status === 403, 'Free plan blocked from creating automation rules (403 Forbidden)');
    assert(freeRuleCreate.body.error.includes('Automation Engine is not available'), 'Free plan receives descriptive automation feature gate error');

    const freeSlaSave = await requestRaw('POST', '/api/automation/slas/save.php', { name: 'Free SLA' }, { Cookie: userFree.cookieHeader });
    assert(freeSlaSave.status === 403, 'Free plan blocked from saving SLA policies (403 Forbidden)');

    const freeAdvAnalytics = await requestRaw('GET', '/api/analytics/advanced.php', null, { Cookie: userFree.cookieHeader });
    assert(freeAdvAnalytics.status === 403, 'Free plan blocked from accessing Advanced Analytics (403 Forbidden)');

    const freeSentiment = await requestRaw('POST', '/api/conversations/sentiment.php', { text: 'test sentiment' }, { Cookie: userFree.cookieHeader });
    assert(freeSentiment.status === 403, 'Free plan blocked from running sentiment analysis (403 Forbidden)');

    // =========================================================================
    // MODULE J: Multi-Tenant Data Isolation
    // =========================================================================
    console.log('\n--- 10. Module J: Multi-Tenant Data Isolation ---');

    // User 2 cannot see User 1's rules
    const u2RulesRes = await requestRaw('GET', '/api/automation/rules/index.php', null, { Cookie: user2.cookieHeader });
    const u2RuleIds = u2RulesRes.body.rules.map(r => r.id);
    assert(!u2RuleIds.includes(rule1Id) && !u2RuleIds.includes(rule2Id), 'User 2 cannot see User 1 automation rules');

    // User 2 cannot modify User 1's rule
    const crossTenantUpdate = await requestRaw('POST', '/api/automation/rules/update.php', {
        id: rule1Id,
        name: 'Hacked Rule Name'
    }, { Cookie: user2.cookieHeader });
    assert(crossTenantUpdate.status === 404, 'Cross-tenant rule update safely blocked (404 Not Found)');

    // User 2 cannot retry User 1's execution log
    const crossTenantRetry = await requestRaw('POST', '/api/automation/executions/retry.php', {
        execution_id: failedExecId
    }, { Cookie: user2.cookieHeader });
    assert(crossTenantRetry.status === 404, 'Cross-tenant execution retry safely blocked (404 Not Found)');

    // User 2 cannot see User 1's SLA breaches
    const u2BreachesRes = await requestRaw('GET', '/api/automation/slas/breaches.php', null, { Cookie: user2.cookieHeader });
    const u2ConvoIds = u2BreachesRes.body.breaches.map(b => b.conversation_id);
    assert(!u2ConvoIds.includes(breachConvoId), 'User 2 cannot see User 1 SLA breaches (isolated tenant boundary)');

    // Final summary
    console.log('\n========================================================================');
    console.log(`PHASE 7 TEST SUITE RESULTS: ${passedTests} / ${totalTests} TESTS PASSED`);
    console.log('========================================================================\n');
}

runTestSuite().catch(err => {
    console.error('\n[FATAL TEST FAILURE]:', err);
    process.exit(1);
});