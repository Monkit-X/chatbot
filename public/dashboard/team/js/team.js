(() => {
    'use strict';

    // State
    const state = {
        currentUser: null,
        currentOrg: null,
        currentRole: null,
        permissions: [],
        canManage: false,
        activeTab: 'members',
        roles: [],
        members: [],
        invitations: [],
        searchQuery: '',
        filterRole: 0,
        filterStatus: '',
        isLoading: false
    };

    // DOM Elements
    const tabBtns = document.querySelectorAll('.tab-btn');
    const tabPanes = document.querySelectorAll('.tab-pane');
    const btnOpenInviteModal = document.getElementById('btnOpenInviteModal');
    const membersTableBody = document.getElementById('membersTableBody');
    const invitationsTableBody = document.getElementById('invitationsTableBody');
    const rolesGridContainer = document.getElementById('rolesGridContainer');
    const searchMembers = document.getElementById('searchMembers');
    const filterRole = document.getElementById('filterRole');
    const filterStatus = document.getElementById('filterStatus');
    const btnRefreshMembers = document.getElementById('btnRefreshMembers');
    const btnRefreshInvites = document.getElementById('btnRefreshInvites');

    // Modals
    const modalInvite = document.getElementById('modalInvite');
    const formInviteMember = document.getElementById('formInviteMember');
    const inviteEmailInput = document.getElementById('inviteEmailInput');
    const inviteRoleSelect = document.getElementById('inviteRoleSelect');
    const inviteRoleDesc = document.getElementById('inviteRoleDesc');
    const inviteResultNotice = document.getElementById('inviteResultNotice');
    const btnSubmitInvite = document.getElementById('btnSubmitInvite');

    const modalEditMember = document.getElementById('modalEditMember');
    const formEditMember = document.getElementById('formEditMember');
    const editMemberUserId = document.getElementById('editMemberUserId');
    const editMemberAvatar = document.getElementById('editMemberAvatar');
    const editMemberName = document.getElementById('editMemberName');
    const editMemberEmail = document.getElementById('editMemberEmail');
    const editRoleSelect = document.getElementById('editRoleSelect');
    const editStatusSelect = document.getElementById('editStatusSelect');
    const editAvailableSelect = document.getElementById('editAvailableSelect');
    const editMaxChatsInput = document.getElementById('editMaxChatsInput');
    const editImpactWarning = document.getElementById('editImpactWarning');

    const modalRemoveMember = document.getElementById('modalRemoveMember');
    const removeMemberTargetName = document.getElementById('removeMemberTargetName');
    const removeImpactSummary = document.getElementById('removeImpactSummary');
    const btnConfirmRemoveMember = document.getElementById('btnConfirmRemoveMember');
    let targetRemoveUserId = 0;

    // Initialization
    async function init() {
        if (window.__topbarReadyPromise) {
            await window.__topbarReadyPromise;
        }
        await checkSession();
        setupEventListeners();
        await loadRoles();
        await loadOverview();
        await loadMembers();
        await loadInvitations();
    }

    async function checkSession() {
        try {
            let data = null;
            if (typeof window.__getSaasSession === 'function') {
                data = await window.__getSaasSession();
            } else {
                const res = await fetch('/api/auth/session.php', {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'Accept': 'application/json' }
                });
                if (!res.ok) {
                    window.location.replace('/login/');
                    return;
                }
                data = await res.json();
            }
            if (!data || !data.success || !data.authenticated) {
                window.location.replace('/login/');
                return;
            }

            state.currentUser = data.user;
            state.currentOrg = data.organization;
            state.currentRole = data.role;
            state.permissions = data.permissions || [];
            state.canManage = state.permissions.includes('team.manage');

            const userNameEl = document.getElementById('userName');
            if (userNameEl) {
                userNameEl.textContent = state.currentUser.name || state.currentUser.email || 'Account';
            }
            const userAvatarEl = document.getElementById('userAvatar');
            if (userAvatarEl && typeof window.getInitials === 'function') {
                userAvatarEl.textContent = window.getInitials(state.currentUser.name || state.currentUser.email || 'Account');
            }

            if (!state.canManage && btnOpenInviteModal) {
                btnOpenInviteModal.style.display = 'none';
            }
        } catch (e) {
            console.error('Session verification failed:', e);
            window.location.replace('/login/');
        }
    }

    function setupEventListeners() {
        // Tab switching
        tabBtns.forEach(btn => {
            btn.addEventListener('click', () => {
                const tab = btn.dataset.tab;
                switchTab(tab);
            });
        });

        // Search & Filters
        if (searchMembers) {
            searchMembers.addEventListener('input', debounce(() => {
                state.searchQuery = searchMembers.value.trim();
                loadMembers();
            }, 300));
        }

        if (filterRole) {
            filterRole.addEventListener('change', () => {
                state.filterRole = Number(filterRole.value);
                loadMembers();
            });
        }

        if (filterStatus) {
            filterStatus.addEventListener('change', () => {
                state.filterStatus = filterStatus.value;
                loadMembers();
            });
        }

        if (btnRefreshMembers) btnRefreshMembers.addEventListener('click', () => loadMembers());
        if (btnRefreshInvites) btnRefreshInvites.addEventListener('click', () => loadInvitations());

        // Modals Open/Close
        if (btnOpenInviteModal) {
            btnOpenInviteModal.addEventListener('click', () => {
                if (state.teamQuota && !state.teamQuota.allowed) {
                    if (window.showDashboardToast) window.showDashboardToast(state.teamQuota.reason || 'You have reached your plan limit for team members. Please upgrade your subscription.', 'warning');
                    setTimeout(() => { window.location.href = '/dashboard/billing/'; }, 900);
                    return;
                }
                openInviteModal();
            });
        }

        document.querySelectorAll('[data-close]').forEach(btn => {
            btn.addEventListener('click', (e) => {
                const targetModalId = btn.dataset.close;
                closeModal(targetModalId);
            });
        });

        // Close on overlay click
        [modalInvite, modalEditMember, modalRemoveMember].forEach(m => {
            if (!m) return;
            m.addEventListener('click', (e) => {
                if (e.target === m) {
                    m.classList.add('hidden');
                }
            });
        });

        // Invite role change preview
        if (inviteRoleSelect) {
            inviteRoleSelect.addEventListener('change', () => {
                const rId = Number(inviteRoleSelect.value);
                const rObj = state.roles.find(r => r.id === rId);
                if (rObj) {
                    inviteRoleDesc.textContent = rObj.description || 'Full access permissions.';
                }
            });
        }

        // Form Submit: Invite Member
        if (formInviteMember) {
            formInviteMember.addEventListener('submit', handleInviteSubmit);
        }

        // Form Submit: Edit Member
        if (formEditMember) {
            formEditMember.addEventListener('submit', handleEditMemberSubmit);
        }

        // Button: Confirm Remove Member
        if (btnConfirmRemoveMember) {
            btnConfirmRemoveMember.addEventListener('click', handleConfirmRemove);
        }
    }

    function switchTab(tab) {
        state.activeTab = tab;
        tabBtns.forEach(b => {
            if (b.dataset.tab === tab) b.classList.add('active');
            else b.classList.remove('active');
        });

        tabPanes.forEach(pane => {
            if (pane.id === `tabContent${capitalize(tab)}`) pane.classList.add('active');
            else pane.classList.remove('active');
        });

        if (tab === 'members') loadMembers();
        if (tab === 'invites') loadInvitations();
        if (tab === 'roles') renderRolesGrid();
    }

    // Load Roles
    async function loadRoles() {
        try {
            const res = await fetch('/api/team/roles.php');
            const data = await res.json();
            if (data.success && Array.isArray(data.roles)) {
                state.roles = data.roles;
                populateRoleDropdowns();
                renderRolesGrid();
            }
        } catch (e) {
            console.error('Failed to load roles:', e);
        }
    }

    function populateRoleDropdowns() {
        if (filterRole) {
            filterRole.innerHTML = '<option value="0">All Roles</option>' +
                state.roles.map(r => `<option value="${r.id}">${escapeHtml(r.name)}</option>`).join('');
        }

        if (inviteRoleSelect) {
            // Filter out Owner if current user is not Owner
            const allowedForInvite = state.currentRole && state.currentRole.id === 1
                ? state.roles
                : state.roles.filter(r => r.id > 1);

            inviteRoleSelect.innerHTML = allowedForInvite.map(r =>
                `<option value="${r.id}" ${r.name === 'Agent' ? 'selected' : ''}>${escapeHtml(r.name)} - ${escapeHtml(r.description || '')}</option>`
            ).join('');

            if (allowedForInvite.length > 0) {
                const defaultRole = allowedForInvite.find(r => r.name === 'Agent') || allowedForInvite[0];
                inviteRoleDesc.textContent = defaultRole.description || '';
            }
        }

        if (editRoleSelect) {
            editRoleSelect.innerHTML = state.roles.map(r =>
                `<option value="${r.id}">${escapeHtml(r.name)}</option>`
            ).join('');
        }
    }

    function renderTeamQuotaBanner(quota) {
        const banner = document.getElementById('teamQuotaNotice');
        if (!banner) return;

        if (quota && !quota.allowed) {
            banner.style.display = 'block';
            banner.innerHTML = `
                <div style="background:#fef2f2; border:1px solid #fecaca; border-radius:8px; padding:12px 16px; display:flex; justify-content:space-between; align-items:center; width:100%;">
                    <div style="display:flex; align-items:center; gap:10px; color:#991b1b; font-size:14px; font-weight:500;">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                        <span>${escapeHtml(quota.reason)}</span>
                    </div>
                    <a href="/dashboard/billing/" class="btn btn-primary" style="text-decoration:none; white-space:nowrap; padding:6px 14px; font-size:13px;">Upgrade Plan</a>
                </div>
            `;
            if (btnOpenInviteModal) {
                btnOpenInviteModal.setAttribute('title', quota.reason);
            }
        } else {
            banner.style.display = 'none';
            if (btnOpenInviteModal) {
                btnOpenInviteModal.removeAttribute('title');
            }
        }
    }

    // Load Overview KPIs
    async function loadOverview() {
        try {
            const res = await fetch('/api/team/overview.php');
            const data = await res.json();
            if (data.success && data.overview) {
                const ov = data.overview;
                state.teamQuota = ov.team_quota || null;
                renderTeamQuotaBanner(ov.team_quota);

                document.getElementById('kpiTotalMembers').textContent = ov.total_members;
                document.getElementById('kpiActiveMembers').textContent = ov.active_members;
                document.getElementById('kpiPendingInvites').textContent = ov.pending_invites;

                const badgeM = document.getElementById('badgeMembersCount');
                if (badgeM) badgeM.textContent = ov.active_members;

                const badgeI = document.getElementById('badgeInvitesCount');
                if (badgeI) badgeI.textContent = ov.pending_invites;
            }
        } catch (e) {
            console.error('Failed to load overview:', e);
        }
    }

    // Load Members
    async function loadMembers() {
        membersTableBody.innerHTML = `<tr><td colspan="6" class="text-center py-4 text-muted">Loading team members...</td></tr>`;

        const params = new URLSearchParams();
        if (state.searchQuery) params.set('search', state.searchQuery);
        if (state.filterRole > 0) params.set('role_id', String(state.filterRole));
        if (state.filterStatus) params.set('status', state.filterStatus);

        try {
            const res = await fetch(`/api/team/members.php?${params.toString()}`);
            const data = await res.json();
            if (data.success && Array.isArray(data.members)) {
                state.members = data.members;
                renderMembersTable(data.members);
            } else {
                membersTableBody.innerHTML = `<tr><td colspan="6" class="text-center py-4 text-danger">${escapeHtml(data.error || 'Failed to load members')}</td></tr>`;
            }
        } catch (e) {
            membersTableBody.innerHTML = `<tr><td colspan="6" class="text-center py-4 text-danger">Connection error while loading members.</td></tr>`;
        }
    }

    function renderMembersTable(members) {
        if (members.length === 0) {
            membersTableBody.innerHTML = `
                <tr>
                    <td colspan="6" class="text-center py-5 text-muted">
                        No team members found matching your search and filter criteria.
                    </td>
                </tr>
            `;
            return;
        }

        membersTableBody.innerHTML = members.map(m => {
            const initials = getInitials(m.name);
            const roleClass = `role-${m.role_name.toLowerCase()}`;
            const statusClass = m.status === 'active' ? 'status-active' : 'status-inactive';
            const statusLabel = m.status === 'active' ? 'Active' : 'Inactive';
            const availLabel = m.is_available !== false ? 'Available' : 'Away';
            const activeCount = Number(m.active_human_chats ?? 0);
            const maxCap = Number(m.max_active_chats ?? 10);
            const lastLogin = m.last_login_at ? formatDate(m.last_login_at) : 'Never';
            const joinedDate = formatDate(m.joined_at);

            const isSelf = state.currentUser && state.currentUser.id === m.user_id;
            const canEdit = state.canManage && (state.currentRole.id === 1 || m.role_id > state.currentRole.id || isSelf);

            return `
                <tr>
                    <td>
                        <div class="member-cell">
                            <div class="avatar-circle">${escapeHtml(initials)}</div>
                            <div>
                                <div class="member-name">${escapeHtml(m.name)} ${isSelf ? '<span style="font-size:0.75rem; color:#7f56d9; font-weight:700;">(You)</span>' : ''}</div>
                                <div class="member-email">${escapeHtml(m.email)}</div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <span class="role-pill ${roleClass}">${escapeHtml(m.role_name)}</span>
                    </td>
                    <td>
                        <span class="status-badge ${statusClass}">${statusLabel}</span>
                        <div style="font-size:0.75rem; color:#64748b; margin-top:4px;">${availLabel} (${activeCount}/${maxCap})</div>
                    </td>
                    <td>${escapeHtml(lastLogin)}</td>
                    <td>${escapeHtml(joinedDate)}</td>
                    <td>
                        <div class="actions-cell">
                            ${canEdit ? `
                                <button class="btn-table-action" onclick="window.TeamApp.openEditModal(${m.user_id})">Edit</button>
                                ${!isSelf ? `<button class="btn-table-action danger" onclick="window.TeamApp.openRemoveModal(${m.user_id})">Remove</button>` : ''}
                            ` : `<span class="text-muted" style="font-size:0.75rem;">—</span>`}
                        </div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    // Load Invitations
    async function loadInvitations() {
        invitationsTableBody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-muted">Loading invitations...</td></tr>`;

        try {
            const res = await fetch('/api/team/invitations/');
            const data = await res.json();
            if (data.success && Array.isArray(data.invitations)) {
                state.invitations = data.invitations;
                renderInvitationsTable(data.invitations);
            } else {
                invitationsTableBody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-danger">${escapeHtml(data.error || 'Failed to load invitations')}</td></tr>`;
            }
        } catch (e) {
            invitationsTableBody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-danger">Connection error while loading invitations.</td></tr>`;
        }
    }

    function renderInvitationsTable(invitations) {
        if (invitations.length === 0) {
            invitationsTableBody.innerHTML = `
                <tr>
                    <td colspan="7" class="text-center py-5 text-muted">
                        No invitations sent yet. Click "Invite Member" above to invite teammates.
                    </td>
                </tr>
            `;
            return;
        }

        invitationsTableBody.innerHTML = invitations.map(inv => {
            const roleClass = `role-${inv.role_name.toLowerCase()}`;
            let statusClass = 'status-pending';
            let statusLabel = 'Pending';
            if (inv.status === 'accepted') { statusClass = 'status-active'; statusLabel = 'Accepted'; }
            else if (inv.status === 'expired') { statusClass = 'status-expired'; statusLabel = 'Expired'; }
            else if (inv.status === 'revoked') { statusClass = 'status-revoked'; statusLabel = 'Revoked'; }

            const expires = formatDate(inv.expires_at);
            const sent = formatDate(inv.created_at);
            const isPending = inv.status === 'pending';

            return `
                <tr>
                    <td><strong>${escapeHtml(inv.email)}</strong></td>
                    <td><span class="role-pill ${roleClass}">${escapeHtml(inv.role_name)}</span></td>
                    <td>${escapeHtml(inv.invited_by_name || inv.invited_by_email)}</td>
                    <td><span class="status-badge ${statusClass}">${statusLabel}</span></td>
                    <td>${escapeHtml(expires)}</td>
                    <td>${escapeHtml(sent)}</td>
                    <td>
                        <div class="actions-cell">
                            ${(state.canManage && isPending) ? `
                                <button class="btn-table-action" onclick="window.TeamApp.resendInvite(${inv.invitation_id})">Resend</button>
                                <button class="btn-table-action danger" onclick="window.TeamApp.revokeInvite(${inv.invitation_id})">Revoke</button>
                            ` : `<span class="text-muted" style="font-size:0.75rem;">—</span>`}
                        </div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    // Render Roles Grid
    function renderRolesGrid() {
        if (!rolesGridContainer) return;
        rolesGridContainer.innerHTML = state.roles.map(r => {
            const roleClass = `role-${r.name.toLowerCase()}`;
            const permsList = (r.permissions || []).map(p => `
                <div class="perm-item">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>
                    <span>${escapeHtml(p.description || p.key)}</span>
                </div>
            `).join('');

            return `
                <div class="role-card">
                    <div class="role-card-header">
                        <span class="role-pill ${roleClass}">${escapeHtml(r.name)}</span>
                        <span class="text-muted" style="font-size:0.8rem; font-weight:600;">${(r.permissions || []).length} permissions</span>
                    </div>
                    <div class="role-card-title">${escapeHtml(r.name)} Role</div>
                    <div class="role-card-desc">${escapeHtml(r.description || '')}</div>
                    <div class="role-perms-list">
                        ${permsList || '<div class="text-muted" style="font-size:0.8rem;">No explicit permissions.</div>'}
                    </div>
                </div>
            `;
        }).join('');
    }

    // Invite Member Action
    function openInviteModal() {
        inviteResultNotice.className = 'notice-box hidden';
        inviteResultNotice.textContent = '';
        inviteEmailInput.value = '';
        btnSubmitInvite.disabled = false;
        btnSubmitInvite.innerHTML = '<span>Send Invitation</span>';
        modalInvite.classList.remove('hidden');
    }

    async function handleInviteSubmit(e) {
        e.preventDefault();
        const email = inviteEmailInput.value.trim();
        const roleId = Number(inviteRoleSelect.value);

        if (!email || roleId <= 0) {
            if (window.showDashboardToast) window.showDashboardToast('Please provide a valid email and select a workspace role.', 'warning');
            return;
        }

        btnSubmitInvite.disabled = true;
        btnSubmitInvite.innerHTML = '<span>Sending...</span>';
        inviteResultNotice.className = 'notice-box hidden';

        try {
            const res = await fetch('/api/team/invite.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ email, role_id: roleId })
            });
            const data = await res.json();
            if (!data.success) {
                inviteResultNotice.className = 'notice-box error';
                inviteResultNotice.textContent = data.error || 'Failed to create invitation.';
                btnSubmitInvite.disabled = false;
                btnSubmitInvite.innerHTML = '<span>Send Invitation</span>';
                return;
            }

            const inv = data.invitation;
            let msg = `Invitation created for ${inv.email}! ${inv.email_notice}`;
            if (inv.manual_invite_token) {
                const inviteUrl = `${window.location.origin}/invite/?token=${encodeURIComponent(inv.manual_invite_token)}`;
                msg += `\n\nDirect Link (share with teammate):\n${inviteUrl}`;
            }

            inviteResultNotice.className = 'notice-box success';
            inviteResultNotice.style.whiteSpace = 'pre-wrap';
            inviteResultNotice.textContent = msg;

            btnSubmitInvite.disabled = false;
            btnSubmitInvite.innerHTML = '<span>Invite Another</span>';
            inviteEmailInput.value = '';

            await loadOverview();
            await loadInvitations();
        } catch (err) {
            inviteResultNotice.className = 'notice-box error';
            inviteResultNotice.textContent = 'Server connection error.';
            btnSubmitInvite.disabled = false;
            btnSubmitInvite.innerHTML = '<span>Send Invitation</span>';
        }
    }

    // Edit Member Action
    async function openEditModal(userId) {
        const member = state.members.find(m => m.user_id === userId);
        if (!member) return;

        editMemberUserId.value = String(userId);
        editMemberAvatar.textContent = getInitials(member.name);
        editMemberName.textContent = member.name;
        editMemberEmail.textContent = member.email;
        editRoleSelect.value = String(member.role_id);
        editStatusSelect.value = member.status;
        if (editAvailableSelect) {
            editAvailableSelect.value = member.is_available !== false ? '1' : '0';
        }
        if (editMaxChatsInput) {
            editMaxChatsInput.value = String(member.max_active_chats ?? 10);
        }

        // Fetch impact assessment
        editImpactWarning.classList.add('hidden');
        try {
            const res = await fetch(`/api/team/members/impact.php?user_id=${userId}`);
            const data = await res.json();
            if (data.success && data.impact) {
                const imp = data.impact;
                if (imp.is_last_owner) {
                    editImpactWarning.className = 'impact-warning-box';
                    editImpactWarning.style.background = '#fffaeb';
                    editImpactWarning.style.border = '1px solid #fedf89';
                    editImpactWarning.style.color = '#b54708';
                    editImpactWarning.style.padding = '10px';
                    editImpactWarning.style.borderRadius = '8px';
                    editImpactWarning.style.fontSize = '0.8rem';
                    editImpactWarning.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:text-bottom;margin-right:6px;" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg><strong>Sole Owner Warning:</strong> This is the only Owner in the organization. Demoting or deactivating them is disabled until another Owner is appointed.`;
                    editImpactWarning.classList.remove('hidden');
                }
            }
        } catch (e) {}

        modalEditMember.classList.remove('hidden');
    }

    async function handleEditMemberSubmit(e) {
        e.preventDefault();
        const userId = Number(editMemberUserId.value);
        const newRoleId = Number(editRoleSelect.value);
        const newStatus = editStatusSelect.value;

        const member = state.members.find(m => m.user_id === userId);
        if (!member) return;

        try {
            // Update role if changed
            if (newRoleId !== member.role_id) {
                const resRole = await fetch('/api/team/members/update-role.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ user_id: userId, role_id: newRoleId })
                });
                const dataRole = await resRole.json();
                if (!dataRole.success) {
                    if (window.showDashboardToast) window.showDashboardToast(dataRole.error || 'Failed to update member role.', 'error');
                    return;
                }
            }

            // Update status if changed
            if (newStatus !== member.status) {
                const resStatus = await fetch('/api/team/members/update-status.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ user_id: userId, status: newStatus })
                });
                const dataStatus = await resStatus.json();
                if (!dataStatus.success) {
                    if (window.showDashboardToast) window.showDashboardToast(dataStatus.error || 'Failed to update member status.', 'error');
                    return;
                }
            }

            // Update availability and/or max_active_chats if changed
            const newAvail = editAvailableSelect ? (editAvailableSelect.value === '1') : (member.is_available !== false);
            const newMaxChats = editMaxChatsInput ? Number(editMaxChatsInput.value) : Number(member.max_active_chats ?? 10);
            const origAvail = member.is_available !== false;
            const origMaxChats = Number(member.max_active_chats ?? 10);
            if (newAvail !== origAvail || newMaxChats !== origMaxChats) {
                const resAvail = await fetch('/api/team/availability.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        user_id: userId,
                        is_available: newAvail,
                        max_active_chats: newMaxChats
                    })
                });
                const dataAvail = await resAvail.json();
                if (!dataAvail.success) {
                    if (window.showDashboardToast) window.showDashboardToast(dataAvail.error || 'Failed to update availability or capacity.', 'error');
                    return;
                }
            }

            closeModal('modalEditMember');
            if (typeof window.__invalidateSaasCache === 'function') {
                window.__invalidateSaasCache('role');
            }
            if (window.showDashboardToast) window.showDashboardToast('Member updated successfully.', 'success');
            await loadOverview();
            await loadMembers();
        } catch (err) {
            if (window.showDashboardToast) window.showDashboardToast('An unexpected error occurred while updating member.', 'error');
        }
    }

    // Remove Member Action
    async function openRemoveModal(userId) {
        const member = state.members.find(m => m.user_id === userId);
        if (!member) return;

        targetRemoveUserId = userId;
        removeMemberTargetName.textContent = `${member.name} (${member.email})`;
        removeImpactSummary.textContent = 'Checking assigned conversations and leads...';

        modalRemoveMember.classList.remove('hidden');

        try {
            const res = await fetch(`/api/team/members/impact.php?user_id=${userId}`);
            const data = await res.json();
            if (data.success && data.impact) {
                const imp = data.impact;
                if (imp.is_last_owner) {
                    removeImpactSummary.innerHTML = `<span style="color:#b42318; font-weight:700;">Cannot remove the sole Owner of the organization.</span>`;
                    btnConfirmRemoveMember.disabled = true;
                    return;
                }

                btnConfirmRemoveMember.disabled = false;
                removeImpactSummary.textContent = `Assigned to ${imp.assigned_open_conversations} open conversations and ${imp.assigned_leads} leads. Historical records will remain intact.`;
            }
        } catch (e) {
            removeImpactSummary.textContent = 'Historical business records will remain preserved.';
        }
    }

    async function handleConfirmRemove() {
        if (targetRemoveUserId <= 0) return;

        btnConfirmRemoveMember.disabled = true;
        btnConfirmRemoveMember.textContent = 'Removing...';

        try {
            const res = await fetch('/api/team/members/remove.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ user_id: targetRemoveUserId })
            });
            const data = await res.json();
            if (!data.success) {
                if (window.showDashboardToast) window.showDashboardToast(data.error || 'Failed to remove member.', 'error');
                btnConfirmRemoveMember.disabled = false;
                btnConfirmRemoveMember.textContent = 'Confirm & Remove';
                return;
            }

            closeModal('modalRemoveMember');
            btnConfirmRemoveMember.disabled = false;
            btnConfirmRemoveMember.textContent = 'Confirm & Remove';
            targetRemoveUserId = 0;

            await loadOverview();
            await loadMembers();
        } catch (e) {
            alert('An unexpected error occurred.');
            btnConfirmRemoveMember.disabled = false;
            btnConfirmRemoveMember.textContent = 'Confirm & Remove';
        }
    }

    // Revoke Invitation
    async function revokeInvite(invitationId) {
        if (!confirm('Are you sure you want to revoke this invitation? The recipient will not be able to join using this link.')) {
            return;
        }

        try {
            const res = await fetch('/api/team/invitations/revoke.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ invitation_id: invitationId })
            });
            const data = await res.json();
            if (!data.success) {
                alert(data.error || 'Failed to revoke invitation.');
                return;
            }

            await loadOverview();
            await loadInvitations();
        } catch (e) {
            alert('Failed to revoke invitation.');
        }
    }

    // Resend Invitation
    async function resendInvite(invitationId) {
        try {
            const res = await fetch('/api/team/invitations/resend.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ invitation_id: invitationId })
            });
            const data = await res.json();
            if (!data.success) {
                alert(data.error || 'Failed to resend invitation.');
                return;
            }

            const inv = data.invitation;
            let msg = `Invitation resent!`;
            if (inv.manual_invite_token) {
                const inviteUrl = `${window.location.origin}/invite/?token=${encodeURIComponent(inv.manual_invite_token)}`;
                prompt('Copy refreshed invitation link for your teammate:', inviteUrl);
            } else {
                alert('Invitation email refreshed and resent.');
            }

            await loadInvitations();
        } catch (e) {
            alert('Failed to resend invitation.');
        }
    }

    function closeModal(modalId) {
        const m = document.getElementById(modalId);
        if (m) m.classList.add('hidden');
    }

    // Helpers
    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function getInitials(name) {
        if (!name) return 'U';
        const parts = name.trim().split(/\s+/);
        if (parts.length === 1) return parts[0].substring(0, 2).toUpperCase();
        return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
    }

    function formatDate(dateStr) {
        if (!dateStr) return '—';
        try {
            const d = new Date(dateStr.replace(' ', 'T') + 'Z');
            return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
        } catch (e) {
            return dateStr;
        }
    }

    function capitalize(str) {
        if (!str) return '';
        return str.charAt(0).toUpperCase() + str.slice(1);
    }

    function debounce(func, wait) {
        let timeout;
        return function executedFunction(...args) {
            const later = () => {
                clearTimeout(timeout);
                func(...args);
            };
            clearTimeout(timeout);
            timeout = setTimeout(later, wait);
        };
    }

    // Expose global methods for inline table actions
    window.TeamApp = {
        openEditModal,
        openRemoveModal,
        revokeInvite,
        resendInvite
    };

    // Run on DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
