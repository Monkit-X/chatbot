/**
 * Automated Test Suite: Admin Dashboard Topbar Notification & Calendar Redesign
 * Validates:
 * 1. Topbar Calendar Date Picker element & dropdown options in admin-shell.js
 * 2. Topbar Global Search element in admin-shell.js
 * 3. Topbar Notification Bell, Badge Dot & Dropdown with "View more" & "Mark all as read"
 * 4. Web Audio API soft sound synthesizer (playAdminNotificationSound)
 * 5. CSS styling for search, date picker, notification dropdown & blank state
 * 6. Live API GET /api/admin/notifications/ with dynamic platform events
 * 7. Live API POST /api/admin/notifications/ (mark_read and mark_all_read)
 * 8. Blank state when unread_only=1 after marking all read
 * 9. Auth guard on /api/admin/notifications/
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

function loginAdmin(email, password) {
    return new Promise((resolve, reject) => {
        const postData = JSON.stringify({ email, password });
        const req = http.request({
            hostname: 'localhost',
            port: 8080,
            path: '/api/admin/auth/login.php',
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
                    reject(new Error(`Admin login failed for ${email}: ${body}`));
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
    console.log('--- Phase 1: Static Code Inspection of Admin Shell & Common CSS ---');

    const shellJsPath = path.join(__dirname, '../public/admin/components/admin-shell.js');
    const shellJs = fs.readFileSync(shellJsPath, 'utf8');

    assert(shellJs.includes('adminDatePickerBtn'), 'admin-shell.js: #adminDatePickerBtn element declared');
    assert(shellJs.includes('adminDatePickerDropdown'), 'admin-shell.js: #adminDatePickerDropdown menu declared');
    assert(shellJs.includes('adminDateRangeText'), 'admin-shell.js: #adminDateRangeText text label declared');
    assert(shellJs.includes('formatAdminDateRange'), 'admin-shell.js: formatAdminDateRange helper present');
    assert(shellJs.includes('initDatePicker'), 'admin-shell.js: initDatePicker logic present');

    assert(shellJs.includes('adminGlobalSearch'), 'admin-shell.js: #adminGlobalSearch search input declared');
    assert(shellJs.includes('adminNotifBellBtn'), 'admin-shell.js: #adminNotifBellBtn notification bell button present');
    assert(shellJs.includes('adminNotifBadgeDot'), 'admin-shell.js: #adminNotifBadgeDot unread badge dot present');
    assert(shellJs.includes('adminNotifDropdown'), 'admin-shell.js: #adminNotifDropdown dropdown container present');
    assert(shellJs.includes('adminNotifList'), 'admin-shell.js: #adminNotifList body container present');
    assert(shellJs.includes('btnAdminNotifViewMore'), 'admin-shell.js: #btnAdminNotifViewMore button present');
    assert(shellJs.includes('adminMarkAllNotifsRead'), 'admin-shell.js: #adminMarkAllNotifsRead button present');
    assert(shellJs.includes('playAdminNotificationSound'), 'admin-shell.js: playAdminNotificationSound audio synthesizer present');
    assert(shellJs.includes('renderEmptyState'), 'admin-shell.js: renderEmptyState handles blank-on-read');

    const commonCssPath = path.join(__dirname, '../public/admin/components/admin-common.css');
    const commonCss = fs.readFileSync(commonCssPath, 'utf8');

    assert(commonCss.includes('.admin-date-picker-btn'), 'admin-common.css: .admin-date-picker-btn defined');
    assert(commonCss.includes('.admin-date-picker-dropdown'), 'admin-common.css: .admin-date-picker-dropdown defined');
    assert(commonCss.includes('.admin-notif-bell-btn'), 'admin-common.css: .admin-notif-bell-btn defined');
    assert(commonCss.includes('.admin-notif-badge-dot'), 'admin-common.css: .admin-notif-badge-dot defined');
    assert(commonCss.includes('.admin-notif-dropdown'), 'admin-common.css: .admin-notif-dropdown defined');
    assert(commonCss.includes('.admin-notif-empty-state'), 'admin-common.css: .admin-notif-empty-state defined');
    assert(commonCss.includes('.admin-search-input'), 'admin-common.css: .admin-search-input defined');

    console.log('\n--- Phase 2: Live Backend API Verification ---');

    // Test unauthenticated access guard
    const unauthRes = await apiRequest('/api/admin/notifications/');
    assert(unauthRes.status === 401 || (unauthRes.data && unauthRes.data.authenticated === false) || unauthRes.status === 302, 'Unauthenticated access to /api/admin/notifications/ blocked');

    // Admin login
    const adminCookie = await loginAdmin('taruun93@gmail.com', 'Password123!');
    assert(Boolean(adminCookie), 'Admin authentication successful');

    // GET /api/admin/notifications/?limit=10
    const getRes = await apiRequest('/api/admin/notifications/?limit=10', 'GET', null, adminCookie);
    assert(getRes.status === 200, 'GET /api/admin/notifications/ returns 200 OK');
    assert(getRes.data.success === true, 'Response success is true');
    assert(typeof getRes.data.total_count === 'number', 'total_count is numeric');
    assert(getRes.data.total_count > 0, `total_count > 0 (found ${getRes.data.total_count} platform events)`);
    assert(Array.isArray(getRes.data.notifications), 'notifications is an array');
    assert(getRes.data.notifications.length > 0, `Returned ${getRes.data.notifications.length} notifications`);

    // Check notification structure
    const first = getRes.data.notifications[0];
    assert(Boolean(first.id), `Notification has id: "${first.id}"`);
    assert(Boolean(first.title), `Notification has title: "${first.title}"`);
    assert(Boolean(first.description), `Notification has description: "${first.description}"`);
    assert(Boolean(first.link), `Notification has link: "${first.link}"`);
    assert(Boolean(first.time_ago), `Notification has relative time: "${first.time_ago}"`);

    // Verify pagination offset
    const page2Res = await apiRequest('/api/admin/notifications/?limit=5&offset=5', 'GET', null, adminCookie);
    assert(page2Res.status === 200, 'Offset pagination query returns 200 OK');
    assert(Array.isArray(page2Res.data.notifications), 'Page 2 returned as array');

    // Test POST mark_all_read
    const markAllRes = await apiRequest('/api/admin/notifications/', 'POST', { action: 'mark_all_read' }, adminCookie);
    assert(markAllRes.status === 200, 'POST mark_all_read returns 200 OK');
    assert(markAllRes.data.success === true, 'mark_all_read returns success: true');

    // Verify unread_count is 0 after mark_all_read
    const afterReadRes = await apiRequest('/api/admin/notifications/?limit=5', 'GET', null, adminCookie);
    assert(afterReadRes.data.unread_count === 0, 'unread_count is 0 after mark_all_read');

    // Test unread_only=1: must return empty array (clean blank state)
    const unreadOnlyRes = await apiRequest('/api/admin/notifications/?unread_only=1&limit=5', 'GET', null, adminCookie);
    assert(unreadOnlyRes.status === 200, 'GET unread_only=1 returns 200 OK');
    assert(unreadOnlyRes.data.notifications.length === 0, 'unread_only=1 returns 0 notifications when read (blank state verified)');

    // Test POST mark_read for single item
    const markSingleRes = await apiRequest('/api/admin/notifications/', 'POST', { action: 'mark_read', id: first.id }, adminCookie);
    assert(markSingleRes.status === 200, 'POST mark_read returns 200 OK');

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

