let availableOrgs = [];
let availableModels = [];
let loadedAgents = [];
let activeAgent = null;
let currentPage = 1;
let perPage = 10;
let totalRecords = 0;
let totalPages = 1;

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('agents');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'AI Agents';

    // Check URL parameters (e.g. ?organization_id=2)
    const urlParams = new URLSearchParams(window.location.search);
    const initialOrg = urlParams.get('organization_id');

    loadAgents(1, initialOrg);

    // Filters
    document.getElementById('agentSearch')?.addEventListener('input', debounce(() => loadAgents(1), 250));
    document.getElementById('agentTenantFilter')?.addEventListener('change', () => loadAgents(1));
    document.getElementById('agentStatusFilter')?.addEventListener('change', () => loadAgents(1));
    document.getElementById('agentModelFilter')?.addEventListener('change', () => loadAgents(1));
    document.getElementById('agentsPerPageSelect')?.addEventListener('change', (e) => {
        perPage = parseInt(e.target.value, 10) || 10;
        loadAgents(1);
    });

    // Export CSV
    document.getElementById('btnExportAgents')?.addEventListener('click', exportAgentsCSV);

    // Modal submit listeners
    document.getElementById('btnSubmitAddAgent')?.addEventListener('click', submitAddAgent);
    document.getElementById('btnSubmitEditAgent')?.addEventListener('click', submitEditAgent);
    document.getElementById('btnSubmitConfigModel')?.addEventListener('click', submitConfigModel);
    document.getElementById('btnSubmitChannels')?.addEventListener('click', submitChannels);

    // Setup action dropdown
    setupAgentActionDropdown();

    document.addEventListener('click', (e) => {
        if (!e.target.closest('#agentActionDropdown') && !e.target.closest('.btn-dots-action')) {
            closeAgentActionDropdown();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeAgentActionDropdown();
    });

    window.addEventListener('resize', closeAgentActionDropdown);
    window.addEventListener('scroll', closeAgentActionDropdown, true);
});

function debounce(fn, delay) {
    let timer;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), delay);
    };
}

