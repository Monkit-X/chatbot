/**
 * Conversations Management Dashboard
 * Dynamic data flow with MySQL backing, conditional Lead Details sidebar,
 * and sticky note action bar.
 */

let conversations = [];
let filteredConversations = [];
let selectedConversationId = null;
let currentConversation = null;
let activeFilter = 'all';
let activeChannel = 'all';
let searchQuery = '';
let teamMembers = [];

document.addEventListener('DOMContentLoaded', async () => {
    initFilters();
    await loadTeamMembers();
    await loadConversations();
});

/* ==========================================================================
   Filter & Search Initialization
   ========================================================================== */
function initFilters() {
    // Tab pills
    const pillButtons = document.querySelectorAll('.convo-pill');
    pillButtons.forEach(btn => {
        btn.addEventListener('click', () => {
            pillButtons.forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            activeFilter = btn.getAttribute('data-filter') || 'all';
            applyFilters();
        });
    });

    // Search input
    const searchInput = document.getElementById('conversationSearch');
    if (searchInput) {
        searchInput.addEventListener('input', (e) => {
            searchQuery = e.target.value.trim().toLowerCase();
            applyFilters();
        });
    }

    // Channel filter dropdown
    const channelSelect = document.getElementById('channelFilterSelect');
    if (channelSelect) {
        channelSelect.addEventListener('change', (e) => {
            activeChannel = e.target.value.toLowerCase();
            applyFilters();
        });
    }
}

/* ==========================================================================
   Team Members Loading
   ========================================================================== */
async function loadTeamMembers() {
    try {
        const res = await fetch('/api/conversations/assignees/');
        const data = await res.json();
        if (res.ok && data.success && Array.isArray(data.members)) {
            teamMembers = data.members;
        }
    } catch (err) {
        console.error('Failed to load assignees:', err);
    }
}

/* ==========================================================================
   Conversations API Loading
   ========================================================================== */
async function loadConversations(preserveSelected = true) {
    const list = document.getElementById('conversationsList');
    if (!list) return;

    if (!conversations.length) {
        list.innerHTML = `<div class="conversations-loading">Loading conversations...</div>`;
    }

    try {
        const response = await fetch('/api/conversations/');
        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(data.error || 'Failed to load conversations.');
        }

        // 1. Update Pill Counts Dynamically from MySQL Aggregates
        if (data.counts) {
            updatePillCount('countAll', data.counts.all);
            updatePillCount('countOpen', data.counts.open);
            updatePillCount('countResolved', data.counts.resolved);
            updatePillCount('countUnassigned', data.counts.unassigned);
            updatePillCount('countHuman', data.counts.human);
            updatePillCount('countLeads', data.counts.leads);
        }

        // 2. Set conversations list
        conversations = Array.isArray(data.conversations) ? data.conversations : [];
        applyFilters();

        // 3. Auto-select from URL parameter or preserve selection
        const urlParams = new URLSearchParams(window.location.search);
        const urlConvoId = Number(urlParams.get('conversation_id'));

        if (urlConvoId > 0 && conversations.some(c => Number(c.id) === urlConvoId)) {
            await selectConversation(urlConvoId);
        } else if (preserveSelected && selectedConversationId) {
            const exists = conversations.some(c => Number(c.id) === selectedConversationId);
            if (exists) {
                await selectConversation(selectedConversationId);
            } else if (conversations.length > 0) {
                await selectConversation(Number(conversations[0].id));
            }
        } else if (conversations.length > 0 && !selectedConversationId) {
            await selectConversation(Number(conversations[0].id));
        }

    } catch (error) {
        console.error('Conversation load error:', error);
        list.innerHTML = `
            <div class="conversations-error">
                Failed to load conversations.
                <br>
                <button type="button" class="btn-link-retry" onclick="loadConversations()">
                    Try again
                </button>
            </div>
        `;
    }
}

function updatePillCount(elementId, count) {
    const el = document.getElementById(elementId);
    if (el) {
        el.textContent = count !== undefined && count !== null ? count : '0';
    }
}

/* ==========================================================================
   Filter & Search Application
   ========================================================================== */
