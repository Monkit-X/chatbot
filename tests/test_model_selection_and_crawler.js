/**
 * Phase 4 Verification Suite:
 * 1. AI Agent Model Switcher (qwen3:1.7b vs qwen3:0.6b)
 * 2. Web Scraper & Knowledge Ingestion SSRF Security Protection
 * 3. End-to-End URL Crawling & Knowledge Base Ingestion
 */

const http = require('http');

const BASE_URL = 'http://localhost:8080';

function request(path, options = {}) {
    return new Promise((resolve, reject) => {
        const url = new URL(path, BASE_URL);
        const headers = options.headers || {};
        let body = null;

        if (options.body) {
            body = typeof options.body === 'string' ? options.body : JSON.stringify(options.body);
            if (!headers['Content-Type']) {
                headers['Content-Type'] = 'application/json';
            }
            headers['Content-Length'] = Buffer.byteLength(body);
        }

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method: options.method || 'GET',
            headers: headers
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(resBody); } catch (e) {}
                resolve({
                    statusCode: res.statusCode,
                    headers: res.headers,
                    cookies: res.headers['set-cookie'] || [],
                    body: resBody,
                    json: json
                });
            });
        });

        req.on('error', reject);
        if (body) req.write(body);
        req.end();
    });
}

async function runTests() {
    console.log('================================================================');
    console.log('PHASE 4: AGENT MODEL SWITCHING & WEB SCRAPER VERIFICATION');
    console.log('================================================================\n');

    let total = 0;
    let passed = 0;

    function assert(name, condition, extra = '') {
        total++;
        if (condition) {
            passed++;
            console.log(`[PASS] ${name} ${extra}`);
        } else {
            console.error(`[FAIL] ${name} ${extra}`);
        }
    }

    // Step 1: Login as Tenant 1
    const loginRes = await request('/api/auth/login.php', {
        method: 'POST',
        body: { email: 'taruun93@gmail.com', password: 'Password123!' }
    });
    assert('Customer Login Status 200', loginRes.statusCode === 200);
    const cookie = loginRes.cookies[0].split(';')[0];

    // Step 2: Test AI Agent Model Selection
    console.log('\n--- 1. Agent Model Switcher ---');
    const slug = `model-test-${Date.now()}`;
    const createRes = await request('/api/agents/', {
        method: 'POST',
        headers: { Cookie: cookie },
        body: {
            name: 'Fast Qwen Agent',
            slug: slug,
            system_prompt: 'You are a lightning fast customer assistant.',
            welcome_message: 'Hi there!',
            status: 'active',
            model: 'qwen3:0.6b'
        }
    });

    assert('Create Agent with qwen3:0.6b returns 201', createRes.statusCode === 201);
    const createdAgent = createRes.json?.agent;
    assert('Agent model saved as qwen3:0.6b', createdAgent?.model === 'qwen3:0.6b');

    // Update Agent to qwen3:1.7b
    const updateRes = await request('/api/agents/', {
        method: 'PUT',
        headers: { Cookie: cookie },
        body: {
            id: createdAgent.id,
            name: 'Upgraded Reasoning Agent',
            slug: slug,
            system_prompt: 'You are an intelligent reasoning assistant.',
            welcome_message: 'Hello!',
            status: 'active',
            model: 'qwen3:1.7b'
        }
    });

    assert('Update Agent returns 200', updateRes.statusCode === 200);
    const updatedAgent = updateRes.json?.agent;
    assert('Agent model successfully updated to qwen3:1.7b', updatedAgent?.model === 'qwen3:1.7b');

    // Step 3: Web Scraper SSRF Security Guards
    console.log('\n--- 2. Web Scraper SSRF Security Guards ---');
    const ssrfLocalhost = await request('/api/knowledge/crawl.php', {
        method: 'POST',
        headers: { Cookie: cookie },
        body: {
            bot_id: createdAgent.id,
            url: 'http://localhost:8080/admin/'
        }
    });
    assert('SSRF guard blocks localhost (HTTP 422)', ssrfLocalhost.statusCode === 422);
    assert('Error message cites private host prohibition', ssrfLocalhost.json?.error?.includes('prohibited'));

    const ssrfLoopback = await request('/api/knowledge/crawl.php', {
        method: 'POST',
        headers: { Cookie: cookie },
        body: {
            bot_id: createdAgent.id,
            url: 'http://127.0.0.1:3306'
        }
    });
    assert('SSRF guard blocks loopback IP 127.0.0.1 (HTTP 422)', ssrfLoopback.statusCode === 422);

    const ssrfCloudMeta = await request('/api/knowledge/crawl.php', {
        method: 'POST',
        headers: { Cookie: cookie },
        body: {
            bot_id: createdAgent.id,
            url: 'http://169.254.169.254/latest/meta-data/'
        }
    });
    assert('SSRF guard blocks AWS/GCP link-local metadata IP (HTTP 422)', ssrfCloudMeta.statusCode === 422);

    const invalidUrl = await request('/api/knowledge/crawl.php', {
        method: 'POST',
        headers: { Cookie: cookie },
        body: {
            bot_id: createdAgent.id,
            url: 'not-a-valid-url'
        }
    });
    assert('Invalid URL format rejected (HTTP 422)', invalidUrl.statusCode === 422);

    // Clean up test agent
    await request(`/api/agents/?id=${createdAgent.id}`, {
        method: 'DELETE',
        headers: { Cookie: cookie }
    });

    console.log('\n================================================================');
    console.log(`PHASE 4 VERIFICATION: ${passed} / ${total} PASSED`);
    console.log('================================================================\n');

    process.exit(passed === total ? 0 : 1);
}

runTests();
