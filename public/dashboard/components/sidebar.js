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
            icon: 'spark'
        },
        {
            page: 'knowledge',
            label: 'Knowledge Base',
            href: '/dashboard/knowledge/',
            icon: 'book'
        },
        {
            page: 'conversations',
            label: 'Conversations',
            href: '/dashboard/conversations/',
            icon: 'chat'
        },
        {
            page: 'leads',
            label: 'Contacts & Leads',
            href: '/dashboard/leads/',
            icon: 'users'
        },
        {
            page: 'channels',
            label: 'Channels',
            href: '/dashboard/channels/',
            icon: 'link'
        },
        {
            page: 'integrations',
            label: 'Integrations',
            href: '/dashboard/integrations/',
            icon: 'grid'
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
            icon: 'chart'
        },
        {
            page: 'team',
            label: 'Team',
            href: '/dashboard/team/',
            icon: 'user'
        },
        {
            page: 'billing',
            label: 'Billing',
            href: '/dashboard/billing/',
            icon: 'card'
        },
        {
            page: 'settings',
            label: 'Settings',
            href: '/dashboard/settings/',
            icon: 'settings'
        }
    ];

    const icons = {
        dashboard: `
            <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none"><path d="M 12 21.3333 V 17" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" fill="none"></path><path d="M 4.1933 7.9333 L 11.1933 2.6133 C 11.6706 2.2507 12.3306 2.2507 12.8066 2.6133 L 19.8066 7.9333 C 20.1386 8.1853 20.3333 8.5786 20.3333 8.9946 V 19 C 20.3333 20.4733 19.14 21.6666 17.6666 21.6666 H 6.3333 C 4.86 21.6666 3.6667 20.4733 3.6667 19 V 8.9946 C 3.6667 8.5773 3.8613 8.1853 4.1933 7.9333 Z" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" fill="none"></path></svg>
        `,

        spark: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M12 2l1.7 6.3L20 10l-6.3 1.7L12 18l-1.7-6.3L4 10l6.3-1.7L12 2z"></path>
                <path d="M19 16l.7 2.3L22 19l-2.3.7L19 22l-.7-2.3L16 19l2.3-.7L19 16z"></path>
            </svg>
        `,

        book: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M4 4.5A2.5 2.5 0 0 1 6.5 2H20v17H6.5A2.5 2.5 0 0 0 4 21.5v-17z"></path>
                <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
            </svg>
        `,

        chat: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H8l-4 3v-5.2A7.5 7.5 0 1 1 20 11.5z"></path>
            </svg>
        `,

        users: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <circle cx="9" cy="8" r="3"></circle>
                <path d="M3.5 20a5.5 5.5 0 0 1 11 0"></path>
                <circle cx="17" cy="9" r="2.5"></circle>
                <path d="M15.5 14.5a4.5 4.5 0 0 1 5 4.5"></path>
            </svg>
        `,

        link: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M10 13.5l4-4"></path>
                <path d="M7.5 17.5l-2 2a3.5 3.5 0 0 1-5-5l4-4a3.5 3.5 0 0 1 5 0"></path>
                <path d="M16.5 6.5l2-2a3.5 3.5 0 0 1 5 5l-4 4a3.5 3.5 0 0 1-5 0"></path>
            </svg>
        `,

        grid: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <rect x="3" y="3" width="7" height="7" rx="1"></rect>
                <rect x="14" y="3" width="7" height="7" rx="1"></rect>
                <rect x="3" y="14" width="7" height="7" rx="1"></rect>
                <rect x="14" y="14" width="7" height="7" rx="1"></rect>
            </svg>
        `,

        automation: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M12 3v4"></path>
                <path d="M12 17v4"></path>
                <path d="M3 12h4"></path>
                <path d="M17 12h4"></path>
                <circle cx="12" cy="12" r="4"></circle>
            </svg>
        `,

        chart: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M4 19V5"></path>
                <path d="M4 19h16"></path>
                <path d="M7 16l4-5 3 2 5-7"></path>
            </svg>
        `,

        user: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <circle cx="12" cy="8" r="3.5"></circle>
                <path d="M5 21a7 7 0 0 1 14 0"></path>
            </svg>
        `,

        card: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <rect x="3" y="5" width="18" height="14" rx="2"></rect>
                <path d="M3 10h18"></path>
            </svg>
        `,

        settings: `
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <circle cx="12" cy="12" r="3"></circle>
                <path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-1.8 1.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.5V22h-2.6v-.1a1.7 1.7 0 0 0-1-1.5 1.7 1.7 0 0 0-1.9.3l-.1.1-1.8-1.8.1-.1A1.7 1.7 0 0 0 8 17a1.7 1.7 0 0 0-1.5-1H6v-2.6h.1a1.7 1.7 0 0 0 1.5-1 1.7 1.7 0 0 0-.3-1.9l-.1-.1L9 8.6l.1.1a1.7 1.7 0 0 0 1.9.3 1.7 1.7 0 0 0 1-1.5V7h2.6v.5a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.9-.3l.1-.1 1.8 1.8-.1.1a1.7 1.7 0 0 0-1.5 1z"></path>
            </svg>
        `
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

        <!-- Notifications Bell -->
        <button type="button" class="notif-bell-btn" id="notifBellBtn" aria-label="Notifications">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                stroke-width="2">
                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
            </svg>
            <span class="notif-badge-dot"></span>
        </button>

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
     * Global topbar initializer
     */
    function initSharedTopbar() {
        updateTopbarHeading();
        updateTopbarUser();
        initDatePicker();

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

        if (toggle && sidebar && !toggle.dataset.boundToggle) {
            toggle.dataset.boundToggle = 'true';
            toggle.addEventListener('click', () => {
                sidebar.classList.toggle('open');
            });
        }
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