function applyFilters() {
    filteredConversations = conversations.filter(convo => {
        // Tab pill filter
        if (activeFilter === 'open' && convo.status !== 'open') return false;
        if (activeFilter === 'resolved' && convo.status !== 'resolved') return false;
        if (activeFilter === 'unassigned' && (convo.assigned_user_id !== null && convo.assigned_user_id !== '')) return false;
        if (activeFilter === 'human' && (convo.status !== 'open' || !convo.assigned_user_id)) return false;
        if (activeFilter === 'leads' && !convo.has_lead) return false;

        // Channel filter
        if (activeChannel !== 'all') {
            const cStr = String(convo.channel || '').toLowerCase();
            if (activeChannel === 'website' && !cStr.includes('website') && !cStr.includes('widget')) return false;
            if (activeChannel === 'whatsapp' && !cStr.includes('whatsapp')) return false;
            if (activeChannel === 'instagram' && !cStr.includes('instagram')) return false;
            if (activeChannel === 'facebook' && !cStr.includes('facebook')) return false;
            if (activeChannel === 'telegram' && !cStr.includes('telegram')) return false;
        }

        // Search Query
        if (searchQuery) {
            const name = String(convo.customer_name || '').toLowerCase();
            const msg = String(convo.latest_message || '').toLowerCase();
            const email = String(convo.lead_email || '').toLowerCase();
            const phone = String(convo.lead_phone || '').toLowerCase();
            const bot = String(convo.bot_name || '').toLowerCase();
            const title = String(convo.title || '').toLowerCase();

            if (!name.includes(searchQuery) &&
                !msg.includes(searchQuery) &&
                !email.includes(searchQuery) &&
                !phone.includes(searchQuery) &&
                !bot.includes(searchQuery) &&
                !title.includes(searchQuery)) {
                return false;
            }
        }

        return true;
    });

    renderConversationsList();
}

/* ==========================================================================
   Render Left Column (List)
   ========================================================================== */
function renderConversationsList() {
    const list = document.getElementById('conversationsList');
    if (!list) return;

    if (!filteredConversations.length) {
        list.innerHTML = `<div class="conversations-empty">No conversations match your criteria.</div>`;
        return;
    }

    list.innerHTML = filteredConversations.map(c => renderConversationItem(c)).join('');
}

function renderConversationItem(c) {
    const id = Number(c.id);
    const isActive = selectedConversationId === id;
    const name = escapeHtml(c.customer_name || (c.has_lead ? 'Contact Lead' : 'Unknown Visitor'));
    const isUnknown = !c.has_lead || name === 'Unknown Visitor';
    const initials = isUnknown ? getVisitorIconSvg() : getInitials(name);
    const avatarColor = isUnknown ? 'background: #f1f5f9; color: #64748b;' : getAvatarColor(name);

    const relativeTime = formatRelativeTime(c.updated_at || c.created_at);
    const snippet = escapeHtml(c.latest_message || 'No messages yet');
    const channelBadgeHtml = getChannelBadgeHtml(c.channel);
    const negFlagHtml = Number(c.has_negative_feedback) === 1
        ? `<span style="display:inline-flex;align-items:center;gap:3px;font-size:10.5px;font-weight:600;padding:2px 6px;border-radius:999px;background:#fef2f2;color:#dc2626;border:1px solid #fecaca;margin-left:6px;" title="${Number(c.negative_feedback_count || 1)} negative rating(s)">👎 Flagged</span>`
        : '';

    return `
        <button
            type="button"
            class="conversation-item ${isActive ? 'active' : ''}"
            data-conversation-id="${id}"
            onclick="selectConversation(${id})"
        >
            <div class="convo-avatar" style="${avatarColor}">
                ${initials}
            </div>

            <div class="convo-item-body">
                <div class="convo-item-top">
                    <span class="convo-item-name">${name}${negFlagHtml}</span>
                    <span class="convo-item-time">${relativeTime}</span>
                </div>

                <div class="convo-item-snippet">
                    ${snippet}
                </div>

                <div class="convo-item-meta">
                    ${channelBadgeHtml}
                </div>
            </div>
        </button>
    `;
}

/* ==========================================================================
   Select Conversation & Render View
   ========================================================================== */
