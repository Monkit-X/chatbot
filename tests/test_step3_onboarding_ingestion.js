/**
 * Step 3 Automated Verification Suite — Customer Onboarding Experience & Knowledge Ingestion
 *
 * Tests real runtime (PHP + MySQL + Nginx + Qdrant + Ollama nomic-embed-text + qwen3:0.6b)
 * plus security/validation edge cases (SSRF, spoofed/corrupt PDF, oversized file, CSRF,
 * multi-tenant isolation, duplicate submission prevention, completion guards, and trial expiry).
 */

const http = require('http');
const fs = require('fs');
const path = require('path');
const { execSync } = require('child_process');

const BASE_URL = 'http://localhost:8080';
const QDRANT_URL = 'http://localhost:6333';

let totalTests = 0;
let passedTests = 0;

function assert(condition, message, detail = '') {
    totalTests++;
    if (condition) {
        passedTests++;
        console.log(`  [PASS] #${totalTests}: ${message}`);
    } else {
        console.error(`  [FAIL] #${totalTests}: ${message}${detail ? ' -> ' + detail : ''}`);
        throw new Error(`Assertion failed (#${totalTests}): ${message}${detail ? ' (' + detail + ')' : ''}`);
    }
}

function requestRaw(method, pathUrl, body = null, headers = {}, customBase = BASE_URL) {
    return new Promise((resolve, reject) => {
        const url = new URL(pathUrl, customBase);
        const reqHeaders = { ...headers };
        let bodyBuffer = null;

        if (Buffer.isBuffer(body)) {
            bodyBuffer = body;
            reqHeaders['Content-Length'] = bodyBuffer.length;
        } else if (body !== null && body !== undefined) {
            const bodyStr = typeof body === 'string' ? body : JSON.stringify(body);
            if (!reqHeaders['Content-Type']) {
                reqHeaders['Content-Type'] = 'application/json';
            }
            bodyBuffer = Buffer.from(bodyStr, 'utf8');
            reqHeaders['Content-Length'] = bodyBuffer.length;
        }

        const req = http.request(url, { method, headers: reqHeaders, timeout: 90000 }, (res) => {
            const chunks = [];
            res.on('data', (c) => chunks.push(c));
            res.on('end', () => {
                const rawText = Buffer.concat(chunks).toString('utf8');
                let json = null;
                try {
                    json = JSON.parse(rawText);
                } catch (_) {
                    json = rawText;
                }
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    cookies: res.headers['set-cookie'] || [],
                    body: json,
                    rawText
                });
            });
        });

        req.on('timeout', () => req.destroy(new Error(`Request timeout on ${method} ${pathUrl}`)));
        req.on('error', reject);
        if (bodyBuffer) req.write(bodyBuffer);
        req.end();
    });
}

function buildMultipartBody(fields, files) {
    const boundary = '----Step3Boundary' + Math.random().toString(16).slice(2);
    const parts = [];

    for (const [name, value] of Object.entries(fields || {})) {
        parts.push(Buffer.from(
            `--${boundary}\r\nContent-Disposition: form-data; name="${name}"\r\n\r\n${value}\r\n`,
            'utf8'
        ));
    }

    for (const file of (files || [])) {
        parts.push(Buffer.from(
            `--${boundary}\r\nContent-Disposition: form-data; name="${file.field}"; filename="${file.filename}"\r\nContent-Type: ${file.contentType || 'application/octet-stream'}\r\n\r\n`,
            'utf8'
        ));
        parts.push(Buffer.isBuffer(file.content) ? file.content : Buffer.from(String(file.content), 'utf8'));
        parts.push(Buffer.from('\r\n', 'utf8'));
    }

    parts.push(Buffer.from(`--${boundary}--\r\n`, 'utf8'));
    return {
        boundary,
        buffer: Buffer.concat(parts)
    };
}

