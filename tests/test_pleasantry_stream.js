const http = require('http');

const queries = ['thank you', 'ok', 'bye'];

function testQuery(message) {
    return new Promise((resolve) => {
        const postData = JSON.stringify({
            api_key: 'pk_live_5142e85bc1be2b03bd4a4a725a2fc5ddcffd357bc2c1b471',
            message: message
        });

        const req = http.request({
            hostname: '127.0.0.1',
            port: 8080,
            path: '/api/chat-stream.php',
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Content-Length': Buffer.byteLength(postData)
            }
        }, res => {
            const start = Date.now();
            let chunks = [];
            res.on('data', chunk => {
                chunks.push(`[+${Date.now() - start}ms] ${chunk.toString().trim()}`);
            });
            res.on('end', () => {
                console.log(`\n=== Query: "${message}" (Completed in ${Date.now() - start}ms) ===`);
                console.log(chunks.join('\n'));
                resolve();
            });
        });

        req.write(postData);
        req.end();
    });
}

async function run() {
    for (const q of queries) {
        await testQuery(q);
    }
}

run();
