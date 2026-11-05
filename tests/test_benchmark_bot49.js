const http = require('http');

function runTest(question, sessionId) {
    return new Promise((resolve, reject) => {
        const postData = JSON.stringify({
            api_key: 'pk_live_084245d5532f9cb7cbe046cceb9d510c3606ed432d4954d5',
            session_id: sessionId || 'test_bench_' + Date.now(),
            message: question
        });

        const start = Date.now();
        let ttfb = null;
        let ttft = null;
        let tokens = '';
        let statusEvents = [];
        let doneEvent = null;

        const req = http.request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/chat-stream.php',
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Content-Length': Buffer.byteLength(postData)
            }
        }, res => {
            ttfb = Date.now() - start;

            let buffer = '';
            res.on('data', chunk => {
                buffer += chunk.toString();
                const events = buffer.split('\n\n');
                buffer = events.pop();

                for (const ev of events) {
                    for (const line of ev.split('\n')) {
                        if (line.startsWith('data:')) {
                            try {
                                const data = JSON.parse(line.slice(5).trim());
                                if (data.type === 'status') {
                                    statusEvents.push({ time: Date.now() - start, ...data });
                                } else if (data.type === 'token') {
                                    if (ttft === null) {
                                        ttft = Date.now() - start;
                                    }
                                    tokens += data.content;
                                } else if (data.type === 'done') {
                                    doneEvent = { time: Date.now() - start, ...data };
                                }
                            } catch (e) {}
                        }
                    }
                }
            });

            res.on('end', () => {
                const total = Date.now() - start;
                resolve({
                    question,
                    statusCode: res.statusCode,
                    ttfb,
                    ttft,
                    total,
                    tokensEmitted: tokens.length,
                    reply: tokens.trim(),
                    statusEvents,
                    doneEvent
                });
            });
        });

        req.on('error', reject);
        req.write(postData);
        req.end();
    });
}

async function main() {
    console.log("Testing Bot 49 (model in DB): 'What is your name?'...");
    const result = await runTest('What is your name?');
    console.log(JSON.stringify(result, null, 2));
}

main().catch(console.error);

