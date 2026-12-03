let isSuperAdminUser = false;
let currentAdminId = 0;

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('team');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Admin Team & Staff Roles';

    loadAdminTeam();

    document.getElementById('btnSubmitInvite')?.addEventListener('click', submitInvite);
});

async function loadAdminTeam() {
    const tbody = document.getElementById('adminTeamTableBody');
    try {
        const res = await fetch('/api/admin/team/index.php', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load administrators', 'error');
            return;
        }

        const curr = data.current_admin || {};
        isSuperAdminUser = curr.is_super_admin === true || curr.role === 'super_admin';
        currentAdminId = curr.id;

        // Permission UI toggles
        const inviteBtn = document.getElementById('btnOpenInviteModal');
        const noticeEl = document.getElementById('subAdminNotice');
        if (isSuperAdminUser) {
            if (inviteBtn) inviteBtn.style.display = 'inline-flex';
            if (noticeEl) noticeEl.style.display = 'none';
        } else {
            if (inviteBtn) inviteBtn.style.display = 'none';
            if (noticeEl) noticeEl.style.display = 'block';
        }

        const admins = data.admins || [];
        if (admins.length === 0) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:var(--admin-text-muted);">No staff registered.</td></tr>';
            return;
        }

        let html = '';
        admins.forEach(a => {
            const isTargetSuper = a.role === 'super_admin';
            const roleBadge = isTargetSuper 
                ? '<span class="badge badge-info">Super Admin</span>' 
                : '<span class="badge badge-neutral">Sub-Admin (Staff)</span>';

            const isActive = a.status === 'active';
            const statusBadge = isActive 
                ? '<span class="badge badge-success">Active</span>' 
                : '<span class="badge badge-danger">Inactive</span>';

            const isSelf = a.id === currentAdminId;

            let actionHtml = '';
            if (!isSuperAdminUser) {
                actionHtml = '<span class="badge badge-neutral" style="font-size:0.75rem;">Super Admin Only</span>';
            } else if (isSelf) {
                actionHtml = '<span class="badge badge-info" style="font-size:0.75rem;">Your Account</span>';
            } else {
                const toggleAction = isActive ? 'Deactivate' : 'Activate';
                const nextStatus = isActive ? 'inactive' : 'active';
                actionHtml = `
                    <div style="display:inline-flex; gap:6px;">
                        <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="toggleStatus(${a.id}, '${nextStatus}')">
                            ${toggleAction}
                        </button>
                        <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" style="color:var(--admin-danger);" onclick="removeAdmin(${a.id}, '${escapeHtml(a.name)}')">
                            Remove
                        </button>
                    </div>
                `;
            }

            html += `
                <tr>
                    <td>
                        <div style="font-weight:700;">${a.name}</div>
                        <div style="font-size:0.75rem; color:var(--admin-text-muted);">Admin ID: #${a.id}</div>
                    </td>
                    <td>${a.email}</td>
                    <td>${roleBadge}</td>
                    <td>${statusBadge}</td>
                    <td style="font-size:0.8rem; color:var(--admin-text-muted);">${a.created_at ? a.created_at.substring(0, 10) : '-'}</td>
                    <td style="text-align:right;">${actionHtml}</td>
                </tr>
            `;
        });
        tbody.innerHTML = html;

    } catch (err) {
        AdminShell.showToast('Network error loading admin staff', 'error');
    }
}

function openInviteModal() {
    if (!isSuperAdminUser) {
        AdminShell.showToast('Only Super Admin can invite administrators', 'error');
        return;
    }
    document.getElementById('inviteAdminForm')?.reset();
    document.getElementById('inviteAdminModal').style.display = 'flex';
}

function closeInviteModal() {
    document.getElementById('inviteAdminModal').style.display = 'none';
}

async function submitInvite() {
    const name = document.getElementById('inviteAdminName').value.trim();
    const email = document.getElementById('inviteAdminEmail').value.trim();
    const role = document.getElementById('inviteAdminRole').value;
    const password = document.getElementById('inviteAdminPassword').value;

    if (!name || !email || !password || password.length < 6) {
        AdminShell.showToast('Please fill all fields (password min 6 characters)', 'error');
        return;
    }

    const btn = document.getElementById('btnSubmitInvite');
    btn.disabled = true;
    btn.textContent = 'Inviting...';

    try {
        const res = await fetch('/api/admin/team/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                action: 'invite_sub_admin',
                name,
                email,
                role,
                password
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Sub-admin invited successfully');
            closeInviteModal();
            loadAdminTeam();
        } else {
            AdminShell.showToast(data.error || 'Failed to invite administrator', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error during invitation', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Send Invitation';
    }
}

async function toggleStatus(adminId, newStatus) {
    const ok = await AdminShell.confirmAction({
        title: 'Change Administrator Status',
        message: `Change administrator status to ${newStatus}?`,
        confirmText: 'Update Status',
        danger: newStatus !== 'active',
    });
    if (!ok) return;

    try {
        const res = await fetch('/api/admin/team/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'toggle_status',
                admin_id: adminId,
                status: newStatus
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Status updated');
            loadAdminTeam();
        } else {
            AdminShell.showToast(data.error || 'Failed to update status', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error updating status', 'error');
    }
}

async function removeAdmin(adminId, adminName) {
    const ok = await AdminShell.confirmAction({
        title: 'Remove Administrator',
        message: `Are you sure you want to completely remove ${adminName} from administrators?`,
        confirmText: 'Remove Administrator',
        danger: true,
    });
    if (!ok) return;

    try {
        const res = await fetch('/api/admin/team/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'remove_admin',
                admin_id: adminId
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Administrator removed');
            loadAdminTeam();
        } else {
            AdminShell.showToast(data.error || 'Failed to remove administrator', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error removing administrator', 'error');
    }
}

function escapeHtml(str) {
    if (!str) return '';
    return str.replace(/'/g, "\\'").replace(/"/g, '&quot;');
}

