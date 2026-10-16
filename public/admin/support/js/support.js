let supportAdmins = [];
let supportOrgs = [];
let activeTicketId = 0;

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('support');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Support Tickets & Escalations';

    loadTickets();

    document.getElementById('ticketSearch')?.addEventListener('input', debounce(loadTickets, 300));
    document.getElementById('ticketStatusFilter')?.addEventListener('change', loadTickets);
    document.getElementById('ticketPriorityFilter')?.addEventListener('change', loadTickets);

    document.getElementById('btnSubmitCreateTicket')?.addEventListener('click', submitCreateTicket);
    document.getElementById('detailTicketStatusSelect')?.addEventListener('change', updateTicketStatus);
    document.getElementById('detailTicketPrioritySelect')?.addEventListener('change', updateTicketPriority);
    document.getElementById('detailTicketAssigneeSelect')?.addEventListener('change', updateTicketAssignee);
    document.getElementById('btnSaveNotes')?.addEventListener('click', saveInternalNotes);
    document.getElementById('btnSendReply')?.addEventListener('click', submitReply);
});

function debounce(fn, delay) {
    let timer;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), delay);
    };
}

async function loadTickets() {
    const search = document.getElementById('ticketSearch')?.value.trim() || '';
    const status = document.getElementById('ticketStatusFilter')?.value || '';
    const priority = document.getElementById('ticketPriorityFilter')?.value || '';
    const tbody = document.getElementById('ticketsTableBody');

    try {
        const url = `/api/admin/support/index.php?search=${encodeURIComponent(search)}&status=${encodeURIComponent(status)}&priority=${encodeURIComponent(priority)}`;
        const res = await fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load tickets', 'error');
            return;
        }

        supportAdmins = data.admins || [];
        supportOrgs = data.organizations || [];

        const tickets = data.tickets || [];
        if (tickets.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; color:var(--admin-text-muted);">No support tickets found.</td></tr>';
            return;
        }

        let html = '';
        tickets.forEach(t => {
            const pClass = t.priority === 'urgent' ? 'danger' : (t.priority === 'high' ? 'warning' : 'neutral');
            const sClass = t.status === 'open' ? 'danger' : (t.status === 'in_progress' ? 'warning' : 'success');

            html += `
                <tr>
                    <td><strong style="font-family:monospace;">${t.ticket_number}</strong></td>
                    <td>
                        <div style="font-weight:700;">${escapeHtml(t.subject)}</div>
                        <div style="font-size:0.75rem; color:var(--admin-text-muted);">${t.category}</div>
                    </td>
                    <td>
                        <div><strong>${t.organization_name}</strong></div>
                        <div style="font-size:0.75rem; color:var(--admin-text-muted);">${t.user_name || t.user_email}</div>
                    </td>
                    <td><span class="badge badge-${pClass}">${t.priority}</span></td>
                    <td><span class="badge badge-${sClass}">${t.status}</span></td>
                    <td>${t.assigned_admin_name ? `<span class="badge badge-info">${t.assigned_admin_name}</span>` : '<span style="color:var(--admin-text-muted); font-size:0.8rem;">Unassigned</span>'}</td>
                    <td><span class="badge badge-neutral">${t.reply_count}</span></td>
                    <td style="font-size:0.8rem; color:var(--admin-text-muted);">${t.updated_at ? t.updated_at.substring(0, 16) : '-'}</td>
                    <td style="text-align:right;">
                        <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="openTicketDetail(${t.id})">Open & Reply</button>
                    </td>
                </tr>
            `;
        });
        tbody.innerHTML = html;

    } catch (err) {
        AdminShell.showToast('Network error loading tickets', 'error');
    }
}

function openCreateTicketModal() {
    const orgSelect = document.getElementById('newTicketOrg');
    orgSelect.innerHTML = '';
    supportOrgs.forEach(o => {
        const opt = document.createElement('option');
        opt.value = o.id;
        opt.textContent = o.name;
        orgSelect.appendChild(opt);
    });

    document.getElementById('createTicketModal').style.display = 'flex';
}

function closeCreateTicketModal() {
    document.getElementById('createTicketModal').style.display = 'none';
}

