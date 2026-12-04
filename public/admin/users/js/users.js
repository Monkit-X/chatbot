let availableRoles = [];
let availableOrgs = [];
let loadedUsers = [];
let activeUser = null;
let currentPage = 1;
let perPage = 10;
let totalRecords = 0;
let totalPages = 1;

document.addEventListener('DOMContentLoaded', async () => {
    'use strict';

    await AdminShell.init('users');
    const titleEl = document.getElementById('adminPageTitle');
    if (titleEl) titleEl.textContent = 'Users';

    // Check URL parameters (e.g. ?organization_id=2 or ?role_id=1)
    const urlParams = new URLSearchParams(window.location.search);
    const initialOrg = urlParams.get('organization_id');
    const initialStatus = urlParams.get('status');

    loadUsers(1, initialOrg, initialStatus);

    // Filters
    document.getElementById('userSearch')?.addEventListener('input', debounce(() => loadUsers(1), 250));
    document.getElementById('userTenantFilter')?.addEventListener('change', () => loadUsers(1));
    document.getElementById('userRoleFilter')?.addEventListener('change', () => loadUsers(1));
    document.getElementById('userStatusFilter')?.addEventListener('change', () => loadUsers(1));
    document.getElementById('usersPerPageSelect')?.addEventListener('change', (e) => {
        perPage = parseInt(e.target.value, 10) || 10;
        loadUsers(1);
    });

    // Export CSV
    document.getElementById('btnExportUsers')?.addEventListener('click', exportUsersCSV);

    // Modal submit listeners
    document.getElementById('btnSubmitCreateUser')?.addEventListener('click', submitCreateUser);
    document.getElementById('btnSubmitEditUser')?.addEventListener('click', submitEditUser);
    document.getElementById('btnSubmitChangeRole')?.addEventListener('click', submitChangeRole);
    document.getElementById('btnSubmitResetPass')?.addEventListener('click', submitResetPassword);
    document.getElementById('btnSubmitChangeTenant')?.addEventListener('click', submitChangeTenant);

    // Action Dropdown
    setupUserActionDropdown();

    document.addEventListener('click', (e) => {
        if (!e.target.closest('#userActionDropdown') && !e.target.closest('.btn-dots-action')) {
            closeUserActionDropdown();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeUserActionDropdown();
    });

    window.addEventListener('resize', closeUserActionDropdown);
    window.addEventListener('scroll', closeUserActionDropdown, true);
});

function debounce(fn, delay) {
    let timer;
    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), delay);
    };
}

