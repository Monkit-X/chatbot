(function () {
    'use strict';

    const adminName = document.getElementById('adminName');
    const logoutButton = document.getElementById('logoutButton');

    const totalBots = document.getElementById('totalBots');
    const activeBots = document.getElementById('activeBots');
    const totalConversations = document.getElementById('totalConversations');
    const totalLeads = document.getElementById('totalLeads');

    const botsLoading = document.getElementById('botsLoading');
    const botsError = document.getElementById('botsError');
    const botsTable = document.getElementById('botsTable');
    const botsTableBody = document.getElementById('botsTableBody');
    const refreshBots = document.getElementById('refreshBots');
    let adminCsrfToken = '';

    const _nativeFetch = window.fetch;
    window.fetch = async function (resource, init = {}) {
        const options = { ...init };
        const method = (options.method || 'GET').toUpperCase();
        if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) {
            if (!adminCsrfToken) {
                try {
                    const sRes = await _nativeFetch('/api/admin-session.php', { credentials: 'same-origin' });
                    const sData = await sRes.json().catch(() => ({}));
                    adminCsrfToken = sData.csrf_token || '';
                } catch (_) {}
            }
            if (adminCsrfToken) {
                options.headers = { ...(options.headers || {}), 'X-CSRF-Token': adminCsrfToken };
            }
        }
        return _nativeFetch.call(this, resource, options);
    };

    async function checkSession() {
        const response = await fetch('/api/admin-session.php', {
            credentials: 'same-origin'
        });

        if (!response.ok) {
            window.location.href = '/admin/login.html';
            return null;
        }

        const data = await response.json();

        if (!data.authenticated) {
            window.location.href = '/admin/login.html';
            return null;
        }

        if (data.csrf_token) {
            adminCsrfToken = data.csrf_token;
        }

        if (data.admin && data.admin.name) {
            adminName.textContent = data.admin.name;
        }

        return data;
    }

    async function loadBots() {
        botsLoading.hidden = false;
        botsError.hidden = true;
        botsTable.hidden = true;

        try {
            const response = await fetch('/api/admin-bots.php', {
                credentials: 'same-origin'
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(data.error || 'Failed to load bots.');
            }

            const bots = Array.isArray(data.bots) ? data.bots : [];

            botsTableBody.innerHTML = '';

            let activeCount = 0;

            bots.forEach(function (bot) {
                if (bot.status === 'active') {
                    activeCount++;
                }

                const row = document.createElement('tr');

                row.innerHTML = `
                    <td>${escapeHtml(bot.id)}</td>
                    <td>${escapeHtml(bot.name)}</td>
                    <td>${escapeHtml(bot.slug)}</td>
                    <td>
                        <span class="status-badge ${bot.status === 'active' ? 'status-active' : 'status-inactive'}">
                            ${escapeHtml(bot.status)}
                        </span>
                    </td>
                `;

                botsTableBody.appendChild(row);
            });

            totalBots.textContent = bots.length;
            activeBots.textContent = activeCount;

            botsLoading.hidden = true;
            botsTable.hidden = false;

        } catch (error) {
            botsLoading.hidden = true;
            botsError.textContent = error.message;
            botsError.hidden = false;
        }
    }

    async function loadStats() {
        try {
            const response = await fetch('/api/admin-stats.php', {
                credentials: 'same-origin'
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                return;
            }

            totalConversations.textContent =
                data.stats.conversations ?? 0;

            totalLeads.textContent =
                data.stats.leads ?? 0;

        } catch (error) {
            console.error('Stats error:', error);
        }
    }

    async function logout() {
        try {
            await fetch('/api/admin-logout.php', {
                method: 'POST',
                credentials: 'same-origin'
            });
        } finally {
            window.location.href = '/admin/login.html';
        }
    }

    function escapeHtml(value) {
        const div = document.createElement('div');
        div.textContent = String(value ?? '');
        return div.innerHTML;
    }

    logoutButton.addEventListener('click', logout);
    refreshBots.addEventListener('click', loadBots);

    async function init() {
        const session = await checkSession();

        if (!session) {
            return;
        }

        await Promise.all([
            loadBots(),
            loadStats()
        ]);
    }

    init();
})();
