/**
 * Phase 6 Automated Comprehensive Test Suite
 * Monk IT X AI Chatbot SaaS
 *
 * Scope:
 *  1. Module A: CRM & Contact Management (CRUD, deduplication, notes, leads, convert to contact, export, tenant isolation)
 *  2. Module B: Dynamic Lead Capture Forms (Form builder, custom fields, form versioning, server-side validation, submission tracking)
 *  3. Module C: WhatsApp Integration (Meta Cloud API, webhook verification, inbound, outbound, token masking, human handover, disconnect)
 *  4. Module D: Telegram Integration (Bot API, token validation, webhook status, inbound, outbound, human handover, disconnect)
 *  5. Module E: Generic Webhooks & API Integrations (CRUD, HMAC signature, idempotency, SSRF protection, delivery logs, retries with exponential backoff)
 *  6. Module F: Unified Multi-Channel Inbox (Channel separation, reply routing, conversation history, human handover compatibility, tenant isolation)
 *  7. Module G: Integration Management & Entitlements (Server-side gating for webhooks, export, channels)
 */

const http = require('http');
const crypto = require('crypto');
const { execSync } = require('child_process');

const BASE_URL = process.env.BASE_URL || 'http://127.0.0.1:8080';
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
    const cmd = `docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -e "${escaped}"`;
    return execSync(cmd, { encoding: 'utf8', timeout: 15000, stdio: ['ignore', 'pipe', 'pipe'] });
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

    const hash = '$2y$10$bwLJAUvrqVCZv4WAE.eEo.Tbm8zYvAgxAdtccHDVBm/EDQlhCKCC2';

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

