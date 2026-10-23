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
        const channelIcons = {
            widget: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 9a2 2 0 0 1-2 2H6l-4 4V4c0-1.1.9-2 2-2h8a2 2 0 0 1 2 2z"/><path d="M18 9h2a2 2 0 0 1 2 2v11l-4-4h-6a2 2 0 0 1-2-2v-1"/></svg>',
            webhooks: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>',
            whatsapp: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>',
            telegram: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>',
            messenger: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="20" x="2" y="2" rx="5" ry="5"/><path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"/><line x1="17.5" x2="17.51" y1="6.5" y2="6.5"/></svg>',
            email: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>'
        };
        if (grid && data.channels) {
            let html = '';
            data.channels.forEach(ch => {
                const statusBadge = ch.status === 'operational' 
                    ? '<span class="badge badge-success">Operational</span>' 
                    : (ch.status === 'ready' ? '<span class="badge badge-info">Available</span>' : '<span class="badge badge-neutral">Beta</span>');

                const renderedIcon = channelIcons[ch.id] || ch.icon;

                html += `
                    <div class="admin-stat-card">
                        <div class="admin-stat-header">
                            <span class="admin-stat-title">${ch.type}</span>
                            <div class="admin-stat-icon">${renderedIcon}</div>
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

