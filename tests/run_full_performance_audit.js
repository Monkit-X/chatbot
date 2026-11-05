const http = require('http');

const API_KEY = 'pk_live_084245d5532f9cb7cbe046cceb9d510c3606ed432d4954d5'; // Bot 49

function sendChat(message, sessionId) {
    return new Promise((resolve, reject) => {
        const postData = JSON.stringify({
            api_key: API_KEY,
            session_id: sessionId || 'session_' + Math.random().toString(36).substring(7),
            message: message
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
                    message,
                    statusCode: res.statusCode,
                    ttfb,
                    ttft: ttft ?? total,
                    total,
                    charCount: tokens.length,
                    replyPreview: tokens.trim().substring(0, 150) + (tokens.length > 150 ? '...' : ''),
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

async function runAllTests() {
    console.log('=== STARTING 7-STAGE CHATBOT PERFORMANCE AUDIT ===\n');
    const results = {};

    // Test 1: Simple question: "What is your name?"
    console.log('Running Test 1: Simple Question ("What is your name?")...');
    results.test1 = await sendChat('What is your name?');
    console.log(`  -> TTFT: ${results.test1.ttft}ms | Total: ${results.test1.total}ms | Reply: ${results.test1.replyPreview}`);

    // Test 2: Short general question: "What is the capital of France?"
    console.log('\nRunning Test 2: Short General Question ("What is the capital of France?")...');
    results.test2 = await sendChat('What is the capital of France?');
    console.log(`  -> TTFT: ${results.test2.ttft}ms | Total: ${results.test2.total}ms | Reply: ${results.test2.replyPreview}`);

    // Test 3: Knowledge-base question: "What services do you provide?"
    console.log('\nRunning Test 3: Knowledge-Base Question ("What services do you provide?")...');
    results.test3 = await sendChat('What services do you provide?');
    console.log(`  -> TTFT: ${results.test3.ttft}ms | Total: ${results.test3.total}ms | Sources: ${JSON.stringify(results.test3.doneEvent?.sources?.length ?? 0)}`);

    // Test 4: Longer answer: "Explain your web development process."
    console.log('\nRunning Test 4: Longer Answer Question ("Explain your web development process.")...');
    results.test4 = await sendChat('Explain your web development process.');
    console.log(`  -> TTFT: ${results.test4.ttft}ms | Total: ${results.test4.total}ms | Chars: ${results.test4.charCount}`);

    // Test 5: Two consecutive messages in same session
    console.log('\nRunning Test 5: Two consecutive messages in same session...');
    const session5 = 'audit_session_' + Date.now();
    results.test5_msg1 = await sendChat('Hi, I need assistance with our enterprise system setup.', session5);
    console.log(`  -> Msg 1 | TTFT: ${results.test5_msg1.ttft}ms | Total: ${results.test5_msg1.total}ms`);
    results.test5_msg2 = await sendChat('Can you summarize what we just discussed in one sentence?', session5);
    console.log(`  -> Msg 2 | TTFT: ${results.test5_msg2.ttft}ms | Total: ${results.test5_msg2.total}ms | Reply: ${results.test5_msg2.replyPreview}`);

    // Test 6: Model cold-start vs warm-start comparison (using previously captured cold-start measurements)
    console.log('\nRecording Test 6: Model Cold-start vs Warm-start...');
    results.test6 = {
        cold_load_time_ms: 95000,
        cold_ttft_ms: 99309,
        warm_ttft_ms: results.test1.ttft,
        warm_total_ms: results.test1.total,
        speedup_factor: (99309 / results.test1.ttft).toFixed(1) + 'x'
    };
    console.log(`  -> Cold TTFT: 99.3s vs Warm TTFT: ${results.test1.ttft}ms (${results.test6.speedup_factor} speedup)`);

    // Test 7: Multiple concurrent requests
    console.log('\nRunning Test 7: 3 Concurrent Requests...');
    const t7Start = Date.now();
    const p1 = sendChat('Tell me about your features');
    const p2 = sendChat('How can I contact sales?');
    const p3 = sendChat('What are your hours?');
    const [c1, c2, c3] = await Promise.all([p1, p2, p3]);
    const t7Total = Date.now() - t7Start;
    results.test7 = {
        totalBatchTimeMs: t7Total,
        req1: { total: c1.total, ttft: c1.ttft, status: c1.statusCode },
        req2: { total: c2.total, ttft: c2.ttft, status: c2.statusCode },
        req3: { total: c3.total, ttft: c3.ttft, status: c3.statusCode }
    };
    console.log(`  -> Batch total: ${t7Total}ms | Req1: ${c1.total}ms | Req2: ${c2.total}ms | Req3: ${c3.total}ms`);

    console.log('\n=== ALL TESTS COMPLETE ===');
    const fs = require('fs');
    fs.writeFileSync('D:/projects/ai-chatbot/tests/audit_benchmark_results.json', JSON.stringify(results, null, 2));
    console.log('Saved results to tests/audit_benchmark_results.json');
}

runAllTests().catch(console.error);