async function loadUsers(page = 1, forceOrg = null, forceStatus = null) {
    currentPage = page;
    const search = document.getElementById('userSearch')?.value.trim() || '';
    const orgId = forceOrg !== null ? forceOrg : (document.getElementById('userTenantFilter')?.value || '');
    const roleId = document.getElementById('userRoleFilter')?.value || '';
    const status = forceStatus !== null ? forceStatus : (document.getElementById('userStatusFilter')?.value || '');
    const tbody = document.getElementById('usersTableBody');

    try {
        const query = new URLSearchParams({
            search,
            organization_id: orgId,
            role_id: roleId,
            status,
            page: currentPage.toString(),
            per_page: perPage.toString()
        });

        const res = await fetch(`/api/admin/users/index.php?${query.toString()}`, {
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
        populateFilterDropdowns(orgId, status);

        loadedUsers = data.users || [];
        const pagination = data.pagination || { total: loadedUsers.length, page: 1, per_page: perPage, total_pages: 1 };
        totalRecords = pagination.total;
        totalPages = pagination.total_pages;

        renderUsersTable(loadedUsers);
        renderPagination(pagination);

    } catch (err) {
        AdminShell.showToast('Network error loading users', 'error');
    }
}

function renderUsersTable(users) {
    const tbody = document.getElementById('usersTableBody');
    if (!tbody) return;

    if (users.length === 0) {
        tbody.innerHTML = '<tr><td colspan="7" style="text-align:center; padding:36px; color:var(--admin-text-muted);">No platform users matching filters.</td></tr>';
        return;
    }

    let html = '';
    users.forEach(u => {
        // Role pill styling
        const role = (u.role_name || 'Agent').toLowerCase();
        let roleClass = 'role-pill-agent';
        if (role.includes('admin')) roleClass = 'role-pill-admin';
        else if (role.includes('manager')) roleClass = 'role-pill-manager';
        else if (role.includes('viewer')) roleClass = 'role-pill-viewer';

        // Status dot pill styling
        let statusClass = 'status-active';
        let statusLabel = 'Active';
        if (u.status === 'inactive') {
            statusClass = 'status-inactive';
            statusLabel = 'Inactive';
        } else if (u.status === 'suspended') {
            statusClass = 'status-suspended';
            statusLabel = 'Suspended';
        } else if (u.status === 'invited') {
            statusClass = 'status-trial';
            statusLabel = 'Invited';
        }

        html += `
            <tr class="user-table-row" data-id="${u.id}">
                <td>
                    <div class="entity-cell">
                        <div class="user-avatar-circle" style="background: hsl(${u.avatar_hue || 200}, 75%, 45%);">
                            ${escapeHtml(u.avatar_initial || 'U')}
                        </div>
                        <div class="entity-info-name">${escapeHtml(u.name)}</div>
                    </div>
                </td>
                <td style="color:var(--admin-text-muted); font-size:0.85rem;">${escapeHtml(u.email)}</td>
                <td style="font-weight:600;">${escapeHtml(u.organization_name || 'Unassigned')}</td>
                <td>
                    <span class="role-pill ${roleClass}">${escapeHtml(u.role_name || 'Member')}</span>
                </td>
                <td>
                    <span class="status-dot-pill ${statusClass}">
                        <span class="dot"></span>
                        <span>${statusLabel}</span>
                    </span>
                </td>
                <td style="font-size:0.8125rem; color:var(--admin-text-muted);">${escapeHtml(u.last_login_human || 'Never')}</td>
                <td style="text-align:right;">
                    <button type="button" class="btn-dots-action" data-id="${u.id}" aria-label="User actions" title="Actions">
                        •••
                    </button>
                </td>
            </tr>
        `;
    });

    tbody.innerHTML = html;

    // Attach 3-dots action handlers
    tbody.querySelectorAll('.btn-dots-action').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            const id = parseInt(btn.dataset.id, 10);
            const user = loadedUsers.find(item => item.id === id);
            if (user) {
                openUserActionDropdown(btn, user);
            }
        });
    });
}

function populateFilterDropdowns(selectedOrgId = null, selectedStatus = null) {
    const orgSelect = document.getElementById('userTenantFilter');
    if (orgSelect && orgSelect.options.length <= 1) {
        availableOrgs.forEach(o => {
            const opt = document.createElement('option');
            opt.value = o.id;
            opt.textContent = o.name;
            if (selectedOrgId && String(o.id) === String(selectedOrgId)) {
                opt.selected = true;
            }
            orgSelect.appendChild(opt);
        });
    }

    const roleSelect = document.getElementById('userRoleFilter');
    if (roleSelect && roleSelect.options.length <= 1) {
        availableRoles.forEach(r => {
            const opt = document.createElement('option');
            opt.value = r.id;
            opt.textContent = r.name;
            roleSelect.appendChild(opt);
        });
    }

    if (selectedStatus) {
        const statusEl = document.getElementById('userStatusFilter');
        if (statusEl) statusEl.value = selectedStatus;
    }
}