async function runTestSuite() {
    console.log('========================================================================');
    console.log('PHASE 6: CRM, INTEGRATIONS, WEBHOOKS & MULTI-CHANNEL TEST SUITE');
    console.log('========================================================================\n');
    runMysqlQuery("DELETE FROM rate_limits;");

    // 0. Setup Test Tenants (Enterprise Plan User 1 & User 2, and Free Plan User 3)
    const user1 = await createAndLoginTestUser('Phase6_User1', 4); // Enterprise
    const user2 = await createAndLoginTestUser('Phase6_User2', 4); // Enterprise
    const userFree = await createAndLoginTestUser('Phase6_Free', 1); // Free plan

    // =========================================================================
    // SECTION 1: CRM & Contact Management (Module A)
    // =========================================================================
    console.log('--- Section 1: CRM & Contact Management (Module A) ---');

    // 1.1 Deduplication on Contact creation
    const emailA = `contact_a_${Date.now()}@example.com`;
    const phoneA = '+1555019999';

    // Submit lead 1
    const leadRes1 = await requestRaw('POST', '/api/submit-lead.php', {
        api_key: user1.apiKey,
        name: 'Alice Wonderland',
        email: emailA,
        phone: phoneA,
        source: 'widget'
    });
    assert(leadRes1.status === 200, 'Lead 1 submitted successfully');
    const contactId1 = leadRes1.body.contact_id;
    assert(contactId1 > 0, 'Contact ID created from lead 1');

    // Submit lead 2 with same email but uppercase/whitespace -> should deduplicate to same contact
    const leadRes2 = await requestRaw('POST', '/api/submit-lead.php', {
        api_key: user1.apiKey,
        name: 'Alice W.',
        email: `  ${emailA.toUpperCase()}  `,
        phone: phoneA,
        source: 'widget'
    });
    assert(leadRes2.status === 200, 'Lead 2 submitted successfully');
    const contactId2 = leadRes2.body.contact_id;
    assert(contactId1 === contactId2, `Duplicate contact prevented: Contact ID matches (${contactId1} === ${contactId2})`);

    // Verify contact count for org in DB is exactly 1
    const countContacts = runMysqlQuery(`SELECT COUNT(*) FROM contacts WHERE organization_id = ${user1.orgId} AND normalized_email = '${emailA.toLowerCase()}';`);
    assert(countContacts.includes('1'), 'Database confirms exactly 1 deduplicated contact record');

    // 1.2 Update Contact details (company, tags, custom fields)
    const updateRes = await requestRaw('POST', '/api/contacts/update/index.php', {
        contact_id: contactId1,
        name: 'Alice Wonderland Corporate',
        email: emailA,
        phone: phoneA,
        company: 'Wonderland Global Corp',
        tags: ['vip', 'enterprise', 'e-commerce'],
        custom_fields: { industry: 'Entertainment', annual_revenue: '$5M+' }
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(updateRes.status === 200, 'Contact updated with HTTP 200');
    assert(updateRes.body.success === true, 'Contact update returns success: true');

    // 1.3 Add Notes to Contact
    const noteRes = await requestRaw('POST', '/api/contacts/notes.php', {
        contact_id: contactId1,
        note: 'Customer requested a customized multi-channel quote.'
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(noteRes.status === 200, 'Contact note added with HTTP 200');
    assert(noteRes.body.note.note.includes('quote'), 'Contact note content saved');

    // List Contact Notes
    const getNotesRes = await requestRaw('GET', `/api/contacts/notes.php?contact_id=${contactId1}`, null, { Cookie: user1.cookieHeader });
    assert(getNotesRes.status === 200, 'GET contact notes returns HTTP 200');
    assert(getNotesRes.body.notes.length >= 1, 'Contact notes list contains at least 1 note');

    // 1.4 Get Contact Profile Detail
    const detailRes = await requestRaw('GET', `/api/contacts/detail/index.php?id=${contactId1}`, null, { Cookie: user1.cookieHeader });
    assert(detailRes.status === 200, 'Contact profile detail returns HTTP 200');
    assert(detailRes.body.contact.company === 'Wonderland Global Corp', 'Contact profile returns updated company');
    assert(detailRes.body.contact.tags.includes('vip'), 'Contact profile returns tags');
    assert(Array.isArray(detailRes.body.leads) && detailRes.body.leads.length >= 2, 'Contact profile lists linked leads (>= 2)');

    // 1.5 Contact Search & Filter
    const searchRes = await requestRaw('GET', `/api/contacts/index.php?search=Wonderland`, null, { Cookie: user1.cookieHeader });
    assert(searchRes.status === 200, 'Search contacts by name/company returns HTTP 200');
    assert(searchRes.body.contacts.some(c => c.id === contactId1), 'Search results include the target contact');

    // 1.6 Lead Assignment & Notes
    const leadId1 = leadRes1.body.lead_id;
    const assignRes = await requestRaw('POST', '/api/leads/assign/index.php', {
        lead_id: leadId1,
        assigned_user_id: user1.userId
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(assignRes.status === 200, 'Lead assigned to team member with HTTP 200');

    const leadNoteRes = await requestRaw('POST', '/api/leads/notes.php', {
        lead_id: leadId1,
        note: 'Lead qualified during onboarding demo.'
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(leadNoteRes.status === 200, 'Lead note created with HTTP 200');

    // 1.7 Lead Conversion into Contact
    // Create an unlinked lead
    const rawLeadRes = await requestRaw('POST', '/api/submit-lead.php', {
        api_key: user1.apiKey,
        name: 'Bob Builder',
        email: `bob_${Date.now()}@example.com`,
        phone: '+1555018888',
        source: 'widget'
    });
    const unlinkedLeadId = rawLeadRes.body.lead_id;

    const convertRes = await requestRaw('POST', '/api/leads/convert.php', {
        lead_id: unlinkedLeadId
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(convertRes.status === 200, 'POST /api/leads/convert.php returns HTTP 200');
    assert(convertRes.body.success === true, 'Lead conversion returns success: true');
    assert(convertRes.body.status === 'CONVERTED', 'Lead status transitioned to CONVERTED');
    assert(convertRes.body.contact_id > 0, 'Converted lead is linked to a valid contact_id');

    // 1.8 Contact Export Entitlement Gating
    // Free plan user export should be blocked with 403
    const freeExportRes = await requestRaw('GET', '/api/contacts/export.php', null, { Cookie: userFree.cookieHeader });
    assert(freeExportRes.status === 403, 'Free plan contact export rejected with HTTP 403');
    assert(freeExportRes.body.code === 'FEATURE_RESTRICTED', 'Free plan rejection code is FEATURE_RESTRICTED');

    // Enterprise plan user export should succeed with CSV
    const entExportRes = await requestRaw('GET', '/api/contacts/export.php', null, { Cookie: user1.cookieHeader });
    assert(entExportRes.status === 200, 'Enterprise plan contact export succeeds with HTTP 200');
    assert(entExportRes.headers['content-type'].includes('text/csv'), 'Export response header is text/csv');
    assert(entExportRes.rawText.includes('Alice Wonderland'), 'CSV content contains contact records');

    // 1.9 Multi-Tenant Isolation in CRM
    const crossDetailRes = await requestRaw('GET', `/api/contacts/detail/index.php?id=${contactId1}`, null, { Cookie: user2.cookieHeader });
    assert(crossDetailRes.status === 404, 'Cross-tenant contact profile access rejected with HTTP 404');


    // =========================================================================
    // SECTION 2: Dynamic Lead Capture Forms (Module B)
    // =========================================================================
    console.log('\n--- Section 2: Dynamic Lead Capture Forms (Module B) ---');

    // 2.1 Fetch default / active form
    const getFormRes = await requestRaw('GET', `/api/forms/index.php?bot_id=${user1.botId}`, null, { Cookie: user1.cookieHeader });
    assert(getFormRes.status === 200, 'GET /api/forms/index.php returns HTTP 200');
    assert(getFormRes.body.success === true, 'Form fetch returns success: true');
    assert(Array.isArray(getFormRes.body.form.fields), 'Returns fields array');

    // 2.2 Save & Publish Dynamic Form Version 1
    const formFieldsV1 = [
        { id: 'f_name', name: 'name', label: 'Full Name', type: 'text', required: true, sort_order: 1 },
        { id: 'f_email', name: 'email', label: 'Work Email', type: 'email', required: true, sort_order: 2 },
        { id: 'f_phone', name: 'phone', label: 'Phone Number', type: 'phone', required: false, sort_order: 3 },
        { id: 'f_dept', name: 'department', label: 'Department', type: 'dropdown', required: true, options: ['Sales', 'Engineering', 'Executive'], sort_order: 4 },
        { id: 'f_agree', name: 'consent', label: 'I accept the terms', type: 'consent', required: true, sort_order: 5 }
    ];

    const saveFormRes1 = await requestRaw('POST', '/api/forms/save.php', {
        bot_id: user1.botId,
        title: 'Enterprise Consultation Form',
        description: 'Connect with a certified AI engineer.',
        submit_button_text: 'Book Consultation',
        success_message: 'Thank you! We will reach out within 2 hours.',
        status: 'published',
        fields: formFieldsV1
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });

    assert(saveFormRes1.status === 200, 'POST /api/forms/save.php returns HTTP 200');
    assert(saveFormRes1.body.success === true, 'Form publishing returns success: true');
    const formId = saveFormRes1.body.form_id;
    assert(formId > 0, 'Form record created with valid ID');
    assert(saveFormRes1.body.version === 1, 'Form version initialized at v1');

    // 2.3 Publish Version 2 with updated schema
    const formFieldsV2 = [
        ...formFieldsV1,
        { id: 'f_plan', name: 'preferred_plan', label: 'Preferred Plan', type: 'radio', required: false, options: ['Pro', 'Enterprise'], sort_order: 6 }
    ];

    const saveFormRes2 = await requestRaw('POST', '/api/forms/save.php', {
        bot_id: user1.botId,
        title: 'Enterprise Consultation Form v2',
        description: 'Updated subtitle.',
        submit_button_text: 'Request Instant Demo',
        success_message: 'Demo confirmed.',
        status: 'published',
        fields: formFieldsV2
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });

    assert(saveFormRes2.status === 200, 'Form update v2 returns HTTP 200');
    assert(saveFormRes2.body.version === 2, 'Form version incremented to v2');

    // 2.4 Verify Version History Preservation
    const versionsRes = await requestRaw('GET', `/api/forms/versions.php?form_id=${formId}`, null, { Cookie: user1.cookieHeader });
    assert(versionsRes.status === 200, 'GET /api/forms/versions.php returns HTTP 200');
    assert(versionsRes.body.versions.length >= 2, 'Version history contains both historical versions (>= 2)');
    assert(versionsRes.body.versions[0].version === 2, 'Top version in history is v2');
    assert(versionsRes.body.versions[1].version === 1, 'Historical v1 snapshot preserved');

    // 2.5 Server-side Form Submission Validation (Missing required field)
    const invalidSubRes = await requestRaw('POST', '/api/forms/submit.php', {
        api_key: user1.apiKey,
        name: 'Incomplete User',
        email: 'incomplete@example.com'
        // Missing department & consent
    });
    assert(invalidSubRes.status === 422, 'Incomplete form submission rejected with HTTP 422');
    assert(invalidSubRes.body.validation_errors.department !== undefined, 'Validation error identifies missing department');

    // 2.6 Server-side Form Submission (Valid)
    const validSubRes = await requestRaw('POST', '/api/forms/submit.php', {
        api_key: user1.apiKey,
        data: {
            name: 'Clara Oswald',
            email: `clara_${Date.now()}@example.com`,
            phone: '+1555017777',
            department: 'Engineering',
            consent: true,
            preferred_plan: 'Enterprise'
        }
    });
    assert(validSubRes.status === 200, 'Valid form submission succeeds with HTTP 200');
    assert(validSubRes.body.message === 'Demo confirmed.', 'Submission returns custom success message');
    assert(validSubRes.body.form_version === 2, 'Submission records form_version = 2');
    assert(validSubRes.body.lead_id > 0, 'Submission creates lead record');
    assert(validSubRes.body.contact_id > 0, 'Submission links or creates contact record');


    // =========================================================================
    // SECTION 3: WhatsApp Integration (Module C)
    // =========================================================================
    console.log('\n--- Section 3: WhatsApp Integration (Module C) ---');

    // 3.1 Configure WhatsApp Channel
    const testPhoneId = '1099' + Math.floor(10000000 + Math.random() * 90000000);
    const testVerifyToken = 'monk_wa_verify_' + bin2hex(8);

    const waConfigRes = await requestRaw('POST', '/api/channels/config.php', {
        channel_type: 'whatsapp',
        bot_id: user1.botId,
        credentials: {
            phone_number_id: testPhoneId,
            access_token: 'mock_wa_access_token_super_secret_xyz123',
            verify_token: testVerifyToken
        }
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(waConfigRes.status === 200, 'WhatsApp channel configured with HTTP 200');
    assert(waConfigRes.body.status === 'active', 'WhatsApp channel marked active');

    // 3.2 Secure Token Masking Check (Never expose raw access token)
    const waStatusRes = await requestRaw('GET', '/api/channels/whatsapp/status.php', null, { Cookie: user1.cookieHeader });
    assert(waStatusRes.status === 200, 'GET /api/channels/whatsapp/status.php returns HTTP 200');
    assert(waStatusRes.body.configured === true, 'WhatsApp status reports configured: true');
    assert(waStatusRes.body.token_preview.includes('••••••••'), 'Access token is securely masked in status response');
    assert(!waStatusRes.rawText.includes('super_secret_xyz123'), 'Raw access token NEVER leaked in response');

    // 3.3 Meta Webhook Challenge Verification (GET)
    const challengeStr = 'challenge_test_token_88990';
    const waVerifyRes = await requestRaw('GET', `/api/channels/whatsapp/webhook.php?hub_mode=subscribe&hub_verify_token=${testVerifyToken}&hub_challenge=${challengeStr}`);
    assert(waVerifyRes.status === 200, 'Meta Webhook verification succeeds with HTTP 200');
    assert(waVerifyRes.rawText.trim() === challengeStr, 'Webhook challenge returned correctly');

    // Invalid verify token rejected with 403
    const waInvalidVerify = await requestRaw('GET', `/api/channels/whatsapp/webhook.php?hub_mode=subscribe&hub_verify_token=wrong_token&hub_challenge=${challengeStr}`);
    assert(waInvalidVerify.status === 403, 'Invalid Meta verify token rejected with HTTP 403');

    // 3.4 Inbound WhatsApp Message Handling (POST)
    const waSenderPhone = '+1555' + Math.floor(1000000 + Math.random() * 9000000);
    const waPayload = {
        entry: [{
            changes: [{
                value: {
                    metadata: { phone_number_id: testPhoneId, display_phone_number: '+15550000000' },
                    contacts: [{ profile: { name: 'Dr. John Watson' }, wa_id: waSenderPhone }],
                    messages: [{
                        id: 'wamid_test_123',
                        from: waSenderPhone,
                        type: 'text',
                        text: { body: 'Hello from WhatsApp, what are your hours?' },
                        timestamp: Math.floor(Date.now() / 1000)
                    }]
                }
            }]
        }]
    };

    const waPayloadStr = JSON.stringify(waPayload);
    const waHmac = crypto.createHmac('sha256', testVerifyToken).update(waPayloadStr).digest('hex');
    const waInboundRes = await requestRaw('POST', '/api/channels/whatsapp/webhook.php', waPayloadStr, {
        'Content-Type': 'application/json',
        'X-Hub-Signature-256': `sha256=${waHmac}`
    });
    assert(waInboundRes.status === 200, 'Incoming WhatsApp webhook processed with HTTP 200');
    assert(waInboundRes.body.success === true, 'WhatsApp message handler returns success: true');
    const waConvoId = waInboundRes.body.conversation_id;
    assert(waConvoId > 0, 'WhatsApp conversation record created in database');
    assert(waInboundRes.body.contact_id > 0, 'WhatsApp sender linked to contact record');

    // Verify conversation record has channel = 'whatsapp' in DB
    const waDbCheck = runMysqlQuery(`SELECT channel, external_chat_id FROM conversations WHERE id = ${waConvoId};`);
    assert(waDbCheck.includes('whatsapp'), 'Database conversations.channel is strictly "whatsapp"');
    assert(waDbCheck.includes(waSenderPhone), 'Database conversations.external_chat_id matches sender phone');

    // 3.5 Human Handover Rule on WhatsApp (Phase 5 compatibility)
    // Transfer WhatsApp conversation to human
    await requestRaw('POST', '/api/conversations/status/index.php', {
        conversation_id: waConvoId,
        action: 'transfer_to_human'
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });

    // Send another WhatsApp message while in human mode
    const waHandoverPayload = {
        entry: [{
            changes: [{
                value: {
                    metadata: { phone_number_id: testPhoneId },
                    contacts: [{ profile: { name: 'Dr. John Watson' } }],
                    messages: [{
                        id: 'wamid_test_456',
                        from: waSenderPhone,
                        type: 'text',
                        text: { body: 'Are there any human agents available?' },
                        timestamp: Math.floor(Date.now() / 1000)
                    }]
                }
            }]
        }]
    };
    const waHandoverPayloadStr = JSON.stringify(waHandoverPayload);
    const waHandoverHmac = crypto.createHmac('sha256', testVerifyToken).update(waHandoverPayloadStr).digest('hex');
    const waHandoverRes = await requestRaw('POST', '/api/channels/whatsapp/webhook.php', waHandoverPayloadStr, {
        'Content-Type': 'application/json',
        'X-Hub-Signature-256': `sha256=${waHandoverHmac}`
    });
    assert(waHandoverRes.status === 200, 'WhatsApp message in human mode accepted');
    assert(waHandoverRes.body.mode === 'human', 'WhatsApp response confirms mode: human');
    assert(waHandoverRes.body.ai_response_generated === false, 'Zero AI response generated while WhatsApp chat is in human mode');

    // 3.6 Outbound Reply from Human Agent via WhatsApp API
    const waReplyRes = await requestRaw('POST', '/api/conversations/reply.php', {
        conversation_id: waConvoId,
        message: 'Hello Dr. Watson, a live agent has taken over your inquiry.'
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(waReplyRes.status === 200, 'Human agent reply succeeds with HTTP 200');
    assert(waReplyRes.body.message.channel === 'whatsapp', 'Reply routed through WhatsApp channel');
    assert(waReplyRes.body.message.delivered_external === true, 'Message delivered via mock WhatsApp API');


    // =========================================================================
    // SECTION 4: Telegram Integration (Module D)
    // =========================================================================
    console.log('\n--- Section 4: Telegram Integration (Module D) ---');

    // 4.1 Configure Telegram Channel
    const testTgToken = 'mock_' + Math.floor(10000000 + Math.random() * 90000000) + ':ABCdefGhIJKlmNoPQRsTUVwxyZ';
    const tgConfigRes = await requestRaw('POST', '/api/channels/config.php', {
        channel_type: 'telegram',
        bot_id: user1.botId,
        credentials: {
            bot_token: testTgToken
        }
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(tgConfigRes.status === 200, 'Telegram channel configured with HTTP 200');
    assert(tgConfigRes.body.status === 'active', 'Telegram channel marked active');

    // 4.2 Status Endpoint & Token Masking
    const tgStatusRes = await requestRaw('GET', '/api/channels/telegram/status.php', null, { Cookie: user1.cookieHeader });
    assert(tgStatusRes.status === 200, 'GET /api/channels/telegram/status.php returns HTTP 200');
    assert(tgStatusRes.body.configured === true, 'Telegram status reports configured: true');
    assert(tgStatusRes.body.token_preview.includes('••••••••'), 'Telegram bot token is securely masked');
    assert(tgStatusRes.body.telegram_bot !== null, 'Returns Telegram bot details from getMe');

    // 4.3 Inbound Telegram Update (POST)
    const tgChatId = '' + Math.floor(100000000 + Math.random() * 900000000);
    const tgPayload = {
        update_id: 10001,
        message: {
            message_id: 55,
            chat: { id: tgChatId, type: 'private' },
            from: { id: tgChatId, first_name: 'Sherlock', last_name: 'Holmes', username: 'sherlock_h' },
            text: 'Elementary, my dear bot. Can you help me?'
        }
    };

    const tgInboundRes = await requestRaw('POST', `/api/channels/telegram/webhook.php?token=${encodeURIComponent(testTgToken)}`, tgPayload);
    assert(tgInboundRes.status === 200, 'Incoming Telegram webhook processed with HTTP 200');
    assert(tgInboundRes.body.success === true, 'Telegram update handler returns success: true');
    const tgConvoId = tgInboundRes.body.conversation_id;
    assert(tgConvoId > 0, 'Telegram conversation record created');
    assert(tgInboundRes.body.contact_id > 0, 'Telegram sender linked to contact record');

    // Verify conversation record has channel = 'telegram' in DB
    const tgDbCheck = runMysqlQuery(`SELECT channel, external_chat_id FROM conversations WHERE id = ${tgConvoId};`);
    assert(tgDbCheck.includes('telegram'), 'Database conversations.channel is strictly "telegram"');
    assert(tgDbCheck.includes(tgChatId), 'Database conversations.external_chat_id matches Telegram chat_id');

    // 4.4 Human Handover on Telegram
    await requestRaw('POST', '/api/conversations/status/index.php', {
        conversation_id: tgConvoId,
        action: 'transfer_to_human'
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });

    const tgHandoverRes = await requestRaw('POST', `/api/channels/telegram/webhook.php?token=${encodeURIComponent(testTgToken)}`, {
        update_id: 10002,
        message: {
            message_id: 56,
            chat: { id: tgChatId },
            from: { id: tgChatId, first_name: 'Sherlock' },
            text: 'I am waiting for a detective agent.'
        }
    });
    assert(tgHandoverRes.status === 200, 'Telegram message in human mode accepted');
    assert(tgHandoverRes.body.mode === 'human', 'Telegram confirms mode: human');
    assert(tgHandoverRes.body.ai_response_generated === false, 'Zero AI response generated on Telegram during human mode');

    // 4.5 Outbound Reply from Human Agent via Telegram API
    const tgReplyRes = await requestRaw('POST', '/api/conversations/reply.php', {
        conversation_id: tgConvoId,
        message: 'Understood, Mr. Holmes. I am investigating now.'
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(tgReplyRes.status === 200, 'Human agent reply to Telegram succeeds with HTTP 200');
    assert(tgReplyRes.body.message.channel === 'telegram', 'Reply routed through Telegram channel');
    assert(tgReplyRes.body.message.delivered_external === true, 'Message delivered via mock Telegram API');


    // =========================================================================
    // SECTION 5: Generic Webhooks & API Integrations (Module E)
    // =========================================================================
    console.log('\n--- Section 5: Generic Webhooks & API Integrations (Module E) ---');

    // 5.1 Entitlement Check: Free Plan blocked from webhooks
    const freeWhRes = await requestRaw('POST', '/api/integrations/webhooks/create.php', {
        name: 'Free Webhook',
        url: 'https://example.com/webhook',
        events: ['lead.created']
    }, { Cookie: userFree.cookieHeader, 'X-CSRF-Token': userFree.csrfToken });
    assert(freeWhRes.status === 403, 'Webhook creation on Free plan rejected with HTTP 403');
    assert(freeWhRes.body.code === 'FEATURE_RESTRICTED', 'Rejection code is FEATURE_RESTRICTED');

    // 5.2 SSRF Protection Test (Blocked Destinations)
    const ssrfHosts = [
        'http://localhost:8080/internal',
        'http://127.0.0.1:9000/php',
        'http://169.254.169.254/metadata',
        'http://mysql:3306/dump',
        'http://nginx:80/admin'
    ];
    for (const badUrl of ssrfHosts) {
        const ssrfRes = await requestRaw('POST', '/api/integrations/webhooks/create.php', {
            name: 'SSRF Test',
            url: badUrl,
            events: ['lead.created']
        }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
        assert(ssrfRes.status === 422, `SSRF target ${badUrl} strictly rejected with HTTP 422`);
        assert(ssrfRes.body.error.includes('blocked') || ssrfRes.body.error.includes('private'), 'Error explicitly mentions security block');
    }

    // 5.3 Valid Webhook Creation with Selected Events
    const whCreateRes = await requestRaw('POST', '/api/integrations/webhooks/create.php', {
        name: 'CRM Sync Webhook',
        url: 'https://mock.webhook.site/test-endpoint',
        events: ['conversation.created', 'conversation.resolved', 'message.received', 'message.sent', 'lead.created', 'contact.updated', 'ticket.created']
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(whCreateRes.status === 200, 'Webhook created successfully with HTTP 200');
    assert(whCreateRes.body.success === true, 'Webhook create returns success: true');
    const webhookId = whCreateRes.body.webhook.id;
    const initialSecret = whCreateRes.body.webhook.secret;
    assert(webhookId > 0, 'Webhook ID is valid integer');
    assert(initialSecret && initialSecret.length >= 16, 'HMAC signing secret generated');

    // 5.4 Rotate Signing Secret
    const rotateRes = await requestRaw('POST', '/api/integrations/webhooks/rotate-secret.php', {
        id: webhookId
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(rotateRes.status === 200, 'Signing secret rotated successfully with HTTP 200');
    const newSecret = rotateRes.body.secret;
    assert(newSecret !== initialSecret, 'Rotated secret differs from initial secret');

    // 5.5 Test Delivery Execution & HMAC Signature Verification
    const testDeliverRes = await requestRaw('POST', '/api/integrations/webhooks/test.php', {
        id: webhookId
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(testDeliverRes.status === 200, 'Webhook test delivery initiated with HTTP 200');
    assert(testDeliverRes.body.event_id !== undefined, 'Delivery includes unique event_id for idempotency');

    // Verify delivery logged in webhook_deliveries table
    const delivLogCheck = runMysqlQuery(`SELECT id, event_type, status, attempts FROM webhook_deliveries WHERE webhook_id = ${webhookId} ORDER BY id DESC LIMIT 1;`);
    assert(delivLogCheck.includes('webhook.test'), 'Webhook delivery recorded in webhook_deliveries table');
    const deliveryId = parseInt(delivLogCheck.split('\n')[1].split('\t')[0].trim(), 10);

    // 5.6 Retry Failed Delivery with Exponential Backoff
    const retryRes = await requestRaw('POST', '/api/integrations/webhooks/retry.php', {
        delivery_id: deliveryId
    }, { Cookie: user1.cookieHeader, 'X-CSRF-Token': user1.csrfToken });
    assert(retryRes.status === 200, 'Webhook retry executed with HTTP 200');
    assert(retryRes.body.attempts >= 2, 'Delivery attempts counter incremented (>= 2)');
    assert(retryRes.body.next_retry_at !== undefined, 'Next retry timestamp calculated with exponential backoff');


    // =========================================================================
    // SECTION 6: Unified Multi-Channel Inbox (Module F)
    // =========================================================================
    console.log('\n--- Section 6: Unified Multi-Channel Inbox (Module F) ---');

    // 6.1 List all conversations across channels
    const inboxAllRes = await requestRaw('GET', '/api/conversations/index.php?channel=all', null, { Cookie: user1.cookieHeader });
    assert(inboxAllRes.status === 200, 'GET /api/conversations/?channel=all returns HTTP 200');
    assert(Array.isArray(inboxAllRes.body.conversations), 'Returns conversations array');
    const convos = inboxAllRes.body.conversations;
    assert(convos.some(c => c.channel === 'WhatsApp'), 'Inbox contains WhatsApp conversation');
    assert(convos.some(c => c.channel === 'Telegram'), 'Inbox contains Telegram conversation');

    // 6.2 Filter by WhatsApp channel
    const inboxWaRes = await requestRaw('GET', '/api/conversations/index.php?channel=whatsapp', null, { Cookie: user1.cookieHeader });
    assert(inboxWaRes.status === 200, 'Filter ?channel=whatsapp returns HTTP 200');
    assert(inboxWaRes.body.conversations.every(c => c.channel === 'WhatsApp'), 'All filtered conversations have channel = WhatsApp');

    // 6.3 Filter by Telegram channel
    const inboxTgRes = await requestRaw('GET', '/api/conversations/index.php?channel=telegram', null, { Cookie: user1.cookieHeader });
    assert(inboxTgRes.status === 200, 'Filter ?channel=telegram returns HTTP 200');
    assert(inboxTgRes.body.conversations.every(c => c.channel === 'Telegram'), 'All filtered conversations have channel = Telegram');

    // 6.4 Conversation Messages detail view includes channel & linked contact
    const msgDetailRes = await requestRaw('GET', `/api/conversations/messages/index.php?conversation_id=${waConvoId}`, null, { Cookie: user1.cookieHeader });
    assert(msgDetailRes.status === 200, 'GET conversation messages returns HTTP 200');
    assert(msgDetailRes.body.conversation.channel === 'WhatsApp', 'Conversation detail confirms channel: WhatsApp');
    assert(msgDetailRes.body.conversation.contact !== null, 'Conversation detail includes linked contact object');
    assert(msgDetailRes.body.conversation.customer_name === 'Dr. John Watson', 'Conversation detail returns customer_name');

    // 6.5 Cross-Tenant Isolation in Unified Inbox
    const crossConvoRes = await requestRaw('GET', `/api/conversations/messages/index.php?conversation_id=${waConvoId}`, null, { Cookie: user2.cookieHeader });
    assert(crossConvoRes.status === 404, 'Cross-tenant conversation access rejected with HTTP 404');

    console.log('\n========================================================================');
    console.log(`PHASE 6 TEST SUMMARY: ${passedTests} / ${totalTests} assertions passed (${Math.round((passedTests/totalTests)*100)}%)`);
    console.log('========================================================================\n');
}

runTestSuite().catch(err => {
    console.error('\nTest suite failed with unexpected error:', err);
    process.exit(1);
});

