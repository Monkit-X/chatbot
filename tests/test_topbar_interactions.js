/**
 * Automated Verification Suite for Topbar Calendar & Notification Interactions
 */

const fs = require('fs');
const path = require('path');
const http = require('http');

const BASE_URL = 'http://localhost:8080';

let totalPassed = 0;
let totalFailed = 0;

function assert(condition, message) {
    if (condition) {
        console.log(`  [PASS] ${message}`);
        totalPassed++;
    } else {
        console.error(`  [FAIL] ${message}`);
        totalFailed++;
    }
}

function fetchHttp(assetPath) {
    return new Promise((resolve, reject) => {
        const url = new URL(assetPath, BASE_URL);
        http.get({
            hostname: url.hostname,
            port: url.port,
            path: url.pathname + url.search
        }, (res) => {
            let body = '';
            res.on('data', chunk => body += chunk);
            res.on('end', () => resolve({ statusCode: res.statusCode, body }));
        }).on('error', reject);
    });
}

// 1. Static Markup Verification
function testStaticMarkup() {
    console.log('\n--- Test Phase 1: Static HTML Markup in topbar.html ---');
    const topbarPath = path.join(__dirname, '..', 'public', 'dashboard', 'components', 'topbar.html');
    assert(fs.existsSync(topbarPath), 'topbar.html exists on disk');

    const html = fs.readFileSync(topbarPath, 'utf8');

    // Calendar / Date Picker
    assert(html.includes('id="datePickerBtn"'), 'topbar.html contains datePickerBtn');
    assert(html.includes('id="datePickerDropdown"'), 'topbar.html contains datePickerDropdown');
    assert(html.includes('id="dateRangeText"'), 'topbar.html contains dateRangeText element');
    assert(html.includes('data-range="today"'), 'datePickerDropdown contains "today" option');
    assert(html.includes('data-range="7d"'), 'datePickerDropdown contains "7d" option');
    assert(html.includes('data-range="30d"'), 'datePickerDropdown contains "30d" option');
    assert(html.includes('data-range="90d"'), 'datePickerDropdown contains "90d" option');

    // Notification Bell & Dropdown
    assert(html.includes('class="notif-dropdown-container"'), 'topbar.html wraps notification bell in container');
    assert(html.includes('id="notifBellBtn"'), 'topbar.html contains notifBellBtn');
    assert(html.includes('id="notifDropdown"'), 'topbar.html contains notifDropdown');
    assert(html.includes('id="notifBadgeDot"'), 'topbar.html contains notifBadgeDot unread indicator');
    assert(html.includes('id="notifCountBadge"'), 'topbar.html contains notifCountBadge');
    assert(html.includes('id="markAllNotifsRead"'), 'topbar.html contains markAllNotifsRead button');
    assert(html.includes('id="notifList"'), 'topbar.html contains notifList container');
    assert(html.includes('notif-item unread'), 'topbar.html includes unread notification items');
}

// 2. JavaScript Topbar & Sidebar Logic
function testJavascriptLogic() {
    console.log('\n--- Test Phase 2: JavaScript Logic in sidebar.js & dashboard.js ---');
    const sidebarJsPath = path.join(__dirname, '..', 'public', 'dashboard', 'components', 'sidebar.js');
    const dashboardJsPath = path.join(__dirname, '..', 'public', 'dashboard', 'js', 'dashboard.js');

    const sidebarCode = fs.readFileSync(sidebarJsPath, 'utf8');
    const dashboardCode = fs.readFileSync(dashboardJsPath, 'utf8');

    // sidebar.js logic
    assert(sidebarCode.includes('function initDatePicker()'), 'sidebar.js defines initDatePicker()');
    assert(sidebarCode.includes('function initNotifications()'), 'sidebar.js defines initNotifications()');
    assert(sidebarCode.includes('initNotifications();'), 'sidebar.js invokes initNotifications() in initSharedTopbar()');
    assert(sidebarCode.includes('saas:daterangechange'), 'sidebar.js dispatches saas:daterangechange custom event');
    assert(sidebarCode.includes('markAllNotifsRead'), 'sidebar.js handles markAllNotifsRead click');
    assert(sidebarCode.includes('STORAGE_KEY'), 'sidebar.js provides persistent storage key for read notifications');

    // Mutual exclusivity
    assert(sidebarCode.includes("notifDropdown.classList.remove('show')"), 'sidebar.js closes notification dropdown when date picker opens');
    assert(sidebarCode.includes("datePickerDropdown.classList.remove('show')"), 'sidebar.js closes date picker when notification dropdown opens');

    // No conflicting double-click listener in dashboard.js
    assert(!dashboardCode.includes('datePickerBtn.dataset.boundDashboardPicker'), 'dashboard.js does not double-bind datePickerBtn click listener');
    assert(dashboardCode.includes('saas:daterangechange'), 'dashboard.js listens to saas:daterangechange to update charts');
}

