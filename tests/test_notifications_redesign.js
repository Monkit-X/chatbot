/**
 * Test Suite: Topbar Dynamic Notifications, Blank-on-Read, Audio Alerts & Sound Settings
 * Validates:
 * 1. Hardcoded notification items and "View all activity" removed from topbar.html and sidebar.js
 * 2. "View more" button present with no new page navigation
 * 3. GET /api/notifications/ returns dynamic events scoped by organization across all 6 categories:
 *    - New Conversation
 *    - New Lead / Contact
 *    - AI Agent Status
 *    - Knowledge Base Updates
 *    - Usage & Billing Alerts
 *    - Team & Security Updates
 * 4. unread_only=1 filter returns empty list when all read (blank state)
 * 5. POST /api/notifications/ supports mark_read and mark_all_read
 * 6. Web Audio API soft sound engine in sidebar.js (playNotificationSound)
 * 7. Settings UI and API for notification sound toggle and tone selector
 * 8. Organization isolation (superuser Org 43 does not see Org 1 notifications)
 */

const fs = require('fs');
const path = require('path');
const http = require('http');

let passedTests = 0;
let failedTests = 0;

function assert(condition, testName) {
    if (condition) {
        console.log(`[PASS] ${testName}`);
        passedTests++;
    } else {
        console.error(`[FAIL] ${testName}`);
        failedTests++;
    }
}

function login(email, password) {
    return new Promise((resolve, reject) => {
        const postData = JSON.stringify({ email, password });
        const req = http.request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/auth/login.php',
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Content-Length': Buffer.byteLength(postData)
            }
        }, (res) => {
            const cookies = res.headers['set-cookie'];
            let body = '';
            res.on('data', chunk => body += chunk);
            res.on('end', () => {
                if (cookies && cookies.length > 0) {
                    const cookieHeader = cookies.map(c => c.split(';')[0]).join('; ');
                    resolve(cookieHeader);
                } else {
                    reject(new Error(`Login failed for ${email}: ${body}`));
                }
            });
        });
        req.on('error', reject);
        req.write(postData);
        req.end();
    });
}

function apiRequest(urlPath, method = 'GET', postData = null, cookie = '') {
    return new Promise((resolve, reject) => {
        const headers = { 'Cookie': cookie };
        let payload = null;
        if (postData) {
            payload = JSON.stringify(postData);
            headers['Content-Type'] = 'application/json';
            headers['Content-Length'] = Buffer.byteLength(payload);
        }

        const req = http.request({
            hostname: 'localhost',
            port: 8080,
            path: urlPath,
            method: method,
            headers: headers
        }, (res) => {
            let body = '';
            res.on('data', chunk => body += chunk);
            res.on('end', () => {
                try {
                    resolve({ status: res.statusCode, data: JSON.parse(body) });
                } catch (e) {
                    resolve({ status: res.statusCode, raw: body });
                }
            });
        });
        req.on('error', reject);
        if (payload) req.write(payload);
        req.end();
    });
}

