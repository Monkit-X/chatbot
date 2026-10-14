/**
 * Contacts & Leads Module Frontend
 * Monk IT X AI Platform
 */

(() => {
    'use strict';

    // Application state
    let activeTab = 'leads';
    let leads = [];
    let contacts = [];

    let cachedAgents = [];
    let cachedAssignees = [];

    const leadState = {
        page: 1,
        perPage: 20,
        status: '',
        botId: '',
        assignedUserId: '',
        search: '',
        total: 0,
        totalPages: 0
    };

    const contactState = {
        page: 1,
        perPage: 20,
        search: '',
        total: 0,
        totalPages: 0
    };

    let activeDetailLeadId = null;
    let activeDetailContactId = null;
    let pendingDeleteAction = null;
    let searchDebounceTimer = null;

    document.addEventListener('DOMContentLoaded', () => {
        initTabs();
        initLeadEvents();
        initContactEvents();
        initModals();
        loadInitialData();
    });

    /* ==========================================================================
       INITIALIZATION & DATA LOADING
       ========================================================================== */

    async function loadInitialData() {
        await Promise.all([
            loadAgents(),
            loadAssignees()
        ]);

        populateFilterDropdowns();
        loadLeads();
    }

    async function loadAgents() {
        try {
            const response = await fetch('/api/leads/agents/');
            const data = await response.json();
            if (response.ok && data.success) {
                cachedAgents = Array.isArray(data.bots) ? data.bots : [];
            }
        } catch (err) {
            console.error('Failed to load agents:', err);
            cachedAgents = [];
        }
    }

    async function loadAssignees() {
        try {
            const response = await fetch('/api/leads/assignees/');
            const data = await response.json();
            if (response.ok && data.success) {
                cachedAssignees = Array.isArray(data.members) ? data.members : [];
            }
        } catch (err) {
            console.error('Failed to load assignees:', err);
            cachedAssignees = [];
        }
    }

    function populateFilterDropdowns() {
        // Agent filter in leads toolbar
        const botFilter = document.getElementById('leadBotFilter');
        if (botFilter) {
            botFilter.innerHTML = '<option value="">All Agents</option>';
            cachedAgents.forEach(bot => {
                const opt = document.createElement('option');
                opt.value = String(bot.id);
                opt.textContent = bot.name;
                botFilter.appendChild(opt);
            });
        }

        // Assignee filter in leads toolbar
        const assigneeFilter = document.getElementById('leadAssigneeFilter');
        if (assigneeFilter) {
            assigneeFilter.innerHTML = '<option value="">All Assignees</option>';
            cachedAssignees.forEach(user => {
                const opt = document.createElement('option');
                opt.value = String(user.id);
                opt.textContent = user.name;
                assigneeFilter.appendChild(opt);
            });
        }
    }

    /* ==========================================================================
       TAB SWITCHING
       ========================================================================== */

    function initTabs() {
        const tabLeadsBtn = document.getElementById('tabLeadsBtn');
        const tabContactsBtn = document.getElementById('tabContactsBtn');
        const leadsView = document.getElementById('leadsViewSection');
        const contactsView = document.getElementById('contactsViewSection');

        if (tabLeadsBtn && tabContactsBtn) {
            tabLeadsBtn.addEventListener('click', () => {
                activeTab = 'leads';
                tabLeadsBtn.classList.add('active');
                tabContactsBtn.classList.remove('active');
                leadsView.hidden = false;
                contactsView.hidden = true;
                closeLeadDetail();
                closeContactDetail();
                loadLeads();
            });

            tabContactsBtn.addEventListener('click', () => {
                activeTab = 'contacts';
                tabContactsBtn.classList.add('active');
                tabLeadsBtn.classList.remove('active');
                contactsView.hidden = false;
                leadsView.hidden = true;
                closeLeadDetail();
                closeContactDetail();
                loadContacts();
            });
        }
    }

    /* ==========================================================================
       LEADS MODULE
       ========================================================================== */

    function initLeadEvents() {
        const searchInput = document.getElementById('leadSearch');
        const statusFilter = document.getElementById('leadStatusFilter');
        const botFilter = document.getElementById('leadBotFilter');
        const assigneeFilter = document.getElementById('leadAssigneeFilter');
        const clearBtn = document.getElementById('clearLeadFilters');
        const addLeadBtn = document.getElementById('addLeadButton');
        const closeDetailBtn = document.getElementById('closeLeadDetail');

        if (searchInput) {
            searchInput.addEventListener('input', () => {
                clearTimeout(searchDebounceTimer);
                searchDebounceTimer = setTimeout(() => {
                    leadState.search = searchInput.value.trim();
                    leadState.page = 1;
                    loadLeads();
                }, 250);
            });
        }

        if (statusFilter) {
            statusFilter.addEventListener('change', () => {
                leadState.status = statusFilter.value;
                leadState.page = 1;
                loadLeads();
            });
        }

        if (botFilter) {
            botFilter.addEventListener('change', () => {
                leadState.botId = botFilter.value;
                leadState.page = 1;
                loadLeads();
            });
        }

        if (assigneeFilter) {
            assigneeFilter.addEventListener('change', () => {
                leadState.assignedUserId = assigneeFilter.value;
                leadState.page = 1;
                loadLeads();
            });
        }

        if (clearBtn) {
            clearBtn.addEventListener('click', () => {
                leadState.status = '';
                leadState.botId = '';
                leadState.assignedUserId = '';
                leadState.search = '';
                leadState.page = 1;

                if (searchInput) searchInput.value = '';
                if (statusFilter) statusFilter.value = '';
                if (botFilter) botFilter.value = '';
                if (assigneeFilter) assigneeFilter.value = '';

                loadLeads();
            });
        }

        if (addLeadBtn) {
            addLeadBtn.addEventListener('click', () => {
                openCreateLeadModal();
            });
        }

        if (closeDetailBtn) {
            closeDetailBtn.addEventListener('click', (e) => {
                closeLeadDetail(e);
            });
        }
    }

    async function loadLeads() {
        const loading = document.getElementById('leadsLoading');
        const empty = document.getElementById('leadsEmpty');
        const wrapper = document.getElementById('leadsTableWrapper');
        const pagination = document.getElementById('leadsPagination');

        if (loading) loading.hidden = false;
        if (empty) empty.hidden = true;
        if (wrapper) wrapper.hidden = true;
        if (pagination) pagination.hidden = true;

        try {
            const params = new URLSearchParams();
            params.set('page', String(leadState.page));
            params.set('per_page', String(leadState.perPage));

            if (leadState.status) params.set('status', leadState.status);
            if (leadState.botId) params.set('bot_id', leadState.botId);
            if (leadState.assignedUserId) params.set('assigned_user_id', leadState.assignedUserId);
            if (leadState.search) params.set('search', leadState.search);

            const response = await fetch(`/api/leads/?${params.toString()}`);
            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to load leads.');
            }

            leads = Array.isArray(data.leads) ? data.leads : [];
            leadState.total = Number(data.pagination?.total || 0);
            leadState.totalPages = Number(data.pagination?.total_pages || 0);
            leadState.page = Number(data.pagination?.page || leadState.page);

            renderLeads();
        } catch (err) {
            console.error('Leads load error:', err);
            if (loading) loading.hidden = true;
            if (empty) {
                empty.hidden = false;
                empty.querySelector('.leads-empty-title').textContent = 'Unable to load leads';
                empty.querySelector('.leads-empty-text').textContent = err.message || 'Please check your connection and try again.';
            }
        }
    }

    function renderLeads() {
        const loading = document.getElementById('leadsLoading');
        const empty = document.getElementById('leadsEmpty');
        const wrapper = document.getElementById('leadsTableWrapper');
        const tbody = document.getElementById('leadsTableBody');
        const countSpan = document.getElementById('leadCount');

        if (loading) loading.hidden = true;

        if (countSpan) {
            countSpan.textContent = `${leadState.total} ${leadState.total === 1 ? 'lead' : 'leads'}`;
        }

        // Update Lead Pipeline counts dynamically if leads present
        if (leads && leads.length > 0) {
            const countNew = leads.filter(l => String(l.status).toUpperCase() === 'NEW').length;
            const countContacted = leads.filter(l => String(l.status).toUpperCase() === 'CONTACTED').length;
            const countQualified = leads.filter(l => String(l.status).toUpperCase() === 'QUALIFIED').length;
            const countProposal = leads.filter(l => String(l.status).toUpperCase() === 'PROPOSAL').length;
            const countConverted = leads.filter(l => String(l.status).toUpperCase() === 'CONVERTED').length;

            const pNew = document.getElementById('pipelineCountNew');
            const pCont = document.getElementById('pipelineCountContacted');
            const pQual = document.getElementById('pipelineCountQualified');
            const pProp = document.getElementById('pipelineCountProposal');
            const pConv = document.getElementById('pipelineCountConverted');

            if (pNew && countNew > 0) pNew.textContent = countNew;
            if (pCont && countContacted > 0) pCont.textContent = countContacted;
            if (pQual && countQualified > 0) pQual.textContent = countQualified;
            if (pProp && countProposal > 0) pProp.textContent = countProposal;
            if (pConv && countConverted > 0) pConv.textContent = countConverted;
        }

        if (!leads.length) {
            if (wrapper) wrapper.hidden = true;
            if (empty) {
                empty.hidden = false;
                empty.querySelector('.leads-empty-title').textContent = 'No leads found';
                empty.querySelector('.leads-empty-text').textContent =
                    leadState.search || leadState.status || leadState.botId || leadState.assignedUserId
                        ? 'No leads match the current filters. Try resetting your search.'
                        : 'Leads captured through your AI agents or created manually will appear here.';
            }
            renderPagination('lead');
            return;
        }

        if (empty) empty.hidden = true;
        if (wrapper) wrapper.hidden = false;

        if (tbody) {
            tbody.innerHTML = leads.map(lead => {
                const name = escapeHtml(lead.name || 'Unnamed Lead');
                const email = escapeHtml(lead.email || '—');
                const phone = escapeHtml(lead.phone || '—');
                const botName = escapeHtml(lead.bot_name || 'Agent');
                const assigneeName = escapeHtml(lead.assignee_name || 'Unassigned');
                const source = escapeHtml(lead.metadata?.source || '—');
                const status = String(lead.status || 'NEW').toUpperCase();
                const statusClass = getStatusClass(status);
                const score = lead.lead_score !== null && lead.lead_score !== undefined
                    ? `<span class="lead-score ${lead.lead_score >= 70 ? 'high' : lead.lead_score >= 40 ? 'medium' : ''}">${escapeHtml(String(lead.lead_score))}</span>`
                    : '<span style="color:#9ca3af;">—</span>';
                const created = formatDateTime(lead.created_at);

                return `
                    <tr class="lead-row" data-lead-id="${Number(lead.id)}">
                        <td><div class="lead-name">${name}</div></td>
                        <td><span class="lead-email">${email}</span></td>
                        <td><span class="lead-phone">${phone}</span></td>
                        <td><span class="lead-agent">${botName}</span></td>
                        <td><span class="lead-status ${statusClass}">${escapeHtml(status)}</span></td>
                        <td>${score}</td>
                        <td><span class="lead-assignee-cell">${assigneeName}</span></td>
                        <td><span class="lead-source">${source}</span></td>
                        <td><span class="lead-date">${created}</span></td>
                    </tr>
                `;
            }).join('');

            tbody.querySelectorAll('.lead-row').forEach(row => {
                row.addEventListener('click', () => {
                    const id = Number(row.dataset.leadId);
                    openLeadDetail(id);
                });
            });
        }

        renderPagination('lead');
    }

    /* ==========================================================================
       LEAD DETAIL PANEL
       ========================================================================== */

    async function openLeadDetail(leadId) {
        activeDetailLeadId = leadId;

        const panel = document.getElementById('leadDetailPanel');
        const title = document.getElementById('leadDetailName');
        const content = document.getElementById('leadDetailContent');

        if (!panel || !title || !content) return;

        // Ensure contact detail is closed when switching to lead detail
        closeContactDetail();

        panel.hidden = false;
        requestAnimationFrame(() => {
            panel.classList.add('open');
        });

        let lead = leads.find(item => Number(item.id) === Number(leadId));

        if (!lead) {
            title.textContent = 'Loading...';
            content.innerHTML = '<div class="leads-state"><div class="spinner"></div><span>Loading lead details...</span></div>';
            try {
                const response = await fetch(`/api/leads/?search=${encodeURIComponent(String(leadId))}`);
                const data = await response.json();
                if (response.ok && data.success && Array.isArray(data.leads)) {
                    lead = data.leads.find(item => Number(item.id) === Number(leadId));
                }
            } catch (err) {
                console.error('Lead lookup error:', err);
            }
        }

        if (!lead) {
            title.textContent = 'Lead Details';
            content.innerHTML = '<div class="leads-state"><div class="leads-empty-title">Error</div><div class="leads-empty-text">Lead details could not be found.</div></div>';
            return;
        }

        title.textContent = lead.name || 'Unnamed Lead';

        const email = lead.email ? escapeHtml(lead.email) : '<span style="color:#9ca3af;">Not provided</span>';
        const phone = lead.phone ? escapeHtml(lead.phone) : '<span style="color:#9ca3af;">Not provided</span>';
        const status = String(lead.status || 'NEW').toUpperCase();
        const botName = lead.bot_name ? escapeHtml(lead.bot_name) : '<span style="color:#9ca3af;">Unassigned Agent</span>';
        const source = lead.metadata?.source ? escapeHtml(lead.metadata.source) : '<span style="color:#9ca3af;">Not provided</span>';
        const message = lead.metadata?.message ? escapeHtml(lead.metadata.message) : '<span style="color:#9ca3af; font-style:italic;">No message or note attached</span>';
        const pageUrl = lead.metadata?.page_url ? escapeHtml(lead.metadata.page_url) : '<span style="color:#9ca3af;">Not provided</span>';
        const userAgent = lead.metadata?.user_agent ? escapeHtml(lead.metadata.user_agent) : '<span style="color:#9ca3af;">Not provided</span>';
        const createdAt = formatDateTime(lead.created_at);
        const scoreVal = lead.lead_score !== null && lead.lead_score !== undefined ? String(lead.lead_score) : 'Not scored';

        content.innerHTML = `
            <div class="lead-detail-section">
                <div class="lead-detail-section-title">Contact Information</div>
                <div class="lead-detail-field">
                    <div class="lead-detail-field-label">Email</div>
                    <div class="lead-detail-field-value">${email}</div>
                </div>
                <div class="lead-detail-field">
                    <div class="lead-detail-field-label">Phone</div>
                    <div class="lead-detail-field-value">${phone}</div>
                </div>
                ${lead.contact_id ? `
                    <div class="lead-detail-field" style="margin-top: 8px;">
                        <button type="button" class="detail-btn detail-btn-secondary" id="viewContactProfileBtn" style="width: 100%;">
                            View Unified Contact Profile
                        </button>
                    </div>
                ` : ''}
            </div>

            <div class="lead-detail-section">
                <div class="lead-detail-section-title">Lead Workflow</div>

                <div class="lead-detail-field">
                    <div class="lead-detail-field-label">Status</div>
                    <select id="leadDetailStatus" class="lead-detail-status-select" data-lead-id="${lead.id}">
                        <option value="NEW" ${status === 'NEW' ? 'selected' : ''}>New</option>
                        <option value="CONTACTED" ${status === 'CONTACTED' ? 'selected' : ''}>Contacted</option>
                        <option value="QUALIFIED" ${status === 'QUALIFIED' ? 'selected' : ''}>Qualified</option>
                        <option value="CONVERTED" ${status === 'CONVERTED' ? 'selected' : ''}>Converted</option>
                        <option value="LOST" ${status === 'LOST' ? 'selected' : ''}>Lost</option>
                    </select>
                </div>

                <div class="lead-detail-field">
                    <div class="lead-detail-field-label">Assigned To</div>
                    <select id="leadDetailAssignee" class="lead-detail-assignee-select" data-lead-id="${lead.id}">
                        <option value="">Unassigned</option>
                    </select>
                </div>

                <div class="lead-detail-field">
                    <div class="lead-detail-field-label">Lead Score</div>
                    <div class="lead-detail-field-value">${escapeHtml(scoreVal)}</div>
                </div>

                <div class="lead-detail-field">
                    <div class="lead-detail-field-label">AI Agent</div>
                    <div class="lead-detail-field-value">${botName}</div>
                </div>

                <div class="lead-detail-field">
                    <div class="lead-detail-field-label">Source</div>
                    <div class="lead-detail-field-value">${source}</div>
                </div>

                <div class="lead-detail-field">
                    <div class="lead-detail-field-label">Created Date</div>
                    <div class="lead-detail-field-value">${createdAt}</div>
                </div>
            </div>

            ${lead.conversation_id ? `
                <div class="lead-detail-section">
                    <div class="lead-detail-section-title">Conversation</div>
                    <div class="lead-detail-field">
                        <div class="lead-detail-field-label">Linked Conversation ID</div>
                        <div class="lead-detail-field-value">#${lead.conversation_id}</div>
                    </div>
                    <button type="button" class="lead-detail-conversation-button" id="openLeadConvBtn">
                        Open Conversation
                    </button>
                </div>
            ` : ''}

            <div class="lead-detail-section">
                <div class="lead-detail-section-title">Message / Note</div>
                <div class="lead-detail-field-value" style="background:#f9fafb; padding:10px; border-radius:6px; white-space:pre-wrap;">${message}</div>
            </div>

            <div class="lead-detail-section">
                <div class="lead-detail-section-title">Origin & Metadata</div>
                <div class="lead-detail-field">
                    <div class="lead-detail-field-label">Page URL</div>
                    <div class="lead-detail-field-value">${pageUrl}</div>
                </div>
                <div class="lead-detail-field">
                    <div class="lead-detail-field-label">User Agent</div>
                    <div class="lead-detail-field-value" style="font-size:11px; color:#6b7280;">${userAgent}</div>
                </div>
            </div>

            <div class="lead-detail-actions">
                <button type="button" class="detail-btn detail-btn-primary" id="editLeadDetailBtn">
                    Edit Lead
                </button>
                <button type="button" class="detail-btn detail-btn-danger" id="deleteLeadDetailBtn">
                    Delete Lead
                </button>
            </div>
        `;

        // Populate Assignee Select in Detail
        const assigneeSelect = content.querySelector('#leadDetailAssignee');
        if (assigneeSelect) {
            cachedAssignees.forEach(member => {
                const opt = document.createElement('option');
                opt.value = String(member.id);
                opt.textContent = member.name;
                if (lead.assigned_user_id !== null && Number(lead.assigned_user_id) === Number(member.id)) {
                    opt.selected = true;
                }
                assigneeSelect.appendChild(opt);
            });

            assigneeSelect.addEventListener('change', async () => {
                const newAssignee = assigneeSelect.value ? Number(assigneeSelect.value) : null;
                assigneeSelect.disabled = true;
                await updateLeadAssignment(lead.id, newAssignee);
                assigneeSelect.disabled = false;
            });
        }

        // Status Change
        const statusSelect = content.querySelector('#leadDetailStatus');
        if (statusSelect) {
            statusSelect.addEventListener('change', async () => {
                const newStatus = statusSelect.value;
                statusSelect.disabled = true;
                await updateLeadStatus(lead.id, newStatus);
                statusSelect.disabled = false;
            });
        }

        // View Contact Profile button
        const viewContactBtn = content.querySelector('#viewContactProfileBtn');
        if (viewContactBtn && lead.contact_id) {
            viewContactBtn.addEventListener('click', () => {
                closeLeadDetail();
                const tabContactsBtn = document.getElementById('tabContactsBtn');
                if (tabContactsBtn) tabContactsBtn.click();
                setTimeout(() => openContactDetail(lead.contact_id), 300);
            });
        }

        // Conversation Link Button
        const convBtn = content.querySelector('#openLeadConvBtn');
        if (convBtn && lead.conversation_id) {
            convBtn.addEventListener('click', () => {
                window.location.href = `/dashboard/conversations/?conversation_id=${encodeURIComponent(lead.conversation_id)}`;
            });
        }

        // Edit button
        const editBtn = content.querySelector('#editLeadDetailBtn');
        if (editBtn) {
            editBtn.addEventListener('click', () => {
                openEditLeadModal(lead);
            });
        }

        // Delete button
        const deleteBtn = content.querySelector('#deleteLeadDetailBtn');
        if (deleteBtn) {
            deleteBtn.addEventListener('click', () => {
                confirmDeleteLead(lead.id);
            });
        }
    }

    function closeLeadDetail(e) {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        activeDetailLeadId = null;
        const panel = document.getElementById('leadDetailPanel');
        if (panel) {
            panel.classList.remove('open');
            panel.hidden = true;
        }
    }

    async function updateLeadStatus(leadId, status) {
        try {
            const response = await fetch('/api/leads/status/', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ lead_id: Number(leadId), status })
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to update status.');
            }
            showToast('Lead status updated', 'success');

            const lead = leads.find(l => Number(l.id) === Number(leadId));
            if (lead) {
                lead.status = status;
                renderLeads();
            }
        } catch (err) {
            console.error(err);
            showToast(err.message, 'error');
            const select = document.getElementById('leadDetailStatus');
            const lead = leads.find(l => Number(l.id) === Number(leadId));
            if (select && lead) select.value = lead.status;
        }
    }

    async function updateLeadAssignment(leadId, assignedUserId) {
        try {
            const response = await fetch('/api/leads/assign/', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ lead_id: Number(leadId), assigned_user_id: assignedUserId })
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || data.error || 'Failed to update assignee.');
            }
            showToast(data.message || 'Assignee updated', 'success');

            const lead = leads.find(l => Number(l.id) === Number(leadId));
            if (lead) {
                lead.assigned_user_id = assignedUserId;
                lead.assignee_name = data.assignee ? data.assignee.name : null;
                renderLeads();
            }
        } catch (err) {
            console.error(err);
            showToast(err.message, 'error');
        }
    }

    /* ==========================================================================
       CREATE & EDIT LEAD MODALS
       ========================================================================== */

    function initModals() {
        // Create Lead Modal
        const createModal = document.getElementById('createLeadModal');
        const closeCreateBtn = document.getElementById('closeCreateLeadModal');
        const cancelCreateBtn = document.getElementById('cancelCreateLead');
        const createForm = document.getElementById('createLeadForm');

        if (closeCreateBtn) closeCreateBtn.addEventListener('click', closeCreateLeadModal);
        if (cancelCreateBtn) cancelCreateBtn.addEventListener('click', closeCreateLeadModal);
        if (createModal) {
            const backdrop = createModal.querySelector('.create-lead-modal-backdrop');
            if (backdrop) backdrop.addEventListener('click', closeCreateLeadModal);
        }

        if (createForm) {
            createForm.addEventListener('submit', handleCreateLeadSubmit);
        }

        // Edit Lead Modal
        const editModal = document.getElementById('editLeadModal');
        const closeEditBtn = document.getElementById('closeEditLeadModal');
        const cancelEditBtn = document.getElementById('cancelEditLead');
        const editForm = document.getElementById('editLeadForm');

        if (closeEditBtn) closeEditBtn.addEventListener('click', closeEditLeadModal);
        if (cancelEditBtn) cancelEditBtn.addEventListener('click', closeEditLeadModal);
        if (editModal) {
            const backdrop = editModal.querySelector('.create-lead-modal-backdrop');
            if (backdrop) backdrop.addEventListener('click', closeEditLeadModal);
        }

        if (editForm) {
            editForm.addEventListener('submit', handleEditLeadSubmit);
        }

        // Edit Contact Modal
        const editContactModal = document.getElementById('editContactModal');
        const closeEditContactBtn = document.getElementById('closeEditContactModal');
        const cancelEditContactBtn = document.getElementById('cancelEditContact');
        const editContactForm = document.getElementById('editContactForm');

        if (closeEditContactBtn) closeEditContactBtn.addEventListener('click', closeEditContactModal);
        if (cancelEditContactBtn) cancelEditContactBtn.addEventListener('click', closeEditContactModal);
        if (editContactModal) {
            const backdrop = editContactModal.querySelector('.create-lead-modal-backdrop');
            if (backdrop) backdrop.addEventListener('click', closeEditContactModal);
        }

        if (editContactForm) {
            editContactForm.addEventListener('submit', handleEditContactSubmit);
        }

        // Delete Confirm Modal
        const deleteModal = document.getElementById('deleteConfirmModal');
        const cancelDeleteBtn = document.getElementById('cancelDeleteBtn');
        const confirmDeleteBtn = document.getElementById('confirmDeleteBtn');

        if (cancelDeleteBtn) cancelDeleteBtn.addEventListener('click', closeDeleteConfirmModal);
        if (deleteModal) {
            const backdrop = deleteModal.querySelector('.create-lead-modal-backdrop');
            if (backdrop) backdrop.addEventListener('click', closeDeleteConfirmModal);
        }

        if (confirmDeleteBtn) {
            confirmDeleteBtn.addEventListener('click', async () => {
                if (typeof pendingDeleteAction === 'function') {
                    confirmDeleteBtn.disabled = true;
                    try {
                        await pendingDeleteAction();
                    } finally {
                        confirmDeleteBtn.disabled = false;
                        closeDeleteConfirmModal();
                    }
                }
            });
        }

        // Global Escape key handler
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' || e.key === 'Esc') {
                const leadPanel = document.getElementById('leadDetailPanel');
                if (leadPanel && (!leadPanel.hidden || leadPanel.classList.contains('open'))) {
                    closeLeadDetail(e);
                }
                const contactPanel = document.getElementById('contactDetailPanel');
                if (contactPanel && (!contactPanel.hidden || contactPanel.classList.contains('open'))) {
                    closeContactDetail(e);
                }
                closeCreateLeadModal();
                closeEditLeadModal();
                closeEditContactModal();
                closeDeleteConfirmModal();
            }
        });
    }

    function openCreateLeadModal(prefill = null) {
        const modal = document.getElementById('createLeadModal');
        const form = document.getElementById('createLeadForm');
        const botSelect = document.getElementById('createLeadBot');
        const assigneeSelect = document.getElementById('createLeadAssignee');
        const errorDiv = document.getElementById('createLeadError');

        if (!modal || !form) return;

        form.reset();
        if (errorDiv) {
            errorDiv.hidden = true;
            errorDiv.textContent = '';
        }

        // Populate agents
        if (botSelect) {
            botSelect.innerHTML = '<option value="">Select Agent</option>';
            cachedAgents.forEach(agent => {
                const opt = document.createElement('option');
                opt.value = String(agent.id);
                opt.textContent = agent.name;
                botSelect.appendChild(opt);
            });
            if (cachedAgents.length === 1) {
                botSelect.value = String(cachedAgents[0].id);
            }
        }

        // Populate assignees
        if (assigneeSelect) {
            assigneeSelect.innerHTML = '<option value="">Unassigned</option>';
            cachedAssignees.forEach(user => {
                const opt = document.createElement('option');
                opt.value = String(user.id);
                opt.textContent = user.name;
                assigneeSelect.appendChild(opt);
            });
        }

        // Apply optional prefill (e.g. from contact)
        if (prefill) {
            if (prefill.name) document.getElementById('createLeadName').value = prefill.name;
            if (prefill.email) document.getElementById('createLeadEmail').value = prefill.email;
            if (prefill.phone) document.getElementById('createLeadPhone').value = prefill.phone;
        }

        modal.hidden = false;
    }

    function closeCreateLeadModal() {
        const modal = document.getElementById('createLeadModal');
        if (modal) modal.hidden = true;
    }

    async function handleCreateLeadSubmit(e) {
        e.preventDefault();
        const form = e.target;
        const submitBtn = document.getElementById('submitCreateLead');
        const errorDiv = document.getElementById('createLeadError');

        const formData = new FormData(form);
        const botId = formData.get('bot_id');
        const name = formData.get('name')?.toString().trim();
        const email = formData.get('email')?.toString().trim();
        const phone = formData.get('phone')?.toString().trim();
        const status = formData.get('status')?.toString();
        const score = formData.get('lead_score');
        const source = formData.get('source')?.toString().trim();
        const assignee = formData.get('assigned_user_id');
        const pageUrl = formData.get('page_url')?.toString().trim();
        const message = formData.get('message')?.toString().trim();

        if (!botId) {
            showFormError(errorDiv, 'Please select an agent.');
            return;
        }

        if (!name && !email && !phone) {
            showFormError(errorDiv, 'At least one contact field (Name, Email, or Phone) is required.');
            return;
        }

        if (score !== '' && score !== null && (Number(score) < 0 || Number(score) > 100)) {
            showFormError(errorDiv, 'Lead score must be between 0 and 100.');
            return;
        }

        const payload = {
            bot_id: Number(botId),
            name: name || null,
            email: email || null,
            phone: phone || null,
            status: status || 'NEW',
            lead_score: score !== '' && score !== null ? Number(score) : null,
            source: source || 'Manual',
            assigned_user_id: assignee ? Number(assignee) : null,
            page_url: pageUrl || '',
            message: message || ''
        };

        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Creating...';
        }
        if (errorDiv) errorDiv.hidden = true;

        try {
            const response = await fetch('/api/leads/create/', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to create lead.');
            }

            showToast('Lead created successfully', 'success');
            closeCreateLeadModal();
            loadLeads();
        } catch (err) {
            console.error('Create lead error:', err);
            showFormError(errorDiv, err.message);
        } finally {
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Create Lead';
            }
        }
    }

    function openEditLeadModal(lead) {
        const modal = document.getElementById('editLeadModal');
        const form = document.getElementById('editLeadForm');
        const botSelect = document.getElementById('editLeadBot');
        const assigneeSelect = document.getElementById('editLeadAssignee');
        const errorDiv = document.getElementById('editLeadError');

        if (!modal || !form || !lead) return;

        form.reset();
        if (errorDiv) {
            errorDiv.hidden = true;
            errorDiv.textContent = '';
        }

        // Set ID
        document.getElementById('editLeadId').value = String(lead.id);

        // Populate agents
        if (botSelect) {
            botSelect.innerHTML = '<option value="">Select Agent</option>';
            cachedAgents.forEach(agent => {
                const opt = document.createElement('option');
                opt.value = String(agent.id);
                opt.textContent = agent.name;
                if (Number(agent.id) === Number(lead.bot_id)) opt.selected = true;
                botSelect.appendChild(opt);
            });
        }

        // Populate assignees
        if (assigneeSelect) {
            assigneeSelect.innerHTML = '<option value="">Unassigned</option>';
            cachedAssignees.forEach(user => {
                const opt = document.createElement('option');
                opt.value = String(user.id);
                opt.textContent = user.name;
                if (lead.assigned_user_id !== null && Number(user.id) === Number(lead.assigned_user_id)) {
                    opt.selected = true;
                }
                assigneeSelect.appendChild(opt);
            });
        }

        document.getElementById('editLeadName').value = lead.name || '';
        document.getElementById('editLeadEmail').value = lead.email || '';
        document.getElementById('editLeadPhone').value = lead.phone || '';
        document.getElementById('editLeadStatus').value = lead.status || 'NEW';
        document.getElementById('editLeadScore').value = lead.lead_score !== null && lead.lead_score !== undefined ? lead.lead_score : '';
        document.getElementById('editLeadSource').value = lead.metadata?.source || '';
        document.getElementById('editLeadPageUrl').value = lead.metadata?.page_url || '';
        document.getElementById('editLeadMessage').value = lead.metadata?.message || '';

        modal.hidden = false;
    }

    function closeEditLeadModal() {
        const modal = document.getElementById('editLeadModal');
        if (modal) modal.hidden = true;
    }

    async function handleEditLeadSubmit(e) {
        e.preventDefault();
        const form = e.target;
        const submitBtn = document.getElementById('submitEditLead');
        const errorDiv = document.getElementById('editLeadError');

        const formData = new FormData(form);
        const leadId = formData.get('lead_id');
        const botId = formData.get('bot_id');
        const name = formData.get('name')?.toString().trim();
        const email = formData.get('email')?.toString().trim();
        const phone = formData.get('phone')?.toString().trim();
        const status = formData.get('status')?.toString();
        const score = formData.get('lead_score');
        const source = formData.get('source')?.toString().trim();
        const assignee = formData.get('assigned_user_id');
        const pageUrl = formData.get('page_url')?.toString().trim();
        const message = formData.get('message')?.toString().trim();

        if (!name && !email && !phone) {
            showFormError(errorDiv, 'At least one contact field (Name, Email, or Phone) is required.');
            return;
        }

        if (score !== '' && score !== null && (Number(score) < 0 || Number(score) > 100)) {
            showFormError(errorDiv, 'Lead score must be between 0 and 100.');
            return;
        }

        const payload = {
            lead_id: Number(leadId),
            bot_id: Number(botId),
            name: name || null,
            email: email || null,
            phone: phone || null,
            status: status || 'NEW',
            lead_score: score !== '' && score !== null ? Number(score) : null,
            source: source || 'Manual',
            assigned_user_id: assignee ? Number(assignee) : null,
            page_url: pageUrl || '',
            message: message || ''
        };

        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Saving...';
        }
        if (errorDiv) errorDiv.hidden = true;

        try {
            const response = await fetch('/api/leads/update/', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to update lead.');
            }

            showToast('Lead updated successfully', 'success');
            closeEditLeadModal();
            await loadLeads();

            if (activeDetailLeadId === Number(leadId)) {
                openLeadDetail(Number(leadId));
            }
        } catch (err) {
            console.error('Update lead error:', err);
            showFormError(errorDiv, err.message);
        } finally {
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Save Changes';
            }
        }
    }

    function confirmDeleteLead(leadId) {
        const title = document.getElementById('deleteConfirmTitle');
        const message = document.getElementById('deleteConfirmMessage');

        if (title) title.textContent = 'Delete Lead';
        if (message) message.textContent = 'Are you sure you want to delete this lead? This action cannot be undone.';

        pendingDeleteAction = async () => {
            try {
                const response = await fetch('/api/leads/delete/', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ lead_id: Number(leadId) })
                });
                const data = await response.json();

                if (!response.ok || !data.success) {
                    throw new Error(data.error || 'Failed to delete lead.');
                }

                showToast('Lead deleted successfully', 'success');
                closeLeadDetail();
                loadLeads();
            } catch (err) {
                console.error('Delete lead error:', err);
                showToast(err.message, 'error');
            }
        };

        openDeleteConfirmModal();
    }

    /* ==========================================================================
       CONTACTS MODULE
       ========================================================================== */

    function initContactEvents() {
        const searchInput = document.getElementById('contactSearch');
        const clearBtn = document.getElementById('clearContactFilters');
        const closeDetailBtn = document.getElementById('closeContactDetail');

        if (searchInput) {
            searchInput.addEventListener('input', () => {
                clearTimeout(searchDebounceTimer);
                searchDebounceTimer = setTimeout(() => {
                    contactState.search = searchInput.value.trim();
                    contactState.page = 1;
                    loadContacts();
                }, 250);
            });
        }

        if (clearBtn) {
            clearBtn.addEventListener('click', () => {
                contactState.search = '';
                contactState.page = 1;
                if (searchInput) searchInput.value = '';
                loadContacts();
            });
        }

        if (closeDetailBtn) {
            closeDetailBtn.addEventListener('click', (e) => {
                closeContactDetail(e);
            });
        }
    }

    async function loadContacts() {
        const loading = document.getElementById('contactsLoading');
        const empty = document.getElementById('contactsEmpty');
        const wrapper = document.getElementById('contactsTableWrapper');
        const pagination = document.getElementById('contactsPagination');

        if (loading) loading.hidden = false;
        if (empty) empty.hidden = true;
        if (wrapper) wrapper.hidden = true;
        if (pagination) pagination.hidden = true;

        try {
            const params = new URLSearchParams();
            params.set('page', String(contactState.page));
            params.set('per_page', String(contactState.perPage));
            if (contactState.search) params.set('search', contactState.search);

            const response = await fetch(`/api/contacts/?${params.toString()}`);
            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to load contacts.');
            }

            contacts = Array.isArray(data.contacts) ? data.contacts : [];
            contactState.total = Number(data.pagination?.total || 0);
            contactState.totalPages = Number(data.pagination?.total_pages || 0);
            contactState.page = Number(data.pagination?.page || contactState.page);

            renderContacts();
        } catch (err) {
            console.error('Contacts load error:', err);
            if (loading) loading.hidden = true;
            if (empty) {
                empty.hidden = false;
                empty.querySelector('.leads-empty-title').textContent = 'Unable to load contacts';
                empty.querySelector('.leads-empty-text').textContent = err.message || 'Please try again.';
            }
        }
    }

    function renderContacts() {
        const loading = document.getElementById('contactsLoading');
        const empty = document.getElementById('contactsEmpty');
        const wrapper = document.getElementById('contactsTableWrapper');
        const tbody = document.getElementById('contactsTableBody');
        const countSpan = document.getElementById('contactCount');

        if (loading) loading.hidden = true;

        if (countSpan) {
            countSpan.textContent = `${contactState.total} ${contactState.total === 1 ? 'contact' : 'contacts'}`;
        }

        if (!contacts.length) {
            if (wrapper) wrapper.hidden = true;
            if (empty) {
                empty.hidden = false;
                empty.querySelector('.leads-empty-title').textContent = 'No contacts found';
                empty.querySelector('.leads-empty-text').textContent = contactState.search
                    ? 'No contacts match the search query.'
                    : 'Contact profiles aggregated from lead submissions and interactions will appear here.';
            }
            renderPagination('contact');
            return;
        }

        if (empty) empty.hidden = true;
        if (wrapper) wrapper.hidden = false;

        if (tbody) {
            tbody.innerHTML = contacts.map(c => {
                const name = escapeHtml(c.name || 'Unnamed Contact');
                const email = escapeHtml(c.email || '—');
                const phone = escapeHtml(c.phone || '—');
                const source = escapeHtml(c.source || '—');
                const leadCount = c.lead_count || 0;
                const convCount = c.conversation_count || 0;
                const status = c.latest_lead_status ? String(c.latest_lead_status).toUpperCase() : 'NONE';
                const statusBadge = c.latest_lead_status
                    ? `<span class="lead-status ${getStatusClass(status)}">${escapeHtml(status)}</span>`
                    : '<span style="color:#9ca3af;">—</span>';
                const lastSeen = formatDateTime(c.last_seen_at || c.created_at);

                return `
                    <tr class="contact-row" data-contact-id="${Number(c.id)}">
                        <td><div class="contact-name">${name}</div></td>
                        <td><span class="lead-email">${email}</span></td>
                        <td><span class="lead-phone">${phone}</span></td>
                        <td><span class="lead-source">${source}</span></td>
                        <td><span style="font-weight:600; color:#4b5563;">${leadCount}</span></td>
                        <td><span style="font-weight:600; color:#4b5563;">${convCount}</span></td>
                        <td>${statusBadge}</td>
                        <td><span class="lead-date">${lastSeen}</span></td>
                    </tr>
                `;
            }).join('');

            tbody.querySelectorAll('.contact-row').forEach(row => {
                row.addEventListener('click', () => {
                    const id = Number(row.dataset.contactId);
                    openContactDetail(id);
                });
            });
        }

        renderPagination('contact');
    }

    async function openContactDetail(contactId) {
        activeDetailContactId = contactId;

        const panel = document.getElementById('contactDetailPanel');
        const title = document.getElementById('contactDetailName');
        const content = document.getElementById('contactDetailContent');

        if (!panel || !title || !content) return;

        // Ensure lead detail is closed when switching to contact detail
        closeLeadDetail();

        panel.hidden = false;
        requestAnimationFrame(() => {
            panel.classList.add('open');
        });

        title.textContent = 'Loading...';
        content.innerHTML = '<div class="leads-state"><div class="spinner"></div><span>Loading contact profile...</span></div>';

        try {
            const response = await fetch(`/api/contacts/detail/?id=${encodeURIComponent(contactId)}`);
            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to load contact profile.');
            }

            const c = data.contact;
            const contactLeads = Array.isArray(data.leads) ? data.leads : [];
            const contactConvs = Array.isArray(data.conversations) ? data.conversations : [];

            title.textContent = c.name || 'Unnamed Contact';

            const email = c.email ? escapeHtml(c.email) : '<span style="color:#9ca3af;">Not provided</span>';
            const phone = c.phone ? escapeHtml(c.phone) : '<span style="color:#9ca3af;">Not provided</span>';
            const source = c.source ? escapeHtml(c.source) : '<span style="color:#9ca3af;">Not provided</span>';
            const firstSeen = formatDateTime(c.first_seen_at || c.created_at);
            const lastSeen = formatDateTime(c.last_seen_at || c.updated_at);

            content.innerHTML = `
                <div class="lead-detail-section">
                    <div class="lead-detail-section-title">Contact Profile</div>
                    <div class="lead-detail-field">
                        <div class="lead-detail-field-label">Full Name</div>
                        <div class="lead-detail-field-value">${escapeHtml(c.name || '—')}</div>
                    </div>
                    <div class="lead-detail-field">
                        <div class="lead-detail-field-label">Email Address</div>
                        <div class="lead-detail-field-value">${email}</div>
                    </div>
                    <div class="lead-detail-field">
                        <div class="lead-detail-field-label">Phone Number</div>
                        <div class="lead-detail-field-value">${phone}</div>
                    </div>
                    <div class="lead-detail-field">
                        <div class="lead-detail-field-label">Primary Source</div>
                        <div class="lead-detail-field-value">${source}</div>
                    </div>
                    <div class="lead-detail-field">
                        <div class="lead-detail-field-label">First Seen</div>
                        <div class="lead-detail-field-value">${firstSeen}</div>
                    </div>
                    <div class="lead-detail-field">
                        <div class="lead-detail-field-label">Last Interaction</div>
                        <div class="lead-detail-field-value">${lastSeen}</div>
                    </div>
                </div>

                <div class="lead-detail-section">
                    <div class="lead-detail-section-title">Associated Leads (${contactLeads.length})</div>
                    ${contactLeads.length ? `
                        <div class="linked-items-list">
                            ${contactLeads.map(l => `
                                <div class="linked-item-card">
                                    <div class="linked-item-info">
                                        <div class="linked-item-title">
                                           Lead #${l.id} &bull; ${escapeHtml(l.bot_name || 'Agent')}
                                        </div>
                                        <div class="linked-item-meta">
                                            Score: ${l.lead_score !== null ? l.lead_score : '—'} &bull; ${formatDateTime(l.created_at)}
                                        </div>
                                    </div>
                                    <span class="lead-status ${getStatusClass(l.status)}">${escapeHtml(l.status)}</span>
                                </div>
                            `).join('')}
                        </div>
                    ` : '<div style="color:#9ca3af; font-size:12px;">No leads associated with this contact yet.</div>'}

                    <div style="margin-top: 10px;">
                        <button type="button" class="detail-btn detail-btn-secondary" id="contactConvertLeadBtn" style="width: 100%;">
                            + Create New Lead For This Contact
                        </button>
                    </div>
                </div>

                <div class="lead-detail-section">
                    <div class="lead-detail-section-title">Associated Conversations (${contactConvs.length})</div>
                    ${contactConvs.length ? `
                        <div class="linked-items-list">
                            ${contactConvs.map(conv => `
                                <div class="linked-item-card">
                                    <div class="linked-item-info">
                                        <div class="linked-item-title">${escapeHtml(conv.title || 'Untitled Chat')}</div>
                                        <div class="linked-item-meta">${escapeHtml(conv.bot_name || 'Bot')} &bull; ${formatDateTime(conv.updated_at || conv.created_at)}</div>
                                    </div>
                                    <button type="button" class="detail-btn detail-btn-primary" onclick="window.location.href='/dashboard/conversations/?conversation_id=${conv.id}'" style="padding:4px 8px; font-size:11px;">
                                        Open
                                    </button>
                                </div>
                            `).join('')}
                        </div>
                    ` : '<div style="color:#9ca3af; font-size:12px;">No conversations linked yet.</div>'}
                </div>

                <div class="lead-detail-actions">
                    <button type="button" class="detail-btn detail-btn-primary" id="editContactDetailBtn">
                        Edit Contact
                    </button>
                    <button type="button" class="detail-btn detail-btn-danger" id="deleteContactDetailBtn">
                        Delete Contact
                    </button>
                </div>
            `;

            // Convert to Lead button
            const convertBtn = content.querySelector('#contactConvertLeadBtn');
            if (convertBtn) {
                convertBtn.addEventListener('click', () => {
                    openCreateLeadModal({
                        name: c.name,
                        email: c.email,
                        phone: c.phone
                    });
                });
            }

            // Edit contact button
            const editBtn = content.querySelector('#editContactDetailBtn');
            if (editBtn) {
                editBtn.addEventListener('click', () => {
                    openEditContactModal(c);
                });
            }

            // Delete contact button
            const deleteBtn = content.querySelector('#deleteContactDetailBtn');
            if (deleteBtn) {
                deleteBtn.addEventListener('click', () => {
                    confirmDeleteContact(c.id);
                });
            }

        } catch (err) {
            console.error('Contact detail error:', err);
            content.innerHTML = `<div class="leads-state"><div class="leads-empty-title">Error</div><div class="leads-empty-text">${escapeHtml(err.message)}</div></div>`;
        }
    }

    function closeContactDetail(e) {
        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        activeDetailContactId = null;
        const panel = document.getElementById('contactDetailPanel');
        if (panel) {
            panel.classList.remove('open');
            panel.hidden = true;
        }
    }

    function openEditContactModal(contact) {
        const modal = document.getElementById('editContactModal');
        const form = document.getElementById('editContactForm');
        const errorDiv = document.getElementById('editContactError');

        if (!modal || !form || !contact) return;

        form.reset();
        if (errorDiv) {
            errorDiv.hidden = true;
            errorDiv.textContent = '';
        }

        document.getElementById('editContactId').value = String(contact.id);
        document.getElementById('editContactName').value = contact.name || '';
        document.getElementById('editContactEmail').value = contact.email || '';
        document.getElementById('editContactPhone').value = contact.phone || '';

        modal.hidden = false;
    }

    function closeEditContactModal() {
        const modal = document.getElementById('editContactModal');
        if (modal) modal.hidden = true;
    }

    async function handleEditContactSubmit(e) {
        e.preventDefault();
        const form = e.target;
        const submitBtn = document.getElementById('submitEditContact');
        const errorDiv = document.getElementById('editContactError');

        const formData = new FormData(form);
        const contactId = formData.get('contact_id');
        const name = formData.get('name')?.toString().trim();
        const email = formData.get('email')?.toString().trim();
        const phone = formData.get('phone')?.toString().trim();

        if (!name && !email && !phone) {
            showFormError(errorDiv, 'At least one contact field is required.');
            return;
        }

        const payload = {
            contact_id: Number(contactId),
            name: name || null,
            email: email || null,
            phone: phone || null
        };

        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Saving...';
        }
        if (errorDiv) errorDiv.hidden = true;

        try {
            const response = await fetch('/api/contacts/update/', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to update contact.');
            }

            showToast('Contact updated successfully', 'success');
            closeEditContactModal();
            await loadContacts();

            if (activeDetailContactId === Number(contactId)) {
                openContactDetail(Number(contactId));
            }
        } catch (err) {
            console.error('Update contact error:', err);
            showFormError(errorDiv, err.message);
        } finally {
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Save Contact';
            }
        }
    }

    function confirmDeleteContact(contactId) {
        const title = document.getElementById('deleteConfirmTitle');
        const message = document.getElementById('deleteConfirmMessage');

        if (title) title.textContent = 'Delete Contact';
        if (message) message.textContent = 'Are you sure you want to delete this contact? Associated leads will remain intact.';

        pendingDeleteAction = async () => {
            try {
                const response = await fetch('/api/contacts/delete/', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ contact_id: Number(contactId) })
                });
                const data = await response.json();

                if (!response.ok || !data.success) {
                    throw new Error(data.error || 'Failed to delete contact.');
                }

                showToast('Contact deleted successfully', 'success');
                closeContactDetail();
                loadContacts();
            } catch (err) {
                console.error('Delete contact error:', err);
                showToast(err.message, 'error');
            }
        };

        openDeleteConfirmModal();
    }

    /* ==========================================================================
       DELETE CONFIRMATION MODAL
       ========================================================================== */

    function openDeleteConfirmModal() {
        const modal = document.getElementById('deleteConfirmModal');
        if (modal) modal.hidden = false;
    }

    function closeDeleteConfirmModal() {
        pendingDeleteAction = null;
        const modal = document.getElementById('deleteConfirmModal');
        if (modal) modal.hidden = true;
    }

    /* ==========================================================================
       PAGINATION COMPONENT
       ========================================================================== */

    function renderPagination(type) {
        const container = type === 'lead'
            ? document.getElementById('leadsPagination')
            : document.getElementById('contactsPagination');

        const stateObj = type === 'lead' ? leadState : contactState;

        if (!container) return;

        if (stateObj.totalPages <= 1) {
            container.hidden = true;
            container.innerHTML = '';
            return;
        }

        container.hidden = false;
        const prevDisabled = stateObj.page <= 1 ? 'disabled' : '';
        const nextDisabled = stateObj.page >= stateObj.totalPages ? 'disabled' : '';

        container.innerHTML = `
            <button type="button" ${prevDisabled} class="pagination-prev">
                &larr; Previous
            </button>
            <span style="font-size:12px; color:#6b7280; margin:0 8px;">
                Page ${stateObj.page} of ${stateObj.totalPages}
            </span>
            <button type="button" ${nextDisabled} class="pagination-next">
                Next &rarr;
            </button>
        `;

        const prevBtn = container.querySelector('.pagination-prev');
        const nextBtn = container.querySelector('.pagination-next');

        if (prevBtn && !prevDisabled) {
            prevBtn.addEventListener('click', () => {
                stateObj.page--;
                if (type === 'lead') loadLeads();
                else loadContacts();
            });
        }

        if (nextBtn && !nextDisabled) {
            nextBtn.addEventListener('click', () => {
                stateObj.page++;
                if (type === 'lead') loadLeads();
                else loadContacts();
            });
        }
    }

    /* ==========================================================================
       HELPERS & UTILITIES
       ========================================================================== */

    function showFormError(errorDiv, message) {
        if (!errorDiv) return;
        errorDiv.textContent = message;
        errorDiv.hidden = false;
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

    function getStatusClass(status) {
        const map = {
            NEW: 'lead-status-new',
            CONTACTED: 'lead-status-contacted',
            QUALIFIED: 'lead-status-qualified',
            CONVERTED: 'lead-status-converted',
            LOST: 'lead-status-lost'
        };
        return map[status] || 'lead-status-new';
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
