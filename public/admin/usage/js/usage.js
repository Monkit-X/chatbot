document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('usage');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Usage & Cost Controls';

    loadUsageData();
});

async function loadUsageData() {
    try {
        const res = await fetch('/api/admin/usage/index.php', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load usage telemetry', 'error');
            return;
        }

        const g = data.global_stats || {};
        document.getElementById('usageTotalRequests').textContent = parseInt(g.total_requests || 0, 10).toLocaleString();
        document.getElementById('usagePromptTokens').textContent = parseInt(g.total_prompt_tokens || 0, 10).toLocaleString();
        document.getElementById('usageCompletionTokens').textContent = parseInt(g.total_completion_tokens || 0, 10).toLocaleString();
        document.getElementById('usageAvgLatency').textContent = Math.round(parseFloat(g.avg_latency_ms || 0)) + ' ms';

        // Models breakdown
        const mBody = document.getElementById('modelsTableBody');
        if (mBody && data.models) {
            if (data.models.length === 0) {
                mBody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--admin-text-muted);">No model invocations logged yet.</td></tr>';
            } else {
                let html = '';
                data.models.forEach(m => {
                    const prompt = parseInt(m.prompt_tokens || 0, 10);
                    const completion = parseInt(m.completion_tokens || 0, 10);
                    html += `
                        <tr>
                            <td><strong style="font-family:monospace;">${m.model_name}</strong></td>
                            <td><strong>${parseInt(m.request_count || 0, 10).toLocaleString()}</strong></td>
                            <td>${prompt.toLocaleString()}</td>
                            <td>${completion.toLocaleString()}</td>
                            <td><span class="badge badge-info">${(prompt + completion).toLocaleString()}</span></td>
                        </tr>
                    `;
                });
                mBody.innerHTML = html;
            }
        }

        // Tenant quota table
        const tBody = document.getElementById('tenantsQuotaTableBody');
        if (tBody && data.tenants_usage) {
            if (data.tenants_usage.length === 0) {
                tBody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted);">No tenant usage logged.</td></tr>';
            } else {
                let html = '';
                data.tenants_usage.forEach(tu => {
                    const used = parseInt(tu.messages_last_30d || 0, 10);
                    const quota = parseInt(tu.monthly_messages_quota || 500, 10);
                    const pct = Math.min(100, tu.quota_pct || 0);

                    let barColor = '#10b981';
                    let statusBadge = '<span class="badge badge-success">Normal</span>';

                    if (tu.quota_status === 'exceeded') {
                        barColor = '#ef4444';
                        statusBadge = '<span class="badge badge-danger">Quota Exceeded</span>';
                    } else if (tu.quota_status === 'warning') {
                        barColor = '#f59e0b';
                        statusBadge = '<span class="badge badge-warning">Near Limit (80%+)</span>';
                    }

                    html += `
                        <tr>
                            <td>
                                <strong>${tu.organization_name}</strong>
                                <div style="font-size:0.75rem; color:var(--admin-text-muted); font-family:monospace;">${tu.organization_slug}</div>
                            </td>
                            <td><span class="badge badge-neutral">${tu.plan_name || 'Free'}</span></td>
                            <td><strong>${used.toLocaleString()}</strong></td>
                            <td>${quota > 0 ? quota.toLocaleString() : 'Unlimited'}</td>
                            <td>
                                <div style="display:flex; align-items:center; gap:8px;">
                                    <div style="flex:1; background:#e2e8f0; height:8px; border-radius:999px; overflow:hidden;">
                                        <div style="width:${pct}%; background:${barColor}; height:100%; border-radius:999px;"></div>
                                    </div>
                                    <span style="font-size:0.8rem; font-weight:600; width:45px; text-align:right;">${tu.quota_pct}%</span>
                                </div>
                            </td>
                            <td>${tu.documents_count || 0}</td>
                            <td>${statusBadge}</td>
                        </tr>
                    `;
                });
                tBody.innerHTML = html;
            }
        }

    } catch (err) {
        AdminShell.showToast('Network error loading usage', 'error');
    }
}

