let leads = [];
let filteredLeads = [];

let currentPage = 1;
let totalPages = 0;
let totalLeads = 0;

const state = {
    perPage: 20,
    status: '',
    botId: '',
    assignedUserId: '',
    search: ''
};

document.addEventListener(
    'DOMContentLoaded',
    () => {

        bindLeadEvents();
        populateLeadAssigneeFilter();
        loadLeads();

    }
);

function bindLeadEvents() {

    const searchInput =
        document.getElementById(
            'leadSearch'
        );

    const statusFilter =
        document.getElementById(
            'leadStatusFilter'
        );

    const botFilter =
        document.getElementById(
            'leadBotFilter'
        );

    const assigneeFilter =
        document.getElementById(
            'leadAssigneeFilter'
        );

    if (searchInput) {

        searchInput.addEventListener(
            'input',
            () => {

                state.search =
                    searchInput.value
                        .trim()
                        .toLowerCase();

                currentPage = 1;

                loadLeads();
            }
        );
    }

    if (statusFilter) {

        statusFilter.addEventListener(
            'change',
            () => {

                state.status =
                    statusFilter.value;

                currentPage = 1;

                loadLeads();
            }
        );
    }

    if (botFilter) {

        botFilter.addEventListener(
            'change',
            () => {

                state.botId =
                    botFilter.value;

                currentPage = 1;

                loadLeads();
            }
        );
    }

    if (assigneeFilter) {

        assigneeFilter.addEventListener(
            'change',
            () => {

                state.assignedUserId =
                    assigneeFilter.value;

                currentPage = 1;

                loadLeads();
            }
        );
    }
}

async function loadLeads() {

    showLeadsLoading();

    try {

        const params =
            new URLSearchParams();

        params.set(
            'page',
            String(currentPage)
        );

        params.set(
            'per_page',
            String(state.perPage)
        );

        if (state.status) {

            params.set(
                'status',
                state.status
            );
        }

        if (state.botId) {

            params.set(
                'bot_id',
                state.botId
            );
        }

        if (state.assignedUserId) {

            params.set(
                'assigned_user_id',
                state.assignedUserId
            );
        }

        if (state.search) {

            params.set(
                'search',
                state.search
            );
        }

        const response =
            await fetch(
                `/api/leads/?${params.toString()}`
            );

        const data =
            await response.json();

        if (
            !response.ok ||
            !data.success
        ) {

            throw new Error(
                data.error ||
                'Failed to load leads.'
            );
        }

        leads =
            Array.isArray(data.leads)
                ? data.leads
                : [];

        totalLeads =
            Number(
                data.pagination?.total || 0
            );

        totalPages =
            Number(
                data.pagination?.total_pages || 0
            );

        currentPage =
            Number(
                data.pagination?.page ||
                currentPage
            );

        populateBotFilter(
            leads
        );

                filteredLeads = [...leads];
                renderLeads();

    } catch (error) {

        console.error(
            'Lead loading error:',
            error
        );

        showLeadsError(
            error.message ||
            'Failed to load leads.'
        );
    }
}

function applyLeadFilters() {

    const search =
        state.search;

    if (!search) {

        filteredLeads =
            [...leads];

    } else {

        filteredLeads =
            leads.filter(
                lead => {

                    const searchable =
                        [
                            lead.name,
                            lead.email,
                            lead.phone,
                            lead.bot_name,
                            lead.status,
                            lead.metadata?.source
                        ]
                            .filter(Boolean)
                            .join(' ')
                            .toLowerCase();

                    return searchable.includes(
                        search
                    );
                }
            );
    }

    renderLeads();
}

function renderLeads() {

    const loading =
        document.getElementById(
            'leadsLoading'
        );

    const empty =
        document.getElementById(
            'leadsEmpty'
        );

    const wrapper =
        document.getElementById(
            'leadsTableWrapper'
        );

    const body =
        document.getElementById(
            'leadsTableBody'
        );

    if (!body) {
        return;
    }

    if (loading) {
        loading.hidden = true;
    }

    if (!filteredLeads.length) {

        if (wrapper) {
            wrapper.hidden = true;
        }

        if (empty) {
            empty.hidden = false;
        }

        renderLeadCount();

        renderPagination();

        return;
    }

    if (empty) {
        empty.hidden = true;
    }

    if (wrapper) {
        wrapper.hidden = false;
    }

    body.innerHTML =
        filteredLeads
            .map(
                lead =>
                    renderLeadRow(lead)
            )
            .join('');

    renderLeadCount();

    renderPagination();
}