function renderPagination(p) {
    const infoEl = document.getElementById('usersPaginationInfo');
    const navEl = document.getElementById('usersPaginationNav');
    if (!infoEl || !navEl) return;

    const start = p.total === 0 ? 0 : (p.page - 1) * p.per_page + 1;
    const end = Math.min(p.page * p.per_page, p.total);
    infoEl.textContent = `Showing ${start}-${end} of ${p.total.toLocaleString()} users`;

    let html = '';
    const current = p.page;
    const pages = p.total_pages;

    html += `<button type="button" class="btn-page-nav" ${current <= 1 ? 'disabled' : ''} onclick="loadUsers(${current - 1})" aria-label="Previous page">‹</button>`;

    for (let i = 1; i <= pages; i++) {
        if (i === 1 || i === pages || (i >= current - 1 && i <= current + 1)) {
            html += `<button type="button" class="btn-page-nav ${i === current ? 'active' : ''}" onclick="loadUsers(${i})">${i}</button>`;
        } else if (i === current - 2 || i === current + 2) {
            html += `<span style="padding:0 4px; color:var(--admin-text-muted);">…</span>`;
        }
    }

    html += `<button type="button" class="btn-page-nav" ${current >= pages ? 'disabled' : ''} onclick="loadUsers(${current + 1})" aria-label="Next page">›</button>`;
    navEl.innerHTML = html;
}

// -----------------------------------------------------------------------------
// Action Dropdown Logic
// -----------------------------------------------------------------------------

function openUserActionDropdown(anchorBtn, user) {
    activeUser = user;
    const dropdown = document.getElementById('userActionDropdown');
    if (!dropdown) return;

    document.querySelectorAll('.btn-dots-action.active').forEach(b => b.classList.remove('active'));
    anchorBtn.classList.add('active');

    // Update status toggle label
    const toggleLabel = document.getElementById('actUserToggleStatusText');
    if (toggleLabel) {
        toggleLabel.textContent = user.status === 'active' ? 'Deactivate User' : 'Activate User';
    }

    dropdown.style.display = 'block';
    dropdown.classList.add('show');

    const rect = anchorBtn.getBoundingClientRect();
    const dropdownWidth = dropdown.offsetWidth || 200;
    const dropdownHeight = dropdown.offsetHeight || 320;

    let left = rect.right - dropdownWidth;
    let top = rect.bottom + 6;

    if (top + dropdownHeight > window.innerHeight) {
        top = rect.top - dropdownHeight - 6;
    }
    if (left < 10) left = 10;

    dropdown.style.left = `${left}px`;
    dropdown.style.top = `${top}px`;
}

function closeUserActionDropdown() {
    const dropdown = document.getElementById('userActionDropdown');
    if (dropdown) {
        dropdown.classList.remove('show');
        dropdown.style.display = 'none';
    }
    document.querySelectorAll('.btn-dots-action.active').forEach(b => b.classList.remove('active'));
}

