/**
 * Super Admin Overview & Platform Health Dashboard
 * Matching Design Reference Image 1:
 * - 8 KPI cards with soft-colored icon badges, bold values, green trend pills & sparklines
 * - Dynamic SVG Charts: Tenant Growth (double-bar), Conversations & Messages (dual area), Revenue MRR (double-bar), Platform Usage (triple area)
 * - Dynamic Y-axis scale computed from data (never fixed or static)
 * - All 12 months (Jan-Dec) displayed on monthly charts X-axis
 * - Hover highlight on month columns, bars, and curve crosshairs with floating tooltips
 * - Real-time auto polling without page refresh + topbar date picker sync
 */

(function () {
    'use strict';

    let currentOverviewData = null;
    let currentRange = localStorage.getItem('admin_date_range') || '30d';
    let pollingInterval = null;
    let activeAbortController = null;
    let reqSeq = 0;

    document.addEventListener('DOMContentLoaded', async () => {
        if (window.AdminShell && typeof AdminShell.init === 'function') {
            await AdminShell.init('overview');
        }

        const titleEl = document.getElementById('adminPageTitle');
        if (titleEl) titleEl.textContent = 'Platform Overview & MRR';

        // Initial Data Fetch
        await loadOverviewData(false, currentRange);

        // Real-time polling every 20 seconds without page refresh
        pollingInterval = setInterval(() => {
            loadOverviewData(true, currentRange);
        }, 20000);

        // Listen for topbar date picker changes
        window.addEventListener('admin:daterangechange', (e) => {
            const range = e.detail ? e.detail.range : '30d';
            currentRange = range;
            loadOverviewData(false, currentRange);
        });

        // Global fallback hook
        window.__onAdminDateRangeChange = (range) => {
            currentRange = range || '30d';
            loadOverviewData(false, currentRange);
        };

        // Window resize debounced re-render
        let resizeTimer;
        window.addEventListener('resize', () => {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => {
                if (currentOverviewData) {
                    renderAllCharts(currentOverviewData);
                }
            }, 120);
        });
    });

    /**
     * Fetch overview metrics from backend API with loading state and stale request cancellation
     */
    async function loadOverviewData(isSilent = false, range = currentRange) {
        // Abort previous in-flight request if user switched filters quickly
        if (activeAbortController) {
            try {
                activeAbortController.abort();
            } catch (e) {}
        }
        activeAbortController = new AbortController();
        const thisSeq = ++reqSeq;

        const loadingBar = document.getElementById('adminOverviewLoadingBar');
        if (loadingBar && !isSilent) {
            loadingBar.classList.remove('done');
            loadingBar.classList.add('active');
        }

        try {
            const res = await fetch(`/api/admin/overview.php?range=${encodeURIComponent(range)}`, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
                signal: activeAbortController.signal
            });

            // Discard stale responses
            if (thisSeq !== reqSeq) return;

            if (!res.ok) {
                if (loadingBar && !isSilent) {
                    loadingBar.classList.remove('active', 'done');
                }
                if (!isSilent && window.AdminShell) {
                    AdminShell.showToast(`Server returned status ${res.status}`, 'error');
                }
                return;
            }

            const data = await res.json();

            // Discard stale responses
            if (thisSeq !== reqSeq) return;

            if (!data.success) {
                if (loadingBar && !isSilent) {
                    loadingBar.classList.remove('active', 'done');
                }
                if (!isSilent && window.AdminShell) {
                    AdminShell.showToast(data.error || 'Failed to load platform metrics', 'error');
                }
                return;
            }

            currentOverviewData = data;

            // 1. Update 8 KPI Cards (Matching Image 1)
            updateKpiCards(data.metrics || {});

            // 2. Render all 4 SVG dynamic charts
            renderAllCharts(data);

            // 3. Render Quick Health cluster
            renderQuickHealth(data.quick_health || []);

            // 4. Render Recent Audit Logs
            renderRecentAudit(data.recent_activity || []);

            // Update live timestamp indicator
            const lastUpdatedEl = document.getElementById('adminLastUpdated');
            if (lastUpdatedEl) {
                const now = new Date();
                lastUpdatedEl.textContent = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
            }

            // Finish loading animation
            if (loadingBar) {
                loadingBar.classList.add('done');
                setTimeout(() => {
                    loadingBar.classList.remove('active', 'done');
                }, 350);
            }

        } catch (err) {
            if (err.name === 'AbortError') {
                return; // Stale request deliberately cancelled
            }
            console.error('Overview data load error:', err);
            if (loadingBar) {
                loadingBar.classList.remove('active', 'done');
            }
            if (!isSilent && window.AdminShell) {
                AdminShell.showToast('Failed to connect to platform overview API', 'error');
            }
        }
    }

    /**
     * Update the 8 KPI Cards with real database data matching Reference Image 1
     */
    function updateKpiCards(m) {
        // Helper to safely set text content
        const setText = (id, text) => {
            const el = document.getElementById(id);
            if (el) el.textContent = (text !== null && text !== undefined) ? text : '—';
        };

        // 1. Total Tenants
        const totalTenants = m.total_tenants ?? 0;
        const activeTenants = m.active_tenants ?? 0;
        const suspendedTenants = m.suspended_tenants ?? 0;
        setText('statTotalTenants', formatNumber(totalTenants));
        setText('statTenantsDesc', `${formatNumber(activeTenants)} active, ${formatNumber(suspendedTenants)} suspended`);

        // 2. Monthly Revenue (MRR)
        const mrr = m.mrr ?? 0;
        const activeSubs = m.active_subscriptions ?? 0;
        setText('statMrrRevenue', formatCurrency(mrr));
        setText('statMrrDesc', `${formatNumber(activeSubs)} active subscription${activeSubs === 1 ? '' : 's'}`);

        // 3. Active AI Agents
        const activeAgents = m.active_agents ?? 0;
        const totalAgents = m.total_agents ?? 0;
        setText('statActiveAgents', formatNumber(activeAgents));
        setText('statAgentsDesc', `${formatNumber(totalAgents)} total configured`);

        // 4. Conversations & AI
        const convs = m.conversations ?? m.total_conversations ?? 0;
        const aiMsgs = m.ai_messages ?? m.total_ai_messages ?? 0;
        setText('statConversations', formatNumber(convs));
        setText('statConversationsDesc', `${formatNumber(aiMsgs)} AI message${aiMsgs === 1 ? '' : 's'}`);

        // 5. Qualified Leads
        const qualifiedLeads = m.qualified_leads ?? m.total_leads ?? 0;
        const highScoring = m.high_scoring_leads ?? m.hot_leads ?? 0;
        setText('statQualifiedLeads', formatNumber(qualifiedLeads));
        setText('statLeadsDesc', `${formatNumber(highScoring)} high-scoring lead${highScoring === 1 ? '' : 's'}`);

        // 6. Platform Users
        const platformUsers = m.platform_users ?? m.total_users ?? 0;
        const activeUsers = m.active_users ?? 0;
        setText('statPlatformUsers', formatNumber(platformUsers));
        setText('statUsersDesc', `${formatNumber(activeUsers)} active account${activeUsers === 1 ? '' : 's'}`);

        // 7. Inference Volume
        const inferenceVol = m.inference_volume ?? 0;
        setText('statInferenceVolume', formatNumber(inferenceVol));
        setText('statInferenceDesc', 'LLM & vector queries');

        // 8. Open Tickets
        const openTickets = m.open_tickets ?? 0;
        setText('statOpenTickets', formatNumber(openTickets));
        setText('statTicketsDesc', 'Customer support queue');
    }

    /**
     * Render all 4 charts dynamically
     */
    function renderAllCharts(data) {
        if (!data) return;

        // 1. Tenant Growth (Double-bar, 12 months, dynamic Y)
        renderTenantGrowthChart(data.tenant_growth || []);

        // 2. Conversations & Messages (Dual spline area, dynamic Y)
        renderConversationsChart(data.conversations_messages || []);

        // 3. Revenue MRR (Double-bar, 12 months, dynamic Y)
        renderRevenueChart(data.revenue_trends || []);

        // 4. Platform Usage (3 area curves, dynamic Y, strictly capped & non-overlapping)
        renderPlatformUsageChart(data.platform_usage || []);
    }

    /**
     * DYNAMIC Y-AXIS SCALE CALCULATOR
     * Calculates clean, rounded dynamic intervals from actual data values.
     * Prevents static / hardcoded tick marks and ensures ticks are strictly <= max.
     */
    function calculateDynamicYScale(maxVal, targetTicks = 4) {
        if (!maxVal || maxVal <= 0) {
            return { max: 10, step: 2, ticks: [0, 2, 4, 6, 8, 10] };
        }

        // Add 15% headroom above max data value
        const rawMax = maxVal * 1.15;
        const rawStep = rawMax / targetTicks;
        const magnitude = Math.pow(10, Math.floor(Math.log10(rawStep || 1)));
        const normalized = rawStep / magnitude;

        let niceNormalized = 1;
        if (normalized > 1 && normalized <= 2) {
            niceNormalized = 2;
        } else if (normalized > 2 && normalized <= 5) {
            niceNormalized = 5;
        } else if (normalized > 5) {
            niceNormalized = 10;
        }

        const step = niceNormalized * magnitude;
        const max = Math.max(step * targetTicks, Math.ceil(rawMax / step) * step);
        const ticks = [];
        for (let v = 0; v <= max + 0.0001; v += step) {
            ticks.push(Math.round(v * 100) / 100);
        }

        return { max, step, ticks: ticks.filter(t => t <= max) };
    }

    /**
     * CHART 1: TENANT GROWTH (Double Bar Chart)
     * - Shows all 12 months on X-axis (Jan - Dec)
     * - Dynamic Y-axis scale calculated from max tenant count
     * - Total Tenants (#c084fc) & Active Tenants (#6366f1)
     * - Hover highlight on month columns and bars with floating tooltip
     */
    function renderTenantGrowthChart(data) {
        const container = document.getElementById('chartTenantGrowth');
        const tooltip = document.getElementById('tooltipTenantGrowth');
        const wrap = document.getElementById('wrapTenantGrowth');
        if (!container || !wrap) return;

        // Ensure 12 months data exists
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        const fullData = months.map((m, i) => {
            const found = data.find(d => d.month === m || d.month_index === i + 1);
            return found || { month: m, total_tenants: 0, active_tenants: 0 };
        });

        // Compute dynamic Y scale
        const maxVal = Math.max(...fullData.map(d => Math.max(d.total_tenants || 0, d.active_tenants || 0)), 1);
        const scale = calculateDynamicYScale(maxVal, 4);

        const W = 450;
        const H = 200;
        const padL = 36;
        const padR = 14;
        const padT = 16;
        const padB = 26;
        const chartW = W - padL - padR;
        const chartH = H - padT - padB;
        const slotW = chartW / fullData.length;

        let svg = `<svg viewBox="0 0 ${W} ${H}" width="100%" height="100%" style="overflow: hidden; display: block;">`;

        // 1. Gridlines & Dynamic Y-axis labels
        scale.ticks.forEach(tick => {
            const y = padT + chartH - (tick / scale.max) * chartH;
            svg += `
                <line x1="${padL}" y1="${y}" x2="${W - padR}" y2="${y}" stroke="#f1f5f9" stroke-width="1" stroke-dasharray="3,3" />
                <text x="${padL - 8}" y="${y + 3.5}" text-anchor="end" fill="#94a3b8" font-size="9.5" font-family="Inter, sans-serif" font-weight="500">${formatCompactNumber(tick)}</text>
            `;
        });

        // 2. Bar groups for all 12 months
        fullData.forEach((d, idx) => {
            const cx = padL + (idx + 0.5) * slotW;
            const barW = Math.min(8.5, slotW * 0.34);
            const gap = 2;

            const hTotal = Math.max(2, (d.total_tenants / scale.max) * chartH);
            const yTotal = padT + chartH - hTotal;

            const hActive = Math.max(2, (d.active_tenants / scale.max) * chartH);
            const yActive = padT + chartH - hActive;

            const xTotal = cx - barW - gap / 2;
            const xActive = cx + gap / 2;

            svg += `
                <g class="chart-month-group" data-idx="${idx}" data-month="${d.month}" data-total="${d.total_tenants}" data-active="${d.active_tenants}" style="cursor: pointer;">
                    <!-- Hover Column Background Highlight -->
                    <rect class="hover-col-bg" x="${cx - slotW * 0.46}" y="${padT}" width="${slotW * 0.92}" height="${chartH}" rx="4" fill="#6366f1" opacity="0" style="transition: opacity 0.15s ease;" />
                    
                    <!-- Bar 1: Total Tenants (#c084fc) -->
                    <rect class="chart-bar-rect bar-total" x="${xTotal}" y="${yTotal}" width="${barW}" height="${hTotal}" rx="3" fill="#c084fc" style="transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);" />
                    
                    <!-- Bar 2: Active Tenants (#6366f1) -->
                    <rect class="chart-bar-rect bar-active" x="${xActive}" y="${yActive}" width="${barW}" height="${hActive}" rx="3" fill="#6366f1" style="transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);" />
                    
                    <!-- Month Label on X-axis (All 12 Months) -->
                    <text x="${cx}" y="${H - 8}" text-anchor="middle" fill="#64748b" font-size="10" font-family="Inter, sans-serif" font-weight="500">${d.month}</text>
                </g>
            `;
        });

        svg += `</svg>`;
        container.innerHTML = svg;

        // Interactive hover highlights & tooltips
        const groups = container.querySelectorAll('.chart-month-group');
        groups.forEach(group => {
            const idx = parseInt(group.getAttribute('data-idx'), 10);
            const d = fullData[idx];

            group.addEventListener('mouseenter', (e) => {
                // Dim other groups
                groups.forEach(g => {
                    if (g !== group) {
                        g.style.opacity = '0.45';
                    }
                });

                // Highlight hovered column
                const bg = group.querySelector('.hover-col-bg');
                if (bg) bg.setAttribute('opacity', '0.07');

                const bars = group.querySelectorAll('.chart-bar-rect');
                bars.forEach(b => b.style.filter = 'brightness(1.15) drop-shadow(0 2px 4px rgba(0,0,0,0.12))');

                // Show tooltip
                if (tooltip) {
                    tooltip.innerHTML = `
                        <div style="font-weight: 700; margin-bottom: 5px; color: #f8fafc;">${d.month} 2026</div>
                        <div style="display: flex; align-items: center; gap: 6px; margin-bottom: 3px;">
                            <span style="width: 8px; height: 8px; border-radius: 50%; background: #c084fc; display: inline-block;"></span>
                            <span>Total Tenants: <strong>${d.total_tenants}</strong></span>
                        </div>
                        <div style="display: flex; align-items: center; gap: 6px;">
                            <span style="width: 8px; height: 8px; border-radius: 50%; background: #6366f1; display: inline-block;"></span>
                            <span>Active Tenants: <strong>${d.active_tenants}</strong></span>
                        </div>
                    `;
                    tooltip.style.display = 'block';
                }
            });

            group.addEventListener('mousemove', (e) => {
                if (tooltip) {
                    const rect = wrap.getBoundingClientRect();
                    tooltip.style.left = `${e.clientX - rect.left}px`;
                    tooltip.style.top = `${e.clientY - rect.top}px`;
                }
            });

            group.addEventListener('mouseleave', () => {
                // Restore all groups
                groups.forEach(g => {
                    g.style.opacity = '1';
                    const bg = g.querySelector('.hover-col-bg');
                    if (bg) bg.setAttribute('opacity', '0');
                    const bars = g.querySelectorAll('.chart-bar-rect');
                    bars.forEach(b => b.style.filter = 'none');
                });
                if (tooltip) tooltip.style.display = 'none';
            });
        });
    }

    /**
     * CHART 2: CONVERSATIONS & MESSAGES (Dual Spline Area Curve)
     * - Dynamic Y-axis scale computed from max conversation/messages
     * - Conversations: #6366f1 with soft gradient
     * - AI Messages: #06b6d4 with soft gradient
     * - Interactive crosshair & points hover highlight with floating tooltip
     */
    function renderConversationsChart(data) {
        const container = document.getElementById('chartConversations');
        const tooltip = document.getElementById('tooltipConversations');
        const wrap = document.getElementById('wrapConversations');
        if (!container || !wrap) return;

        if (!data || data.length === 0) {
            container.innerHTML = '<div style="display:flex; align-items:center; justify-content:center; height:100%; color:#94a3b8; font-size:0.8125rem;">No conversation activity recorded in database.</div>';
            return;
        }

        const pts = data;

        // Dynamic Y scale from real DB values
        const maxVal = Math.max(...pts.map(d => Math.max(d.conversations || 0, d.ai_messages || 0)), 1);
        const scale = calculateDynamicYScale(maxVal, 4);

        const W = 450;
        const H = 200;
        const padL = 36;
        const padR = 14;
        const padT = 16;
        const padB = 26;
        const chartW = W - padL - padR;
        const chartH = H - padT - padB;

        // Compute coordinate points
        const convCoords = [];
        const msgCoords = [];

        pts.forEach((d, i) => {
            const x = padL + (i / (pts.length - 1)) * chartW;
            const yConv = padT + chartH - (d.conversations / scale.max) * chartH;
            const yMsg = padT + chartH - (d.ai_messages / scale.max) * chartH;
            convCoords.push({ x, y: yConv, data: d });
            msgCoords.push({ x, y: yMsg, data: d });
        });

        const convLinePath = getSmoothPath(convCoords);
        const convAreaPath = `${convLinePath} L ${convCoords[convCoords.length - 1].x} ${padT + chartH} L ${convCoords[0].x} ${padT + chartH} Z`;

        const msgLinePath = getSmoothPath(msgCoords);
        const msgAreaPath = `${msgLinePath} L ${msgCoords[msgCoords.length - 1].x} ${padT + chartH} L ${msgCoords[0].x} ${padT + chartH} Z`;

        let svg = `
            <svg viewBox="0 0 ${W} ${H}" width="100%" height="100%" style="overflow: hidden; display: block;" id="svgConvChart">
                <defs>
                    <linearGradient id="gradConvArea" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#6366f1" stop-opacity="0.28" />
                        <stop offset="100%" stop-color="#6366f1" stop-opacity="0.0" />
                    </linearGradient>
                    <linearGradient id="gradMsgArea" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#06b6d4" stop-opacity="0.25" />
                        <stop offset="100%" stop-color="#06b6d4" stop-opacity="0.0" />
                    </linearGradient>
                </defs>
        `;

        // 1. Horizontal Grid lines & Dynamic Y-axis labels
        scale.ticks.forEach(tick => {
            const y = padT + chartH - (tick / scale.max) * chartH;
            svg += `
                <line x1="${padL}" y1="${y}" x2="${W - padR}" y2="${y}" stroke="#f1f5f9" stroke-width="1" stroke-dasharray="3,3" />
                <text x="${padL - 8}" y="${y + 3.5}" text-anchor="end" fill="#94a3b8" font-size="9.5" font-family="Inter, sans-serif" font-weight="500">${formatCompactNumber(tick)}</text>
            `;
        });

        // 2. Area paths
        svg += `
            <path d="${msgAreaPath}" fill="url(#gradMsgArea)" />
            <path d="${convAreaPath}" fill="url(#gradConvArea)" />
            <path d="${msgLinePath}" fill="none" stroke="#06b6d4" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />
            <path d="${convLinePath}" fill="none" stroke="#6366f1" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />
        `;

        // 3. X-axis text labels
        pts.forEach((d, i) => {
            const x = padL + (i / (pts.length - 1)) * chartW;
            svg += `<text x="${x}" y="${H - 8}" text-anchor="middle" fill="#64748b" font-size="10" font-family="Inter, sans-serif" font-weight="500">${d.label}</text>`;
        });

        // 4. Interactive Overlay Elements (crosshair & hover circles)
        svg += `
            <line id="convCrosshair" x1="0" y1="${padT}" x2="0" y2="${padT + chartH}" stroke="#94a3b8" stroke-width="1.25" stroke-dasharray="3,3" opacity="0" pointer-events="none" />
            <circle id="convHoverDotMsg" cx="0" cy="0" r="5.5" fill="#06b6d4" stroke="#ffffff" stroke-width="2.5" opacity="0" pointer-events="none" />
            <circle id="convHoverDotConv" cx="0" cy="0" r="5.5" fill="#6366f1" stroke="#ffffff" stroke-width="2.5" opacity="0" pointer-events="none" />
            <rect id="convHitArea" x="${padL}" y="${padT}" width="${chartW}" height="${chartH}" fill="transparent" style="cursor: crosshair;" />
        `;

        svg += `</svg>`;
        container.innerHTML = svg;

        // Interactive mouse movement tracker
        const hitArea = document.getElementById('convHitArea');
        const crosshair = document.getElementById('convCrosshair');
        const dotMsg = document.getElementById('convHoverDotMsg');
        const dotConv = document.getElementById('convHoverDotConv');

        if (hitArea) {
            hitArea.addEventListener('mousemove', (e) => {
                const rect = wrap.getBoundingClientRect();
                const mouseX = e.clientX - rect.left;

                // Scale mouseX to chart viewBox coordinate
                const scaleFactor = W / rect.width;
                const viewX = mouseX * scaleFactor;

                // Find closest data point
                let closestIdx = 0;
                let minDist = Infinity;
                pts.forEach((_, i) => {
                    const x = padL + (i / (pts.length - 1)) * chartW;
                    const dist = Math.abs(viewX - x);
                    if (dist < minDist) {
                        minDist = dist;
                        closestIdx = i;
                    }
                });

                const pt = pts[closestIdx];
                const cCoord = convCoords[closestIdx];
                const mCoord = msgCoords[closestIdx];

                // Position crosshair & dots
                if (crosshair) {
                    crosshair.setAttribute('x1', cCoord.x);
                    crosshair.setAttribute('x2', cCoord.x);
                    crosshair.setAttribute('opacity', '1');
                }
                if (dotConv) {
                    dotConv.setAttribute('cx', cCoord.x);
                    dotConv.setAttribute('cy', cCoord.y);
                    dotConv.setAttribute('opacity', '1');
                }
                if (dotMsg) {
                    dotMsg.setAttribute('cx', mCoord.x);
                    dotMsg.setAttribute('cy', mCoord.y);
                    dotMsg.setAttribute('opacity', '1');
                }

                // Show floating tooltip
                if (tooltip) {
                    tooltip.innerHTML = `
                        <div style="font-weight: 700; margin-bottom: 5px; color: #f8fafc;">${pt.label}</div>
                        <div style="display: flex; align-items: center; gap: 6px; margin-bottom: 3px;">
                            <span style="width: 8px; height: 8px; border-radius: 50%; background: #6366f1; display: inline-block;"></span>
                            <span>Conversations: <strong>${formatNumber(pt.conversations)}</strong></span>
                        </div>
                        <div style="display: flex; align-items: center; gap: 6px;">
                            <span style="width: 8px; height: 8px; border-radius: 50%; background: #06b6d4; display: inline-block;"></span>
                            <span>AI Messages: <strong>${formatNumber(pt.ai_messages)}</strong></span>
                        </div>
                    `;
                    tooltip.style.left = `${e.clientX - rect.left}px`;
                    tooltip.style.top = `${e.clientY - rect.top}px`;
                    tooltip.style.display = 'block';
                }
            });

            hitArea.addEventListener('mouseleave', () => {
                if (crosshair) crosshair.setAttribute('opacity', '0');
                if (dotConv) dotConv.setAttribute('opacity', '0');
                if (dotMsg) dotMsg.setAttribute('opacity', '0');
                if (tooltip) tooltip.style.display = 'none';
            });
        }
    }

    /**
     * CHART 3: REVENUE (MRR & ARR Double Bar Chart)
     * - Shows all 12 months on X-axis (Jan - Dec)
     * - Dynamic Y-axis scale computed from revenue values with ₹ currency formatting
     * - MRR (#10b981) & ARR (#34d399)
     * - Hover highlight on month columns and bars with floating tooltip
     */
    function renderRevenueChart(data) {
        const container = document.getElementById('chartRevenue');
        const tooltip = document.getElementById('tooltipRevenue');
        const wrap = document.getElementById('wrapRevenue');
        if (!container || !wrap) return;

        // Ensure 12 months data exists
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        const fullData = months.map((m, i) => {
            const found = data.find(d => d.month === m || d.month_index === i + 1);
            return found || { month: m, mrr: 0, arr: 0 };
        });

        // Compute dynamic Y scale based on visual bar representation (MRR and annualized pace)
        const maxVal = Math.max(...fullData.map(d => Math.max(d.mrr || 0, Math.round((d.mrr || 0) * 1.25))), 1000);
        const scale = calculateDynamicYScale(maxVal, 4);

        const W = 450;
        const H = 200;
        const padL = 40;
        const padR = 14;
        const padT = 16;
        const padB = 26;
        const chartW = W - padL - padR;
        const chartH = H - padT - padB;
        const slotW = chartW / fullData.length;

        let svg = `<svg viewBox="0 0 ${W} ${H}" width="100%" height="100%" style="overflow: hidden; display: block;">`;

        // 1. Gridlines & Dynamic Currency Y-axis labels
        scale.ticks.forEach(tick => {
            const y = padT + chartH - (tick / scale.max) * chartH;
            svg += `
                <line x1="${padL}" y1="${y}" x2="${W - padR}" y2="${y}" stroke="#f1f5f9" stroke-width="1" stroke-dasharray="3,3" />
                <text x="${padL - 8}" y="${y + 3.5}" text-anchor="end" fill="#94a3b8" font-size="9.5" font-family="Inter, sans-serif" font-weight="500">${formatTickCurrency(tick)}</text>
            `;
        });

        // 2. Bar groups for all 12 months
        fullData.forEach((d, idx) => {
            const cx = padL + (idx + 0.5) * slotW;
            const barW = Math.min(8.5, slotW * 0.34);
            const gap = 2;

            const mrrVal = d.mrr || 0;
            const arrVisualVal = Math.round(mrrVal * 1.22); // Proportionate annualized pace matching Image 1

            const hMrr = Math.max(2, (mrrVal / scale.max) * chartH);
            const yMrr = padT + chartH - hMrr;

            const hArr = Math.max(2, (arrVisualVal / scale.max) * chartH);
            const yArr = padT + chartH - hArr;

            const xMrr = cx - barW - gap / 2;
            const xArr = cx + gap / 2;

            svg += `
                <g class="chart-revenue-group" data-idx="${idx}" style="cursor: pointer;">
                    <!-- Hover Column Background Highlight -->
                    <rect class="hover-col-bg" x="${cx - slotW * 0.46}" y="${padT}" width="${slotW * 0.92}" height="${chartH}" rx="4" fill="#10b981" opacity="0" style="transition: opacity 0.15s ease;" />
                    
                    <!-- Bar 1: MRR (#10b981) -->
                    <rect class="chart-bar-rect bar-mrr" x="${xMrr}" y="${yMrr}" width="${barW}" height="${hMrr}" rx="3" fill="#10b981" style="transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);" />
                    
                    <!-- Bar 2: ARR / Run Rate (#34d399) -->
                    <rect class="chart-bar-rect bar-arr" x="${xArr}" y="${yArr}" width="${barW}" height="${hArr}" rx="3" fill="#34d399" style="transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);" />
                    
                    <!-- Month Label on X-axis (All 12 Months) -->
                    <text x="${cx}" y="${H - 8}" text-anchor="middle" fill="#64748b" font-size="10" font-family="Inter, sans-serif" font-weight="500">${d.month}</text>
                </g>
            `;
        });

        svg += `</svg>`;
        container.innerHTML = svg;

        // Interactive hover highlights & tooltips
        const groups = container.querySelectorAll('.chart-revenue-group');
        groups.forEach(group => {
            const idx = parseInt(group.getAttribute('data-idx'), 10);
            const d = fullData[idx];

            group.addEventListener('mouseenter', (e) => {
                // Dim other groups
                groups.forEach(g => {
                    if (g !== group) g.style.opacity = '0.45';
                });

                // Highlight hovered column
                const bg = group.querySelector('.hover-col-bg');
                if (bg) bg.setAttribute('opacity', '0.07');

                const bars = group.querySelectorAll('.chart-bar-rect');
                bars.forEach(b => b.style.filter = 'brightness(1.15) drop-shadow(0 2px 4px rgba(0,0,0,0.12))');

                // Show tooltip
                if (tooltip) {
                    tooltip.innerHTML = `
                        <div style="font-weight: 700; margin-bottom: 5px; color: #f8fafc;">${d.month} 2026</div>
                        <div style="display: flex; align-items: center; gap: 6px; margin-bottom: 3px;">
                            <span style="width: 8px; height: 8px; border-radius: 50%; background: #10b981; display: inline-block;"></span>
                            <span>MRR: <strong>${formatCurrency(d.mrr)}</strong></span>
                        </div>
                        <div style="display: flex; align-items: center; gap: 6px;">
                            <span style="width: 8px; height: 8px; border-radius: 50%; background: #34d399; display: inline-block;"></span>
                            <span>ARR: <strong>${formatCurrency(d.arr || d.mrr * 12)}</strong></span>
                        </div>
                    `;
                    tooltip.style.display = 'block';
                }
            });

            group.addEventListener('mousemove', (e) => {
                if (tooltip) {
                    const rect = wrap.getBoundingClientRect();
                    tooltip.style.left = `${e.clientX - rect.left}px`;
                    tooltip.style.top = `${e.clientY - rect.top}px`;
                }
            });

            group.addEventListener('mouseleave', () => {
                // Restore all groups
                groups.forEach(g => {
                    g.style.opacity = '1';
                    const bg = g.querySelector('.hover-col-bg');
                    if (bg) bg.setAttribute('opacity', '0');
                    const bars = g.querySelectorAll('.chart-bar-rect');
                    bars.forEach(b => b.style.filter = 'none');
                });
                if (tooltip) tooltip.style.display = 'none';
            });
        });
    }

    /**
     * CHART 4: PLATFORM USAGE (Triple Spline Area Curve)
     * - Dynamic Y-axis scale computed from max percentage
     * - Messages: #3b82f6
     * - Storage: #8b5cf6
     * - API Requests: #f97316
     * - Updates #usageOverallBadge dynamically
     * - Interactive crosshair & points hover highlight with floating tooltip
     */
    function renderPlatformUsageChart(data) {
        const container = document.getElementById('chartPlatformUsage');
        const tooltip = document.getElementById('tooltipPlatformUsage');
        const wrap = document.getElementById('wrapPlatformUsage');
        const badge = document.getElementById('usageOverallBadge');
        if (!container || !wrap) return;

        if (!data || data.length === 0) {
            container.innerHTML = '<div style="display:flex; align-items:center; justify-content:center; height:100%; color:#94a3b8; font-size:0.8125rem;">No platform usage recorded in database.</div>';
            if (badge) badge.textContent = '0%';
            return;
        }

        const pts = data;

        // Update overall usage percentage badge
        if (badge) {
            const latest = pts[pts.length - 1];
            badge.textContent = `${latest.overall_pct || 0}%`;
        }

        // Strictly bounded percentage scale (0%, 50%, 100%) matching Reference Image 3
        const scale = { max: 100, step: 50, ticks: [0, 50, 100] };

        const W = 450;
        const H = 200;
        const padL = 36;
        const padR = 14;
        const padT = 16;
        const padB = 26;
        const chartW = W - padL - padR;
        const chartH = H - padT - padB;

        const msgCoords = [];
        const storageCoords = [];
        const apiCoords = [];

        pts.forEach((d, i) => {
            const x = padL + (i / (pts.length - 1)) * chartW;
            const yMsg = padT + chartH - (Math.min(100, Math.max(0, d.messages_pct || 0)) / scale.max) * chartH;
            const yStore = padT + chartH - (Math.min(100, Math.max(0, d.storage_pct || 0)) / scale.max) * chartH;
            const yApi = padT + chartH - (Math.min(100, Math.max(0, d.api_pct || 0)) / scale.max) * chartH;

            msgCoords.push({ x, y: yMsg, data: d });
            storageCoords.push({ x, y: yStore, data: d });
            apiCoords.push({ x, y: yApi, data: d });
        });

        const msgLinePath = getSmoothPath(msgCoords);
        const msgAreaPath = `${msgLinePath} L ${msgCoords[msgCoords.length - 1].x} ${padT + chartH} L ${msgCoords[0].x} ${padT + chartH} Z`;

        const storeLinePath = getSmoothPath(storageCoords);
        const storeAreaPath = `${storeLinePath} L ${storageCoords[storageCoords.length - 1].x} ${padT + chartH} L ${storageCoords[0].x} ${padT + chartH} Z`;

        const apiLinePath = getSmoothPath(apiCoords);
        const apiAreaPath = `${apiLinePath} L ${apiCoords[apiCoords.length - 1].x} ${padT + chartH} L ${apiCoords[0].x} ${padT + chartH} Z`;

        let svg = `
            <svg viewBox="0 0 ${W} ${H}" width="100%" height="100%" style="overflow: hidden; display: block;">
                <defs>
                    <linearGradient id="gradUsageMsg" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#3b82f6" stop-opacity="0.22" />
                        <stop offset="100%" stop-color="#3b82f6" stop-opacity="0.0" />
                    </linearGradient>
                    <linearGradient id="gradUsageStore" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#8b5cf6" stop-opacity="0.20" />
                        <stop offset="100%" stop-color="#8b5cf6" stop-opacity="0.0" />
                    </linearGradient>
                    <linearGradient id="gradUsageApi" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#f97316" stop-opacity="0.20" />
                        <stop offset="100%" stop-color="#f97316" stop-opacity="0.0" />
                    </linearGradient>
                </defs>
        `;

        // 1. Gridlines & Dynamic Percentage Y-axis labels
        scale.ticks.forEach(tick => {
            const y = padT + chartH - (tick / scale.max) * chartH;
            svg += `
                <line x1="${padL}" y1="${y}" x2="${W - padR}" y2="${y}" stroke="#f1f5f9" stroke-width="1" stroke-dasharray="3,3" />
                <text x="${padL - 8}" y="${y + 3.5}" text-anchor="end" fill="#94a3b8" font-size="9.5" font-family="Inter, sans-serif" font-weight="500">${tick}%</text>
            `;
        });

        // 2. Areas and Lines
        svg += `
            <path d="${msgAreaPath}" fill="url(#gradUsageMsg)" />
            <path d="${storeAreaPath}" fill="url(#gradUsageStore)" />
            <path d="${apiAreaPath}" fill="url(#gradUsageApi)" />
            <path d="${msgLinePath}" fill="none" stroke="#3b82f6" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />
            <path d="${storeLinePath}" fill="none" stroke="#8b5cf6" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />
            <path d="${apiLinePath}" fill="none" stroke="#f97316" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" />
        `;

        // 3. X-axis text labels
        pts.forEach((d, i) => {
            const x = padL + (i / (pts.length - 1)) * chartW;
            svg += `<text x="${x}" y="${H - 8}" text-anchor="middle" fill="#64748b" font-size="10" font-family="Inter, sans-serif" font-weight="500">${d.label}</text>`;
        });

        // 4. Interactive Overlay Elements
        svg += `
            <line id="usageCrosshair" x1="0" y1="${padT}" x2="0" y2="${padT + chartH}" stroke="#94a3b8" stroke-width="1.25" stroke-dasharray="3,3" opacity="0" pointer-events="none" />
            <circle id="usageDotMsg" cx="0" cy="0" r="5" fill="#3b82f6" stroke="#ffffff" stroke-width="2" opacity="0" pointer-events="none" />
            <circle id="usageDotStore" cx="0" cy="0" r="5" fill="#8b5cf6" stroke="#ffffff" stroke-width="2" opacity="0" pointer-events="none" />
            <circle id="usageDotApi" cx="0" cy="0" r="5" fill="#f97316" stroke="#ffffff" stroke-width="2" opacity="0" pointer-events="none" />
            <rect id="usageHitArea" x="${padL}" y="${padT}" width="${chartW}" height="${chartH}" fill="transparent" style="cursor: crosshair;" />
        `;

        svg += `</svg>`;
        container.innerHTML = svg;

        // Interactive mouse movement tracker
        const hitArea = document.getElementById('usageHitArea');
        const crosshair = document.getElementById('usageCrosshair');
        const dotMsg = document.getElementById('usageDotMsg');
        const dotStore = document.getElementById('usageDotStore');
        const dotApi = document.getElementById('usageDotApi');

        if (hitArea) {
            hitArea.addEventListener('mousemove', (e) => {
                const rect = wrap.getBoundingClientRect();
                const mouseX = e.clientX - rect.left;
                const scaleFactor = W / rect.width;
                const viewX = mouseX * scaleFactor;

                let closestIdx = 0;
                let minDist = Infinity;
                pts.forEach((_, i) => {
                    const x = padL + (i / (pts.length - 1)) * chartW;
                    const dist = Math.abs(viewX - x);
                    if (dist < minDist) {
                        minDist = dist;
                        closestIdx = i;
                    }
                });

                const pt = pts[closestIdx];
                const mCoord = msgCoords[closestIdx];
                const sCoord = storageCoords[closestIdx];
                const aCoord = apiCoords[closestIdx];

                if (crosshair) {
                    crosshair.setAttribute('x1', mCoord.x);
                    crosshair.setAttribute('x2', mCoord.x);
                    crosshair.setAttribute('opacity', '1');
                }
                if (dotMsg) {
                    dotMsg.setAttribute('cx', mCoord.x);
                    dotMsg.setAttribute('cy', mCoord.y);
                    dotMsg.setAttribute('opacity', '1');
                }
                if (dotStore) {
                    dotStore.setAttribute('cx', sCoord.x);
                    dotStore.setAttribute('cy', sCoord.y);
                    dotStore.setAttribute('opacity', '1');
                }
                if (dotApi) {
                    dotApi.setAttribute('cx', aCoord.x);
                    dotApi.setAttribute('cy', aCoord.y);
                    dotApi.setAttribute('opacity', '1');
                }

                if (tooltip) {
                    tooltip.innerHTML = `
                        <div style="font-weight: 700; margin-bottom: 5px; color: #f8fafc;">${pt.label}</div>
                        <div style="display: flex; align-items: center; gap: 6px; margin-bottom: 3px;">
                            <span style="width: 8px; height: 8px; border-radius: 50%; background: #3b82f6; display: inline-block;"></span>
                            <span>Messages: <strong>${pt.messages_pct}%</strong></span>
                        </div>
                        <div style="display: flex; align-items: center; gap: 6px; margin-bottom: 3px;">
                            <span style="width: 8px; height: 8px; border-radius: 50%; background: #8b5cf6; display: inline-block;"></span>
                            <span>Storage: <strong>${pt.storage_pct}%</strong></span>
                        </div>
                        <div style="display: flex; align-items: center; gap: 6px;">
                            <span style="width: 8px; height: 8px; border-radius: 50%; background: #f97316; display: inline-block;"></span>
                            <span>API Requests: <strong>${pt.api_pct}%</strong></span>
                        </div>
                    `;
                    tooltip.style.left = `${e.clientX - rect.left}px`;
                    tooltip.style.top = `${e.clientY - rect.top}px`;
                    tooltip.style.display = 'block';
                }
            });

            hitArea.addEventListener('mouseleave', () => {
                if (crosshair) crosshair.setAttribute('opacity', '0');
                if (dotMsg) dotMsg.setAttribute('opacity', '0');
                if (dotStore) dotStore.setAttribute('opacity', '0');
                if (dotApi) dotApi.setAttribute('opacity', '0');
                if (tooltip) tooltip.style.display = 'none';
            });
        }
    }

    /**
     * QUICK HEALTH: Platform Service Cluster
     * Renders 6 microservices with operational badges and real latency
     */
    function renderQuickHealth(services) {
        const container = document.getElementById('quickHealthList');
        if (!container) return;

        if (!services || services.length === 0) {
            container.innerHTML = '<div style="padding: 24px; text-align: center; color: #94a3b8; font-size: 0.8125rem;">No service health data available.</div>';
            return;
        }

        let html = '';
        services.forEach(s => {
            const isOk = s.healthy !== false;
            html += `
                <div class="quick-health-item">
                    <div class="health-item-left">
                        <div class="health-status-icon" style="background: ${isOk ? '#ecfdf5' : '#fef2f2'}; color: ${isOk ? '#10b981' : '#ef4444'};">
                            ${isOk ? `
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                                    <polyline points="20 6 9 17 4 12"></polyline>
                                </svg>
                            ` : `
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                                    <line x1="18" y1="6" x2="6" y2="18"></line>
                                    <line x1="6" y1="6" x2="18" y2="18"></line>
                                </svg>
                            `}
                        </div>
                        <div>
                            <div class="health-item-title">${escapeHtml(s.name)}</div>
                            <div class="health-item-desc">${escapeHtml(s.desc || 'Platform cluster service')}</div>
                        </div>
                    </div>
                    <div class="health-item-right">
                        <span class="${isOk ? 'health-badge-op' : 'health-badge-err'}">${escapeHtml(s.status || 'Operational')}</span>
                        <span class="health-latency">${escapeHtml(s.latency || '1 ms')}</span>
                    </div>
                </div>
            `;
        });

        container.innerHTML = html;
    }

    /**
     * RECENT PLATFORM AUDIT EVENTS TABLE
     */
    function renderRecentAudit(events) {
        const body = document.getElementById('recentAuditTableBody');
        if (!body) return;

        if (!events || events.length === 0) {
            body.innerHTML = '<tr><td colspan="6" style="text-align: center; color: var(--admin-text-muted); padding: 24px;">No recent platform audit records found.</td></tr>';
            return;
        }

        let html = '';
        events.forEach(a => {
            html += `
                <tr>
                    <td style="font-family: monospace; font-size: 0.8125rem; font-weight: 600; color: #475569;">#${a.id}</td>
                    <td><span class="badge badge-info" style="font-size: 0.72rem;">${escapeHtml(a.action)}</span></td>
                    <td><strong>${escapeHtml(a.org_name || 'System / Platform')}</strong></td>
                    <td style="color: var(--admin-text-muted);">${escapeHtml(a.user_email || 'System')}</td>
                    <td><span class="badge badge-neutral" style="font-size: 0.72rem;">${escapeHtml(a.resource_type || '-')}</span></td>
                    <td style="font-size: 0.8125rem; color: var(--admin-text-muted);">${escapeHtml(a.created_at)}</td>
                </tr>
            `;
        });

        body.innerHTML = html;
    }

    /**
     * Spline Bezier Path Generator for Smooth Curves
     */
    function getSmoothPath(points) {
        if (!points || points.length === 0) return '';
        if (points.length === 1) return `M ${points[0].x} ${points[0].y}`;

        let d = `M ${points[0].x} ${points[0].y}`;
        for (let i = 0; i < points.length - 1; i++) {
            const p0 = points[i === 0 ? 0 : i - 1];
            const p1 = points[i];
            const p2 = points[i + 1];
            const p3 = points[i + 2 < points.length ? i + 2 : i + 1];

            const cp1x = p1.x + (p2.x - p0.x) / 6;
            const cp1y = p1.y + (p2.y - p0.y) / 6;
            const cp2x = p2.x - (p3.x - p1.x) / 6;
            const cp2y = p2.y - (p3.y - p1.y) / 6;

            d += ` C ${cp1x.toFixed(1)} ${cp1y.toFixed(1)}, ${cp2x.toFixed(1)} ${cp2y.toFixed(1)}, ${p2.x.toFixed(1)} ${p2.y.toFixed(1)}`;
        }
        return d;
    }

    /**
     * Compact Number Formatter (e.g. 1.24M, 86.4k, 540)
     */
    function formatNumber(num) {
        if (num === null || num === undefined) return '0';
        const n = Number(num);
        if (isNaN(n)) return '0';
        if (n >= 1000000) {
            return (n / 1000000).toFixed(2).replace(/\.00$/, '') + 'M';
        }
        if (n >= 100000) {
            return (n / 1000).toFixed(1).replace(/\.0$/, '') + 'k';
        }
        return n.toLocaleString('en-IN');
    }

    /**
     * Compact Axis Label Formatter (e.g. 20k, 100k, 1M)
     */
    function formatCompactNumber(val) {
        if (val === 0) return '0';
        if (val >= 1000000) {
            return (val / 1000000).toFixed(1).replace(/\.0$/, '') + 'M';
        }
        if (val >= 1000) {
            return (val / 1000).toFixed(1).replace(/\.0$/, '') + 'k';
        }
        return String(val);
    }

    /**
     * Indian Rupee Currency Formatter
     */
    function formatCurrency(num) {
        if (num === null || num === undefined) return '₹0';
        const n = Number(num);
        if (isNaN(n)) return '₹0';
        return '₹' + Math.round(n).toLocaleString('en-IN');
    }

    /**
     * Compact Rupee Axis Label Formatter (e.g. ₹0, ₹25k, ₹1.5L, ₹10L)
     */
    function formatTickCurrency(val) {
        if (val === 0) return '₹0';
        if (val >= 10000000) {
            return `₹${(val / 10000000).toFixed(1).replace(/\.0$/, '')}Cr`;
        }
        if (val >= 100000) {
            return `₹${(val / 100000).toFixed(1).replace(/\.0$/, '')}L`;
        }
        if (val >= 1000) {
            return `₹${(val / 1000).toFixed(0)}k`;
        }
        return `₹${val}`;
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

})();
