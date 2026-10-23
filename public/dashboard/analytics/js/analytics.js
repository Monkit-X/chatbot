(() => {
    'use strict';

    // State
    const state = {
        range: '30d',
        customStart: null,
        customEnd: null,
        botId: 0,
        channel: 'all',
        isLoading: false
    };

    // DOM Elements
    const dateRangeBtn = document.getElementById('dateRangeBtn');
    const dateRangeLabel = document.getElementById('dateRangeLabel');
    const dateRangeDropdown = document.getElementById('dateRangeDropdown');
    const customDateBar = document.getElementById('customDateBar');
    const customStartDate = document.getElementById('customStartDate');
    const customEndDate = document.getElementById('customEndDate');
    const btnApplyCustomDate = document.getElementById('btnApplyCustomDate');
    const btnCancelCustomDate = document.getElementById('btnCancelCustomDate');
    const filterAgent = document.getElementById('filterAgent');
    const filterChannel = document.getElementById('filterChannel');
    const btnRefreshAnalytics = document.getElementById('btnRefreshAnalytics');
    const btnExportCsv = document.getElementById('btnExportCsv');

    // Chart containers
    const containerConvVolume = document.getElementById('containerConvVolume');
    const containerResponseTime = document.getElementById('containerResponseTime');
    const badgeVolumeInterval = document.getElementById('badgeVolumeInterval');
    const badgeResponseRange = document.getElementById('badgeResponseRange');
    const agentPerformanceList = document.getElementById('agentPerformanceList');
    const conversionFunnelContainer = document.getElementById('conversionFunnelContainer');
    const channelListContainer = document.getElementById('channelListContainer');

    function init() {
        setupEventListeners();
        loadAgentsList();
        fetchAllAnalytics();
    }

    function setupEventListeners() {
        // Toggle Date Dropdown
        dateRangeBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            dateRangeDropdown.classList.toggle('hidden');
        });

        // Close dropdown when clicking outside
        document.addEventListener('click', () => {
            dateRangeDropdown.classList.add('hidden');
        });

        // Date Preset Selection
        document.querySelectorAll('.date-opt').forEach(opt => {
            opt.addEventListener('click', (e) => {
                e.stopPropagation();
                const selectedRange = opt.dataset.range;
                
                if (selectedRange === 'custom') {
                    dateRangeDropdown.classList.add('hidden');
                    customDateBar.classList.remove('hidden');
                    return;
                }

                customDateBar.classList.add('hidden');
                document.querySelectorAll('.date-opt').forEach(o => o.classList.remove('active'));
                opt.classList.add('active');
                dateRangeDropdown.classList.add('hidden');

                state.range = selectedRange;
                state.customStart = null;
                state.customEnd = null;

                dateRangeLabel.textContent = opt.textContent;
                badgeResponseRange.textContent = opt.textContent;
                badgeVolumeInterval.textContent = selectedRange === 'today' ? 'Hourly' : 'Daily';

                fetchAllAnalytics();
            });
        });

        // Custom Date Range Apply / Cancel
        btnApplyCustomDate.addEventListener('click', () => {
            const s = customStartDate.value;
            const e = customEndDate.value;
            if (!s || !e) {
                alert('Please select both start and end dates.');
                return;
            }
            if (s > e) {
                alert('Start date cannot be after end date.');
                return;
            }

            state.range = 'custom';
            state.customStart = s;
            state.customEnd = e;

            dateRangeLabel.textContent = `${s} to ${e}`;
            badgeResponseRange.textContent = `${s} to ${e}`;
            customDateBar.classList.add('hidden');

            document.querySelectorAll('.date-opt').forEach(o => o.classList.remove('active'));
            document.getElementById('btnCustomDateRange').classList.add('active');

            fetchAllAnalytics();
        });

        btnCancelCustomDate.addEventListener('click', () => {
            customDateBar.classList.add('hidden');
        });

        // Agent Filter Change
        filterAgent.addEventListener('change', () => {
            state.botId = parseInt(filterAgent.value, 10) || 0;
            fetchAllAnalytics();
        });

        // Channel Filter Change
        filterChannel.addEventListener('change', () => {
            state.channel = filterChannel.value;
            fetchAllAnalytics();
        });

        // Refresh Button
        btnRefreshAnalytics.addEventListener('click', () => {
            btnRefreshAnalytics.classList.add('spinning');
            fetchAllAnalytics().finally(() => {
                setTimeout(() => btnRefreshAnalytics.classList.remove('spinning'), 500);
            });
        });

        // Export CSV Button
        btnExportCsv.addEventListener('click', () => {
            const params = buildQueryParams();
            window.location.href = `/api/analytics/export.php?${params.toString()}`;
        });
    }

    function buildQueryParams() {
        const params = new URLSearchParams({
            range: state.range
        });
        if (state.range === 'custom' && state.customStart && state.customEnd) {
            params.set('start_date', state.customStart);
            params.set('end_date', state.customEnd);
        }
        if (state.botId > 0) {
            params.set('bot_id', String(state.botId));
        }
        if (state.channel && state.channel !== 'all') {
            params.set('channel', state.channel);
        }
        return params;
    }

    async function loadAgentsList() {
        try {
            const res = await fetch('/api/analytics/agents.php?range=30d');
            const data = await res.json();
            if (data.success && Array.isArray(data.agents)) {
                filterAgent.innerHTML = `<option value="0">All AI Agents</option>` +
                    data.agents.map(a => `<option value="${a.bot_id}">${escapeHtml(a.bot_name)}</option>`).join('');
            }
        } catch (e) {
            console.warn('Failed to populate agent filter:', e);
        }
    }

    async function fetchAllAnalytics() {
        if (state.isLoading) return;
        state.isLoading = true;

        const params = buildQueryParams();
        const queryString = params.toString();

        try {
            // Concurrent requests for modular analytics endpoints
            const [overviewRes, trendsRes, leadsRes, agentsRes, channelsRes] = await Promise.all([
                fetch(`/api/analytics/overview.php?${queryString}`),
                fetch(`/api/analytics/conversations.php?${queryString}`),
                fetch(`/api/analytics/leads.php?${queryString}`),
                fetch(`/api/analytics/agents.php?${queryString}`),
                fetch(`/api/analytics/channels.php?${queryString}`)
            ]);

            const [overviewData, trendsData, leadsData, agentsData, channelsData] = await Promise.all([
                overviewRes.json(),
                trendsRes.json(),
                leadsRes.json(),
                agentsRes.json(),
                channelsRes.json()
            ]);

            if (overviewData.success) renderOverview(overviewData);
            if (trendsData.success) renderTrendsCharts(trendsData);
            if (leadsData.success) renderLeadsAndFunnel(leadsData);
            if (agentsData.success) renderAgentPerformance(agentsData.agents || []);
            if (channelsData.success) renderChannelPerformance(channelsData);

        } catch (err) {
            console.error('Error fetching analytics:', err);
        } finally {
            state.isLoading = false;
        }
    }

    // Render KPIs & Highlight Bar
    function renderOverview(data) {
        const kpis = data.kpis;
        if (!kpis) return;

        // Card 1: Conversations
        document.getElementById('kpiTotalConversations').textContent = formatNumber(kpis.conversations.value);
        renderDelta('kpiDeltaConversations', kpis.conversations.change_pct);

        // Card 2: Unique Visitors / Users
        document.getElementById('kpiUniqueUsers').textContent = formatNumber(kpis.unique_users.value);
        renderDelta('kpiDeltaUsers', kpis.unique_users.change_pct);

        // Card 3: AI Messages
        document.getElementById('kpiAiMessages').textContent = formatNumber(kpis.ai_messages.value);
        renderDelta('kpiDeltaMessages', kpis.ai_messages.change_pct);

        // Card 4: Avg Response Time
        const respFormatted = kpis.avg_response_time.formatted || '0s';
        document.getElementById('kpiAvgResponse').textContent = respFormatted;
        renderDelta('kpiDeltaResponse', kpis.avg_response_time.change_pct, true);

        // Secondary Highlights
        document.getElementById('kpiResolutionRate').textContent = `${kpis.resolution_rate.value_pct}%`;
        document.getElementById('kpiLeadsGenerated').textContent = formatNumber(kpis.leads_generated.value);
        renderDelta('kpiDeltaLeads', kpis.leads_generated.change_pct);

        document.getElementById('kpiQualifiedLeads').textContent = formatNumber(kpis.qualified_leads.value);
        renderDelta('kpiDeltaQualified', kpis.qualified_leads.change_pct);

        // Status Breakdown
        const total = kpis.conversations.value || 0;
        const open = kpis.conversations.open || 0;
        const resolved = kpis.conversations.resolved || 0;

        document.getElementById('statusOpenCount').textContent = `${open} (${total > 0 ? Math.round((open/total)*100) : 0}%)`;
        document.getElementById('statusResolvedCount').textContent = `${resolved} (${total > 0 ? Math.round((resolved/total)*100) : 0}%)`;

        document.getElementById('progressFillOpen').style.width = total > 0 ? `${(open/total)*100}%` : '0%';
        document.getElementById('progressFillResolved').style.width = total > 0 ? `${(resolved/total)*100}%` : '0%';

        // Unanswered Alert
        const unanswered = kpis.conversations.unanswered || 0;
        document.getElementById('unansweredCount').textContent = formatNumber(unanswered);
    }

    function renderDelta(elementId, pct, invertColors = false) {
        const el = document.getElementById(elementId);
        if (!el) return;

        if (pct === null || pct === undefined) {
            el.textContent = '—';
            el.className = 'kpi-delta neutral';
            el.title = 'No comparison baseline in previous period';
            return;
        }

        const val = parseFloat(pct) || 0;
        if (val === 0) {
            el.textContent = '0%';
            el.className = 'kpi-delta neutral';
            return;
        }

        const isPos = val > 0;
        const isNeg = val < 0;

        let arrow = isPos ? '↑' : '↓';
        el.textContent = `${arrow} ${Math.abs(val)}%`;

        el.className = 'kpi-delta';
        if (invertColors) {
            // For response time, a decrease is positive (green)
            el.classList.add(isNeg ? 'positive' : 'negative');
        } else {
            el.classList.add(isPos ? 'positive' : 'negative');
        }
    }

    // Render Interactive SVG Charts
    function renderTrendsCharts(data) {
        const series = data.series || [];

        // 1. Conversation Volume Bar Chart
        renderBarChart(containerConvVolume, series, 'conversations', 'resolved');

        // 2. Response Time Line / Area Chart
        renderLineChart(containerResponseTime, series, 'avg_response_time_sec');
    }

    function renderBarChart(container, series, primaryKey, secondaryKey) {
        if (!container) return;
        if (series.length === 0) {
            container.innerHTML = `<div class="chart-loading">No conversation data in this period.</div>`;
            return;
        }

        const width = 500;
        const height = 220;
        const padding = { top: 20, right: 15, bottom: 32, left: 35 };
        const chartW = width - padding.left - padding.right;
        const chartH = height - padding.top - padding.bottom;

        const maxVal = Math.max(...series.map(s => s[primaryKey] || 0), 5);
        const yTicks = [0, Math.ceil(maxVal / 2), maxVal];

        const barWidth = Math.max(Math.min((chartW / series.length) * 0.55, 20), 4);
        const step = chartW / series.length;

        let gridSvg = yTicks.map(t => {
            const y = padding.top + chartH - (t / maxVal) * chartH;
            return `
                <line x1="${padding.left}" y1="${y}" x2="${width - padding.right}" y2="${y}" class="chart-gridline" />
                <text x="${padding.left - 6}" y="${y + 3}" text-anchor="end" class="chart-axis-text">${t}</text>
            `;
        }).join('');

        // Smart non-overlapping tick index generation
        const maxTicks = Math.min(6, series.length);
        const tickIndices = new Set();
        if (series.length <= 6) {
            for (let i = 0; i < series.length; i++) tickIndices.add(i);
        } else {
            for (let i = 0; i < maxTicks; i++) {
                const idx = Math.round(i * (series.length - 1) / (maxTicks - 1));
                tickIndices.add(idx);
            }
        }

        let barsSvg = series.map((d, i) => {
            const x = padding.left + i * step + (step - barWidth) / 2;
            const val = d[primaryKey] || 0;
            const barH = (val / maxVal) * chartH;
            const y = padding.top + chartH - barH;

            const showLabel = tickIndices.has(i);
            const labelSvg = showLabel ? `
                <text x="${x + barWidth / 2}" y="${height - 8}" text-anchor="middle" class="chart-axis-text">${d.label}</text>
            ` : '';

            return `
                <rect class="chart-bar" x="${x}" y="${y}" width="${barWidth}" height="${barH}" 
                    data-label="${escapeHtml(d.label)}" data-val="${val}" data-res="${d[secondaryKey] || 0}" data-date="${escapeHtml(d.date)}" />
                ${labelSvg}
            `;
        }).join('');

        container.innerHTML = `
            <svg class="svg-chart" viewBox="0 0 ${width} ${height}" preserveAspectRatio="none">
                ${gridSvg}
                ${barsSvg}
            </svg>
            <div class="chart-tooltip" style="display: none;"></div>
        `;

        // Tooltip listeners
        const tooltip = container.querySelector('.chart-tooltip');
        container.querySelectorAll('.chart-bar').forEach(bar => {
            bar.addEventListener('mouseenter', (e) => {
                const date = bar.dataset.date || bar.dataset.label;
                const val = bar.dataset.val;
                const res = bar.dataset.res;
                tooltip.innerHTML = `<strong>${date}</strong><br/>Total Chats: ${val}<br/>Resolved: ${res}`;
                tooltip.style.display = 'block';
            });
            bar.addEventListener('mousemove', (e) => {
                const rect = container.getBoundingClientRect();
                tooltip.style.left = `${e.clientX - rect.left}px`;
                tooltip.style.top = `${e.clientY - rect.top}px`;
            });
            bar.addEventListener('mouseleave', () => {
                tooltip.style.display = 'none';
            });
        });
    }

    function renderLineChart(container, series, key) {
        if (!container) return;
        if (series.length === 0) {
            container.innerHTML = `<div class="chart-loading">No latency records in this period.</div>`;
            return;
        }

        const width = 500;
        const height = 220;
        const padding = { top: 20, right: 15, bottom: 32, left: 35 };
        const chartW = width - padding.left - padding.right;
        const chartH = height - padding.top - padding.bottom;

        const maxVal = Math.max(...series.map(s => s[key] || 0), 2.0);
        const yTicks = [0, (maxVal / 2).toFixed(1), maxVal.toFixed(1)];

        const step = chartW / Math.max(series.length - 1, 1);

        let gridSvg = yTicks.map(t => {
            const y = padding.top + chartH - (t / maxVal) * chartH;
            return `
                <line x1="${padding.left}" y1="${y}" x2="${width - padding.right}" y2="${y}" class="chart-gridline" />
                <text x="${padding.left - 6}" y="${y + 3}" text-anchor="end" class="chart-axis-text">${t}s</text>
            `;
        }).join('');

        const points = series.map((d, i) => {
            const x = padding.left + i * step;
            const val = d[key] || 0;
            const y = padding.top + chartH - (val / maxVal) * chartH;
            return { x, y, val, label: d.label, date: d.date };
        });

        const linePath = points.map((p, i) => (i === 0 ? `M ${p.x} ${p.y}` : `L ${p.x} ${p.y}`)).join(' ');
        const areaPath = `${linePath} L ${points[points.length - 1].x} ${padding.top + chartH} L ${points[0].x} ${padding.top + chartH} Z`;

        // Smart non-overlapping tick index generation
        const maxTicks = Math.min(6, series.length);
        const tickIndices = new Set();
        if (series.length <= 6) {
            for (let i = 0; i < series.length; i++) tickIndices.add(i);
        } else {
            for (let i = 0; i < maxTicks; i++) {
                const idx = Math.round(i * (series.length - 1) / (maxTicks - 1));
                tickIndices.add(idx);
            }
        }

        let pointsSvg = points.map((p, i) => {
            const showLabel = tickIndices.has(i);
            const labelSvg = showLabel ? `
                <text x="${p.x}" y="${height - 8}" text-anchor="middle" class="chart-axis-text">${p.label}</text>
            ` : '';

            return `
                <circle class="chart-point" cx="${p.x}" cy="${p.y}" r="3.5" data-label="${escapeHtml(p.label)}" data-val="${p.val}" data-date="${escapeHtml(p.date || p.label)}" />
                ${labelSvg}
            `;
        }).join('');

        container.innerHTML = `
            <svg class="svg-chart" viewBox="0 0 ${width} ${height}" preserveAspectRatio="none">
                <defs>
                    <linearGradient id="areaGradient" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#7f56d9" stop-opacity="0.35" />
                        <stop offset="100%" stop-color="#7f56d9" stop-opacity="0.0" />
                    </linearGradient>
                </defs>
                ${gridSvg}
                <path d="${areaPath}" class="chart-area" />
                <path d="${linePath}" class="chart-line" />
                ${pointsSvg}
            </svg>
            <div class="chart-tooltip" style="display: none;"></div>
        `;

        // Tooltip listeners
        const tooltip = container.querySelector('.chart-tooltip');
        container.querySelectorAll('.chart-point').forEach(pt => {
            pt.addEventListener('mouseenter', (e) => {
                const date = pt.dataset.date || pt.dataset.label;
                const val = pt.dataset.val;
                tooltip.innerHTML = `<strong>${date}</strong><br/>Avg Response: ${val}s`;
                tooltip.style.display = 'block';
            });
            pt.addEventListener('mousemove', (e) => {
                const rect = container.getBoundingClientRect();
                tooltip.style.left = `${e.clientX - rect.left}px`;
                tooltip.style.top = `${e.clientY - rect.top}px`;
            });
            pt.addEventListener('mouseleave', () => {
                tooltip.style.display = 'none';
            });
        });
    }

    // Render Agent Performance List
    function renderAgentPerformance(agents) {
        if (!agentPerformanceList) return;

        if (agents.length === 0) {
            agentPerformanceList.innerHTML = `<div class="loading-state-box">No active AI agents configured yet.</div>`;
            return;
        }

        agentPerformanceList.innerHTML = agents.map(a => {
            const share = a.volume_share_pct || 0;
            const resRate = a.resolution_rate_pct || 0;
            const respStr = a.formatted_response_time || (a.avg_response_time_sec !== null ? `${a.avg_response_time_sec}s` : 'N/A');
            return `
                <div class="agent-perf-item">
                    <div class="agent-perf-info">
                        <div class="agent-name-wrap">
                            <span class="agent-name">${escapeHtml(a.bot_name)}</span>
                            <span class="agent-status-badge ${a.bot_status === 'active' ? 'active' : ''}">${a.bot_status}</span>
                        </div>
                        <div class="agent-metrics-row">
                            <span>${share}% volume</span>
                            <span class="agent-metrics-subtext">(${formatNumber(a.conversations)} chats • ${resRate}% res • ${respStr} avg)</span>
                        </div>
                    </div>
                    <div class="agent-progress-track">
                        <div class="agent-progress-fill" style="width: ${share}%;"></div>
                    </div>
                </div>
            `;
        }).join('');
    }

    // Render Conversion Funnel
    function renderLeadsAndFunnel(data) {
        if (!conversionFunnelContainer) return;

        const funnel = data.funnel || [];
        if (funnel.length === 0) {
            conversionFunnelContainer.innerHTML = `<div class="loading-state-box">No funnel data available for this range.</div>`;
            return;
        }

        const icons = [
            '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/></svg>',
            '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>',
            '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>',
            '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>'
        ];

        conversionFunnelContainer.innerHTML = funnel.map((step, idx) => {
            const icon = icons[idx] || '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg>';
            return `
                <div class="funnel-row">
                    <div class="funnel-left">
                        <div class="funnel-icon-box" style="background: ${step.color || '#7f56d9'};">
                            <span>${icon}</span>
                        </div>
                        <span class="funnel-step-name">${escapeHtml(step.step)}</span>
                    </div>
                    <div class="funnel-right">
                        <span class="funnel-count">${formatNumber(step.count)}</span>
                        <span class="funnel-pct">(${step.pct}%)</span>
                    </div>
                </div>
            `;
        }).join('');
    }

    // Render Channel Performance
    function renderChannelPerformance(data) {
        if (!channelListContainer) return;

        const channels = data.channels || [];
        channelListContainer.innerHTML = channels.map(c => {
            return `
                <div class="channel-item">
                    <div class="channel-left">
                        <div class="channel-icon-circle">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="12" cy="12" r="10"></circle>
                                <line x1="2" y1="12" x2="22" y2="12"></line>
                                <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path>
                            </svg>
                        </div>
                        <div>
                            <div class="channel-title">${escapeHtml(c.channel_name)}</div>
                            <div class="channel-subtitle">${c.is_active ? 'Active Traffic' : 'No Traffic in Period'}</div>
                        </div>
                    </div>
                    <div class="channel-count">${formatNumber(c.conversations)} chats • ${formatNumber(c.contacts_count || 0)} contacts</div>
                </div>
            `;
        }).join('');
    }

    // Utilities
    function formatNumber(num) {
        if (num === null || num === undefined) return '0';
        return Number(num).toLocaleString();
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

    // DOM Ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