function renderLeadRow(lead) {

    const name =
        escapeHtml(
            lead.name ||
            'Unnamed Lead'
        );

    const email =
        escapeHtml(
            lead.email ||
            'Unknown'
        );

    const phone =
        escapeHtml(
            lead.phone ||
            'Unknown'
        );

    const botName =
        escapeHtml(
            lead.bot_name ||
            'Unknown Agent'
        );

    const source =
        escapeHtml(
            lead.metadata?.source ||
            'Unknown'
        );

    const leadScore =
        lead.lead_score !== null && lead.lead_score !== undefined
            ? escapeHtml(String(lead.lead_score))
            : '__';
    const status =
        String(
            lead.status ||
            'NEW'
        ).toUpperCase();

    const statusLabel =
        formatStatusLabel(
            status
        );

    const statusClass =
        getStatusClass(
            status
        );

    const createdAt =
        formatLeadDate(
            lead.created_at
        );

    return `
        <tr
            class="lead-row"
            data-lead-id="${Number(lead.id)}"
            onclick="openLeadDetail(${Number(lead.id)})"
            tabindex="0"
        >

            <td>
                <div class="lead-name">
                    ${name}
                </div>
            </td>

            <td>
                <div class="lead-email">
                    ${email}
                </div>
            </td>

            <td>
                <div class="lead-phone">
                    ${phone}
                </div>
            </td>

            <td>
                <div class="lead-agent">
                    ${botName}
                </div>
            </td>

            <td>
                <div class="lead-status ${statusClass}">
                    ${statusLabel}
                </div>
            </td>

            <td>
                <span class="lead-score">
                    ${leadScore}
                </span>
            </td>
            <td>
                <span class="lead-source">
                    ${source}
                </div>
            </td>

            <td>
                <span class="lead-date">
                    ${createdAt}
                </div>
            </td>

        </tr>
    `;
}

async function populateLeadAssigneeFilter() {

    const filter =
        document.getElementById('leadAssigneeFilter');

    if (!filter) {
        return;
    }

    const members = await loadLeadAssignees();

    filter.innerHTML = `
        <option value="">
            All Assignees
        </option>
    `;

    members.forEach(member => {

        const option =
            document.createElement('option');

        option.value = String(member.id);
        option.textContent = member.name;

        filter.appendChild(option);
    });

    filter.value = state.assignedUserId;
}
function populateBotFilter(
    leadList
) {

    const select =
        document.getElementById(
            'leadBotFilter'
        );

    if (!select) {
        return;
    }

    const existingValue =
        state.botId;

    const bots =
        new Map();

    leadList.forEach(
        lead => {

            if (
                lead.bot_id &&
                lead.bot_name
            ) {

                bots.set(
                    String(lead.bot_id),
                    lead.bot_name
                );
            }
        }
    );

    select.innerHTML =
        '<option value="">All Agents</option>';

    bots.forEach(
        (name, id) => {

            const option =
                document.createElement(
                    'option'
                );

            option.value = id;
            option.textContent = name;

            if (
                String(existingValue) ===
                String(id)
            ) {
                option.selected = true;
            }

            select.appendChild(
                option
            );
        }
    );
}

function renderLeadCount() {

    const count =
        document.getElementById(
            'leadCount'
        );

    if (!count) {
        return;
    }

    const visible =
        filteredLeads.length;

    if (
        state.search &&
        visible !== totalLeads
    ) {

        count.textContent =
            `${visible} matching`;

        return;
    }

    count.textContent =
        `${totalLeads} ${
            totalLeads === 1
                ? 'lead'
                : 'leads'
        }`;
}