function setupUserActionDropdown() {
    // 1. View Profile
    document.getElementById('actUserViewProfile')?.addEventListener('click', () => {
        if (!activeUser) return;
        closeUserActionDropdown();
        openViewProfileModal(activeUser);
    });

    // 2. Edit User
    document.getElementById('actUserEdit')?.addEventListener('click', () => {
        if (!activeUser) return;
        closeUserActionDropdown();
        openEditUserModal(activeUser);
    });

    // 3. Change Role
    document.getElementById('actUserChangeRole')?.addEventListener('click', () => {
        if (!activeUser) return;
        closeUserActionDropdown();
        openChangeRoleModal(activeUser);
    });

    // 4. Reset Password
    document.getElementById('actUserResetPassword')?.addEventListener('click', () => {
        if (!activeUser) return;
        closeUserActionDropdown();
        openResetPasswordModal(activeUser);
    });

    // 5. Resend Invitation
    document.getElementById('actUserResendInvitation')?.addEventListener('click', async () => {
        if (!activeUser) return;
        const user = activeUser;
        closeUserActionDropdown();

        try {
            const res = await fetch('/api/admin/users/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: AdminShell.getCsrfHeaders(),
                body: JSON.stringify({ action: 'resend_invitation', user_id: user.id })
            });
            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast(`Invitation created: ${data.invite_link}`, 'success');
                if (navigator.clipboard) {
                    navigator.clipboard.writeText(data.invite_link);
                    AdminShell.showToast('Invitation link copied to clipboard!');
                }
            } else {
                AdminShell.showToast(data.error || 'Failed to resend invitation', 'error');
            }
        } catch (_) {
            AdminShell.showToast('Network error resending invitation', 'error');
        }
    });

    // 6. Change Tenant
    document.getElementById('actUserChangeTenant')?.addEventListener('click', () => {
        if (!activeUser) return;
        closeUserActionDropdown();
        openChangeTenantModal(activeUser);
    });

    // 7. View Login History
    document.getElementById('actUserLoginHistory')?.addEventListener('click', () => {
        if (!activeUser) return;
        closeUserActionDropdown();
        openLoginHistoryModal(activeUser);
    });

    // 8. Activate / Deactivate
    document.getElementById('actUserToggleStatus')?.addEventListener('click', async () => {
        if (!activeUser) return;
        const user = activeUser;
        closeUserActionDropdown();

        const isActive = user.status === 'active';
        const newStatus = isActive ? 'inactive' : 'active';
        const verb = isActive ? 'deactivate' : 'activate';

        const ok = await AdminShell.confirmAction({
            title: `${isActive ? 'Deactivate' : 'Activate'} User`,
            message: `Are you sure you want to ${verb} user '${user.name}'?`,
            confirmText: isActive ? 'Deactivate' : 'Activate',
            danger: isActive,
        });
        if (!ok) return;

        try {
            const res = await fetch('/api/admin/users/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: AdminShell.getCsrfHeaders(),
                body: JSON.stringify({ action: 'update_status', user_id: user.id, status: newStatus })
            });
            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast(data.message || `User ${verb}d successfully`);
                loadUsers(currentPage);
            } else {
                AdminShell.showToast(data.error || 'Failed to update status', 'error');
            }
        } catch (_) {
            AdminShell.showToast('Network error updating user', 'error');
        }
    });

    // 9. Revoke Sessions
    document.getElementById('actUserRevokeSessions')?.addEventListener('click', async () => {
        if (!activeUser) return;
        const user = activeUser;
        closeUserActionDropdown();

        const ok = await AdminShell.confirmAction({
            title: 'Revoke User Sessions',
            message: `Terminate all active sessions for '${user.name}'?`,
            confirmText: 'Revoke Sessions',
            danger: true,
        });
        if (!ok) return;

        try {
            const res = await fetch('/api/admin/users/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: AdminShell.getCsrfHeaders(),
                body: JSON.stringify({ action: 'revoke_sessions', user_id: user.id })
            });
            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast(data.message || 'Sessions revoked successfully');
            } else {
                AdminShell.showToast(data.error || 'Failed to revoke sessions', 'error');
            }
        } catch (_) {
            AdminShell.showToast('Network error revoking sessions', 'error');
        }
    });

    // 10. Delete User (with pre-deletion summary & 48-72h scheduled purge)
    document.getElementById('actUserDelete')?.addEventListener('click', async () => {
        if (!activeUser) return;
        const user = activeUser;
        closeUserActionDropdown();

        let summaryLines = `This will deactivate their account, revoke active sessions, and permanently purge the user after 72 hours.`;
        try {
            const sumRes = await fetch(`/api/admin/users/index.php?action=deletion_summary&user_id=${user.id}`, { credentials: 'same-origin' });
            const sumData = await sumRes.json();
            if (sumRes.ok && sumData.success && sumData.summary) {
                const s = sumData.summary;
                summaryLines = [
                    `Impact Summary (permanent purge in ${sumData.retention_hours || 72} hours):`,
                    `• Organization memberships: ${s.organization_memberships}`,
                    `• Active sessions to revoke: ${s.active_sessions_to_revoke}`,
                ].join('\n');
            }
        } catch (_) {}

        const ok = await AdminShell.confirmAction({
            title: 'Delete User Account',
            message: `Are you sure you want to delete user '${user.name}' (${user.email})?\n\n${summaryLines}`,
            confirmText: 'Queue for Deletion',
            danger: true,
        });
        if (!ok) return;

        try {
            const res = await fetch('/api/admin/users/index.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: AdminShell.getCsrfHeaders(),
                body: JSON.stringify({ action: 'delete', user_id: user.id })
            });
            const data = await res.json();
            if (res.ok && data.success) {
                AdminShell.showToast(data.message || 'User permanently deleted');
                loadUsers(currentPage);
            } else {
                AdminShell.showToast(data.error || 'Failed to delete user', 'error');
            }
        } catch (_) {
            AdminShell.showToast('Network error deleting user', 'error');
        }
    });
}

