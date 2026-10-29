let conversations = [];
let filteredConversations = [];
let selectedConversationId = null;

document.addEventListener('DOMContentLoaded', () => {
    loadConversations();

    const searchInput =
        document.getElementById('conversationSearch');

    if (searchInput) {
        searchInput.addEventListener(
            'input',
            filterConversations
        );
    }
});

async function loadConversations() {

    const list =
        document.getElementById('conversationsList');

    if (!list) {
        return;
    }

    list.innerHTML = `
        <div class="conversations-loading">
            Loading conversations...
        </div>
    `;

    try {

        const response =
            await fetch('/api/conversations/');

        const data =
            await response.json();

        if (!response.ok || !data.success) {
            throw new Error(
                data.error ||
                'Failed to load conversations.'
            );
        }

        conversations =
            Array.isArray(data.conversations)
                ? data.conversations
                : [];

        filteredConversations =
            [...conversations];

        renderConversations();

        const urlParams =
            new URLSearchParams(window.location.search);

        const conversationId =
            Number(urlParams.get('conversation_id'));

        if (
            Number.isInteger(conversationId) &&
            conversationId > 0
        ) {
            const conversationExists =
                conversations.some(
                    conversation =>
                        Number(conversation.id) ===
                        conversationId
                );

            if (conversationExists) {
                await selectConversation(
                    conversationId
                );
            }
        }

    } catch (error) {

        console.error(
            'Conversation load error:',
            error
        );

        list.innerHTML = `
            <div class="conversations-error">
                Failed to load conversations.
                <br>
                <button
                    type="button"
                    onclick="loadConversations()"
                    style="
                        margin-top:10px;
                        border:0;
                        background:none;
                        color:#6941c6;
                        cursor:pointer;
                        font-weight:600;
                    "
                >
                    Try again
                </button>
            </div>
        `;
    }
}

function filterConversations() {

    const searchInput =
        document.getElementById('conversationSearch');

    const query =
        searchInput
            ? searchInput.value
                .trim()
                .toLowerCase()
            : '';

    if (!query) {
        filteredConversations =
            [...conversations];

        renderConversations();
        return;
    }

    filteredConversations =
        conversations.filter(conversation => {

            const title =
                String(
                    conversation.title || ''
                ).toLowerCase();

            const botName =
                String(
                    conversation.bot_name || ''
                ).toLowerCase();

            const latestMessage =
                String(
                    conversation.latest_message || ''
                ).toLowerCase();

            const sessionId =
                String(
                    conversation.session_id || ''
                ).toLowerCase();

            return (
                title.includes(query) ||
                botName.includes(query) ||
                latestMessage.includes(query) ||
                sessionId.includes(query)
            );
        });

    renderConversations();
}

function renderConversations() {

    const list =
        document.getElementById('conversationsList');

    if (!list) {
        return;
    }

    if (!filteredConversations.length) {

        list.innerHTML = `
            <div class="conversations-empty">
                No conversations found.
            </div>
        `;

        return;
    }

    list.innerHTML =
        filteredConversations
            .map(renderConversationItem)
            .join('');
}

function renderConversationItem(conversation) {

    const id =
        Number(conversation.id);

    const title =
        escapeHtml(
            conversation.title ||
            'Untitled conversation'
        );

    const botName =
        escapeHtml(
            conversation.bot_name ||
            'Unknown agent'
        );

    const preview =
        escapeHtml(
            conversation.latest_message ||
            'No messages yet.'
        );

    const messageCount =
        Number(
            conversation.message_count || 0
        );

    const time =
        formatConversationTime(
            conversation.updated_at
        );

    const activeClass =
        selectedConversationId === id
            ? ' active'
            : '';

    return `
        <button
            type="button"
            class="conversation-item${activeClass}"
            data-conversation-id="${id}"
            onclick="selectConversation(${id})"
        >

            <div class="conversation-item-top">

                <div class="conversation-title">
                    ${title}
                </div>

                <div class="conversation-time">
                    ${time}
                </div>

            </div>

            <div class="conversation-preview">
                ${preview}
            </div>

            <div class="conversation-meta">

                <span class="conversation-bot">
                    ${botName}
                </span>

                <span class="conversation-count">
                    ${messageCount}
                    ${messageCount === 1
                        ? 'message'
                        : 'messages'}
                </span>

            </div>

        </button>
    `;
}

