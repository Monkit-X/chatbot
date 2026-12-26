(() => {
    'use strict';

    if (window.__monkIntegrationsBooted) {
        return;
    }
    window.__monkIntegrationsBooted = true;

    const INTEGRATIONS_TTL_MS = 60000;

    // State
    let currentTab = 'overview';
    let integrationsData = null;
    let webhooksList = [];
    let tokensList = [];
    let logsList = [];
    let webhooksLoaded = false;
    let tokensLoaded = false;
    let logsLoaded = false;
    let lastLogsStatus = null;

    let overviewReqSeq = 0;
    let webhooksReqSeq = 0;
    let tokensReqSeq = 0;
    let logsReqSeq = 0;
    let overviewAbort = null;
    let webhooksAbort = null;
    let tokensAbort = null;
    let logsAbort = null;

    window.addEventListener('pagehide', () => {
        if (overviewAbort) overviewAbort.abort();
        if (webhooksAbort) webhooksAbort.abort();
        if (tokensAbort) tokensAbort.abort();
        if (logsAbort) logsAbort.abort();
    });

    // DOM Elements
    const statActiveWebhooks = document.getElementById('statActiveWebhooks');
    const statTotalWebhooks = document.getElementById('statTotalWebhooks');
    const statActiveTokens = document.getElementById('statActiveTokens');
    const statTotalTokens = document.getElementById('statTotalTokens');
    const statSuccessRate = document.getElementById('statSuccessRate');
    const statDeliveryCount = document.getElementById('statDeliveryCount');
    const statLastDelivery = document.getElementById('statLastDelivery');

    const badgeWebhooksCount = document.getElementById('badgeWebhooksCount');
    const badgeTokensCount = document.getElementById('badgeTokensCount');

    const integrationsGrid = document.getElementById('integrationsGrid');
    const webhooksTableBody = document.getElementById('webhooksTableBody');
    const tokensTableBody = document.getElementById('tokensTableBody');
    const logsTableBody = document.getElementById('logsTableBody');

    const integrationSearch = document.getElementById('integrationSearch');
    const integrationCategoryFilter = document.getElementById('integrationCategoryFilter');
    const logStatusFilter = document.getElementById('logStatusFilter');
    const btnRefreshLogs = document.getElementById('btnRefreshLogs');

    const btnOpenDocs = document.getElementById('btnOpenDocs');
    const btnNewWebhookHeader = document.getElementById('btnNewWebhookHeader');
    const btnNewTokenHeader = document.getElementById('btnNewTokenHeader');
    const btnCreateWebhook = document.getElementById('btnCreateWebhook');
    const btnCreateToken = document.getElementById('btnCreateToken');

    // Modals
    const modalWebhook = document.getElementById('modalWebhook');
    const formWebhook = document.getElementById('formWebhook');
    const modalWebhookTitle = document.getElementById('modalWebhookTitle');
    const webhookEditId = document.getElementById('webhookEditId');
    const webhookName = document.getElementById('webhookName');
    const webhookUrl = document.getElementById('webhookUrl');
    const webhookStatusToggle = document.getElementById('webhookStatusToggle');
    const webhookStatusLabel = document.getElementById('webhookStatusLabel');

    const modalToken = document.getElementById('modalToken');
    const formToken = document.getElementById('formToken');
    const tokenName = document.getElementById('tokenName');

    const modalSecretReveal = document.getElementById('modalSecretReveal');
    const revealModalTitle = document.getElementById('revealModalTitle');
    const revealModalWarning = document.getElementById('revealModalWarning');
    const revealedSecretValue = document.getElementById('revealedSecretValue');
    const btnCopyRevealedSecret = document.getElementById('btnCopyRevealedSecret');

    const modalTestResult = document.getElementById('modalTestResult');
    const testModalHeaderTitle = document.getElementById('testModalHeaderTitle');
    const testResultSummary = document.getElementById('testResultSummary');
    const testResponseBody = document.getElementById('testResponseBody');
    const testPayloadJson = document.getElementById('testPayloadJson');

    const modalDocs = document.getElementById('modalDocs');
    const toastContainer = document.getElementById('toastContainer');

    /* ==========================================================================
       TOAST HELPER
       ========================================================================== */
    function showToast(message, type = 'success') {
        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.textContent = message;
        toastContainer.appendChild(toast);
        setTimeout(() => {
            toast.remove();
        }, 3500);
    }

    /* ==========================================================================
       MODAL CONTROLS
       ========================================================================== */
    function openModal(modalEl) {
        if (modalEl) modalEl.classList.remove('hidden');
    }

    function closeModal(modalEl) {
        if (modalEl) modalEl.classList.add('hidden');
    }

    document.querySelectorAll('.btn-close-modal, [data-modal]').forEach(btn => {
        btn.addEventListener('click', () => {
            const modalId = btn.getAttribute('data-modal');
            if (modalId) {
                const target = document.getElementById(modalId);
                closeModal(target);
            }
        });
    });

    // Close on backdrop click
    document.querySelectorAll('.modal-overlay').forEach(overlay => {
        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) {
                closeModal(overlay);
            }
        });
    });

    /* ==========================================================================
       TAB SWITCHING
       ========================================================================== */
    function switchTab(tabId) {
        if (tabId === 'api_tokens') tabId = 'tokens';
        currentTab = tabId;
        document.querySelectorAll('.tab-btn').forEach(btn => {
            const isMatch = btn.getAttribute('data-tab') === tabId;
            btn.classList.toggle('active', isMatch);
        });

        document.querySelectorAll('.tab-panel').forEach(panel => {
            panel.classList.toggle('active', panel.id === `tabPanel${capitalize(tabId)}`);
        });

        if (tabId === 'webhooks' && !webhooksLoaded) loadWebhooks();
        else if (tabId === 'tokens' && !tokensLoaded) loadTokens();
        else if (tabId === 'logs' && (!logsLoaded || lastLogsStatus !== (logStatusFilter?.value || 'all'))) loadLogs();
    }

    function capitalize(str) {
        return str.charAt(0).toUpperCase() + str.slice(1);
    }

    document.querySelectorAll('.tab-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const targetTab = btn.getAttribute('data-tab');
            if (targetTab) switchTab(targetTab);
        });
    });

    async function getIntegrationsScopeKey() {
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

    function invalidateIntegrationsOverviewCache(invalidateTabs = {}) {
        if (window.__saasCache && window.__saasCache.KEYS) {
            window.__saasCache.invalidateKey(window.__saasCache.KEYS.INTEGRATIONS);
        }
        if (invalidateTabs.webhooks) webhooksLoaded = false;
        if (invalidateTabs.tokens) tokensLoaded = false;
        if (invalidateTabs.logs) logsLoaded = false;
    }

    /* ==========================================================================
       LOAD OVERVIEW & SUMMARY
       ========================================================================== */
    async function loadOverview(forceRefresh = false) {
        const seq = ++overviewReqSeq;
        if (overviewAbort) overviewAbort.abort();
        overviewAbort = new AbortController();

        try {
            const scopeKey = await getIntegrationsScopeKey();
            if (!forceRefresh && scopeKey && window.__saasCache && window.__saasCache.KEYS) {
                const cached = window.__saasCache.read(window.__saasCache.KEYS.INTEGRATIONS, INTEGRATIONS_TTL_MS, scopeKey);
                if (cached && cached.success && Array.isArray(cached.integrations)) {
                    integrationsData = cached;
                    renderKPIs(cached.summary);
                    renderIntegrationsCatalog(cached.integrations);
                    return;
                }
            }

            if (integrationsGrid && !integrationsData) {
                integrationsGrid.innerHTML = `<div style="grid-column: 1 / -1; text-align: center; padding: 36px; color: #6b7280; font-size: 14px;">Loading integrations...</div>`;
            }

            const res = await fetch('/api/integrations/', {
                signal: overviewAbort.signal,
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            if (seq !== overviewReqSeq) return;
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const data = await res.json();
            if (seq !== overviewReqSeq) return;
            if (!data.success) throw new Error(data.error || 'Failed to load');

            integrationsData = data;
            if (scopeKey && window.__saasCache && window.__saasCache.KEYS) {
                window.__saasCache.write(window.__saasCache.KEYS.INTEGRATIONS, data, scopeKey);
            }
            renderKPIs(data.summary);
            renderIntegrationsCatalog(data.integrations);
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (seq !== overviewReqSeq) return;
            console.error('Failed to load integrations:', err);
            showToast('Failed to load integrations overview.', 'error');
            if (integrationsGrid && !integrationsData) {
                integrationsGrid.innerHTML = `
                    <div class="empty-state" style="grid-column: 1 / -1; text-align: center; padding: 36px; background: #fff; border-radius: 12px; border: 1px solid #fecaca;">
                        <p style="color: #991b1b; font-size: 14px; margin: 0 0 12px;">Unable to load integrations catalog right now.</p>
                        <button type="button" class="btn btn-secondary btn-sm" id="btnRetryIntegrationsLoad">Retry</button>
                    </div>
                `;
                document.getElementById('btnRetryIntegrationsLoad')?.addEventListener('click', () => loadOverview(true));
            }
        }
    }

    function renderKPIs(summary) {
        if (!summary) return;
        statActiveWebhooks.textContent = summary.active_webhooks || 0;
        statTotalWebhooks.textContent = `of ${summary.total_webhooks || 0} configured`;
        badgeWebhooksCount.textContent = summary.total_webhooks || 0;

        statActiveTokens.textContent = summary.active_tokens || 0;
        statTotalTokens.textContent = `active key${summary.active_tokens === 1 ? '' : 's'}`;
        badgeTokensCount.textContent = summary.total_tokens || 0;

        statSuccessRate.textContent = `${summary.success_rate || 100}%`;
        statDeliveryCount.textContent = `${summary.total_deliveries || 0} total deliveries`;

        if (summary.last_delivery_at) {
            statLastDelivery.textContent = new Date(summary.last_delivery_at).toLocaleString([], {
                month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit'
            });
        } else {
            statLastDelivery.textContent = 'Never';
        }
    }

    function renderIntegrationsCatalog(list) {
        if (!list || !integrationsGrid) return;
        const searchTerm = (integrationSearch.value || '').toLowerCase().trim();
        const selectedCategory = integrationCategoryFilter.value;

        const filtered = list.filter(item => {
            const matchesSearch = item.name.toLowerCase().includes(searchTerm) ||
                                  item.description.toLowerCase().includes(searchTerm);
            const matchesCategory = selectedCategory === 'all' || item.category === selectedCategory;
            return matchesSearch && matchesCategory;
        });

        if (filtered.length === 0) {
            integrationsGrid.innerHTML = `
                <div class="empty-state" style="grid-column: 1 / -1; text-align: center; padding: 40px; background: #fff; border-radius: 12px; border: 1px solid #e5e7eb;">
                    <p style="color: #6b7280; font-size: 14px; margin: 0;">No integrations found matching your search.</p>
                </div>
            `;
            return;
        }

        integrationsGrid.innerHTML = filtered.map(item => `
            <div class="integration-card" data-id="${item.id}">
                <div>
                    <div class="card-top">
                        <div class="card-icon-brand">
                            ${getIntegrationIcon(item.icon)}
                        </div>
                        <span class="card-badge badge-${item.status}">
                            ${formatStatus(item.status)}
                        </span>
                    </div>
                    <div class="card-info" style="margin-top: 14px;">
                        <span class="card-category">${escapeHtml(item.category)}</span>
                        <h3 class="card-title">${escapeHtml(item.name)}</h3>
                        <p class="card-desc">${escapeHtml(item.description)}</p>
                    </div>
                </div>
                <div class="card-footer">
                    <span class="card-meta">
                        ${item.connected_count > 0 ? `<strong>${item.connected_count}</strong> active endpoint${item.connected_count === 1 ? '' : 's'}` : (item.status === 'coming_soon' ? 'In Development' : 'Ready to Connect')}
                    </span>
                    ${item.tab ? `
                        <button class="btn btn-secondary btn-sm" onclick="window.switchIntegrationsTab('${item.tab}')">
                            ${escapeHtml(item.action_label)}
                        </button>
                    ` : `
                        <button class="btn btn-secondary btn-sm" disabled style="opacity: 0.6; cursor: not-allowed;">
                            ${escapeHtml(item.action_label)}
                        </button>
                    `}
                </div>
            </div>
        `).join('');
    }

    function formatStatus(status) {
        if (status === 'coming_soon') return 'Coming Soon';
        if (status === 'active') return 'Connected';
        if (status === 'configured') return 'Configured';
        return 'Available';
    }

    function getIntegrationIcon(type) {
        if (type === 'webhook') {
            return `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8h1a4 4 0 0 1 0 8h-1"></path><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"></path></svg>`;
        }
        if (type === 'code') {
            return `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="16 18 22 12 16 6"></polyline><polyline points="8 6 2 12 8 18"></polyline></svg>`;
        }
        if (type === 'zapier') {
            return `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon></svg>`;
        }
        if (type === 'slack') {
            return `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="13" y="2" width="8" height="8" rx="2"></rect><rect x="3" y="14" width="8" height="8" rx="2"></rect><path d="M7 10V2"></path><path d="M17 22v-8"></path></svg>`;
        }
        return `<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>`;
    }

    // Expose tab switcher
    window.switchIntegrationsTab = switchTab;

    /* ==========================================================================
       WEBHOOKS CRUD
       ========================================================================== */
    async function loadWebhooks(forceRefresh = false) {
        if (!forceRefresh && webhooksLoaded) {
            renderWebhooksTable(webhooksList);
            return;
        }
        const seq = ++webhooksReqSeq;
        if (webhooksAbort) webhooksAbort.abort();
        webhooksAbort = new AbortController();
        try {
            const res = await fetch('/api/integrations/webhooks/index.php', { signal: webhooksAbort.signal, credentials: 'same-origin' });
            if (seq !== webhooksReqSeq) return;
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const data = await res.json();
            if (seq !== webhooksReqSeq) return;
            if (!data.success) throw new Error(data.error || 'Failed to load webhooks');

            webhooksList = data.webhooks || [];
            webhooksLoaded = true;
            badgeWebhooksCount.textContent = webhooksList.length;
            renderWebhooksTable(webhooksList);
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (seq !== webhooksReqSeq) return;
            console.error('Failed to load webhooks:', err);
            showToast('Failed to load webhooks list.', 'error');
        }
    }

    function renderWebhooksTable(list) {
        if (!webhooksTableBody) return;
        if (!list || list.length === 0) {
            webhooksTableBody.innerHTML = `
                <tr>
                    <td colspan="7" style="text-align: center; padding: 36px; color: #6b7280;">
                        No webhooks configured yet. Click "Add Webhook" above to connect your first endpoint.
                    </td>
                </tr>
            `;
            return;
        }

        webhooksTableBody.innerHTML = list.map(wh => `
            <tr>
                <td>
                    <strong>${escapeHtml(wh.name)}</strong>
                </td>
                <td>
                    <code style="font-size: 12.5px; color: #0284c7; word-break: break-all;">${escapeHtml(wh.url)}</code>
                </td>
                <td>
                    ${wh.events.map(ev => `<span class="badge-tag">${escapeHtml(ev)}</span>`).join('')}
                </td>
                <td>
                    <span style="font-family: monospace; font-size: 12px; color: #475569;">${wh.secret_masked}</span>
                </td>
                <td>
                    <span class="status-pill status-${wh.status}">${wh.status}</span>
                </td>
                <td>
                    <div style="font-size: 12.5px;">
                        <strong>${wh.success_rate}%</strong> (${wh.successful_deliveries}/${wh.total_deliveries})
                        ${wh.last_delivery_at ? `<div style="color: #94a3b8; font-size: 11.5px;">Last: ${new Date(wh.last_delivery_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</div>` : ''}
                    </div>
                </td>
                <td class="col-actions">
                    <div class="action-btn-group">
                        <button class="btn btn-secondary btn-sm" onclick="window.testWebhookHandler(${wh.id})" title="Send test ping">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline></svg>
                            <span>Test</span>
                        </button>
                        <button class="btn btn-secondary btn-sm" onclick="window.editWebhookHandler(${wh.id})" title="Edit configuration">
                            Edit
                        </button>
                        <button class="btn btn-secondary btn-sm" onclick="window.rotateSecretHandler(${wh.id})" title="Rotate secret key">
                            Rotate
                        </button>
                        <button class="btn btn-danger btn-sm" onclick="window.deleteWebhookHandler(${wh.id})" title="Delete webhook">
                            &times;
                        </button>
                    </div>
                </td>
            </tr>
        `).join('');
    }

    // Handlers
    window.testWebhookHandler = async (id) => {
        showToast('Sending test ping to webhook...', 'info');
        try {
            const res = await fetch('/api/integrations/webhooks/test.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id })
            });
            const data = await res.json();
            const r = data.result || {};

            testModalHeaderTitle.textContent = 'Webhook Test Execution Result';

            let diagnosticNote = '';
            if (r.status_code === 404) {
                diagnosticNote = `
                    <div class="warning-callout" style="margin-bottom: 12px;">
                        <strong>Diagnosis (HTTP 404 Not Found):</strong>
                        <p>The request reached the target server, but the remote endpoint path does not exist on that server. Please verify that the target webhook URL and token are active on your receiver.</p>
                    </div>
                `;
            } else if (r.error && !r.success) {
                diagnosticNote = `<div class="warning-callout" style="margin-bottom: 12px;">${escapeHtml(r.error)}</div>`;
            }

            testResultSummary.innerHTML = `
                <div style="display: flex; gap: 14px; align-items: center; margin-bottom: 12px; flex-wrap: wrap;">
                    <span class="status-pill status-${r.success ? 'success' : 'failed'}">
                        ${r.success ? 'HTTP ' + r.status_code + ' Success' : (r.status_code ? 'HTTP ' + r.status_code + ' Error' : 'Connection Failed')}
                    </span>
                    <span style="font-size: 13px; color: #475569;">Duration: <strong>${r.duration_ms || 0}ms</strong></span>
                    <span style="font-size: 13px; color: #475569;">Event ID: <code>${r.event_id || 'N/A'}</code></span>
                </div>
                ${diagnosticNote}
            `;

            testResponseBody.textContent = r.response_body || (r.success ? '(Empty 2xx response)' : 'No response body returned');
            testPayloadJson.textContent = JSON.stringify({
                headers: {
                    'Content-Type': 'application/json',
                    'User-Agent': 'AI-Chatbot-Webhook/1.0',
                    'X-Webhook-Event': 'webhook.test',
                    'X-Webhook-Delivery': r.event_id,
                    'X-Webhook-Signature': r.signature || 'sha256=...'
                }
            }, null, 2);

            openModal(modalTestResult);
            invalidateIntegrationsOverviewCache({ logs: true });
            loadOverview(true);
        } catch (err) {
            showToast('Failed to trigger webhook test: ' + err.message, 'error');
        }
    };

    window.editWebhookHandler = (id) => {
        const wh = webhooksList.find(w => w.id === id);
        if (!wh) return;

        webhookEditId.value = wh.id;
        webhookName.value = wh.name;
        webhookUrl.value = wh.url;
        modalWebhookTitle.textContent = 'Edit Webhook Endpoint';

        const eventBoxes = document.querySelectorAll('input[name="webhookEvents"]');
        eventBoxes.forEach(b => {
            b.checked = wh.events.includes(b.value) || wh.events.includes('*');
        });

        webhookStatusToggle.checked = (wh.status === 'active');
        webhookStatusLabel.textContent = wh.status === 'active' ? 'Active (Ready to receive events)' : 'Inactive (Disabled)';

        openModal(modalWebhook);
    };

    window.rotateSecretHandler = async (id) => {
        const ok = await window.confirmDashboardAction({
            title: 'Rotate Signing Secret',
            message: 'Are you sure you want to rotate this webhook signing secret? The previous secret will immediately stop validating.',
            confirmText: 'Rotate Secret',
            danger: true,
        });
        if (!ok) {
            return;
        }

        try {
            const res = await fetch('/api/integrations/webhooks/rotate-secret.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id })
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'Failed to rotate secret');

            revealModalTitle.textContent = 'Webhook Signing Secret Rotated';
            revealModalWarning.textContent = 'Update your webhook receiver with this new HMAC secret. The old secret is now invalid.';
            revealedSecretValue.textContent = data.secret;
            openModal(modalSecretReveal);

            invalidateIntegrationsOverviewCache({ webhooks: true });
            loadWebhooks(true);
            showToast('Webhook signing secret rotated successfully.', 'success');
        } catch (err) {
            showToast('Failed to rotate secret: ' + err.message, 'error');
        }
    };

    window.deleteWebhookHandler = async (id) => {
        const ok = await window.confirmDashboardAction({
            title: 'Delete Webhook Endpoint',
            message: 'Are you sure you want to delete this webhook endpoint? This cannot be undone.',
            confirmText: 'Delete Webhook',
            danger: true,
        });
        if (!ok) {
            return;
        }

        try {
            const res = await fetch('/api/integrations/webhooks/delete.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id })
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'Failed to delete');

            showToast('Webhook deleted successfully.', 'success');
            invalidateIntegrationsOverviewCache({ webhooks: true });
            loadWebhooks(true);
            loadOverview(true);
        } catch (err) {
            showToast('Failed to delete webhook: ' + err.message, 'error');
        }
    };

    // Save webhook form
    formWebhook.addEventListener('submit', async (e) => {
        e.preventDefault();
        const editId = parseInt(webhookEditId.value, 10);
        const isEdit = editId > 0;

        const selectedEvents = Array.from(document.querySelectorAll('input[name="webhookEvents"]:checked')).map(cb => cb.value);
        if (selectedEvents.length === 0) {
            showToast('Please select at least one event subscription.', 'error');
            return;
        }

        const payload = {
            id: editId,
            name: webhookName.value.trim(),
            url: webhookUrl.value.trim(),
            events: selectedEvents,
            status: webhookStatusToggle.checked ? 'active' : 'inactive'
        };

        const endpoint = isEdit
            ? '/api/integrations/webhooks/update.php'
            : '/api/integrations/webhooks/create.php';

        try {
            const res = await fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'Failed to save');

            closeModal(modalWebhook);

            if (!isEdit && data.webhook && data.webhook.secret) {
                // Show newly generated secret
                revealModalTitle.textContent = 'Webhook Endpoint Created';
                revealModalWarning.textContent = 'Copy this signing secret to verify HMAC signatures on incoming webhook payloads.';
                revealedSecretValue.textContent = data.webhook.secret;
                openModal(modalSecretReveal);
            } else {
                showToast(data.message || 'Webhook saved successfully.', 'success');
            }

            invalidateIntegrationsOverviewCache({ webhooks: true });
            loadWebhooks(true);
            loadOverview(true);
        } catch (err) {
            showToast(err.message, 'error');
        }
    });

    /* ==========================================================================
       REST API TOKENS CRUD
       ========================================================================== */
    async function loadTokens(forceRefresh = false) {
        if (!forceRefresh && tokensLoaded) {
            renderTokensTable(tokensList);
            return;
        }
        const seq = ++tokensReqSeq;
        if (tokensAbort) tokensAbort.abort();
        tokensAbort = new AbortController();
        try {
            const res = await fetch('/api/integrations/api-tokens/index.php', { signal: tokensAbort.signal, credentials: 'same-origin' });
            if (seq !== tokensReqSeq) return;
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const data = await res.json();
            if (seq !== tokensReqSeq) return;
            if (!data.success) throw new Error(data.error || 'Failed to load tokens');

            tokensList = data.tokens || [];
            tokensLoaded = true;
            badgeTokensCount.textContent = tokensList.length;
            renderTokensTable(tokensList);
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (seq !== tokensReqSeq) return;
            console.error('Failed to load tokens:', err);
            showToast('Failed to load API tokens.', 'error');
        }
    }

    function renderTokensTable(list) {
        if (!tokensTableBody) return;
        if (!list || list.length === 0) {
            tokensTableBody.innerHTML = `
                <tr>
                    <td colspan="7" style="text-align: center; padding: 36px; color: #6b7280;">
                        No API keys generated yet. Click "Generate New Key" to create your first token.
                    </td>
                </tr>
            `;
            return;
        }

        tokensTableBody.innerHTML = list.map(tok => `
            <tr>
                <td>
                    <strong>${escapeHtml(tok.name)}</strong>
                </td>
                <td>
                    <code style="font-size: 12.5px; color: #7c3aed;">${tok.token_prefix}</code>
                </td>
                <td>
                    ${tok.scopes.map(sc => `<span class="badge-tag">${escapeHtml(sc)}</span>`).join('')}
                </td>
                <td style="color: #64748b; font-size: 12.5px;">
                    ${escapeHtml(tok.creator_name)}
                </td>
                <td style="color: #64748b; font-size: 12.5px;">
                    ${tok.last_used_at ? new Date(tok.last_used_at).toLocaleDateString() : 'Never'}
                </td>
                <td>
                    <span class="status-pill status-${tok.status}">${tok.status}</span>
                </td>
                <td class="col-actions">
                    ${tok.status === 'active' ? `
                        <button class="btn btn-danger btn-sm" onclick="window.revokeTokenHandler(${tok.id})">
                            Revoke
                        </button>
                    ` : `
                        <span style="font-size: 12px; color: #94a3b8;">Revoked</span>
                    `}
                </td>
            </tr>
        `).join('');
    }

    window.revokeTokenHandler = async (id) => {
        const ok = await window.confirmDashboardAction({
            title: 'Revoke API Token',
            message: 'Are you sure you want to revoke this API token? Any application using this key will immediately be denied access.',
            confirmText: 'Revoke Token',
            danger: true,
        });
        if (!ok) {
            return;
        }

        try {
            const res = await fetch('/api/integrations/api-tokens/revoke.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id })
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'Failed to revoke token');

            showToast('API token revoked successfully.', 'success');
            invalidateIntegrationsOverviewCache({ tokens: true });
            loadTokens(true);
            loadOverview(true);
        } catch (err) {
            showToast('Failed to revoke token: ' + err.message, 'error');
        }
    };

    // Create Token Form
    formToken.addEventListener('submit', async (e) => {
        e.preventDefault();
        const selectedScopes = Array.from(document.querySelectorAll('input[name="tokenScopes"]:checked')).map(cb => cb.value);

        if (selectedScopes.length === 0) {
            showToast('Please select at least one permission scope.', 'error');
            return;
        }

        const payload = {
            name: tokenName.value.trim(),
            scopes: selectedScopes
        };

        try {
            const res = await fetch('/api/integrations/api-tokens/create.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'Failed to generate token');

            closeModal(modalToken);
            formToken.reset();

            // Reveal Secret Key
            revealModalTitle.textContent = 'REST API Key Generated';
            revealModalWarning.textContent = 'Copy your full API token now. You will not be able to view it again once this window closes.';
            revealedSecretValue.textContent = data.token.raw_token;
            openModal(modalSecretReveal);

            invalidateIntegrationsOverviewCache({ tokens: true });
            loadTokens(true);
            loadOverview(true);
        } catch (err) {
            showToast(err.message, 'error');
        }
    });

    /* ==========================================================================
       DELIVERY LOGS
       ========================================================================== */
    async function loadLogs(forceRefresh = false) {
        const status = logStatusFilter.value;
        if (!forceRefresh && logsLoaded && lastLogsStatus === status) {
            renderLogsTable(logsList);
            return;
        }
        const seq = ++logsReqSeq;
        if (logsAbort) logsAbort.abort();
        logsAbort = new AbortController();
        try {
            const res = await fetch(`/api/integrations/webhooks/deliveries.php?status=${encodeURIComponent(status)}&limit=50`, { signal: logsAbort.signal, credentials: 'same-origin' });
            if (seq !== logsReqSeq) return;
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const data = await res.json();
            if (seq !== logsReqSeq) return;
            if (!data.success) throw new Error(data.error || 'Failed to load logs');

            logsList = data.deliveries || [];
            logsLoaded = true;
            lastLogsStatus = status;
            renderLogsTable(logsList);
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            if (seq !== logsReqSeq) return;
            console.error('Failed to load logs:', err);
            showToast('Failed to load delivery logs.', 'error');
        }
    }

    function renderLogsTable(list) {
        if (!logsTableBody) return;
        if (!list || list.length === 0) {
            logsTableBody.innerHTML = `
                <tr>
                    <td colspan="7" style="text-align: center; padding: 36px; color: #6b7280;">
                        No delivery logs recorded yet.
                    </td>
                </tr>
            `;
            return;
        }

        logsTableBody.innerHTML = list.map((log, index) => `
            <tr>
                <td>
                    <span class="status-pill status-${log.status}">${log.status}</span>
                </td>
                <td>
                    <span class="badge-tag">${escapeHtml(log.event_type)}</span>
                </td>
                <td>
                    <div style="font-size: 13px;">
                        <strong>${escapeHtml(log.webhook_name)}</strong>
                        <div style="color: #94a3b8; font-size: 11.5px; word-break: break-all;">${escapeHtml(log.webhook_url)}</div>
                    </div>
                </td>
                <td>
                    <strong style="color: ${log.response_code >= 200 && log.response_code < 300 ? '#15803d' : '#b91c1c'};">
                        ${log.response_code ? 'HTTP ' + log.response_code : 'Err'}
                    </strong>
                </td>
                <td style="font-size: 12.5px; color: #64748b;">
                    ${log.duration_ms !== null ? log.duration_ms + 'ms' : '-'}
                </td>
                <td style="font-size: 12.5px; color: #64748b;">
                    ${new Date(log.delivered_at).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' })}
                </td>
                <td class="col-actions">
                    <button class="btn btn-secondary btn-sm" onclick="window.viewLogPayload(${index})">
                        View Trace
                    </button>
                </td>
            </tr>
        `).join('');
    }

    window.viewLogPayload = (index) => {
        const log = logsList[index];
        if (!log) return;

        testModalHeaderTitle.textContent = `Delivery Trace #${log.id} — ${log.event_type}`;

        let diagnosticNote = '';
        if (log.response_code === 404) {
            diagnosticNote = `
                <div class="warning-callout" style="margin-bottom: 12px;">
                    <strong>Remote HTTP 404 Not Found:</strong>
                    <p>The remote server (${escapeHtml(log.webhook_url)}) responded with HTTP 404. This means the destination server received the webhook request but has no endpoint registered at that URL path.</p>
                </div>
            `;
        } else if (log.error_message && log.status === 'failed') {
            diagnosticNote = `<div class="warning-callout" style="margin-bottom: 12px;">${escapeHtml(log.error_message)}</div>`;
        }

        testResultSummary.innerHTML = `
            <div style="display: flex; gap: 14px; align-items: center; margin-bottom: 12px; flex-wrap: wrap;">
                <span class="status-pill status-${log.status}">${log.status} (${log.response_code ? 'HTTP ' + log.response_code : 'Connection Error'})</span>
                <span style="font-size: 13px; color: #475569;">Latency: <strong>${log.duration_ms || 0}ms</strong></span>
                <span style="font-size: 13px; color: #475569;">Event ID: <code>${log.event_id}</code></span>
            </div>
            ${diagnosticNote}
        `;

        testResponseBody.textContent = log.response_body || '(No response body returned)';
        testPayloadJson.textContent = JSON.stringify(log.payload, null, 2);
        openModal(modalTestResult);
    };

    /* ==========================================================================
       BUTTON EVENT LISTENERS
       ========================================================================== */
    btnOpenDocs.addEventListener('click', () => openModal(modalDocs));

    btnNewWebhookHeader.addEventListener('click', () => {
        webhookEditId.value = '';
        formWebhook.reset();
        modalWebhookTitle.textContent = 'Add Webhook Endpoint';
        openModal(modalWebhook);
    });

    btnCreateWebhook.addEventListener('click', () => {
        webhookEditId.value = '';
        formWebhook.reset();
        modalWebhookTitle.textContent = 'Add Webhook Endpoint';
        openModal(modalWebhook);
    });

    btnNewTokenHeader.addEventListener('click', () => {
        formToken.reset();
        openModal(modalToken);
    });

    btnCreateToken.addEventListener('click', () => {
        formToken.reset();
        openModal(modalToken);
    });

    btnCopyRevealedSecret.addEventListener('click', () => {
        const text = revealedSecretValue.textContent;
        navigator.clipboard.writeText(text).then(() => {
            showToast('Secret copied to clipboard!', 'success');
        });
    });

    webhookStatusToggle.addEventListener('change', () => {
        webhookStatusLabel.textContent = webhookStatusToggle.checked
            ? 'Active (Ready to receive events)'
            : 'Inactive (Disabled)';
    });

    integrationSearch.addEventListener('input', () => {
        if (integrationsData) renderIntegrationsCatalog(integrationsData.integrations);
    });

    integrationCategoryFilter.addEventListener('change', () => {
        if (integrationsData) renderIntegrationsCatalog(integrationsData.integrations);
    });

    logStatusFilter.addEventListener('change', () => loadLogs(true));
    btnRefreshLogs.addEventListener('click', () => loadLogs(true));

    // Test tab pane switching
    document.querySelectorAll('[data-test-pane]').forEach(btn => {
        btn.addEventListener('click', () => {
            const paneId = btn.getAttribute('data-test-pane');
            document.querySelectorAll('.test-tab-btn').forEach(b => b.classList.remove('active'));
            document.querySelectorAll('.test-tab-pane').forEach(p => p.classList.remove('active'));
            btn.classList.add('active');
            const targetPane = document.getElementById(paneId);
            if (targetPane) targetPane.classList.add('active');
        });
    });

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // Initialize
    loadOverview();
})();
