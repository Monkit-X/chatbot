(() => {
    'use strict';

    const CS = window.CustomerSettings;
    if (!CS) return;

    const {
        state,
        hasPermission,
        escapeHtml,
        apiFetch,
        showToast,
        showInlineStatus,
        setButtonLoading,
        openConfirmDialog,
        renderPagination,
        formatDateTime,
        formatBytes,
        switchSection,
    } = CS;

    let securityEventsScope = 'personal';
    let activityState = { page: 1, limit: 20 };

    /* ==========================================================================
       MODULE 3: TEAM & PERMISSIONS + BOT ASSIGNMENTS
       ========================================================================== */
    async function loadTeamSection() {
        const myRoleEl = document.getElementById('teamMyRoleName');
        const myPermCountEl = document.getElementById('teamMyPermCount');
        const myPermListEl = document.getElementById('teamMyPermissionsList');

        if (myRoleEl) myRoleEl.textContent = state.roleName || 'Member';
        if (myPermCountEl) myPermCountEl.textContent = `${state.permissions.length} permission${state.permissions.length === 1 ? '' : 's'}`;
        if (myPermListEl) {
            myPermListEl.innerHTML = state.permissions.length > 0
                ? state.permissions.map((k) => `<span class="permission-chip">${escapeHtml(k)}</span>`).join('')
                : '<span class="form-hint">No workspace permissions assigned.</span>';
        }

        const orgWrap = document.getElementById('teamOrgWrap');
        const noViewNotice = document.getElementById('teamNoViewNotice');

        if (!hasPermission('team.view')) {
            if (orgWrap) orgWrap.hidden = true;
            if (noViewNotice) noViewNotice.hidden = false;
            return;
        }

        if (orgWrap) orgWrap.hidden = false;
        if (noViewNotice) noViewNotice.hidden = true;

        try {
            const [ovRes, memRes, rolesRes] = await Promise.all([
                apiFetch('/api/team/overview.php'),
                apiFetch('/api/team/members.php'),
                apiFetch('/api/team/roles.php'),
            ]);

            if (ovRes.res.ok && ovRes.data && ovRes.data.success && ovRes.data.overview) {
                const ov = ovRes.data.overview;
                document.getElementById('teamKpiTotal').textContent = String(ov.total_members ?? 0);
                document.getElementById('teamKpiActive').textContent = String(ov.active_members ?? 0);
                document.getElementById('teamKpiInvites').textContent = String(ov.pending_invites ?? 0);
            }

            if (rolesRes.res.ok && rolesRes.data && rolesRes.data.success && Array.isArray(rolesRes.data.roles)) {
                document.getElementById('teamKpiRoles').textContent = String(rolesRes.data.roles.length);
                renderRolesReference(rolesRes.data.roles);
            }

            if (memRes.res.ok && memRes.data && memRes.data.success && Array.isArray(memRes.data.members)) {
                renderTeamMembersTable(memRes.data.members);
            }
        } catch (err) {
            showToast('Failed to load team details: ' + err.message, 'error');
        }
    }

    function renderRolesReference(roles) {
        const grid = document.getElementById('teamRolesReferenceGrid');
        if (!grid) return;
        grid.innerHTML = roles.map((r) => `
            <div class="role-ref-card">
                <h4>
                    <span>${escapeHtml(r.name)}</span>
                    <span class="badge-status-pill badge-neutral">Rank ${Number(r.hierarchy_rank || 0)}</span>
                </h4>
                <p>${escapeHtml(r.description || 'Workspace role')}</p>
                <div class="cell-secondary">${Number(r.permissions_count || (r.permissions ? r.permissions.length : 0))} granted permissions</div>
            </div>
        `).join('');
    }

    function renderTeamMembersTable(members) {
        const body = document.getElementById('settingsTeamMembersBody');
        if (!body) return;
        if (members.length === 0) {
            body.innerHTML = '<tr><td colspan="5" class="table-empty">No workspace members found.</td></tr>';
            return;
        }

        const canManage = hasPermission('team.manage');
        body.innerHTML = members.map((m) => {
            const isSelf = state.user && Number(state.user.id) === Number(m.user_id);
            const statusClass = m.status === 'active' ? 'badge-success' : 'badge-warning';
            return `
                <tr>
                    <td>
                        <div class="cell-primary">${escapeHtml(m.name)} ${isSelf ? '(You)' : ''}</div>
                        <div class="cell-secondary">${escapeHtml(m.email)}</div>
                    </td>
                    <td><span class="badge-role">${escapeHtml(m.role_name)}</span></td>
                    <td><span class="badge-status-pill ${statusClass}">${escapeHtml(m.status)}</span></td>
                    <td>${escapeHtml(m.last_login_at ? formatDateTime(m.last_login_at) : 'Never')}</td>
                    <td class="text-right">
                        <button type="button" class="btn btn-outline btn-sm btn-open-bots" data-user-id="${Number(m.user_id)}">
                            ${canManage ? 'Manage Bots' : 'View Bots'}
                        </button>
                    </td>
                </tr>
            `;
        }).join('');

        body.querySelectorAll('.btn-open-bots').forEach((btn) => {
            btn.addEventListener('click', () => openBotAssignmentDialog(Number(btn.dataset.userId)));
        });
    }

    async function openBotAssignmentDialog(targetUserId) {
        const dialog = document.getElementById('dialogBotAssignment');
        const summaryEl = document.getElementById('botAssignMemberSummary');
        const listEl = document.getElementById('botAssignCheckboxes');
        const userIdInput = document.getElementById('botAssignUserId');
        const canManageChk = document.getElementById('botAssignCanManage');
        const canManageWrap = document.getElementById('botAssignCanManageWrap');
        const btnSave = document.getElementById('btnSaveBotAssignment');
        const errEl = document.getElementById('botAssignError');
        if (!dialog) return;

        const canManage = hasPermission('team.manage');
        if (errEl) errEl.textContent = '';
        if (userIdInput) userIdInput.value = String(targetUserId);
        if (listEl) listEl.innerHTML = '<span class="form-hint">Loading AI agents...</span>';
        if (btnSave) btnSave.hidden = !canManage;
        if (canManageWrap) canManageWrap.hidden = !canManage;

        dialog.showModal();

        try {
            const { res, data } = await apiFetch(`/api/team/members/bots.php?user_id=${encodeURIComponent(targetUserId)}`);
            if (!res.ok || !data || !data.success) {
                throw new Error((data && data.error) || 'Failed to load assigned bots.');
            }
            const m = data.member || {};
            if (summaryEl) summaryEl.textContent = `${m.name || 'Member'} (${m.role_name || ''}) — ${m.email || ''}`;

            const bots = Array.isArray(data.bots) ? data.bots : [];
            if (bots.length === 0) {
                listEl.innerHTML = '<span class="form-hint">No AI agents created in this workspace yet.</span>';
                return;
            }
            if (canManageChk) {
                canManageChk.checked = bots.some((b) => b.assigned && b.can_manage);
            }

            listEl.innerHTML = bots.map((b) => `
                <label class="inline-checkbox-row">
                    <input type="checkbox" class="bot-assign-item" value="${Number(b.bot_id)}" ${b.assigned ? 'checked' : ''} ${canManage ? '' : 'disabled'}>
                    <span><strong>${escapeHtml(b.name)}</strong> (${escapeHtml(b.type || 'Agent')} • ${escapeHtml(b.status || '')})</span>
                </label>
            `).join('');
        } catch (err) {
            if (errEl) errEl.textContent = err.message;
        }
    }

    function initTeamDialogs() {
        const dialog = document.getElementById('dialogBotAssignment');
        const btnClose = document.getElementById('btnCloseBotAssignDialog');
        const form = document.getElementById('formBotAssignment');
        const btnSave = document.getElementById('btnSaveBotAssignment');

        if (btnClose && dialog) {
            btnClose.addEventListener('click', () => dialog.close());
        }
        if (form) {
            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (!hasPermission('team.manage')) return;
                const userId = Number(document.getElementById('botAssignUserId').value || 0);
                const botIds = Array.from(document.querySelectorAll('#botAssignCheckboxes input.bot-assign-item:checked'))
                    .map((el) => Number(el.value))
                    .filter((n) => n > 0);
                const canManage = Boolean(document.getElementById('botAssignCanManage')?.checked);
                const errEl = document.getElementById('botAssignError');

                setButtonLoading(btnSave, true, 'Saving...');
                try {
                    const { res, data } = await apiFetch('/api/team/members/assign-bots.php', {
                        method: 'POST',
                        body: { user_id: userId, bot_ids: botIds, can_manage: canManage },
                    });
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to update bot assignments.');
                    }
                    showToast('AI agent access updated.', 'success');
                    dialog.close();
                } catch (err) {
                    if (errEl) errEl.textContent = err.message;
                } finally {
                    setButtonLoading(btnSave, false);
                }
            });
        }
    }

    /* ==========================================================================
       MODULE 5: SECURITY — SESSIONS, LOGIN HISTORY, SECURITY EVENTS
       ========================================================================== */
    async function loadSessions() {
        const body = document.getElementById('sessionsTableBody');
        if (!body) return;
        try {
            const { res, data } = await apiFetch('/api/settings/security/sessions.php');
            if (!res.ok || !data || !data.success) {
                throw new Error((data && data.error) || 'Failed to load sessions.');
            }
            const sessions = Array.isArray(data.sessions) ? data.sessions : [];
            if (sessions.length === 0) {
                body.innerHTML = '<tr><td colspan="5" class="table-empty">No tracked browser sessions recorded yet.</td></tr>';
                return;
            }
            body.innerHTML = sessions.map((s) => {
                const statusBadge = s.is_current
                    ? '<span class="badge-status-pill badge-success">Current Session</span>'
                    : s.is_revoked
                        ? '<span class="badge-status-pill badge-neutral">Revoked</span>'
                        : '<span class="badge-status-pill badge-info">Active</span>';
                const actionBtn = s.is_revoked
                    ? '<span class="cell-secondary">Ended</span>'
                    : `<button type="button" class="btn btn-soft-danger btn-sm btn-revoke-session" data-session-id="${Number(s.id)}" data-is-current="${s.is_current ? '1' : '0'}">${s.is_current ? 'Sign Out' : 'Revoke'}</button>`;

                return `
                    <tr>
                        <td>
                            <div class="cell-primary">${escapeHtml(s.device_label || 'Web Browser')}</div>
                            <div class="cell-secondary">${escapeHtml(s.user_agent || '')}</div>
                        </td>
                        <td>${escapeHtml(s.ip_address || '—')}</td>
                        <td>${statusBadge}</td>
                        <td>${escapeHtml(formatDateTime(s.last_active_at || s.created_at))}</td>
                        <td class="text-right">${actionBtn}</td>
                    </tr>
                `;
            }).join('');

            body.querySelectorAll('.btn-revoke-session').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    const sessionId = Number(btn.dataset.sessionId);
                    const isCurrent = btn.dataset.isCurrent === '1';
                    const confirmed = await openConfirmDialog({
                        title: isCurrent ? 'Sign Out Current Session?' : 'Revoke Browser Session?',
                        message: isCurrent
                            ? 'Revoking your current session will immediately sign you out on this browser.'
                            : 'This device will be signed out and required to authenticate again.',
                        confirmText: isCurrent ? 'Sign Out' : 'Revoke Session',
                        danger: true,
                    });
                    if (!confirmed) return;

                    const { res: revRes, data: revData } = await apiFetch('/api/settings/security/revoke-session.php', {
                        method: 'POST',
                        body: { session_id: sessionId },
                    });
                    if (!revRes.ok || !revData || !revData.success) {
                        showToast((revData && revData.error) || 'Failed to revoke session.', 'error');
                        return;
                    }
                    if (revData.logged_out_current) {
                        window.location.replace('/login/');
                        return;
                    }
                    showToast('Session revoked.', 'success');
                    loadSessions();
                });
            });
        } catch (err) {
            body.innerHTML = `<tr><td colspan="5" class="table-empty">${escapeHtml(err.message)}</td></tr>`;
        }
    }

    async function loadLoginHistory(page = 1) {
        const body = document.getElementById('loginHistoryBody');
        if (!body) return;
        try {
            const { res, data } = await apiFetch(`/api/settings/security/login-history.php?page=${page}&limit=10`);
            if (!res.ok || !data || !data.success) {
                throw new Error((data && data.error) || 'Failed to load login history.');
            }
            const rows = Array.isArray(data.history) ? data.history : [];
            if (rows.length === 0) {
                body.innerHTML = '<tr><td colspan="5" class="table-empty">No login history recorded yet.</td></tr>';
                renderPagination('loginHistoryPagination', null);
                return;
            }
            body.innerHTML = rows.map((h) => {
                const badgeClass = h.status === 'success' ? 'badge-success' : h.status === 'blocked' ? 'badge-danger' : 'badge-warning';
                return `
                    <tr>
                        <td>
                            <span class="badge-status-pill ${badgeClass}">${escapeHtml(h.status)}</span>
                            ${h.failure_reason ? `<div class="cell-secondary">${escapeHtml(h.failure_reason)}</div>` : ''}
                        </td>
                        <td>${escapeHtml(h.auth_method || 'password')}</td>
                        <td>${escapeHtml(h.device_label || 'Web Browser')}</td>
                        <td>${escapeHtml(h.ip_address || '—')}</td>
                        <td>${escapeHtml(formatDateTime(h.created_at))}</td>
                    </tr>
                `;
            }).join('');

            renderPagination('loginHistoryPagination', data.pagination, loadLoginHistory);
        } catch (err) {
            body.innerHTML = `<tr><td colspan="5" class="table-empty">${escapeHtml(err.message)}</td></tr>`;
        }
    }

    async function loadSecurityEvents(page = 1) {
        const body = document.getElementById('securityEventsBody');
        if (!body) return;
        const orgBtn = document.getElementById('btnSecScopeOrg');
        if (orgBtn) orgBtn.hidden = !hasPermission('activity.view');

        try {
            const { res, data } = await apiFetch(`/api/settings/security/events.php?scope=${encodeURIComponent(securityEventsScope)}&page=${page}&limit=10`);
            if (!res.ok || !data || !data.success) {
                throw new Error((data && data.error) || 'Failed to load security events.');
            }
            const events = Array.isArray(data.events) ? data.events : [];
            if (events.length === 0) {
                body.innerHTML = '<tr><td colspan="4" class="table-empty">No security events found for this scope.</td></tr>';
                renderPagination('securityEventsPagination', null);
                return;
            }
            body.innerHTML = events.map((ev) => `
                <tr>
                    <td>
                        <div class="cell-primary">${escapeHtml(ev.action)}</div>
                        ${ev.resource_type ? `<div class="cell-secondary">${escapeHtml(ev.resource_type)}</div>` : ''}
                    </td>
                    <td>${escapeHtml(ev.user_name || ev.user_email || 'Account User')}</td>
                    <td>${escapeHtml(ev.ip_address || '—')}</td>
                    <td>${escapeHtml(formatDateTime(ev.created_at))}</td>
                </tr>
            `).join('');

            renderPagination('securityEventsPagination', data.pagination, loadSecurityEvents);
        } catch (err) {
            body.innerHTML = `<tr><td colspan="4" class="table-empty">${escapeHtml(err.message)}</td></tr>`;
        }
    }

    async function loadSecuritySection() {
        await Promise.all([loadSessions(), loadLoginHistory(1), loadSecurityEvents(1)]);
    }

    function initSecurityEventsControls() {
        const btnPw = document.getElementById('btnQuickChangePassword');
        if (btnPw) btnPw.addEventListener('click', () => switchSection('password', true));

        const btnOther = document.getElementById('btnLogoutOtherSessions');
        if (btnOther) {
            btnOther.addEventListener('click', async () => {
                const ok = await openConfirmDialog({
                    title: 'Sign Out Other Sessions?',
                    message: 'All other active browser sessions will be signed out immediately. Your current browser remains active.',
                    confirmText: 'Sign Out Other Sessions',
                    danger: true,
                });
                if (!ok) return;
                const { res, data } = await apiFetch('/api/settings/security/revoke-sessions.php', {
                    method: 'POST',
                    body: { keep_current: true },
                });
                if (!res.ok || !data || !data.success) {
                    showToast((data && data.error) || 'Failed to revoke sessions.', 'error');
                    return;
                }
                showToast(data.message || 'Other sessions signed out.', 'success');
                loadSessions();
            });
        }

        const btnAll = document.getElementById('btnLogoutAllSessions');
        if (btnAll) {
            btnAll.addEventListener('click', async () => {
                const ok = await openConfirmDialog({
                    title: 'Sign Out Everywhere?',
                    message: 'This signs out every session including this browser and redirects to sign in.',
                    confirmText: 'Sign Out Everywhere',
                    danger: true,
                });
                if (!ok) return;
                const { res, data } = await apiFetch('/api/settings/security/revoke-sessions.php', {
                    method: 'POST',
                    body: { keep_current: false },
                });
                if (!res.ok || !data || !data.success) {
                    showToast((data && data.error) || 'Failed to revoke sessions.', 'error');
                    return;
                }
                window.location.replace('/login/');
            });
        }

        document.querySelectorAll('#securityEventsScopeGroup button[data-sec-scope]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const scope = btn.dataset.secScope;
                if (scope === 'organization' && !hasPermission('activity.view')) return;
                securityEventsScope = scope;
                document.querySelectorAll('#securityEventsScopeGroup button').forEach((b) => b.classList.toggle('active', b === btn));
                loadSecurityEvents(1);
            });
        });
    }

    /* ==========================================================================
       MODULE 6: DATA EXPORT & NON-DESTRUCTIVE ACCOUNT DELETION
       ========================================================================== */
    const PERSONAL_EXPORT_SECTIONS = [
        { id: 'profile', label: 'Profile' },
        { id: 'notification_preferences', label: 'Notifications' },
        { id: 'login_history', label: 'Login History' },
        { id: 'sessions', label: 'Sessions' },
        { id: 'activity', label: 'Activity' },
    ];
    const WORKSPACE_EXPORT_SECTIONS = [
        { id: 'organization', label: 'Organization' },
        { id: 'team', label: 'Team' },
        { id: 'agents', label: 'AI Agents' },
        { id: 'contacts', label: 'Contacts' },
        { id: 'leads', label: 'Leads' },
        { id: 'activity', label: 'Activity Logs' },
    ];

    function renderExportSectionOptions(scope) {
        const list = scope === 'workspace' ? WORKSPACE_EXPORT_SECTIONS : PERSONAL_EXPORT_SECTIONS;
        const container = document.getElementById('exportSectionsChecklist');
        const hint = document.getElementById('exportScopeHint');
        if (hint) {
            hint.textContent = scope === 'workspace'
                ? 'Includes sanitized organization settings, team directory, agents, contacts, leads, and customer activity logs.'
                : 'Includes your sanitized profile, notification preferences, login history, sessions, and activity.';
        }
        if (!container) return;
        container.innerHTML = list.map((s) => `
            <label class="checkbox-pill">
                <input type="checkbox" name="export_section" value="${escapeHtml(s.id)}" checked>
                <span>${escapeHtml(s.label)}</span>
            </label>
        `).join('');
    }

    async function loadExports() {
        const body = document.getElementById('exportsTableBody');
        if (!body) return;
        try {
            const { res, data } = await apiFetch('/api/settings/privacy/exports.php');
            if (!res.ok || !data || !data.success) {
                throw new Error((data && data.error) || 'Failed to load data exports.');
            }
            const optWs = document.getElementById('optExportWorkspace');
            if (optWs) optWs.hidden = !data.can_export_workspace;

            const rows = Array.isArray(data.exports) ? data.exports : [];
            if (rows.length === 0) {
                body.innerHTML = '<tr><td colspan="5" class="table-empty">No data export bundles generated yet.</td></tr>';
                return;
            }

            body.innerHTML = rows.map((ex) => {
                const badgeClass = ex.status === 'completed' ? 'badge-success' : ex.status === 'expired' ? 'badge-neutral' : 'badge-warning';
                const actionHtml = ex.status === 'completed' && ex.download_url
                    ? `<button type="button" class="btn btn-outline btn-sm btn-download-export" data-export-id="${Number(ex.id)}">Download JSON</button>`
                    : `<span class="cell-secondary">${escapeHtml(ex.status)}</span>`;

                return `
                    <tr>
                        <td>
                            <div class="cell-primary">${escapeHtml(ex.scope)}</div>
                            <div class="cell-secondary">${escapeHtml((ex.include_sections || []).join(', '))}</div>
                        </td>
                        <td><span class="badge-status-pill ${badgeClass}">${escapeHtml(ex.status)}</span></td>
                        <td>${escapeHtml(formatBytes(ex.file_size_bytes))}</td>
                        <td>${escapeHtml(formatDateTime(ex.expires_at))}</td>
                        <td class="text-right">${actionHtml}</td>
                    </tr>
                `;
            }).join('');

            body.querySelectorAll('.btn-download-export').forEach((btn) => {
                btn.addEventListener('click', () => downloadExportBundle(Number(btn.dataset.exportId), btn));
            });
        } catch (err) {
            body.innerHTML = `<tr><td colspan="5" class="table-empty">${escapeHtml(err.message)}</td></tr>`;
        }
    }

    async function downloadExportBundle(exportId, btn) {
        if (btn) btn.disabled = true;
        try {
            const res = await fetch(`/api/settings/privacy/download-export.php?id=${encodeURIComponent(exportId)}`, {
                method: 'GET',
                credentials: 'same-origin',
            });
            if (!res.ok) {
                const errJson = await res.json().catch(() => null);
                throw new Error((errJson && errJson.error) || `Download failed (${res.status}).`);
            }
            const blob = await res.blob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `monkitx_export_${exportId}.json`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
            showToast('Export archive downloaded.', 'success');
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    async function loadDeletionRequests() {
        const body = document.getElementById('deletionRequestsBody');
        if (!body) return;
        const optDelWs = document.getElementById('optDeleteWorkspace');
        if (optDelWs) {
            const isOwner = state.roleName.toLowerCase() === 'owner' || state.roleId === 1;
            optDelWs.hidden = !isOwner;
        }

        try {
            const { res, data } = await apiFetch('/api/settings/privacy/deletion-request.php');
            if (!res.ok || !data || !data.success) {
                throw new Error((data && data.error) || 'Failed to load deletion requests.');
            }
            const reqs = Array.isArray(data.requests) ? data.requests : [];
            if (reqs.length === 0) {
                body.innerHTML = '<tr><td colspan="5" class="table-empty">No pending or historical deletion requests.</td></tr>';
                return;
            }
            body.innerHTML = reqs.map((r) => {
                const statusKey = String(r.status || '').toLowerCase();
                const canCancel = statusKey === 'pending' || statusKey === 'under_review';
                const statusMap = {
                    pending: { label: 'Pending', cls: 'badge-warning' },
                    under_review: { label: 'Under Review', cls: 'badge-info' },
                    approved: { label: 'Approved', cls: 'badge-success' },
                    rejected: { label: 'Rejected', cls: 'badge-danger' },
                    cancelled: { label: 'Cancelled', cls: 'badge-neutral' },
                };
                const statusMeta = statusMap[statusKey] || { label: r.status || 'Unknown', cls: 'badge-neutral' };
                const reviewNotesHtml = r.review_notes
                    ? `<div class="cell-secondary" style="margin-top:4px;"><strong>Admin review:</strong> ${escapeHtml(r.review_notes)}</div>`
                    : '';
                return `
                    <tr>
                        <td>
                            <div class="cell-primary">${escapeHtml(r.scope)}</div>
                            <div class="cell-secondary">${escapeHtml(r.requester_email || '')}</div>
                        </td>
                        <td><span class="badge-status-pill ${statusMeta.cls}">${escapeHtml(statusMeta.label)}</span></td>
                        <td>${escapeHtml(formatDateTime(r.cooling_off_ends_at))}</td>
                        <td>
                            <div>${escapeHtml(r.reason || '—')}</div>
                            ${reviewNotesHtml}
                        </td>
                        <td class="text-right">
                            ${canCancel
                                ? `<button type="button" class="btn btn-outline btn-sm btn-cancel-deletion" data-req-id="${Number(r.id)}">Cancel Request</button>`
                                : `<span class="cell-secondary">${escapeHtml(statusMeta.label)}</span>`}
                        </td>
                    </tr>
                `;
            }).join('');

            body.querySelectorAll('.btn-cancel-deletion').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    const reqId = Number(btn.dataset.reqId);
                    const ok = await openConfirmDialog({
                        title: 'Cancel Deletion Request?',
                        message: 'Withdraw this queued deletion request cleanly?',
                        confirmText: 'Withdraw Request',
                        danger: false,
                    });
                    if (!ok) return;
                    const { res: cRes, data: cData } = await apiFetch('/api/settings/privacy/cancel-deletion.php', {
                        method: 'POST',
                        body: { request_id: reqId },
                    });
                    if (!cRes.ok || !cData || !cData.success) {
                        showToast((cData && cData.error) || 'Failed to cancel deletion request.', 'error');
                        return;
                    }
                    showToast('Deletion request cancelled.', 'success');
                    loadDeletionRequests();
                    window.dispatchEvent(new CustomEvent('notifications:refresh'));
                });
            });
        } catch (err) {
            body.innerHTML = `<tr><td colspan="5" class="table-empty">${escapeHtml(err.message)}</td></tr>`;
        }
    }

    async function loadPrivacySection() {
        await Promise.all([loadExports(), loadDeletionRequests()]);
    }

    function initPrivacyControls() {
        renderExportSectionOptions('personal');

        const scopeSelect = document.getElementById('exportScopeSelect');
        if (scopeSelect) {
            scopeSelect.addEventListener('change', () => renderExportSectionOptions(scopeSelect.value));
        }

        const formExport = document.getElementById('formExportData');
        const btnGen = document.getElementById('btnGenerateExport');
        if (formExport) {
            formExport.addEventListener('submit', async (e) => {
                e.preventDefault();
                const scope = scopeSelect ? scopeSelect.value : 'personal';
                const sections = Array.from(document.querySelectorAll('#exportSectionsChecklist input[name="export_section"]:checked'))
                    .map((el) => el.value);

                setButtonLoading(btnGen, true, 'Generating...');
                try {
                    const { res, data } = await apiFetch('/api/settings/privacy/exports.php', {
                        method: 'POST',
                        body: { scope, sections },
                    });
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to generate export.');
                    }
                    showToast(data.message || 'Export ready for download.', 'success');
                    showInlineStatus('exportStatusMsg', 'Export created', true);
                    loadExports();
                } catch (err) {
                    showToast(err.message, 'error');
                    showInlineStatus('exportStatusMsg', err.message, false);
                } finally {
                    setButtonLoading(btnGen, false);
                }
            });
        }

        const delDialog = document.getElementById('dialogDeleteRequest');
        const btnOpenDel = document.getElementById('btnOpenDeleteAccountModal');
        const btnCancelDel = document.getElementById('btnCancelDeleteDialog');
        const formDel = document.getElementById('formDeleteRequestDialog');
        const btnSubmitDel = document.getElementById('btnSubmitDeleteRequest');

        if (btnOpenDel && delDialog) {
            btnOpenDel.addEventListener('click', () => {
                if (formDel) formDel.reset();
                const err = document.getElementById('deleteDialogError');
                if (err) err.textContent = '';
                delDialog.showModal();
            });
        }
        if (btnCancelDel && delDialog) {
            btnCancelDel.addEventListener('click', () => {
                if (formDel) formDel.reset();
                delDialog.close();
            });
        }
        if (formDel) {
            formDel.addEventListener('submit', async (e) => {
                e.preventDefault();
                const errEl = document.getElementById('deleteDialogError');
                const scope = document.getElementById('deleteScopeSelect').value;
                const reason = (document.getElementById('deleteReasonInput').value || '').trim();
                const confirmation = (document.getElementById('deleteConfirmPhrase').value || '').trim();
                const pwEl = document.getElementById('deleteCurrentPassword');
                const currentPassword = pwEl.value || '';

                if (confirmation !== 'DELETE' || !currentPassword) {
                    if (errEl) errEl.textContent = 'Type DELETE exactly and provide your current password.';
                    return;
                }

                setButtonLoading(btnSubmitDel, true, 'Submitting...');
                try {
                    const { res, data } = await apiFetch('/api/settings/privacy/deletion-request.php', {
                        method: 'POST',
                        body: { scope, confirmation, current_password: currentPassword, reason: reason || null },
                    });
                    pwEl.value = '';
                    if (!res.ok || !data || !data.success) {
                        throw new Error((data && data.error) || 'Failed to record deletion request.');
                    }
                    delDialog.close();
                    formDel.reset();
                    showToast(data.message || 'Deletion request queued.', 'warning');
                    loadDeletionRequests();
                    window.dispatchEvent(new CustomEvent('notifications:refresh'));
                } catch (err) {
                    pwEl.value = '';
                    if (errEl) errEl.textContent = err.message;
                } finally {
                    setButtonLoading(btnSubmitDel, false);
                }
            });
        }
    }

    /* ==========================================================================
       MODULE 7: CUSTOMER ACTIVITY LOGS
       ========================================================================== */
    async function populateActivityActorFilter() {
        const wrap = document.getElementById('actFilterActorWrap');
        const select = document.getElementById('actFilterActor');
        if (!select || !wrap) return;
        if (!hasPermission('team.view')) {
            wrap.hidden = true;
            return;
        }
        wrap.hidden = false;
        try {
            const { res, data } = await apiFetch('/api/team/members.php');
            if (res.ok && data && data.success && Array.isArray(data.members)) {
                select.innerHTML = '<option value="0">All Members</option>' +
                    data.members.map((m) => `<option value="${Number(m.user_id)}">${escapeHtml(m.name)} (${escapeHtml(m.email)})</option>`).join('');
            }
        } catch (_) {}
    }

    async function loadActivityLogs(page = 1) {
        const noView = document.getElementById('activityNoViewNotice');
        const wrap = document.getElementById('activityBodyWrap');
        const body = document.getElementById('activityLogsBody');

        if (!hasPermission('activity.view')) {
            if (noView) noView.hidden = false;
            if (wrap) wrap.hidden = true;
            return;
        }
        if (noView) noView.hidden = true;
        if (wrap) wrap.hidden = false;

        activityState.page = page;
        const params = new URLSearchParams({
            page: String(page),
            limit: String(activityState.limit),
            category: document.getElementById('actFilterCategory')?.value || 'all',
        });

        const actionVal = (document.getElementById('actFilterAction')?.value || '').trim();
        const actorVal = Number(document.getElementById('actFilterActor')?.value || 0);
        const fromVal = (document.getElementById('actFilterFrom')?.value || '').trim();
        const toVal = (document.getElementById('actFilterTo')?.value || '').trim();
        const searchVal = (document.getElementById('actFilterSearch')?.value || '').trim();

        if (actionVal) params.set('action', actionVal);
        if (actorVal > 0) params.set('user_id', String(actorVal));
        if (fromVal) params.set('date_from', fromVal);
        if (toVal) params.set('date_to', toVal);
        if (searchVal) params.set('search', searchVal);

        try {
            const { res, data } = await apiFetch(`/api/settings/activity/index.php?${params.toString()}`);
            if (!res.ok || !data || !data.success) {
                throw new Error((data && data.error) || 'Failed to load activity logs.');
            }

            // Populate distinct actions dropdown cleanly (preserving current selection)
            const actionSelect = document.getElementById('actFilterAction');
            if (actionSelect && Array.isArray(data.distinct_actions)) {
                const prev = actionSelect.value;
                actionSelect.innerHTML = '<option value="">All Actions</option>' +
                    data.distinct_actions.map((a) => `<option value="${escapeHtml(a)}">${escapeHtml(a)}</option>`).join('');
                if (prev && data.distinct_actions.includes(prev)) {
                    actionSelect.value = prev;
                }
            }

            const logs = Array.isArray(data.logs) ? data.logs : [];
            if (!body) return;
            if (logs.length === 0) {
                body.innerHTML = '<tr><td colspan="6" class="table-empty">No activity logs matched your filter criteria.</td></tr>';
                renderPagination('activityPagination', null);
                return;
            }

            body.innerHTML = logs.map((row, idx) => `
                <tr>
                    <td>${escapeHtml(formatDateTime(row.created_at))}</td>
                    <td>
                        <div class="cell-primary">${escapeHtml(row.actor_name || 'System')}</div>
                        ${row.actor_email ? `<div class="cell-secondary">${escapeHtml(row.actor_email)}</div>` : ''}
                    </td>
                    <td><span class="badge-status-pill badge-info">${escapeHtml(row.category || 'general')}</span></td>
                    <td><code>${escapeHtml(row.action)}</code></td>
                    <td>${escapeHtml(row.resource_type ? `${row.resource_type}${row.resource_id ? ' #' + row.resource_id : ''}` : '—')}</td>
                    <td class="text-right">
                        <button type="button" class="btn btn-outline btn-sm btn-inspect-meta" data-log-idx="${idx}">Inspect</button>
                    </td>
                </tr>
            `).join('');

            body.querySelectorAll('.btn-inspect-meta').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const item = logs[Number(btn.dataset.logIdx)];
                    const dlg = document.getElementById('dialogMetadataViewer');
                    const pre = document.getElementById('metadataDialogContent');
                    if (pre && item) {
                        pre.textContent = JSON.stringify({
                            id: item.id,
                            category: item.category,
                            action: item.action,
                            actor: item.actor_email || item.actor_name,
                            ip_address: item.ip_address,
                            created_at: item.created_at,
                            metadata: item.metadata || {},
                        }, null, 2);
                    }
                    if (dlg) dlg.showModal();
                });
            });

            renderPagination('activityPagination', data.pagination, loadActivityLogs);
        } catch (err) {
            if (body) body.innerHTML = `<tr><td colspan="6" class="table-empty">${escapeHtml(err.message)}</td></tr>`;
        }
    }

    async function loadActivitySection() {
        await populateActivityActorFilter();
        await loadActivityLogs(1);
    }

    function initActivityControls() {
        const form = document.getElementById('formActivityFilters');
        const btnReset = document.getElementById('btnResetActivityFilters');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                loadActivityLogs(1);
            });
        }
        if (btnReset && form) {
            btnReset.addEventListener('click', () => {
                form.reset();
                loadActivityLogs(1);
            });
        }
    }

    state.modules = {
        init() {
            initTeamDialogs();
            initSecurityEventsControls();
            initPrivacyControls();
            initActivityControls();
        },
        loadTeam: loadTeamSection,
        loadSecurity: loadSecuritySection,
        loadPrivacy: loadPrivacySection,
        loadActivity: loadActivitySection,
    };
})();
