let currentOrgId = 0;
let currentTenant = null;
let currentAvailablePlans = [];

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('tenants');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Tenant Details & Overview';

    const urlParams = new URLSearchParams(window.location.search);
    currentOrgId = parseInt(urlParams.get('id') || '0', 10);

    if (currentOrgId <= 0) {
        AdminShell.showToast('Invalid Tenant ID', 'error');
        window.location.href = '/admin/tenants/';
        return;
    }

    // Bind Modals & Action Events
    setupEventListeners();

    // Load initial data
    loadTenantDetail();
});

function setupEventListeners() {
    // Header status toggle button
    document.getElementById('btnToggleStatus')?.addEventListener('click', confirmStatusToggle);
    document.getElementById('btnQuickStatusToggle')?.addEventListener('click', confirmStatusToggle);

    // Edit Tenant Profile Modal
    document.getElementById('btnOpenEditModal')?.addEventListener('click', openEditModal);
    document.getElementById('btnCloseEditModal')?.addEventListener('click', closeEditModal);
    document.getElementById('btnCancelEditModal')?.addEventListener('click', closeEditModal);
    document.getElementById('btnSaveEditTenant')?.addEventListener('click', saveTenantProfile);

    // Change Plan Modal
    document.getElementById('btnOpenPlanModal')?.addEventListener('click', openPlanModal);
    document.getElementById('btnClosePlanModal')?.addEventListener('click', closePlanModal);
    document.getElementById('btnCancelPlanModal')?.addEventListener('click', closePlanModal);
    document.getElementById('btnSavePlanChange')?.addEventListener('click', savePlanChange);

    // Impersonate / Open Customer Workspace
    document.getElementById('btnImpersonateTenant')?.addEventListener('click', () => {
        if (!currentTenant) return;
        window.open(`/dashboard/`, '_blank');
    });
}

function switchDetailTab(tabId) {
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.tab-pane').forEach(p => p.classList.remove('active'));

    const btn = document.querySelector(`.tab-btn[data-tab="${tabId}"]`);
    if (btn) btn.classList.add('active');

    const pane = document.getElementById(tabId);
    if (pane) pane.classList.add('active');
}

