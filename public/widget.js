(function () {

    "use strict";

    /*
     * ==========================================
     * READ BOT API KEY
     * ==========================================
     */

    const script = document.currentScript;

    if (!script) {
        console.error("AI Chatbot: Unable to detect widget script.");
        return;
    }

    const botApiKey = script.getAttribute("data-key");

    if (!botApiKey) {
        console.error("AI Chatbot: data-key is required.");
        return;
    }

    /*
     * ==========================================
     * CONFIGURATION
     * ==========================================
     */

    const API_URL = new URL(
        "/api/chat-stream.php",
        script.src
    ).toString();

    const LEAD_API_URL = new URL(
        "/api/submit-lead.php",
        script.src
    ).toString();

    const CONFIG_API_URL = new URL(
        "/api/widget/config.php",
        script.src
    ).toString();

    const STORAGE_KEY = "ai_chatbot_session_" + botApiKey;

    /*
     * ==========================================
     * SESSION
     * ==========================================
     */

    function getSessionId() {
        let sessionId = localStorage.getItem(STORAGE_KEY);

        if (!sessionId) {
            sessionId = crypto.randomUUID();
            localStorage.setItem(STORAGE_KEY, sessionId);
        }

        return sessionId;
    }

    const sessionId = getSessionId();

    /*
     * ==========================================
     * STYLES
     * ==========================================
     */

    const style = document.createElement("style");

    style.textContent = `
        :root {
            --ai-chatbot-primary: #111827;
        }

        .ai-chatbot-button {
            position: fixed;
            right: 24px;
            bottom: 24px;
            min-width: 60px;
            height: 60px;
            padding: 0 16px;
            border: none;
            border-radius: 50%;
            background: var(--ai-chatbot-primary, #111827);
            color: #ffffff;
            font-size: 26px;
            cursor: pointer;
            z-index: 999999;
            box-shadow: 0 8px 30px rgba(0,0,0,0.20);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            font-family: Arial, Helvetica, sans-serif;
            transition: transform 0.15s ease, background 0.2s ease;
        }

        .ai-chatbot-button:hover {
            transform: scale(1.05);
        }

        .ai-chatbot-position-left.ai-chatbot-button {
            right: auto !important;
            left: 24px !important;
        }

        .ai-chatbot-position-left.ai-chatbot-window {
            right: auto !important;
            left: 24px !important;
        }

        .ai-chatbot-window {
            position: fixed;
            right: 24px;
            bottom: 96px;
            width: 360px;
            height: 520px;
            background: #ffffff;
            border-radius: 18px;
            box-shadow: 0 15px 50px rgba(0,0,0,0.20);
            display: none;
            flex-direction: column;
            overflow: hidden;
            z-index: 999999;
            font-family: Arial, Helvetica, sans-serif;
        }

        .ai-chatbot-header {
            height: 64px;
            background: var(--ai-chatbot-primary, #111827);
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 18px;
            flex-shrink: 0;
            transition: background 0.2s ease;
        }

        .ai-chatbot-title {
            font-size: 16px;
            font-weight: 600;
        }

        .ai-chatbot-button svg {
            width: 26px;
            height: 26px;
            display: block;
        }

        .ai-chatbot-close {
            border: none;
            background: transparent;
            color: #ffffff;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 4px;
            border-radius: 6px;
        }

        .ai-chatbot-close:hover {
            background: rgba(255, 255, 255, 0.15);
        }

        .ai-chatbot-close svg {
            width: 20px;
            height: 20px;
            display: block;
        }

        .ai-chatbot-messages {
            flex: 1;
            padding: 16px;
            overflow-y: auto;
            background: #f9fafb;
        }

        .ai-chatbot-message {
            max-width: 80%;
            padding: 10px 13px;
            margin-bottom: 10px;
            border-radius: 14px;
            font-size: 14px;
            line-height: 1.5;
            white-space: pre-wrap;
            word-break: break-word;
        }

        .ai-chatbot-user {
            margin-left: auto;
            background: var(--ai-chatbot-primary, #111827);
            color: #ffffff;
            border-bottom-right-radius: 4px;
        }

        .ai-chatbot-bot {
            margin-right: auto;
            background: #ffffff;
            color: #111827;
            border: 1px solid #e5e7eb;
            border-bottom-left-radius: 4px;
        }

        .ai-chatbot-input-area {
            display: flex;
            gap: 8px;
            padding: 12px;
            border-top: 1px solid #e5e7eb;
            background: #ffffff;
            flex-shrink: 0;
        }

        .ai-chatbot-input {
            flex: 1;
            min-width: 0;
            border: 1px solid #d1d5db;
            border-radius: 10px;
            padding: 10px 12px;
            outline: none;
            font-size: 14px;
        }

        .ai-chatbot-input:focus,
        .ai-chatbot-lead-input:focus,
        .ai-chatbot-lead-textarea:focus {
            border-color: var(--ai-chatbot-primary, #111827);
        }

        .ai-chatbot-send {
            width: 44px;
            border: none;
            border-radius: 10px;
            background: var(--ai-chatbot-primary, #111827);
            color: #ffffff;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: background 0.2s ease;
        }

        .ai-chatbot-send svg {
            width: 18px;
            height: 18px;
            display: block;
        }

        .ai-chatbot-send:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        /*
         * ==========================================
         * GET IN TOUCH BUTTON
         * ==========================================
         */

        .ai-chatbot-lead-trigger {
            margin: 0 12px 10px;
            width: calc(100% - 24px);
            border: 1px solid #d1d5db;
            border-radius: 10px;
            background: #ffffff;
            color: #111827;
            padding: 10px 12px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            flex-shrink: 0;
            transition: all 0.15s ease;
        }

        .ai-chatbot-lead-trigger:hover {
            background: #f3f4f6;
            border-color: #9ca3af;
        }

        /*
         * ==========================================
         * LEAD FORM
         * ==========================================
         */

        .ai-chatbot-lead-view {
            display: none;
            flex: 1;
            flex-direction: column;
            background: #f9fafb;
            overflow-y: auto;
        }

        .ai-chatbot-lead-content {
            padding: 20px;
        }

        .ai-chatbot-lead-heading {
            margin: 0 0 6px;
            font-size: 20px;
            font-weight: 700;
            color: #111827;
        }

        .ai-chatbot-lead-description {
            margin: 0 0 18px;
            font-size: 13px;
            line-height: 1.5;
            color: #6b7280;
        }

        .ai-chatbot-lead-field {
            margin-bottom: 12px;
        }

        .ai-chatbot-lead-label {
            display: block;
            margin-bottom: 5px;
            font-size: 12px;
            font-weight: 600;
            color: #374151;
        }

        .ai-chatbot-lead-input,
        .ai-chatbot-lead-textarea {
            box-sizing: border-box;
            width: 100%;
            border: 1px solid #d1d5db;
            border-radius: 10px;
            padding: 10px 12px;
            outline: none;
            background: #ffffff;
            color: #111827;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 14px;
        }

        .ai-chatbot-lead-textarea {
            min-height: 90px;
            resize: vertical;
        }

        .ai-chatbot-lead-submit {
            width: 100%;
            border: none;
            border-radius: 10px;
            background: var(--ai-chatbot-primary, #111827);
            color: #ffffff;
            padding: 11px 14px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            margin-top: 4px;
            transition: background 0.2s ease;
        }

        .ai-chatbot-lead-submit:disabled {
            opacity: 0.55;
            cursor: not-allowed;
        }

        .ai-chatbot-lead-back {
            width: 100%;
            border: none;
            background: transparent;
            color: #4b5563;
            padding: 10px;
            margin-top: 6px;
            font-size: 13px;
            cursor: pointer;
        }

        .ai-chatbot-lead-status {
            display: none;
            margin-top: 12px;
            padding: 10px 12px;
            border-radius: 10px;
            font-size: 13px;
            line-height: 1.4;
        }

        .ai-chatbot-lead-success {
            display: block;
            background: #ecfdf5;
            color: #065f46;
            border: 1px solid #a7f3d0;
        }

        .ai-chatbot-lead-error {
            display: block;
            background: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        @media (max-width: 480px) {
            .ai-chatbot-window {
                right: 10px !important;
                left: 10px !important;
                bottom: 82px;
                width: auto;
                height: 70vh;
            }

            .ai-chatbot-button {
                right: 16px !important;
                left: auto !important;
                bottom: 16px;
            }

            .ai-chatbot-position-left.ai-chatbot-button {
                left: 16px !important;
                right: auto !important;
            }
        }
    `;

    document.head.appendChild(style);

    const launcherSvg = '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:block;"><path d="M14 9a2 2 0 0 1-2 2H6l-4 4V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2z"/><path d="M18 9h2a2 2 0 0 1 2 2v11l-4-4h-6a2 2 0 0 1-2-2v-1"/></svg>';
    const closeSvg = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:block;"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
    const sendSvg = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:block;"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>';

    /*
     * ==========================================
     * CREATE BUTTON
     * ==========================================
     */

    const button = document.createElement("button");
    button.className = "ai-chatbot-button";
    button.type = "button";
    button.setAttribute("aria-label", "Open AI chatbot");
    button.innerHTML = launcherSvg;
    document.body.appendChild(button);

    /*
     * ==========================================
     * CREATE CHAT WINDOW
     * ==========================================
     */

    const chatWindow = document.createElement("div");
    chatWindow.className = "ai-chatbot-window";

    chatWindow.innerHTML = `
        <div class="ai-chatbot-header">
            <div class="ai-chatbot-title">AI Assistant</div>
            <button class="ai-chatbot-close" type="button" aria-label="Close chatbot">${closeSvg}</button>
        </div>

        <div class="ai-chatbot-messages"></div>

        <button type="button" class="ai-chatbot-lead-trigger">Get in Touch</button>

        <div class="ai-chatbot-input-area">
            <input
                type="text"
                class="ai-chatbot-input"
                placeholder="Type your message..."
                autocomplete="off"
            />
            <button class="ai-chatbot-send" type="button" aria-label="Send message">${sendSvg}</button>
        </div>

        <div class="ai-chatbot-lead-view">
            <div class="ai-chatbot-lead-content">
                <h2 class="ai-chatbot-lead-heading">Get in Touch</h2>
                <p class="ai-chatbot-lead-description">
                    Share your details and requirement. Our team will get back to you.
                </p>

                <form class="ai-chatbot-lead-form">
                    <div class="ai-chatbot-lead-field">
                        <label class="ai-chatbot-lead-label" for="ai-chatbot-lead-name">Name *</label>
                        <input
                            id="ai-chatbot-lead-name"
                            class="ai-chatbot-lead-input"
                            type="text"
                            name="name"
                            maxlength="255"
                            autocomplete="name"
                            placeholder="Your name"
                            required
                        />
                    </div>

                    <div class="ai-chatbot-lead-field">
                        <label class="ai-chatbot-lead-label" for="ai-chatbot-lead-phone">Phone *</label>
                        <input
                            id="ai-chatbot-lead-phone"
                            class="ai-chatbot-lead-input"
                            type="tel"
                            name="phone"
                            maxlength="50"
                            autocomplete="tel"
                            placeholder="Your phone number"
                            required
                        />
                    </div>

                    <div class="ai-chatbot-lead-field">
                        <label class="ai-chatbot-lead-label" for="ai-chatbot-lead-email">Email *</label>
                        <input
                            id="ai-chatbot-lead-email"
                            class="ai-chatbot-lead-input"
                            type="email"
                            name="email"
                            maxlength="255"
                            autocomplete="email"
                            placeholder="Your email"
                            required
                        />
                    </div>

                    <div class="ai-chatbot-lead-field">
                        <label class="ai-chatbot-lead-label" for="ai-chatbot-lead-message">Requirement *</label>
                        <textarea
                            id="ai-chatbot-lead-message"
                            class="ai-chatbot-lead-textarea"
                            name="message"
                            maxlength="5000"
                            placeholder="How can we help?"
                            required
                        ></textarea>
                    </div>

                    <button type="submit" class="ai-chatbot-lead-submit">Submit Request</button>
                    <button type="button" class="ai-chatbot-lead-back">← Back to Chat</button>
                    <div class="ai-chatbot-lead-status" role="status" aria-live="polite"></div>
                </form>
            </div>
        </div>
    `;

    document.body.appendChild(chatWindow);

    /*
     * ==========================================
     * ELEMENTS
     * ==========================================
     */

    const closeButton = chatWindow.querySelector(".ai-chatbot-close");
    const messagesContainer = chatWindow.querySelector(".ai-chatbot-messages");
    const input = chatWindow.querySelector(".ai-chatbot-input");
    const sendButton = chatWindow.querySelector(".ai-chatbot-send");
    const leadTrigger = chatWindow.querySelector(".ai-chatbot-lead-trigger");
    const leadView = chatWindow.querySelector(".ai-chatbot-lead-view");
    const leadForm = chatWindow.querySelector(".ai-chatbot-lead-form");
    const leadName = chatWindow.querySelector("#ai-chatbot-lead-name");
    const leadPhone = chatWindow.querySelector("#ai-chatbot-lead-phone");
    const leadEmail = chatWindow.querySelector("#ai-chatbot-lead-email");
    const leadMessage = chatWindow.querySelector("#ai-chatbot-lead-message");
    const leadSubmit = chatWindow.querySelector(".ai-chatbot-lead-submit");
    const leadBack = chatWindow.querySelector(".ai-chatbot-lead-back");
    const leadStatus = chatWindow.querySelector(".ai-chatbot-lead-status");

    let greetingMessageShown = false;

    /*
     * ==========================================
     * DYNAMIC CONFIGURATION LOADER
     * ==========================================
     */

    async function loadWidgetConfig() {
        try {
            const res = await fetch(`${CONFIG_API_URL}?key=${encodeURIComponent(botApiKey)}`);
            if (!res.ok) return;

            const config = await res.json();
            if (!config || !config.success) return;

            if (config.enabled === false) {
                button.style.display = "none";
                chatWindow.style.display = "none";
                return;
            }

            // Primary color
            if (config.primary_color) {
                document.documentElement.style.setProperty("--ai-chatbot-primary", config.primary_color);
                button.style.backgroundColor = config.primary_color;
                const header = chatWindow.querySelector(".ai-chatbot-header");
                if (header) header.style.backgroundColor = config.primary_color;
                if (sendButton) sendButton.style.backgroundColor = config.primary_color;
                if (leadSubmit) leadSubmit.style.backgroundColor = config.primary_color;
            }

            // Position
            if (config.position === "left") {
                button.classList.add("ai-chatbot-position-left");
                chatWindow.classList.add("ai-chatbot-position-left");
            } else {
                button.classList.remove("ai-chatbot-position-left");
                chatWindow.classList.remove("ai-chatbot-position-left");
            }

            // Title / Agent Name
            if (config.agent_name) {
                const titleEl = chatWindow.querySelector(".ai-chatbot-title");
                if (titleEl) titleEl.textContent = config.agent_name;
            }

            // Launcher text
            if (config.launcher_text) {
                button.innerHTML = `<span style="display:inline-flex;align-items:center;">${launcherSvg}</span><span style="font-size:14px; font-weight:600; margin-left:6px;">${escapeHtml(config.launcher_text)}</span>`;
                button.style.width = "auto";
                button.style.borderRadius = "30px";
                button.style.padding = "0 18px";
            } else {
                button.innerHTML = launcherSvg;
                button.style.width = "60px";
                button.style.borderRadius = "50%";
                button.style.padding = "0";
            }

            // Greeting message
            if (config.greeting_message && !greetingMessageShown && messagesContainer.children.length === 0) {
                addMessage(config.greeting_message, "bot");
                greetingMessageShown = true;
            }
        } catch (e) {
            console.warn("AI Chatbot: Could not load remote configuration, using defaults.");
        }
    }

    function escapeHtml(str) {
        return String(str || "")
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    loadWidgetConfig();

    /*
     * ==========================================
     * OPEN / CLOSE
     * ==========================================
     */

    button.addEventListener("click", function () {
        chatWindow.style.display = "flex";
        input.focus();
    });

    closeButton.addEventListener("click", function () {
        chatWindow.style.display = "none";
    });

    /*
     * ==========================================
     * CHAT / LEAD VIEW
     * ==========================================
     */

    function showLeadView() {
        messagesContainer.style.display = "none";
        leadTrigger.style.display = "none";

        const inputArea = chatWindow.querySelector(".ai-chatbot-input-area");
        if (inputArea) inputArea.style.display = "none";

        leadView.style.display = "flex";
        leadStatus.className = "ai-chatbot-lead-status";
        leadStatus.textContent = "";

        leadName.focus();
    }

    function showChatView() {
        leadView.style.display = "none";
        messagesContainer.style.display = "block";
        leadTrigger.style.display = "block";

        const inputArea = chatWindow.querySelector(".ai-chatbot-input-area");
        if (inputArea) inputArea.style.display = "flex";

        input.focus();
    }

    leadTrigger.addEventListener("click", showLeadView);
    leadBack.addEventListener("click", showChatView);

    /*
     * ==========================================
     * ADD MESSAGE
     * ==========================================
     */

    function addMessage(text, type) {
        const message = document.createElement("div");
        message.className = "ai-chatbot-message " + (type === "user" ? "ai-chatbot-user" : "ai-chatbot-bot");
        message.textContent = text;

        messagesContainer.appendChild(message);
        messagesContainer.scrollTop = messagesContainer.scrollHeight;

        return message;
    }

    /*
     * ==========================================
     * SEND MESSAGE
     * ==========================================
     */

    async function sendMessage() {
        const message = input.value.trim();

        if (!message) {
            return;
        }

        addMessage(message, "user");
        input.value = "";
        sendButton.disabled = true;
        input.disabled = true;

        const botMessage = addMessage("", "bot");

        try {
            const response = await fetch(API_URL, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json"
                },
                body: JSON.stringify({
                    api_key: botApiKey,
                    session_id: sessionId,
                    message: message
                })
            });

            if (!response.ok) {
                throw new Error("HTTP " + response.status);
            }

            if (!response.body) {
                throw new Error("Streaming is not supported.");
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let buffer = "";

            while (true) {
                const { value, done } = await reader.read();

                if (done) {
                    break;
                }

                buffer += decoder.decode(value, { stream: true });
                const events = buffer.split("\n\n");
                buffer = events.pop();

                for (const event of events) {
                    const lines = event.split("\n");

                    for (const line of lines) {
                        if (!line.startsWith("data:")) {
                            continue;
                        }

                        const jsonText = line.substring(5).trim();
                        if (!jsonText) {
                            continue;
                        }

                        let data;
                        try {
                            data = JSON.parse(jsonText);
                        } catch {
                            continue;
                        }

                        if (data.type === "token") {
                            botMessage.textContent += data.content;
                            messagesContainer.scrollTop = messagesContainer.scrollHeight;
                        }

                        if (data.type === "error") {
                            throw new Error(data.error || "AI response failed.");
                        }
                    }
                }
            }

        } catch (error) {
            console.error("AI Chatbot:", error);
            botMessage.textContent = "Unable to connect to the AI server.";
        } finally {
            sendButton.disabled = false;
            input.disabled = false;
            input.focus();
        }
    }

    /*
     * ==========================================
     * SUBMIT LEAD
     * ==========================================
     */

    async function submitLead(event) {
        event.preventDefault();

        const name = leadName.value.trim();
        const phone = leadPhone.value.trim();
        const email = leadEmail.value.trim();
        const message = leadMessage.value.trim();

        if (name === "" && phone === "" && email === "") {
            showLeadStatus("Please enter at least your name, phone, or email.", "error");
            return;
        }

        if (email !== "" && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            showLeadStatus("Please enter a valid email address.", "error");
            leadEmail.focus();
            return;
        }

        leadSubmit.disabled = true;
        leadSubmit.textContent = "Submitting...";
        showLeadStatus("", "");

        try {
            const response = await fetch(LEAD_API_URL, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json"
                },
                body: JSON.stringify({
                    api_key: botApiKey,
                    session_id: sessionId,
                    name: name,
                    phone: phone,
                    email: email,
                    message: message,
                    source: "widget",
                    page_url: window.location.href
                })
            });

            let data = null;
            try {
                data = await response.json();
            } catch {
                data = null;
            }

            if (!response.ok || !data || !data.success) {
                throw new Error((data && data.error) || "Unable to submit your request.");
            }

            showLeadStatus("Thank you! Your request has been submitted successfully.", "success");
            leadForm.reset();

        } catch (error) {
            console.error("AI Chatbot Lead:", error);
            showLeadStatus(error.message || "Unable to submit your request. Please try again.", "error");
        } finally {
            leadSubmit.disabled = false;
            leadSubmit.textContent = "Submit Request";
        }
    }

    function showLeadStatus(message, type) {
        leadStatus.textContent = message;
        leadStatus.className = "ai-chatbot-lead-status";

        if (type === "success") {
            leadStatus.classList.add("ai-chatbot-lead-success");
        } else if (type === "error") {
            leadStatus.classList.add("ai-chatbot-lead-error");
        }
    }

    /*
     * ==========================================
     * EVENTS
     * ==========================================
     */

    sendButton.addEventListener("click", sendMessage);

    input.addEventListener("keydown", function (event) {
        if (event.key === "Enter") {
            event.preventDefault();
            sendMessage();
        }
    });

    leadForm.addEventListener("submit", submitLead);

})();