async function submitCreateTicket() {
    const orgId = parseInt(document.getElementById('newTicketOrg').value, 10);
    const subject = document.getElementById('newTicketSubject').value.trim();
    const priority = document.getElementById('newTicketPriority').value;
    const category = document.getElementById('newTicketCategory').value;
    const message = document.getElementById('newTicketMessage').value.trim();

    if (!orgId || !subject || !message) {
        AdminShell.showToast('Please fill all required fields', 'error');
        return;
    }

    try {
        const res = await fetch('/api/admin/support/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                action: 'create_ticket',
                organization_id: orgId,
                subject,
                priority,
                category,
                message
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Ticket created');
            closeCreateTicketModal();
            loadTickets();
        } else {
            AdminShell.showToast(data.error || 'Failed to create ticket', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error creating ticket', 'error');
    }
}

async function openTicketDetail(ticketId) {
    activeTicketId = ticketId;
    try {
        const res = await fetch(`/api/admin/support/index.php?ticket_id=${ticketId}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to open ticket', 'error');
            return;
        }

        const t = data.ticket;
        document.getElementById('detailTicketNumber').textContent = `${t.ticket_number} — ${t.organization_name}`;
        document.getElementById('detailTicketSubject').textContent = `Subject: ${t.subject} | Requester: ${t.user_name} (${t.user_email})`;

        document.getElementById('detailTicketStatusSelect').value = t.status;
        document.getElementById('detailTicketPrioritySelect').value = t.priority;
        document.getElementById('detailTicketNotes').value = t.internal_notes || '';

        // Assignees dropdown
        const assignSelect = document.getElementById('detailTicketAssigneeSelect');
        assignSelect.innerHTML = '<option value="0">Unassigned</option>';
        if (data.admins) {
            data.admins.forEach(a => {
                const opt = document.createElement('option');
                opt.value = a.id;
                opt.textContent = a.name;
                if (a.id == t.assigned_admin_id) opt.selected = true;
                assignSelect.appendChild(opt);
            });
        }

        // Replies history
        const repliesBox = document.getElementById('ticketRepliesContainer');
        if (!data.replies || data.replies.length === 0) {
            repliesBox.innerHTML = '<div style="color:var(--admin-text-muted); font-size:0.85rem;">No replies yet.</div>';
        } else {
            let html = '';
            data.replies.forEach(r => {
                const isAdmin = r.author_type === 'admin';
                const isInternal = r.is_internal == 1;
                const bg = isInternal ? '#fffbeb' : (isAdmin ? '#eff6ff' : '#f8fafc');
                const border = isInternal ? '#fde68a' : (isAdmin ? '#bfdbfe' : '#e2e8f0');

                html += `
                    <div style="background:${bg}; border:1px solid ${border}; border-radius:8px; padding:12px;">
                        <div style="display:flex; justify-content:space-between; margin-bottom:4px; font-size:0.75rem; font-weight:600;">
                            <span>${r.author_name || (isAdmin ? 'Admin' : 'Customer')} ${isInternal ? '<span class="badge badge-warning">INTERNAL NOTE</span>' : ''}</span>
                            <span style="color:var(--admin-text-muted);">${r.created_at}</span>
                        </div>
                        <div style="font-size:0.875rem; line-height:1.5; white-space:pre-wrap;">${escapeHtml(r.message)}</div>
                    </div>
                `;
            });
            repliesBox.innerHTML = html;
        }

        document.getElementById('ticketDetailModal').style.display = 'flex';

    } catch (_) {
        AdminShell.showToast('Network error loading ticket', 'error');
    }
}

function closeTicketDetailModal() {
    document.getElementById('ticketDetailModal').style.display = 'none';
    loadTickets();
}

async function updateTicketStatus() {
    const status = document.getElementById('detailTicketStatusSelect').value;
    try {
        await fetch('/api/admin/support/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'update_status', ticket_id: activeTicketId, status })
        });
        AdminShell.showToast('Status updated');
    } catch (_) {}
}

async function updateTicketPriority() {
    const priority = document.getElementById('detailTicketPrioritySelect').value;
    try {
        await fetch('/api/admin/support/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'update_priority', ticket_id: activeTicketId, priority })
        });
        AdminShell.showToast('Priority updated');
    } catch (_) {}
}

async function updateTicketAssignee() {
    const adminId = parseInt(document.getElementById('detailTicketAssigneeSelect').value, 10);
    try {
        await fetch('/api/admin/support/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'assign', ticket_id: activeTicketId, admin_id: adminId })
        });
        AdminShell.showToast('Assignee updated');
    } catch (_) {}
}

async function saveInternalNotes() {
    const notes = document.getElementById('detailTicketNotes').value.trim();
    try {
        await fetch('/api/admin/support/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'update_internal_notes', ticket_id: activeTicketId, internal_notes: notes })
        });
        AdminShell.showToast('Internal note saved');
    } catch (_) {}
}

async function submitReply() {
    const message = document.getElementById('replyMessageText').value.trim();
    const isInternal = document.getElementById('replyIsInternal').checked;
    if (!message) {
        AdminShell.showToast('Please type a reply message', 'error');
        return;
    }

    try {
        const res = await fetch('/api/admin/support/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'reply',
                ticket_id: activeTicketId,
                message,
                is_internal: isInternal ? 1 : 0
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('Reply dispatched');
            document.getElementById('replyMessageText').value = '';
            openTicketDetail(activeTicketId);
        } else {
            AdminShell.showToast(data.error || 'Failed to post reply', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error sending reply', 'error');
    }
}

function escapeHtml(str) {
    if (!str) return '';
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

