/**
 * Channels Module Frontend
 * Monk IT X AI Platform
 */

(() => {
    'use strict';

    // Application state
    let activeTab = 'overview';
    let channelsData = null;
    let currentWidgetData = null;
    let isPreviewOpen = true;

    document.addEventListener('DOMContentLoaded', () => {
        initTabs();
        initWidgetFormEvents();
        initModals();
        loadChannelsOverview();
    });

    /* ==========================================================================
       TAB SWITCHING
       ========================================================================== */

    function initTabs() {
        const tabOverviewBtn = document.getElementById('tabOverviewBtn');
        const tabWidgetBtn = document.getElementById('tabWidgetBtn');
        const overviewSection = document.getElementById('channelsOverviewSection');
        const widgetSection = document.getElementById('widgetConfigSection');

        if (tabOverviewBtn && tabWidgetBtn) {
            tabOverviewBtn.addEventListener('click', () => {
                switchToTab('overview');
            });

            tabWidgetBtn.addEventListener('click', () => {
                switchToTab('widget');
            });
        }
    }

    function switchToTab(tab) {
        activeTab = tab;
        const tabOverviewBtn = document.getElementById('tabOverviewBtn');
        const tabWidgetBtn = document.getElementById('tabWidgetBtn');
        const overviewSection = document.getElementById('channelsOverviewSection');
        const widgetSection = document.getElementById('widgetConfigSection');

        if (tab === 'overview') {
            tabOverviewBtn?.classList.add('active');
            tabWidgetBtn?.classList.remove('active');
            if (overviewSection) overviewSection.hidden = false;
            if (widgetSection) widgetSection.hidden = true;
            loadChannelsOverview();
        } else {
            tabWidgetBtn?.classList.add('active');
            tabOverviewBtn?.classList.remove('active');
            if (overviewSection) overviewSection.hidden = true;
            if (widgetSection) widgetSection.hidden = false;
            loadWidgetConfig();
        }
    }

    /* ==========================================================================
       CHANNELS OVERVIEW
       ========================================================================== */

    async function loadChannelsOverview() {
        const loading = document.getElementById('channelsLoading');
        const grid = document.getElementById('channelsGrid');

        if (loading) loading.hidden = false;
        if (grid) grid.hidden = true;

        try {
            const response = await fetch('/api/channels/');
            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to load channels.');
            }

            channelsData = data;
            renderSummaryCards(data.summary);
            renderChannelsGrid(data.channels);

        } catch (err) {
            console.error('Channels load error:', err);
            showToast(err.message || 'Error loading channels', 'error');
        } finally {
            if (loading) loading.hidden = true;
            if (grid) grid.hidden = false;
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
            const statusClass = channel.status === 'active' ? 'status-active' : (channel.status === 'setup_required' ? 'status-setup' : 'status-coming-soon');
            const statusLabel = channel.status === 'active' ? 'Active' : (channel.status === 'setup_required' ? 'Setup Required' : 'Coming Soon');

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
            } else if (channel.id === 'whatsapp' || channel.id === 'telegram') {
                if (channel.status === 'active') {
                    metaHtml = `
                        <div class="channel-card-meta">
                            <div class="channel-card-meta-item">
                                <span>Status:</span> <strong style="color:#059669;">Connected & Active</strong>
                            </div>
                            <div class="channel-card-meta-item">
                                <span>Last Activity:</span> <strong>${channel.last_activity_at ? formatDateTime(channel.last_activity_at) : 'Active'}</strong>
                            </div>
                        </div>
                    `;
                } else {
                    metaHtml = `
                        <div class="channel-card-meta">
                            <div class="channel-card-meta-item" style="color:#f59e0b;">
                                <span>Status:</span> <em>Setup Required</em>
                            </div>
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
            } else if (channel.id === 'whatsapp' || channel.id === 'telegram') {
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

    async function loadWidgetConfig(botId = null) {
        const loading = document.getElementById('widgetLoading');
        const workbench = document.getElementById('widgetWorkbench');

        if (loading) loading.hidden = false;
        if (workbench) workbench.style.opacity = '0.5';

        try {
            const url = botId ? `/api/channels/widget/?bot_id=${encodeURIComponent(botId)}` : '/api/channels/widget/';
            const response = await fetch(url);
            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to load widget configuration.');
            }

            currentWidgetData = data;
            populateAgentDropdown(data.available_bots, data.selected_bot?.id);
            populateWidgetForm(data);
            updateLivePreview();

        } catch (err) {
            console.error('Widget load error:', err);
            showToast(err.message || 'Error loading widget settings', 'error');
        } finally {
            if (loading) loading.hidden = true;
            if (workbench) workbench.style.opacity = '1';
        }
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

        // Form Fields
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
        if (!confirm('Are you sure you want to remove this authorized domain?')) return;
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
            loadWidgetConfig(botId);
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
                    loadWidgetConfig(botId);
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
    }

    async function handleWidgetSettingsSubmit(e) {
        e.preventDefault();
        const submitBtn = document.getElementById('saveWidgetBtn');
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

        const payload = {
            bot_id: botId,
            enabled,
            agent_name: agentName,
            primary_color: primaryColor,
            position,
            launcher_text: launcherText,
            greeting_message: greetingMessage
        };

        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<span class="spinner" style="width:14px; height:14px; border-width:2px; display:inline-block; vertical-align:middle; margin-right:6px;"></span> Saving...';
        }

        try {
            const response = await fetch('/api/channels/widget/update/', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to update widget settings.');
            }

            showToast('Widget settings saved successfully!', 'success');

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
                submitBtn.textContent = 'Save Changes';
            }
        }
    }

    /* ==========================================================================
       MODALS & REGENERATE KEY
       ========================================================================== */

    let channelConfigsCache = {};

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

        if (saveBtn) saveBtn.addEventListener('click', handleSaveChannelConfig);
        if (disconnectBtn) disconnectBtn.addEventListener('click', handleDisconnectChannel);
    }

    async function openChannelConfigModal(channelId) {
        const modal = document.getElementById('channelConfigModal');
        const titleEl = document.getElementById('channelModalTitle');
        const typeInput = document.getElementById('channelConfigType');
        const botSelect = document.getElementById('channelBotSelect');
        const waFields = document.getElementById('whatsappFields');
        const tgFields = document.getElementById('telegramFields');
        const disconnectBtn = document.getElementById('disconnectChannelBtn');

        if (!modal) return;

        typeInput.value = channelId;

        // Fetch configurations and agents concurrently
        try {
            const [configsRes, agentsRes] = await Promise.all([
                fetch('/api/channels/config.php'),
                fetch('/api/agents/')
            ]);

            const configsData = await configsRes.json();
            const agentsData = await agentsRes.json();

            channelConfigsCache = configsData.configurations || {};
            const availableBots = agentsData.data || [];

            // Populate bot dropdown
            botSelect.innerHTML = '<option value="">Select an agent...</option>' +
                availableBots.map(b => `<option value="${b.id}">${escapeHtml(b.name)} (${escapeHtml(b.status)})</option>`).join('');

            const currentConfig = channelConfigsCache[channelId];

            if (channelId === 'whatsapp') {
                titleEl.textContent = 'Configure WhatsApp Business (Cloud API)';
                if (waFields) waFields.style.display = 'block';
                if (tgFields) tgFields.style.display = 'none';

                const waUrl = document.getElementById('waWebhookUrl');
                if (waUrl) waUrl.value = `${window.location.origin}/api/channels/whatsapp/webhook.php`;

                if (currentConfig) {
                    botSelect.value = currentConfig.bot_id;
                    document.getElementById('waPhoneId').value = currentConfig.credentials?.phone_number_id || '';
                    document.getElementById('waAccessToken').value = '';
                    document.getElementById('waAccessToken').placeholder = currentConfig.credentials?.access_token_masked || 'Configured (enter new token to update)';
                    document.getElementById('waVerifyToken').value = currentConfig.credentials?.verify_token || currentConfig.webhook_secret || '';
                    if (disconnectBtn) disconnectBtn.style.display = 'inline-block';
                } else {
                    document.getElementById('waPhoneId').value = '';
                    document.getElementById('waAccessToken').value = '';
                    document.getElementById('waAccessToken').placeholder = 'System User or Permanent Access Token';
                    document.getElementById('waVerifyToken').value = 'monkitx_' + Math.random().toString(36).substring(2, 10);
                    if (disconnectBtn) disconnectBtn.style.display = 'none';
                }
            } else if (channelId === 'telegram') {
                titleEl.textContent = 'Configure Telegram Bot';
                if (waFields) waFields.style.display = 'none';
                if (tgFields) tgFields.style.display = 'block';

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
            }

            modal.hidden = false;

        } catch (err) {
            console.error('Error opening channel modal:', err);
            showToast('Failed to load channel configurations.', 'error');
        }
    }

    async function handleSaveChannelConfig() {
        const channelType = document.getElementById('channelConfigType')?.value;
        const botId = parseInt(document.getElementById('channelBotSelect')?.value || '0', 10);
        const saveBtn = document.getElementById('saveChannelConfigBtn');
        const modal = document.getElementById('channelConfigModal');

        if (!botId) {
            showToast('Please select a bot for this channel.', 'error');
            return;
        }

        const existingConfig = channelConfigsCache[channelType];
        const credentials = {};

        if (channelType === 'whatsapp') {
            const phoneId = document.getElementById('waPhoneId')?.value.trim();
            const token = document.getElementById('waAccessToken')?.value.trim();
            const verifyToken = document.getElementById('waVerifyToken')?.value.trim();

            if (!phoneId) {
                showToast('Meta Phone Number ID is required.', 'error');
                return;
            }
            if (!token && !existingConfig) {
                showToast('Meta Graph API Access Token is required.', 'error');
                return;
            }

            credentials.phone_number_id = phoneId;
            credentials.verify_token = verifyToken;
            if (token) {
                credentials.access_token = token;
            }
        } else if (channelType === 'telegram') {
            const botToken = document.getElementById('tgBotToken')?.value.trim();
            if (!botToken && !existingConfig) {
                showToast('Telegram Bot Token is required.', 'error');
                return;
            }
            if (botToken) {
                credentials.bot_token = botToken;
            }
        }

        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.textContent = 'Saving...';
        }

        try {
            const response = await fetch('/api/channels/config.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    channel_type: channelType,
                    bot_id: botId,
                    credentials: credentials
                })
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to save channel integration.');
            }

            showToast(data.message || 'Channel configured successfully!', 'success');
            if (modal) modal.hidden = true;
            loadChannelsOverview();

        } catch (err) {
            console.error('Save channel config error:', err);
            showToast(err.message || 'Failed to save configuration.', 'error');
        } finally {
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

        if (!confirm(`Are you sure you want to disconnect ${channelType}? Incoming messages will no longer be answered.`)) {
            return;
        }

        if (disconnectBtn) {
            disconnectBtn.disabled = true;
            disconnectBtn.textContent = 'Disconnecting...';
        }

        try {
            const response = await fetch('/api/channels/config.php', {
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
            loadChannelsOverview();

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
        const date = new Date(str.replace(' ', 'T'));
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
