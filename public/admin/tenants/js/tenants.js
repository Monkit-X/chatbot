let availablePlans = [];
let loadedTenants = [];
let activeTenant = null;
let currentPage = 1;
let perPage = 10;
let totalRecords = 0;
let totalPages = 1;

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('tenants');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Tenants';

    // Check URL parameters (e.g. ?plan_id=2 or ?status=active)
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('status')) {
        const statusEl = document.getElementById('tenantStatusFilter');
        if (statusEl) statusEl.value = urlParams.get('status');
    }

    loadTenants(1);
    refreshDeletionQueueBadge();
    if (urlParams.get('open_deletion_queue') === '1') {
        openDeletionQueueModal();
    }

    // Filter listeners
    document.getElementById('tenantSearch')?.addEventListener('input', debounce(() => loadTenants(1), 250));
    document.getElementById('tenantPlanFilter')?.addEventListener('change', () => loadTenants(1));
    document.getElementById('tenantStatusFilter')?.addEventListener('change', () => loadTenants(1));
    document.getElementById('tenantSortFilter')?.addEventListener('change', () => loadTenants(1));
    document.getElementById('tenantsPerPageSelect')?.addEventListener('change', (e) => {
        perPage = parseInt(e.target.value, 10) || 10;
        loadTenants(1);
    });

    // Export CSV
    document.getElementById('btnExportTenants')?.addEventListener('click', exportTenantsCSV);

    // Modal submit listeners
    document.getElementById('btnSubmitAddTenant')?.addEventListener('click', submitAddTenant);
    document.getElementById('btnSubmitEditTenant')?.addEventListener('click', submitEditTenant);
    document.getElementById('btnSavePlanChange')?.addEventListener('click', savePlanChange);

    // Setup Dropdown action click handlers
    setupActionDropdown();

    // Close dropdown on outside click or escape
    document.addEventListener('click', (e) => {
        if (!e.target.closest('#tenantActionDropdown') && !e.target.closest('.btn-dots-action')) {
            closeActionDropdown();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            closeActionDropdown();
        }
    });

    // Close dropdown on window resize/scroll to avoid floating desync
    window.addEventListener('resize', closeActionDropdown);
    window.addEventListener('scroll', closeActionDropdown, true);
});

function debounce(fn, delay) {
    let timer;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), delay);
    };
}

