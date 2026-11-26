/**
 * Monk IT X AI Platform — Customer Onboarding Wizard
 * Step-by-step interactive onboarding flow with full state persistence,
 * duplicate agent prevention, live knowledge ingestion, website verification,
 * and SSE chat preview.
 */

(() => {
    'use strict';

    // Global Onboarding State
    const state = {
        csrfToken: '',
        user: null,
        organizationId: null,
        currentStep: 1,
        isCompleted: false,
        businessName: '',
        businessType: 'ecommerce',
        businessTypeCustom: '',
        businessWebsite: '',
        businessDescription: '',
        businessLanguage: 'English',
        supportEmail: '',
        agentId: null,
        agentName: 'Monk Support',
        agentWorkType: 'Customer Support',
        systemPrompt: '',
        welcomeMessage: 'Hi there! How can I help you today?',
        agentLanguage: 'English',
        agentModel: 'qwen3:0.6b',
        apiKey: '',
        knowledgeSources: [],
        uploadInFlight: false,
        knowledgePollTimer: null,
        websiteUrl: '',
        websiteConnected: false,
        websiteSkipped: false,
        embedSnippet: '',
        chatSessionId: 'onb_' + Math.random().toString(36).substring(2, 12)
    };

    /* =========================================================================
     * DOM Element References
     * ========================================================================= */
    const elements = {
        // User & Nav
        userAvatar: document.getElementById('user-avatar'),
        userDisplayName: document.getElementById('user-display-name'),
        progressFill: document.getElementById('progress-fill'),

        // Step Panes
        panes: {
            1: document.getElementById('step-pane-1'),
            2: document.getElementById('step-pane-2'),
            3: document.getElementById('step-pane-3'),
            4: document.getElementById('step-pane-4'),
            5: document.getElementById('step-pane-5')
        },
        navItems: {
            1: document.getElementById('step-nav-1'),
            2: document.getElementById('step-nav-2'),
            3: document.getElementById('step-nav-3'),
            4: document.getElementById('step-nav-4'),
            5: document.getElementById('step-nav-5')
        },
        alerts: {
            1: document.getElementById('step1-alert'),
            2: document.getElementById('step2-alert'),
            3: document.getElementById('step3-alert'),
            4: document.getElementById('step4-alert'),
            5: document.getElementById('step5-alert')
        },

        // Step 1
        businessName: document.getElementById('business-name'),
        businessWebsite: document.getElementById('business-website'),
        supportEmail: document.getElementById('support-email'),
        businessLanguage: document.getElementById('business-language'),
        businessDescription: document.getElementById('business-description'),
        businessTypeGrid: document.getElementById('business-type-grid'),
        customBusinessTypeWrap: document.getElementById('custom-business-type-wrap'),
        customBusinessType: document.getElementById('custom-business-type'),
        btnStep1Next: document.getElementById('btn-step1-next'),

        // Step 2
        agentName: document.getElementById('agent-name'),
        agentLanguage: document.getElementById('agent-language'),
        agentModel: document.getElementById('agent-model'),
        workTypeGrid: document.getElementById('work-type-grid'),
        systemPrompt: document.getElementById('system-prompt'),
        welcomeMessage: document.getElementById('welcome-message'),
        btnRegeneratePrompt: document.getElementById('btn-regenerate-prompt'),
        btnStep2Prev: document.getElementById('btn-step2-prev'),
        btnStep2Next: document.getElementById('btn-step2-next'),

        // Step 3
        tabs: {
            website: document.getElementById('tab-btn-website'),
            pdf: document.getElementById('tab-btn-pdf'),
            text: document.getElementById('tab-btn-text')
        },
        tabContents: {
            website: document.getElementById('tab-content-website'),
            pdf: document.getElementById('tab-content-pdf'),
            text: document.getElementById('tab-content-text')
        },
        crawlUrlInput: document.getElementById('crawl-url-input'),
        crawlMaxPages: document.getElementById('crawl-max-pages'),
        btnCrawlUrl: document.getElementById('btn-crawl-url'),
        pdfDropzone: document.getElementById('pdf-dropzone'),
        pdfFileInput: document.getElementById('pdf-file-input'),
        btnBrowsePdf: document.getElementById('btn-browse-pdf'),
        pdfSizeHint: document.getElementById('pdf-size-hint'),
        pdfUploadStatus: document.getElementById('pdf-upload-status'),
        manualTextTitle: document.getElementById('manual-text-title'),
        manualTextContent: document.getElementById('manual-text-content'),
        btnSaveManualText: document.getElementById('btn-save-manual-text'),
        sourceCount: document.getElementById('source-count'),
        sourceRequirementBadge: document.getElementById('source-requirement-badge'),
        sourcesListContainer: document.getElementById('sources-list-container'),
        btnStep3Prev: document.getElementById('btn-step3-prev'),
        btnStep3Next: document.getElementById('btn-step3-next'),

        // Step 4
        websiteUrlInput: document.getElementById('website-url-input'),
        widgetSnippetCode: document.getElementById('widget-snippet-code'),
        btnCopySnippet: document.getElementById('btn-copy-snippet'),
        websiteStatusBadge: document.getElementById('website-status-badge'),
        btnVerifyWebsite: document.getElementById('btn-verify-website'),
        btnSkipWebsite: document.getElementById('btn-skip-website'),
        verificationResultMsg: document.getElementById('verification-result-msg'),
        chatMockupAgentName: document.getElementById('chat-mockup-agent-name'),
        chatMockupMessages: document.getElementById('chat-mockup-messages'),
        chatMockupWelcome: document.getElementById('chat-mockup-welcome'),
        chatMockupForm: document.getElementById('chat-mockup-form'),
        chatMockupInput: document.getElementById('chat-mockup-input'),
        btnChatMockupSend: document.getElementById('btn-chat-mockup-send'),
        btnStep4Prev: document.getElementById('btn-step4-prev'),
        btnStep4Next: document.getElementById('btn-step4-next'),

        // Step 5
        summaryBusinessName: document.getElementById('summary-business-name'),
        summaryBusinessType: document.getElementById('summary-business-type'),
        summaryAgentName: document.getElementById('summary-agent-name'),
        summaryAgentWorkType: document.getElementById('summary-agent-work-type'),
        summaryKnowledgeCount: document.getElementById('summary-knowledge-count'),
        summaryWebsiteStatus: document.getElementById('summary-website-status'),
        summaryStatus: document.getElementById('summary-status'),
        summarySkippedNotice: document.getElementById('summary-skipped-notice'),
        btnGoDashboard: document.getElementById('btn-go-dashboard'),
        btnTestAgent: document.getElementById('btn-test-agent'),
        btnStep5Prev: document.getElementById('btn-step5-prev')
    };

    /* =========================================================================
     * Utility Functions
     * ========================================================================= */
    function showAlert(stepNum, message, type = 'danger') {
        const alertEl = elements.alerts[stepNum];
        if (!alertEl) return;
        alertEl.innerHTML = `<div class="alert alert-${type}">${escapeHtml(message)}</div>`;
    }

    function clearAlert(stepNum) {
        const alertEl = elements.alerts[stepNum];
        if (alertEl) alertEl.innerHTML = '';
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    async function apiRequest(url, options = {}) {
        const headers = {
            'Accept': 'application/json',
            ...(options.headers || {})
        };

        if (state.csrfToken) {
            headers['X-CSRF-Token'] = state.csrfToken;
        }

        const isFormData = options.body instanceof FormData;
        if (!isFormData && options.body && typeof options.body === 'object') {
            headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(options.body);
        }

        const fetchOptions = {
            credentials: 'same-origin',
            cache: 'no-store',
            ...options,
            headers
        };

        const res = await fetch(url, fetchOptions);

        if (res.status === 401) {
            window.location.replace('/login/');
            throw new Error('Session expired. Redirecting to login...');
        }

        const data = await res.json().catch(() => ({}));
        if (!res.ok && !data.error) {
            data.error = `HTTP error ${res.status}`;
        }

        return data;
    }

    /* =========================================================================
     * Stepper & Progress Navigation
     * ========================================================================= */
    function goToStep(stepNumber) {
        if (stepNumber < 1) stepNumber = 1;
        if (stepNumber > 5) stepNumber = 5;

        state.currentStep = stepNumber;

        // Update progress bar percentage
        const progressMap = { 1: '20%', 2: '40%', 3: '60%', 4: '80%', 5: '100%' };
        if (elements.progressFill) {
            elements.progressFill.style.width = progressMap[stepNumber];
        }

        // Update Nav Item States
        for (let i = 1; i <= 5; i++) {
            const navEl = elements.navItems[i];
            const paneEl = elements.panes[i];
            if (!navEl || !paneEl) continue;

            navEl.classList.remove('active', 'completed');
            paneEl.classList.remove('active');

            if (i < stepNumber) {
                navEl.classList.add('completed');
            } else if (i === stepNumber) {
                navEl.classList.add('active');
                paneEl.classList.add('active');
            }
        }

        // On Step 4, update interactive chat mockup and snippet
        if (stepNumber === 4) {
            refreshStep4Data();
        }

        // On Step 5, render final summary and trigger complete
        if (stepNumber === 5) {
            renderStep5Summary();
            autoCompleteOnboarding();
        }

        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    /* =========================================================================
     * Initialization & State Hydration
     * ========================================================================= */
    async function init() {
        try {
            // 1. Load authenticated session
            const sessionData = await apiRequest('/api/auth/session.php', { method: 'GET' });
            if (!sessionData || !sessionData.authenticated || !sessionData.user) {
                window.location.replace('/login/');
                return;
            }

            // Module 4: If customer has already completed onboarding earlier, redirect to /dashboard/
            if (sessionData.organization && sessionData.organization.onboarding_completed) {
                window.location.replace('/dashboard/');
                return;
            }

            // Module 4 Gating: Prevent customers without an active plan or active trial from accessing onboarding
            try {
                const entRes = await fetch('/api/billing/entitlements.php', {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' }
                });
                if (entRes.ok) {
                    const entData = await entRes.json();
                    if (entData && entData.success && entData.data && !entData.data.has_active_plan) {
                        window.location.href = '/pricing/?action=trial';
                        return;
                    }
                    const maxFileFormatted = entData?.data?.quotas?.storage?.max_file_size_formatted;
                    if (elements.pdfSizeHint && maxFileFormatted) {
                        elements.pdfSizeHint.textContent = `Supports PDF, TXT, MD (Max ${maxFileFormatted} per file on your current plan)`;
                    }
                }
            } catch (entErr) {
                console.warn('Entitlements check deferred in onboarding:', entErr);
            }

            state.csrfToken = sessionData.csrf_token || '';
            state.user = sessionData.user;
            state.organizationId = sessionData.organization ? sessionData.organization.id : null;

            // Render user badge in header
            const userDisplayName = (sessionData.user.name && sessionData.user.name.trim())
                ? sessionData.user.name.trim()
                : sessionData.user.email;
            if (elements.userDisplayName) elements.userDisplayName.textContent = userDisplayName;
            if (elements.userAvatar) {
                const initial = userDisplayName.charAt(0).toUpperCase();
                elements.userAvatar.textContent = initial;
            }

            // 2. Fetch onboarding state
            const stateRes = await apiRequest('/api/onboarding/state.php', { method: 'GET' });
            if (!stateRes.success && stateRes.code === 'SUBSCRIPTION_REQUIRED') {
                window.location.href = stateRes.redirect || '/pricing/?action=trial';
                return;
            }
            if (stateRes && stateRes.success && stateRes.data) {
                if (stateRes.data.is_completed) {
                    window.location.href = '/dashboard/';
                    return;
                }
                hydrateState(stateRes.data);
            }

            // 3. Attach all DOM event listeners
            setupEventListeners();

            // 4. Navigate to active step (resuming at incomplete step 1-5)
            goToStep(state.currentStep || 1);

        } catch (err) {
            console.error('Onboarding init failed:', err);
            showAlert(1, 'Failed to initialize workspace onboarding: ' + err.message);
        }
    }

    function hydrateState(data) {
        state.businessName = data.business_name || '';
        state.businessType = data.business_type || 'ecommerce';
        state.businessTypeCustom = data.business_type_custom || '';
        state.businessWebsite = data.business_website || '';
        state.businessDescription = data.business_description || '';
        state.businessLanguage = data.business_language || 'English';
        state.supportEmail = data.support_email || '';
        state.currentStep = parseInt(data.current_step, 10) || 1;
        state.isCompleted = !!data.is_completed;

        if (state.isCompleted) {
            window.location.href = '/dashboard/';
            return;
        }

        if (data.agent) {
            state.agentId = data.agent.id || null;
            state.agentName = data.agent.name || 'Monk Support';
            state.agentWorkType = data.agent.work_type || 'Customer Support';
            state.systemPrompt = data.agent.system_prompt || '';
            state.welcomeMessage = data.agent.welcome_message || 'Hi there! How can I help you today?';
            state.agentLanguage = data.agent.language || state.businessLanguage || 'English';
            state.agentModel = data.agent.model || 'qwen3:0.6b';
            state.apiKey = data.agent.api_key || '';
        } else {
            state.agentLanguage = state.businessLanguage || 'English';
        }

        if (data.knowledge_sources && Array.isArray(data.knowledge_sources)) {
            state.knowledgeSources = data.knowledge_sources;
        }

        if (data.website) {
            state.websiteUrl = data.website.url || '';
            state.websiteConnected = !!data.website.connected;
            state.websiteSkipped = !!data.website.skipped;
            state.embedSnippet = data.website.embed_snippet || '';
        }

        // Hydrate Step 1 Inputs
        if (elements.businessName) elements.businessName.value = state.businessName;
        if (elements.businessWebsite) elements.businessWebsite.value = state.businessWebsite;
        if (elements.supportEmail) elements.supportEmail.value = state.supportEmail;
        if (elements.businessLanguage) elements.businessLanguage.value = state.businessLanguage;
        if (elements.businessDescription) elements.businessDescription.value = state.businessDescription;
        selectBusinessTypeCard(state.businessType);
        if (state.businessType === 'other' && state.businessTypeCustom) {
            if (elements.customBusinessType) elements.customBusinessType.value = state.businessTypeCustom;
        }

        // Hydrate Step 2 Inputs
        if (elements.agentName) elements.agentName.value = state.agentName;
        if (elements.agentLanguage) elements.agentLanguage.value = state.agentLanguage;
        if (elements.agentModel) elements.agentModel.value = state.agentModel;
        selectWorkTypeCard(state.agentWorkType);
        if (elements.systemPrompt) elements.systemPrompt.value = state.systemPrompt;
        if (elements.welcomeMessage && state.welcomeMessage) elements.welcomeMessage.value = state.welcomeMessage;

        // Hydrate Step 3 Sources & default crawl URL
        if (elements.crawlUrlInput && !elements.crawlUrlInput.value && state.businessWebsite) {
            elements.crawlUrlInput.value = state.businessWebsite;
        }
        renderKnowledgeSources();

        // Render Step 4 Widget Snippet
        if (elements.widgetSnippetCode && state.embedSnippet) {
            elements.widgetSnippetCode.textContent = state.embedSnippet;
        }
        if (elements.websiteUrlInput) {
            elements.websiteUrlInput.value = state.websiteUrl || state.businessWebsite || '';
        }
        updateWebsiteBadge();
    }

    /* =========================================================================
     * Event Listeners Setup
     * ========================================================================= */
    function setupEventListeners() {
        // Step Navigation clicks
        for (let i = 1; i <= 5; i++) {
            const navEl = elements.navItems[i];
            if (!navEl) continue;
            navEl.addEventListener('click', () => {
                // Allow jumping to steps already visited or completed
                if (navEl.classList.contains('completed') || navEl.classList.contains('active')) {
                    goToStep(i);
                }
            });
        }

        /* --- STEP 1 EVENTS --- */
        if (elements.businessTypeGrid) {
            elements.businessTypeGrid.addEventListener('click', (e) => {
                const card = e.target.closest('.option-card');
                if (!card) return;
                const type = card.getAttribute('data-type');
                if (type) selectBusinessTypeCard(type);
            });
        }

        if (elements.btnStep1Next) {
            elements.btnStep1Next.addEventListener('click', handleStep1Next);
        }

        /* --- STEP 2 EVENTS --- */
        if (elements.workTypeGrid) {
            elements.workTypeGrid.addEventListener('click', (e) => {
                const card = e.target.closest('.option-card');
                if (!card) return;
                const workType = card.getAttribute('data-work-type');
                if (workType) {
                    selectWorkTypeCard(workType);
                    generatePromptForCurrentSelection();
                }
            });
        }

        if (elements.btnRegeneratePrompt) {
            elements.btnRegeneratePrompt.addEventListener('click', () => generatePromptForCurrentSelection(true));
        }

        if (elements.btnStep2Prev) {
            elements.btnStep2Prev.addEventListener('click', () => goToStep(1));
        }

        if (elements.btnStep2Next) {
            elements.btnStep2Next.addEventListener('click', handleStep2Next);
        }

        /* --- STEP 3 EVENTS --- */
        // Tabs
        Object.keys(elements.tabs).forEach((tabKey) => {
            const tabBtn = elements.tabs[tabKey];
            if (!tabBtn) return;
            tabBtn.addEventListener('click', () => switchKnowledgeTab(tabKey));
        });

        // Tab 1: Crawler
        if (elements.btnCrawlUrl) {
            elements.btnCrawlUrl.addEventListener('click', handleCrawlUrl);
        }

        // Tab 2: PDF Dropzone & File Input
        if (elements.btnBrowsePdf && elements.pdfFileInput) {
            elements.btnBrowsePdf.addEventListener('click', () => elements.pdfFileInput.click());
        }
        if (elements.pdfDropzone) {
            elements.pdfDropzone.addEventListener('dragover', (e) => {
                e.preventDefault();
                elements.pdfDropzone.classList.add('dragover');
            });
            elements.pdfDropzone.addEventListener('dragleave', () => {
                elements.pdfDropzone.classList.remove('dragover');
            });
            elements.pdfDropzone.addEventListener('drop', (e) => {
                e.preventDefault();
                elements.pdfDropzone.classList.remove('dragover');
                if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                    uploadPdfFile(e.dataTransfer.files[0]);
                }
            });
        }
        if (elements.pdfFileInput) {
            elements.pdfFileInput.addEventListener('change', (e) => {
                if (e.target.files && e.target.files.length > 0) {
                    uploadPdfFile(e.target.files[0]);
                }
            });
        }

        // Tab 3: Manual Text
        if (elements.btnSaveManualText) {
            elements.btnSaveManualText.addEventListener('click', handleSaveManualText);
        }

        // Delete Knowledge source delegation
        if (elements.sourcesListContainer) {
            elements.sourcesListContainer.addEventListener('click', handleSourceListAction);
        }

        if (elements.btnStep3Prev) {
            elements.btnStep3Prev.addEventListener('click', () => goToStep(2));
        }

        if (elements.btnStep3Next) {
            elements.btnStep3Next.addEventListener('click', () => {
                const indexedCount = state.knowledgeSources.filter(
                    (s) => (s.status || '').toUpperCase() === 'INDEXED'
                ).length;
                if (indexedCount < 1) {
                    showAlert(3, 'Please ensure at least 1 knowledge source is indexed successfully before proceeding.');
                    return;
                }
                goToStep(4);
            });
        }

        /* --- STEP 4 EVENTS --- */
        if (elements.btnCopySnippet) {
            elements.btnCopySnippet.addEventListener('click', handleCopySnippet);
        }

        if (elements.btnVerifyWebsite) {
            elements.btnVerifyWebsite.addEventListener('click', handleVerifyWebsite);
        }

        if (elements.btnSkipWebsite) {
            elements.btnSkipWebsite.addEventListener('click', handleSkipWebsite);
        }

        if (elements.chatMockupForm) {
            elements.chatMockupForm.addEventListener('submit', (e) => {
                e.preventDefault();
                handleSendMockupChat();
            });
        }

        if (elements.btnStep4Prev) {
            elements.btnStep4Prev.addEventListener('click', () => goToStep(3));
        }

        if (elements.btnStep4Next) {
            elements.btnStep4Next.addEventListener('click', () => goToStep(5));
        }

        /* --- STEP 5 EVENTS --- */
        if (elements.btnGoDashboard) {
            elements.btnGoDashboard.addEventListener('click', () => {
                window.location.href = '/dashboard/';
            });
        }

        if (elements.btnTestAgent) {
            elements.btnTestAgent.addEventListener('click', () => {
                goToStep(4);
            });
        }

        if (elements.btnStep5Prev) {
            elements.btnStep5Prev.addEventListener('click', () => goToStep(4));
        }
    }

    /* =========================================================================
     * STEP 1: Handlers
     * ========================================================================= */
    function selectBusinessTypeCard(type) {
        state.businessType = type;
        if (!elements.businessTypeGrid) return;

        const cards = elements.businessTypeGrid.querySelectorAll('.option-card');
        cards.forEach((card) => {
            if (card.getAttribute('data-type') === type) {
                card.classList.add('selected');
            } else {
                card.classList.remove('selected');
            }
        });

        if (elements.customBusinessTypeWrap) {
            if (type === 'other') {
                elements.customBusinessTypeWrap.style.display = 'block';
                if (elements.customBusinessType) elements.customBusinessType.focus();
            } else {
                elements.customBusinessTypeWrap.style.display = 'none';
            }
        }
    }

    async function handleStep1Next() {
        clearAlert(1);

        const businessName = elements.businessName ? elements.businessName.value.trim() : '';
        if (!businessName) {
            showAlert(1, 'Please enter your business or company name.');
            elements.businessName.focus();
            return;
        }

        let customType = '';
        if (state.businessType === 'other') {
            customType = elements.customBusinessType ? elements.customBusinessType.value.trim() : '';
            if (!customType) {
                showAlert(1, 'Please specify your custom business type.');
                elements.customBusinessType.focus();
                return;
            }
        }

        const businessWebsite = elements.businessWebsite ? elements.businessWebsite.value.trim() : '';
        if (businessWebsite) {
            try {
                const parsedUrl = new URL(businessWebsite);
                if (parsedUrl.protocol !== 'http:' && parsedUrl.protocol !== 'https:') {
                    throw new Error('Invalid protocol');
                }
            } catch (e) {
                showAlert(1, 'Please enter a valid website URL (e.g., https://acme.com).');
                elements.businessWebsite.focus();
                return;
            }
        }

        const supportEmail = elements.supportEmail ? elements.supportEmail.value.trim() : '';
        if (supportEmail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(supportEmail)) {
            showAlert(1, 'Please enter a valid business contact email address.');
            elements.supportEmail.focus();
            return;
        }

        const businessLanguage = elements.businessLanguage ? (elements.businessLanguage.value || 'English') : 'English';
        const businessDescription = elements.businessDescription ? elements.businessDescription.value.trim() : '';

        setButtonLoading(elements.btnStep1Next, true, 'Saving...');

        try {
            const res = await apiRequest('/api/onboarding/step1.php', {
                method: 'POST',
                body: {
                    business_name: businessName,
                    business_type: state.businessType,
                    business_type_custom: customType,
                    business_website: businessWebsite,
                    business_description: businessDescription,
                    business_language: businessLanguage,
                    support_email: supportEmail
                }
            });

            if (!res.success) {
                throw new Error(res.error || 'Failed to save business details.');
            }

            state.businessName = businessName;
            state.businessTypeCustom = customType;
            state.businessWebsite = businessWebsite;
            state.businessDescription = businessDescription;
            state.businessLanguage = businessLanguage;
            state.supportEmail = supportEmail;

            if (!state.agentId && elements.agentLanguage) {
                state.agentLanguage = businessLanguage;
                elements.agentLanguage.value = businessLanguage;
            }
            if (elements.crawlUrlInput && !elements.crawlUrlInput.value && businessWebsite) {
                elements.crawlUrlInput.value = businessWebsite;
            }
            if (elements.websiteUrlInput && !elements.websiteUrlInput.value && businessWebsite) {
                elements.websiteUrlInput.value = businessWebsite;
            }

            // Pre-generate tailored prompt for step 2 if system prompt is empty
            if (!state.systemPrompt || state.systemPrompt.trim() === '') {
                await generatePromptForCurrentSelection();
            }

            goToStep(2);
        } catch (err) {
            showAlert(1, err.message);
        } finally {
            setButtonLoading(elements.btnStep1Next, false, 'Continue to Agent Setup →');
        }
    }

    /* =========================================================================
     * STEP 2: Handlers
     * ========================================================================= */
    function selectWorkTypeCard(workType) {
        state.agentWorkType = workType;
        if (!elements.workTypeGrid) return;

        const cards = elements.workTypeGrid.querySelectorAll('.option-card');
        cards.forEach((card) => {
            if (card.getAttribute('data-work-type') === workType) {
                card.classList.add('selected');
            } else {
                card.classList.remove('selected');
            }
        });
    }

    async function generatePromptForCurrentSelection(force = false) {
        if (!force && state.systemPrompt && state.systemPrompt.trim() !== '') {
            return;
        }

        try {
            if (elements.btnRegeneratePrompt) {
                elements.btnRegeneratePrompt.textContent = 'Generating...';
                elements.btnRegeneratePrompt.disabled = true;
            }

            const promptRes = await apiRequest('/api/onboarding/step2-prompt.php', {
                method: 'POST',
                body: {
                    business_name: state.businessName || 'Our Business',
                    business_type: state.businessType,
                    work_type: state.agentWorkType,
                    business_description: state.businessDescription || '',
                    language: (elements.agentLanguage && elements.agentLanguage.value) || state.agentLanguage || state.businessLanguage || 'English'
                }
            });

            if (promptRes.success && promptRes.data && promptRes.data.prompt) {
                state.systemPrompt = promptRes.data.prompt;
                if (elements.systemPrompt) {
                    elements.systemPrompt.value = state.systemPrompt;
                }
            }
        } catch (err) {
            console.error('Prompt generation failed:', err);
        } finally {
            if (elements.btnRegeneratePrompt) {
                elements.btnRegeneratePrompt.textContent = '✨ Regenerate with AI';
                elements.btnRegeneratePrompt.disabled = false;
            }
        }
    }

    async function handleStep2Next() {
        clearAlert(2);

        const agentName = elements.agentName ? elements.agentName.value.trim() : '';
        if (!agentName) {
            showAlert(2, 'Please enter a name for your AI agent.');
            elements.agentName.focus();
            return;
        }

        const systemPrompt = elements.systemPrompt ? elements.systemPrompt.value.trim() : '';
        if (!systemPrompt) {
            showAlert(2, 'Please provide or generate a system prompt for your AI agent.');
            elements.systemPrompt.focus();
            return;
        }

        const welcomeMessage = elements.welcomeMessage ? elements.welcomeMessage.value.trim() : '';
        const agentLanguage = elements.agentLanguage ? (elements.agentLanguage.value || 'English') : (state.agentLanguage || 'English');
        const agentModel = elements.agentModel ? (elements.agentModel.value || 'qwen3:0.6b') : (state.agentModel || 'qwen3:0.6b');

        setButtonLoading(elements.btnStep2Next, true, 'Configuring Agent...');

        try {
            const res = await apiRequest('/api/onboarding/step2.php', {
                method: 'POST',
                body: {
                    agent_name: agentName,
                    agent_work_type: state.agentWorkType,
                    system_prompt: systemPrompt,
                    welcome_message: welcomeMessage,
                    language: agentLanguage,
                    model: agentModel
                }
            });

            if (!res.success) {
                throw new Error(res.error || 'Failed to configure agent.');
            }

            state.agentName = agentName;
            state.systemPrompt = systemPrompt;
            state.welcomeMessage = welcomeMessage || 'Hi there! How can I help you today?';
            state.agentLanguage = agentLanguage;
            state.agentModel = agentModel;

            if (res.data && res.data.agent) {
                state.agentId = res.data.agent.id || state.agentId;
                state.apiKey = res.data.agent.api_key || state.apiKey;
                state.agentLanguage = res.data.agent.language || agentLanguage;
                state.agentModel = res.data.agent.model || agentModel;
            }

            goToStep(3);
        } catch (err) {
            showAlert(2, err.message);
        } finally {
            setButtonLoading(elements.btnStep2Next, false, 'Continue to Knowledge →');
        }
    }

    /* =========================================================================
     * STEP 3: Handlers (Knowledge Management)
     * ========================================================================= */
    function switchKnowledgeTab(tabKey) {
        Object.keys(elements.tabs).forEach((key) => {
            const btn = elements.tabs[key];
            const content = elements.tabContents[key];
            if (!btn || !content) return;

            if (key === tabKey) {
                btn.classList.add('active');
                content.classList.add('active');
            } else {
                btn.classList.remove('active');
                content.classList.remove('active');
            }
        });
    }

    function renderKnowledgeSources() {
        const count = state.knowledgeSources.length;
        const indexedCount = state.knowledgeSources.filter(
            (s) => (s.status || '').toUpperCase() === 'INDEXED'
        ).length;
        const hasProcessing = state.knowledgeSources.some((s) => {
            const st = (s.status || '').toUpperCase();
            return st === 'PROCESSING' || st === 'PENDING' || st === 'INDEXING';
        });

        if (elements.sourceCount) elements.sourceCount.textContent = indexedCount;

        if (elements.sourceRequirementBadge) {
            if (indexedCount >= 1) {
                elements.sourceRequirementBadge.className = 'badge badge-success';
                elements.sourceRequirementBadge.textContent = 'Requirement Met';
            } else if (count >= 1) {
                elements.sourceRequirementBadge.className = 'badge badge-warning';
                elements.sourceRequirementBadge.textContent = hasProcessing ? 'Processing...' : 'Need 1 Indexed Source';
            } else {
                elements.sourceRequirementBadge.className = 'badge badge-warning';
                elements.sourceRequirementBadge.textContent = 'At least 1 required';
            }
        }

        if (elements.btnStep3Next) {
            elements.btnStep3Next.disabled = (indexedCount < 1);
        }

        if (state.knowledgePollTimer) {
            clearTimeout(state.knowledgePollTimer);
            state.knowledgePollTimer = null;
        }
        if (hasProcessing) {
            state.knowledgePollTimer = setTimeout(() => {
                refreshKnowledgeSources();
            }, 2500);
        }

        if (!elements.sourcesListContainer) return;

        if (count === 0) {
            elements.sourcesListContainer.innerHTML = `
                <div style="padding: 24px; text-align: center; color: var(--text-muted); font-size: 13px;">
                    No knowledge sources added yet. Use one of the options above to add data.
                </div>
            `;
            return;
        }

        const typeIcons = {
            'pdf': '📄',
            'txt': '📝',
            'text': '📝',
            'md': '📝',
            'web': '🌐',
            'url': '🌐'
        };

        const rowsHtml = state.knowledgeSources.map((source) => {
            const icon = typeIcons[source.file_type] || '📁';
            const statusUpper = (source.status || 'INDEXED').toUpperCase();

            let statusBadge = `<span class="badge badge-success">${escapeHtml(statusUpper)}</span>`;
            if (statusUpper === 'INDEXING' || statusUpper === 'PROCESSING' || statusUpper === 'PENDING') {
                statusBadge = `<span class="badge badge-warning">${escapeHtml(statusUpper)}</span>`;
            } else if (statusUpper === 'FAILED') {
                statusBadge = `<span class="badge badge-danger">${escapeHtml(statusUpper)}</span>`;
            }

            const errorHtml = (statusUpper === 'FAILED' && source.error_message)
                ? `<div class="source-error-detail">${escapeHtml(source.error_message)}</div>`
                : '';

            const retryBtnHtml = (statusUpper === 'FAILED')
                ? `<button type="button" class="btn-retry-source" data-id="${source.id}" title="Retry ingestion">🔄 Retry</button>`
                : '';

            return `
                <div class="source-item" data-id="${source.id}">
                    <div class="source-info">
                        <div class="source-icon">${icon}</div>
                        <div>
                            <div class="source-title">${escapeHtml(source.name || 'Knowledge Document')}</div>
                            <div class="source-meta">${escapeHtml(source.file_type || 'text')} • Added on ${new Date(source.created_at).toLocaleDateString()}</div>
                            ${errorHtml}
                        </div>
                    </div>
                    <div style="display: flex; align-items: center; gap: 10px;">
                        ${statusBadge}
                        ${retryBtnHtml}
                        <button type="button" class="btn btn-ghost btn-delete-source" data-id="${source.id}" style="color: var(--danger); padding: 4px 8px; font-size: 12px;" title="Delete this source">
                            🗑️
                        </button>
                    </div>
                </div>
            `;
        }).join('');

        elements.sourcesListContainer.innerHTML = rowsHtml;
    }

    async function refreshKnowledgeSources() {
        try {
            const botParam = state.agentId ? `?bot_id=${state.agentId}` : '';
            const res = await apiRequest(`/api/onboarding/knowledge-sources.php${botParam}`, { method: 'GET' });
            if (res.success && Array.isArray(res.sources)) {
                state.knowledgeSources = res.sources;
                renderKnowledgeSources();
            }
        } catch (err) {
            console.error('Failed to refresh knowledge sources:', err);
        }
    }

    async function handleCrawlUrl() {
        clearAlert(3);
        const url = elements.crawlUrlInput ? elements.crawlUrlInput.value.trim() : '';
        if (!url) {
            showAlert(3, 'Please enter a valid website URL to crawl.');
            elements.crawlUrlInput.focus();
            return;
        }

        const maxPages = elements.crawlMaxPages ? parseInt(elements.crawlMaxPages.value, 10) : 5;

        setButtonLoading(elements.btnCrawlUrl, true, 'Crawling...');

        try {
            const res = await apiRequest('/api/knowledge/crawl.php', {
                method: 'POST',
                body: {
                    bot_id: state.agentId,
                    url,
                    max_pages: maxPages
                }
            });

            if (!res.success) {
                throw new Error(res.error || 'Failed to crawl website.');
            }

            showAlert(3, `Website crawled successfully! Indexed ${res.pages_crawled || 1} page(s) into Qdrant.`, 'success');
            if (elements.crawlUrlInput) elements.crawlUrlInput.value = '';
            await refreshKnowledgeSources();
        } catch (err) {
            showAlert(3, err.message);
            await refreshKnowledgeSources();
        } finally {
            setButtonLoading(elements.btnCrawlUrl, false, 'Crawl & Ingest');
        }
    }

    async function uploadPdfFile(file) {
        clearAlert(3);
        if (!file || state.uploadInFlight) return;

        const validExts = ['.pdf', '.txt', '.md'];
        const fileName = file.name.toLowerCase();
        const hasValidExt = validExts.some((ext) => fileName.endsWith(ext));

        if (!hasValidExt) {
            showAlert(3, 'Unsupported file format. Please upload a PDF, TXT, or MD file.');
            if (elements.pdfFileInput) elements.pdfFileInput.value = '';
            return;
        }

        state.uploadInFlight = true;
        if (elements.btnBrowsePdf) elements.btnBrowsePdf.disabled = true;

        if (elements.pdfUploadStatus) {
            elements.pdfUploadStatus.innerHTML = `
                <div class="alert alert-info">
                    <span class="spinner"></span> Ingesting and vectorizing <strong>${escapeHtml(file.name)}</strong>...
                </div>
            `;
        }

        const formData = new FormData();
        formData.append('bot_id', state.agentId);
        formData.append('document', file);

        try {
            const res = await apiRequest('/api/knowledge/upload.php', {
                method: 'POST',
                body: formData
            });

            if (!res.success) {
                throw new Error(res.error || 'Failed to upload document.');
            }

            if (elements.pdfUploadStatus) {
                elements.pdfUploadStatus.innerHTML = `
                    <div class="alert alert-success">
                        ✅ <strong>${escapeHtml(file.name)}</strong> processed and indexed successfully into Qdrant!
                    </div>
                `;
            }

            await refreshKnowledgeSources();
        } catch (err) {
            if (elements.pdfUploadStatus) {
                elements.pdfUploadStatus.innerHTML = `
                    <div class="alert alert-danger">${escapeHtml(err.message)}</div>
                `;
            }
            await refreshKnowledgeSources();
        } finally {
            state.uploadInFlight = false;
            if (elements.btnBrowsePdf) elements.btnBrowsePdf.disabled = false;
            if (elements.pdfFileInput) elements.pdfFileInput.value = '';
        }
    }

    async function handleSaveManualText() {
        clearAlert(3);
        const title = elements.manualTextTitle ? elements.manualTextTitle.value.trim() : '';
        const content = elements.manualTextContent ? elements.manualTextContent.value.trim() : '';

        if (!title) {
            showAlert(3, 'Please enter a title for your knowledge document.');
            elements.manualTextTitle.focus();
            return;
        }

        if (content.length < 20) {
            showAlert(3, 'Content is too short. Please provide at least 20 characters of information.');
            elements.manualTextContent.focus();
            return;
        }

        if (content.length > 200000) {
            showAlert(3, 'Content exceeds the maximum allowed length of 200,000 characters.');
            elements.manualTextContent.focus();
            return;
        }

        setButtonLoading(elements.btnSaveManualText, true, 'Indexing Text...');

        try {
            const res = await apiRequest('/api/onboarding/step3-manual.php', {
                method: 'POST',
                body: {
                    bot_id: state.agentId,
                    title,
                    content
                }
            });

            if (!res.success) {
                throw new Error(res.error || 'Failed to index manual text.');
            }

            showAlert(3, `Document "${title}" indexed successfully with ${res.chunks || 1} knowledge vectors.`, 'success');
            if (elements.manualTextTitle) elements.manualTextTitle.value = '';
            if (elements.manualTextContent) elements.manualTextContent.value = '';

            await refreshKnowledgeSources();
        } catch (err) {
            showAlert(3, err.message);
            await refreshKnowledgeSources();
        } finally {
            setButtonLoading(elements.btnSaveManualText, false, 'Save & Index Text');
        }
    }

    async function handleSourceListAction(e) {
        const retryBtn = e.target.closest('.btn-retry-source');
        if (retryBtn) {
            const docId = retryBtn.getAttribute('data-id');
            if (!docId) return;

            clearAlert(3);
            setButtonLoading(retryBtn, true, 'Retrying...');

            try {
                const res = await apiRequest('/api/onboarding/retry-source.php', {
                    method: 'POST',
                    body: {
                        bot_id: state.agentId,
                        document_id: parseInt(docId, 10)
                    }
                });

                if (!res.success) {
                    throw new Error(res.error || 'Retry failed.');
                }

                showAlert(3, `Source "${res.name || 'Document'}" re-indexed successfully (${res.chunks || 1} vectors).`, 'success');
                await refreshKnowledgeSources();
            } catch (err) {
                showAlert(3, err.message);
                await refreshKnowledgeSources();
            }
            return;
        }

        const deleteBtn = e.target.closest('.btn-delete-source');
        if (!deleteBtn) return;

        const docId = deleteBtn.getAttribute('data-id');
        if (!docId) return;

        if (!confirm('Are you sure you want to delete this knowledge source?')) {
            return;
        }

        try {
            const res = await apiRequest('/api/onboarding/knowledge-source.php', {
                method: 'DELETE',
                body: {
                    bot_id: state.agentId,
                    document_id: parseInt(docId, 10)
                }
            });

            if (!res.success) {
                throw new Error(res.error || 'Failed to delete knowledge source.');
            }

            await refreshKnowledgeSources();
        } catch (err) {
            showAlert(3, err.message);
        }
    }

    /* =========================================================================
     * STEP 4: Handlers (Website Embed & Verification & Live Chat)
     * ========================================================================= */
    function refreshStep4Data() {
        clearAlert(4);

        // Pre-fill agent name and welcome bubble in live chat
        if (elements.chatMockupAgentName) {
            elements.chatMockupAgentName.textContent = state.agentName || 'Monk Support';
        }

        if (elements.chatMockupWelcome) {
            elements.chatMockupWelcome.textContent = state.welcomeMessage || 'Hi there! How can I help you today?';
        }

        // Generate embed snippet if missing
        if (!state.embedSnippet && state.apiKey) {
            const host = window.location.host || 'localhost:8080';
            const protocol = window.location.protocol || 'http:';
            state.embedSnippet = `<!-- Monk IT X AI Chatbot Widget -->\n<script src="${protocol}//${host}/widget.js" data-key="${state.apiKey}"></script>`;
        }

        if (elements.widgetSnippetCode && state.embedSnippet) {
            elements.widgetSnippetCode.textContent = state.embedSnippet;
        }

        if (elements.websiteUrlInput) {
            elements.websiteUrlInput.value = state.websiteUrl || state.businessWebsite || '';
        }

        updateWebsiteBadge();
    }

    function updateWebsiteBadge() {
        if (!elements.websiteStatusBadge) return;

        if (state.websiteConnected) {
            elements.websiteStatusBadge.className = 'badge badge-success';
            elements.websiteStatusBadge.textContent = 'Connected';
        } else if (state.websiteSkipped) {
            elements.websiteStatusBadge.className = 'badge badge-neutral';
            elements.websiteStatusBadge.textContent = 'Not Connected (Skipped)';
        } else {
            elements.websiteStatusBadge.className = 'badge badge-neutral';
            elements.websiteStatusBadge.textContent = 'Not Connected';
        }
    }

    function handleCopySnippet() {
        const snippet = elements.widgetSnippetCode ? elements.widgetSnippetCode.textContent : state.embedSnippet;
        if (!snippet) return;

        navigator.clipboard.writeText(snippet).then(() => {
            if (elements.btnCopySnippet) {
                const originalText = elements.btnCopySnippet.textContent;
                elements.btnCopySnippet.textContent = '✅ Copied!';
                elements.btnCopySnippet.classList.add('btn-primary');
                elements.btnCopySnippet.classList.remove('btn-outline');
                setTimeout(() => {
                    elements.btnCopySnippet.textContent = originalText;
                    elements.btnCopySnippet.classList.remove('btn-primary');
                    elements.btnCopySnippet.classList.add('btn-outline');
                }, 2000);
            }
        }).catch((err) => {
            console.error('Clipboard copy failed:', err);
        });
    }

    async function handleVerifyWebsite() {
        clearAlert(4);
        if (elements.verificationResultMsg) elements.verificationResultMsg.innerHTML = '';

        const url = elements.websiteUrlInput ? elements.websiteUrlInput.value.trim() : '';
        if (!url) {
            showAlert(4, 'Please enter your website URL before verifying installation.');
            elements.websiteUrlInput.focus();
            return;
        }

        if (elements.websiteStatusBadge) {
            elements.websiteStatusBadge.className = 'badge badge-warning';
            elements.websiteStatusBadge.textContent = 'Verification Pending...';
        }

        setButtonLoading(elements.btnVerifyWebsite, true, 'Verifying...');

        try {
            const res = await apiRequest('/api/onboarding/verify-website.php', {
                method: 'POST',
                body: {
                    bot_id: state.agentId,
                    website_url: url
                }
            });

            if (res.success && res.verified) {
                state.websiteConnected = true;
                state.websiteSkipped = false;
                state.websiteUrl = url;
                updateWebsiteBadge();

                if (elements.verificationResultMsg) {
                    elements.verificationResultMsg.innerHTML = `
                        <div class="alert alert-success">
                            🎉 <strong>Widget Connected!</strong> We verified the snippet on your website. Your visitors can now chat with ${escapeHtml(state.agentName)}.
                        </div>
                    `;
                }
            } else {
                state.websiteConnected = false;
                updateWebsiteBadge();
                if (elements.verificationResultMsg) {
                    elements.verificationResultMsg.innerHTML = `
                        <div class="alert alert-danger">
                            ❌ <strong>Verification Failed:</strong> ${escapeHtml(res.error || 'Widget script could not be detected on the specified URL.')}
                        </div>
                    `;
                }
            }
        } catch (err) {
            state.websiteConnected = false;
            updateWebsiteBadge();
            if (elements.verificationResultMsg) {
                elements.verificationResultMsg.innerHTML = `
                    <div class="alert alert-danger">
                        ❌ <strong>Verification Failed:</strong> ${escapeHtml(err.message)}
                    </div>
                `;
            }
        } finally {
            setButtonLoading(elements.btnVerifyWebsite, false, '🔍 Verify Installation');
        }
    }

    async function handleSkipWebsite() {
        clearAlert(4);
        const url = elements.websiteUrlInput ? elements.websiteUrlInput.value.trim() : '';

        try {
            const res = await apiRequest('/api/onboarding/skip-website.php', {
                method: 'POST',
                body: { url }
            });

            state.websiteConnected = false;
            state.websiteSkipped = true;
            if (url) state.websiteUrl = url;

            goToStep(5);
        } catch (err) {
            showAlert(4, err.message);
        }
    }

    /* --- Interactive Live Preview Chat via SSE --- */
    async function handleSendMockupChat() {
        const inputEl = elements.chatMockupInput;
        const msgContainer = elements.chatMockupMessages;
        if (!inputEl || !msgContainer) return;

        const messageText = inputEl.value.trim();
        if (!messageText) return;

        inputEl.value = '';
        if (elements.btnChatMockupSend) elements.btnChatMockupSend.disabled = true;

        // 1. Append User Message Bubble
        const userBubble = document.createElement('div');
        userBubble.className = 'chat-bubble user';
        userBubble.textContent = messageText;
        msgContainer.appendChild(userBubble);
        msgContainer.scrollTop = msgContainer.scrollHeight;

        // 2. Append Initial Bot Bubble with Thinking State
        const botBubble = document.createElement('div');
        botBubble.className = 'chat-bubble bot';
        botBubble.innerHTML = '<span class="spinner" style="border-top-color: var(--brand-primary); width: 12px; height: 12px;"></span> <em>Thinking...</em>';
        msgContainer.appendChild(botBubble);
        msgContainer.scrollTop = msgContainer.scrollHeight;

        // 3. Dispatch to SSE /api/chat-stream.php
        try {
            const apiKey = state.apiKey;
            if (!apiKey) {
                botBubble.textContent = 'Error: Chatbot API key is not ready. Please refresh or retry.';
                return;
            }

            const response = await fetch('/api/chat-stream.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'text/event-stream'
                },
                body: JSON.stringify({
                    api_key: apiKey,
                    message: messageText,
                    session_id: state.chatSessionId
                })
            });

            if (!response.ok) {
                botBubble.textContent = `Error connecting to AI engine (HTTP ${response.status}).`;
                return;
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder('utf-8');
            let botText = '';
            let botTextEl = null;
            let buffer = '';

            while (true) {
                const { value, done } = await reader.read();
                if (done) break;

                buffer += decoder.decode(value, { stream: true });
                const lines = buffer.split('\n');
                buffer = lines.pop(); // keep partial line

                for (const line of lines) {
                    const trimmed = line.trim();
                    if (!trimmed.startsWith('data:')) continue;

                    const jsonStr = trimmed.replace(/^data:\s*/, '');
                    if (!jsonStr) continue;

                    try {
                        const event = JSON.parse(jsonStr);
                        if (event.type === 'status' && botText === '') {
                            botBubble.innerHTML = `<span class="spinner" style="border-top-color: var(--brand-primary); width: 12px; height: 12px;"></span> <em>${escapeHtml(event.message || 'Searching knowledge base...')}</em>`;
                        } else if (event.type === 'token') {
                            const chunk = typeof event.content === 'string'
                                ? event.content
                                : (typeof event.token === 'string' ? event.token : '');
                            if (chunk !== '') {
                                if (!botTextEl) {
                                    botBubble.innerHTML = '';
                                    botTextEl = document.createElement('div');
                                    botBubble.appendChild(botTextEl);
                                }
                                botText += chunk;
                                botTextEl.textContent = botText;
                                msgContainer.scrollTop = msgContainer.scrollHeight;
                            }
                        } else if (event.type === 'done') {
                            if (Array.isArray(event.sources) && event.sources.length > 0) {
                                const names = [...new Set(
                                    event.sources
                                        .map((s) => (s && (s.document_name || s.name || s.title)) || '')
                                        .filter(Boolean)
                                )];
                                if (names.length > 0 && !botBubble.querySelector('.rag-sources-pill')) {
                                    const pill = document.createElement('div');
                                    pill.className = 'rag-sources-pill';
                                    pill.textContent = 'Sources: ' + names.join(', ');
                                    botBubble.appendChild(pill);
                                }
                            }
                        } else if (event.type === 'mode' && event.message && botText === '') {
                            botBubble.textContent = event.message;
                            botText = event.message;
                        } else if (event.type === 'error') {
                            botBubble.textContent = 'AI Error: ' + (event.error || 'Failed to generate response.');
                            botText = botBubble.textContent;
                        }
                    } catch (parseErr) {
                        // ignore malformed heartbeats
                    }
                }
            }

            if (botText === '') {
                botBubble.textContent = 'Received no reply from AI engine. Please verify Ollama is active.';
            }

        } catch (err) {
            botBubble.textContent = 'Chat error: ' + err.message;
        } finally {
            if (elements.btnChatMockupSend) elements.btnChatMockupSend.disabled = false;
            msgContainer.scrollTop = msgContainer.scrollHeight;
        }
    }

    /* =========================================================================
     * STEP 5: Handlers (Summary & Completion)
     * ========================================================================= */
    function renderStep5Summary() {
        clearAlert(5);
        if (elements.summaryBusinessName) elements.summaryBusinessName.textContent = state.businessName || '—';

        let displayType = state.businessType || 'ecommerce';
        if (state.businessType === 'other' && state.businessTypeCustom) {
            displayType = `Other (${state.businessTypeCustom})`;
        }
        if (elements.summaryBusinessType) elements.summaryBusinessType.textContent = displayType;

        if (elements.summaryAgentName) elements.summaryAgentName.textContent = state.agentName || 'Monk Support';
        if (elements.summaryAgentWorkType) elements.summaryAgentWorkType.textContent = state.agentWorkType || 'Customer Support';

        const indexedCount = state.knowledgeSources.filter(
            (s) => (s.status || '').toUpperCase() === 'INDEXED'
        ).length;
        if (elements.summaryKnowledgeCount) {
            if (indexedCount >= 1) {
                elements.summaryKnowledgeCount.innerHTML = `<span class="badge badge-success">${indexedCount} Source(s) Indexed</span>`;
            } else {
                elements.summaryKnowledgeCount.innerHTML = `<span class="badge badge-warning">${indexedCount} Source(s) Indexed</span>`;
            }
        }

        if (elements.summaryWebsiteStatus) {
            if (state.websiteConnected) {
                elements.summaryWebsiteStatus.innerHTML = '<span class="badge badge-success">Connected</span>';
            } else {
                elements.summaryWebsiteStatus.innerHTML = '<span class="badge badge-neutral">Not Connected (Skipped)</span>';
            }
        }

        if (elements.summarySkippedNotice) {
            if (state.websiteConnected) {
                elements.summarySkippedNotice.style.display = 'none';
            } else {
                elements.summarySkippedNotice.style.display = 'block';
            }
        }

        if (elements.summaryStatus) {
            elements.summaryStatus.innerHTML = state.isCompleted
                ? '<span class="badge badge-success">Completed &amp; Ready</span>'
                : '<span class="badge badge-warning">Finalizing Setup...</span>';
        }
    }

    async function autoCompleteOnboarding() {
        try {
            const res = await apiRequest('/api/onboarding/complete.php', { method: 'POST' });
            if (res.success) {
                state.isCompleted = true;
                if (typeof window.__clearSaasSession === 'function') {
                    window.__clearSaasSession();
                } else {
                    window.__saasSession = null;
                    window.__saasSessionPromise = null;
                }
                if (elements.summaryStatus) {
                    elements.summaryStatus.innerHTML = '<span class="badge badge-success">Completed &amp; Ready</span>';
                }
            } else {
                state.isCompleted = false;
                if (elements.summaryStatus) {
                    elements.summaryStatus.innerHTML = '<span class="badge badge-danger">Action Required</span>';
                }
                showAlert(5, res.error || 'Could not complete onboarding yet. Please verify all required steps.');
            }
        } catch (err) {
            console.error('Failed to auto-record onboarding completion:', err);
            state.isCompleted = false;
            if (elements.summaryStatus) {
                elements.summaryStatus.innerHTML = '<span class="badge badge-danger">Action Required</span>';
            }
            showAlert(5, err.message || 'Could not complete onboarding.');
        }
    }

    /* =========================================================================
     * UI Helpers
     * ========================================================================= */
    function setButtonLoading(btn, isLoading, text) {
        if (!btn) return;
        btn.disabled = isLoading;
        if (isLoading) {
            btn.innerHTML = `<span class="spinner"></span> ${escapeHtml(text)}`;
        } else {
            btn.innerHTML = escapeHtml(text);
        }
    }

    window.addEventListener('pageshow', (event) => {
        const navEntry = (typeof performance !== 'undefined' && performance.getEntriesByType)
            ? performance.getEntriesByType('navigation')[0]
            : null;
        if (event.persisted || (navEntry && navEntry.type === 'back_forward')) {
            fetch('/api/auth/session.php', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            }).then(async (res) => {
                if (!res.ok) {
                    window.location.replace('/login/');
                    return;
                }
                const data = await res.json().catch(() => null);
                if (!data || !data.authenticated || !data.user) {
                    window.location.replace('/login/');
                }
            }).catch(() => {
                window.location.replace('/login/');
            });
        }
    });

    // Initialize on DOMContentLoaded
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

