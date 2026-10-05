(() => {

    'use strict';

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
                <path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-1.8 1.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.5V22h-2.6v-.1a1.7 1.7 0 0 0-1-1.5 1.7 1.7 0 0 0-1.9.3l-.1.1-1.8-1.8.1-.1A1.7 1.7 0 0 0 8 17a1.7 1.7 0 0 0-1.5-1H6v-2.6h.1a1.7 1.7 0 0 0 1.5-1 1.7 1.7 0 0 0-.3-1.9l-.1-.1L9 8.6l.1.1a1.7 1.7 0 0 0 1.9.3 1.7 1.7 0 0 0 1-1.5V7h2.6v.5a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.9-.3l.1-.1 1.8 1.8-.1.1a1.7 1.7 0 0 0-.3 1.9 1.7 1.7 0 0 0 1.5 1h.1V16h-.1a1.7 1.7 0 0 0-1.5 1z"></path>
            </svg>
        `
    };

    function getCurrentPage() {

        const path = window.location.pathname;

        if (
            path === '/dashboard/' ||
            path === '/dashboard/index.html'
        ) {
            return 'dashboard';
        }

        const match = path.match(
            /\/dashboard\/([^/]+)(?:\/index\.html)?\/?$/
        );

        return match
            ? match[1]
            : 'dashboard';
    }

    function renderSidebar() {

        const container =
            document.getElementById('sidebar-container');

        if (!container) {
            return;
        }

        const currentPage = getCurrentPage();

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
                            class="${item.page === currentPage ? 'active' : ''}"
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

        const sidebar =
            document.getElementById('sidebar');

        const toggle =
            document.getElementById('sidebarToggle');

        if (toggle && sidebar) {
            toggle.addEventListener('click', () => {
                sidebar.classList.toggle('open');
            });
        }
    }

    renderSidebar();

})();