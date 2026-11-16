/**
 * Phase 5 Automated Verification Suite — Conversation Operations & Support
 *
 * Scope:
 *  1. Module A: Live Visitor Analytics (Active counting, 5m threshold, duplicate prevention, date filters, org isolation, real-time sync)
 *  2. Module B: Human Handover & Live Agent Conversations (Transfer to human, AI blocking, message delivery, assignment, return to AI, resolution, concurrency protection)
 *  3. Module C: Customer Support Ticket Portal (Ticket creation, listing, customer replies, staff replies, status updates, cross-tenant isolation, hidden internal notes)
 *  4. Module D: Automatic Chat Translation (Language detection, original preservation, translation storage, cache, failure handling, entitlement enforcement)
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

function runMysqlQuery(sql) {
    const escaped = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escaped}"`;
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

async function createAndLoginTestUser(prefix, planId = 4) {
    const ts = Date.now() + '_' + Math.floor(Math.random() * 100000);
    const email = `${prefix}_${ts}@example.com`;
    const password = 'Password123!';
    const name = `Tester ${prefix}`;
    const orgName = `Org ${prefix} ${ts}`;
    const orgSlug = `org-${prefix.toLowerCase()}-${ts}`;

    const hash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${password}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();

    runMysqlQuery(`INSERT INTO organizations (name, slug, status, onboarding_completed, trial_used, created_at, updated_at) VALUES ('${orgName}', '${orgSlug}', 'active', 1, 1, NOW(), NOW());`);
    const orgIdRes = runMysqlQuery(`SELECT id FROM organizations WHERE slug = '${orgSlug}' LIMIT 1;`);
    const orgId = parseInt(orgIdRes.split('\n')[1].trim(), 10);

    runMysqlQuery(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('${name}', '${email}', '${hash}', 'active', NOW(), NOW(), NOW());`);
    const userIdRes = runMysqlQuery(`SELECT id FROM users WHERE email = '${email}' LIMIT 1;`);
    const userId = parseInt(userIdRes.split('\n')[1].trim(), 10);

    runMysqlQuery(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${orgId}, ${userId}, 1, NOW(), NOW());`);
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

function bin2hex(bytes) {
    let res = '';
    const chars = 'abcdef0123456789';
    for (let i = 0; i < bytes * 2; i++) {
        res += chars[Math.floor(Math.random() * chars.length)];
    }
    return res;
}

async function runPhase5TestSuite() {
    console.log('========================================================================');
    console.log('PHASE 5: CUSTOMER DASHBOARD CONVERSATION OPERATIONS & SUPPORT TEST SUITE');
    console.log('========================================================================\n');

    // Setup primary user on Enterprise (plan 4) for full capabilities
    const user1 = await createAndLoginTestUser('p5_user1', 4);
    // Setup isolated user on Free (plan 1) for entitlement rejection & isolation
    const user2 = await createAndLoginTestUser('p5_user2', 1);

    // =========================================================================
    // SECTION 1: LIVE VISITOR ANALYTICS (MODULE A)
    // =========================================================================
    console.log('--- Section 1: Live Visitor Analytics (Module A) ---');

    // 1.1 Unauthenticated request rejected
    const unauthAnalytics = await requestRaw('GET', '/api/analytics/live-visitors.php');
    assert(unauthAnalytics.status === 401, 'Unauthenticated request to live-visitors.php rejected with HTTP 401');

    // 1.2 Authenticated request succeeds
    const authAnalytics = await requestRaw('GET', '/api/analytics/live-visitors.php', null, {
        Cookie: user1.cookieHeader
    });
    if (authAnalytics.status !== 200 || !authAnalytics.body?.success) {
        console.error('Debug authAnalytics:', authAnalytics.status, authAnalytics.rawText);
    }
    assert(authAnalytics.status === 200 && authAnalytics.body?.success === true, 'Authenticated request returns HTTP 200 with success: true');
    assert(typeof authAnalytics.body.timezone === 'string', 'Returns organization timezone string');
    assert(authAnalytics.body.has_advanced_analytics === true, 'Enterprise plan user has_advanced_analytics is true');
    assert(typeof authAnalytics.body.metrics === 'object', 'Metrics payload is present');

    // 1.3 Presence API validation
    const emptyPresence = await requestRaw('POST', '/api/widget/presence.php', {});
    assert(emptyPresence.status === 400, 'Presence API rejects missing key/session_id with HTTP 400');

    // 1.4 Valid presence ping creates visitor session
    const visitorSession1 = 'sess_live_' + bin2hex(8);
    const presPing1 = await requestRaw('POST', '/api/widget/presence.php', {
        key: user1.apiKey,
        session_id: visitorSession1,
        current_url: 'https://example.com/products/pricing',
        referrer: 'https://google.com'
    });
    assert(presPing1.status === 200 && presPing1.body?.success === true, 'Valid presence ping creates visitor session with HTTP 200');

    // 1.5 Duplicate presence ping updates last_seen_at without duplicate row
    const countBeforeDup = runMysqlQuery(`SELECT COUNT(*) FROM visitor_sessions WHERE bot_id = ${user1.botId} AND session_id = '${visitorSession1}';`);
    const countBefore = parseInt(countBeforeDup.split('\n')[1].trim(), 10);
    assert(countBefore === 1, 'Initial visitor session recorded exactly once in database');

    await requestRaw('POST', '/api/widget/presence.php', {
        key: user1.apiKey,
        session_id: visitorSession1,
        current_url: 'https://example.com/checkout'
    });
    const countAfterDup = runMysqlQuery(`SELECT COUNT(*) FROM visitor_sessions WHERE bot_id = ${user1.botId} AND session_id = '${visitorSession1}';`);
    const countAfter = parseInt(countAfterDup.split('\n')[1].trim(), 10);
    assert(countAfter === 1, 'Duplicate visitor session ping updates row without creating duplicates');

    // 1.6 Add second active visitor
    const visitorSession2 = 'sess_live_' + bin2hex(8);
    await requestRaw('POST', '/api/widget/presence.php', {
        key: user1.apiKey,
        session_id: visitorSession2,
        current_url: 'https://example.com/contact'
    });

    // Verify active visitor count reflects 2 active visitors
    const analyticsAfterPings = await requestRaw('GET', '/api/analytics/live-visitors.php', null, {
        Cookie: user1.cookieHeader
    });
    assert(analyticsAfterPings.body.metrics.active_visitors >= 2, 'Active visitors count correctly counts all active sessions (>= 2)');
    assert(analyticsAfterPings.body.metrics.total_visitors_today >= 2, 'Total visitors today reflects unique sessions today');

    // 1.7 Inactivity Threshold & 5-minute inactivity test
    // Set visitorSession1 to 6 minutes ago (360 seconds)
    runMysqlQuery(`UPDATE visitor_sessions SET last_seen_at = DATE_SUB(NOW(), INTERVAL 360 SECOND) WHERE session_id = '${visitorSession1}';`);
    // visitorSession2 remains current (0 seconds)

    const analyticsWithExpired = await requestRaw('GET', '/api/analytics/live-visitors.php?inactivity_threshold=300', null, {
        Cookie: user1.cookieHeader
    });
    const browsingV1 = analyticsWithExpired.body.browsing_visitors.find(v => v.session_id === visitorSession1);
    const browsingV2 = analyticsWithExpired.body.browsing_visitors.find(v => v.session_id === visitorSession2);
    assert(browsingV1 && browsingV1.is_active === false, 'Visitor inactive for > 5 minutes is marked is_active: false');
    assert(browsingV2 && browsingV2.is_active === true, 'Visitor active within 5 minutes is marked is_active: true');

    // 1.8 Configurable threshold: when threshold is 600s (10 min), visitorSession1 becomes active again
    const analytics10m = await requestRaw('GET', '/api/analytics/live-visitors.php?inactivity_threshold=600', null, {
        Cookie: user1.cookieHeader
    });
    const browsingV1_10m = analytics10m.body.browsing_visitors.find(v => v.session_id === visitorSession1);
    assert(browsingV1_10m && browsingV1_10m.is_active === true, 'Configurable threshold (600s) includes 6-minute old visitor as active');

    // 1.9 Date filters verification
    const ranges = ['today', 'yesterday', '7d', '30d', '90d', 'custom'];
    for (const r of ranges) {
        let q = `range=${r}`;
        if (r === 'custom') q += '&start_date=2026-01-01&end_date=2026-12-31';
        const rRes = await requestRaw('GET', `/api/analytics/live-visitors.php?${q}`, null, {
            Cookie: user1.cookieHeader
        });
        assert(rRes.status === 200 && rRes.body.success === true, `Date filter range="${r}" returns HTTP 200 successfully`);
    }

    // 1.10 Multi-tenant organization isolation
    const user2Analytics = await requestRaw('GET', '/api/analytics/live-visitors.php', null, {
        Cookie: user2.cookieHeader
    });
    assert(user2Analytics.body.metrics.active_visitors === 0, 'User 2 sees 0 active visitors (cannot see User 1 visitors)');

    // =========================================================================
    // SECTION 2: HUMAN HANDOVER & LIVE AGENT CONVERSATIONS (MODULE B)
    // =========================================================================
    console.log('\n--- Section 2: Human Handover & Live Agent Conversations (Module B) ---');

    // Create a conversation for User 1's bot
    const convoSession = 'handover_sess_' + bin2hex(8);
    // Visitor sends initial message via chat-stream.php
    const streamRes = await requestRaw('POST', '/api/chat-stream.php', {
        api_key: user1.apiKey,
        session_id: convoSession,
        message: 'Hello, I want to talk to a human representative.'
    });
    assert(streamRes.status === 200, 'Visitor message creates conversation via chat-stream.php');

    const convoRes = runMysqlQuery(`SELECT id, status FROM conversations WHERE bot_id = ${user1.botId} AND session_id = '${convoSession}' LIMIT 1;`);
    const convoLines = convoRes.trim().split('\n');
    assert(convoLines.length >= 2, 'Conversation record exists in database');
    const [cIdStr, cStatusInit] = convoLines[1].trim().split('\t');
    const convoId = parseInt(cIdStr, 10);
    assert(cStatusInit === 'open', 'Initial conversation status defaults to "open"');

    // 2.1 Feature Entitlement enforcement: User 2 on Free plan attempts human handover
    // Create convo for user 2
    const u2Session = 'u2_sess_' + bin2hex(8);
    await requestRaw('POST', '/api/chat-stream.php', {
        api_key: user2.apiKey,
        session_id: u2Session,
        message: 'Test message for user 2'
    });
    const u2ConvoRes = runMysqlQuery(`SELECT id FROM conversations WHERE bot_id = ${user2.botId} AND session_id = '${u2Session}' LIMIT 1;`);
    const u2ConvoId = parseInt(u2ConvoRes.trim().split('\n')[1].trim(), 10);

    const restrictedHandover = await requestRaw('POST', '/api/conversations/status/', {
        conversation_id: u2ConvoId,
        action: 'handover'
    }, {
        Cookie: user2.cookieHeader,
        'X-CSRF-Token': user2.csrfToken
    });
    assert(restrictedHandover.status === 403, 'Handover on Free plan rejected with HTTP 403 Forbidden');
    assert(restrictedHandover.body?.code === 'FEATURE_RESTRICTED', 'Rejection code is FEATURE_RESTRICTED');

    // 2.2 User 1 (Enterprise plan) initiates Human Handover
    const handoverRes = await requestRaw('POST', '/api/conversations/status/', {
        conversation_id: convoId,
        action: 'handover',
        assigned_user_id: user1.userId
    }, {
        Cookie: user1.cookieHeader,
        'X-CSRF-Token': user1.csrfToken
    });
    assert(handoverRes.status === 200 && handoverRes.body?.success === true, 'Human Handover succeeds with HTTP 200');
    assert(handoverRes.body.conversation.status === 'human', 'Conversation status transitioned to "human"');

    // Verify database record
    const dbCheckConvo = runMysqlQuery(`SELECT status, assigned_user_id, human_handover_at FROM conversations WHERE id = ${convoId};`);
    assert(dbCheckConvo.includes('human'), 'Database status verified as "human"');
    assert(dbCheckConvo.includes(String(user1.userId)), 'Assigned user ID recorded');

    // 2.3 Verify internal note logged for handover
    const checkNotes = runMysqlQuery(`SELECT content FROM conversation_notes WHERE conversation_id = ${convoId};`);
    assert(checkNotes.includes('Human Support'), 'Internal handover note recorded in conversation_notes');

    // 2.4 AI Safety Rule: When conversation is in 'human' mode, visitor message to chat-stream.php strictly BLOCKS AI
    const msgCountBefore = parseInt(runMysqlQuery(`SELECT COUNT(*) FROM messages WHERE conversation_id = ${convoId} AND role = 'assistant';`).trim().split('\n')[1].trim(), 10);

    const streamDuringHuman = await requestRaw('POST', '/api/chat-stream.php', {
        api_key: user1.apiKey,
        session_id: convoSession,
        message: 'Are you a real human agent now?'
    });
    assert(streamDuringHuman.status === 200, 'Visitor message in human mode accepted');
    assert(streamDuringHuman.rawText.includes('"mode":"human"'), 'SSE stream explicitly emits mode: "human"');
    assert(streamDuringHuman.rawText.includes('waiting_for_agent') || streamDuringHuman.rawText.includes('Connected to agent'), 'SSE stream returns waiting_for_agent status');

    const msgCountAfter = parseInt(runMysqlQuery(`SELECT COUNT(*) FROM messages WHERE conversation_id = ${convoId} AND role = 'assistant';`).trim().split('\n')[1].trim(), 10);
    assert(msgCountBefore === msgCountAfter, 'Zero AI assistant messages generated while conversation is in human mode');

    // Verify visitor message was saved
    const lastUserMsg = runMysqlQuery(`SELECT content FROM messages WHERE conversation_id = ${convoId} AND role = 'user' ORDER BY id DESC LIMIT 1;`);
    assert(lastUserMsg.includes('real human agent'), 'Visitor message saved to database for the human agent to read');

    // 2.5 Human Agent Reply from Dashboard
    const replyRes = await requestRaw('POST', '/api/conversations/reply.php', {
        conversation_id: convoId,
        message: 'Hello! I am Tarun from customer support. How can I assist you today?'
    }, {
        Cookie: user1.cookieHeader,
        'X-CSRF-Token': user1.csrfToken
    });
    assert(replyRes.status === 200 && replyRes.body?.success === true, 'Staff agent reply succeeds with HTTP 200');
    assert(replyRes.body.message.role === 'agent', 'Message role is "agent"');
    assert(replyRes.body.message.is_human === true, 'Message is_human is true');
    assert(replyRes.body.message.author_user_id === user1.userId, 'Author user ID matches replying staff member');

    // 2.6 Unauthorized non-member attempting to reply is rejected
    const unauthorizedReply = await requestRaw('POST', '/api/conversations/reply.php', {
        conversation_id: convoId,
        message: 'I am a hacker'
    }, {
        Cookie: user2.cookieHeader,
        'X-CSRF-Token': user2.csrfToken
    });
    assert(unauthorizedReply.status === 404 || unauthorizedReply.status === 403, 'Cross-tenant agent reply rejected with HTTP 404/403');

    // 2.7 Visitor Widget receives human replies via widget messages API
    const widgetPollRes = await requestRaw('GET', `/api/widget/messages.php?key=${encodeURIComponent(user1.apiKey)}&session_id=${encodeURIComponent(convoSession)}&after_id=0`);
    assert(widgetPollRes.status === 200 && widgetPollRes.body?.success === true, 'Widget message polling returns HTTP 200');
    assert(widgetPollRes.body.status === 'human', 'Widget receives current status as "human"');
    const agentMsg = widgetPollRes.body.messages.find(m => m.role === 'agent' || m.is_human === true);
    assert(Boolean(agentMsg), 'Widget received the human agent reply');
    assert(agentMsg.content.includes('Tarun from customer support'), 'Widget message content matches human reply');

    // 2.8 Return to AI mode
    const returnToAiRes = await requestRaw('POST', '/api/conversations/status/', {
        conversation_id: convoId,
        action: 'return_to_ai'
    }, {
        Cookie: user1.cookieHeader,
        'X-CSRF-Token': user1.csrfToken
    });
    assert(returnToAiRes.status === 200 && returnToAiRes.body.conversation.status === 'open', 'Return to AI mode transitions status back to "open"');

    // 2.9 Resolve conversation
    const resolveRes = await requestRaw('POST', '/api/conversations/status/', {
        conversation_id: convoId,
        action: 'resolve'
    }, {
        Cookie: user1.cookieHeader,
        'X-CSRF-Token': user1.csrfToken
    });
    assert(resolveRes.status === 200 && resolveRes.body.conversation.status === 'resolved', 'Conversation resolved successfully');

    // =========================================================================
    // SECTION 3: CUSTOMER SUPPORT TICKET PORTAL (MODULE C)
    // =========================================================================
    console.log('\n--- Section 3: Customer Support Ticket Portal (Module C) ---');

    // 3.1 Entitlement rejection on Free plan
    const u2TicketCreate = await requestRaw('POST', '/api/support/index.php', {
        action: 'create_ticket',
        subject: 'Need help',
        description: 'Free user issue'
    }, {
        Cookie: user2.cookieHeader,
        'X-CSRF-Token': user2.csrfToken
    });
    assert(u2TicketCreate.status === 403, 'Support ticket creation on Free plan rejected with HTTP 403');
    assert(u2TicketCreate.body?.code === 'FEATURE_RESTRICTED', 'Rejection code is FEATURE_RESTRICTED');

    // 3.2 Customer on Enterprise creates support ticket
    const createTicketRes = await requestRaw('POST', '/api/support/index.php', {
        action: 'create_ticket',
        subject: 'Inquiry regarding webhook latency',
        category: 'technical',
        priority: 'high',
        description: 'Our webhooks are taking more than 500ms to arrive. Please check.'
    }, {
        Cookie: user1.cookieHeader,
        'X-CSRF-Token': user1.csrfToken
    });
    assert(createTicketRes.status === 200 && createTicketRes.body?.success === true, 'Customer creates support ticket with HTTP 200');
    assert(createTicketRes.body.ticket_id > 0, 'Returns valid integer ticket_id');
    assert(typeof createTicketRes.body.ticket_number === 'string' && createTicketRes.body.ticket_number.startsWith('TICK-'), 'Returns formatted TICK- ticket number');
    const ticketId = createTicketRes.body.ticket_id;

    // 3.3 List customer tickets
    const listTicketsRes = await requestRaw('GET', '/api/support/index.php', null, {
        Cookie: user1.cookieHeader
    });
    assert(listTicketsRes.status === 200 && Array.isArray(listTicketsRes.body.tickets), 'Customer tickets list returns array');
    const foundTicket = listTicketsRes.body.tickets.find(t => Number(t.id) === ticketId);
    assert(Boolean(foundTicket), 'Created ticket exists in customer tickets list');
    assert(foundTicket.status === 'open', 'Initial ticket status is "open"');

    // 3.4 Customer ticket detail
    const detailTicketRes = await requestRaw('GET', `/api/support/index.php?ticket_id=${ticketId}`, null, {
        Cookie: user1.cookieHeader
    });
    assert(detailTicketRes.status === 200 && detailTicketRes.body?.ticket?.id === ticketId, 'Customer ticket detail returns correct ticket');
    assert(Array.isArray(detailTicketRes.body.replies) && detailTicketRes.body.replies.length >= 1, 'Initial description present as first reply');

    // 3.5 Customer posts reply
    const replyTicketRes = await requestRaw('POST', '/api/support/index.php', {
        action: 'reply',
        ticket_id: ticketId,
        message: 'Additional info: this occurs specifically on EU endpoints.'
    }, {
        Cookie: user1.cookieHeader,
        'X-CSRF-Token': user1.csrfToken
    });
    assert(replyTicketRes.status === 200 && replyTicketRes.body?.success === true, 'Customer posts reply with HTTP 200');

    // 3.6 Simulate Staff reply & staff internal note
    runMysqlQuery(`INSERT INTO support_ticket_replies (ticket_id, author_type, author_id, message, is_internal, created_at) VALUES (${ticketId}, 'admin', 1, 'We are investigating the EU gateway.', 0, NOW());`);
    runMysqlQuery(`INSERT INTO support_ticket_replies (ticket_id, author_type, author_id, message, is_internal, created_at) VALUES (${ticketId}, 'admin', 1, 'INTERNAL NOTE: Gateway CPU spike on node 4.', 1, NOW());`);

    // 3.7 Verify customer detail includes public staff reply but strictly HIDES internal note
    const detailWithReplies = await requestRaw('GET', `/api/support/index.php?ticket_id=${ticketId}`, null, {
        Cookie: user1.cookieHeader
    });
    const hasPublicStaffReply = detailWithReplies.body.replies.some(r => r.message.includes('investigating the EU gateway'));
    const hasInternalStaffNote = detailWithReplies.body.replies.some(r => r.message.includes('INTERNAL NOTE'));
    assert(hasPublicStaffReply === true, 'Customer sees public staff reply');
    assert(hasInternalStaffNote === false, 'Customer API strictly HIDES admin internal notes');

    // 3.8 Cross-tenant isolation on tickets
    const crossTenantTicket = await requestRaw('GET', `/api/support/index.php?ticket_id=${ticketId}`, null, {
        Cookie: user2.cookieHeader
    });
    assert(crossTenantTicket.status === 404 || crossTenantTicket.status === 403, 'Cross-tenant access to ticket rejected with HTTP 404/403');

    // =========================================================================
    // SECTION 4: AUTOMATIC CHAT TRANSLATION (MODULE D)
    // =========================================================================
    console.log('\n--- Section 4: Automatic Chat Translation (Module D) ---');

    // Create a message in Spanish for translation test
    const spMessage = 'Hola, ¿cuanto cuesta el plan empresarial?';
    runMysqlQuery(`INSERT INTO messages (conversation_id, role, content, created_at) VALUES (${convoId}, 'user', '${spMessage}', NOW());`);
    const spMsgIdRes = runMysqlQuery(`SELECT id FROM messages WHERE conversation_id = ${convoId} AND content LIKE '%Hola%' ORDER BY id DESC LIMIT 1;`);
    const spMsgId = parseInt(spMsgIdRes.trim().split('\n')[1].trim(), 10);

    // 4.1 Entitlement rejection on Free plan (user2)
    const u2Translate = await requestRaw('POST', '/api/conversations/translate.php', {
        message_id: spMsgId,
        target_language: 'en'
    }, {
        Cookie: user2.cookieHeader,
        'X-CSRF-Token': user2.csrfToken
    });
    assert(u2Translate.status === 403, 'Translation on plan without chat_translation rejected with HTTP 403');
    assert(u2Translate.body?.code === 'FEATURE_RESTRICTED', 'Rejection code is FEATURE_RESTRICTED');

    // 4.2 Translation on Enterprise plan (user1)
    const translateRes = await requestRaw('POST', '/api/conversations/translate.php', {
        message_id: spMsgId,
        target_language: 'en'
    }, {
        Cookie: user1.cookieHeader,
        'X-CSRF-Token': user1.csrfToken
    });
    assert(translateRes.status === 200 && translateRes.body?.success === true, 'Translation succeeds with HTTP 200');
    assert(translateRes.body.detected_language === 'es', 'Spanish language detected correctly (detected_language = "es")');
    assert(typeof translateRes.body.translated_text === 'string' && translateRes.body.translated_text.length > 0, 'Returns non-empty translated text');
    assert(translateRes.body.cached === false, 'First translation marked cached: false');

    // 4.3 Original message preservation
    const originalInDb = runMysqlQuery(`SELECT content FROM messages WHERE id = ${spMsgId};`);
    assert(originalInDb.includes(spMessage), 'Original message content in database is 100% PRESERVED and untouched');

    // 4.4 Translation storage in message_translations table
    const checkTransTable = runMysqlQuery(`SELECT source_language, target_language, translated_content FROM message_translations WHERE message_id = ${spMsgId};`);
    assert(checkTransTable.includes('es') && checkTransTable.includes('en'), 'Translation record stored in message_translations table');

    // 4.5 Subsequent translation hits cache
    const cachedTranslateRes = await requestRaw('POST', '/api/conversations/translate.php', {
        message_id: spMsgId,
        target_language: 'en'
    }, {
        Cookie: user1.cookieHeader,
        'X-CSRF-Token': user1.csrfToken
    });
    assert(cachedTranslateRes.status === 200 && cachedTranslateRes.body.cached === true, 'Subsequent translation hit cache (cached: true)');

    // 4.6 Translation listing endpoint
    const listTransRes = await requestRaw('GET', `/api/conversations/translations.php?conversation_id=${convoId}`, null, {
        Cookie: user1.cookieHeader
    });
    assert(listTransRes.status === 200 && Array.isArray(listTransRes.body.translations), 'Translations listing returns array');
    assert(listTransRes.body.translations.length >= 1, 'Cached translation retrieved in conversation translations list');

    // 4.7 Test language detection for other languages (French & German)
    const frMessage = 'Bonjour, je voudrais une démonstration du produit.';
    runMysqlQuery(`INSERT INTO messages (conversation_id, role, content, created_at) VALUES (${convoId}, 'user', '${frMessage}', NOW());`);
    const frMsgId = parseInt(runMysqlQuery(`SELECT id FROM messages WHERE conversation_id = ${convoId} AND content LIKE '%Bonjour%' ORDER BY id DESC LIMIT 1;`).trim().split('\n')[1].trim(), 10);

    const frTranslate = await requestRaw('POST', '/api/conversations/translate.php', {
        message_id: frMsgId,
        target_language: 'en'
    }, {
        Cookie: user1.cookieHeader,
        'X-CSRF-Token': user1.csrfToken
    });
    assert(frTranslate.status === 200 && frTranslate.body.detected_language === 'fr', 'French language detected correctly (detected_language = "fr")');

    // Clean up test organizations
    runMysqlQuery(`DELETE FROM organizations WHERE id IN (${user1.orgId}, ${user2.orgId});`);
    runMysqlQuery(`DELETE FROM users WHERE id IN (${user1.userId}, ${user2.userId});`);

    console.log('\n========================================================================');
    console.log(`PHASE 5 TEST SUMMARY: ${passedTests} / ${totalTests} assertions passed (${Math.round((passedTests/totalTests)*100)}%)`);
    console.log('========================================================================\n');
}

runPhase5TestSuite().catch(err => {
    console.error('Test suite execution failed:', err);
    process.exit(1);
});