function renderPagination() {

    const container =
        document.getElementById(
            'leadsPagination'
        );

    if (!container) {
        return;
    }

    if (totalPages <= 1) {

        container.hidden = true;
        container.innerHTML = '';

        return;
    }

    container.hidden = false;

    const previousDisabled =
        currentPage <= 1
            ? 'disabled'
            : '';

    const nextDisabled =
        currentPage >= totalPages
            ? 'disabled'
            : '';

    container.innerHTML = `
        <button
            type="button"
            ${previousDisabled}
            onclick="changeLeadPage(${currentPage - 1})"
        >
            Previous
        </button>

        <button
            type="button"
            class="active"
        >
            ${currentPage}
        </button>

        <button
            type="button"
            ${nextDisabled}
            onclick="changeLeadPage(${currentPage + 1})"
        >
            Next
        </button>
    `;
}

function changeLeadPage(
    page
) {

    if (
        page < 1 ||
        page > totalPages
    ) {
        return;
    }

    currentPage = page;

    loadLeads();
}

function showLeadsLoading() {

    const loading =
        document.getElementById(
            'leadsLoading'
        );

    const empty =
        document.getElementById(
            'leadsEmpty'
        );

    const wrapper =
        document.getElementById(
            'leadsTableWrapper'
        );

    const pagination =
        document.getElementById(
            'leadsPagination'
        );

    if (loading) {
        loading.hidden = false;
    }

    if (empty) {
        empty.hidden = true;
    }

    if (wrapper) {
        wrapper.hidden = true;
    }

    if (pagination) {
        pagination.hidden = true;
    }
}

function showLeadsError(
    message
) {

    const loading =
        document.getElementById(
            'leadsLoading'
        );

    if (!loading) {
        return;
    }

    loading.hidden = false;

    loading.innerHTML = `
        <div class="leads-empty-title">
            Unable to load leads
        </div>

        <div class="leads-empty-text">
            ${escapeHtml(message)}
        </div>
    `;
}

function formatStatusLabel(
    status
) {

    const labels = {
        NEW: 'New',
        CONTACTED: 'Contacted',
        QUALIFIED: 'Qualified',
        CONVERTED: 'Converted',
        LOST: 'Lost'
    };

    return (
        labels[status] ||
        status
    );
}

function getStatusClass(
    status
) {

    const classes = {
        NEW: 'lead-status-new',
        CONTACTED: 'lead-status-contacted',
        QUALIFIED: 'lead-status-qualified',
        CONVERTED: 'lead-status-converted',
        LOST: 'lead-status-lost'
    };

    return (
        classes[status] ||
        'lead-status-new'
    );
}

function formatLeadDate(
    value
) {

    if (!value) {
    }

    const date =
        new Date(
            value.replace(
                ' ',
                'T'
            )
        );

    if (
        Number.isNaN(
            date.getTime()
        )
    ) {
        return escapeHtml(
            value
        );
    }

    return date.toLocaleString(
        'en-IN',
        {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        }
    );
}

function escapeHtml(
    value
) {

    return String(
        value ?? ''
    )
        .replaceAll(
            '&',
            '&amp;'
        )
        .replaceAll(
            '<',
            '&lt;'
        )
        .replaceAll(
            '>',
            '&gt;'
        )
        .replaceAll(
            '"',
            '&quot;'
        )
        .replaceAll(
            "'",
            '&#039;'
        );
}
//assigness function to load lead assignees from the API
async function loadLeadAssignees() {

    try {

        const response =
            await fetch(
                '/api/leads/assignees/'
            );

        const data =
            await response.json();

        if (
            !response.ok ||
            !data.success
        ) {

            throw new Error(
                data.error ||
                'Failed to load team members.'
            );
        }

        return Array.isArray(data.members)
            ? data.members
            : [];

    } catch (error) {

        console.error(
            'Lead assignees loading error:',
            error
        );

        return [];
    }
}



/* ========================================
   Lead Detail
======================================== */

