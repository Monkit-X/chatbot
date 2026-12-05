/**
 * AI Agents Dashboard — Modern Redesigned Interface
 * Handles database fetching, pill tab filtering, debounced search,
 * create, edit, pause/resume, duplicate, delete confirmation,
 * live avatar preview, auto-slug, and subscription billing limitations.
 */

(() => {
    'use strict';

    const state = {
        currentTab: 'all', // 'all' | 'active' | 'paused'
        searchQuery: '',
        agents: [],
        counts: { all: 0, active: 0, paused: 0 },
        quota: null,
        loading: false,
        pollingTimer: null,
        activeDropdownId: null,
        pendingDeleteId: null,
        editingAgentId: null
    };

    // DOM Elements
    const elements = {
        table: document.getElementById('agentsTable'),
        tbody: document.getElementById('agentsTbody'),
        loading: document.getElementById('agentsLoading'),
        empty: document.getElementById('agentsEmpty'),
        emptyMessage: document.getElementById('emptyStateMessage'),
        emptyTitle: document.getElementById('emptyStateTitle'),
        clearSearchBtn: document.getElementById('clearSearchBtn'),
        error: document.getElementById('agentsError'),
        errorMessage: document.getElementById('agentsErrorMessage'),
        retryBtn: document.getElementById('retryAgentsBtn'),
        search: document.getElementById('agentSearch'),

        // Quota & Billing
        quotaBadge: document.getElementById('agentsQuotaBadge'),
        quotaBanner: document.getElementById('agentsQuotaBanner'),

        // Tab counts
        allCount: document.getElementById('allCount'),
        activeCount: document.getElementById('activeCount'),
        pausedCount: document.getElementById('pausedCount'),

        // Backward compatibility elements
        total: document.getElementById('totalAgents'),
        active: document.getElementById('activeAgents'),
        inactive: document.getElementById('inactiveAgents'),
        totalPill: document.getElementById('totalAgentsPill'),
        activePill: document.getElementById('activeAgentsPill'),
        pausedPill: document.getElementById('pausedAgentsPill'),
        list: document.getElementById('agentsList'),

        // Buttons
        createBtn: document.getElementById('createAgentBtn'),
        emptyCreateBtn: document.getElementById('emptyCreateAgentBtn'),

        // Create / Edit Modal
        modal: document.getElementById('agentModal'),
        modalTitle: document.getElementById('agentModalTitle'),
        modalDescription: document.getElementById('agentModalDescription'),
        form: document.getElementById('agentForm'),
        closeModal: document.getElementById('closeAgentModalBtn'),
        cancelModal: document.getElementById('cancelAgentBtn'),
        saveButton: document.getElementById('saveAgentBtn'),
        formError: document.getElementById('agentFormError'),

        // Live Avatar Preview
        avatarPreviewBox: document.getElementById('avatarPreviewBox'),
        avatarPreviewCaption: document.getElementById('avatarPreviewCaption'),

        // Form Fields
        agentId: document.getElementById('agentId'),
        agentName: document.getElementById('agentName'),
        agentType: document.getElementById('agentType'),
        agentDescription: document.getElementById('agentDescription'),
        agentIcon: document.getElementById('agentIcon'),
        agentIconColor: document.getElementById('agentIconColor'),
        agentSourceCount: document.getElementById('agentSourceCount'),
        agentStatus: document.getElementById('agentStatus'),
        agentIndexedCount: document.getElementById('agentIndexedCount'),
        agentIndexedUnit: document.getElementById('agentIndexedUnit'),
        agentModel: document.getElementById('agentModel'),
        agentSlug: document.getElementById('agentSlug'),
        agentWelcome: document.getElementById('agentWelcomeMessage'),
        agentPrompt: document.getElementById('agentSystemPrompt'),
        agentKbOnlyMode: document.getElementById('agentKbOnlyMode'),

        // Upgrade Plan Modal
        upgradeModal: document.getElementById('upgradePlanModal'),
        closeUpgradeModal: document.getElementById('closeUpgradeModalBtn'),
        cancelUpgradeModal: document.getElementById('cancelUpgradeModalBtn'),
        upgradeNoticeHeading: document.getElementById('upgradeNoticeHeading'),
        upgradeNoticeMessage: document.getElementById('upgradeNoticeMessage'),

        // Delete Modal
        deleteModal: document.getElementById('deleteAgentModal'),
        closeDeleteModal: document.getElementById('closeDeleteAgentModalBtn'),
        cancelDelete: document.getElementById('cancelDeleteAgentBtn'),
        confirmDelete: document.getElementById('confirmDeleteAgentBtn'),
        deleteAgentName: document.getElementById('deleteAgentName'),
        deleteError: document.getElementById('deleteAgentError'),

        // Toast
        toastContainer: document.getElementById('toastContainer')
    };

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function formatDate(value) {
        if (!value) return '—';
        const date = new Date(value.replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) return value;
        return date.toLocaleDateString('en-US', {
            month: 'short',
            day: 'numeric',
            year: 'numeric'
        });
    }

    function showToast(message, type = 'success') {
        if (!elements.toastContainer) return;
        const toast = document.createElement('div');
        toast.className = `agent-toast toast-${type}`;

        const iconSvg = type === 'success'
            ? `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>`
            : `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>`;

        toast.innerHTML = `${iconSvg} <span>${escapeHtml(message)}</span>`;
        elements.toastContainer.appendChild(toast);

        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(8px)';
            toast.style.transition = 'all 0.25s ease';
            setTimeout(() => toast.remove(), 250);
        }, 3500);
    }

    /**
     * Prevents underlying background page scroll when modal dialog is open
     */
    function setModalScrollLock(locked) {
        if (locked) {
            document.body.style.overflow = 'hidden';
        } else {
            const anyOpen = Boolean(
                (elements.modal && !elements.modal.hidden && elements.modal.classList.contains('open')) ||
                (elements.deleteModal && !elements.deleteModal.hidden && elements.deleteModal.classList.contains('open')) ||
                (elements.upgradeModal && !elements.upgradeModal.hidden && elements.upgradeModal.classList.contains('open'))
            );
            if (!anyOpen) {
                document.body.style.overflow = '';
            }
        }
    }

    function getAvatarSvg(iconName) {
        switch (iconName) {
            case 'headset':
                return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 18v-6a9 9 0 0 1 18 0v6"></path><path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z"></path></svg>`;
            case 'file-text':
                return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>`;
            case 'home':
                return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><polyline points="9 22 9 12 15 12 15 22"></polyline></svg>`;
            case 'message-square':
                return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>`;
            case 'sparkles':
                return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m12 3-1.912 5.813a2 2 0 0 1-1.275 1.275L3 12l5.813 1.912a2 2 0 0 1 1.275 1.275L12 21l1.912-5.813a2 2 0 0 1 1.275-1.275L21 12l-5.813-1.912a2 2 0 0 1-1.275-1.275L12 3Z"></path></svg>`;
            case 'bot':
            default:
                return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"></rect><circle cx="12" cy="5" r="2"></circle><path d="M12 7v4"></path><line x1="8" y1="16" x2="8" y2="16"></line><line x1="16" y1="16" x2="16" y2="16"></line></svg>`;
        }
    }

    function getAvatarColorClass(colorName, iconName) {
        if (colorName) {
            const clean = colorName.toLowerCase();
            if (['dark', 'blue', 'amber', 'rose', 'cyan', 'indigo'].includes(clean)) {
                return `avatar-${clean}`;
            }
        }
        // Fallback color mapping based on icon
        if (iconName === 'headset') return 'avatar-blue';
        if (iconName === 'file-text') return 'avatar-amber';
        if (iconName === 'home') return 'avatar-rose';
        if (iconName === 'message-square') return 'avatar-cyan';
        return 'avatar-indigo';
    }

    /**
     * Updates the interactive live avatar preview in the Create/Edit modal
     */
    function updateAvatarPreview() {
        if (!elements.avatarPreviewBox) return;
        const icon = elements.agentIcon ? elements.agentIcon.value : 'bot';
        const color = elements.agentIconColor ? elements.agentIconColor.value : 'indigo';

        elements.avatarPreviewBox.className = `avatar-preview-box ${getAvatarColorClass(color, icon)}`;
        elements.avatarPreviewBox.innerHTML = getAvatarSvg(icon);

        if (elements.avatarPreviewCaption) {
            const iconText = elements.agentIcon && elements.agentIcon.options[elements.agentIcon.selectedIndex]
                ? elements.agentIcon.options[elements.agentIcon.selectedIndex].text
                : icon;
            const colorText = elements.agentIconColor && elements.agentIconColor.options[elements.agentIconColor.selectedIndex]
                ? elements.agentIconColor.options[elements.agentIconColor.selectedIndex].text
                : color;
            elements.avatarPreviewCaption.textContent = `${iconText} • ${colorText}`;
        }
    }

    /**
     * Auto-suggests a URL-safe kebab-case slug when typing an agent name in Create mode
     */
    function handleNameInput(e) {
        if (state.editingAgentId) return; // Only auto-populate in Create mode
        if (!elements.agentSlug) return;

        const raw = e.target.value.trim();
        const autoSlug = raw
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '')
            .substring(0, 35);

        elements.agentSlug.value = autoSlug;
    }

    function formatTypeDisplay(type, sourceCount) {
        const count = parseInt(sourceCount, 10) || 1;
        const baseType = type || 'Website Chat';
        if (count > 1) {
            return `${escapeHtml(baseType)} +${count - 1}`;
        }
        return escapeHtml(baseType);
    }

    function formatIndexedDisplay(count, unit) {
        const numeric = parseInt(count, 10) || 0;
        if (numeric <= 0) return '—';
        const formattedNum = numeric.toLocaleString('en-US');
        const unitLabel = unit || 'chunks';
        return `${formattedNum} ${escapeHtml(unitLabel)}`;
    }

    function renderStatusBadge(status, progress) {
        const cleanStatus = (status || 'active').toLowerCase();
        if (cleanStatus === 'processing') {
            const p = parseInt(progress, 10) || 60;
            return `<span class="status-pill status-processing">Processing ${p}%</span>`;
        }
        if (cleanStatus === 'paused' || cleanStatus === 'inactive') {
            return `<span class="status-pill status-paused"><span class="status-dot"></span>Paused</span>`;
        }
        return `<span class="status-pill status-active"><span class="status-dot"></span>Active</span>`;
    }

    /**
     * Updates top card tab counts and backward-compatibility elements
     */
    function updateCounts(counts) {
        if (!counts) return;
        state.counts = counts;

        if (elements.allCount) elements.allCount.textContent = counts.all ?? 0;
        if (elements.activeCount) elements.activeCount.textContent = counts.active ?? 0;
        if (elements.pausedCount) elements.pausedCount.textContent = counts.paused ?? 0;

        // Backward-compat elements
        if (elements.total) elements.total.textContent = counts.all ?? 0;
        if (elements.active) elements.active.textContent = counts.active ?? 0;
        if (elements.inactive) elements.inactive.textContent = counts.paused ?? 0;
        if (elements.totalPill) elements.totalPill.textContent = counts.all ?? 0;
        if (elements.activePill) elements.activePill.textContent = counts.active ?? 0;
        if (elements.pausedPill) elements.pausedPill.textContent = counts.paused ?? 0;
    }

    /**
     * Renders plan quota badge in header and quota alert banner when limit is reached
     */
    function renderQuota(quota) {
        if (!quota) return;
        state.quota = quota;

        const planName = quota.plan_name || 'Free';
        const activeUsed = quota.active_agents ?? quota.current_count ?? (quota.used ?? 0);
        const limit = quota.limit ?? 1;
        const isUnlimited = Boolean(quota.is_unlimited || limit === -1);
        const limitLabel = isUnlimited ? 'Unlimited' : limit;

        // 1. Quota Badge in Page Header
        if (elements.quotaBadge) {
            elements.quotaBadge.hidden = false;
            let statusClass = 'quota-ok';
            if (!quota.allowed) {
                statusClass = 'quota-full';
            } else if (!isUnlimited && activeUsed >= limit) {
                statusClass = 'quota-warning';
            }

            elements.quotaBadge.className = `plan-quota-badge ${statusClass}`;
            elements.quotaBadge.innerHTML = `
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
                <span>${escapeHtml(planName)} Plan • ${activeUsed}/${limitLabel} Active Agents</span>
            `;
        }

        // 2. Quota Alert Banner inside card
        if (elements.quotaBanner) {
            if (!quota.allowed) {
                elements.quotaBanner.hidden = false;
                elements.quotaBanner.style.display = 'block';

                const isInactive = quota.code === 'SUBSCRIPTION_INACTIVE';
                const bannerClass = isInactive ? 'quota-alert-banner banner-danger' : 'quota-alert-banner';
                const titleText = isInactive ? 'Subscription Inactive' : 'Plan Limit Reached';
                const descText = quota.reason || `You have reached your ${escapeHtml(planName)} plan limit of ${limit} active agent${limit === 1 ? '' : 's'}. Upgrade your subscription to create and deploy more agents.`;

                elements.quotaBanner.innerHTML = `
                    <div class="${bannerClass}">
                        <div class="quota-alert-content">
                            <div class="quota-alert-icon">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                            </div>
                            <div class="quota-alert-text">
                                <h4>${escapeHtml(titleText)}</h4>
                                <p>${escapeHtml(descText)}</p>
                            </div>
                        </div>
                        <a href="/dashboard/billing/" class="btn-upgrade-banner">
                            <span>Upgrade Plan</span>
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
                        </a>
                    </div>
                `;
            } else {
                elements.quotaBanner.hidden = true;
                elements.quotaBanner.style.display = 'none';
                elements.quotaBanner.innerHTML = '';
            }
        }

        // 3. Update Create Button tooltip if quota is full
        if (elements.createBtn) {
            if (!quota.allowed) {
                elements.createBtn.setAttribute('title', quota.reason || 'Plan limit reached. Click to upgrade.');
            } else {
                elements.createBtn.removeAttribute('title');
            }
        }
    }

    /**
     * Renders table rows based on state.agents
     */
    function renderAgents() {
        if (!elements.tbody || !elements.table) return;

        if (!state.agents.length) {
            elements.table.hidden = true;
            elements.loading.hidden = true;
            elements.error.hidden = true;
            elements.empty.hidden = false;

            if (elements.clearSearchBtn) {
                elements.clearSearchBtn.hidden = !state.searchQuery;
            }

            if (elements.emptyMessage) {
                if (state.searchQuery) {
                    if (elements.emptyTitle) elements.emptyTitle.textContent = 'No matching agents';
                    elements.emptyMessage.textContent = `No agents match "${state.searchQuery}". Try a different keyword or clear search.`;
                } else if (state.currentTab === 'paused') {
                    if (elements.emptyTitle) elements.emptyTitle.textContent = 'No paused agents';
                    elements.emptyMessage.textContent = 'No paused agents found in this workspace.';
                } else if (state.currentTab === 'active') {
                    if (elements.emptyTitle) elements.emptyTitle.textContent = 'No active agents';
                    elements.emptyMessage.textContent = 'No active agents found in this workspace.';
                } else {
                    if (elements.emptyTitle) elements.emptyTitle.textContent = 'No agents found';
                    elements.emptyMessage.textContent = "You haven't created any AI agents yet.";
                }
            }
            return;
        }

        elements.empty.hidden = true;
        elements.loading.hidden = true;
        elements.error.hidden = true;
        elements.table.hidden = false;

        elements.tbody.innerHTML = state.agents.map(agent => {
            const avatarColorClass = getAvatarColorClass(agent.icon_color, agent.icon);
            const avatarSvg = getAvatarSvg(agent.icon);
            const typeText = formatTypeDisplay(agent.type, agent.source_count);
            const statusHtml = renderStatusBadge(agent.status, agent.processing_progress);
            const indexedText = formatIndexedDisplay(agent.indexed_count, agent.indexed_unit);
            const updatedDate = formatDate(agent.updated_at || agent.created_at);

            const convCount = (parseInt(agent.total_conversations, 10) || 0).toLocaleString('en-US');
            const resRate = parseInt(agent.resolution_rate, 10) || 85;
            const avgResp = parseInt(agent.avg_response_time, 10) || 12;

            const isPaused = agent.status === 'paused' || agent.status === 'inactive';
            const toggleStatusLabel = isPaused ? 'Resume Agent' : 'Pause Agent';
            const toggleStatusAction = isPaused ? 'active' : 'paused';

            return `
                <tr data-agent-id="${agent.id}">
                    <!-- Name & Subtitle & Metrics -->
                    <td class="col-name">
                        <div class="cell-agent-name">
                            <div class="agent-avatar-box ${avatarColorClass}">
                                ${avatarSvg}
                            </div>
                            <div class="agent-info-wrap">
                                <div class="agent-name-title">${escapeHtml(agent.name)}</div>
                                <div class="agent-desc-text">${escapeHtml(agent.description || 'AI agent configured for customer conversations')}</div>
                                <div class="agent-stats-line">
                                    <span>${convCount} conv</span>
                                    <span class="agent-stats-bullet">•</span>
                                    <span>${resRate}% res</span>
                                    <span class="agent-stats-bullet">•</span>
                                    <span>${avgResp}s avg</span>
                                </div>
                            </div>
                        </div>
                    </td>

                    <!-- Type -->
                    <td class="col-type">${typeText}</td>

                    <!-- Status -->
                    <td class="col-status">${statusHtml}</td>

                    <!-- Indexed -->
                    <td class="col-indexed">${indexedText}</td>

                    <!-- Last Updated -->
                    <td class="col-updated">${updatedDate}</td>

                    <!-- Actions (⋮) -->
                    <td class="col-actions">
                        <div class="actions-cell-wrap">
                            <button type="button" class="btn-kebab-actions" data-agent-action="kebab" data-id="${agent.id}" aria-label="Agent actions" aria-haspopup="true">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
                                    <circle cx="12" cy="5" r="2"></circle>
                                    <circle cx="12" cy="12" r="2"></circle>
                                    <circle cx="12" cy="19" r="2"></circle>
                                </svg>
                            </button>
                            <div class="agent-actions-menu" id="menu-${agent.id}" role="menu">
                                <button type="button" class="agent-action-item" data-action="test-chat" data-id="${agent.id}">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
                                    <span>Test Chat</span>
                                </button>
                                <button type="button" class="agent-action-item" data-action="channels" data-id="${agent.id}">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 2 7 12 12 22 7 12 2"></polygon><polyline points="2 17 12 22 22 17"></polyline><polyline points="2 12 12 17 22 12"></polyline></svg>
                                    <span>Channels &amp; Widget</span>
                                </button>
                                <button type="button" class="agent-action-item" data-action="edit" data-id="${agent.id}">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                    <span>Edit</span>
                                </button>
                                <button type="button" class="agent-action-item" data-action="toggle-status" data-id="${agent.id}" data-target-status="${toggleStatusAction}">
                                    ${isPaused
                                        ? `<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>`
                                        : `<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="6" y="4" width="4" height="16"></rect><rect x="14" y="4" width="4" height="16"></rect></svg>`
                                    }
                                    <span>${toggleStatusLabel}</span>
                                </button>
                                <button type="button" class="agent-action-item" data-action="duplicate" data-id="${agent.id}">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
                                    <span>Duplicate</span>
                                </button>
                                <button type="button" class="agent-action-item danger" data-action="delete" data-id="${agent.id}" data-name="${escapeHtml(agent.name)}">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                                    <span>Delete</span>
                                </button>
                            </div>
                        </div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    /**
     * Fetches agents list from database API
     */
    async function fetchAgents(showSkeleton = true) {
        if (showSkeleton) {
            elements.loading.hidden = false;
            elements.table.hidden = true;
            elements.empty.hidden = true;
            elements.error.hidden = true;
        }

        try {
            const params = new URLSearchParams();
            if (state.currentTab !== 'all') {
                params.set('status', state.currentTab);
            }
            if (state.searchQuery.trim() !== '') {
                params.set('search', state.searchQuery.trim());
            }

            const url = `/api/agents/?${params.toString()}`;
            const res = await fetch(url, {
                method: 'GET',
                headers: { 'Accept': 'application/json' }
            });

            if (!res.ok) {
                const errData = await res.json().catch(() => ({}));
                throw new Error(errData.error || `HTTP error ${res.status}`);
            }

            const data = await res.json();
            if (!data.success) {
                throw new Error(data.error || 'Failed to retrieve agents.');
            }

            state.agents = data.agents || data.bots || [];
            updateCounts(data.counts);
            renderQuota(data.quota);
            renderAgents();

            // Check if any agent is currently in "processing" state
            const hasProcessing = state.agents.some(a => a.status === 'processing');
            if (hasProcessing) {
                if (!state.pollingTimer) {
                    state.pollingTimer = setTimeout(() => {
                        state.pollingTimer = null;
                        fetchAgents(false);
                    }, 4000);
                }
            } else if (state.pollingTimer) {
                clearTimeout(state.pollingTimer);
                state.pollingTimer = null;
            }

        } catch (err) {
            console.error('Agents fetch error:', err);
            elements.loading.hidden = true;
            elements.table.hidden = true;
            elements.empty.hidden = true;
            elements.error.hidden = false;
            if (elements.errorMessage) {
                elements.errorMessage.textContent = err.message || 'Something went wrong while connecting to the database.';
            }
        }
    }

    /**
     * Debounced Search Input Handler
     */
    let searchDebounceTimer = null;
    function handleSearchInput(e) {
        const val = e.target.value;
        state.searchQuery = val;
        clearTimeout(searchDebounceTimer);
        searchDebounceTimer = setTimeout(() => {
            fetchAgents(false);
        }, 300);
    }

    /**
     * Tab Selection Handler
     */
    function handleTabClick(e) {
        const tabBtn = e.target.closest('.agents-tab');
        if (!tabBtn) return;

        const targetStatus = tabBtn.getAttribute('data-status') || 'all';
        if (state.currentTab === targetStatus) return;

        document.querySelectorAll('.agents-tab').forEach(t => {
            t.classList.remove('active');
            t.setAttribute('aria-selected', 'false');
        });
        tabBtn.classList.add('active');
        tabBtn.setAttribute('aria-selected', 'true');

        state.currentTab = targetStatus;
        fetchAgents(false);
    }

    /**
     * Actions Dropdown Close
     */
    function closeAllActionMenus() {
        document.querySelectorAll('.agent-actions-menu.show').forEach(m => m.classList.remove('show'));
        state.activeDropdownId = null;
    }

    /**
     * Table Row Click Delegation (Actions dropdown, Edit, Pause, Duplicate, Delete, Test Chat, Channels)
     */
    function handleTableClick(e) {
        const kebabBtn = e.target.closest('[data-agent-action="kebab"]');
        if (kebabBtn) {
            e.stopPropagation();
            const id = kebabBtn.getAttribute('data-id');
            const targetMenu = document.getElementById(`menu-${id}`);
            const wasShown = targetMenu && targetMenu.classList.contains('show');

            closeAllActionMenus();
            if (!wasShown && targetMenu) {
                targetMenu.classList.add('show');
                state.activeDropdownId = id;
            }
            return;
        }

        const actionItem = e.target.closest('.agent-action-item');
        if (actionItem) {
            e.stopPropagation();
            const action = actionItem.getAttribute('data-action');
            const id = actionItem.getAttribute('data-id');
            closeAllActionMenus();

            if (action === 'test-chat') {
                window.open(`/widget-test.html?agent_id=${id}`, '_blank');
            } else if (action === 'channels') {
                window.location.href = `/dashboard/channels/?bot_id=${id}`;
            } else if (action === 'edit') {
                openEditModal(id);
            } else if (action === 'toggle-status') {
                const targetStatus = actionItem.getAttribute('data-target-status');
                toggleAgentStatus(id, targetStatus);
            } else if (action === 'duplicate') {
                duplicateAgent(id);
            } else if (action === 'delete') {
                const name = actionItem.getAttribute('data-name');
                openDeleteModal(id, name);
            }
        }
    }

    /**
     * Pause / Resume Toggle
     */
    async function toggleAgentStatus(agentId, targetStatus) {
        if (targetStatus === 'active' && state.quota && !state.quota.is_unlimited && state.quota.limit > 0) {
            const activeCount = state.quota.active_agents ?? state.quota.current_count ?? 0;
            if (activeCount >= state.quota.limit) {
                openUpgradeModal(
                    'Active Agent Limit Reached',
                    `Your ${state.quota.plan_name || 'Free'} plan allows up to ${state.quota.limit} active agent. To activate this agent, please pause an existing active agent first or upgrade your subscription plan.`
                );
                return;
            }
        }

        try {
            const res = await fetch(`/api/agents/${agentId}`, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ id: agentId, status: targetStatus })
            });

            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                if (data?.upgrade_required) {
                    openUpgradeModal(
                        'Active Agent Limit Reached',
                        data.error || 'You have reached the maximum number of active agents for your current subscription plan. Upgrade or pause another agent first.'
                    );
                    return;
                }
                throw new Error(data.error || 'Failed to update agent status.');
            }

            const label = targetStatus === 'active' ? 'resumed' : 'paused';
            showToast(`Agent ${label} successfully.`);
            fetchAgents(false);
        } catch (err) {
            console.error('Status toggle error:', err);
            showToast(err.message, 'error');
        }
    }

    /**
     * Duplicate Agent (Enforces billing limits)
     */
    async function duplicateAgent(agentId) {
        // Intercept if organization reached quota
        if (state.quota && !state.quota.allowed) {
            openUpgradeModal();
            return;
        }

        try {
            const res = await fetch(`/api/agents/${agentId}/duplicate`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ id: agentId, action: 'duplicate' })
            });

            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                if (data?.upgrade_required) {
                    openUpgradeModal();
                    return;
                }
                throw new Error(data.error || 'Failed to duplicate agent.');
            }

            showToast('Agent duplicated successfully.');
            fetchAgents(false);
        } catch (err) {
            console.error('Duplicate error:', err);
            showToast(err.message, 'error');
        }
    }

    /**
     * Upgrade Plan Modal Management
     */
    function openUpgradeModal(customHeading = null, customMessage = null) {
        if (!elements.upgradeModal) return;

        if (customHeading && elements.upgradeNoticeHeading) {
            elements.upgradeNoticeHeading.textContent = customHeading;
        } else if (state.quota) {
            const plan = state.quota.plan_name || 'Free';
            const limit = state.quota.limit ?? 1;
            const activeUsed = state.quota.active_agents ?? state.quota.used ?? 0;
            const isInactive = state.quota.code === 'SUBSCRIPTION_INACTIVE';

            if (elements.upgradeNoticeHeading) {
                elements.upgradeNoticeHeading.textContent = isInactive
                    ? 'Subscription Inactive'
                    : `${plan} Plan Limit: ${activeUsed} / ${limit} Active Agents`;
            }
        }

        if (customMessage && elements.upgradeNoticeMessage) {
            elements.upgradeNoticeMessage.textContent = customMessage;
        } else if (state.quota && elements.upgradeNoticeMessage) {
            const limit = state.quota.limit ?? 1;
            elements.upgradeNoticeMessage.textContent = state.quota.reason ||
                `Your current plan allows up to ${limit} active agent${limit === 1 ? '' : 's'}. Upgrade your subscription to create and run additional active agents.`;
        }

        setModalScrollLock(true);
        elements.upgradeModal.hidden = false;
        elements.upgradeModal.style.display = 'flex';
        elements.upgradeModal.classList.add('open');
    }

    function closeUpgradeModal() {
        if (!elements.upgradeModal) return;
        setModalScrollLock(false);
        elements.upgradeModal.hidden = true;
        elements.upgradeModal.style.display = 'none';
        elements.upgradeModal.classList.remove('open');
    }

    /**
     * Delete Confirmation Modal
     */
    function openDeleteModal(agentId, agentName) {
        if (!agentId) return;
        state.pendingDeleteId = agentId;
        if (elements.deleteAgentName) elements.deleteAgentName.textContent = agentName || 'this agent';
        if (elements.deleteError) {
            elements.deleteError.hidden = true;
            elements.deleteError.textContent = '';
        }

        setModalScrollLock(true);
        elements.deleteModal.hidden = false;
        elements.deleteModal.style.display = 'flex';
        elements.deleteModal.classList.add('open');
    }

    function closeDeleteModal() {
        state.pendingDeleteId = null;
        setModalScrollLock(false);
        if (elements.deleteModal) {
            elements.deleteModal.hidden = true;
            elements.deleteModal.style.display = 'none';
            elements.deleteModal.classList.remove('open');
        }
        if (elements.deleteError) {
            elements.deleteError.hidden = true;
            elements.deleteError.textContent = '';
        }
    }

    async function handleConfirmDelete() {
        if (!state.pendingDeleteId) return;
        const id = state.pendingDeleteId;

        elements.confirmDelete.disabled = true;
        elements.confirmDelete.textContent = 'Deleting...';

        try {
            const res = await fetch(`/api/agents/${id}`, {
                method: 'DELETE',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ id })
            });

            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Failed to delete agent.');
            }

            closeDeleteModal();
            showToast('Agent deleted successfully.');
            fetchAgents(false);
        } catch (err) {
            console.error('Delete error:', err);
            if (elements.deleteError) {
                elements.deleteError.hidden = false;
                elements.deleteError.textContent = err.message || 'Could not delete agent.';
            }
        } finally {
            elements.confirmDelete.disabled = false;
            elements.confirmDelete.textContent = 'Delete Agent';
        }
    }

    /**
     * Create / Edit Modal Management
     */
    function openCreateModal() {
        // Enforce billing quota limit intercept
        if (state.quota && !state.quota.allowed) {
            openUpgradeModal();
            return;
        }

        state.editingAgentId = null;
        if (elements.form) elements.form.reset();
        if (elements.agentId) elements.agentId.value = '';
        if (elements.modalTitle) elements.modalTitle.textContent = 'Create AI Agent';
        if (elements.modalDescription) elements.modalDescription.textContent = 'Configure your AI agent for customer conversations.';
        if (elements.saveButton) {
            const span = elements.saveButton.querySelector('span');
            if (span) span.textContent = 'Create Agent';
            elements.saveButton.disabled = false;
        }
        if (elements.formError) {
            elements.formError.hidden = true;
            elements.formError.textContent = '';
        }

        // Defaults
        if (elements.agentIcon) elements.agentIcon.value = 'bot';
        if (elements.agentIconColor) elements.agentIconColor.value = 'indigo';
        if (elements.agentModel) elements.agentModel.value = 'qwen3:1.7b';

        updateAvatarPreview();
        setModalScrollLock(true);

        elements.modal.hidden = false;
        elements.modal.style.display = 'flex';
        elements.modal.classList.add('open');
        setTimeout(() => elements.agentName && elements.agentName.focus(), 50);
    }

    async function openEditModal(agentId) {
        if (!agentId) return;
        state.editingAgentId = agentId;
        if (elements.form) elements.form.reset();
        if (elements.agentId) elements.agentId.value = agentId;
        if (elements.modalTitle) elements.modalTitle.textContent = 'Edit AI Agent';
        if (elements.modalDescription) elements.modalDescription.textContent = 'Update agent parameters, avatar styling and knowledge settings.';
        if (elements.saveButton) {
            const span = elements.saveButton.querySelector('span');
            if (span) span.textContent = 'Save Changes';
            elements.saveButton.disabled = false;
        }
        if (elements.formError) {
            elements.formError.hidden = true;
            elements.formError.textContent = '';
        }

        // Find agent from local state or fetch
        let agent = state.agents.find(a => String(a.id) === String(agentId));
        if (!agent) {
            try {
                const res = await fetch(`/api/agents/?id=${agentId}`);
                const data = await res.json();
                agent = data.agent;
            } catch (e) {}
        }

        if (agent) {
            elements.agentName.value = agent.name || '';
            elements.agentType.value = agent.type || 'Website Chat';
            elements.agentDescription.value = agent.description || '';
            elements.agentIcon.value = agent.icon || 'bot';
            elements.agentIconColor.value = agent.icon_color || 'indigo';
            elements.agentSourceCount.value = agent.source_count || 1;
            elements.agentStatus.value = agent.status || 'active';
            elements.agentIndexedCount.value = agent.indexed_count || 0;
            elements.agentIndexedUnit.value = agent.indexed_unit || 'chunks';
            elements.agentModel.value = agent.model || 'qwen3:1.7b';
            elements.agentSlug.value = agent.slug || '';
            elements.agentWelcome.value = agent.welcome_message || '';
            elements.agentPrompt.value = agent.system_prompt || '';
            if (elements.agentKbOnlyMode) {
                elements.agentKbOnlyMode.checked = agent.kb_only_mode === undefined || agent.kb_only_mode === null
                    ? true
                    : Boolean(Number(agent.kb_only_mode));
            }
        } else if (elements.agentKbOnlyMode) {
            elements.agentKbOnlyMode.checked = true;
        }

        updateAvatarPreview();
        setModalScrollLock(true);

        elements.modal.hidden = false;
        elements.modal.style.display = 'flex';
        elements.modal.classList.add('open');
    }

    function closeModal() {
        state.editingAgentId = null;
        setModalScrollLock(false);
        if (elements.modal) {
            elements.modal.hidden = true;
            elements.modal.style.display = 'none';
            elements.modal.classList.remove('open');
        }
        if (elements.form) elements.form.reset();
        if (elements.formError) {
            elements.formError.hidden = true;
            elements.formError.textContent = '';
        }
    }

    async function handleFormSubmit(e) {
        e.preventDefault();

        const name = elements.agentName.value.trim();
        if (!name) {
            if (elements.formError) {
                elements.formError.hidden = false;
                elements.formError.textContent = 'Agent name is required.';
            }
            return;
        }

        const payload = {
            name,
            type: elements.agentType.value,
            description: elements.agentDescription.value.trim(),
            icon: elements.agentIcon.value,
            icon_color: elements.agentIconColor.value,
            source_count: parseInt(elements.agentSourceCount.value, 10) || 1,
            status: elements.agentStatus.value,
            indexed_count: parseInt(elements.agentIndexedCount.value, 10) || 0,
            indexed_unit: elements.agentIndexedUnit.value,
            model: elements.agentModel.value,
            slug: elements.agentSlug.value.trim(),
            welcome_message: elements.agentWelcome.value.trim(),
            system_prompt: elements.agentPrompt.value.trim(),
            kb_only_mode: elements.agentKbOnlyMode ? (elements.agentKbOnlyMode.checked ? 1 : 0) : 1
        };

        const isEdit = Boolean(state.editingAgentId);
        if (isEdit) {
            payload.id = state.editingAgentId;
        }

        elements.saveButton.disabled = true;
        const btnTextEl = elements.saveButton.querySelector('span');
        const origText = btnTextEl ? btnTextEl.textContent : 'Save';
        if (btnTextEl) btnTextEl.textContent = 'Saving...';

        try {
            const url = isEdit ? `/api/agents/${state.editingAgentId}` : '/api/agents/';
            const method = isEdit ? 'PATCH' : 'POST';

            const res = await fetch(url, {
                method,
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify(payload)
            });

            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.success) {
                if (data?.upgrade_required && elements.formError) {
                    elements.formError.hidden = false;
                    elements.formError.innerHTML = `
                        <span>${escapeHtml(data.error || 'Plan limit reached.')}</span>
                        <div style="margin-top:6px;">
                            <a href="/dashboard/billing/" style="color:#b91c1c; font-weight:700; text-decoration:underline;">Upgrade Subscription &rarr;</a>
                        </div>
                    `;
                    return;
                }
                throw new Error(data.error || 'Failed to save agent.');
            }

            closeModal();
            showToast(isEdit ? 'Agent updated successfully.' : 'Agent created successfully.');
            fetchAgents(false);
        } catch (err) {
            console.error('Agent save error:', err);
            if (elements.formError) {
                elements.formError.hidden = false;
                elements.formError.textContent = err.message || 'Failed to save agent.';
            }
        } finally {
            elements.saveButton.disabled = false;
            if (btnTextEl) btnTextEl.textContent = origText;
        }
    }

    /**
     * Initial Event Bindings
     */
    function init() {
        // Ensure all modals are completely closed on initial mount
        closeModal();
        closeDeleteModal();
        closeUpgradeModal();

        // Search & Tabs
        if (elements.search) {
            elements.search.addEventListener('input', handleSearchInput);
        }
        if (elements.clearSearchBtn) {
            elements.clearSearchBtn.addEventListener('click', () => {
                if (elements.search) elements.search.value = '';
                state.searchQuery = '';
                fetchAgents(false);
            });
        }
        document.querySelectorAll('.agents-tab').forEach(t => {
            t.addEventListener('click', handleTabClick);
        });

        // Retry button
        if (elements.retryBtn) {
            elements.retryBtn.addEventListener('click', () => fetchAgents(true));
        }

        // Create Buttons
        if (elements.createBtn) elements.createBtn.addEventListener('click', openCreateModal);
        if (elements.emptyCreateBtn) elements.emptyCreateBtn.addEventListener('click', openCreateModal);

        // Modal Controls
        if (elements.closeModal) elements.closeModal.addEventListener('click', closeModal);
        if (elements.cancelModal) elements.cancelModal.addEventListener('click', closeModal);
        if (elements.form) elements.form.addEventListener('submit', handleFormSubmit);

        // Live Avatar Preview Listeners
        if (elements.agentIcon) {
            elements.agentIcon.addEventListener('change', updateAvatarPreview);
        }
        if (elements.agentIconColor) {
            elements.agentIconColor.addEventListener('change', updateAvatarPreview);
        }

        // Auto Slug Suggestion Listener
        if (elements.agentName) {
            elements.agentName.addEventListener('input', handleNameInput);
        }

        // Upgrade Modal Controls
        if (elements.closeUpgradeModal) elements.closeUpgradeModal.addEventListener('click', closeUpgradeModal);
        if (elements.cancelUpgradeModal) elements.cancelUpgradeModal.addEventListener('click', closeUpgradeModal);

        // Delete Modal Controls
        if (elements.closeDeleteModal) elements.closeDeleteModal.addEventListener('click', closeDeleteModal);
        if (elements.cancelDelete) elements.cancelDelete.addEventListener('click', closeDeleteModal);
        if (elements.confirmDelete) elements.confirmDelete.addEventListener('click', handleConfirmDelete);

        // Table Delegated Clicks
        if (elements.tbody) {
            elements.tbody.addEventListener('click', handleTableClick);
        }

        // Outside Click & Escape Key Dismissals
        document.addEventListener('click', (e) => {
            if (!e.target.closest('.actions-cell-wrap')) {
                closeAllActionMenus();
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                closeAllActionMenus();
                if (elements.modal && !elements.modal.hidden) closeModal();
                if (elements.deleteModal && !elements.deleteModal.hidden) closeDeleteModal();
                if (elements.upgradeModal && !elements.upgradeModal.hidden) closeUpgradeModal();
            }
        });

        // Close on backdrop clicks
        document.querySelectorAll('[data-modal-close]').forEach(b => {
            b.addEventListener('click', closeModal);
        });
        document.querySelectorAll('[data-delete-modal-close]').forEach(b => {
            b.addEventListener('click', closeDeleteModal);
        });
        document.querySelectorAll('[data-upgrade-modal-close]').forEach(b => {
            b.addEventListener('click', closeUpgradeModal);
        });

        // Initial Data Fetch
        fetchAgents(true);
    }

    // Run on DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

})();
