/**
 * Customer Support Tickets Dashboard Script
 */

let tickets = [];
let selectedTicketId = null;
let currentTicket = null;

document.addEventListener('DOMContentLoaded', async () => {
    initFilters();
    await loadTickets();
});

function initFilters() {
    const searchInput = document.getElementById('ticketSearch');
    if (searchInput) {
        searchInput.addEventListener('input', () => {
            loadTickets();
        });
    }

    const statusFilter = document.getElementById('ticketStatusFilter');
    if (statusFilter) {
        statusFilter.addEventListener('change', () => {
            loadTickets();
        });
    }
}

async function loadTickets() {
    const container = document.getElementById('ticketsListContainer');
    const search = document.getElementById('ticketSearch')?.value.trim() || '';
    const status = document.getElementById('ticketStatusFilter')?.value || '';

    try {
        let url = '/api/support/index.php?';
        const params = new URLSearchParams();
        if (search) params.append('search', search);
        if (status) params.append('status', status);
        url += params.toString();

        const res = await fetch(url);
        const data = await res.json();

        if (!res.ok) {
            if (data.code === 'FEATURE_RESTRICTED') {
                const banner = document.getElementById('supportEntitlementAlert');
                if (banner) banner.style.display = 'flex';
                if (container) container.innerHTML = `<div style="padding:24px; text-align:center; color:#94a3b8;">Support tickets are not enabled on your plan.</div>`;
                return;
            }
            throw new Error(data.error || 'Failed to load tickets');
        }

        tickets = Array.isArray(data.tickets) ? data.tickets : [];
        renderTicketsList();

        if (tickets.length > 0 && !selectedTicketId) {
            selectTicket(tickets[0].id);
        } else if (selectedTicketId) {
            const exists = tickets.find(t => Number(t.id) === Number(selectedTicketId));
            if (exists) {
                selectTicket(selectedTicketId);
            }
        }

    } catch (err) {
        console.error('Error loading support tickets:', err);
        if (container) {
            container.innerHTML = `<div style="padding:24px; text-align:center; color:#ef4444;">${escapeHtml(err.message)}</div>`;
        }
    }
}

function renderTicketsList() {
    const container = document.getElementById('ticketsListContainer');
    if (!container) return;

    if (!tickets.length) {
        container.innerHTML = `
            <div style="padding:32px 16px; text-align:center; color:#94a3b8; font-size:13px;">
                No support tickets found.
            </div>
        `;
        return;
    }

    container.innerHTML = tickets.map(t => {
        const id = Number(t.id);
        const isActive = selectedTicketId === id;
        const statusClass = (t.status || 'open').toLowerCase();
        const dateStr = formatRelativeTime(t.created_at);

        return `
            <button type="button" class="support-ticket-item ${isActive ? 'active' : ''}" onclick="selectTicket(${id})">
                <div class="ticket-item-top">
                    <span class="ticket-number">${escapeHtml(t.ticket_number)}</span>
                    <span class="ticket-date">${dateStr}</span>
                </div>
                <div class="ticket-subject">${escapeHtml(t.subject)}</div>
                <div class="ticket-item-badges">
                    <span class="badge-status ${statusClass}">${escapeHtml(t.status.replace('_', ' '))}</span>
                    <span class="badge-priority">${escapeHtml(t.priority || 'medium')}</span>
                    ${t.reply_count > 1 ? `<span style="font-size:11px; color:#64748b;">💬 ${t.reply_count}</span>` : ''}
                </div>
            </button>
        `;
    }).join('');
}

async function selectTicket(id) {
    selectedTicketId = Number(id);

    // Update list selection highlight
    document.querySelectorAll('.support-ticket-item').forEach(el => {
        el.classList.toggle('active', el.textContent.includes(String(id)));
    });

    const emptyState = document.getElementById('supportEmptyState');
    const threadActive = document.getElementById('supportThreadActive');
    if (emptyState) emptyState.style.display = 'none';
    if (threadActive) threadActive.style.display = 'flex';

    try {
        const res = await fetch(`/api/support/index.php?ticket_id=${id}`);
        const data = await res.json();

        if (!res.ok || !data.success) {
            throw new Error(data.error || 'Failed to load ticket details');
        }

        currentTicket = data.ticket;
        const replies = Array.isArray(data.replies) ? data.replies : [];

        renderTicketHeader(currentTicket);
        renderTicketMessages(replies);

    } catch (err) {
        console.error('Error fetching ticket details:', err);
    }
}

