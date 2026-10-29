/**
 * Monk IT X — Super Admin Platform Shell (Sidebar, Topbar & Session Guard)
 */

(() => {
    'use strict';

    window.AdminShell = {
        adminUser: null,
        isSuperAdmin: false,
        activeModule: '',

        async init(currentModule = 'overview') {
            this.activeModule = currentModule;
            const authenticated = await this.verifySession();
            if (!authenticated) return;

            this.renderSidebar();
            this.renderTopbar();
        },

        async verifySession() {
            try {
                const res = await fetch('/api/admin/auth/session.php', {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' }
                });
                const data = await res.json();
                if (!res.ok || !data.authenticated) {
                    window.location.replace('/admin/login/');
                    return false;
                }
                this.adminUser = data.admin;
                this.isSuperAdmin = data.admin && (data.admin.role === 'super_admin' || data.admin.is_super_admin === true);
                return true;
            } catch (_) {
                window.location.replace('/admin/login/');
                return false;
            }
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
            const initial = adminName.charAt(0).toUpperCase();
            const roleBadge = this.isSuperAdmin
                ? '<span class="badge badge-info" style="font-size:0.65rem; padding:2px 6px;">Super Admin</span>'
                : '<span class="badge badge-neutral" style="font-size:0.65rem; padding:2px 6px;">Sub Admin</span>';

            topbarEl.innerHTML = `
                <div class="admin-topbar-title-wrap">
                    <button type="button" class="btn-admin-sidebar-toggle" id="adminSidebarToggle" aria-label="Toggle navigation">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="3" y1="12" x2="21" y2="12"></line>
                            <line x1="3" y1="6" x2="21" y2="6"></line>
                            <line x1="3" y1="18" x2="21" y2="18"></line>
                        </svg>
                    </button>
                    <h1 class="admin-page-title" id="adminPageTitle">Platform Administration</h1>
                </div>
                <div class="admin-topbar-user">
                    <div class="admin-health-pill">
                        <span class="admin-health-dot"></span>
                        <span class="admin-health-text">Systems Active</span>
                    </div>
                    <div class="admin-user-pill">
                        <div class="admin-user-avatar">${initial}</div>
                        <div class="admin-user-info">
                            <div class="admin-user-name-row" style="display:flex; align-items:center; gap:6px;">
                                <span class="admin-user-name">${adminName}</span>
                                ${roleBadge}
                            </div>
                            <div class="admin-user-email" style="font-size:0.75rem; color:var(--admin-text-muted);">${adminEmail}</div>
                        </div>
                    </div>
                    <button type="button" class="btn-admin-logout" id="adminLogoutBtn">Logout</button>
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

            // Auto-close when clicking any nav item on mobile/tablet viewports
            sidebarEl?.querySelectorAll('.admin-nav-item').forEach(link => {
                link.addEventListener('click', () => {
                    if (window.innerWidth <= 900) {
                        closeSidebar();
                    }
                });
            });

            // Close on escape key press
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && sidebarEl?.classList.contains('open')) {
                    closeSidebar();
                }
            });

            document.getElementById('adminLogoutBtn')?.addEventListener('click', async () => {
                try {
                    await fetch('/api/admin/auth/logout.php', { method: 'POST' });
                } finally {
                    window.location.href = '/admin/login/';
                }
            });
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
        }
    };
})();