async function loadTenantDetail() {
    try {
        const res = await fetch(`/api/admin/tenants/detail.php?id=${currentOrgId}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load tenant details', 'error');
            return;
        }

        currentTenant = data.tenant;
        currentAvailablePlans = data.available_plans || [];

        renderHeader(data.tenant);
        renderOverview(data);
        renderUsers(data.users);
        renderAgents(data.bots);
        renderDocs(data.documents);
        renderConvs(data.conversations);
        renderLeads(data.leads);
        renderInvoices(data.invoices);
        renderWebhooks(data.webhooks);
        renderUsageTab(data.quotas);
        renderApiTokens(data.api_tokens, data.bots);
        renderAudit(data.audit_logs);

    } catch (err) {
        AdminShell.showToast('Network error loading tenant details', 'error');
    }
}

function renderHeader(t) {
    document.getElementById('tenantName').textContent = t.name;
    const isSuspended = t.status === 'suspended';

    // Status pill
    const sBadge = document.getElementById('tenantStatusBadge');
    sBadge.className = isSuspended ? 'badge-pill-danger' : 'badge-pill-success';
    sBadge.textContent = isSuspended ? 'Suspended' : 'Active';

    // Plan pill
    const pBadge = document.getElementById('tenantPlanBadge');
    pBadge.textContent = t.plan_name ? `${t.plan_name} Plan` : 'Free Plan';

    // Meta row
    document.getElementById('metaOrgId').textContent = `#${t.id}`;
    document.getElementById('metaSlug').textContent = t.slug;
    document.getElementById('metaSupportEmail').textContent = t.support_email || 'Not configured';
    document.getElementById('metaCreatedAt').textContent = formatDate(t.created_at);

    // Action button text and styling
    const textStatus = document.getElementById('textStatusBtn');
    const btnToggle = document.getElementById('btnToggleStatus');
    const textQuickStatus = document.getElementById('textQuickStatusBtn');
    const btnQuickStatus = document.getElementById('btnQuickStatusToggle');

    if (isSuspended) {
        textStatus.textContent = 'Activate';
        btnToggle.className = 'btn-action-outline btn-action-activate';
        textQuickStatus.textContent = 'Activate Tenant';
        btnQuickStatus.className = 'btn-quick-action btn-quick-action-success';
    } else {
        textStatus.textContent = 'Suspend';
        btnToggle.className = 'btn-action-outline btn-action-suspend';
        textQuickStatus.textContent = 'Suspend Tenant';
        btnQuickStatus.className = 'btn-quick-action btn-quick-action-danger';
    }
}

function renderOverview(data) {
    const t = data.tenant;
    const q = data.quotas;
    const stats = data.summary_stats;
    const owner = data.owner;

    // --- Column 1: Company Information ---
    const initialChar = (t.name || 'A').trim().charAt(0).toUpperCase();
    document.getElementById('companyInitialAvatar').textContent = initialChar || 'A';
    document.getElementById('infoCompanyName').textContent = t.name;
    document.getElementById('infoDomain').textContent = t.website || (t.slug ? `app.${t.slug}.com` : 'Not configured');
    
    const infoPlanBadge = document.getElementById('infoPlanBadge');
    infoPlanBadge.textContent = t.plan_name ? `${t.plan_name}` : 'Free';
    
    const infoStatusBadge = document.getElementById('infoStatusBadge');
    infoStatusBadge.className = t.status === 'suspended' ? 'badge-pill-danger' : 'badge-pill-success';
    infoStatusBadge.textContent = t.status === 'suspended' ? 'Suspended' : 'Active';

    document.getElementById('infoCreatedAt').textContent = formatDate(t.created_at);
    document.getElementById('infoNextBilling').textContent = t.current_period_end ? formatDate(t.current_period_end) : 'N/A';
    document.getElementById('infoTimezone').textContent = t.timezone || 'UTC';

    document.getElementById('infoOwnerName').textContent = owner ? owner.name : 'No Owner Assigned';
    document.getElementById('infoOwnerEmail').textContent = owner ? owner.email : 'N/A';

    // --- Column 2: Usage Overview ---
    if (q) {
        // AI Messages
        document.getElementById('statMsgText').textContent = q.messages.display;
        setProgressBar('barMsg', q.messages.percentage);

        // Conversations
        document.getElementById('statConvsText').textContent = q.conversations.display;
        setProgressBar('barConvs', q.conversations.percentage);

        // Storage
        document.getElementById('statStorageText').textContent = q.storage.display;
        setProgressBar('barStorage', q.storage.percentage);

        // Team Members
        document.getElementById('statTeamText').textContent = q.team.display;
        setProgressBar('barTeam', q.team.percentage);

        // AI Agents
        document.getElementById('statAgentsText').textContent = q.agents.display;
        setProgressBar('barAgents', q.agents.percentage);
    }

    // --- Bottom Row: Summary Statistic Cards ---
    if (stats) {
        document.getElementById('sumTotalUsers').textContent = (stats.total_users || 0).toLocaleString();
        document.getElementById('sumTotalAgents').textContent = (stats.total_agents || 0).toLocaleString();
        document.getElementById('sumTotalConvs').textContent = (stats.total_conversations || 0).toLocaleString();
        document.getElementById('sumTotalLeads').textContent = (stats.leads_generated || 0).toLocaleString();
    }

    // Update Tab Badges
    document.getElementById('badgeUsersCount').textContent = (data.users || []).length;
    document.getElementById('badgeAgentsCount').textContent = (data.bots || []).length;
    document.getElementById('badgeDocsCount').textContent = (data.documents || []).length;
    document.getElementById('badgeLeadsCount').textContent = (data.leads || []).length;
}

function setProgressBar(elementId, percentage) {
    const bar = document.getElementById(elementId);
    if (!bar) return;
    const clamped = Math.min(100, Math.max(0, percentage || 0));
    bar.style.width = clamped + '%';
    bar.classList.remove('progress-bar-warning', 'progress-bar-danger');
    if (clamped >= 95) {
        bar.classList.add('progress-bar-danger');
    } else if (clamped >= 80) {
        bar.classList.add('progress-bar-warning');
    }
}

function renderUsers(users) {
    const tbody = document.getElementById('detailUsersBody');
    if (!users || users.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--admin-text-muted);">No members enrolled in this tenant.</td></tr>';
        return;
    }
    let html = '';
    users.forEach(u => {
        html += `
            <tr>
                <td><strong>${escapeHtml(u.name)}</strong></td>
                <td>${escapeHtml(u.email)}</td>
                <td><span class="badge badge-info">${escapeHtml(u.role_name)}</span></td>
                <td><span class="badge badge-${u.status === 'active' ? 'success' : 'neutral'}">${escapeHtml(u.status)}</span></td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${u.last_login_at ? formatDate(u.last_login_at) : 'Never'}</td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function renderAgents(bots) {
    const tbody = document.getElementById('detailAgentsBody');
    if (!bots || bots.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--admin-text-muted);">No bots configured.</td></tr>';
        return;
    }
    let html = '';
    bots.forEach(b => {
        html += `
            <tr>
                <td><strong>${escapeHtml(b.name)}</strong></td>
                <td><span class="badge badge-${b.status === 'active' ? 'success' : 'neutral'}">${escapeHtml(b.status)}</span></td>
                <td><code style="font-size:0.75rem; background:#f1f5f9; padding:2px 6px; border-radius:4px; font-family:monospace;">${escapeHtml(b.public_key || 'No key')}</code></td>
                <td>${b.domain_count} allowlisted</td>
                <td>${b.conversation_count} conversations</td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function renderDocs(docs) {
    const tbody = document.getElementById('detailDocsBody');
    if (!docs || docs.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--admin-text-muted);">No documents uploaded yet.</td></tr>';
        return;
    }
    let html = '';
    docs.forEach(d => {
        const sizeFormatted = d.file_size_bytes 
            ? (d.file_size_bytes >= 1048576 ? (d.file_size_bytes / 1048576).toFixed(1) + ' MB' : Math.round(d.file_size_bytes / 1024) + ' KB')
            : '-';
        html += `
            <tr>
                <td><strong>${escapeHtml(d.filename)}</strong></td>
                <td><span class="badge badge-neutral">${escapeHtml(d.file_type || 'file')}</span></td>
                <td><span class="badge badge-success">${escapeHtml(d.status)}</span></td>
                <td style="font-size:0.8rem; color:#64748b;">${sizeFormatted}</td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${formatDate(d.created_at)}</td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function renderConvs(convs) {
    const tbody = document.getElementById('detailConvsBody');
    if (!convs || convs.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--admin-text-muted);">No conversations recorded.</td></tr>';
        return;
    }
    let html = '';
    convs.forEach(c => {
        html += `
            <tr>
                <td><strong>#${c.id}</strong></td>
                <td>${escapeHtml(c.bot_name || 'Agent')}</td>
                <td><span class="badge badge-neutral">${escapeHtml(c.status)}</span></td>
                <td><strong>${c.message_count}</strong> messages</td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${formatDate(c.updated_at || c.created_at)}</td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function renderLeads(leads) {
    const tbody = document.getElementById('detailLeadsBody');
    if (!leads || leads.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:var(--admin-text-muted);">No leads captured.</td></tr>';
        return;
    }
    let html = '';
    leads.forEach(l => {
        html += `
            <tr>
                <td><strong>${escapeHtml(l.name || 'Anonymous')}</strong></td>
                <td>${escapeHtml(l.email || '-')}</td>
                <td>${escapeHtml(l.phone || '-')}</td>
                <td><span class="badge badge-${(l.score || 0) >= 70 ? 'success' : 'neutral'}">${l.score || 0}</span></td>
                <td><span class="badge badge-info">${escapeHtml(l.status)}</span></td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${formatDate(l.created_at)}</td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function renderInvoices(invoices) {
    const tbody = document.getElementById('detailInvoicesBody');
    if (!invoices || invoices.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--admin-text-muted);">No invoices generated.</td></tr>';
        return;
    }
    let html = '';
    invoices.forEach(i => {
        html += `
            <tr>
                <td><strong>${escapeHtml(i.invoice_number)}</strong></td>
                <td>₹${Math.round(parseFloat(i.amount || 0)).toLocaleString('en-IN')}</td>
                <td><span class="badge badge-success">${escapeHtml(i.status)}</span></td>
                <td>${escapeHtml(i.billing_reason || 'Subscription')}</td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${formatDate(i.invoice_date)}</td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function renderWebhooks(whs) {
    const tbody = document.getElementById('detailWebhooksBody');
    if (!whs || whs.length === 0) {
        tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; color:var(--admin-text-muted);">No webhooks registered.</td></tr>';
        return;
    }
    let html = '';
    whs.forEach(w => {
        html += `
            <tr>
                <td><strong>${escapeHtml(w.name)}</strong></td>
                <td><code style="font-size:0.8rem; font-family:monospace;">${escapeHtml(w.target_url)}</code></td>
                <td>${typeof w.events === 'string' ? escapeHtml(w.events) : JSON.stringify(w.events)}</td>
                <td><span class="badge badge-${w.status === 'active' ? 'success' : 'neutral'}">${escapeHtml(w.status)}</span></td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function renderUsageTab(q) {
    if (!q) return;
    document.getElementById('usageDetailMsgStat').textContent = q.messages.display;
    setProgressBar('usageDetailMsgBar', q.messages.percentage);

    document.getElementById('usageDetailStorageStat').textContent = q.storage.display;
    setProgressBar('usageDetailStorageBar', q.storage.percentage);

    document.getElementById('usageDetailTeamStat').textContent = q.team.display;
    setProgressBar('usageDetailTeamBar', q.team.percentage);

    document.getElementById('usageDetailAgentStat').textContent = q.agents.display;
    setProgressBar('usageDetailAgentBar', q.agents.percentage);
}

function renderApiTokens(tokens, bots) {
    const tbody = document.getElementById('detailApiTokensBody');
    const items = [];

    // Bot Public Widget Keys
    (bots || []).forEach(b => {
        if (b.public_key) {
            items.push({
                name: b.name,
                type: 'Widget Key',
                prefix: b.public_key,
                status: b.status || 'active',
                last_used: 'Active in widget',
                created: b.created_at
            });
        }
    });

    // REST API Tokens
    (tokens || []).forEach(t => {
        items.push({
            name: t.name,
            type: 'REST Token',
            prefix: t.token_prefix ? t.token_prefix + '...' : 'pk_live_...',
            status: t.status,
            last_used: t.last_used_at ? formatDate(t.last_used_at) : 'Never',
            created: t.created_at
        });
    });

    if (items.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:var(--admin-text-muted);">No API keys or tokens generated.</td></tr>';
        return;
    }

    let html = '';
    items.forEach(item => {
        html += `
            <tr>
                <td><strong>${escapeHtml(item.name)}</strong></td>
                <td><span class="badge badge-info">${escapeHtml(item.type)}</span></td>
                <td><code style="font-family:monospace; font-size:0.75rem; background:#f1f5f9; padding:2px 6px; border-radius:4px;">${escapeHtml(item.prefix)}</code></td>
                <td><span class="badge badge-${item.status === 'active' ? 'success' : 'neutral'}">${escapeHtml(item.status)}</span></td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${escapeHtml(item.last_used)}</td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${formatDate(item.created)}</td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

function renderAudit(logs) {
    const tbody = document.getElementById('detailAuditBody');
    if (!logs || logs.length === 0) {
        tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; color:var(--admin-text-muted);">No audit events.</td></tr>';
        return;
    }
    let html = '';
    logs.forEach(a => {
        html += `
            <tr>
                <td><span class="badge badge-info">${escapeHtml(a.action)}</span></td>
                <td>${escapeHtml(a.resource_type || '-')}</td>
                <td style="font-family:monospace; font-size:0.8rem;">${escapeHtml(a.ip_address || '-')}</td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${formatDate(a.created_at)}</td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

// -------------------------------------------------------------
// STATUS TOGGLE CONFIRMATION & API
// -------------------------------------------------------------
async function confirmStatusToggle() {
    if (!currentTenant) return;
    const isSuspended = currentTenant.status === 'suspended';
    const newStatus = isSuspended ? 'active' : 'suspended';
    const actionVerb = isSuspended ? 'activate' : 'suspend';

    const ok = await AdminShell.confirmAction({
        title: `${isSuspended ? 'Activate' : 'Suspend'} Tenant`,
        message: `Are you sure you want to ${actionVerb} this tenant organization (${currentTenant.name})?`,
        confirmText: isSuspended ? 'Activate' : 'Suspend',
        danger: !isSuspended,
    });
    if (!ok) {
        return;
    }

    try {
        const res = await fetch('/api/admin/tenants/detail.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({
                action: 'update_status',
                organization_id: currentOrgId,
                status: newStatus
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || `Tenant ${actionVerb}d successfully`);
            loadTenantDetail();
        } else {
            AdminShell.showToast(data.error || 'Failed to update tenant status', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error updating tenant status', 'error');
    }
}

// -------------------------------------------------------------
// EDIT TENANT PROFILE MODAL
// -------------------------------------------------------------
function openEditModal() {
    if (!currentTenant) return;
    document.getElementById('editOrgName').value = currentTenant.name || '';
    document.getElementById('editOrgSlug').value = currentTenant.slug || '';
    document.getElementById('editOrgWebsite').value = currentTenant.website || '';
    document.getElementById('editOrgSupportEmail').value = currentTenant.support_email || '';
    
    const tzSelect = document.getElementById('editOrgTimezone');
    if (tzSelect) {
        tzSelect.value = currentTenant.timezone || 'UTC';
    }

    document.getElementById('editTenantModal').style.display = 'flex';
}

function closeEditModal() {
    document.getElementById('editTenantModal').style.display = 'none';
}

async function saveTenantProfile() {
    const name = document.getElementById('editOrgName').value.trim();
    const slug = document.getElementById('editOrgSlug').value.trim();
    const website = document.getElementById('editOrgWebsite').value.trim();
    const supportEmail = document.getElementById('editOrgSupportEmail').value.trim();
    const timezone = document.getElementById('editOrgTimezone').value;

    if (!name) {
        AdminShell.showToast('Organization name is required', 'error');
        return;
    }

    const btn = document.getElementById('btnSaveEditTenant');
    btn.disabled = true;
    btn.textContent = 'Saving...';

    try {
        const res = await fetch('/api/admin/tenants/detail.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({
                action: 'update_profile',
                organization_id: currentOrgId,
                name,
                slug,
                website,
                support_email: supportEmail,
                timezone
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('Tenant profile updated successfully');
            closeEditModal();
            loadTenantDetail();
        } else {
            AdminShell.showToast(data.error || 'Failed to update tenant profile', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error updating tenant', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Save Changes';
    }
}

// -------------------------------------------------------------
// CHANGE PLAN MODAL
// -------------------------------------------------------------
function isValidGstRate(raw) {
    if (raw === undefined || raw === null || raw === '') return false;
    const str = String(raw).trim();
    if (str === '' || isNaN(Number(str))) return false;
    const num = Number(str);
    return Number.isFinite(num) && num >= 0 && num <= 100;
}

function updateDetailPlanBreakdown() {
    const select = document.getElementById('modalPlanSelect');
    const cycleSelect = document.getElementById('modalBillingCycle');
    const box = document.getElementById('modalPlanBreakdown');
    const content = document.getElementById('modalPlanBreakdownContent');
    const badge = document.getElementById('modalCycleBadge');
    const btnSave = document.getElementById('btnSavePlanChange');
    if (!select || !box || !content) return;

    const planId = parseInt(select.value, 10);
    const p = (currentAvailablePlans || []).find(x => parseInt(x.id, 10) === planId);
    if (!p) {
        box.style.display = 'none';
        if (btnSave) btnSave.disabled = true;
        return;
    }

    const cycle = (cycleSelect?.value || 'monthly').toLowerCase();
    const isYearly = cycle === 'yearly';
    if (badge) {
        badge.textContent = isYearly ? 'Yearly' : 'Monthly';
        badge.style.background = isYearly ? '#ecfdf5' : '#e0e7ff';
        badge.style.color = isYearly ? '#065f46' : '#3730a3';
    }

    if (!isValidGstRate(p.gst_rate_percent)) {
        content.innerHTML = `
            <div style="display:flex; justify-content:space-between; margin-bottom:4px;">
                <span>Target Plan:</span>
                <strong>${escapeHtml(p.name)}</strong>
            </div>
            <div style="color:#dc2626; padding:8px 0; font-size:13px; font-weight:500;">
                Tax configuration unavailable or invalid for ${escapeHtml(p.name)}. Cannot change plan.
            </div>
        `;
        box.style.display = 'block';
        if (btnSave) btnSave.disabled = true;
        return;
    }

    if (btnSave) btnSave.disabled = false;

    const baseAmount = isYearly
        ? (p.yearly_price_inr !== undefined && p.yearly_price_inr !== null ? parseFloat(p.yearly_price_inr) : (p.price_inr ? parseFloat(p.price_inr) * 10 : 0))
        : parseFloat(p.price_inr || 0);
    const rawRate = Number(p.gst_rate_percent);
    const rate = +(Math.round(rawRate + 'e+2') + 'e-2');
    const basePaise = Math.round(baseAmount * 100);
    const taxPaise = rate > 0 ? Math.round(basePaise * (rate / 100.0)) : 0;
    const totalPaise = basePaise + taxPaise;
    const base = basePaise / 100;
    const tax = taxPaise / 100;
    const total = totalPaise / 100;
    const periodLabel = isYearly ? '/year' : '/month';

    content.innerHTML = `
        <div style="display:flex; justify-content:space-between; margin-bottom:4px;">
            <span>Target Plan:</span>
            <strong>${escapeHtml(p.name)}</strong>
        </div>
        <div style="display:flex; justify-content:space-between; margin-bottom:4px;">
            <span>Billing Cycle:</span>
            <span style="font-weight:600; text-transform:capitalize;">${cycle}</span>
        </div>
        <div style="display:flex; justify-content:space-between; margin-bottom:4px;">
            <span>Base Amount:</span>
            <span>₹${base.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</span>
        </div>
        <div style="display:flex; justify-content:space-between; margin-bottom:4px;">
            <span>GST Rate (%):</span>
            <span>${rate > 0 ? rate + '%' : '0% (Exempt)'}</span>
        </div>
        <div style="display:flex; justify-content:space-between; margin-bottom:4px;">
            <span>GST Amount:</span>
            <span>₹${tax.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</span>
        </div>
        <div style="display:flex; justify-content:space-between; margin-top:6px; padding-top:6px; border-top:1px solid #e2e8f0; font-weight:700; color:#0f172a;">
            <span>Total Plan Value:</span>
            <span style="color:#2563eb;">₹${total.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} <small style="font-weight:normal; color:#64748b;">${periodLabel}</small></span>
        </div>
    `;
    box.style.display = 'block';
}

function openPlanModal() {
    if (!currentTenant) return;
    document.getElementById('modalOrgName').value = currentTenant.name;

    const cycleSelect = document.getElementById('modalBillingCycle');
    const initialCycle = (currentTenant.subscription_billing_cycle || currentTenant.billing_cycle || 'monthly').toLowerCase() === 'yearly' ? 'yearly' : 'monthly';
    if (cycleSelect) {
        cycleSelect.value = initialCycle;
        cycleSelect.onchange = () => {
            renderDetailPlanOptions();
            updateDetailPlanBreakdown();
        };
    }

    function renderDetailPlanOptions() {
        const select = document.getElementById('modalPlanSelect');
        const currentSelected = select.value;
        const cycle = cycleSelect ? cycleSelect.value : 'monthly';
        select.innerHTML = '';
        (currentAvailablePlans || []).filter(p => p.slug !== 'free' && parseFloat(p.price_inr || 0) > 0).forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            const price = (cycle === 'yearly')
                ? (p.yearly_price_inr ? Math.round(p.yearly_price_inr) : Math.round(p.price_inr * 10))
                : Math.round(p.price_inr || 0);
            const suffix = (cycle === 'yearly') ? '/yr' : '/mo';
            opt.textContent = `${p.name} — ₹${price.toLocaleString('en-IN')}${suffix}`;
            select.appendChild(opt);
        });
        if (currentSelected && [...select.options].some(o => o.value == currentSelected)) {
            select.value = currentSelected;
        } else if (currentTenant.plan_id && [...select.options].some(o => o.value == currentTenant.plan_id)) {
            select.value = currentTenant.plan_id;
        }
    }

    const planSelect = document.getElementById('modalPlanSelect');
    planSelect.onchange = () => updateDetailPlanBreakdown();

    renderDetailPlanOptions();
    updateDetailPlanBreakdown();

    document.getElementById('planModal').style.display = 'flex';
}

function closePlanModal() {
    const box = document.getElementById('modalPlanBreakdown');
    if (box) box.style.display = 'none';
    document.getElementById('planModal').style.display = 'none';
}

async function savePlanChange() {
    const planId = parseInt(document.getElementById('modalPlanSelect').value, 10);
    const cycle = (document.getElementById('modalBillingCycle')?.value || 'monthly').toLowerCase();
    const btn = document.getElementById('btnSavePlanChange');

    const p = (currentAvailablePlans || []).find(x => parseInt(x.id, 10) === planId);
    if (!p || !isValidGstRate(p.gst_rate_percent)) {
        AdminShell.showToast('Tax configuration is invalid or unavailable for this plan.', 'error');
        return;
    }

    btn.disabled = true;
    btn.textContent = 'Saving...';

    try {
        const res = await fetch('/api/admin/tenants/detail.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({
                action: 'change_plan',
                organization_id: currentOrgId,
                plan_id: planId,
                billing_cycle: cycle
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Subscription plan changed');
            closePlanModal();
            loadTenantDetail();
        } else {
            AdminShell.showToast(data.error || 'Failed to change plan', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error changing plan', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Confirm Plan Change';
    }
}

// -------------------------------------------------------------
// FORMATTING HELPERS
// -------------------------------------------------------------
function formatDate(str) {
    if (!str) return '-';
    try {
        const d = new Date(str.replace(' ', 'T'));
        if (isNaN(d.getTime())) return str.substring(0, 10);
        return d.toLocaleDateString('en-US', {
            month: 'short',
            day: 'numeric',
            year: 'numeric'
        });
    } catch (_) {
        return str.substring(0, 10);
    }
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
