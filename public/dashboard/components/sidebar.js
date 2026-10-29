(() => {

    'use strict';

    const ROUTE_HEADINGS = {
        'dashboard': 'Dashboard',
        'agents': 'AI Agents',
        'knowledge': 'Knowledge Base',
        'conversations': 'Conversations',
        'leads': 'Contacts & Leads',
        'channels': 'Channels',
        'integrations': 'Integrations',
        'automation': 'Automation',
        'analytics': 'Analytics',
        'team': 'Team',
        'billing': 'Billing',
        'settings': 'Settings'
    };

    const menuItems = [
        {
            page: 'dashboard',
            label: 'Dashboard',
            href: '/dashboard/',
            icon: 'dashboard'
        },
        {
            page: 'agents',
            label: 'AI Agents',
            href: '/dashboard/agents/',
            icon: 'agents'
        },
        {
            page: 'knowledge',
            label: 'Knowledge Base',
            href: '/dashboard/knowledge/',
            icon: 'knowledge'
        },
        {
            page: 'conversations',
            label: 'Conversations',
            href: '/dashboard/conversations/',
            icon: 'conversations'
        },
        {
            page: 'leads',
            label: 'Contacts & Leads',
            href: '/dashboard/leads/',
            icon: 'leads'
        },
        {
            page: 'channels',
            label: 'Channels',
            href: '/dashboard/channels/',
            icon: 'channels'
        },
        {
            page: 'integrations',
            label: 'Integrations',
            href: '/dashboard/integrations/',
            icon: 'integrations'
        },
        {
            page: 'automation',
            label: 'Automation',
            href: '/dashboard/automation/',
            icon: 'automation'
        },
        {
            page: 'analytics',
            label: 'Analytics',
            href: '/dashboard/analytics/',
            icon: 'analytics'
        },
        {
            page: 'team',
            label: 'Team',
            href: '/dashboard/team/',
            icon: 'team'
        },
        {
            page: 'billing',
            label: 'Billing',
            href: '/dashboard/billing/',
            icon: 'billing'
        },
        {
            page: 'settings',
            label: 'Settings',
            href: '/dashboard/settings/',
            icon: 'settings'
        }
    ];

    const svgIcon = (paths) => `<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg>`;

    const icons = {
        dashboard: svgIcon('<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>'),
        agents: svgIcon('<path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/>'),
        spark: svgIcon('<path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/>'),
        bot: svgIcon('<path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/>'),
        knowledge: svgIcon('<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>'),
        book: svgIcon('<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>'),
        conversations: svgIcon('<path d="M14 9a2 2 0 0 1-2 2H6l-4 4V4c0-1.1.9-2 2-2h8a2 2 0 0 1 2 2z"/><path d="M18 9h2a2 2 0 0 1 2 2v11l-4-4h-6a2 2 0 0 1-2-2v-1"/>'),
        chat: svgIcon('<path d="M14 9a2 2 0 0 1-2 2H6l-4 4V4c0-1.1.9-2 2-2h8a2 2 0 0 1 2 2z"/><path d="M18 9h2a2 2 0 0 1 2 2v11l-4-4h-6a2 2 0 0 1-2-2v-1"/>'),
        leads: svgIcon('<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>'),
        users: svgIcon('<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>'),
        channels: svgIcon('<path d="M4.9 19.1C1 15.2 1 8.8 4.9 4.9"/><path d="M7.8 16.2c-2.3-2.3-2.3-6.1 0-8.5"/><circle cx="12" cy="12" r="2"/><path d="M16.2 7.8c2.3 2.3 2.3 6.1 0 8.5"/><path d="M19.1 4.9C23 8.8 23 15.1 19.1 19"/>'),
        link: svgIcon('<path d="M4.9 19.1C1 15.2 1 8.8 4.9 4.9"/><path d="M7.8 16.2c-2.3-2.3-2.3-6.1 0-8.5"/><circle cx="12" cy="12" r="2"/><path d="M16.2 7.8c2.3 2.3 2.3 6.1 0 8.5"/><path d="M19.1 4.9C23 8.8 23 15.1 19.1 19"/>'),
        integrations: svgIcon('<rect width="7" height="7" x="14" y="3" rx="1"/><path d="M10 21V8a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1v12a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-5a1 1 0 0 0-1-1H3"/>'),
        grid: svgIcon('<rect width="7" height="7" x="14" y="3" rx="1"/><path d="M10 21V8a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1v12a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-5a1 1 0 0 0-1-1H3"/>'),
        automation: svgIcon('<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>'),
        zap: svgIcon('<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>'),
        analytics: svgIcon('<path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>'),
        chart: svgIcon('<path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>'),
        team: svgIcon('<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/>'),
        user: svgIcon('<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><polyline points="16 11 18 13 22 9"/>'),
        billing: svgIcon('<rect width="20" height="14" x="2" y="5" rx="2"/><line x1="2" x2="22" y1="10" y2="10"/>'),
        card: svgIcon('<rect width="20" height="14" x="2" y="5" rx="2"/><line x1="2" x2="22" y1="10" y2="10"/>'),
        settings: svgIcon('<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>')
    };

    /**
     * Resolves the current route module and heading
     */
    function getCurrentRouteInfo() {
        const path = (window.location.pathname || '')
            .replace(/\/index\.html$/i, '')
            .replace(/\/+$/, '');

        if (!path || path === '/dashboard') {
            return {
                page: 'dashboard',
                heading: 'Dashboard',
                breadcrumb: 'Dashboard'
            };
        }

        const match = path.match(/^\/dashboard\/([^/]+)(?:\/(.*))?$/i);
        if (match) {
            const moduleKey = match[1].toLowerCase();
            const heading = ROUTE_HEADINGS[moduleKey];
            if (heading) {
                return {
                    page: moduleKey,
                    heading: heading,
                    breadcrumb: `Dashboard / ${heading}`,
                    subRoute: match[2] || ''
                };
            }
        }

        return {
            page: 'dashboard',
            heading: 'Dashboard',
            breadcrumb: 'Dashboard'
        };
    }

    /**
     * Safely derives user display name with email and neutral fallbacks
     */
    function getDisplayName(user) {
        if (!user) return 'Account';
        if (typeof user.name === 'string' && user.name.trim()) {
            return user.name.trim();
        }
        if (typeof user.email === 'string' && user.email.trim()) {
            return user.email.trim();
        }
        return 'Account';
    }

    /**
     * Safely generates initials from display name:
     * - Multi-word: First letter of first name + First letter of last name ("Tarun Owner" -> "TO", "Amit Sharma" -> "AS")
     * - Single-word: First letter only ("Priya" -> "P", "Tarun" -> "T")
     * - Handles non-Latin characters, multiple spaces, and empty fallbacks
     */
    function getInitials(name) {
        if (!name || typeof name !== 'string') return 'A';
        const trimmed = name.trim();
        if (!trimmed) return 'A';

        let text = trimmed;
        if (text.includes('@') && !text.includes(' ')) {
            text = text.split('@')[0];
        }

        const parts = text.split(/\s+/).filter(Boolean);
        if (parts.length === 0) return 'A';

        if (parts.length === 1) {
            const chars = Array.from(parts[0]);
            return chars.length > 0 ? chars[0].toUpperCase() : 'A';
        }

        const firstChar = Array.from(parts[0])[0] || '';
        const lastChar = Array.from(parts[parts.length - 1])[0] || '';
        return (firstChar + lastChar).toUpperCase();
    }

    // Expose utility functions globally for tests and other scripts
    window.getDisplayName = getDisplayName;
    window.getInitials = getInitials;

    /**
     * Fetch authenticated session once and cache it in window.__saasSession
     */
    window.__getSaasSession = function() {
        if (window.__saasSession) {
            return Promise.resolve(window.__saasSession);
        }
        if (window.__saasSessionPromise) {
            return window.__saasSessionPromise;
        }

        window.__saasSessionPromise = fetch('/api/auth/session.php', {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        })
        .then(res => {
            if (!res.ok) {
                if (window.location.pathname.startsWith('/dashboard/')) {
                    window.location.href = '/login/';
                }
                throw new Error('Unauthenticated');
            }
            return res.json();
        })
        .then(data => {
            if (data && data.success && data.user) {
                window.__saasSession = data;
                if (data.csrf_token) {
                    window.__csrfToken = data.csrf_token;
                }
                return data;
            }
            if (window.location.pathname.startsWith('/dashboard/')) {
                window.location.href = '/login/';
            }
            throw new Error('Invalid session');
        })
        .catch(err => {
            window.__saasSessionPromise = null;
            throw err;
        });

        return window.__saasSessionPromise;
    };

    window.getCsrfToken = function() {
        return window.__csrfToken || (window.__saasSession && window.__saasSession.csrf_token) || '';
    };

    // Auto-inject X-CSRF-Token on mutating requests (POST, PUT, DELETE, PATCH)
    if (!window.__fetchCsrfWrapped) {
        window.__fetchCsrfWrapped = true;
        const _nativeFetch = window.fetch;
        window.fetch = function(resource, init = {}) {
            const options = { ...init };
            const method = (options.method || 'GET').toUpperCase();
            if (['POST', 'PUT', 'DELETE', 'PATCH'].includes(method)) {
                const token = window.getCsrfToken();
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
            return _nativeFetch.call(this, resource, options);
        };
    }

    /**
     * Updates topbar heading and breadcrumb to match current page
     */
    function updateTopbarHeading() {
        const route = getCurrentRouteInfo();
        const topbarEl = document.getElementById('topbar');
        const explicitHeading = document.body.dataset.pageTitle ||
                                (topbarEl && topbarEl.dataset.pageTitle);
        const headingToUse = explicitHeading || route.heading;

        const pageTitleEl = document.getElementById('pageTitle') ||
                            (topbarEl ? topbarEl.querySelector('.topbar-left h1, h1') : null);
        if (pageTitleEl) {
            pageTitleEl.textContent = headingToUse;
        }

        const breadcrumbEl = document.querySelector('.topbar-left .breadcrumb') ||
                             document.querySelector('.breadcrumb');
        if (breadcrumbEl) {
            breadcrumbEl.textContent = route.page === 'dashboard'
                ? 'Dashboard'
                : `Dashboard / ${headingToUse}`;
        }
    }

    /**
     * Updates topbar user profile and avatar initials from authenticated session
     */
    async function updateTopbarUser() {
        try {
            const session = await window.__getSaasSession();
            if (!session || !session.user) return;

            const user = session.user;
            const displayName = getDisplayName(user);
            const initials = getInitials(displayName);
            const roleName = (session.role && session.role.name) ||
                             (user.role && user.role.name) ||
                             '';

            // 1. Update user name across all matching elements
            const userNameEls = document.querySelectorAll('#userName, .user-name, .user-profile-name');
            userNameEls.forEach(el => {
                el.textContent = displayName;
            });

            // Handle user profile role/name span in index.html pill if still showing placeholder
            const pillRoleEl = document.querySelector('.user-profile-pill .user-profile-role');
            if (pillRoleEl && !pillRoleEl.id.includes('Name')) {
                if (pillRoleEl.textContent.trim() === 'Super admin' || pillRoleEl.textContent.trim() === 'Loading...') {
                    pillRoleEl.textContent = displayName;
                }
            }

            // 2. Update avatar initials
            const avatarEls = document.querySelectorAll('#userAvatar, .user-avatar, .user-profile-avatar');
            avatarEls.forEach(el => {
                el.textContent = initials;
                el.setAttribute('title', displayName);
            });

            // 3. Update dedicated role elements (e.g., in agents page)
            const roleEls = document.querySelectorAll('#userRole');
            roleEls.forEach(el => {
                if (el.closest('.topbar-user') || (el.parentElement && el.parentElement.querySelector('#userName') && el.id === 'userRole')) {
                    if (roleName) el.textContent = roleName;
                }
            });

            // 4. Safely attach logout handler once
            const logoutButton = document.getElementById('logoutButton');
            if (logoutButton && !logoutButton.dataset.boundLogout) {
                logoutButton.dataset.boundLogout = 'true';
                logoutButton.addEventListener('click', async () => {
                    logoutButton.disabled = true;
                    try {
                        await fetch('/api/auth/logout.php', {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: { 'Accept': 'application/json' }
                        });
                    } catch (e) {
                        console.error('Logout error:', e);
                    } finally {
                        window.location.href = '/login/';
                    }
                });
            }
        } catch (err) {
            console.error('Shared topbar session initialization error:', err);
        }
    }

    /**
     * Shared Topbar HTML Template Fallback
     */
    const TOPBAR_TEMPLATE = `
<header id="topbar">
    <div class="topbar-left">
        <button type="button" id="sidebarToggle" aria-label="Toggle sidebar">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none"
                stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="3" y1="12" x2="21" y2="12"></line>
                <line x1="3" y1="6" x2="21" y2="6"></line>
                <line x1="3" y1="18" x2="21" y2="18"></line>
            </svg>
        </button>

        <div class="topbar-title-wrap">
            <div class="breadcrumb" style="font-size: 13px; color: var(--dash-text-muted, #64748b);">
                Dashboard
            </div>
            <h1 id="pageTitle" style="font-size: 18px; margin: 2px 0 0 0; font-weight: 700; color: var(--dash-text-main, #0f172a);">Dashboard</h1>
        </div>
    </div>

    <div class="topbar-right topbar-controls">

        <!-- Date Range Filter Pill -->
        <div class="date-picker-container">
            <button type="button" class="date-picker-btn" id="datePickerBtn" aria-label="Select date range"
                aria-expanded="false" aria-haspopup="true">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                    stroke-width="2">
                    <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                    <line x1="16" y1="2" x2="16" y2="6"></line>
                    <line x1="8" y1="2" x2="8" y2="6"></line>
                    <line x1="3" y1="10" x2="21" y2="10"></line>
                </svg>
                <span id="dateRangeText">Last 30 Days</span>
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                    stroke-width="2">
                    <polyline points="6 9 12 15 18 9"></polyline>
                </svg>
            </button>
            <div class="date-picker-dropdown" id="datePickerDropdown" role="menu">
                <div class="date-picker-option" data-range="today" role="menuitem" tabindex="0">Today</div>
                <div class="date-picker-option" data-range="7d" role="menuitem" tabindex="0">Last 7 Days</div>
                <div class="date-picker-option active" data-range="30d" role="menuitem" tabindex="0">Last 30 Days</div>
                <div class="date-picker-option" data-range="90d" role="menuitem" tabindex="0">Last 90 Days</div>
            </div>
        </div>

        <!-- Notifications Bell & Dropdown -->
        <div class="notif-dropdown-container" id="notifContainer">
            <button type="button" class="notif-bell-btn" id="notifBellBtn" aria-label="Notifications"
                aria-expanded="false" aria-haspopup="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                    stroke-width="2">
                    <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                    <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                </svg>
                <span class="notif-badge-dot" id="notifBadgeDot"></span>
            </button>
            <div class="notif-dropdown" id="notifDropdown" role="region" aria-label="Notifications list">
                <div class="notif-header">
                    <div class="notif-header-title">
                        <span>Notifications</span>
                        <span class="notif-count-badge" id="notifCountBadge">3 new</span>
                    </div>
                    <button type="button" class="notif-mark-read-btn" id="markAllNotifsRead">Mark all as read</button>
                </div>
                <div class="notif-body" id="notifList">
                    <div class="notif-item unread" data-id="notif-1" role="button" tabindex="0">
                        <div class="notif-icon-wrap notif-icon-lead">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                                <circle cx="8.5" cy="7" r="4"></circle>
                                <line x1="20" y1="8" x2="20" y2="14"></line>
                                <line x1="23" y1="11" x2="17" y2="11"></line>
                            </svg>
                        </div>
                        <div class="notif-content">
                            <div class="notif-title">New Qualified Lead Captured</div>
                            <div class="notif-desc">Sarah Connor qualified via Website Bot. Score: 85</div>
                            <div class="notif-time">10 minutes ago</div>
                        </div>
                        <span class="notif-unread-dot"></span>
                    </div>
                    <div class="notif-item unread" data-id="notif-2" role="button" tabindex="0">
                        <div class="notif-icon-wrap notif-icon-agent">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <rect x="3" y="11" width="18" height="10" rx="2"></rect>
                                <circle cx="12" cy="5" r="2"></circle>
                                <path d="M12 7v4"></path>
                                <line x1="8" y1="16" x2="8" y2="16"></line>
                                <line x1="16" y1="16" x2="16" y2="16"></line>
                            </svg>
                        </div>
                        <div class="notif-content">
                            <div class="notif-title">AI Agent Milestone</div>
                            <div class="notif-desc">Monk IT X Bot successfully resolved 50+ conversations today.</div>
                            <div class="notif-time">1 hour ago</div>
                        </div>
                        <span class="notif-unread-dot"></span>
                    </div>
                    <div class="notif-item unread" data-id="notif-3" role="button" tabindex="0">
                        <div class="notif-icon-wrap notif-icon-system">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M22 12h-4l-3 9L9 3l-3 9H2"></path>
                            </svg>
                        </div>
                        <div class="notif-content">
                            <div class="notif-title">Monthly Quota Update</div>
                            <div class="notif-desc">Your workspace has used 42% of monthly AI messages.</div>
                            <div class="notif-time">3 hours ago</div>
                        </div>
                        <span class="notif-unread-dot"></span>
                    </div>
                </div>
                <div class="notif-footer">
                    <a href="/dashboard/leads/" class="notif-footer-link">View all activity &rarr;</a>
                </div>
            </div>
        </div>

        <!-- User Profile Pill -->
        <div class="user-profile-pill" id="userProfilePill">
            <div class="user-profile-avatar" id="userAvatar">--</div>
            <span class="user-profile-role user-profile-name" id="userName">Loading...</span>
            <span id="userRole" style="display: none;"></span>
        </div>

        <!-- Logout Button -->
        <button type="button" id="logoutButton">
            Logout
        </button>

    </div>
</header>
`;

    /**
     * Initializes date-range picker interactions safely
     */
    function initDatePicker() {
        const datePickerBtn = document.getElementById('datePickerBtn');
        const datePickerDropdown = document.getElementById('datePickerDropdown');
        const dateRangeTextEl = document.getElementById('dateRangeText');

        if (datePickerBtn && datePickerDropdown && !datePickerBtn.dataset.boundDatePicker) {
            datePickerBtn.dataset.boundDatePicker = 'true';

            datePickerBtn.addEventListener('click', (e) => {
                e.stopPropagation();

                // If notification dropdown is open, close it
                const notifDropdown = document.getElementById('notifDropdown');
                const notifBellBtn = document.getElementById('notifBellBtn');
                if (notifDropdown) notifDropdown.classList.remove('show');
                if (notifBellBtn) notifBellBtn.setAttribute('aria-expanded', 'false');

                const isExpanded = datePickerDropdown.classList.contains('show');
                if (isExpanded) {
                    datePickerDropdown.classList.remove('show');
                    datePickerBtn.setAttribute('aria-expanded', 'false');
                } else {
                    datePickerDropdown.classList.add('show');
                    datePickerBtn.setAttribute('aria-expanded', 'true');
                }
            });

            document.addEventListener('click', (e) => {
                if (!datePickerDropdown.contains(e.target) && !datePickerBtn.contains(e.target)) {
                    datePickerDropdown.classList.remove('show');
                    datePickerBtn.setAttribute('aria-expanded', 'false');
                }
            });

            datePickerBtn.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') {
                    datePickerDropdown.classList.remove('show');
                    datePickerBtn.setAttribute('aria-expanded', 'false');
                    datePickerBtn.focus();
                }
            });

            const options = datePickerDropdown.querySelectorAll('.date-picker-option');
            options.forEach(opt => {
                const selectOption = () => {
                    options.forEach(o => o.classList.remove('active'));
                    opt.classList.add('active');

                    const range = opt.getAttribute('data-range') || '30d';
                    if (dateRangeTextEl) {
                        dateRangeTextEl.textContent = opt.textContent.trim();
                    }

                    datePickerDropdown.classList.remove('show');
                    datePickerBtn.setAttribute('aria-expanded', 'false');

                    window.dispatchEvent(new CustomEvent('saas:daterangechange', { detail: { range } }));
                    if (typeof window.__onDateRangeChange === 'function') {
                        window.__onDateRangeChange(range);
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
        }
    }

    /**
     * Initializes notification bell and dropdown interactions safely
     */
    function initNotifications() {
        const notifBellBtn = document.getElementById('notifBellBtn');
        const notifDropdown = document.getElementById('notifDropdown');
        const notifBadgeDot = document.getElementById('notifBadgeDot');
        const notifCountBadge = document.getElementById('notifCountBadge');
        const markAllNotifsRead = document.getElementById('markAllNotifsRead');
        const notifList = document.getElementById('notifList');

        if (notifBellBtn && notifDropdown && !notifBellBtn.dataset.boundNotif) {
            notifBellBtn.dataset.boundNotif = 'true';

            const STORAGE_KEY = 'monk_topbar_notifs_read';

            const updateBadgeState = () => {
                const unreadItems = notifList ? notifList.querySelectorAll('.notif-item.unread') : [];
                const count = unreadItems.length;
                if (notifCountBadge) {
                    if (count === 0) {
                        notifCountBadge.textContent = '0 new';
                        notifCountBadge.classList.add('zero');
                    } else {
                        notifCountBadge.textContent = `${count} new`;
                        notifCountBadge.classList.remove('zero');
                    }
                }
                if (notifBadgeDot) {
                    notifBadgeDot.style.display = count === 0 ? 'none' : 'block';
                }
            };

            // Check persisted read status
            try {
                if (localStorage.getItem(STORAGE_KEY) === 'true') {
                    if (notifList) {
                        notifList.querySelectorAll('.notif-item').forEach(item => item.classList.remove('unread'));
                    }
                    updateBadgeState();
                }
            } catch (e) {
                // Ignore storage access errors
            }

            notifBellBtn.addEventListener('click', (e) => {
                e.stopPropagation();

                // If date picker is open, close it
                const datePickerDropdown = document.getElementById('datePickerDropdown');
                const datePickerBtn = document.getElementById('datePickerBtn');
                if (datePickerDropdown) datePickerDropdown.classList.remove('show');
                if (datePickerBtn) datePickerBtn.setAttribute('aria-expanded', 'false');

                const isExpanded = notifDropdown.classList.contains('show');
                if (isExpanded) {
                    notifDropdown.classList.remove('show');
                    notifBellBtn.setAttribute('aria-expanded', 'false');
                } else {
                    notifDropdown.classList.add('show');
                    notifBellBtn.setAttribute('aria-expanded', 'true');
                }
            });

            // Close dropdown when clicking outside
            document.addEventListener('click', (e) => {
                if (!notifDropdown.contains(e.target) && !notifBellBtn.contains(e.target)) {
                    notifDropdown.classList.remove('show');
                    notifBellBtn.setAttribute('aria-expanded', 'false');
                }
            });

            // Close on Escape key
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && notifDropdown.classList.contains('show')) {
                    notifDropdown.classList.remove('show');
                    notifBellBtn.setAttribute('aria-expanded', 'false');
                    notifBellBtn.focus();
                }
            });

            // Mark all notifications as read
            if (markAllNotifsRead) {
                markAllNotifsRead.addEventListener('click', (e) => {
                    e.stopPropagation();
                    if (notifList) {
                        notifList.querySelectorAll('.notif-item').forEach(item => item.classList.remove('unread'));
                    }
                    updateBadgeState();
                    try {
                        localStorage.setItem(STORAGE_KEY, 'true');
                    } catch (err) {}
                });
            }

            // Individual notification item clicks
            if (notifList) {
                notifList.querySelectorAll('.notif-item').forEach(item => {
                    const handleItemClick = () => {
                        if (item.classList.contains('unread')) {
                            item.classList.remove('unread');
                            const unreadItems = notifList.querySelectorAll('.notif-item.unread');
                            if (unreadItems.length === 0) {
                                try {
                                    localStorage.setItem(STORAGE_KEY, 'true');
                                } catch (err) {}
                            }
                            updateBadgeState();
                        }
                    };

                    item.addEventListener('click', handleItemClick);
                    item.addEventListener('keydown', (e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            handleItemClick();
                        }
                    });
                });
            }
        }
    }

    /**
     * Global topbar initializer
     */
    function initSharedTopbar() {
        updateTopbarHeading();
        updateTopbarUser();
        initDatePicker();
        initNotifications();

        const sidebar = document.getElementById('sidebar');
        const toggle = document.getElementById('sidebarToggle');
        if (toggle && sidebar && !toggle.dataset.boundToggle) {
            toggle.dataset.boundToggle = 'true';
            toggle.addEventListener('click', () => {
                sidebar.classList.toggle('open');
            });
        }
    }

    let resolveTopbarReady;
    window.__topbarReadyPromise = new Promise(resolve => {
        resolveTopbarReady = resolve;
    });

    /**
     * Mounts shared topbar HTML into #topbar-container
     */
    async function mountSharedTopbar() {
        const container = document.getElementById('topbar-container');
        if (container && (!container.firstElementChild || container.children.length === 0)) {
            try {
                const res = await fetch('/dashboard/components/topbar.html', {
                    headers: { 'Accept': 'text/html' }
                });
                if (res.ok) {
                    const html = await res.text();
                    container.innerHTML = html;
                } else {
                    console.warn('Failed to fetch /dashboard/components/topbar.html (HTTP ' + res.status + '), using embedded template');
                    container.innerHTML = TOPBAR_TEMPLATE;
                }
            } catch (err) {
                console.warn('Network error loading /dashboard/components/topbar.html, using embedded template:', err);
                container.innerHTML = TOPBAR_TEMPLATE;
            }
        }

        initSharedTopbar();
        const topbarEl = document.getElementById('topbar');
        if (resolveTopbarReady) {
            resolveTopbarReady(topbarEl);
        }
        return topbarEl;
    }

    window.mountSharedTopbar = mountSharedTopbar;
    window.initSharedTopbar = initSharedTopbar;

    window.updateSharedTopbar = () => {
        updateTopbarHeading();
        updateTopbarUser();
    };

    /**
     * Render the shared sidebar
     */
    function renderSidebar() {
        const container = document.getElementById('sidebar-container');
        if (!container) return;

        const route = getCurrentRouteInfo();

        container.innerHTML = `
            <aside id="sidebar">

                <div id="sidebar-brand">
                    <h2>Monk IT X</h2>
                    <span>AI Platform</span>
                </div>

                <nav id="sidebar-nav" aria-label="Main navigation">

                    ${menuItems.map(item => `
                        <a
                            href="${item.href}"
                            data-page="${item.page}"
                            class="${item.page === route.page ? 'active' : ''}"
                        >
                            <span class="sidebar-icon">
                                ${icons[item.icon]}
                            </span>
                            <span>${item.label}</span>
                        </a>
                    `).join('')}

                </nav>

                <div class="sidebar-footer">

                    <div class="sidebar-status">
                        <span class="status-dot"></span>
                        <span>System Operational</span>
                    </div>

                </div>

            </aside>
        `;

        const sidebar = document.getElementById('sidebar');
        const toggle = document.getElementById('sidebarToggle');

        let backdrop = document.getElementById('sidebarBackdrop');
        if (!backdrop) {
            backdrop = document.createElement('div');
            backdrop.id = 'sidebarBackdrop';
            backdrop.className = 'sidebar-backdrop';
            document.body.appendChild(backdrop);
        }

        const closeSidebar = () => {
            sidebar?.classList.remove('open');
            backdrop?.classList.remove('active');
        };

        if (toggle && sidebar && !toggle.dataset.boundToggle) {
            toggle.dataset.boundToggle = 'true';
            toggle.addEventListener('click', () => {
                const isOpen = sidebar.classList.toggle('open');
                backdrop?.classList.toggle('active', isOpen);
            });
        }

        backdrop?.addEventListener('click', closeSidebar);

        sidebar?.querySelectorAll('#sidebar-nav a').forEach(link => {
            link.addEventListener('click', () => {
                if (window.innerWidth <= 900) {
                    closeSidebar();
                }
            });
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && sidebar?.classList.contains('open')) {
                closeSidebar();
            }
        });
    }

    function init() {
        renderSidebar();
        mountSharedTopbar();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    window.addEventListener('popstate', () => {
        const route = getCurrentRouteInfo();
        document.querySelectorAll('#sidebar-nav a').forEach(a => {
            a.classList.toggle('active', a.dataset.page === route.page);
        });
        updateTopbarHeading();
    });

})();