async function selectConversation(id) {
    selectedConversationId = Number(id);

    // Update list selection highlight
    document.querySelectorAll('.conversation-item').forEach(el => {
        if (Number(el.getAttribute('data-conversation-id')) === selectedConversationId) {
            el.classList.add('active');
        } else {
            el.classList.remove('active');
        }
    });

    const layout = document.getElementById('conversationsLayout');
    const emptyState = document.getElementById('conversationEmptyState');
    const activeView = document.getElementById('conversationThreadActive');
    const detailsSidebar = document.getElementById('conversationDetailsSidebar');

    if (emptyState) emptyState.style.display = 'none';
    if (activeView) activeView.style.display = 'flex';

    if (layout) {
        layout.classList.add('mobile-active');
    }

    try {
        const response = await fetch(`/api/conversations/messages/?conversation_id=${encodeURIComponent(id)}`);
        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(data.error || 'Failed to load conversation details.');
        }

        currentConversation = data.conversation;
        const messages = Array.isArray(data.messages) ? data.messages : [];

        // 1. CONDITIONAL RENDERING OF 3RD COLUMN
        // Only show Conversation Details block if visitor submitted a lead form (has_lead === true)
        const hasLead = Boolean(currentConversation.has_lead);

        if (hasLead) {
            layout.classList.remove('no-lead-detail');
            layout.classList.add('has-lead-detail');
            detailsSidebar.style.display = 'flex';
            renderConversationDetailsSidebar(currentConversation);
        } else {
            layout.classList.remove('has-lead-detail');
            layout.classList.add('no-lead-detail');
            detailsSidebar.style.display = 'none';
            detailsSidebar.innerHTML = '';
        }

        // 2. Render Middle Thread Header & Messages
        renderThreadHeader(currentConversation, hasLead);
        renderMessages(messages);

        // 3. Scroll to bottom
        const msgContainer = document.getElementById('conversationMessages');
        if (msgContainer) {
            msgContainer.scrollTop = msgContainer.scrollHeight;
            requestAnimationFrame(() => {
                msgContainer.scrollTop = msgContainer.scrollHeight;
            });
            setTimeout(() => {
                msgContainer.scrollTop = msgContainer.scrollHeight;
            }, 60);
        }

    } catch (error) {
        console.error('Conversation messages error:', error);
        const msgContainer = document.getElementById('conversationMessages');
        if (msgContainer) {
            msgContainer.innerHTML = `
                <div class="conversations-error">
                    ${escapeHtml(error.message)}
                </div>
            `;
        }
    }
}

/* ==========================================================================
   Render Middle Thread Header
   ========================================================================== */
