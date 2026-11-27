(function () {
    'use strict';

    const adminName = document.getElementById('adminName');
    const logoutButton = document.getElementById('logoutButton');

    const createBotButton = document.getElementById('createBotButton');
    const refreshBots = document.getElementById('refreshBots');

    const botsLoading = document.getElementById('botsLoading');
    const botsError = document.getElementById('botsError');
    const botsTable = document.getElementById('botsTable');
    const botsTableBody = document.getElementById('botsTableBody');

    const botModal = document.getElementById('botModal');
    const modalTitle = document.getElementById('modalTitle');
    const closeModalButton = document.getElementById('closeModalButton');
    const cancelButton = document.getElementById('cancelButton');

    const botForm = document.getElementById('botForm');
    const botId = document.getElementById('botId');
    const botName = document.getElementById('botName');
    const botSlug = document.getElementById('botSlug');
    const botStatus = document.getElementById('botStatus');
    const systemPrompt = document.getElementById('systemPrompt');
    const welcomeMessage = document.getElementById('welcomeMessage');

    const formError = document.getElementById('formError');
    const saveBotButton = document.getElementById('saveBotButton');

    let bots = [];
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

    const apiKeySection =
        document.getElementById('apiKeySection');

    const apiKeyEmpty =
        document.getElementById('apiKeyEmpty');

    const apiKeyDetails =
        document.getElementById('apiKeyDetails');

    const apiKeyValue =
        document.getElementById('apiKeyValue');

    const apiKeyStatus =
        document.getElementById('apiKeyStatus');

    const generateApiKeyButton =
        document.getElementById('generateApiKeyButton');

    const regenerateApiKeyButton =
        document.getElementById('regenerateApiKeyButton');

    const copyApiKeyButton =
        document.getElementById('copyApiKeyButton');

    /*
     * ==========================================
     * EMBED CODE
     * ==========================================
     */

    const embedCodeSection =
        document.getElementById('embedCodeSection');

    const embedCodeValue =
        document.getElementById('embedCodeValue');

    const copyEmbedCodeButton =
        document.getElementById('copyEmbedCodeButton');


    function updateEmbedCode(apiKey) {

        if (!apiKey) {
            embedCodeSection.hidden = true;
            embedCodeValue.textContent = '';
            return;
        }

        const widgetUrl =
            new URL(
                '/widget.js',
                window.location.origin
            ).toString();

        const embedCode =
`<script
    src="${widgetUrl}"
    data-key="${apiKey}">
</script>`;

        embedCodeValue.textContent =
            embedCode;

        embedCodeSection.hidden = false;
    }


    async function checkSession() {

        const response =
            await fetch(
                '/api/admin-session.php',
                {
                    credentials: 'same-origin'
                }
            );

        if (!response.ok) {
            window.location.href =
                '/admin/login.html';

            return false;
        }

        const data =
            await response.json();

        if (!data.authenticated) {
            window.location.href =
                '/admin/login.html';

            return false;
        }

        if (data.csrf_token) {
            adminCsrfToken = data.csrf_token;
        }

        if (
            data.admin &&
            data.admin.name
        ) {
            adminName.textContent =
                data.admin.name;
        }

        return true;
    }


    async function loadBots() {

        botsLoading.hidden = false;
        botsError.hidden = true;
        botsTable.hidden = true;

        try {

            const response =
                await fetch(
                    '/api/admin-bot.php',
                    {
                        credentials:
                            'same-origin'
                    }
                );

            const data =
                await response.json();

            if (
                !response.ok ||
                !data.success
            ) {
                throw new Error(
                    data.error ||
                    'Failed to load bots.'
                );
            }

            bots =
                Array.isArray(data.bots)
                    ? data.bots
                    : [];

            renderBots();

        } catch (error) {

            botsLoading.hidden = true;

            botsError.textContent =
                error.message;

            botsError.hidden = false;
        }
    }


    function renderBots() {

        botsTableBody.innerHTML = '';

        bots.forEach(function (bot) {

            const row =
                document.createElement('tr');

            const createdDate =
                bot.created_at
                    ? new Date(
                        bot.created_at
                    ).toLocaleDateString()
                    : '—';

            row.innerHTML = `
                <td>${escapeHtml(bot.id)}</td>

                <td>${escapeHtml(bot.name)}</td>

                <td>${escapeHtml(bot.slug)}</td>

                <td>
                    <span class="status-badge ${
                        bot.status === 'active'
                            ? 'status-active'
                            : 'status-inactive'
                    }">
                        ${escapeHtml(bot.status)}
                    </span>
                </td>

                <td>
                    ${escapeHtml(createdDate)}
                </td>

                <td>
                    <div class="bot-actions">

                        <button
                            type="button"
                            class="table-action edit-action"
                            data-action="edit"
                            data-id="${bot.id}"
                        >
                            Edit
                        </button>

                        <button
                            type="button"
                            class="table-action delete-action"
                            data-action="delete"
                            data-id="${bot.id}"
                        >
                            Delete
                        </button>

                    </div>
                </td>
            `;

            botsTableBody.appendChild(row);
        });

        botsLoading.hidden = true;
        botsTable.hidden = false;
    }


    function openCreateModal() {

        botForm.reset();

        botId.value = '';
        botStatus.value = 'active';

        modalTitle.textContent =
            'Create New Bot';

        saveBotButton.textContent =
            'Create Bot';

        clearFormError();

        apiKeySection.hidden = true;
        apiKeyEmpty.hidden = true;
        apiKeyDetails.hidden = true;

        embedCodeSection.hidden = true;
        embedCodeValue.textContent = '';

        botModal.hidden = false;

        botName.focus();
    }


    function openEditModal(id) {

        const bot =
            bots.find(function (item) {

                return Number(item.id) ===
                    Number(id);
            });

        if (!bot) {
            return;
        }

        botId.value = bot.id;

        botName.value =
            bot.name || '';

        botSlug.value =
            bot.slug || '';

        botStatus.value =
            bot.status || 'active';

        systemPrompt.value =
            bot.system_prompt || '';

        welcomeMessage.value =
            bot.welcome_message || '';

        modalTitle.textContent =
            'Edit Bot';

        saveBotButton.textContent =
            'Update Bot';

        clearFormError();

        apiKeySection.hidden = false;
        apiKeyEmpty.hidden = true;
        apiKeyDetails.hidden = true;

        embedCodeSection.hidden = true;
        embedCodeValue.textContent = '';

        loadApiKey(bot.id);

        botModal.hidden = false;

        botName.focus();
    }


    async function loadApiKey(botId) {

        try {

            const response =
                await fetch(
                    '/api/admin-api-key.php?bot_id=' +
                    encodeURIComponent(botId),
                    {
                        credentials:
                            'same-origin'
                    }
                );

            const data =
                await response.json();

            if (
                !response.ok ||
                !data.success
            ) {
                throw new Error(
                    data.error ||
                    'Failed to load API key.'
                );
            }

            if (!data.api_key) {

                apiKeyEmpty.hidden = false;
                apiKeyDetails.hidden = true;

                embedCodeSection.hidden = true;
                embedCodeValue.textContent = '';

                return;
            }

            showApiKey(
                data.api_key
            );

        } catch (error) {

            apiKeyEmpty.hidden = false;
            apiKeyDetails.hidden = true;

            embedCodeSection.hidden = true;
            embedCodeValue.textContent = '';

            console.error(
                'API key error:',
                error
            );
        }
    }


    function showApiKey(key) {

        apiKeyEmpty.hidden = true;
        apiKeyDetails.hidden = false;

        const publicKey =
            key.public_key || '';

        apiKeyValue.textContent =
            publicKey;

        /*
         * Update website embed code
         */
        updateEmbedCode(
            publicKey
        );

        apiKeyStatus.textContent =
            key.status === 'active'
                ? 'Active'
                : 'Inactive';

        apiKeyStatus.className =
            key.status === 'active'
                ? 'status-badge status-active'
                : 'status-badge status-inactive';
    }


    async function generateApiKey() {

        const id =
            Number(botId.value);

        if (!id) {
            return;
        }

        const confirmed =
            window.confirm(
                'Generate a new API key for this bot?'
            );

        if (!confirmed) {
            return;
        }

        await createApiKey(id);
    }


    async function regenerateApiKey() {

        const id =
            Number(botId.value);

        if (!id) {
            return;
        }

        const confirmed =
            window.confirm(
                'Regenerate this API key? The current key will stop working.'
            );

        if (!confirmed) {
            return;
        }

        await createApiKey(id);
    }


    async function createApiKey(id) {

        try {

            generateApiKeyButton.disabled = true;
            regenerateApiKeyButton.disabled = true;

            const response =
                await fetch(
                    '/api/admin-api-key.php',
                    {
                        method: 'POST',

                        credentials:
                            'same-origin',

                        headers: {
                            'Content-Type':
                                'application/json'
                        },

                        body: JSON.stringify({
                            bot_id: id
                        })
                    }
                );

            const data =
                await response.json();

            if (
                !response.ok ||
                !data.success
            ) {
                throw new Error(
                    data.error ||
                    'Failed to generate API key.'
                );
            }

            showApiKey(
                data.api_key
            );

        } catch (error) {

            showFormError(
                error.message
            );

        } finally {

            generateApiKeyButton.disabled =
                false;

            regenerateApiKeyButton.disabled =
                false;
        }
    }


    async function copyApiKey() {

        const value =
            apiKeyValue.textContent.trim();

        if (!value) {
            return;
        }

        try {

            await navigator.clipboard.writeText(
                value
            );

            const originalText =
                copyApiKeyButton.textContent;

            copyApiKeyButton.textContent =
                'Copied';

            setTimeout(
                function () {

                    copyApiKeyButton.textContent =
                        originalText;

                },
                1500
            );

        } catch (error) {

            window.alert(
                'Unable to copy API key.'
            );
        }
    }


    /*
     * ==========================================
     * COPY EMBED CODE
     * ==========================================
     */

    async function copyEmbedCode() {

        const code =
            embedCodeValue.textContent.trim();

        if (!code) {
            return;
        }

        try {

            await navigator.clipboard.writeText(
                code
            );

            const originalText =
                copyEmbedCodeButton.textContent;

            copyEmbedCodeButton.textContent =
                'Copied!';

            setTimeout(
                function () {

                    copyEmbedCodeButton.textContent =
                        originalText;

                },
                1500
            );

        } catch (error) {

            window.alert(
                'Unable to copy embed code.'
            );
        }
    }


    function closeModal() {

        botModal.hidden = true;

        clearFormError();
    }


    async function saveBot(event) {

        event.preventDefault();

        clearFormError();

        const payload = {

            id:
                botId.value
                    ? Number(botId.value)
                    : 0,

            name:
                botName.value.trim(),

            slug:
                botSlug.value.trim(),

            status:
                botStatus.value,

            system_prompt:
                systemPrompt.value.trim(),

            welcome_message:
                welcomeMessage.value.trim()
        };

        if (
            !payload.name ||
            !payload.slug
        ) {

            showFormError(
                'Bot name and slug are required.'
            );

            return;
        }

        saveBotButton.disabled = true;

        saveBotButton.textContent =
            'Saving...';

        try {

            const response =
                await fetch(
                    '/api/admin-bot.php',
                    {
                        method: 'POST',

                        credentials:
                            'same-origin',

                        headers: {
                            'Content-Type':
                                'application/json'
                        },

                        body: JSON.stringify(
                            payload
                        )
                    }
                );

            const data =
                await response.json();

            if (
                !response.ok ||
                !data.success
            ) {
                throw new Error(
                    data.error ||
                    'Failed to save bot.'
                );
            }

            closeModal();

            await loadBots();

        } catch (error) {

            showFormError(
                error.message
            );

        } finally {

            saveBotButton.disabled = false;

            saveBotButton.textContent =
                botId.value
                    ? 'Update Bot'
                    : 'Create Bot';
        }
    }


    async function deleteBot(id) {

        const bot =
            bots.find(function (item) {

                return Number(item.id) ===
                    Number(id);
            });

        if (!bot) {
            return;
        }

        const confirmed =
            window.confirm(
                `Delete "${bot.name}"?\n\nThis action cannot be undone.`
            );

        if (!confirmed) {
            return;
        }

        try {

            const response =
                await fetch(
                    '/api/admin-bot.php',
                    {
                        method: 'DELETE',

                        credentials:
                            'same-origin',

                        headers: {
                            'Content-Type':
                                'application/json'
                        },

                        body: JSON.stringify({
                            id:
                                Number(id)
                        })
                    }
                );

            const data =
                await response.json();

            if (
                !response.ok ||
                !data.success
            ) {
                throw new Error(
                    data.error ||
                    'Failed to delete bot.'
                );
            }

            await loadBots();

        } catch (error) {

            window.alert(
                error.message
            );
        }
    }


    async function logout() {

        try {

            await fetch(
                '/api/admin-logout.php',
                {
                    method: 'POST',
                    credentials:
                        'same-origin'
                }
            );

        } finally {

            window.location.href =
                '/admin/login.html';
        }
    }


    function clearFormError() {

        formError.hidden = true;
        formError.textContent = '';
    }


    function showFormError(message) {

        formError.textContent =
            message;

        formError.hidden = false;
    }


    function escapeHtml(value) {

        const div =
            document.createElement('div');

        div.textContent =
            String(value ?? '');

        return div.innerHTML;
    }


    /*
     * ==========================================
     * EVENT LISTENERS
     * ==========================================
     */

    createBotButton.addEventListener(
        'click',
        openCreateModal
    );

    refreshBots.addEventListener(
        'click',
        loadBots
    );

    generateApiKeyButton.addEventListener(
        'click',
        generateApiKey
    );

    regenerateApiKeyButton.addEventListener(
        'click',
        regenerateApiKey
    );

    copyApiKeyButton.addEventListener(
        'click',
        copyApiKey
    );

    copyEmbedCodeButton.addEventListener(
        'click',
        copyEmbedCode
    );

    closeModalButton.addEventListener(
        'click',
        closeModal
    );

    cancelButton.addEventListener(
        'click',
        closeModal
    );

    botForm.addEventListener(
        'submit',
        saveBot
    );

    logoutButton.addEventListener(
        'click',
        logout
    );

    botModal.addEventListener(
        'click',
        function (event) {

            if (
                event.target === botModal
            ) {
                closeModal();
            }
        }
    );


    botsTableBody.addEventListener(
        'click',
        function (event) {

            const button =
                event.target.closest(
                    'button[data-action]'
                );

            if (!button) {
                return;
            }

            const action =
                button.dataset.action;

            const id =
                button.dataset.id;

            if (action === 'edit') {
                openEditModal(id);
            }

            if (action === 'delete') {
                deleteBot(id);
            }
        }
    );


    async function init() {

        const authenticated =
            await checkSession();

        if (!authenticated) {
            return;
        }

        await loadBots();
    }


    init();

})();