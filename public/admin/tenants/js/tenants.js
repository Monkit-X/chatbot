let availablePlans = [];

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('tenants');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Tenant Management';

    loadTenants();

    document.getElementById('tenantSearch')?.addEventListener('input', debounce(loadTenants, 300));
    document.getElementById('tenantStatusFilter')?.addEventListener('change', loadTenants);
    document.getElementById('btnSavePlanChange')?.addEventListener('click', savePlanChange);
});

function debounce(fn, delay) {
    let timer;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), delay);
    };
}

async function loadTenants() {
    const search = document.getElementById('tenantSearch')?.value.trim() || '';
    const status = document.getElementById('tenantStatusFilter')?.value || '';
    const tbody = document.getElementById('tenantsTableBody');

    try {
        const url = `/api/admin/tenants/index.php?search=${encodeURIComponent(search)}&status=${encodeURIComponent(status)}`;
        const res = await fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load tenants', 'error');
            return;
        }

        availablePlans = data.plans || [];
        const tenants = data.tenants || [];

        if (tenants.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; color:var(--admin-text-muted);">No matching tenants found.</td></tr>';
            return;
        }

        let html = '';
        tenants.forEach(t => {
            const isSuspended = t.status === 'suspended';
            const statusBadge = isSuspended 
                ? '<span class="badge badge-danger">Suspended</span>' 
                : '<span class="badge badge-success">Active</span>';

            const planBadge = t.plan_name 
                ? `<span class="badge badge-info">${t.plan_name}</span>` 
                : '<span class="badge badge-neutral">No Plan</span>';

            const toggleActionText = isSuspended ? 'Activate' : 'Suspend';
            const toggleNewStatus = isSuspended ? 'active' : 'suspended';

            html += `
                <tr class="tenant-row" data-href="/admin/tenants/detail.html?id=${t.id}" style="cursor: pointer;">
                    <td>
                        <a href="/admin/tenants/detail.html?id=${t.id}" class="tenant-title-link" style="font-weight:700; color:var(--admin-text-main, #0f172a); text-decoration:none;">${t.name}</a>
                        <div style="font-size:0.75rem; color:var(--admin-text-muted); font-family:monospace; margin-top:2px;">${t.slug} (ID: ${t.id})</div>
                    </td>
                    <td>${statusBadge}</td>
                    <td>${planBadge}</td>
                    <td><strong>${t.users_count}</strong></td>
                    <td><strong>${t.bots_count}</strong></td>
                    <td><strong>${t.conversations_count}</strong></td>
                    <td><strong>${t.usage_count}</strong></td>
                    <td style="font-size:0.8rem; color:var(--admin-text-muted);">${t.created_at ? t.created_at.substring(0, 10) : '-'}</td>
                    <td style="text-align:right;">
                        <div style="display:inline-flex; gap:6px;">
                            <a href="/admin/tenants/detail.html?id=${t.id}" class="btn-admin btn-admin-secondary btn-admin-sm">Details</a>
                            <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="event.stopPropagation(); openPlanModal(${t.id}, '${escapeHtml(t.name)}')">Plan</button>
                            <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="event.stopPropagation(); toggleTenantStatus(${t.id}, '${toggleNewStatus}')">
                                ${toggleActionText}
                            </button>
                        </div>
                    </td>
                </tr>
            `;
        });
        tbody.innerHTML = html;

        // Row-click navigation without conflicting with action buttons
        tbody.querySelectorAll('tr.tenant-row').forEach(row => {
            row.addEventListener('click', (e) => {
                if (e.target.closest('button, a, input, select')) {
                    return;
                }
                const href = row.dataset.href;
                if (href) {
                    window.location.href = href;
                }
            });
        });

    } catch (err) {
        AdminShell.showToast('Failed to communicate with tenant API', 'error');
    }
}

async function toggleTenantStatus(orgId, newStatus) {
    if (!confirm(`Are you sure you want to set this tenant to ${newStatus}?`)) return;

    try {
        const res = await fetch('/api/admin/tenants/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                action: 'update_status',
                organization_id: orgId,
                status: newStatus
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Tenant status updated');
            loadTenants();
        } else {
            AdminShell.showToast(data.error || 'Failed to update tenant status', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error updating tenant', 'error');
    }
}

function openPlanModal(orgId, orgName) {
    document.getElementById('modalOrgId').value = orgId;
    document.getElementById('modalOrgName').value = orgName;

    const select = document.getElementById('modalPlanSelect');
    select.innerHTML = '';
    availablePlans.forEach(p => {
        const opt = document.createElement('option');
        opt.value = p.id;
        opt.textContent = `${p.name} — ₹${Math.round(p.price_inr).toLocaleString('en-IN')}/mo`;
        select.appendChild(opt);
    });

    document.getElementById('planModal').style.display = 'flex';
}

function closePlanModal() {
    document.getElementById('planModal').style.display = 'none';
}

async function savePlanChange() {
    const orgId = parseInt(document.getElementById('modalOrgId').value, 10);
    const planId = parseInt(document.getElementById('modalPlanSelect').value, 10);
    const btn = document.getElementById('btnSavePlanChange');

    btn.disabled = true;
    btn.textContent = 'Saving...';

    try {
        const res = await fetch('/api/admin/tenants/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                action: 'change_plan',
                organization_id: orgId,
                plan_id: planId
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Plan updated');
            closePlanModal();
            loadTenants();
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

function escapeHtml(str) {
    if (!str) return '';
    return str.replace(/'/g, "\\'").replace(/"/g, '&quot;');
}

