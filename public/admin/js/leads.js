(function () {
    'use strict';

    const adminName = document.getElementById('adminName');
    const logoutButton = document.getElementById('logoutButton');

    const botFilter = document.getElementById('botFilter');
    const statusFilter = document.getElementById('statusFilter');

    const applyFilters = document.getElementById('applyFilters');
    const resetFilters = document.getElementById('resetFilters');
    const refreshLeads = document.getElementById('refreshLeads');

    const leadsLoading = document.getElementById('leadsLoading');
    const leadsError = document.getElementById('leadsError');
    const leadsEmpty = document.getElementById('leadsEmpty');
    const leadsTable = document.getElementById('leadsTable');
    const leadsTableBody = document.getElementById('leadsTableBody');

    const leadCount = document.getElementById('leadCount');

    const pagination = document.getElementById('pagination');
    const previousPage = document.getElementById('previousPage');
    const nextPage = document.getElementById('nextPage');
    const pageInfo = document.getElementById('pageInfo');

    let currentPage = 1;
    const perPage = 20;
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

    const allowedStatuses = [
        'NEW',
        'CONTACTED',
        'QUALIFIED',
        'CONVERTED',
        'LOST'
    ];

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
        try {
            const response = await fetch('/api/admin-bots.php', {
                credentials: 'same-origin'
            });

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(
                    data.error || 'Failed to load bots.'
                );
            }

            const bots = Array.isArray(data.bots)
                ? data.bots
                : [];

            botFilter.innerHTML =
                '<option value="">All Bots</option>';

            bots.forEach(function (bot) {
                const option =
                    document.createElement('option');

                option.value = String(bot.id);
                option.textContent =
                    `${bot.name} (#${bot.id})`;

                botFilter.appendChild(option);
            });

        } catch (error) {
            console.error('Bot loading error:', error);

            leadsError.textContent =
                'Unable to load bot filters.';

            leadsError.hidden = false;
        }
    }

    function buildLeadUrl() {
        const params = new URLSearchParams();

        params.set('page', String(currentPage));
        params.set('per_page', String(perPage));

        const botId = botFilter.value;
        const status = statusFilter.value;

        if (botId) {
            params.set('bot_id', botId);
        }

        if (status) {
            params.set('status', status);
        }

        return '/api/admin/leads.php?' +
            params.toString();
    }

    async function loadLeads() {
        leadsLoading.hidden = false;
        leadsError.hidden = true;
        leadsEmpty.hidden = true;
        leadsTable.hidden = true;
        pagination.hidden = true;

        leadCount.textContent = 'Loading leads...';

        try {
            const response = await fetch(
                buildLeadUrl(),
                {
                    credentials: 'same-origin'
                }
            );

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(
                    data.error ||
                    'Failed to load leads.'
                );
            }

            const leads = Array.isArray(data.leads)
                ? data.leads
                : [];

            renderLeads(leads);

            const paging = data.pagination || {};

            const total = Number(paging.total || 0);
            const totalPages =
                Number(paging.total_pages || 0);

            leadCount.textContent =
                `${total} lead${total === 1 ? '' : 's'} found`;

            pageInfo.textContent =
                totalPages > 0
                    ? `Page ${paging.page} of ${totalPages}`
                    : 'Page 1';

            previousPage.disabled =
                currentPage <= 1;

            nextPage.disabled =
                totalPages === 0 ||
                currentPage >= totalPages;

            if (totalPages > 1) {
                pagination.hidden = false;
            }

        } catch (error) {
            console.error('Lead loading error:', error);

            leadCount.textContent = 'Unable to load leads.';
            leadsError.textContent = error.message;
            leadsError.hidden = false;

        } finally {
            leadsLoading.hidden = true;
        }
    }

    function renderLeads(leads) {
        leadsTableBody.innerHTML = '';

        if (leads.length === 0) {
            leadsEmpty.hidden = false;
            return;
        }

        leads.forEach(function (lead) {
            const row =
                document.createElement('tr');

            const metadata =
                lead.metadata &&
                typeof lead.metadata === 'object'
                    ? lead.metadata
                    : {};

            const requirement =
                metadata.message || '—';

            const leadName =
                lead.name || '—';

            const email =
                lead.email || '—';

            const phone =
                lead.phone || '—';

            const botName =
                lead.bot_name ||
                `Bot #${lead.bot_id}`;

            const status =
                allowedStatuses.includes(lead.status)
                    ? lead.status
                    : 'NEW';

            row.innerHTML = `
                <td>${escapeHtml(lead.id)}</td>

                <td>
                    <strong>
                        ${escapeHtml(leadName)}
                    </strong>
                </td>

                <td>
                    <div class="lead-contact">
                        <span>
                            ${escapeHtml(email)}
                        </span>

                        <span>
                            ${escapeHtml(phone)}
                        </span>
                    </div>
                </td>

                <td>
                    ${escapeHtml(botName)}
                </td>

                <td>
                    <div class="lead-requirement">
                        ${escapeHtml(requirement)}
                    </div>
                </td>

                <td>
                    <select
                        class="lead-status-select"
                        data-lead-id="${escapeHtml(lead.id)}"
                        data-original-status="${escapeHtml(status)}"
                    >
                        ${statusOptions(status)}
                    </select>
                </td>

                <td>
                    ${formatDate(lead.created_at)}
                </td>
            `;

            leadsTableBody.appendChild(row);
        });

        leadsTable.hidden = false;

        attachStatusHandlers();
    }

    function statusOptions(selected) {
        return allowedStatuses
            .map(function (status) {
                const label =
                    status.charAt(0) +
                    status.slice(1).toLowerCase();

                return `
                    <option
                        value="${status}"
                        ${status === selected ? 'selected' : ''}
                    >
                        ${label}
                    </option>
                `;
            })
            .join('');
    }

    function attachStatusHandlers() {
        const selects =
            document.querySelectorAll(
                '.lead-status-select'
            );

        selects.forEach(function (select) {
            select.addEventListener(
                'change',
                handleStatusChange
            );
        });
    }

    async function handleStatusChange(event) {
        const select = event.currentTarget;

        const leadId =
            Number(select.dataset.leadId);

        const previousStatus =
            select.dataset.originalStatus;

        const newStatus = select.value;

        if (!leadId || !allowedStatuses.includes(newStatus)) {
            select.value = previousStatus;
            return;
        }

        select.disabled = true;

        try {
            const response = await fetch(
                '/api/admin/update-lead-status.php',
                {
                    method: 'POST',

                    credentials: 'same-origin',

                    headers: {
                        'Content-Type':
                            'application/json'
                    },

                    body: JSON.stringify({
                        lead_id: leadId,
                        status: newStatus
                    })
                }
            );

            const data = await response.json();

            if (!response.ok || !data.success) {
                throw new Error(
                    data.error ||
                    'Failed to update lead status.'
                );
            }

            select.dataset.originalStatus =
                data.status;

        } catch (error) {
            console.error(
                'Status update error:',
                error
            );

            select.value = previousStatus;

            alert(
                error.message ||
                'Unable to update lead status.'
            );

        } finally {
            select.disabled = false;
        }
    }

    function formatDate(value) {
        if (!value) {
            return '—';
        }

        const date =
            new Date(
                String(value).replace(' ', 'T')
            );

        if (Number.isNaN(date.getTime())) {
            return escapeHtml(value);
        }

        return date.toLocaleString(
            undefined,
            {
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: '2-digit',
                minute: '2-digit'
            }
        );
    }

    function escapeHtml(value) {
        const div =
            document.createElement('div');

        div.textContent =
            String(value ?? '');

        return div.innerHTML;
    }

    function applyCurrentFilters() {
        currentPage = 1;
        loadLeads();
    }

    function resetCurrentFilters() {
        botFilter.value = '';
        statusFilter.value = '';
        currentPage = 1;

        loadLeads();
    }

    async function logout() {
        try {
            await fetch(
                '/api/admin-logout.php',
                {
                    method: 'POST',
                    credentials: 'same-origin'
                }
            );
        } finally {
            window.location.href =
                '/admin/login.html';
        }
    }

    previousPage.addEventListener(
        'click',
        function () {
            if (currentPage > 1) {
                currentPage--;
                loadLeads();
            }
        }
    );

    nextPage.addEventListener(
        'click',
        function () {
            currentPage++;
            loadLeads();
        }
    );

    applyFilters.addEventListener(
        'click',
        applyCurrentFilters
    );

    resetFilters.addEventListener(
        'click',
        resetCurrentFilters
    );

    refreshLeads.addEventListener(
        'click',
        loadLeads
    );

    logoutButton.addEventListener(
        'click',
        logout
    );

    async function init() {
        const session =
            await checkSession();

        if (!session) {
            return;
        }

        await loadBots();
        await loadLeads();
    }

    init();

})();