async function openLeadDetail(
    leadId
) {

    const lead =
        leads.find(
            item =>
                Number(item.id) ===
                Number(leadId)
        );

    if (!lead) {
        return;
    }

    const panel =
        document.getElementById(
            'leadDetailPanel'
        );

    const title =
        document.getElementById(
            'leadDetailName'
        );

    const content =
        document.getElementById(
            'leadDetailContent'
        );

    if (!panel || !title || !content) {
        return;
    }

    title.textContent =
        lead.name ||
        'Unnamed Lead';

    const email =
        lead.email ||
        'Unknown';

    const phone =
        lead.phone ||
        'Unknown';
    const status =
        String(
            lead.status ||
            'NEW'
        ).toUpperCase();
    const source =
        lead.metadata?.source ||
        'Unknown';

    const message =
        lead.metadata?.message ||
        'No message';

    const pageUrl =
        lead.metadata?.page_url ||
        'Unknown';


    const userAgent =
        lead.metadata?.user_agent ||
        'Unknown';

    const agent =
        lead.bot_name ||
        'Unknown Agent';
    const createdAt = formatLeadDate(lead.created_at);

    content.innerHTML = `

        <div class="lead-detail-section">

            <div class="lead-detail-section-title">
                Contact
            </div>

            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    Email
                </div>

                <div class="lead-detail-field-value">
                    ${escapeHtml(email)}
                </div>

            </div>

            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    Phone
                </div>

                <div class="lead-detail-field-value">
                    ${escapeHtml(phone)}
                </div>

            </div>

        </div>

        <div class="lead-detail-section">

            <div class="lead-detail-section-title">
                Lead Information
            </div>

            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    Status
                </div>

                <div class="lead-detail-field-value">
                    <div class="lead-detail-status-wrapper">
                        <select
    id="leadDetailStatus"
    class="lead-detail-status-select"
    data-lead-id="${Number(lead.id)}"
>
    <option value="NEW" ${status === 'NEW' ? 'selected' : ''}>New</option>
    <option value="CONTACTED" ${status === 'CONTACTED' ? 'selected' : ''}>Contacted</option>
    <option value="QUALIFIED" ${status === 'QUALIFIED' ? 'selected' : ''}>Qualified</option>
    <option value="CONVERTED" ${status === 'CONVERTED' ? 'selected' : ''}>Converted</option>
    <option value="LOST" ${status === 'LOST' ? 'selected' : ''}>Lost</option>
</select>
                    </div>
                </div>

            </div>

            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    Lead Score
                </div>

                        ${lead.lead_score !== null && lead.lead_score !== undefined ? escapeHtml(String(lead.lead_score)) : '__'}
                    
            </div>

            </div>


            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    Assigned To
                </div>

                <div class="lead-detail-field-value">
                    <div class="lead-detail-assignment-wrapper">
                        <select
                            id="leadDetailAssignee"
                            class="lead-detail-assignee-select"
                            data-lead-id="${Number(lead.id)}"
                        >
                            <option value="">
                                Unassigned
                            </option>
                        </select>
                    </div>
                        <div class="lead-detail-assignee-info">
                            <div class="lead-detail-assignee-name">
                                ${escapeHtml(lead.assignee_name || 'Unassigned')}
                            </div>
                            <div class="lead-detail-assignee-email">
                                ${escapeHtml(lead.assignee_email || '')}
                            </div>
                        </div>
                </div>

            </div>

            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    AI Agent
                </div>

                <div class="lead-detail-field-value">
                    ${escapeHtml(agent)}
                </div>

            </div>

            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    Source
                </div>

                <div class="lead-detail-field-value">
                    ${escapeHtml(source)}
                </div>

            </div>

            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    Created
                </div>

                <div class="lead-detail-field-value">
                    ${escapeHtml(createdAt)}
                </div>

            </div>

            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    User Agent
                </div>

                <div class="lead-detail-field-value">
                    ${escapeHtml(userAgent)}
                </div>

            </div>

            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    Lead ID
                </div>

                <div class="lead-detail-field-value">
                    ${lead.id}
                </div>

            </div>

            <div class="lead-detail-field">

                <div class="lead-detail-field-label">
                    Conversation ID
                </div>

                <div class="lead-detail-field-value">
                    ${lead.conversation_id !== null && lead.conversation_id !== undefined ? lead.conversation_id : 'No conversation'}
                </div>

            </div>

                ${
                    lead.conversation_id !== null &&
                    lead.conversation_id !== undefined
                        ? `
                            <div style="margin-top: 10px;">
                                <button
                                    type="button"
                                    class="lead-detail-conversation-button"
                                    onclick="openLeadConversation(${Number(lead.conversation_id)})"
                                >
                                    Open Conversation
                                </button>
                            </div>
                        `
                        : ''
                }


        </div>

        <div class="lead-detail-section">

            <div class="lead-detail-section-title">
                Message
            </div>

            <div class="lead-detail-field-value">
                ${escapeHtml(message)}
            </div>

        </div>

        <div class="lead-detail-section">

            <div class="lead-detail-section-title">
                Page
            </div>

            <div class="lead-detail-field-value">
                ${escapeHtml(pageUrl)}
            </div>

        </div>
    `;

    panel.hidden = false;

    document.body.classList.add(
        'lead-detail-open'
    );

    bindLeadDetailStatus();
    bindLeadDetailAssignee();

    const assigneeSelect =
        document.getElementById('leadDetailAssignee');

    if (assigneeSelect) {
        const members = await loadLeadAssignees();

        members.forEach(member => {
            const option = document.createElement('option');

            option.value = String(member.id);
            option.textContent = member.name;

            if (
                lead.assigned_user_id !== null &&
                Number(lead.assigned_user_id) === Number(member.id)
            ) {
                option.selected = true;
            }

            assigneeSelect.appendChild(option);
        });
    }
}

