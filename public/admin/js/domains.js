(function () {

    "use strict";

    let adminCsrfToken = "";
    const _nativeFetch = window.fetch;
    window.fetch = async function (resource, init = {}) {
        const options = { ...init };
        const method = (options.method || "GET").toUpperCase();
        if (["POST", "PUT", "PATCH", "DELETE"].includes(method)) {
            if (!adminCsrfToken) {
                try {
                    const sRes = await _nativeFetch("/api/admin-session.php", { credentials: "same-origin" });
                    const sData = await sRes.json().catch(() => ({}));
                    adminCsrfToken = sData.csrf_token || "";
                } catch (_) {}
            }
            if (adminCsrfToken) {
                options.headers = { ...(options.headers || {}), "X-CSRF-Token": adminCsrfToken };
            }
        }
        return _nativeFetch.call(this, resource, options);
    };

    const botSelect =
        document.getElementById("botSelect");

    const domainForm =
        document.getElementById("domainForm");

    const domainInput =
        document.getElementById("domainInput");

    const addDomainButton =
        document.getElementById("addDomainButton");

    const domainStatus =
        document.getElementById("domainStatus");

    const domainsTable =
        document.getElementById("domainsTable");

    const domainsTableBody =
        document.getElementById("domainsTableBody");

    const domainsEmpty =
        document.getElementById("domainsEmpty");


    function escapeHtml(value) {

        return String(value ?? "")
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }


    function showStatus(
        message,
        type = "loading"
    ) {

        domainStatus.hidden = false;

        domainStatus.className =
            "form-status " + type;

        domainStatus.textContent =
            message;
    }


    function clearStatus() {

        domainStatus.hidden = true;
        domainStatus.textContent = "";
        domainStatus.className =
            "form-status";
    }


    async function loadBots() {

        try {

            const response =
                await fetch(
                    "/api/admin-bots.php"
                );

            const data =
                await response.json();

            if (
                !response.ok ||
                !data.success
            ) {
                throw new Error(
                    data.error ||
                    "Unable to load bots."
                );
            }

            botSelect.innerHTML = `
                <option value="">
                    Select a bot
                </option>
            `;

            for (
                const bot of data.bots
            ) {

                if (
                    bot.status !== "active"
                ) {
                    continue;
                }

                const option =
                    document.createElement(
                        "option"
                    );

                option.value =
                    bot.id;

                option.textContent =
                    `${bot.name} (#${bot.id})`;

                botSelect.appendChild(
                    option
                );
            }

        } catch (error) {

            console.error(
                "Domain Management:",
                error
            );

            showStatus(
                "Unable to load bots.",
                "error"
            );
        }
    }


    async function loadDomains() {

        const botId =
            Number(botSelect.value);

        domainsTableBody.innerHTML = "";

        domainsTable.hidden = true;

        if (!botId) {

            domainsEmpty.hidden = false;

            domainsEmpty.textContent =
                "Select a bot to view authorized domains.";

            return;
        }

        domainsEmpty.hidden = false;

        domainsEmpty.textContent =
            "Loading domains...";

        try {

            const response =
                await fetch(
                    `/api/admin-domains.php?bot_id=${encodeURIComponent(botId)}`
                );

            const data =
                await response.json();

            if (
                !response.ok ||
                !data.success
            ) {
                throw new Error(
                    data.error ||
                    "Unable to load domains."
                );
            }

            const domains =
                Array.isArray(data.domains)
                    ? data.domains
                    : [];

            if (domains.length === 0) {

                domainsEmpty.hidden = false;

                domainsEmpty.textContent =
                    "No domains added for this bot yet.";

                return;
            }

            domainsEmpty.hidden = true;
            domainsTable.hidden = false;

            for (
                const domain of domains
            ) {

                const row =
                    document.createElement(
                        "tr"
                    );

                const status =
                    Number(domain.verified) === 1
                        ? "Verified"
                        : "Inactive";

                row.innerHTML = `
                    <td>
                        ${escapeHtml(domain.domain)}
                    </td>

                    <td>
                        ${escapeHtml(status)}
                    </td>

                    <td>
                        ${escapeHtml(domain.created_at)}
                    </td>

                    <td>
                        <button
                            type="button"
                            class="admin-button danger delete-domain-button"
                            data-domain-id="${Number(domain.id)}"
                        >
                            Delete
                        </button>
                    </td>
                `;

                domainsTableBody.appendChild(
                    row
                );
            }

        } catch (error) {

            console.error(
                "Domain Management:",
                error
            );

            domainsEmpty.hidden = false;

            domainsEmpty.textContent =
                error.message ||
                "Unable to load domains.";
        }
    }


    async function addDomain(
        event
    ) {

        event.preventDefault();

        const botId =
            Number(botSelect.value);

        const domain =
            domainInput.value.trim();

        if (!botId) {

            showStatus(
                "Please select a bot first.",
                "error"
            );

            return;
        }

        if (!domain) {

            showStatus(
                "Please enter a domain.",
                "error"
            );

            return;
        }

        addDomainButton.disabled = true;

        showStatus(
            "Adding domain...",
            "loading"
        );

        try {

            const response =
                await fetch(
                    "/api/admin-domains.php",
                    {
                        method: "POST",

                        headers: {
                            "Content-Type":
                                "application/json"
                        },

                        body: JSON.stringify({
                            bot_id:
                                botId,

                            domain:
                                domain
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
                    "Unable to add domain."
                );
            }

            domainInput.value = "";

            showStatus(
                "Domain added successfully.",
                "success"
            );

            await loadDomains();

        } catch (error) {

            console.error(
                "Domain Management:",
                error
            );

            showStatus(
                error.message ||
                "Unable to add domain.",
                "error"
            );

        } finally {

            addDomainButton.disabled = false;
        }
    }


    async function deleteDomain(
        domainId
    ) {

        const confirmed =
            window.confirm(
                "Delete this authorized domain?"
            );

        if (!confirmed) {
            return;
        }

        try {

            const response =
                await fetch(
                    "/api/admin-domains.php",
                    {
                        method: "DELETE",

                        headers: {
                            "Content-Type":
                                "application/json"
                        },

                        body: JSON.stringify({
                            id:
                                Number(domainId)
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
                    "Unable to delete domain."
                );
            }

            showStatus(
                "Domain deleted successfully.",
                "success"
            );

            await loadDomains();

        } catch (error) {

            console.error(
                "Domain Management:",
                error
            );

            showStatus(
                error.message ||
                "Unable to delete domain.",
                "error"
            );
        }
    }


    botSelect.addEventListener(
        "change",
        function () {

            clearStatus();

            loadDomains();
        }
    );


    domainForm.addEventListener(
        "submit",
        addDomain
    );


    domainsTableBody.addEventListener(
        "click",
        function (event) {

            const button =
                event.target.closest(
                    ".delete-domain-button"
                );

            if (!button) {
                return;
            }

            deleteDomain(
                button.dataset.domainId
            );
        }
    );


    loadBots();

})();