function renderTicketHeader(ticket) {
    const header = document.getElementById('ticketHeader');
    if (!header) return;

    const statusClass = (ticket.status || 'open').toLowerCase();

    header.innerHTML = `
        <div>
            <div style="font-size:12px; font-weight:700; color:#6366f1; margin-bottom:2px;">
                ${escapeHtml(ticket.ticket_number)} · <span style="text-transform:capitalize;">${escapeHtml(ticket.category)}</span>
            </div>
            <h3 style="margin:0; font-size:16px; font-weight:700; color:#0f172a;">
                ${escapeHtml(ticket.subject)}
            </h3>
        </div>
        <div style="display:flex; align-items:center; gap:8px;">
            <span class="badge-status ${statusClass}">${escapeHtml(ticket.status.replace('_', ' '))}</span>
            <span class="badge-priority">${escapeHtml(ticket.priority)}</span>
        </div>
    `;
}

function renderTicketMessages(replies) {
    const container = document.getElementById('ticketMessages');
    if (!container) return;

    if (!replies.length) {
        container.innerHTML = `<div style="text-align:center; color:#94a3b8; padding:20px;">No messages yet.</div>`;
        return;
    }

    container.innerHTML = replies.map(r => {
        const isAdmin = r.author_type === 'admin';
        const authorName = isAdmin ? (r.author_name ? `${r.author_name} (Support Staff)` : 'Support Staff') : (r.author_name || 'You');
        const timeStr = formatRelativeTime(r.created_at);

        return `
            <div class="support-msg-card ${isAdmin ? 'admin' : 'user'}">
                <div class="support-msg-meta">
                    <span class="support-msg-author">${escapeHtml(authorName)}</span>
                    <span class="support-msg-time">${timeStr}</span>
                </div>
                <div class="support-msg-body">${escapeHtml(r.message)}</div>
            </div>
        `;
    }).join('');

    container.scrollTop = container.scrollHeight;
}

async function handleTicketReply(event) {
    event.preventDefault();
    if (!selectedTicketId) return;

    const input = document.getElementById('replyMessageInput');
    const btn = document.getElementById('btnSendReply');
    const message = input.value.trim();
    if (!message) return;

    try {
        if (btn) btn.disabled = true;

        const res = await fetch('/api/support/index.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'reply',
                ticket_id: selectedTicketId,
                message: message
            })
        });

        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.error || 'Failed to post reply');
        }

        input.value = '';
        await selectTicket(selectedTicketId);
        await loadTickets();

    } catch (err) {
        if (window.showDashboardToast) window.showDashboardToast(err.message || 'Error posting reply', 'error');
    } finally {
        if (btn) btn.disabled = false;
    }
}

function openNewTicketModal() {
    const modal = document.getElementById('newTicketModal');
    if (modal) modal.style.display = 'flex';
}

function closeNewTicketModal() {
    const modal = document.getElementById('newTicketModal');
    if (modal) modal.style.display = 'none';
}

async function handleCreateTicket(event) {
    event.preventDefault();
    const subject = document.getElementById('ticketSubject')?.value.trim();
    const category = document.getElementById('ticketCategory')?.value;
    const priority = document.getElementById('ticketPriority')?.value;
    const description = document.getElementById('ticketDescription')?.value.trim();
    const btn = document.getElementById('btnSubmitTicket');

    if (!subject || !description) {
        if (window.showDashboardToast) window.showDashboardToast('Please fill in both subject and description.', 'warning');
        return;
    }

    try {
        if (btn) btn.disabled = true;

        const res = await fetch('/api/support/index.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'create_ticket',
                subject: subject,
                category: category,
                priority: priority,
                description: description
            })
        });

        const data = await res.json();
        if (!res.ok || !data.success) {
            if (data.code === 'FEATURE_RESTRICTED') {
                if (window.showDashboardToast) window.showDashboardToast((data.error || 'Support tickets feature is not enabled on your plan.') + ' Please upgrade in Billing.', 'warning');
                return;
            }
            throw new Error(data.error || 'Failed to create support ticket');
        }

        closeNewTicketModal();
        document.getElementById('newTicketForm')?.reset();
        if (window.showDashboardToast) window.showDashboardToast('Support ticket submitted successfully.', 'success');
        await loadTickets();

        if (data.ticket_id) {
            selectTicket(data.ticket_id);
        }

    } catch (err) {
        if (window.showDashboardToast) window.showDashboardToast(err.message || 'Error submitting ticket', 'error');
    } finally {
        if (btn) btn.disabled = false;
    }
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
    if (diffHours < 24) return `${diffHours}h ago`;

    const diffDays = Math.floor(diffHours / 24);
    if (diffDays < 7) return `${diffDays}d ago`;

    return date.toLocaleDateString('en-IN', { month: 'short', day: 'numeric' });
}

function escapeHtml(val) {
    return String(val || '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
}