async function loadTenants(page = 1) {
    currentPage = page;
    const search = document.getElementById('tenantSearch')?.value.trim() || '';
    const planId = document.getElementById('tenantPlanFilter')?.value || '';
    const status = document.getElementById('tenantStatusFilter')?.value || '';
    const sortBy = document.getElementById('tenantSortFilter')?.value || 'created_desc';
    const tbody = document.getElementById('tenantsTableBody');

    try {
        const query = new URLSearchParams({
            search,
            plan_id: planId,
            status,
            sort_by: sortBy,
            page: currentPage.toString(),
            per_page: perPage.toString()
        });

        const res = await fetch(`/api/admin/tenants/index.php?${query.toString()}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load tenants', 'error');
            return;
        }

        availablePlans = data.plans || [];
        populatePlanDropdowns();

        loadedTenants = data.tenants || [];
        const pagination = data.pagination || { total: loadedTenants.length, page: 1, per_page: perPage, total_pages: 1 };
        totalRecords = pagination.total;
        totalPages = pagination.total_pages;

        renderTenantsTable(loadedTenants);
        renderPagination(pagination);

    } catch (err) {
        AdminShell.showToast('Network error communicating with tenant API', 'error');
    }
}

function renderTenantsTable(tenants) {
    const tbody = document.getElementById('tenantsTableBody');
    if (!tbody) return;

    if (tenants.length === 0) {
        tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:36px; color:var(--admin-text-muted);">No matching tenant accounts found.</td></tr>';
        return;
    }

    let html = '';
    tenants.forEach(t => {
        // Plan pill styling
        const planSlug = (t.plan_slug || t.plan_name || 'starter').toLowerCase();
        let planClass = 'plan-pill-starter';
        if (planSlug.includes('free')) planClass = 'plan-pill-free';
        else if (planSlug.includes('pro')) planClass = 'plan-pill-pro';
        else if (planSlug.includes('enterprise')) planClass = 'plan-pill-enterprise';

        // Status dot pill styling
        let statusClass = t.status_class || 'status-active';
        let statusLabel = t.status_label || 'Active';
        if (!t.status_class) {
            if (t.status === 'suspended' || t.subscription_status === 'suspended') {
                statusClass = 'status-suspended';
                statusLabel = 'Suspended';
            } else if (t.status === 'deleted') {
                statusClass = 'status-inactive';
                statusLabel = 'Deleted';
            } else if (t.status === 'trial' || (t.subscription_status === 'trialing' && (!t.trial_ends_at || new Date(t.trial_ends_at) > new Date()))) {
                statusClass = 'status-trial';
                statusLabel = 'Trial';
            } else if (t.subscription_status === 'expired' || (t.subscription_status === 'trialing' && t.trial_ends_at && new Date(t.trial_ends_at) <= new Date())) {
                statusClass = 'status-expired';
                statusLabel = 'Expired';
            }
        }

        // Usage calculation
        const usagePercent = Math.min(100, Math.max(0, parseInt(t.usage_percent, 10) || 0));

        // Formatted dates and numbers
        const dateStr = t.created_at ? formatDate(t.created_at) : '-';
        const conversationsFormatted = Number(t.conversations_count || 0).toLocaleString();

        html += `
            <tr class="tenant-table-row" data-id="${t.id}" style="cursor: pointer;">
                <td>
                    <div class="entity-cell">
                        <div class="entity-avatar" style="background: hsl(${t.avatar_hue || 220}, 75%, 48%);">
                            ${escapeHtml(t.avatar_initial || 'O')}
                        </div>
                        <div>
                            <div class="entity-info-name">
                                <a href="/admin/tenants/detail.html?id=${t.id}" class="tenant-title-link" style="color:inherit; text-decoration:none;">${escapeHtml(t.name)}</a>
                            </div>
                            <div class="entity-info-sub">${escapeHtml(t.slug)}</div>
                        </div>
                    </div>
                </td>
                <td>
                    <span class="plan-pill ${planClass}">${escapeHtml(t.plan_name || 'Starter')}</span>
                </td>
                <td style="font-weight:600;">${Number(t.users_count || 0).toLocaleString()}</td>
                <td style="font-weight:600;">${Number(t.bots_count || 0).toLocaleString()}</td>
                <td style="font-weight:600;">${conversationsFormatted}</td>
                <td>
                    <div class="usage-progress-wrap">
                        <div class="usage-progress-track">
                            <div class="usage-progress-fill" style="width: ${usagePercent}%;"></div>
                        </div>
                        <span class="usage-progress-text">${usagePercent}%</span>
                    </div>
                </td>
                <td>
                    <span class="status-dot-pill ${statusClass}">
                        <span class="dot"></span>
                        <span>${statusLabel}</span>
                    </span>
                </td>
                <td style="font-size:0.8125rem; color:var(--admin-text-muted);">${dateStr}</td>
                <td style="text-align:right;">
                    <button type="button" class="btn-dots-action" data-id="${t.id}" aria-label="Tenant actions" title="Actions">
                        •••
                    </button>
                </td>
            </tr>
        `;
    });

    tbody.innerHTML = html;

    // Attach row navigation and 3-dots click events
    tbody.querySelectorAll('tr.tenant-table-row').forEach(row => {
        row.addEventListener('click', (e) => {
            if (e.target.closest('button, a, input, select')) return;
            const orgId = row.dataset.id;
            if (orgId) {
                window.location.href = `/admin/tenants/detail.html?id=${orgId}`;
            }
        });
    });

    tbody.querySelectorAll('.btn-dots-action').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            const id = parseInt(btn.dataset.id, 10);
            const tenant = loadedTenants.find(item => item.id === id);
            if (tenant) {
                openActionDropdown(btn, tenant);
            }
        });
    });
}

function formatDate(isoStr) {
    if (!isoStr) return '-';
    try {
        const d = new Date(isoStr);
        if (isNaN(d.getTime())) return isoStr.substring(0, 10);
        return d.toLocaleDateString('en-US', { month: 'short', day: '2-digit', year: 'numeric' });
    } catch (_) {
        return isoStr.substring(0, 10);
    }
}

function populatePlanDropdowns() {
    const filterSelect = document.getElementById('tenantPlanFilter');
    if (filterSelect && filterSelect.options.length <= 1) {
        availablePlans.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = p.name;
            filterSelect.appendChild(opt);
        });
    }

    const addSelect = document.getElementById('addTenantPlan');
    if (addSelect && addSelect.options.length === 0) {
        availablePlans.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = `${p.name} (₹${Math.round(p.price_inr).toLocaleString('en-IN')}/mo)`;
            addSelect.appendChild(opt);
        });
    }
}

function renderPagination(p) {
    const infoEl = document.getElementById('tenantsPaginationInfo');
    const navEl = document.getElementById('tenantsPaginationNav');
    if (!infoEl || !navEl) return;

    const start = p.total === 0 ? 0 : (p.page - 1) * p.per_page + 1;
    const end = Math.min(p.page * p.per_page, p.total);
    infoEl.textContent = `Showing ${start}-${end} of ${p.total.toLocaleString()} tenants`;

    let html = '';
    const current = p.page;
    const pages = p.total_pages;

    html += `<button type="button" class="btn-page-nav" ${current <= 1 ? 'disabled' : ''} onclick="loadTenants(${current - 1})" aria-label="Previous page">‹</button>`;

    // Page window logic
    for (let i = 1; i <= pages; i++) {
        if (i === 1 || i === pages || (i >= current - 1 && i <= current + 1)) {
            html += `<button type="button" class="btn-page-nav ${i === current ? 'active' : ''}" onclick="loadTenants(${i})">${i}</button>`;
        } else if (i === current - 2 || i === current + 2) {
            html += `<span style="padding:0 4px; color:var(--admin-text-muted);">…</span>`;
        }
    }

    html += `<button type="button" class="btn-page-nav" ${current >= pages ? 'disabled' : ''} onclick="loadTenants(${current + 1})" aria-label="Next page">›</button>`;
    navEl.innerHTML = html;
}

// -----------------------------------------------------------------------------
// Floating 3-Dots Dropdown Setup
// -----------------------------------------------------------------------------

function openActionDropdown(anchorBtn, tenant) {
    activeTenant = tenant;
    const dropdown = document.getElementById('tenantActionDropdown');
    if (!dropdown) return;

    // Remove active state from other buttons
    document.querySelectorAll('.btn-dots-action.active').forEach(b => b.classList.remove('active'));
    anchorBtn.classList.add('active');

    // Update status action label
    const toggleLabel = document.getElementById('actToggleStatusText');
    if (toggleLabel) {
        toggleLabel.textContent = tenant.status === 'suspended' ? 'Activate Tenant' : 'Suspend Tenant';
    }

    // Position dropdown floating layer
    dropdown.style.display = 'block';
    dropdown.classList.add('show');

    const rect = anchorBtn.getBoundingClientRect();
    const dropdownWidth = dropdown.offsetWidth || 200;
    const dropdownHeight = dropdown.offsetHeight || 280;

    let left = rect.right - dropdownWidth;
    let top = rect.bottom + 6;

    // Check bottom viewport overflow
    if (top + dropdownHeight > window.innerHeight) {
        top = rect.top - dropdownHeight - 6;
    }
    // Check left viewport overflow
    if (left < 10) {
        left = 10;
    }

    dropdown.style.left = `${left}px`;
    dropdown.style.top = `${top}px`;
}

function closeActionDropdown() {
    const dropdown = document.getElementById('tenantActionDropdown');
    if (dropdown) {
        dropdown.classList.remove('show');
        dropdown.style.display = 'none';
    }
    document.querySelectorAll('.btn-dots-action.active').forEach(b => b.classList.remove('active'));
}

function setupActionDropdown() {
    // 1. View Details
    document.getElementById('actViewDetails')?.addEventListener('click', () => {
        if (!activeTenant) return;
        closeActionDropdown();
        window.location.href = `/admin/tenants/detail.html?id=${activeTenant.id}`;
    });

    // 2. Edit Tenant
    document.getElementById('actEditTenant')?.addEventListener('click', () => {
        if (!activeTenant) return;
        closeActionDropdown();
        openEditTenantModal(activeTenant);
    });

    // 3. Manage Plan
    document.getElementById('actManagePlan')?.addEventListener('click', () => {
        if (!activeTenant) return;
        closeActionDropdown();
        openPlanModal(
            activeTenant.id,
            activeTenant.name,
            activeTenant.plan_id,
            activeTenant.subscription_billing_cycle || activeTenant.billing_cycle || 'monthly'
        );
    });

    // 4. Manage Users
    document.getElementById('actManageUsers')?.addEventListener('click', () => {
        if (!activeTenant) return;
        closeActionDropdown();
        window.location.href = `/admin/users/?organization_id=${activeTenant.id}`;
    });

    // 5. Manage AI Agents
    document.getElementById('actManageAgents')?.addEventListener('click', () => {
        if (!activeTenant) return;
        closeActionDropdown();
        window.location.href = `/admin/agents/?organization_id=${activeTenant.id}`;
    });

    // 6. View Usage & Costs
    document.getElementById('actViewUsage')?.addEventListener('click', () => {
        if (!activeTenant) return;
        closeActionDropdown();
        window.location.href = `/admin/tenants/detail.html?id=${activeTenant.id}#usage`;
    });

    // 7. View Invoices
    document.getElementById('actViewInvoices')?.addEventListener('click', () => {
        if (!activeTenant) return;
        closeActionDropdown();
        window.location.href = `/admin/tenants/detail.html?id=${activeTenant.id}#billing`;
    });

    // 8. Suspend / Activate Tenant
    document.getElementById('actToggleStatus')?.addEventListener('click', async () => {
        if (!activeTenant) return;
        const tenant = activeTenant;
        closeActionDropdown();

        const isSuspended = tenant.status === 'suspended';
        const newStatus = isSuspended ? 'active' : 'suspended';
        const actionVerb = isSuspended ? 'activate' : 'suspend';

        const ok = await AdminShell.confirmAction({
            title: `${isSuspended ? 'Activate' : 'Suspend'} Tenant`,
            message: `Are you sure you want to ${actionVerb} tenant '${tenant.name}'?`,
            confirmText: isSuspended ? 'Activate' : 'Suspend',
            danger: !isSuspended,
        });
        if (!ok) return;

        try {
            const res = await fetch('/api/admin/tenants/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: AdminShell.getCsrfHeaders(),
                body: JSON.stringify({
                    action: 'update_status',
                    organization_id: tenant.id,
                    status: newStatus
                })
            });
            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast(data.message || `Tenant ${actionVerb}d successfully`);
                loadTenants(currentPage);
            } else {
                AdminShell.showToast(data.error || 'Failed to update status', 'error');
            }
        } catch (_) {
            AdminShell.showToast('Network error updating status', 'error');
        }
    });

    // 9. Delete Tenant (with pre-deletion impact summary & 48-72h scheduled purge)
    document.getElementById('actDeleteTenant')?.addEventListener('click', async () => {
        if (!activeTenant) return;
        const tenant = activeTenant;
        closeActionDropdown();

        let summaryLines = `This will cascade-deactivate the organization, its users, and its AI agents, and schedule permanent removal in 72 hours (48–72h retention).`;
        try {
            const sumRes = await fetch(`/api/admin/tenants/index.php?action=deletion_summary&organization_id=${tenant.id}`, { credentials: 'same-origin' });
            const sumData = await sumRes.json();
            if (sumRes.ok && sumData.success && sumData.summary) {
                const s = sumData.summary;
                summaryLines = [
                    `The following will be deactivated immediately and permanently purged in ${sumData.retention_hours || 72} hours:`,
                    `• Users affected: ${s.users_associated} (${s.users_to_be_deleted} sole-org accounts deactivated/deleted, ${s.users_multi_org_detached} detached)`,
                    `• AI Agents: ${s.ai_agents} | Knowledge Docs: ${s.knowledge_documents}`,
                    `• Conversations: ${s.conversations} | Leads: ${s.leads} | Contacts: ${s.contacts}`,
                    `• R2 Assets: ${s.r2_assets}`,
                    `• Financial Records Preserved: ${s.preserved_invoices} invoices, ${s.preserved_payments} payments`,
                ].join('\n');
            }
        } catch (_) {}

        const ok = await AdminShell.confirmAction({
            title: 'Delete Tenant Organization',
            message: `Are you sure you want to delete tenant '${tenant.name}'?\n\n${summaryLines}`,
            confirmText: 'Queue for Deletion',
            danger: true,
        });
        if (!ok) return;

        try {
            const res = await fetch('/api/admin/tenants/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: AdminShell.getCsrfHeaders(),
                body: JSON.stringify({
                    action: 'delete_tenant',
                    organization_id: tenant.id,
                    confirm: true,
                    reason: 'Super Admin manual deletion'
                })
            });
            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast(data.message || 'Tenant queued for permanent deletion');
                loadTenants(currentPage);
                refreshDeletionQueueBadge();
            } else {
                AdminShell.showToast(data.error || 'Failed to delete tenant', 'error');
            }
        } catch (_) {
            AdminShell.showToast('Network error deleting tenant', 'error');
        }
    });
}