function buildMinimalValidPdf(textLine) {
    const safeText = String(textLine).replace(/[()\\]/g, '\\$&');
    const streamContent = `BT\n/F1 12 Tf\n72 720 Td\n(${safeText}) Tj\nET\n`;
    const objs = [
        '1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n',
        '2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n',
        '3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>\nendobj\n',
        '4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n',
        `5 0 obj\n<< /Length ${Buffer.byteLength(streamContent, 'utf8')} >>\nstream\n${streamContent}endstream\nendobj\n`
    ];

    let pdf = '%PDF-1.4\n';
    const offsets = [0];
    for (const obj of objs) {
        offsets.push(Buffer.byteLength(pdf, 'utf8'));
        pdf += obj;
    }
    const xrefPos = Buffer.byteLength(pdf, 'utf8');
    pdf += `xref\n0 ${objs.length + 1}\n0000000000 65535 f \n`;
    for (let i = 1; i <= objs.length; i++) {
        pdf += String(offsets[i]).padStart(10, '0') + ' 00000 n \n';
    }
    pdf += `trailer\n<< /Size ${objs.length + 1} /Root 1 0 R >>\nstartxref\n${xrefPos}\n%%EOF\n`;
    return Buffer.from(pdf, 'utf8');
}

function extractCookie(cookies, name) {
    if (!cookies) return '';
    for (const c of cookies) {
        const pair = c.split(';')[0].trim();
        if (pair.startsWith(name + '=')) {
            return pair;
        }
    }
    return '';
}

function queryDb(sql) {
    const oneLine = sql.replace(/\r?\n/g, ' ').replace(/\s+/g, ' ').trim();
    const escaped = oneLine.replace(/"/g, '\\"');
    const cmd = `docker exec -e MYSQL_PWD=chatbot_password ai-chatbot-mysql-1 mysql -u chatbot_user chatbot -N -e "${escaped}"`;
    for (let attempt = 0; attempt < 3; attempt++) {
        try {
            return execSync(cmd).toString().trim();
        } catch (err) {
            if (attempt === 2) throw err;
            execSync('powershell -Command "Start-Sleep -Milliseconds 600"');
        }
    }
}

async function createVerifiedCustomer(email, name, orgName) {
    const signupRes = await requestRaw('POST', '/api/auth/signup.php', {
        name,
        email,
        password: 'Password123!',
        organization_name: orgName
    });
    if (signupRes.status !== 200 && signupRes.status !== 201) {
        throw new Error(`Signup failed (${signupRes.status}): ${signupRes.rawText}`);
    }
    let otpCode = signupRes.body && signupRes.body.mock_otp ? signupRes.body.mock_otp : null;
    if (!otpCode) {
        otpCode = queryDb(`SELECT otp_code FROM email_verifications WHERE email = '${email}' ORDER BY id DESC LIMIT 1`);
    }
    const verifyRes = await requestRaw('POST', '/api/auth/verify-otp.php', {
        email,
        otp_code: otpCode,
        type: 'signup_otp'
    });
    const cookie = extractCookie(verifyRes.cookies, 'monkitx_saas_session')
        || extractCookie(verifyRes.cookies, 'saas_session')
        || extractCookie(verifyRes.cookies, 'PHPSESSID');
    const sessionRes = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: cookie });
    return {
        email,
        cookie,
        user: sessionRes.body ? sessionRes.body.user : null,
        organization: sessionRes.body ? sessionRes.body.organization : null,
        csrfToken: sessionRes.body ? sessionRes.body.csrf_token : ''
    };
}

async function activateTrial(customer) {
    const res = await requestRaw('POST', '/api/billing/trial.php', {}, {
        Cookie: customer.cookie,
        'X-CSRF-Token': customer.csrfToken
    });
    if (res.status !== 200 || !res.body || !res.body.success) {
        throw new Error(`Trial activation failed: ${res.status} ${res.rawText}`);
    }
}

async function cleanupOrgData(orgIds, emails, botIds) {
    for (const botId of botIds) {
        if (!botId) continue;
        try {
            await requestRaw('POST', '/collections/chatbot_knowledge/points/delete?wait=true', {
                filter: {
                    must: [{ key: 'bot_id', match: { value: Number(botId) } }]
                }
            }, {}, QDRANT_URL);
        } catch (_) {}
    }

    for (const orgId of orgIds) {
        if (!orgId) continue;
        try {
            queryDb(`DELETE FROM messages WHERE conversation_id IN (SELECT id FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${orgId}))`);
            queryDb(`DELETE FROM conversations WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${orgId})`);
            queryDb(`DELETE FROM bot_domains WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${orgId})`);
            queryDb(`DELETE FROM documents WHERE bot_id IN (SELECT id FROM bots WHERE organization_id = ${orgId})`);
            queryDb(`DELETE FROM bots WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM organization_onboarding WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM organization_settings WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM organization_subscriptions WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM organization_members WHERE organization_id = ${orgId}`);
            queryDb(`DELETE FROM organizations WHERE id = ${orgId}`);
        } catch (err) {
            console.warn('Cleanup warning for org', orgId, err.message);
        }
    }

    for (const email of emails) {
        if (!email) continue;
        try {
            queryDb(`DELETE FROM email_verifications WHERE email = '${email}'`);
            queryDb(`DELETE FROM users WHERE email = '${email}'`);
        } catch (_) {}
    }
}