async function updateLeadAssignment(leadId, assignedUserId) {

    const lead = leads.find(
        item => Number(item.id) === Number(leadId)
    );

    if (!lead) {
        return;
    }

    const previousAssigneeId =
        lead.assigned_user_id === null ||
        lead.assigned_user_id === undefined
            ? null
            : Number(lead.assigned_user_id);

    const newAssigneeId =
        assignedUserId === '' ||
        assignedUserId === null
            ? null
            : Number(assignedUserId);

    if (previousAssigneeId === newAssigneeId) {
        return;
    }

    try {

        const response = await fetch(
            '/api/leads/assign/',
            {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({
                    lead_id: Number(leadId),
                    assigned_user_id: newAssigneeId
                })
            }
        );

        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(
                data.message ||
                'Failed to update lead assignment.'
            );
        }

        lead.assigned_user_id =
            data.assigned_user_id === null
                ? null
                : Number(data.assigned_user_id);

        lead.assignee = data.assignee;

        lead.assignee_name =
            data.assignee
                ? data.assignee.name
                : null;

        lead.assignee_email =
            data.assignee
                ? data.assignee.email
                : null;

        console.log(
            'Lead assignment updated:',
            data
        );

    } catch (error) {

        console.error(
            'Lead assignment update error:',
            error
        );

        alert(
            error.message ||
            'Failed to update lead assignment.'
        );

    }
}
async function updateLeadStatus(leadId, newStatus) {

    const lead = leads.find(
        item => Number(item.id) === Number(leadId)
    );

    if (!lead) {
        return;
    }

    const previousStatus = lead.status;

    if (previousStatus === newStatus) {
        return;
    }

    try {

        const response = await fetch(
            '/api/leads/status/',
            {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({
                    lead_id: Number(leadId),
                    status: newStatus
                })
            }
        );

        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(
                data.message ||
                'Failed to update lead status.'
            );
        }

        lead.status = data.status;

        renderLeads();

        console.log(
            'Lead status updated:',
            data
        );

    } catch (error) {

        console.error(
            'Lead status update failed:',
            error
        );

        const select =
            document.getElementById(
                'leadDetailStatus'
            );

        if (select) {
            select.value = previousStatus;
        }

        alert(
            error.message ||
            'Failed to update lead status.'
        );
    }
}
function bindLeadDetailStatus() {

    const select =
        document.getElementById(
            'leadDetailStatus'
        );

    if (!select) {
        return;
    }

    select.addEventListener(
        'change',
        async () => {

            const leadId =
                Number(
                    select.dataset.leadId
                );

            const newStatus =
                select.value;

            select.disabled = true;

            await updateLeadStatus(
                leadId,
                newStatus
            );

            select.disabled = false;
        }
    );
}
function bindLeadDetailAssignee() {

    const select =
        document.getElementById('leadDetailAssignee');

    if (!select) {
        return;
    }

    select.addEventListener('change', async function () {

        const leadId =
            Number(this.dataset.leadId);

        const newAssigneeId =
            this.value;

        this.disabled = true;

        try {

            await updateLeadAssignment(
                leadId,
                newAssigneeId
            );

        } finally {

            this.disabled = false;

        }

    });
}
function openLeadConversation(conversationId) {

    const id =
        Number(conversationId);

    if (!Number.isInteger(id) || id <= 0) {
        return;
    }

    window.location.href =
        `/dashboard/conversations/?conversation_id=${encodeURIComponent(id)}`;
}
function closeLeadDetail() {

    const panel =
        document.getElementById(
            'leadDetailPanel'
        );

    if (!panel) {
        return;
    }

    panel.hidden = true;

    document.body.classList.remove(
        'lead-detail-open'
    );
}