async function selectConversation(id) {

    selectedConversationId =
        Number(id);

    renderConversations();

    const layout = document.getElementById('conversationsLayout');
    if (layout) {
        layout.classList.add('mobile-active');
    }

    const conversation =
        conversations.find(
            item =>
                Number(item.id) ===
                selectedConversationId
        );

    if (!conversation) {
        return;
    }

    const detail =
        document.getElementById(
            'conversationDetail'
        );

    if (detail) {
        detail.innerHTML = `
            <div class="conversation-empty-state">
                <div class="conversation-empty-icon">
                    ??
                </div>

                <h3>
                    Loading conversation...
                </h3>

                <p>
                    Loading messages.
                </p>
            </div>
        `;
    }

    try {

        const response =
            await fetch(
                `/api/conversations/messages/?conversation_id=${encodeURIComponent(selectedConversationId)}`
            );

        const data =
            await response.json();

        if (!response.ok || !data.success) {
            throw new Error(
                data.error ||
                'Failed to load conversation messages.'
            );
        }

        renderConversationMessages(
            data.conversation,
            data.messages
        );

    } catch (error) {

        console.error(
            'Conversation messages error:',
            error
        );

        if (detail) {
            detail.innerHTML = `
                <div class="conversation-empty-state">
                    <div class="conversation-empty-icon">
                        ?
                    </div>

                    <h3>
                        Failed to load conversation
                    </h3>

                    <p>
                        ${escapeHtml(error.message)}
                    </p>
                </div>
            `;
        }
    }
}

function renderConversationMessages(
    conversation,
    messages
) {

    const detail =
        document.getElementById(
            'conversationDetail'
        );

    if (!detail) {
        return;
    }

    const title =
        escapeHtml(
            conversation.title ||
            'Untitled conversation'
        );

    const botName =
        escapeHtml(
            conversation.bot_name ||
            'Unknown agent'
        );

    const conversationStatus =
        String(
            conversation.status || 'open'
        ).toLowerCase();

    const statusLabel =
        conversationStatus === 'resolved'
            ? 'Resolved'
            : 'Open';

    const statusClass =
        conversationStatus === 'resolved'
            ? 'resolved'
            : 'open';

    const statusAction =
        conversationStatus === 'resolved'
            ? 'reopen'
            : 'resolve';

    const statusActionLabel =
        conversationStatus === 'resolved'
            ? 'Re-open'
            : 'Resolve';

    const safeMessages =
        Array.isArray(messages)
            ? messages
            : [];

    const currentAssigneeId =
        conversation.assigned_user_id !== null &&
        conversation.assigned_user_id !== undefined
            ? String(conversation.assigned_user_id)
            : '';

    const currentAssigneeName =
        conversation.assigned_user_name ||
        'Unassigned';

    const messageHtml =
        safeMessages.length
            ? safeMessages
                .map(renderMessage)
                .join('')
            : `
                <div class="conversation-empty-state">
                    <h3>No messages</h3>
                    <p>
                        This conversation does not contain
                        any messages yet.
                    </p>
                </div>
            `;

    detail.innerHTML = `
        <div class="conversation-thread">

            <div class="conversation-thread-header">

                <div>
                    <button type="button" class="btn-conversations-back" id="btnConversationsBack" aria-label="Back to conversations list">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="19" y1="12" x2="5" y2="12"></line>
                            <polyline points="12 19 5 12 12 5"></polyline>
                        </svg>
                        <span>Back</span>
                    </button>

                    <div class="conversation-thread-title">
                        ${title}
                    </div>

                    <div class="conversation-thread-agent">
                        ${botName}
                    </div>
                </div>

                <div class="conversation-thread-actions">

                    <div class="conversation-assignee">

                        <span class="conversation-assignee-label">
                            Assigned to
                        </span>

                        <select
                            class="conversation-assignee-select"
                            data-conversation-id="${Number(conversation.id)}"
                            onchange="assignConversation(${Number(conversation.id)}, this.value)"
                        >
                            <option value="">
                                Unassigned
                            </option>
                        </select>

                    </div>

                    <span class="conversation-status ${statusClass}">
                        ${statusLabel}
                    </span>

                    <button
                        type="button"
                        class="conversation-status-button"
                        onclick="updateConversationStatus(${Number(conversation.id)}, '${statusAction}')"
                    >
                        ${statusActionLabel}
                    </button>

                    <span class="conversation-thread-meta">
                        ${safeMessages.length}
                        ${safeMessages.length === 1
                            ? 'message'
                            : 'messages'}
                    </span>

                </div>

            </div>

            <div
                class="conversation-messages"
                id="conversationMessages"
            >
                ${messageHtml}
            </div>

            <div class="conversation-notes-panel">

                <div class="conversation-notes-header">
                    Internal Notes
                </div>

                <div
                    id="conversationNotes"
                    class="conversation-notes"
                >
                    <div class="conversation-notes-loading">
                        Loading notes...
                    </div>
                </div>

                <div class="conversation-note-form">

                    <textarea
                        id="conversationNoteInput"
                        class="conversation-note-input"
                        rows="2"
                        maxlength="5000"
                        placeholder="Add an internal note..."
                    ></textarea>

                    <button
                        type="button"
                        class="conversation-note-button"
                        onclick="addConversationNote(${Number(conversation.id)})"
                    >
                        Add Note
                    </button>

                </div>

            </div>

        </div>
    `;

    const messagesContainer =
        document.getElementById(
            'conversationMessages'
        );

    if (messagesContainer) {
        messagesContainer.scrollTop =
            messagesContainer.scrollHeight;
    }

    const backBtn = document.getElementById('btnConversationsBack');
    if (backBtn) {
        backBtn.addEventListener('click', () => {
            const layout = document.getElementById('conversationsLayout');
            if (layout) {
                layout.classList.remove('mobile-active');
            }
        });
    }

    loadAndRenderAssignees(
        Number(conversation.id),
        currentAssigneeId
    );

    loadConversationNotes(
        Number(conversation.id)
    );
}

