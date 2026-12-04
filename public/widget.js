(function () {

    "use strict";

    /*
     * ==========================================
     * READ BOT API KEY
     * ==========================================
     */

    const script = document.currentScript || document.querySelector('script[src*="widget.js"]') || document.querySelector('script[data-key]');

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

    const apiBase = (script.getAttribute("data-api-base") || "").trim() || script.src;

    const API_URL = new URL(
        "/api/chat-stream.php",
        apiBase
    ).toString();

    const LEAD_API_URL = new URL(
        "/api/submit-lead.php",
        apiBase
    ).toString();

    const CONFIG_API_URL = new URL(
        "/api/widget/config.php",
        apiBase
    ).toString();

    const PRESENCE_API_URL = new URL(
        "/api/widget/presence.php",
        apiBase
    ).toString();

    const MESSAGES_API_URL = new URL(
        "/api/widget/messages.php",
        apiBase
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
            --ai-chatbot-width: 360px;
            --ai-chatbot-height: 520px;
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
            width: var(--ai-chatbot-width, 360px);
            height: var(--ai-chatbot-height, 520px);
            max-width: calc(100vw - 48px);
            max-height: calc(100vh - 120px);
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

        .ai-chatbot-bot p {
            margin: 0 0 8px 0;
        }

        .ai-chatbot-bot p:last-child {
            margin-bottom: 0;
        }

        .ai-chatbot-bot pre {
            background: #1f2937;
            color: #f3f4f6;
            padding: 8px 10px;
            border-radius: 8px;
            overflow-x: auto;
            font-size: 12px;
            margin: 6px 0;
        }

        .ai-chatbot-bot code {
            background: #f3f4f6;
            color: #1f2937;
            padding: 2px 4px;
            border-radius: 4px;
            font-size: 12px;
            font-family: monospace;
        }

        .ai-chatbot-bot pre code {
            background: transparent;
            color: inherit;
            padding: 0;
        }

        .ai-chatbot-bot ul,
        .ai-chatbot-bot ol {
            margin: 4px 0 8px 18px;
            padding: 0;
        }

        .ai-chatbot-bot li {
            margin-bottom: 3px;
        }

        .ai-chatbot-bot a {
            color: var(--ai-chatbot-primary, #2563eb);
            text-decoration: underline;
        }

        /*
         * Typing indicator bubble
         */
        .ai-chatbot-typing-bubble {
            margin-right: auto;
            background: #ffffff;
            color: #4b5563;
            border: 1px solid #e5e7eb;
            border-radius: 14px;
            border-bottom-left-radius: 4px;
            padding: 10px 14px;
            margin-bottom: 10px;
            max-width: 80%;
            display: flex;
            flex-direction: column;
            gap: 6px;
            box-shadow: 0 1px 2px rgba(0,0,0,0.04);
        }

        .ai-chatbot-typing-dots {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            height: 14px;
        }

        .ai-chatbot-typing-dot {
            width: 6px;
            height: 6px;
            background: #9ca3af;
            border-radius: 50%;
            display: inline-block;
            animation: aiChatbotBounce 1.4s infinite ease-in-out both;
        }

        .ai-chatbot-typing-dot:nth-child(1) {
            animation-delay: 0s;
        }

        .ai-chatbot-typing-dot:nth-child(2) {
            animation-delay: 0.18s;
        }

        .ai-chatbot-typing-dot:nth-child(3) {
            animation-delay: 0.36s;
        }

        @keyframes aiChatbotBounce {
            0%, 80%, 100% {
                transform: scale(0.6);
                opacity: 0.4;
            }
            40% {
                transform: scale(1.1);
                opacity: 1;
                background: var(--ai-chatbot-primary, #111827);
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .ai-chatbot-typing-dot {
                animation: none;
                opacity: 0.8;
            }
        }

        .ai-chatbot-typing-status {
            font-size: 11px;
            color: #6b7280;
            font-style: italic;
            line-height: 1.3;
        }

        /*
         * Error bubble & Retry
         */
        .ai-chatbot-error-bubble {
            background: #fef2f2 !important;
            border: 1px solid #fecaca !important;
            color: #991b1b !important;
        }

        .ai-chatbot-retry-btn {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            margin-top: 6px;
            padding: 4px 10px;
            font-size: 12px;
            font-weight: 600;
            color: #991b1b;
            background: #ffffff;
            border: 1px solid #fca5a5;
            border-radius: 6px;
            cursor: pointer;
            transition: background 0.15s ease;
        }

        .ai-chatbot-retry-btn:hover {
            background: #fee2e2;
        }

        /* Stop button mode */
        .ai-chatbot-send.ai-chatbot-stop-mode {
            background: #dc2626 !important;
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
                width: auto !important;
                max-width: calc(100vw - 20px) !important;
                height: 70vh !important;
                max-height: calc(100vh - 96px) !important;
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
    const stopSvg = '<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" style="display:block;"><rect x="4" y="4" width="16" height="16" rx="2" ry="2"/></svg>';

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

        <div class="ai-chatbot-messages" role="log" aria-live="polite"></div>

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
     * DYNAMIC CONFIGURATION LOADER (WITH SESSION CACHE)
     * ==========================================
     */

    function applyWidgetConfig(config) {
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

        // Dimensions (Width & Height)
        if (config.widget_width || config.widget_height) {
            let width = Number(config.widget_width) || 360;
            let height = Number(config.widget_height) || 520;
            if (width < 280) width = 280;
            if (width > 600) width = 600;
            if (height < 400) height = 400;
            if (height > 800) height = 800;

            document.documentElement.style.setProperty("--ai-chatbot-width", width + "px");
            document.documentElement.style.setProperty("--ai-chatbot-height", height + "px");

            if (chatWindow) {
                chatWindow.style.setProperty("--ai-chatbot-width", width + "px");
                chatWindow.style.setProperty("--ai-chatbot-height", height + "px");
                if (window.innerWidth > 480) {
                    chatWindow.style.width = width + "px";
                    chatWindow.style.height = height + "px";
                }
            }
        }

        // Greeting message
        if (config.greeting_message && !greetingMessageShown && messagesContainer.children.length === 0) {
            addMessage(sanitizeGreeting(config.greeting_message), "bot");
            greetingMessageShown = true;
        }
    }

    window.addEventListener("resize", () => {
        if (!chatWindow) return;
        if (window.innerWidth <= 480) {
            chatWindow.style.width = "";
            chatWindow.style.height = "";
        } else {
            const w = getComputedStyle(chatWindow).getPropertyValue("--ai-chatbot-width") || "360px";
            const h = getComputedStyle(chatWindow).getPropertyValue("--ai-chatbot-height") || "520px";
            chatWindow.style.width = w.trim();
            chatWindow.style.height = h.trim();
        }
    });

    async function loadWidgetConfig() {
        const cacheKey = "ai_chatbot_cfg_" + botApiKey;
        try {
            const cached = sessionStorage.getItem(cacheKey);
            if (cached) {
                applyWidgetConfig(JSON.parse(cached));
            }
        } catch (_) {}

        try {
            const res = await fetch(`${CONFIG_API_URL}?key=${encodeURIComponent(botApiKey)}`);
            if (!res.ok) return;

            const config = await res.json();
            if (config && config.success) {
                applyWidgetConfig(config);
                try {
                    sessionStorage.setItem(cacheKey, JSON.stringify(config));
                } catch (_) {}
            }
        } catch (e) {
            console.warn("AI Chatbot: Could not load remote configuration, using defaults.");
        }
    }

    function sanitizeGreeting(text) {
        if (!text) return "Hello! How can I assist you today?";
        let cleaned = String(text).trim();
        cleaned = cleaned.replace(/Hello!\s*[,.]+\s*How can I assist you today\?/i, "Hello! How can I assist you today?");
        cleaned = cleaned.replace(/([!?.])\s*[,.]+\s*([A-Za-z])/g, "$1 $2");
        return cleaned;
    }

    function escapeHtml(str) {
        return String(str || "")
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    function renderMarkdown(raw) {
        if (!raw) return "";

        // 1. Escape HTML special characters for safety
        let escaped = escapeHtml(raw);

        // 2. Fenced code blocks ```lang\ncode\n```
        const codeBlocks = [];
        escaped = escaped.replace(/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g, function (_, lang, code) {
            const placeholder = `__CB_${codeBlocks.length}__`;
            const langClass = lang ? ` class="language-${lang}"` : "";
            codeBlocks.push(`<pre><code${langClass}>${code.trim()}</code></pre>`);
            return placeholder;
        });

        // 3. Inline code `code`
        escaped = escaped.replace(/`([^`\n]+)`/g, "<code>$1</code>");

        // 4. Bold **text**
        escaped = escaped.replace(/\*\*([^*]+)\*\*/g, "<strong>$1</strong>");

        // 5. Italic *text* or _text_
        escaped = escaped.replace(/(^|[^*])\*([^*]+)\*([^*]|$)/g, "$1<em>$2</em>$3");

        // 6. Safe links [text](url) - only http(s) or mailto
        escaped = escaped.replace(/\[([^\]]+)\]\((https?:\/\/[^\s<)]+|mailto:[^\s<)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>');

        // 7. Unordered lists (- item or * item)
        escaped = escaped.replace(/((?:^[ \t]*[-*][ \t]+[^\n]+(?:\n|$))+)/gm, function (match) {
            const items = match.trim().split("\n").map(function (line) {
                return `<li>${line.replace(/^[ \t]*[-*][ \t]+/, "")}</li>`;
            }).join("");
            return `<ul>${items}</ul>`;
        });

        // 8. Ordered lists (1. item)
        escaped = escaped.replace(/((?:^[ \t]*\d+\.[ \t]+[^\n]+(?:\n|$))+)/gm, function (match) {
            const items = match.trim().split("\n").map(function (line) {
                return `<li>${line.replace(/^[ \t]*\d+\.[ \t]+/, "")}</li>`;
            }).join("");
            return `<ol>${items}</ol>`;
        });

        // 9. Convert newlines to breaks outside code blocks
        escaped = escaped.replace(/\n\n+/g, "<br><br>").replace(/\n/g, "<br>");

        // 10. Restore code blocks
        codeBlocks.forEach(function (block, idx) {
            escaped = escaped.replace(`__CB_${idx}__`, block);
        });

        return escaped;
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
        pollLiveMessages();
        if (!livePollingInterval) {
            livePollingInterval = setInterval(pollLiveMessages, 3000);
        }
    });

    closeButton.addEventListener("click", function () {
        chatWindow.style.display = "none";
        if (livePollingInterval) {
            clearInterval(livePollingInterval);
            livePollingInterval = null;
        }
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
     * SCROLLING & STREAMING STATE
     * ==========================================
     */

    let isStreaming = false;
    let activeAbortController = null;
    let lastUserMessage = "";
    let shouldAutoScroll = true;

    messagesContainer.addEventListener("scroll", function () {
        const threshold = 60;
        const atBottom = (messagesContainer.scrollHeight - messagesContainer.scrollTop - messagesContainer.clientHeight) <= threshold;
        shouldAutoScroll = atBottom;
    });

    let lastPolledMessageId = 0;
    let livePollingInterval = null;

    function pingPresence() {
        try {
            fetch(PRESENCE_API_URL, {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    key: botApiKey,
                    session_id: sessionId,
                    current_url: window.location.href,
                    referrer: document.referrer
                })
            }).catch(function () {});
        } catch (_) {}
    }

    async function pollLiveMessages() {
        if (!chatWindow || chatWindow.style.display !== "flex") return;
        try {
            const url = `${MESSAGES_API_URL}?key=${encodeURIComponent(botApiKey)}&session_id=${encodeURIComponent(sessionId)}&after_id=${lastPolledMessageId}`;
            const res = await fetch(url);
            if (!res.ok) return;
            const data = await res.json();
            if (data && data.success && Array.isArray(data.messages)) {
                for (const msg of data.messages) {
                    const id = Number(msg.id);
                    if (id > lastPolledMessageId) {
                        lastPolledMessageId = id;
                        if (msg.role === "agent" || (msg.is_human && msg.role !== "user")) {
                            addMessage(msg.content, "agent", msg.author_name);
                        }
                    }
                }
            }
        } catch (_) {}
    }

    pingPresence();
    setInterval(pingPresence, 60000);

    /*
     * ==========================================
     * ADD MESSAGE
     * ==========================================
     */

    function addMessage(text, type, authorName) {
        const message = document.createElement("div");
        if (type === "user") {
            message.className = "ai-chatbot-message ai-chatbot-user";
            message.textContent = text;
        } else if (type === "agent") {
            message.className = "ai-chatbot-message ai-chatbot-bot ai-chatbot-agent";
            const badge = `<div style="font-size:10px;font-weight:700;color:#4f46e5;margin-bottom:4px;display:flex;align-items:center;gap:4px;"><span style="display:inline-block;width:6px;height:6px;border-radius:50%;background:#10b981;"></span> ${escapeHtml(authorName || "Live Agent")}</div>`;
            message.innerHTML = badge + renderMarkdown(text);
        } else {
            message.className = "ai-chatbot-message ai-chatbot-bot";
            message.innerHTML = renderMarkdown(text);
        }

        messagesContainer.appendChild(message);
        if (shouldAutoScroll) {
            messagesContainer.scrollTop = messagesContainer.scrollHeight;
        }

        return message;
    }

    function showErrorWithRetry(errorMessage) {
        const errBubble = document.createElement("div");
        errBubble.className = "ai-chatbot-message ai-chatbot-bot ai-chatbot-error-bubble";

        const errText = document.createElement("div");
        errText.textContent = errorMessage || "Unable to connect to the AI server.";
        errBubble.appendChild(errText);

        if (lastUserMessage) {
            const retryBtn = document.createElement("button");
            retryBtn.type = "button";
            retryBtn.className = "ai-chatbot-retry-btn";
            retryBtn.innerHTML = "↻ Retry";
            retryBtn.addEventListener("click", function () {
                errBubble.remove();
                sendMessage(lastUserMessage);
            });
            errBubble.appendChild(retryBtn);
        }

        messagesContainer.appendChild(errBubble);
        if (shouldAutoScroll) {
            messagesContainer.scrollTop = messagesContainer.scrollHeight;
        }
    }

    /*
     * ==========================================
     * SEND MESSAGE & REAL-TIME STREAMING
     * ==========================================
     */

    async function sendMessage(retryText) {
        const message = typeof retryText === "string" ? retryText.trim() : input.value.trim();

        if (!message) {
            return;
        }

        if (isStreaming) {
            return;
        }

        lastUserMessage = message;

        if (typeof retryText !== "string") {
            addMessage(message, "user");
            input.value = "";
        }

        // Set streaming state & switch send button to Stop button
        isStreaming = true;
        input.disabled = true;
        sendButton.disabled = false;
        sendButton.innerHTML = stopSvg;
        sendButton.classList.add("ai-chatbot-stop-mode");
        sendButton.setAttribute("aria-label", "Stop generating");
        sendButton.setAttribute("title", "Stop generating");
        shouldAutoScroll = true;

        // Processing state: NEVER create an empty bot bubble!
        // Show typing indicator bubble with 3 animated dots and updating status line
        const typingIndicator = document.createElement("div");
        typingIndicator.className = "ai-chatbot-typing-bubble";
        typingIndicator.setAttribute("role", "status");
        typingIndicator.setAttribute("aria-live", "polite");
        typingIndicator.innerHTML = `
            <div class="ai-chatbot-typing-dots">
                <span class="ai-chatbot-typing-dot"></span>
                <span class="ai-chatbot-typing-dot"></span>
                <span class="ai-chatbot-typing-dot"></span>
            </div>
            <div class="ai-chatbot-typing-status">Understanding your question...</div>
        `;
        messagesContainer.appendChild(typingIndicator);
        if (shouldAutoScroll) {
            messagesContainer.scrollTop = messagesContainer.scrollHeight;
        }

        const statusEl = typingIndicator.querySelector(".ai-chatbot-typing-status");

        // Timed fallbacks in case network / server events are delayed
        let currentStatusStep = 1;
        const timer1 = setTimeout(function () {
            if (currentStatusStep < 2 && statusEl && typingIndicator.parentNode) {
                statusEl.textContent = "Searching your documents...";
                currentStatusStep = 2;
            }
        }, 1000);

        const timer2 = setTimeout(function () {
            if (currentStatusStep < 3 && statusEl && typingIndicator.parentNode) {
                statusEl.textContent = "Writing the answer...";
                currentStatusStep = 3;
            }
        }, 2400);

        activeAbortController = new AbortController();
        const abortSignal = activeAbortController.signal;

        // Dynamic activity-based timeout:
        // Initial connection / TTFT timeout: 45s (handles cold-start / heavy prompt evaluation)
        // Inactivity timeout: 20s between subsequent chunks once streaming begins
        let timeoutId = setTimeout(function () {
            if (isStreaming && activeAbortController) {
                activeAbortController.abort("timeout");
            }
        }, 45000);

        function resetActivityTimeout(ms) {
            clearTimeout(timeoutId);
            timeoutId = setTimeout(function () {
                if (isStreaming && activeAbortController) {
                    activeAbortController.abort("timeout");
                }
            }, ms || 20000);
        }

        let botMessage = null;
        let accumulatedText = "";
        let renderPending = false;

        function scheduleRender() {
            if (!renderPending) {
                renderPending = true;
                requestAnimationFrame(function () {
                    renderPending = false;
                    if (botMessage) {
                        botMessage.innerHTML = renderMarkdown(accumulatedText);
                        if (shouldAutoScroll) {
                            messagesContainer.scrollTop = messagesContainer.scrollHeight;
                        }
                    }
                });
            }
        }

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
                }),
                signal: abortSignal
            });

            if (!response.ok) {
                let errDetail = "HTTP " + response.status;
                try {
                    const errJson = await response.json();
                    if (errJson && errJson.error) {
                        errDetail = errJson.error;
                    }
                } catch {
                    // Ignore JSON parse error on non-200
                }
                throw new Error(errDetail);
            }

            if (!response.body) {
                throw new Error("Streaming is not supported by your browser.");
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let buffer = "";

            while (true) {
                const { value, done } = await reader.read();

                if (done) {
                    break;
                }

                resetActivityTimeout(20000);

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

                        // Server-sent status event
                        if (data.type === "status") {
                            if (statusEl && typingIndicator.parentNode) {
                                if (data.status === "retrieving") {
                                    statusEl.textContent = data.message || "Searching your documents...";
                                    currentStatusStep = 2;
                                } else if (data.status === "generating") {
                                    statusEl.textContent = data.message || "Writing the answer...";
                                    currentStatusStep = 3;
                                } else if (data.message) {
                                    statusEl.textContent = data.message;
                                }
                            }
                            continue;
                        }

                        // Token event: on FIRST token, swap typing indicator for the real bubble
                        if (data.type === "token") {
                            clearTimeout(timer1);
                            clearTimeout(timer2);

                            if (typingIndicator && typingIndicator.parentNode) {
                                typingIndicator.parentNode.removeChild(typingIndicator);
                            }

                            if (!botMessage) {
                                botMessage = addMessage("", "bot");
                            }

                            accumulatedText += data.content;
                            scheduleRender();
                        }

                        if (data.type === "error") {
                            throw new Error(data.error || "AI response failed.");
                        }
                    }
                }
            }

            // Ensure final text is completely rendered
            if (botMessage) {
                botMessage.innerHTML = renderMarkdown(accumulatedText);
                if (shouldAutoScroll) {
                    messagesContainer.scrollTop = messagesContainer.scrollHeight;
                }
            }

        } catch (error) {
            clearTimeout(timer1);
            clearTimeout(timer2);

            if (typingIndicator && typingIndicator.parentNode) {
                typingIndicator.parentNode.removeChild(typingIndicator);
            }

            const isTimeout = abortSignal.aborted && abortSignal.reason === "timeout";
            const isUserStop = abortSignal.aborted && abortSignal.reason === "user_stop";

            if (isUserStop) {
                // User intentionally stopped generation: preserve partial answer
                if (botMessage) {
                    botMessage.innerHTML = renderMarkdown(accumulatedText);
                }
            } else if (isTimeout) {
                if (!botMessage) {
                    showErrorWithRetry("Response timed out. The server took too long to reply.");
                } else {
                    botMessage.innerHTML = renderMarkdown(accumulatedText) + '<p style="color:#dc2626;font-size:12px;margin-top:6px;">[Response timed out]</p>';
                }
            } else {
                console.error("AI Chatbot:", error);
                if (!botMessage) {
                    showErrorWithRetry(error && error.message ? error.message : "Unable to connect to the AI server.");
                } else {
                    botMessage.innerHTML = renderMarkdown(accumulatedText) + '<p style="color:#dc2626;font-size:12px;margin-top:6px;">[Connection lost]</p>';
                }
            }
        } finally {
            clearTimeout(timeoutId);
            clearTimeout(timer1);
            clearTimeout(timer2);

            if (typingIndicator && typingIndicator.parentNode) {
                typingIndicator.parentNode.removeChild(typingIndicator);
            }

            isStreaming = false;
            activeAbortController = null;
            sendButton.innerHTML = sendSvg;
            sendButton.classList.remove("ai-chatbot-stop-mode");
            sendButton.setAttribute("aria-label", "Send message");
            sendButton.removeAttribute("title");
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

    sendButton.addEventListener("click", function () {
        if (isStreaming) {
            if (activeAbortController) {
                activeAbortController.abort("user_stop");
            }
            return;
        }
        sendMessage();
    });

    input.addEventListener("keydown", function (event) {
        if (event.key === "Enter" && !event.shiftKey) {
            event.preventDefault();
            if (!isStreaming) {
                sendMessage();
            }
        }
    });

    leadForm.addEventListener("submit", submitLead);

})();
