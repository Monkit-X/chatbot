/**
 * Phase 3 Automated Verification Suite — Customer Onboarding Wizard
 * 
 * Verifies all 17 specifications for Phase 3:
 *  1. Frontend Asset Availability (GET /onboarding/, CSS, JS)
 *  2. Unauthenticated Access Protection (HTTP 401)
 *  3. Session Integration (session.php includes onboarding_completed)
 *  4. Step 1: Business Details Collection & Validation
 *  5. Step 1: Custom Business Type Validation
 *  6. Step 1: Database Persistence (organization_onboarding & organizations.name)
 *  7. Step 2: AI Prompt Auto-Generation (step2-prompt.php)
 *  8. Step 2: Agent Configuration Persistence (step2.php)
 *  9. Step 2: Duplicate Bot Prevention on Revisit/Reload
 * 10. Step 3: Manual Text Knowledge Ingestion (Qdrant vectors)
 * 11. Step 3: Knowledge Sources Listing (knowledge-sources.php)
 * 12. Step 3: Knowledge Source Deletion (knowledge-source.php)
 * 13. Step 4: Widget Snippet Generation (public_key embedded)
 * 14. Step 4: Live Website Verification Failure Handling
 * 15. Step 4: Skip Website Step (Strictly does NOT mark verified/connected)
 * 16. Step 4: Live Preview SSE Chat Streaming (chat-stream.php)
 * 17. Step 5: Onboarding Completion & Multi-Tenant State Resume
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
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(data);
                } catch (_) {
                    json = data;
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

function runMysqlQuery(sql) {
    const escaped = sql.replace(/"/g, '\\"');
    const cmd = `docker exec ai-chatbot-mysql-1 mysql -u chatbot_user -pchatbot_password chatbot -e "${escaped}"`;
    return execSync(cmd, { encoding: 'utf8' });
}

async function createAndLoginTestUser(prefix) {
    const ts = Date.now() + '_' + Math.floor(Math.random() * 10000);
    const email = `${prefix}_${ts}@example.com`;
    const password = 'Password123!';
    const name = `Tester ${prefix}`;
    const orgName = `Org ${prefix} ${ts}`;

    const hash = execSync(`docker exec ai-chatbot-php-1 php -r "echo password_hash('${password}', PASSWORD_BCRYPT);"`, { encoding: 'utf8' }).trim();
    
    // Insert org with onboarding_completed = 0
    const orgSlug = `org-${prefix.toLowerCase()}-${ts}`;
    runMysqlQuery(`INSERT INTO organizations (name, slug, status, onboarding_completed, trial_used, created_at, updated_at) VALUES ('${orgName}', '${orgSlug}', 'active', 0, 0, NOW(), NOW());`);
    const orgIdRes = runMysqlQuery(`SELECT id FROM organizations WHERE slug = '${orgSlug}' LIMIT 1;`);
    const orgId = parseInt(orgIdRes.split('\n')[1].trim(), 10);

    // Insert user
    runMysqlQuery(`INSERT INTO users (name, email, password_hash, status, email_verified_at, created_at, updated_at) VALUES ('${name}', '${email}', '${hash}', 'active', NOW(), NOW(), NOW());`);
    const userIdRes = runMysqlQuery(`SELECT id FROM users WHERE email = '${email}' LIMIT 1;`);
    const userId = parseInt(userIdRes.split('\n')[1].trim(), 10);

    // Insert org member (Owner role 1)
    runMysqlQuery(`INSERT INTO organization_members (organization_id, user_id, role_id, created_at, updated_at) VALUES (${orgId}, ${userId}, 1, NOW(), NOW());`);

    // Insert Free plan subscription
    runMysqlQuery(`INSERT INTO organization_subscriptions (organization_id, plan_id, billing_cycle, status, current_period_start, current_period_end, created_at, updated_at) VALUES (${orgId}, 1, 'monthly', 'active', NOW(), DATE_ADD(NOW(), INTERVAL 1 YEAR), NOW(), NOW());`);

    // Insert Default Bot (simulate signup provision)
    const botSlug = `bot-${ts}`;
    runMysqlQuery(`INSERT INTO bots (organization_id, name, slug, status, system_prompt, welcome_message, widget_settings, created_at, updated_at) VALUES (${orgId}, 'Assistant ${prefix}', '${botSlug}', 'active', 'You are an AI assistant', 'Hello', '{}', NOW(), NOW());`);
    const botIdRes = runMysqlQuery(`SELECT id FROM bots WHERE slug = '${botSlug}' LIMIT 1;`);
    const botId = parseInt(botIdRes.split('\n')[1].trim(), 10);

    // Insert active API Key for the bot
    const apiKey = 'pk_live_' + ts + '_' + Math.random().toString(36).substring(2, 10);
    runMysqlQuery(`INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (${botId}, '${apiKey}', 'active', NOW());`);

    // Login via API to get session cookie and CSRF token
    const loginRes = await requestRaw('POST', '/api/auth/login.php', {
        email,
        password
    });

    if (loginRes.status !== 200 || !loginRes.body || !loginRes.body.success) {
        throw new Error(`Login failed for test user ${email}: ${JSON.stringify(loginRes.body)}`);
    }

    const sessionCookie = extractCookie(loginRes.cookies, 'monkitx_saas_session');
    const cookieHeader = `monkitx_saas_session=${sessionCookie}`;

    // Get CSRF Token from session endpoint
    const sessRes = await requestRaw('GET', '/api/auth/session.php', null, {
        Cookie: cookieHeader
    });
    const csrfToken = (sessRes.body && sessRes.body.csrf_token)
        ? sessRes.body.csrf_token
        : (sessRes.body && sessRes.body.user && sessRes.body.user.csrf_token ? sessRes.body.user.csrf_token : '');

    return {
        email,
        password,
        orgId,
        orgName,
        userId,
        botId,
        botSlug,
        apiKey,
        cookieHeader,
        csrfToken
    };
}

async function runPhase3Tests() {
    console.log('================================================================');
    console.log('MONK IT X — PHASE 3 ONBOARDING WIZARD COMPREHENSIVE TEST SUITE');
    console.log('================================================================\n');

    // -------------------------------------------------------------------------
    // TEST GROUP 1: FRONTEND ASSET AVAILABILITY & STRUCTURE
    // -------------------------------------------------------------------------
    console.log('--- TEST GROUP 1: Frontend Assets & Structure ---');

    const htmlRes = await requestRaw('GET', '/onboarding/');
    assert(htmlRes.status === 200, 'GET /onboarding/ returns HTTP 200');
    assert(htmlRes.rawText.includes('wizard-progress-card'), 'Onboarding HTML contains wizard progress card');
    assert(htmlRes.rawText.includes('step-pane-1') && htmlRes.rawText.includes('step-pane-5'), 'Onboarding HTML contains 5 step panes');
    assert(htmlRes.rawText.includes('business-name'), 'Onboarding HTML contains business-name input');
    assert(htmlRes.rawText.includes('work-type-grid'), 'Onboarding HTML contains work-type options grid');
    assert(htmlRes.rawText.includes('tab-btn-website') && htmlRes.rawText.includes('tab-btn-pdf'), 'Onboarding HTML contains knowledge tabs');
    assert(htmlRes.rawText.includes('chat-mockup-card'), 'Onboarding HTML contains live chat mockup card');
    assert(htmlRes.rawText.includes('summary-checklist'), 'Onboarding HTML contains summary checklist');

    const cssRes = await requestRaw('GET', '/onboarding/css/onboarding.css');
    assert(cssRes.status === 200, 'GET /onboarding/css/onboarding.css returns HTTP 200');
    assert(cssRes.rawText.includes('--brand-primary'), 'CSS defines brand theme variables');

    const jsRes = await requestRaw('GET', '/onboarding/js/onboarding.js');
    assert(jsRes.status === 200, 'GET /onboarding/js/onboarding.js returns HTTP 200');
    assert(jsRes.rawText.includes('chat-stream.php'), 'JS includes live chat SSE streaming logic');

    // -------------------------------------------------------------------------
    // TEST GROUP 2: SECURITY & SESSION VERIFICATION
    // -------------------------------------------------------------------------
    console.log('\n--- TEST GROUP 2: Security & Session Integration ---');

    const unauthRes = await requestRaw('GET', '/api/onboarding/state.php');
    assert(unauthRes.status === 401, 'Unauthenticated GET /api/onboarding/state.php rejected with HTTP 401');

    const unauthPost = await requestRaw('POST', '/api/onboarding/step1.php', { business_name: 'Hacker Inc' });
    assert(unauthPost.status === 401, 'Unauthenticated POST /api/onboarding/step1.php rejected with HTTP 401');

    // Create test user and verify session returns onboarding_completed
    const testUser = await createAndLoginTestUser('onb');
    const sessRes = await requestRaw('GET', '/api/auth/session.php', null, {
        Cookie: testUser.cookieHeader
    });
    assert(sessRes.status === 200, 'Authenticated session returns HTTP 200');
    assert(sessRes.body.organization && sessRes.body.organization.onboarding_completed === false,
        'Session response accurately reflects initial onboarding_completed = false');

    // -------------------------------------------------------------------------
    // TEST GROUP 3: INITIAL ONBOARDING STATE HYDRATION
    // -------------------------------------------------------------------------
    console.log('\n--- TEST GROUP 3: State Hydration & Default Agent Link ---');

    const stateRes = await requestRaw('GET', '/api/onboarding/state.php', null, {
        Cookie: testUser.cookieHeader
    });
    assert(stateRes.status === 200 && stateRes.body.success === true, 'GET /api/onboarding/state.php returns success');
    const stateData = stateRes.body.data;
    assert(stateData.current_step === 1, 'Initial onboarding current_step defaults to 1');
    assert(stateData.is_completed === false, 'Initial is_completed is false');
    assert(stateData.agent && stateData.agent.id === testUser.botId, 'Existing default bot auto-linked to onboarding record');
    assert(stateData.agent.api_key && stateData.agent.api_key.startsWith('pk_live_'), 'Valid active API key returned for agent');
    assert(stateData.website && stateData.website.embed_snippet.includes(stateData.agent.api_key),
        'Widget snippet dynamically embeds the agent active API key');

    // -------------------------------------------------------------------------
    // TEST GROUP 4: STEP 1 — BUSINESS DETAILS VALIDATION & PERSISTENCE
    // -------------------------------------------------------------------------
    console.log('\n--- TEST GROUP 4: Step 1 Business Details & Validation ---');

    // Empty business name rejection
    const emptyNameRes = await requestRaw('POST', '/api/onboarding/step1.php', {
        business_name: '',
        business_type: 'ecommerce'
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(emptyNameRes.status === 422, 'Empty business name rejected with HTTP 422');

    // Business type 'other' without custom name rejection
    const emptyCustomRes = await requestRaw('POST', '/api/onboarding/step1.php', {
        business_name: 'Starlight Medical',
        business_type: 'other',
        business_type_custom: ''
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(emptyCustomRes.status === 422, 'Type "other" without custom type rejected with HTTP 422');

    // Valid Step 1 submission
    const step1Res = await requestRaw('POST', '/api/onboarding/step1.php', {
        business_name: 'Apex Global Logistics',
        business_type: 'other',
        business_type_custom: 'Freight & Courier'
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(step1Res.status === 200 && step1Res.body.success === true, 'Valid Step 1 saved successfully');
    assert(step1Res.body.data.current_step >= 2, 'Current step progressed to at least 2');

    // Verify DB update
    const dbOrgName = runMysqlQuery(`SELECT name FROM organizations WHERE id = ${testUser.orgId};`).split('\n')[1].trim();
    assert(dbOrgName === 'Apex Global Logistics', 'organizations.name updated to "Apex Global Logistics"');

    // -------------------------------------------------------------------------
    // TEST GROUP 5: STEP 2 — AI PROMPT GENERATION & AGENT CONFIGURATION
    // -------------------------------------------------------------------------
    console.log('\n--- TEST GROUP 5: Step 2 Prompt Generation & Duplicate Bot Prevention ---');

    // Prompt auto-generation endpoint
    const promptRes = await requestRaw('POST', '/api/onboarding/step2-prompt.php', {
        business_name: 'Apex Global Logistics',
        business_type: 'other',
        work_type: 'Lead Generation'
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(promptRes.status === 200 && promptRes.body.success === true, 'POST /api/onboarding/step2-prompt.php returns success');
    const generatedPrompt = promptRes.body.data.system_prompt || promptRes.body.data.prompt;
    assert(generatedPrompt.includes('Apex Global Logistics'), 'Generated prompt incorporates business name');
    assert(generatedPrompt.includes('Lead Generation'), 'Generated prompt incorporates selected work type');

    // Check bot count before Step 2 save
    const countBefore = parseInt(runMysqlQuery(`SELECT COUNT(*) FROM bots WHERE organization_id = ${testUser.orgId};`).split('\n')[1].trim(), 10);
    assert(countBefore === 1, 'Initial bot count for organization is 1');

    // Save Step 2
    const step2Res1 = await requestRaw('POST', '/api/onboarding/step2.php', {
        agent_name: 'Apex Dispatcher AI',
        agent_work_type: 'Lead Generation',
        system_prompt: generatedPrompt,
        welcome_message: 'Welcome to Apex Global Logistics! How can we assist your shipment today?'
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(step2Res1.status === 200 && step2Res1.body.success === true, 'Step 2 saved successfully');

    // Re-save Step 2 multiple times (simulate step revisit / page reload)
    const step2Res2 = await requestRaw('POST', '/api/onboarding/step2.php', {
        agent_name: 'Apex Dispatcher AI v2',
        agent_work_type: 'Customer Support',
        system_prompt: generatedPrompt + ' Updated behavior rules.',
        welcome_message: 'Hi there!'
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(step2Res2.status === 200, 'Re-saving Step 2 succeeds without error');

    // CRITICAL: Verify NO duplicate bots were created
    const countAfter = parseInt(runMysqlQuery(`SELECT COUNT(*) FROM bots WHERE organization_id = ${testUser.orgId};`).split('\n')[1].trim(), 10);
    assert(countAfter === 1, `Bot count remained exactly 1 after repeated saves (no duplicates created: count=${countAfter})`);

    const botName = runMysqlQuery(`SELECT name FROM bots WHERE id = ${testUser.botId};`).split('\n')[1].trim();
    assert(botName === 'Apex Dispatcher AI v2', 'Existing bot record updated in-place with new name');

    // -------------------------------------------------------------------------
    // TEST GROUP 6: STEP 3 — KNOWLEDGE INGESTION & MANAGEMENT
    // -------------------------------------------------------------------------
    console.log('\n--- TEST GROUP 6: Step 3 Knowledge Ingestion & Management ---');

    // Reject short manual text
    const shortTextRes = await requestRaw('POST', '/api/onboarding/step3-manual.php', {
        bot_id: testUser.botId,
        title: 'Policy',
        content: 'Too short'
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(shortTextRes.status === 422, 'Manual text < 20 characters rejected with HTTP 422');

    // Ingest valid manual text
    const validText = 'Apex Global Logistics operates daily express freight between Mumbai, Delhi, Bengaluru and Chennai. Standard delivery time is 24 to 48 hours. Hazardous materials require DG certification. Call dispatch at +91-9876543210.';
    const manualRes = await requestRaw('POST', '/api/onboarding/step3-manual.php', {
        bot_id: testUser.botId,
        title: 'Express Freight Shipping Terms',
        content: validText
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    if (!manualRes.body || !manualRes.body.success) {
        console.error('DEBUG manualRes:', manualRes);
    }
    assert(manualRes.status === 200 && manualRes.body && manualRes.body.success === true, 'Manual knowledge indexed successfully');
    const docId1 = manualRes.body.document_id;
    assert(docId1 > 0, `Knowledge document created with ID ${docId1}`);
    assert(manualRes.body.status === 'INDEXED', 'Document status is INDEXED');

    // Add a second knowledge source
    const manualRes2 = await requestRaw('POST', '/api/onboarding/step3-manual.php', {
        bot_id: testUser.botId,
        title: 'Customer Refund and Insurance Coverage Policy',
        content: 'All express shipments include complimentary transit loss insurance up to INR 50,000. Claims must be submitted within 7 business days of delivery with official bill of lading.'
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(manualRes2.status === 200 && manualRes2.body.success === true, 'Second knowledge source indexed');
    const docId2 = manualRes2.body.document_id;

    // List knowledge sources
    const listRes = await requestRaw('GET', `/api/onboarding/knowledge-sources.php?bot_id=${testUser.botId}`, null, {
        Cookie: testUser.cookieHeader
    });
    assert(listRes.status === 200 && listRes.body.success === true, 'GET knowledge-sources returns HTTP 200');
    assert(Array.isArray(listRes.body.sources) && listRes.body.sources.length >= 2,
        `Knowledge sources list returns ${listRes.body.sources.length} sources (>= 2)`);

    // Delete one knowledge source
    const delRes = await requestRaw('DELETE', '/api/onboarding/knowledge-source.php', {
        bot_id: testUser.botId,
        document_id: docId2
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(delRes.status === 200 && delRes.body.success === true, `Deleted knowledge source document ID ${docId2}`);

    // Verify deletion in DB
    const docCount = parseInt(runMysqlQuery(`SELECT COUNT(*) FROM documents WHERE id = ${docId2};`).split('\n')[1].trim(), 10);
    assert(docCount === 0, 'Document record permanently removed from database');

    // -------------------------------------------------------------------------
    // TEST GROUP 7: STEP 4 — TEST & CONNECT (VERIFICATION & SKIPPING)
    // -------------------------------------------------------------------------
    console.log('\n--- TEST GROUP 7: Step 4 Website Verification & Skip Logic ---');

    // Verify invalid / unreachable website gracefully fails without crash
    const invalidVerifyRes = await requestRaw('POST', '/api/onboarding/verify-website.php', {
        bot_id: testUser.botId,
        website_url: 'https://non-existent-domain-123456789xyz.org'
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(invalidVerifyRes.status === 422 || invalidVerifyRes.status === 200, 'Unreachable website verification handled gracefully');
    assert(invalidVerifyRes.body.success === false && invalidVerifyRes.body.verified === false,
        'Unreachable website correctly flagged as not verified (verified = false)');

    // Verify website_connected remains 0 after failed verification
    const dbConnected = parseInt(runMysqlQuery(`SELECT website_connected FROM organization_onboarding WHERE organization_id = ${testUser.orgId};`).split('\n')[1].trim(), 10);
    assert(dbConnected === 0, 'website_connected remains 0 in organization_onboarding');

    // Test Skip Website Connection
    const skipRes = await requestRaw('POST', '/api/onboarding/skip-website.php', {
        url: 'https://apexlogistics.com'
    }, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(skipRes.status === 200 && skipRes.body.success === true, 'Skip website step returns success');

    // CRITICAL: Verify skip strictly does NOT mark verified or connected
    const skipDb = runMysqlQuery(`SELECT website_connected, website_skipped, current_step FROM organization_onboarding WHERE organization_id = ${testUser.orgId};`).split('\n')[1].trim().split('\t');
    const [wConnected, wSkipped, cStep] = skipDb.map(Number);
    assert(wConnected === 0, 'Skipping website STRICTLY leaves website_connected = 0');
    assert(wSkipped === 1, 'Skipping website sets website_skipped = 1');
    assert(cStep >= 5, 'Skipping website progresses current_step to 5');

    // -------------------------------------------------------------------------
    // TEST GROUP 8: LIVE CHAT PREVIEW VIA SSE
    // -------------------------------------------------------------------------
    console.log('\n--- TEST GROUP 8: Step 4 Live Chat Preview via SSE ---');

    // Test chat-stream.php with bot's active API key
    const chatStreamRes = await new Promise((resolve, reject) => {
        const postData = JSON.stringify({
            api_key: testUser.apiKey,
            message: 'Hello, what is your standard delivery time?',
            session_id: 'onb_test_preview_1'
        });

        const req = http.request(new URL('/api/chat-stream.php', BASE_URL), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'text/event-stream',
                'Content-Length': Buffer.byteLength(postData)
            }
        }, (res) => {
            let streamData = '';
            res.on('data', chunk => {
                streamData += chunk;
                // Once we have received tokens or done event, close connection
                if (streamData.includes('"type":"token"') || streamData.includes('"type":"done"') || streamData.includes('"type":"status"')) {
                    req.destroy();
                    resolve({
                        status: res.statusCode,
                        headers: res.headers,
                        streamData
                    });
                }
            });
            res.on('end', () => {
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    streamData
                });
            });
        });

        req.on('error', (err) => {
            // If destroyed after reading, it's fine
            if (err.code === 'ECONNRESET') return;
            reject(err);
        });

        req.write(postData);
        req.end();
    });

    assert(chatStreamRes.status === 200, 'POST /api/chat-stream.php returns HTTP 200');
    assert(chatStreamRes.headers['content-type'] && chatStreamRes.headers['content-type'].includes('text/event-stream'),
        'Chat response header contains Content-Type: text/event-stream');
    assert(chatStreamRes.streamData.includes('data:'), 'SSE stream delivers data events');

    // -------------------------------------------------------------------------
    // TEST GROUP 9: STEP 5 — ONBOARDING COMPLETION & STATE RESUME
    // -------------------------------------------------------------------------
    console.log('\n--- TEST GROUP 9: Step 5 Completion & Resume Persistence ---');

    // Complete Onboarding API
    const completeRes = await requestRaw('POST', '/api/onboarding/complete.php', {}, {
        Cookie: testUser.cookieHeader,
        'X-CSRF-Token': testUser.csrfToken
    });
    assert(completeRes.status === 200 && completeRes.body.success === true, 'POST /api/onboarding/complete.php succeeds');
    assert(completeRes.body.redirect === '/dashboard/', 'Completion returns redirect to /dashboard/');

    // Verify DB records
    const onbCompleted = parseInt(runMysqlQuery(`SELECT is_completed FROM organization_onboarding WHERE organization_id = ${testUser.orgId};`).split('\n')[1].trim(), 10);
    assert(onbCompleted === 1, 'organization_onboarding.is_completed = 1');

    const orgCompleted = parseInt(runMysqlQuery(`SELECT onboarding_completed FROM organizations WHERE id = ${testUser.orgId};`).split('\n')[1].trim(), 10);
    assert(orgCompleted === 1, 'organizations.onboarding_completed = 1');

    // Verify Session Endpoint now reports onboarding_completed = true
    const updatedSess = await requestRaw('GET', '/api/auth/session.php', null, {
        Cookie: testUser.cookieHeader
    });
    assert(updatedSess.body.organization.onboarding_completed === true,
        'session.php reflects onboarding_completed = true after completion');

    // Verify State Resume
    const resumedState = await requestRaw('GET', '/api/onboarding/state.php', null, {
        Cookie: testUser.cookieHeader
    });
    assert(resumedState.body.data.is_completed === true, 'Resumed state reports is_completed = true');
    assert(resumedState.body.data.business_name === 'Apex Global Logistics', 'Resumed state preserves business name');
    assert(resumedState.body.data.knowledge_count >= 1, 'Resumed state preserves indexed knowledge count');

    // -------------------------------------------------------------------------
    // TEST GROUP 10: MULTI-TENANT ISOLATION
    // -------------------------------------------------------------------------
    console.log('\n--- TEST GROUP 10: Multi-Tenant Isolation ---');

    // Create a second isolated user and organization
    const testUser2 = await createAndLoginTestUser('tenant2');

    // User 2 fetches onboarding state
    const user2State = await requestRaw('GET', '/api/onboarding/state.php', null, {
        Cookie: testUser2.cookieHeader
    });
    assert(user2State.body.data.organization_id === testUser2.orgId, 'User 2 receives their own organization state');
    assert(user2State.body.data.business_name !== 'Apex Global Logistics', 'User 2 cannot see User 1 business name');
    assert(user2State.body.data.agent.id === testUser2.botId, 'User 2 is linked to their own bot');

    // User 2 cannot access or delete User 1 knowledge source
    const crossDeleteRes = await requestRaw('DELETE', '/api/onboarding/knowledge-source.php', {
        bot_id: testUser.botId,
        document_id: docId1
    }, {
        Cookie: testUser2.cookieHeader,
        'X-CSRF-Token': testUser2.csrfToken
    });
    assert(crossDeleteRes.status === 403 || crossDeleteRes.status === 422 || crossDeleteRes.body.success === false,
        'Cross-tenant deletion of User 1 knowledge source by User 2 is rejected');

    const docStillExists = parseInt(runMysqlQuery(`SELECT COUNT(*) FROM documents WHERE id = ${docId1};`).split('\n')[1].trim(), 10);
    assert(docStillExists === 1, 'User 1 document remains untouched and secure');

    // -------------------------------------------------------------------------
    // TEST GROUP 11: SIGNUP & ONBOARDING ROUTING SEAMLESSNESS
    // -------------------------------------------------------------------------
    console.log('\n--- TEST GROUP 11: Signup Routing Integration ---');

    // Perform fresh self-serve signup and verify redirect is /onboarding/
    const freshEmail = `fresh_onb_${Date.now()}@example.com`;
    const signupRes = await requestRaw('POST', '/api/auth/signup.php', {
        name: 'New Founder',
        email: freshEmail,
        organization_name: 'Fresh Ventures',
        password: 'Password123!'
    });
    assert(signupRes.status === 201 && signupRes.body.success === true, 'Self-serve registration succeeds');

    if (signupRes.body.verification_required) {
        let otpCode = signupRes.body.mock_otp;
        if (!otpCode) {
            const out = runMysqlQuery(`SELECT otp_code FROM email_verifications WHERE email='${freshEmail}' AND used_at IS NULL ORDER BY id DESC LIMIT 1;`).trim();
            const lines = out.split('\n');
            if (lines.length > 1) otpCode = lines[1].trim();
        }

        const verifyRes = await requestRaw('POST', '/api/auth/verify-otp.php', {
            email: freshEmail,
            otp_code: otpCode,
            type: 'signup_otp'
        });

        assert(verifyRes.status === 200 && verifyRes.body.success === true, 'Email verification succeeds');
        assert(verifyRes.body.redirect === '/' || verifyRes.body.redirect === '/onboarding/',
            'Email verification returns valid post-auth redirect target');
    } else {
        assert(signupRes.body.redirect === '/onboarding/',
            'Self-serve signup returns redirect to /onboarding/ for seamless onboarding flow');
    }

    // -------------------------------------------------------------------------
    // SUMMARY
    // -------------------------------------------------------------------------
    console.log('\n================================================================');
    console.log(`PHASE 3 VERIFICATION COMPLETE: ${passedTests} of ${totalTests} assertions passed.`);
    console.log('================================================================');
}

runPhase3Tests().catch((err) => {
    console.error('\n[FATAL ERROR IN TEST SUITE]:', err);
    process.exit(1);
});
