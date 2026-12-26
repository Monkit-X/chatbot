/**
 * Channels Module Frontend
 * Monk IT X AI Platform
 */

(() => {
    'use strict';

    if (window.__monkChannelsBooted) {
        return;
    }
    window.__monkChannelsBooted = true;

    const CHANNELS_OVERVIEW_TTL_MS = 60000;

    // Application state
    let activeTab = 'overview';
    let channelsData = null;
    let channelsDirty = false;
    let currentWidgetData = null;
    let widgetDirty = false;
    let agentsListCache = null;
    let configsListDirty = true;
    let isPreviewOpen = true;

    let overviewReqSeq = 0;
    let widgetReqSeq = 0;
    let modalReqSeq = 0;
    let overviewAbort = null;
    let widgetAbort = null;
    let modalAbort = null;
    let widgetInFlightPromise = null;
    let widgetInFlightBotId = null;

    window.addEventListener('pagehide', () => {
        if (overviewAbort) overviewAbort.abort();
        if (widgetAbort) widgetAbort.abort();
        if (modalAbort) modalAbort.abort();
    });

    async function getChannelsScopeKey() {
        try {
            if (typeof window.__getSaasSession === 'function') {
                const sess = await window.__getSaasSession();
                if (window.__saasCache && typeof window.__saasCache.getScopeKey === 'function') {
                    const cachedScope = window.__saasCache.getScopeKey();
                    if (cachedScope) return cachedScope;
                }
                if (sess && sess.user) {
                    const uid = Number(sess.user.id || 0);
                    const oid = Number((sess.organization && sess.organization.id) || 0);
                    const rid = Number((sess.role && sess.role.id) || 0);
                    return `${uid}:${oid}:${rid}`;
                }
            }
        } catch (_) {}
        return '';
    }

    function invalidateChannelsCaches(opts = {}) {
        channelsDirty = true;
        configsListDirty = true;
        if (opts.widget) widgetDirty = true;
        if (opts.agents) agentsListCache = null;
        if (window.__saasCache && window.__saasCache.KEYS) {
            window.__saasCache.invalidateKey(window.__saasCache.KEYS.CHANNELS);
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        initTabs();
        initWidgetFormEvents();
        initFormEvents();
        initModals();
        const hasOAuthReturn = hasOAuthRedirectQueryParams();
        if (hasOAuthReturn) {
            invalidateChannelsCaches({ agents: true });
        }
        loadChannelsOverview({ forceRefresh: hasOAuthReturn }).then(() => {
            handleMetaOAuthRedirectParams();
        });
    });

    /* ==========================================================================
       TAB SWITCHING
       ========================================================================== */

    function initTabs() {
        const tabOverviewBtn = document.getElementById('tabOverviewBtn');
        const tabWidgetBtn = document.getElementById('tabWidgetBtn');
        const tabFormsBtn = document.getElementById('tabFormsBtn');

        if (tabOverviewBtn) {
            tabOverviewBtn.addEventListener('click', () => switchToTab('overview'));
        }
        if (tabWidgetBtn) {
            tabWidgetBtn.addEventListener('click', () => switchToTab('widget'));
        }
        if (tabFormsBtn) {
            tabFormsBtn.addEventListener('click', () => switchToTab('forms'));
        }
    }

    function switchToTab(tab) {
        activeTab = tab;
        const tabOverviewBtn = document.getElementById('tabOverviewBtn');
        const tabWidgetBtn = document.getElementById('tabWidgetBtn');
        const tabFormsBtn = document.getElementById('tabFormsBtn');
        const overviewSection = document.getElementById('channelsOverviewSection');
        const widgetSection = document.getElementById('widgetConfigSection');
        const formsSection = document.getElementById('formsConfigSection');

        if (tab === 'overview') {
            tabOverviewBtn?.classList.add('active');
            tabWidgetBtn?.classList.remove('active');
            tabFormsBtn?.classList.remove('active');
            if (overviewSection) overviewSection.hidden = false;
            if (widgetSection) widgetSection.hidden = true;
            if (formsSection) formsSection.hidden = true;
            if (!channelsData || channelsDirty) {
                loadChannelsOverview({ forceRefresh: channelsDirty });
            }
        } else if (tab === 'widget') {
            tabWidgetBtn?.classList.add('active');
            tabOverviewBtn?.classList.remove('active');
            tabFormsBtn?.classList.remove('active');
            if (overviewSection) overviewSection.hidden = true;
            if (widgetSection) widgetSection.hidden = false;
            if (formsSection) formsSection.hidden = true;
            if (!currentWidgetData || widgetDirty) {
                loadWidgetConfig();
            }
        } else if (tab === 'forms') {
            tabFormsBtn?.classList.add('active');
            tabOverviewBtn?.classList.remove('active');
            tabWidgetBtn?.classList.remove('active');
            if (overviewSection) overviewSection.hidden = true;
            if (widgetSection) widgetSection.hidden = true;
            if (formsSection) formsSection.hidden = false;
            loadFormsConfig();
        }
    }

    /* ==========================================================================
       CHANNELS OVERVIEW
       ========================================================================== */

    async function loadChannelsOverview(options = {}) {
        const forceRefresh = Boolean(options.forceRefresh);
        const loading = document.getElementById('channelsLoading');
        const grid = document.getElementById('channelsGrid');
        const seq = ++overviewReqSeq;

        try {
            const scopeKey = await getChannelsScopeKey();
            if (!forceRefresh && scopeKey && window.__saasCache && window.__saasCache.KEYS) {
                const cached = window.__saasCache.read(window.__saasCache.KEYS.CHANNELS, CHANNELS_OVERVIEW_TTL_MS, scopeKey);
                if (cached && cached.success && Array.isArray(cached.channels)) {
                    channelsData = cached;
                    channelsDirty = false;
                    renderSummaryCards(cached.summary);
                    renderChannelsGrid(cached.channels);
                    if (loading) loading.hidden = true;
                    if (grid) grid.hidden = false;
                    return;
                }
            }

            if (overviewAbort) overviewAbort.abort();
            overviewAbort = new AbortController();

            if (!channelsData) {
                if (loading) loading.hidden = false;
                if (grid) grid.hidden = true;
            }

            const response = await fetch('/api/channels/', {
                signal: overviewAbort.signal,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            if (seq !== overviewReqSeq) return;
            const data = await response.json();
            if (seq !== overviewReqSeq) return;

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to load channels.');
            }

            channelsData = data;
            channelsDirty = false;
            if (scopeKey && window.__saasCache && window.__saasCache.KEYS) {
                window.__saasCache.write(window.__saasCache.KEYS.CHANNELS, data, scopeKey);
            }
            renderSummaryCards(data.summary);
            renderChannelsGrid(data.channels);
            if (loading) loading.hidden = true;
            if (grid) grid.hidden = false;

        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (seq !== overviewReqSeq) return;
            console.error('Channels load error:', err);
            showToast(err.message || 'Error loading channels', 'error');
            if (loading) loading.hidden = true;
            if (grid) {
                grid.hidden = false;
                if (!channelsData) {
                    grid.innerHTML = `
                        <div style="grid-column: 1 / -1; text-align: center; padding: 36px; background: #fff; border-radius: 12px; border: 1px solid #fecaca;">
                            <p style="color: #991b1b; font-size: 14px; margin: 0 0 12px;">Unable to load channels right now.</p>
                            <button type="button" class="secondary-button btn-sm" id="btnRetryChannelsOverview">Retry</button>
                        </div>
                    `;
                    document.getElementById('btnRetryChannelsOverview')?.addEventListener('click', () => loadChannelsOverview({ forceRefresh: true }));
                }
            }
        }
    }

    function renderSummaryCards(summary) {
        if (!summary) return;

        const activeEl = document.getElementById('summaryActiveChannels');
        const convsEl = document.getElementById('summaryTotalConvs');
        const leadsEl = document.getElementById('summaryTotalLeads');
        const lastEl = document.getElementById('summaryLastActivity');

        if (activeEl) activeEl.textContent = `${summary.active_channels || 0} Active`;
        if (convsEl) convsEl.textContent = Number(summary.total_conversations || 0).toLocaleString();
        if (leadsEl) leadsEl.textContent = Number(summary.total_leads || 0).toLocaleString();
        if (lastEl) lastEl.textContent = summary.last_activity_at ? formatDateTime(summary.last_activity_at) : 'No activity yet';
    }

    function renderChannelsGrid(channels) {
        const grid = document.getElementById('channelsGrid');
        if (!grid || !Array.isArray(channels)) return;

        grid.innerHTML = channels.map(channel => {
            const isWidget = channel.id === 'website_widget';
            const statusClass = channel.status === 'active'
                ? 'status-active'
                : (channel.status === 'error'
                    ? 'status-coming-soon'
                    : (channel.status === 'setup_required' ? 'status-setup' : 'status-coming-soon'));
            const statusLabel = channel.status === 'active'
                ? 'Active'
                : (channel.status === 'error'
                    ? (channel.reconnect_required ? 'Reconnect Required' : 'Connection Error')
                    : (channel.status === 'setup_required' ? 'Setup Required' : 'Coming Soon'));

            const iconHtml = getChannelIconSvg(channel.icon);

            let metaHtml = '';
            if (isWidget) {
                metaHtml = `
                    <div class="channel-card-meta">
                        <div class="channel-card-meta-item">
                            <span>Agents:</span> <strong>${channel.configured_agents_count || 0}</strong>
                        </div>
                        <div class="channel-card-meta-item">
                            <span>Conversations:</span> <strong>${channel.total_conversations || 0}</strong>
                        </div>
                        <div class="channel-card-meta-item">
                            <span>Leads:</span> <strong>${channel.total_leads || 0}</strong>
                        </div>
                    </div>
                `;
            } else if (channel.id === 'whatsapp' || channel.id === 'telegram' || channel.id === 'instagram' || channel.id === 'messenger' || channel.id === 'email_gmail' || channel.id === 'email_microsoft') {
                if (channel.status === 'active' || channel.status === 'error') {
                    const acctLine = channel.external_account_name
                        ? `<div class="channel-card-meta-item"><span>Account:</span> <strong>${escapeHtml(channel.external_account_name)}</strong></div>`
                        : '';
                    const stateColor = channel.status === 'error' ? '#dc2626' : '#059669';
                    const stateText = channel.status === 'error'
                        ? (channel.reconnect_required ? 'Token Expired / Reconnect' : 'Connection Issue')
                        : 'Connected & Active';
                    metaHtml = `
                        <div class="channel-card-meta">
                            ${acctLine}
                            <div class="channel-card-meta-item">
                                <span>Status:</span> <strong style="color:${stateColor};">${stateText}</strong>
                            </div>
                            <div class="channel-card-meta-item">
                                <span>Last Activity:</span> <strong>${channel.last_activity_at ? formatDateTime(channel.last_activity_at) : 'Active'}</strong>
                            </div>
                        </div>
                    `;
                } else {
                    const entLock = channel.entitled === false
                        ? `<div class="channel-card-meta-item" style="color:#b45309;"><span>Plan:</span> <em>Upgrade Required</em></div>`
                        : '';
                    const missingVars = Array.isArray(channel.missing_env_vars) && channel.missing_env_vars.length > 0
                        ? channel.missing_env_vars.join(', ')
                        : '';
                    const serverOAuthLine = (channel.id === 'email_gmail' || channel.id === 'email_microsoft')
                        ? (channel.oauth_configured === false
                            ? `<div class="channel-card-meta-item" style="color:#991b1b;"><span>Server OAuth:</span> <em>Missing (${escapeHtml(missingVars || 'env credentials')})</em></div>`
                            : (Array.isArray(channel.config_warnings) && channel.config_warnings.length > 0
                                ? `<div class="channel-card-meta-item" style="color:#b45309;"><span>Config Check:</span> <em>Callback Warning</em></div>`
                                : `<div class="channel-card-meta-item" style="color:#059669;"><span>Server OAuth:</span> <em>Ready</em></div>`))
                        : '';
                    metaHtml = `
                        <div class="channel-card-meta">
                            <div class="channel-card-meta-item" style="color:#f59e0b;">
                                <span>Status:</span> <em>Setup Required</em>
                            </div>
                            ${serverOAuthLine}
                            ${entLock}
                        </div>
                    `;
                }
            } else {
                metaHtml = `
                    <div class="channel-card-meta">
                        <div class="channel-card-meta-item" style="color:#6b7280;">
                            <span>Status:</span> <em>Planned Integration</em>
                        </div>
                    </div>
                `;
            }

            let actionHtml = '';
            if (isWidget) {
                actionHtml = `
                    <button type="button" class="primary-button configure-widget-btn">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-1.8 1.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.5V22h-2.6v-.1a1.7 1.7 0 0 0-1-1.5 1.7 1.7 0 0 0-1.9.3l-.1.1-1.8-1.8.1-.1A1.7 1.7 0 0 0 8 17a1.7 1.7 0 0 0-1.5-1H6v-2.6h.1a1.7 1.7 0 0 0 1.5-1 1.7 1.7 0 0 0-.3-1.9l-.1-.1L9 8.6l.1.1a1.7 1.7 0 0 0 1.9.3 1.7 1.7 0 0 0 1-1.5V7h2.6v.5a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.9-.3l.1-.1 1.8 1.8-.1.1a1.7 1.7 0 0 0-.3 1.9 1.7 1.7 0 0 0 1.5 1h.1V16h-.1a1.7 1.7 0 0 0-1.5 1z"></path></svg>
                        ${escapeHtml(channel.action_label || 'Configure')}
                    </button>
                `;
            } else if (channel.id === 'whatsapp' || channel.id === 'telegram' || channel.id === 'instagram' || channel.id === 'messenger' || channel.id === 'email_gmail' || channel.id === 'email_microsoft') {
                actionHtml = `
                    <button type="button" class="primary-button configure-channel-btn" data-channel="${channel.id}">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-1.8 1.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.5V22h-2.6v-.1a1.7 1.7 0 0 0-1-1.5 1.7 1.7 0 0 0-1.9.3l-.1.1-1.8-1.8.1-.1A1.7 1.7 0 0 0 8 17a1.7 1.7 0 0 0-1.5-1H6v-2.6h.1a1.7 1.7 0 0 0 1.5-1 1.7 1.7 0 0 0-.3-1.9l-.1-.1L9 8.6l.1.1a1.7 1.7 0 0 0 1.9.3 1.7 1.7 0 0 0 1-1.5V7h2.6v.5a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.9-.3l.1-.1 1.8 1.8-.1.1a1.7 1.7 0 0 0-.3 1.9 1.7 1.7 0 0 0 1.5 1h.1V16h-.1a1.7 1.7 0 0 0-1.5 1z"></path></svg>
                        ${escapeHtml(channel.action_label || 'Configure')}
                    </button>
                `;
            } else {
                actionHtml = `
                    <button type="button" class="secondary-button" disabled style="opacity:0.6; cursor:not-allowed;">
                        ${escapeHtml(channel.action_label || 'Coming Soon')}
                    </button>
                `;
            }

            return `
                <div class="channel-card ${channel.status === 'active' ? 'active' : ''}">
                    <div>
                        <div class="channel-card-header">
                            <div class="channel-icon-title">
                                <div class="channel-icon">${iconHtml}</div>
                                <div class="channel-info">
                                    <h3>${escapeHtml(channel.name)}</h3>
                                    <span class="channel-category">${escapeHtml(channel.category)}</span>
                                </div>
                            </div>
                            <span class="status-pill ${statusClass}">${statusLabel}</span>
                        </div>
                        <p class="channel-card-description">${escapeHtml(channel.description)}</p>
                        ${metaHtml}
                    </div>
                    <div class="channel-card-action">
                        ${actionHtml}
                    </div>
                </div>
            `;
        }).join('');

        // Attach configure button handlers
        grid.querySelectorAll('.configure-widget-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                switchToTab('widget');
            });
        });

        grid.querySelectorAll('.configure-channel-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const channelId = btn.dataset.channel;
                openChannelConfigModal(channelId);
            });
        });
    }

    /* ==========================================================================
       WEBSITE WIDGET CONFIGURATION
       ========================================================================== */

    async function loadWidgetConfig(botId = null, forceRefresh = false) {
        const targetBotId = botId ? Number(botId) : null;
        if (!forceRefresh && !widgetDirty && currentWidgetData && (!targetBotId || Number(currentWidgetData.selected_bot?.id) === targetBotId)) {
            return currentWidgetData;
        }
        if (!forceRefresh && !widgetDirty && widgetInFlightPromise && widgetInFlightBotId === targetBotId) {
            return widgetInFlightPromise;
        }

        const loading = document.getElementById('widgetLoading');
        const workbench = document.getElementById('widgetWorkbench');
        const seq = ++widgetReqSeq;
        if (widgetAbort) widgetAbort.abort();
        widgetAbort = new AbortController();

        if (!currentWidgetData && loading) loading.hidden = false;
        if (workbench) workbench.style.opacity = '0.5';

        widgetInFlightBotId = targetBotId;
        widgetInFlightPromise = (async () => {
            try {
                const url = targetBotId ? `/api/channels/widget/?bot_id=${encodeURIComponent(targetBotId)}` : '/api/channels/widget/';
                const response = await fetch(url, { signal: widgetAbort.signal, credentials: 'same-origin' });
                if (seq !== widgetReqSeq) return null;
                const data = await response.json();
                if (seq !== widgetReqSeq) return null;

                if (!response.ok || !data.success) {
                    throw new Error(data.error || 'Failed to load widget configuration.');
                }

                currentWidgetData = data;
                widgetDirty = false;
                if (Array.isArray(data.available_bots)) {
                    agentsListCache = data.available_bots;
                }
                populateAgentDropdown(data.available_bots, data.selected_bot?.id);
                populateWidgetForm(data);
                updateLivePreview();
                return data;
            } catch (err) {
                if (err && err.name === 'AbortError') return null;
                if (seq !== widgetReqSeq) return null;
                console.error('Widget load error:', err);
                showToast(err.message || 'Error loading widget settings', 'error');
                return null;
            } finally {
                if (seq === widgetReqSeq) {
                    widgetInFlightPromise = null;
                    widgetInFlightBotId = null;
                    if (loading) loading.hidden = true;
                    if (workbench) workbench.style.opacity = '1';
                }
            }
        })();
        return widgetInFlightPromise;
    }

    function populateAgentDropdown(bots, selectedBotId) {
        const select = document.getElementById('widgetAgentSelect');
        if (!select || !Array.isArray(bots)) return;

        select.innerHTML = '';

        bots.forEach(bot => {
            const opt = document.createElement('option');
            opt.value = String(bot.id);
            opt.textContent = `${bot.name} (${bot.status === 'active' ? 'Active' : 'Inactive'})`;
            if (Number(bot.id) === Number(selectedBotId)) {
                opt.selected = true;
            }
            select.appendChild(opt);
        });

        // Ensure change event handler is bound
        select.onchange = () => {
            const chosenId = Number(select.value);
            if (chosenId > 0) {
                loadWidgetConfig(chosenId);
            }
        };
    }

    function populateWidgetForm(data) {
        const settings = data.widget_settings || {};
        const isBotActive = data.selected_bot?.status === 'active';
        const isWidgetActive = settings.enabled !== false && isBotActive;

        // Status Badge
        const statusBadge = document.getElementById('widgetLiveStatusBadge');
        if (statusBadge) {
            if (isWidgetActive) {
                statusBadge.className = 'status-pill status-active';
                statusBadge.textContent = 'Active';
            } else {
                statusBadge.className = 'status-pill status-coming-soon';
                statusBadge.textContent = 'Disabled / Inactive';
            }
        }

        // Embed Code Display
        const embedDisplay = document.getElementById('embedCodeDisplay');
        if (embedDisplay && data.embed_code) {
            embedDisplay.textContent = data.embed_code;
        }

        // Public Key
        const keyDisplay = document.getElementById('widgetPublicKeyDisplay');
        if (keyDisplay && data.api_key) {
            keyDisplay.textContent = data.api_key.public_key;
        }

        const testLink = document.getElementById('testWidgetLink');
        if (testLink && data.api_key && data.api_key.public_key) {
            testLink.href = `/widget-sandbox.html?key=${encodeURIComponent(data.api_key.public_key)}`;
        }

        // Form Fields
        if (window.WidgetCustomizer && typeof window.WidgetCustomizer.populate === 'function') {
            window.WidgetCustomizer.populate(settings, data.selected_bot?.id);
        }
        const enabledToggle = document.getElementById('widgetEnabledToggle');
        const agentNameInput = document.getElementById('widgetAgentName');
        const colorPicker = document.getElementById('widgetPrimaryColorPicker');
        const colorHex = document.getElementById('widgetPrimaryColorHex');
        const posRight = document.getElementById('widgetPositionRight');
        const posLeft = document.getElementById('widgetPositionLeft');
        const launcherTextInput = document.getElementById('widgetLauncherText');
        const greetingInput = document.getElementById('widgetGreetingMessage');

        if (enabledToggle) enabledToggle.checked = settings.enabled !== false;
        if (agentNameInput) agentNameInput.value = settings.agent_name || data.selected_bot?.name || 'AI Assistant';

        const color = settings.primary_color || '#111827';
        if (colorPicker) colorPicker.value = color;
        if (colorHex) colorHex.value = color;

        if (settings.position === 'left') {
            if (posLeft) posLeft.checked = true;
        } else {
            if (posRight) posRight.checked = true;
        }

        if (launcherTextInput) launcherTextInput.value = settings.launcher_text || '';
        if (greetingInput) greetingInput.value = settings.greeting_message || data.selected_bot?.welcome_message || 'Hello! How can I help you today?';

        // Dimensions
        const width = Number(settings.widget_width) || 360;
        const height = Number(settings.widget_height) || 520;
        const widthSlider = document.getElementById('widgetWidthSlider');
        const widthNumber = document.getElementById('widgetWidthNumber');
        const widthDisplay = document.getElementById('widgetWidthDisplay');
        const heightSlider = document.getElementById('widgetHeightSlider');
        const heightNumber = document.getElementById('widgetHeightNumber');
        const heightDisplay = document.getElementById('widgetHeightDisplay');

        if (widthSlider) widthSlider.value = String(width);
        if (widthNumber) widthNumber.value = String(width);
        if (widthDisplay) widthDisplay.textContent = `${width} px`;

        if (heightSlider) heightSlider.value = String(height);
        if (heightNumber) heightNumber.value = String(height);
        if (heightDisplay) heightDisplay.textContent = `${height} px`;

        renderDomainsList(data.allowed_domains, data.selected_bot?.id);
    }

    function renderDomainsList(domains, botId) {
        const container = document.getElementById('domainsListContainer');
        if (!container) return;

        if (!Array.isArray(domains) || domains.length === 0) {
            container.innerHTML = '<div class="domains-empty-text" style="color:#6b7280; font-size:13px;">No custom domains added yet. (localhost & 127.0.0.1 are automatically permitted).</div>';
            return;
        }

        container.innerHTML = domains.map(d => `
            <div class="domain-item" data-id="${d.id}">
                <div>
                    <span class="domain-item-host">${escapeHtml(d.domain)}</span>
                    <span class="domain-item-badge">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                        Authorized
                    </span>
                </div>
                <button type="button" class="domain-remove-btn" title="Remove domain" onclick="window.__removeChannelDomain(${d.id}, ${botId})">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                </button>
            </div>
        `).join('');
    }

    window.__removeChannelDomain = async function(domainId, botId) {
        const ok = await window.confirmDashboardAction({
            title: 'Remove Authorized Domain',
            message: 'Are you sure you want to remove this authorized domain?',
            confirmText: 'Remove Domain',
            danger: true,
        });
        if (!ok) return;
        try {
            const res = await fetch('/api/channels/widget/domains.php', {
                method: 'DELETE',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ bot_id: botId, domain_id: domainId })
            });
            const resData = await res.json();
            if (!res.ok || !resData.success) {
                throw new Error(resData.error || 'Failed to remove domain');
            }
            showToast(resData.message || 'Domain removed successfully!', 'success');
            loadWidgetConfig(botId, true);
        } catch (err) {
            showToast(err.message || 'Error removing domain', 'error');
        }
    };

    /* ==========================================================================
       LIVE PREVIEW ENGINE & FORM REACTIVITY
       ========================================================================== */

    function initWidgetFormEvents() {
        const form = document.getElementById('widgetSettingsForm');
        const copyBtn = document.getElementById('copyEmbedBtn');
        const agentNameInput = document.getElementById('widgetAgentName');
        const colorPicker = document.getElementById('widgetPrimaryColorPicker');
        const colorHex = document.getElementById('widgetPrimaryColorHex');
        const posRight = document.getElementById('widgetPositionRight');
        const posLeft = document.getElementById('widgetPositionLeft');
        const launcherTextInput = document.getElementById('widgetLauncherText');
        const greetingInput = document.getElementById('widgetGreetingMessage');
        const enabledToggle = document.getElementById('widgetEnabledToggle');

        // Color sync
        if (colorPicker && colorHex) {
            colorPicker.addEventListener('input', () => {
                colorHex.value = colorPicker.value;
                updateLivePreview();
            });

            colorHex.addEventListener('input', () => {
                let val = colorHex.value.trim();
                if (!val.startsWith('#')) val = '#' + val;
                if (/^#[0-9a-fA-F]{6}$/.test(val) || /^#[0-9a-fA-F]{3}$/.test(val)) {
                    colorPicker.value = val;
                }
                updateLivePreview();
            });
        }

        // Color preset swatches
        document.querySelectorAll('.preset-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const color = btn.dataset.color;
                if (color) {
                    if (colorPicker) colorPicker.value = color;
                    if (colorHex) colorHex.value = color;
                    updateLivePreview();
                }
            });
        });

        // Live inputs
        [agentNameInput, launcherTextInput, greetingInput, enabledToggle].forEach(inputEl => {
            if (inputEl) {
                inputEl.addEventListener('input', updateLivePreview);
                inputEl.addEventListener('change', updateLivePreview);
            }
        });

        if (posRight && posLeft) {
            posRight.addEventListener('change', updateLivePreview);
            posLeft.addEventListener('change', updateLivePreview);
        }

        // Dimensions Controls
        const widthSlider = document.getElementById('widgetWidthSlider');
        const widthNumber = document.getElementById('widgetWidthNumber');
        const widthDisplay = document.getElementById('widgetWidthDisplay');
        const heightSlider = document.getElementById('widgetHeightSlider');
        const heightNumber = document.getElementById('widgetHeightNumber');
        const heightDisplay = document.getElementById('widgetHeightDisplay');
        const resetDimensionsBtn = document.getElementById('btnResetDimensions');

        if (widthSlider && widthNumber) {
            widthSlider.addEventListener('input', () => {
                widthNumber.value = widthSlider.value;
                if (widthDisplay) widthDisplay.textContent = `${widthSlider.value} px`;
                updateLivePreview();
            });

            widthNumber.addEventListener('input', () => {
                let val = Number(widthNumber.value);
                if (val >= 280 && val <= 600) {
                    widthSlider.value = String(val);
                }
                if (widthDisplay) widthDisplay.textContent = `${widthNumber.value || 360} px`;
                updateLivePreview();
            });

            widthNumber.addEventListener('change', () => {
                let val = Number(widthNumber.value) || 360;
                val = Math.max(280, Math.min(600, val));
                widthNumber.value = String(val);
                widthSlider.value = String(val);
                if (widthDisplay) widthDisplay.textContent = `${val} px`;
                updateLivePreview();
            });
        }

        if (heightSlider && heightNumber) {
            heightSlider.addEventListener('input', () => {
                heightNumber.value = heightSlider.value;
                if (heightDisplay) heightDisplay.textContent = `${heightSlider.value} px`;
                updateLivePreview();
            });

            heightNumber.addEventListener('input', () => {
                let val = Number(heightNumber.value);
                if (val >= 400 && val <= 800) {
                    heightSlider.value = String(val);
                }
                if (heightDisplay) heightDisplay.textContent = `${heightNumber.value || 520} px`;
                updateLivePreview();
            });

            heightNumber.addEventListener('change', () => {
                let val = Number(heightNumber.value) || 520;
                val = Math.max(400, Math.min(800, val));
                heightNumber.value = String(val);
                heightSlider.value = String(val);
                if (heightDisplay) heightDisplay.textContent = `${val} px`;
                updateLivePreview();
            });
        }

        if (resetDimensionsBtn) {
            resetDimensionsBtn.addEventListener('click', () => {
                if (widthSlider) widthSlider.value = '360';
                if (widthNumber) widthNumber.value = '360';
                if (widthDisplay) widthDisplay.textContent = '360 px';

                if (heightSlider) heightSlider.value = '520';
                if (heightNumber) heightNumber.value = '520';
                if (heightDisplay) heightDisplay.textContent = '520 px';

                updateLivePreview();
                showToast('Dimensions reset to default (360 × 520 px)', 'info');
            });
        }

        // Form Submit
        if (form) {
            form.addEventListener('submit', handleWidgetSettingsSubmit);
        }

        // Add Authorized Domain Form Submit
        const addDomainForm = document.getElementById('addDomainForm');
        if (addDomainForm) {
            addDomainForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const domainInput = document.getElementById('newDomainInput');
                const domainVal = domainInput?.value.trim();
                const botId = currentWidgetData?.selected_bot?.id;

                if (!domainVal || !botId) return;

                const addBtn = document.getElementById('addDomainBtn');
                if (addBtn) addBtn.disabled = true;

                try {
                    const res = await fetch('/api/channels/widget/domains.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ bot_id: botId, domain: domainVal })
                    });
                    const resData = await res.json();
                    if (!res.ok || !resData.success) {
                        throw new Error(resData.error || 'Failed to authorize domain');
                    }
                    showToast(resData.message || 'Domain authorized successfully!', 'success');
                    if (domainInput) domainInput.value = '';
                    loadWidgetConfig(botId, true);
                } catch (err) {
                    showToast(err.message || 'Error authorizing domain', 'error');
                } finally {
                    if (addBtn) addBtn.disabled = false;
                }
            });
        }

        // Copy Embed Code
        if (copyBtn) {
            copyBtn.addEventListener('click', () => {
                const embedCode = document.getElementById('embedCodeDisplay')?.textContent;
                if (embedCode) {
                    navigator.clipboard.writeText(embedCode).then(() => {
                        const originalHtml = copyBtn.innerHTML;
                        copyBtn.innerHTML = `
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"></polyline></svg>
                            Copied!
                        `;
                        showToast('Embed snippet copied to clipboard', 'success');
                        setTimeout(() => {
                            copyBtn.innerHTML = originalHtml;
                        }, 2500);
                    }).catch(err => {
                        console.error('Copy failed:', err);
                        showToast('Failed to copy. Please select and copy manually.', 'error');
                    });
                }
            });
        }

        // Interactive preview launcher click
        const previewLauncher = document.getElementById('mockupLauncherBtn');
        const previewClose = document.getElementById('mockupCloseBtn');
        if (previewLauncher) {
            previewLauncher.addEventListener('click', () => {
                isPreviewOpen = !isPreviewOpen;
                updateLivePreview();
            });
        }
        if (previewClose) {
            previewClose.addEventListener('click', () => {
                isPreviewOpen = false;
                updateLivePreview();
            });
        }
    }

    function updateLivePreview() {
        const color = document.getElementById('widgetPrimaryColorHex')?.value || '#111827';
        const agentName = document.getElementById('widgetAgentName')?.value || 'AI Assistant';
        const launcherText = document.getElementById('widgetLauncherText')?.value?.trim() || '';
        const greeting = document.getElementById('widgetGreetingMessage')?.value || 'Hello! How can I help you today?';
        const position = document.getElementById('widgetPositionLeft')?.checked ? 'left' : 'right';
        const isEnabled = document.getElementById('widgetEnabledToggle')?.checked !== false;

        const previewWindow = document.getElementById('mockupChatWindow');
        const previewLauncher = document.getElementById('mockupLauncherBtn');
        const previewHeader = document.getElementById('mockupHeader');
        const previewTitle = document.getElementById('mockupTitle');
        const previewGreeting = document.getElementById('mockupGreetingMsg');
        const previewUserMsg = document.getElementById('mockupUserMsg');
        const previewSendBtn = document.getElementById('mockupSendBtn');
        const previewLauncherText = document.getElementById('mockupLauncherText');

        if (!previewWindow || !previewLauncher) return;

        // Visibility
        if (!isEnabled) {
            previewLauncher.style.display = 'none';
            previewWindow.style.display = 'none';
            return;
        }

        previewLauncher.style.display = 'inline-flex';
        previewWindow.style.display = isPreviewOpen ? 'flex' : 'none';

        // Position
        if (position === 'left') {
            previewLauncher.style.right = 'auto';
            previewLauncher.style.left = '14px';
            previewWindow.style.right = 'auto';
            previewWindow.style.left = '14px';
        } else {
            previewLauncher.style.left = 'auto';
            previewLauncher.style.right = '14px';
            previewWindow.style.left = 'auto';
            previewWindow.style.right = '14px';
        }

        // Color
        previewLauncher.style.backgroundColor = color;
        if (previewHeader) previewHeader.style.backgroundColor = color;
        if (previewUserMsg) previewUserMsg.style.backgroundColor = color;
        if (previewSendBtn) previewSendBtn.style.backgroundColor = color;

        // Text & Content
        if (previewTitle) previewTitle.textContent = agentName;
        if (previewGreeting) previewGreeting.textContent = greeting;

        if (launcherText) {
            previewLauncher.style.borderRadius = '24px';
            previewLauncher.style.width = 'auto';
            if (previewLauncherText) {
                previewLauncherText.textContent = launcherText;
                previewLauncherText.style.display = 'inline';
            }
        } else {
            previewLauncher.style.borderRadius = '50%';
            previewLauncher.style.width = '44px';
            if (previewLauncherText) {
                previewLauncherText.textContent = '';
                previewLauncherText.style.display = 'none';
            }
        }

        // Dimensions
        const widthVal = Number(document.getElementById('widgetWidthNumber')?.value || document.getElementById('widgetWidthSlider')?.value) || 360;
        const heightVal = Number(document.getElementById('widgetHeightNumber')?.value || document.getElementById('widgetHeightSlider')?.value) || 520;
        const safeWidth = Math.max(280, Math.min(600, widthVal));
        const safeHeight = Math.max(400, Math.min(800, heightVal));

        const sizeBadge = document.getElementById('previewSizeBadge');
        if (sizeBadge) {
            sizeBadge.textContent = `${safeWidth} × ${safeHeight} px`;
        }

        const viewport = document.getElementById('previewViewport');
        if (viewport && previewWindow) {
            const availWidth = (viewport.clientWidth || 380) - 28;
            const availHeight = (viewport.clientHeight || 540) - 78;

            previewWindow.style.width = safeWidth + 'px';
            previewWindow.style.height = safeHeight + 'px';

            const scale = Math.min(1, availWidth / safeWidth, availHeight / safeHeight);
            if (scale < 1) {
                previewWindow.style.transformOrigin = position === 'left' ? 'bottom left' : 'bottom right';
                previewWindow.style.transform = `scale(${scale.toFixed(3)})`;
            } else {
                previewWindow.style.transform = 'none';
            }
        }

        if (window.WidgetCustomizer && typeof window.WidgetCustomizer.renderInstantPreview === 'function') {
            window.WidgetCustomizer.renderInstantPreview();
        }
    }

    async function handleWidgetSettingsSubmit(e) {
        e.preventDefault();
        const submitBtn = document.getElementById('saveWidgetBtn');
        const saveCustomCssBtn = document.getElementById('btnSaveCustomCss');
        const botSelect = document.getElementById('widgetAgentSelect');
        const botId = botSelect ? Number(botSelect.value) : 0;

        if (!botId) {
            showToast('Please select a valid AI Agent.', 'error');
            return;
        }

        const enabled = document.getElementById('widgetEnabledToggle')?.checked !== false;
        const agentName = document.getElementById('widgetAgentName')?.value.trim();
        const primaryColor = document.getElementById('widgetPrimaryColorHex')?.value.trim() || '#111827';
        const position = document.getElementById('widgetPositionLeft')?.checked ? 'left' : 'right';
        const launcherText = document.getElementById('widgetLauncherText')?.value.trim() || '';
        const greetingMessage = document.getElementById('widgetGreetingMessage')?.value.trim() || '';
        const widgetWidth = Number(document.getElementById('widgetWidthNumber')?.value || document.getElementById('widgetWidthSlider')?.value) || 360;
        const widgetHeight = Number(document.getElementById('widgetHeightNumber')?.value || document.getElementById('widgetHeightSlider')?.value) || 520;
        const safeWidth = Math.max(280, Math.min(600, widgetWidth));
        const safeHeight = Math.max(400, Math.min(800, widgetHeight));

        const extraPayload = (window.WidgetCustomizer && typeof window.WidgetCustomizer.getPayload === 'function')
            ? window.WidgetCustomizer.getPayload()
            : {};

        const payload = {
            ...extraPayload,
            bot_id: botId,
            enabled,
            agent_name: agentName,
            primary_color: primaryColor,
            position: extraPayload.position || position,
            launcher_text: launcherText,
            greeting_message: greetingMessage,
            widget_width: safeWidth,
            widget_height: safeHeight
        };

        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<span class="spinner" style="width:14px; height:14px; border-width:2px; display:inline-block; vertical-align:middle; margin-right:6px;"></span> Saving...';
        }
        if (saveCustomCssBtn) {
            saveCustomCssBtn.disabled = true;
            saveCustomCssBtn.textContent = 'Saving...';
        }

        try {
            const response = await fetch('/api/channels/widget/update/', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                if (data.css_errors && window.WidgetCustomizer?.setCustomCssFeedback) {
                    window.WidgetCustomizer.setCustomCssFeedback(data.error || 'Invalid Custom CSS.', 'error');
                }
                throw new Error(data.error || 'Failed to update widget settings.');
            }

            showToast('Widget settings saved successfully!', 'success');
            widgetDirty = false;
            invalidateChannelsCaches();

            if (currentWidgetData && data.widget_settings) {
                currentWidgetData.widget_settings = data.widget_settings;
                if (window.WidgetCustomizer?.populate) {
                    window.WidgetCustomizer.populate(data.widget_settings, botId);
                }
            }
            if (Array.isArray(data.css_warnings) && data.css_warnings.length > 0 && window.WidgetCustomizer?.setCustomCssFeedback) {
                window.WidgetCustomizer.setCustomCssFeedback(`Saved (${data.css_warnings[0]})`, 'warning');
            } else if (data.widget_settings?.custom_css_enabled && window.WidgetCustomizer?.setCustomCssFeedback) {
                window.WidgetCustomizer.setCustomCssFeedback('Custom CSS saved & published to embedded widget.', 'success');
            }
            updateLivePreview();

            // Update live status badge
            const statusBadge = document.getElementById('widgetLiveStatusBadge');
            if (statusBadge) {
                if (enabled) {
                    statusBadge.className = 'status-pill status-active';
                    statusBadge.textContent = 'Active';
                } else {
                    statusBadge.className = 'status-pill status-coming-soon';
                    statusBadge.textContent = 'Disabled';
                }
            }

        } catch (err) {
            console.error('Save widget error:', err);
            showToast(err.message || 'Failed to save settings', 'error');
        } finally {
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Save & Publish';
            }
            if (saveCustomCssBtn) {
                saveCustomCssBtn.disabled = false;
                saveCustomCssBtn.textContent = 'Save Custom CSS';
            }
        }
    }

    /* ==========================================================================
       MODALS & REGENERATE KEY
       ========================================================================== */

    let channelConfigsCache = {};
    let isSavingChannelConfig = false;

    function initModals() {
        const modal = document.getElementById('regenerateKeyModal');
        const openBtn = document.getElementById('openRegenerateKeyModalBtn');
        const cancelBtn = document.getElementById('cancelRegenerateKeyBtn');
        const confirmBtn = document.getElementById('confirmRegenerateKeyBtn');

        if (openBtn) {
            openBtn.addEventListener('click', () => {
                if (modal) modal.hidden = false;
            });
        }

        if (cancelBtn) {
            cancelBtn.addEventListener('click', () => {
                if (modal) modal.hidden = true;
            });
        }

        if (modal) {
            const backdrop = modal.querySelector('.channel-modal-backdrop');
            if (backdrop) {
                backdrop.addEventListener('click', () => {
                    modal.hidden = true;
                });
            }
        }

        if (confirmBtn) {
            confirmBtn.addEventListener('click', handleRegenerateKey);
        }

        initChannelConfigModal();

        // Global Escape key
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' || e.key === 'Esc') {
                if (modal) modal.hidden = true;
                const configModal = document.getElementById('channelConfigModal');
                if (configModal) configModal.hidden = true;
            }
        });
    }

    function initChannelConfigModal() {
        const configModal = document.getElementById('channelConfigModal');
        const closeBtn = document.getElementById('closeChannelModalBtn');
        const cancelBtn = document.getElementById('cancelChannelConfigBtn');
        const saveBtn = document.getElementById('saveChannelConfigBtn');
        const disconnectBtn = document.getElementById('disconnectChannelBtn');
        const copyWaBtn = document.getElementById('copyWaWebhookBtn');
        const copyTgBtn = document.getElementById('copyTgWebhookBtn');
        const copyIgBtn = document.getElementById('copyIgWebhookBtn');
        const igOAuthBtn = document.getElementById('igOAuthConnectBtn');
        const igHealthBtn = document.getElementById('igCheckHealthBtn');
        const copyFbBtn = document.getElementById('copyFbWebhookBtn');
        const fbOAuthBtn = document.getElementById('fbOAuthConnectBtn');
        const fbHealthBtn = document.getElementById('fbCheckHealthBtn');
        const copyGmBtn = document.getElementById('copyGmWebhookBtn');
        const gmOAuthBtn = document.getElementById('gmOAuthConnectBtn');
        const gmRenewBtn = document.getElementById('gmRenewWatchBtn');
        const gmSyncBtn = document.getElementById('gmSyncNowBtn');
        const copyMsBtn = document.getElementById('copyMsWebhookBtn');
        const msOAuthBtn = document.getElementById('msOAuthConnectBtn');
        const msRenewBtn = document.getElementById('msRenewSubBtn');
        const msSyncBtn = document.getElementById('msSyncNowBtn');

        if (closeBtn) closeBtn.addEventListener('click', () => { if (configModal) configModal.hidden = true; });
        if (cancelBtn) cancelBtn.addEventListener('click', () => { if (configModal) configModal.hidden = true; });
        if (configModal) {
            const backdrop = configModal.querySelector('.channel-modal-backdrop');
            if (backdrop) backdrop.addEventListener('click', () => { configModal.hidden = true; });
        }

        if (copyWaBtn) {
            copyWaBtn.addEventListener('click', () => {
                const urlInput = document.getElementById('waWebhookUrl');
                if (urlInput) {
                    navigator.clipboard.writeText(urlInput.value).then(() => {
                        showToast('WhatsApp Webhook URL copied to clipboard!', 'info');
                    });
                }
            });
        }

        if (copyTgBtn) {
            copyTgBtn.addEventListener('click', () => {
                const urlInput = document.getElementById('tgWebhookUrl');
                if (urlInput) {
                    navigator.clipboard.writeText(urlInput.value).then(() => {
                        showToast('Telegram Webhook URL copied to clipboard!', 'info');
                    });
                }
            });
        }

        if (copyIgBtn) {
            copyIgBtn.addEventListener('click', () => {
                const urlInput = document.getElementById('igWebhookUrl');
                if (urlInput) {
                    navigator.clipboard.writeText(urlInput.value).then(() => {
                        showToast('Instagram Webhook URL copied to clipboard!', 'info');
                    });
                }
            });
        }

        if (igOAuthBtn) igOAuthBtn.addEventListener('click', handleStartInstagramOAuth);
        if (igHealthBtn) igHealthBtn.addEventListener('click', handleCheckInstagramHealth);
        if (copyFbBtn) {
            copyFbBtn.addEventListener('click', () => {
                const urlInput = document.getElementById('fbWebhookUrl');
                if (urlInput) {
                    navigator.clipboard.writeText(urlInput.value).then(() => {
                        showToast('Messenger Webhook URL copied to clipboard!', 'info');
                    });
                }
            });
        }
        if (fbOAuthBtn) fbOAuthBtn.addEventListener('click', handleStartMessengerOAuth);
        if (fbHealthBtn) fbHealthBtn.addEventListener('click', handleCheckMessengerHealth);
        if (copyGmBtn) {
            copyGmBtn.addEventListener('click', () => {
                const urlInput = document.getElementById('gmWebhookUrl');
                if (urlInput) {
                    navigator.clipboard.writeText(urlInput.value).then(() => {
                        showToast('Gmail Pub/Sub Webhook URL copied to clipboard!', 'info');
                    });
                }
            });
        }
        if (gmOAuthBtn) gmOAuthBtn.addEventListener('click', handleStartGmailOAuth);
        if (gmRenewBtn) gmRenewBtn.addEventListener('click', handleRenewGmailWatch);
        if (gmSyncBtn) gmSyncBtn.addEventListener('click', handleSyncGmailNow);
        if (copyMsBtn) {
            copyMsBtn.addEventListener('click', () => {
                const urlInput = document.getElementById('msWebhookUrl');
                if (urlInput) {
                    navigator.clipboard.writeText(urlInput.value).then(() => {
                        showToast('Microsoft Graph Webhook URL copied to clipboard!', 'info');
                    });
                }
            });
        }
        if (msOAuthBtn) msOAuthBtn.addEventListener('click', handleStartMicrosoftOAuth);
        if (msRenewBtn) msRenewBtn.addEventListener('click', handleRenewMicrosoftSubscription);
        if (msSyncBtn) msSyncBtn.addEventListener('click', handleSyncMicrosoftNow);

        if (saveBtn) saveBtn.addEventListener('click', handleSaveChannelConfig);
        if (disconnectBtn) disconnectBtn.addEventListener('click', handleDisconnectChannel);
    }

    function hasOAuthRedirectQueryParams() {
        const params = new URLSearchParams(window.location.search);
        return params.has('ig_connected') || params.has('ig_error') || params.get('ig_select') === '1'
            || params.has('fb_connected') || params.has('fb_error') || params.get('fb_select') === '1'
            || params.has('gm_connected') || params.has('gm_error')
            || params.has('ms_connected') || params.has('ms_error');
    }

    function handleMetaOAuthRedirectParams() {
        const params = new URLSearchParams(window.location.search);
        if (params.has('ig_connected')) {
            const acct = params.get('ig_account') || 'Instagram Business Account';
            showToast(`Connected ${acct} successfully!`, 'success');
            window.history.replaceState({}, '', window.location.pathname);
        } else if (params.has('ig_error')) {
            const msg = params.get('ig_msg') || params.get('ig_error') || 'Instagram connection failed.';
            showToast(msg, 'error');
            window.history.replaceState({}, '', window.location.pathname);
        } else if (params.get('ig_select') === '1') {
            openChannelConfigModal('instagram', { pendingSelect: true });
            window.history.replaceState({}, '', window.location.pathname);
        } else if (params.has('fb_connected')) {
            const page = params.get('fb_page') || 'Facebook Page';
            showToast(`Connected ${page} for Messenger!`, 'success');
            window.history.replaceState({}, '', window.location.pathname);
        } else if (params.has('fb_error')) {
            const msg = params.get('fb_msg') || params.get('fb_error') || 'Facebook Messenger connection failed.';
            showToast(msg, 'error');
            window.history.replaceState({}, '', window.location.pathname);
        } else if (params.get('fb_select') === '1') {
            openChannelConfigModal('messenger', { pendingSelect: true });
            window.history.replaceState({}, '', window.location.pathname);
        } else if (params.has('gm_connected')) {
            const acct = params.get('gm_email') || 'Gmail Mailbox';
            showToast(`Connected ${acct} successfully!`, 'success');
            window.history.replaceState({}, '', window.location.pathname);
        } else if (params.has('gm_error')) {
            const msg = params.get('gm_msg') || params.get('gm_error') || 'Gmail connection failed.';
            showToast(msg, 'error');
            window.history.replaceState({}, '', window.location.pathname);
        } else if (params.has('ms_connected')) {
            const acct = params.get('ms_email') || 'Microsoft 365 Mailbox';
            showToast(`Connected ${acct} successfully!`, 'success');
            window.history.replaceState({}, '', window.location.pathname);
        } else if (params.has('ms_error')) {
            const msg = params.get('ms_msg') || params.get('ms_error') || 'Microsoft 365 connection failed.';
            showToast(msg, 'error');
            window.history.replaceState({}, '', window.location.pathname);
        }
    }

    async function handleStartMicrosoftOAuth() {
        const botId = parseInt(document.getElementById('channelBotSelect')?.value || '0', 10);
        const btn = document.getElementById('msOAuthConnectBtn');
        if (btn?.disabled) return;
        if (!botId) {
            showToast('Please select an AI agent first.', 'error');
            return;
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Connecting to Microsoft...';
        }
        try {
            const res = await fetch(`/api/channels/email/microsoft/oauth_start.php?bot_id=${encodeURIComponent(botId)}`);
            const data = await res.json();
            if (!res.ok || !data.success || !data.auth_url) {
                throw new Error(data.error || 'Unable to initiate Microsoft 365 OAuth.');
            }
            window.location.href = data.auth_url;
        } catch (err) {
            console.error('Microsoft OAuth start error:', err);
            showToast(err.message || 'Microsoft 365 OAuth connection failed.', 'error');
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Connect Microsoft 365';
            }
        }
    }

    async function handleRenewMicrosoftSubscription() {
        const btn = document.getElementById('msRenewSubBtn');
        if (btn?.disabled) return;
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Renewing...';
        }
        try {
            const res = await fetch('/api/channels/email/microsoft/status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'renew_subscription' })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Subscription renewal failed.');
            }
            showToast('Microsoft Graph subscription renewed!', 'success');
            await openChannelConfigModal('email_microsoft');
            loadChannelsOverview();
        } catch (err) {
            showToast(err.message || 'Subscription renewal failed.', 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Renew Subscription';
            }
        }
    }

    async function handleSyncMicrosoftNow() {
        const btn = document.getElementById('msSyncNowBtn');
        if (btn?.disabled) return;
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Syncing...';
        }
        try {
            const res = await fetch('/api/channels/email/microsoft/status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'sync_now' })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Failed to queue Microsoft 365 sync.');
            }
            showToast('Microsoft 365 delta sync queued.', 'success');
        } catch (err) {
            showToast(err.message || 'Sync request failed.', 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Sync Now';
            }
        }
    }

    async function handleStartGmailOAuth() {
        const botId = parseInt(document.getElementById('channelBotSelect')?.value || '0', 10);
        const btn = document.getElementById('gmOAuthConnectBtn');
        if (btn?.disabled) return;
        if (!botId) {
            showToast('Please select an AI agent first.', 'error');
            return;
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Connecting to Google...';
        }
        try {
            const res = await fetch(`/api/channels/email/gmail/oauth_start.php?bot_id=${encodeURIComponent(botId)}`);
            const data = await res.json();
            if (!res.ok || !data.success || !data.auth_url) {
                throw new Error(data.error || 'Unable to initiate Google Gmail OAuth.');
            }
            window.location.href = data.auth_url;
        } catch (err) {
            console.error('Gmail OAuth start error:', err);
            showToast(err.message || 'Gmail OAuth connection failed.', 'error');
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Connect Gmail via Google';
            }
        }
    }

    async function handleRenewGmailWatch() {
        const btn = document.getElementById('gmRenewWatchBtn');
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Renewing...';
        }
        try {
            const res = await fetch('/api/channels/email/gmail/status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'renew_watch' })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Watch renewal failed.');
            }
            showToast('Gmail Pub/Sub watch renewed!', 'success');
            await openChannelConfigModal('email_gmail');
            loadChannelsOverview();
        } catch (err) {
            showToast(err.message || 'Watch renewal failed.', 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Renew Watch';
            }
        }
    }

    async function handleSyncGmailNow() {
        const btn = document.getElementById('gmSyncNowBtn');
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Syncing...';
        }
        try {
            const res = await fetch('/api/channels/email/gmail/status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'sync_now' })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Failed to queue Gmail sync.');
            }
            showToast('Gmail incremental sync queued.', 'success');
        } catch (err) {
            showToast(err.message || 'Sync request failed.', 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Sync Now';
            }
        }
    }

    async function handleStartMessengerOAuth() {
        const botId = parseInt(document.getElementById('channelBotSelect')?.value || '0', 10);
        const btn = document.getElementById('fbOAuthConnectBtn');
        if (!botId) {
            showToast('Please select an AI agent first.', 'error');
            return;
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Connecting to Meta...';
        }
        try {
            const res = await fetch(`/api/channels/oauth/start.php?channel=messenger&bot_id=${encodeURIComponent(botId)}`);
            const data = await res.json();
            if (!res.ok || !data.success || !data.auth_url) {
                throw new Error(data.error || 'Unable to initiate Meta Facebook Messenger OAuth.');
            }
            window.location.href = data.auth_url;
        } catch (err) {
            console.error('Messenger OAuth start error:', err);
            showToast(err.message || 'Meta OAuth connection failed.', 'error');
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Connect Facebook Page via Meta';
            }
        }
    }

    async function handleCheckMessengerHealth() {
        const btn = document.getElementById('fbCheckHealthBtn');
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Checking...';
        }
        try {
            const res = await fetch('/api/channels/messenger/status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'check_health' })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Health check failed.');
            }
            showToast(
                data.health_status === 'healthy' ? 'Facebook Messenger connection is healthy!' : `Status: ${data.health_status}. ${data.error || 'Check configuration.'}`,
                data.health_status === 'healthy' ? 'success' : 'error'
            );
            await openChannelConfigModal('messenger');
            loadChannelsOverview();
        } catch (err) {
            showToast(err.message || 'Health check failed.', 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Check Connection';
            }
        }
    }

    async function handleSelectPendingMessengerPage(pageId, botId) {
        try {
            const res = await fetch('/api/channels/oauth/select-account.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ channel: 'messenger', page_id: pageId, bot_id: botId })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Failed to bind Facebook Page.');
            }
            showToast(`Connected Page ${data.page_name || data.page_id} successfully!`, 'success');
            await openChannelConfigModal('messenger');
            loadChannelsOverview();
        } catch (err) {
            showToast(err.message || 'Failed to select Facebook Page.', 'error');
        }
    }

    async function handleStartInstagramOAuth() {
        const botId = parseInt(document.getElementById('channelBotSelect')?.value || '0', 10);
        const btn = document.getElementById('igOAuthConnectBtn');
        if (!botId) {
            showToast('Please select an AI agent first.', 'error');
            return;
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Connecting to Meta...';
        }
        try {
            const res = await fetch(`/api/channels/oauth/start.php?channel=instagram&bot_id=${encodeURIComponent(botId)}`);
            const data = await res.json();
            if (!res.ok || !data.success || !data.auth_url) {
                throw new Error(data.error || 'Unable to initiate Meta Instagram OAuth.');
            }
            window.location.href = data.auth_url;
        } catch (err) {
            console.error('Instagram OAuth start error:', err);
            showToast(err.message || 'Meta OAuth connection failed.', 'error');
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Connect Instagram via Meta';
            }
        }
    }

    async function handleCheckInstagramHealth() {
        const btn = document.getElementById('igCheckHealthBtn');
        if (btn) {
            btn.disabled = true;
            btn.textContent = 'Checking...';
        }
        try {
            const res = await fetch('/api/channels/instagram/status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'check_health' })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Health check failed.');
            }
            showToast(
                data.health_status === 'healthy' ? 'Instagram connection is healthy!' : `Status: ${data.health_status}. Reconnect required.`,
                data.health_status === 'healthy' ? 'success' : 'error'
            );
            await openChannelConfigModal('instagram');
            loadChannelsOverview();
        } catch (err) {
            showToast(err.message || 'Health check failed.', 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Check Connection';
            }
        }
    }

    async function handleSelectPendingInstagramAccount(igId, botId) {
        try {
            const res = await fetch('/api/channels/oauth/select-account.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ ig_id: igId, bot_id: botId })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Failed to bind Instagram account.');
            }
            showToast(`Connected @${data.ig_username || data.ig_id} successfully!`, 'success');
            invalidateChannelsCaches();
            await openChannelConfigModal('instagram');
            loadChannelsOverview({ forceRefresh: true });
        } catch (err) {
            showToast(err.message || 'Failed to select Instagram account.', 'error');
        }
    }

    async function openChannelConfigModal(channelId, opts = {}) {
        if (channelId === 'slack') {
            showToast('Slack Workspace App integration is coming soon.', 'info');
            return;
        }
        const modal = document.getElementById('channelConfigModal');
        const titleEl = document.getElementById('channelModalTitle');
        const typeInput = document.getElementById('channelConfigType');
        const botSelect = document.getElementById('channelBotSelect');
        const waFields = document.getElementById('whatsappFields');
        const tgFields = document.getElementById('telegramFields');
        const igFields = document.getElementById('instagramFields');
        const fbFields = document.getElementById('messengerFields');
        const gmFields = document.getElementById('gmailFields');
        const msFields = document.getElementById('msEmailFields');
        const saveBtn = document.getElementById('saveChannelConfigBtn');
        const disconnectBtn = document.getElementById('disconnectChannelBtn');

        if (!modal) return;

        typeInput.value = channelId;

        const mSeq = ++modalReqSeq;
        if (modalAbort) modalAbort.abort();
        modalAbort = new AbortController();

        // Fetch configurations and agents only when needed (reusing in-memory caches where clean)
        try {
            const needConfigs = configsListDirty || !channelConfigsCache || Object.keys(channelConfigsCache).length === 0;
            const needAgents = !Array.isArray(agentsListCache) || agentsListCache.length === 0;

            const fetches = [];
            const keys = [];
            if (needConfigs) {
                fetches.push(fetch('/api/channels/config.php', { signal: modalAbort.signal, credentials: 'same-origin' }));
                keys.push('configs');
            }
            if (needAgents) {
                fetches.push(fetch('/api/agents/', { signal: modalAbort.signal, credentials: 'same-origin' }));
                keys.push('agents');
            }
            if (channelId === 'instagram') {
                fetches.push(fetch('/api/channels/instagram/status.php', { signal: modalAbort.signal, credentials: 'same-origin' }));
                keys.push('status');
            } else if (channelId === 'messenger') {
                fetches.push(fetch('/api/channels/messenger/status.php', { signal: modalAbort.signal, credentials: 'same-origin' }));
                keys.push('status');
            } else if (channelId === 'email_gmail') {
                fetches.push(fetch('/api/channels/email/gmail/status.php', { signal: modalAbort.signal, credentials: 'same-origin' }));
                keys.push('status');
            } else if (channelId === 'email_microsoft') {
                fetches.push(fetch('/api/channels/email/microsoft/status.php', { signal: modalAbort.signal, credentials: 'same-origin' }));
                keys.push('status');
            }

            const responses = await Promise.all(fetches);
            if (mSeq !== modalReqSeq) return;
            const resolved = {};
            const resolvedOk = {};
            for (let idx = 0; idx < keys.length; idx++) {
                resolvedOk[keys[idx]] = responses[idx].ok;
                try {
                    resolved[keys[idx]] = await responses[idx].json();
                } catch (_) {
                    resolved[keys[idx]] = { success: false, error: `HTTP ${responses[idx].status}` };
                }
            }
            if (mSeq !== modalReqSeq) return;

            if (resolved.configs && resolvedOk.configs) {
                channelConfigsCache = resolved.configs.configurations || {};
                configsListDirty = false;
            }
            if (resolved.agents && resolvedOk.agents) {
                agentsListCache = resolved.agents.agents || resolved.agents.bots || resolved.agents.data || [];
            }

            const statusPayload = resolved.status
                ? { ...resolved.status, _httpOk: Boolean(resolvedOk.status && resolved.status.success !== false) }
                : null;
            const igStatusData = channelId === 'instagram' ? statusPayload : null;
            const fbStatusData = channelId === 'messenger' ? statusPayload : null;
            const gmStatusData = channelId === 'email_gmail' ? statusPayload : null;
            const msStatusData = channelId === 'email_microsoft' ? statusPayload : null;

            const availableBots = Array.isArray(agentsListCache) ? agentsListCache : [];

            // Populate bot dropdown
            botSelect.innerHTML = '<option value="">Select an agent...</option>' +
                availableBots.map(b => `<option value="${b.id}">${escapeHtml(b.name)} (${escapeHtml(b.status)})</option>`).join('');

            const currentConfig = channelConfigsCache[channelId];

            if (channelId === 'whatsapp') {
                titleEl.textContent = 'Configure WhatsApp Business (Cloud API)';
                if (waFields) waFields.style.display = 'block';
                if (tgFields) tgFields.style.display = 'none';
                if (igFields) igFields.style.display = 'none';
                if (fbFields) fbFields.style.display = 'none';
                if (gmFields) gmFields.style.display = 'none';
                if (msFields) msFields.style.display = 'none';
                if (saveBtn) {
                    saveBtn.style.display = 'inline-block';
                    saveBtn.textContent = 'Save Configuration';
                }

                const waUrl = document.getElementById('waWebhookUrl');
                if (waUrl) waUrl.value = `${window.location.origin}/api/channels/whatsapp/webhook.php`;

                if (currentConfig) {
                    const hasSavedWaToken = Boolean(currentConfig.credentials?.has_access_token);
                    const hasSavedWaVerify = Boolean(currentConfig.credentials?.has_verify_token || currentConfig.has_webhook_secret);
                    botSelect.value = currentConfig.bot_id;
                    document.getElementById('waPhoneId').value = currentConfig.credentials?.phone_number_id || '';
                    document.getElementById('waAccessToken').value = '';
                    document.getElementById('waAccessToken').placeholder = hasSavedWaToken
                        ? (currentConfig.credentials?.access_token_masked || 'Configured (enter new token to update)')
                        : 'System User or Permanent Access Token';
                    document.getElementById('waVerifyToken').value = '';
                    document.getElementById('waVerifyToken').placeholder = hasSavedWaVerify
                        ? (currentConfig.credentials?.verify_token_masked || currentConfig.webhook_secret_masked || 'Configured (enter new verify token to rotate)')
                        : 'Custom verification token (leave blank to auto-generate)';
                    if (disconnectBtn) disconnectBtn.style.display = 'inline-block';
                } else {
                    document.getElementById('waPhoneId').value = '';
                    document.getElementById('waAccessToken').value = '';
                    document.getElementById('waAccessToken').placeholder = 'System User or Permanent Access Token';
                    document.getElementById('waVerifyToken').value = 'monkitx_' + Math.random().toString(36).substring(2, 10);
                    document.getElementById('waVerifyToken').placeholder = 'Custom verification token';
                    if (disconnectBtn) disconnectBtn.style.display = 'none';
                }
            } else if (channelId === 'telegram') {
                titleEl.textContent = 'Configure Telegram Bot';
                if (waFields) waFields.style.display = 'none';
                if (tgFields) tgFields.style.display = 'block';
                if (igFields) igFields.style.display = 'none';
                if (fbFields) fbFields.style.display = 'none';
                if (gmFields) gmFields.style.display = 'none';
                if (msFields) msFields.style.display = 'none';
                if (saveBtn) {
                    saveBtn.style.display = 'inline-block';
                    saveBtn.textContent = 'Save Configuration';
                }

                const tgUrl = document.getElementById('tgWebhookUrl');
                if (tgUrl) tgUrl.value = `${window.location.origin}/api/channels/telegram/webhook.php`;

                if (currentConfig) {
                    botSelect.value = currentConfig.bot_id;
                    document.getElementById('tgBotToken').value = '';
                    document.getElementById('tgBotToken').placeholder = currentConfig.credentials?.bot_token_masked || 'Configured (enter new token to update)';
                    if (disconnectBtn) disconnectBtn.style.display = 'inline-block';
                } else {
                    document.getElementById('tgBotToken').value = '';
                    document.getElementById('tgBotToken').placeholder = 'e.g. 123456789:ABCdefGhIJKlmNoPQRsTUVwxyZ';
                    if (disconnectBtn) disconnectBtn.style.display = 'none';
                }
            } else if (channelId === 'instagram') {
                titleEl.textContent = 'Configure Instagram Direct (Meta OAuth)';
                if (waFields) waFields.style.display = 'none';
                if (tgFields) tgFields.style.display = 'none';
                if (igFields) igFields.style.display = 'block';
                if (fbFields) fbFields.style.display = 'none';
                if (gmFields) gmFields.style.display = 'none';
                if (msFields) msFields.style.display = 'none';

                const igUrl = document.getElementById('igWebhookUrl');
                if (igUrl && igStatusData?.webhook_url) {
                    igUrl.value = igStatusData.webhook_url;
                } else if (igUrl) {
                    igUrl.value = `${window.location.origin}/api/channels/instagram/webhook.php`;
                }

                const entBox = document.getElementById('igEntitlementNotice');
                const entText = document.getElementById('igEntitlementNoticeText');
                const oauthBtn = document.getElementById('igOAuthConnectBtn');
                const healthBtn = document.getElementById('igCheckHealthBtn');
                const summaryBox = document.getElementById('igConnectedSummary');
                const pickerBox = document.getElementById('igAccountPickerBox');
                const pickerList = document.getElementById('igAccountPickerList');
                const errBox = document.getElementById('igLastErrorBox');

                const entitled = igStatusData?.entitlement?.allowed !== false;
                if (entBox && entText) {
                    if (!entitled) {
                        entText.textContent = igStatusData?.entitlement?.reason || 'Upgrade required to connect Instagram Direct.';
                        entBox.style.display = 'block';
                    } else {
                        entBox.style.display = 'none';
                    }
                }
                if (oauthBtn) {
                    oauthBtn.disabled = !entitled;
                    oauthBtn.textContent = igStatusData?.configured
                        ? (igStatusData.reconnect_required ? 'Reconnect Instagram via Meta' : 'Re-authorize with Meta')
                        : 'Connect Instagram via Meta';
                }

                if (pickerBox) pickerBox.style.display = 'none';
                if (opts.pendingSelect && pickerBox && pickerList) {
                    try {
                        const selRes = await fetch('/api/channels/oauth/select-account.php');
                        const selData = await selRes.json();
                        if (selRes.ok && selData.success && Array.isArray(selData.accounts)) {
                            if (selData.bot_id) botSelect.value = selData.bot_id;
                            pickerList.innerHTML = selData.accounts.map(a => `
                                <button type="button" class="secondary-button ig-pick-acct-btn" data-ig-id="${escapeHtml(a.ig_id)}" style="justify-content:space-between; width:100%; text-align:left; padding:8px 10px;">
                                    <span><strong>${escapeHtml(a.ig_username ? '@' + a.ig_username : a.ig_name)}</strong> &middot; ${escapeHtml(a.page_name)}</span>
                                    <span style="color:#2563eb; font-weight:600;">Select</span>
                                </button>
                            `).join('');
                            pickerBox.style.display = 'block';
                            pickerList.querySelectorAll('.ig-pick-acct-btn').forEach(btn => {
                                btn.addEventListener('click', () => {
                                    const chosenBot = parseInt(botSelect.value || '0', 10) || Number(selData.bot_id || 0);
                                    handleSelectPendingInstagramAccount(btn.dataset.igId, chosenBot);
                                });
                            });
                        }
                    } catch (e) {
                        console.warn('Could not load pending IG accounts:', e);
                    }
                }

                if (igStatusData?.configured) {
                    botSelect.value = igStatusData.bot_id;
                    if (summaryBox) summaryBox.style.display = 'block';
                    document.getElementById('igAccountHandle').textContent = igStatusData.ig_username || igStatusData.ig_id || 'Connected Account';
                    document.getElementById('igPageName').textContent = igStatusData.page_name || igStatusData.page_id || '-';
                    document.getElementById('igLastActivity').textContent = igStatusData.last_event_at ? formatDateTime(igStatusData.last_event_at) : (igStatusData.updated_at ? formatDateTime(igStatusData.updated_at) : 'Never');

                    const whTextEl = document.getElementById('igWebhookReadinessText');
                    const whHintEl = document.getElementById('igWebhookSetupHint');
                    const readiness = igStatusData.webhook_readiness || 'incomplete';
                    if (whTextEl) {
                        const labelMap = {
                            live_verified: 'Live Events Verified',
                            callback_verified: 'Callback Verified (Confirm Meta Dashboard IG messages field)',
                            page_only_unverified: 'Page Subscribed — App Webhook Unverified',
                            incomplete: 'Meta Dashboard & Page Setup Incomplete'
                        };
                        whTextEl.textContent = labelMap[readiness] || 'Unverified';
                        whTextEl.style.color = readiness === 'live_verified' ? '#166534' : '#92400e';
                    }
                    if (whHintEl) {
                        if (readiness === 'live_verified') {
                            whHintEl.style.display = 'none';
                        } else if (readiness === 'callback_verified') {
                            whHintEl.textContent = 'Webhook callback challenge succeeded, but no live Instagram DM webhook has arrived yet. Confirm the "messages" field under Webhooks -> Instagram in Meta App Dashboard and send a test DM.';
                            whHintEl.style.display = 'block';
                        } else {
                            whHintEl.textContent = 'Page OAuth alone does not confirm Instagram webhook delivery. Verify the Callback URL and subscribe to the "messages" field under Webhooks -> Instagram in Meta App Dashboard.';
                            whHintEl.style.display = 'block';
                        }
                    }

                    const badge = document.getElementById('igHealthBadge');
                    const hStatus = igStatusData.health_status || 'healthy';
                    if (badge) {
                        const isBad = hStatus === 'token_expired' || hStatus === 'error';
                        badge.textContent = hStatus === 'token_expired' ? 'Token Expired' : (hStatus === 'error' ? 'Error' : (hStatus === 'degraded' ? 'Degraded' : 'Healthy'));
                        badge.style.background = isBad ? '#fee2e2' : '#dcfce7';
                        badge.style.color = isBad ? '#991b1b' : '#166534';
                    }
                    if (errBox) {
                        if (igStatusData.last_error) {
                            errBox.textContent = igStatusData.last_error;
                            errBox.style.display = 'block';
                        } else {
                            errBox.style.display = 'none';
                        }
                    }
                    if (healthBtn) healthBtn.style.display = 'inline-block';
                    if (disconnectBtn) disconnectBtn.style.display = 'inline-block';
                    if (saveBtn) {
                        saveBtn.style.display = 'inline-block';
                        saveBtn.textContent = 'Save Linked Agent';
                    }
                } else {
                    if (summaryBox) summaryBox.style.display = 'none';
                    if (healthBtn) healthBtn.style.display = 'none';
                    if (disconnectBtn) disconnectBtn.style.display = 'none';
                    if (saveBtn) saveBtn.style.display = 'none';
                }
            } else if (channelId === 'email_gmail') {
                titleEl.textContent = 'Configure Gmail AI Assistant (Google OAuth)';
                if (waFields) waFields.style.display = 'none';
                if (tgFields) tgFields.style.display = 'none';
                if (igFields) igFields.style.display = 'none';
                if (fbFields) fbFields.style.display = 'none';
                if (gmFields) gmFields.style.display = 'block';
                if (msFields) msFields.style.display = 'none';

                const gmUrl = document.getElementById('gmWebhookUrl');
                if (gmUrl) {
                    gmUrl.value = gmStatusData?.webhook_url || `${window.location.origin}/api/channels/email/gmail/webhook.php`;
                }

                const entBox = document.getElementById('gmEntitlementNotice');
                const entText = document.getElementById('gmEntitlementNoticeText');
                const cfgNotice = document.getElementById('gmOAuthConfigNotice');
                const cfgNoticeText = document.getElementById('gmOAuthConfigNoticeText');
                const cfgWarnBox = document.getElementById('gmConfigWarningBox');
                const oauthBtn = document.getElementById('gmOAuthConnectBtn');
                const renewBtn = document.getElementById('gmRenewWatchBtn');
                const syncBtn = document.getElementById('gmSyncNowBtn');
                const summaryBox = document.getElementById('gmConnectedSummary');
                const errBox = document.getElementById('gmLastErrorBox');

                const entitled = gmStatusData?.entitlement?.allowed !== false;
                if (entBox && entText) {
                    if (!entitled) {
                        entText.textContent = gmStatusData?.entitlement?.reason || 'Upgrade required to connect Gmail AI Assistant.';
                        entBox.style.display = 'block';
                    } else {
                        entBox.style.display = 'none';
                    }
                }
                const gmStatusOk = Boolean(gmStatusData && gmStatusData._httpOk === true);
                const googleReady = gmStatusOk && gmStatusData.google_oauth_configured === true;
                if (cfgNotice) {
                    if (!gmStatusOk) {
                        if (cfgNoticeText) {
                            cfgNoticeText.textContent = gmStatusData?.error || 'Unable to verify Google Gmail OAuth server configuration.';
                        }
                        cfgNotice.style.display = 'block';
                    } else if (!googleReady) {
                        const missingList = Array.isArray(gmStatusData.missing_env_vars) && gmStatusData.missing_env_vars.length > 0
                            ? gmStatusData.missing_env_vars.join(', ')
                            : 'GOOGLE_GMAIL_CLIENT_ID, GOOGLE_GMAIL_CLIENT_SECRET';
                        if (cfgNoticeText) {
                            cfgNoticeText.textContent = `Missing server environment variable(s): ${missingList}. Configure them in .env before connecting a Gmail mailbox.`;
                        }
                        cfgNotice.style.display = 'block';
                    } else {
                        cfgNotice.style.display = 'none';
                    }
                }
                if (cfgWarnBox) {
                    const warnings = Array.isArray(gmStatusData?.config_warnings) ? gmStatusData.config_warnings : [];
                    if (googleReady && warnings.length > 0) {
                        cfgWarnBox.textContent = warnings.join(' ');
                        cfgWarnBox.style.display = 'block';
                    } else {
                        cfgWarnBox.style.display = 'none';
                    }
                }
                if (oauthBtn) {
                    const canConnect = entitled && googleReady;
                    oauthBtn.disabled = !canConnect;
                    oauthBtn.style.opacity = canConnect ? '1' : '0.6';
                    oauthBtn.style.cursor = canConnect ? 'pointer' : 'not-allowed';
                    oauthBtn.textContent = gmStatusData?.configured
                        ? (gmStatusData.reconnect_required ? 'Reconnect Gmail via Google' : 'Re-authorize Gmail via Google')
                        : 'Connect Gmail via Google';
                }

                if (gmStatusData?.configured) {
                    botSelect.value = gmStatusData.bot_id;
                    if (summaryBox) summaryBox.style.display = 'block';
                    document.getElementById('gmMailboxEmail').textContent = gmStatusData.mailbox_email || gmStatusData.provider_user_id || 'Connected Mailbox';
                    document.getElementById('gmOAuthStatusText').textContent = gmStatusData.oauth_connected ? 'Connected' : 'Pending';
                    document.getElementById('gmWatchStatusText').textContent = gmStatusData.watch_active ? 'Active' : 'Inactive / Pending';
                    document.getElementById('gmWatchExpiresAt').textContent = gmStatusData.watch_expires_at ? formatDateTime(gmStatusData.watch_expires_at) : 'Not Active';
                    document.getElementById('gmLastSyncAt').textContent = gmStatusData.last_sync_at ? formatDateTime(gmStatusData.last_sync_at) : 'Never';

                    const whHint = document.getElementById('gmWatchSetupHint');
                    if (whHint) {
                        if (!gmStatusData.pubsub_topic_configured) {
                            whHint.textContent = 'GOOGLE_PUBSUB_TOPIC is not configured; periodic polling/reconciliation remains available, or configure Pub/Sub push for instant notifications.';
                            whHint.style.display = 'block';
                        } else if (!gmStatusData.watch_active) {
                            whHint.textContent = 'Gmail Pub/Sub watch is inactive or expired. Click "Renew Watch" to register push notifications.';
                            whHint.style.display = 'block';
                        } else {
                            whHint.style.display = 'none';
                        }
                    }

                    const badge = document.getElementById('gmHealthBadge');
                    const hStatus = gmStatusData.health_status || 'healthy';
                    if (badge) {
                        const isBad = hStatus === 'token_expired' || hStatus === 'error';
                        badge.textContent = hStatus === 'token_expired' ? 'Token Expired' : (hStatus === 'error' ? 'Error' : (hStatus === 'degraded' ? 'Degraded' : 'Healthy'));
                        badge.style.background = isBad ? '#fee2e2' : '#dcfce7';
                        badge.style.color = isBad ? '#991b1b' : '#166534';
                    }
                    if (errBox) {
                        const errMsg = gmStatusData.last_error || gmStatusData.last_sync_error;
                        if (errMsg) {
                            errBox.textContent = errMsg;
                            errBox.style.display = 'block';
                        } else {
                            errBox.style.display = 'none';
                        }
                    }
                    if (renewBtn) renewBtn.style.display = gmStatusData.pubsub_topic_configured ? 'inline-block' : 'none';
                    if (syncBtn) syncBtn.style.display = 'inline-block';
                    if (disconnectBtn) disconnectBtn.style.display = 'inline-block';
                    if (saveBtn) {
                        saveBtn.style.display = 'inline-block';
                        saveBtn.textContent = 'Save Linked Agent';
                    }
                } else {
                    if (summaryBox) summaryBox.style.display = 'none';
                    if (renewBtn) renewBtn.style.display = 'none';
                    if (syncBtn) syncBtn.style.display = 'none';
                    if (disconnectBtn) disconnectBtn.style.display = 'none';
                    if (saveBtn) saveBtn.style.display = 'none';
                }
            } else if (channelId === 'messenger') {
                titleEl.textContent = 'Configure Facebook Messenger (Meta OAuth)';
                if (waFields) waFields.style.display = 'none';
                if (tgFields) tgFields.style.display = 'none';
                if (igFields) igFields.style.display = 'none';
                if (fbFields) fbFields.style.display = 'block';
                if (gmFields) gmFields.style.display = 'none';
                if (msFields) msFields.style.display = 'none';

                const fbUrl = document.getElementById('fbWebhookUrl');
                if (fbUrl && fbStatusData?.webhook_url) {
                    fbUrl.value = fbStatusData.webhook_url;
                } else if (fbUrl) {
                    fbUrl.value = `${window.location.origin}/api/channels/messenger/webhook.php`;
                }

                const entBox = document.getElementById('fbEntitlementNotice');
                const entText = document.getElementById('fbEntitlementNoticeText');
                const oauthBtn = document.getElementById('fbOAuthConnectBtn');
                const healthBtn = document.getElementById('fbCheckHealthBtn');
                const summaryBox = document.getElementById('fbConnectedSummary');
                const pickerBox = document.getElementById('fbPagePickerBox');
                const pickerList = document.getElementById('fbPagePickerList');
                const errBox = document.getElementById('fbLastErrorBox');

                const entitled = fbStatusData?.entitlement?.allowed !== false;
                if (entBox && entText) {
                    if (!entitled) {
                        entText.textContent = fbStatusData?.entitlement?.reason || 'Upgrade required to connect Facebook Messenger.';
                        entBox.style.display = 'block';
                    } else {
                        entBox.style.display = 'none';
                    }
                }
                if (oauthBtn) {
                    oauthBtn.disabled = !entitled;
                    oauthBtn.textContent = fbStatusData?.configured
                        ? (fbStatusData.reconnect_required ? 'Reconnect Page via Meta' : 'Re-authorize Page with Meta')
                        : 'Connect Facebook Page via Meta';
                }

                if (pickerBox) pickerBox.style.display = 'none';
                if (opts.pendingSelect && pickerBox && pickerList) {
                    try {
                        const selRes = await fetch('/api/channels/oauth/select-account.php?channel=messenger');
                        const selData = await selRes.json();
                        if (selRes.ok && selData.success && Array.isArray(selData.pages)) {
                            if (selData.bot_id) botSelect.value = selData.bot_id;
                            pickerList.innerHTML = selData.pages.map(p => `
                                <button type="button" class="secondary-button fb-pick-page-btn" data-page-id="${escapeHtml(p.page_id)}" style="justify-content:space-between; width:100%; text-align:left; padding:8px 10px;">
                                    <span><strong>${escapeHtml(p.page_name)}</strong> (${escapeHtml(p.page_id)})</span>
                                    <span style="color:#2563eb; font-weight:600;">Select</span>
                                </button>
                            `).join('');
                            pickerBox.style.display = 'block';
                            pickerList.querySelectorAll('.fb-pick-page-btn').forEach(btn => {
                                btn.addEventListener('click', () => {
                                    const chosenBot = parseInt(botSelect.value || '0', 10) || Number(selData.bot_id || 0);
                                    handleSelectPendingMessengerPage(btn.dataset.pageId, chosenBot);
                                });
                            });
                        }
                    } catch (e) {
                        console.warn('Could not load pending Messenger pages:', e);
                    }
                }

                if (fbStatusData?.configured) {
                    botSelect.value = fbStatusData.bot_id;
                    if (summaryBox) summaryBox.style.display = 'block';
                    document.getElementById('fbPageName').textContent = fbStatusData.page_name || fbStatusData.page_id || 'Connected Page';
                    document.getElementById('fbOAuthStatusText').textContent = fbStatusData.oauth_connected ? 'Connected' : 'Pending';
                    document.getElementById('fbPageSubscribedText').textContent = fbStatusData.page_webhook_subscribed ? 'Confirmed' : 'Not Subscribed';
                    document.getElementById('fbLastActivity').textContent = fbStatusData.last_event_at ? formatDateTime(fbStatusData.last_event_at) : (fbStatusData.updated_at ? formatDateTime(fbStatusData.updated_at) : 'Never');

                    const whTextEl = document.getElementById('fbWebhookReadinessText');
                    const whHintEl = document.getElementById('fbWebhookSetupHint');
                    const readiness = fbStatusData.webhook_readiness || 'incomplete';
                    if (whTextEl) {
                        const labelMap = {
                            live_verified: 'Live Events Verified',
                            callback_verified: 'Callback Verified (Confirm Meta Dashboard Page messages field)',
                            page_only_unverified: 'Page Subscribed — App Webhook Unverified',
                            incomplete: 'Meta Dashboard & Page Setup Incomplete'
                        };
                        whTextEl.textContent = labelMap[readiness] || 'Unverified';
                        whTextEl.style.color = readiness === 'live_verified' ? '#166534' : '#92400e';
                    }
                    if (whHintEl) {
                        if (readiness === 'live_verified') {
                            whHintEl.style.display = 'none';
                        } else if (readiness === 'callback_verified') {
                            whHintEl.textContent = 'Webhook callback challenge succeeded, but no live Messenger event has arrived yet. Confirm "messages" under Webhooks -> Page in Meta App Dashboard and send a test message.';
                            whHintEl.style.display = 'block';
                        } else {
                            whHintEl.textContent = 'OAuth Page login alone does not verify Messenger webhook delivery. Configure Webhooks -> Page ("messages" field) in Meta App Dashboard with the Callback URL above.';
                            whHintEl.style.display = 'block';
                        }
                    }

                    const badge = document.getElementById('fbHealthBadge');
                    const hStatus = fbStatusData.health_status || 'healthy';
                    if (badge) {
                        const isBad = hStatus === 'token_expired' || hStatus === 'error';
                        badge.textContent = hStatus === 'token_expired' ? 'Token Expired' : (hStatus === 'error' ? 'Error' : (hStatus === 'degraded' ? 'Degraded' : 'Healthy'));
                        badge.style.background = isBad ? '#fee2e2' : '#dcfce7';
                        badge.style.color = isBad ? '#991b1b' : '#166534';
                    }
                    if (errBox) {
                        if (fbStatusData.last_error) {
                            errBox.textContent = fbStatusData.last_error;
                            errBox.style.display = 'block';
                        } else {
                            errBox.style.display = 'none';
                        }
                    }
                    if (healthBtn) healthBtn.style.display = 'inline-block';
                    if (disconnectBtn) disconnectBtn.style.display = 'inline-block';
                    if (saveBtn) {
                        saveBtn.style.display = 'inline-block';
                        saveBtn.textContent = 'Save Linked Agent';
                    }
                } else {
                    if (summaryBox) summaryBox.style.display = 'none';
                    if (healthBtn) healthBtn.style.display = 'none';
                    if (disconnectBtn) disconnectBtn.style.display = 'none';
                    if (saveBtn) saveBtn.style.display = 'none';
                }
            } else if (channelId === 'email_microsoft') {
                titleEl.textContent = 'Configure Microsoft 365 Email AI (Entra OAuth)';
                if (waFields) waFields.style.display = 'none';
                if (tgFields) tgFields.style.display = 'none';
                if (igFields) igFields.style.display = 'none';
                if (fbFields) fbFields.style.display = 'none';
                if (gmFields) gmFields.style.display = 'none';
                if (msFields) msFields.style.display = 'block';

                const msUrl = document.getElementById('msWebhookUrl');
                if (msUrl) {
                    msUrl.value = msStatusData?.webhook_url || `${window.location.origin}/api/channels/email/microsoft/webhook.php`;
                }

                const entBox = document.getElementById('msEntitlementNotice');
                const entText = document.getElementById('msEntitlementNoticeText');
                const cfgNotice = document.getElementById('msOAuthConfigNotice');
                const cfgNoticeText = document.getElementById('msOAuthConfigNoticeText');
                const cfgWarnBox = document.getElementById('msConfigWarningBox');
                const oauthBtn = document.getElementById('msOAuthConnectBtn');
                const renewBtn = document.getElementById('msRenewSubBtn');
                const syncBtn = document.getElementById('msSyncNowBtn');
                const summaryBox = document.getElementById('msConnectedSummary');
                const errBox = document.getElementById('msLastErrorBox');

                const entitled = msStatusData?.entitlement?.allowed !== false;
                if (entBox && entText) {
                    if (!entitled) {
                        entText.textContent = msStatusData?.entitlement?.reason || 'Upgrade required to connect Microsoft 365 Email AI.';
                        entBox.style.display = 'block';
                    } else {
                        entBox.style.display = 'none';
                    }
                }
                const msStatusOk = Boolean(msStatusData && msStatusData._httpOk === true);
                const msReady = msStatusOk && msStatusData.ms_oauth_configured === true;
                if (cfgNotice) {
                    if (!msStatusOk) {
                        if (cfgNoticeText) {
                            cfgNoticeText.textContent = msStatusData?.error || 'Unable to verify Microsoft Entra OAuth server configuration.';
                        }
                        cfgNotice.style.display = 'block';
                    } else if (!msReady) {
                        const missingList = Array.isArray(msStatusData.missing_env_vars) && msStatusData.missing_env_vars.length > 0
                            ? msStatusData.missing_env_vars.join(', ')
                            : 'MS_GRAPH_CLIENT_ID, MS_GRAPH_CLIENT_SECRET';
                        if (cfgNoticeText) {
                            cfgNoticeText.textContent = `Missing server environment variable(s): ${missingList}. Configure them in .env before connecting Microsoft 365.`;
                        }
                        cfgNotice.style.display = 'block';
                    } else {
                        cfgNotice.style.display = 'none';
                    }
                }
                if (cfgWarnBox) {
                    const warnings = Array.isArray(msStatusData?.config_warnings) ? msStatusData.config_warnings : [];
                    if (msReady && warnings.length > 0) {
                        cfgWarnBox.textContent = warnings.join(' ');
                        cfgWarnBox.style.display = 'block';
                    } else {
                        cfgWarnBox.style.display = 'none';
                    }
                }
                if (oauthBtn) {
                    const canConnect = entitled && msReady;
                    oauthBtn.disabled = !canConnect;
                    oauthBtn.style.opacity = canConnect ? '1' : '0.6';
                    oauthBtn.style.cursor = canConnect ? 'pointer' : 'not-allowed';
                    oauthBtn.textContent = msStatusData?.configured
                        ? (msStatusData.reconnect_required ? 'Reconnect Microsoft 365' : 'Re-authorize Microsoft 365')
                        : 'Connect Microsoft 365';
                }

                if (msStatusData?.configured) {
                    botSelect.value = msStatusData.bot_id;
                    if (summaryBox) summaryBox.style.display = 'block';
                    document.getElementById('msMailboxEmail').textContent = msStatusData.mailbox_email || msStatusData.provider_user_id || 'Connected Mailbox';
                    document.getElementById('msOAuthStatusText').textContent = msStatusData.oauth_connected ? 'Connected' : 'Pending';
                    document.getElementById('msSubStatusText').textContent = msStatusData.subscription_active ? 'Active' : 'Inactive / Pending';
                    document.getElementById('msSubExpiresAt').textContent = msStatusData.subscription_expires_at ? formatDateTime(msStatusData.subscription_expires_at) : 'Not Active';
                    document.getElementById('msLastSyncAt').textContent = msStatusData.last_sync_at ? formatDateTime(msStatusData.last_sync_at) : 'Never';

                    const subHint = document.getElementById('msSubSetupHint');
                    if (subHint) {
                        if (!msStatusData.https_webhook_ready) {
                            subHint.textContent = 'Public HTTPS webhook URL (MS_GRAPH_WEBHOOK_BASE_URL) is required for live Graph notifications; periodic delta reconciliation remains active.';
                            subHint.style.display = 'block';
                        } else if (!msStatusData.subscription_active) {
                            subHint.textContent = 'Microsoft Graph Mail subscription is inactive or expired. Click "Renew Subscription" to register change notifications.';
                            subHint.style.display = 'block';
                        } else {
                            subHint.style.display = 'none';
                        }
                    }

                    const badge = document.getElementById('msHealthBadge');
                    const hStatus = msStatusData.health_status || 'healthy';
                    if (badge) {
                        const isBad = hStatus === 'token_expired' || hStatus === 'error';
                        badge.textContent = hStatus === 'token_expired' ? 'Token Expired' : (hStatus === 'error' ? 'Error' : (hStatus === 'degraded' ? 'Degraded' : 'Healthy'));
                        badge.style.background = isBad ? '#fee2e2' : '#dcfce7';
                        badge.style.color = isBad ? '#991b1b' : '#166534';
                    }
                    if (errBox) {
                        const errMsg = msStatusData.last_error || msStatusData.last_sync_error;
                        if (errMsg) {
                            errBox.textContent = errMsg;
                            errBox.style.display = 'block';
                        } else {
                            errBox.style.display = 'none';
                        }
                    }
                    if (renewBtn) renewBtn.style.display = msStatusData.https_webhook_ready ? 'inline-block' : 'none';
                    if (syncBtn) syncBtn.style.display = 'inline-block';
                    if (disconnectBtn) disconnectBtn.style.display = 'inline-block';
                    if (saveBtn) {
                        saveBtn.style.display = 'inline-block';
                        saveBtn.textContent = 'Save Linked Agent';
                    }
                } else {
                    if (summaryBox) summaryBox.style.display = 'none';
                    if (renewBtn) renewBtn.style.display = 'none';
                    if (syncBtn) syncBtn.style.display = 'none';
                    if (disconnectBtn) disconnectBtn.style.display = 'none';
                    if (saveBtn) saveBtn.style.display = 'none';
                }
            }

            modal.hidden = false;

        } catch (err) {
            console.error('Error opening channel modal:', err);
            showToast('Failed to load channel configurations.', 'error');
        }
    }

    async function handleSaveChannelConfig() {
        if (isSavingChannelConfig) {
            return;
        }
        const channelType = document.getElementById('channelConfigType')?.value;
        const botId = parseInt(document.getElementById('channelBotSelect')?.value || '0', 10);
        const saveBtn = document.getElementById('saveChannelConfigBtn');
        const modal = document.getElementById('channelConfigModal');

        if (!botId) {
            showToast('Please select a bot for this channel.', 'error');
            return;
        }

        if (channelType === 'instagram' || channelType === 'messenger' || channelType === 'email_gmail' || channelType === 'email_microsoft') {
            const statusUrl = channelType === 'messenger'
                ? '/api/channels/messenger/status.php'
                : (channelType === 'email_gmail'
                    ? '/api/channels/email/gmail/status.php'
                    : (channelType === 'email_microsoft' ? '/api/channels/email/microsoft/status.php' : '/api/channels/instagram/status.php'));
            isSavingChannelConfig = true;
            if (saveBtn) {
                saveBtn.disabled = true;
                saveBtn.textContent = 'Saving...';
            }
            try {
                const res = await fetch(statusUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'switch_bot', bot_id: botId })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    throw new Error(data.error || 'Failed to update linked agent.');
                }
                showToast(data.message || 'Linked agent updated!', 'success');
                if (modal) modal.hidden = true;
                invalidateChannelsCaches();
                loadChannelsOverview({ forceRefresh: true });
            } catch (err) {
                showToast(err.message || 'Failed to save.', 'error');
            } finally {
                isSavingChannelConfig = false;
                if (saveBtn) {
                    saveBtn.disabled = false;
                    saveBtn.textContent = 'Save Linked Agent';
                }
            }
            return;
        }

        const existingConfig = channelConfigsCache[channelType];
        const credentials = {};

        let tgWebhookUrl = '';
        if (channelType === 'whatsapp') {
            const phoneId = document.getElementById('waPhoneId')?.value.trim();
            const token = document.getElementById('waAccessToken')?.value.trim();
            const verifyToken = document.getElementById('waVerifyToken')?.value.trim();

            if (!phoneId) {
                showToast('Meta Phone Number ID is required.', 'error');
                return;
            }
            const hasSavedWaToken = Boolean(existingConfig?.credentials?.has_access_token);
            if (!token && !hasSavedWaToken) {
                showToast('Meta Graph API Access Token is required.', 'error');
                return;
            }

            credentials.phone_number_id = phoneId;
            if (token) {
                credentials.access_token = token;
            }
            if (verifyToken) {
                credentials.verify_token = verifyToken;
            }
        } else if (channelType === 'telegram') {
            const botToken = document.getElementById('tgBotToken')?.value.trim();
            tgWebhookUrl = document.getElementById('tgWebhookUrl')?.value.trim() || '';
            const hasSavedTgToken = Boolean(existingConfig?.credentials?.has_bot_token);
            if (!botToken && !hasSavedTgToken) {
                showToast('Telegram Bot Token is required.', 'error');
                return;
            }
            if (botToken) {
                credentials.bot_token = botToken;
            }
        }

        isSavingChannelConfig = true;
        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.textContent = 'Saving...';
        }

        try {
            const requestBody = {
                channel_type: channelType,
                bot_id: botId,
                credentials: credentials
            };
            if (existingConfig?.id) {
                requestBody.integration_id = parseInt(existingConfig.id, 10);
            }
            if (channelType === 'telegram' && tgWebhookUrl) {
                requestBody.webhook_url = tgWebhookUrl;
            }

            const response = await fetch('/api/channels/config.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(requestBody)
            });

            const rawText = await response.text();
            let data = {};
            try {
                data = rawText ? JSON.parse(rawText) : {};
            } catch (_) {
                data = {};
            }

            if (!response.ok || !data.success) {
                throw new Error(data.error || `Failed to save channel integration (HTTP ${response.status}).`);
            }

            showToast(data.message || 'Channel configured successfully!', 'success');
            if (modal) modal.hidden = true;
            invalidateChannelsCaches();
            loadChannelsOverview({ forceRefresh: true });

        } catch (err) {
            console.error('Save channel config error:', err);
            showToast(err.message || 'Failed to save configuration.', 'error');
        } finally {
            isSavingChannelConfig = false;
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.textContent = 'Save Configuration';
            }
        }
    }

    async function handleDisconnectChannel() {
        const channelType = document.getElementById('channelConfigType')?.value;
        const modal = document.getElementById('channelConfigModal');
        const disconnectBtn = document.getElementById('disconnectChannelBtn');

        const ok = await window.confirmDashboardAction({
            title: 'Disconnect Channel',
            message: `Are you sure you want to disconnect ${channelType}? Incoming messages will no longer be answered.`,
            confirmText: 'Disconnect',
            danger: true,
        });
        if (!ok) {
            return;
        }

        if (disconnectBtn) {
            disconnectBtn.disabled = true;
            disconnectBtn.textContent = 'Disconnecting...';
        }

        try {
            const url = channelType === 'instagram'
                ? '/api/channels/instagram/status.php'
                : (channelType === 'messenger'
                    ? '/api/channels/messenger/status.php'
                    : (channelType === 'email_gmail'
                        ? '/api/channels/email/gmail/status.php'
                        : (channelType === 'email_microsoft' ? '/api/channels/email/microsoft/status.php' : '/api/channels/config.php')));
            const response = await fetch(url, {
                method: 'DELETE',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ channel_type: channelType })
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to disconnect channel.');
            }

            showToast(data.message || 'Channel disconnected successfully.', 'success');
            if (modal) modal.hidden = true;
            invalidateChannelsCaches();
            loadChannelsOverview({ forceRefresh: true });

        } catch (err) {
            console.error('Disconnect error:', err);
            showToast(err.message || 'Failed to disconnect channel.', 'error');
        } finally {
            if (disconnectBtn) {
                disconnectBtn.disabled = false;
                disconnectBtn.textContent = 'Disconnect';
            }
        }
    }

    async function handleRegenerateKey() {
        const modal = document.getElementById('regenerateKeyModal');
        const confirmBtn = document.getElementById('confirmRegenerateKeyBtn');
        const botSelect = document.getElementById('widgetAgentSelect');
        const botId = botSelect ? Number(botSelect.value) : 0;

        if (!botId) return;

        if (confirmBtn) {
            confirmBtn.disabled = true;
            confirmBtn.textContent = 'Regenerating...';
        }

        try {
            const response = await fetch('/api/channels/widget/regenerate-key/', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ bot_id: botId })
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to regenerate API key.');
            }

            showToast('New API key generated successfully!', 'success');

            // Update displays
            const keyDisplay = document.getElementById('widgetPublicKeyDisplay');
            const embedDisplay = document.getElementById('embedCodeDisplay');

            if (keyDisplay && data.api_key) {
                keyDisplay.textContent = data.api_key.public_key;
            }
            if (embedDisplay && data.embed_code) {
                embedDisplay.textContent = data.embed_code;
            }

            if (modal) modal.hidden = true;

        } catch (err) {
            console.error('Regenerate key error:', err);
            showToast(err.message || 'Failed to regenerate key', 'error');
        } finally {
            if (confirmBtn) {
                confirmBtn.disabled = false;
                confirmBtn.textContent = 'Yes, Regenerate Key';
            }
        }
    }

    /* ==========================================================================
       HELPERS & UTILITIES
       ========================================================================== */

    function getChannelIconSvg(iconName) {
        switch (iconName) {
            case 'globe':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="2" y1="12" x2="22" y2="12"></line><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path></svg>';
            case 'whatsapp':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path></svg>';
            case 'instagram':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="2" width="20" height="20" rx="5" ry="5"></rect><path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"></path><line x1="17.5" y1="6.5" x2="17.51" y2="6.5"></line></svg>';
            case 'messenger':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 11.5a8.5 8.5 0 0 1-12.7 7.4L3 21l2.1-5.3A8.5 8.5 0 1 1 21 11.5z"></path><path d="M8 13l3-3 2 2 3-3-3 3-2-2-3 3z"></path></svg>';
            case 'telegram':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="22" y1="2" x2="11" y2="13"></line><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg>';
            case 'slack':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="13" y="2" width="3" height="8" rx="1.5"></rect><path d="M19 8.5a1.5 1.5 0 0 1-1.5 1.5H16V7a1.5 1.5 0 0 1 3 0v1.5z"></path><rect x="8" y="14" width="3" height="8" rx="1.5"></rect><path d="M5 15.5A1.5 1.5 0 0 1 6.5 14H8v3a1.5 1.5 0 0 1-3 0v-1.5z"></path></svg>';
            case 'mail':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>';
            default:
                return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle></svg>';
        }
    }

    /* ==========================================================================
       DYNAMIC LEAD CAPTURE FORMS MODULE
       ========================================================================== */

    let formFields = [];
    let formBotId = 0;
    let formId = null;
    let formExists = false;
    let formVersion = 1;
    let formSaving = false;
    const FORMS_AGENT_STORAGE_KEY = 'monkitx_forms_selected_bot_id';

    function initFormEvents() {
        const agentSel = document.getElementById('formsAgentSelect');
        if (agentSel) {
            agentSel.addEventListener('change', (e) => {
                const selectedId = parseInt(e.target.value || '0', 10);
                if (selectedId > 0) {
                    try { sessionStorage.setItem(FORMS_AGENT_STORAGE_KEY, String(selectedId)); } catch (_) {}
                    loadFormsConfig(selectedId);
                }
            });
        }

        const btnAdd = document.getElementById('btnAddFormField');
        if (btnAdd) {
            btnAdd.addEventListener('click', () => {
                const uniq = Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 5);
                formFields.push({
                    id: 'field_' + uniq,
                    name: 'custom_' + uniq,
                    label: 'New Question ' + (formFields.length + 1),
                    type: 'text',
                    required: false,
                    placeholder: '',
                    options: [],
                    sort_order: formFields.length + 1
                });
                renderFormFields();
                renderLiveFormPreview();
            });
        }

        const btnSaveDraft = document.getElementById('btnSaveFormDraft');
        if (btnSaveDraft) {
            btnSaveDraft.addEventListener('click', () => handleSaveOrPublishForm('draft'));
        }

        const btnPublish = document.getElementById('btnPublishForm');
        if (btnPublish) {
            btnPublish.addEventListener('click', () => handleSaveOrPublishForm('published'));
        }

        const btnDelete = document.getElementById('btnDeleteForm');
        if (btnDelete) {
            btnDelete.addEventListener('click', handleDeleteForm);
        }

        const btnVersions = document.getElementById('btnViewFormVersions');
        if (btnVersions) {
            btnVersions.addEventListener('click', openFormVersionsModal);
        }

        ['closeFormVersionsBtn', 'closeFormVersionsFooterBtn', 'formVersionsBackdrop'].forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener('click', () => {
                    const m = document.getElementById('formVersionsModal');
                    if (m) m.hidden = true;
                });
            }
        });

        ['formTitleInput', 'formDescInput', 'formSubmitBtnTextInput', 'formSuccessMsgInput'].forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener('input', renderLiveFormPreview);
            }
        });
    }

    async function loadFormsAgentsDropdown(desiredBotId = null) {
        const agentSel = document.getElementById('formsAgentSelect');
        if (!agentSel) return desiredBotId;
        try {
            let bots = Array.isArray(agentsListCache) ? agentsListCache : null;
            if (!bots || bots.length === 0) {
                const res = await fetch('/api/agents/');
                const data = await res.json();
                bots = data.agents || data.bots || data.data || [];
                if (res.ok && Array.isArray(bots) && bots.length > 0) {
                    agentsListCache = bots;
                }
            }
            if (!Array.isArray(bots) || bots.length === 0) {
                agentSel.innerHTML = '<option value="">No AI agents found</option>';
                return desiredBotId;
            }
            let storedId = 0;
            try { storedId = parseInt(sessionStorage.getItem(FORMS_AGENT_STORAGE_KEY) || '0', 10); } catch (_) {}
            const validIds = new Set(bots.map(b => Number(b.id)));
            const chosen = (desiredBotId && validIds.has(Number(desiredBotId)))
                ? Number(desiredBotId)
                : (storedId && validIds.has(storedId) ? storedId : (bots.find(b => b.status === 'active')?.id || bots[0].id));

            agentSel.innerHTML = bots.map(b =>
                `<option value="${Number(b.id)}" ${Number(b.id) === Number(chosen) ? 'selected' : ''}>${escapeHtml(b.name)} (${b.status === 'active' ? 'Active' : escapeHtml(b.status || 'Inactive')})</option>`
            ).join('');
            return Number(chosen);
        } catch (err) {
            console.error('Failed to load agents for forms:', err);
            return desiredBotId;
        }
    }

    async function loadFormsConfig(requestedBotId = null) {
        const errBanner = document.getElementById('formsLoadErrorBanner');
        const deleteBtn = document.getElementById('btnDeleteForm');
        if (errBanner) {
            errBanner.style.display = 'none';
            errBanner.textContent = '';
        }

        try {
            const resolvedBotId = await loadFormsAgentsDropdown(requestedBotId);
            const url = resolvedBotId && resolvedBotId > 0
                ? `/api/forms/index.php?bot_id=${encodeURIComponent(resolvedBotId)}`
                : '/api/forms/index.php';
            const res = await fetch(url);
            const data = await res.json();
            if (!res.ok || !data.success || !data.form) {
                throw new Error(data.error || `Failed to load lead capture form (HTTP ${res.status}).`);
            }

            const f = data.form;
            formId = f.id || null;
            formExists = Boolean(f.exists);
            formBotId = Number(f.bot_id || resolvedBotId || 0);
            formVersion = Number(f.version || 1);
            formFields = Array.isArray(f.fields) ? f.fields : [];

            if (formBotId > 0) {
                try { sessionStorage.setItem(FORMS_AGENT_STORAGE_KEY, String(formBotId)); } catch (_) {}
                const agentSel = document.getElementById('formsAgentSelect');
                if (agentSel) agentSel.value = String(formBotId);
            }

            const titleInput = document.getElementById('formTitleInput');
            const descInput = document.getElementById('formDescInput');
            const btnTextInput = document.getElementById('formSubmitBtnTextInput');
            const successInput = document.getElementById('formSuccessMsgInput');
            const badge = document.getElementById('formVersionBadge');

            if (titleInput) titleInput.value = f.title || 'Contact Us';
            if (descInput) descInput.value = f.description || '';
            if (btnTextInput) btnTextInput.value = f.submit_button_text || 'Submit';
            if (successInput) successInput.value = f.success_message || '';
            if (badge) {
                const statusLabel = f.status === 'published' ? 'Published' : (f.status === 'archived' ? 'Archived' : 'Draft');
                badge.textContent = `v${formVersion} (${statusLabel})`;
                badge.className = `status-pill ${f.status === 'published' ? 'status-active' : 'status-setup'}`;
            }
            if (deleteBtn) {
                deleteBtn.style.display = formExists ? 'inline-block' : 'none';
            }

            renderFormFields();
            renderLiveFormPreview();
        } catch (err) {
            console.error('Failed to load forms config:', err);
            if (errBanner) {
                errBanner.textContent = err.message || 'Unable to load lead capture form configuration.';
                errBanner.style.display = 'block';
            }
            showToast(err.message || 'Failed to load lead capture form.', 'error');
        }
    }

    function renderFormFields() {
        const container = document.getElementById('formFieldsContainer');
        if (!container) return;

        if (formFields.length === 0) {
            container.innerHTML = '<div style="color: #6b7280; font-size: 13px; padding: 12px; background: #f9fafb; border-radius: 8px;">No fields defined. Click "+ Add Field" above.</div>';
            return;
        }

        container.innerHTML = formFields.map((field, idx) => `
            <div class="form-field-item" data-index="${idx}" style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                    <span style="font-weight: 700; font-size: 13px; color: #1e293b;">Field #${idx + 1}</span>
                    <div style="display: flex; gap: 6px;">
                        ${idx > 0 ? `<button type="button" class="btn-move-field secondary-button" data-dir="up" data-index="${idx}" style="padding: 2px 6px; font-size: 11px;">▲</button>` : ''}
                        ${idx < formFields.length - 1 ? `<button type="button" class="btn-move-field secondary-button" data-dir="down" data-index="${idx}" style="padding: 2px 6px; font-size: 11px;">▼</button>` : ''}
                        <button type="button" class="btn-delete-field danger-button" data-index="${idx}" style="padding: 2px 8px; font-size: 11px;">Remove</button>
                    </div>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 8px;">
                    <div>
                        <label style="display: block; font-size: 11px; font-weight: 600; color: #475569; margin-bottom: 2px;">Label</label>
                        <input type="text" class="field-label-input channels-input" data-index="${idx}" value="${escapeHtml(field.label || '')}" style="width: 100%; padding: 6px 10px; font-size: 12px;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 11px; font-weight: 600; color: #475569; margin-bottom: 2px;">Field Type</label>
                        <select class="field-type-select channels-select" data-index="${idx}" style="width: 100%; padding: 6px 10px; font-size: 12px;">
                            <option value="text" ${field.type === 'text' ? 'selected' : ''}>Text</option>
                            <option value="email" ${field.type === 'email' ? 'selected' : ''}>Email</option>
                            <option value="phone" ${field.type === 'phone' ? 'selected' : ''}>Phone</option>
                            <option value="dropdown" ${field.type === 'dropdown' ? 'selected' : ''}>Dropdown Menu</option>
                            <option value="radio" ${field.type === 'radio' ? 'selected' : ''}>Radio Buttons</option>
                            <option value="checkbox" ${field.type === 'checkbox' ? 'selected' : ''}>Checkbox</option>
                            <option value="consent" ${field.type === 'consent' ? 'selected' : ''}>Consent / Agreement</option>
                        </select>
                    </div>
                </div>
                ${['dropdown', 'radio'].includes(field.type) ? `
                    <div style="margin-bottom: 8px;">
                        <label style="display: block; font-size: 11px; font-weight: 600; color: #475569; margin-bottom: 2px;">Options (comma-separated)</label>
                        <input type="text" class="field-options-input channels-input" data-index="${idx}" value="${escapeHtml((field.options || []).join(', '))}" placeholder="e.g. Sales, Support, Billing" style="width: 100%; padding: 6px 10px; font-size: 12px;">
                    </div>
                ` : ''}
                <div style="display: flex; align-items: center; gap: 8px;">
                    <label style="font-size: 12px; color: #475569; display: flex; align-items: center; gap: 6px; cursor: pointer;">
                        <input type="checkbox" class="field-required-checkbox" data-index="${idx}" ${field.required ? 'checked' : ''}>
                        Required field
                    </label>
                </div>
            </div>
        `).join('');

        // Wire event listeners on inputs
        container.querySelectorAll('.field-label-input').forEach(input => {
            input.addEventListener('input', (e) => {
                const idx = Number(e.target.dataset.index);
                if (formFields[idx]) {
                    formFields[idx].label = e.target.value;
                    renderLiveFormPreview();
                }
            });
        });

        container.querySelectorAll('.field-type-select').forEach(sel => {
            sel.addEventListener('change', (e) => {
                const idx = Number(e.target.dataset.index);
                if (formFields[idx]) {
                    formFields[idx].type = e.target.value;
                    renderFormFields();
                    renderLiveFormPreview();
                }
            });
        });

        container.querySelectorAll('.field-options-input').forEach(input => {
            input.addEventListener('input', (e) => {
                const idx = Number(e.target.dataset.index);
                if (formFields[idx]) {
                    formFields[idx].options = e.target.value.split(',').map(s => s.trim()).filter(Boolean);
                    renderLiveFormPreview();
                }
            });
        });

        container.querySelectorAll('.field-required-checkbox').forEach(cb => {
            cb.addEventListener('change', (e) => {
                const idx = Number(e.target.dataset.index);
                if (formFields[idx]) {
                    formFields[idx].required = e.target.checked;
                    renderLiveFormPreview();
                }
            });
        });

        container.querySelectorAll('.btn-delete-field').forEach(btn => {
            btn.addEventListener('click', (e) => {
                const idx = Number(e.target.dataset.index);
                formFields.splice(idx, 1);
                renderFormFields();
                renderLiveFormPreview();
            });
        });

        container.querySelectorAll('.btn-move-field').forEach(btn => {
            btn.addEventListener('click', (e) => {
                const idx = Number(e.target.dataset.index);
                const dir = e.target.dataset.dir;
                const targetIdx = dir === 'up' ? idx - 1 : idx + 1;
                if (targetIdx >= 0 && targetIdx < formFields.length) {
                    const temp = formFields[idx];
                    formFields[idx] = formFields[targetIdx];
                    formFields[targetIdx] = temp;
                    renderFormFields();
                    renderLiveFormPreview();
                }
            });
        });
    }

    function renderLiveFormPreview() {
        const titleEl = document.getElementById('previewFormTitle');
        const descEl = document.getElementById('previewFormDesc');
        const submitBtnEl = document.getElementById('previewSubmitBtn');
        const container = document.getElementById('previewFormFieldsContainer');

        const titleVal = document.getElementById('formTitleInput')?.value || 'Contact Us';
        const descVal = document.getElementById('formDescInput')?.value || '';
        const btnVal = document.getElementById('formSubmitBtnTextInput')?.value || 'Submit';

        if (titleEl) titleEl.textContent = titleVal;
        if (descEl) descEl.textContent = descVal;
        if (submitBtnEl) submitBtnEl.textContent = btnVal;

        if (!container) return;

        container.innerHTML = formFields.map(f => {
            const reqStar = f.required ? '<span style="color:#ef4444;"> *</span>' : '';
            if (f.type === 'dropdown') {
                const opts = (f.options || []).map(o => `<option value="${escapeHtml(o)}">${escapeHtml(o)}</option>`).join('');
                return `
                    <div>
                        <label style="display:block; font-size:12px; font-weight:600; color:#374151; margin-bottom:4px;">${escapeHtml(f.label)}${reqStar}</label>
                        <select style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:12px;">${opts || '<option>Select an option</option>'}</select>
                    </div>
                `;
            }
            if (f.type === 'consent') {
                return `
                    <div style="display:flex; align-items:flex-start; gap:8px;">
                        <input type="checkbox" style="margin-top:2px;">
                        <label style="font-size:12px; color:#475569; line-height:1.4;">${escapeHtml(f.label)}${reqStar}</label>
                    </div>
                `;
            }
            if (f.type === 'radio') {
                const radios = (f.options || []).map(o => `
                    <label style="font-size:12px; color:#475569; display:inline-flex; align-items:center; gap:4px; margin-right:10px;">
                        <input type="radio" name="${escapeHtml(f.name)}" value="${escapeHtml(o)}"> ${escapeHtml(o)}
                    </label>
                `).join('');
                return `
                    <div>
                        <label style="display:block; font-size:12px; font-weight:600; color:#374151; margin-bottom:4px;">${escapeHtml(f.label)}${reqStar}</label>
                        <div>${radios}</div>
                    </div>
                `;
            }
            return `
                <div>
                    <label style="display:block; font-size:12px; font-weight:600; color:#374151; margin-bottom:4px;">${escapeHtml(f.label)}${reqStar}</label>
                    <input type="${f.type === 'email' ? 'email' : (f.type === 'phone' ? 'tel' : 'text')}" placeholder="${escapeHtml(f.placeholder || '')}" style="width:100%; padding:8px 10px; border:1px solid #d1d5db; border-radius:6px; font-size:12px;">
                </div>
            `;
        }).join('');
    }

    async function handleSaveOrPublishForm(targetStatus = 'published') {
        if (formSaving) return;
        const btnPublish = document.getElementById('btnPublishForm');
        const btnDraft = document.getElementById('btnSaveFormDraft');
        const activeBotId = parseInt(document.getElementById('formsAgentSelect')?.value || String(formBotId || 0), 10);

        if (!activeBotId) {
            showToast('Please select an AI agent first.', 'error');
            return;
        }

        formSaving = true;
        try {
            if (btnPublish) {
                btnPublish.disabled = true;
                if (targetStatus === 'published') btnPublish.textContent = 'Publishing...';
            }
            if (btnDraft) {
                btnDraft.disabled = true;
                if (targetStatus === 'draft') btnDraft.textContent = 'Saving...';
            }

            const payload = {
                bot_id: activeBotId,
                title: document.getElementById('formTitleInput')?.value || 'Contact Us',
                description: document.getElementById('formDescInput')?.value || '',
                submit_button_text: document.getElementById('formSubmitBtnTextInput')?.value || 'Submit',
                success_message: document.getElementById('formSuccessMsgInput')?.value || 'Thank you! We will get in touch shortly.',
                status: targetStatus,
                fields: formFields
            };
            if (formExists && formId) {
                payload.form_id = Number(formId);
            }

            const res = await fetch('/api/forms/save.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });

            const data = await res.json();
            if (res.ok && data.success) {
                formId = data.form_id || formId;
                formExists = true;
                formBotId = Number(data.bot_id || activeBotId);
                formVersion = Number(data.version || formVersion);
                const deleteBtn = document.getElementById('btnDeleteForm');
                if (deleteBtn) deleteBtn.style.display = 'inline-block';
                const badge = document.getElementById('formVersionBadge');
                if (badge) {
                    const lbl = data.status === 'published' ? 'Published' : 'Draft';
                    badge.textContent = `v${formVersion} (${lbl})`;
                    badge.className = `status-pill ${data.status === 'published' ? 'status-active' : 'status-setup'}`;
                }
                showToast(
                    targetStatus === 'published'
                        ? `Form published! Version ${formVersion} is now live on this agent's widget.`
                        : 'Lead capture form draft saved.',
                    'success'
                );
            } else {
                showToast(data.error || 'Failed to save form.', 'error');
            }
        } catch (err) {
            showToast('Network error while saving form.', 'error');
        } finally {
            formSaving = false;
            if (btnPublish) {
                btnPublish.disabled = false;
                btnPublish.textContent = 'Publish Changes';
            }
            if (btnDraft) {
                btnDraft.disabled = false;
                btnDraft.textContent = 'Save Draft';
            }
        }
    }

    async function handleDeleteForm() {
        const activeBotId = parseInt(document.getElementById('formsAgentSelect')?.value || String(formBotId || 0), 10);
        if (!activeBotId || !formExists) return;
        if (!window.confirm('Delete this custom Lead Capture Form for the selected agent? Historical leads remain preserved in CRM, and the widget will revert to the default contact form.')) {
            return;
        }
        try {
            const res = await fetch('/api/forms/index.php', {
                method: 'DELETE',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ bot_id: activeBotId, form_id: formId })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Failed to delete form.');
            }
            showToast('Lead capture form deleted.', 'success');
            await loadFormsConfig(activeBotId);
        } catch (err) {
            showToast(err.message || 'Failed to delete form.', 'error');
        }
    }

    async function openFormVersionsModal() {
        const modal = document.getElementById('formVersionsModal');
        const listEl = document.getElementById('formVersionsList');
        const subEl = document.getElementById('formVersionsSubtitle');
        if (!modal || !listEl) return;

        const activeBotId = parseInt(document.getElementById('formsAgentSelect')?.value || String(formBotId || 0), 10);
        modal.hidden = false;
        if (subEl) subEl.textContent = 'Loading version history...';
        listEl.innerHTML = '';

        if (!formExists || !activeBotId) {
            if (subEl) subEl.textContent = 'No published versions yet for this agent. Publish changes to create v1.';
            return;
        }

        try {
            const res = await fetch(`/api/forms/versions.php?bot_id=${encodeURIComponent(activeBotId)}`);
            const data = await res.json();
            if (res.status === 404) {
                if (subEl) subEl.textContent = 'No published versions recorded yet.';
                return;
            }
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Failed to fetch version history.');
            }

            const versions = Array.isArray(data.versions) ? data.versions : [];
            if (subEl) {
                subEl.textContent = `${data.form?.title || 'Lead Form'} — Current: v${data.form?.current_version || 1} (${data.form?.status || 'draft'})`;
            }
            if (versions.length === 0) {
                listEl.innerHTML = '<div style="padding:12px; background:#f9fafb; border-radius:8px; color:#6b7280; font-size:13px;">No published snapshots found yet. Click "Publish Changes" to record a version.</div>';
                return;
            }

            listEl.innerHTML = versions.map(v => {
                const fields = Array.isArray(v.fields_schema) ? v.fields_schema : [];
                const fieldSummary = fields.map(f => escapeHtml(f.label || f.name)).join(', ');
                return `
                    <div style="border:1px solid #e5e7eb; border-radius:8px; padding:12px; background:#f9fafb;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                            <strong style="font-size:13px; color:#111827;">Version v${Number(v.version)}</strong>
                            <span style="font-size:11px; color:#6b7280;">${formatDateTime(v.created_at)}</span>
                        </div>
                        <div style="font-size:12px; color:#374151; margin-bottom:4px;"><strong>Fields (${fields.length}):</strong> ${fieldSummary || 'None'}</div>
                        <div style="font-size:12px; color:#6b7280;">Button: "${escapeHtml(v.submit_button_text || '')}"</div>
                    </div>
                `;
            }).join('');
        } catch (err) {
            if (subEl) subEl.textContent = '';
            listEl.innerHTML = `<div style="padding:12px; background:#fef2f2; border:1px solid #fecaca; border-radius:8px; color:#991b1b; font-size:13px;">${escapeHtml(err.message || 'Unable to load versions.')}</div>`;
        }
    }

    function showToast(message, type = 'info') {
        const container = document.getElementById('toastContainer');
        if (!container) return;

        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.textContent = message;

        container.appendChild(toast);

        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(12px)';
            toast.style.transition = 'all 0.2s ease-out';
            setTimeout(() => toast.remove(), 250);
        }, 3000);
    }

    function formatDateTime(str) {
        if (!str) return '—';
        const raw = String(str).trim();
        let iso = raw.includes('T') ? raw : raw.replace(' ', 'T');
        if (!/(Z|[+-]\d{2}:?\d{2})$/i.test(iso)) {
            iso += 'Z';
        }
        const date = new Date(iso);
        if (Number.isNaN(date.getTime())) return escapeHtml(str);

        return date.toLocaleString('en-IN', {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    }

    function escapeHtml(value) {
        return String(value ?? '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');
    }

})();