// -----------------------------------------------------------------------------
// Modals Handlers
// -----------------------------------------------------------------------------

function openAddTenantModal() {
    populatePlanDropdowns();
    document.getElementById('addTenantForm')?.reset();
    document.getElementById('addTenantModal').style.display = 'flex';
}

function closeAddTenantModal() {
    document.getElementById('addTenantModal').style.display = 'none';
}

async function submitAddTenant() {
    const name = document.getElementById('addTenantName').value.trim();
    const slug = document.getElementById('addTenantSlug').value.trim();
    const planId = parseInt(document.getElementById('addTenantPlan').value, 10);
    const adminName = document.getElementById('addTenantAdminName').value.trim();
    const adminEmail = document.getElementById('addTenantAdminEmail').value.trim();
    const adminPassword = document.getElementById('addTenantAdminPass').value;

    if (!name) {
        AdminShell.showToast('Please enter company name', 'error');
        return;
    }

    const btn = document.getElementById('btnSubmitAddTenant');
    btn.disabled = true;
    btn.textContent = 'Creating...';

    try {
        const res = await fetch('/api/admin/tenants/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({
                action: 'create_tenant',
                name,
                slug,
                plan_id: planId,
                admin_name: adminName,
                admin_email: adminEmail,
                admin_password: adminPassword
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Tenant created successfully');
            closeAddTenantModal();
            loadTenants(1);
        } else {
            AdminShell.showToast(data.error || 'Failed to create tenant', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error creating tenant', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Create Tenant';
    }
}

function openEditTenantModal(tenant) {
    document.getElementById('editOrgId').value = tenant.id;
    document.getElementById('editOrgName').value = tenant.name || '';
    document.getElementById('editOrgSlug').value = tenant.slug || '';
    document.getElementById('editOrgEmail').value = tenant.support_email || '';
    document.getElementById('editOrgWebsite').value = tenant.website || '';

    document.getElementById('editTenantModal').style.display = 'flex';
}

function closeEditTenantModal() {
    document.getElementById('editTenantModal').style.display = 'none';
}

async function submitEditTenant() {
    const orgId = parseInt(document.getElementById('editOrgId').value, 10);
    const name = document.getElementById('editOrgName').value.trim();
    const slug = document.getElementById('editOrgSlug').value.trim();
    const supportEmail = document.getElementById('editOrgEmail').value.trim();
    const website = document.getElementById('editOrgWebsite').value.trim();

    if (!name) {
        AdminShell.showToast('Organization name is required', 'error');
        return;
    }

    const btn = document.getElementById('btnSubmitEditTenant');
    btn.disabled = true;
    btn.textContent = 'Saving...';

    try {
        const res = await fetch('/api/admin/tenants/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({
                action: 'update_tenant',
                organization_id: orgId,
                name,
                slug,
                support_email: supportEmail,
                website
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Tenant updated successfully');
            closeEditTenantModal();
            loadTenants(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to update tenant', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error saving changes', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Save Changes';
    }
}

function isValidGstRate(raw) {
    if (raw === undefined || raw === null || raw === '') return false;
    const str = String(raw).trim();
    if (str === '' || isNaN(Number(str))) return false;
    const num = Number(str);
    return Number.isFinite(num) && num >= 0 && num <= 100;
}

function updateModalPlanBreakdown() {
    const select = document.getElementById('modalPlanSelect');
    const cycleSelect = document.getElementById('modalBillingCycle');
    const box = document.getElementById('modalPlanBreakdown');
    const content = document.getElementById('modalPlanBreakdownContent');
    const badge = document.getElementById('modalCycleBadge');
    const btnSave = document.getElementById('btnSavePlanChange');
    if (!select || !box || !content) return;

    const planId = parseInt(select.value, 10);
    const p = (availablePlans || []).find(x => parseInt(x.id, 10) === planId);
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

function openPlanModal(orgId, orgName, currentPlanId, currentCycle) {
    document.getElementById('modalOrgId').value = orgId;
    document.getElementById('modalOrgName').value = orgName;

    const cycleSelect = document.getElementById('modalBillingCycle');
    const initialCycle = (currentCycle === 'yearly') ? 'yearly' : 'monthly';
    if (cycleSelect) {
        cycleSelect.value = initialCycle;
        cycleSelect.onchange = () => {
            renderPlanOptions();
            updateModalPlanBreakdown();
        };
    }

    function renderPlanOptions() {
        const select = document.getElementById('modalPlanSelect');
        const currentSelected = select.value;
        const cycle = cycleSelect ? cycleSelect.value : 'monthly';
        select.innerHTML = '';
        (availablePlans || []).filter(p => p.slug !== 'free' && parseFloat(p.price_inr || 0) > 0).forEach(p => {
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
        } else if (currentPlanId && [...select.options].some(o => o.value == currentPlanId)) {
            select.value = currentPlanId;
        }
    }

    const planSelect = document.getElementById('modalPlanSelect');
    planSelect.onchange = () => updateModalPlanBreakdown();

    renderPlanOptions();
    updateModalPlanBreakdown();

    document.getElementById('planModal').style.display = 'flex';
}

function closePlanModal() {
    const box = document.getElementById('modalPlanBreakdown');
    if (box) box.style.display = 'none';
    document.getElementById('planModal').style.display = 'none';
}

async function savePlanChange() {
    const orgId = parseInt(document.getElementById('modalOrgId').value, 10);
    const planId = parseInt(document.getElementById('modalPlanSelect').value, 10);
    const cycle = (document.getElementById('modalBillingCycle')?.value || 'monthly').toLowerCase();
    const btn = document.getElementById('btnSavePlanChange');

    const p = (availablePlans || []).find(x => parseInt(x.id, 10) === planId);
    if (!p || !isValidGstRate(p.gst_rate_percent)) {
        AdminShell.showToast('Tax configuration is invalid or unavailable for this plan.', 'error');
        return;
    }

    btn.disabled = true;
    btn.textContent = 'Saving...';

    try {
        const res = await fetch('/api/admin/tenants/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({
                action: 'change_plan',
                organization_id: orgId,
                plan_id: planId,
                billing_cycle: cycle
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Plan updated successfully');
            closePlanModal();
            loadTenants(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to change plan', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error saving plan', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Confirm Plan Change';
    }
}

function exportTenantsCSV() {
    if (loadedTenants.length === 0) {
        AdminShell.showToast('No tenant records to export', 'warning');
        return;
    }

    const headers = ['ID', 'Company Name', 'Slug', 'Plan', 'Users', 'Agents', 'Conversations', 'Usage %', 'Status', 'Created At'];
    const rows = loadedTenants.map(t => [
        t.id,
        `"${(t.name || '').replace(/"/g, '""')}"`,
        `"${(t.slug || '').replace(/"/g, '""')}"`,
        `"${t.plan_name || 'Starter'}"`,
        t.users_count || 0,
        t.bots_count || 0,
        t.conversations_count || 0,
        `${t.usage_percent || 0}%`,
        t.status_label || t.status || 'Active',
        t.created_at || ''
    ]);

    const csvContent = 'data:text/csv;charset=utf-8,' + [headers.join(','), ...rows.map(e => e.join(','))].join('\n');
    const encodedUri = encodeURI(csvContent);
    const link = document.createElement('a');
    link.setAttribute('href', encodedUri);
    link.setAttribute('download', `tenants_export_${new Date().toISOString().substring(0, 10)}.csv`);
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

// =========================================================================
// ACCOUNT DELETION APPROVAL QUEUE (MODULE 12)
// =========================================================================

function openDeletionQueueModal() {
    const modal = document.getElementById('deletionQueueModal');
    if (modal) {
        modal.style.display = 'flex';
        loadDeletionQueue();
    }
}

function closeDeletionQueueModal() {
    const modal = document.getElementById('deletionQueueModal');
    if (modal) modal.style.display = 'none';
}

async function refreshDeletionQueueBadge() {
    const badge = document.getElementById('deletionQueueBadge');
    if (!badge) return;
    try {
        const res = await fetch('/api/admin/tenants/deletion-queue.php', { credentials: 'same-origin' });
        const data = await res.json();
        if (data && data.success) {
            const totalPending = Number(data.queue_count || 0) + Number(data.customer_requests_count || 0) + Number(data.scheduled_queue_count || 0);
            badge.textContent = totalPending;
            badge.style.display = totalPending > 0 ? 'inline-block' : 'none';
        }
    } catch (_) {
        // Silent badge refresh failure
    }
}

function formatCustomerDeletionStatus(status) {
    const map = {
        pending: { label: 'Pending', style: 'background:#fffbeb; color:#d97706; border:1px solid #fde68a;' },
        under_review: { label: 'Under Review', style: 'background:#eff6ff; color:#2563eb; border:1px solid #bfdbfe;' },
        approved: { label: 'Approved', style: 'background:#ecfdf5; color:#059669; border:1px solid #a7f3d0;' },
        rejected: { label: 'Rejected', style: 'background:#fef2f2; color:#dc2626; border:1px solid #fecaca;' },
        cancelled: { label: 'Cancelled', style: 'background:#f1f5f9; color:#64748b; border:1px solid #cbd5e1;' }
    };
    const cfg = map[String(status || '').toLowerCase()] || { label: String(status || 'Unknown'), style: '' };
    return `<span class="admin-badge" style="${cfg.style}">${escapeHtml(cfg.label)}</span>`;
}

async function loadDeletionQueue() {
    const tbody = document.getElementById('deletionQueueTableBody');
    const custBody = document.getElementById('customerDeletionRequestsTableBody');
    const schedBody = document.getElementById('scheduledDeletionQueueTableBody');
    if (!tbody) return;

    tbody.innerHTML = '<tr><td colspan="7" style="text-align:center; padding:24px; color:var(--admin-text-muted);">Fetching suspended accounts...</td></tr>';
    if (custBody) {
        custBody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:24px; color:var(--admin-text-muted);">Fetching customer deletion requests...</td></tr>';
    }
    if (schedBody) {
        schedBody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:24px; color:var(--admin-text-muted);">Fetching scheduled deletions...</td></tr>';
    }

    try {
        const res = await fetch('/api/admin/tenants/deletion-queue.php', { credentials: 'same-origin' });
        const data = await res.json();

        if (!data.success) {
            tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:24px; color:#ef4444;">Error: ${escapeHtml(data.error)}</td></tr>`;
            if (custBody) {
                custBody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:24px; color:#ef4444;">Error: ${escapeHtml(data.error)}</td></tr>`;
            }
            if (schedBody) {
                schedBody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:24px; color:#ef4444;">Error: ${escapeHtml(data.error)}</td></tr>`;
            }
            return;
        }

        const totalPending = Number(data.queue_count || 0) + Number(data.customer_requests_count || 0) + Number(data.scheduled_queue_count || 0);
        const badge = document.getElementById('deletionQueueBadge');
        if (badge) {
            badge.textContent = totalPending;
            badge.style.display = (totalPending > 0) ? 'inline-block' : 'none';
        }

        if (schedBody) {
            const schedItems = Array.isArray(data.scheduled_queue) ? data.scheduled_queue : [];
            if (schedItems.length === 0) {
                schedBody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:24px; color:var(--admin-text-muted);">No items currently in 48–72h scheduled deletion queue.</td></tr>';
            } else {
                schedBody.innerHTML = schedItems.map(item => {
                    const isQueued = item.status === 'queued';
                    const meta = item.entity_meta || {};
                    const metaSummary = Object.entries(meta).map(([k, v]) => `${k.replace(/_/g, ' ')}: ${v}`).slice(0, 3).join(' • ') || '—';
                    const badgeHtml = isQueued
                        ? `<span class="admin-badge admin-badge-warning" style="background:#fffbeb; color:#d97706; border:1px solid #fde68a;">Queued (${item.hours_remaining}h left)</span>`
                        : item.status === 'purged'
                            ? `<span class="admin-badge" style="background:#ecfdf5; color:#059669; border:1px solid #a7f3d0;">Purged</span>`
                            : `<span class="admin-badge" style="background:#f1f5f9; color:#64748b; border:1px solid #cbd5e1;">Cancelled</span>`;

                    const actionBtns = isQueued
                        ? `<button type="button" class="btn-admin btn-admin-danger" style="background:#ef4444; color:#fff; font-size:0.75rem; padding:4px 8px;" onclick="purgeScheduledDeletionNow(${Number(item.id)}, '${escapeHtml(item.entity_name).replace(/'/g, "\\'")}')">Purge Now</button>
                           <button type="button" class="btn-admin btn-admin-secondary" style="font-size:0.75rem; padding:4px 8px; margin-left:6px;" onclick="cancelScheduledDeletion(${Number(item.id)}, '${escapeHtml(item.entity_name).replace(/'/g, "\\'")}')">Restore</button>`
                        : `<span style="font-size:0.75rem; color:var(--admin-text-muted);">${escapeHtml(item.purged_at || item.cancelled_at || 'Done')}</span>`;

                    return `
                        <tr>
                            <td>
                                <div style="font-weight:600; color:#0f172a;">${escapeHtml(item.entity_name)}</div>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted);">#${Number(item.entity_id)} • Queue #${Number(item.id)}</div>
                            </td>
                            <td><span class="admin-badge">${escapeHtml(item.entity_type)}</span></td>
                            <td style="font-size:0.75rem; max-width:220px;">${escapeHtml(metaSummary)}</td>
                            <td style="font-size:0.8125rem;">${escapeHtml(String(item.purge_after || '').substring(0, 16))}</td>
                            <td>${badgeHtml}</td>
                            <td style="text-align:right; white-space:nowrap;">${actionBtns}</td>
                        </tr>
                    `;
                }).join('');
            }
        }

        if (custBody) {
            const custReqs = Array.isArray(data.customer_requests) ? data.customer_requests : [];
            if (custReqs.length === 0) {
                custBody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:24px; color:var(--admin-text-muted);">No customer account deletion requests found.</td></tr>';
            } else {
                custBody.innerHTML = custReqs.map(req => {
                    const isPending = req.status === 'pending' || req.status === 'under_review';
                    const scopeLabel = req.scope === 'organization_workspace' ? 'Organization Workspace' : 'User Account';
                    const requester = req.requester_name || req.requester_email || `User #${req.requested_by_user_id}`;
                    const orgName = req.organization_name || `Org #${req.organization_id}`;
                    const summary = `${requester} (${orgName} - ${scopeLabel})`.replace(/'/g, "\\'");
                    const reasonText = req.reason ? escapeHtml(req.reason) : '<span style="color:var(--admin-text-muted);">—</span>';
                    const notesHtml = req.review_notes
                        ? `<div style="font-size:0.75rem; color:var(--admin-text-muted); margin-top:4px;"><strong>Admin note:</strong> ${escapeHtml(req.review_notes)}</div>`
                        : '';
                    const coolingOff = req.cooling_off_ends_at ? escapeHtml(String(req.cooling_off_ends_at).substring(0, 10)) : '—';

                    let actionHtml = '';
                    if (isPending) {
                        actionHtml = `
                            <button type="button" class="btn-admin btn-admin-danger" style="background:#059669; color:#fff; font-size:0.75rem; padding:4px 8px;" onclick="openReviewCustomerDeletionModal(${Number(req.id)}, 'approve_customer_request', '${summary}')">Approve</button>
                            <button type="button" class="btn-admin btn-admin-secondary" style="font-size:0.75rem; padding:4px 8px; margin-left:6px; color:#dc2626; border-color:#fecaca;" onclick="openReviewCustomerDeletionModal(${Number(req.id)}, 'reject_customer_request', '${summary}')">Reject</button>
                        `;
                    } else {
                        const reviewer = req.reviewed_by_admin_name ? `by ${escapeHtml(req.reviewed_by_admin_name)}` : '';
                        actionHtml = `<span style="font-size:0.75rem; color:var(--admin-text-muted);">${reviewer || 'Processed'}</span>`;
                    }

                    return `
                        <tr>
                            <td>
                                <div style="font-weight:600; color:#0f172a;">${escapeHtml(requester)}</div>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted);">${escapeHtml(orgName)} • #${Number(req.id)}</div>
                            </td>
                            <td><span class="admin-badge">${escapeHtml(scopeLabel)}</span></td>
                            <td style="font-size:0.8125rem; max-width:220px;">${reasonText}${notesHtml}</td>
                            <td style="font-size:0.8125rem;">${coolingOff}</td>
                            <td>${formatCustomerDeletionStatus(req.status)}</td>
                            <td style="text-align:right; white-space:nowrap;">${actionHtml}</td>
                        </tr>
                    `;
                }).join('');
            }
        }

        if (!data.queue || data.queue.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center; padding:32px; color:var(--admin-text-muted);">No suspended accounts currently in deletion queue.</td></tr>';
            return;
        }

        tbody.innerHTML = data.queue.map(item => {
            const isEligible = item.is_eligible;
            const statusBadge = isEligible
                ? '<span class="admin-badge admin-badge-danger" style="background:#fef2f2; color:#ef4444; border:1px solid #fecaca;">Eligible (3+ Days)</span>'
                : `<span class="admin-badge admin-badge-warning" style="background:#fffbeb; color:#d97706; border:1px solid #fde68a;">Cooling off (${item.time_remaining})</span>`;

            const financialInfo = `<strong>${item.financial_records.payments_count}</strong> payments (₹${item.financial_records.total_paid_inr})`;

            const approveBtn = isEligible
                ? `<button type="button" class="btn-admin btn-admin-danger" style="background:#ef4444; color:#fff; font-size:0.75rem; padding:4px 8px;" onclick="promptApproveDeletion(${item.organization_id}, '${escapeHtml(item.name).replace(/'/g, "\\'")}')">Approve Deletion</button>`
                : `<button type="button" class="btn-admin btn-admin-secondary" style="font-size:0.75rem; padding:4px 8px; opacity:0.5; cursor:not-allowed;" title="Accounts must remain suspended for 3 days before deletion approval" disabled>Ineligible (<3 Days)</button>`;

            const rejectBtn = `<button type="button" class="btn-admin btn-admin-secondary" style="font-size:0.75rem; padding:4px 8px; margin-left:6px;" onclick="rejectDeletion(${item.organization_id}, '${escapeHtml(item.name).replace(/'/g, "\\'")}')">Reject</button>`;

            return `
                <tr>
                    <td>
                        <div style="font-weight:600; color:#0f172a;">${escapeHtml(item.name)}</div>
                        <div style="font-size:0.75rem; color:var(--admin-text-muted);">#${item.organization_id} • ${escapeHtml(item.slug)}</div>
                    </td>
                    <td><span class="admin-badge">${escapeHtml(item.plan_name)}</span></td>
                    <td style="font-size:0.8125rem;">${item.suspended_at ? item.suspended_at.substring(0, 10) : 'N/A'}</td>
                    <td><strong>${item.days_suspended}</strong> days</td>
                    <td>${statusBadge}</td>
                    <td style="font-size:0.8125rem;">${financialInfo}</td>
                    <td style="text-align:right; white-space:nowrap;">
                        ${approveBtn}
                        ${rejectBtn}
                    </td>
                </tr>
            `;
        }).join('');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:24px; color:#ef4444;">Network error loading deletion queue</td></tr>`;
    }
}

function promptApproveDeletion(orgId, orgName) {
    document.getElementById('delQueueOrgId').value = orgId;
    document.getElementById('delQueueOrgName').textContent = orgName;
    document.getElementById('delQueueReason').value = '';
    const modal = document.getElementById('confirmDeletionApprovalModal');
    if (modal) modal.style.display = 'flex';
}

function closeConfirmDeletionModal() {
    const modal = document.getElementById('confirmDeletionApprovalModal');
    if (modal) modal.style.display = 'none';
}

async function executeDeletionApproval() {
    const orgId = parseInt(document.getElementById('delQueueOrgId').value, 10);
    const reason = document.getElementById('delQueueReason').value.trim();

    if (!reason) {
        AdminShell.showToast('Please provide an administrative reason for deletion approval', 'warning');
        return;
    }

    const btn = document.getElementById('btnExecuteDeletionApproval');
    btn.disabled = true;
    btn.textContent = 'Purging...';

    try {
        const res = await fetch('/api/admin/tenants/deletion-queue.php', {
            method: 'POST',
            headers: AdminShell.getCsrfHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify({
                action: 'approve_deletion',
                organization_id: orgId,
                confirm: true,
                reason: reason
            })
        });

        const data = await res.json();
        if (data.success) {
            AdminShell.showToast(data.message || 'Account deletion approved and workspace purged', 'success');
            closeConfirmDeletionModal();
            loadDeletionQueue();
            loadTenants(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to approve deletion', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error executing deletion approval', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Approve & Purge';
    }
}

async function rejectDeletion(orgId, orgName) {
    const ok = await AdminShell.confirmAction({
        title: 'Reject Deletion Request',
        message: `Reject deletion request for "${orgName}" and maintain account in suspended state?`,
        confirmText: 'Reject Request',
    });
    if (!ok) {
        return;
    }

    try {
        const res = await fetch('/api/admin/tenants/deletion-queue.php', {
            method: 'POST',
            headers: AdminShell.getCsrfHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify({
                action: 'reject_deletion',
                organization_id: orgId,
                reason: 'Rejected by Super Admin from deletion queue'
            })
        });

        const data = await res.json();
        if (data.success) {
            AdminShell.showToast(data.message || 'Deletion rejected', 'success');
            loadDeletionQueue();
        } else {
            AdminShell.showToast(data.error || 'Failed to reject deletion', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error rejecting deletion', 'error');
    }
}

function openReviewCustomerDeletionModal(requestId, action, summaryText) {
    const modal = document.getElementById('reviewCustomerDeletionModal');
    if (!modal) return;
    const isApprove = action === 'approve_customer_request';
    document.getElementById('reviewCustomerDelReqId').value = requestId;
    document.getElementById('reviewCustomerDelAction').value = action;
    document.getElementById('reviewCustomerDeletionTitle').textContent = isApprove
        ? 'Approve Customer Deletion Request'
        : 'Reject Customer Deletion Request';
    document.getElementById('reviewCustomerDeletionDesc').textContent = isApprove
        ? `Approve deletion request for ${summaryText}? The customer will receive a real-time notification.`
        : `Reject deletion request for ${summaryText}? Please provide a reason for the customer.`;
    document.getElementById('reviewCustomerDeletionNotesLabel').textContent = isApprove
        ? 'Review Notes (optional)'
        : 'Rejection Reason *';
    const notesEl = document.getElementById('reviewCustomerDeletionNotes');
    notesEl.value = '';
    notesEl.placeholder = isApprove
        ? 'Optional administrative notes...'
        : 'Specify why this deletion request is being rejected...';
    const btn = document.getElementById('btnSubmitCustomerDeletionReview');
    btn.textContent = isApprove ? 'Approve Request' : 'Reject Request';
    btn.style.background = isApprove ? '#059669' : '#ef4444';
    btn.style.color = '#fff';
    modal.style.display = 'flex';
}

function closeReviewCustomerDeletionModal() {
    const modal = document.getElementById('reviewCustomerDeletionModal');
    if (modal) modal.style.display = 'none';
}

async function submitCustomerDeletionReview() {
    const requestId = Number(document.getElementById('reviewCustomerDelReqId').value);
    const action = document.getElementById('reviewCustomerDelAction').value;
    const reason = (document.getElementById('reviewCustomerDeletionNotes').value || '').trim();
    const btn = document.getElementById('btnSubmitCustomerDeletionReview');

    if (action === 'reject_customer_request' && !reason) {
        AdminShell.showToast('Please enter a rejection reason.', 'error');
        return;
    }

    const origText = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Processing...';

    try {
        const res = await fetch('/api/admin/tenants/deletion-queue.php', {
            method: 'POST',
            headers: AdminShell.getCsrfHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify({
                action,
                request_id: requestId,
                reason
            })
        });
        const data = await res.json();
        if (data.success) {
            AdminShell.showToast(data.message || 'Customer deletion request updated.', 'success');
            closeReviewCustomerDeletionModal();
            loadDeletionQueue();
        } else {
            AdminShell.showToast(data.error || 'Failed to update deletion request.', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error updating deletion request.', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = origText;
    }
}

async function purgeScheduledDeletionNow(queueId, entityName) {
    const ok = await AdminShell.confirmAction({
        title: 'Execute Permanent Purge Now',
        message: `Permanently purge '${entityName}' from the database and storage immediately? This bypasses the remaining 48–72h retention window and cannot be undone.`,
        confirmText: 'Purge Permanently',
        danger: true,
    });
    if (!ok) return;

    try {
        const res = await fetch('/api/admin/tenants/deletion-queue.php', {
            method: 'POST',
            headers: AdminShell.getCsrfHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify({ action: 'purge_scheduled_now', queue_id: queueId }),
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Permanently purged');
            loadDeletionQueue();
            loadTenants(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to purge item', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error purging item', 'error');
    }
}

async function cancelScheduledDeletion(queueId, entityName) {
    const ok = await AdminShell.confirmAction({
        title: 'Restore From Deletion Queue',
        message: `Restore '${entityName}' and cancel its scheduled permanent deletion?`,
        confirmText: 'Restore Entity',
        danger: false,
    });
    if (!ok) return;

    try {
        const res = await fetch('/api/admin/tenants/deletion-queue.php', {
            method: 'POST',
            headers: AdminShell.getCsrfHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify({ action: 'cancel_scheduled_deletion', queue_id: queueId }),
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Entity restored');
            loadDeletionQueue();
            loadTenants(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to restore item', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error restoring item', 'error');
    }
}