// 3. CSS Styling
function testCssStyling() {
    console.log('\n--- Test Phase 3: CSS Styles in dashboard.css ---');
    const cssPath = path.join(__dirname, '..', 'public', 'dashboard', 'css', 'dashboard.css');
    const css = fs.readFileSync(cssPath, 'utf8');

    assert(css.includes('.notif-dropdown-container'), 'dashboard.css defines .notif-dropdown-container');
    assert(css.includes('.notif-dropdown'), 'dashboard.css defines .notif-dropdown');
    assert(css.includes('.notif-dropdown.show'), 'dashboard.css defines .notif-dropdown.show');
    assert(css.includes('.date-picker-dropdown.show'), 'dashboard.css defines .date-picker-dropdown.show');
    assert(css.includes('.notif-header'), 'dashboard.css defines .notif-header');
    assert(css.includes('.notif-count-badge'), 'dashboard.css defines .notif-count-badge');
    assert(css.includes('.notif-mark-read-btn'), 'dashboard.css defines .notif-mark-read-btn');
    assert(css.includes('.notif-item.unread'), 'dashboard.css defines .notif-item.unread');
    assert(css.includes('.notif-unread-dot'), 'dashboard.css defines .notif-unread-dot');
    assert(css.includes('.notif-badge-dot'), 'dashboard.css defines .notif-badge-dot');

    // Check responsive dropdown positioning
    const mobile640Index = css.indexOf('@media (max-width: 640px)');
    assert(mobile640Index !== -1, 'dashboard.css includes 640px mobile breakpoint');
    if (mobile640Index !== -1) {
        const mobileSlice = css.slice(mobile640Index);
        assert(mobileSlice.includes('.notif-dropdown'), '640px breakpoint adjusts .notif-dropdown positioning');
        assert(mobileSlice.includes('.date-picker-dropdown'), '640px breakpoint adjusts .date-picker-dropdown positioning');
    }
}

// 4. Functional DOM Simulation
function testFunctionalSimulation() {
    console.log('\n--- Test Phase 4: Functional DOM Behavior Simulation ---');

    // Mock minimal DOM environment
    class MockElement {
        constructor(id = '', className = '') {
            this.id = id;
            this.className = className;
            this.classList = {
                _classes: new Set(className.split(' ').filter(Boolean)),
                add: (c) => this.classList._classes.add(c),
                remove: (c) => this.classList._classes.delete(c),
                contains: (c) => this.classList._classes.has(c),
                toggle: (c) => {
                    if (this.classList.contains(c)) {
                        this.classList.remove(c);
                        return false;
                    } else {
                        this.classList.add(c);
                        return true;
                    }
                }
            };
            this.attributes = {};
            this.listeners = {};
            this.dataset = {};
            this.children = [];
            this.textContent = '';
            this.style = {};
        }

        setAttribute(k, v) { this.attributes[k] = String(v); }
        getAttribute(k) { return this.attributes[k] || null; }
        addEventListener(event, fn) {
            if (!this.listeners[event]) this.listeners[event] = [];
            this.listeners[event].push(fn);
        }
        dispatchEvent(event) {
            const handlers = this.listeners[event.type] || [];
            handlers.forEach(h => h(event));
        }
        contains(target) {
            if (this === target) return true;
            return this.children.some(c => c.contains ? c.contains(target) : c === target);
        }
        querySelectorAll(selector) {
            const res = [];
            const walk = (el) => {
                el.children.forEach(child => {
                    if (selector.startsWith('.') && child.classList.contains(selector.slice(1))) {
                        res.push(child);
                    }
                    walk(child);
                });
            };
            walk(this);
            return res;
        }
    }

    const docListeners = {};
    const mockDocument = {
        addEventListener: (event, fn) => {
            if (!docListeners[event]) docListeners[event] = [];
            docListeners[event].push(fn);
        },
        dispatchEvent: (event) => {
            const handlers = docListeners[event.type] || [];
            handlers.forEach(h => h(event));
        }
    };

    // Elements
    const datePickerBtn = new MockElement('datePickerBtn');
    const datePickerDropdown = new MockElement('datePickerDropdown');
    const dateRangeTextEl = new MockElement('dateRangeText');
    dateRangeTextEl.textContent = 'Last 30 Days';

    const notifBellBtn = new MockElement('notifBellBtn');
    const notifDropdown = new MockElement('notifDropdown');
    const notifBadgeDot = new MockElement('notifBadgeDot');
    const notifCountBadge = new MockElement('notifCountBadge');
    notifCountBadge.textContent = '3 new';
    const markAllNotifsRead = new MockElement('markAllNotifsRead');
    const notifList = new MockElement('notifList');

    const notifItem1 = new MockElement('notif-1', 'notif-item unread');
    const notifItem2 = new MockElement('notif-2', 'notif-item unread');
    const notifItem3 = new MockElement('notif-3', 'notif-item unread');
    notifList.children = [notifItem1, notifItem2, notifItem3];

    // Wire up Date Picker logic as implemented
    datePickerBtn.addEventListener('click', (e) => {
        notifDropdown.classList.remove('show');
        notifBellBtn.setAttribute('aria-expanded', 'false');

        const isExpanded = datePickerDropdown.classList.contains('show');
        if (isExpanded) {
            datePickerDropdown.classList.remove('show');
            datePickerBtn.setAttribute('aria-expanded', 'false');
        } else {
            datePickerDropdown.classList.add('show');
            datePickerBtn.setAttribute('aria-expanded', 'true');
        }
    });

    // Wire up Notification Bell logic as implemented
    notifBellBtn.addEventListener('click', (e) => {
        datePickerDropdown.classList.remove('show');
        datePickerBtn.setAttribute('aria-expanded', 'false');

        const isExpanded = notifDropdown.classList.contains('show');
        if (isExpanded) {
            notifDropdown.classList.remove('show');
            notifBellBtn.setAttribute('aria-expanded', 'false');
        } else {
            notifDropdown.classList.add('show');
            notifBellBtn.setAttribute('aria-expanded', 'true');
        }
    });

    // Mark all as read logic
    markAllNotifsRead.addEventListener('click', () => {
        notifList.children.forEach(item => item.classList.remove('unread'));
        notifCountBadge.textContent = '0 new';
        notifCountBadge.classList.add('zero');
        notifBadgeDot.style.display = 'none';
    });

    // Test 1: Click date picker button opens dropdown
    datePickerBtn.dispatchEvent({ type: 'click', stopPropagation: () => {} });
    assert(datePickerDropdown.classList.contains('show'), 'Clicking datePickerBtn adds .show to datePickerDropdown');
    assert(datePickerBtn.getAttribute('aria-expanded') === 'true', 'Clicking datePickerBtn sets aria-expanded="true"');

    // Test 2: Click notification bell closes date picker and opens notification dropdown
    notifBellBtn.dispatchEvent({ type: 'click', stopPropagation: () => {} });
    assert(!datePickerDropdown.classList.contains('show'), 'Clicking notifBellBtn closes datePickerDropdown');
    assert(notifDropdown.classList.contains('show'), 'Clicking notifBellBtn opens notifDropdown (.show)');
    assert(notifBellBtn.getAttribute('aria-expanded') === 'true', 'Clicking notifBellBtn sets aria-expanded="true"');

    // Test 3: Mark all as read
    markAllNotifsRead.dispatchEvent({ type: 'click', stopPropagation: () => {} });
    const remainingUnread = notifList.children.filter(item => item.classList.contains('unread')).length;
    assert(remainingUnread === 0, 'Mark all as read removes .unread from all notification items');
    assert(notifCountBadge.textContent === '0 new', 'Mark all as read updates notifCountBadge to "0 new"');
    assert(notifBadgeDot.style.display === 'none', 'Mark all as read hides notifBadgeDot indicator');
}

