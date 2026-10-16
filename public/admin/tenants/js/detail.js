let currentOrgId = 0;
let currentTenant = null;

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('tenants');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Tenant 360° Inspection';

    const urlParams = new URLSearchParams(window.location.search);
    currentOrgId = parseInt(urlParams.get('id') || '0', 10);

    if (currentOrgId <= 0) {
        AdminShell.showToast('Invalid Tenant ID', 'error');
        window.location.href = '/admin/tenants/';
        return;
    }

    loadTenantDetail();

    document.getElementById('btnToggleStatus')?.addEventListener('click', () => {
        if (!currentTenant) return;
        const newStatus = currentTenant.status === 'active' ? 'suspended' : 'active';
        if (confirm(`Change tenant status to ${newStatus}?`)) {
            toggleStatus(newStatus);
        }
    });
});

function switchDetailTab(tabId) {
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.tab-pane').forEach(p => p.classList.remove('active'));

    const btn = Array.from(document.querySelectorAll('.tab-btn')).find(b => b.getAttribute('onclick')?.includes(tabId));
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
            AdminShell.showToast(data.error || 'Failed to load tenant detail', 'error');
            return;
        }

        currentTenant = data.tenant;
        renderHeader(data.tenant);
        renderUsers(data.users);
        renderAgents(data.bots);
        renderDocs(data.documents);
        renderConvs(data.conversations);
        renderLeads(data.leads);
        renderInvoices(data.invoices);
        renderWebhooks(data.webhooks);
        renderAudit(data.audit_logs);

    } catch (err) {
        AdminShell.showToast('Network error loading tenant details', 'error');
    }
}

function renderHeader(t) {
    document.getElementById('tenantName').textContent = t.name;
    const isSuspended = t.status === 'suspended';
    const sBadge = document.getElementById('tenantStatusBadge');
    sBadge.className = isSuspended ? 'badge badge-danger' : 'badge badge-success';
    sBadge.textContent = isSuspended ? 'Suspended' : 'Active';

    const pBadge = document.getElementById('tenantPlanBadge');
    pBadge.textContent = t.plan_name ? `${t.plan_name} Plan` : 'No Plan';

    document.getElementById('tenantMetaInfo').textContent = 
        `Org ID: ${t.id} | Slug: ${t.slug} | Support Email: ${t.support_email || 'Not configured'} | Registered: ${t.created_at ? t.created_at.substring(0, 10) : '-'}`;

    const toggleBtn = document.getElementById('btnToggleStatus');
    toggleBtn.textContent = isSuspended ? 'Activate Workspace' : 'Suspend Workspace';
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
                <td><strong>${u.name}</strong></td>
                <td>${u.email}</td>
                <td><span class="badge badge-info">${u.role_name}</span></td>
                <td><span class="badge badge-${u.status === 'active' ? 'success' : 'neutral'}">${u.status}</span></td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${u.last_login_at || 'Never'}</td>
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
                <td><strong>${b.name}</strong></td>
                <td><span class="badge badge-${b.status === 'active' ? 'success' : 'neutral'}">${b.status}</span></td>
                <td><code style="font-size:0.75rem; background:#f1f5f9; padding:2px 6px; border-radius:4px;">${b.public_key || 'No key'}</code></td>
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
        tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; color:var(--admin-text-muted);">No documents uploaded yet.</td></tr>';
        return;
    }
    let html = '';
    docs.forEach(d => {
        html += `
            <tr>
                <td><strong>${d.filename}</strong></td>
                <td><span class="badge badge-neutral">${d.file_type || 'file'}</span></td>
                <td><span class="badge badge-success">${d.status}</span></td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${d.created_at ? d.created_at.substring(0, 10) : '-'}</td>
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
                <td>#${c.id}</td>
                <td>${c.bot_name}</td>
                <td><span class="badge badge-neutral">${c.status}</span></td>
                <td>${c.message_count} messages</td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${c.updated_at || c.created_at}</td>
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
                <td><strong>${l.name || 'Anonymous'}</strong></td>
                <td>${l.email || '-'}</td>
                <td>${l.phone || '-'}</td>
                <td><span class="badge badge-${(l.score || 0) >= 70 ? 'success' : 'neutral'}">${l.score || 0}</span></td>
                <td><span class="badge badge-info">${l.status}</span></td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${l.created_at ? l.created_at.substring(0, 10) : '-'}</td>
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
                <td><strong>${i.invoice_number}</strong></td>
                <td>₹${Math.round(parseFloat(i.amount || 0)).toLocaleString('en-IN')}</td>
                <td><span class="badge badge-success">${i.status}</span></td>
                <td>${i.billing_reason || 'Subscription'}</td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${i.invoice_date || '-'}</td>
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
                <td><strong>${w.name}</strong></td>
                <td><code style="font-size:0.8rem;">${w.target_url}</code></td>
                <td>${w.events}</td>
                <td><span class="badge badge-${w.status === 'active' ? 'success' : 'neutral'}">${w.status}</span></td>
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
                <td><span class="badge badge-info">${a.action}</span></td>
                <td>${a.resource_type || '-'}</td>
                <td style="font-family:monospace; font-size:0.8rem;">${a.ip_address || '-'}</td>
                <td style="font-size:0.8rem; color:var(--admin-text-muted);">${a.created_at}</td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

async function toggleStatus(newStatus) {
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
                organization_id: currentOrgId,
                status: newStatus
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Tenant updated');
            loadTenantDetail();
        } else {
            AdminShell.showToast(data.error || 'Failed to update tenant', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error updating tenant', 'error');
    }
}

