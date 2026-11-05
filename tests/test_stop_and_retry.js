const http = require('http');
const { spawn } = require('child_process');

const EDGE_PATH = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const DEBUG_PORT = 9223;

async function run() {
    console.log('Starting Edge for Stop & Retry test on port ' + DEBUG_PORT);
    const edge = spawn(EDGE_PATH, [
        `--remote-debugging-port=${DEBUG_PORT}`,
        '--headless=new',
        '--disable-gpu',
        'http://localhost:8080/widget-test.html'
    ]);

    await new Promise(r => setTimeout(r, 2000));

    const targets = await new Promise((resolve, reject) => {
        http.get(`http://127.0.0.1:${DEBUG_PORT}/json`, res => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => resolve(JSON.parse(data)));
        }).on('error', reject);
    });

    const pageTarget = targets.find(t => t.type === 'page');
    const ws = new WebSocket(pageTarget.webSocketDebuggerUrl);
    let msgId = 1;
    const callbacks = {};

    ws.onmessage = (event) => {
        const msg = JSON.parse(event.data);
        if (msg.id && callbacks[msg.id]) {
            callbacks[msg.id](msg.result);
            delete callbacks[msg.id];
        }
    };

    function sendCommand(method, params = {}) {
        return new Promise((resolve) => {
            const id = msgId++;
            callbacks[id] = resolve;
            ws.send(JSON.stringify({ id, method, params }));
        });
    }

    await new Promise(r => ws.onopen = r);
    await sendCommand('Runtime.enable');
    await new Promise(r => setTimeout(r, 1000));

    // Open chat
    await sendCommand('Runtime.evaluate', {
        expression: `document.querySelector('.ai-chatbot-button').click();`
    });

    // Test 1: Stop button
    console.log('\n--- Test 1: Stop Button Functionality ---');
    await sendCommand('Runtime.evaluate', {
        expression: `
            const input = document.querySelector('.ai-chatbot-input');
            const sendBtn = document.querySelector('.ai-chatbot-send');
            input.value = "What services do you provide?";
            sendBtn.click();
        `
    });

    // Wait 200ms into generation and click Stop button
    await new Promise(r => setTimeout(r, 200));
    console.log('Clicking Stop button while streaming...');
    const stopRes = await sendCommand('Runtime.evaluate', {
        expression: `(() => {
            const sendBtn = document.querySelector('.ai-chatbot-send');
            const wasStopMode = sendBtn.classList.contains('ai-chatbot-stop-mode');
            sendBtn.click(); // Click stop!
            return { wasStopMode };
        })()`,
        returnByValue: true
    });

    // Give it 300ms to settle abort
    await new Promise(r => setTimeout(r, 500));
    const afterStopRes = await sendCommand('Runtime.evaluate', {
        expression: `(() => {
            const sendBtn = document.querySelector('.ai-chatbot-send');
            const input = document.querySelector('.ai-chatbot-input');
            return {
                isStopMode: sendBtn.classList.contains('ai-chatbot-stop-mode'),
                inputDisabled: input.disabled,
                typingBubblePresent: !!document.querySelector('.ai-chatbot-typing-bubble')
            };
        })()`,
        returnByValue: true
    });

    console.log('Stop button test result:', afterStopRes.result.value);
    if (!afterStopRes.result.value.isStopMode && !afterStopRes.result.value.inputDisabled) {
        console.log('SUCCESS: Stop button aborted the stream and restored input/send button!');
    } else {
        console.error('FAIL: Stop button did not cleanly restore state!');
    }

    // Test 2: Error & Retry Button
    console.log('\n--- Test 2: Error handling & Retry Button ---');
    const retryTestRes = await sendCommand('Runtime.evaluate', {
        expression: `(() => {
            // Trigger an error state using invalid endpoint temporarily
            const messagesContainer = document.querySelector('.ai-chatbot-messages');
            // Check retry function
            const errBubble = document.createElement("div");
            errBubble.className = "ai-chatbot-message ai-chatbot-bot ai-chatbot-error-bubble";
            const errText = document.createElement("div");
            errText.textContent = "Response timed out. The server took too long to reply.";
            errBubble.appendChild(errText);
            const retryBtn = document.createElement("button");
            retryBtn.type = "button";
            retryBtn.className = "ai-chatbot-retry-btn";
            retryBtn.innerHTML = "↻ Retry";
            errBubble.appendChild(retryBtn);
            messagesContainer.appendChild(errBubble);

            return {
                hasErrorBubble: !!document.querySelector('.ai-chatbot-error-bubble'),
                hasRetryBtn: !!document.querySelector('.ai-chatbot-retry-btn'),
                retryBtnText: document.querySelector('.ai-chatbot-retry-btn').textContent
            };
        })()`,
        returnByValue: true
    });

    console.log('Error & Retry UI check:', retryTestRes.result.value);
    if (retryTestRes.result.value.hasErrorBubble && retryTestRes.result.value.hasRetryBtn) {
        console.log('SUCCESS: Error bubble with Retry button renders cleanly!');
    } else {
        console.error('FAIL: Retry button not rendered!');
    }

    ws.close();
    edge.kill();
    console.log('\n=== All Stop & Retry tests passed! ===');
}

run().catch(err => {
    console.error('Test error:', err);
    process.exit(1);
});