async function loadAndRenderAssignees(
    conversationId,
    currentAssigneeId
) {

    const select =
        document.querySelector(
            `.conversation-assignee-select[data-conversation-id="${conversationId}"]`
        );

    if (!select) {
        return;
    }

    const members =
        await loadConversationAssignees();

    select.innerHTML = `
        <option value="">
            Unassigned
        </option>
    `;

    members.forEach(member => {

        const option =
            document.createElement('option');

        option.value =
            String(member.id);

        option.textContent =
            member.name;

        if (
            String(member.id) ===
            String(currentAssigneeId)
        ) {
            option.selected = true;
        }

        select.appendChild(option);
    });
}

function renderMessage(message) {

    const role =
        String(
            message.role || ''
        ).toLowerCase();

    const isUser =
        role === 'user';

    const isAssistant =
        role === 'assistant';

    const messageClass =
        isUser
            ? 'user'
            : isAssistant
                ? 'assistant'
                : 'system';

    const roleLabel =
        isUser
            ? 'Visitor'
            : isAssistant
                ? 'AI Agent'
                : 'System';

    const content =
        escapeHtml(
            message.content || ''
        );

    const time =
        formatMessageTime(
            message.created_at
        );

    return `
        <div class="conversation-message-row ${messageClass}">

            <div class="conversation-message">

                <div class="conversation-message-header">

                    <span class="conversation-message-role">
                        ${roleLabel}
                    </span>

                    <span class="conversation-message-time">
                        ${time}
                    </span>

                </div>

                <div class="conversation-message-content">
                    ${content}
                </div>

            </div>

        </div>
    `;
}

async function loadConversationNotes(conversationId) {

    const container =
        document.getElementById(
            'conversationNotes'
        );

    if (!container) {
        return;
    }

    container.innerHTML = `
        <div class="conversation-notes-loading">
            Loading notes...
        </div>
    `;

    try {

        const response =
            await fetch(
                `/api/conversations/notes/?conversation_id=${encodeURIComponent(conversationId)}`
            );

        const data =
            await response.json();

        if (!response.ok || !data.success) {
            throw new Error(
                data.error ||
                'Failed to load notes.'
            );
        }

        renderConversationNotes(
            data.notes
        );

    } catch (error) {

        console.error(
            'Conversation notes load error:',
            error
        );

        container.innerHTML = `
            <div class="conversation-notes-error">
                Failed to load notes.
            </div>
        `;
    }
}

