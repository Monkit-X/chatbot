document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('usage');
    if (!AdminShell.adminUser) return;
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Usage & Cost Controls';

    const state = { page: 1, perPage: 20 };

    function escapeHtml(val) {
        return String(val ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function setLoadingState() {
        const banner = document.getElementById('usageErrorBanner');
        if (banner) banner.hidden = true;
        ['usageTotalRequests', 'usageTotalTokens', 'usageAvgLatency', 'usageCostDisplay'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) el.textContent = '...';
        });
    }

    function showApiErrorState(msg) {
        const banner = document.getElementById('usageErrorBanner');
        const text = document.getElementById('usageErrorText');
        if (banner) banner.hidden = false;
        if (text) text.textContent = msg || 'Failed to load usage telemetry.';

        ['usageTotalRequests', 'usageTotalTokens', 'usageAvgLatency', 'usageCostDisplay'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) el.textContent = 'Unavailable';
        });
        const errRow = (cols) => `<tr><td colspan="${cols}" style="text-align:center;color:#991b1b;">Unable to load telemetry data. Click Retry above.</td></tr>`;
        const m = document.getElementById('modelsTableBody'); if (m) m.innerHTML = errRow(9);
        const t = document.getElementById('dailyTrendsTableBody'); if (t) t.innerHTML = errRow(8);
        const q = document.getElementById('tenantsQuotaTableBody'); if (q) q.innerHTML = errRow(9);
        const h = document.getElementById('requestHistoryTableBody'); if (h) h.innerHTML = errRow(8);
    }

    function buildQueryParams() {
        const params = new URLSearchParams();
        params.set('days', document.getElementById('filterDays')?.value || '30');
        const tenant = document.getElementById('filterTenant')?.value || '';
        const model = document.getElementById('filterModel')?.value || '';
        const modelType = document.getElementById('filterModelType')?.value || '';
        const status = document.getElementById('filterStatus')?.value || '';
        const search = (document.getElementById('filterSearch')?.value || '').trim();
        if (tenant) params.set('organization_id', tenant);
        if (model) params.set('model', model);
        if (modelType) params.set('model_type', modelType);
        if (status) params.set('status', status);
        if (search) params.set('search', search);
        params.set('page', String(state.page));
        params.set('per_page', String(state.perPage));
        return params.toString();
    }

    function populateFilterOptions(opts) {
        const tSel = document.getElementById('filterTenant');
        if (tSel && Array.isArray(opts?.tenants)) {
            const cur = tSel.value;
            tSel.innerHTML = '<option value="">All Tenants</option>' + opts.tenants.map(
                (t) => `<option value="${Number(t.id)}">${escapeHtml(t.name)}</option>`
            ).join('');
            if (cur) tSel.value = cur;
        }
        const mSel = document.getElementById('filterModel');
        if (mSel && Array.isArray(opts?.models)) {
            const cur = mSel.value;
            mSel.innerHTML = '<option value="">All Models</option>' + opts.models.map(
                (m) => `<option value="${escapeHtml(m)}">${escapeHtml(m)}</option>`
            ).join('');
            if (cur) mSel.value = cur;
        }
    }

    function renderInfrastructure(infra) {
        const grid = document.getElementById('infraHealthGrid');
        if (!grid || !infra) return;
        const nodes = [
            { key: 'mysql', label: 'MySQL 8.0' },
            { key: 'ollama', label: 'Ollama Engine' },
            { key: 'qdrant', label: 'Qdrant Vector DB' },
            { key: 'redis', label: 'Redis Cache' },
        ];
        grid.innerHTML = nodes.map((n) => {
            const info = infra[n.key] || { status: 'unavailable', detail: 'Unknown', latency_ms: null };
            const st = String(info.status || 'unavailable').toLowerCase();
            let badge = '<span class="badge badge-danger">Unavailable</span>';
            if (st === 'healthy') badge = '<span class="badge badge-success">Healthy</span>';
            else if (st === 'degraded') badge = '<span class="badge badge-warning">Degraded</span>';
            else if (st === 'not_configured') badge = '<span class="badge badge-neutral">Not Configured</span>';
            const lat = info.latency_ms !== null && info.latency_ms !== undefined ? ` • ${Number(info.latency_ms)} ms` : '';
            return `
                <div class="infra-node">
                    <div>
                        <strong style="display:block;font-size:0.9rem;">${escapeHtml(n.label)}</strong>
                        <span style="font-size:0.78rem;color:var(--admin-text-muted,#64748b);">${escapeHtml(info.detail || '')}${escapeHtml(lat)}</span>
                    </div>
                    ${badge}
                </div>
            `;
        }).join('');
    }

    async function loadUsageData() {
        setLoadingState();
        try {
            const res = await fetch('/api/admin/usage/index.php?' + buildQueryParams(), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                const msg = data.error || `API returned HTTP ${res.status}`;
                showApiErrorState(msg);
                AdminShell.showToast(msg, 'error');
                return;
            }

            populateFilterOptions(data.filter_options);
            renderInfrastructure(data.infrastructure);

            const g = data.global_stats || {};
            const totalReq = parseInt(g.total_requests || 0, 10);
            const chatReq = parseInt(g.chat_requests || 0, 10);
            const embedReq = parseInt(g.embedding_requests || 0, 10);
            const failedReq = parseInt(g.failed_requests || 0, 10);
            const promptTok = parseInt(g.total_prompt_tokens || 0, 10);
            const compTok = parseInt(g.total_completion_tokens || 0, 10);
            const totalTok = parseInt(g.total_tokens || (promptTok + compTok), 10);
            const estRows = parseInt(g.estimated_rows || 0, 10);

            document.getElementById('usageTotalRequests').textContent = totalReq.toLocaleString();
            document.getElementById('usageRequestsBreakdown').textContent = `${chatReq.toLocaleString()} chat • ${embedReq.toLocaleString()} embedding`;
            document.getElementById('usageTotalTokens').textContent = totalTok.toLocaleString();
            document.getElementById('usageTokensBreakdown').textContent = `${promptTok.toLocaleString()} prompt + ${compTok.toLocaleString()} completion` + (estRows > 0 ? ` (${estRows} est.)` : '');
            document.getElementById('usageAvgLatency').textContent = Math.round(parseFloat(g.avg_latency_ms || 0)).toLocaleString() + ' ms';
            document.getElementById('usageSuccessRateDesc').textContent = g.success_rate !== null && g.success_rate !== undefined
                ? `${g.success_rate}% success • ${failedReq.toLocaleString()} failed`
                : 'No requests recorded yet';
            document.getElementById('usageCostDisplay').textContent = g.cost_display || 'Not Configured';
            document.getElementById('usageCostSub').textContent = g.cost_configured
                ? 'Estimated infrastructure rate'
                : 'Local Ollama pricing not configured';

            // Component Token Attribution & Cache Telemetry
            const compGrid = document.getElementById('componentAnalyticsGrid');
            if (compGrid) {
                const ca = data.component_analytics || {};
                const tracked = parseInt(ca.tracked_requests || 0, 10);
                if (tracked === 0) {
                    compGrid.innerHTML = '<div class="infra-node"><div><strong style="font-size:0.9rem;">No component-attributed requests in current filter</strong><span style="display:block;font-size:0.78rem;color:var(--admin-text-muted,#64748b);">Legacy records remain unmodified; new optimized requests populate exact &amp; component counts.</span></div><span class="badge badge-neutral">0 Tracked</span></div>';
                } else {
                    const hitRate = ca.cache_hit_rate_pct !== null && ca.cache_hit_rate_pct !== undefined ? `${ca.cache_hit_rate_pct}%` : '—';
                    compGrid.innerHTML = `
                        <div class="infra-node"><div><strong style="font-size:0.88rem;">System &amp; Rules (Est.)</strong><span style="display:block;font-size:0.78rem;color:var(--admin-text-muted);">${tracked} tracked reqs</span></div><strong>${parseInt(ca.system_tokens || 0, 10).toLocaleString()}</strong></div>
                        <div class="infra-node"><div><strong style="font-size:0.88rem;">RAG Context (Est.)</strong><span style="display:block;font-size:0.78rem;color:var(--admin-text-muted);">Deduplicated chunks</span></div><strong>${parseInt(ca.rag_tokens || 0, 10).toLocaleString()}</strong></div>
                        <div class="infra-node"><div><strong style="font-size:0.88rem;">History &amp; Summary (Est.)</strong><span style="display:block;font-size:0.78rem;color:var(--admin-text-muted);">H:${parseInt(ca.history_tokens || 0, 10).toLocaleString()} • S:${parseInt(ca.summary_tokens || 0, 10).toLocaleString()}</span></div><strong>${(parseInt(ca.history_tokens || 0, 10) + parseInt(ca.summary_tokens || 0, 10)).toLocaleString()}</strong></div>
                        <div class="infra-node"><div><strong style="font-size:0.88rem;">Redis Cache Hit Rate</strong><span style="display:block;font-size:0.78rem;color:var(--admin-text-muted);">${parseInt(ca.cache_hits || 0, 10)} hits • ~${parseInt(ca.estimated_tokens_saved || 0, 10).toLocaleString()} overlap/noise saved</span></div><strong>${escapeHtml(hitRate)}</strong></div>
                    `;
                }
            }

            // Models breakdown
            const mBody = document.getElementById('modelsTableBody');
            if (mBody && Array.isArray(data.models)) {
                if (data.models.length === 0) {
                    mBody.innerHTML = '<tr><td colspan="9" style="text-align:center;color:var(--admin-text-muted);">No model invocations recorded for the selected filters.</td></tr>';
                } else {
                    mBody.innerHTML = data.models.map((m) => {
                        const prompt = parseInt(m.prompt_tokens || 0, 10);
                        const completion = parseInt(m.completion_tokens || 0, 10);
                        const total = parseInt(m.total_tokens || (prompt + completion), 10);
                        const typeBadge = m.model_type === 'embedding'
                            ? '<span class="badge badge-neutral">Embedding</span>'
                            : '<span class="badge badge-info">Chat</span>';
                        const estTag = parseInt(m.estimated_count || 0, 10) > 0 ? ' <span class="badge badge-warning" title="Contains estimated token counts">Est.</span>' : '';
                        return `
                            <tr>
                                <td><strong style="font-family:monospace;">${escapeHtml(m.model_name)}</strong></td>
                                <td>${typeBadge}</td>
                                <td><strong>${parseInt(m.request_count || 0, 10).toLocaleString()}</strong></td>
                                <td>${parseInt(m.failed_count || 0, 10).toLocaleString()}</td>
                                <td>${prompt.toLocaleString()}</td>
                                <td>${completion.toLocaleString()}</td>
                                <td><strong>${total.toLocaleString()}</strong>${estTag}</td>
                                <td>${Math.round(parseFloat(m.avg_latency_ms || 0)).toLocaleString()} ms</td>
                                <td><span style="font-size:0.82rem;color:var(--admin-text-muted);">${escapeHtml(m.cost_display || 'Not Configured')}</span></td>
                            </tr>
                        `;
                    }).join('');
                }
            }

            // Daily trends
            const dBody = document.getElementById('dailyTrendsTableBody');
            if (dBody && Array.isArray(data.daily_trends)) {
                if (data.daily_trends.length === 0) {
                    dBody.innerHTML = '<tr><td colspan="8" style="text-align:center;color:var(--admin-text-muted);">No daily usage data for this period.</td></tr>';
                } else {
                    dBody.innerHTML = data.daily_trends.map((d) => `
                        <tr>
                            <td><strong>${escapeHtml(d.day)}</strong></td>
                            <td>${parseInt(d.total_requests || 0, 10).toLocaleString()}</td>
                            <td>${parseInt(d.chat_requests || 0, 10).toLocaleString()} / ${parseInt(d.embedding_requests || 0, 10).toLocaleString()}</td>
                            <td>${parseInt(d.failed_requests || 0, 10).toLocaleString()}</td>
                            <td>${parseInt(d.prompt_tokens || 0, 10).toLocaleString()}</td>
                            <td>${parseInt(d.completion_tokens || 0, 10).toLocaleString()}</td>
                            <td><strong>${parseInt(d.total_tokens || 0, 10).toLocaleString()}</strong></td>
                            <td>${Math.round(parseFloat(d.avg_latency_ms || 0)).toLocaleString()} ms</td>
                        </tr>
                    `).join('');
                }
            }

            // Tenant quotas
            const tBody = document.getElementById('tenantsQuotaTableBody');
            if (tBody && Array.isArray(data.tenants_usage)) {
                if (data.tenants_usage.length === 0) {
                    tBody.innerHTML = '<tr><td colspan="9" style="text-align:center;color:var(--admin-text-muted);">No tenants found.</td></tr>';
                } else {
                    tBody.innerHTML = data.tenants_usage.map((tu) => {
                        const used = parseInt(tu.messages_last_30d || 0, 10);
                        const quotaLimit = tu.quota_limit;
                        const pct = Math.min(100, parseFloat(tu.quota_pct || 0));
                        const aiReqs = parseInt(tu.ai_requests_last_30d || 0, 10);
                        const aiToks = parseInt(tu.tokens_last_30d || 0, 10);

                        let quotaText = 'No Plan';
                        let remText = '—';
                        let barColor = '#94a3b8';
                        let statusBadge = '<span class="badge badge-neutral">No Plan</span>';

                        if (tu.quota_status === 'unlimited') {
                            quotaText = 'Unlimited';
                            remText = 'Unlimited';
                            barColor = '#10b981';
                            statusBadge = '<span class="badge badge-success">Unlimited</span>';
                        } else if (quotaLimit !== null && quotaLimit !== undefined) {
                            quotaText = Number(quotaLimit).toLocaleString();
                            remText = Number(tu.remaining_quota || 0).toLocaleString();
                            barColor = '#10b981';
                            statusBadge = '<span class="badge badge-success">Normal</span>';
                            if (tu.quota_status === 'exceeded') {
                                barColor = '#ef4444';
                                statusBadge = '<span class="badge badge-danger">Quota Exceeded</span>';
                            } else if (tu.quota_status === 'warning') {
                                barColor = '#f59e0b';
                                statusBadge = '<span class="badge badge-warning">Near Limit (80%+)</span>';
                            }
                        }

                        return `
                            <tr>
                                <td>
                                    <strong>${escapeHtml(tu.organization_name)}</strong>
                                    <div style="font-size:0.75rem;color:var(--admin-text-muted);font-family:monospace;">${escapeHtml(tu.organization_slug)}</div>
                                </td>
                                <td><span class="badge badge-neutral">${escapeHtml(tu.plan_name || 'No Plan')}</span></td>
                                <td><strong>${used.toLocaleString()}</strong></td>
                                <td>${quotaText}</td>
                                <td>${remText}</td>
                                <td>
                                    <div style="display:flex;align-items:center;gap:8px;">
                                        <div style="flex:1;background:#e2e8f0;height:8px;border-radius:999px;overflow:hidden;">
                                            <div style="width:${pct}%;background:${barColor};height:100%;border-radius:999px;"></div>
                                        </div>
                                        <span style="font-size:0.8rem;font-weight:600;width:45px;text-align:right;">${tu.quota_pct || 0}%</span>
                                    </div>
                                </td>
                                <td>${aiReqs.toLocaleString()} / ${aiToks.toLocaleString()}</td>
                                <td>${parseInt(tu.documents_count || 0, 10).toLocaleString()}</td>
                                <td>${statusBadge}</td>
                            </tr>
                        `;
                    }).join('');
                }
            }

            // Paginated Request History
            const hBody = document.getElementById('requestHistoryTableBody');
            const items = data.history?.items || [];
            const pg = data.history?.pagination || { page: 1, per_page: 20, total: 0, total_pages: 1 };
            if (hBody) {
                if (items.length === 0) {
                    hBody.innerHTML = '<tr><td colspan="8" style="text-align:center;color:var(--admin-text-muted);">No AI request history matches your filters.</td></tr>';
                } else {
                    hBody.innerHTML = items.map((r) => {
                        const statusBadge = r.status === 'failed'
                            ? `<span class="badge badge-danger">${escapeHtml(r.error_category || 'failed')}</span>`
                            : '<span class="badge badge-success">success</span>';
                        const est = Number(r.tokens_estimated) === 1 ? ' <span class="badge badge-warning">Est.</span>' : '';
                        return `
                            <tr>
                                <td style="font-size:0.8rem;white-space:nowrap;">${escapeHtml(r.created_at)}</td>
                                <td style="font-family:monospace;font-size:0.78rem;">${escapeHtml(r.request_id || ('#' + r.id))}</td>
                                <td>
                                    <strong>${escapeHtml(r.organization_name)}</strong>
                                    <div style="font-size:0.75rem;color:var(--admin-text-muted);">${escapeHtml(r.bot_name || '-')}</div>
                                </td>
                                <td>
                                    <span style="font-family:monospace;">${escapeHtml(r.model || 'unknown')}</span>
                                    <div style="font-size:0.75rem;color:var(--admin-text-muted);">${escapeHtml(r.model_type)}</div>
                                </td>
                                <td><span class="badge badge-neutral">${escapeHtml(r.request_source || 'api')}</span></td>
                                <td>${Number(r.prompt_tokens || 0).toLocaleString()} / ${Number(r.completion_tokens || 0).toLocaleString()} <strong>(${Number(r.total_tokens || 0).toLocaleString()})</strong>${est}</td>
                                <td>${Number(r.response_time_ms || 0).toLocaleString()} ms</td>
                                <td>${statusBadge}</td>
                            </tr>
                        `;
                    }).join('');
                }
            }

            const pgInfo = document.getElementById('historyPaginationInfo');
            const prevBtn = document.getElementById('historyPrevBtn');
            const nextBtn = document.getElementById('historyNextBtn');
            if (pgInfo) pgInfo.textContent = `Page ${pg.page} of ${pg.total_pages} (${Number(pg.total || 0).toLocaleString()} total records)`;
            if (prevBtn) prevBtn.disabled = pg.page <= 1;
            if (nextBtn) nextBtn.disabled = pg.page >= pg.total_pages;
        } catch (err) {
            showApiErrorState('Network error while loading usage telemetry.');
            AdminShell.showToast('Network error loading usage', 'error');
        }
    }

    document.getElementById('usageFilterForm')?.addEventListener('submit', (e) => {
        e.preventDefault();
        state.page = 1;
        loadUsageData();
    });
    document.getElementById('usageResetFiltersBtn')?.addEventListener('click', () => {
        document.getElementById('filterDays').value = '30';
        document.getElementById('filterTenant').value = '';
        document.getElementById('filterModel').value = '';
        document.getElementById('filterModelType').value = '';
        document.getElementById('filterStatus').value = '';
        document.getElementById('filterSearch').value = '';
        state.page = 1;
        loadUsageData();
    });
    document.getElementById('usageRetryBtn')?.addEventListener('click', loadUsageData);
    document.getElementById('historyPrevBtn')?.addEventListener('click', () => {
        if (state.page > 1) { state.page--; loadUsageData(); }
    });
    document.getElementById('historyNextBtn')?.addEventListener('click', () => {
        state.page++;
        loadUsageData();
    });

    loadUsageData();
});
