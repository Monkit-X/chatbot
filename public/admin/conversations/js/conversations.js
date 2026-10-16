document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('conversations');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Conversations Inspector';

    loadConversations();

    document.getElementById('convTenantFilter')?.addEventListener('change', loadConversations);
    document.getElementById('convStatusFilter')?.addEventListener('change', loadConversations);
});

async function loadConversations() {
    const orgId = document.getElementById('convTenantFilter')?.value || '';
    const status = document.getElementById('convStatusFilter')?.value || '';
    const tbody = document.getElementById('conversationsTableBody');

    try {
        const url = `/api/admin/conversations/index.php?organization_id=${encodeURIComponent(orgId)}&status=${encodeURIComponent(status)}`;
        const res = await fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load conversations', 'error');
            return;
        }

        // Populate tenant dropdown once
        const orgSelect = document.getElementById('convTenantFilter');
        if (orgSelect && orgSelect.children.length <= 1 && data.organizations) {
            data.organizations.forEach(o => {
                const opt = document.createElement('option');
                opt.value = o.id;
                opt.textContent = o.name;
                orgSelect.appendChild(opt);
            });
        }

        const convs = data.conversations || [];
        if (convs.length === 0) {
            tbody.innerHTML = '<tr><td colspan="8" style="text-align:center; color:var(--admin-text-muted);">No conversations recorded.</td></tr>';
            return;
        }

        let html = '';
        convs.forEach(c => {
            const preview = c.last_message 
                ? (c.last_message.length > 50 ? c.last_message.substring(0, 50) + '...' : c.last_message) 
                : '<span style="color:var(--admin-text-muted); font-style:italic;">No messages</span>';

            html += `
                <tr>
                    <td><strong style="font-family:monospace;">#${c.id}</strong></td>
                    <td><strong>${c.organization_name}</strong></td>
                    <td>${c.bot_name}</td>
                    <td><span class="badge badge-neutral">${c.message_count} msgs</span></td>
                    <td style="color:#475569; font-size:0.85rem;">${escapeHtml(preview)}</td>
                    <td><span class="badge badge-${c.status === 'open' ? 'success' : 'neutral'}">${c.status}</span></td>
                    <td style="font-size:0.8rem; color:var(--admin-text-muted);">${c.created_at ? c.created_at.substring(0, 16) : '-'}</td>
                    <td style="text-align:right;">
                        <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="inspectTranscript(${c.id})">Inspect Transcript</button>
                    </td>
                </tr>
            `;
        });
        tbody.innerHTML = html;

    } catch (err) {
        AdminShell.showToast('Network error loading conversations', 'error');
    }
}

async function inspectTranscript(convId) {
    try {
        const res = await fetch(`/api/admin/conversations/index.php?conversation_id=${convId}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to inspect conversation', 'error');
            return;
        }

        const c = data.conversation;
        document.getElementById('transcriptTitle').textContent = `Session #${c.id} — ${c.organization_name}`;
        document.getElementById('transcriptSubtitle').textContent = `Agent: ${c.bot_name} | Status: ${c.status} | Started: ${c.created_at}`;

        const msgList = document.getElementById('transcriptMessagesList');
        if (!data.messages || data.messages.length === 0) {
            msgList.innerHTML = '<div style="text-align:center; color:var(--admin-text-muted); padding:20px;">No messages in this conversation.</div>';
        } else {
            let html = '';
            data.messages.forEach(m => {
                const isUser = m.sender_type === 'user';
                const alignStyle = isUser ? 'align-self:flex-end; background:#2563eb; color:#ffffff;' : 'align-self:flex-start; background:#ffffff; color:#0f172a; border:1px solid #e2e8f0;';
                const senderLabel = isUser ? 'Visitor' : 'AI Assistant';

                html += `
                    <div style="max-width:85%; border-radius:10px; padding:12px 16px; ${alignStyle}">
                        <div style="font-size:0.7rem; opacity:0.8; margin-bottom:4px; font-weight:600;">${senderLabel} • ${m.created_at ? m.created_at.substring(11, 19) : ''}</div>
                        <div style="font-size:0.9rem; line-height:1.5; white-space:pre-wrap;">${escapeHtml(m.message_text)}</div>
                    </div>
                `;
            });
            msgList.innerHTML = html;
        }

        document.getElementById('transcriptModal').style.display = 'flex';

    } catch (_) {
        AdminShell.showToast('Network error loading transcript', 'error');
    }
}

function closeTranscriptModal() {
    document.getElementById('transcriptModal').style.display = 'none';
}

function escapeHtml(str) {
    if (!str) return '';
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