function renderThreadHeader(convo, hasLead) {
    const header = document.getElementById('threadHeader');
    if (!header) return;

    const name = escapeHtml(convo.customer_name || (hasLead ? 'Contact Lead' : 'Unknown Visitor'));
    const isUnknown = !hasLead || name === 'Unknown Visitor';
    const initials = isUnknown ? getVisitorIconSvg(20) : getInitials(name);
    const avatarColor = isUnknown ? 'background: #f1f5f9; color: #64748b;' : getAvatarColor(name);
    const channelBadgeHtml = getChannelBadgeHtml(convo.channel);

    const isHuman = convo.status === 'human';
    const isResolved = convo.status === 'resolved';
    let statusLabel = 'AI Mode';
    let statusClass = 'open';

    if (isHuman) {
        statusLabel = 'Human Mode';
        statusClass = 'human';
    } else if (isResolved) {
        statusLabel = 'Resolved';
        statusClass = 'resolved';
    }

    const statusBtnLabel = isResolved ? 'Re-open' : 'Resolve';
    const nextAction = isResolved ? 'reopen' : 'resolve';

    // Handover toggle button
    let handoverBtnHtml = '';
    if (isHuman) {
        handoverBtnHtml = `
            <button type="button" class="btn-return-ai" style="height:32px; padding:0 12px; font-size:12px;" onclick="returnToAi(${convo.id})" title="Return conversation to AI Assistant">
                🤖 Return to AI
            </button>
        `;
    } else if (!isResolved) {
        handoverBtnHtml = `
            <button type="button" class="btn-transfer-main" style="height:32px; padding:0 12px; font-size:12px;" onclick="transferToHuman(${convo.id})" title="Transfer to human agent">
                👤 Take Over
            </button>
        `;
    }

    header.innerHTML = `
        <div class="thread-header-left">
            <button type="button" id="btnConversationsBack" class="btn-conversations-back" onclick="handleMobileBack()">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <line x1="19" y1="12" x2="5" y2="12"></line>
                    <polyline points="12 19 5 12 12 5"></polyline>
                </svg>
                <span>Back</span>
            </button>

            <div class="thread-avatar" style="${avatarColor}">
                ${initials}
            </div>

            <div class="thread-title-wrap">
                <div class="thread-name">${name}</div>
                <div class="thread-badges">
                    ${channelBadgeHtml}
                    <span class="thread-status-badge ${statusClass}">
                        <span style="font-size: 8px;">●</span> ${statusLabel}
                    </span>
                </div>
            </div>
        </div>

        <div class="thread-header-actions">
            ${handoverBtnHtml}
            <select class="details-assignee-select" onchange="assignConversation(${convo.id}, this.value)">
                <option value="">Unassigned</option>
                ${teamMembers.map(m => `
                    <option value="${m.id}" ${String(convo.assigned_user_id) === String(m.id) ? 'selected' : ''}>
                        ${escapeHtml(m.name)}
                    </option>
                `).join('')}
            </select>
            <button type="button" class="btn-resolve-main" style="width:auto; height:32px; padding: 0 12px; font-size:12px; margin:0;" onclick="updateConversationStatus(${convo.id}, '${nextAction}')">
                ${statusBtnLabel}
            </button>
        </div>
    `;
}

function handleMobileBack() {
    const layout = document.getElementById('conversationsLayout');
    if (layout) {
        layout.classList.remove('mobile-active');
    }
}

/* ==========================================================================
   Render Chat Messages
   ========================================================================== */
function renderMessages(messages) {
    const container = document.getElementById('conversationMessages');
    if (!container) return;

    if (!messages.length) {
        container.innerHTML = `
            <div class="conversation-empty-state" style="padding: 30px;">
                <p>No messages exchanged yet.</p>
            </div>
        `;
        return;
    }

    container.innerHTML = messages.map(m => {
        const isVisitor = String(m.role || '').toLowerCase() === 'user';
        const isAgent = Boolean(m.is_human) || String(m.role || '').toLowerCase() === 'agent';
        let roleClass = 'assistant';
        if (isVisitor) roleClass = 'visitor';
        if (isAgent) roleClass = 'assistant agent';

        const formattedTime = formatClockTime(m.created_at);
        const authorBadge = isAgent ? `
            <div class="agent-author-tag">
                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                    <circle cx="12" cy="7" r="4"></circle>
                </svg>
                <span>${escapeHtml(m.author_name || 'Staff Agent')}</span>
            </div>
        ` : '';

        // Translation toggle for visitor messages
        const translateBtn = isVisitor ? `
            <div style="display:flex; justify-content:flex-end;">
                <button type="button" class="btn-translate-toggle" id="transBtn_${m.id}" onclick="toggleTranslation(${m.id})">
                    🌐 Translate
                </button>
            </div>
        ` : '';

        return `
            <div class="message-row ${roleClass}" id="msgRow_${m.id}">
                ${authorBadge}
                <div class="message-bubble" id="msgBubble_${m.id}" data-original="${escapeHtml(m.content || '')}">
                    ${escapeHtml(m.content || '')}
                </div>
                ${translateBtn}
                <div class="message-time">
                    ${formattedTime}
                </div>
            </div>
        `;
    }).join('');
}

/* ==========================================================================
   Render Right Column (Conversation Details Sidebar - ONLY when has_lead)
   ========================================================================== */
