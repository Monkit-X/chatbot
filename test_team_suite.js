/**
 * Comprehensive Team Management & RBAC Module Test Suite
 */
const http = require('http');

const BASE_URL = 'http://localhost:8080';

let cookiesTenant1 = '';
let cookiesTenant2 = '';
let cookiesViewer = '';

function request(urlPath, method = 'GET', data = null, cookies = '') {
    return new Promise((resolve, reject) => {
        const url = new URL(urlPath, BASE_URL);
        const headers = {
            'Accept': 'application/json'
        };

        if (cookies) {
            headers['Cookie'] = cookies;
        }

        let body = null;
        if (data !== null) {
            if (typeof data === 'object') {
                body = JSON.stringify(data);
                headers['Content-Type'] = 'application/json';
            } else {
                body = String(data);
            }
            headers['Content-Length'] = Buffer.byteLength(body);
        }

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search,
            method: method,
            headers: headers
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try {
                    json = JSON.parse(resBody);
                } catch (e) {}

                const setCookie = res.headers['set-cookie'];
                resolve({
                    status: res.statusCode,
                    headers: res.headers,
                    setCookie: setCookie ? setCookie.map(c => c.split(';')[0]).join('; ') : '',
                    body: resBody,
                    json: json
                });
            });
        });

        req.on('error', reject);
        if (body) req.write(body);
        req.end();
    });
}

function formLogin(email, password) {
    return new Promise((resolve, reject) => {
        const url = new URL('/api/auth/login.php', BASE_URL);
        const postData = JSON.stringify({ email, password });

        const req = http.request({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname,
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Content-Length': Buffer.byteLength(postData)
            }
        }, (res) => {
            let resBody = '';
            res.on('data', chunk => { resBody += chunk; });
            res.on('end', () => {
                let json = null;
                try { json = JSON.parse(resBody); } catch (e) {}
                const setCookie = res.headers['set-cookie'];
                resolve({
                    status: res.statusCode,
                    json: json,
                    cookies: setCookie ? setCookie.map(c => c.split(';')[0]).join('; ') : ''
                });
            });
        });

        req.on('error', reject);
        req.write(postData);
        req.end();
    });
}