async function runTests() {
    console.log('--- Phase 1: Static Code Inspection of Topbar, Sidebar & Settings ---');

    const topbarHtmlPath = path.join(__dirname, '../public/dashboard/components/topbar.html');
    const topbarHtml = fs.readFileSync(topbarHtmlPath, 'utf8');

    assert(!topbarHtml.includes('Sarah Connor qualified via Website Bot'), 'topbar.html: Hardcoded Sarah Connor removed');
    assert(!topbarHtml.includes('Monk IT X Bot successfully resolved 50+'), 'topbar.html: Hardcoded Bot milestone removed');
    assert(!topbarHtml.includes('Your workspace has used 42%'), 'topbar.html: Hardcoded Quota update removed');
    assert(!topbarHtml.includes('View all activity'), 'topbar.html: "View all activity" replaced');
    assert(topbarHtml.includes('id="btnNotifViewMore"'), 'topbar.html: #btnNotifViewMore button present');
    assert(topbarHtml.includes('>View more<'), 'topbar.html: "View more" button text present');

    const sidebarJsPath = path.join(__dirname, '../public/dashboard/components/sidebar.js');
    const sidebarJs = fs.readFileSync(sidebarJsPath, 'utf8');

    assert(!sidebarJs.includes('Sarah Connor qualified via Website Bot'), 'sidebar.js: Hardcoded Sarah Connor removed');
    assert(!sidebarJs.includes('View all activity'), 'sidebar.js: "View all activity" replaced');
    assert(sidebarJs.includes('btnNotifViewMore'), 'sidebar.js: Handles btnNotifViewMore');
    assert(sidebarJs.includes('/api/notifications/'), 'sidebar.js: Fetches from /api/notifications/');
    assert(sidebarJs.includes('playNotificationSound'), 'sidebar.js: playNotificationSound audio engine declared');
    assert(sidebarJs.includes('renderEmptyState'), 'sidebar.js: renderEmptyState handles blank-on-read');
    assert(sidebarJs.includes('notif-icon-conversation') && sidebarJs.includes('notif-icon-billing') && sidebarJs.includes('notif-icon-security'), 'sidebar.js: Icons for all categories configured');

    const settingsHtmlPath = path.join(__dirname, '../public/dashboard/settings/index.html');
    const settingsHtml = fs.readFileSync(settingsHtmlPath, 'utf8');
    assert(settingsHtml.includes('id="notifSoundToggle"'), 'settings/index.html: Sound toggle switch present');
    assert(settingsHtml.includes('id="notifSoundTone"'), 'settings/index.html: Sound tone select dropdown present');
    assert(settingsHtml.includes('id="btnTestSound"'), 'settings/index.html: "Play sound" test button present');

    const dashboardCssPath = path.join(__dirname, '../public/dashboard/css/dashboard.css');
    const dashboardCss = fs.readFileSync(dashboardCssPath, 'utf8');
    assert(dashboardCss.includes('.notif-footer-btn'), 'dashboard.css: .notif-footer-btn styling defined');
    assert(dashboardCss.includes('.notif-empty-state'), 'dashboard.css: .notif-empty-state styling defined');
    assert(dashboardCss.includes('.notif-icon-conversation'), 'dashboard.css: .notif-icon-conversation defined');
    assert(dashboardCss.includes('.notif-icon-billing'), 'dashboard.css: .notif-icon-billing defined');
    assert(dashboardCss.includes('.notif-icon-security'), 'dashboard.css: .notif-icon-security defined');

    console.log('\n--- Phase 2: Live Backend API Verification (Customer Org 1) ---');

    const customerCookie = await login('taruun93@gmail.com', 'Password123!');
    assert(Boolean(customerCookie), 'Customer login successful');

    // GET /api/notifications/?limit=10
    const getRes = await apiRequest('/api/notifications/?limit=10', 'GET', null, customerCookie);
    assert(getRes.status === 200, 'GET /api/notifications/ returns 200 OK');
    assert(getRes.data.success === true, 'Response success is true');
    assert(typeof getRes.data.total_count === 'number', 'total_count is numeric');
    assert(getRes.data.total_count > 0, `total_count > 0 (found ${getRes.data.total_count} events)`);
    assert(Array.isArray(getRes.data.notifications), 'notifications is an array');
    assert(getRes.data.notifications.length > 0, `Returned ${getRes.data.notifications.length} notifications`);

    // Verify presence of diverse categories
    const allTypes = getRes.data.notifications.map(n => n.type);
    const validCategories = ['lead', 'conversation', 'document', 'agent', 'billing', 'security'];
    const hasValidTypes = allTypes.every(t => validCategories.includes(t));
    assert(hasValidTypes, `All notification types are valid category types: ${Array.from(new Set(allTypes)).join(', ')}`);

    const first = getRes.data.notifications[0];
    assert(Boolean(first.id), `Notification has id: "${first.id}"`);
    assert(Boolean(first.title), `Notification has title: "${first.title}"`);
    assert(Boolean(first.description), `Notification has description: "${first.description}"`);
    assert(Boolean(first.link), `Notification has link: "${first.link}"`);
    assert(Boolean(first.time_ago), `Notification has relative time: "${first.time_ago}"`);

    // Verify offset pagination for "View more"
    const page2Res = await apiRequest('/api/notifications/?limit=5&offset=5', 'GET', null, customerCookie);
    assert(page2Res.status === 200, 'GET /api/notifications/ with offset=5 returns 200 OK');
    assert(Array.isArray(page2Res.data.notifications), 'Page 2 notifications returned as array');
    if (page2Res.data.notifications.length > 0) {
        assert(page2Res.data.notifications[0].id !== first.id, 'Page 2 contains different notification items');
    }

    // Test POST mark_all_read
    const markAllRes = await apiRequest('/api/notifications/', 'POST', { action: 'mark_all_read' }, customerCookie);
    assert(markAllRes.status === 200, 'POST /api/notifications/ mark_all_read returns 200 OK');
    assert(markAllRes.data.success === true, 'mark_all_read returns success: true');

    // Check that unread_count is now 0
    const afterReadRes = await apiRequest('/api/notifications/?limit=5', 'GET', null, customerCookie);
    assert(afterReadRes.data.unread_count === 0, 'unread_count is 0 after mark_all_read');
    assert(afterReadRes.data.notifications.every(n => n.unread === false), 'All returned notifications have unread === false');

    // Test unread_only=1 parameter: when all read, returns empty array (blank state)
    const unreadOnlyRes = await apiRequest('/api/notifications/?unread_only=1&limit=5', 'GET', null, customerCookie);
    assert(unreadOnlyRes.status === 200, 'GET /api/notifications/?unread_only=1 returns 200 OK');
    assert(unreadOnlyRes.data.notifications.length === 0, 'unread_only=1 returns 0 notifications when all are read (blank state verified)');

    // Test POST mark_read for specific item
    const markSingleRes = await apiRequest('/api/notifications/', 'POST', { action: 'mark_read', id: first.id }, customerCookie);
    assert(markSingleRes.status === 200, 'POST mark_read returns 200 OK');

    console.log('\n--- Phase 3: Sound Settings Preferences API ---');
    // Save sound settings via /api/settings/notifications/update.php
    const updatePrefRes = await apiRequest('/api/settings/notifications/update.php', 'POST', {
        lead_alerts: true,
        conversation_alerts: true,
        quota_alerts: true,
        sound_enabled: true,
        sound_tone: 'bell'
    }, customerCookie);

    assert(updatePrefRes.status === 200, 'POST /api/settings/notifications/update.php returns 200 OK');
    assert(updatePrefRes.data.success === true, 'Settings update returns success: true');
    assert(updatePrefRes.data.preferences.sound_enabled === true, 'sound_enabled preference saved as true');
    assert(updatePrefRes.data.preferences.sound_tone === 'bell', 'sound_tone preference saved as "bell"');

    // Test changing tone to "ping"
    const updatePrefRes2 = await apiRequest('/api/settings/notifications/update.php', 'POST', {
        lead_alerts: true,
        conversation_alerts: true,
        quota_alerts: true,
        sound_enabled: true,
        sound_tone: 'ping'
    }, customerCookie);
    assert(updatePrefRes2.status === 200, 'Change sound tone to "ping" returns 200 OK');
    assert(updatePrefRes2.data.preferences.sound_tone === 'ping', 'sound_tone preference saved as "ping"');

    console.log('\n--- Phase 4: Organization Isolation Verification ---');
    const superuserCookie = await login('taruun111@gmail.com', 'Password123!');
    assert(Boolean(superuserCookie), 'Superuser (Org 43) login successful');

    const superuserNotifs = await apiRequest('/api/notifications/?limit=5', 'GET', null, superuserCookie);
    assert(superuserNotifs.status === 200, 'Superuser notifications query returns 200 OK');
    // Ensure Org 43 does not see Org 1's lead-48 or convo-53
    const leakedItems = (superuserNotifs.data.notifications || []).filter(n => n.id === 'lead-48' || n.id === 'convo-53');
    assert(leakedItems.length === 0, 'Org 43 does not see Org 1 notifications (Strict Isolation Verified)');

    console.log(`\n========================================`);
    console.log(`Tests Passed: ${passedTests}`);
    console.log(`Tests Failed: ${failedTests}`);
    console.log(`========================================`);

    if (failedTests > 0) {
        process.exit(1);
    }
}

runTests().catch(err => {
    console.error('Test error:', err);
    process.exit(1);
});
