/**
 * Monk IT X — Super Admin Platform Shell (Sidebar, Topbar & Session Guard)
 */

(() => {
    'use strict';

    window.AdminShell = {
        adminUser: null,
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
                return true;
            } catch (_) {
                window.location.replace('/admin/login/');
                return false;
            }
        },

        renderSidebar() {
            const sidebarEl = document.getElementById('adminSidebar');
            if (!sidebarEl) return;

            const navItems = [
                { id: 'overview', label: 'Overview', icon: '📊', url: '/admin/' },
                { id: 'tenants', label: 'Tenant Management', icon: '🏢', url: '/admin/tenants/' },
                { id: 'users', label: 'User Management', icon: '👥', url: '/admin/users/' },
                { id: 'agents', label: 'AI Agent Fleet', icon: '🤖', url: '/admin/agents/' },
                { id: 'usage', label: 'Usage & Cost', icon: '⚡', url: '/admin/usage/' },
                { id: 'billing', label: 'Billing & Subscriptions', icon: '💳', url: '/admin/billing/' },
                { id: 'conversations', label: 'Conversations', icon: '💬', url: '/admin/conversations/' },
                { id: 'integrations', label: 'Integrations', icon: '🔌', url: '/admin/integrations/' },
                { id: 'support', label: 'Support Tickets', icon: '🎫', url: '/admin/support/' },
                { id: 'settings', label: 'System Settings', icon: '⚙️', url: '/admin/settings/' },
                { id: 'audit', label: 'Audit Logs', icon: '📜', url: '/admin/audit/' }
            ];

            let navHtml = `
                <a href="/admin/" class="admin-sidebar-brand">
                    <div class="admin-brand-icon">🤖</div>
                    <div>
                        <div class="admin-brand-title">Monk IT <span style="color:#818cf8;">X</span></div>
                        <span class="admin-brand-badge">Super Admin</span>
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
                        <span class="admin-nav-icon">🚀</span>
                        <span>Customer Portal</span>
                    </a>
                    <a href="/" target="_blank" class="admin-nav-item">
                        <span class="admin-nav-icon">🌐</span>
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

            topbarEl.innerHTML = `
                <div class="admin-topbar-title-wrap">
                    <h1 class="admin-page-title" id="adminPageTitle">Platform Administration</h1>
                </div>
                <div class="admin-topbar-user">
                    <div class="admin-health-pill">
                        <span class="admin-health-dot"></span>
                        <span>Systems Active</span>
                    </div>
                    <div class="admin-user-pill">
                        <div class="admin-user-avatar">${initial}</div>
                        <div>
                            <div>${adminName}</div>
                            <div style="font-size:0.75rem; color:var(--admin-text-muted);">${adminEmail}</div>
                        </div>
                    </div>
                    <button type="button" class="btn-admin-logout" id="adminLogoutBtn">Logout</button>
                </div>
            `;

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
            toast.innerHTML = `<span>${type === 'success' ? '✓' : '⚠️'}</span><span>${message}</span>`;
            container.appendChild(toast);

            setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transition = 'opacity 0.3s ease';
                setTimeout(() => toast.remove(), 300);
            }, 3500);
        }
    };
})();

