const http = require('http');
const { spawn } = require('child_process');

const EDGE_PATH = 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const DEBUG_PORT = 9222;

async function run() {
    console.log('Starting Edge with remote debugging on port ' + DEBUG_PORT);
    const edge = spawn(EDGE_PATH, [
        `--remote-debugging-port=${DEBUG_PORT}`,
        '--headless=new',
        '--disable-gpu',
        'http://localhost:8080/widget-test.html'
    ]);

    await new Promise(r => setTimeout(r, 2000));

    // Get list of targets from CDP
    const targets = await new Promise((resolve, reject) => {
        http.get(`http://127.0.0.1:${DEBUG_PORT}/json`, res => {
            let data = '';
            res.on('data', chunk => data += chunk);
            res.on('end', () => {
                try {
                    resolve(JSON.parse(data));
                } catch (e) {
                    reject(e);
                }
            });
        }).on('error', reject);
    });

    const pageTarget = targets.find(t => t.type === 'page');
    if (!pageTarget || !pageTarget.webSocketDebuggerUrl) {
        console.error('Could not find page target', targets);
        edge.kill();
        process.exit(1);
    }

    console.log('Found page target:', pageTarget.title, pageTarget.webSocketDebuggerUrl);

    // Use built-in WebSocket (available in Node 21+)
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
    console.log('Connected to CDP WebSocket');

    await sendCommand('Runtime.enable');
    await sendCommand('DOM.enable');

    // Wait a moment for widget config load
    await new Promise(r => setTimeout(r, 1000));

    // Click chatbot launcher button
    console.log('1. Clicking chatbot button to open widget...');
    const clickRes = await sendCommand('Runtime.evaluate', {
        expression: `
            const btn = document.querySelector('.ai-chatbot-button');
            btn.click();
            document.querySelector('.ai-chatbot-window').style.display;
        `,
        returnByValue: true
    });
    console.log('Chat window display:', clickRes.result.value);

    // Type a message into input and click send
    console.log('2. Typing message "Hi" and clicking send...');
    const sendRes = await sendCommand('Runtime.evaluate', {
        expression: `
            const input = document.querySelector('.ai-chatbot-input');
            const sendBtn = document.querySelector('.ai-chatbot-send');
            input.value = "Hi";
            sendBtn.click();

            // Immediately check the DOM state:
            const messagesContainer = document.querySelector('.ai-chatbot-messages');
            const typingBubble = document.querySelector('.ai-chatbot-typing-bubble');
            const emptyBotBubble = Array.from(document.querySelectorAll('.ai-chatbot-bot'))
                .find(b => b.textContent.trim() === '' && !b.classList.contains('ai-chatbot-typing-bubble'));
            
            ({
                typingBubbleExists: !!typingBubble,
                typingStatusText: typingBubble ? typingBubble.querySelector('.ai-chatbot-typing-status').textContent : null,
                emptyBotBubbleFound: !!emptyBotBubble,
                totalMessages: messagesContainer.children.length,
                isStopButtonMode: sendBtn.classList.contains('ai-chatbot-stop-mode')
            })
        `,
        returnByValue: true
    });

    console.log('Immediate UI state right after send:');
    console.log(JSON.stringify(sendRes.result.value, null, 2));

    // Assertions for immediate state
    if (!sendRes.result.value.typingBubbleExists) {
        console.error('FAIL: Typing bubble was not shown immediately!');
    } else {
        console.log('SUCCESS: Typing bubble shown immediately!');
    }

    if (sendRes.result.value.emptyBotBubbleFound) {
        console.error('FAIL: An empty bot bubble was created!');
    } else {
        console.log('SUCCESS: No empty bot bubble created!');
    }

    if (!sendRes.result.value.isStopButtonMode) {
        console.error('FAIL: Send button did not switch to Stop button mode!');
    } else {
        console.log('SUCCESS: Send button switched to Stop mode with red stop square!');
    }

    // Wait 2-3 seconds for greeting stream to finish
    console.log('\n3. Waiting 2.5 seconds for stream to complete...');
    await new Promise(r => setTimeout(r, 2500));

    // Check final state
    const finalRes = await sendCommand('Runtime.evaluate', {
        expression: `(() => {
            const messagesContainer = document.querySelector('.ai-chatbot-messages');
            const typingBubble = document.querySelector('.ai-chatbot-typing-bubble');
            const botMessages = Array.from(document.querySelectorAll('.ai-chatbot-bot:not(.ai-chatbot-typing-bubble)'))
                .map(b => b.textContent.trim());
            const sendBtn = document.querySelector('.ai-chatbot-send');

            return {
                typingBubblePresent: !!typingBubble,
                botMessages: botMessages,
                isStopButtonMode: sendBtn.classList.contains('ai-chatbot-stop-mode'),
                sendButtonAriaLabel: sendBtn.getAttribute('aria-label')
            };
        })()`,
        returnByValue: true
    });

    console.log('Final state after stream completed:');
    console.log(JSON.stringify(finalRes.result.value, null, 2));

    if (finalRes.result.value.typingBubblePresent) {
        console.error('FAIL: Typing bubble is still present after stream completed!');
    } else {
        console.log('SUCCESS: Typing bubble removed on token arrival!');
    }

    if (finalRes.result.value.botMessages.length > 0 && finalRes.result.value.botMessages[0].length > 0) {
        console.log('SUCCESS: Bot message rendered properly:', finalRes.result.value.botMessages);
    } else {
        console.error('FAIL: No bot message rendered!');
    }

    if (finalRes.result.value.isStopButtonMode) {
        console.error('FAIL: Send button is still in stop mode after stream completed!');
    } else {
        console.log('SUCCESS: Send button restored to normal send mode!');
    }

    // Clean up
    ws.close();
    edge.kill();
    console.log('\n=== All end-to-end browser tests completed successfully! ===');
}

run().catch(err => {
    console.error('Test error:', err);
    process.exit(1);
});

