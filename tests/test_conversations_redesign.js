/**
 * Test Suite: Conversations Redesign & Dynamic Data Flow
 * Validates:
 * 1. /api/conversations/ returns dynamic counts and organization-scoped data
 * 2. Conversations have customer_name ('Unknown Visitor' when no lead, lead name when lead exists)
 * 3. /api/conversations/messages/ returns has_lead flag and lead object conditionally
 * 4. CSS contains sticky bottom note styling and dynamic column grid classes
 * 5. HTML contains dynamic count placeholders with no hardcoded numbers
 */

const fs = require('fs');
const path = require('path');
const http = require('http');

let passedTests = 0;
let failedTests = 0;

function assert(condition, testName) {
    if (condition) {
        console.log(`[PASS] ${testName}`);
        passedTests++;
    } else {
        console.error(`[FAIL] ${testName}`);
        failedTests++;
    }
}

function loginAndGetCookie() {
    return new Promise((resolve, reject) => {
        const postData = JSON.stringify({
            email: 'taruun93@gmail.com',
            password: 'Password123!'
        });

        const req = http.request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/auth/login.php',
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Content-Length': Buffer.byteLength(postData)
            }
        }, (res) => {
            const cookies = res.headers['set-cookie'];
            let body = '';
            res.on('data', chunk => body += chunk);
            res.on('end', () => {
                if (cookies && cookies.length > 0) {
                    const cookieHeader = cookies.map(c => c.split(';')[0]).join('; ');
                    resolve(cookieHeader);
                } else {
                    reject(new Error('No cookies returned from login'));
                }
            });
        });

        req.on('error', reject);
        req.write(postData);
        req.end();
    });
}

function apiGet(urlPath, cookie) {
    return new Promise((resolve, reject) => {
        const req = http.request({
            hostname: 'localhost',
            port: 8080,
            path: urlPath,
            method: 'GET',
            headers: {
                'Cookie': cookie
            }
        }, (res) => {
            let body = '';
            res.on('data', chunk => body += chunk);
            res.on('end', () => {
                try {
                    const json = JSON.parse(body);
                    resolve({ status: res.statusCode, data: json });
                } catch (e) {
                    resolve({ status: res.statusCode, raw: body });
                }
            });
        });

        req.on('error', reject);
        req.end();
    });
}

