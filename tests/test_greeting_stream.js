const http = require('http');

const postData = JSON.stringify({
    api_key: 'pk_live_5142e85bc1be2b03bd4a4a725a2fc5ddcffd357bc2c1b471',
    message: 'Hello'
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
    console.log('Greeting Stream Status:', res.statusCode);
    const start = Date.now();
    res.on('data', chunk => {
        const elapsed = Date.now() - start;
        console.log(`[+${elapsed}ms] ${chunk.toString().trim()}`);
    });
    res.on('end', () => {
        console.log(`Greeting stream finished in ${Date.now() - start}ms`);
    });
});

req.write(postData);
req.end();