function renderConversationNotes(notes) {

    const container =
        document.getElementById(
            'conversationNotes'
        );

    if (!container) {
        return;
    }

    const safeNotes =
        Array.isArray(notes)
            ? notes
            : [];

    if (!safeNotes.length) {

        container.innerHTML = `
            <div class="conversation-notes-empty">
                No internal notes yet.
            </div>
        `;

        return;
    }

    container.innerHTML =
        safeNotes
            .map(note => {

                const author =
                    escapeHtml(
                        note.user_name ||
                        'Team member'
                    );

                const content =
                    escapeHtml(
                        note.content || ''
                    );

                const time =
                    formatMessageTime(
                        note.created_at
                    );

                return `
                    <div class="conversation-note">

                        <div class="conversation-note-meta">
                            <span>
                                ${author}
                            </span>

                            <span>
                                ${time}
                            </span>
                        </div>

                        <div class="conversation-note-content">
                            ${content}
                        </div>

                    </div>
                `;
            })
            .join('');
}

async function addConversationNote(
    conversationId
) {

    const input =
        document.getElementById(
            'conversationNoteInput'
        );

    const button =
        document.querySelector(
            '.conversation-note-button'
        );

    if (!input) {
        return;
    }

    const content =
        input.value.trim();

    if (!content) {
        input.focus();
        return;
    }

    if (button && button.disabled) {
        return;
    }

    try {

        if (button) {
            button.disabled = true;
            button.textContent = 'Adding...';
        }

        const response =
            await fetch(
                '/api/conversations/notes/',
                {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        conversation_id:
                            Number(conversationId),
                        content: content
                    })
                }
            );

        const data =
            await response.json();

        if (!response.ok || !data.success) {
            throw new Error(
                data.error ||
                'Failed to add note.'
            );
        }

        input.value = '';

        await loadConversationNotes(
            Number(conversationId)
        );

    } catch (error) {

        console.error(
            'Conversation note error:',
            error
        );

        alert(
            error.message ||
            'Failed to add note.'
        );

    } finally {

        if (button) {
            button.disabled = false;
            button.textContent = 'Add Note';
        }
    }
}
async function loadConversationAssignees() {

    try {

        const response =
            await fetch(
                '/api/conversations/assignees/'
            );

        const data =
            await response.json();

        if (!response.ok || !data.success) {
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
            'Assignees load error:',
            error
        );

        return [];
    }
}