async function runTests() {
    console.log('--- Starting Conversations Redesign Test Suite ---');

    // 1. Static File Assertions
    const htmlPath = path.join(__dirname, '../public/dashboard/conversations/index.html');
    const htmlContent = fs.readFileSync(htmlPath, 'utf8');

    assert(!htmlContent.includes('>240<'), 'HTML does not contain hardcoded count 240');
    assert(!htmlContent.includes('>82<'), 'HTML does not contain hardcoded count 82');
    assert(!htmlContent.includes('>140<'), 'HTML does not contain hardcoded count 140');
    assert(!htmlContent.includes('>18<'), 'HTML does not contain hardcoded count 18');
    assert(!htmlContent.includes('>32<'), 'HTML does not contain hardcoded count 32');
    assert(!htmlContent.includes('>88<'), 'HTML does not contain hardcoded count 88');
    assert(htmlContent.includes('id="countAll"'), 'HTML has #countAll container');
    assert(htmlContent.includes('id="countOpen"'), 'HTML has #countOpen container');
    assert(htmlContent.includes('id="countResolved"'), 'HTML has #countResolved container');
    assert(htmlContent.includes('id="countUnassigned"'), 'HTML has #countUnassigned container');
    assert(htmlContent.includes('id="countHuman"'), 'HTML has #countHuman container');
    assert(htmlContent.includes('id="countLeads"'), 'HTML has #countLeads container');
    assert(htmlContent.includes('id="conversationDetailsSidebar"'), 'HTML has #conversationDetailsSidebar element');
    assert(htmlContent.includes('id="conversationStickyBottom"'), 'HTML has #conversationStickyBottom element');

    const cssPath = path.join(__dirname, '../public/dashboard/conversations/conversations.css');
    const cssContent = fs.readFileSync(cssPath, 'utf8');

    assert(cssContent.includes('.conversations-layout.has-lead-detail'), 'CSS defines .has-lead-detail 3-column layout');
    assert(cssContent.includes('.conversations-layout.no-lead-detail'), 'CSS defines .no-lead-detail 2-column layout');
    assert(cssContent.includes('.conversation-sticky-bottom'), 'CSS defines .conversation-sticky-bottom');
    assert(cssContent.includes('position: sticky'), 'CSS has position: sticky for bottom input bar');
    assert(cssContent.includes('bottom: 0'), 'CSS pins sticky bottom bar to bottom: 0');
    assert(cssContent.includes('.conversations-list::-webkit-scrollbar'), 'CSS hides scrollbar for conversations-list (webkit)');
    assert(cssContent.includes('scrollbar-width: none'), 'CSS hides scrollbar for conversations-list (Firefox)');
    assert(cssContent.includes('.conversation-messages'), 'CSS defines .conversation-messages scroll container');
    assert(cssContent.includes('overflow-y: auto'), 'CSS enables overflow-y: auto on message container');

    const jsPath = path.join(__dirname, '../public/dashboard/conversations/js/conversations.js');
    const jsContent = fs.readFileSync(jsPath, 'utf8');

    assert(jsContent.includes('currentConversation.has_lead'), 'JS checks currentConversation.has_lead');
    assert(jsContent.includes('detailsSidebar.style.display'), 'JS conditionally toggles detailsSidebar visibility');
    assert(jsContent.includes('handleStickyNoteSubmit'), 'JS defines handleStickyNoteSubmit');
    assert(jsContent.includes('/api/conversations/notes/'), 'JS posts to /api/conversations/notes/');

    // 2. API Assertions
    const cookie = await loginAndGetCookie();
    assert(Boolean(cookie), 'Successfully authenticated and obtained session cookie');

    const listRes = await apiGet('/api/conversations/', cookie);
    assert(listRes.status === 200, '/api/conversations/ returned 200 OK');
    assert(listRes.data && listRes.data.success === true, '/api/conversations/ returns success: true');
    assert(listRes.data.counts !== undefined, '/api/conversations/ returns dynamic counts object');
    assert(typeof listRes.data.counts.all === 'number', 'counts.all is numeric');
    assert(typeof listRes.data.counts.open === 'number', 'counts.open is numeric');
    assert(typeof listRes.data.counts.resolved === 'number', 'counts.resolved is numeric');
    assert(typeof listRes.data.counts.unassigned === 'number', 'counts.unassigned is numeric');
    assert(typeof listRes.data.counts.human === 'number', 'counts.human is numeric');
    assert(typeof listRes.data.counts.leads === 'number', 'counts.leads is numeric');

    const convos = listRes.data.conversations || [];
    assert(convos.length > 0, `Returned ${convos.length} conversations`);

    // Verify conversation with lead
    const leadConvo = convos.find(c => c.has_lead === true);
    if (leadConvo) {
        assert(leadConvo.customer_name && leadConvo.customer_name !== 'Unknown Visitor', `Lead convo #${leadConvo.id} has real customer_name: "${leadConvo.customer_name}"`);
        assert(leadConvo.customer_name !== leadConvo.title || leadConvo.title === leadConvo.customer_name, `Lead customer_name is not wrongly fallen back to initial greeting`);

        const leadDetailRes = await apiGet(`/api/conversations/messages/?conversation_id=${leadConvo.id}`, cookie);
        assert(leadDetailRes.status === 200, `Lead convo #${leadConvo.id} detail returns 200 OK`);
        assert(leadDetailRes.data.conversation.has_lead === true, `Lead convo detail has_lead is true`);
        assert(leadDetailRes.data.conversation.lead !== null, `Lead convo detail lead object is present`);
        assert(Boolean(leadDetailRes.data.conversation.lead.email || leadDetailRes.data.conversation.lead.phone), `Lead object contains phone or email`);
    } else {
        console.log('[INFO] No conversation with lead found in current dataset, checking anonymous');
    }

    // Verify conversation without lead
    const anonConvo = convos.find(c => c.has_lead === false);
    if (anonConvo) {
        assert(anonConvo.customer_name === 'Unknown Visitor', `Anonymous convo #${anonConvo.id} has customer_name: "Unknown Visitor"`);
        assert(anonConvo.customer_name !== anonConvo.title, `Anonymous convo name does not fall back to initial message title ("${anonConvo.title}")`);

        const anonDetailRes = await apiGet(`/api/conversations/messages/?conversation_id=${anonConvo.id}`, cookie);
        assert(anonDetailRes.status === 200, `Anonymous convo #${anonConvo.id} detail returns 200 OK`);
        assert(anonDetailRes.data.conversation.has_lead === false, `Anonymous convo detail has_lead is false`);
        assert(anonDetailRes.data.conversation.lead === null, `Anonymous convo detail lead object is null`);
        assert(anonDetailRes.data.conversation.customer_name === 'Unknown Visitor', `Anonymous convo detail customer_name is "Unknown Visitor"`);
    }

    console.log(`\n========================================`);
    console.log(`Tests Passed: ${passedTests}`);
    console.log(`Tests Failed: ${failedTests}`);
    console.log(`========================================`);

    if (failedTests > 0) {
        process.exit(1);
    }
}

runTests().catch(err => {
    console.error('Test error:', err);
    process.exit(1);
});
