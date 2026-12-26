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

    const FORMS_SUBMIT_API_URL = new URL(
        "/api/forms/submit.php",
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

    const FEEDBACK_API_URL = new URL(
        "/api/widget/feedback.php",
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

    let sessionId = getSessionId();

    /*
     * ==========================================
     * STYLES
     * ==========================================
     */

    const style = document.createElement("style");

    style.textContent = `
        :root {
            --ai-chatbot-primary: #111827;
            --ai-chatbot-user-bg: #111827;
            --ai-chatbot-ai-bg: #f3f4f6;
            --ai-chatbot-bg: #f9fafb;
            --ai-chatbot-surface: #ffffff;
            --ai-chatbot-text: #111827;
            --ai-chatbot-muted: #6b7280;
            --ai-chatbot-border: #e5e7eb;
            --ai-chatbot-font: Arial, Helvetica, sans-serif;
            --ai-chatbot-font-size: 14px;
            --ai-chatbot-radius: 16px;
            --ai-chatbot-width: 360px;
            --ai-chatbot-height: 520px;
            --ai-chatbot-z: 999999;
        }

        .ai-chatbot-hidden {
            display: none !important;
        }

        .ai-chatbot-button {
            position: fixed;
            top: var(--ai-btn-top, auto);
            right: var(--ai-btn-right, 24px);
            bottom: var(--ai-btn-bottom, 24px);
            left: var(--ai-btn-left, auto);
            min-width: 0px;
            width: var(--ai-btn-width, 60px);
            height: 60px;
            padding: var(--ai-btn-padding, 0px);
            border: none;
            border-radius: var(--ai-btn-radius, 50%);
            background: var(--ai-btn-bg, var(--ai-chatbot-primary, #111827));
            color: #ffffff;
            font-size: 26px;
            cursor: pointer;
            z-index: var(--ai-chatbot-z, 999999);
            box-shadow: 0 8px 30px rgba(0,0,0,0.20);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            font-family: var(--ai-chatbot-font, Arial, Helvetica, sans-serif);
            transition: transform 0.15s ease, background 0.2s ease;
            touch-action: none;
        }

        .ai-chatbot-unread-badge {
            position: absolute;
            top: -4px;
            right: -4px;
            min-width: 20px;
            height: 20px;
            padding: 0 5px;
            border-radius: 999px;
            background: #ef4444;
            color: #ffffff;
            font-size: 11px;
            font-weight: 700;
            display: none;
            align-items: center;
            justify-content: center;
            border: 2px solid #ffffff;
            box-sizing: border-box;
        }

        .ai-chatbot-proactive {
            position: fixed;
            z-index: var(--ai-chatbot-z, 999999);
            max-width: 260px;
            background: var(--ai-chatbot-surface, #ffffff);
            color: var(--ai-chatbot-text, #111827);
            border: 1px solid var(--ai-chatbot-border, #e5e7eb);
            border-radius: 12px;
            padding: 10px 30px 10px 14px;
            font-family: var(--ai-chatbot-font, Arial, Helvetica, sans-serif);
            font-size: 13px;
            line-height: 1.4;
            box-shadow: 0 10px 25px rgba(0,0,0,0.14);
            display: none;
            cursor: pointer;
        }

        .ai-chatbot-proactive-close {
            position: absolute;
            top: 6px;
            right: 8px;
            background: none;
            border: none;
            color: var(--ai-chatbot-muted, #6b7280);
            font-size: 15px;
            cursor: pointer;
            line-height: 1;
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
            background: var(--ai-chatbot-surface, #ffffff);
            color: var(--ai-chatbot-text, #111827);
            border: 1px solid var(--ai-chatbot-border, #e5e7eb);
            border-radius: var(--ai-chatbot-radius, 18px);
            box-shadow: 0 15px 50px rgba(0,0,0,0.20);
            display: none;
            flex-direction: column;
            overflow: hidden;
            z-index: var(--ai-chatbot-z, 999999);
            font-family: var(--ai-chatbot-font, Arial, Helvetica, sans-serif);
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
            background: var(--ai-chatbot-bg, #f9fafb);
        }

        .ai-chatbot-message {
            max-width: 80%;
            padding: 10px 13px;
            margin-bottom: 10px;
            border-radius: calc(var(--ai-chatbot-radius, 16px) * 0.85);
            font-size: var(--ai-chatbot-font-size, 14px);
            line-height: 1.5;
            white-space: pre-wrap;
            word-break: break-word;
        }

        .ai-chatbot-user {
            margin-left: auto;
            background: var(--ai-chatbot-user-bg, var(--ai-chatbot-primary, #111827));
            color: #ffffff;
            border-bottom-right-radius: 4px;
        }

        .ai-chatbot-bot {
            margin-right: auto;
            background: var(--ai-chatbot-ai-bg, #ffffff);
            color: var(--ai-chatbot-text, #111827);
            border: 1px solid var(--ai-chatbot-border, #e5e7eb);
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

        .ai-chatbot-quick-replies {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            padding: 8px 12px 4px;
            background: var(--ai-chatbot-bg, #f9fafb);
        }

        .ai-chatbot-quick-reply-btn {
            background: var(--ai-chatbot-surface, #ffffff);
            color: var(--ai-chatbot-primary, #111827);
            border: 1px solid var(--ai-chatbot-border, #e5e7eb);
            border-radius: 999px;
            padding: 5px 11px;
            font-size: 12px;
            font-weight: 500;
            cursor: pointer;
            font-family: inherit;
            transition: background 0.15s ease, color 0.15s ease;
        }

        .ai-chatbot-quick-reply-btn:hover {
            background: var(--ai-chatbot-primary, #111827);
            color: #ffffff;
        }

        .ai-chatbot-handover-bar {
            display: flex;
            gap: 6px;
            padding: 6px 12px;
            background: var(--ai-chatbot-surface, #ffffff);
            border-top: 1px solid var(--ai-chatbot-border, #e5e7eb);
            flex-wrap: wrap;
        }

        .ai-chatbot-handover-btn {
            flex: 1;
            min-width: 90px;
            padding: 6px 10px;
            border-radius: 8px;
            border: 1px solid var(--ai-chatbot-border, #e5e7eb);
            background: var(--ai-chatbot-bg, #f9fafb);
            color: var(--ai-chatbot-text, #111827);
            font-size: 11.5px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            text-align: center;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 4px;
            font-family: inherit;
        }

        .ai-chatbot-handover-btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .ai-chatbot-human-btn {
            border-color: var(--ai-chatbot-primary, #111827);
            color: var(--ai-chatbot-primary, #111827);
        }

        .ai-chatbot-handover-status-banner {
            padding: 7px 12px;
            font-size: 11.5px;
            font-weight: 600;
            line-height: 1.35;
            border-bottom: 1px solid var(--ai-chatbot-border, #e5e7eb);
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .ai-chatbot-status-waiting {
            background: #fffbeb;
            color: #92400e;
        }

        .ai-chatbot-status-connected {
            background: #ecfdf5;
            color: #065f46;
        }

        .ai-chatbot-status-resolved {
            background: #f3f4f6;
            color: #374151;
        }

        .ai-chatbot-status-error {
            background: #fef2f2;
            color: #991b1b;
        }

        .ai-chatbot-feedback-row {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-top: 6px;
            padding-top: 4px;
            border-top: 1px solid rgba(128,128,128,0.14);
        }

        .ai-chatbot-fb-btn {
            background: transparent;
            border: 1px solid transparent;
            border-radius: 6px;
            padding: 2px 6px;
            font-size: 12px;
            cursor: pointer;
            opacity: 0.7;
            color: inherit;
        }

        .ai-chatbot-fb-btn:hover,
        .ai-chatbot-fb-btn.active {
            opacity: 1;
            border-color: currentColor;
        }

        .ai-chatbot-window.ai-chatbot-mobile-fullscreen {
            width: 100vw !important;
            max-width: 100vw !important;
            height: 100dvh !important;
            max-height: 100dvh !important;
            top: 0 !important;
            right: 0 !important;
            bottom: 0 !important;
            left: 0 !important;
            border-radius: 0 !important;
        }

        @media (max-width: 480px) {
            .ai-chatbot-window:not(.ai-chatbot-mobile-fullscreen) {
                right: 10px !important;
                left: 10px !important;
                bottom: 82px;
                width: auto !important;
                max-width: calc(100vw - 20px) !important;
                height: 70vh !important;
                max-height: calc(100vh - 96px) !important;
            }

            .ai-chatbot-button:not([data-custom-css="1"]) {
                right: 16px !important;
                left: auto !important;
                bottom: 16px;
            }

            .ai-chatbot-position-left.ai-chatbot-button:not([data-custom-css="1"]) {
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

    const launcherScopeId = "aiw_" + String(botApiKey || "default").replace(/[^a-zA-Z0-9_-]/g, "").slice(0, 24);
    const button = document.createElement("button");
    button.id = "ai-chatbot-launcher-" + launcherScopeId;
    button.className = "ai-chatbot-button";
    button.type = "button";
    button.setAttribute("data-ai-widget-launcher", launcherScopeId);
    button.setAttribute("aria-label", "Open AI chatbot");
    button.innerHTML = launcherSvg;
    document.body.appendChild(button);

    /*
     * ==========================================
     * CREATE CHAT WINDOW
     * ==========================================
     */

    const proactiveBubble = document.createElement("div");
    proactiveBubble.className = "ai-chatbot-proactive";
    proactiveBubble.innerHTML = `<span class="ai-chatbot-proactive-text"></span><button type="button" class="ai-chatbot-proactive-close" aria-label="Dismiss">&times;</button>`;
    document.body.appendChild(proactiveBubble);

    const chatWindow = document.createElement("div");
    chatWindow.className = "ai-chatbot-window";

    chatWindow.innerHTML = `
        <div class="ai-chatbot-header">
            <div style="display:flex;align-items:center;gap:10px;min-width:0;">
                <img class="ai-chatbot-avatar" alt="" style="width:34px;height:34px;border-radius:50%;object-fit:cover;display:none;background:#fff;flex-shrink:0;" />
                <div style="min-width:0;">
                    <div class="ai-chatbot-title" style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">AI Assistant</div>
                    <div class="ai-chatbot-online-status" style="font-size:11px;opacity:0.88;display:flex;align-items:center;gap:5px;">
                        <span style="width:7px;height:7px;border-radius:50%;background:#10b981;display:inline-block;"></span>
                        <span class="ai-chatbot-online-text">Online</span>
                    </div>
                </div>
            </div>
            <div style="display:flex;align-items:center;gap:4px;">
                <button class="ai-chatbot-restart" type="button" title="Restart Chat" aria-label="Restart chat" style="border:none;background:transparent;color:#fff;cursor:pointer;padding:4px 6px;border-radius:6px;font-size:14px;">&#8635;</button>
                <button class="ai-chatbot-close" type="button" aria-label="Close chatbot">${closeSvg}</button>
            </div>
        </div>

        <div class="ai-chatbot-handover-status-banner" style="display:none;" role="status" aria-live="polite"></div>
        <div class="ai-chatbot-messages" role="log" aria-live="polite"></div>

        <div class="ai-chatbot-quick-replies" style="display:none;"></div>

        <div class="ai-chatbot-handover-bar" style="display:none;">
            <button type="button" class="ai-chatbot-handover-btn ai-chatbot-human-btn" style="display:none;">Request Human Agent</button>
            <a class="ai-chatbot-handover-btn ai-chatbot-wa-btn" href="#" target="_blank" rel="noopener noreferrer" style="display:none;">WhatsApp</a>
            <button type="button" class="ai-chatbot-handover-btn ai-chatbot-callback-btn" style="display:none;">Request Callback</button>
            <button type="button" class="ai-chatbot-handover-btn ai-chatbot-lead-trigger">Get in Touch</button>
        </div>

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
                        <label class="ai-chatbot-lead-label" for="ai-chatbot-lead-name">Name</label>
                        <input
                            id="ai-chatbot-lead-name"
                            class="ai-chatbot-lead-input"
                            type="text"
                            name="name"
                            maxlength="255"
                            autocomplete="name"
                            placeholder="Your name"
                        />
                    </div>

                    <div class="ai-chatbot-lead-field">
                        <label class="ai-chatbot-lead-label" for="ai-chatbot-lead-phone">Phone / WhatsApp</label>
                        <input
                            id="ai-chatbot-lead-phone"
                            class="ai-chatbot-lead-input"
                            type="tel"
                            name="phone"
                            maxlength="50"
                            autocomplete="tel"
                            placeholder="Your phone number"
                        />
                    </div>

                    <div class="ai-chatbot-lead-field">
                        <label class="ai-chatbot-lead-label" for="ai-chatbot-lead-email">Email</label>
                        <input
                            id="ai-chatbot-lead-email"
                            class="ai-chatbot-lead-input"
                            type="email"
                            name="email"
                            maxlength="255"
                            autocomplete="email"
                            placeholder="Your email"
                        />
                    </div>

                    <div class="ai-chatbot-lead-field ai-chatbot-lead-msg-wrap">
                        <label class="ai-chatbot-lead-label" for="ai-chatbot-lead-message">Requirement</label>
                        <textarea
                            id="ai-chatbot-lead-message"
                            class="ai-chatbot-lead-textarea"
                            name="message"
                            maxlength="5000"
                            placeholder="How can we help?"
                        ></textarea>
                    </div>

                    <div class="ai-chatbot-lead-fields-dynamic" style="display:none;"></div>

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
    const restartButton = chatWindow.querySelector(".ai-chatbot-restart");
    const avatarImg = chatWindow.querySelector(".ai-chatbot-avatar");
    const onlineStatusEl = chatWindow.querySelector(".ai-chatbot-online-status");
    const onlineTextEl = chatWindow.querySelector(".ai-chatbot-online-text");
    const messagesContainer = chatWindow.querySelector(".ai-chatbot-messages");
    const quickRepliesBox = chatWindow.querySelector(".ai-chatbot-quick-replies");
    const handoverBar = chatWindow.querySelector(".ai-chatbot-handover-bar");
    const handoverHumanBtn = chatWindow.querySelector(".ai-chatbot-human-btn");
    const handoverStatusBanner = chatWindow.querySelector(".ai-chatbot-handover-status-banner");
    const waBtn = chatWindow.querySelector(".ai-chatbot-wa-btn");
    const callbackBtn = chatWindow.querySelector(".ai-chatbot-callback-btn");
    const input = chatWindow.querySelector(".ai-chatbot-input");
    const sendButton = chatWindow.querySelector(".ai-chatbot-send");
    const leadTrigger = chatWindow.querySelector(".ai-chatbot-lead-trigger");
    const leadView = chatWindow.querySelector(".ai-chatbot-lead-view");
    const leadHeading = chatWindow.querySelector(".ai-chatbot-lead-heading");
    const leadDesc = chatWindow.querySelector(".ai-chatbot-lead-description");
    const leadForm = chatWindow.querySelector(".ai-chatbot-lead-form");
    const leadName = chatWindow.querySelector("#ai-chatbot-lead-name");
    const leadPhone = chatWindow.querySelector("#ai-chatbot-lead-phone");
    const leadEmail = chatWindow.querySelector("#ai-chatbot-lead-email");
    const leadMessage = chatWindow.querySelector("#ai-chatbot-lead-message");
    const leadMsgWrap = chatWindow.querySelector(".ai-chatbot-lead-msg-wrap");
    const leadDynamicBox = chatWindow.querySelector(".ai-chatbot-lead-fields-dynamic");
    const leadSubmit = chatWindow.querySelector(".ai-chatbot-lead-submit");
    const leadBack = chatWindow.querySelector(".ai-chatbot-lead-back");
    const leadStatus = chatWindow.querySelector(".ai-chatbot-lead-status");

    let widgetConfig = {};
    let greetingMessageShown = false;
    let unreadCount = 0;
    let formMode = "lead"; // "lead" | "prechat" | "callback"
    let isSubmittingLead = false;
    let currentSubmissionToken = "";
    let proactiveTimer = null;
    let visitorData = null;
    let currentConversationStatus = "open";
    let currentHandoverState = "ai";
    let currentAgentConnected = false;
    let isRequestingHandover = false;
    let handoverErrorMessage = "";
    const renderedMessageIds = new Set();
    const HANDOVER_API_URL = new URL("handover.php", CONFIG_API_URL).href;
    const VISITOR_STORAGE_KEY = "ai_chatbot_visitor_" + botApiKey;
    const DRAG_STORAGE_KEY = "ai_chatbot_drag_pos_" + botApiKey;
    const PROACTIVE_STORAGE_KEY = "ai_chatbot_proactive_" + botApiKey;
    const HISTORY_STORAGE_KEY = "ai_chatbot_history_" + botApiKey;

    try {
        const savedVisitor = sessionStorage.getItem(VISITOR_STORAGE_KEY);
        if (savedVisitor) visitorData = JSON.parse(savedVisitor);
    } catch (_) {}

    function playChime() {
        if (widgetConfig.sound_enabled === false) return;
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            const ctx = new Ctx();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = "sine";
            osc.frequency.setValueAtTime(660, ctx.currentTime);
            gain.gain.setValueAtTime(0.05, ctx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.18);
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + 0.19);
        } catch (_) {}
    }

    function updateUnreadBadge(count) {
        unreadCount = Math.max(0, count);
        let badge = button.querySelector(".ai-chatbot-unread-badge");
        if (!badge) {
            badge = document.createElement("span");
            badge.className = "ai-chatbot-unread-badge";
            button.appendChild(badge);
        }
        if (widgetConfig.unread_badge_enabled !== false && unreadCount > 0 && chatWindow.style.display !== "flex") {
            badge.textContent = unreadCount > 9 ? "9+" : String(unreadCount);
            badge.style.display = "inline-flex";
        } else {
            badge.style.display = "none";
        }
    }

    function resolveThemeVars(cfg) {
        let mode = cfg.theme_mode || "light";
        if (mode === "auto") {
            mode = (window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches) ? "dark" : "light";
        }
        const isDark = mode === "dark";
        const root = document.documentElement.style;
        const primary = cfg.primary_color || "#111827";
        root.setProperty("--ai-chatbot-primary", primary);
        root.setProperty("--ai-chatbot-user-bg", cfg.user_bubble_color || primary);
        root.setProperty("--ai-chatbot-ai-bg", cfg.ai_bubble_color || (isDark ? "#1f2937" : "#f3f4f6"));
        root.setProperty("--ai-chatbot-bg", isDark ? "#111827" : "#f9fafb");
        root.setProperty("--ai-chatbot-surface", isDark ? "#1e293b" : "#ffffff");
        root.setProperty("--ai-chatbot-text", isDark ? "#f9fafb" : "#111827");
        root.setProperty("--ai-chatbot-muted", isDark ? "#9ca3af" : "#6b7280");
        root.setProperty("--ai-chatbot-border", isDark ? "#334155" : "#e5e7eb");

        const fontMap = {
            inter: "'Inter', -apple-system, BlinkMacSystemFont, sans-serif",
            poppins: "'Poppins', -apple-system, BlinkMacSystemFont, sans-serif",
            system: "system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif"
        };
        root.setProperty("--ai-chatbot-font", fontMap[cfg.font_family] || fontMap.system);

        const sizeMap = { sm: "13px", md: "14px", lg: "15.5px" };
        root.setProperty("--ai-chatbot-font-size", sizeMap[cfg.text_size] || "14px");
        root.setProperty("--ai-chatbot-radius", (Number(cfg.corner_radius ?? 16)) + "px");
        root.setProperty("--ai-chatbot-z", String(Number(cfg.z_index) || 999999));
    }

    function positionLauncherAndWindow(cfg) {
        const isMobile = window.innerWidth <= 640;
        const visible = isMobile ? (cfg.show_on_mobile !== false) : (cfg.show_on_desktop !== false);
        if (!visible || cfg.enabled === false) {
            button.classList.add("ai-chatbot-hidden");
            button.style.display = "none";
            chatWindow.style.display = "none";
            proactiveBubble.style.display = "none";
            return;
        }
        button.classList.remove("ai-chatbot-hidden");
        if (button.style.display === "none") {
            button.style.display = "inline-flex";
        }

        if (isMobile && cfg.mobile_fullscreen !== false) {
            chatWindow.classList.add("ai-chatbot-mobile-fullscreen");
        } else {
            chatWindow.classList.remove("ai-chatbot-mobile-fullscreen");
        }

        // Reset positioning props before applying anchor/drag
        ["top", "right", "bottom", "left"].forEach((p) => {
            button.style[p] = "";
            button.style.removeProperty("--ai-btn-" + p);
            chatWindow.style[p] = "";
            proactiveBubble.style[p] = "";
        });

        let dragPos = null;
        if (cfg.draggable_launcher) {
            try {
                const raw = sessionStorage.getItem(DRAG_STORAGE_KEY);
                if (raw) dragPos = JSON.parse(raw);
            } catch (_) {}
        }

        if (dragPos && typeof dragPos.x === "number" && typeof dragPos.y === "number") {
            const clampedX = Math.max(8, Math.min(window.innerWidth - 68, dragPos.x));
            const clampedY = Math.max(8, Math.min(window.innerHeight - 68, dragPos.y));
            button.style.left = clampedX + "px";
            button.style.top = clampedY + "px";
            button.style.right = "auto";
            button.style.bottom = "auto";
            alignWindowNearLauncher(clampedX, clampedY);
            return;
        }

        const pos = cfg.position || "bottom-right";
        const ox = (Number(cfg.offset_x ?? 24)) + (cfg.offset_x_unit === "%" ? "%" : "px");
        const oy = (Number(cfg.offset_y ?? 24)) + (cfg.offset_y_unit === "%" ? "%" : "px");
        const isTop = pos.startsWith("top");
        const isLeft = pos.endsWith("left");

        button.style.setProperty("--ai-btn-" + (isTop ? "top" : "bottom"), oy);
        button.style.setProperty("--ai-btn-" + (isTop ? "bottom" : "top"), "auto");
        button.style.setProperty("--ai-btn-" + (isLeft ? "left" : "right"), ox);
        button.style.setProperty("--ai-btn-" + (isLeft ? "right" : "left"), "auto");
        proactiveBubble.style[isTop ? "top" : "bottom"] = "92px";
        proactiveBubble.style[isLeft ? "left" : "right"] = ox;

        if (!isMobile || cfg.mobile_fullscreen === false) {
            chatWindow.style[isTop ? "top" : "bottom"] = "96px";
            chatWindow.style[isLeft ? "left" : "right"] = ox;
        }
    }

    function alignWindowNearLauncher(lx, ly) {
        if (window.innerWidth <= 640 && widgetConfig.mobile_fullscreen !== false) return;
        const winW = Math.min(Number(widgetConfig.widget_width) || 360, window.innerWidth - 24);
        const winH = Math.min(Number(widgetConfig.widget_height) || 520, window.innerHeight - 100);
        const openLeft = lx + winW > window.innerWidth - 12 ? Math.max(12, lx + 60 - winW) : lx;
        const openTop = ly - winH - 12 >= 12 ? (ly - winH - 12) : Math.min(window.innerHeight - winH - 12, ly + 72);
        chatWindow.style.left = openLeft + "px";
        chatWindow.style.top = openTop + "px";
        chatWindow.style.right = "auto";
        chatWindow.style.bottom = "auto";
    }

    function renderQuickReplies(list) {
        if (!quickRepliesBox) return;
        if (!Array.isArray(list) || list.length === 0) {
            quickRepliesBox.style.display = "none";
            quickRepliesBox.innerHTML = "";
            return;
        }
        quickRepliesBox.innerHTML = "";
        list.slice(0, 4).forEach((text) => {
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "ai-chatbot-quick-reply-btn";
            btn.textContent = text;
            btn.addEventListener("click", () => {
                quickRepliesBox.style.display = "none";
                sendMessage(text);
            });
            quickRepliesBox.appendChild(btn);
        });
        quickRepliesBox.style.display = "flex";
    }

    function saveHistory(role, text, messageId, authorName) {
        if (widgetConfig.persist_history === false) return;
        try {
            const store = widgetConfig.persist_history ? localStorage : sessionStorage;
            const existing = JSON.parse(store.getItem(HISTORY_STORAGE_KEY) || "[]");
            if (messageId) {
                const dup = existing.some((it) => Number(it.messageId || 0) === Number(messageId));
                if (dup) return;
            }
            existing.push({ role, text, messageId: messageId || null, authorName: authorName || null, ts: Date.now() });
            store.setItem(HISTORY_STORAGE_KEY, JSON.stringify(existing.slice(-50)));
        } catch (_) {}
    }

    function restoreHistory() {
        if (widgetConfig.persist_history === false || messagesContainer.children.length > 0) return;
        try {
            const raw = localStorage.getItem(HISTORY_STORAGE_KEY) || sessionStorage.getItem(HISTORY_STORAGE_KEY);
            const items = raw ? JSON.parse(raw) : [];
            if (Array.isArray(items) && items.length > 0) {
                items.forEach((it) => {
                    const mid = Number(it.messageId || 0);
                    if (mid > 0) {
                        renderedMessageIds.add(mid);
                        if (mid > lastPolledMessageId) lastPolledMessageId = mid;
                    }
                    const msgType = it.role === "user" ? "user" : (it.role === "agent" ? "agent" : "bot");
                    addMessage(it.text, msgType, it.authorName || null, mid, true);
                });
                greetingMessageShown = true;
            }
        } catch (_) {}
    }

    /*
     * ==========================================
     * DYNAMIC CONFIGURATION LOADER (WITH SESSION CACHE)
     * ==========================================
     */

    function scopeCustomLauncherCss(rawCss, scopeSelector) {
        const cleaned = String(rawCss || "").replace(/\0/g, "").trim();
        if (!cleaned) return "";
        if (/[<>\\]|(?:url|image-set|expression|javascript:|vbscript:|data:|behavior\s*:|-moz-binding|@import|@charset|@font-face|@namespace)/i.test(cleaned)) {
            return "";
        }

        const allowedChildOrPseudo = /^(?:\.ai-chatbot-button|#ai-chatbot-launcher|\.ai-chatbot-launcher|:host|button)(:(?:hover|focus|focus-visible|active))?(?:\s*(?:>\s*)?(?:(\.ai-chatbot-launcher-icon-img|\.ai-chatbot-unread-badge|img|svg|span)(:(?:hover|focus|focus-visible|active))?))?$/i;

        function rewriteSelList(listStr) {
            const kept = [];
            listStr.split(",").forEach((raw) => {
                const s = raw.trim().replace(/\s+/g, " ");
                if (!s || /[*+~[\]=<>\\;]/.test(s)) return;
                const m = s.match(allowedChildOrPseudo);
                if (!m) return;
                const rootPseudo = (m[1] || "").toLowerCase();
                const child = m[2] || "";
                const childPseudo = (m[3] || "").toLowerCase();
                const mapped = scopeSelector + rootPseudo + (child ? " " + child + childPseudo : "");
                if (!kept.includes(mapped)) kept.push(mapped);
            });
            return kept.join(", ");
        }

        function transformBlocks(src) {
            const out = [];
            let pos = 0;
            while (pos < src.length) {
                while (pos < src.length && (/\s/.test(src[pos]) || src[pos] === ";")) pos++;
                if (pos >= src.length) break;
                const open = src.indexOf("{", pos);
                if (open === -1) break;
                const prelude = src.slice(pos, open).trim();
                let d = 0;
                let close = -1;
                for (let i = open; i < src.length; i++) {
                    if (src[i] === "{") d++;
                    else if (src[i] === "}") {
                        d--;
                        if (d === 0) { close = i; break; }
                    }
                }
                if (close === -1) break;
                const inner = src.slice(open + 1, close);
                pos = close + 1;

                if (prelude.startsWith("@")) {
                    const mm = prelude.match(/^@media\s+([^{};<>\\]+)$/i);
                    if (mm && /^[a-zA-Z0-9\s(),.:_-]+$/.test(mm[1].trim())) {
                        const sub = transformBlocks(inner);
                        if (sub.length) out.push(`@media ${mm[1].trim()} {\n${sub.join("\n")}\n}`);
                    }
                    continue;
                }

                const scopedSel = rewriteSelList(prelude);
                if (!scopedSel) continue;
                const safeBody = inner
                    .replace(/(?:display|visibility|pointer-events|content|behavior|-moz-binding)\s*:[^;{}]+;?/gi, "")
                    .trim();
                if (!safeBody) continue;
                out.push(`${scopedSel} { ${safeBody} }`);
            }
            return out;
        }

        if (!cleaned.includes("{") && !cleaned.includes("}")) {
            const safeDecls = cleaned.replace(/(?:display|visibility|pointer-events|content|behavior|-moz-binding)\s*:[^;{}]+;?/gi, "").trim();
            return safeDecls ? `${scopeSelector} { ${safeDecls} }` : "";
        }

        return transformBlocks(cleaned).join("\n");
    }

    function applyCustomLauncherCss(config) {
        const styleId = "ai-chatbot-custom-css-" + launcherScopeId;
        let styleEl = document.getElementById(styleId);
        const scopeSelector = `.ai-chatbot-button[data-ai-widget-launcher="${launcherScopeId}"]`;

        if (!config || !config.custom_css_enabled || !config.custom_css) {
            if (styleEl) styleEl.remove();
            button.removeAttribute("data-custom-css");
            return;
        }

        const scopedCss = scopeCustomLauncherCss(config.custom_css, scopeSelector);
        if (!scopedCss) {
            if (styleEl) styleEl.remove();
            button.removeAttribute("data-custom-css");
            return;
        }

        if (!styleEl) {
            styleEl = document.createElement("style");
            styleEl.id = styleId;
            document.head.appendChild(styleEl);
        }

        // Append non-overridable accessibility & click invariants after customer rules
        styleEl.textContent = scopedCss + `\n${scopeSelector} { pointer-events: auto !important; visibility: visible !important; }`;
        button.setAttribute("data-custom-css", "1");
    }

    function applyWidgetConfig(config) {
        if (!config || !config.success) return;
        widgetConfig = config;

        if (config.enabled === false) {
            button.classList.add("ai-chatbot-hidden");
            button.style.display = "none";
            chatWindow.style.display = "none";
            proactiveBubble.style.display = "none";
            applyCustomLauncherCss(null);
            return;
        }
        button.classList.remove("ai-chatbot-hidden");

        resolveThemeVars(config);

        if (config.primary_color) {
            button.style.setProperty("--ai-btn-bg", config.primary_color);
            const header = chatWindow.querySelector(".ai-chatbot-header");
            if (header) header.style.backgroundColor = config.primary_color;
            if (sendButton) sendButton.style.backgroundColor = config.primary_color;
            if (leadSubmit) leadSubmit.style.backgroundColor = config.primary_color;
        }

        // Avatar & Online Status
        if (avatarImg) {
            if (config.avatar_url) {
                avatarImg.src = config.avatar_url;
                avatarImg.style.display = "block";
                avatarImg.onerror = () => { avatarImg.style.display = "none"; };
            } else {
                avatarImg.removeAttribute("src");
                avatarImg.style.display = "none";
            }
        }
        if (onlineStatusEl) {
            onlineStatusEl.style.display = config.show_online_status === false ? "none" : "flex";
        }
        if (onlineTextEl) {
            onlineTextEl.textContent = config.online_status_text || "Online";
        }
        if (restartButton) {
            restartButton.style.display = config.allow_restart_chat === false ? "none" : "inline-flex";
        }

        // Title / Agent Name
        if (config.agent_name) {
            const titleEl = chatWindow.querySelector(".ai-chatbot-title");
            if (titleEl) titleEl.textContent = config.agent_name;
        }

        // Launcher icon + text + preserve unread badge
        const hasLauncherImg = Boolean(config.launcher_icon_url);
        const iconSize = config.launcher_text ? "24px" : "34px";
        const launcherGraphicHtml = hasLauncherImg
            ? `<img src="${escapeHtml(config.launcher_icon_url)}" alt="" class="ai-chatbot-launcher-icon-img" style="width:${iconSize};height:${iconSize};border-radius:50%;object-fit:cover;display:block;pointer-events:none;" />`
            : launcherSvg;

        if (config.launcher_text) {
            button.innerHTML = `<span style="display:inline-flex;align-items:center;">${launcherGraphicHtml}</span><span style="font-size:14px; font-weight:600; margin-left:8px;">${escapeHtml(config.launcher_text)}</span>`;
            button.style.setProperty("--ai-btn-width", "auto");
            button.style.setProperty("--ai-btn-radius", "30px");
            button.style.setProperty("--ai-btn-padding", "0 18px");
        } else {
            button.innerHTML = launcherGraphicHtml;
            button.style.setProperty("--ai-btn-width", "60px");
            button.style.setProperty("--ai-btn-radius", "50%");
            button.style.setProperty("--ai-btn-padding", "0px");
        }
        if (hasLauncherImg) {
            const lImg = button.querySelector(".ai-chatbot-launcher-icon-img");
            if (lImg) {
                lImg.onerror = () => {
                    const wrap = lImg.parentElement;
                    if (wrap === button) {
                        button.innerHTML = launcherSvg;
                        updateUnreadBadge(unreadCount);
                    } else if (wrap) {
                        wrap.innerHTML = launcherSvg;
                    }
                };
            }
        }
        updateUnreadBadge(unreadCount);

        // Dimensions (Width & Height)
        let width = Math.max(280, Math.min(600, Number(config.widget_width) || 360));
        let height = Math.max(400, Math.min(800, Number(config.widget_height) || 520));
        document.documentElement.style.setProperty("--ai-chatbot-width", width + "px");
        document.documentElement.style.setProperty("--ai-chatbot-height", height + "px");
        if (chatWindow) {
            chatWindow.style.setProperty("--ai-chatbot-width", width + "px");
            chatWindow.style.setProperty("--ai-chatbot-height", height + "px");
            if (window.innerWidth > 640) {
                chatWindow.style.width = width + "px";
                chatWindow.style.height = height + "px";
            }
        }

        positionLauncherAndWindow(config);
        applyCustomLauncherCss(config);

        // Handover bar (Request Human Agent, WhatsApp, Callback, Lead Form)
        if (handoverBar) {
            const hasWa = Boolean(config.whatsapp_enabled && config.whatsapp_number);
            const hasCb = Boolean(config.callback_enabled);
            const hasHuman = Boolean(config.handover_enabled);
            if (waBtn) {
                waBtn.style.display = hasWa ? "inline-flex" : "none";
                if (hasWa) waBtn.href = "https://wa.me/" + encodeURIComponent(String(config.whatsapp_number).replace(/[^0-9]/g, ""));
            }
            if (callbackBtn) {
                callbackBtn.style.display = hasCb ? "inline-flex" : "none";
            }
            if (handoverHumanBtn) {
                handoverHumanBtn.style.display = hasHuman ? "inline-flex" : "none";
            }
            syncHandoverUi();
            handoverBar.style.display = "flex";
        }

        restoreHistory();

        // Greeting & Quick Replies
        if (config.greeting_message && !greetingMessageShown && messagesContainer.children.length === 0) {
            addMessage(sanitizeGreeting(config.greeting_message), "bot", null, 0, true);
            greetingMessageShown = true;
        }
        if (messagesContainer.children.length <= 1) {
            renderQuickReplies(config.quick_replies || []);
        }

        // Default open state
        if (config.default_state === "open" && chatWindow.style.display !== "flex") {
            openChatWindow();
        }

        // Proactive greeting (once per session)
        if (proactiveTimer) clearTimeout(proactiveTimer);
        if (config.proactive_greeting_enabled && chatWindow.style.display !== "flex") {
            let alreadyShown = false;
            try { alreadyShown = sessionStorage.getItem(PROACTIVE_STORAGE_KEY) === "1"; } catch (_) {}
            if (!alreadyShown) {
                const delayMs = Math.max(0, Number(config.proactive_greeting_delay ?? 5)) * 1000;
                proactiveTimer = setTimeout(() => {
                    if (chatWindow.style.display === "flex") return;
                    const txtEl = proactiveBubble.querySelector(".ai-chatbot-proactive-text");
                    if (txtEl) txtEl.textContent = config.proactive_greeting_text || "Hi there! Need any help?";
                    proactiveBubble.style.display = "block";
                    updateUnreadBadge(unreadCount + 1);
                    playChime();
                    try { sessionStorage.setItem(PROACTIVE_STORAGE_KEY, "1"); } catch (_) {}
                }, delayMs);
            }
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
     * OPEN / CLOSE & DRAGGABLE LAUNCHER (5px THRESHOLD)
     * ==========================================
     */

    function openChatWindow() {
        proactiveBubble.style.display = "none";
        chatWindow.style.display = "flex";
        updateUnreadBadge(0);
        if (widgetConfig.prechat_enabled && !visitorData) {
            showLeadView("prechat");
        } else {
            showChatView();
        }
        syncHandoverUi();
        pollLiveMessages();
    }

    function closeChatWindow() {
        chatWindow.style.display = "none";
        stopLivePolling();
    }

    let dragState = null;
    let suppressNextClick = false;

    button.addEventListener("pointerdown", function (e) {
        if (!widgetConfig.draggable_launcher) return;
        const rect = button.getBoundingClientRect();
        dragState = {
            startX: e.clientX,
            startY: e.clientY,
            origLeft: rect.left,
            origTop: rect.top,
            dragging: false,
            pointerId: e.pointerId
        };
        try { button.setPointerCapture(e.pointerId); } catch (_) {}
    });

    button.addEventListener("pointermove", function (e) {
        if (!dragState) return;
        const dx = e.clientX - dragState.startX;
        const dy = e.clientY - dragState.startY;
        if (!dragState.dragging && Math.hypot(dx, dy) > 5) {
            dragState.dragging = true;
            suppressNextClick = true;
        }
        if (dragState.dragging) {
            const nx = Math.max(8, Math.min(window.innerWidth - 68, dragState.origLeft + dx));
            const ny = Math.max(8, Math.min(window.innerHeight - 68, dragState.origTop + dy));
            button.style.left = nx + "px";
            button.style.top = ny + "px";
            button.style.right = "auto";
            button.style.bottom = "auto";
            alignWindowNearLauncher(nx, ny);
        }
    });

    button.addEventListener("pointerup", function () {
        if (dragState && dragState.dragging) {
            const rect = button.getBoundingClientRect();
            try {
                sessionStorage.setItem(DRAG_STORAGE_KEY, JSON.stringify({ x: Math.round(rect.left), y: Math.round(rect.top) }));
            } catch (_) {}
        }
        dragState = null;
    });

    button.addEventListener("click", function () {
        if (suppressNextClick) {
            suppressNextClick = false;
            return;
        }
        if (chatWindow.style.display === "flex") {
            closeChatWindow();
        } else {
            openChatWindow();
        }
    });

    proactiveBubble.addEventListener("click", function (e) {
        if (e.target && e.target.classList.contains("ai-chatbot-proactive-close")) {
            proactiveBubble.style.display = "none";
            return;
        }
        openChatWindow();
    });

    closeButton.addEventListener("click", closeChatWindow);

    if (restartButton) {
        restartButton.addEventListener("click", function () {
            if (isStreaming && activeAbortController) {
                activeAbortController.abort("user_stop");
            }
            try {
                localStorage.removeItem(HISTORY_STORAGE_KEY);
                sessionStorage.removeItem(HISTORY_STORAGE_KEY);
                const newSess = (window.crypto && typeof window.crypto.randomUUID === "function")
                    ? window.crypto.randomUUID()
                    : ("sess_" + Date.now().toString(36) + "_" + Math.random().toString(36).slice(2, 10));
                sessionId = newSess;
                localStorage.setItem(STORAGE_KEY, newSess);
            } catch (_) {}
            messagesContainer.innerHTML = "";
            greetingMessageShown = false;
            lastPolledMessageId = 0;
            renderedMessageIds.clear();
            pollRequestSeq++;
            currentConversationStatus = "open";
            currentHandoverState = "ai";
            currentAgentConnected = false;
            handoverErrorMessage = "";
            syncHandoverUi();
            if (widgetConfig.greeting_message) {
                addMessage(sanitizeGreeting(widgetConfig.greeting_message), "bot", null, 0, true);
                greetingMessageShown = true;
            }
            renderQuickReplies(widgetConfig.quick_replies || []);
        });
    }

    /*
     * ==========================================
     * CHAT / LEAD / PRE-CHAT / CALLBACK VIEW
     * ==========================================
     */

    function newSubmissionToken() {
        try {
            if (window.crypto && typeof window.crypto.randomUUID === "function") {
                return window.crypto.randomUUID();
            }
        } catch (_) {}
        return "sub_" + Date.now().toString(36) + "_" + Math.random().toString(36).slice(2, 10);
    }

    function hasPublishedDynamicLeadForm() {
        return Boolean(
            widgetConfig &&
            widgetConfig.lead_form &&
            Array.isArray(widgetConfig.lead_form.fields) &&
            widgetConfig.lead_form.fields.length > 0
        );
    }

    function renderDynamicLeadFields(fields) {
        if (!leadDynamicBox) return;
        leadDynamicBox.innerHTML = fields.map((f, idx) => {
            const fname = String(f.name || ("field_" + idx));
            const fid = "ai-chatbot-dyn-" + fname.replace(/[^a-zA-Z0-9_-]/g, "_");
            const req = Boolean(f.required);
            const star = req ? ' <span style="color:#dc2626;">*</span>' : "";
            const ftype = String(f.type || "text").toLowerCase();
            const labelHtml = `<label class="ai-chatbot-lead-label" for="${escapeHtml(fid)}">${escapeHtml(f.label || fname)}${star}</label>`;

            if (ftype === "dropdown") {
                const opts = (Array.isArray(f.options) ? f.options : [])
                    .map(o => `<option value="${escapeHtml(String(o))}">${escapeHtml(String(o))}</option>`)
                    .join("");
                return `
                    <div class="ai-chatbot-lead-field">
                        ${labelHtml}
                        <select id="${escapeHtml(fid)}" class="ai-chatbot-lead-input ai-chatbot-dyn-control" data-field-name="${escapeHtml(fname)}" data-field-type="dropdown" ${req ? "required" : ""}>
                            <option value="">${escapeHtml(f.placeholder || "Select an option")}</option>
                            ${opts}
                        </select>
                    </div>
                `;
            }

            if (ftype === "radio") {
                const radios = (Array.isArray(f.options) ? f.options : [])
                    .map((o, rIdx) => `
                        <label style="display:flex;align-items:center;gap:6px;font-size:13px;color:inherit;margin-bottom:4px;cursor:pointer;">
                            <input type="radio" class="ai-chatbot-dyn-control" name="dyn_radio_${escapeHtml(fname)}" data-field-name="${escapeHtml(fname)}" data-field-type="radio" value="${escapeHtml(String(o))}" ${req && rIdx === 0 ? "required" : ""} />
                            <span>${escapeHtml(String(o))}</span>
                        </label>
                    `)
                    .join("");
                return `
                    <div class="ai-chatbot-lead-field">
                        <div class="ai-chatbot-lead-label">${escapeHtml(f.label || fname)}${star}</div>
                        <div>${radios}</div>
                    </div>
                `;
            }

            if (ftype === "consent" || ftype === "checkbox") {
                return `
                    <div class="ai-chatbot-lead-field" style="display:flex;align-items:flex-start;gap:8px;">
                        <input id="${escapeHtml(fid)}" type="checkbox" class="ai-chatbot-dyn-control" data-field-name="${escapeHtml(fname)}" data-field-type="${escapeHtml(ftype)}" style="margin-top:3px;" ${req ? "required" : ""} />
                        <label class="ai-chatbot-lead-label" for="${escapeHtml(fid)}" style="margin:0;font-weight:500;cursor:pointer;">${escapeHtml(f.label || fname)}${star}</label>
                    </div>
                `;
            }

            const inputType = ftype === "email" ? "email" : (ftype === "phone" ? "tel" : "text");
            return `
                <div class="ai-chatbot-lead-field">
                    ${labelHtml}
                    <input id="${escapeHtml(fid)}" class="ai-chatbot-lead-input ai-chatbot-dyn-control" type="${inputType}" data-field-name="${escapeHtml(fname)}" data-field-type="${escapeHtml(ftype)}" placeholder="${escapeHtml(f.placeholder || "")}" maxlength="2000" ${req ? "required" : ""} />
                </div>
            `;
        }).join("");
    }

    function showLeadView(mode) {
        formMode = mode || "lead";
        currentSubmissionToken = newSubmissionToken();
        messagesContainer.style.display = "none";
        if (quickRepliesBox) quickRepliesBox.style.display = "none";
        if (handoverBar) handoverBar.style.display = "none";

        const inputArea = chatWindow.querySelector(".ai-chatbot-input-area");
        if (inputArea) inputArea.style.display = "none";

        const fields = Array.isArray(widgetConfig.prechat_fields) ? widgetConfig.prechat_fields : ["name", "email"];
        const nameWrap = leadName ? leadName.closest(".ai-chatbot-lead-field") : null;
        const phoneWrap = leadPhone ? leadPhone.closest(".ai-chatbot-lead-field") : null;
        const emailWrap = leadEmail ? leadEmail.closest(".ai-chatbot-lead-field") : null;

        if (formMode === "lead" && hasPublishedDynamicLeadForm()) {
            const dynForm = widgetConfig.lead_form;
            if (nameWrap) nameWrap.style.display = "none";
            if (phoneWrap) phoneWrap.style.display = "none";
            if (emailWrap) emailWrap.style.display = "none";
            if (leadMsgWrap) leadMsgWrap.style.display = "none";
            if (leadName) leadName.required = false;
            if (leadPhone) leadPhone.required = false;
            if (leadEmail) leadEmail.required = false;
            if (leadMessage) leadMessage.required = false;

            if (leadHeading) leadHeading.textContent = dynForm.title || "Contact Us";
            if (leadDesc) leadDesc.textContent = dynForm.description || "";
            if (leadSubmit) leadSubmit.textContent = dynForm.submit_button_text || "Submit";
            if (leadBack) {
                leadBack.style.display = "block";
                leadBack.textContent = "← Back to Chat";
            }
            if (leadDynamicBox) {
                renderDynamicLeadFields(dynForm.fields);
                leadDynamicBox.style.display = "block";
            }
        } else {
            if (leadDynamicBox) {
                leadDynamicBox.style.display = "none";
                leadDynamicBox.innerHTML = "";
            }
            if (formMode === "prechat") {
                if (leadHeading) leadHeading.textContent = "Welcome! Introduce yourself";
                if (leadDesc) leadDesc.textContent = "Share your contact info so our AI & team can assist you better.";
                if (nameWrap) nameWrap.style.display = fields.includes("name") ? "flex" : "none";
                if (phoneWrap) phoneWrap.style.display = fields.includes("phone") ? "flex" : "none";
                if (emailWrap) emailWrap.style.display = fields.includes("email") ? "flex" : "none";
                if (leadMsgWrap) leadMsgWrap.style.display = "none";
                if (leadName) leadName.required = fields.includes("name") && widgetConfig.prechat_mode === "required";
                if (leadPhone) leadPhone.required = fields.includes("phone") && widgetConfig.prechat_mode === "required";
                if (leadEmail) leadEmail.required = fields.includes("email") && widgetConfig.prechat_mode === "required";
                if (leadMessage) leadMessage.required = false;
                if (leadSubmit) leadSubmit.textContent = "Start Chat";
                if (leadBack) {
                    leadBack.style.display = widgetConfig.prechat_mode === "required" ? "none" : "block";
                    leadBack.textContent = "Skip for now →";
                }
            } else if (formMode === "callback") {
                if (leadHeading) leadHeading.textContent = "Request a Callback";
                if (leadDesc) leadDesc.textContent = "Leave your phone number and our team will call you back shortly.";
                if (nameWrap) nameWrap.style.display = "flex";
                if (phoneWrap) phoneWrap.style.display = "flex";
                if (emailWrap) emailWrap.style.display = "none";
                if (leadMsgWrap) leadMsgWrap.style.display = "flex";
                if (leadName) leadName.required = true;
                if (leadPhone) leadPhone.required = true;
                if (leadEmail) leadEmail.required = false;
                if (leadMessage) leadMessage.required = false;
                if (leadSubmit) leadSubmit.textContent = "Request Callback";
                if (leadBack) {
                    leadBack.style.display = "block";
                    leadBack.textContent = "← Back to Chat";
                }
            } else {
                if (leadHeading) leadHeading.textContent = "Get in Touch";
                if (leadDesc) leadDesc.textContent = "Share your details and requirement. Our team will get back to you.";
                if (nameWrap) nameWrap.style.display = "flex";
                if (phoneWrap) phoneWrap.style.display = "flex";
                if (emailWrap) emailWrap.style.display = "flex";
                if (leadMsgWrap) leadMsgWrap.style.display = "flex";
                if (leadName) leadName.required = true;
                if (leadPhone) leadPhone.required = true;
                if (leadEmail) leadEmail.required = true;
                if (leadMessage) leadMessage.required = true;
                if (leadSubmit) leadSubmit.textContent = "Submit Request";
                if (leadBack) {
                    leadBack.style.display = "block";
                    leadBack.textContent = "← Back to Chat";
                }
            }
        }

        leadView.style.display = "flex";
        leadStatus.className = "ai-chatbot-lead-status";
        leadStatus.textContent = "";

        if (formMode !== "lead" || !hasPublishedDynamicLeadForm()) {
            if (leadName && (!nameWrap || nameWrap.style.display !== "none")) leadName.focus();
        }
    }

    function showChatView() {
        leadView.style.display = "none";
        messagesContainer.style.display = "block";
        if (handoverBar) handoverBar.style.display = "flex";
        if (quickRepliesBox && messagesContainer.children.length <= 1 && Array.isArray(widgetConfig.quick_replies) && widgetConfig.quick_replies.length > 0) {
            quickRepliesBox.style.display = "flex";
        }

        const inputArea = chatWindow.querySelector(".ai-chatbot-input-area");
        if (inputArea) inputArea.style.display = "flex";

        input.focus();
    }

    leadTrigger.addEventListener("click", () => showLeadView("lead"));
    if (callbackBtn) callbackBtn.addEventListener("click", () => showLeadView("callback"));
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
    let livePollTimer = null;
    let pollBackoffUntil = 0;
    let pollDelayMs = 8000;
    let pollRequestSeq = 0;

    function basePollDelayMs() {
        return currentConversationStatus === "human" ? 3500 : 8000;
    }

    function stopLivePolling() {
        if (livePollTimer) {
            clearTimeout(livePollTimer);
            livePollTimer = null;
        }
    }

    function scheduleLivePolling(delayOverrideMs) {
        stopLivePolling();
        if (!chatWindow || chatWindow.style.display !== "flex") return;
        const waitMs = typeof delayOverrideMs === "number" ? Math.max(400, delayOverrideMs) : pollDelayMs;
        livePollTimer = setTimeout(pollLiveMessages, waitMs);
    }

    function syncHandoverUi() {
        if (handoverHumanBtn) {
            const baseLabel = (widgetConfig && widgetConfig.handover_button_label && String(widgetConfig.handover_button_label).trim())
                || "Request Human Agent";
            const enabled = Boolean(widgetConfig && widgetConfig.handover_enabled);
            handoverHumanBtn.style.display = enabled ? "inline-flex" : "none";
            if (isRequestingHandover) {
                handoverHumanBtn.disabled = true;
                handoverHumanBtn.textContent = "Connecting...";
            } else if (currentConversationStatus === "human") {
                handoverHumanBtn.disabled = true;
                handoverHumanBtn.textContent = currentAgentConnected ? "Agent Connected" : "Human Requested";
            } else {
                handoverHumanBtn.disabled = false;
                handoverHumanBtn.textContent = baseLabel;
            }
        }

        if (handoverStatusBanner) {
            handoverStatusBanner.className = "ai-chatbot-handover-status-banner";
            if (handoverErrorMessage) {
                handoverStatusBanner.classList.add("ai-chatbot-status-error");
                handoverStatusBanner.textContent = handoverErrorMessage;
                handoverStatusBanner.style.display = "flex";
            } else if (currentConversationStatus === "human") {
                if (currentAgentConnected) {
                    handoverStatusBanner.classList.add("ai-chatbot-status-connected");
                    handoverStatusBanner.textContent = "A support agent is connected to this conversation.";
                } else {
                    handoverStatusBanner.classList.add("ai-chatbot-status-waiting");
                    handoverStatusBanner.textContent = "Waiting for an available support agent...";
                }
                handoverStatusBanner.style.display = "flex";
            } else if (currentConversationStatus === "resolved") {
                handoverStatusBanner.classList.add("ai-chatbot-status-resolved");
                handoverStatusBanner.textContent = "This conversation is resolved. Send a message anytime to reopen.";
                handoverStatusBanner.style.display = "flex";
            } else {
                handoverStatusBanner.style.display = "none";
                handoverStatusBanner.textContent = "";
            }
        }
    }

    function applyServerConversationState(data) {
        if (!data || typeof data !== "object") return;
        const nextStatus = data.status ? String(data.status) : currentConversationStatus;
        const nextHandoverState = data.handover_state ? String(data.handover_state) : (
            nextStatus === "human" ? (data.agent_connected ? "agent_connected" : "waiting_for_agent") : (nextStatus === "resolved" ? "resolved" : "ai")
        );
        const nextConnected = nextStatus === "human" && Boolean(data.agent_connected);

        const changed = (nextStatus !== currentConversationStatus)
            || (nextHandoverState !== currentHandoverState)
            || (nextConnected !== currentAgentConnected);

        currentConversationStatus = nextStatus;
        currentHandoverState = nextHandoverState;
        currentAgentConnected = nextConnected;
        handoverErrorMessage = "";

        if (changed) {
            pollDelayMs = basePollDelayMs();
        }
        syncHandoverUi();
    }

    async function requestHumanHandover() {
        if (isRequestingHandover || currentConversationStatus === "human") {
            return;
        }
        if (!widgetConfig || !widgetConfig.handover_enabled) {
            return;
        }

        isRequestingHandover = true;
        handoverErrorMessage = "";
        syncHandoverUi();

        try {
            const res = await fetch(HANDOVER_API_URL, {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    api_key: botApiKey,
                    session_id: sessionId
                })
            });
            let data = null;
            try { data = await res.json(); } catch (_) {}

            if (!res.ok || !data || !data.success) {
                handoverErrorMessage = (data && data.error) ? String(data.error) : "Unable to request a human agent right now.";
                if (data && data.code === "HANDOVER_DISABLED") {
                    widgetConfig.handover_enabled = false;
                }
            } else {
                applyServerConversationState(data);
                pollDelayMs = 3500;
                scheduleLivePolling(1200);
            }
        } catch (_) {
            handoverErrorMessage = "Network error while requesting a human agent. Please retry.";
        } finally {
            isRequestingHandover = false;
            syncHandoverUi();
        }
    }

    if (handoverHumanBtn) {
        handoverHumanBtn.addEventListener("click", requestHumanHandover);
    }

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
        if (!chatWindow || chatWindow.style.display !== "flex") {
            stopLivePolling();
            return;
        }
        if (isStreaming) {
            scheduleLivePolling();
            return;
        }
        if (Date.now() < pollBackoffUntil) {
            scheduleLivePolling(Math.max(1000, pollBackoffUntil - Date.now()));
            return;
        }

        const mySeq = ++pollRequestSeq;
        try {
            const url = `${MESSAGES_API_URL}?key=${encodeURIComponent(botApiKey)}&session_id=${encodeURIComponent(sessionId)}&after_id=${lastPolledMessageId}`;
            const res = await fetch(url);
            if (mySeq !== pollRequestSeq || chatWindow.style.display !== "flex") {
                return;
            }
            if (res.status === 429) {
                pollDelayMs = Math.min(60000, Math.max(8000, pollDelayMs * 2));
                pollBackoffUntil = Date.now() + pollDelayMs;
                scheduleLivePolling(pollDelayMs);
                return;
            }
            if (!res.ok) {
                pollDelayMs = Math.min(60000, Math.max(basePollDelayMs(), pollDelayMs * 1.5));
                scheduleLivePolling(pollDelayMs);
                return;
            }
            const data = await res.json();
            if (mySeq !== pollRequestSeq || chatWindow.style.display !== "flex") {
                return;
            }
            if (data && data.success) {
                applyServerConversationState(data);
                pollDelayMs = basePollDelayMs();
                if (Array.isArray(data.messages)) {
                    for (const msg of data.messages) {
                        const id = Number(msg.id);
                        if (id > 0 && renderedMessageIds.has(id)) {
                            continue;
                        }
                        if (id > lastPolledMessageId) {
                            lastPolledMessageId = id;
                        }
                        if (id > 0) {
                            renderedMessageIds.add(id);
                        }
                        if (msg.role === "agent" || (msg.is_human && msg.role !== "user")) {
                            addMessage(msg.content, "agent", msg.author_name, id);
                        }
                    }
                }
            }
        } catch (_) {
            pollDelayMs = Math.min(60000, Math.max(basePollDelayMs(), pollDelayMs * 1.5));
        } finally {
            if (mySeq === pollRequestSeq && chatWindow && chatWindow.style.display === "flex") {
                scheduleLivePolling(pollDelayMs);
            }
        }
    }

    pingPresence();
    setInterval(pingPresence, 60000);

    /*
     * ==========================================
     * ADD MESSAGE
     * ==========================================
     */

    function attachFeedbackControls(bubbleEl, messageId) {
        if (!widgetConfig.feedback_enabled || !messageId || messageId <= 0) return;
        if (bubbleEl.querySelector(".ai-chatbot-feedback-row")) return;
        const row = document.createElement("div");
        row.className = "ai-chatbot-feedback-row";

        const upBtn = document.createElement("button");
        upBtn.type = "button";
        upBtn.className = "ai-chatbot-fb-btn";
        upBtn.textContent = "👍";
        upBtn.title = "Helpful";

        const downBtn = document.createElement("button");
        downBtn.type = "button";
        downBtn.className = "ai-chatbot-fb-btn";
        downBtn.textContent = "👎";
        downBtn.title = "Not helpful";

        async function sendFeedback(rating) {
            upBtn.disabled = true;
            downBtn.disabled = true;
            upBtn.classList.toggle("active", rating === "up");
            downBtn.classList.toggle("active", rating === "down");
            try {
                await fetch(FEEDBACK_API_URL, {
                    method: "POST",
                    headers: { "Content-Type": "application/json" },
                    body: JSON.stringify({
                        api_key: botApiKey,
                        session_id: sessionId,
                        message_id: messageId,
                        rating: rating
                    })
                });
            } catch (_) {}
        }

        upBtn.addEventListener("click", () => sendFeedback("up"));
        downBtn.addEventListener("click", () => sendFeedback("down"));
        row.appendChild(upBtn);
        row.appendChild(downBtn);
        bubbleEl.appendChild(row);
    }

    function addMessage(text, type, authorName, messageId, skipHistory) {
        const message = document.createElement("div");
        if (type === "user") {
            message.className = "ai-chatbot-message ai-chatbot-user";
            message.textContent = text;
            if (!skipHistory) saveHistory("user", text, null);
        } else if (type === "agent") {
            message.className = "ai-chatbot-message ai-chatbot-bot ai-chatbot-agent";
            const safeAuthor = authorName || "Support Agent";
            const badge = `<div style="font-size:10px;font-weight:700;color:#4f46e5;margin-bottom:4px;display:flex;align-items:center;gap:4px;"><span style="display:inline-block;width:6px;height:6px;border-radius:50%;background:#10b981;"></span> ${escapeHtml(safeAuthor)}</div>`;
            message.innerHTML = badge + renderMarkdown(text);
            if (!skipHistory) saveHistory("agent", text, messageId || null, safeAuthor);
            if (chatWindow.style.display !== "flex") {
                updateUnreadBadge(unreadCount + 1);
                playChime();
            }
        } else {
            message.className = "ai-chatbot-message ai-chatbot-bot";
            message.innerHTML = renderMarkdown(text);
            if (!skipHistory && text) saveHistory("bot", text, messageId);
            if (messageId) attachFeedbackControls(message, messageId);

            if (widgetConfig && widgetConfig.avatar_url) {
                const row = document.createElement("div");
                row.className = "ai-chatbot-bot-row";
                row.style.cssText = "display:flex;align-items:flex-end;gap:8px;max-width:100%;";
                const msgAv = document.createElement("img");
                msgAv.className = "ai-chatbot-msg-avatar";
                msgAv.src = widgetConfig.avatar_url;
                msgAv.alt = "";
                msgAv.style.cssText = "width:24px;height:24px;border-radius:50%;object-fit:cover;flex-shrink:0;";
                msgAv.onerror = () => { msgAv.style.display = "none"; };
                row.appendChild(msgAv);
                row.appendChild(message);
                messagesContainer.appendChild(row);
                if (shouldAutoScroll) {
                    messagesContainer.scrollTop = messagesContainer.scrollHeight;
                }
                return message;
            }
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
        // Initial connection / TTFT timeout: 90s (handles cold-start / prompt evaluation on CPU)
        // Inactivity timeout: 45s between subsequent tokens once streaming begins
        let hasReceivedToken = false;
        let timeoutId = setTimeout(function () {
            if (isStreaming && activeAbortController) {
                activeAbortController.abort("timeout");
            }
        }, 90000);

        function resetActivityTimeout(ms) {
            clearTimeout(timeoutId);
            timeoutId = setTimeout(function () {
                if (isStreaming && activeAbortController) {
                    activeAbortController.abort("timeout");
                }
            }, ms || 45000);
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
                    message: message,
                    visitor: visitorData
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

                resetActivityTimeout(hasReceivedToken ? 45000 : 90000);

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
                            hasReceivedToken = true;
                            resetActivityTimeout(45000);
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

                        if (data.type === "mode") {
                            if (data.mode === "human") {
                                clearTimeout(timer1);
                                clearTimeout(timer2);
                                if (typingIndicator && typingIndicator.parentNode) {
                                    typingIndicator.parentNode.removeChild(typingIndicator);
                                }
                                applyServerConversationState({
                                    status: "human",
                                    handover_state: data.handover_state || (data.agent_connected ? "agent_connected" : "waiting_for_agent"),
                                    agent_connected: Boolean(data.agent_connected)
                                });
                                scheduleLivePolling(1200);
                            }
                            continue;
                        }

                        if (data.type === "done") {
                            if (data.mode === "human") {
                                continue;
                            }
                            if (botMessage && accumulatedText) {
                                botMessage.innerHTML = renderMarkdown(accumulatedText);
                                const doneMsgId = Number(data.message_id || 0);
                                if (doneMsgId > 0) {
                                    renderedMessageIds.add(doneMsgId);
                                    if (doneMsgId > lastPolledMessageId) lastPolledMessageId = doneMsgId;
                                }
                                saveHistory("bot", accumulatedText, doneMsgId);
                                if (doneMsgId > 0) {
                                    attachFeedbackControls(botMessage, doneMsgId);
                                }
                                playChime();
                                if (chatWindow.style.display !== "flex") {
                                    updateUnreadBadge(unreadCount + 1);
                                }
                            }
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
        if (isSubmittingLead) {
            return;
        }

        if (!currentSubmissionToken) {
            currentSubmissionToken = newSubmissionToken();
        }

        const isDynamicForm = (formMode === "lead" && hasPublishedDynamicLeadForm() && leadDynamicBox);
        const origSubmitLabel = leadSubmit ? leadSubmit.textContent : "Submit Request";

        if (isDynamicForm) {
            const dynForm = widgetConfig.lead_form;
            const dynFields = Array.isArray(dynForm.fields) ? dynForm.fields : [];
            const dynData = {};
            let extName = "";
            let extEmail = "";
            let extPhone = "";

            for (const f of dynFields) {
                const fname = String(f.name || "");
                const ftype = String(f.type || "text").toLowerCase();
                let val = "";

                if (ftype === "radio") {
                    const checked = leadDynamicBox.querySelector(`input[type="radio"][data-field-name="${CSS.escape(fname)}"]:checked`);
                    val = checked ? checked.value : "";
                } else if (ftype === "consent" || ftype === "checkbox") {
                    const cb = leadDynamicBox.querySelector(`input[type="checkbox"][data-field-name="${CSS.escape(fname)}"]`);
                    val = cb ? cb.checked : false;
                } else {
                    const ctrl = leadDynamicBox.querySelector(`[data-field-name="${CSS.escape(fname)}"]`);
                    val = ctrl ? String(ctrl.value || "").trim() : "";
                }

                if (f.required) {
                    if ((ftype === "consent" || ftype === "checkbox") && val !== true) {
                        showLeadStatus(`Please confirm "${f.label || fname}".`, "error");
                        return;
                    }
                    if (ftype !== "consent" && ftype !== "checkbox" && val === "") {
                        showLeadStatus(`"${f.label || fname}" is required.`, "error");
                        return;
                    }
                }

                if (ftype === "email" && typeof val === "string" && val !== "" && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val)) {
                    showLeadStatus(`Please enter a valid email address for "${f.label || fname}".`, "error");
                    return;
                }

                dynData[fname] = val;
                if (fname === "name" || fname === "full_name") extName = String(val || "");
                if (ftype === "email") extEmail = String(val || "");
                if (ftype === "phone") extPhone = String(val || "");
            }

            isSubmittingLead = true;
            leadSubmit.disabled = true;
            leadSubmit.textContent = "Submitting...";
            showLeadStatus("", "");

            try {
                const response = await fetch(FORMS_SUBMIT_API_URL, {
                    method: "POST",
                    headers: { "Content-Type": "application/json" },
                    body: JSON.stringify({
                        api_key: botApiKey,
                        form_id: dynForm.id,
                        form_version: dynForm.version,
                        session_id: sessionId,
                        submission_token: currentSubmissionToken,
                        data: dynData,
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
                    const fieldErrs = data && data.validation_errors ? Object.values(data.validation_errors)[0] : null;
                    throw new Error(fieldErrs || (data && data.error) || "Unable to submit your form.");
                }

                if (extName || extPhone || extEmail) {
                    visitorData = { name: extName, phone: extPhone, email: extEmail };
                    try { sessionStorage.setItem(VISITOR_STORAGE_KEY, JSON.stringify(visitorData)); } catch (_) {}
                }

                showLeadStatus(data.message || dynForm.success_message || "Thank you! Your information has been submitted.", "success");
                leadForm.reset();
                currentSubmissionToken = newSubmissionToken();
            } catch (error) {
                console.error("AI Chatbot Dynamic Form:", error);
                showLeadStatus(error.message || "Unable to submit your form. Please try again.", "error");
            } finally {
                isSubmittingLead = false;
                leadSubmit.disabled = false;
                leadSubmit.textContent = dynForm.submit_button_text || origSubmitLabel;
            }
            return;
        }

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

        isSubmittingLead = true;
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
                    submission_token: currentSubmissionToken,
                    name: name,
                    phone: phone,
                    email: email,
                    message: message || (formMode === "prechat" ? "Pre-chat visitor details" : "Callback request"),
                    source: formMode === "callback" ? "widget_callback" : (formMode === "prechat" ? "widget_prechat" : "widget"),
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

            visitorData = { name, phone, email };
            try { sessionStorage.setItem(VISITOR_STORAGE_KEY, JSON.stringify(visitorData)); } catch (_) {}
            currentSubmissionToken = newSubmissionToken();

            if (formMode === "prechat") {
                leadForm.reset();
                showChatView();
                return;
            }

            showLeadStatus("Thank you! Your request has been submitted successfully.", "success");
            leadForm.reset();

        } catch (error) {
            console.error("AI Chatbot Lead:", error);
            showLeadStatus(error.message || "Unable to submit your request. Please try again.", "error");
        } finally {
            isSubmittingLead = false;
            leadSubmit.disabled = false;
            leadSubmit.textContent = formMode === "prechat" ? "Start Chat" : (formMode === "callback" ? "Request Callback" : "Submit Request");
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