// -----------------------------------------------------------------------------
// Modals Functions
// -----------------------------------------------------------------------------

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

    document.getElementById('createUserForm')?.reset();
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
        AdminShell.showToast('Please fill all fields (password min 6 chars)', 'error');
        return;
    }

    const btn = document.getElementById('btnSubmitCreateUser');
    btn.disabled = true;
    btn.textContent = 'Creating...';

    try {
        const res = await fetch('/api/admin/users/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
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
            loadUsers(1);
        } else {
            AdminShell.showToast(data.error || 'Failed to create user', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error creating user', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Create User';
    }
}

function openViewProfileModal(user) {
    const body = document.getElementById('viewProfileModalBody');
    if (!body) return;

    body.innerHTML = `
        <div style="display:flex; align-items:center; gap:16px; margin-bottom:20px; padding-bottom:16px; border-bottom:1px solid #f1f5f9;">
            <div class="user-avatar-circle" style="width:48px; height:48px; font-size:1.1rem; background: hsl(${user.avatar_hue || 200}, 75%, 45%);">
                ${escapeHtml(user.avatar_initial || 'U')}
            </div>
            <div>
                <h4 style="font-size:1.1rem; font-weight:700; margin-bottom:4px;">${escapeHtml(user.name)}</h4>
                <div style="font-size:0.85rem; color:var(--admin-text-muted);">${escapeHtml(user.email)}</div>
            </div>
        </div>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px; font-size:0.875rem;">
            <div>
                <span style="color:var(--admin-text-muted); display:block; font-size:0.775rem;">TENANT / ORGANIZATION</span>
                <strong>${escapeHtml(user.organization_name || 'Unassigned')}</strong>
            </div>
            <div>
                <span style="color:var(--admin-text-muted); display:block; font-size:0.775rem;">ASSIGNED ROLE</span>
                <strong>${escapeHtml(user.role_name || 'Member')}</strong>
            </div>
            <div>
                <span style="color:var(--admin-text-muted); display:block; font-size:0.775rem;">ACCOUNT STATUS</span>
                <strong>${escapeHtml(user.status || 'active')}</strong>
            </div>
            <div>
                <span style="color:var(--admin-text-muted); display:block; font-size:0.775rem;">LAST LOGIN ACTIVITY</span>
                <strong>${escapeHtml(user.last_login_human || 'Never')}</strong>
            </div>
            <div>
                <span style="color:var(--admin-text-muted); display:block; font-size:0.775rem;">MEMBER SINCE</span>
                <span>${user.created_at ? user.created_at.substring(0, 10) : '-'}</span>
            </div>
            <div>
                <span style="color:var(--admin-text-muted); display:block; font-size:0.775rem;">USER ID</span>
                <code>#${user.id}</code>
            </div>
        </div>
    `;

    document.getElementById('viewProfileModal').style.display = 'flex';
}

function closeViewProfileModal() {
    document.getElementById('viewProfileModal').style.display = 'none';
}

function openEditUserModal(user) {
    document.getElementById('editUserId').value = user.id;
    document.getElementById('editUserName').value = user.name || '';
    document.getElementById('editUserEmail').value = user.email || '';
    document.getElementById('editUserModal').style.display = 'flex';
}

function closeEditUserModal() {
    document.getElementById('editUserModal').style.display = 'none';
}

async function submitEditUser() {
    const userId = parseInt(document.getElementById('editUserId').value, 10);
    const name = document.getElementById('editUserName').value.trim();
    const email = document.getElementById('editUserEmail').value.trim();

    if (!name || !email) {
        AdminShell.showToast('Name and email are required', 'error');
        return;
    }

    const btn = document.getElementById('btnSubmitEditUser');
    btn.disabled = true;
    btn.textContent = 'Saving...';

    try {
        const res = await fetch('/api/admin/users/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({ action: 'update_user', user_id: userId, name, email })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast(data.message || 'User updated successfully');
            closeEditUserModal();
            loadUsers(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to update user', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error saving user', 'error');
    } finally {
        btn.disabled = false;
        btn.textContent = 'Save Changes';
    }
}

function openChangeRoleModal(user) {
    document.getElementById('roleModalUserId').value = user.id;
    document.getElementById('roleModalOrgId').value = user.organization_id || 0;
    document.getElementById('roleModalUserName').value = `${user.name} (${user.email})`;

    const select = document.getElementById('roleModalSelect');
    select.innerHTML = '';
    availableRoles.forEach(r => {
        const opt = document.createElement('option');
        opt.value = r.id;
        opt.textContent = r.name;
        if (r.id === user.role_id) opt.selected = true;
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

    const btn = document.getElementById('btnSubmitChangeRole');
    btn.disabled = true;

    try {
        const res = await fetch('/api/admin/users/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({ action: 'change_role', user_id: userId, organization_id: orgId, role_id: roleId })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('Role updated successfully');
            closeChangeRoleModal();
            loadUsers(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to update role', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error updating role', 'error');
    } finally {
        btn.disabled = false;
    }
}

function openResetPasswordModal(user) {
    document.getElementById('resetPassUserId').value = user.id;
    document.getElementById('resetPassUserName').value = `${user.name} (${user.email})`;
    document.getElementById('resetPassInput').value = '';
    document.getElementById('resetPasswordModal').style.display = 'flex';
}

function closeResetPasswordModal() {
    document.getElementById('resetPasswordModal').style.display = 'none';
}

function generateRandomPass() {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!@#$%^&*';
    let pass = '';
    for (let i = 0; i < 12; i++) {
        pass += chars.charAt(Math.floor(Math.random() * chars.length));
    }
    document.getElementById('resetPassInput').value = pass;
    AdminShell.showToast('Generated strong password');
}

async function submitResetPassword() {
    const userId = parseInt(document.getElementById('resetPassUserId').value, 10);
    const pass = document.getElementById('resetPassInput').value;

    if (!pass || pass.length < 6) {
        AdminShell.showToast('Password must be at least 6 characters', 'error');
        return;
    }

    const btn = document.getElementById('btnSubmitResetPass');
    btn.disabled = true;

    try {
        const res = await fetch('/api/admin/users/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({ action: 'reset_password', user_id: userId, password: pass })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('Password updated successfully');
            closeResetPasswordModal();
        } else {
            AdminShell.showToast(data.error || 'Failed to reset password', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error resetting password', 'error');
    } finally {
        btn.disabled = false;
    }
}

function openChangeTenantModal(user) {
    document.getElementById('changeTenantUserId').value = user.id;
    document.getElementById('changeTenantUserName').value = `${user.name} (${user.organization_name || 'Unassigned'})`;

    const select = document.getElementById('changeTenantOrgSelect');
    select.innerHTML = '';
    availableOrgs.forEach(o => {
        const opt = document.createElement('option');
        opt.value = o.id;
        opt.textContent = o.name;
        if (o.id === user.organization_id) opt.selected = true;
        select.appendChild(opt);
    });

    document.getElementById('changeTenantModal').style.display = 'flex';
}

function closeChangeTenantModal() {
    document.getElementById('changeTenantModal').style.display = 'none';
}

async function submitChangeTenant() {
    const userId = parseInt(document.getElementById('changeTenantUserId').value, 10);
    const targetOrgId = parseInt(document.getElementById('changeTenantOrgSelect').value, 10);

    const btn = document.getElementById('btnSubmitChangeTenant');
    btn.disabled = true;

    try {
        const res = await fetch('/api/admin/users/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({ action: 'change_tenant', user_id: userId, organization_id: targetOrgId })
        });
        const data = await res.json();
        if (res.ok && data.success) {
            AdminShell.showToast('User transferred successfully');
            closeChangeTenantModal();
            loadUsers(currentPage);
        } else {
            AdminShell.showToast(data.error || 'Failed to change tenant', 'error');
        }
    } catch (_) {
        AdminShell.showToast('Network error transferring user', 'error');
    } finally {
        btn.disabled = false;
    }
}

async function openLoginHistoryModal(user) {
    const body = document.getElementById('loginHistoryModalBody');
    body.innerHTML = '<div style="text-align:center; padding:20px; color:var(--admin-text-muted);">Fetching login records...</div>';
    document.getElementById('loginHistoryModal').style.display = 'flex';

    try {
        const res = await fetch('/api/admin/users/index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: AdminShell.getCsrfHeaders(),
            body: JSON.stringify({ action: 'get_login_history', user_id: user.id })
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            body.innerHTML = '<div style="color:var(--admin-danger); padding:16px;">Failed to load history</div>';
            return;
        }

        const logs = data.history || [];
        if (logs.length === 0) {
            body.innerHTML = `<div style="text-align:center; padding:24px; color:var(--admin-text-muted);">No recorded security sessions for ${escapeHtml(user.name)}. Last login: ${escapeHtml(user.last_login_human)}.</div>`;
            return;
        }

        let html = `
            <table class="admin-table" style="font-size:0.8125rem;">
                <thead>
                    <tr>
                        <th>Action</th>
                        <th>IP Address</th>
                        <th>Timestamp</th>
                    </tr>
                </thead>
                <tbody>
        `;
        logs.forEach(l => {
            html += `
                <tr>
                    <td><code>${escapeHtml(l.action)}</code></td>
                    <td>${escapeHtml(l.ip_address || '127.0.0.1')}</td>
                    <td style="color:var(--admin-text-muted);">${escapeHtml(l.created_at || '-')}</td>
                </tr>
            `;
        });
        html += '</tbody></table>';
        body.innerHTML = html;

    } catch (_) {
        body.innerHTML = '<div style="color:var(--admin-danger); padding:16px;">Network error loading history</div>';
    }
}

function closeLoginHistoryModal() {
    document.getElementById('loginHistoryModal').style.display = 'none';
}

function exportUsersCSV() {
    if (loadedUsers.length === 0) {
        AdminShell.showToast('No user records to export', 'warning');
        return;
    }

    const headers = ['ID', 'Name', 'Email', 'Tenant', 'Role', 'Status', 'Last Login', 'Created At'];
    const rows = loadedUsers.map(u => [
        u.id,
        `"${(u.name || '').replace(/"/g, '""')}"`,
        `"${(u.email || '').replace(/"/g, '""')}"`,
        `"${(u.organization_name || '').replace(/"/g, '""')}"`,
        `"${u.role_name || 'Member'}"`,
        u.status || 'active',
        `"${u.last_login_at || 'Never'}"`,
        u.created_at || ''
    ]);

    const csvContent = 'data:text/csv;charset=utf-8,' + [headers.join(','), ...rows.map(e => e.join(','))].join('\n');
    const encodedUri = encodeURI(csvContent);
    const link = document.createElement('a');
    link.setAttribute('href', encodedUri);
    link.setAttribute('download', `users_export_${new Date().toISOString().substring(0, 10)}.csv`);
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
