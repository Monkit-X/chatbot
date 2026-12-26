(() => {
    'use strict';

    // State
    let teamMembers = [];
    let availableTimezones = [];
    let currentBizConfig = null;
    let rulesList = [];
    let rulesPagination = { page: 1, perPage: 20, total: 0 };
    let logsPagination = { page: 1, perPage: 20, total: 0 };
    let deleteRuleId = null;

    let slaPolicy = null;
    let slaBreaches = [];

    const SUPPORTED_FIELDS = [
        { value: 'lead.score', label: 'Lead Score (number 0-100)' },
        { value: 'lead.status', label: 'Lead Status (NEW, CONTACTED, QUALIFIED, UNQUALIFIED, CONVERTED)' },
        { value: 'lead.source', label: 'Lead Source (e.g. widget, api)' },
        { value: 'lead.email', label: 'Lead Email' },
        { value: 'lead.phone', label: 'Lead Phone' },
        { value: 'lead.name', label: 'Lead Name' },
        { value: 'conversation.status', label: 'Conversation Status (open, resolved, human)' },
        { value: 'conversation.title', label: 'Conversation Title' },
        { value: 'conversation.language', label: 'Visitor Language (e.g. en, es, hi, fr)' },
        { value: 'message.content', label: 'Message Text Content' },
        { value: 'message.sentiment', label: 'Message Sentiment (positive, neutral, negative, urgent)' },
        { value: 'message.keywords', label: 'Keyword Match in Message' },
        { value: 'sla.status', label: 'SLA Status (within_sla, breached)' },
        { value: 'sla.breached', label: 'SLA Breached Boolean (1/0)' },
        { value: 'bot.id', label: 'Bot ID (number)' },
        { value: 'business_hours.is_open', label: 'Business Hours State (1 = open, 0 = closed)' },
        { value: 'contact.source', label: 'Contact Source' },
        { value: 'contact.lifecycle_stage', label: 'Contact Lifecycle Stage' },
        { value: 'contact.tag', label: 'Contact Tag' },
        { value: 'ticket.priority', label: 'Support Ticket Priority' },
        { value: 'ticket.status', label: 'Support Ticket Status' },
        { value: 'ticket.category', label: 'Support Ticket Category' }
    ];

    const SUPPORTED_OPERATORS = [
        { value: 'equals', label: 'equals (==)' },
        { value: 'not_equals', label: 'does not equal (!=)' },
        { value: 'contains', label: 'contains' },
        { value: 'not_contains', label: 'does not contain' },
        { value: 'starts_with', label: 'starts with' },
        { value: 'ends_with', label: 'ends with' },
        { value: 'greater_than', label: 'greater than (>)' },
        { value: 'less_than', label: 'less than (<)' },
        { value: 'greater_than_or_equal', label: 'greater than or equal (>=)' },
        { value: 'less_than_or_equal', label: 'less than or equal (<=)' },
        { value: 'is_empty', label: 'is empty' },
        { value: 'is_not_empty', label: 'is not empty' },
        { value: 'in', label: 'in list (comma separated)' },
        { value: 'not_in', label: 'not in list' }
    ];

    const SUPPORTED_ACTIONS = [
        { value: 'assign_lead', label: 'Assign Lead to Team Member' },
        { value: 'assign_conversation', label: 'Assign Conversation to Team Member' },
        { value: 'change_conversation_status', label: 'Change Conversation Status' },
        { value: 'send_bot_message', label: 'Send Automated Chat Message' },
        { value: 'send_channel_message', label: 'Send Channel Message (WhatsApp/Telegram/Web)' },
        { value: 'update_lead_status', label: 'Update Lead Status' },
        { value: 'qualify_lead', label: 'Qualify Lead' },
        { value: 'add_contact_tag', label: 'Add Tag to Contact' },
        { value: 'trigger_webhook', label: 'Trigger Custom Webhook' },
        { value: 'send_notification', label: 'Send In-App Notification' },
        { value: 'apply_sla_policy', label: 'Apply SLA Policy' },
        { value: 'route_by_language', label: 'Route by Visitor Language' }
    ];

    const DAYS_OF_WEEK = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    // DOM Elements
    const tabBtnRules = document.getElementById('tabBtnRules');
    const tabBtnBizHours = document.getElementById('tabBtnBizHours');
    const tabBtnLogs = document.getElementById('tabBtnLogs');
    const tabBtnSla = document.getElementById('tabBtnSla');
    const tabContentRules = document.getElementById('tabContentRules');
    const tabContentBizHours = document.getElementById('tabContentBizHours');
    const tabContentLogs = document.getElementById('tabContentLogs');
    const tabContentSla = document.getElementById('tabContentSla');

    // Rule modal
    const modalRuleBuilder = document.getElementById('modalRuleBuilder');
    const btnCreateRule = document.getElementById('btnCreateRule');
    const btnCloseRuleModal = document.getElementById('btnCloseRuleModal');
    const btnCancelRuleModal = document.getElementById('btnCancelRuleModal');
    const formRuleBuilder = document.getElementById('formRuleBuilder');
    const conditionsContainer = document.getElementById('conditionsContainer');
    const actionsContainer = document.getElementById('actionsContainer');
    const btnAddCondition = document.getElementById('btnAddCondition');
    const btnAddAction = document.getElementById('btnAddAction');

    // Execution details modal
    const modalExecutionDetails = document.getElementById('modalExecutionDetails');
    const btnCloseExecModal = document.getElementById('btnCloseExecModal');
    const btnCloseExecModalBtn = document.getElementById('btnCloseExecModalBtn');

    // Delete modal
    const modalDeleteRule = document.getElementById('modalDeleteRule');
    const btnCloseDeleteModal = document.getElementById('btnCloseDeleteModal');
    const btnCancelDeleteModal = document.getElementById('btnCancelDeleteModal');
    const btnConfirmDeleteRule = document.getElementById('btnConfirmDeleteRule');
    const deleteRuleName = document.getElementById('deleteRuleName');

    // Initialize
    async function checkAutomationEntitlements() {
        try {
            let ent = null;
            if (typeof window.__getEntitlements === 'function') {
                ent = await window.__getEntitlements();
            } else {
                const res = await fetch('/api/billing/entitlements.php');
                const data = await res.json();
                ent = (data && data.success) ? data.data : null;
            }
            if (ent) {
                const canAutomate = ent.features && ent.features.automations;
                const planName = (ent.plan && ent.plan.name) || 'Current';
                if (!canAutomate) {
                    const notice = document.getElementById('automationFeatureNotice');
                    if (notice) {
                        notice.style.display = 'block';
                        notice.innerHTML = `
                            <div style="background:#fffbeb; border:1px solid #fde68a; border-radius:10px; padding:16px 20px; display:flex; justify-content:space-between; align-items:center;">
                                <div style="display:flex; align-items:center; gap:12px; color:#92400e;">
                                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                                    <div>
                                        <div style="font-weight:700; font-size:14px;">Automation Engine is locked on your ${planName} plan</div>
                                        <div style="font-size:13px; color:#b45309; margin-top:2px;">Upgrade your subscription to enable automated triggers, routing, and workflows.</div>
                                    </div>
                                </div>
                                <a href="/dashboard/billing/" class="btn btn-primary" style="text-decoration:none; white-space:nowrap; padding:8px 16px; font-size:13px;">Upgrade Plan</a>
                            </div>
                        `;
                    }
                    const btnCreateRule = document.getElementById('btnCreateRule');
                    if (btnCreateRule) {
                        btnCreateRule.addEventListener('click', (e) => {
                            e.stopImmediatePropagation();
                            if (window.showDashboardToast) window.showDashboardToast(`The Automation Engine is not included in your ${planName} plan. Please upgrade to unlock automations.`, 'warning');
                            setTimeout(() => { window.location.href = '/dashboard/billing/'; }, 900);
                        }, true);
                    }
                }
            }
        } catch (e) {
            console.warn('Could not check automation entitlement:', e);
        }
    }

    async function init() {
        checkAutomationEntitlements();
        setupTabs();
        setupEventListeners();
        await Promise.all([
            fetchOverview(),
            fetchTeamMembers(),
            fetchBusinessHours(),
            fetchRules(),
            fetchExecutions(),
            fetchSlaPolicy(),
            fetchSlaBreaches()
        ]);
    }

    // Tabs
    function setupTabs() {
        const tabs = [
            { btn: tabBtnRules, pane: tabContentRules },
            { btn: tabBtnBizHours, pane: tabContentBizHours },
            { btn: tabBtnLogs, pane: tabContentLogs },
            { btn: tabBtnSla, pane: tabContentSla }
        ];

        tabs.forEach(({ btn, pane }) => {
            if (!btn || !pane) return;
            btn.addEventListener('click', () => {
                tabs.forEach(t => {
                    if (t.btn) t.btn.classList.remove('active');
                    if (t.pane) t.pane.classList.remove('active');
                });
                btn.classList.add('active');
                pane.classList.add('active');

                if (btn === tabBtnRules) fetchRules();
                if (btn === tabBtnBizHours) fetchBusinessHours();
                if (btn === tabBtnLogs) fetchExecutions();
                if (btn === tabBtnSla) {
                    fetchSlaPolicy();
                    fetchSlaBreaches();
                }
            });
        });
    }

    // Fetch Overview Stats
    async function fetchOverview() {
        try {
            const res = await fetch('/api/automation/overview.php');
            if (!res.ok) return;
            const data = await res.json();
            if (data.success && data.stats) {
                const s = data.stats;
                document.getElementById('statTotalRules').textContent = s.total_rules || 0;
                document.getElementById('statActiveRules').textContent = s.active_rules || 0;
                document.getElementById('statTotalExecutions').textContent = s.total_executions || 0;
                document.getElementById('badgeRulesCount').textContent = s.total_rules || 0;

                const biz = s.business_hours;
                if (biz) {
                    const isOpen = biz.is_currently_open;
                    const isEnforced = biz.is_enabled;

                    const statVal = document.getElementById('statBizHoursStatus');
                    const statTz = document.getElementById('statBizHoursTz');
                    const badgeBiz = document.getElementById('badgeBizStatus');

                    if (!isEnforced) {
                        statVal.textContent = 'Always Open';
                        statTz.textContent = 'Schedule Inactive (' + biz.timezone + ')';
                        badgeBiz.textContent = '24/7 Open';
                        badgeBiz.className = 'tab-badge badge-status-open';
                    } else if (isOpen) {
                        statVal.textContent = 'Open Now';
                        statTz.textContent = biz.timezone;
                        badgeBiz.textContent = 'Open';
                        badgeBiz.className = 'tab-badge badge-status-open';
                    } else {
                        statVal.textContent = 'Closed Now';
                        statTz.textContent = biz.timezone;
                        badgeBiz.textContent = 'Closed';
                        badgeBiz.className = 'tab-badge badge-status-closed';
                    }
                }
            }
        } catch (e) {
            console.error('Error loading overview:', e);
        }
    }

    // Fetch Team Members
    async function fetchTeamMembers() {
        try {
            const res = await fetch('/api/automation/team/index.php');
            const data = await res.json();
            if (data.success && Array.isArray(data.members)) {
                teamMembers = data.members;
            }
        } catch (e) {
            console.error('Error fetching team members:', e);
        }
    }

    // Fetch Rules
    async function fetchRules() {
        const search = document.getElementById('ruleSearchInput').value.trim();
        const trigger = document.getElementById('ruleTriggerFilter').value;
        const status = document.getElementById('ruleStatusFilter').value;

        const tbody = document.getElementById('rulesTableBody');
        tbody.innerHTML = `<tr><td colspan="7" class="loading-cell">Loading automation rules...</td></tr>`;

        try {
            const params = new URLSearchParams({
                search,
                trigger_type: trigger,
                status,
                page: rulesPagination.page,
                per_page: rulesPagination.perPage
            });

            const res = await fetch(`/api/automation/rules/index.php?${params.toString()}`);
            const data = await res.json();

            if (!data.success) {
                tbody.innerHTML = `<tr><td colspan="7" class="empty-cell">${escapeHtml(data.error || 'Failed to load rules')}</td></tr>`;
                return;
            }

            rulesList = data.rules || [];
            rulesPagination = data.pagination || rulesPagination;

            // Populate rules dropdown in logs filter
            populateRuleFilterSelect(rulesList);

            if (rulesList.length === 0) {
                tbody.innerHTML = `<tr><td colspan="7" class="empty-cell">No automation rules found. Click "Create Automation" to set up your first rule.</td></tr>`;
                updatePaginationControls('rules', rulesPagination);
                return;
            }

            tbody.innerHTML = rulesList.map(rule => {
                const condPills = rule.conditions.length > 0
                    ? rule.conditions.map(c => `<span class="tag-pill" title="${escapeHtml(c.field)} ${escapeHtml(c.operator)} ${escapeHtml(c.value)}">${escapeHtml(c.field.replace(/^.*\./, ''))} ${c.operator}</span>`).join('')
                    : `<span class="tag-pill">Always (No conditions)</span>`;

                const actionPills = rule.actions.map(a => {
                    const actLabel = (SUPPORTED_ACTIONS.find(sa => sa.value === a.type) || {}).label || a.type;
                    return `<span class="tag-pill action">${escapeHtml(actLabel)}</span>`;
                }).join('');

                return `
                    <tr>
                        <td>
                            <label class="switch-inline">
                                <input type="checkbox" class="rule-toggle-check" data-id="${rule.id}" ${rule.is_active ? 'checked' : ''}>
                                <span class="slider"></span>
                            </label>
                        </td>
                        <td>
                            <div class="rule-name-cell">
                                <span class="rule-title">${escapeHtml(rule.name)}</span>
                                ${rule.description ? `<span class="rule-desc">${escapeHtml(rule.description)}</span>` : ''}
                            </div>
                        </td>
                        <td>
                            <span class="trigger-badge">
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon>
                                </svg>
                                <span>${escapeHtml(rule.trigger_type)}</span>
                            </span>
                        </td>
                        <td><div class="conditions-summary">${condPills}</div></td>
                        <td><div class="actions-summary">${actionPills}</div></td>
                        <td>
                            <div style="font-weight:600; color:#111827;">${rule.execution_count} runs</div>
                            <small style="color:#6b7280; font-size:11px;">${rule.last_executed_at ? formatTimeAgo(rule.last_executed_at) : 'Never'}</small>
                        </td>
                        <td style="text-align: right;">
                            <div class="table-actions">
                                <button class="btn-icon btn-rule-duplicate" data-id="${rule.id}" title="Duplicate Rule">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>
                                        <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
                                    </svg>
                                </button>
                                <button class="btn-icon btn-rule-edit" data-id="${rule.id}" title="Edit Rule">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                                        <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                                    </svg>
                                </button>
                                <button class="btn-icon danger btn-rule-delete" data-id="${rule.id}" data-name="${escapeHtml(rule.name)}" title="Delete Rule">
                                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                        <polyline points="3 6 5 6 21 6"></polyline>
                                        <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                    </svg>
                                </button>
                            </div>
                        </td>
                    </tr>
                `;
            }).join('');

            updatePaginationControls('rules', rulesPagination);
            attachRuleTableListeners();
        } catch (e) {
            tbody.innerHTML = `<tr><td colspan="7" class="empty-cell">Network error loading automation rules.</td></tr>`;
        }
    }

    function populateRuleFilterSelect(rules) {
        const select = document.getElementById('logRuleFilter');
        const currentVal = select.value;
        select.innerHTML = `<option value="0">All Rules</option>` +
            rules.map(r => `<option value="${r.id}" ${r.id == currentVal ? 'selected' : ''}>${escapeHtml(r.name)}</option>`).join('');
    }

    // Attach Table Listeners (toggle, edit, duplicate, delete)
    function attachRuleTableListeners() {
        document.querySelectorAll('.rule-toggle-check').forEach(chk => {
            chk.addEventListener('change', async (e) => {
                const id = e.target.dataset.id;
                const isChecked = e.target.checked;
                try {
                    const res = await fetch('/api/automation/rules/toggle.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ id, is_active: isChecked })
                    });
                    const data = await res.json();
                    if (!data.success) {
                        e.target.checked = !isChecked;
                        if (window.showDashboardToast) window.showDashboardToast(data.error || 'Failed to toggle rule', 'error');
                    } else {
                        fetchOverview();
                    }
                } catch (err) {
                    e.target.checked = !isChecked;
                }
            });
        });

        document.querySelectorAll('.btn-rule-duplicate').forEach(btn => {
            btn.addEventListener('click', async () => {
                const id = btn.dataset.id;
                try {
                    btn.disabled = true;
                    const res = await fetch('/api/automation/rules/duplicate.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ id })
                    });
                    const data = await res.json();
                    btn.disabled = false;
                    if (data.success) {
                        fetchRules();
                        fetchOverview();
                    } else {
                        if (window.showDashboardToast) window.showDashboardToast(data.error || 'Failed to duplicate rule', 'error');
                    }
                } catch (e) {
                    btn.disabled = false;
                }
            });
        });

        document.querySelectorAll('.btn-rule-edit').forEach(btn => {
            btn.addEventListener('click', () => {
                const id = parseInt(btn.dataset.id, 10);
                const rule = rulesList.find(r => r.id === id);
                if (rule) openRuleModal(rule);
            });
        });

        document.querySelectorAll('.btn-rule-delete').forEach(btn => {
            btn.addEventListener('click', () => {
                deleteRuleId = btn.dataset.id;
                deleteRuleName.textContent = `"${btn.dataset.name}"`;
                showModal(modalDeleteRule);
            });
        });
    }

    // Modal Helpers
    function showModal(modalEl) {
        if (!modalEl) return;
        modalEl.classList.remove('hidden');
        document.body.classList.add('modal-open');
    }

    function hideModal(modalEl) {
        if (!modalEl) return;
        modalEl.classList.add('hidden');
        const openModals = document.querySelectorAll('.modal-backdrop:not(.hidden)');
        if (openModals.length === 0) {
            document.body.classList.remove('modal-open');
        }
    }

    // Open Rule Modal
    function openRuleModal(rule = null) {
        document.getElementById('ruleModalTitle').textContent = rule ? 'Edit Automation Rule' : 'Create Automation Rule';
        document.getElementById('editRuleId').value = rule ? rule.id : '';
        document.getElementById('ruleName').value = rule ? rule.name : '';
        document.getElementById('rulePriority').value = rule ? rule.priority : 0;
        document.getElementById('ruleDescription').value = rule ? (rule.description || '') : '';
        document.getElementById('ruleTriggerType').value = rule ? rule.trigger_type : 'lead.created';
        document.getElementById('ruleIsActive').checked = rule ? rule.is_active : true;
        const matchTypeSelect = document.getElementById('ruleMatchType');
        if (matchTypeSelect) {
            matchTypeSelect.value = (rule && rule.condition_groups && rule.condition_groups.match_type) ? rule.condition_groups.match_type : 'AND';
        }

        conditionsContainer.innerHTML = '';
        actionsContainer.innerHTML = '';

        if (rule && Array.isArray(rule.conditions) && rule.conditions.length > 0) {
            rule.conditions.forEach(c => addConditionRow(c));
        }

        if (rule && Array.isArray(rule.actions) && rule.actions.length > 0) {
            rule.actions.forEach(a => addActionRow(a));
        } else {
            // Default first action
            addActionRow({ type: 'assign_lead', config: { mode: 'round_robin' } });
        }

        showModal(modalRuleBuilder);
    }

    // Add Condition Row
    function addConditionRow(data = {}) {
        const row = document.createElement('div');
        row.className = 'dynamic-row';

        const fieldVal = data.field || 'lead.score';
        const opVal = data.operator || 'greater_than';
        const valVal = data.value !== undefined ? data.value : '';

        row.innerHTML = `
            <select class="cond-field" style="flex: 2; min-width: 170px;">
                ${SUPPORTED_FIELDS.map(f => `<option value="${f.value}" ${f.value === fieldVal ? 'selected' : ''}>${f.label}</option>`).join('')}
            </select>
            <select class="cond-op" style="flex: 1.5; min-width: 140px;">
                ${SUPPORTED_OPERATORS.map(o => `<option value="${o.value}" ${o.value === opVal ? 'selected' : ''}>${o.label}</option>`).join('')}
            </select>
            <input type="text" class="cond-val" style="flex: 2; min-width: 140px;" placeholder="Value to match" value="${escapeHtml(String(valVal))}">
            <button type="button" class="row-btn-delete" title="Remove condition">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <line x1="18" y1="6" x2="6" y2="18"></line>
                    <line x1="6" y1="6" x2="18" y2="18"></line>
                </svg>
            </button>
        `;

        row.querySelector('.row-btn-delete').addEventListener('click', () => row.remove());
        conditionsContainer.appendChild(row);
    }

    // Add Action Row
    function addActionRow(data = {}) {
        const row = document.createElement('div');
        row.className = 'dynamic-row';

        const actionType = data.type || 'assign_lead';
        const config = data.config || {};

        row.innerHTML = `
            <div style="display:flex; align-items:center; gap:8px; width:100%; flex-wrap:wrap;">
                <select class="action-type-select" style="flex: 2; min-width: 220px;">
                    ${SUPPORTED_ACTIONS.map(a => `<option value="${a.value}" ${a.value === actionType ? 'selected' : ''}>${a.label}</option>`).join('')}
                </select>
                <div class="action-config-container" style="flex: 3; min-width: 260px; display:flex; gap:8px; flex-wrap:wrap;"></div>
                <button type="button" class="row-btn-delete" title="Remove action">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
        `;

        const typeSelect = row.querySelector('.action-type-select');
        const configContainer = row.querySelector('.action-config-container');

        function renderConfig(type, cfg = {}) {
            configContainer.innerHTML = '';
            if (type === 'assign_lead' || type === 'assign_conversation') {
                const mode = cfg.mode || 'round_robin';
                const userId = cfg.user_id || '';
                configContainer.innerHTML = `
                    <select class="cfg-assign-mode" style="flex:1;">
                        <option value="round_robin" ${mode === 'round_robin' ? 'selected' : ''}>Round-Robin (All Members)</option>
                        <option value="specific_user" ${mode === 'specific_user' ? 'selected' : ''}>Specific Team Member</option>
                        <option value="language_match" ${mode === 'language_match' ? 'selected' : ''}>Match Spoken Language</option>
                    </select>
                    <select class="cfg-assign-user ${mode === 'specific_user' ? '' : 'hidden'}" style="flex:1.5;">
                        <option value="">Select Assignee...</option>
                        ${teamMembers.map(m => `<option value="${m.id}" ${m.id == userId ? 'selected' : ''}>${escapeHtml(m.name)} (${m.role_name})</option>`).join('')}
                    </select>
                `;
                const modeSelect = configContainer.querySelector('.cfg-assign-mode');
                const userSelect = configContainer.querySelector('.cfg-assign-user');
                modeSelect.addEventListener('change', () => {
                    if (modeSelect.value === 'specific_user') {
                        userSelect.classList.remove('hidden');
                    } else {
                        userSelect.classList.add('hidden');
                    }
                });
            } else if (type === 'change_conversation_status') {
                const status = cfg.status || 'resolved';
                configContainer.innerHTML = `
                    <select class="cfg-conv-status" style="width:100%;">
                        <option value="open" ${status === 'open' ? 'selected' : ''}>Set status to OPEN</option>
                        <option value="resolved" ${status === 'resolved' ? 'selected' : ''}>Set status to RESOLVED</option>
                    </select>
                `;
            } else if (type === 'send_bot_message') {
                const msg = cfg.message || '';
                configContainer.innerHTML = `
                    <input type="text" class="cfg-bot-message" style="width:100%;" placeholder="Enter automated message to send in chat..." value="${escapeHtml(msg)}">
                `;
            } else if (type === 'send_channel_message') {
                const ch = cfg.channel || 'webchat';
                const msg = cfg.message || '';
                configContainer.innerHTML = `
                    <select class="cfg-channel" style="flex:1;">
                        <option value="webchat" ${ch === 'webchat' ? 'selected' : ''}>Webchat Widget</option>
                        <option value="whatsapp" ${ch === 'whatsapp' ? 'selected' : ''}>WhatsApp</option>
                        <option value="telegram" ${ch === 'telegram' ? 'selected' : ''}>Telegram</option>
                    </select>
                    <input type="text" class="cfg-channel-msg" style="flex:2;" placeholder="Message to deliver across channel..." value="${escapeHtml(msg)}">
                `;
            } else if (type === 'update_lead_status') {
                const status = cfg.status || 'QUALIFIED';
                configContainer.innerHTML = `
                    <select class="cfg-lead-status" style="width:100%;">
                        <option value="NEW" ${status === 'NEW' ? 'selected' : ''}>Status: NEW</option>
                        <option value="CONTACTED" ${status === 'CONTACTED' ? 'selected' : ''}>Status: CONTACTED</option>
                        <option value="QUALIFIED" ${status === 'QUALIFIED' ? 'selected' : ''}>Status: QUALIFIED</option>
                        <option value="UNQUALIFIED" ${status === 'UNQUALIFIED' ? 'selected' : ''}>Status: UNQUALIFIED</option>
                    </select>
                `;
            } else if (type === 'qualify_lead') {
                configContainer.innerHTML = `
                    <span style="font-size:12px; color:#16a34a; font-weight:600; padding:6px 0;">Automatically qualifies lead and triggers qualification workflows</span>
                `;
            } else if (type === 'add_contact_tag') {
                const tag = cfg.tag || '';
                configContainer.innerHTML = `
                    <input type="text" class="cfg-contact-tag" style="width:100%;" placeholder="Tag name (e.g. VIP, Hot Lead, Urgent)" value="${escapeHtml(tag)}">
                `;
            } else if (type === 'trigger_webhook') {
                const eventName = cfg.event_name || 'automation.triggered';
                configContainer.innerHTML = `
                    <input type="text" class="cfg-webhook-event" style="width:100%;" placeholder="Webhook event name (e.g. automation.triggered)" value="${escapeHtml(eventName)}">
                `;
            } else if (type === 'send_notification') {
                const title = cfg.title || '';
                const body = cfg.message || cfg.body || '';
                configContainer.innerHTML = `
                    <input type="text" class="cfg-notif-title" style="flex:1;" placeholder="Notification Title" value="${escapeHtml(title)}">
                    <input type="text" class="cfg-notif-msg" style="flex:2;" placeholder="Notification message body..." value="${escapeHtml(body)}">
                `;
            } else if (type === 'apply_sla_policy') {
                const prio = cfg.priority || 'normal';
                configContainer.innerHTML = `
                    <select class="cfg-sla-prio" style="width:100%;">
                        <option value="urgent" ${prio === 'urgent' ? 'selected' : ''}>Urgent Priority SLA</option>
                        <option value="high" ${prio === 'high' ? 'selected' : ''}>High Priority SLA</option>
                        <option value="normal" ${prio === 'normal' ? 'selected' : ''}>Normal Priority SLA</option>
                        <option value="low" ${prio === 'low' ? 'selected' : ''}>Low Priority SLA</option>
                    </select>
                `;
            } else if (type === 'route_by_language') {
                const fb = cfg.fallback_user_id || '';
                configContainer.innerHTML = `
                    <select class="cfg-route-fallback" style="width:100%;">
                        <option value="">Fallback Assignee (Round Robin)</option>
                        ${teamMembers.map(m => `<option value="${m.id}" ${m.id == fb ? 'selected' : ''}>Fallback: ${escapeHtml(m.name)}</option>`).join('')}
                    </select>
                `;
            }
        }

        typeSelect.addEventListener('change', () => renderConfig(typeSelect.value));
        renderConfig(actionType, config);

        row.querySelector('.row-btn-delete').addEventListener('click', () => row.remove());
        actionsContainer.appendChild(row);
    }

    // Fetch Business Hours
    async function fetchBusinessHours() {
        try {
            const res = await fetch('/api/automation/business-hours/index.php');
            const data = await res.json();
            if (data.success) {
                currentBizConfig = data.config;
                availableTimezones = data.available_timezones || [];
                renderBusinessHoursForm(currentBizConfig, availableTimezones);
            }
        } catch (e) {
            console.error('Error fetching business hours:', e);
        }
    }

    function renderBusinessHoursForm(cfg, timezones) {
        const tzSelect = document.getElementById('bizTimezone');
        tzSelect.innerHTML = timezones.map(tz => `<option value="${tz}" ${tz === cfg.timezone ? 'selected' : ''}>${tz}</option>`).join('');

        const isEnabledCheck = document.getElementById('bizIsEnabled');
        const isEnabledLabel = document.getElementById('bizEnabledLabel');
        isEnabledCheck.checked = cfg.is_enabled;
        isEnabledLabel.textContent = cfg.is_enabled ? 'Enabled (Enforcing Operating Schedule)' : 'Disabled (Always Open)';

        document.getElementById('currentTimezonePreview').textContent = `Current time in ${cfg.timezone}: ${cfg.current_time}`;
        document.getElementById('bizAfterHoursMsg').value = cfg.after_hours_message || '';

        // Live indicator in header
        const liveBox = document.getElementById('liveBizStatusBox');
        const liveText = document.getElementById('liveBizStatusText');
        const dot = liveBox.querySelector('.status-dot-large');

        if (!cfg.is_enabled) {
            dot.className = 'status-dot-large green';
            liveText.textContent = 'Business hours check is DISABLED (Operating 24/7)';
        } else if (cfg.is_currently_open) {
            dot.className = 'status-dot-large green';
            liveText.textContent = 'Organization is currently ONLINE & OPEN';
        } else {
            dot.className = 'status-dot-large red';
            liveText.textContent = 'Organization is currently CLOSED (After-Hours)';
        }

        // Weekly schedule grid
        const grid = document.getElementById('weeklyScheduleGrid');
        grid.innerHTML = DAYS_OF_WEEK.map(day => {
            const dayData = (cfg.schedule && cfg.schedule[day]) || { enabled: true, start: '09:00', end: '18:00' };
            return `
                <div class="schedule-day-row" data-day="${day}">
                    <div class="day-label">${day}</div>
                    <label class="switch-inline">
                        <input type="checkbox" class="day-enable-toggle" ${dayData.enabled ? 'checked' : ''}>
                        <span class="slider"></span>
                    </label>
                    <div class="day-times ${dayData.enabled ? '' : 'hidden'}">
                        <input type="time" class="time-input day-start" value="${escapeHtml(dayData.start || '09:00')}">
                        <span>to</span>
                        <input type="time" class="time-input day-end" value="${escapeHtml(dayData.end || '18:00')}">
                    </div>
                    <div class="day-closed-text ${dayData.enabled ? 'hidden' : ''}">Closed</div>
                </div>
            `;
        }).join('');

        // Wire day toggles
        grid.querySelectorAll('.schedule-day-row').forEach(row => {
            const toggle = row.querySelector('.day-enable-toggle');
            const times = row.querySelector('.day-times');
            const closed = row.querySelector('.day-closed-text');

            toggle.addEventListener('change', () => {
                if (toggle.checked) {
                    times.classList.remove('hidden');
                    closed.classList.add('hidden');
                } else {
                    times.classList.add('hidden');
                    closed.classList.remove('hidden');
                }
            });
        });
    }

    // Fetch Execution Logs
    async function fetchExecutions() {
        const search = document.getElementById('logSearchInput').value.trim();
        const status = document.getElementById('logStatusFilter').value;
        const ruleId = document.getElementById('logRuleFilter').value;

        const tbody = document.getElementById('logsTableBody');
        tbody.innerHTML = `<tr><td colspan="7" class="loading-cell">Loading execution history...</td></tr>`;

        try {
            const params = new URLSearchParams({
                search,
                status,
                rule_id: ruleId,
                page: logsPagination.page,
                per_page: logsPagination.perPage
            });

            const res = await fetch(`/api/automation/executions/index.php?${params.toString()}`);
            const data = await res.json();

            if (!data.success) {
                tbody.innerHTML = `<tr><td colspan="7" class="empty-cell">${escapeHtml(data.error || 'Failed to load logs')}</td></tr>`;
                return;
            }

            const logs = data.executions || [];
            logsPagination = data.pagination || logsPagination;

            if (logs.length === 0) {
                tbody.innerHTML = `<tr><td colspan="7" class="empty-cell">No execution logs recorded yet.</td></tr>`;
                updatePaginationControls('logs', logsPagination);
                return;
            }

            tbody.innerHTML = logs.map(l => {
                const targetText = l.entity_id ? `${l.entity_type} #${l.entity_id}` : l.entity_type;
                const canRetry = l.status === 'failed' || l.status === 'retrying';
                return `
                    <tr>
                        <td style="font-size: 12px; color:#4b5563;">${escapeHtml(l.created_at)}</td>
                        <td><span class="status-badge ${l.status}">${l.status}</span></td>
                        <td style="font-weight: 600; color: #111827;">${escapeHtml(l.rule_name)}</td>
                        <td><code>${escapeHtml(l.trigger_event)}</code></td>
                        <td><span class="tag-pill">${escapeHtml(targetText)}</span></td>
                        <td><span style="color:#6b7280; font-size:12px;">${l.latency_ms} ms</span></td>
                        <td style="text-align: right; white-space:nowrap;">
                            ${canRetry ? `<button class="btn btn-warning btn-sm btn-retry-exec" data-id="${l.id}" style="margin-right:4px;">Retry</button>` : ''}
                            <button class="btn btn-secondary btn-sm btn-view-trace" data-log='${escapeJsonForAttr(l)}'>View Trace</button>
                        </td>
                    </tr>
                `;
            }).join('');

            updatePaginationControls('logs', logsPagination);

            tbody.querySelectorAll('.btn-view-trace').forEach(btn => {
                btn.addEventListener('click', () => {
                    const log = JSON.parse(btn.dataset.log);
                    openExecutionDetailsModal(log);
                });
            });

            tbody.querySelectorAll('.btn-retry-exec').forEach(btn => {
                btn.addEventListener('click', async () => {
                    const id = btn.dataset.id;
                    btn.disabled = true;
                    btn.textContent = 'Retrying...';
                    try {
                        const res = await fetch('/api/automation/executions/retry.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ execution_id: parseInt(id, 10) })
                        });
                        const data = await res.json();
                        if (data.success) {
                            await fetchExecutions();
                        } else {
                            alert(data.error || 'Failed to retry execution');
                        }
                    } finally {
                        btn.disabled = false;
                    }
                });
            });
        } catch (e) {
            tbody.innerHTML = `<tr><td colspan="7" class="empty-cell">Network error loading execution logs.</td></tr>`;
        }
    }

    // Open Execution Details Modal
    function openExecutionDetailsModal(log) {
        document.getElementById('execModalRuleName').textContent = log.rule_name;
        document.getElementById('execModalMeta').textContent = `Event: ${log.trigger_event} • Target: ${log.entity_type} #${log.entity_id || 'N/A'} • Latency: ${log.latency_ms}ms • Timestamp: ${log.created_at}`;

        const badge = document.getElementById('execModalStatusBadge');
        badge.className = `status-badge ${log.status}`;
        badge.textContent = log.status.toUpperCase();

        document.getElementById('execModalConditions').textContent = JSON.stringify(log.matched_conditions, null, 2);
        document.getElementById('execModalActions').textContent = JSON.stringify(log.actions_taken, null, 2);

        const errBox = document.getElementById('execModalErrorBox');
        if (log.error_message) {
            document.getElementById('execModalErrorText').textContent = log.error_message;
            errBox.classList.remove('hidden');
        } else {
            errBox.classList.add('hidden');
        }

        showModal(modalExecutionDetails);
    }

    // Pagination helper
    function updatePaginationControls(type, pagination) {
        const info = document.getElementById(`${type}PaginationInfo`);
        const btnPrev = document.getElementById(`btnPrev${type === 'rules' ? 'Rules' : 'Logs'}`);
        const btnNext = document.getElementById(`btnNext${type === 'rules' ? 'Rules' : 'Logs'}`);

        if (!info || !btnPrev || !btnNext) return;

        const start = pagination.total === 0 ? 0 : (pagination.page - 1) * pagination.perPage + 1;
        const end = Math.min(pagination.page * pagination.perPage, pagination.total);

        info.textContent = `Showing ${start} to ${end} of ${pagination.total} ${type}`;
        btnPrev.disabled = pagination.page <= 1;
        btnNext.disabled = pagination.page >= pagination.total_pages;
    }

    // Setup Event Listeners
    function setupEventListeners() {
        // Create rule button
        btnCreateRule.addEventListener('click', () => openRuleModal());

        // Close builder modal
        btnCloseRuleModal.addEventListener('click', () => hideModal(modalRuleBuilder));
        btnCancelRuleModal.addEventListener('click', () => hideModal(modalRuleBuilder));

        // Close on backdrop click
        document.querySelectorAll('.modal-backdrop').forEach(backdrop => {
            backdrop.addEventListener('click', (e) => {
                if (e.target === backdrop) {
                    hideModal(backdrop);
                }
            });
        });

        // Close on Escape key
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                const openModal = document.querySelector('.modal-backdrop:not(.hidden)');
                if (openModal) {
                    hideModal(openModal);
                }
            }
        });

        // Add condition / action buttons
        btnAddCondition.addEventListener('click', () => addConditionRow());
        btnAddAction.addEventListener('click', () => addActionRow());

        // Rule Form Submit
        formRuleBuilder.addEventListener('submit', async (e) => {
            e.preventDefault();

            const id = document.getElementById('editRuleId').value;
            const name = document.getElementById('ruleName').value.trim();
            const description = document.getElementById('ruleDescription').value.trim();
            const priority = parseInt(document.getElementById('rulePriority').value, 10) || 0;
            const trigger_type = document.getElementById('ruleTriggerType').value;
            const is_active = document.getElementById('ruleIsActive').checked ? 1 : 0;

            // Collect conditions
            const conditions = [];
            conditionsContainer.querySelectorAll('.dynamic-row').forEach(row => {
                const field = row.querySelector('.cond-field').value;
                const operator = row.querySelector('.cond-op').value;
                const value = row.querySelector('.cond-val').value.trim();
                conditions.push({ field, operator, value });
            });

            const matchType = document.getElementById('ruleMatchType') ? document.getElementById('ruleMatchType').value : 'AND';

            // Collect actions
            const actions = [];
            actionsContainer.querySelectorAll('.dynamic-row').forEach(row => {
                const type = row.querySelector('.action-type-select').value;
                const config = {};

                if (type === 'assign_lead' || type === 'assign_conversation') {
                    const mode = row.querySelector('.cfg-assign-mode').value;
                    config.mode = mode;
                    if (mode === 'specific_user') {
                        config.user_id = parseInt(row.querySelector('.cfg-assign-user').value, 10) || null;
                    }
                } else if (type === 'change_conversation_status') {
                    config.status = row.querySelector('.cfg-conv-status').value;
                } else if (type === 'send_bot_message') {
                    config.message = row.querySelector('.cfg-bot-message').value.trim();
                } else if (type === 'send_channel_message') {
                    config.channel = row.querySelector('.cfg-channel') ? row.querySelector('.cfg-channel').value : 'webchat';
                    config.message = row.querySelector('.cfg-channel-msg') ? row.querySelector('.cfg-channel-msg').value.trim() : '';
                } else if (type === 'update_lead_status') {
                    config.status = row.querySelector('.cfg-lead-status').value;
                } else if (type === 'qualify_lead') {
                    // empty config
                } else if (type === 'add_contact_tag') {
                    config.tag = row.querySelector('.cfg-contact-tag') ? row.querySelector('.cfg-contact-tag').value.trim() : '';
                } else if (type === 'trigger_webhook') {
                    config.event_name = row.querySelector('.cfg-webhook-event').value.trim();
                } else if (type === 'send_notification') {
                    config.title = row.querySelector('.cfg-notif-title') ? row.querySelector('.cfg-notif-title').value.trim() : '';
                    config.message = row.querySelector('.cfg-notif-msg') ? row.querySelector('.cfg-notif-msg').value.trim() : '';
                } else if (type === 'apply_sla_policy') {
                    config.priority = row.querySelector('.cfg-sla-prio') ? row.querySelector('.cfg-sla-prio').value : 'normal';
                } else if (type === 'route_by_language') {
                    const fb = row.querySelector('.cfg-route-fallback') ? row.querySelector('.cfg-route-fallback').value : '';
                    config.fallback_user_id = fb ? parseInt(fb, 10) : null;
                }

                actions.push({ type, config });
            });

            if (actions.length === 0) {
                if (window.showDashboardToast) window.showDashboardToast('Please add at least one action for this rule.', 'warning');
                return;
            }

            const payload = {
                name,
                description,
                priority,
                trigger_type,
                conditions,
                condition_groups: {
                    match_type: matchType,
                    conditions: conditions
                },
                actions,
                is_active
            };

            const endpoint = id ? '/api/automation/rules/update.php' : '/api/automation/rules/create.php';
            if (id) payload.id = parseInt(id, 10);

            try {
                const submitBtn = document.getElementById('btnSubmitRuleModal');
                submitBtn.disabled = true;
                submitBtn.textContent = 'Saving...';

                const res = await fetch(endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
                });
                const data = await res.json();
                submitBtn.disabled = false;
                submitBtn.textContent = 'Save Automation Rule';

                if (!data.success) {
                    if (window.showDashboardToast) window.showDashboardToast(data.error || 'Failed to save automation rule', 'error');
                    return;
                }

                hideModal(modalRuleBuilder);
                if (window.showDashboardToast) window.showDashboardToast('Automation rule saved.', 'success');
                fetchRules();
                fetchOverview();
            } catch (err) {
                if (window.showDashboardToast) window.showDashboardToast('Network error while saving rule', 'error');
                document.getElementById('btnSubmitRuleModal').disabled = false;
                document.getElementById('btnSubmitRuleModal').textContent = 'Save Automation Rule';
            }
        });

        // Business Hours Form Submit
        document.getElementById('formBusinessHours').addEventListener('submit', async (e) => {
            e.preventDefault();

            const timezone = document.getElementById('bizTimezone').value;
            const is_enabled = document.getElementById('bizIsEnabled').checked;
            const after_hours_message = document.getElementById('bizAfterHoursMsg').value.trim();

            const schedule = {};
            document.querySelectorAll('.schedule-day-row').forEach(row => {
                const day = row.dataset.day;
                const enabled = row.querySelector('.day-enable-toggle').checked;
                const start = row.querySelector('.day-start').value;
                const end = row.querySelector('.day-end').value;
                schedule[day] = { enabled, start, end };
            });

            const btnSave = document.getElementById('btnSaveBizHours');
            btnSave.disabled = true;
            btnSave.innerHTML = `<span>Saving...</span>`;

            try {
                const res = await fetch('/api/automation/business-hours/update.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        timezone,
                        is_enabled,
                        after_hours_message,
                        schedule
                    })
                });
                const data = await res.json();
                btnSave.disabled = false;
                btnSave.innerHTML = `<span>Save Business Hours</span>`;

                if (!data.success) {
                    if (window.showDashboardToast) window.showDashboardToast(data.error || 'Failed to save business hours', 'error');
                    return;
                }

                fetchOverview();
                fetchBusinessHours();
                if (window.showDashboardToast) window.showDashboardToast('Business hours schedule updated successfully!', 'success');
            } catch (err) {
                btnSave.disabled = false;
                btnSave.innerHTML = `<span>Save Business Hours</span>`;
                if (window.showDashboardToast) window.showDashboardToast('Network error saving business hours', 'error');
            }
        });

        document.getElementById('bizIsEnabled').addEventListener('change', (e) => {
            const label = document.getElementById('bizEnabledLabel');
            label.textContent = e.target.checked ? 'Enabled (Enforcing Operating Schedule)' : 'Disabled (Always Open)';
        });

        // Close Trace Modal
        btnCloseExecModal.addEventListener('click', () => hideModal(modalExecutionDetails));
        btnCloseExecModalBtn.addEventListener('click', () => hideModal(modalExecutionDetails));

        // Delete Modal Listeners
        btnCloseDeleteModal.addEventListener('click', () => hideModal(modalDeleteRule));
        btnCancelDeleteModal.addEventListener('click', () => hideModal(modalDeleteRule));
        btnConfirmDeleteRule.addEventListener('click', async () => {
            if (!deleteRuleId) return;
            try {
                btnConfirmDeleteRule.disabled = true;
                const res = await fetch('/api/automation/rules/delete.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: deleteRuleId })
                });
                const data = await res.json();
                btnConfirmDeleteRule.disabled = false;
                hideModal(modalDeleteRule);
                if (data.success) {
                    fetchRules();
                    fetchOverview();
                } else {
                    if (window.showDashboardToast) window.showDashboardToast(data.error || 'Failed to delete rule', 'error');
                }
            } catch (e) {
                btnConfirmDeleteRule.disabled = false;
                hideModal(modalDeleteRule);
            }
        });

        // Search & Filters
        let searchTimer;
        document.getElementById('ruleSearchInput').addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => { rulesPagination.page = 1; fetchRules(); }, 300);
        });
        document.getElementById('ruleTriggerFilter').addEventListener('change', () => { rulesPagination.page = 1; fetchRules(); });
        document.getElementById('ruleStatusFilter').addEventListener('change', () => { rulesPagination.page = 1; fetchRules(); });

        document.getElementById('btnPrevRules').addEventListener('click', () => {
            if (rulesPagination.page > 1) { rulesPagination.page--; fetchRules(); }
        });
        document.getElementById('btnNextRules').addEventListener('click', () => {
            if (rulesPagination.page < rulesPagination.total_pages) { rulesPagination.page++; fetchRules(); }
        });

        // Logs Search & Filters
        document.getElementById('logSearchInput').addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => { logsPagination.page = 1; fetchExecutions(); }, 300);
        });
        document.getElementById('logStatusFilter').addEventListener('change', () => { logsPagination.page = 1; fetchExecutions(); });
        document.getElementById('logRuleFilter').addEventListener('change', () => { logsPagination.page = 1; fetchExecutions(); });
        document.getElementById('btnRefreshLogs').addEventListener('click', () => fetchExecutions());

        document.getElementById('btnPrevLogs').addEventListener('click', () => {
            if (logsPagination.page > 1) { logsPagination.page--; fetchExecutions(); }
        });
        document.getElementById('btnNextLogs').addEventListener('click', () => {
            if (logsPagination.page < logsPagination.total_pages) { logsPagination.page++; fetchExecutions(); }
        });

        // Process Queue Button
        const btnProcessQueue = document.getElementById('btnProcessQueue');
        if (btnProcessQueue) {
            btnProcessQueue.addEventListener('click', async () => {
                btnProcessQueue.disabled = true;
                btnProcessQueue.textContent = 'Processing...';
                try {
                    const res = await fetch('/api/automation/queue/process.php', { method: 'POST' });
                    const data = await res.json();
                    if (data.success) {
                        await fetchExecutions();
                    }
                } catch (e) {
                    console.error('Queue processing error:', e);
                } finally {
                    btnProcessQueue.disabled = false;
                    btnProcessQueue.innerHTML = `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg> <span>Process Queue</span>`;
                }
            });
        }

        // SLA Policy Form
        const formSla = document.getElementById('formSlaPolicy');
        if (formSla) {
            formSla.addEventListener('submit', async (e) => {
                e.preventDefault();
                const payload = {
                    name: document.getElementById('slaName').value.trim(),
                    first_response_target_minutes: parseInt(document.getElementById('slaFirstResponseTarget').value, 10),
                    resolution_target_minutes: parseInt(document.getElementById('slaResolutionTarget').value, 10),
                    priority: document.getElementById('slaPriority').value,
                    use_business_hours: document.getElementById('slaUseBusinessHours').checked ? 1 : 0,
                    is_active: document.getElementById('slaIsActive').checked ? 1 : 0
                };

                const saveBtn = document.getElementById('btnSaveSlaPolicy');
                saveBtn.disabled = true;
                saveBtn.textContent = 'Saving...';

                try {
                    const res = await fetch('/api/automation/slas/save.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(payload)
                    });
                    const data = await res.json();
                    if (data.success) {
                        const status = document.getElementById('slaSaveStatus');
                        if (status) {
                            status.style.display = 'inline';
                            setTimeout(() => status.style.display = 'none', 3000);
                        }
                        await fetchSlaPolicy();
                    } else {
                        if (window.showDashboardToast) window.showDashboardToast(data.error || 'Failed to save SLA policy', 'error');
                    }
                } catch (err) {
                    if (window.showDashboardToast) window.showDashboardToast('Network error saving SLA policy', 'error');
                } finally {
                    saveBtn.disabled = false;
                    saveBtn.textContent = 'Save SLA Policy';
                }
            });
        }

        // Check SLA Breaches Button
        const btnCheckSla = document.getElementById('btnCheckSlaBreaches');
        if (btnCheckSla) {
            btnCheckSla.addEventListener('click', async () => {
                btnCheckSla.disabled = true;
                btnCheckSla.textContent = 'Checking...';
                try {
                    await fetch('/api/automation/slas/check.php', { method: 'POST' });
                    await fetchSlaBreaches();
                } catch (e) {
                    console.error('Error checking SLA breaches:', e);
                } finally {
                    btnCheckSla.disabled = false;
                    btnCheckSla.innerHTML = `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"></polyline><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path></svg> <span>Check Breaches Now</span>`;
                }
            });
        }
    }

    // Fetch SLA Policy
    async function fetchSlaPolicy() {
        try {
            const res = await fetch('/api/automation/slas/index.php');
            const data = await res.json();
            if (data.success && data.policy) {
                slaPolicy = data.policy;
                const nameEl = document.getElementById('slaName');
                const respEl = document.getElementById('slaFirstResponseTarget');
                const resolEl = document.getElementById('slaResolutionTarget');
                const prioEl = document.getElementById('slaPriority');
                const bhEl = document.getElementById('slaUseBusinessHours');
                const actEl = document.getElementById('slaIsActive');

                if (nameEl) nameEl.value = slaPolicy.name || 'Standard Support SLA';
                if (respEl) respEl.value = slaPolicy.first_response_target_minutes || 15;
                if (resolEl) resolEl.value = slaPolicy.resolution_target_minutes || 120;
                if (prioEl) prioEl.value = slaPolicy.priority || 'normal';
                if (bhEl) bhEl.checked = slaPolicy.use_business_hours ? true : false;
                if (actEl) actEl.checked = slaPolicy.is_active ? true : false;
            }
        } catch (e) {
            console.error('Error fetching SLA policy:', e);
        }
    }

    // Fetch SLA Breaches
    async function fetchSlaBreaches() {
        const tbody = document.getElementById('slaBreachesTableBody');
        if (!tbody) return;
        try {
            const res = await fetch('/api/automation/slas/breaches.php?limit=25');
            const data = await res.json();
            if (data.success && Array.isArray(data.breaches)) {
                slaBreaches = data.breaches;
                const badge = document.getElementById('badgeSlaBreaches');
                if (badge) {
                    badge.textContent = slaBreaches.length;
                    badge.style.display = slaBreaches.length > 0 ? 'inline-block' : 'none';
                }

                if (slaBreaches.length === 0) {
                    tbody.innerHTML = `<tr><td colspan="6" class="empty-cell" style="text-align:center; padding:20px; color:#10b981;">No active SLA breaches. Team is within target times!</td></tr>`;
                    return;
                }

                tbody.innerHTML = slaBreaches.map(b => `
                    <tr>
                        <td style="font-size:12px; color:#475467;">${escapeHtml(b.created_at)}</td>
                        <td><strong>#${b.conversation_id}</strong></td>
                        <td><span class="status-badge ${b.breach_type === 'resolution' ? 'urgent' : 'high'}">${escapeHtml(b.breach_type)}</span></td>
                        <td>${b.target_minutes} min</td>
                        <td><strong style="color:#ef4444;">${b.actual_minutes} min</strong></td>
                        <td><span class="status-badge ${b.status === 'open' ? 'failed' : 'success'}">${escapeHtml(b.status)}</span></td>
                    </tr>
                `).join('');
            }
        } catch (e) {
            console.error('Error fetching SLA breaches:', e);
            tbody.innerHTML = `<tr><td colspan="6" class="empty-cell">Failed to load SLA breaches.</td></tr>`;
        }
    }

    // Helpers
    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function escapeJsonForAttr(obj) {
        return escapeHtml(JSON.stringify(obj));
    }

    function formatTimeAgo(dateStr) {
        const d = new Date(dateStr);
        const now = new Date();
        const diffSec = Math.floor((now - d) / 1000);
        if (diffSec < 60) return 'just now';
        if (diffSec < 3600) return `${Math.floor(diffSec / 60)}m ago`;
        if (diffSec < 86400) return `${Math.floor(diffSec / 3600)}h ago`;
        return `${Math.floor(diffSec / 86400)}d ago`;
    }

    // Start
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