async function runTests() {
    console.log('====================================================');
    console.log('TEAM MANAGEMENT & RBAC - COMPREHENSIVE TEST SUITE');
    console.log('====================================================\n');

    let passed = 0;
    let failed = 0;

    function assert(condition, message) {
        if (condition) {
            console.log(`[PASS] ${message}`);
            passed++;
        } else {
            console.error(`[FAIL] ${message}`);
            failed++;
        }
    }

    try {
        // Step 1: Authentication
        console.log('--- Step 1: Authentication ---');
        const loginT1 = await formLogin('taruun93@gmail.com', 'Password123!');
        assert(loginT1.status === 200 && loginT1.json && loginT1.json.success, 'Tenant 1 (Monk IT X Owner) Login');
        cookiesTenant1 = loginT1.cookies;

        const loginT2 = await formLogin('acme_admin@example.com', 'Password123!');
        assert(loginT2.status === 200 && loginT2.json && loginT2.json.success, 'Tenant 2 (Acme Corp Owner) Login');
        cookiesTenant2 = loginT2.cookies;

        const loginViewer = await formLogin('viewer@example.com', 'Password123!');
        assert(loginViewer.status === 200 && loginViewer.json && loginViewer.json.success, 'Tenant 1 Viewer Login');
        cookiesViewer = loginViewer.cookies;

        // Step 2: Team Overview API
        console.log('\n--- Step 2: Team Overview API ---');
        const overviewT1 = await request('/api/team/overview.php', 'GET', null, cookiesTenant1);
        assert(overviewT1.status === 200, 'Get Overview HTTP 200');
        assert(overviewT1.json && overviewT1.json.success, 'Overview success is true');
        assert(typeof overviewT1.json.overview.total_members === 'number', 'Contains total_members count');
        assert(typeof overviewT1.json.overview.active_members === 'number', 'Contains active_members count');
        assert(typeof overviewT1.json.overview.pending_invites === 'number', 'Contains pending_invites count');
        assert(Array.isArray(overviewT1.json.overview.role_breakdown), 'Contains role_breakdown array');

        // Step 3: Team Members Listing & Filters
        console.log('\n--- Step 3: Team Members Listing & Filters ---');
        const membersList = await request('/api/team/members.php', 'GET', null, cookiesTenant1);
        assert(membersList.status === 200, 'Get Members HTTP 200');
        assert(membersList.json && Array.isArray(membersList.json.members), 'Returns members array');
        assert(membersList.json.members.length >= 2, 'Tenant 1 has at least 2 members (Owner and Viewer)');

        const searchRes = await request('/api/team/members.php?search=taruun', 'GET', null, cookiesTenant1);
        assert(searchRes.json && searchRes.json.members.length === 1 && searchRes.json.members[0].email === 'taruun93@gmail.com', 'Search filter by name/email matches exact member');

        const roleFilterRes = await request('/api/team/members.php?role_id=5', 'GET', null, cookiesTenant1);
        assert(roleFilterRes.json && roleFilterRes.json.members.length >= 1 && roleFilterRes.json.members[0].role_name === 'Viewer', 'Role filter matches Viewer members');

        const statusFilterRes = await request('/api/team/members.php?status=active', 'GET', null, cookiesTenant1);
        assert(statusFilterRes.json && statusFilterRes.json.members.every(m => m.status === 'active'), 'Status filter matches active members only');

        // Step 4: Roles & Permissions API
        console.log('\n--- Step 4: Roles & Permissions API ---');
        const rolesRes = await request('/api/team/roles.php', 'GET', null, cookiesTenant1);
        assert(rolesRes.status === 200, 'Get Roles HTTP 200');
        assert(rolesRes.json && Array.isArray(rolesRes.json.roles), 'Returns roles list');
        assert(rolesRes.json.roles.length === 5, 'Contains 5 predefined roles (Owner, Admin, Manager, Agent, Viewer)');
        const ownerRole = rolesRes.json.roles.find(r => r.name === 'Owner');
        assert(ownerRole && ownerRole.permissions_count >= 25, 'Owner has full permissions set');

        // Step 5: Member Impact Assessment
        console.log('\n--- Step 5: Member Impact Assessment ---');
        const ownerImpact = await request('/api/team/members/impact.php?user_id=1', 'GET', null, cookiesTenant1);
        assert(ownerImpact.status === 200, 'Get Owner Impact HTTP 200');
        assert(ownerImpact.json && ownerImpact.json.impact && ownerImpact.json.impact.is_last_owner === true, 'Correctly identifies sole Owner');

        const viewerImpact = await request('/api/team/members/impact.php?user_id=3', 'GET', null, cookiesTenant1);
        assert(viewerImpact.status === 200, 'Get Viewer Impact HTTP 200');
        assert(viewerImpact.json && viewerImpact.json.impact && viewerImpact.json.impact.is_last_owner === false, 'Viewer is not sole Owner');

        // Step 6: Last Owner Protection & Self-Modification Checks
        console.log('\n--- Step 6: Last Owner Protection & RBAC Guards ---');
        const demoteOwner = await request('/api/team/members/update-role.php', 'POST', { user_id: 1, role_id: 4 }, cookiesTenant1);
        assert(demoteOwner.status === 400 && !demoteOwner.json.success, 'Demoting sole Owner rejected with HTTP 400');

        const deactivateOwner = await request('/api/team/members/update-status.php', 'POST', { user_id: 1, status: 'inactive' }, cookiesTenant1);
        assert(deactivateOwner.status === 400 && !deactivateOwner.json.success, 'Deactivating sole Owner rejected with HTTP 400');

        const removeOwner = await request('/api/team/members/remove.php', 'POST', { user_id: 1 }, cookiesTenant1);
        assert(removeOwner.status === 400 && !removeOwner.json.success, 'Removing sole Owner rejected with HTTP 400');

        // Step 7: Viewer Permission Enforcement (team.manage required)
        console.log('\n--- Step 7: Viewer Permission Enforcement ---');
        const viewerInvite = await request('/api/team/invite.php', 'POST', { email: 'fake@test.com', role_id: 4 }, cookiesViewer);
        assert(viewerInvite.status === 403, 'Viewer CANNOT invite members (HTTP 403)');

        const viewerUpdateRole = await request('/api/team/members/update-role.php', 'POST', { user_id: 3, role_id: 2 }, cookiesViewer);
        assert(viewerUpdateRole.status === 403, 'Viewer CANNOT update roles (HTTP 403)');

        const viewerRemove = await request('/api/team/members/remove.php', 'POST', { user_id: 1 }, cookiesViewer);
        assert(viewerRemove.status === 403, 'Viewer CANNOT remove members (HTTP 403)');

        // Step 8: Complete Invitation Lifecycle
        console.log('\n--- Step 8: Invitation Lifecycle & Token Acceptance ---');
        const invitePayload = { email: 'test.colleague.' + Date.now() + '@example.test', role_id: 4 };
        const inviteRes = await request('/api/team/invite.php', 'POST', invitePayload, cookiesTenant1);
        assert(inviteRes.status === 200 && inviteRes.json && inviteRes.json.success, 'Create Team Invitation HTTP 200');
        assert(inviteRes.json.invitation && inviteRes.json.invitation.manual_invite_token, 'Returns secure invite token');
        const inviteToken = inviteRes.json.invitation.manual_invite_token;
        const inviteId = inviteRes.json.invitation.invitation_id;

        // List Invitations
        const listInvites = await request('/api/team/invitations/', 'GET', null, cookiesTenant1);
        assert(listInvites.status === 200, 'Get Invitations HTTP 200');
        const foundInv = listInvites.json.invitations.find(i => i.invitation_id === inviteId);
        assert(foundInv && foundInv.status === 'pending', 'Newly created invitation found with status pending');

        // Verify Invite Token (Public API)
        const verifyRes = await request(`/api/auth/verify-invite.php?token=${encodeURIComponent(inviteToken)}`, 'GET');
        assert(verifyRes.status === 200 && verifyRes.json && verifyRes.json.success, 'Verify Invite Token HTTP 200');
        assert(verifyRes.json.invitation.organization_name === 'Monk IT X', 'Verified invitation matches organization name');
        assert(verifyRes.json.invitation.role_name === 'Agent', 'Verified invitation matches assigned role');

        // Resend Invitation
        const resendRes = await request('/api/team/invitations/resend.php', 'POST', { invitation_id: inviteId }, cookiesTenant1);
        assert(resendRes.status === 200 && resendRes.json && resendRes.json.success, 'Resend Invitation HTTP 200');
        const refreshedToken = resendRes.json.invitation.manual_invite_token;

        // Revoke Invitation
        const revokeRes = await request('/api/team/invitations/revoke.php', 'POST', { invitation_id: inviteId }, cookiesTenant1);
        assert(revokeRes.status === 200 && revokeRes.json && revokeRes.json.success, 'Revoke Invitation HTTP 200');

        // Verify Revoked Token is Invalid
        const verifyRevoked = await request(`/api/auth/verify-invite.php?token=${encodeURIComponent(refreshedToken)}`, 'GET');
        assert(verifyRevoked.status === 404 && !verifyRevoked.json.success, 'Revoked token rejected with HTTP 404');

        // Step 9: Accept Invitation & Create Account with User-Chosen Password
        console.log('\n--- Step 9: Accept Invitation & Create Member ---');
        const colleagueEmail = 'colleague.' + Date.now() + '@example.test';
        const freshInvite = await request('/api/team/invite.php', 'POST', { email: colleagueEmail, role_id: 3 }, cookiesTenant1);
        assert(freshInvite.status === 200 && freshInvite.json.success, 'Create fresh invitation for Manager');
        const validToken = freshInvite.json.invitation.manual_invite_token;

        const acceptRes = await request('/api/auth/accept-invite.php', 'POST', {
            token: validToken,
            name: 'Sarah Connor',
            password: 'SecureUserPassword123!'
        });
        assert(acceptRes.status === 200 && acceptRes.json && acceptRes.json.success, 'Accept Invitation with user-chosen password HTTP 200');
        const newUserId = acceptRes.json.user.user_id;

        // Login as newly registered team member
        const newMemberLogin = await formLogin(colleagueEmail, 'SecureUserPassword123!');
        assert(newMemberLogin.status === 200 && newMemberLogin.json && newMemberLogin.json.success, 'New member can sign in with chosen password');
        assert(newMemberLogin.json.role.name === 'Manager', 'New member is authenticated as Manager');

        // Step 10: Member Update & Removal
        console.log('\n--- Step 10: Member Role Update, Status Toggle, & Removal ---');
        const updateRoleRes = await request('/api/team/members/update-role.php', 'POST', { user_id: newUserId, role_id: 4 }, cookiesTenant1);
        assert(updateRoleRes.status === 200 && updateRoleRes.json && updateRoleRes.json.success, 'Update member role from Manager to Agent');

        const updateStatusRes = await request('/api/team/members/update-status.php', 'POST', { user_id: newUserId, status: 'inactive' }, cookiesTenant1);
        assert(updateStatusRes.status === 200 && updateStatusRes.json && updateStatusRes.json.success, 'Update member status to inactive');

        const updateStatusActive = await request('/api/team/members/update-status.php', 'POST', { user_id: newUserId, status: 'active' }, cookiesTenant1);
        assert(updateStatusActive.status === 200 && updateStatusActive.json && updateStatusActive.json.success, 'Update member status back to active');

        const removeMemberRes = await request('/api/team/members/remove.php', 'POST', { user_id: newUserId }, cookiesTenant1);
        assert(removeMemberRes.status === 200 && removeMemberRes.json && removeMemberRes.json.success, 'Remove member from organization');

        // Step 11: Multi-Tenant Security & Isolation Tests
        console.log('\n--- Step 11: Multi-Tenant Security & Isolation Tests ---');
        const unauthRes = await request('/api/team/overview.php', 'GET');
        assert(unauthRes.status === 401, 'Unauthenticated request rejected with HTTP 401');

        const t2Members = await request('/api/team/members.php', 'GET', null, cookiesTenant2);
        const hasT2Owner = t2Members.json && t2Members.json.members && t2Members.json.members.some(m => m.email === 'acme_admin@example.com');
        const hasNoT1Members = t2Members.json && t2Members.json.members && !t2Members.json.members.some(m => m.email === 'taruun93@gmail.com');
        assert(t2Members.status === 200 && hasT2Owner && hasNoT1Members, 'Tenant 2 can ONLY see their own members');

        const t2Email = 'acme.staff.' + Date.now() + '@example.test';
        const t2Invite = await request('/api/team/invite.php', 'POST', { email: t2Email, role_id: 4 }, cookiesTenant2);
        assert(t2Invite.status === 200 && t2Invite.json && t2Invite.json.success, 'Tenant 2 can invite own staff');
        const t2InviteId = t2Invite.json.invitation.invitation_id;

        const t1TryRevokeT2 = await request('/api/team/invitations/revoke.php', 'POST', { invitation_id: t2InviteId }, cookiesTenant1);
        assert(t1TryRevokeT2.status === 400 && !t1TryRevokeT2.json.success, 'Tenant 1 CANNOT revoke Tenant 2 invitation (cross-tenant rejected)');

        // Step 12: Regression Tests on Existing Modules
        console.log('\n--- Step 12: Regression Tests on Existing Modules ---');
        const agentsReg = await request('/api/agents/', 'GET', null, cookiesTenant1);
        assert(agentsReg.status === 200, 'AI Agents API regression check HTTP 200');

        const convReg = await request('/api/conversations/', 'GET', null, cookiesTenant1);
        assert(convReg.status === 200, 'Conversations API regression check HTTP 200');

        const leadsReg = await request('/api/leads/', 'GET', null, cookiesTenant1);
        assert(leadsReg.status === 200, 'Contacts & Leads API regression check HTTP 200');

        const channelsReg = await request('/api/channels/', 'GET', null, cookiesTenant1);
        assert(channelsReg.status === 200, 'Channels API regression check HTTP 200');

        const webhooksReg = await request('/api/integrations/webhooks/', 'GET', null, cookiesTenant1);
        assert(webhooksReg.status === 200, 'Integrations API regression check HTTP 200');

        const automationReg = await request('/api/automation/overview.php', 'GET', null, cookiesTenant1);
        assert(automationReg.status === 200, 'Automation API regression check HTTP 200');

        const analyticsReg = await request('/api/analytics/overview.php?range=30d', 'GET', null, cookiesTenant1);
        assert(analyticsReg.status === 200, 'Analytics API regression check HTTP 200');

        console.log('\n====================================================');
        console.log(`TEST RESULTS: ${passed} PASSED, ${failed} FAILED`);
        console.log('====================================================\n');

    } catch (err) {
        console.error('Fatal error during test execution:', err);
    }
}

runTests();