async function assignConversation(
    conversationId,
    userId
) {

    try {

        const response =
            await fetch(
                '/api/conversations/assign/',
                {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        conversation_id:
                            Number(conversationId),
                        user_id:
                            userId === ''
                                ? null
                                : Number(userId)
                    })
                }
            );

        const data =
            await response.json();

        if (!response.ok || !data.success) {
            throw new Error(
                data.error ||
                'Failed to update assignment.'
            );
        }

        const updatedConversation =
            data.conversation;

        const index =
            conversations.findIndex(
                item =>
                    Number(item.id) ===
                    Number(conversationId)
            );

        if (index !== -1) {

            conversations[index] = {
                ...conversations[index],
                ...updatedConversation
            };
        }

        const filteredIndex =
            filteredConversations.findIndex(
                item =>
                    Number(item.id) ===
                    Number(conversationId)
            );

        if (filteredIndex !== -1) {

            filteredConversations[
                filteredIndex
            ] = {
                ...filteredConversations[
                    filteredIndex
                ],
                ...updatedConversation
            };
        }

        renderConversations();

        await selectConversation(
            Number(conversationId)
        );

    } catch (error) {

        console.error(
            'Conversation assignment error:',
            error
        );

        alert(
            error.message ||
            'Failed to update assignment.'
        );
    }
}
async function updateConversationStatus(
    conversationId,
    action
) {

    if (!conversationId) {
        return;
    }

    if (!['resolve', 'reopen'].includes(action)) {
        return;
    }

    try {

        const response =
            await fetch(
                '/api/conversations/status/',
                {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        conversation_id:
                            Number(conversationId),
                        action: action
                    })
                }
            );

        const data =
            await response.json();

        if (!response.ok || !data.success) {
            throw new Error(
                data.error ||
                'Failed to update conversation status.'
            );
        }

        const updatedConversation =
            data.conversation;

        const index =
            conversations.findIndex(
                item =>
                    Number(item.id) ===
                    Number(conversationId)
            );

        if (index !== -1) {

            conversations[index] = {
                ...conversations[index],
                ...updatedConversation
            };
        }

        const filteredIndex =
            filteredConversations.findIndex(
                item =>
                    Number(item.id) ===
                    Number(conversationId)
            );

        if (filteredIndex !== -1) {

            filteredConversations[
                filteredIndex
            ] = {
                ...filteredConversations[
                    filteredIndex
                ],
                ...updatedConversation
            };
        }

        renderConversations();

        const selectedConversation =
            conversations.find(
                item =>
                    Number(item.id) ===
                    Number(conversationId)
            );

        if (selectedConversation) {

            await selectConversation(
                Number(conversationId)
            );
        }

    } catch (error) {

        console.error(
            'Conversation status update error:',
            error
        );

        alert(
            error.message ||
            'Failed to update conversation status.'
        );
    }
}
function formatMessageTime(value) {

    if (!value) {
        return '';
    }

    const date =
        new Date(
            String(value).replace(
                ' ',
                'T'
            )
        );

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return date.toLocaleString(
        'en-IN',
        {
            day: '2-digit',
            month: 'short',
            hour: '2-digit',
            minute: '2-digit',
            hour12: true
        }
    );
}
function renderConversationDetail(conversation) {

    const detail =
        document.getElementById(
            'conversationDetail'
        );

    if (!detail) {
        return;
    }

    const title =
        escapeHtml(
            conversation.title ||
            'Untitled conversation'
        );

    const botName =
        escapeHtml(
            conversation.bot_name ||
            'Unknown agent'
        );

    const preview =
        escapeHtml(
            conversation.latest_message ||
            'No messages yet.'
        );

    detail.innerHTML = `
        <div
            style="
                height:100%;
                display:flex;
                flex-direction:column;
            "
        >

            <div
                style="
                    padding:18px 20px;
                    background:#ffffff;
                    border-bottom:1px solid #e5e7eb;
                "
            >

                <div
                    style="
                        color:#101828;
                        font-size:16px;
                        font-weight:700;
                        margin-bottom:5px;
                    "
                >
                    ${title}
                </div>

                <div
                    style="
                        color:#667085;
                        font-size:12px;
                    "
                >
                    ${botName}
                </div>

            </div>

            <div
                style="
                    flex:1;
                    overflow:auto;
                    padding:24px;
                "
            >

                <div
                    style="
                        max-width:720px;
                        margin:0 auto;
                    "
                >

                    <div
                        style="
                            padding:14px 16px;
                            background:#ffffff;
                            border:1px solid #e5e7eb;
                            border-radius:12px;
                            color:#344054;
                            font-size:13px;
                            line-height:1.6;
                        "
                    >
                        ${preview}
                    </div>

                </div>

            </div>

        </div>
    `;
}

function formatConversationTime(value) {

    if (!value) {
        return '';
    }

    const date =
        new Date(
            String(value).replace(
                ' ',
                'T'
            )
        );

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const now =
        new Date();

    const diff =
        now.getTime() -
        date.getTime();

    const minutes =
        Math.floor(
            diff / 60000
        );

    if (minutes < 1) {
        return 'Just now';
    }

    if (minutes < 60) {
        return `${minutes}m ago`;
    }

    const hours =
        Math.floor(
            minutes / 60
        );

    if (hours < 24) {
        return `${hours}h ago`;
    }

    const days =
        Math.floor(
            hours / 24
        );

    if (days < 7) {
        return `${days}d ago`;
    }

    return date.toLocaleDateString(
        'en-IN',
        {
            day: '2-digit',
            month: 'short'
        }
    );
}

function escapeHtml(value) {

    return String(value)
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
}










