const http = require('http');

const postData = JSON.stringify({
    api_key: 'pk_live_5142e85bc1be2b03bd4a4a725a2fc5ddcffd357bc2c1b471',
    message: 'What services do you provide?'
});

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
    console.log('Status:', res.statusCode);
    console.log('Content-Type:', res.headers['content-type']);
    const start = Date.now();
    let chunkCount = 0;
    let firstTokenTime = null;
    res.on('data', chunk => {
        chunkCount++;
        const elapsed = Date.now() - start;
        const text = chunk.toString();
        if (!firstTokenTime && text.includes('"type":"token"')) {
            firstTokenTime = elapsed;
        }
        console.log(`[+${elapsed}ms] Chunk #${chunkCount} (${chunk.length} bytes): ${JSON.stringify(text.slice(0, 80))}`);
    });
    res.on('end', () => {
        const total = Date.now() - start;
        console.log(`\n=== Summary ===`);
        console.log(`Time to first chunk: (shown above)`);
        console.log(`Time to first token: ${firstTokenTime}ms`);
        console.log(`Total time: ${total}ms`);
        console.log(`Total chunks: ${chunkCount}`);
    });
});

req.on('error', e => console.error(e));
req.write(postData);
req.end();

