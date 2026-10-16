let currentPage = 1;
let totalPages = 1;

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('audit');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Platform Audit Logs';

    loadAuditLogs();

    document.getElementById('auditSearch')?.addEventListener('input', debounce(() => { currentPage = 1; loadAuditLogs(); }, 300));
    document.getElementById('auditTenantFilter')?.addEventListener('change', () => { currentPage = 1; loadAuditLogs(); });
    document.getElementById('auditActionFilter')?.addEventListener('change', () => { currentPage = 1; loadAuditLogs(); });

    document.getElementById('btnAuditPrev')?.addEventListener('click', () => {
        if (currentPage > 1) {
            currentPage--;
            loadAuditLogs();
        }
    });

    document.getElementById('btnAuditNext')?.addEventListener('click', () => {
        if (currentPage < totalPages) {
            currentPage++;
            loadAuditLogs();
        }
    });
});

function debounce(fn, delay) {
    let timer;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), delay);
    };
}

async function loadAuditLogs() {
    const search = document.getElementById('auditSearch')?.value.trim() || '';
    const orgId = document.getElementById('auditTenantFilter')?.value || '';
    const action = document.getElementById('auditActionFilter')?.value || '';
    const tbody = document.getElementById('auditTableBody');

    try {
        const url = `/api/admin/audit/index.php?page=${currentPage}&limit=25&search=${encodeURIComponent(search)}&organization_id=${encodeURIComponent(orgId)}&action=${encodeURIComponent(action)}`;
        const res = await fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load audit logs', 'error');
            return;
        }

        // Populate dropdowns once
        const orgSelect = document.getElementById('auditTenantFilter');
        if (orgSelect && orgSelect.children.length <= 1 && data.organizations) {
            data.organizations.forEach(o => {
                const opt = document.createElement('option');
                opt.value = o.id;
                opt.textContent = o.name;
                orgSelect.appendChild(opt);
            });
        }

        const actionSelect = document.getElementById('auditActionFilter');
        if (actionSelect && actionSelect.children.length <= 1 && data.distinct_actions) {
            data.distinct_actions.forEach(a => {
                const opt = document.createElement('option');
                opt.value = a;
                opt.textContent = a;
                actionSelect.appendChild(opt);
            });
        }

        const p = data.pagination;
        currentPage = p.page;
        totalPages = p.total_pages || 1;
        document.getElementById('auditPaginationInfo').textContent = 
            `Showing page ${p.page} of ${totalPages} (${p.total} total recorded events)`;

        document.getElementById('btnAuditPrev').disabled = (currentPage <= 1);
        document.getElementById('btnAuditNext').disabled = (currentPage >= totalPages);

        const logs = data.logs || [];
        if (logs.length === 0) {
            tbody.innerHTML = '<tr><td colspan="8" style="text-align:center; color:var(--admin-text-muted);">No audit events matching criteria.</td></tr>';
            return;
        }

        let html = '';
        logs.forEach(l => {
            let metaPreview = '-';
            if (l.metadata) {
                try {
                    const parsed = typeof l.metadata === 'string' ? JSON.parse(l.metadata) : l.metadata;
                    metaPreview = JSON.stringify(parsed);
                    if (metaPreview.length > 40) metaPreview = metaPreview.substring(0, 40) + '...';
                } catch (_) {
                    metaPreview = String(l.metadata);
                }
            }

            html += `
                <tr>
                    <td style="font-family:monospace; font-size:0.8rem;">#${l.id}</td>
                    <td><span class="badge badge-info">${l.action}</span></td>
                    <td><strong>${l.organization_name || 'System Platform'}</strong></td>
                    <td>${l.user_email || 'System'}</td>
                    <td><span class="badge badge-neutral">${l.resource_type || '-'}${l.resource_id ? ' #' + l.resource_id : ''}</span></td>
                    <td><code style="font-size:0.75rem; color:#475569;">${escapeHtml(metaPreview)}</code></td>
                    <td style="font-family:monospace; font-size:0.8rem; color:var(--admin-text-muted);">${l.ip_address || '-'}</td>
                    <td style="font-size:0.8rem; color:var(--admin-text-muted);">${l.created_at}</td>
                </tr>
            `;
        });
        tbody.innerHTML = html;

    } catch (err) {
        AdminShell.showToast('Network error loading audit logs', 'error');
    }
}

function escapeHtml(str) {
    if (!str) return '';
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