function renderConversationDetailsSidebar(convo) {
    const sidebar = document.getElementById('conversationDetailsSidebar');
    if (!sidebar) return;

    const lead = convo.lead || {};
    const name = escapeHtml(convo.customer_name || lead.name || 'Lead Contact');
    const phone = escapeHtml(convo.lead_phone || lead.phone || '—');
    const email = escapeHtml(convo.lead_email || lead.email || '—');
    const channelBadgeHtml = getChannelBadgeHtml(convo.channel);

    const scoreVal = lead.lead_score !== null && lead.lead_score !== undefined ? Number(lead.lead_score) : 75;
    let scoreBadgeClass = 'high';
    let scoreBadgeText = 'High';
    if (scoreVal < 40) {
        scoreBadgeClass = 'low';
        scoreBadgeText = 'Low';
    } else if (scoreVal < 70) {
        scoreBadgeClass = 'medium';
        scoreBadgeText = 'Medium';
    }

    const leadStatus = escapeHtml(lead.lead_status || 'Qualified');
    const isResolved = convo.status === 'resolved';
    const statusBtnLabel = isResolved ? 'Re-open Conversation' : 'Mark as Resolved';
    const nextAction = isResolved ? 'reopen' : 'resolve';

    const initials = getInitials(name);
    const avatarColor = getAvatarColor(name);

    sidebar.innerHTML = `
        <div class="details-header">
            <span class="details-header-title">Conversation Details</span>
            <span class="details-header-action" title="Options">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor">
                    <circle cx="12" cy="5" r="1.5"></circle>
                    <circle cx="12" cy="12" r="1.5"></circle>
                    <circle cx="12" cy="19" r="1.5"></circle>
                </svg>
            </span>
        </div>

        <div class="details-profile-card">
            <div class="details-avatar" style="${avatarColor}">
                ${initials}
            </div>
            <div class="details-name">${name}</div>
            ${phone !== '—' ? `
                <a href="tel:${phone}" class="details-contact-link">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path>
                    </svg>
                    <span>${phone}</span>
                </a>
            ` : ''}
            ${email !== '—' ? `
                <a href="mailto:${email}" class="details-contact-link">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
                        <polyline points="22,6 12,13 2,6"></polyline>
                    </svg>
                    <span>${email}</span>
                </a>
            ` : ''}
        </div>

        <div class="details-section-rows">
            <div class="details-row">
                <span class="details-row-label">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="2" y1="12" x2="22" y2="12"></line>
                        <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path>
                    </svg>
                    Source
                </span>
                <span class="details-row-value">${channelBadgeHtml}</span>
            </div>

            <div class="details-row">
                <span class="details-row-label">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon>
                    </svg>
                    Lead Score
                </span>
                <span class="details-row-value" style="display:flex; align-items:center; gap:6px;">
                    <span style="font-weight:700;">${scoreVal}</span>
                    <span class="score-badge ${scoreBadgeClass}">${scoreBadgeText}</span>
                </span>
            </div>

            <div class="details-row">
                <span class="details-row-label">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"></path>
                        <line x1="7" y1="7" x2="7.01" y2="7"></line>
                    </svg>
                    Status Tag
                </span>
                <span class="details-row-value">
                    <span class="details-tag">${leadStatus}</span>
                </span>
            </div>

            <div class="details-row">
                <span class="details-row-label">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                        <circle cx="12" cy="7" r="4"></circle>
                    </svg>
                    Assignee
                </span>
                <select class="details-assignee-select" onchange="assignConversation(${convo.id}, this.value)">
                    <option value="">Unassigned</option>
                    ${teamMembers.map(m => `
                        <option value="${m.id}" ${String(convo.assigned_user_id) === String(m.id) ? 'selected' : ''}>
                            ${escapeHtml(m.name)}
                        </option>
                    `).join('')}
                </select>
            </div>
        </div>

        <div class="details-actions">
            <button type="button" class="btn-resolve-main" onclick="updateConversationStatus(${convo.id}, '${nextAction}')">
                ${statusBtnLabel}
            </button>
            <button type="button" class="btn-transfer-main" onclick="transferToHuman(${convo.id})">
                Transfer to Human
            </button>
        </div>

        <div class="details-notes-section">
            <div class="details-notes-title">Internal Notes</div>
            <div id="detailsNotesList" class="details-notes-list">
                <div style="font-size:12px; color:#94a3b8; text-align:center; padding:10px;">Loading notes...</div>
            </div>
        </div>
    `;

    loadInternalNotes(convo.id);
}