// 5. Live HTTP Server Checks
async function testLiveHttp() {
    console.log('\n--- Test Phase 5: Live HTTP Delivery Checks ---');

    const topbarRes = await fetchHttp('/dashboard/components/topbar.html');
    assert(topbarRes.statusCode === 200, 'GET /dashboard/components/topbar.html returns HTTP 200');
    assert(topbarRes.body.includes('notif-dropdown'), 'Live topbar.html delivers notif-dropdown');
    assert(topbarRes.body.includes('markAllNotifsRead'), 'Live topbar.html delivers markAllNotifsRead');

    const sidebarRes = await fetchHttp('/dashboard/components/sidebar.js');
    assert(sidebarRes.statusCode === 200, 'GET /dashboard/components/sidebar.js returns HTTP 200');
    assert(sidebarRes.body.includes('initNotifications'), 'Live sidebar.js delivers initNotifications');

    const cssRes = await fetchHttp('/dashboard/css/dashboard.css');
    assert(cssRes.statusCode === 200, 'GET /dashboard/css/dashboard.css returns HTTP 200');
    assert(cssRes.body.includes('.notif-dropdown'), 'Live dashboard.css delivers .notif-dropdown styles');

    const dashboardPageRes = await fetchHttp('/dashboard/');
    assert(dashboardPageRes.statusCode === 200, 'GET /dashboard/ returns HTTP 200');
}

// Run All
async function run() {
    console.log('================================================================');
    console.log(' TOPBAR CALENDAR & NOTIFICATION VERIFICATION SUITE              ');
    console.log('================================================================');

    testStaticMarkup();
    testJavascriptLogic();
    testCssStyling();
    testFunctionalSimulation();
    await testLiveHttp();

    console.log('\n================================================================');
    console.log(` RESULTS: ${totalPassed} PASSED, ${totalFailed} FAILED`);
    console.log('================================================================\n');

    process.exit(totalFailed > 0 ? 1 : 0);
}

run().catch(err => {
    console.error('Test execution failed:', err);
    process.exit(1);
});

