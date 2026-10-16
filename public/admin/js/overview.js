document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('overview');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Platform Overview & MRR';

    loadOverviewData();
});

async function loadOverviewData() {
    try {
        const res = await fetch('/api/admin/overview.php', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load metrics', 'error');
            return;
        }

        const m = data.metrics;

        // Populate KPIs
        document.getElementById('statTenants').textContent = m.total_tenants;
        document.getElementById('statTenantsDesc').textContent = `${m.active_tenants} active, ${m.suspended_tenants} suspended`;

        document.getElementById('statMrr').textContent = '₹' + Math.round(m.mrr).toLocaleString('en-IN');
        document.getElementById('statMrrDesc').textContent = `${m.active_subscriptions} active subscriptions`;

        document.getElementById('statAgents').textContent = m.active_agents;
        document.getElementById('statAgentsDesc').textContent = `${m.total_agents} total configured`;

        document.getElementById('statConversations').textContent = m.total_conversations.toLocaleString();
        document.getElementById('statMessagesDesc').textContent = `${m.total_ai_messages.toLocaleString()} AI messages`;

        document.getElementById('statLeads').textContent = m.total_leads;
        document.getElementById('statLeadsDesc').textContent = `${m.hot_leads} high-scoring leads`;

        document.getElementById('statUsers').textContent = m.total_users;
        document.getElementById('statUsersDesc').textContent = `${m.active_users} active accounts`;

        document.getElementById('statUsage').textContent = m.total_usage_requests.toLocaleString();
        document.getElementById('statTickets').textContent = m.open_tickets;

        // Health badges
        const qBadge = document.getElementById('qdrantHealthBadge');
        if (qBadge) {
            const isQOk = data.system_health.qdrant === 'operational';
            qBadge.className = isQOk ? 'badge badge-success' : 'badge badge-warning';
            qBadge.textContent = isQOk ? 'Operational' : 'Unavailable';
        }

        const oBadge = document.getElementById('ollamaHealthBadge');
        if (oBadge) {
            const isOOk = data.system_health.ollama === 'operational';
            oBadge.className = isOOk ? 'badge badge-success' : 'badge badge-warning';
            oBadge.textContent = isOOk ? 'Operational' : 'Unavailable';
        }

        const overallBadge = document.getElementById('overallHealthBadge');
        if (overallBadge) {
            const isAllOk = data.system_health.overall === 'healthy';
            overallBadge.className = isAllOk ? 'badge badge-success' : 'badge badge-warning';
            overallBadge.textContent = isAllOk ? 'Healthy' : 'Partial Outage';
        }

        // Plans breakdown
        const plansContainer = document.getElementById('plansListContainer');
        if (plansContainer && data.plans_breakdown) {
            if (data.plans_breakdown.length === 0) {
                plansContainer.innerHTML = '<div style="color:var(--admin-text-muted);">No subscription tiers active.</div>';
            } else {
                let html = '';
                data.plans_breakdown.forEach(p => {
                    const price = Math.round(parseFloat(p.price_inr || 0)).toLocaleString('en-IN');
                    const revenue = Math.round(parseFloat(p.plan_revenue || 0)).toLocaleString('en-IN');
                    html += `
                        <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom:10px; border-bottom:1px solid #f1f5f9;">
                            <div>
                                <div style="font-weight:600; font-size:0.95rem;">${p.name} (₹${price}/mo)</div>
                                <div style="font-size:0.8rem; color:var(--admin-text-muted);">${p.subscriber_count} active tenants</div>
                            </div>
                            <div style="text-align:right;">
                                <div style="font-weight:700; color:var(--admin-primary);">₹${revenue}</div>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted);">monthly revenue</div>
                            </div>
                        </div>
                    `;
                });
                plansContainer.innerHTML = html;
            }
        }

        // Recent Audit Log
        const auditBody = document.getElementById('recentAuditTableBody');
        if (auditBody && data.recent_activity) {
            if (data.recent_activity.length === 0) {
                auditBody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:var(--admin-text-muted);">No recent events recorded.</td></tr>';
            } else {
                let rowsHtml = '';
                data.recent_activity.forEach(a => {
                    rowsHtml += `
                        <tr>
                            <td style="font-family:monospace; font-size:0.8rem;">#${a.id}</td>
                            <td><span class="badge badge-info">${a.action}</span></td>
                            <td><strong>${a.org_name || 'System / Platform'}</strong></td>
                            <td style="color:var(--admin-text-muted);">${a.user_email || 'System'}</td>
                            <td><span class="badge badge-neutral">${a.resource_type || '-'}</span></td>
                            <td style="font-size:0.8rem; color:var(--admin-text-muted);">${a.created_at}</td>
                        </tr>
                    `;
                });
                auditBody.innerHTML = rowsHtml;
            }
        }

    } catch (err) {
        AdminShell.showToast('Failed to fetch platform metrics', 'error');
    }
}