/* ==========================================================================
   Internal Notes Loading & Submission
   ========================================================================== */
async function loadInternalNotes(conversationId) {
    const list = document.getElementById('detailsNotesList');
    if (!list) return;

    try {
        const res = await fetch(`/api/conversations/notes/?conversation_id=${encodeURIComponent(conversationId)}`);
        const data = await res.json();

        if (res.ok && data.success && Array.isArray(data.notes)) {
            if (!data.notes.length) {
                list.innerHTML = `<div style="font-size:12px; color:#94a3b8; text-align:center; padding:8px;">No internal notes yet.</div>`;
                return;
            }

            list.innerHTML = data.notes.map(n => `
                <div class="details-note-item">
                    <div class="details-note-meta">
                        <span class="details-note-author">${escapeHtml(n.user_name || 'Team member')}</span>
                        <span>${formatClockTime(n.created_at)}</span>
                    </div>
                    <div class="details-note-text">${escapeHtml(n.content || '')}</div>
                </div>
            `).join('');
        }
    } catch (err) {
        console.error('Failed to load notes:', err);
    }
}

/* ==========================================================================
   Dual Composer: Live Human Reply & Internal Notes
   ========================================================================== */
let composerMode = 'reply';

function switchComposerMode(mode) {
    composerMode = mode;
    const tabReply = document.getElementById('tabReplyVisitor');
    const tabNote = document.getElementById('tabInternalNote');
    const input = document.getElementById('composerInput');
    const hint = document.getElementById('composerModeHint');

    if (mode === 'reply') {
        if (tabReply) {
            tabReply.style.color = '#4f46e5';
            tabReply.style.borderBottom = '2px solid #4f46e5';
        }
        if (tabNote) {
            tabNote.style.color = '#64748b';
            tabNote.style.borderBottom = 'none';
        }
        if (input) input.placeholder = 'Type a message to reply to visitor in real time...';
        if (hint) hint.textContent = 'Message sends directly to visitor widget';
    } else {
        if (tabNote) {
            tabNote.style.color = '#4f46e5';
            tabNote.style.borderBottom = '2px solid #4f46e5';
        }
        if (tabReply) {
            tabReply.style.color = '#64748b';
            tabReply.style.borderBottom = 'none';
        }
        if (input) input.placeholder = 'Add an internal note for team members...';
        if (hint) hint.textContent = 'Visible only to team members';
    }
}

async function handleComposerSubmit(event) {
    event.preventDefault();
    if (!selectedConversationId) return;

    const input = document.getElementById('composerInput');
    const sendBtn = document.getElementById('composerSendBtn');
    if (!input) return;

    const content = input.value.trim();
    if (!content) return;

    try {
        if (sendBtn) sendBtn.disabled = true;

        if (composerMode === 'reply') {
            const res = await fetch('/api/conversations/reply.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    conversation_id: selectedConversationId,
                    message: content
                })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                if (data.code === 'FEATURE_RESTRICTED') {
                    if (window.showDashboardToast) window.showDashboardToast((data.error || 'Human handover is not included in your current plan.') + ' Please upgrade your plan in Billing.', 'warning');
                    return;
                }
                throw new Error(data.error || 'Failed to send reply to visitor.');
            }

            input.value = '';
            // Refresh conversation messages and list
            await selectConversation(selectedConversationId);
            await loadConversations(true);

        } else {
            // Internal note
            const res = await fetch('/api/conversations/notes/', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    conversation_id: selectedConversationId,
                    content: content
                })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.error || 'Failed to save note.');
            }

            input.value = '';
            await loadInternalNotes(selectedConversationId);
        }
    } catch (err) {
        if (window.showDashboardToast) window.showDashboardToast(err.message || 'Error processing message', 'error');
    } finally {
        if (sendBtn) sendBtn.disabled = false;
    }
}

// Backward compatibility alias
function handleStickyNoteSubmit(event) {
    handleComposerSubmit(event);
}

/* ==========================================================================
   Conversation Status & Handover Actions
   ========================================================================== */
