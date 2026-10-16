let availableRoles = [];
let availableOrgs = [];

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('users');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Platform User Management';

    loadUsers();

    document.getElementById('userSearch')?.addEventListener('input', debounce(loadUsers, 300));
    document.getElementById('userTenantFilter')?.addEventListener('change', loadUsers);
    document.getElementById('userRoleFilter')?.addEventListener('change', loadUsers);
    document.getElementById('userStatusFilter')?.addEventListener('change', loadUsers);

    document.getElementById('btnSubmitCreateUser')?.addEventListener('click', submitCreateUser);
    document.getElementById('btnSubmitChangeRole')?.addEventListener('click', submitChangeRole);
});

function debounce(fn, delay) {
    let timer;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), delay);
    };
}

async function loadUsers() {
    const search = document.getElementById('userSearch')?.value.trim() || '';
    const orgId = document.getElementById('userTenantFilter')?.value || '';
    const roleId = document.getElementById('userRoleFilter')?.value || '';
    const status = document.getElementById('userStatusFilter')?.value || '';
    const tbody = document.getElementById('usersTableBody');

    try {
        const url = `/api/admin/users/index.php?search=${encodeURIComponent(search)}&organization_id=${encodeURIComponent(orgId)}&role_id=${encodeURIComponent(roleId)}&status=${encodeURIComponent(status)}`;
        const res = await fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            AdminShell.showToast(data.error || 'Failed to load users', 'error');
            return;
        }

        availableRoles = data.roles || [];
        availableOrgs = data.organizations || [];
        populateFilterDropdowns();

        const users = data.users || [];
        if (users.length === 0) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center; color:var(--admin-text-muted);">No users matching filters.</td></tr>';
            return;
        }

        let html = '';
        users.forEach(u => {
            const isActive = u.status === 'active';
            const statusBadge = isActive 
                ? '<span class="badge badge-success">Active</span>' 
                : '<span class="badge badge-neutral">Inactive</span>';

            const toggleStatusAction = isActive ? 'Disable' : 'Activate';
            const newStatus = isActive ? 'inactive' : 'active';

            html += `
                <tr>
                    <td>
                        <div style="font-weight:700;">${u.name}</div>
                        <div style="font-size:0.8rem; color:var(--admin-text-muted);">${u.email}</div>
                    </td>
                    <td>
                        <strong>${u.organization_name || 'Unassigned'}</strong>
                        ${u.organization_slug ? `<div style="font-size:0.75rem; color:var(--admin-text-muted); font-family:monospace;">${u.organization_slug}</div>` : ''}
                    </td>
                    <td><span class="badge badge-info">${u.role_name || 'Member'}</span></td>
                    <td>${statusBadge}</td>
                    <td style="font-size:0.8rem; color:var(--admin-text-muted);">${u.last_login_at || 'Never'}</td>
                    <td style="font-size:0.8rem; color:var(--admin-text-muted);">${u.created_at ? u.created_at.substring(0, 10) : '-'}</td>
                    <td style="text-align:right;">
                        <div style="display:inline-flex; gap:6px;">
                            <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="openChangeRoleModal(${u.id}, ${u.organization_id}, '${escapeHtml(u.name)}', ${u.role_id})">Role</button>
                            <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="toggleUserStatus(${u.id}, '${newStatus}')">${toggleStatusAction}</button>
                            <button type="button" class="btn-admin btn-admin-secondary btn-admin-sm" onclick="forceLogout(${u.id})">Logout</button>
                        </div>
                    </td>
                </tr>
            `;
        });
        tbody.innerHTML = html;

    } catch (err) {
        AdminShell.showToast('Network error loading users', 'error');
    }
}

function populateFilterDropdowns() {
    const orgSelect = document.getElementById('userTenantFilter');
    if (orgSelect && orgSelect.children.length <= 1) {
        availableOrgs.forEach(o => {
            const opt = document.createElement('option');
            opt.value = o.id;
            opt.textContent = o.name;
            orgSelect.appendChild(opt);
        });
    }

    const roleSelect = document.getElementById('userRoleFilter');
    if (roleSelect && roleSelect.children.length <= 1) {
        availableRoles.forEach(r => {
            const opt = document.createElement('option');
            opt.value = r.id;
            opt.textContent = r.name;
            roleSelect.appendChild(opt);
        });
    }
}

