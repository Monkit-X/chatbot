(() => {
    'use strict';

    // DOM Elements (re-queried after topbar mount)
    let userNameEl = document.getElementById('userName');
    let userRoleEl = document.getElementById('userRole');
    let userAvatarEl = document.getElementById('userAvatar');
    let logoutButton = document.getElementById('logoutButton');

    // Date Range Controls
    let datePickerBtn = document.getElementById('datePickerBtn');
    let datePickerDropdown = document.getElementById('datePickerDropdown');
    let dateRangeTextEl = document.getElementById('dateRangeText');

    // Chart Range Selects
    const convosRangeSelect = document.getElementById('convosRangeSelect');
    const leadsRangeSelect = document.getElementById('leadsRangeSelect');

    // KPI Elements
    const kpiConvosEl = document.getElementById('kpiConversations');
    const kpiConvosTrendEl = document.getElementById('kpiConversationsTrend');
    const kpiLeadsEl = document.getElementById('kpiLeads');
    const kpiLeadsTrendEl = document.getElementById('kpiLeadsTrend');
    const kpiAiMsgsEl = document.getElementById('kpiAiMessages');
    const kpiAiMsgsTrendEl = document.getElementById('kpiAiMessagesTrend');
    const kpiResolutionEl = document.getElementById('kpiResolutionRate');
    const kpiResolutionTrendEl = document.getElementById('kpiResolutionTrend');
    const kpiActiveUsersEl = document.getElementById('kpiActiveUsers');
    const kpiActiveUsersTrendEl = document.getElementById('kpiActiveUsersTrend');
    const kpiTotalUsageEl = document.getElementById('kpiTotalUsage');
    const kpiTotalUsageSubEl = document.getElementById('kpiTotalUsageSub');

    // Charts Containers
    const convosChartContainer = document.getElementById('convosChartContainer');
    const leadsChartContainer = document.getElementById('leadsChartContainer');

    // Bottom Widgets
    const donutTotalEl = document.getElementById('donutTotalValue');
    const donutSegmentsGroup = document.getElementById('donutSegmentsGroup');
    const pctWhatsAppEl = document.getElementById('pctWhatsApp');
    const pctWebsiteEl = document.getElementById('pctWebsite');
    const pctInstagramEl = document.getElementById('pctInstagram');
    const pctFacebookEl = document.getElementById('pctFacebook');
    const pctOthersEl = document.getElementById('pctOthers');
    const recentConvosListEl = document.getElementById('recentConvosList');

    // State & Request ID Trackers (to prevent race conditions / stale overrides)
    let currentGlobalRange = '30d';
    let overviewReqSeq = 0;
    let convosReqSeq = 0;
    let leadsReqSeq = 0;
    let channelsReqSeq = 0;

    /**
     * Format numbers with commas (e.g., 12,340)
     */
    function formatNumber(num) {
        if (num === null || num === undefined) return '—';
        return Number(num).toLocaleString('en-US');
    }

    /**
     * Format percentage trend element with appropriate icon and styling
     */
    function renderTrend(el, changePct, isPointDiff = false) {
        if (!el) return;

        if (changePct === null || changePct === undefined) {
            el.className = 'kpi-trend neutral';
            el.textContent = 'N/A';
            return;
        }

        const num = Number(changePct);
        const sign = num > 0 ? '+ ' : '';
        const unit = '%';

        if (num > 0) {
            el.className = 'kpi-trend';
            el.innerHTML = `
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <polyline points="18 15 12 9 6 15"></polyline>
                </svg>
                ${sign}${Math.abs(num)}%
            `;
        } else if (num < 0) {
            el.className = 'kpi-trend negative';
            el.innerHTML = `
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <polyline points="6 9 12 15 18 9"></polyline>
                </svg>
                - ${Math.abs(num)}%
            `;
        } else {
            el.className = 'kpi-trend neutral';
            el.textContent = '0.0%';
        }
    }

    /**
     * Get user initials safely:
     * - Multi-word: First letter of first word + First letter of last word ("Tarun Owner" -> "TO", "Amit Sharma" -> "AS")
     * - Single-word: First letter only ("Priya" -> "P", "Tarun" -> "T")
     */
    function getInitials(name, email) {
        if (typeof window.getInitials === 'function') {
            const displayName = (name && name.trim()) ? name.trim() : ((email && email.trim()) ? email.trim() : 'Account');
            return window.getInitials(displayName);
        }
        const text = (name && name.trim()) ? name.trim() : ((email && email.trim()) ? email.trim() : 'Account');
        const parts = text.split(/\s+/).filter(Boolean);
        if (parts.length === 0) return 'A';
        if (parts.length === 1) return Array.from(parts[0])[0].toUpperCase();
        return (Array.from(parts[0])[0] + Array.from(parts[parts.length - 1])[0]).toUpperCase();
    }

    /**
     * HTML entity escaping to protect against XSS
     */
    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    /**
     * Human readable relative timestamp
     */
    function formatTimeAgo(dateStr) {
        if (!dateStr) return 'Just now';
        const date = new Date(dateStr);
        const now = new Date();
        const diffMs = now - date;
        if (isNaN(diffMs) || diffMs < 0) return 'Just now';
        const diffMins = Math.floor(diffMs / 60000);
        if (diffMins < 1) return 'Just now';
        if (diffMins < 60) return `${diffMins} min ago`;
        const diffHours = Math.floor(diffMins / 60);
        if (diffHours < 24) return `${diffHours} hour${diffHours > 1 ? 's' : ''} ago`;
        const diffDays = Math.floor(diffHours / 24);
        return `${diffDays} day${diffDays > 1 ? 's' : ''} ago`;
    }

    /**
     * Load authenticated user session
     */
    async function loadSession() {
        try {
            let data = null;
            if (typeof window.__getSaasSession === 'function') {
                try {
                    data = await window.__getSaasSession();
                } catch (e) {
                    // Fallback to direct fetch
                }
            }

            if (!data) {
                const response = await fetch('/api/auth/session.php', {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'Accept': 'application/json' }
                });

                if (!response.ok) {
                    window.location.replace('/login/');
                    return false;
                }

                data = await response.json();
            }

            if (!data || !data.success || data.authenticated === false || !data.user) {
                window.location.replace('/login/');
                return false;
            }

            const user = data.user;
            const displayName = (user.name && user.name.trim()) ? user.name.trim() : ((user.email && user.email.trim()) ? user.email.trim() : 'Account');
            const roleName = (data.role && data.role.name) || (user.role && user.role.name) || '';
            const initials = getInitials(displayName, user.email);

            if (userNameEl) userNameEl.textContent = displayName;
            if (userRoleEl && !userRoleEl.classList.contains('user-profile-name')) {
                if (roleName) userRoleEl.textContent = roleName;
            }
            if (userAvatarEl) {
                userAvatarEl.textContent = initials;
                userAvatarEl.setAttribute('title', displayName);
            }

            // Safely evaluate onboarding completion across boolean representations (true, 1, "1", "true")
            const org = data.organization || {};
            const isCompleted = isOnboardingComplete(org);

            if (isCompleted) {
                // Ensure no setup block or prompt banner appears for completed organizations
                const existingBar = document.getElementById('workspaceReadinessBar');
                if (existingBar) existingBar.remove();
                const existingBanner = document.getElementById('onboardingPromptBanner');
                if (existingBanner) existingBanner.remove();
            } else {
                // Incomplete onboarding: render readiness skeleton and prompt banner
                renderWorkspaceReadinessSkeleton(org);

                const heroEl = document.querySelector('.dashboard-hero');
                if (heroEl && !document.getElementById('onboardingPromptBanner')) {
                    const banner = document.createElement('div');
                    banner.id = 'onboardingPromptBanner';
                    banner.style.cssText = 'margin-top: 16px; padding: 14px 20px; background: #eef2ff; border: 1px solid #c7d2fe; border-radius: 8px; display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap;';
                    banner.innerHTML = `
                        <div style="flex: 1; min-width: 250px;">
                            <strong style="color: #3730a3; font-size: 14px; display: block; margin-bottom: 2px;">Finish Workspace Setup</strong>
                            <p style="margin: 0; font-size: 13px; color: #4338ca;">Complete our quick 5-step onboarding wizard to configure your AI agent, upload company knowledge, and connect your website widget.</p>
                        </div>
                        <a href="/onboarding/" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 18px; background: #4f46e5; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: 600; font-size: 13px; white-space: nowrap;">
                            Resume Setup &rarr;
                        </a>
                    `;
                    heroEl.appendChild(banner);
                }
            }

            return data.organization || true;
        } catch (error) {
            console.error('Session load error:', error);
            window.location.replace('/login/');
            return false;
        }
    }

    /**
     * Load Overview 6 KPI Cards from real database calculations
     */
    async function loadOverviewKPIs(range) {
        const seq = ++overviewReqSeq;

        try {
            const res = await fetch(`/api/analytics/overview.php?range=${encodeURIComponent(range)}`, {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });

            if (!res.ok) throw new Error(`HTTP ${res.status}`);

            const json = await res.json();
            if (seq !== overviewReqSeq) return; // Discard stale response

            if (!json || !json.success || !json.kpis) {
                throw new Error('Invalid overview response shape');
            }

            const k = json.kpis;

            // Update date range display label if provided
            if (json.date_range && json.date_range.label && dateRangeTextEl) {
                dateRangeTextEl.textContent = json.date_range.label;
            }

            // 1. Conversations
            if (kpiConvosEl) {
                kpiConvosEl.textContent = formatNumber(k.conversations?.value ?? 0);
            }
            renderTrend(kpiConvosTrendEl, k.conversations?.change_pct);

            // 2. Leads
            if (kpiLeadsEl) {
                kpiLeadsEl.textContent = formatNumber(k.leads_generated?.value ?? 0);
            }
            renderTrend(kpiLeadsTrendEl, k.leads_generated?.change_pct);

            // 3. AI Messages
            if (kpiAiMsgsEl) {
                kpiAiMsgsEl.textContent = formatNumber(k.ai_messages?.value ?? 0);
            }
            renderTrend(kpiAiMsgsTrendEl, k.ai_messages?.change_pct);

            // 4. Resolution Rate
            if (kpiResolutionEl) {
                const totalConvs = k.conversations?.value ?? 0;
                if (totalConvs === 0) {
                    kpiResolutionEl.textContent = 'N/A';
                    renderTrend(kpiResolutionTrendEl, null);
                } else {
                    const resPct = k.resolution_rate?.value_pct ?? 0;
                    kpiResolutionEl.textContent = `${resPct}%`;
                    renderTrend(kpiResolutionTrendEl, k.resolution_rate?.change_pct, true);
                }
            }

            // 5. Active Users
            if (kpiActiveUsersEl) {
                const activeVal = k.active_users?.value ?? k.unique_users?.value ?? 0;
                const activeChange = k.active_users?.change_pct ?? k.unique_users?.change_pct;
                kpiActiveUsersEl.textContent = formatNumber(activeVal);
                renderTrend(kpiActiveUsersTrendEl, activeChange);
            }

            // 6. Total Usage
            if (kpiTotalUsageEl) {
                const usage = k.total_usage;
                const formatted = usage?.formatted ?? `${usage?.value ?? 0} tokens`;
                kpiTotalUsageEl.textContent = formatted;

                if (kpiTotalUsageSubEl) {
                    if (usage?.change_pct !== null && usage?.change_pct !== undefined) {
                        renderTrend(kpiTotalUsageSubEl, usage.change_pct);
                    } else {
                        kpiTotalUsageSubEl.className = 'kpi-trend neutral';
                        kpiTotalUsageSubEl.textContent = '';
                    }
                }
            }

        } catch (err) {
            console.error('Error fetching overview KPIs:', err);
            if (seq === overviewReqSeq) {
                if (kpiConvosEl) kpiConvosEl.textContent = '—';
                if (kpiLeadsEl) kpiLeadsEl.textContent = '—';
                if (kpiAiMsgsEl) kpiAiMsgsEl.textContent = '—';
                if (kpiResolutionEl) kpiResolutionEl.textContent = '—';
                if (kpiActiveUsersEl) kpiActiveUsersEl.textContent = '—';
                if (kpiTotalUsageEl) kpiTotalUsageEl.textContent = '—';
                [kpiConvosTrendEl, kpiLeadsTrendEl, kpiAiMsgsTrendEl, kpiResolutionTrendEl, kpiActiveUsersTrendEl].forEach((el) => {
                    if (el) {
                        el.className = 'kpi-trend neutral';
                        el.textContent = '—';
                    }
                });
                if (kpiTotalUsageSubEl) {
                    kpiTotalUsageSubEl.className = 'kpi-trend neutral';
                    kpiTotalUsageSubEl.textContent = '';
                }
            }
        }
    }

    /**
     * Render Conversations Wave/Line Chart dynamically
     */
    async function loadConversationsChart(range) {
        if (!convosChartContainer) return;
        const seq = ++convosReqSeq;

        try {
            const res = await fetch(`/api/analytics/conversations.php?range=${encodeURIComponent(range)}`, {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });

            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const json = await res.json();
            if (seq !== convosReqSeq) return;

            const series = Array.isArray(json.series) ? json.series : [];
            renderConversationsSvg(series);
        } catch (err) {
            console.error('Error fetching conversations trends:', err);
            if (seq === convosReqSeq) {
                convosChartContainer.innerHTML = `
                    <div style="height: 100%; display: flex; align-items: center; justify-content: center; color: var(--dash-text-muted); font-size: 13px;">
                        Unable to load conversation trends
                    </div>
                `;
            }
        }
    }

    /**
     * Compute clean, human-readable Y-axis scale ticks
     */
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
            ticks.push(v);
        }
        return { max: niceMax, ticks };
    }

    /**
     * Generate smooth monotonic cubic bezier curve clamped to baseline
     */
    function generateSmoothSpline(points, yBase) {
        if (!points || points.length === 0) return '';
        if (points.length === 1) return `M ${points[0].x.toFixed(1)} ${points[0].y.toFixed(1)}`;
        if (points.length === 2) {
            return `M ${points[0].x.toFixed(1)} ${points[0].y.toFixed(1)} L ${points[1].x.toFixed(1)} ${points[1].y.toFixed(1)}`;
        }

        let d = `M ${points[0].x.toFixed(1)} ${points[0].y.toFixed(1)}`;
        for (let i = 0; i < points.length - 1; i++) {
            const p0 = points[Math.max(0, i - 1)];
            const p1 = points[i];
            const p2 = points[i + 1];
            const p3 = points[Math.min(points.length - 1, i + 2)];

            const dx = p2.x - p1.x;
            let dy1 = (p2.y - p0.y) / 2;
            let dy2 = (p3.y - p1.y) / 2;

            // Flat clamp when both points sit on or near baseline
            if (p1.y >= yBase - 0.5 && p2.y >= yBase - 0.5) {
                dy1 = 0;
                dy2 = 0;
            }

            const cp1x = p1.x + dx / 3;
            let cp1y = p1.y + dy1 / 3;
            const cp2x = p2.x - dx / 3;
            let cp2y = p2.y - dy2 / 3;

            cp1y = Math.min(yBase, Math.max(15, cp1y));
            cp2y = Math.min(yBase, Math.max(15, cp2y));

            d += ` C ${cp1x.toFixed(1)} ${cp1y.toFixed(1)}, ${cp2x.toFixed(1)} ${cp2y.toFixed(1)}, ${p2.x.toFixed(1)} ${p2.y.toFixed(1)}`;
        }
        return d;
    }

    /**
     * Get or create floating chart tooltip
     */
    function getOrCreateChartTooltip(container) {
        let tooltip = container.querySelector('.chart-floating-tooltip');
        if (!tooltip) {
            tooltip = document.createElement('div');
            tooltip.className = 'chart-floating-tooltip';
            container.appendChild(tooltip);
        }
        return tooltip;
    }

    function renderConversationsSvg(series) {
        if (!convosChartContainer) return;

        const summaryEl = document.getElementById('convosChartSummary');

        if (!series || series.length === 0) {
            if (summaryEl) summaryEl.textContent = '0 conversations';
            convosChartContainer.innerHTML = `
                <div style="height: 100%; display: flex; align-items: center; justify-content: center; color: var(--dash-text-muted); font-size: 13px;">
                    No conversation data for this period
                </div>
            `;
            return;
        }

        const totalConvos = series.reduce((acc, s) => acc + (s.conversations || 0), 0);
        const totalResolved = series.reduce((acc, s) => acc + (s.resolved || 0), 0);
        if (summaryEl) {
            summaryEl.textContent = totalConvos > 0
                ? `${totalConvos.toLocaleString()} total • ${totalResolved.toLocaleString()} resolved`
                : '0 conversations recorded';
        }

        const maxVal = Math.max(...series.map(s => s.conversations || 0), 0);
        const scale = calculateNiceScale(maxVal, 5);

        const N = series.length;
        const xMin = 48;
        const xMax = 485;
        const yTop = 25;
        const yBase = 185;
        const plotHeight = yBase - yTop; // 160px

        // Map series to coordinates
        const points = series.map((s, i) => {
            const x = N === 1 ? (xMin + xMax) / 2 : xMin + (i / (N - 1)) * (xMax - xMin);
            const val = s.conversations || 0;
            const y = yBase - (val / scale.max) * plotHeight;
            return {
                x,
                y,
                val,
                label: s.label || s.date || '',
                date: s.date || s.label || '',
                resolved: s.resolved || 0,
                avgSec: s.avg_response_time_sec || 0
            };
        });

        // Gridlines and Y-axis scale labels
        let gridLinesSvg = '';
        scale.ticks.forEach(tickVal => {
            const y = yBase - (tickVal / scale.max) * plotHeight;
            const isBase = tickVal === 0;
            const lineClass = isBase ? '' : 'class="chart-grid-line"';
            const strokeAttr = isBase ? 'stroke="#e2e8f0" stroke-width="1"' : '';

            gridLinesSvg += `
                <line x1="${xMin - 3}" y1="${y.toFixed(1)}" x2="${xMax}" y2="${y.toFixed(1)}" ${lineClass} ${strokeAttr}/>
                <text x="${xMin - 10}" y="${(y + 4).toFixed(1)}" text-anchor="end" class="chart-axis-text">${tickVal.toLocaleString()}</text>
            `;
        });

        // Smooth cubic bezier spline
        const linePath = generateSmoothSpline(points, yBase);
        const firstPt = points[0];
        const lastPt = points[points.length - 1];
        const areaPath = `${linePath} L ${lastPt.x.toFixed(1)} ${yBase} L ${firstPt.x.toFixed(1)} ${yBase} Z`;

        // Select evenly spaced axis labels (approx 5 to 6 labels)
        const step = Math.max(1, Math.floor(N / 5));
        const axisIndices = [];
        for (let i = 0; i < N; i += step) {
            axisIndices.push(i);
        }
        if (axisIndices[axisIndices.length - 1] !== N - 1) {
            axisIndices.push(N - 1);
        }

        const labelsSvg = axisIndices.map(idx => {
            const pt = points[idx];
            return `<text x="${pt.x.toFixed(1)}" y="206" text-anchor="middle" class="chart-axis-text">${escapeHtml(pt.label)}</text>`;
        }).join('');

        // Render point circles ONLY for active points (val > 0) or small N to avoid bottom line clutter
        const showAllPoints = N <= 7;
        const circlesSvg = points.map((pt, i) => {
            if (!showAllPoints && pt.val <= 0) return '';
            return `
                <circle cx="${pt.x.toFixed(1)}" cy="${pt.y.toFixed(1)}" r="3.5" class="chart-point" data-idx="${i}">
                    <title>${escapeHtml(pt.label)}: ${pt.val} conversation${pt.val !== 1 ? 's' : ''}</title>
                </circle>
            `;
        }).join('');

        convosChartContainer.innerHTML = `
            <svg class="chart-svg" viewBox="0 0 500 220" preserveAspectRatio="none">
                <defs>
                    <linearGradient id="conversationsGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#6366f1" stop-opacity="0.32"/>
                        <stop offset="60%" stop-color="#6366f1" stop-opacity="0.08"/>
                        <stop offset="100%" stop-color="#6366f1" stop-opacity="0.0"/>
                    </linearGradient>
                </defs>

                ${gridLinesSvg}

                <path d="${areaPath}" class="chart-area" id="convosChartArea"/>
                <path d="${linePath}" class="chart-line" id="convosChartLine"/>

                ${circlesSvg}
                ${labelsSvg}

                <!-- Interactive Tracker -->
                <line id="convosHoverLine" class="chart-hover-line" y1="${yTop}" y2="${yBase}" x1="0" x2="0"/>
                <circle id="convosHoverDot" class="chart-hover-dot" cx="0" cy="0" r="5.5"/>
            </svg>
        `;

        // Interactive mouse hover tracking
        const tooltip = getOrCreateChartTooltip(convosChartContainer);
        const svgEl = convosChartContainer.querySelector('.chart-svg');
        const hoverLine = convosChartContainer.querySelector('#convosHoverLine');
        const hoverDot = convosChartContainer.querySelector('#convosHoverDot');

        if (svgEl) {
            svgEl.addEventListener('mousemove', (e) => {
                const rect = svgEl.getBoundingClientRect();
                const mouseSvgX = ((e.clientX - rect.left) / rect.width) * 500;

                // Find nearest point
                let nearest = points[0];
                let minDist = Math.abs(mouseSvgX - nearest.x);
                for (let i = 1; i < points.length; i++) {
                    const dist = Math.abs(mouseSvgX - points[i].x);
                    if (dist < minDist) {
                        minDist = dist;
                        nearest = points[i];
                    }
                }

                if (nearest) {
                    hoverLine.setAttribute('x1', nearest.x.toFixed(1));
                    hoverLine.setAttribute('x2', nearest.x.toFixed(1));
                    hoverLine.classList.add('visible');

                    hoverDot.setAttribute('cx', nearest.x.toFixed(1));
                    hoverDot.setAttribute('cy', nearest.y.toFixed(1));
                    hoverDot.classList.add('visible');

                    tooltip.innerHTML = `
                        <div class="tooltip-header">${escapeHtml(nearest.label)}</div>
                        <div class="tooltip-row">
                            <span class="tooltip-dot" style="background:#6366f1;"></span>
                            <span>${nearest.val.toLocaleString()} Conversation${nearest.val !== 1 ? 's' : ''}</span>
                        </div>
                        ${nearest.resolved > 0 ? `<div style="font-size:11px; color:#94a3b8; margin-top:3px;">${nearest.resolved.toLocaleString()} resolved</div>` : ''}
                    `;

                    // Calculate percentage position
                    const pctX = (nearest.x / 500) * 100;
                    const pctY = (nearest.y / 220) * 100;
                    tooltip.style.left = `${pctX}%`;
                    tooltip.style.top = `${pctY}%`;
                    tooltip.classList.add('visible');
                }
            });

            svgEl.addEventListener('mouseleave', () => {
                hoverLine.classList.remove('visible');
                hoverDot.classList.remove('visible');
                tooltip.classList.remove('visible');
            });
        }
    }

    /**
     * Render Leads Bar Chart dynamically
     */
    async function loadLeadsChart(range) {
        if (!leadsChartContainer) return;
        const seq = ++leadsReqSeq;

        try {
            const res = await fetch(`/api/analytics/leads.php?range=${encodeURIComponent(range)}`, {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });

            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const json = await res.json();
            if (seq !== leadsReqSeq) return;

            const series = Array.isArray(json.series) ? json.series : [];
            renderLeadsSvg(series);
        } catch (err) {
            console.error('Error fetching leads trends:', err);
            if (seq === leadsReqSeq) {
                leadsChartContainer.innerHTML = `
                    <div style="height: 100%; display: flex; align-items: center; justify-content: center; color: var(--dash-text-muted); font-size: 13px;">
                        Unable to load lead trends
                    </div>
                `;
            }
        }
    }

    function renderLeadsSvg(series) {
        if (!leadsChartContainer) return;

        const summaryEl = document.getElementById('leadsChartSummary');

        if (!series || series.length === 0) {
            if (summaryEl) summaryEl.textContent = '0 leads';
            leadsChartContainer.innerHTML = `
                <div style="height: 100%; display: flex; align-items: center; justify-content: center; color: var(--dash-text-muted); font-size: 13px;">
                    No lead data for this period
                </div>
            `;
            return;
        }

        const totalLeads = series.reduce((acc, s) => acc + (s.leads || 0), 0);
        const totalQualified = series.reduce((acc, s) => acc + (s.qualified || 0), 0);
        if (summaryEl) {
            summaryEl.textContent = totalLeads > 0
                ? `${totalLeads.toLocaleString()} total • ${totalQualified.toLocaleString()} qualified`
                : '0 leads captured';
        }

        const maxVal = Math.max(...series.map(s => s.leads || 0), 0);
        const scale = calculateNiceScale(maxVal, 5);

        const N = series.length;
        const xMin = 48;
        const xMax = 485;
        const yTop = 25;
        const yBase = 185;
        const plotHeight = yBase - yTop; // 160px

        // Gridlines and Y-axis scale labels
        let gridLinesSvg = '';
        scale.ticks.forEach(tickVal => {
            const y = yBase - (tickVal / scale.max) * plotHeight;
            const isBase = tickVal === 0;
            const lineClass = isBase ? '' : 'class="chart-grid-line"';
            const strokeAttr = isBase ? 'stroke="#e2e8f0" stroke-width="1"' : '';

            gridLinesSvg += `
                <line x1="${xMin - 3}" y1="${y.toFixed(1)}" x2="${xMax}" y2="${y.toFixed(1)}" ${lineClass} ${strokeAttr}/>
                <text x="${xMin - 10}" y="${(y + 4).toFixed(1)}" text-anchor="end" class="chart-axis-text">${tickVal.toLocaleString()}</text>
            `;
        });

        // Bar layout with rhythmic background column tracks
        const slotWidth = (xMax - xMin) / N;
        const barWidth = Math.max(6, Math.min(18, slotWidth * 0.58));

        const barsSvg = series.map((s, i) => {
            const cx = xMin + (i + 0.5) * slotWidth;
            const barX = cx - barWidth / 2;
            const val = s.leads || 0;
            const h = val > 0 ? Math.max(4, (val / scale.max) * plotHeight) : 0;
            const barY = yBase - h;

            return `
                <g class="chart-column-group" data-idx="${i}" data-val="${val}" data-label="${escapeHtml(s.label || s.date || '')}" data-qual="${s.qualified || 0}">
                    <!-- Background Track -->
                    <rect x="${barX.toFixed(1)}" y="${yTop}" width="${barWidth.toFixed(1)}" height="${plotHeight}" rx="4" class="chart-bar-track"/>
                    <!-- Active Lead Bar -->
                    ${val > 0 ? `
                        <rect x="${barX.toFixed(1)}" y="${barY.toFixed(1)}" width="${barWidth.toFixed(1)}" height="${h.toFixed(1)}" rx="4" class="chart-bar"/>
                    ` : ''}
                </g>
            `;
        }).join('');

        // Select evenly spaced axis labels
        const step = Math.max(1, Math.floor(N / 5));
        const axisIndices = [];
        for (let i = 0; i < N; i += step) {
            axisIndices.push(i);
        }
        if (axisIndices[axisIndices.length - 1] !== N - 1) {
            axisIndices.push(N - 1);
        }

        const labelsSvg = axisIndices.map(idx => {
            const s = series[idx];
            const cx = (xMin + (idx + 0.5) * slotWidth).toFixed(1);
            return `<text x="${cx}" y="206" text-anchor="middle" class="chart-axis-text">${escapeHtml(s.label)}</text>`;
        }).join('');

        leadsChartContainer.innerHTML = `
            <svg class="chart-svg" viewBox="0 0 500 220" preserveAspectRatio="none">
                <defs>
                    <linearGradient id="leadsBarGrad" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#818cf8"/>
                        <stop offset="100%" stop-color="#4f46e5"/>
                    </linearGradient>
                </defs>

                ${gridLinesSvg}
                ${barsSvg}
                ${labelsSvg}
            </svg>
        `;

        // Interactive hover tooltips for bar columns
        const tooltip = getOrCreateChartTooltip(leadsChartContainer);
        const columnGroups = leadsChartContainer.querySelectorAll('.chart-column-group');

        columnGroups.forEach(group => {
            group.addEventListener('mouseenter', () => {
                const idx = parseInt(group.getAttribute('data-idx'), 10);
                const s = series[idx];
                if (!s) return;

                const val = s.leads || 0;
                const qualified = s.qualified || 0;
                const label = s.label || s.date || '';

                tooltip.innerHTML = `
                    <div class="tooltip-header">${escapeHtml(label)}</div>
                    <div class="tooltip-row">
                        <span class="tooltip-dot" style="background:#818cf8;"></span>
                        <span>${val.toLocaleString()} Lead${val !== 1 ? 's' : ''} Captured</span>
                    </div>
                    ${qualified > 0 ? `<div style="font-size:11px; color:#94a3b8; margin-top:3px;">${qualified.toLocaleString()} qualified</div>` : ''}
                `;

                const cx = xMin + (idx + 0.5) * slotWidth;
                const h = val > 0 ? Math.max(4, (val / scale.max) * plotHeight) : 0;
                const barY = yBase - h;

                const pctX = (cx / 500) * 100;
                const pctY = ((Math.min(yBase - 20, barY)) / 220) * 100;

                tooltip.style.left = `${pctX}%`;
                tooltip.style.top = `${pctY}%`;
                tooltip.classList.add('visible');
            });

            group.addEventListener('mouseleave', () => {
                tooltip.classList.remove('visible');
            });
        });
    }

    /**
     * Load Channel Distribution Donut & Legend from real database calculations
     */
    async function loadChannelDistribution(range) {
        const seq = ++channelsReqSeq;

        try {
            const res = await fetch(`/api/analytics/channels.php?range=${encodeURIComponent(range)}`, {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });

            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const json = await res.json();
            if (seq !== channelsReqSeq) return;

            const totalConv = json.total_conversations !== undefined
                ? json.total_conversations
                : (json.channels ? json.channels.reduce((acc, c) => acc + (c.conversations || 0), 0) : 0);

            if (donutTotalEl) {
                donutTotalEl.textContent = formatNumber(totalConv);
            }

            // Dist values
            const dist = json.distribution || {};
            const websitePct = dist.website?.pct ?? (totalConv > 0 ? 100.0 : 0.0);
            const whatsappPct = dist.whatsapp?.pct ?? 0.0;
            const instagramPct = dist.instagram?.pct ?? 0.0;
            const facebookPct = dist.facebook?.pct ?? 0.0;
            const othersPct = dist.others?.pct ?? 0.0;

            if (pctWebsiteEl) pctWebsiteEl.textContent = `${websitePct}%`;
            if (pctWhatsAppEl) pctWhatsAppEl.textContent = `${whatsappPct}%`;
            if (pctInstagramEl) pctInstagramEl.textContent = `${instagramPct}%`;
            if (pctFacebookEl) pctFacebookEl.textContent = `${facebookPct}%`;
            if (pctOthersEl) pctOthersEl.textContent = `${othersPct}%`;

            // Draw Donut Segments
            if (donutSegmentsGroup) {
                donutSegmentsGroup.innerHTML = '';

                if (totalConv > 0) {
                    const segments = [
                        { name: 'Website Chat', pct: websitePct, color: '#3b82f6', count: dist.website?.count ?? totalConv },
                        { name: 'WhatsApp', pct: whatsappPct, color: '#25d366', count: dist.whatsapp?.count ?? 0 },
                        { name: 'Instagram', pct: instagramPct, color: '#e1306c', count: dist.instagram?.count ?? 0 },
                        { name: 'Facebook', pct: facebookPct, color: '#1877f2', count: dist.facebook?.count ?? 0 },
                        { name: 'Others', pct: othersPct, color: '#94a3b8', count: dist.others?.count ?? 0 }
                    ].filter(s => s.pct > 0);

                    // Starting offset at 25 (top 12 o'clock in SVG dasharray system)
                    let currentOffset = 25;
                    segments.forEach(seg => {
                        const dasharray = `${seg.pct} ${100 - seg.pct}`;
                        const circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
                        circle.setAttribute('cx', '21');
                        circle.setAttribute('cy', '21');
                        circle.setAttribute('r', '15.91549430918954');
                        circle.setAttribute('fill', 'transparent');
                        circle.setAttribute('stroke', seg.color);
                        circle.setAttribute('stroke-width', '4.5');
                        circle.setAttribute('stroke-dasharray', dasharray);
                        circle.setAttribute('stroke-dashoffset', currentOffset.toString());

                        const title = document.createElementNS('http://www.w3.org/2000/svg', 'title');
                        title.textContent = `${seg.name}: ${seg.count} (${seg.pct}%)`;
                        circle.appendChild(title);

                        donutSegmentsGroup.appendChild(circle);
                        currentOffset -= seg.pct;
                    });
                }
            }
        } catch (err) {
            console.error('Error fetching channel distribution:', err);
            if (seq === channelsReqSeq) {
                if (donutTotalEl) donutTotalEl.textContent = '0';
                if (pctWebsiteEl) pctWebsiteEl.textContent = '0%';
                if (pctWhatsAppEl) pctWhatsAppEl.textContent = '0%';
                if (pctInstagramEl) pctInstagramEl.textContent = '0%';
                if (pctFacebookEl) pctFacebookEl.textContent = '0%';
                if (pctOthersEl) pctOthersEl.textContent = '0%';
            }
        }
    }

    /**
     * Load recent authenticated conversations from Conversations API
     */
    async function loadRecentConversations() {
        if (!recentConvosListEl) return;

        try {
            const res = await fetch('/api/conversations/?limit=5', {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });

            if (!res.ok) throw new Error(`HTTP ${res.status}`);

            const json = await res.json();
            const conversations = Array.isArray(json.conversations) ? json.conversations : [];

            recentConvosListEl.innerHTML = '';

            if (conversations.length === 0) {
                recentConvosListEl.innerHTML = `
                    <div style="padding: 24px 0; text-align: center; color: var(--dash-text-muted); font-size: 13px;">
                        No conversations yet
                    </div>
                `;
                return;
            }

            conversations.slice(0, 4).forEach(c => {
                const name = c.customer_name || c.contact_name || c.title || 'Guest User';
                const channel = c.channel || 'Website';
                const channelClass = `badge-${channel.toLowerCase()}`;
                const initials = getInitials(name, null);
                const timeAgo = formatTimeAgo(c.updated_at || c.created_at);

                const item = document.createElement('a');
                item.href = `/dashboard/conversations/?id=${encodeURIComponent(c.id || '')}`;
                item.className = 'recent-convo-row';
                item.innerHTML = `
                    <div class="recent-convo-left">
                        <div class="convo-user-avatar">${escapeHtml(initials)}</div>
                        <div>
                            <span class="convo-user-name">${escapeHtml(name)}</span>
                        </div>
                    </div>
                    <div style="display: flex; align-items: center; gap: 14px;">
                        <span class="convo-channel-badge ${escapeHtml(channelClass)}">${escapeHtml(channel)}</span>
                        <span class="convo-time-ago">${escapeHtml(timeAgo)}</span>
                    </div>
                `;
                recentConvosListEl.appendChild(item);
            });
        } catch (err) {
            console.error('Error fetching recent conversations:', err);
            recentConvosListEl.innerHTML = `
                <div style="padding: 24px 0; text-align: center; color: var(--dash-text-muted); font-size: 13px;">
                    Unable to load recent conversations
                </div>
            `;
        }
    }

    /**
     * Refresh all dashboard widgets with selected date range
     */
    function refreshDashboard(range) {
        currentGlobalRange = range;
        loadOverviewKPIs(range);
        loadConversationsChart(range);
        loadLeadsChart(range);
        loadChannelDistribution(range);
    }

    /**
     * Map UI select values ('month', 'week', 'today') to analytics ranges
     */
    function mapSelectRange(val) {
        if (val === 'week') return '7d';
        if (val === 'today') return 'today';
        return '30d';
    }

    /**
     * Initialize Date Range Dropdown & Selectors
     */
    function setupDateRangeListeners() {
        // Listen for date range changes dispatched from the shared topbar
        window.addEventListener('saas:daterangechange', (e) => {
            if (e.detail && e.detail.range && e.detail.range !== currentGlobalRange) {
                refreshDashboard(e.detail.range);
            }
        });

        // Sub-chart select dropdowns
        if (convosRangeSelect) {
            convosRangeSelect.addEventListener('change', (e) => {
                const targetRange = mapSelectRange(e.target.value);
                loadConversationsChart(targetRange);
            });
        }

        if (leadsRangeSelect) {
            leadsRangeSelect.addEventListener('change', (e) => {
                const targetRange = mapSelectRange(e.target.value);
                loadLeadsChart(targetRange);
            });
        }
    }

    /**
     * Logout handler
     */
    async function logout() {
        if (typeof window.__saasPerformLogout === 'function') {
            return window.__saasPerformLogout('/');
        }
        if (logoutButton) logoutButton.disabled = true;

        try {
            await fetch('/api/auth/logout.php', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            });
        } catch (error) {
            console.error('Logout error:', error);
        } finally {
            window.location.replace('/');
        }
    }

    if (logoutButton) {
        logoutButton.addEventListener('click', logout);
    }

    /**
     * Safely determines whether organization onboarding has been completed.
     * Accurately handles true, 1, "1", "true" as completed,
     * and false, 0, "0", "false", null, undefined as incomplete.
     */
    function isOnboardingComplete(org) {
        if (!org || typeof org !== 'object') return false;
        const val = (org.onboarding_completed !== undefined)
            ? org.onboarding_completed
            : org.is_completed;
        return val === true || val === 1 || val === '1' || val === 'true';
    }

    /**
     * Render and hydrate Workspace Setup & Readiness summary bar
     */
    function escReadinessText(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function renderWorkspaceReadinessSkeleton(org) {
        if (isOnboardingComplete(org)) {
            const existingBar = document.getElementById('workspaceReadinessBar');
            if (existingBar) existingBar.remove();
            const existingBanner = document.getElementById('onboardingPromptBanner');
            if (existingBanner) existingBanner.remove();
            return;
        }

        const heroEl = document.querySelector('.dashboard-hero');
        if (!heroEl || document.getElementById('workspaceReadinessBar')) return;

        const bar = document.createElement('div');
        bar.id = 'workspaceReadinessBar';
        bar.style.cssText = 'margin: 14px 0 20px; padding: 14px 18px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; box-shadow: 0 1px 2px rgba(15,23,42,0.04);';

        const orgName = (org && org.name) ? escReadinessText(org.name) : '—';

        bar.innerHTML = `
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:10px; flex-wrap:wrap; gap:8px;">
                <span style="font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:#64748b;">Workspace Readiness</span>
                <span id="readinessOnboardingBadge" style="font-size:12px; font-weight:600; padding:3px 10px; border-radius:999px; background:#fef3c7; color:#92400e;">
                    Onboarding: In Progress
                </span>
            </div>
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(175px, 1fr)); gap:12px;">
                <div style="padding:10px 12px; background:#f8fafc; border-radius:8px; border:1px solid #f1f5f9;">
                    <div style="font-size:11px; color:#64748b; margin-bottom:3px;">Organization</div>
                    <div id="readinessOrgName" style="font-size:13px; font-weight:600; color:#0f172a; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">${orgName}</div>
                </div>
                <div style="padding:10px 12px; background:#f8fafc; border-radius:8px; border:1px solid #f1f5f9;">
                    <div style="font-size:11px; color:#64748b; margin-bottom:3px;">Active Agent</div>
                    <div id="readinessAgentName" style="font-size:13px; font-weight:600; color:#0f172a; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">Checking...</div>
                </div>
                <div style="padding:10px 12px; background:#f8fafc; border-radius:8px; border:1px solid #f1f5f9;">
                    <div style="font-size:11px; color:#64748b; margin-bottom:3px;">Knowledge Status</div>
                    <div id="readinessKnowledgeStatus" style="font-size:13px; font-weight:600; color:#0f172a;">Checking...</div>
                </div>
                <div style="padding:10px 12px; background:#f8fafc; border-radius:8px; border:1px solid #f1f5f9;">
                    <div style="font-size:11px; color:#64748b; margin-bottom:3px;">Widget Installation</div>
                    <div id="readinessWidgetStatus" style="font-size:13px; font-weight:600; color:#0f172a;">Checking...</div>
                </div>
            </div>
        `;

        heroEl.insertAdjacentElement('afterend', bar);
    }

    async function loadWorkspaceReadiness(org) {
        const sessionOrg = org || (window.__saasSession && window.__saasSession.organization) || null;
        if (isOnboardingComplete(sessionOrg)) {
            const existingBar = document.getElementById('workspaceReadinessBar');
            if (existingBar) existingBar.remove();
            return;
        }

        const agentEl = document.getElementById('readinessAgentName');
        const knowledgeEl = document.getElementById('readinessKnowledgeStatus');
        const widgetEl = document.getElementById('readinessWidgetStatus');
        if (!agentEl || !knowledgeEl || !widgetEl) return;

        try {
            const agentsRes = await fetch('/api/agents/', {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });
            const agentsData = agentsRes.ok ? await agentsRes.json().catch(() => ({})) : {};
            const bots = Array.isArray(agentsData.agents)
                ? agentsData.agents
                : (Array.isArray(agentsData.bots) ? agentsData.bots : []);

            const activeBot = bots.find(b => String(b.status || '').toLowerCase() === 'active') || bots[0] || null;
            if (!activeBot) {
                agentEl.textContent = 'None Created';
                agentEl.style.color = '#b45309';
                knowledgeEl.textContent = '0 indexed source(s)';
                widgetEl.textContent = 'Not Connected';
                widgetEl.style.color = '#64748b';
                return;
            }

            agentEl.textContent = activeBot.name || 'AI Agent';
            agentEl.style.color = '#0f172a';

            const botParam = `bot_id=${encodeURIComponent(activeBot.id)}`;
            const [knowRes, widgetRes, domainsRes] = await Promise.allSettled([
                fetch(`/api/knowledge/?${botParam}`, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' }),
                fetch(`/api/channels/widget/?${botParam}`, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' }),
                fetch(`/api/channels/widget/domains.php?${botParam}`, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            ]);

            if (knowRes.status === 'fulfilled' && knowRes.value.ok) {
                const knowData = await knowRes.value.json().catch(() => ({}));
                const docs = Array.isArray(knowData.documents) ? knowData.documents : [];
                const indexedCount = docs.filter(d => String(d.status || '').toUpperCase() === 'INDEXED').length;
                const failedCount = docs.filter(d => String(d.status || '').toUpperCase() === 'FAILED').length;
                knowledgeEl.textContent = `${indexedCount} indexed source(s)` + (failedCount > 0 ? ` (${failedCount} failed)` : '');
                knowledgeEl.style.color = indexedCount >= 1 ? '#166534' : '#b45309';
            } else {
                knowledgeEl.textContent = 'Unavailable';
            }

            let isConnected = false;
            if (domainsRes.status === 'fulfilled' && domainsRes.value.ok) {
                const domainsData = await domainsRes.value.json().catch(() => ({}));
                const domains = Array.isArray(domainsData.domains) ? domainsData.domains : [];
                isConnected = domains.some(d => {
                    const verified = Number(d.verified) === 1 || d.verified === true;
                    const host = String(d.domain || '').trim().toLowerCase();
                    return verified && host !== '' && !['localhost', '127.0.0.1', '::1'].includes(host);
                });
            }
            if (!isConnected && widgetRes.status === 'fulfilled' && widgetRes.value.ok) {
                const widgetData = await widgetRes.value.json().catch(() => ({}));
                const stats = widgetData.stats || {};
                if (Number(stats.total_conversations || 0) > 0 && isConnected) {
                    isConnected = true;
                }
            }

            widgetEl.textContent = isConnected ? 'Connected' : 'Not Connected';
            widgetEl.style.color = isConnected ? '#166534' : '#64748b';
        } catch (err) {
            console.warn('Workspace readiness load warning:', err);
        }
    }

    // Initialize Page (only run Home Dashboard analytics/readiness when on Home Dashboard)
    async function init() {
        const normPath = (window.location.pathname || '')
            .replace(/\/index\.html$/i, '')
            .replace(/\/+$/, '');
        const isHomeDashboard = normPath === '' || normPath === '/dashboard';
        if (!isHomeDashboard) {
            return;
        }

        if (window.__topbarReadyPromise) {
            await window.__topbarReadyPromise;
        } else {
            await new Promise(resolve => {
                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', resolve, { once: true });
                } else {
                    resolve();
                }
            });
            if (window.__topbarReadyPromise) {
                await window.__topbarReadyPromise;
            }
        }

        // Re-query topbar elements now that shared component has mounted
        userNameEl = document.getElementById('userName');
        userRoleEl = document.getElementById('userRole');
        userAvatarEl = document.getElementById('userAvatar');
        logoutButton = document.getElementById('logoutButton');
        datePickerBtn = document.getElementById('datePickerBtn');
        datePickerDropdown = document.getElementById('datePickerDropdown');
        dateRangeTextEl = document.getElementById('dateRangeText');

        if (logoutButton && !logoutButton.dataset.boundLogout) {
            logoutButton.dataset.boundLogout = 'true';
            logoutButton.addEventListener('click', logout);
        }

        const authenticated = await loadSession();
        if (authenticated) {
            setupDateRangeListeners();
            refreshDashboard('30d');
            loadRecentConversations();
            loadWorkspaceReadiness(authenticated);
        }
    }

    // Auto-refresh when returning to tab if onboarding was previously incomplete
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            const currentOrg = (window.__saasSession && window.__saasSession.organization) || null;
            if (currentOrg && !isOnboardingComplete(currentOrg)) {
                if (typeof window.__getSaasSession === 'function') {
                    window.__getSaasSession(true).then(freshData => {
                        if (freshData && freshData.organization && isOnboardingComplete(freshData.organization)) {
                            const bar = document.getElementById('workspaceReadinessBar');
                            if (bar) bar.remove();
                            const banner = document.getElementById('onboardingPromptBanner');
                            if (banner) banner.remove();
                        }
                    }).catch(() => {});
                }
            }
        }
    });

    // Expose helpers globally for testing and verification
    window.isOnboardingComplete = isOnboardingComplete;
    window.renderWorkspaceReadinessSkeleton = renderWorkspaceReadinessSkeleton;
    window.loadWorkspaceReadiness = loadWorkspaceReadiness;

    init();
})();