async function updateConversationStatus(conversationId, action) {
    const validActions = ['resolve', 'reopen', 'handover', 'transfer_to_human', 'return_to_ai'];
    if (!conversationId || !validActions.includes(action)) return;

    try {
        const res = await fetch('/api/conversations/status/', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                conversation_id: Number(conversationId),
                action: action
            })
        });

        const data = await res.json();
        if (!res.ok || !data.success) {
            if (data.code === 'FEATURE_RESTRICTED') {
                if (window.showDashboardToast) window.showDashboardToast((data.error || 'This feature is not included in your plan.') + ' Please upgrade your plan in Billing.', 'warning');
                return;
            }
            throw new Error(data.error || 'Failed to update status.');
        }

        await loadConversations(true);
        if (selectedConversationId === Number(conversationId)) {
            await selectConversation(conversationId);
        }

    } catch (err) {
        if (window.showDashboardToast) window.showDashboardToast(err.message || 'Error updating status', 'error');
    }
}

async function transferToHuman(conversationId) {
    await updateConversationStatus(conversationId, 'handover');
}

async function returnToAi(conversationId) {
    await updateConversationStatus(conversationId, 'return_to_ai');
}

async function assignConversation(conversationId, userId) {
    try {
        const res = await fetch('/api/conversations/assign/', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                conversation_id: Number(conversationId),
                user_id: userId ? Number(userId) : null
            })
        });

        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.error || 'Failed to update assignee.');
        }

        await loadConversations(true);

    } catch (err) {
        if (window.showDashboardToast) window.showDashboardToast(err.message || 'Error updating assignee', 'error');
    }
}

/* ==========================================================================
   Module D: Automatic Chat Translation Toggle
   ========================================================================== */
let translationsCache = {};

async function toggleTranslation(messageId) {
    const bubble = document.getElementById(`msgBubble_${messageId}`);
    const btn = document.getElementById(`transBtn_${messageId}`);
    if (!bubble || !btn) return;

    const originalText = bubble.getAttribute('data-original') || bubble.textContent.trim();

    if (btn.getAttribute('data-translated') === 'true') {
        bubble.textContent = originalText;
        btn.textContent = '🌐 Translate';
        btn.removeAttribute('data-translated');
        return;
    }

    if (translationsCache[messageId]) {
        bubble.textContent = translationsCache[messageId];
        btn.textContent = '↩ View Original';
        btn.setAttribute('data-translated', 'true');
        return;
    }

    try {
        btn.textContent = 'Translating...';
        btn.disabled = true;

        const res = await fetch('/api/conversations/translate.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ message_id: messageId })
        });
        const data = await res.json();

        if (!res.ok || !data.success) {
            if (data.code === 'FEATURE_RESTRICTED') {
                if (window.showDashboardToast) window.showDashboardToast((data.error || 'Chat Translation is not included in your current plan.') + ' Please upgrade to Enterprise to enable Automatic Chat Translation.', 'warning');
                btn.textContent = '🌐 Translate';
                return;
            }
            throw new Error(data.error || 'Translation failed');
        }

        const translatedText = data.translated_text || data.translation || originalText;
        translationsCache[messageId] = translatedText;
        bubble.textContent = translatedText;
        btn.textContent = `↩ Original (${data.detected_language ? data.detected_language.toUpperCase() + ' → EN' : 'Translated'})`;
        btn.setAttribute('data-translated', 'true');

    } catch (err) {
        if (window.showDashboardToast) window.showDashboardToast(err.message || 'Translation failed', 'error');
        btn.textContent = '🌐 Translate';
    } finally {
        btn.disabled = false;
    }
}

/* ==========================================================================
   Utility Functions & SVG Helpers
   ========================================================================== */
