/**
 * Monk IT X — Super Admin Platform Shell (Sidebar, Topbar & Session Guard)
 */

(() => {
    'use strict';

    if (!document.querySelector('script[src*="/assets/js/runtime-renderer.js"]')) {
        const rs = document.createElement('script');
        rs.src = '/assets/js/runtime-renderer.js';
        rs.defer = true;
        document.head.appendChild(rs);
    }

    /**
     * Synthesizes and plays a gentle, soft notification chime using the Web Audio API
     */
    function playAdminNotificationSound() {
        try {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx) return;
            const ctx = new AudioCtx();
            if (ctx.state === 'suspended') {
                ctx.resume();
            }

            const now = ctx.currentTime;

            // Tone 1 (659.25 Hz - E5)
            const osc1 = ctx.createOscillator();
            const gain1 = ctx.createGain();
            osc1.type = 'sine';
            osc1.frequency.setValueAtTime(659.25, now);
            gain1.gain.setValueAtTime(0, now);
            gain1.gain.linearRampToValueAtTime(0.12, now + 0.02);
            gain1.gain.exponentialRampToValueAtTime(0.0001, now + 0.4);
            osc1.connect(gain1);
            gain1.connect(ctx.destination);
            osc1.start(now);
            osc1.stop(now + 0.4);

            // Tone 2 (880 Hz - A5)
            const osc2 = ctx.createOscillator();
            const gain2 = ctx.createGain();
            osc2.type = 'sine';
            osc2.frequency.setValueAtTime(880, now + 0.12);
            gain2.gain.setValueAtTime(0, now + 0.12);
            gain2.gain.linearRampToValueAtTime(0.15, now + 0.15);
            gain2.gain.exponentialRampToValueAtTime(0.0001, now + 0.65);
            osc2.connect(gain2);
            gain2.connect(ctx.destination);
            osc2.start(now + 0.12);
            osc2.stop(now + 0.65);
        } catch (e) {
            console.warn('Admin audio playback error:', e);
        }
    }
    window.playAdminNotificationSound = playAdminNotificationSound;

    function formatAdminDateRange(range) {
        const now = new Date();
        const formatDate = (d) => {
            const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            const m = months[d.getMonth()];
            const day = String(d.getDate()).padStart(2, '0');
            const y = d.getFullYear();
            return `${m} ${day}, ${y}`;
        };

        if (range === 'today') {
            return formatDate(now);
        }
        if (range === 'yesterday') {
            const yest = new Date(now);
            yest.setDate(now.getDate() - 1);
            return formatDate(yest);
        }
        if (range === '7d') {
            const start = new Date(now);
            start.setDate(now.getDate() - 6);
            return `${formatDate(start)} - ${formatDate(now)}`;
        }
        if (range === 'this_month') {
            const start = new Date(now.getFullYear(), now.getMonth(), 1);
            const end = new Date(now.getFullYear(), now.getMonth() + 1, 0);
            return `${formatDate(start)} - ${formatDate(end)}`;
        }
        if (range === 'last_month') {
            const start = new Date(now.getFullYear(), now.getMonth() - 1, 1);
            const end = new Date(now.getFullYear(), now.getMonth(), 0);
            return `${formatDate(start)} - ${formatDate(end)}`;
        }
        // Default '30d'
        const start = new Date(now);
        start.setDate(now.getDate() - 29);
        return `${formatDate(start)} - ${formatDate(now)}`;
    }

    window.AdminShell = {
        adminUser: null,
        isSuperAdmin: false,
        csrfToken: '',
        activeModule: '',
        sessionPromise: null,

        getCsrfToken() {
            return this.csrfToken || (typeof window !== 'undefined' && window.AdminShell ? window.AdminShell.csrfToken : '');
        },

        getCsrfHeaders(customHeaders = {}) {
            const token = this.getCsrfToken();
            if (!token) {
                console.error('AdminShell: CSRF token is missing or admin session is uninitialized.');
                if (typeof this.showToast === 'function') {
                    this.showToast('Security token missing. Please refresh or log in again.', 'error');
                }
            }
            const headers = {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                ...customHeaders
            };
            if (token) {
                headers['X-CSRF-Token'] = token;
            }
            return headers;
        },

        _installFetchCsrfWrapper() {
            if (window.__adminFetchCsrfWrapped) return;
            window.__adminFetchCsrfWrapped = true;
            const _nativeFetch = window.fetch;
            const self = this;
            window.fetch = async function (resource, init = {}) {
                const options = { ...init };
                const method = (options.method || 'GET').toUpperCase();
                if (['POST', 'PUT', 'DELETE', 'PATCH'].includes(method)) {
                    const urlStr = typeof resource === 'string' ? resource : (resource && resource.url ? resource.url : '');
                    const isAdminApi = urlStr.startsWith('/api/') || urlStr.startsWith(window.location.origin + '/api/');
                    const isLoginEndpoint = urlStr.includes('/api/admin/auth/login.php') || urlStr.includes('/api/admin-login.php');
                    if (isAdminApi && !isLoginEndpoint) {
                        let token = self.getCsrfToken();
                        if (!token) {
                            try {
                                await self.verifySession(false);
                                token = self.getCsrfToken();
                            } catch (_) {}
                        }
                        if (token) {
                            if (options.headers instanceof Headers) {
                                if (!options.headers.has('X-CSRF-Token')) {
                                    options.headers.set('X-CSRF-Token', token);
                                }
                            } else if (Array.isArray(options.headers)) {
                                if (!options.headers.some(([k]) => k.toLowerCase() === 'x-csrf-token')) {
                                    options.headers.push(['X-CSRF-Token', token]);
                                }
                            } else {
                                options.headers = options.headers || {};
                                if (!options.headers['X-CSRF-Token'] && !options.headers['x-csrf-token']) {
                                    options.headers['X-CSRF-Token'] = token;
                                }
                            }
                        }
                    }
                }
                return _nativeFetch.call(this, resource, options);
            };
        },

        async init(currentModule = 'overview') {
            this._installFetchCsrfWrapper();
            this.activeModule = currentModule;
            const authenticated = await this.verifySession(false);
            if (!authenticated) return;

            this.renderSidebar();
            this.renderTopbar();

            if (!this._pageshowBound) {
                this._pageshowBound = true;
                window.addEventListener('pageshow', (event) => {
                    const navEntry = (typeof performance !== 'undefined' && performance.getEntriesByType)
                        ? performance.getEntriesByType('navigation')[0]
                        : null;
                    if (event.persisted || (navEntry && navEntry.type === 'back_forward')) {
                        this.verifySession(true);
                    }
                });
            }
        },

        async verifySession(force = false) {
            if (!force && this.csrfToken) return true;
            if (!force && this.sessionPromise) return this.sessionPromise;

            this.sessionPromise = (async () => {
                try {
                    const res = await fetch('/api/admin/auth/session.php', {
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { 'Accept': 'application/json', 'Cache-Control': 'no-cache' }
                    });
                    const data = await res.json();
                    if (!res.ok || !data.authenticated) {
                        this.adminUser = null;
                        this.csrfToken = '';
                        this.isSuperAdmin = false;
                        window.location.replace('/admin/login/');
                        return false;
                    }
                    this.adminUser = data.admin;
                    this.csrfToken = data.csrf_token || '';
                    this.isSuperAdmin = data.admin && (data.admin.role === 'super_admin' || data.admin.is_super_admin === true);
                    return true;
                } catch (_) {
                    this.adminUser = null;
                    this.csrfToken = '';
                    this.isSuperAdmin = false;
                    window.location.replace('/admin/login/');
                    return false;
                } finally {
                    this.sessionPromise = null;
                }
            })();

            return this.sessionPromise;
        },

        renderSidebar() {
            const sidebarEl = document.getElementById('adminSidebar');
            if (!sidebarEl) return;

            const svgIcon = (paths) => `
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg>
            `;

            const navItems = [
                { id: 'overview', label: 'Overview', icon: svgIcon('<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>'), url: '/admin/' },
                { id: 'tenants', label: 'Tenant Management', icon: svgIcon('<path d="M6 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18Z"/><path d="M6 12H4a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2"/><path d="M18 9h2a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-2"/><path d="M10 6h4"/><path d="M10 10h4"/><path d="M10 14h4"/><path d="M10 18h4"/>'), url: '/admin/tenants/' },
                { id: 'users', label: 'User Management', icon: svgIcon('<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>'), url: '/admin/users/' },
                { id: 'agents', label: 'AI Agent', icon: svgIcon('<path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/>'), url: '/admin/agents/' },
                { id: 'usage', label: 'Usage & Cost', icon: svgIcon('<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>'), url: '/admin/usage/' },
                { id: 'billing', label: 'Billing & Subscriptions', icon: svgIcon('<rect width="20" height="14" x="2" y="5" rx="2"/><line x1="2" x2="22" y1="10" y2="10"/>'), url: '/admin/billing/' },
                { id: 'subscriptions', label: 'Subscriptions', icon: svgIcon('<path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>'), url: '/admin/subscriptions/' },
                { id: 'conversations', label: 'Conversations', icon: svgIcon('<path d="M14 9a2 2 0 0 1-2 2H6l-4 4V4c0-1.1.9-2 2-2h8a2 2 0 0 1 2 2z"/><path d="M18 9h2a2 2 0 0 1 2 2v11l-4-4h-6a2 2 0 0 1-2-2v-1"/>'), url: '/admin/conversations/' },
                { id: 'integrations', label: 'Integrations', icon: svgIcon('<rect width="7" height="7" x="14" y="3" rx="1"/><path d="M10 21V8a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1v12a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-5a1 1 0 0 0-1-1H3"/>'), url: '/admin/integrations/' },
                { id: 'support', label: 'Support Tickets', icon: svgIcon('<path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/>'), url: '/admin/support/' },
                { id: 'team', label: 'Admin Team & Staff', icon: svgIcon('<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/>'), url: '/admin/team/' },
                { id: 'settings', label: 'System Settings', icon: svgIcon('<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>'), url: '/admin/settings/' },
                { id: 'audit', label: 'Audit Logs', icon: svgIcon('<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>'), url: '/admin/audit/' }
            ];

            let navHtml = `
                <a href="/admin/" class="admin-sidebar-brand">
                    <div class="admin-brand-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#ffffff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/></svg>
                    </div>
                    <div>
                        <div class="admin-brand-title">Monk IT <span style="color:#818cf8;">X</span></div>
                        <span class="admin-brand-badge">${this.isSuperAdmin ? 'Super Admin' : 'Sub Admin'}</span>
                    </div>
                </a>
                <nav class="admin-nav-group">
                    <div class="admin-nav-header">Platform Control</div>
            `;

            navItems.forEach(item => {
                const isActive = item.id === this.activeModule ? 'active' : '';
                navHtml += `
                    <a href="${item.url}" class="admin-nav-item ${isActive}">
                        <span class="admin-nav-icon">${item.icon}</span>
                        <span>${item.label}</span>
                    </a>
                `;
            });

            navHtml += `
                    <div class="admin-nav-header" style="margin-top:16px;">External</div>
                    <a href="/dashboard/" target="_blank" class="admin-nav-item">
                        <span class="admin-nav-icon">${svgIcon('<path d="M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z"/><path d="m12 15-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z"/><path d="M9 12H4s.55-3.03 2-4c1.62-1.08 5 0 5 0"/><path d="M12 9v5s3.03-.55 4-2c1.08-1.62 0-5 0-5"/>')}</span>
                        <span>Customer Portal</span>
                    </a>
                    <a href="/" target="_blank" class="admin-nav-item">
                        <span class="admin-nav-icon">${svgIcon('<circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/>')}</span>
                        <span>Marketing Site</span>
                    </a>
                </nav>
            `;

            sidebarEl.innerHTML = navHtml;
        },

        renderTopbar() {
            const topbarEl = document.getElementById('adminTopbar');
            if (!topbarEl) return;

            const adminName = this.adminUser ? this.adminUser.name : 'Super Admin';
            const adminEmail = this.adminUser ? this.adminUser.email : '';
            const initials = adminName.split(' ').map(w => w.charAt(0).toUpperCase()).slice(0, 2).join('') || 'SA';
            const roleBadge = this.isSuperAdmin
                ? '<span class="badge badge-info" style="font-size:0.65rem; padding:2px 6px;">Super Admin</span>'
                : '<span class="badge badge-neutral" style="font-size:0.65rem; padding:2px 6px;">Sub Admin</span>';

            const savedRange = localStorage.getItem('admin_date_range') || '30d';
            const initialDateLabel = formatAdminDateRange(savedRange);

            topbarEl.innerHTML = `
                <div class="admin-topbar-left">
                    <button type="button" class="btn-admin-sidebar-toggle" id="adminSidebarToggle" aria-label="Toggle navigation">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="3" y1="12" x2="21" y2="12"></line>
                            <line x1="3" y1="6" x2="21" y2="6"></line>
                            <line x1="3" y1="18" x2="21" y2="18"></line>
                        </svg>
                    </button>
                    <div class="admin-topbar-search">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="11" cy="11" r="8"></circle>
                            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                        </svg>
                        <input type="text" id="adminGlobalSearch" class="admin-search-input" placeholder="Search tenants, users, conversations..." aria-label="Global search">
                    </div>
                </div>

                <div class="admin-topbar-right">
                    <!-- Calendar Date Range Filter -->
                    <div class="admin-date-picker-container" id="adminDatePickerContainer">
                        <button type="button" class="admin-date-picker-btn" id="adminDatePickerBtn" aria-label="Select date range" aria-expanded="false" aria-haspopup="true">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                                <line x1="16" y1="2" x2="16" y2="6"></line>
                                <line x1="8" y1="2" x2="8" y2="6"></line>
                                <line x1="3" y1="10" x2="21" y2="10"></line>
                            </svg>
                            <span id="adminDateRangeText">${initialDateLabel}</span>
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <polyline points="6 9 12 15 18 9"></polyline>
                            </svg>
                        </button>
                        <div class="admin-date-picker-dropdown" id="adminDatePickerDropdown" role="menu">
                            <div class="admin-date-picker-option ${savedRange === 'today' ? 'active' : ''}" data-range="today" role="menuitem" tabindex="0">Today</div>
                            <div class="admin-date-picker-option ${savedRange === 'yesterday' ? 'active' : ''}" data-range="yesterday" role="menuitem" tabindex="0">Yesterday</div>
                            <div class="admin-date-picker-option ${savedRange === '7d' ? 'active' : ''}" data-range="7d" role="menuitem" tabindex="0">Last 7 Days</div>
                            <div class="admin-date-picker-option ${savedRange === '30d' ? 'active' : ''}" data-range="30d" role="menuitem" tabindex="0">Last 30 Days</div>
                            <div class="admin-date-picker-option ${savedRange === 'this_month' ? 'active' : ''}" data-range="this_month" role="menuitem" tabindex="0">This Month</div>
                            <div class="admin-date-picker-option ${savedRange === 'last_month' ? 'active' : ''}" data-range="last_month" role="menuitem" tabindex="0">Last Month</div>
                        </div>
                    </div>

                    <!-- Notification Bell & Dropdown -->
                    <div class="admin-notif-container" id="adminNotifContainer">
                        <button type="button" class="admin-notif-bell-btn" id="adminNotifBellBtn" aria-label="Notifications" aria-expanded="false" aria-haspopup="true">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                                <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                            </svg>
                            <span class="admin-notif-badge-dot" id="adminNotifBadgeDot"></span>
                        </button>
                        <div class="admin-notif-dropdown" id="adminNotifDropdown" role="region" aria-label="Admin Notifications">
                            <div class="admin-notif-header">
                                <div class="admin-notif-header-title">
                                    <span>Notifications</span>
                                    <span class="admin-notif-count-badge zero" id="adminNotifCountBadge">0 new</span>
                                </div>
                                <button type="button" class="admin-notif-mark-read-btn" id="adminMarkAllNotifsRead">Mark all as read</button>
                            </div>
                            <div class="admin-notif-body" id="adminNotifList">
                                <div style="padding: 24px; text-align: center; color: #94a3b8; font-size: 13px;">Loading notifications...</div>
                            </div>
                            <div class="admin-notif-footer">
                                <button type="button" class="admin-notif-footer-btn" id="btnAdminNotifViewMore">View more</button>
                            </div>
                        </div>
                    </div>

                    <!-- Super Admin Profile Chip & Menu -->
                    <div class="admin-profile-container" id="adminProfileContainer">
                        <button type="button" class="admin-profile-btn" id="adminProfileBtn" aria-label="Admin profile menu" aria-expanded="false" aria-haspopup="true">
                            <div class="admin-profile-avatar">${initials}</div>
                            <span class="admin-profile-name">${adminName}</span>
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <polyline points="6 9 12 15 18 9"></polyline>
                            </svg>
                        </button>
                        <div class="admin-profile-dropdown" id="adminProfileDropdown" role="menu">
                            <div class="admin-profile-dropdown-header">
                                <div class="admin-profile-header-name">${adminName}</div>
                                <div class="admin-profile-header-email">${adminEmail}</div>
                                <div style="margin-top:4px;">${roleBadge}</div>
                            </div>
                            <div class="admin-profile-dropdown-divider"></div>
                            <a href="/admin/team/" class="admin-profile-dropdown-item" role="menuitem">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                                <span>Admin Team</span>
                            </a>
                            <a href="/admin/settings/" class="admin-profile-dropdown-item" role="menuitem">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>
                                <span>Platform Settings</span>
                            </a>
                            <div class="admin-profile-dropdown-divider"></div>
                            <button type="button" class="admin-profile-dropdown-item item-danger" id="adminLogoutBtn" role="menuitem">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                                <span>Logout</span>
                            </button>
                        </div>
                    </div>
                </div>
            `;

            // Mobile sidebar toggle & backdrop initialization
            const sidebarEl = document.getElementById('adminSidebar');
            const toggleBtn = document.getElementById('adminSidebarToggle');

            let backdropEl = document.getElementById('adminSidebarBackdrop');
            if (!backdropEl) {
                backdropEl = document.createElement('div');
                backdropEl.id = 'adminSidebarBackdrop';
                backdropEl.className = 'admin-sidebar-backdrop';
                document.body.appendChild(backdropEl);
            }

            const closeSidebar = () => {
                sidebarEl?.classList.remove('open');
                backdropEl?.classList.remove('active');
            };

            const toggleSidebar = () => {
                const isOpen = sidebarEl?.classList.toggle('open');
                backdropEl?.classList.toggle('active', !!isOpen);
            };

            toggleBtn?.addEventListener('click', toggleSidebar);
            backdropEl?.addEventListener('click', closeSidebar);

            // Auto-close on mobile/tablet viewports
            sidebarEl?.querySelectorAll('.admin-nav-item').forEach(link => {
                link.addEventListener('click', () => {
                    if (window.innerWidth <= 900) {
                        closeSidebar();
                    }
                });
            });

            // Global search Enter key navigation
            const searchInput = document.getElementById('adminGlobalSearch');
            if (searchInput) {
                searchInput.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') {
                        const q = searchInput.value.trim();
                        if (q) {
                            window.location.href = `/admin/tenants/?search=${encodeURIComponent(q)}`;
                        }
                    }
                });
            }

            // Close on escape key press
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') {
                    if (sidebarEl?.classList.contains('open')) closeSidebar();
                    document.getElementById('adminDatePickerDropdown')?.classList.remove('show');
                    document.getElementById('adminNotifDropdown')?.classList.remove('show');
                    document.getElementById('adminProfileDropdown')?.classList.remove('show');
                }
            });

            // Initialize Sub-components
            this.initDatePicker();
            this.initNotifications();
            this.initProfileDropdown();

            document.getElementById('adminLogoutBtn')?.addEventListener('click', async () => {
                const token = this.getCsrfToken();
                this.adminUser = null;
                this.csrfToken = '';
                this.isSuperAdmin = false;
                try {
                    await fetch('/api/admin/auth/logout.php', {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: token ? { 'X-CSRF-Token': token } : {}
                    });
                } finally {
                    window.location.replace('/admin/login/');
                }
            });
        },

        initDatePicker() {
            const datePickerBtn = document.getElementById('adminDatePickerBtn');
            const datePickerDropdown = document.getElementById('adminDatePickerDropdown');
            const dateRangeTextEl = document.getElementById('adminDateRangeText');

            if (!datePickerBtn || !datePickerDropdown || datePickerBtn.dataset.boundDatePicker) {
                return;
            }
            datePickerBtn.dataset.boundDatePicker = 'true';

            datePickerBtn.addEventListener('click', (e) => {
                e.stopPropagation();

                // Close other dropdowns
                document.getElementById('adminNotifDropdown')?.classList.remove('show');
                document.getElementById('adminProfileDropdown')?.classList.remove('show');

                const isExpanded = datePickerDropdown.classList.contains('show');
                datePickerDropdown.classList.toggle('show', !isExpanded);
                datePickerBtn.setAttribute('aria-expanded', String(!isExpanded));
            });

            const options = datePickerDropdown.querySelectorAll('.admin-date-picker-option');
            options.forEach(opt => {
                const selectOption = () => {
                    options.forEach(o => o.classList.remove('active'));
                    opt.classList.add('active');

                    const range = opt.getAttribute('data-range') || '30d';
                    const label = formatAdminDateRange(range);
                    if (dateRangeTextEl) {
                        dateRangeTextEl.textContent = label;
                    }

                    datePickerDropdown.classList.remove('show');
                    datePickerBtn.setAttribute('aria-expanded', 'false');

                    localStorage.setItem('admin_date_range', range);
                    window.dispatchEvent(new CustomEvent('admin:daterangechange', { detail: { range, label } }));
                    if (typeof window.__onAdminDateRangeChange === 'function') {
                        window.__onAdminDateRangeChange(range, label);
                    }
                };

                opt.addEventListener('click', selectOption);
                opt.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        selectOption();
                    }
                });
            });

            document.addEventListener('click', (e) => {
                if (!datePickerDropdown.contains(e.target) && !datePickerBtn.contains(e.target)) {
                    datePickerDropdown.classList.remove('show');
                    datePickerBtn.setAttribute('aria-expanded', 'false');
                }
            });
        },

        initProfileDropdown() {
            const profileBtn = document.getElementById('adminProfileBtn');
            const profileDropdown = document.getElementById('adminProfileDropdown');

            if (!profileBtn || !profileDropdown || profileBtn.dataset.boundProfile) {
                return;
            }
            profileBtn.dataset.boundProfile = 'true';

            profileBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                document.getElementById('adminDatePickerDropdown')?.classList.remove('show');
                document.getElementById('adminNotifDropdown')?.classList.remove('show');

                const isExpanded = profileDropdown.classList.contains('show');
                profileDropdown.classList.toggle('show', !isExpanded);
                profileBtn.setAttribute('aria-expanded', String(!isExpanded));
            });

            document.addEventListener('click', (e) => {
                if (!profileDropdown.contains(e.target) && !profileBtn.contains(e.target)) {
                    profileDropdown.classList.remove('show');
                    profileBtn.setAttribute('aria-expanded', 'false');
                }
            });
        },

        initNotifications() {
            const notifBellBtn = document.getElementById('adminNotifBellBtn');
            const notifDropdown = document.getElementById('adminNotifDropdown');
            const notifBadgeDot = document.getElementById('adminNotifBadgeDot');
            const notifCountBadge = document.getElementById('adminNotifCountBadge');
            const markAllNotifsRead = document.getElementById('adminMarkAllNotifsRead');
            const notifList = document.getElementById('adminNotifList');
            const btnViewMore = document.getElementById('btnAdminNotifViewMore');

            if (!notifBellBtn || !notifDropdown || notifBellBtn.dataset.boundNotif) {
                return;
            }
            notifBellBtn.dataset.boundNotif = 'true';

            let notifOffset = 0;
            const NOTIF_LIMIT = 5;
            let isLoading = false;
            let hasMore = true;
            let lastKnownUnreadCount = null;
            let isInitialLoad = true;

            function renderEmptyState() {
                if (notifList) {
                    notifList.innerHTML = `
                        <div class="admin-notif-empty-state">
                            <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.75">
                                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                                <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                            </svg>
                            <p class="admin-notif-empty-title">No new notifications</p>
                            <span class="admin-notif-empty-desc">You're all caught up!</span>
                        </div>
                    `;
                }
                if (btnViewMore) {
                    btnViewMore.style.display = 'none';
                }
            }

            function getNotifIconSvg(type) {
                if (type === 'tenant') {
                    return `
                        <div class="admin-notif-icon-wrap admin-notif-icon-tenant">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M6 22V4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v18Z"></path>
                                <path d="M6 12H4a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2"></path>
                                <path d="M18 9h2a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2h-2"></path>
                                <path d="M10 6h4"></path>
                                <path d="M10 10h4"></path>
                            </svg>
                        </div>
                    `;
                }
                if (type === 'ticket') {
                    return `
                        <div class="admin-notif-icon-wrap admin-notif-icon-ticket">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"></path>
                                <path d="M13 5v2"></path>
                                <path d="M13 17v2"></path>
                                <path d="M13 11v2"></path>
                            </svg>
                        </div>
                    `;
                }
                if (type === 'billing') {
                    return `
                        <div class="admin-notif-icon-wrap admin-notif-icon-billing">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect width="20" height="14" x="2" y="5" rx="2"></rect>
                                <line x1="2" x2="22" y1="10" y2="10"></line>
                            </svg>
                        </div>
                    `;
                }
                if (type === 'agent') {
                    return `
                        <div class="admin-notif-icon-wrap admin-notif-icon-agent">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="11" width="18" height="10" rx="2"></rect>
                                <circle cx="12" cy="5" r="2"></circle>
                                <path d="M12 7v4"></path>
                                <line x1="8" y1="16" x2="8" y2="16"></line>
                                <line x1="16" y1="16" x2="16" y2="16"></line>
                            </svg>
                        </div>
                    `;
                }
                if (type === 'user') {
                    return `
                        <div class="admin-notif-icon-wrap admin-notif-icon-user">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                                <circle cx="9" cy="7" r="4"></circle>
                                <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path>
                                <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                            </svg>
                        </div>
                    `;
                }
                return `
                    <div class="admin-notif-icon-wrap admin-notif-icon-security">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                        </svg>
                    </div>
                `;
            }

            function escapeText(str) {
                return String(str || '')
                    .replaceAll('&', '&amp;')
                    .replaceAll('<', '&lt;')
                    .replaceAll('>', '&gt;')
                    .replaceAll('"', '&quot;')
                    .replaceAll("'", '&#039;');
            }

            async function fetchNotifications(append = false) {
                if (isLoading) return;
                isLoading = true;

                if (btnViewMore) {
                    btnViewMore.disabled = true;
                    if (append) btnViewMore.textContent = 'Loading...';
                }

                if (!append && notifList) {
                    notifList.innerHTML = `<div style="padding: 24px; text-align: center; color: #94a3b8; font-size: 13px;">Loading notifications...</div>`;
                }

                try {
                    const res = await fetch(`/api/admin/notifications/?unread_only=1&limit=${NOTIF_LIMIT}&offset=${notifOffset}`);
                    const data = await res.json();

                    if (!res.ok || !data.success) {
                        throw new Error(data.error || 'Failed to load notifications');
                    }

                    hasMore = Boolean(data.has_more);

                    if (!append) {
                        const unread = Number(data.unread_count || 0);
                        lastKnownUnreadCount = unread;
                        if (notifCountBadge) {
                            if (unread > 0) {
                                notifCountBadge.textContent = `${unread} new`;
                                notifCountBadge.classList.remove('zero');
                            } else {
                                notifCountBadge.textContent = '0 new';
                                notifCountBadge.classList.add('zero');
                            }
                        }
                        if (notifBadgeDot) {
                            notifBadgeDot.style.display = unread > 0 ? 'block' : 'none';
                        }
                    }

                    const items = Array.isArray(data.notifications) ? data.notifications : [];

                    if (!append && items.length === 0) {
                        renderEmptyState();
                        return;
                    }

                    const html = items.map(n => `
                        <div class="admin-notif-item ${n.unread ? 'unread' : ''}" data-id="${escapeText(n.id)}" data-link="${escapeText(n.link)}" role="button" tabindex="0">
                            ${getNotifIconSvg(n.type)}
                            <div class="admin-notif-content">
                                <div class="admin-notif-title">${escapeText(n.title)}</div>
                                <div class="admin-notif-desc">${escapeText(n.description)}</div>
                                <div class="admin-notif-time">${escapeText(n.time_ago)}</div>
                            </div>
                            <span class="admin-notif-unread-dot"></span>
                        </div>
                    `).join('');

                    if (notifList) {
                        if (append) {
                            notifList.insertAdjacentHTML('beforeend', html);
                        } else {
                            notifList.innerHTML = html;
                        }
                        bindItemClicks();
                    }

                    if (btnViewMore) {
                        btnViewMore.style.display = 'block';
                        if (hasMore) {
                            btnViewMore.textContent = 'View more';
                            btnViewMore.disabled = false;
                        } else {
                            btnViewMore.textContent = 'No more notifications';
                            btnViewMore.disabled = true;
                        }
                    }

                } catch (err) {
                    console.error('Admin notifications load error:', err);
                    if (!append && notifList) {
                        notifList.innerHTML = `<div style="padding: 20px; text-align: center; color: #dc2626; font-size: 13px;">Failed to load notifications</div>`;
                    }
                } finally {
                    isLoading = false;
                }
            }

            function bindItemClicks() {
                if (!notifList) return;
                const items = notifList.querySelectorAll('.admin-notif-item:not([data-bound-click="true"])');
                items.forEach(item => {
                    item.dataset.boundClick = 'true';
                    const handleClick = async () => {
                        const id = item.getAttribute('data-id');
                        const link = item.getAttribute('data-link');

                        try {
                            fetch('/api/admin/notifications/', {
                                method: 'POST',
                                headers: AdminShell.getCsrfHeaders(),
                                body: JSON.stringify({ action: 'mark_read', id: id })
                            }).catch(() => {});
                        } catch (e) {}

                        // Smoothly remove item
                        item.style.transition = 'opacity 0.2s ease, transform 0.2s ease';
                        item.style.opacity = '0';
                        item.style.transform = 'translateX(10px)';
                        setTimeout(() => {
                            item.remove();
                            const remaining = notifList.querySelectorAll('.admin-notif-item');
                            if (remaining.length === 0) {
                                renderEmptyState();
                                if (notifCountBadge) {
                                    notifCountBadge.textContent = '0 new';
                                    notifCountBadge.classList.add('zero');
                                }
                                if (notifBadgeDot) {
                                    notifBadgeDot.style.display = 'none';
                                }
                            } else {
                                if (notifCountBadge) {
                                    notifCountBadge.textContent = `${remaining.length} new`;
                                    notifCountBadge.classList.remove('zero');
                                }
                            }
                        }, 200);

                        if (link) {
                            notifDropdown.classList.remove('show');
                            notifBellBtn.setAttribute('aria-expanded', 'false');
                            window.location.href = link;
                        }
                    };

                    item.addEventListener('click', handleClick);
                    item.addEventListener('keydown', (e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            handleClick();
                        }
                    });
                });
            }

            notifBellBtn.addEventListener('click', (e) => {
                e.stopPropagation();

                document.getElementById('adminDatePickerDropdown')?.classList.remove('show');
                document.getElementById('adminProfileDropdown')?.classList.remove('show');

                const isExpanded = notifDropdown.classList.contains('show');
                if (isExpanded) {
                    notifDropdown.classList.remove('show');
                    notifBellBtn.setAttribute('aria-expanded', 'false');
                } else {
                    notifDropdown.classList.add('show');
                    notifBellBtn.setAttribute('aria-expanded', 'true');
                    notifOffset = 0;
                    fetchNotifications(false);
                }
            });

            if (btnViewMore) {
                btnViewMore.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    if (hasMore && !isLoading) {
                        notifOffset += NOTIF_LIMIT;
                        fetchNotifications(true);
                    }
                });
            }

            if (markAllNotifsRead) {
                markAllNotifsRead.addEventListener('click', async (e) => {
                    e.stopPropagation();
                    renderEmptyState();
                    if (notifCountBadge) {
                        notifCountBadge.textContent = '0 new';
                        notifCountBadge.classList.add('zero');
                    }
                    if (notifBadgeDot) {
                        notifBadgeDot.style.display = 'none';
                    }
                    lastKnownUnreadCount = 0;

                    try {
                        await fetch('/api/admin/notifications/', {
                            method: 'POST',
                            headers: AdminShell.getCsrfHeaders(),
                            body: JSON.stringify({ action: 'mark_all_read' })
                        });
                    } catch (err) {
                        console.error('Error marking all admin notifications read:', err);
                    }
                });
            }

            document.addEventListener('click', (e) => {
                if (!notifDropdown.contains(e.target) && !notifBellBtn.contains(e.target)) {
                    notifDropdown.classList.remove('show');
                    notifBellBtn.setAttribute('aria-expanded', 'false');
                }
            });

            // Background polling for incoming admin notifications & soft audio alert
            async function checkIncomingAdminNotifications() {
                try {
                    const res = await fetch('/api/admin/notifications/?unread_only=1&limit=1');
                    const data = await res.json();
                    if (!res.ok || !data.success) return;

                    const currentUnread = Number(data.unread_count || 0);

                    if (isInitialLoad) {
                        lastKnownUnreadCount = currentUnread;
                        isInitialLoad = false;
                    } else if (lastKnownUnreadCount !== null && currentUnread > lastKnownUnreadCount) {
                        // Play soft audio alert
                        playAdminNotificationSound();

                        // If dropdown is open, reload items
                        if (notifDropdown && notifDropdown.classList.contains('show')) {
                            notifOffset = 0;
                            fetchNotifications(false);
                        }
                    }

                    lastKnownUnreadCount = currentUnread;

                    if (notifCountBadge) {
                        if (currentUnread > 0) {
                            notifCountBadge.textContent = `${currentUnread} new`;
                            notifCountBadge.classList.remove('zero');
                        } else {
                            notifCountBadge.textContent = '0 new';
                            notifCountBadge.classList.add('zero');
                        }
                    }
                    if (notifBadgeDot) {
                        notifBadgeDot.style.display = currentUnread > 0 ? 'block' : 'none';
                    }
                } catch (e) {}
            }

            // Initial fetch to get badge dot and count
            fetchNotifications(false);

            // Poll every 30 seconds for platform-wide alerts
            setInterval(checkIncomingAdminNotifications, 30000);
        },

        showToast(message, type = 'success') {
            let container = document.getElementById('adminToastContainer');
            if (!container) {
                container = document.createElement('div');
                container.id = 'adminToastContainer';
                container.className = 'admin-toast-wrap';
                document.body.appendChild(container);
            }

            const toast = document.createElement('div');
            toast.className = `admin-toast admin-toast-${type}`;
            const iconSvg = type === 'success'
                ? '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>'
                : '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';
            toast.innerHTML = `<span class="admin-toast-icon" style="display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">${iconSvg}</span><span>${message}</span>`;
            container.appendChild(toast);

            setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transition = 'opacity 0.3s ease';
                setTimeout(() => toast.remove(), 300);
            }, 3500);
        },

        confirmAction(options = {}) {
            const {
                title = 'Confirm Action',
                message = 'Are you sure you want to continue?',
                confirmText = 'Confirm',
                cancelText = 'Cancel',
                danger = false,
            } = typeof options === 'string' ? { message: options } : options;

            return new Promise((resolve) => {
                let dialog = document.getElementById('adminSharedConfirmDialog');
                if (!dialog) {
                    dialog = document.createElement('dialog');
                    dialog.id = 'adminSharedConfirmDialog';
                    dialog.className = 'admin-confirm-dialog';
                    dialog.setAttribute('aria-labelledby', 'adminConfirmDialogTitle');
                    dialog.innerHTML = `
                        <form method="dialog">
                            <div class="admin-confirm-header">
                                <h1 id="adminConfirmDialogTitle"></h1>
                            </div>
                            <div class="admin-confirm-body" id="adminConfirmDialogBody"></div>
                            <div class="admin-confirm-actions">
                                <button type="submit" value="cancel" class="btn-admin btn-admin-secondary btn-admin-sm" id="adminConfirmCancelBtn" autofocus>Cancel</button>
                                <button type="submit" value="confirm" class="btn-admin btn-admin-primary btn-admin-sm" id="adminConfirmOkBtn">Confirm</button>
                            </div>
                        </form>
                    `;
                    document.body.appendChild(dialog);
                }

                if (typeof dialog.showModal !== 'function') {
                    resolve(false);
                    return;
                }

                const titleEl = document.getElementById('adminConfirmDialogTitle');
                const bodyEl = document.getElementById('adminConfirmDialogBody');
                const cancelBtn = document.getElementById('adminConfirmCancelBtn');
                const okBtn = document.getElementById('adminConfirmOkBtn');

                if (titleEl) titleEl.textContent = title;
                if (bodyEl) bodyEl.textContent = message;
                if (cancelBtn) cancelBtn.textContent = cancelText;
                if (okBtn) {
                    okBtn.textContent = confirmText;
                    okBtn.className = `btn-admin btn-admin-sm ${danger ? 'btn-admin-danger' : 'btn-admin-primary'}`;
                }

                const onClose = () => {
                    const confirmed = dialog.returnValue === 'confirm';
                    dialog.returnValue = '';
                    dialog.removeEventListener('close', onClose);
                    resolve(confirmed);
                };
                dialog.addEventListener('close', onClose);
                dialog.returnValue = '';
                dialog.showModal();
            });
        }
    };
})();