function openCreateUserModal() {
    const orgSelect = document.getElementById('newUserOrg');
    orgSelect.innerHTML = '';
    availableOrgs.forEach(o => {
        const opt = document.createElement('option');
        opt.value = o.id;
        opt.textContent = o.name;
        orgSelect.appendChild(opt);
    });

    const roleSelect = document.getElementById('newUserRole');
    roleSelect.innerHTML = '';
    availableRoles.forEach(r => {
        const opt = document.createElement('option');
        opt.value = r.id;
        opt.textContent = r.name;
        if (r.name === 'Agent') opt.selected = true;
        roleSelect.appendChild(opt);
    });

    document.getElementById('createUserModal').style.display = 'flex';
}

function closeCreateUserModal() {
    document.getElementById('createUserModal').style.display = 'none';
}

async function submitCreateUser() {
    const name = document.getElementById('newUserName').value.trim();
    const email = document.getElementById('newUserEmail').value.trim();
    const orgId = parseInt(document.getElementById('newUserOrg').value, 10);
    const roleId = parseInt(document.getElementById('newUserRole').value, 10);
    const password = document.getElementById('newUserPassword').value;

    if (!name || !email || !password || password.length < 6) {
        AdminShell.showToast('Please fill all required fields (password min 6 chars)', 'error');
        return;
    }

    const btn = document.getElementById('btnSubmitCreateUser');
    btn.disabled = true;

    try {
        const res = await fetch('/api/admin/users/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                action: 'create',
                name,
                email,
                organization_id: orgId,
                role_id: roleId,
                password
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('User created successfully');
            closeCreateUserModal();
            loadUsers();
        } else {
            AdminShell.showToast(data.error || 'Failed to create user', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error creating user', 'error');
    } finally {
        btn.disabled = false;
    }
}

function openChangeRoleModal(userId, orgId, userName, currentRoleId) {
    document.getElementById('roleModalUserId').value = userId;
    document.getElementById('roleModalOrgId').value = orgId;
    document.getElementById('roleModalUserName').value = userName;

    const select = document.getElementById('roleModalSelect');
    select.innerHTML = '';
    availableRoles.forEach(r => {
        const opt = document.createElement('option');
        opt.value = r.id;
        opt.textContent = r.name;
        if (r.id === currentRoleId) opt.selected = true;
        select.appendChild(opt);
    });

    document.getElementById('changeRoleModal').style.display = 'flex';
}

function closeChangeRoleModal() {
    document.getElementById('changeRoleModal').style.display = 'none';
}

async function submitChangeRole() {
    const userId = parseInt(document.getElementById('roleModalUserId').value, 10);
    const orgId = parseInt(document.getElementById('roleModalOrgId').value, 10);
    const roleId = parseInt(document.getElementById('roleModalSelect').value, 10);

    try {
        const res = await fetch('/api/admin/users/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                action: 'change_role',
                user_id: userId,
                organization_id: orgId,
                role_id: roleId
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('User role updated');
            closeChangeRoleModal();
            loadUsers();
        } else {
            AdminShell.showToast(data.error || 'Failed to update role', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error updating role', 'error');
    }
}

async function toggleUserStatus(userId, newStatus) {
    if (!confirm(`Set user account to ${newStatus}?`)) return;

    try {
        const res = await fetch('/api/admin/users/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                action: 'update_status',
                user_id: userId,
                status: newStatus
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'Status updated');
            loadUsers();
        } else {
            AdminShell.showToast(data.error || 'Failed to update status', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error updating status', 'error');
    }
}

async function forceLogout(userId) {
    if (!confirm('Force logout this user from active sessions?')) return;

    try {
        const res = await fetch('/api/admin/users/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                action: 'force_logout',
                user_id: userId
            })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('User session terminated');
        } else {
            AdminShell.showToast(data.error || 'Failed to logout user', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error terminating session', 'error');
    }
}

function escapeHtml(str) {
    if (!str) return '';
    return str.replace(/'/g, "\\'").replace(/"/g, '&quot;');
}