function getChannelBadgeHtml(channelName) {
    const channel = String(channelName || 'Website Chat').toLowerCase();

    if (channel.includes('whatsapp')) {
        return `
            <span class="convo-channel-badge channel-whatsapp">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.582 2.128 2.182-.573c.978.58 1.911.928 3.145.929 3.178 0 5.767-2.587 5.768-5.766.001-3.187-2.575-5.77-5.764-5.771zm3.392 8.244c-.144.405-.837.774-1.17.824-.312.045-.694.044-2.18-.553-1.898-.762-3.13-2.697-3.224-2.824-.093-.127-.775-1.033-.775-1.969 0-.936.491-1.397.666-1.587.175-.19.382-.238.51-.238.127 0 .254.002.366.007.118.005.277-.045.433.329.162.388.553 1.348.602 1.447.049.099.082.215.016.346-.066.133-.1.215-.198.33-.099.115-.208.257-.297.346-.099.098-.202.205-.087.402.115.197.512.845 1.099 1.368.756.673 1.393.882 1.59.98.197.098.312.082.427-.049.115-.131.492-.574.623-.771.131-.197.262-.164.442-.098.18.066 1.146.541 1.343.64.197.098.328.147.377.23.049.082.049.475-.095.88z"/>
                </svg>
                WhatsApp
            </span>
        `;
    }

    if (channel.includes('instagram')) {
        return `
            <span class="convo-channel-badge channel-instagram">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <rect x="2" y="2" width="20" height="20" rx="5" ry="5"></rect>
                    <path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"></path>
                    <line x1="17.5" y1="6.5" x2="17.51" y2="6.5"></line>
                </svg>
                Instagram
            </span>
        `;
    }

    if (channel.includes('facebook')) {
        return `
            <span class="convo-channel-badge channel-facebook">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"></path>
                </svg>
                Facebook
            </span>
        `;
    }

    if (channel.includes('telegram')) {
        return `
            <span class="convo-channel-badge channel-telegram">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M21.928 2.552a1.5 1.5 0 0 0-1.637-.291L2.83 9.774a1.5 1.5 0 0 0-.087 2.768l4.897 2.115 1.848 5.674a1.5 1.5 0 0 0 2.456.56l2.946-2.652 4.673 3.424a1.5 1.5 0 0 0 2.378-.868L23.957 4.14a1.5 1.5 0 0 0-.029-.588zM9.54 13.918l8.36-6.425-6.732 7.747-.323 3.018-1.305-4.34z"/>
                </svg>
                Telegram
            </span>
        `;
    }

    // Default: Website Chat
    return `
        <span class="convo-channel-badge channel-website">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"></circle>
                <line x1="2" y1="12" x2="22" y2="12"></line>
                <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path>
            </svg>
            Website Chat
        </span>
    `;
}

function getVisitorIconSvg(size = 18) {
    return `
        <svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
            <circle cx="12" cy="7" r="4"></circle>
        </svg>
    `;
}

function getInitials(name) {
    if (!name || typeof name !== 'string') return 'U';
    const parts = name.trim().split(/\s+/);
    if (parts.length >= 2) {
        return (parts[0][0] + parts[1][0]).toUpperCase();
    }
    return name.slice(0, 2).toUpperCase();
}

function getAvatarColor(name) {
    const palettes = [
        'background: #eef2ff; color: #4f46e5;',
        'background: #ecfdf5; color: #059669;',
        'background: #fffbeb; color: #d97706;',
        'background: #eff6ff; color: #2563eb;',
        'background: #fdf2f8; color: #db2777;',
        'background: #f5f3ff; color: #7c3aed;'
    ];

    let hash = 0;
    for (let i = 0; i < (name || '').length; i++) {
        hash = (hash << 5) - hash + name.charCodeAt(i);
        hash |= 0;
    }
    const idx = Math.abs(hash) % palettes.length;
    return palettes[idx];
}

function formatRelativeTime(val) {
    if (!val) return '';
    const date = new Date(String(val).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return '';

    const diffMs = Date.now() - date.getTime();
    const diffMins = Math.floor(diffMs / 60000);
    if (diffMins < 1) return 'Just now';
    if (diffMins < 60) return `${diffMins} min ago`;

    const diffHours = Math.floor(diffMins / 60);
    if (diffHours < 24) return `${diffHours} hour${diffHours > 1 ? 's' : ''} ago`;

    const diffDays = Math.floor(diffHours / 24);
    if (diffDays < 7) return `${diffDays}d ago`;

    return date.toLocaleDateString('en-IN', { month: 'short', day: 'numeric' });
}

function formatClockTime(val) {
    if (!val) return '';
    const date = new Date(String(val).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return '';
    return date.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', hour12: true });
}

function escapeHtml(val) {
    return String(val || '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
}