async function loadAgents(page = 1, forceOrg = null) {
    currentPage = page;
    const search = document.getElementById('agentSearch')?.value.trim() || '';
    const orgId = forceOrg !== null ? forceOrg : (document.getElementById('agentTenantFilter')?.value || '');
    const status = document.getElementById('agentStatusFilter')?.value || '';
    const model = document.getElementById('agentModelFilter')?.value || '';
    const tbody = document.getElementById('agentsTableBody');

    try {
        const query = new URLSearchParams({
            search,
            organization_id: orgId,
            status,
            model,
            page: currentPage.toString(),
            per_page: perPage.toString()
        });

        const res = await fetch(`/api/admin/agents/index.php?${query.toString()}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load agents', 'error');
            return;
        }

        availableOrgs = data.organizations || [];
        availableModels = data.models || [];
        populateFilterDropdowns(orgId);

        loadedAgents = data.agents || [];
        const pagination = data.pagination || { total: loadedAgents.length, page: 1, per_page: perPage, total_pages: 1 };
        totalRecords = pagination.total;
        totalPages = pagination.total_pages;

        renderAgentsTable(loadedAgents);
        renderPagination(pagination);

    } catch (err) {
        AdminShell.showToast('Network error loading fleet', 'error');
    }
}

function renderAgentsTable(agents) {
    const tbody = document.getElementById('agentsTableBody');
    if (!tbody) return;

    if (agents.length === 0) {
        tbody.innerHTML = '<tr><td colspan="8" style="text-align:center; padding:36px; color:var(--admin-text-muted);">No AI agents found matching criteria.</td></tr>';
        return;
    }

    let html = '';
    agents.forEach(a => {
        // Status dot styling
        let statusClass = 'status-active';
        let statusLabel = 'Active';
        if (a.status === 'paused') {
            statusClass = 'status-paused';
            statusLabel = 'Paused';
        } else if (a.status === 'inactive') {
            statusClass = 'status-inactive';
            statusLabel = 'Inactive';
        }

        // Render channel badges
        const channels = a.channels || ['web'];
        let channelsHtml = '<div class="channel-badges-wrap">';
        if (channels.includes('whatsapp')) {
            channelsHtml += `<span class="channel-icon-pill channel-icon-whatsapp" title="WhatsApp Business"><svg viewBox="0 0 24 24"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path></svg></span>`;
        }
        if (channels.includes('web')) {
            channelsHtml += `<span class="channel-icon-pill channel-icon-web" title="Web Chat Widget"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><line x1="2" y1="12" x2="22" y2="12"></line></svg></span>`;
        }
        if (channels.includes('telegram')) {
            channelsHtml += `<span class="channel-icon-pill channel-icon-telegram" title="Telegram Bot"><svg viewBox="0 0 24 24"><line x1="22" y1="2" x2="11" y2="13"></line><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon></svg></span>`;
        }
        channelsHtml += '</div>';

        const messagesFormatted = Number(a.messages_count || 0).toLocaleString();

        html += `
            <tr class="agent-table-row" data-id="${a.id}">
                <td>
                    <div class="entity-cell">
                        <div class="bot-avatar-circle" style="border-color: hsl(${a.avatar_hue || 230}, 65%, 75%); color: hsl(${a.avatar_hue || 230}, 75%, 45%);">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="3" y="11" width="18" height="10" rx="2"></rect>
                                <circle cx="12" cy="5" r="2"></circle>
                                <path d="M12 7v4"></path>
                                <line x1="8" y1="16" x2="8" y2="16"></line>
                                <line x1="16" y1="16" x2="16" y2="16"></line>
                            </svg>
                        </div>
                        <div>
                            <div class="entity-info-name">${escapeHtml(a.name)}</div>
                            <div class="entity-info-sub">${escapeHtml(a.slug || '')}</div>
                        </div>
                    </div>
                </td>
                <td style="font-weight:600;">${escapeHtml(a.organization_name || '-')}</td>
                <td>
                    <span style="font-size:0.8125rem; font-weight:600; color:var(--admin-text-main);">${escapeHtml(a.model_label || a.model || 'Default LLM')}</span>
                </td>
                <td>${channelsHtml}</td>
                <td style="font-weight:600;">${messagesFormatted}</td>
                <td>
                    <span class="status-dot-pill ${statusClass}">
                        <span class="dot"></span>
                        <span>${statusLabel}</span>
                    </span>
                </td>
                <td style="font-size:0.8125rem; color:var(--admin-text-muted);">${escapeHtml(a.last_activity_human || 'Never')}</td>
                <td style="text-align:right;">
                    <button type="button" class="btn-dots-action" data-id="${a.id}" aria-label="Agent actions" title="Actions">
                        •••
                    </button>
                </td>
            </tr>
        `;
    });

    tbody.innerHTML = html;

    // Attach 3-dots action handlers
    tbody.querySelectorAll('.btn-dots-action').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            const id = parseInt(btn.dataset.id, 10);
            const agent = loadedAgents.find(item => item.id === id);
            if (agent) {
                openAgentActionDropdown(btn, agent);
            }
        });
    });
}

function populateFilterDropdowns(selectedOrgId = null) {
    const orgSelect = document.getElementById('agentTenantFilter');
    if (orgSelect && orgSelect.options.length <= 1) {
        availableOrgs.forEach(o => {
            const opt = document.createElement('option');
            opt.value = o.id;
            opt.textContent = o.name;
            if (selectedOrgId && String(o.id) === String(selectedOrgId)) {
                opt.selected = true;
            }
            orgSelect.appendChild(opt);
        });
    }

    const modelSelect = document.getElementById('agentModelFilter');
    if (modelSelect && modelSelect.options.length <= 1) {
        availableModels.forEach(m => {
            const opt = document.createElement('option');
            opt.value = m;
            opt.textContent = m;
            modelSelect.appendChild(opt);
        });
    }
}

function renderPagination(p) {
    const infoEl = document.getElementById('agentsPaginationInfo');
    const navEl = document.getElementById('agentsPaginationNav');
    if (!infoEl || !navEl) return;

    const start = p.total === 0 ? 0 : (p.page - 1) * p.per_page + 1;
    const end = Math.min(p.page * p.per_page, p.total);
    infoEl.textContent = `Showing ${start}-${end} of ${p.total.toLocaleString()} agents`;

    let html = '';
    const current = p.page;
    const pages = p.total_pages;

    html += `<button type="button" class="btn-page-nav" ${current <= 1 ? 'disabled' : ''} onclick="loadAgents(${current - 1})" aria-label="Previous page">‹</button>`;

    for (let i = 1; i <= pages; i++) {
        if (i === 1 || i === pages || (i >= current - 1 && i <= current + 1)) {
            html += `<button type="button" class="btn-page-nav ${i === current ? 'active' : ''}" onclick="loadAgents(${i})">${i}</button>`;
        } else if (i === current - 2 || i === current + 2) {
            html += `<span style="padding:0 4px; color:var(--admin-text-muted);">…</span>`;
        }
    }

    html += `<button type="button" class="btn-page-nav" ${current >= pages ? 'disabled' : ''} onclick="loadAgents(${current + 1})" aria-label="Next page">›</button>`;
    navEl.innerHTML = html;
}

// -----------------------------------------------------------------------------
// Action Dropdown Logic
// -----------------------------------------------------------------------------

function openAgentActionDropdown(anchorBtn, agent) {
    activeAgent = agent;
    const dropdown = document.getElementById('agentActionDropdown');
    if (!dropdown) return;

    document.querySelectorAll('.btn-dots-action.active').forEach(b => b.classList.remove('active'));
    anchorBtn.classList.add('active');

    // Update status toggle label
    const toggleLabel = document.getElementById('actAgentToggleStatusText');
    if (toggleLabel) {
        toggleLabel.textContent = agent.status === 'active' ? 'Pause Agent' : 'Activate Agent';
    }

    dropdown.style.display = 'block';
    dropdown.classList.add('show');

    const rect = anchorBtn.getBoundingClientRect();
    const dropdownWidth = dropdown.offsetWidth || 210;
    const dropdownHeight = dropdown.offsetHeight || 360;

    let left = rect.right - dropdownWidth;
    let top = rect.bottom + 6;

    if (top + dropdownHeight > window.innerHeight) {
        top = rect.top - dropdownHeight - 6;
    }
    if (left < 10) left = 10;

    dropdown.style.left = `${left}px`;
    dropdown.style.top = `${top}px`;
}

function closeAgentActionDropdown() {
    const dropdown = document.getElementById('agentActionDropdown');
    if (dropdown) {
        dropdown.classList.remove('show');
        dropdown.style.display = 'none';
    }
    document.querySelectorAll('.btn-dots-action.active').forEach(b => b.classList.remove('active'));
}

function setupAgentActionDropdown() {
    // 1. View Agent Details
    document.getElementById('actAgentViewDetails')?.addEventListener('click', () => {
        if (!activeAgent) return;
        closeAgentActionDropdown();
        openViewAgentDetailsModal(activeAgent);
    });

    // 2. Edit Agent
    document.getElementById('actAgentEdit')?.addEventListener('click', () => {
        if (!activeAgent) return;
        closeAgentActionDropdown();
        openEditAgentModal(activeAgent);
    });

    // 3. Test / Preview Agent
    document.getElementById('actAgentTestPreview')?.addEventListener('click', () => {
        if (!activeAgent) return;
        closeAgentActionDropdown();
        openTestPreviewModal(activeAgent);
    });

    // 4. Configure Model
    document.getElementById('actAgentConfigModel')?.addEventListener('click', () => {
        if (!activeAgent) return;
        closeAgentActionDropdown();
        openConfigModelModal(activeAgent);
    });

    // 5. Manage Channels
    document.getElementById('actAgentManageChannels')?.addEventListener('click', () => {
        if (!activeAgent) return;
        closeAgentActionDropdown();
        openManageChannelsModal(activeAgent);
    });

    // 6. View Conversations
    document.getElementById('actAgentViewConversations')?.addEventListener('click', () => {
        if (!activeAgent) return;
        closeAgentActionDropdown();
        window.location.href = `/admin/conversations/?bot_id=${activeAgent.id}`;
    });

    // 7. View Analytics & Costs
    document.getElementById('actAgentViewAnalytics')?.addEventListener('click', () => {
        if (!activeAgent) return;
        closeAgentActionDropdown();
        window.location.href = `/admin/usage/?bot_id=${activeAgent.id}`;
    });

    // 8. Activate / Pause Agent
    document.getElementById('actAgentToggleStatus')?.addEventListener('click', async () => {
        if (!activeAgent) return;
        const agent = activeAgent;
        closeAgentActionDropdown();

        const isActive = agent.status === 'active';
        const newStatus = isActive ? 'paused' : 'active';
        const verb = isActive ? 'pause' : 'activate';

        try {
            const res = await fetch('/api/admin/agents/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: AdminShell.getCsrfHeaders(),
                body: JSON.stringify({ action: 'toggle_status', bot_id: agent.id, status: newStatus })
            });
            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast(data.message || `Agent ${verb}d successfully`);
                loadAgents(currentPage);
            } else {
                AdminShell.showToast(data.error || 'Failed to update agent status', 'error');
            }
        } catch (_) {
            AdminShell.showToast('Network error updating status', 'error');
        }
    });

    // 9. Duplicate Agent
    document.getElementById('actAgentDuplicate')?.addEventListener('click', async () => {
        if (!activeAgent) return;
        const agent = activeAgent;
        closeAgentActionDropdown();

        const ok = await AdminShell.confirmAction({
            title: 'Duplicate AI Agent',
            message: `Duplicate agent '${agent.name}' for ${agent.organization_name}?`,
            confirmText: 'Duplicate Agent',
        });
        if (!ok) return;

        try {
            const res = await fetch('/api/admin/agents/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: AdminShell.getCsrfHeaders(),
                body: JSON.stringify({ action: 'duplicate_agent', bot_id: agent.id })
            });
            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast(data.message || 'Agent duplicated successfully');
                loadAgents(1);
            } else {
                AdminShell.showToast(data.error || 'Failed to duplicate agent', 'error');
            }
        } catch (_) {
            AdminShell.showToast('Network error duplicating agent', 'error');
        }
    });

    // 10. Restart / Retry Failed Jobs
    document.getElementById('actAgentRetryJobs')?.addEventListener('click', async () => {
        if (!activeAgent) return;
        const agent = activeAgent;
        closeAgentActionDropdown();

        try {
            const res = await fetch('/api/admin/agents/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: AdminShell.getCsrfHeaders(),
                body: JSON.stringify({ action: 'retry_jobs', bot_id: agent.id })
            });
            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast(data.message || 'Knowledge base indexing restarted');
            } else {
                AdminShell.showToast(data.error || 'Failed to retry jobs', 'error');
            }
        } catch (_) {
            AdminShell.showToast('Network error retrying jobs', 'error');
        }
    });

    // 11. Delete Agent
    document.getElementById('actAgentDelete')?.addEventListener('click', async () => {
        if (!activeAgent) return;
        const agent = activeAgent;
        closeAgentActionDropdown();

        let summaryLines = `This will deactivate the AI agent and permanently purge its documents and conversation logs after 72 hours.`;
        try {
            const sumRes = await fetch(`/api/admin/agents/index.php?action=deletion_summary&bot_id=${agent.id}`, { credentials: 'same-origin' });
            const sumData = await sumRes.json();
            if (sumRes.ok && sumData.success && sumData.summary) {
                const s = sumData.summary;
                summaryLines = [
                    `Impact Summary (permanent purge in ${sumData.retention_hours || 72} hours):`,
                    `• Knowledge documents: ${s.knowledge_documents}`,
                    `• Conversations: ${s.conversations} | Leads: ${s.leads}`,
                ].join('\n');
            }
        } catch (_) {}

        const ok = await AdminShell.confirmAction({
            title: 'Delete AI Agent',
            message: `Are you sure you want to delete AI agent '${agent.name}'?\n\n${summaryLines}`,
            confirmText: 'Queue for Deletion',
            danger: true,
        });
        if (!ok) return;

        try {
            const res = await fetch('/api/admin/agents/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: AdminShell.getCsrfHeaders(),
                body: JSON.stringify({ action: 'delete_agent', bot_id: agent.id })
            });
            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast(data.message || 'Agent permanently deleted');
                loadAgents(currentPage);
            } else {
                AdminShell.showToast(data.error || 'Failed to delete agent', 'error');
            }
        } catch (_) {
            AdminShell.showToast('Network error deleting agent', 'error');
        }
    });
}

// -----------------------------------------------------------------------------
// Modals Functions
// -----------------------------------------------------------------------------

function openAddAgentModal() {
    const orgSelect = document.getElementById('addAgentOrg');
    orgSelect.innerHTML = '';
    availableOrgs.forEach(o => {
        const opt = document.createElement('option');
        opt.value = o.id;
        opt.textContent = o.name;
        orgSelect.appendChild(opt);
    });

    document.getElementById('addAgentForm')?.reset();
    document.getElementById('addAgentModal').style.display = 'flex';
}

function closeAddAgentModal() {
    document.getElementById('addAgentModal').style.display = 'none';
}

async function submitAddAgent() {
    const orgId = parseInt(document.getElementById('addAgentOrg').value, 10);
    const name = document.getElementById('addAgentName').value.trim();
    const model = document.getElementById('addAgentModel').value;
    const prompt = document.getElementById('addAgentPrompt').value.trim();
    const welcome = document.getElementById('addAgentWelcome').value.trim();

    if (!orgId || !name) {
        AdminShell.showToast('Organization and agent name are required', 'error');
        return;
    }

    const btn = document.getElementById('btnSubmitAddAgent');
    btn.disabled = true;
    btn.textContent = 'Provisioning...';

    try {
        const res = await fetch('/api/admin/agents/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({
                action: 'create_agent',
                organization_id: orgId,
                name,
                model,
                system_prompt: prompt,
                welcome_message: welcome
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'AI agent provisioned successfully');
            closeAddAgentModal();
            loadAgents(1);
        } else {
            AdminShell.showToast(data.error || 'Failed to create agent', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error creating agent', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Create Agent';
    }
}

function openViewAgentDetailsModal(agent) {
    const body = document.getElementById('viewAgentDetailsBody');
    if (!body) return;

    body.innerHTML = `
        <div style="display:flex; align-items:center; gap:16px; margin-bottom:20px; padding-bottom:16px; border-bottom:1px solid #f1f5f9;">
            <div class="bot-avatar-circle" style="width:48px; height:48px; font-size:1.1rem;">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:26px; height:26px;">
                    <rect x="3" y="11" width="18" height="10" rx="2"></rect>
                    <circle cx="12" cy="5" r="2"></circle>
                    <path d="M12 7v4"></path>
                </svg>
            </div>
            <div>
                <h4 style="font-size:1.15rem; font-weight:700; margin-bottom:4px;">${escapeHtml(agent.name)}</h4>
                <div style="font-size:0.85rem; color:var(--admin-text-muted);">${escapeHtml(agent.organization_name)} &bull; ${escapeHtml(agent.model_label || agent.model)}</div>
            </div>
        </div>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px; font-size:0.875rem; margin-bottom:18px;">
            <div>
                <span style="color:var(--admin-text-muted); display:block; font-size:0.775rem;">MESSAGES PROCESSED</span>
                <strong>${Number(agent.messages_count || 0).toLocaleString()}</strong>
            </div>
            <div>
                <span style="color:var(--admin-text-muted); display:block; font-size:0.775rem;">CONVERSATIONS</span>
                <strong>${Number(agent.conversations_count || 0).toLocaleString()}</strong>
            </div>
            <div>
                <span style="color:var(--admin-text-muted); display:block; font-size:0.775rem;">KNOWLEDGE BASE DOCUMENTS</span>
                <strong>${Number(agent.documents_count || 0)} indexed</strong>
            </div>
            <div>
                <span style="color:var(--admin-text-muted); display:block; font-size:0.775rem;">STATUS</span>
                <strong>${escapeHtml(agent.status || 'active')}</strong>
            </div>
        </div>
        <div style="background:#f8fafc; padding:12px 16px; border-radius:8px; border:1px solid #e2e8f0; margin-bottom:16px;">
            <span style="color:var(--admin-text-muted); display:block; font-size:0.75rem; font-weight:600; margin-bottom:4px;">PUBLIC EMBED KEY</span>
            <code style="font-size:0.8rem; word-break:break-all;">${escapeHtml(agent.public_key || 'No active public key')}</code>
        </div>
        <div>
            <span style="color:var(--admin-text-muted); display:block; font-size:0.75rem; font-weight:600; margin-bottom:4px;">SYSTEM PROMPT PREVIEW</span>
            <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:8px; padding:10px 14px; font-size:0.8rem; max-height:140px; overflow-y:auto; line-height:1.4;">
                ${escapeHtml(agent.system_prompt || 'No system prompt defined')}
            </div>
        </div>
    `;

    document.getElementById('viewAgentDetailsModal').style.display = 'flex';
}

function closeViewAgentDetailsModal() {
    document.getElementById('viewAgentDetailsModal').style.display = 'none';
}

function openEditAgentModal(agent) {
    document.getElementById('editAgentId').value = agent.id;
    document.getElementById('editAgentName').value = agent.name || '';
    document.getElementById('editAgentSlug').value = agent.slug || '';
    document.getElementById('editAgentWelcome').value = agent.welcome_message || '';

    document.getElementById('editAgentModal').style.display = 'flex';
}

function closeEditAgentModal() {
    document.getElementById('editAgentModal').style.display = 'none';
}

async function submitEditAgent() {
    const botId = parseInt(document.getElementById('editAgentId').value, 10);
    const name = document.getElementById('editAgentName').value.trim();
    const slug = document.getElementById('editAgentSlug').value.trim();
    const welcome = document.getElementById('editAgentWelcome').value.trim();

    if (!name) {
        AdminShell.showToast('Agent name is required', 'error');
        return;
    }

    const btn = document.getElementById('btnSubmitEditAgent');
    btn.disabled = true;

    try {
        const res = await fetch('/api/admin/agents/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({ action: 'update_agent', bot_id: botId, name, slug, welcome_message: welcome })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('Agent updated successfully');
            closeEditAgentModal();
            loadAgents(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to update agent', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error saving agent', 'error');
    } finally {
        btn.disabled = false;
    }
}

function openConfigModelModal(agent) {
    document.getElementById('configModelBotId').value = agent.id;
    document.getElementById('configModelSelect').value = agent.model || 'qwen3:1.7b';
    document.getElementById('configModelPrompt').value = agent.system_prompt || '';

    document.getElementById('configModelModal').style.display = 'flex';
}

function closeConfigModelModal() {
    document.getElementById('configModelModal').style.display = 'none';
}

async function submitConfigModel() {
    const botId = parseInt(document.getElementById('configModelBotId').value, 10);
    const model = document.getElementById('configModelSelect').value;
    const prompt = document.getElementById('configModelPrompt').value;

    const btn = document.getElementById('btnSubmitConfigModel');
    btn.disabled = true;

    try {
        const res = await fetch('/api/admin/agents/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({ action: 'update_model', bot_id: botId, model, system_prompt: prompt })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('Model & prompt configuration saved');
            closeConfigModelModal();
            loadAgents(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to save configuration', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error saving configuration', 'error');
    } finally {
        btn.disabled = false;
    }
}

function openManageChannelsModal(agent) {
    document.getElementById('channelBotId').value = agent.id;
    const channels = agent.channels || ['web'];
    document.getElementById('chanWhatsapp').checked = channels.includes('whatsapp');
    document.getElementById('chanTelegram').checked = channels.includes('telegram');

    document.getElementById('manageChannelsModal').style.display = 'flex';
}

function closeManageChannelsModal() {
    document.getElementById('manageChannelsModal').style.display = 'none';
}

async function submitChannels() {
    const botId = parseInt(document.getElementById('channelBotId').value, 10);
    const whatsapp = document.getElementById('chanWhatsapp').checked;
    const telegram = document.getElementById('chanTelegram').checked;

    const btn = document.getElementById('btnSubmitChannels');
    btn.disabled = true;

    try {
        const res = await fetch('/api/admin/agents/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({
                action: 'manage_channels',
                bot_id: botId,
                channels: { whatsapp, telegram }
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('Channels updated successfully');
            closeManageChannelsModal();
            loadAgents(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to update channels', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error saving channels', 'error');
    } finally {
        btn.disabled = false;
    }
}

function openTestPreviewModal(agent) {
    const modal = document.getElementById('testPreviewModal');
    const title = document.getElementById('testPreviewTitle');
    const iframe = document.getElementById('previewIframe');

    if (title) title.textContent = `Preview Agent: ${agent.name}`;
    if (iframe) {
        iframe.src = `/widget/preview.html?bot_id=${agent.id}`;
    }

    modal.style.display = 'flex';
}

function closeTestPreviewModal() {
    const modal = document.getElementById('testPreviewModal');
    const iframe = document.getElementById('previewIframe');
    if (iframe) iframe.src = 'about:blank';
    modal.style.display = 'none';
}

function exportAgentsCSV() {
    if (loadedAgents.length === 0) {
        AdminShell.showToast('No agent records to export', 'warning');
        return;
    }

    const headers = ['ID', 'Name', 'Tenant', 'Model', 'Channels', 'Messages', 'Status', 'Last Activity'];
    const rows = loadedAgents.map(a => [
        a.id,
        `"${(a.name || '').replace(/"/g, '""')}"`,
        `"${(a.organization_name || '').replace(/"/g, '""')}"`,
        `"${(a.model_label || a.model || '').replace(/"/g, '""')}"`,
        `"${(a.channels || []).join(', ')}"`,
        a.messages_count || 0,
        a.status || 'active',
        `"${a.last_activity_human || 'Never'}"`
    ]);

    const csvContent = 'data:text/csv;charset=utf-8,' + [headers.join(','), ...rows.map(e => e.join(','))].join('\n');
    const encodedUri = encodeURI(csvContent);
    const link = document.createElement('a');
    link.setAttribute('href', encodedUri);
    link.setAttribute('download', `agents_export_${new Date().toISOString().substring(0, 10)}.csv`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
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
