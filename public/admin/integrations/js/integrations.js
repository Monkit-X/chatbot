document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('integrations');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Integrations Infrastructure';

    loadIntegrations();
});

async function loadIntegrations() {
    try {
        const res = await fetch('/api/admin/integrations/index.php', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load integrations', 'error');
            return;
        }

        // Render channels cards
        const grid = document.getElementById('channelsGrid');
        if (grid && data.channels) {
            let html = '';
            data.channels.forEach(ch => {
                const statusBadge = ch.status === 'operational' 
                    ? '<span class="badge badge-success">Operational</span>' 
                    : (ch.status === 'ready' ? '<span class="badge badge-info">Available</span>' : '<span class="badge badge-neutral">Beta</span>');

                html += `
                    <div class="admin-stat-card">
                        <div class="admin-stat-header">
                            <span class="admin-stat-title">${ch.type}</span>
                            <div class="admin-stat-icon">${ch.icon}</div>
                        </div>
                        <div style="font-size:1.15rem; font-weight:700; margin-bottom:6px;">${ch.name}</div>
                        <div style="font-size:0.8rem; color:var(--admin-text-muted); line-height:1.5; margin-bottom:12px;">${ch.description}</div>
                        <div style="display:flex; justify-content:space-between; align-items:center; border-top:1px solid #f1f5f9; padding-top:12px; margin-top:auto;">
                            <span style="font-size:0.75rem; color:var(--admin-text-muted);">${ch.details}</span>
                            ${statusBadge}
                        </div>
                    </div>
                `;
            });
            grid.innerHTML = html;
        }

        // Render webhook deliveries
        const ws = data.webhook_stats || {};
        document.getElementById('webhookStatsDesc').textContent = 
            `${ws.active_webhooks} active webhooks | ${ws.total_deliveries} lifetime deliveries | ${ws.delivery_rate}% delivery success rate`;

        const tbody = document.getElementById('webhookDeliveriesTableBody');
        if (tbody && ws.recent_deliveries) {
            if (ws.recent_deliveries.length === 0) {
                tbody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted);">No outbound webhook deliveries triggered yet.</td></tr>';
            } else {
                let html = '';
                ws.recent_deliveries.forEach(d => {
                    const statusClass = (d.status_code >= 200 && d.status_code < 300) ? 'success' : 'danger';
                    html += `
                        <tr>
                            <td>#${d.id}</td>
                            <td>
                                <strong>${d.webhook_name}</strong>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted);">${d.target_url}</div>
                            </td>
                            <td>${d.organization_name}</td>
                            <td><span class="badge badge-neutral">${d.event}</span></td>
                            <td><span class="badge badge-${statusClass}">HTTP ${d.status_code || 0}</span></td>
                            <td>${d.response_time_ms || 0} ms</td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${d.created_at}</td>
                        </tr>
                    `;
                });
                tbody.innerHTML = html;
            }
        }

    } catch (err) {
        AdminShell.showToast('Network error loading integrations', 'error');
    }
}

