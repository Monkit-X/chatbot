(() => {
    'use strict';

    // State
    const state = {
        range: '30d',
        convosRange: '30d',
        respRange: '30d',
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

    // Chart containers and Range selectors
    const containerConvVolume = document.getElementById('containerConvVolume');
    const containerResponseTime = document.getElementById('containerResponseTime');
    const convosRangeSelect = document.getElementById('convosRangeSelect');
    const responseTimeRangeSelect = document.getElementById('responseTimeRangeSelect');
    const badgeVolumeInterval = document.getElementById('badgeVolumeInterval');
    const badgeResponseRange = document.getElementById('badgeResponseRange');
    const agentPerformanceList = document.getElementById('agentPerformanceList');
    const conversionFunnelContainer = document.getElementById('conversionFunnelContainer');
    const channelListContainer = document.getElementById('channelListContainer');

    function init() {
        setupEventListeners();
        loadAgentsList();
        fetchAllAnalytics();
        loadLiveVisitors();
        setInterval(loadLiveVisitors, 20000);
    }

    function syncCustomOptionToSelects(label) {
        [convosRangeSelect, responseTimeRangeSelect].forEach(sel => {
            if (!sel) return;
            let opt = sel.querySelector('option[value="custom"]');
            if (!opt) {
                opt = document.createElement('option');
                opt.value = 'custom';
                sel.appendChild(opt);
            }
            opt.textContent = label ? `Custom: ${label}` : 'Custom Range...';
            sel.value = 'custom';
        });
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
                state.convosRange = selectedRange;
                state.respRange = selectedRange;
                state.customStart = null;
                state.customEnd = null;

                dateRangeLabel.textContent = opt.textContent;
                if (convosRangeSelect) convosRangeSelect.value = selectedRange;
                if (responseTimeRangeSelect) responseTimeRangeSelect.value = selectedRange;
                if (badgeResponseRange) badgeResponseRange.textContent = opt.textContent;
                if (badgeVolumeInterval) badgeVolumeInterval.textContent = selectedRange === 'today' ? 'Hourly' : 'Daily';

                fetchAllAnalytics();
            });
        });

        // Custom Date Range Apply / Cancel
        btnApplyCustomDate.addEventListener('click', () => {
            const s = customStartDate.value;
            const e = customEndDate.value;
            if (!s || !e) {
                if (window.showDashboardToast) window.showDashboardToast('Please select both start and end dates.', 'warning');
                return;
            }
            if (s > e) {
                if (window.showDashboardToast) window.showDashboardToast('Start date cannot be after end date.', 'warning');
                return;
            }

            state.range = 'custom';
            state.convosRange = 'custom';
            state.respRange = 'custom';
            state.customStart = s;
            state.customEnd = e;

            const customLabel = `${s} to ${e}`;
            dateRangeLabel.textContent = customLabel;
            if (badgeResponseRange) badgeResponseRange.textContent = customLabel;
            syncCustomOptionToSelects(customLabel);

            customDateBar.classList.add('hidden');

            document.querySelectorAll('.date-opt').forEach(o => o.classList.remove('active'));
            document.getElementById('btnCustomDateRange').classList.add('active');

            fetchAllAnalytics();
        });

        btnCancelCustomDate.addEventListener('click', () => {
            customDateBar.classList.add('hidden');
        });

        // Chart Specific Range Selectors
        if (convosRangeSelect) {
            convosRangeSelect.addEventListener('change', () => {
                const val = convosRangeSelect.value;
                if (val === 'custom') {
                    customDateBar.classList.remove('hidden');
                    if (customStartDate) customStartDate.focus();
                    return;
                }
                state.convosRange = val;
                fetchSingleChartTrend('convos', val);
            });
        }

        if (responseTimeRangeSelect) {
            responseTimeRangeSelect.addEventListener('change', () => {
                const val = responseTimeRangeSelect.value;
                if (val === 'custom') {
                    customDateBar.classList.remove('hidden');
                    if (customStartDate) customStartDate.focus();
                    return;
                }
                state.respRange = val;
                fetchSingleChartTrend('response', val);
            });
        }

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
        return buildSpecificQueryParams(state.range);
    }

    function buildSpecificQueryParams(range) {
        const params = new URLSearchParams({
            range: range || state.range
        });
        if (range === 'custom' && state.customStart && state.customEnd) {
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
            const res = await fetch('/api/analytics/agents.php?range=30d&status=active');
            const data = await res.json();
            if (data.success && Array.isArray(data.agents)) {
                const activeBots = data.agents.filter(a => a.bot_status === 'active');
                filterAgent.innerHTML = `<option value="0">All AI Agents (${activeBots.length})</option>` +
                    activeBots.map(a => `<option value="${a.bot_id}">${escapeHtml(a.bot_name)}</option>`).join('');

                if (state.botId > 0 && activeBots.some(a => a.bot_id === state.botId)) {
                    filterAgent.value = String(state.botId);
                } else {
                    state.botId = 0;
                    filterAgent.value = "0";
                }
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
            const chartSync = (state.convosRange === state.range && state.respRange === state.range);

            let convTrendsPromise;
            let respTrendsPromise;

            if (chartSync) {
                const sharedTrends = fetch(`/api/analytics/conversations.php?${queryString}`).then(r => r.json());
                convTrendsPromise = sharedTrends;
                respTrendsPromise = sharedTrends;
            } else {
                const convParams = buildSpecificQueryParams(state.convosRange);
                const respParams = buildSpecificQueryParams(state.respRange);
                convTrendsPromise = fetch(`/api/analytics/conversations.php?${convParams.toString()}`).then(r => r.json());
                respTrendsPromise = fetch(`/api/analytics/conversations.php?${respParams.toString()}`).then(r => r.json());
            }

            // Concurrent requests for modular analytics endpoints
            const [overviewRes, leadsRes, agentsRes, channelsRes] = await Promise.all([
                fetch(`/api/analytics/overview.php?${queryString}`),
                fetch(`/api/analytics/leads.php?${queryString}`),
                fetch(`/api/analytics/agents.php?${queryString}`),
                fetch(`/api/analytics/channels.php?${queryString}`)
            ]);

            const [overviewData, leadsData, agentsData, channelsData, convTrendsData, respTrendsData] = await Promise.all([
                overviewRes.json(),
                leadsRes.json(),
                agentsRes.json(),
                channelsRes.json(),
                convTrendsPromise,
                respTrendsPromise
            ]);

            if (overviewData.success) renderOverview(overviewData);
            if (convTrendsData && convTrendsData.success) {
                renderBarChart(containerConvVolume, convTrendsData.series || [], 'conversations', 'resolved');
            }
            if (respTrendsData && respTrendsData.success) {
                renderLineChart(containerResponseTime, respTrendsData.series || [], 'avg_response_time_sec');
            }
            if (leadsData.success) renderLeadsAndFunnel(leadsData);
            if (agentsData.success) renderAgentPerformance(agentsData.agents || []);
            if (channelsData.success) renderChannelPerformance(channelsData);
            loadLiveVisitors();
            loadAdvancedAnalytics(queryString);

        } catch (err) {
            console.error('Error fetching analytics:', err);
        } finally {
            state.isLoading = false;
        }
    }

    async function fetchSingleChartTrend(type, range) {
        const container = type === 'convos' ? containerConvVolume : containerResponseTime;
        if (!container) return;

        const loadingMsg = type === 'convos' ? 'Loading conversation trends...' : 'Loading response latency...';
        container.innerHTML = `<div class="chart-loading">${loadingMsg}</div>`;

        const params = buildSpecificQueryParams(range);

        try {
            const res = await fetch(`/api/analytics/conversations.php?${params.toString()}`);
            const data = await res.json();
            if (data.success) {
                if (type === 'convos') {
                    renderBarChart(containerConvVolume, data.series || [], 'conversations', 'resolved');
                } else {
                    renderLineChart(containerResponseTime, data.series || [], 'avg_response_time_sec');
                }
            } else {
                container.innerHTML = `<div class="chart-loading">${escapeHtml(data.error || 'Failed to load chart data.')}</div>`;
            }
        } catch (err) {
            console.error(`Error loading ${type} chart:`, err);
            container.innerHTML = `<div class="chart-loading">Error loading chart data.</div>`;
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

    // Helper: Dynamic Nice Scale Calculator
    function calculateNiceScale(maxVal, targetTicks = 5) {
        if (!maxVal || maxVal <= 0) {
            return { max: 4, ticks: [4, 3, 2, 1, 0] };
        }
        if (maxVal <= 4) {
            return { max: 4, ticks: [4, 3, 2, 1, 0] };
        }

        const roughStep = maxVal / (targetTicks - 1);
        const magnitude = Math.pow(10, Math.floor(Math.log10(roughStep)));
        const normalized = roughStep / magnitude;

        let niceStep;
        if (normalized <= 1.2) niceStep = 1 * magnitude;
        else if (normalized <= 2.5) niceStep = 2 * magnitude;
        else if (normalized <= 5) niceStep = 5 * magnitude;
        else niceStep = 10 * magnitude;

        const niceMax = Math.ceil(maxVal / niceStep) * niceStep;
        const ticks = [];
        for (let v = niceMax; v >= 0; v -= niceStep) {
            ticks.push(Math.round(v * 100) / 100);
        }
        if (ticks[ticks.length - 1] !== 0) {
            ticks.push(0);
        }

        return { max: niceMax, step: niceStep, ticks };
    }

    // Helper: Clamped Monotonic Cubic Bézier Spline Generator
    function generateSmoothSpline(points, yBase) {
        if (!points || points.length === 0) return '';
        if (points.length === 1) return `M ${points[0].x} ${points[0].y}`;
        if (points.length === 2) {
            return `M ${points[0].x} ${points[0].y} L ${points[1].x} ${points[1].y}`;
        }

        let path = `M ${points[0].x.toFixed(1)} ${points[0].y.toFixed(1)}`;
        for (let i = 0; i < points.length - 1; i++) {
            const p0 = i > 0 ? points[i - 1] : points[i];
            const p1 = points[i];
            const p2 = points[i + 1];
            const p3 = i < points.length - 2 ? points[i + 2] : p2;

            const tension = 0.25;
            let cp1x = p1.x + (p2.x - p0.x) * tension;
            let cp1y = p1.y + (p2.y - p0.y) * tension;
            let cp2x = p2.x - (p3.x - p1.x) * tension;
            let cp2y = p2.y - (p3.y - p1.y) * tension;

            // Clamping to yBase to ensure no negative dipping below baseline
            if (p1.val === 0 && p2.val === 0) {
                cp1y = yBase;
                cp2y = yBase;
            } else {
                if (p1.val === 0) cp1y = Math.min(cp1y, yBase);
                if (p2.val === 0) cp2y = Math.min(cp2y, yBase);
            }

            path += ` C ${cp1x.toFixed(1)} ${cp1y.toFixed(1)}, ${cp2x.toFixed(1)} ${cp2y.toFixed(1)}, ${p2.x.toFixed(1)} ${p2.y.toFixed(1)}`;
        }
        return path;
    }

    // Helper: Shared floating tooltip element
    function getOrCreateChartTooltip(container) {
        let tooltip = container.querySelector('.chart-floating-tooltip');
        if (!tooltip) {
            tooltip = document.createElement('div');
            tooltip.className = 'chart-floating-tooltip';
            container.appendChild(tooltip);
        }
        return tooltip;
    }

    // Helper: Format latency seconds
    function formatLatency(sec) {
        const num = parseFloat(sec);
        if (isNaN(num) || num <= 0) return '0s';
        if (num < 60) return `${num}s`;
        const m = Math.floor(num / 60);
        const s = Math.round(num % 60);
        return `${m}m ${s > 0 ? s + 's' : ''} (${num}s)`;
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
        if (!series || series.length === 0) {
            container.innerHTML = `<div class="chart-loading">No conversation data in this period.</div>`;
            return;
        }

        const width = 520;
        const height = 230;
        const xMin = 45;
        const xMax = 505;
        const yTop = 20;
        const yBase = 185;
        const plotHeight = yBase - yTop; // 165px
        const chartW = xMax - xMin;

        // Calculate total & resolved for subtitle
        let totalConv = 0;
        let totalResolved = 0;
        series.forEach(s => {
            totalConv += (s[primaryKey] || 0);
            totalResolved += (s[secondaryKey] || 0);
        });

        const volSubtitle = document.getElementById('volSubtitle');
        if (volSubtitle) {
            const isHourly = series.length > 0 && series[0].hour !== undefined;
            const cadence = isHourly ? 'Hourly' : 'Daily';
            volSubtitle.textContent = `${totalConv.toLocaleString()} total • ${totalResolved.toLocaleString()} resolved (${cadence})`;
        }

        const maxVal = Math.max(...series.map(s => s[primaryKey] || 0), 0);
        const scale = calculateNiceScale(maxVal, 5);

        // Y-axis gridlines and labels
        let gridLinesSvg = '';
        scale.ticks.forEach(tickVal => {
            const y = yBase - (tickVal / scale.max) * plotHeight;
            const isBase = tickVal === 0;
            const strokeAttr = isBase ? 'stroke="#e2e8f0" stroke-width="1"' : 'class="chart-gridline"';
            gridLinesSvg += `
                <line x1="${xMin}" y1="${y.toFixed(1)}" x2="${xMax}" y2="${y.toFixed(1)}" ${strokeAttr} />
                <text x="${xMin - 8}" y="${(y + 4).toFixed(1)}" text-anchor="end" class="chart-axis-text">${tickVal.toLocaleString()}</text>
            `;
        });

        const N = series.length;
        const slotWidth = chartW / N;
        const barWidth = Math.max(Math.min(slotWidth * 0.65, 24), 6);
        const barRadius = Math.min(4, barWidth / 2);

        // Smart X-axis tick generation
        const maxTicks = Math.min(6, N);
        const tickIndices = new Set();
        if (N <= 6) {
            for (let i = 0; i < N; i++) tickIndices.add(i);
        } else {
            for (let i = 0; i < maxTicks; i++) {
                const idx = Math.round(i * (N - 1) / (maxTicks - 1));
                tickIndices.add(idx);
            }
        }

        let barsSvg = '';
        series.forEach((d, i) => {
            const slotX = xMin + i * slotWidth;
            const barX = slotX + (slotWidth - barWidth) / 2;
            const val = d[primaryKey] || 0;
            const res = d[secondaryKey] || 0;
            const barH = scale.max > 0 ? (val / scale.max) * plotHeight : 0;
            const barY = yBase - barH;

            // X-axis label
            let labelSvg = '';
            if (tickIndices.has(i)) {
                labelSvg = `<text x="${slotX + slotWidth / 2}" y="${height - 10}" text-anchor="middle" class="chart-axis-text">${escapeHtml(d.label || '')}</text>`;
            }

            barsSvg += `
                <g class="chart-column-group" data-index="${i}" data-label="${escapeHtml(d.label || '')}" data-date="${escapeHtml(d.date || d.label || '')}" data-val="${val}" data-res="${res}">
                    <rect class="chart-bar-track" x="${barX.toFixed(1)}" y="${yTop}" width="${barWidth.toFixed(1)}" height="${plotHeight}" rx="${barRadius}" />
                    ${val > 0 ? `
                        <rect class="chart-bar" x="${barX.toFixed(1)}" y="${barY.toFixed(1)}" width="${barWidth.toFixed(1)}" height="${barH.toFixed(1)}" rx="${barRadius}" />
                    ` : ''}
                    ${labelSvg}
                </g>
            `;
        });

        container.innerHTML = `
            <svg class="svg-chart" viewBox="0 0 ${width} ${height}" preserveAspectRatio="none">
                <defs>
                    <linearGradient id="volBarGradient" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#818cf8" />
                        <stop offset="100%" stop-color="#4f46e5" />
                    </linearGradient>
                </defs>
                ${gridLinesSvg}
                ${barsSvg}
            </svg>
        `;

        const tooltip = getOrCreateChartTooltip(container);
        const colGroups = container.querySelectorAll('.chart-column-group');

        colGroups.forEach(group => {
            group.addEventListener('mouseenter', () => {
                const date = group.dataset.date || group.dataset.label;
                const val = parseInt(group.dataset.val, 10) || 0;
                const res = parseInt(group.dataset.res, 10) || 0;
                tooltip.innerHTML = `<strong>${date}</strong>Conversations: <b>${val.toLocaleString()}</b><br/>Resolved: <b>${res.toLocaleString()}</b>`;
                tooltip.classList.add('show');
            });

            group.addEventListener('mousemove', (e) => {
                const rect = container.getBoundingClientRect();
                const mouseX = e.clientX - rect.left;
                const mouseY = e.clientY - rect.top;
                tooltip.style.left = `${mouseX}px`;
                tooltip.style.top = `${mouseY}px`;
            });

            group.addEventListener('mouseleave', () => {
                tooltip.classList.remove('show');
            });
        });
    }

    function renderLineChart(container, series, key) {
        if (!container) return;
        if (!series || series.length === 0) {
            container.innerHTML = `<div class="chart-loading">No latency records in this period.</div>`;
            return;
        }

        const width = 520;
        const height = 230;
        const xMin = 45;
        const xMax = 505;
        const yTop = 20;
        const yBase = 185;
        const plotHeight = yBase - yTop; // 165px
        const chartW = xMax - xMin;

        // Calculate average latency across days with data
        let latencySum = 0;
        let latencyDays = 0;
        series.forEach(s => {
            const v = parseFloat(s[key]) || 0;
            if (v > 0) {
                latencySum += v;
                latencyDays++;
            }
        });
        const periodAvg = latencyDays > 0 ? (latencySum / latencyDays).toFixed(1) : 0;
        const respSubtitle = document.getElementById('respSubtitle');
        if (respSubtitle) {
            const isHourly = series.length > 0 && series[0].hour !== undefined;
            const cadence = isHourly ? 'Hourly' : 'Daily';
            respSubtitle.textContent = `${formatLatency(periodAvg)} average response time (${cadence})`;
        }

        const maxVal = Math.max(...series.map(s => parseFloat(s[key]) || 0), 0);
        const scale = calculateNiceScale(maxVal, 5);

        // Format scale label (e.g. 30s, 60s, 120s)
        function formatTickLabel(v) {
            if (v === 0) return '0s';
            if (v < 60) return `${v}s`;
            const m = Math.floor(v / 60);
            const remS = Math.round(v % 60);
            return remS > 0 ? `${m}m ${remS}s` : `${m}m`;
        }

        // Y-axis gridlines and labels
        let gridLinesSvg = '';
        scale.ticks.forEach(tickVal => {
            const y = yBase - (tickVal / scale.max) * plotHeight;
            const isBase = tickVal === 0;
            const strokeAttr = isBase ? 'stroke="#e2e8f0" stroke-width="1"' : 'class="chart-gridline"';
            gridLinesSvg += `
                <line x1="${xMin}" y1="${y.toFixed(1)}" x2="${xMax}" y2="${y.toFixed(1)}" ${strokeAttr} />
                <text x="${xMin - 8}" y="${(y + 4).toFixed(1)}" text-anchor="end" class="chart-axis-text">${formatTickLabel(tickVal)}</text>
            `;
        });

        const N = series.length;
        const points = series.map((s, i) => {
            const x = N === 1 ? (xMin + xMax) / 2 : xMin + (i / (N - 1)) * chartW;
            const val = parseFloat(s[key]) || 0;
            const y = scale.max > 0 ? yBase - (val / scale.max) * plotHeight : yBase;
            return {
                x,
                y,
                val,
                label: s.label || s.date || '',
                date: s.date || s.label || ''
            };
        });

        // Smart X-axis tick generation
        const maxTicks = Math.min(6, N);
        const tickIndices = new Set();
        if (N <= 6) {
            for (let i = 0; i < N; i++) tickIndices.add(i);
        } else {
            for (let i = 0; i < maxTicks; i++) {
                const idx = Math.round(i * (N - 1) / (maxTicks - 1));
                tickIndices.add(idx);
            }
        }

        let xAxisLabelsSvg = '';
        points.forEach((p, i) => {
            if (tickIndices.has(i)) {
                xAxisLabelsSvg += `<text x="${p.x.toFixed(1)}" y="${height - 10}" text-anchor="middle" class="chart-axis-text">${escapeHtml(p.label)}</text>`;
            }
        });

        const linePath = generateSmoothSpline(points, yBase);
        const firstPt = points[0];
        const lastPt = points[points.length - 1];
        const areaPath = `${linePath} L ${lastPt.x.toFixed(1)} ${yBase} L ${firstPt.x.toFixed(1)} ${yBase} Z`;

        // Render point circles only when val > 0 or when short series
        let pointsSvg = '';
        points.forEach(p => {
            if (p.val > 0 || N <= 7) {
                pointsSvg += `<circle class="chart-point" cx="${p.x.toFixed(1)}" cy="${p.y.toFixed(1)}" r="3.5" data-val="${p.val}" data-date="${escapeHtml(p.date)}" />`;
            }
        });

        container.innerHTML = `
            <svg class="svg-chart" viewBox="0 0 ${width} ${height}" preserveAspectRatio="none">
                <defs>
                    <linearGradient id="respAreaGradient" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#7f56d9" stop-opacity="0.30" />
                        <stop offset="100%" stop-color="#7f56d9" stop-opacity="0.0" />
                    </linearGradient>
                </defs>
                ${gridLinesSvg}
                ${xAxisLabelsSvg}
                <path d="${areaPath}" fill="url(#respAreaGradient)" />
                <path d="${linePath}" class="chart-line" />
                ${pointsSvg}
                <line class="chart-hover-line" x1="0" y1="${yTop}" x2="0" y2="${yBase}" />
                <circle class="chart-hover-dot" cx="0" cy="0" r="4.5" />
            </svg>
        `;

        const tooltip = getOrCreateChartTooltip(container);
        const svgEl = container.querySelector('.svg-chart');
        const hoverLine = container.querySelector('.chart-hover-line');
        const hoverDot = container.querySelector('.chart-hover-dot');

        svgEl.addEventListener('mousemove', (e) => {
            const rect = svgEl.getBoundingClientRect();
            const mouseX = e.clientX - rect.left;
            const relX = (mouseX / rect.width) * width;

            // Find closest data point
            let closest = points[0];
            let minDiff = Infinity;
            points.forEach(p => {
                const diff = Math.abs(p.x - relX);
                if (diff < minDiff) {
                    minDiff = diff;
                    closest = p;
                }
            });

            if (closest) {
                hoverLine.setAttribute('x1', closest.x.toFixed(1));
                hoverLine.setAttribute('x2', closest.x.toFixed(1));
                hoverLine.style.opacity = '1';

                hoverDot.setAttribute('cx', closest.x.toFixed(1));
                hoverDot.setAttribute('cy', closest.y.toFixed(1));
                hoverDot.style.opacity = '1';

                tooltip.innerHTML = `<strong>${closest.date}</strong>Avg Response: <b>${formatLatency(closest.val)}</b>`;
                tooltip.style.left = `${(closest.x / width) * rect.width}px`;
                tooltip.style.top = `${(closest.y / height) * rect.height}px`;
                tooltip.classList.add('show');
            }
        });

        svgEl.addEventListener('mouseleave', () => {
            hoverLine.style.opacity = '0';
            hoverDot.style.opacity = '0';
            tooltip.classList.remove('show');
        });
    }

    // Render Agent Performance List (Active Agents Only)
    function renderAgentPerformance(agents) {
        if (!agentPerformanceList) return;

        // Strictly filter only ACTIVE agents
        const activeAgents = (agents || []).filter(a => a.bot_status === 'active');

        if (activeAgents.length === 0) {
            agentPerformanceList.innerHTML = `<div class="loading-state-box">No active AI agents found for this workspace.</div>`;
            return;
        }

        agentPerformanceList.innerHTML = activeAgents.map(a => {
            const share = a.volume_share_pct || 0;
            const resRate = a.resolution_rate_pct || 0;
            const respStr = a.formatted_response_time || (a.avg_response_time_sec !== null ? `${a.avg_response_time_sec}s` : 'N/A');
            const isSelected = state.botId === a.bot_id;

            return `
                <div class="agent-perf-item ${isSelected ? 'selected' : ''}" data-bot-id="${a.bot_id}" title="Click to filter analytics for ${escapeHtml(a.bot_name)}">
                    <div class="agent-perf-info">
                        <div class="agent-name-wrap">
                            <span class="agent-name">${escapeHtml(a.bot_name)}</span>
                            <span class="agent-status-badge active"><span class="agent-status-dot"></span>Active</span>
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

        // Bind click on agent performance items to quick filter
        agentPerformanceList.querySelectorAll('.agent-perf-item').forEach(item => {
            item.addEventListener('click', () => {
                const clickedBotId = parseInt(item.dataset.botId, 10);
                if (state.botId === clickedBotId) {
                    state.botId = 0;
                    filterAgent.value = "0";
                } else {
                    state.botId = clickedBotId;
                    filterAgent.value = String(clickedBotId);
                }
                fetchAllAnalytics();
            });
        });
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

    async function loadLiveVisitors() {
        const inactivitySel = document.getElementById('liveInactivitySelect');
        const inactivity = inactivitySel ? inactivitySel.value : '300';
        const botId = state.botId || 0;
        const range = state.range || 'today';

        try {
            let url = `/api/analytics/live-visitors.php?range=${encodeURIComponent(range)}&inactivity_threshold=${encodeURIComponent(inactivity)}`;
            if (botId > 0) url += `&bot_id=${botId}`;
            if (state.customStart && state.customEnd) {
                url += `&start_date=${encodeURIComponent(state.customStart)}&end_date=${encodeURIComponent(state.customEnd)}`;
            }

            const res = await fetch(url);
            const data = await res.json();
            if (!res.ok || !data.success) return;

            const tzLabel = document.getElementById('liveTimezoneLabel');
            if (tzLabel) tzLabel.textContent = `(Timezone: ${data.timezone || 'UTC'})`;

            const m = data.metrics || {};
            const elActive = document.getElementById('liveActiveVisitors');
            const elVisToday = document.getElementById('liveVisitorsToday');
            const elActConvos = document.getElementById('liveActiveConvos');
            const elConvosToday = document.getElementById('liveConvosToday');
            const elLeadsToday = document.getElementById('liveLeadsToday');

            if (elActive) elActive.textContent = (m.active_visitors || 0).toLocaleString();
            if (elVisToday) elVisToday.textContent = (m.total_visitors_today || 0).toLocaleString();
            if (elActConvos) elActConvos.textContent = (m.active_conversations || 0).toLocaleString();
            if (elConvosToday) elConvosToday.textContent = (m.total_conversations_today || 0).toLocaleString();
            if (elLeadsToday) elLeadsToday.textContent = (m.leads_today || 0).toLocaleString();

            const tbody = document.getElementById('liveBrowsingTableBody');
            if (tbody) {
                const visitors = Array.isArray(data.browsing_visitors) ? data.browsing_visitors : [];
                if (!visitors.length) {
                    tbody.innerHTML = `<tr><td colspan="6" style="padding:16px; text-align:center; color:#94a3b8;">No active browsing visitors in threshold.</td></tr>`;
                } else {
                    tbody.innerHTML = visitors.map(v => {
                        const sessionShort = v.session_id ? v.session_id.substring(0, 10) + '...' : 'Unknown';
                        const urlShort = v.current_url ? (v.current_url.length > 35 ? v.current_url.substring(0, 35) + '...' : v.current_url) : 'Website Chat';
                        const refShort = v.referrer ? (v.referrer.length > 25 ? v.referrer.substring(0, 25) + '...' : v.referrer) : 'Direct';
                        const activeBadge = v.is_active ? '<span style="color:#10b981; font-weight:700;">● Active</span>' : '<span style="color:#94a3b8;">Idle</span>';
                        const timeAgo = v.seconds_since_active < 60 ? `${v.seconds_since_active}s ago` : `${Math.floor(v.seconds_since_active / 60)}m ago`;

                        return `
                            <tr style="border-bottom:1px solid #f1f5f9;">
                                <td style="padding:8px; font-family:monospace; font-size:11px; color:#475569;">${escapeHtml(sessionShort)}</td>
                                <td style="padding:8px; font-weight:600; color:#1e293b;">${escapeHtml(v.bot_name)}</td>
                                <td style="padding:8px; color:#6366f1;" title="${escapeHtml(v.current_url)}">${escapeHtml(urlShort)}</td>
                                <td style="padding:8px; color:#64748b;">${escapeHtml(refShort)}</td>
                                <td style="padding:8px; color:#64748b;">${timeAgo}</td>
                                <td style="padding:8px;">${activeBadge}</td>
                            </tr>
                        `;
                    }).join('');
                }
            }
        } catch (_) {}
    }
    window.loadLiveVisitors = loadLiveVisitors;

    async function loadAdvancedAnalytics(queryString) {
        const lockedBanner = document.getElementById('advLockedBanner');
        const tableBody = document.getElementById('teamPerformanceTableBody');
        if (!tableBody) return;

        try {
            const res = await fetch(`/api/analytics/advanced.php?${queryString}`);
            if (res.status === 403) {
                if (lockedBanner) lockedBanner.style.display = 'block';
                if (tableBody) tableBody.innerHTML = `<tr><td colspan="5" style="text-align:center; padding:16px; color:#94a3b8;">Team performance tracking requires a Pro or Enterprise plan.</td></tr>`;
                return;
            }
            const json = await res.json();
            if (json.success && json.data) {
                if (lockedBanner) lockedBanner.style.display = 'none';
                const ops = json.data.operational_metrics || {};
                const firstRespEl = document.getElementById('metricAvgFirstResp');
                const resolEl = document.getElementById('metricAvgResolution');
                const breachEl = document.getElementById('metricSlaBreaches');

                if (firstRespEl) firstRespEl.textContent = ops.avg_first_response_formatted || '--';
                if (resolEl) resolEl.textContent = ops.avg_resolution_formatted || '--';
                if (breachEl) breachEl.textContent = ops.sla_breaches_count || 0;

                const team = json.data.team_performance || [];
                if (team.length === 0) {
                    tableBody.innerHTML = `<tr><td colspan="5" style="text-align:center; padding:16px; color:#94a3b8;">No agent conversations recorded in this time range.</td></tr>`;
                } else {
                    tableBody.innerHTML = team.map(m => `
                        <tr style="border-bottom:1px solid #f1f5f9; font-size:13px;">
                            <td style="padding:10px;">
                                <strong>${escapeHtml(m.name)}</strong>
                                <div style="font-size:11px; color:#64748b;">${escapeHtml(m.email)}</div>
                            </td>
                            <td style="padding:10px;"><span class="badge" style="background:#e0e7ff; color:#3730a3; padding:2px 8px; border-radius:12px; font-size:11px;">Agent</span></td>
                            <td style="padding:10px;"><strong>${m.conversations_handled}</strong></td>
                            <td style="padding:10px;">${m.avg_first_response_seconds ? Math.round(m.avg_first_response_seconds) + 's' : '--'}</td>
                            <td style="padding:10px;">${m.avg_resolution_seconds ? Math.round(m.avg_resolution_seconds) + 's' : '--'}</td>
                        </tr>
                    `).join('');
                }
            }
        } catch (e) {
            console.error('Error loading advanced analytics:', e);
        }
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
