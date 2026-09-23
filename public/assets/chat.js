const messageInput = document.getElementById("message-input");
const sendButton = document.getElementById("send-button");
const chatMessages = document.getElementById("chat-messages");

const STORAGE_KEY = "ai_chatbot_session_id";

/*
 * Public bot API key.
 *
 * This key identifies the chatbot.
 * It is safe to expose in frontend code.
 */
const BOT_API_KEY = "pk_live_demo_123456789";

function getSessionId() {
    let sessionId = localStorage.getItem(STORAGE_KEY);

    if (!sessionId) {
        sessionId = crypto.randomUUID();
        localStorage.setItem(
            STORAGE_KEY,
            sessionId
        );
    }

    return sessionId;
}

const sessionId = getSessionId();

function addMessage(text, type) {

    const message =
        document.createElement("div");

    message.classList.add(
        "message",
        type === "user"
            ? "user-message"
            : "bot-message"
    );

    message.textContent = text;

    chatMessages.appendChild(message);

    chatMessages.scrollTop =
        chatMessages.scrollHeight;

    return message;
}

async function sendMessage() {

    const message =
        messageInput.value.trim();

    if (!message) {
        return;
    }

    addMessage(
        message,
        "user"
    );

    messageInput.value = "";

    sendButton.disabled = true;
    messageInput.disabled = true;

    const botMessage =
        addMessage(
            "",
            "bot"
        );

    try {

        const response = await fetch(
            "/api/chat-stream.php",
            {
                method: "POST",

                headers: {
                    "Content-Type":
                        "application/json"
                },

                body: JSON.stringify({
                    api_key: BOT_API_KEY,
                    session_id: sessionId,
                    message: message
                })
            }
        );

        if (!response.ok) {

            throw new Error(
                "HTTP " + response.status
            );
        }

        if (!response.body) {

            throw new Error(
                "Streaming is not supported."
            );
        }

        const reader =
            response.body.getReader();

        const decoder =
            new TextDecoder();

        let buffer = "";

        while (true) {

            const {
                value,
                done
            } = await reader.read();

            if (done) {
                break;
            }

            buffer +=
                decoder.decode(
                    value,
                    {
                        stream: true
                    }
                );

            const events =
                buffer.split("\n\n");

            buffer =
                events.pop();

            for (const event of events) {

                const lines =
                    event.split("\n");

                for (const line of lines) {

                    if (
                        !line.startsWith(
                            "data:"
                        )
                    ) {
                        continue;
                    }

                    const jsonText =
                        line
                            .substring(5)
                            .trim();

                    if (!jsonText) {
                        continue;
                    }

                    let data;

                    try {

                        data =
                            JSON.parse(
                                jsonText
                            );

                    } catch {

                        continue;
                    }

                    /*
                     * Streaming token
                     */

                    if (
                        data.type ===
                        "token"
                    ) {

                        botMessage.textContent +=
                            data.content;

                        chatMessages.scrollTop =
                            chatMessages
                                .scrollHeight;
                    }

                    /*
                     * Server-side error
                     */

                    if (
                        data.type ===
                        "error"
                    ) {

                        throw new Error(
                            data.error ||
                            "AI response failed."
                        );
                    }
                }
            }
        }

    } catch (error) {

        console.error(error);

        botMessage.textContent =
            "Unable to connect to the AI server.";

    } finally {

        sendButton.disabled = false;
        messageInput.disabled = false;

        messageInput.focus();
    }
}

sendButton.addEventListener(
    "click",
    sendMessage
);

messageInput.addEventListener(
    "keydown",
    function (event) {

        if (event.key === "Enter") {

            event.preventDefault();

            sendMessage();
        }
    }
);