document.addEventListener(
    'DOMContentLoaded',
    () => {

        const closeButton =
            document.getElementById(
                'closeLeadDetail'
            );

        if (closeButton) {

            closeButton.addEventListener(
                'click',
                closeLeadDetail
            );
        }

    }
);








function openCreateLeadModal() {

    const modal =
        document.getElementById(
            'createLeadModal'
        );

    if (!modal) {
        return;
    }

    modal.hidden = false;
    document.body.classList.add(
        'create-lead-modal-open'
    );
}

function closeCreateLeadModal() {

    const modal =
        document.getElementById(
            'createLeadModal'
        );

    if (!modal) {
        return;
    }

    modal.hidden = true;
    document.body.classList.remove(
        'create-lead-modal-open'
    );
}

document.addEventListener(
    'DOMContentLoaded',
    () => {

        const addButton =
            document.getElementById(
                'addLeadButton'
            );

        const closeButton =
            document.getElementById(
                'closeCreateLeadModal'
            );

        const cancelButton =
            document.getElementById(
                'cancelCreateLead'
            );

        const backdrop =
            document.querySelector(
                '.create-lead-modal-backdrop'
            );

        if (addButton) {
            addButton.addEventListener(
                'click',
                openCreateLeadModal
            );
        }

        if (closeButton) {
            closeButton.addEventListener(
                'click',
                closeCreateLeadModal
            );
        }

        if (cancelButton) {
            cancelButton.addEventListener(
                'click',
                closeCreateLeadModal
            );
        }

        if (backdrop) {
            backdrop.addEventListener(
                'click',
                closeCreateLeadModal
            );
        }

    }
);


async function loadCreateLeadAgents() {

    try {

        const response =
            await fetch(
                '/api/agents/'
            );

        const data =
            await response.json();

        if (
            !response.ok ||
            !data.success
        ) {
            throw new Error(
                data.error ||
                'Failed to load agents.'
            );
        }

        return Array.isArray(data.bots)
            ? data.bots
            : [];

    } catch (error) {

        console.error(
            'Create lead agents loading error:',
            error
        );

        return [];
    }
}


async function populateCreateLeadForm() {

    const agentSelect =
        document.getElementById(
            'createLeadBot'
        );

    const assigneeSelect =
        document.getElementById(
            'createLeadAssignee'
        );

    if (!agentSelect || !assigneeSelect) {
        return;
    }

    const [agents, members] =
        await Promise.all([
            loadCreateLeadAgents(),
            loadLeadAssignees()
        ]);

    agentSelect.innerHTML =
        '<option value="">Select Agent</option>';

    agents.forEach(agent => {

        const option =
            document.createElement(
                'option'
            );

        option.value = String(agent.id);
        option.textContent = agent.name;

        agentSelect.appendChild(option);
    });

    assigneeSelect.innerHTML =
        '<option value="">Unassigned</option>';

    members.forEach(member => {

        const option =
            document.createElement(
                'option'
            );

        option.value = String(member.id);
        option.textContent = member.name;

        assigneeSelect.appendChild(option);
    });
}