async function runSuite() {
    console.log('========================================================================');
    console.log('STEP 3 — CUSTOMER ONBOARDING & KNOWLEDGE INGESTION VERIFICATION');
    console.log('========================================================================\n');

    const ts = Date.now();
    const orgIds = [];
    const emails = [];
    const botIds = [];

    try {
        // =====================================================================
        // MODULE A: Auth, Subscription Gating & CSRF Protection
        // =====================================================================
        console.log('--- MODULE A: Auth, Subscription Gating & CSRF ---');
        const unauthState = await requestRaw('GET', '/api/onboarding/state.php');
        assert(unauthState.status === 401, 'Unauthenticated GET /api/onboarding/state.php returns HTTP 401');

        const custA = await createVerifiedCustomer(
            `step3_a_${ts}@example.com`,
            `Step3 User A ${ts}`,
            `Step3 Org A ${ts}`
        );
        emails.push(custA.email);
        orgIds.push(custA.organization.id);

        const noPlanState = await requestRaw('GET', '/api/onboarding/state.php', null, { Cookie: custA.cookie });
        assert(
            noPlanState.status === 403 && noPlanState.body && noPlanState.body.code === 'SUBSCRIPTION_REQUIRED',
            'Customer without active plan blocked from /api/onboarding/state.php (HTTP 403 SUBSCRIPTION_REQUIRED)'
        );

        await activateTrial(custA);

        const noCsrfStep1 = await requestRaw('POST', '/api/onboarding/step1.php', {
            business_name: 'CSRF Fail Co',
            business_type: 'saas'
        }, { Cookie: custA.cookie });
        assert(noCsrfStep1.status === 403, 'POST /api/onboarding/step1.php without CSRF token returns HTTP 403');

        // =====================================================================
        // MODULE B: Step 1 — Business Info Validation & Persistence
        // =====================================================================
        console.log('\n--- MODULE B: Business Info Validation & Persistence ---');
        const badUrlRes = await requestRaw('POST', '/api/onboarding/step1.php', {
            business_name: 'Acme Cloud Corp',
            business_type: 'saas',
            business_website: 'ftp://invalid.local'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(badUrlRes.status === 422, 'Invalid website protocol rejected with HTTP 422');

        const badEmailRes = await requestRaw('POST', '/api/onboarding/step1.php', {
            business_name: 'Acme Cloud Corp',
            business_type: 'saas',
            support_email: 'not-an-email'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(badEmailRes.status === 422, 'Invalid business support_email rejected with HTTP 422');

        const step1Res = await requestRaw('POST', '/api/onboarding/step1.php', {
            business_name: 'Acme Cloud Corp',
            business_type: 'other',
            business_type_custom: 'B2B Cloud Infrastructure',
            business_website: 'https://example.com',
            business_description: 'Enterprise managed cloud backup and disaster recovery platform.',
            business_language: 'English',
            support_email: 'help@example.com'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(step1Res.status === 200 && step1Res.body && step1Res.body.success, 'Valid Step 1 saves cleanly');

        const reloadedState1 = await requestRaw('GET', '/api/onboarding/state.php', null, { Cookie: custA.cookie });
        const d1 = reloadedState1.body && reloadedState1.body.data;
        assert(
            d1 &&
            d1.business_name === 'Acme Cloud Corp' &&
            d1.business_type === 'other' &&
            d1.business_type_custom === 'B2B Cloud Infrastructure' &&
            d1.business_website === 'https://example.com' &&
            d1.business_description.includes('managed cloud backup') &&
            d1.business_language === 'English' &&
            d1.support_email === 'help@example.com',
            'All Step 1 fields persist and restore cleanly via /api/onboarding/state.php'
        );

        const orgCountAfterStep1 = parseInt(queryDb(`SELECT COUNT(*) FROM organizations WHERE id = ${custA.organization.id}`), 10);
        assert(orgCountAfterStep1 === 1, 'No duplicate organizations created on Step 1 save');

        // =====================================================================
        // MODULE C: Step 2 — AI Agent Creation & Duplicate Prevention
        // =====================================================================
        console.log('\n--- MODULE C: AI Agent Configuration & Concurrency Safety ---');
        const promptGenRes = await requestRaw('POST', '/api/onboarding/step2-prompt.php', {
            business_name: 'Acme Cloud Corp',
            business_type: 'saas',
            work_type: 'Customer Support',
            business_description: 'Enterprise managed cloud backup platform.',
            language: 'English'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(
            promptGenRes.status === 200 &&
            promptGenRes.body &&
            promptGenRes.body.data &&
            promptGenRes.body.data.prompt.includes('Acme Cloud Corp'),
            'AI prompt generator uses business name and description'
        );

        const emptyAgentRes = await requestRaw('POST', '/api/onboarding/step2.php', {
            agent_name: '',
            system_prompt: 'Helpful assistant'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(emptyAgentRes.status === 422, 'Missing agent_name rejected with HTTP 422');

        const step2Body = {
            organization_id: 999999, // spoof attempt
            agent_name: 'Acme Assistant',
            agent_work_type: 'Customer Support',
            system_prompt: 'You are Acme Assistant. Only answer from provided Acme Cloud Corp documentation. If unknown, clearly say you do not have that information.',
            welcome_message: 'Welcome to Acme Cloud Support! How can I help?',
            language: 'English',
            model: 'qwen3:0.6b'
        };

        // Fire two concurrent saves to verify lock-based duplicate prevention
        const [s2a, s2b] = await Promise.all([
            requestRaw('POST', '/api/onboarding/step2.php', step2Body, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken }),
            requestRaw('POST', '/api/onboarding/step2.php', step2Body, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken })
        ]);
        assert(s2a.status === 200 && s2b.status === 200, 'Concurrent Step 2 submissions succeed safely');

        const botRowsCount = parseInt(queryDb(`SELECT COUNT(*) FROM bots WHERE organization_id = ${custA.organization.id}`), 10);
        assert(botRowsCount === 1, `Concurrent Step 2 saves produced exactly 1 bot row (got ${botRowsCount})`);

        const botAId = s2a.body.data.agent.id;
        const botAKey = s2a.body.data.agent.api_key;
        botIds.push(botAId);

        assert(
            parseInt(s2a.body.data.agent.id, 10) > 0 &&
            s2a.body.data.agent.model === 'qwen3:0.6b' &&
            s2a.body.data.agent.language === 'English',
            'Agent saves model, language, and public api_key cleanly'
        );

        const botOrgCheck = parseInt(queryDb(`SELECT organization_id FROM bots WHERE id = ${botAId}`), 10);
        assert(botOrgCheck === custA.organization.id, 'Spoofed organization_id ignored; bot belongs strictly to session org');

        // Verify Step 5 completion guard BEFORE adding knowledge
        const earlyCompleteRes = await requestRaw('POST', '/api/onboarding/complete.php', {}, {
            Cookie: custA.cookie,
            'X-CSRF-Token': custA.csrfToken
        });
        assert(earlyCompleteRes.status === 422, 'complete.php blocks onboarding completion when 0 indexed knowledge sources exist');

        // =====================================================================
        // MODULE D: Step 3 — Knowledge Validation, Security & Ingestion
        // =====================================================================
        console.log('\n--- MODULE D: Knowledge Validation, SSRF & Real Ingestion ---');

        const shortManualRes = await requestRaw('POST', '/api/onboarding/step3-manual.php', {
            bot_id: botAId,
            title: 'Too Short',
            content: 'Too short'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(shortManualRes.status === 422, 'Manual text under 20 chars rejected (HTTP 422)');

        const longManualContent = 'A'.repeat(200005);
        const longManualRes = await requestRaw('POST', '/api/onboarding/step3-manual.php', {
            bot_id: botAId,
            title: 'Too Long',
            content: longManualContent
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(longManualRes.status === 422, 'Manual text over 200,000 chars rejected (HTTP 422)');

        // SSRF Checks on crawl endpoint
        const ssrfLocal = await requestRaw('POST', '/api/knowledge/crawl.php', {
            bot_id: botAId,
            url: 'http://127.0.0.1:8080/api/auth/session.php'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(ssrfLocal.status === 400 || ssrfLocal.status === 422, 'Crawler blocks loopback 127.0.0.1 (SSRF)');

        const ssrfMeta = await requestRaw('POST', '/api/knowledge/crawl.php', {
            bot_id: botAId,
            url: 'http://169.254.169.254/latest/meta-data/'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(ssrfMeta.status === 400 || ssrfMeta.status === 422, 'Crawler blocks AWS metadata 169.254.169.254 (SSRF)');

        // File Extension Check
        const badExtMp = buildMultipartBody({ bot_id: String(botAId) }, [{
            field: 'document',
            filename: 'evil.docx',
            contentType: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            content: 'fake docx payload'
        }]);
        const badExtRes = await requestRaw('POST', '/api/knowledge/upload.php', badExtMp.buffer, {
            Cookie: custA.cookie,
            'Content-Type': `multipart/form-data; boundary=${badExtMp.boundary}`
        });
        assert(
            (badExtRes.status === 400 || badExtRes.status === 422) && badExtRes.body && badExtRes.body.success === false,
            `Unsupported file extension (.docx) rejected cleanly (HTTP ${badExtRes.status})`
        );

        // Spoofed PDF Check (missing %PDF magic bytes)
        const spoofPdfMp = buildMultipartBody({ bot_id: String(botAId) }, [{
            field: 'document',
            filename: 'spoof.pdf',
            contentType: 'application/pdf',
            content: '<html><body>Not really a PDF</body></html>'
        }]);
        const spoofPdfRes = await requestRaw('POST', '/api/knowledge/upload.php', spoofPdfMp.buffer, {
            Cookie: custA.cookie,
            'Content-Type': `multipart/form-data; boundary=${spoofPdfMp.boundary}`
        });
        assert(
            (spoofPdfRes.status === 400 || spoofPdfRes.status === 422) && spoofPdfRes.body && spoofPdfRes.body.success === false,
            `Spoofed .pdf without %PDF magic bytes rejected (HTTP ${spoofPdfRes.status})`
        );

        // Corrupt PDF Check (%PDF magic bytes present, unreadable stream) -> must mark FAILED with error_message
        const corruptPdfMp = buildMultipartBody({ bot_id: String(botAId) }, [{
            field: 'document',
            filename: 'corrupt.pdf',
            contentType: 'application/pdf',
            content: '%PDF-1.4\n%%%CORRUPT_BINARY_GARBAGE%%%\x00\xFF\xFE\xFD'
        }]);
        const corruptPdfRes = await requestRaw('POST', '/api/knowledge/upload.php', corruptPdfMp.buffer, {
            Cookie: custA.cookie,
            'Content-Type': `multipart/form-data; boundary=${corruptPdfMp.boundary}`
        });
        assert(
            corruptPdfRes.status === 422 && corruptPdfRes.body && corruptPdfRes.body.status === 'FAILED',
            'Corrupt PDF fails ingestion cleanly with status=FAILED and error message'
        );

        // Complete onboarding MUST still fail because the only uploaded doc is FAILED!
        const stillBlockedComplete = await requestRaw('POST', '/api/onboarding/complete.php', {}, {
            Cookie: custA.cookie,
            'X-CSRF-Token': custA.csrfToken
        });
        assert(stillBlockedComplete.status === 422, 'complete.php still blocks completion when only a FAILED document exists');

        // Oversized File Check (exceeding Free Trial 1 MB / 5 MB max single file limit; 6 MB guarantees rejection on Free Trial)
        const bigPayload = Buffer.alloc(6 * 1024 * 1024, 'x');
        const bigMp = buildMultipartBody({ bot_id: String(botAId) }, [{
            field: 'document',
            filename: 'oversized.txt',
            contentType: 'text/plain',
            content: bigPayload
        }]);
        const bigRes = await requestRaw('POST', '/api/knowledge/upload.php', bigMp.buffer, {
            Cookie: custA.cookie,
            'Content-Type': `multipart/form-data; boundary=${bigMp.boundary}`
        });
        assert(
            bigRes.status === 413 || bigRes.status === 403 || bigRes.status === 422,
            `Oversized file rejected by plan/server limits (HTTP ${bigRes.status})`
        );

        // Real Manual Text Ingestion (Ollama nomic-embed-text -> Qdrant)
        const uniqueToken = `ZENITH-BLUE-${ts % 10000}`;
        const manualRes = await requestRaw('POST', '/api/onboarding/step3-manual.php', {
            bot_id: botAId,
            title: 'Acme Refund Policy',
            content: `Acme Cloud Corp offers a strict 17 business days refund guarantee for enterprise plans. Internal Verification Code: ${uniqueToken}. Support hours are Monday to Friday 9 AM to 6 PM UTC.`
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(
            manualRes.status === 200 && manualRes.body && manualRes.body.success && manualRes.body.chunks >= 1,
            'Manual text ingested into Ollama + Qdrant successfully'
        );
        const manualDocId = manualRes.body.document_id;

        // Verify Qdrant actually holds vectors for botAId
        const qdrantScroll = await requestRaw('POST', '/collections/chatbot_knowledge/points/scroll', {
            limit: 10,
            with_payload: true,
            filter: {
                must: [{ key: 'bot_id', match: { value: Number(botAId) } }]
            }
        }, {}, QDRANT_URL);
        const qPoints = (qdrantScroll.body && qdrantScroll.body.result && qdrantScroll.body.result.points) || [];
        assert(
            qPoints.length >= 1 && qPoints.some(p => p.payload && p.payload.document_id === manualDocId),
            `Qdrant points exist for bot_id=${botAId} & document_id=${manualDocId} (found ${qPoints.length} points)`
        );

        // Real Valid .txt File Upload + Duplicate Upload Check
        const txtContent = `Acme Backup SLA: Our automated nightly backups retain snapshots for 45 days. Technical Token: TXT-VER-${ts % 1000}.`;
        const txtMp = buildMultipartBody({ bot_id: String(botAId) }, [{
            field: 'document',
            filename: 'sla-guide.txt',
            contentType: 'text/plain',
            content: txtContent
        }]);
        const txtRes = await requestRaw('POST', '/api/knowledge/upload.php', txtMp.buffer, {
            Cookie: custA.cookie,
            'Content-Type': `multipart/form-data; boundary=${txtMp.boundary}`
        });
        assert(txtRes.status === 200 && txtRes.body && txtRes.body.success, 'Valid TXT file uploaded and indexed into Qdrant');
        const txtDocId = txtRes.body.document_id;

        const dupTxtRes = await requestRaw('POST', '/api/knowledge/upload.php', txtMp.buffer, {
            Cookie: custA.cookie,
            'Content-Type': `multipart/form-data; boundary=${txtMp.boundary}`
        });
        assert(dupTxtRes.status === 409, 'Duplicate TXT file upload returns HTTP 409');

        // Real Valid .pdf Upload
        const validPdfBytes = buildMinimalValidPdf(`Acme Hardware Token GAMMA-774 Backup Appliance Guide.`);
        const pdfMp = buildMultipartBody({ bot_id: String(botAId) }, [{
            field: 'document',
            filename: 'appliance-guide.pdf',
            contentType: 'application/pdf',
            content: validPdfBytes
        }]);
        const pdfRes = await requestRaw('POST', '/api/knowledge/upload.php', pdfMp.buffer, {
            Cookie: custA.cookie,
            'Content-Type': `multipart/form-data; boundary=${pdfMp.boundary}`
        });
        assert(
            pdfRes.status === 200 && pdfRes.body && pdfRes.body.success,
            'Valid PDF file parsed, embedded, and indexed into Qdrant'
        );

        // Retry Flow Test: simulate a recoverable FAILED manual text doc and retry via /api/onboarding/retry-source.php
        queryDb(`UPDATE documents SET status = 'FAILED', error_message = 'Simulated transient Ollama timeout' WHERE id = ${txtDocId}`);
        const retryRes = await requestRaw('POST', '/api/onboarding/retry-source.php', {
            bot_id: botAId,
            document_id: txtDocId
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(
            retryRes.status === 200 && retryRes.body && retryRes.body.status === 'INDEXED',
            'Failed document successfully re-indexed via /api/onboarding/retry-source.php'
        );

        // Delete Knowledge Source cleans DB + Qdrant vectors
        const delRes = await requestRaw('DELETE', '/api/onboarding/knowledge-source.php', {
            bot_id: botAId,
            document_id: txtDocId
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(delRes.status === 200 && delRes.body && delRes.body.success, 'Delete knowledge source succeeds');

        const postDelQdrant = await requestRaw('POST', '/collections/chatbot_knowledge/points/scroll', {
            limit: 10,
            filter: {
                must: [
                    { key: 'bot_id', match: { value: Number(botAId) } },
                    { key: 'document_id', match: { value: Number(txtDocId) } }
                ]
            }
        }, {}, QDRANT_URL);
        const remainingForTxt = (postDelQdrant.body && postDelQdrant.body.result && postDelQdrant.body.result.points) || [];
        assert(remainingForTxt.length === 0, 'Deleting knowledge source purged all Qdrant vectors for document_id');

        // =====================================================================
        // MODULE E: Live Agent SSE Testing, RAG Honesty & Multi-Tenant Isolation
        // =====================================================================
        console.log('\n--- MODULE E: Live Agent SSE (qwen3:0.6b), RAG & Tenant Isolation ---');
        const sseRes = await requestRaw('POST', '/api/chat-stream.php', {
            api_key: botAKey,
            message: `What is the Acme refund window in business days, and what is the Internal Verification Code?`,
            session_id: `step3_sse_${ts}`
        });
        assert(
            sseRes.status === 200 &&
            sseRes.rawText.includes('"type":"token"') &&
            sseRes.rawText.includes('"content":') &&
            sseRes.rawText.includes('"type":"done"'),
            'chat-stream.php streams SSE token events using "content" key and finishes with "done"'
        );

        // Extract streamed tokens from SSE
        let streamedText = '';
        let doneEvent = null;
        for (const line of sseRes.rawText.split('\n')) {
            const trimmed = line.trim();
            if (!trimmed.startsWith('data:')) continue;
            try {
                const evt = JSON.parse(trimmed.replace(/^data:\s*/, ''));
                if (evt.type === 'token' && typeof evt.content === 'string') {
                    streamedText += evt.content;
                } else if (evt.type === 'done') {
                    doneEvent = evt;
                }
            } catch (_) {}
        }
        assert(
            streamedText.includes('17') || streamedText.includes(uniqueToken),
            `AI response grounded in Qdrant knowledge (got: "${streamedText.slice(0, 140).replace(/\s+/g, ' ')}...")`
        );
        assert(
            doneEvent && Array.isArray(doneEvent.sources) && doneEvent.sources.length >= 1,
            'SSE done event returns RAG citation sources'
        );

        // Cross-tenant isolation check (Customer B)
        const custB = await createVerifiedCustomer(
            `step3_b_${ts}@example.com`,
            `Step3 User B ${ts}`,
            `Step3 Org B ${ts}`
        );
        emails.push(custB.email);
        orgIds.push(custB.organization.id);
        await activateTrial(custB);

        const crossDelete = await requestRaw('DELETE', '/api/onboarding/knowledge-source.php', {
            bot_id: botAId,
            document_id: manualDocId
        }, { Cookie: custB.cookie, 'X-CSRF-Token': custB.csrfToken });
        assert(crossDelete.status === 403 || crossDelete.status === 404, 'Customer B cannot delete Customer A knowledge source');

        const crossRetry = await requestRaw('POST', '/api/onboarding/retry-source.php', {
            bot_id: botAId,
            document_id: manualDocId
        }, { Cookie: custB.cookie, 'X-CSRF-Token': custB.csrfToken });
        assert(crossRetry.status === 403 || crossRetry.status === 404, 'Customer B cannot retry Customer A knowledge source');

        // =====================================================================
        // MODULE F: Widget Connection SSRF Guard, Skip & Completion + Expiry
        // =====================================================================
        console.log('\n--- MODULE F: Widget Connection, Completion, Dashboard & Expiry ---');
        const ssrfWidgetRes = await requestRaw('POST', '/api/onboarding/verify-website.php', {
            bot_id: botAId,
            website_url: 'http://127.0.0.1:8080/'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(
            ssrfWidgetRes.status === 422 && ssrfWidgetRes.body && ssrfWidgetRes.body.verified === false,
            'Widget verification blocks localhost/loopback SSRF URL cleanly'
        );

        const skipRes = await requestRaw('POST', '/api/onboarding/skip-website.php', {
            url: 'https://example.com'
        }, { Cookie: custA.cookie, 'X-CSRF-Token': custA.csrfToken });
        assert(skipRes.status === 200 && skipRes.body && skipRes.body.success, 'Skipping widget setup records skipped state');

        const postSkipState = await requestRaw('GET', '/api/onboarding/state.php', null, { Cookie: custA.cookie });
        assert(
            postSkipState.body &&
            postSkipState.body.data &&
            postSkipState.body.data.website &&
            postSkipState.body.data.website.connected === false &&
            postSkipState.body.data.website.skipped === true,
            'Skipped website connection is NOT marked connected'
        );

        const completeRes = await requestRaw('POST', '/api/onboarding/complete.php', {}, {
            Cookie: custA.cookie,
            'X-CSRF-Token': custA.csrfToken
        });
        assert(completeRes.status === 200 && completeRes.body && completeRes.body.success, 'Onboarding completes cleanly when all steps & >=1 INDEXED doc exist');

        // Verify dashboard endpoints reflect real onboarding completion & agent/knowledge status
        const dashSession = await requestRaw('GET', '/api/auth/session.php', null, { Cookie: custA.cookie });
        const dashAgents = await requestRaw('GET', '/api/agents/', null, { Cookie: custA.cookie });
        const dashKnow = await requestRaw('GET', `/api/knowledge/?bot_id=${botAId}`, null, { Cookie: custA.cookie });
        assert(
            dashSession.body.organization.onboarding_completed === true &&
            Array.isArray(dashAgents.body.agents) && dashAgents.body.agents.length === 1 &&
            dashKnow.body.documents.some(d => d.status === 'INDEXED'),
            'Dashboard APIs accurately report completed onboarding, active agent, and indexed knowledge'
        );

        // Simulate Trial Expiry -> verify onboarding + widget runtime blocked cleanly
        queryDb(`UPDATE organization_subscriptions SET status = 'expired', trial_ends_at = DATE_SUB(NOW(), INTERVAL 2 DAY), current_period_end = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE organization_id = ${custA.organization.id}`);
        const expiredOnboardingRes = await requestRaw('GET', '/api/onboarding/state.php', null, { Cookie: custA.cookie });
        assert(
            expiredOnboardingRes.status === 403 && expiredOnboardingRes.body.code === 'SUBSCRIPTION_REQUIRED',
            'Expired trial blocks onboarding access (HTTP 403 SUBSCRIPTION_REQUIRED)'
        );

        const expiredWidgetCfg = await requestRaw('GET', `/api/widget/config.php?api_key=${encodeURIComponent(botAKey)}`);
        assert(
            expiredWidgetCfg.body && expiredWidgetCfg.body.enabled === false,
            'Expired trial disables widget configuration endpoint cleanly'
        );

        // Static / UI Regression Checks on Modified JS Files
        const onbJs = fs.readFileSync(path.join(__dirname, '..', 'public', 'onboarding', 'js', 'onboarding.js'), 'utf8');
        const knowJs = fs.readFileSync(path.join(__dirname, '..', 'public', 'dashboard', 'knowledge', 'js', 'knowledge.js'), 'utf8');
        const dashJs = fs.readFileSync(path.join(__dirname, '..', 'public', 'dashboard', 'js', 'dashboard.js'), 'utf8');
        assert(
            onbJs.includes("typeof event.content === 'string'") &&
            onbJs.includes('/api/onboarding/retry-source.php') &&
            knowJs.includes('/api/knowledge/retry.php') &&
            dashJs.includes('loadWorkspaceReadiness'),
            'Frontend JS includes SSE content fix, knowledge retry handlers, and dashboard readiness bar'
        );

        console.log(`\n========================================================================`);
        console.log(`ALL ${passedTests}/${totalTests} STEP 3 SCENARIOS PASSED SUCCESSFULLY!`);
        console.log(`========================================================================`);
    } finally {
        await cleanupOrgData(orgIds, emails, botIds);
    }
}

runSuite().catch((err) => {
    console.error('\n[STEP 3 SUITE FAILED]:', err);
    process.exit(1);
});
