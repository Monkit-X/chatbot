(() => {

    'use strict';

    if (window.__monkSidebarScriptBooted) {
        return;
    }
    window.__monkSidebarScriptBooted = true;

    if (!document.querySelector('script[src*="/assets/js/runtime-renderer.js"]')) {
        const rs = document.createElement('script');
        rs.src = '/assets/js/runtime-renderer.js';
        rs.defer = true;
        document.head.appendChild(rs);
    }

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
        'support': 'Support Tickets',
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
            page: 'support',
            label: 'Support Tickets',
            href: '/dashboard/support/',
            icon: 'support'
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
        support: svgIcon('<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line>'),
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

    function escapeText(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }
    window.escapeText = escapeText;

    const CACHE_PREFIX = 'monk_dash_';
    const CACHE_KEYS = {
        SESSION: 'monk_dash_session_v1',
        ENTITLEMENTS: 'monk_dash_entitlements_v1',
        TOPBAR_HTML: 'monk_dash_topbar_html_v1',
        NOTIF_BADGE: 'monk_dash_notif_badge_v1',
        INTEGRATIONS: 'monk_dash_integrations_v1',
        CHANNELS: 'monk_dash_channels_overview_v1',
    };
    const CACHE_EPOCH_KEY = 'monk_dash_cache_epoch';
    const TTL_SESSION_MS = 15000;
    const TTL_ENTITLEMENTS_MS = 60000;
    const TTL_TOPBAR_MS = 600000;
    const TTL_NOTIF_BADGE_MS = 15000;

    function getCacheEpoch() {
        try {
            return String(window.localStorage.getItem(CACHE_EPOCH_KEY) || '0');
        } catch (_) {
            return '0';
        }
    }

    function bumpCacheEpoch() {
        const next = String(Date.now()) + '_' + Math.random().toString(36).slice(2, 6);
        try {
            window.localStorage.setItem(CACHE_EPOCH_KEY, next);
        } catch (_) {}
        return next;
    }

    function buildSessionScopeKey(session) {
        if (!session || !session.user) return '';
        const uid = Number(session.user.id || 0);
        const oid = Number((session.organization && session.organization.id) || 0);
        const rid = Number((session.role && session.role.id) || 0);
        const permList = Array.isArray(session.permissions) ? session.permissions : [];
        const perms = permList.join(',');
        let hash = 2166136261;
        for (let i = 0; i < perms.length; i++) {
            hash ^= perms.charCodeAt(i);
            hash = Math.imul(hash, 16777619);
        }
        return `${uid}:${oid}:${rid}:${permList.length}:${(hash >>> 0).toString(36)}`;
    }

    function readScopedCache(key, ttlMs, expectedScopeKey = null) {
        try {
            const raw = window.sessionStorage.getItem(key);
            if (!raw) return null;
            const parsed = JSON.parse(raw);
            if (!parsed || typeof parsed !== 'object') return null;
            if (String(parsed.epoch || '') !== getCacheEpoch()) return null;
            const age = Date.now() - Number(parsed.ts || 0);
            if (age < 0 || age > ttlMs) return null;
            if (expectedScopeKey !== null && String(parsed.scope || '') !== String(expectedScopeKey)) {
                return null;
            }
            return parsed.data !== undefined ? parsed.data : null;
        } catch (_) {
            return null;
        }
    }

    function writeScopedCache(key, data, scopeKey = '') {
        try {
            const payload = {
                ts: Date.now(),
                epoch: getCacheEpoch(),
                scope: String(scopeKey || ''),
                data,
            };
            window.sessionStorage.setItem(key, JSON.stringify(payload));
        } catch (_) {}
    }

    function clearScopedCaches(clearEpochBump = false) {
        if (clearEpochBump) {
            bumpCacheEpoch();
        }
        try {
            const toRemove = [];
            for (let i = 0; i < window.sessionStorage.length; i++) {
                const k = window.sessionStorage.key(i);
                if (k && k.startsWith(CACHE_PREFIX)) {
                    toRemove.push(k);
                }
            }
            toRemove.forEach((k) => window.sessionStorage.removeItem(k));
        } catch (_) {}
    }

    window.__saasCache = {
        KEYS: CACHE_KEYS,
        getScopeKey: () => buildSessionScopeKey(window.__saasSession),
        read: readScopedCache,
        write: writeScopedCache,
        clearAll: (bump = true) => {
            window.__clearSaasSession();
            clearScopedCaches(bump);
        },
        invalidateKey: (key) => {
            try { window.sessionStorage.removeItem(key); } catch (_) {}
        },
    };

    window.__invalidateSaasCache = function(scope = 'all') {
        if (scope === 'all' || scope === 'session' || scope === 'role' || scope === 'org') {
            window.__saasCache.clearAll(true);
            return;
        }
        if (scope === 'entitlements' || scope === 'billing') {
            window.__cachedEntitlements = null;
            window.__entitlementsPromise = null;
            window.__saasCache.invalidateKey(CACHE_KEYS.ENTITLEMENTS);
            return;
        }
        if (scope === 'integrations') {
            window.__saasCache.invalidateKey(CACHE_KEYS.INTEGRATIONS);
            return;
        }
        if (scope === 'channels') {
            window.__saasCache.invalidateKey(CACHE_KEYS.CHANNELS);
            return;
        }
        if (scope === 'notifications') {
            window.__saasCache.invalidateKey(CACHE_KEYS.NOTIF_BADGE);
        }
    };

    /**
     * Fetch authenticated session once and cache it in window.__saasSession + short-TTL sessionStorage
     * Pass forceRefresh = true to bypass cache and fetch fresh session data
     */
    window.__clearSaasSession = function() {
        window.__saasSession = null;
        window.__saasSessionPromise = null;
        window.__cachedEntitlements = null;
        window.__entitlementsPromise = null;
        window.__csrfToken = '';
        clearScopedCaches(false);
    };

    function setDashboardVisibility(visible) {
        const appEl = document.getElementById('app');
        if (appEl) {
            appEl.style.visibility = visible ? 'visible' : 'hidden';
        }
    }

    window.__saasPerformLogout = async function(redirectUrl = '/') {
        const logoutBtn = document.getElementById('logoutButton');
        if (logoutBtn) logoutBtn.disabled = true;
        setDashboardVisibility(false);

        const token = window.getCsrfToken();
        try {
            await fetch('/api/auth/logout.php', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Accept': 'application/json',
                    ...(token ? { 'X-CSRF-Token': token } : {})
                }
            });
        } catch (e) {
            console.error('Logout error:', e);
        } finally {
            window.__clearSaasSession();
            bumpCacheEpoch();
            try {
                if (window.firebase && typeof window.firebase.auth === 'function') {
                    await window.firebase.auth().signOut();
                }
            } catch (_) {}
            window.location.replace(redirectUrl);
        }
    };

    window.__getSaasSession = function(forceRefresh = false) {
        if (forceRefresh) {
            window.__saasSession = null;
            window.__saasSessionPromise = null;
            window.__saasCache.invalidateKey(CACHE_KEYS.SESSION);
        }

        if (window.__saasSession) {
            return Promise.resolve(window.__saasSession);
        }

        if (!forceRefresh) {
            const stored = readScopedCache(CACHE_KEYS.SESSION, TTL_SESSION_MS, null);
            if (stored && stored.success && stored.authenticated !== false && stored.user) {
                window.__saasSession = stored;
                if (stored.csrf_token) {
                    window.__csrfToken = stored.csrf_token;
                }
                setDashboardVisibility(true);
                return Promise.resolve(stored);
            }
        }

        if (window.__saasSessionPromise) {
            return window.__saasSessionPromise;
        }

        const prevScope = readScopedCache(CACHE_KEYS.SESSION, 3600000, null);
        const prevScopeKey = prevScope ? buildSessionScopeKey(prevScope) : '';

        window.__saasSessionPromise = fetch('/api/auth/session.php', {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Accept': 'application/json',
                'Cache-Control': 'no-cache'
            }
        })
        .then(res => {
            if (!res.ok) {
                window.__clearSaasSession();
                bumpCacheEpoch();
                if (window.location.pathname.startsWith('/dashboard')) {
                    setDashboardVisibility(false);
                    window.location.replace('/login/');
                }
                throw new Error('Unauthenticated');
            }
            return res.json();
        })
        .then(data => {
            if (data && data.success && data.authenticated !== false && data.user) {
                const newScopeKey = buildSessionScopeKey(data);
                if (prevScopeKey && prevScopeKey !== newScopeKey) {
                    clearScopedCaches(true);
                    window.__cachedEntitlements = null;
                    window.__entitlementsPromise = null;
                }
                window.__saasSession = data;
                if (data.csrf_token) {
                    window.__csrfToken = data.csrf_token;
                }
                writeScopedCache(CACHE_KEYS.SESSION, data, newScopeKey);
                setDashboardVisibility(true);
                return data;
            }
            window.__clearSaasSession();
            bumpCacheEpoch();
            if (window.location.pathname.startsWith('/dashboard')) {
                setDashboardVisibility(false);
                window.location.replace('/login/');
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
        window.fetch = async function(resource, init = {}) {
            const options = { ...init };
            const method = (options.method || 'GET').toUpperCase();
            if (['POST', 'PUT', 'DELETE', 'PATCH'].includes(method)) {
                const urlStr = typeof resource === 'string' ? resource : (resource && resource.url ? resource.url : '');
                const isSameOriginApi = urlStr.startsWith('/api/') || urlStr.startsWith(window.location.origin + '/api/');
                if (isSameOriginApi) {
                    let token = window.getCsrfToken();
                    if (!token && typeof window.__getSaasSession === 'function') {
                        try {
                            const session = await window.__getSaasSession();
                            token = (session && session.csrf_token) || window.getCsrfToken();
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
            const res = await _nativeFetch.call(this, resource, options);
            if (res && (res.status === 401 || res.status === 403) && window.location.pathname.startsWith('/dashboard')) {
                const urlStr = typeof resource === 'string' ? resource : (resource && resource.url ? resource.url : '');
                const isSameOriginApi = urlStr.startsWith('/api/') || urlStr.startsWith(window.location.origin + '/api/');
                const isAuthEndpoint = urlStr.includes('/api/auth/');
                if (isSameOriginApi && !isAuthEndpoint) {
                    if (res.status === 401) {
                        window.__clearSaasSession();
                        bumpCacheEpoch();
                        window.location.replace('/login/?reason=account_deleted');
                    } else if (res.status === 403) {
                        clearScopedCaches(true);
                    }
                }
            }
            return res;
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
                logoutButton.addEventListener('click', () => window.__saasPerformLogout('/'));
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
                        <span class="notif-count-badge zero" id="notifCountBadge">0 new</span>
                    </div>
                    <button type="button" class="notif-mark-read-btn" id="markAllNotifsRead">Mark all as read</button>
                </div>
                <div class="notif-body" id="notifList">
                    <div style="padding: 24px; text-align: center; color: #94a3b8; font-size: 13px;">Loading notifications...</div>
                </div>
                <div class="notif-footer">
                    <button type="button" class="notif-footer-btn" id="btnNotifViewMore">View more</button>
                </div>
            </div>
        </div>

        <!-- User Profile Pill -->
        <div class="user-profile-pill" id="userProfilePill">
            <div class="user-profile-avatar" id="userAvatar">--</div>
            <span class="user-profile-role user-profile-name" id="userName">Loading...</span>
            <span id="userRole" style="display: none;"></span>
        </div>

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
     * Synthesizes and plays a gentle, soft notification sound using the Web Audio API
     */
    function playNotificationSound(customTone, force = false) {
        try {
            if (!force) {
                const soundPref = localStorage.getItem('monk_notif_sound_enabled');
                if (soundPref === 'false') return;
            }

            const tone = customTone || localStorage.getItem('monk_notif_sound_tone') || 'chime';
            if (tone === 'none' || tone === 'mute') return;

            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx) return;
            const ctx = new AudioCtx();
            if (ctx.state === 'suspended') {
                ctx.resume();
            }

            const now = ctx.currentTime;

            if (tone === 'chime') {
                // Soft two-tone chime (E5 -> A5)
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
            } else if (tone === 'bell') {
                // Warm gentle bell (D5 + harmonic overtone)
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'triangle';
                osc.frequency.setValueAtTime(587.33, now);
                gain.gain.setValueAtTime(0, now);
                gain.gain.linearRampToValueAtTime(0.15, now + 0.015);
                gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.75);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now);
                osc.stop(now + 0.75);

                const oscH = ctx.createOscillator();
                const gainH = ctx.createGain();
                oscH.type = 'sine';
                oscH.frequency.setValueAtTime(1174.66, now);
                gainH.gain.setValueAtTime(0, now);
                gainH.gain.linearRampToValueAtTime(0.05, now + 0.01);
                gainH.gain.exponentialRampToValueAtTime(0.0001, now + 0.4);
                oscH.connect(gainH);
                gainH.connect(ctx.destination);
                oscH.start(now);
                oscH.stop(now + 0.4);
            } else if (tone === 'ping') {
                // Subtle crisp ping (C6)
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.setValueAtTime(1046.5, now);
                gain.gain.setValueAtTime(0, now);
                gain.gain.linearRampToValueAtTime(0.14, now + 0.01);
                gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.35);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now);
                osc.stop(now + 0.35);
            } else if (tone === 'pop') {
                // Gentle bubble pop (440Hz -> 880Hz)
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.setValueAtTime(440, now);
                osc.frequency.exponentialRampToValueAtTime(880, now + 0.08);
                gain.gain.setValueAtTime(0, now);
                gain.gain.linearRampToValueAtTime(0.15, now + 0.01);
                gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.16);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now);
                osc.stop(now + 0.16);
            }
        } catch (e) {
            console.warn('Audio playback not permitted or unavailable:', e);
        }
    }
    window.playNotificationSound = playNotificationSound;

    /**
     * Initializes notification bell and dynamic dropdown interactions
     */
    function initNotifications() {
        const notifBellBtn = document.getElementById('notifBellBtn');
        const notifDropdown = document.getElementById('notifDropdown');
        const notifBadgeDot = document.getElementById('notifBadgeDot');
        const notifCountBadge = document.getElementById('notifCountBadge');
        const markAllNotifsRead = document.getElementById('markAllNotifsRead');
        const notifList = document.getElementById('notifList');
        const btnViewMore = document.getElementById('btnNotifViewMore');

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
        let notifFetchSeq = 0;
        let notifAbortController = null;
        let notifPollSeq = 0;

        function updateUnreadIndicators(unreadVal) {
            const unread = Math.max(0, Number(unreadVal || 0));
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

        function renderEmptyState() {
            if (notifList) {
                notifList.innerHTML = `
                    <div class="notif-empty-state">
                        <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#94a3b8" stroke-width="1.75">
                            <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                            <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                        </svg>
                        <p class="notif-empty-title">No new notifications</p>
                        <span class="notif-empty-desc">You're all caught up!</span>
                    </div>
                `;
            }
            if (btnViewMore) {
                btnViewMore.style.display = 'none';
            }
        }

        function getNotifIconSvg(type) {
            if (type === 'lead') {
                return `
                    <div class="notif-icon-wrap notif-icon-lead">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                            <circle cx="8.5" cy="7" r="4"></circle>
                            <line x1="20" y1="8" x2="20" y2="14"></line>
                            <line x1="23" y1="11" x2="17" y2="11"></line>
                        </svg>
                    </div>
                `;
            }
            if (type === 'conversation') {
                return `
                    <div class="notif-icon-wrap notif-icon-conversation">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
                        </svg>
                    </div>
                `;
            }
            if (type === 'document') {
                return `
                    <div class="notif-icon-wrap notif-icon-document">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                            <polyline points="14 2 14 8 20 8"></polyline>
                            <line x1="16" y1="13" x2="8" y2="13"></line>
                            <line x1="16" y1="17" x2="8" y2="17"></line>
                        </svg>
                    </div>
                `;
            }
            if (type === 'billing') {
                return `
                    <div class="notif-icon-wrap notif-icon-billing">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <rect width="20" height="14" x="2" y="5" rx="2"></rect>
                            <line x1="2" x2="22" y1="10" y2="10"></line>
                        </svg>
                    </div>
                `;
            }
            if (type === 'security') {
                return `
                    <div class="notif-icon-wrap notif-icon-security">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                        </svg>
                    </div>
                `;
            }
            return `
                <div class="notif-icon-wrap notif-icon-agent">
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

        function escapeText(str) {
            return String(str || '')
                .replaceAll('&', '&amp;')
                .replaceAll('<', '&lt;')
                .replaceAll('>', '&gt;')
                .replaceAll('"', '&quot;')
                .replaceAll("'", '&#039;');
        }

        async function fetchNotifications(append = false) {
            if (append && isLoading) return;

            if (!append) {
                if (notifAbortController) {
                    notifAbortController.abort();
                }
                notifAbortController = new AbortController();
            }

            const reqSeq = ++notifFetchSeq;
            const signal = (!append && notifAbortController) ? notifAbortController.signal : undefined;
            isLoading = true;

            if (btnViewMore) {
                btnViewMore.disabled = true;
                if (append) btnViewMore.textContent = 'Loading...';
            }

            if (!append && notifList) {
                notifList.innerHTML = `<div style="padding: 24px; text-align: center; color: #94a3b8; font-size: 13px;">Loading notifications...</div>`;
            }

            try {
                const res = await fetch(
                    `/api/notifications/?limit=${NOTIF_LIMIT}&offset=${notifOffset}`,
                    signal ? { signal } : undefined
                );
                const data = await res.json();

                if (reqSeq !== notifFetchSeq) {
                    return;
                }

                if (!res.ok || !data.success) {
                    throw new Error(data.error || 'Failed to load notifications');
                }

                hasMore = Boolean(data.has_more);

                if (!append) {
                    updateUnreadIndicators(data.unread_count || 0);
                }

                const items = Array.isArray(data.notifications) ? data.notifications : [];

                if (!append && items.length === 0) {
                    renderEmptyState();
                    return;
                }

                const renderNotifRow = (n) => {
                    const isUnread = Boolean(n.unread);
                    const toggleTitle = isUnread ? 'Mark as read' : 'Mark as unread';
                    const toggleText = isUnread ? 'Mark read' : 'Unread';
                    return `
                        <div class="notif-item ${isUnread ? 'unread' : 'read'}" data-id="${escapeText(n.id)}" data-link="${escapeText(n.link)}" data-unread="${isUnread ? '1' : '0'}" role="button" tabindex="0">
                            ${getNotifIconSvg(n.type)}
                            <div class="notif-content">
                                <div class="notif-title">${escapeText(n.title)}</div>
                                <div class="notif-desc">${escapeText(n.description)}</div>
                                <div class="notif-time">${escapeText(n.time_ago)}</div>
                            </div>
                            <div class="notif-item-actions">
                                <span class="notif-unread-dot" aria-hidden="true"></span>
                                <button type="button" class="notif-toggle-read-btn" data-notif-toggle="${escapeText(n.id)}" title="${toggleTitle}" aria-label="${toggleTitle}">${toggleText}</button>
                            </div>
                        </div>
                    `;
                };

                const html = items.map(renderNotifRow).join('');

                if (notifList) {
                    if (append) {
                        const existingIds = new Set(Array.from(notifList.querySelectorAll('.notif-item')).map(el => el.getAttribute('data-id')));
                        const dedupHtml = items.filter(n => !existingIds.has(String(n.id))).map(renderNotifRow).join('');
                        notifList.insertAdjacentHTML('beforeend', dedupHtml);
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
                if (err && err.name === 'AbortError') {
                    return;
                }
                if (reqSeq !== notifFetchSeq) {
                    return;
                }
                console.error('Notifications load error:', err);
                if (!append && notifList) {
                    notifList.innerHTML = `<div style="padding: 20px; text-align: center; color: #dc2626; font-size: 13px;">Failed to load notifications</div>`;
                }
            } finally {
                if (reqSeq === notifFetchSeq) {
                    isLoading = false;
                }
            }
        }

        function bindItemClicks() {
            if (!notifList) return;
            const items = notifList.querySelectorAll('.notif-item:not([data-bound-click="true"])');
            items.forEach(item => {
                item.dataset.boundClick = 'true';

                const toggleBtn = item.querySelector('.notif-toggle-read-btn');
                if (toggleBtn) {
                    toggleBtn.addEventListener('click', async (e) => {
                        e.stopPropagation();
                        const id = item.getAttribute('data-id');
                        if (!id || toggleBtn.disabled) return;
                        const currentlyUnread = item.getAttribute('data-unread') === '1';
                        const action = currentlyUnread ? 'mark_read' : 'mark_unread';
                        toggleBtn.disabled = true;
                        try {
                            const res = await fetch('/api/notifications/', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ action, id })
                            });
                            const data = await res.json().catch(() => null);
                            if (res.ok && data && data.success) {
                                const nextUnread = action === 'mark_unread';
                                item.setAttribute('data-unread', nextUnread ? '1' : '0');
                                item.classList.toggle('unread', nextUnread);
                                item.classList.toggle('read', !nextUnread);
                                toggleBtn.textContent = nextUnread ? 'Mark read' : 'Unread';
                                toggleBtn.title = nextUnread ? 'Mark as read' : 'Mark as unread';
                                toggleBtn.setAttribute('aria-label', toggleBtn.title);
                                if (typeof data.unread_count === 'number') {
                                    updateUnreadIndicators(data.unread_count);
                                    const sk = buildSessionScopeKey(window.__saasSession);
                                    if (sk) {
                                        writeScopedCache(CACHE_KEYS.NOTIF_BADGE, { count: data.unread_count }, sk);
                                    }
                                }
                            }
                        } catch (_) {}
                        finally {
                            toggleBtn.disabled = false;
                        }
                    });
                }

                const handleClick = async () => {
                    const id = item.getAttribute('data-id');
                    const link = item.getAttribute('data-link');
                    const currentlyUnread = item.getAttribute('data-unread') === '1';

                    if (currentlyUnread && id) {
                        try {
                            const res = await fetch('/api/notifications/', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ action: 'mark_read', id })
                            });
                            const data = await res.json().catch(() => null);
                            if (res.ok && data && data.success && typeof data.unread_count === 'number') {
                                updateUnreadIndicators(data.unread_count);
                                const sk = buildSessionScopeKey(window.__saasSession);
                                if (sk) {
                                    writeScopedCache(CACHE_KEYS.NOTIF_BADGE, { count: data.unread_count }, sk);
                                }
                            }
                        } catch (e) {}
                    }

                    item.setAttribute('data-unread', '0');
                    item.classList.remove('unread');
                    item.classList.add('read');
                    if (toggleBtn) {
                        toggleBtn.textContent = 'Unread';
                        toggleBtn.title = 'Mark as unread';
                    }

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
                notifOffset = 0;
                fetchNotifications(false);
            }
        });

        // View more button click - DOES NOT NAVIGATE, LOADS MORE INLINE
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

        // Mark all as read: updates all visible items to read and resets unread counter
        if (markAllNotifsRead) {
            markAllNotifsRead.addEventListener('click', async (e) => {
                e.stopPropagation();
                updateUnreadIndicators(0);
                const skAll = buildSessionScopeKey(window.__saasSession);
                if (skAll) {
                    writeScopedCache(CACHE_KEYS.NOTIF_BADGE, { count: 0 }, skAll);
                }
                if (notifList) {
                    notifList.querySelectorAll('.notif-item').forEach(el => {
                        el.setAttribute('data-unread', '0');
                        el.classList.remove('unread');
                        el.classList.add('read');
                        const tBtn = el.querySelector('.notif-toggle-read-btn');
                        if (tBtn) {
                            tBtn.textContent = 'Unread';
                            tBtn.title = 'Mark as unread';
                        }
                    });
                }

                try {
                    await fetch('/api/notifications/', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ action: 'mark_all_read' })
                    });
                } catch (err) {
                    console.error('Error marking all notifications read:', err);
                }
            });
        }

        document.addEventListener('click', (e) => {
            if (!notifDropdown.contains(e.target) && !notifBellBtn.contains(e.target)) {
                notifDropdown.classList.remove('show');
                notifBellBtn.setAttribute('aria-expanded', 'false');
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && notifDropdown.classList.contains('show')) {
                notifDropdown.classList.remove('show');
                notifBellBtn.setAttribute('aria-expanded', 'false');
                notifBellBtn.focus();
            }
        });

        // Background polling for new notifications & soft audio alert
        async function checkIncomingNotifications() {
            const pSeq = ++notifPollSeq;
            try {
                const res = await fetch('/api/notifications/?unread_only=1&limit=1');
                if (pSeq !== notifPollSeq) return;
                if (res.status === 401) {
                    if (typeof window.__saasPerformLogout === 'function') {
                        window.__saasPerformLogout('/login/?reason=account_deleted');
                    } else {
                        window.location.replace('/login/?reason=account_deleted');
                    }
                    return;
                }
                const data = await res.json();
                if (pSeq !== notifPollSeq) return;
                if (!res.ok || !data.success) return;

                const currentUnread = Number(data.unread_count || 0);

                if (isInitialLoad) {
                    lastKnownUnreadCount = currentUnread;
                    isInitialLoad = false;
                } else if (lastKnownUnreadCount !== null && currentUnread > lastKnownUnreadCount) {
                    // Play soft chime alert
                    playNotificationSound();

                    // If dropdown is open, reload items
                    if (notifDropdown && notifDropdown.classList.contains('show')) {
                        notifOffset = 0;
                        fetchNotifications(false);
                    }
                }

                updateUnreadIndicators(currentUnread);
                const skPoll = buildSessionScopeKey(window.__saasSession);
                if (skPoll) {
                    writeScopedCache(CACHE_KEYS.NOTIF_BADGE, { count: currentUnread }, skPoll);
                }
            } catch (e) {}
        }

        // Hydrate unread badge from short-TTL scoped cache when bell is closed instead of running a full 5-row query on every navigation
        window.addEventListener('notifications:refresh', checkIncomingNotifications);
        (async () => {
            try {
                const session = await window.__getSaasSession();
                const sk = buildSessionScopeKey(session);
                const cachedBadge = sk ? readScopedCache(CACHE_KEYS.NOTIF_BADGE, TTL_NOTIF_BADGE_MS, sk) : null;
                if (cachedBadge && typeof cachedBadge.count === 'number') {
                    updateUnreadIndicators(cachedBadge.count);
                    isInitialLoad = false;
                } else {
                    await checkIncomingNotifications();
                }
            } catch (_) {}
        })();

        // Check for new notifications / session validity every 15 seconds and on tab focus
        const pollTimer = setInterval(checkIncomingNotifications, 15000);
        window.addEventListener('focus', checkIncomingNotifications);
        window.addEventListener('pagehide', () => {
            clearInterval(pollTimer);
            if (notifAbortController) {
                notifAbortController.abort();
            }
        });
    }

    /**
     * Global topbar initializer
     */
    function initSharedTopbar() {
        const logoutButton = document.getElementById('logoutButton');
        if (logoutButton && !logoutButton.dataset.boundLogout) {
            logoutButton.dataset.boundLogout = 'true';
            logoutButton.addEventListener('click', () => window.__saasPerformLogout('/'));
        }

        updateTopbarHeading();
        updateTopbarUser();
        initDatePicker();
        initNotifications();
        updateSidebarSubscription();

        const sidebar = document.getElementById('sidebar');
        const toggle = document.getElementById('sidebarToggle');
        if (toggle && sidebar && !toggle.dataset.boundToggle) {
            toggle.dataset.boundToggle = 'true';
            toggle.addEventListener('click', () => {
                sidebar.classList.toggle('open');
            });
        }
    }

    /**
     * Shared Entitlements Cache & Fetcher (tenant-scoped via sessionStorage across navigations)
     */
    window.__getEntitlements = function(force = false) {
        if (force) {
            window.__cachedEntitlements = null;
            window.__entitlementsPromise = null;
            window.__saasCache.invalidateKey(CACHE_KEYS.ENTITLEMENTS);
        }

        if (!force && window.__cachedEntitlements) {
            return Promise.resolve(window.__cachedEntitlements);
        }
        if (!force && window.__entitlementsPromise) {
            return window.__entitlementsPromise;
        }

        window.__entitlementsPromise = (async () => {
            let scopeKey = '';
            try {
                const sess = await window.__getSaasSession(false);
                scopeKey = buildSessionScopeKey(sess);
            } catch (_) {}

            const isBillingPage = ((window.location.pathname || '').replace(/\/index\.html$/i, '').replace(/\/+$/, '')) === '/dashboard/billing';
            if (!force && scopeKey && !isBillingPage) {
                const cachedEnt = readScopedCache(CACHE_KEYS.ENTITLEMENTS, TTL_ENTITLEMENTS_MS, scopeKey);
                if (cachedEnt && cachedEnt.subscription && cachedEnt.subscription.is_operational) {
                    window.__cachedEntitlements = cachedEnt;
                    return cachedEnt;
                }
            }

            const res = await fetch('/api/billing/entitlements.php', {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json' }
            });
            if (!res.ok) {
                throw new Error('Entitlements HTTP error: ' + res.status);
            }
            const data = await res.json();
            if (data && data.success && data.data) {
                const resScope = (data.user_id && data.organization_id && window.__saasSession)
                    ? buildSessionScopeKey({
                        user: { id: data.user_id },
                        organization: { id: data.organization_id },
                        role: window.__saasSession.role,
                        permissions: window.__saasSession.permissions
                    })
                    : scopeKey;
                if (scopeKey && resScope && scopeKey !== resScope) {
                    window.__invalidateSaasCache('all');
                } else if (resScope) {
                    writeScopedCache(CACHE_KEYS.ENTITLEMENTS, data.data, resScope);
                }
                window.__cachedEntitlements = data.data;
                return data.data;
            }
            throw new Error('Invalid entitlements response structure');
        })().catch(err => {
            window.__entitlementsPromise = null;
            throw err;
        });

        return window.__entitlementsPromise;
    };

    /**
     * Applies locked state to all protected sidebar navigation links
     */
    function applySidebarLockState() {
        const navLinks = document.querySelectorAll('#sidebar-nav a');
        navLinks.forEach(link => {
            const page = link.getAttribute('data-page');
            if (page && page !== 'billing') {
                link.classList.add('nav-item-locked');
                link.setAttribute('aria-disabled', 'true');
                link.setAttribute('title', 'Subscription expired. Select a plan on Billing page to unlock.');

                if (!link.querySelector('.sidebar-lock-icon')) {
                    const lockSpan = document.createElement('span');
                    lockSpan.className = 'sidebar-lock-icon';
                    lockSpan.setAttribute('aria-hidden', 'true');
                    lockSpan.innerHTML = `
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <rect width="16" height="11" x="4" y="11" rx="2" ry="2"></rect>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                        </svg>
                    `;
                    link.appendChild(lockSpan);
                }

                if (!link.__lockedClickHandlerBound) {
                    link.__lockedClickHandlerBound = true;
                    link.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        const currentPath = (window.location.pathname || '').replace(/\/index\.html$/i, '').replace(/\/+$/, '');
                        if (currentPath !== '/dashboard/billing') {
                            window.location.href = '/dashboard/billing/?reason=expired';
                        } else {
                            const modal = document.getElementById('mandatoryBillingModal');
                            if (modal) {
                                modal.style.display = 'flex';
                            }
                        }
                    });
                }
            }
        });
    }
    window.applySidebarLockState = applySidebarLockState;

    /**
     * Unlocks all protected sidebar navigation links once subscription is restored
     */
    function unlockSidebarNavigation() {
        const navLinks = document.querySelectorAll('#sidebar-nav a');
        navLinks.forEach(link => {
            link.classList.remove('nav-item-locked');
            link.removeAttribute('aria-disabled');
            const labelEl = link.querySelector('.sidebar-nav-label');
            if (labelEl) {
                link.setAttribute('title', labelEl.textContent.trim());
            } else {
                link.removeAttribute('title');
            }
            const lockIcon = link.querySelector('.sidebar-lock-icon');
            if (lockIcon) lockIcon.remove();
            link.__lockedClickHandlerBound = false;
        });
    }
    window.unlockSidebarNavigation = unlockSidebarNavigation;

    /**
     * Centralized route guard: verifies subscription operational status
     * Redirects non-operational customer away from protected modules to billing.
     * Never redirects if already on /dashboard/billing/ (prevents loops).
     */
    async function enforceSubscriptionRouteGuard() {
        const rawPath = (window.location.pathname || '')
            .replace(/\/index\.html$/i, '')
            .replace(/\/+$/, '');
        const isBillingPage = rawPath === '/dashboard/billing';

        try {
            const ent = await window.__getEntitlements();
            const sub = (ent && ent.subscription) || {};
            const isOperational = Boolean(sub.is_operational);

            if (!isOperational) {
                applySidebarLockState();

                if (!isBillingPage) {
                    // Redirect protected dashboard page to billing with reason=expired
                    window.location.href = '/dashboard/billing/?reason=expired';
                    return;
                }
            } else {
                unlockSidebarNavigation();
            }
        } catch (err) {
            // Safe handling: Network errors do NOT lock out or redirect
            console.warn('Subscription route guard: could not verify entitlements, deferring:', err.message);
        }
    }
    window.enforceSubscriptionRouteGuard = enforceSubscriptionRouteGuard;

    /**
     * Updates sidebar subscription card and dashboard trial alert banner
     */
    async function updateSidebarSubscription() {
        const cardEl = document.getElementById('sidebarSubscriptionCard');
        if (!cardEl) return;

        try {
            const ent = await window.__getEntitlements();
            if (!ent) return;

            const sub = ent.subscription || {};
            const trial = ent.trial || {};
            const plan = ent.plan || {};
            const isOperational = Boolean(sub.is_operational);
            const status = (sub.status || 'no_plan').toLowerCase();

            window.__cachedEntitlements = ent;

            let badgeClass = 'badge-active';
            let badgeText = 'Active';
            let planTitle = (plan.name || 'Current') + ' Plan';
            let detailHtml = '';
            let actionBtnHtml = `<a href="/dashboard/billing/" class="sub-card-btn">Manage Plan</a>`;

            const formatDate = (dateStr) => {
                if (!dateStr) return '—';
                try {
                    const d = new Date(dateStr.replace(' ', 'T'));
                    if (isNaN(d.getTime())) return dateStr;
                    return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' });
                } catch (_) {
                    return dateStr;
                }
            };

            if (!isOperational) {
                applySidebarLockState();
            } else {
                unlockSidebarNavigation();
            }

            if (status === 'trialing' && isOperational) {
                planTitle = 'Free Trial';
                badgeClass = 'badge-trial';
                badgeText = 'Trial Active';

                // Server-provided timestamps
                const activatedAtStr = formatDate(trial.trial_activated_at);
                const endsAtStr = formatDate(trial.trial_ends_at);

                // Compute remaining dynamic time from server trial_ends_at timestamp
                let hoursRemaining = trial.hours_remaining != null ? trial.hours_remaining : 72;
                if (trial.trial_ends_at) {
                    const diffMs = new Date(trial.trial_ends_at.replace(' ', 'T')).getTime() - Date.now();
                    if (diffMs > 0) {
                        const hrs = Math.floor(diffMs / (1000 * 60 * 60));
                        const mins = Math.floor((diffMs % (1000 * 60 * 60)) / (1000 * 60));
                        hoursRemaining = `${hrs}h ${mins}m`;
                    } else {
                        hoursRemaining = '0h 0m';
                    }
                } else {
                    hoursRemaining = `${Math.round(hoursRemaining)}h`;
                }

                detailHtml = `
                    <div class="sub-time-row"><span class="sub-label">Started:</span> <span class="sub-val" id="trialStartedAt">${escapeText(activatedAtStr)}</span></div>
                    <div class="sub-time-row"><span class="sub-label">Expires:</span> <span class="sub-val" id="trialEndsAt">${escapeText(endsAtStr)}</span></div>
                    <div class="sub-time-row remaining"><span class="sub-label">Remaining:</span> <span class="sub-val highlight" id="trialRemainingTime">${escapeText(hoursRemaining)}</span></div>
                `;
                actionBtnHtml = `<a href="/dashboard/billing/" class="sub-card-btn upgrade-btn">Upgrade Plan &rarr;</a>`;

                renderDashboardTrialBanner('trialing', hoursRemaining, endsAtStr);

            } else if (status === 'expired' || !isOperational) {
                const isPaidExpired = plan && plan.slug !== 'free' && plan.name;
                planTitle = isPaidExpired ? `${plan.name} Plan` : 'Free Trial';
                badgeClass = 'badge-expired';
                badgeText = 'Expired';

                const endsAtStr = formatDate(sub.current_period_end || trial.trial_ends_at);

                detailHtml = `
                    <div class="sub-time-row"><span class="sub-label">Expired on:</span> <span class="sub-val" id="trialExpiredAt">${escapeText(endsAtStr)}</span></div>
                    <div class="sub-warning-text">AI agent & widget responses paused.</div>
                `;
                actionBtnHtml = `<a href="/dashboard/billing/?reason=expired" class="sub-card-btn danger-btn">Choose Paid Plan &rarr;</a>`;

                renderDashboardTrialBanner('expired', 0, endsAtStr);

            } else if (status === 'active') {
                planTitle = (plan.name || 'Pro') + ' Plan';
                badgeClass = 'badge-active';
                badgeText = 'Active';

                const renewsStr = formatDate(sub.current_period_end);
                detailHtml = `
                    <div class="sub-time-row"><span class="sub-label">Renews:</span> <span class="sub-val">${escapeText(renewsStr)}</span></div>
                `;
                actionBtnHtml = `<a href="/dashboard/billing/" class="sub-card-btn">Manage Subscription</a>`;

            } else if (status === 'no_plan') {
                planTitle = 'No Active Plan';
                badgeClass = 'badge-none';
                badgeText = 'No Plan';
                detailHtml = `<div class="sub-muted-text">Select a plan to access your workspace.</div>`;
                actionBtnHtml = `<a href="/dashboard/billing/?reason=expired" class="sub-card-btn primary-btn">Select Plan &rarr;</a>`;
            }

            cardEl.innerHTML = `
                <div class="sub-card-header">
                    <span class="sub-card-plan" id="dashboardPlanName">${escapeText(planTitle)}</span>
                    <span class="sub-card-badge ${badgeClass}" id="dashboardPlanStatus">${escapeText(badgeText)}</span>
                </div>
                <div class="sub-card-body">
                    ${detailHtml}
                </div>
                <div class="sub-card-footer">
                    ${actionBtnHtml}
                </div>
            `;

            const compactEl = document.getElementById('sidebarSubCompact');
            if (compactEl) {
                compactEl.setAttribute('title', `${planTitle} (${badgeText}) — Manage Subscription`);
                compactEl.setAttribute('href', actionBtnHtml.match(/href="([^"]+)"/)?.[1] || '/dashboard/billing/');
                const dot = compactEl.querySelector('.sidebar-sub-dot');
                if (dot) {
                    dot.className = `sidebar-sub-dot ${badgeClass}`;
                }
            }

        } catch (e) {
            console.warn('Failed to update sidebar subscription:', e);
        }
    }

    /**
     * Render trial banner on home dashboard page
     */
    function renderDashboardTrialBanner(status, remaining, endsAt) {
        const homePage = document.querySelector('.dashboard-home-page');
        if (!homePage) return;

        let banner = document.getElementById('dashboardTrialAlertBanner');
        if (banner) banner.remove();

        if (status === 'expired') {
            const html = `
                <div id="dashboardTrialAlertBanner" class="dashboard-trial-expired-banner">
                    <div class="banner-icon" aria-hidden="true">⚠️</div>
                    <div class="banner-body">
                        <strong>Your 72-hour trial has expired.</strong> Upgrade to keep your chatbot active.
                        <div class="banner-plans-hint">Available paid plans: Starter, Growth, Pro, Enterprise</div>
                    </div>
                    <a href="/dashboard/billing/" class="banner-action-btn">Upgrade Now &rarr;</a>
                </div>
            `;
            homePage.insertAdjacentHTML('afterbegin', html);
        } else if (status === 'trialing') {
            const html = `
                <div id="dashboardTrialAlertBanner" class="dashboard-trial-active-banner">
                    <div class="banner-icon" aria-hidden="true">⏳</div>
                    <div class="banner-body">
                        <strong>Free Trial Active:</strong> You have <strong>${escapeText(remaining)}</strong> remaining (Expires: ${escapeText(endsAt)}).
                    </div>
                    <a href="/dashboard/billing/" class="banner-action-btn-outline">Upgrade Plan &rarr;</a>
                </div>
            `;
            homePage.insertAdjacentHTML('afterbegin', html);
        }
    }

    window.updateSidebarSubscription = updateSidebarSubscription;

    let resolveTopbarReady;
    window.__topbarReadyPromise = new Promise(resolve => {
        resolveTopbarReady = resolve;
    });

    /**
     * Mounts shared topbar HTML into #topbar-container (cached cleanly in sessionStorage across navigations)
     */
    async function mountSharedTopbar() {
        const container = document.getElementById('topbar-container');
        if (container && (!container.firstElementChild || container.children.length === 0)) {
            const cachedHtml = readScopedCache(CACHE_KEYS.TOPBAR_HTML, TTL_TOPBAR_MS, 'global');
            if (typeof cachedHtml === 'string' && cachedHtml.trim() !== '') {
                container.innerHTML = cachedHtml;
            } else {
                try {
                    const res = await fetch('/dashboard/components/topbar.html', {
                        headers: { 'Accept': 'text/html' }
                    });
                    if (res.ok) {
                        const html = await res.text();
                        container.innerHTML = html;
                        writeScopedCache(CACHE_KEYS.TOPBAR_HTML, html, 'global');
                    } else {
                        console.warn('Failed to fetch /dashboard/components/topbar.html (HTTP ' + res.status + '), using embedded template');
                        container.innerHTML = TOPBAR_TEMPLATE;
                        writeScopedCache(CACHE_KEYS.TOPBAR_HTML, TOPBAR_TEMPLATE, 'global');
                    }
                } catch (err) {
                    console.warn('Network error loading /dashboard/components/topbar.html, using embedded template:', err);
                    container.innerHTML = TOPBAR_TEMPLATE;
                }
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

    const SIDEBAR_COLLAPSED_KEY = 'monk_dashboard_sidebar_collapsed';

    function getStoredSidebarCollapsed() {
        try {
            return window.localStorage.getItem(SIDEBAR_COLLAPSED_KEY) === 'true';
        } catch (_) {
            return false;
        }
    }

    function getCollapseBtnIcon(collapsed) {
        if (collapsed) {
            return `<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/><path d="m14 9 3 3-3 3"/></svg>`;
        }
        return `<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/><path d="m16 15-3-3 3-3"/></svg>`;
    }

    function applySidebarCollapsedState(collapsed, persist = false) {
        const isCollapsed = Boolean(collapsed);
        if (document.body) {
            document.body.classList.toggle('sidebar-collapsed', isCollapsed);
        }
        const sidebar = document.getElementById('sidebar');
        if (sidebar) {
            sidebar.classList.toggle('is-collapsed', isCollapsed);
        }
        const btn = document.getElementById('sidebarCollapseBtn');
        if (btn) {
            const label = isCollapsed ? 'Expand Sidebar' : 'Collapse Sidebar';
            btn.setAttribute('title', label);
            btn.setAttribute('aria-label', label);
            btn.setAttribute('aria-expanded', String(!isCollapsed));
            btn.innerHTML = getCollapseBtnIcon(isCollapsed);
        }
        if (persist) {
            try {
                window.localStorage.setItem(SIDEBAR_COLLAPSED_KEY, String(isCollapsed));
            } catch (_) {}
        }
        window.dispatchEvent(new CustomEvent('saas:sidebartoggle', { detail: { collapsed: isCollapsed } }));
    }

    window.setSidebarCollapsed = (collapsed) => applySidebarCollapsedState(collapsed, true);

    /**
     * Render the shared sidebar
     */
    function renderSidebar() {
        const container = document.getElementById('sidebar-container');
        if (!container) return;

        const route = getCurrentRouteInfo();
        const initialCollapsed = getStoredSidebarCollapsed();

        container.innerHTML = `
            <aside id="sidebar" class="${initialCollapsed ? 'is-collapsed' : ''}">

                <div id="sidebar-brand">
                    <div class="sidebar-brand-group">
                        <span class="sidebar-brand-logo" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/></svg>
                        </span>
                        <div class="sidebar-brand-text">
                            <h2>Monk IT X</h2>
                            <span>AI Platform</span>
                        </div>
                    </div>
                    <button
                        type="button"
                        id="sidebarCollapseBtn"
                        class="sidebar-collapse-btn"
                        title="${initialCollapsed ? 'Expand Sidebar' : 'Collapse Sidebar'}"
                        aria-label="${initialCollapsed ? 'Expand Sidebar' : 'Collapse Sidebar'}"
                        aria-expanded="${String(!initialCollapsed)}"
                    >${getCollapseBtnIcon(initialCollapsed)}</button>
                </div>

                <nav id="sidebar-nav" aria-label="Main navigation">

                    ${menuItems.map(item => `
                        <a
                            href="${item.href}"
                            data-page="${item.page}"
                            title="${item.label}"
                            class="${item.page === route.page ? 'active' : ''}"
                        >
                            <span class="sidebar-icon">
                                ${icons[item.icon]}
                            </span>
                            <span class="sidebar-nav-label">${item.label}</span>
                        </a>
                    `).join('')}

                </nav>

                <div class="sidebar-subscription-card" id="sidebarSubscriptionCard">
                    <div class="sub-card-loading">Loading subscription...</div>
                </div>

                <a
                    href="/dashboard/billing/"
                    class="sidebar-sub-compact"
                    id="sidebarSubCompact"
                    title="Manage Subscription"
                    aria-label="Manage Subscription"
                >
                    <span class="sidebar-icon">${icons.billing}</span>
                    <span class="sidebar-sub-dot badge-active"></span>
                </a>

                <div class="sidebar-footer">
                    <button
                        type="button"
                        id="logoutButton"
                        class="sidebar-logout-btn"
                        title="Logout"
                        aria-label="Logout"
                    >
                        <span class="sidebar-icon">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                                <polyline points="16 17 21 12 16 7"/>
                                <line x1="21" y1="12" x2="9" y2="12"/>
                            </svg>
                        </span>
                        <span class="sidebar-logout-label">Logout</span>
                    </button>
                </div>

            </aside>
        `;

        applySidebarCollapsedState(initialCollapsed, false);

        const sidebarLogoutBtn = document.getElementById('logoutButton');
        if (sidebarLogoutBtn && !sidebarLogoutBtn.dataset.boundLogout) {
            sidebarLogoutBtn.dataset.boundLogout = 'true';
            sidebarLogoutBtn.addEventListener('click', () => window.__saasPerformLogout('/'));
        }

        const sidebar = document.getElementById('sidebar');
        const toggle = document.getElementById('sidebarToggle');
        const collapseBtn = document.getElementById('sidebarCollapseBtn');

        if (collapseBtn && !collapseBtn.dataset.boundCollapse) {
            collapseBtn.dataset.boundCollapse = 'true';
            collapseBtn.addEventListener('click', () => {
                const currentlyCollapsed = document.body ? document.body.classList.contains('sidebar-collapsed') : false;
                applySidebarCollapsedState(!currentlyCollapsed, true);
            });
        }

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
        if (window.__cachedEntitlements && !window.__cachedEntitlements.subscription?.is_operational) {
            applySidebarLockState();
        }
    }

    async function verifyDashboardAccessOnNavigation() {
        if (!window.location.pathname.startsWith('/dashboard')) return;
        setDashboardVisibility(false);
        try {
            await window.__getSaasSession(true);
            setDashboardVisibility(true);
        } catch (_) {
            setDashboardVisibility(false);
            window.location.replace('/login/');
        }
    }

    // Revalidate on BFCache / history Back-Forward restoration so logged-out sessions never expose cached dashboard HTML
    window.addEventListener('pageshow', (event) => {
        const navEntry = (typeof performance !== 'undefined' && performance.getEntriesByType)
            ? performance.getEntriesByType('navigation')[0]
            : null;
        if (event.persisted || (navEntry && navEntry.type === 'back_forward')) {
            verifyDashboardAccessOnNavigation();
        }
    });

    let sidebarInitialized = false;

    async function init() {
        if (sidebarInitialized) return;
        sidebarInitialized = true;

        const storedSession = readScopedCache(CACHE_KEYS.SESSION, TTL_SESSION_MS, null);
        const hasOperationalCache = Boolean(storedSession && storedSession.success && storedSession.user);

        if (window.location.pathname.startsWith('/dashboard')) {
            setDashboardVisibility(hasOperationalCache);
        }
        renderSidebar();
        await mountSharedTopbar();
        await enforceSubscriptionRouteGuard();
    }

    // Early route guard check: use cached session when fresh to prevent blanking flash, otherwise verify immediately
    const earlyPath = (window.location.pathname || '').replace(/\/index\.html$/i, '').replace(/\/+$/, '');
    if (earlyPath.startsWith('/dashboard')) {
        const earlySession = readScopedCache(CACHE_KEYS.SESSION, TTL_SESSION_MS, null);
        setDashboardVisibility(Boolean(earlySession && earlySession.success && earlySession.user));
        window.__getSaasSession().catch(() => {});
        if (earlyPath !== '/dashboard/billing') {
            enforceSubscriptionRouteGuard();
        }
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

    window.showDashboardToast = function (message, type = 'info') {
        let wrap = document.getElementById('dashboardSharedToastWrap');
        if (!wrap) {
            wrap = document.createElement('div');
            wrap.id = 'dashboardSharedToastWrap';
            wrap.className = 'dashboard-toast-wrap';
            wrap.setAttribute('aria-live', 'polite');
            document.body.appendChild(wrap);
        }
        const toast = document.createElement('div');
        const safeType = ['success', 'error', 'warning', 'info'].includes(type) ? type : 'info';
        toast.className = `dashboard-toast dashboard-toast-${safeType}`;
        toast.textContent = String(message || '');
        wrap.appendChild(toast);
        setTimeout(() => {
            toast.style.opacity = '0';
            setTimeout(() => toast.remove(), 250);
        }, 4000);
    };

    window.confirmDashboardAction = function (options = {}) {
        const {
            title = 'Confirm Action',
            message = 'Are you sure you want to continue?',
            confirmText = 'Confirm',
            cancelText = 'Cancel',
            danger = false,
        } = typeof options === 'string' ? { message: options } : options;

        return new Promise((resolve) => {
            let dialog = document.getElementById('dashboardSharedConfirmDialog');
            if (!dialog) {
                dialog = document.createElement('dialog');
                dialog.id = 'dashboardSharedConfirmDialog';
                dialog.className = 'dashboard-confirm-dialog';
                dialog.setAttribute('aria-labelledby', 'dashboardConfirmDialogTitle');
                dialog.innerHTML = `
                    <form method="dialog">
                        <div class="dashboard-confirm-header">
                            <h1 id="dashboardConfirmDialogTitle"></h1>
                        </div>
                        <div class="dashboard-confirm-body" id="dashboardConfirmDialogBody"></div>
                        <div class="dashboard-confirm-actions">
                            <button type="submit" value="cancel" class="btn btn-secondary btn-sm" id="dashboardConfirmCancelBtn" autofocus>Cancel</button>
                            <button type="submit" value="confirm" class="btn btn-primary btn-sm" id="dashboardConfirmOkBtn">Confirm</button>
                        </div>
                    </form>
                `;
                document.body.appendChild(dialog);
            }

            if (typeof dialog.showModal !== 'function') {
                resolve(false);
                return;
            }

            const titleEl = document.getElementById('dashboardConfirmDialogTitle');
            const bodyEl = document.getElementById('dashboardConfirmDialogBody');
            const cancelBtn = document.getElementById('dashboardConfirmCancelBtn');
            const okBtn = document.getElementById('dashboardConfirmOkBtn');

            if (titleEl) titleEl.textContent = title;
            if (bodyEl) bodyEl.textContent = message;
            if (cancelBtn) cancelBtn.textContent = cancelText;
            if (okBtn) {
                okBtn.textContent = confirmText;
                okBtn.className = `btn btn-sm ${danger ? 'btn-danger' : 'btn-primary'}`;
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
    };

})();