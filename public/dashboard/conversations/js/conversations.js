/**
 * Conversations Management Dashboard
 * WhatsApp Web-style 2-column inbox with on-demand Contact Profile Drawer,
 * viewport-clamped action menus, read/unread state, and soft deletion.
 */

let conversations = [];
let filteredConversations = [];
let selectedConversationId = null;
let currentConversation = null;
let activeFilter = 'all';
let activeChannel = 'all';
let activeSort = 'newest';
let searchQuery = '';
let teamMembers = [];

let composerMode = 'reply';
let isProfileDrawerOpen = false;
let drawerPreviousFocus = null;
let activeRowMenuConversationId = null;
let activeRowMenuTrigger = null;
let activeThreadMenuTrigger = null;
let assignDialogConversationId = null;
let renderedDrawerConversationId = null;
let isSubmittingNote = false;

const CONVERSATIONS_PAGE_LIMIT = 25;
let paginationState = {
    limit: CONVERSATIONS_PAGE_LIMIT,
    hasMore: false,
    nextCursor: null,
    total: 0,
    isLoading: false,
    isLoadingMore: false,
    lastError: null
};
let listAbortController = null;
let listRequestSeq = 0;
let searchDebounceTimer = null;
let canManageConversationsFlag = true;

async function initViewerPermissions() {
    try {
        if (typeof window.__getSaasSession === 'function') {
            const session = await window.__getSaasSession();
            const perms = Array.isArray(session?.permissions) ? session.permissions : [];
            canManageConversationsFlag = perms.includes('conversations.manage');
        }
    } catch (_) {}
    if (!canManageConversationsFlag) {
        const composerBar = document.querySelector('.conversation-sticky-bottom');
        if (composerBar) composerBar.style.display = 'none';
    }
}

document.addEventListener('DOMContentLoaded', async () => {
    initFilters();
    initMenusAndDrawer();
    await initViewerPermissions();
    await initSelfAvailabilityToggle();
    if (canManageConversationsFlag) {
        await loadTeamMembers();
    }
    await loadConversations();
});

async function initSelfAvailabilityToggle() {
    const btn = document.getElementById('btnSelfAvailabilityToggle');
    const dot = document.getElementById('selfAvailDot');
    const label = document.getElementById('selfAvailLabel');
    if (!btn || !dot || !label) return;

    let currentAvailable = true;
    let currentLoad = 0;
    let currentMax = 10;

    const renderToggle = () => {
        dot.style.background = currentAvailable ? '#10b981' : '#94a3b8';
        btn.style.borderColor = currentAvailable ? '#a7f3d0' : '#cbd5e1';
        btn.style.background = currentAvailable ? '#ecfdf5' : '#f8fafc';
        label.textContent = currentAvailable
            ? `Available (${currentLoad}/${currentMax})`
            : `Away (${currentLoad}/${currentMax})`;
        btn.setAttribute('aria-pressed', currentAvailable ? 'true' : 'false');
    };

    try {
        const sessData = typeof window.__getSaasSession === 'function'
            ? await window.__getSaasSession()
            : await fetch('/api/auth/session.php', { credentials: 'same-origin' }).then(r => r.json()).catch(() => null);
        const myId = Number(sessData?.user?.id || 0);
        const perms = Array.isArray(sessData?.permissions) ? sessData.permissions : [];
        if (!myId || (!perms.includes('conversations.manage') && !perms.includes('team.manage'))) {
            return;
        }

        const availRes = await fetch('/api/team/availability.php', { credentials: 'same-origin' });
        if (!availRes.ok) return;
        const availData = await availRes.json().catch(() => null);
        const members = Array.isArray(availData?.members) ? availData.members : [];
        const selfMember = members.find(m => Number(m.id) === myId);
        if (!selfMember) return;

        currentAvailable = selfMember.is_available !== false;
        currentLoad = Number(selfMember.active_human_chats || 0);
        currentMax = Number(selfMember.max_active_chats ?? 10);
        renderToggle();
        btn.style.display = 'inline-flex';

        btn.addEventListener('click', async () => {
            btn.disabled = true;
            try {
                const res = await fetch('/api/team/availability.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ user_id: myId, is_available: !currentAvailable })
                });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    throw new Error(data.error || 'Failed to update availability.');
                }
                currentAvailable = Boolean(data.is_available);
                currentLoad = Number(data.active_human_chats ?? currentLoad);
                currentMax = Number(data.max_active_chats ?? currentMax);
                renderToggle();
                await loadTeamMembers();
                if (window.showDashboardToast) {
                    window.showDashboardToast(`Availability set to ${currentAvailable ? 'Available' : 'Away'}.`, 'success');
                }
            } catch (err) {
                if (window.showDashboardToast) window.showDashboardToast(err.message || 'Error updating availability', 'error');
            } finally {
                btn.disabled = false;
            }
        });
    } catch (e) {
        console.error('Failed to initialize self availability toggle:', e);
    }
}

/* ==========================================================================
   Filter, Search, Menus & Drawer Initialization
   ========================================================================== */
function initFilters() {
    const pillButtons = document.querySelectorAll('.convo-pill');
    pillButtons.forEach(btn => {
        btn.addEventListener('click', () => {
            setActiveFilter(btn.getAttribute('data-filter') || 'all');
        });
    });

    const searchInput = document.getElementById('conversationSearch');
    if (searchInput) {
        searchInput.addEventListener('input', (e) => {
            searchQuery = e.target.value.trim().toLowerCase();
            if (searchDebounceTimer) {
                clearTimeout(searchDebounceTimer);
            }
            searchDebounceTimer = setTimeout(() => {
                resetConversationPagination();
                loadConversations(true, { skipThreadReload: true, keepSelectedOnFilter: true });
            }, 250);
        });
    }

    const channelSelect = document.getElementById('channelFilterSelect');
    if (channelSelect) {
        channelSelect.addEventListener('change', (e) => {
            activeChannel = e.target.value.toLowerCase();
            resetConversationPagination();
            loadConversations(true, { skipThreadReload: true, keepSelectedOnFilter: true });
        });
    }

    const loadMoreBtn = document.getElementById('loadMoreConversationsBtn');
    if (loadMoreBtn) {
        loadMoreBtn.addEventListener('click', () => {
            loadConversations(true, { append: true, skipThreadReload: true, keepSelectedOnFilter: true });
        });
    }
}

function resetConversationPagination() {
    paginationState.hasMore = false;
    paginationState.nextCursor = null;
    paginationState.total = 0;
    paginationState.lastError = null;
}

function setActiveFilter(filterName) {
    activeFilter = filterName || 'all';
    document.querySelectorAll('.convo-pill').forEach(btn => {
        const isMatch = (btn.getAttribute('data-filter') || 'all') === activeFilter;
        btn.classList.toggle('active', isMatch);
    });
    resetConversationPagination();
    loadConversations(true, { skipThreadReload: true, keepSelectedOnFilter: true });
}

function initMenusAndDrawer() {
    const headerBtn = document.getElementById('listHeaderMenuBtn');
    const headerMenu = document.getElementById('listHeaderMenu');
    const rowMenu = document.getElementById('convoRowActionMenu');
    const threadMenu = document.getElementById('threadHeaderActionMenu');
    const detailsSidebar = document.getElementById('conversationDetailsSidebar');
    const backdrop = document.getElementById('contactProfileBackdrop');
    const assignDialog = document.getElementById('convoAssignDialog');
    const assignForm = document.getElementById('convoAssignForm');
    const assignCloseBtn = document.getElementById('convoAssignCloseBtn');
    const assignCancelBtn = document.getElementById('convoAssignCancelBtn');

    if (headerBtn && headerMenu) {
        headerBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            closeRowActionMenu();
            const isOpen = !headerMenu.hidden;
            if (isOpen) {
                closeHeaderMenu();
            } else {
                headerMenu.hidden = false;
                headerBtn.setAttribute('aria-expanded', 'true');
                const firstItem = headerMenu.querySelector('.inbox-menu-item');
                if (firstItem) firstItem.focus();
            }
        });

        headerMenu.addEventListener('click', async (e) => {
            const item = e.target.closest('[data-header-action]');
            if (!item) return;
            const action = item.getAttribute('data-header-action') || '';
            closeHeaderMenu(true);

            if (action === 'refresh') {
                await loadConversations(true);
                if (window.showDashboardToast) window.showDashboardToast('Conversations refreshed.', 'success');
            } else if (action.startsWith('sort:')) {
                const sortVal = action.slice(5);
                await setSortOrder(sortVal);
            } else if (action.startsWith('filter:')) {
                setActiveFilter(action.slice(7));
            }
        });

        headerMenu.addEventListener('keydown', (e) => handleMenuKeyNavigation(e, headerMenu, () => closeHeaderMenu(true)));
    }

    if (rowMenu) {
        rowMenu.addEventListener('click', async (e) => {
            const item = e.target.closest('[data-row-action]');
            if (!item) return;
            const action = item.getAttribute('data-row-action');
            const targetId = Number(activeRowMenuConversationId);
            closeRowActionMenu();
            if (!targetId || !action) return;

            await handleRowMenuAction(action, targetId);
        });

        rowMenu.addEventListener('keydown', (e) => handleMenuKeyNavigation(e, rowMenu, () => closeRowActionMenu(true)));
    }

    if (threadMenu) {
        threadMenu.addEventListener('click', async (e) => {
            const item = e.target.closest('[data-thread-action]');
            if (!item) return;
            const action = item.getAttribute('data-thread-action');
            const targetId = Number(currentConversation ? currentConversation.id : selectedConversationId);
            closeThreadHeaderMenu();
            if (!targetId || !action) return;

            await handleThreadHeaderAction(action, targetId);
        });

        threadMenu.addEventListener('keydown', (e) => handleMenuKeyNavigation(e, threadMenu, () => closeThreadHeaderMenu(true)));
    }

    if (detailsSidebar) {
        detailsSidebar.addEventListener('submit', async (e) => {
            const form = e.target.closest('#drawerNoteForm');
            if (!form) return;
            e.preventDefault();
            await handleDrawerNoteSubmit();
        });

        detailsSidebar.addEventListener('keydown', async (e) => {
            const textarea = e.target.closest('#drawerNoteInput');
            if (!textarea) return;
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                e.preventDefault();
                await handleDrawerNoteSubmit();
            }
        });
    }

    if (backdrop) {
        backdrop.addEventListener('click', () => {
            closeContactProfileDrawer();
        });
    }

    // Delegated clicks & keyboard for list rows + 3-dot buttons
    const listEl = document.getElementById('conversationsList');
    if (listEl) {
        listEl.addEventListener('click', (e) => {
            const menuBtn = e.target.closest('.convo-row-menu-btn');
            if (menuBtn) {
                e.stopPropagation();
                const rowId = Number(menuBtn.getAttribute('data-conversation-id'));
                if (rowId) {
                    toggleRowActionMenu(rowId, menuBtn);
                }
                return;
            }

            const rowEl = e.target.closest('.conversation-item');
            if (rowEl) {
                closeAllMenus();
                const rowId = Number(rowEl.getAttribute('data-conversation-id'));
                if (rowId) {
                    selectConversation(rowId);
                }
            }
        });

        listEl.addEventListener('keydown', (e) => {
            if (e.target.closest('.convo-row-menu-btn')) return;
            const rowEl = e.target.closest('.conversation-item');
            if (!rowEl) return;
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                closeAllMenus();
                const rowId = Number(rowEl.getAttribute('data-conversation-id'));
                if (rowId) {
                    selectConversation(rowId);
                }
            }
        });

        listEl.addEventListener('scroll', () => {
            closeRowActionMenu();
        }, { passive: true });
    }

    // Native Assign dialog handlers
    if (assignDialog) {
        assignDialog.addEventListener('click', (e) => {
            if (e.target === assignDialog) {
                assignDialog.close();
            }
        });
    }
    if (assignCloseBtn && assignDialog) {
        assignCloseBtn.addEventListener('click', () => assignDialog.close());
    }
    if (assignCancelBtn && assignDialog) {
        assignCancelBtn.addEventListener('click', () => assignDialog.close());
    }
    if (assignForm && assignDialog) {
        assignForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (!assignDialogConversationId) return;
            const selectEl = document.getElementById('convoAssignSelect');
            const newUserId = selectEl ? selectEl.value : '';
            const targetId = assignDialogConversationId;
            assignDialog.close();
            await assignConversation(targetId, newUserId);
        });
    }

    // Global light-dismiss & Escape handling
    document.addEventListener('click', (e) => {
        if (headerMenu && !headerMenu.hidden && !e.target.closest('.list-header-menu-wrap')) {
            closeHeaderMenu();
        }
        if (rowMenu && !rowMenu.hidden && !e.target.closest('#convoRowActionMenu') && !e.target.closest('.convo-row-menu-btn')) {
            closeRowActionMenu();
        }
        if (threadMenu && !threadMenu.hidden && !e.target.closest('#threadHeaderActionMenu') && !e.target.closest('#threadHeaderMenuBtn')) {
            closeThreadHeaderMenu();
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (headerMenu && !headerMenu.hidden) {
            closeHeaderMenu(true);
            return;
        }
        if (rowMenu && !rowMenu.hidden) {
            closeRowActionMenu(true);
            return;
        }
        if (threadMenu && !threadMenu.hidden) {
            closeThreadHeaderMenu(true);
            return;
        }
        if (assignDialog && assignDialog.open) {
            return;
        }
        if (isProfileDrawerOpen) {
            closeContactProfileDrawer();
        }
    });

    window.addEventListener('resize', () => {
        closeRowActionMenu();
        closeThreadHeaderMenu();
    });
}

function handleMenuKeyNavigation(e, menuEl, closeFn) {
    const items = Array.from(menuEl.querySelectorAll('.inbox-menu-item'));
    if (!items.length) return;
    const currentIdx = items.indexOf(document.activeElement);

    if (e.key === 'ArrowDown') {
        e.preventDefault();
        const nextIdx = currentIdx >= 0 ? (currentIdx + 1) % items.length : 0;
        items[nextIdx].focus();
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        const prevIdx = currentIdx >= 0 ? (currentIdx - 1 + items.length) % items.length : items.length - 1;
        items[prevIdx].focus();
    } else if (e.key === 'Home') {
        e.preventDefault();
        items[0].focus();
    } else if (e.key === 'End') {
        e.preventDefault();
        items[items.length - 1].focus();
    } else if (e.key === 'Tab') {
        closeFn();
    }
}

function closeHeaderMenu(restoreFocus = false) {
    const headerBtn = document.getElementById('listHeaderMenuBtn');
    const headerMenu = document.getElementById('listHeaderMenu');
    if (headerMenu) headerMenu.hidden = true;
    if (headerBtn) {
        headerBtn.setAttribute('aria-expanded', 'false');
        if (restoreFocus) headerBtn.focus();
    }
}

function closeRowActionMenu(restoreFocus = false) {
    const rowMenu = document.getElementById('convoRowActionMenu');
    const prevTrigger = activeRowMenuTrigger;
    if (rowMenu) {
        rowMenu.hidden = true;
        rowMenu.innerHTML = '';
    }
    if (prevTrigger) {
        prevTrigger.setAttribute('aria-expanded', 'false');
        if (restoreFocus && prevTrigger.isConnected) {
            prevTrigger.focus();
        }
    }
    activeRowMenuConversationId = null;
    activeRowMenuTrigger = null;
}

function closeThreadHeaderMenu(restoreFocus = false) {
    const threadMenu = document.getElementById('threadHeaderActionMenu');
    const trigger = activeThreadMenuTrigger || document.getElementById('threadHeaderMenuBtn');
    if (threadMenu) {
        threadMenu.hidden = true;
        threadMenu.innerHTML = '';
    }
    if (trigger) {
        trigger.setAttribute('aria-expanded', 'false');
        if (restoreFocus && trigger.isConnected) {
            trigger.focus();
        }
    }
    activeThreadMenuTrigger = null;
}

function closeAllMenus() {
    closeHeaderMenu();
    closeRowActionMenu();
    closeThreadHeaderMenu();
}

async function setSortOrder(sortVal) {
    const allowed = ['newest', 'oldest', 'unread'];
    activeSort = allowed.includes(sortVal) ? sortVal : 'newest';

    const headerMenu = document.getElementById('listHeaderMenu');
    if (headerMenu) {
        headerMenu.querySelectorAll('[data-header-action^="sort:"]').forEach(btn => {
            const val = (btn.getAttribute('data-header-action') || '').slice(5);
            btn.setAttribute('aria-checked', val === activeSort ? 'true' : 'false');
        });
    }

    const badge = document.getElementById('listSortBadge');
    if (badge) {
        if (activeSort === 'oldest') {
            badge.textContent = 'Oldest first';
            badge.hidden = false;
        } else if (activeSort === 'unread') {
            badge.textContent = 'Unread first';
            badge.hidden = false;
        } else {
            badge.textContent = '';
            badge.hidden = true;
        }
    }

    resetConversationPagination();
    await loadConversations(true, { keepSelectedOnFilter: true, skipThreadReload: true });
}

/* ==========================================================================
   Team Members Loading
   ========================================================================== */
async function loadTeamMembers() {
    try {
        const res = await fetch('/api/conversations/assignees/');
        const data = await res.json();
        if (res.ok && data.success && Array.isArray(data.members)) {
            teamMembers = data.members;
        }
    } catch (err) {
        console.error('Failed to load assignees:', err);
    }
}

/* ==========================================================================
   Conversations API Loading
   ========================================================================== */
function renderPaginationFooter() {
    const footer = document.getElementById('conversationsPaginationFooter');
    const infoEl = document.getElementById('conversationsPaginationInfo');
    const btnEl = document.getElementById('loadMoreConversationsBtn');
    if (!footer || !infoEl || !btnEl) return;

    const total = Number(paginationState.total || conversations.length || 0);
    const loadedCount = conversations.length;
    const shouldShow = paginationState.hasMore || paginationState.isLoadingMore;

    footer.hidden = !shouldShow;
    if (!shouldShow) {
        return;
    }

    if (paginationState.lastError) {
        infoEl.textContent = 'Unable to load more conversations.';
    } else if (total > 0) {
        infoEl.textContent = `Showing ${loadedCount} of ${total}`;
    } else {
        infoEl.textContent = `Showing ${loadedCount}`;
    }

    btnEl.disabled = paginationState.isLoadingMore;
    btnEl.textContent = paginationState.isLoadingMore ? 'Loading more...' : 'Load more';
}

async function loadConversations(preserveSelected = true, options = {}) {
    const list = document.getElementById('conversationsList');
    if (!list) return;

    const isAppend = Boolean(options.append);
    if (isAppend) {
        if (paginationState.isLoading || paginationState.isLoadingMore || !paginationState.hasMore || !paginationState.nextCursor) {
            return;
        }
        paginationState.isLoadingMore = true;
        paginationState.lastError = null;
        renderPaginationFooter();
    } else {
        if (listAbortController) {
            listAbortController.abort();
        }
        listAbortController = new AbortController();
        paginationState.isLoading = true;
        paginationState.isLoadingMore = false;
        paginationState.lastError = null;
        if (!conversations.length) {
            list.innerHTML = `<div class="conversations-loading">Loading conversations...</div>`;
        }
    }

    const reqSeq = ++listRequestSeq;
    const signal = (!isAppend && listAbortController) ? listAbortController.signal : undefined;

    try {
        const params = new URLSearchParams();
        params.set('limit', String(paginationState.limit || CONVERSATIONS_PAGE_LIMIT));
        if (activeSort) params.set('sort', activeSort);
        if (activeFilter && activeFilter !== 'all') params.set('tab', activeFilter);
        if (activeChannel && activeChannel !== 'all') params.set('channel', activeChannel);
        if (searchQuery) params.set('search', searchQuery);
        if (isAppend && paginationState.nextCursor) {
            params.set('cursor', paginationState.nextCursor);
        }

        const response = await fetch(`/api/conversations/?${params.toString()}`, signal ? { signal } : undefined);
        const data = await response.json();

        if (reqSeq !== listRequestSeq) {
            return;
        }

        if (!response.ok || !data.success) {
            throw new Error(data.error || 'Failed to load conversations.');
        }

        if (data.counts) {
            updatePillCount('countAll', data.counts.all);
            updatePillCount('countOpen', data.counts.open);
            updatePillCount('countUnread', data.counts.unread);
            updatePillCount('countResolved', data.counts.resolved);
            updatePillCount('countUnassigned', data.counts.unassigned);
            updatePillCount('countHuman', data.counts.human);
            updatePillCount('countLeads', data.counts.leads);
        }

        const incomingRows = Array.isArray(data.conversations) ? data.conversations : [];
        if (isAppend) {
            const seenIds = new Set(conversations.map(c => Number(c.id)));
            incomingRows.forEach(row => {
                if (!seenIds.has(Number(row.id))) {
                    seenIds.add(Number(row.id));
                    conversations.push(row);
                }
            });
        } else {
            conversations = incomingRows;
        }

        const pg = data.pagination || {};
        paginationState.hasMore = Boolean(pg.has_more && pg.next_cursor);
        paginationState.nextCursor = pg.next_cursor || null;
        paginationState.total = Number(pg.total ?? conversations.length);
        paginationState.lastError = null;

        applyFilters();
        renderPaginationFooter();

        if (isAppend || options.skipAutoSelect) {
            return;
        }

        const urlParams = new URLSearchParams(window.location.search);
        const urlConvoId = Number(urlParams.get('conversation_id'));

        if (!preserveSelected && urlConvoId > 0 && conversations.some(c => Number(c.id) === urlConvoId)) {
            await selectConversation(urlConvoId);
        } else if (preserveSelected && selectedConversationId) {
            const exists = conversations.some(c => Number(c.id) === selectedConversationId);
            if (exists) {
                if (!options.skipThreadReload) {
                    await selectConversation(selectedConversationId, {
                        preserveScroll: true,
                        skipMarkRead: Boolean(options.skipMarkRead)
                    });
                }
            } else if (!options.keepSelectedOnFilter) {
                clearSelectedConversation();
                if (conversations.length > 0 && window.innerWidth > 900) {
                    await selectConversation(Number(conversations[0].id));
                }
            }
        } else if (urlConvoId > 0 && conversations.some(c => Number(c.id) === urlConvoId)) {
            await selectConversation(urlConvoId);
        } else if (conversations.length > 0 && !selectedConversationId && window.innerWidth > 900) {
            await selectConversation(Number(conversations[0].id));
        }
    } catch (error) {
        if (error && error.name === 'AbortError') {
            return;
        }
        if (reqSeq !== listRequestSeq) {
            return;
        }
        console.error('Conversation load error:', error);
        if (isAppend) {
            paginationState.lastError = error.message || 'Failed to load more conversations.';
            renderPaginationFooter();
            if (window.showDashboardToast) {
                window.showDashboardToast(paginationState.lastError, 'error');
            }
        } else {
            paginationState.hasMore = false;
            paginationState.nextCursor = null;
            renderPaginationFooter();
            list.innerHTML = `
                <div class="conversations-error">
                    Failed to load conversations.
                    <br>
                    <button type="button" class="btn-link-retry" onclick="loadConversations()">
                        Try again
                    </button>
                </div>
            `;
        }
    } finally {
        if (reqSeq === listRequestSeq) {
            paginationState.isLoading = false;
            paginationState.isLoadingMore = false;
            renderPaginationFooter();
        }
    }
}

function updatePillCount(elementId, count) {
    const el = document.getElementById(elementId);
    if (el) {
        el.textContent = count !== undefined && count !== null ? count : '0';
    }
}

function clearSelectedConversation() {
    selectedConversationId = null;
    currentConversation = null;
    renderedDrawerConversationId = null;
    closeThreadHeaderMenu();
    closeContactProfileDrawer(true);

    const layout = document.getElementById('conversationsLayout');
    const emptyState = document.getElementById('conversationEmptyState');
    const activeView = document.getElementById('conversationThreadActive');
    const messagesEl = document.getElementById('conversationMessages');
    const headerEl = document.getElementById('threadHeader');

    if (layout) layout.classList.remove('mobile-active');
    if (activeView) activeView.style.display = 'none';
    if (emptyState) emptyState.style.display = 'flex';
    if (messagesEl) messagesEl.innerHTML = '';
    if (headerEl) headerEl.innerHTML = '';
}

/* ==========================================================================
   Filter, Sort & Search Application
   ========================================================================== */
function applyFilters() {
    filteredConversations = conversations.filter(convo => {
        if (activeFilter === 'open' && convo.status !== 'open') return false;
        if (activeFilter === 'unread' && convo.is_read !== false) return false;
        if (activeFilter === 'resolved' && convo.status !== 'resolved') return false;
        if (activeFilter === 'unassigned' && (convo.assigned_user_id !== null && convo.assigned_user_id !== '')) return false;
        if (activeFilter === 'human') {
            const isHumanRequired = convo.status === 'human';
            if (!isHumanRequired) return false;
        }
        if (activeFilter === 'leads' && !convo.has_lead) return false;

        if (activeChannel !== 'all') {
            const cStr = String(convo.channel || '').toLowerCase();
            if (activeChannel === 'website' && !cStr.includes('website') && !cStr.includes('widget')) return false;
            if (activeChannel === 'whatsapp' && !cStr.includes('whatsapp')) return false;
            if (activeChannel === 'instagram' && !cStr.includes('instagram')) return false;
            if (activeChannel === 'facebook' && !cStr.includes('facebook') && !cStr.includes('messenger')) return false;
            if (activeChannel === 'messenger' && !cStr.includes('messenger') && !cStr.includes('facebook')) return false;
            if (activeChannel === 'telegram' && !cStr.includes('telegram')) return false;
        }

        if (searchQuery) {
            const name = String(convo.customer_name || '').toLowerCase();
            const msg = String(convo.latest_message || '').toLowerCase();
            const email = String(convo.lead_email || '').toLowerCase();
            const phone = String(convo.lead_phone || '').toLowerCase();
            const bot = String(convo.bot_name || '').toLowerCase();
            const title = String(convo.title || '').toLowerCase();

            if (!name.includes(searchQuery) &&
                !msg.includes(searchQuery) &&
                !email.includes(searchQuery) &&
                !phone.includes(searchQuery) &&
                !bot.includes(searchQuery) &&
                !title.includes(searchQuery)) {
                return false;
            }
        }

        return true;
    });

    filteredConversations.sort((a, b) => {
        const timeA = Date.parse(String(a.updated_at || a.created_at || '').replace(' ', 'T')) || 0;
        const timeB = Date.parse(String(b.updated_at || b.created_at || '').replace(' ', 'T')) || 0;
        if (activeSort === 'oldest') {
            return timeA - timeB || Number(a.id) - Number(b.id);
        }
        if (activeSort === 'unread') {
            const unreadA = a.is_read === false ? 0 : 1;
            const unreadB = b.is_read === false ? 0 : 1;
            if (unreadA !== unreadB) return unreadA - unreadB;
        }
        return timeB - timeA || Number(b.id) - Number(a.id);
    });

    renderConversationsList();
}

/* ==========================================================================
   Render Left Column (Conversation List)
   ========================================================================== */
function renderConversationsList() {
    const list = document.getElementById('conversationsList');
    if (!list) return;

    if (!filteredConversations.length) {
        list.innerHTML = `<div class="conversations-empty">No conversations match your criteria.</div>`;
        return;
    }

    list.innerHTML = filteredConversations.map(c => renderConversationItem(c)).join('');
}

function isConversationIdentified(c) {
    if (!c) return false;
    if (Boolean(c.is_identified) || Boolean(c.has_lead)) return true;
    const ct = c.contact;
    if (ct && (String(ct.name || '').trim() !== '' || String(ct.email || '').trim() !== '' || String(ct.phone || '').trim() !== '')) {
        return true;
    }
    const rawName = String(c.customer_name || '').trim();
    return rawName !== '' && rawName !== 'Unknown Visitor';
}

function renderConversationItem(c) {
    const id = Number(c.id);
    const isActive = selectedConversationId === id;
    const isUnread = c.is_read === false;
    const identified = isConversationIdentified(c);
    const displayNameRaw = identified ? (c.customer_name || 'Identified Visitor') : 'Unknown Visitor';
    const name = escapeHtml(displayNameRaw);
    const initials = identified ? getInitials(displayNameRaw) : getVisitorIconSvg();
    const avatarColor = identified ? getAvatarColor(displayNameRaw) : 'background: #f1f5f9; color: #64748b;';

    const relativeTime = formatRelativeTime(c.updated_at || c.created_at);
    const snippet = escapeHtml(c.latest_message || 'No messages yet');
    const channelBadgeHtml = getChannelBadgeHtml(c.channel);

    let statusChipHtml = '';
    if (c.status === 'resolved') {
        statusChipHtml = `<span class="convo-status-chip resolved">Resolved</span>`;
    } else if (c.status === 'human') {
        statusChipHtml = `<span class="convo-status-chip human">Human</span>`;
    }

    const negFlagHtml = Number(c.has_negative_feedback) === 1
        ? `<span class="convo-status-chip feedback" title="${Number(c.negative_feedback_count || 1)} negative rating(s)">👎 Flagged</span>`
        : '';

    return `
        <div
            role="button"
            tabindex="0"
            class="conversation-item ${isActive ? 'active' : ''} ${isUnread ? 'unread' : ''}"
            data-conversation-id="${id}"
            aria-current="${isActive ? 'true' : 'false'}"
        >
            <div class="convo-avatar" style="${avatarColor}">
                ${initials}
            </div>

            <div class="convo-item-body">
                <div class="convo-item-top">
                    <div class="convo-item-name-wrap">
                        ${isUnread ? '<span class="convo-unread-dot" aria-label="Unread conversation" title="Unread"></span>' : ''}
                        <span class="convo-item-name" title="${name}">${name}</span>
                    </div>
                    <div class="convo-item-top-right">
                        <span class="convo-item-time">${relativeTime}</span>
                        <button
                            type="button"
                            class="convo-row-menu-btn"
                            data-conversation-id="${id}"
                            aria-label="Actions for ${name}"
                            aria-haspopup="menu"
                            aria-expanded="${activeRowMenuConversationId === id ? 'true' : 'false'}"
                            title="Conversation actions"
                        >
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <circle cx="12" cy="5" r="2"></circle>
                                <circle cx="12" cy="12" r="2"></circle>
                                <circle cx="12" cy="19" r="2"></circle>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="convo-item-snippet">
                    ${snippet}
                </div>

                <div class="convo-item-meta">
                    ${channelBadgeHtml}
                    ${statusChipHtml}
                    ${negFlagHtml}
                </div>
            </div>
        </div>
    `;
}

/* ==========================================================================
   Per-Row Three-Dot Action Menu
   ========================================================================== */
function toggleRowActionMenu(conversationId, triggerEl) {
    const menu = document.getElementById('convoRowActionMenu');
    if (!menu || !triggerEl) return;

    closeHeaderMenu();

    if (!menu.hidden && activeRowMenuConversationId === conversationId) {
        closeRowActionMenu();
        return;
    }

    const convo = conversations.find(c => Number(c.id) === Number(conversationId));
    if (!convo) return;

    if (activeRowMenuTrigger && activeRowMenuTrigger !== triggerEl) {
        activeRowMenuTrigger.setAttribute('aria-expanded', 'false');
    }

    activeRowMenuConversationId = Number(conversationId);
    activeRowMenuTrigger = triggerEl;
    triggerEl.setAttribute('aria-expanded', 'true');

    const isUnread = convo.is_read === false;
    const isResolved = convo.status === 'resolved';

    menu.innerHTML = canManageConversationsFlag ? `
        <button type="button" class="inbox-menu-item" role="menuitem" data-row-action="toggle-read">
            <span>${isUnread ? 'Mark as read' : 'Mark as unread'}</span>
        </button>
        <button type="button" class="inbox-menu-item" role="menuitem" data-row-action="view-profile">
            <span>View profile</span>
        </button>
        <button type="button" class="inbox-menu-item" role="menuitem" data-row-action="assign">
            <span>Assign…</span>
        </button>
        <button type="button" class="inbox-menu-item" role="menuitem" data-row-action="toggle-status">
            <span>${isResolved ? 'Re-open' : 'Resolve'}</span>
        </button>
        <div class="inbox-menu-divider" role="separator"></div>
        <button type="button" class="inbox-menu-item danger" role="menuitem" data-row-action="delete">
            <span>Delete</span>
        </button>
    ` : `
        <button type="button" class="inbox-menu-item" role="menuitem" data-row-action="view-profile">
            <span>View profile</span>
        </button>
    `;

    menu.hidden = false;
    positionFloatingMenu(menu, triggerEl);

    const firstItem = menu.querySelector('.inbox-menu-item');
    if (firstItem) firstItem.focus();
}

function positionFloatingMenu(menu, triggerEl) {
    const rect = triggerEl.getBoundingClientRect();
    const menuRect = menu.getBoundingClientRect();
    const pad = 8;

    let left = rect.right - menuRect.width;
    if (left < pad) left = rect.left;
    if (left + menuRect.width > window.innerWidth - pad) {
        left = window.innerWidth - menuRect.width - pad;
    }
    left = Math.max(pad, left);

    let top = rect.bottom + 4;
    if (top + menuRect.height > window.innerHeight - pad) {
        const flippedTop = rect.top - menuRect.height - 4;
        top = flippedTop >= pad ? flippedTop : Math.max(pad, window.innerHeight - menuRect.height - pad);
    }

    menu.style.left = `${Math.round(left)}px`;
    menu.style.top = `${Math.round(top)}px`;
}

async function handleRowMenuAction(action, conversationId) {
    const convo = conversations.find(c => Number(c.id) === Number(conversationId));
    if (!convo) return;

    if (action === 'toggle-read') {
        const nextAction = convo.is_read === false ? 'mark_read' : 'mark_unread';
        await updateConversationStatus(conversationId, nextAction);
    } else if (action === 'view-profile') {
        await selectConversation(conversationId, {
            preserveScroll: selectedConversationId === conversationId,
            openDrawerAfter: true
        });
    } else if (action === 'assign') {
        openAssignDialog(convo);
    } else if (action === 'toggle-status') {
        const nextAction = convo.status === 'resolved' ? 'reopen' : 'resolve';
        await updateConversationStatus(conversationId, nextAction);
    } else if (action === 'delete') {
        await deleteConversation(convo);
    }
}

function formatMemberOptionLabel(m) {
    const load = Number(m.active_human_chats ?? 0);
    const max = Number(m.max_active_chats ?? 10);
    const availTag = m.is_available === false ? ' • Away' : '';
    return `${m.name} (${load}/${max}${availTag})`;
}

function openAssignDialog(convo) {
    const dialog = document.getElementById('convoAssignDialog');
    const select = document.getElementById('convoAssignSelect');
    const subtitle = document.getElementById('convoAssignSubtitle');
    if (!dialog || !select) return;

    assignDialogConversationId = Number(convo.id);
    const visitorLabel = isConversationIdentified(convo)
        ? (convo.customer_name || 'Identified Visitor')
        : 'Unknown Visitor';
    if (subtitle) {
        subtitle.textContent = `Assign conversation with ${visitorLabel} to a team member.`;
    }

    select.innerHTML = `
        <option value="">Unassigned</option>
        ${teamMembers.map(m => `
            <option value="${m.id}" ${String(convo.assigned_user_id) === String(m.id) ? 'selected' : ''}>
                ${escapeHtml(formatMemberOptionLabel(m))}
            </option>
        `).join('')}
    `;

    dialog.showModal();
}

async function deleteConversation(convo) {
    const id = Number(convo.id);
    const visitorName = isConversationIdentified(convo)
        ? (convo.customer_name || 'this contact')
        : 'Unknown Visitor';

    const confirmed = window.confirmDashboardAction
        ? await window.confirmDashboardAction({
            title: 'Delete conversation?',
            message: `This will remove the conversation thread with ${visitorName} from your inbox. Saved contact and lead records in CRM will remain intact.`,
            confirmText: 'Delete conversation',
            cancelText: 'Cancel',
            danger: true
        })
        : window.confirm(`Delete conversation with ${visitorName}? Contact and lead records will remain intact.`);

    if (!confirmed) return;

    try {
        const res = await fetch('/api/conversations/delete.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ conversation_id: id })
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.error || 'Failed to delete conversation.');
        }

        if (selectedConversationId === id) {
            clearSelectedConversation();
        }

        await loadConversations(true, { skipAutoSelect: selectedConversationId === null });
        if (window.showDashboardToast) {
            window.showDashboardToast('Conversation deleted.', 'success');
        }
    } catch (err) {
        if (window.showDashboardToast) {
            window.showDashboardToast(err.message || 'Error deleting conversation', 'error');
        }
    }
}

/* ==========================================================================
   Select Conversation & Render Thread
   ========================================================================== */
async function selectConversation(id, options = {}) {
    const targetId = Number(id);
    const isSameConversation = selectedConversationId === targetId;
    selectedConversationId = targetId;

    document.querySelectorAll('.conversation-item').forEach(el => {
        const isCurrent = Number(el.getAttribute('data-conversation-id')) === selectedConversationId;
        el.classList.toggle('active', isCurrent);
        el.setAttribute('aria-current', isCurrent ? 'true' : 'false');
    });

    const layout = document.getElementById('conversationsLayout');
    const emptyState = document.getElementById('conversationEmptyState');
    const activeView = document.getElementById('conversationThreadActive');
    const msgContainer = document.getElementById('conversationMessages');

    const previousScrollTop = msgContainer && (options.preserveScroll || isSameConversation)
        ? msgContainer.scrollTop
        : null;

    if (emptyState) emptyState.style.display = 'none';
    if (activeView) activeView.style.display = 'flex';
    if (layout) layout.classList.add('mobile-active');

    try {
        const skipParam = options.skipMarkRead ? '&skip_mark_read=1' : '';
        const response = await fetch(`/api/conversations/messages/?conversation_id=${encodeURIComponent(targetId)}${skipParam}`);
        const data = await response.json();

        if (!response.ok || !data.success) {
            throw new Error(data.error || 'Failed to load conversation details.');
        }

        currentConversation = data.conversation;
        const messages = Array.isArray(data.messages) ? data.messages : [];

        // Sync unread UI state in local list + pill count without reloading page
        syncLocalConversationReadState(targetId, Boolean(currentConversation.is_read));

        renderThreadHeader(currentConversation);
        renderMessages(messages);

        if (msgContainer) {
            if (options.preserveScroll && previousScrollTop !== null) {
                msgContainer.scrollTop = previousScrollTop;
            } else {
                msgContainer.scrollTop = msgContainer.scrollHeight;
                requestAnimationFrame(() => {
                    msgContainer.scrollTop = msgContainer.scrollHeight;
                });
                setTimeout(() => {
                    msgContainer.scrollTop = msgContainer.scrollHeight;
                }, 60);
            }
        }

        if (options.openDrawerAfter) {
            openContactProfileDrawer(activeRowMenuTrigger || document.getElementById('threadProfileTrigger'));
        } else if (isProfileDrawerOpen) {
            renderConversationDetailsSidebar(currentConversation);
        }
    } catch (error) {
        console.error('Conversation messages error:', error);
        if (msgContainer) {
            msgContainer.innerHTML = `
                <div class="conversations-error">
                    ${escapeHtml(error.message)}
                </div>
            `;
        }
    }
}

function syncLocalConversationReadState(conversationId, isRead) {
    let changed = false;
    conversations.forEach(c => {
        if (Number(c.id) === Number(conversationId) && Boolean(c.is_read) !== Boolean(isRead)) {
            c.is_read = Boolean(isRead);
            changed = true;
        }
    });

    if (changed) {
        const unreadTotal = conversations.filter(c => c.is_read === false).length;
        updatePillCount('countUnread', unreadTotal);
        if (activeFilter === 'unread' && isRead) {
            // Keep selected row visible while viewing or update classes cleanly
        }
    }

    const rowEl = document.querySelector(`.conversation-item[data-conversation-id="${conversationId}"]`);
    if (rowEl) {
        rowEl.classList.toggle('unread', !isRead);
        const nameWrap = rowEl.querySelector('.convo-item-name-wrap');
        if (nameWrap) {
            const existingDot = nameWrap.querySelector('.convo-unread-dot');
            if (!isRead && !existingDot) {
                nameWrap.insertAdjacentHTML('afterbegin', '<span class="convo-unread-dot" aria-label="Unread conversation" title="Unread"></span>');
            } else if (isRead && existingDot) {
                existingDot.remove();
            }
        }
    }
}

/* ==========================================================================
   On-Demand Contact Profile Drawer Controls
   ========================================================================== */
function openContactProfileDrawer(triggerEl = null) {
    if (!currentConversation) return;
    const drawer = document.getElementById('conversationDetailsSidebar');
    const backdrop = document.getElementById('contactProfileBackdrop');
    if (!drawer || !backdrop) return;

    drawerPreviousFocus = triggerEl || document.activeElement;
    isProfileDrawerOpen = true;

    renderConversationDetailsSidebar(currentConversation);

    backdrop.hidden = false;
    drawer.hidden = false;
    requestAnimationFrame(() => {
        backdrop.classList.add('open');
        drawer.classList.add('open');
    });

    updateProfileTriggerExpandedState(true);

    const closeBtn = drawer.querySelector('.details-close-btn');
    if (closeBtn) {
        closeBtn.focus();
    } else {
        drawer.focus();
    }
}

function closeContactProfileDrawer(silent = false) {
    const drawer = document.getElementById('conversationDetailsSidebar');
    const backdrop = document.getElementById('contactProfileBackdrop');
    isProfileDrawerOpen = false;
    updateProfileTriggerExpandedState(false);

    if (!drawer || !backdrop) return;

    drawer.classList.remove('open');
    backdrop.classList.remove('open');

    setTimeout(() => {
        if (!isProfileDrawerOpen) {
            drawer.hidden = true;
            backdrop.hidden = true;
        }
    }, 200);

    if (!silent && drawerPreviousFocus && typeof drawerPreviousFocus.focus === 'function' && drawerPreviousFocus.isConnected) {
        drawerPreviousFocus.focus();
    }
    drawerPreviousFocus = null;
}

function toggleContactProfileDrawer(triggerEl = null) {
    if (isProfileDrawerOpen) {
        closeContactProfileDrawer();
    } else {
        openContactProfileDrawer(triggerEl);
    }
}

function updateProfileTriggerExpandedState(expanded) {
    const str = expanded ? 'true' : 'false';
    const profileBtn = document.getElementById('threadProfileTrigger');
    if (profileBtn) profileBtn.setAttribute('aria-expanded', str);
}

/* ==========================================================================
   Thread Header Three-Dot Action Menu
   ========================================================================== */
function getMenuIconSvg(name) {
    const icons = {
        read: `<svg class="inbox-menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>`,
        profile: `<svg class="inbox-menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>`,
        assign: `<svg class="inbox-menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="8.5" cy="7" r="4"></circle><line x1="20" y1="8" x2="20" y2="14"></line><line x1="23" y1="11" x2="17" y2="11"></line></svg>`,
        handover: `<svg class="inbox-menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 18.72a9.094 9.094 0 0 0 3.741-.479 3 3 0 0 0-4.682-2.72m.94 3.198.001.031c0 .225-.012.447-.037.666A11.944 11.944 0 0 1 12 21c-2.17 0-4.207-.576-5.963-1.584A6.062 6.062 0 0 1 6 18.719m12 0a5.971 5.971 0 0 0-.941-3.197m0 0A5.995 5.995 0 0 0 12 12.75a5.995 5.995 0 0 0-5.058 2.772m0 0a3 3 0 0 0-4.681 2.72 8.986 8.986 0 0 0 3.74.477m.94-3.197a5.971 5.971 0 0 0-.94 3.197M15 6.75a3 3 0 1 1-6 0 3 3 0 0 1 6 0z"></path></svg>`,
        ai: `<svg class="inbox-menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="8" width="18" height="12" rx="3"></rect><circle cx="9" cy="14" r="1.5"></circle><circle cx="15" cy="14" r="1.5"></circle><path d="M12 2v4"></path></svg>`,
        resolve: `<svg class="inbox-menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>`,
        reopen: `<svg class="inbox-menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="1 4 1 10 7 10"></polyline><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"></path></svg>`,
        delete: `<svg class="inbox-menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>`
    };
    return icons[name] || '';
}

function toggleThreadHeaderMenu(triggerEl) {
    const menu = document.getElementById('threadHeaderActionMenu');
    if (!menu || !triggerEl || !currentConversation) return;

    closeHeaderMenu();
    closeRowActionMenu();

    if (!menu.hidden) {
        closeThreadHeaderMenu();
        return;
    }

    const listConvo = conversations.find(c => Number(c.id) === Number(currentConversation.id));
    const convo = listConvo ? { ...currentConversation, is_read: listConvo.is_read } : currentConversation;

    const isUnread = convo.is_read === false;
    const isHuman = convo.status === 'human';
    const isResolved = convo.status === 'resolved';

    activeThreadMenuTrigger = triggerEl;
    triggerEl.setAttribute('aria-expanded', 'true');

    menu.innerHTML = canManageConversationsFlag ? `
        <button type="button" class="inbox-menu-item" role="menuitem" data-thread-action="toggle-read">
            <span class="inbox-menu-item-main">${getMenuIconSvg('read')}<span>${isUnread ? 'Mark as Read' : 'Mark as Unread'}</span></span>
        </button>
        <button type="button" class="inbox-menu-item" role="menuitem" data-thread-action="view-profile">
            <span class="inbox-menu-item-main">${getMenuIconSvg('profile')}<span>View Profile</span></span>
        </button>
        <button type="button" class="inbox-menu-item" role="menuitem" data-thread-action="assign">
            <span class="inbox-menu-item-main">${getMenuIconSvg('assign')}<span>Assign</span></span>
        </button>
        <button type="button" class="inbox-menu-item" role="menuitem" data-thread-action="toggle-handover">
            <span class="inbox-menu-item-main">${getMenuIconSvg(isHuman ? 'ai' : 'handover')}<span>${isHuman ? 'Return to AI' : 'Take Over'}</span></span>
        </button>
        <button type="button" class="inbox-menu-item" role="menuitem" data-thread-action="toggle-status">
            <span class="inbox-menu-item-main">${getMenuIconSvg(isResolved ? 'reopen' : 'resolve')}<span>${isResolved ? 'Reopen' : 'Resolve'}</span></span>
        </button>
        <div class="inbox-menu-divider" role="separator"></div>
        <button type="button" class="inbox-menu-item danger" role="menuitem" data-thread-action="delete">
            <span class="inbox-menu-item-main">${getMenuIconSvg('delete')}<span>Delete</span></span>
        </button>
    ` : `
        <button type="button" class="inbox-menu-item" role="menuitem" data-thread-action="view-profile">
            <span class="inbox-menu-item-main">${getMenuIconSvg('profile')}<span>View Profile</span></span>
        </button>
    `;

    menu.hidden = false;
    positionFloatingMenu(menu, triggerEl);

    const firstItem = menu.querySelector('.inbox-menu-item');
    if (firstItem) firstItem.focus();
}

async function handleThreadHeaderAction(action, conversationId) {
    const listConvo = conversations.find(c => Number(c.id) === Number(conversationId));
    const convo = listConvo ? { ...currentConversation, ...listConvo } : currentConversation;
    if (!convo) return;

    if (action === 'toggle-read') {
        const nextAction = convo.is_read === false ? 'mark_read' : 'mark_unread';
        await updateConversationStatus(conversationId, nextAction);
    } else if (action === 'view-profile') {
        openContactProfileDrawer(document.getElementById('threadHeaderMenuBtn'));
    } else if (action === 'assign') {
        openAssignDialog(convo);
    } else if (action === 'toggle-handover') {
        if (convo.status === 'human') {
            await returnToAi(conversationId);
        } else {
            await transferToHuman(conversationId);
        }
    } else if (action === 'toggle-status') {
        const nextAction = convo.status === 'resolved' ? 'reopen' : 'resolve';
        await updateConversationStatus(conversationId, nextAction);
    } else if (action === 'delete') {
        await deleteConversation(convo);
    }
}

/* ==========================================================================
   Render Thread Header
   ========================================================================== */
function renderThreadHeader(convo) {
    const header = document.getElementById('threadHeader');
    if (!header) return;

    const identified = isConversationIdentified(convo);
    const displayNameRaw = identified ? (convo.customer_name || 'Identified Visitor') : 'Unknown Visitor';
    const name = escapeHtml(displayNameRaw);
    const initials = identified ? getInitials(displayNameRaw) : getVisitorIconSvg(20);
    const avatarColor = identified ? getAvatarColor(displayNameRaw) : 'background: #f1f5f9; color: #64748b;';
    const channelBadgeHtml = getChannelBadgeHtml(convo.channel);

    const isHuman = convo.status === 'human';
    const isResolved = convo.status === 'resolved';
    let statusLabel = 'AI Mode';
    let statusClass = 'open';

    if (isHuman) {
        statusLabel = 'Human Mode';
        statusClass = 'human';
    } else if (isResolved) {
        statusLabel = 'Resolved';
        statusClass = 'resolved';
    }

    const expandedAttr = isProfileDrawerOpen ? 'true' : 'false';

    header.innerHTML = `
        <div class="thread-header-left">
            <button type="button" id="btnConversationsBack" class="btn-conversations-back" onclick="handleMobileBack()">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <line x1="19" y1="12" x2="5" y2="12"></line>
                    <polyline points="12 19 5 12 12 5"></polyline>
                </svg>
                <span>Back</span>
            </button>

            <button
                type="button"
                id="threadProfileTrigger"
                class="thread-profile-trigger"
                onclick="toggleContactProfileDrawer(this)"
                aria-expanded="${expandedAttr}"
                aria-controls="conversationDetailsSidebar"
                title="View visitor profile & internal notes"
            >
                <div class="thread-avatar" style="${avatarColor}">
                    ${initials}
                </div>

                <div class="thread-title-wrap">
                    <div class="thread-name" title="${name}">${name}</div>
                    <div class="thread-badges">
                        ${channelBadgeHtml}
                        <span class="thread-status-badge ${statusClass}">
                            <span style="font-size: 8px;">●</span> ${statusLabel}
                        </span>
                    </div>
                </div>
            </button>
        </div>

        <div class="thread-header-actions">
            <button
                type="button"
                id="threadHeaderMenuBtn"
                class="thread-header-menu-btn"
                onclick="toggleThreadHeaderMenu(this)"
                aria-label="Conversation actions"
                aria-haspopup="menu"
                aria-expanded="false"
                aria-controls="threadHeaderActionMenu"
                title="Conversation actions"
            >
                <svg width="17" height="17" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <circle cx="12" cy="5" r="1.85"></circle>
                    <circle cx="12" cy="12" r="1.85"></circle>
                    <circle cx="12" cy="19" r="1.85"></circle>
                </svg>
            </button>
        </div>
    `;
}

function handleMobileBack() {
    const layout = document.getElementById('conversationsLayout');
    if (layout) {
        layout.classList.remove('mobile-active');
    }
}

/* ==========================================================================
   Render Chat Messages
   ========================================================================== */
function renderMessages(messages) {
    const container = document.getElementById('conversationMessages');
    if (!container) return;

    if (!messages.length) {
        container.innerHTML = `
            <div class="conversation-empty-state" style="padding: 30px;">
                <p>No messages exchanged yet.</p>
            </div>
        `;
        return;
    }

    container.innerHTML = messages.map(m => {
        const isVisitor = String(m.role || '').toLowerCase() === 'user';
        const isAgent = Boolean(m.is_human) || String(m.role || '').toLowerCase() === 'agent';
        let roleClass = 'assistant';
        if (isVisitor) roleClass = 'visitor';
        if (isAgent) roleClass = 'assistant agent';

        const formattedTime = formatClockTime(m.created_at);
        const authorBadge = isAgent ? `
            <div class="agent-author-tag">
                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                    <circle cx="12" cy="7" r="4"></circle>
                </svg>
                <span>${escapeHtml(m.author_name || 'Staff Agent')}</span>
            </div>
        ` : '';

        const translateBtn = (isVisitor && canManageConversationsFlag) ? `
            <div style="display:flex; justify-content:flex-end;">
                <button type="button" class="btn-translate-toggle" id="transBtn_${m.id}" onclick="toggleTranslation(${m.id})">
                    🌐 Translate
                </button>
            </div>
        ` : '';

        const statusBadgeHtml = !isVisitor ? getDeliveryStatusBadgeHtml(m) : '';
        const statusErrHtml = (!isVisitor && String(m.delivery_status || '').toLowerCase() === 'failed' && m.delivery_error)
            ? `<div class="msg-delivery-error-note">${escapeHtml(m.delivery_error)}</div>`
            : '';

        return `
            <div class="message-row ${roleClass}" id="msgRow_${m.id}">
                ${authorBadge}
                <div class="message-bubble" id="msgBubble_${m.id}" data-original="${escapeHtml(m.content || '')}">
                    ${escapeHtml(m.content || '')}
                </div>
                ${translateBtn}
                ${statusErrHtml}
                <div class="message-time">
                    ${formattedTime}${statusBadgeHtml}
                </div>
            </div>
        `;
    }).join('');
}

function getDeliveryStatusBadgeHtml(message) {
    if (!message) return '';
    const status = String(message.delivery_status || '').toLowerCase();
    if (!status) return '';

    const channelStr = String((currentConversation && (currentConversation.channel_type || currentConversation.channel)) || 'website').toLowerCase();
    const isWebsite = channelStr === 'website' || channelStr === 'website chat';
    if (isWebsite && status === 'sent') {
        return '';
    }

    const labelMap = {
        pending: '⏳ Pending',
        retrying: '↻ Retrying',
        sent: '✓ Sent',
        delivered: '✓✓ Delivered',
        failed: '⚠ Failed'
    };
    const label = labelMap[status];
    if (!label) return '';

    const titleAttr = (status === 'failed' && message.delivery_error)
        ? ` title="${escapeHtml(message.delivery_error)}"`
        : '';

    return `<span class="msg-delivery-badge status-${escapeHtml(status)}"${titleAttr}>${label}</span>`;
}

/* ==========================================================================
   Render Contact Profile Drawer (Strict Real Data, Zero Fabricated Values)
   ========================================================================== */
function renderConversationDetailsSidebar(convo) {
    const sidebar = document.getElementById('conversationDetailsSidebar');
    if (!sidebar || !convo) return;

    const lead = convo.lead || null;
    const contact = convo.contact || null;
    const identified = isConversationIdentified(convo);
    const displayNameRaw = identified ? (convo.customer_name || (contact && contact.name) || (lead && lead.name) || 'Identified Visitor') : 'Unknown Visitor';
    const name = escapeHtml(displayNameRaw);
    const phoneRaw = (lead && lead.phone) || (contact && contact.phone) || '';
    const emailRaw = (lead && lead.email) || (contact && contact.email) || '';
    const companyRaw = (contact && contact.company) || '';
    const sourceRaw = (contact && contact.source) || '';
    const phone = phoneRaw ? escapeHtml(phoneRaw) : '';
    const email = emailRaw ? escapeHtml(emailRaw) : '';
    const company = companyRaw ? escapeHtml(companyRaw) : '';
    const channelBadgeHtml = getChannelBadgeHtml(convo.channel);

    const initials = identified ? getInitials(displayNameRaw) : getVisitorIconSvg(22);
    const avatarColor = identified ? getAvatarColor(displayNameRaw) : 'background: #f1f5f9; color: #64748b;';

    const isResolved = convo.status === 'resolved';
    const isHuman = convo.status === 'human';
    const statusBtnLabel = isResolved ? 'Re-open Conversation' : 'Mark as Resolved';
    const nextAction = isResolved ? 'reopen' : 'resolve';

    // Real Lead Score (render ONLY if persisted on lead)
    let leadScoreRowHtml = '';
    if (lead && lead.lead_score !== null && lead.lead_score !== undefined && lead.lead_score !== '') {
        const scoreVal = Number(lead.lead_score);
        let scoreBadgeClass = 'high';
        let scoreBadgeText = 'High';
        if (scoreVal < 40) {
            scoreBadgeClass = 'low';
            scoreBadgeText = 'Low';
        } else if (scoreVal < 70) {
            scoreBadgeClass = 'medium';
            scoreBadgeText = 'Medium';
        }
        leadScoreRowHtml = `
            <div class="details-row">
                <span class="details-row-label">Lead Score</span>
                <span class="details-row-value" style="display:flex; align-items:center; justify-content:flex-end; gap:6px;">
                    <span>${scoreVal}</span>
                    <span class="score-badge ${scoreBadgeClass}">${scoreBadgeText}</span>
                </span>
            </div>
        `;
    }

    // Real Lead Status (render ONLY if persisted on lead)
    let leadStatusRowHtml = '';
    if (lead && lead.lead_status) {
        leadStatusRowHtml = `
            <div class="details-row">
                <span class="details-row-label">Lead Status</span>
                <span class="details-row-value">
                    <span class="details-tag">${escapeHtml(lead.lead_status)}</span>
                </span>
            </div>
        `;
    }

    // Contact tags (parsed cleanly if present)
    let tagsRowHtml = '';
    const parsedTags = parseContactTags(contact && contact.tags);
    if (parsedTags.length) {
        tagsRowHtml = `
            <div class="details-row">
                <span class="details-row-label">Tags</span>
                <span class="details-row-value">
                    <div class="details-tags-wrap">
                        ${parsedTags.map(tag => `<span class="details-tag">${escapeHtml(tag)}</span>`).join('')}
                    </div>
                </span>
            </div>
        `;
    }

    const createdFormatted = formatFullDateTime(convo.created_at);
    const updatedFormatted = formatFullDateTime(convo.updated_at);
    const sessionLabel = convo.external_chat_id || convo.session_id || `#${convo.id}`;

    const isSameDrawerConvo = renderedDrawerConversationId === Number(convo.id);
    const prevDraft = isSameDrawerConvo ? (document.getElementById('drawerNoteInput')?.value || '') : '';
    const prevMetaScroll = isSameDrawerConvo ? (document.getElementById('detailsMetaScroll')?.scrollTop || 0) : 0;
    renderedDrawerConversationId = Number(convo.id);

    sidebar.innerHTML = `
        <div class="details-header">
            <span class="details-header-title">Contact Details</span>
            <button type="button" class="details-close-btn" onclick="closeContactProfileDrawer()" aria-label="Close contact details" title="Close (Esc)">
                ✕
            </button>
        </div>

        <div class="details-body-split">
            <div class="details-meta-scroll" id="detailsMetaScroll">
                <div class="details-profile-card">
                    <div class="details-avatar" style="${avatarColor}">
                        ${initials}
                    </div>
                    <div class="details-name">${name}</div>
                    ${company ? `<div class="details-identity-subtitle">${company}</div>` : ''}
                    ${phone ? `
                        <a href="tel:${escapeHtml(phoneRaw.replace(/\s+/g, ''))}" class="details-contact-link">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path>
                            </svg>
                            <span>${phone}</span>
                        </a>
                    ` : ''}
                    ${email ? `
                        <a href="mailto:${email}" class="details-contact-link">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
                                <polyline points="22,6 12,13 2,6"></polyline>
                            </svg>
                            <span>${email}</span>
                        </a>
                    ` : ''}
                </div>

                ${!identified ? `
                    <div class="details-unknown-notice">
                        Anonymous visitor — no contact details or lead form have been submitted for this session.
                    </div>
                ` : ''}

                <div class="details-section-rows">
                    <div class="details-row">
                        <span class="details-row-label">Channel</span>
                        <span class="details-row-value">${channelBadgeHtml}</span>
                    </div>

                    ${sourceRaw ? `
                        <div class="details-row">
                            <span class="details-row-label">Source</span>
                            <span class="details-row-value">${escapeHtml(sourceRaw)}</span>
                        </div>
                    ` : ''}

                    ${convo.bot_name ? `
                        <div class="details-row">
                            <span class="details-row-label">AI Agent</span>
                            <span class="details-row-value">${escapeHtml(convo.bot_name)}</span>
                        </div>
                    ` : ''}

                    ${leadScoreRowHtml}
                    ${leadStatusRowHtml}
                    ${tagsRowHtml}

                    <div class="details-row">
                        <span class="details-row-label">Assignee</span>
                        <select class="details-assignee-select" aria-label="Assign conversation from drawer" onchange="assignConversation(${convo.id}, this.value)">
                            <option value="">Unassigned</option>
                            ${teamMembers.map(m => `
                                <option value="${m.id}" ${String(convo.assigned_user_id) === String(m.id) ? 'selected' : ''}>
                                    ${escapeHtml(formatMemberOptionLabel(m))}
                                </option>
                            `).join('')}
                        </select>
                    </div>

                    ${convo.sentiment ? `
                        <div class="details-row">
                            <span class="details-row-label">Sentiment</span>
                            <span class="details-row-value">${escapeHtml(capitalizeFirst(convo.sentiment))}</span>
                        </div>
                    ` : ''}

                    ${convo.sla_status && convo.sla_status !== 'normal' ? `
                        <div class="details-row">
                            <span class="details-row-label">SLA Status</span>
                            <span class="details-row-value">${escapeHtml(capitalizeFirst(convo.sla_status))}</span>
                        </div>
                    ` : ''}

                    ${createdFormatted ? `
                        <div class="details-row">
                            <span class="details-row-label">Started</span>
                            <span class="details-row-value">${escapeHtml(createdFormatted)}</span>
                        </div>
                    ` : ''}

                    ${updatedFormatted ? `
                        <div class="details-row">
                            <span class="details-row-label">Last Activity</span>
                            <span class="details-row-value">${escapeHtml(updatedFormatted)}</span>
                        </div>
                    ` : ''}

                    <div class="details-row">
                        <span class="details-row-label">Session</span>
                        <span class="details-row-value" style="font-family: ui-monospace, SFMono-Regular, monospace; font-size: 11px; color: #64748b;">${escapeHtml(sessionLabel)}</span>
                    </div>
                </div>

                ${canManageConversationsFlag ? `
                <div class="details-actions">
                    <button type="button" class="btn-resolve-main" onclick="updateConversationStatus(${convo.id}, '${nextAction}')">
                        ${statusBtnLabel}
                    </button>
                    ${isHuman ? `
                        <button type="button" class="btn-return-ai" style="width:100%; height:36px;" onclick="returnToAi(${convo.id})">
                            🤖 Return to AI Mode
                        </button>
                    ` : (!isResolved ? `
                        <button type="button" class="btn-transfer-main" onclick="transferToHuman(${convo.id})">
                            Transfer to Human
                        </button>
                    ` : '')}
                </div>
                ` : ''}
            </div>

            ${canManageConversationsFlag ? `
            <section class="details-notes-section" aria-label="Internal Notes">
                <div class="details-notes-header">
                    <div class="details-notes-title-wrap">
                        <span class="details-notes-title">Internal Notes</span>
                        <span class="details-notes-count" id="detailsNotesCount">0</span>
                    </div>
                    <span class="details-notes-visibility" title="Visible only to authorized team members">Team only</span>
                </div>

                <div id="detailsNotesList" class="details-notes-list">
                    <div class="details-notes-state">Loading internal notes...</div>
                </div>

                <form id="drawerNoteForm" class="drawer-note-form" novalidate>
                    <textarea
                        id="drawerNoteInput"
                        class="drawer-note-input"
                        rows="2"
                        maxlength="5000"
                        placeholder="Add a team-only internal note..."
                        aria-label="Add a team-only internal note"
                    ></textarea>
                    <div class="drawer-note-footer">
                        <span id="drawerNoteStatus" class="drawer-note-status" role="status" aria-live="polite"></span>
                        <button type="submit" id="drawerNoteSubmitBtn" class="drawer-note-submit-btn">Add Note</button>
                    </div>
                </form>
            </section>
            ` : ''}
        </div>
    `;

    const metaScrollEl = document.getElementById('detailsMetaScroll');
    if (metaScrollEl && prevMetaScroll > 0) {
        metaScrollEl.scrollTop = prevMetaScroll;
    }

    if (canManageConversationsFlag) {
        const drawerNoteInput = document.getElementById('drawerNoteInput');
        if (drawerNoteInput && prevDraft) {
            drawerNoteInput.value = prevDraft;
        }

        loadInternalNotes(convo.id, { scrollToLatest: false });
    }
}

function parseContactTags(rawTags) {
    if (!rawTags) return [];
    if (Array.isArray(rawTags)) return rawTags.map(t => String(t).trim()).filter(Boolean);
    const str = String(rawTags).trim();
    if (!str) return [];
    if (str.startsWith('[')) {
        try {
            const parsed = JSON.parse(str);
            if (Array.isArray(parsed)) return parsed.map(t => String(t).trim()).filter(Boolean);
        } catch (_) {
            // Fall through to comma-split
        }
    }
    return str.split(',').map(t => t.trim()).filter(Boolean);
}

/* ==========================================================================
   Internal Notes Loading & Submission
   ========================================================================== */
async function loadInternalNotes(conversationId, options = {}) {
    const targetId = Number(conversationId);
    const list = document.getElementById('detailsNotesList');
    const countEl = document.getElementById('detailsNotesCount');
    if (!list || !targetId) return;

    if (!options.silent) {
        list.innerHTML = `<div class="details-notes-state">Loading internal notes...</div>`;
    }

    try {
        const res = await fetch(`/api/conversations/notes/?conversation_id=${encodeURIComponent(targetId)}`);
        const data = await res.json();

        if (Number(selectedConversationId) !== targetId) return;

        if (!res.ok || !data.success || !Array.isArray(data.notes)) {
            throw new Error((data && data.error) || 'Unable to load internal notes.');
        }

        if (countEl) countEl.textContent = String(data.notes.length);

        if (!data.notes.length) {
            list.innerHTML = `<div class="details-notes-state">No internal notes yet. Notes are visible only to your team.</div>`;
            return;
        }

        list.innerHTML = data.notes.map(n => `
            <div class="details-note-item" data-note-id="${Number(n.id)}">
                <div class="details-note-meta">
                    <span class="details-note-author">${escapeHtml(n.user_name || 'Team member')}</span>
                    <span>${formatFullDateTime(n.created_at) || formatClockTime(n.created_at)}</span>
                </div>
                <div class="details-note-text">${escapeHtml(n.content || '')}</div>
            </div>
        `).join('');

        if (options.scrollToLatest) {
            scrollNotesListToBottom(list);
        }
    } catch (err) {
        console.error('Failed to load notes:', err);
        if (Number(selectedConversationId) !== targetId) return;
        list.innerHTML = `
            <div class="details-notes-state error">
                ${escapeHtml(err.message || 'Failed to load internal notes.')}
                <br>
                <button type="button" class="btn-link-retry" onclick="loadInternalNotes(${targetId})">Retry</button>
            </div>
        `;
    }
}

function scrollNotesListToBottom(listEl) {
    const list = listEl || document.getElementById('detailsNotesList');
    if (!list) return;
    list.scrollTop = list.scrollHeight;
    requestAnimationFrame(() => {
        list.scrollTop = list.scrollHeight;
    });
}

function setDrawerNoteStatus(message, type = '') {
    const statusEl = document.getElementById('drawerNoteStatus');
    if (!statusEl) return;
    statusEl.textContent = message || '';
    statusEl.className = type ? `drawer-note-status ${type}` : 'drawer-note-status';
}

async function handleDrawerNoteSubmit() {
    if (!selectedConversationId) return;
    const input = document.getElementById('drawerNoteInput');
    if (!input) return;

    const ok = await submitInternalNote(selectedConversationId, input.value, {
        source: 'drawer',
        inputEl: input
    });

    if (ok) {
        input.focus();
    }
}

async function submitInternalNote(conversationId, rawContent, options = {}) {
    const targetId = Number(conversationId);
    const content = String(rawContent || '').trim();
    const inputEl = options.inputEl || null;

    if (!targetId) return false;
    if (isSubmittingNote) return false;

    if (!content) {
        if (options.source === 'drawer') {
            setDrawerNoteStatus('Enter a note before saving.', 'error');
            if (inputEl) inputEl.focus();
        }
        return false;
    }

    if (content.length > 5000) {
        const msg = 'Note cannot exceed 5000 characters.';
        if (options.source === 'drawer') setDrawerNoteStatus(msg, 'error');
        if (window.showDashboardToast) window.showDashboardToast(msg, 'error');
        return false;
    }

    isSubmittingNote = true;
    const drawerBtn = document.getElementById('drawerNoteSubmitBtn');
    const mainBtn = document.getElementById('composerSendBtn');
    const originalBtnText = drawerBtn ? drawerBtn.textContent : 'Add Note';

    try {
        if (drawerBtn) {
            drawerBtn.disabled = true;
            drawerBtn.textContent = 'Saving...';
        }
        if (mainBtn) mainBtn.disabled = true;
        if (options.source === 'drawer') {
            setDrawerNoteStatus('Saving internal note...', 'loading');
        }

        const res = await fetch('/api/conversations/notes/', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                conversation_id: targetId,
                content: content
            })
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error((data && data.error) || 'Failed to save internal note.');
        }

        if (inputEl) inputEl.value = '';
        await loadInternalNotes(targetId, { silent: true, scrollToLatest: true });

        if (options.source === 'drawer') {
            setDrawerNoteStatus('Note saved', 'success');
            setTimeout(() => {
                const st = document.getElementById('drawerNoteStatus');
                if (st && st.textContent === 'Note saved') {
                    setDrawerNoteStatus('', '');
                }
            }, 3000);
        }

        if (window.showDashboardToast) {
            window.showDashboardToast('Internal note saved.', 'success');
        }
        return true;
    } catch (err) {
        const errMsg = err.message || 'Failed to save internal note.';
        if (options.source === 'drawer') {
            setDrawerNoteStatus(errMsg, 'error');
            if (inputEl) inputEl.focus();
        }
        if (window.showDashboardToast) {
            window.showDashboardToast(errMsg, 'error');
        }
        return false;
    } finally {
        isSubmittingNote = false;
        if (drawerBtn && drawerBtn.isConnected) {
            drawerBtn.disabled = false;
            drawerBtn.textContent = originalBtnText;
        }
        if (mainBtn && mainBtn.isConnected) {
            mainBtn.disabled = false;
        }
    }
}

/* ==========================================================================
   Dual Composer: Live Human Reply & Internal Notes
   ========================================================================== */
function switchComposerMode(mode) {
    composerMode = mode;
    const tabReply = document.getElementById('tabReplyVisitor');
    const tabNote = document.getElementById('tabInternalNote');
    const input = document.getElementById('composerInput');
    const hint = document.getElementById('composerModeHint');

    if (mode === 'reply') {
        if (tabReply) tabReply.classList.add('active');
        if (tabNote) tabNote.classList.remove('active');
        if (input) input.placeholder = 'Type a message to reply to visitor in real time...';
        if (hint) hint.textContent = 'Message sends directly to visitor widget';
    } else {
        if (tabNote) tabNote.classList.add('active');
        if (tabReply) tabReply.classList.remove('active');
        if (input) input.placeholder = 'Add an internal note for team members...';
        if (hint) hint.textContent = 'Visible only to team members';
    }
}

async function handleComposerSubmit(event) {
    event.preventDefault();
    if (!selectedConversationId) return;

    const input = document.getElementById('composerInput');
    const sendBtn = document.getElementById('composerSendBtn');
    if (!input) return;

    const content = input.value.trim();
    if (!content) return;

    try {
        if (composerMode === 'reply') {
            if (sendBtn) sendBtn.disabled = true;
            const res = await fetch('/api/conversations/reply.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    conversation_id: selectedConversationId,
                    message: content
                })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                if (data.code === 'FEATURE_RESTRICTED') {
                    if (window.showDashboardToast) window.showDashboardToast((data.error || 'Human handover is not included in your current plan.') + ' Please upgrade your plan in Billing.', 'warning');
                    return;
                }
                throw new Error(data.error || 'Failed to send reply to visitor.');
            }

            input.value = '';
            if (data.delivery_status === 'retrying') {
                if (window.showDashboardToast) {
                    window.showDashboardToast('Reply saved; external delivery queued for automatic retry.', 'warning');
                }
            } else if (data.delivery_status === 'failed') {
                const safeErr = data.delivery_error ? `: ${data.delivery_error}` : '.';
                if (window.showDashboardToast) {
                    window.showDashboardToast(`Reply saved in inbox, but external delivery failed${safeErr}`, 'warning');
                }
            }
            await selectConversation(selectedConversationId, { preserveScroll: false });
            await loadConversations(true, { skipThreadReload: true });
        } else {
            const ok = await submitInternalNote(selectedConversationId, content, {
                source: 'main',
                inputEl: input
            });
            if (ok && !isProfileDrawerOpen) {
                openContactProfileDrawer(document.getElementById('threadProfileTrigger'));
            }
        }
    } catch (err) {
        if (window.showDashboardToast) window.showDashboardToast(err.message || 'Error processing message', 'error');
    } finally {
        if (sendBtn) sendBtn.disabled = false;
    }
}

function handleStickyNoteSubmit(event) {
    handleComposerSubmit(event);
}

/* ==========================================================================
   Conversation Status, Read State & Assignment Actions
   ========================================================================== */
async function updateConversationStatus(conversationId, action) {
    const validActions = ['resolve', 'reopen', 'handover', 'transfer_to_human', 'return_to_ai', 'mark_read', 'mark_unread'];
    const targetId = Number(conversationId);
    if (!targetId || !validActions.includes(action)) return;

    try {
        const res = await fetch('/api/conversations/status/', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                conversation_id: targetId,
                action: action
            })
        });

        const data = await res.json();
        if (!res.ok || !data.success) {
            if (data.code === 'FEATURE_RESTRICTED') {
                if (window.showDashboardToast) window.showDashboardToast((data.error || 'This feature is not included in your plan.') + ' Please upgrade your plan in Billing.', 'warning');
                return;
            }
            throw new Error(data.error || 'Failed to update status.');
        }

        const isReadAction = action === 'mark_read' || action === 'mark_unread';
        if (isReadAction && currentConversation && Number(currentConversation.id) === targetId) {
            currentConversation.is_read = action === 'mark_read';
        }

        if ((data.capacity_warning || data.warning || data.unassigned_fallback) && window.showDashboardToast) {
            window.showDashboardToast(
                data.warning || data.capacity_warning?.message || 'Conversation placed in Unassigned Human Queue.',
                'warning'
            );
        }

        await loadTeamMembers();
        await loadConversations(true, {
            skipThreadReload: isReadAction || selectedConversationId !== targetId,
            skipMarkRead: action === 'mark_unread'
        });

        if (!isReadAction && selectedConversationId === targetId) {
            await selectConversation(targetId, { preserveScroll: true });
        }
    } catch (err) {
        if (window.showDashboardToast) window.showDashboardToast(err.message || 'Error updating status', 'error');
    }
}

async function transferToHuman(conversationId) {
    await updateConversationStatus(conversationId, 'handover');
}

async function returnToAi(conversationId) {
    await updateConversationStatus(conversationId, 'return_to_ai');
}

async function assignConversation(conversationId, userId) {
    const targetId = Number(conversationId);
    try {
        const res = await fetch('/api/conversations/assign/', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                conversation_id: targetId,
                user_id: userId ? Number(userId) : null
            })
        });

        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.error || 'Failed to update assignee.');
        }

        if ((data.capacity_warning || data.warning) && window.showDashboardToast) {
            window.showDashboardToast(data.warning || data.capacity_warning?.message, 'warning');
        }

        await loadTeamMembers();
        if (currentConversation && Number(currentConversation.id) === targetId && data.conversation) {
            currentConversation.assigned_user_id = data.conversation.assigned_user_id;
            currentConversation.assigned_user_name = data.conversation.assigned_user_name;
            renderThreadHeader(currentConversation);
            if (isProfileDrawerOpen) {
                renderConversationDetailsSidebar(currentConversation);
            }
        }

        await loadConversations(true, { skipThreadReload: true });
    } catch (err) {
        if (window.showDashboardToast) window.showDashboardToast(err.message || 'Error updating assignee', 'error');
    }
}

/* ==========================================================================
   Automatic Chat Translation Toggle
   ========================================================================== */
let translationsCache = {};

async function toggleTranslation(messageId) {
    const bubble = document.getElementById(`msgBubble_${messageId}`);
    const btn = document.getElementById(`transBtn_${messageId}`);
    if (!bubble || !btn) return;

    const originalText = bubble.getAttribute('data-original') || bubble.textContent.trim();

    if (btn.getAttribute('data-translated') === 'true') {
        bubble.textContent = originalText;
        btn.textContent = '🌐 Translate';
        btn.removeAttribute('data-translated');
        return;
    }

    if (translationsCache[messageId]) {
        bubble.textContent = translationsCache[messageId];
        btn.textContent = '↩ View Original';
        btn.setAttribute('data-translated', 'true');
        return;
    }

    try {
        btn.textContent = 'Translating...';
        btn.disabled = true;

        const res = await fetch('/api/conversations/translate.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ message_id: messageId })
        });
        const data = await res.json();

        if (!res.ok || !data.success) {
            if (data.code === 'FEATURE_RESTRICTED') {
                if (window.showDashboardToast) window.showDashboardToast((data.error || 'Chat Translation is not included in your current plan.') + ' Please upgrade to Enterprise to enable Automatic Chat Translation.', 'warning');
                btn.textContent = '🌐 Translate';
                return;
            }
            throw new Error(data.error || 'Translation failed');
        }

        const translatedText = data.translated_text || data.translation || originalText;
        translationsCache[messageId] = translatedText;
        bubble.textContent = translatedText;
        btn.textContent = `↩ Original (${data.detected_language ? data.detected_language.toUpperCase() + ' → EN' : 'Translated'})`;
        btn.setAttribute('data-translated', 'true');
    } catch (err) {
        if (window.showDashboardToast) window.showDashboardToast(err.message || 'Translation failed', 'error');
        btn.textContent = '🌐 Translate';
    } finally {
        btn.disabled = false;
    }
}

/* ==========================================================================
   Utility Functions & SVG Helpers
   ========================================================================== */
function getChannelBadgeHtml(channelName) {
    const channel = String(channelName || 'Website Chat').toLowerCase();

    if (channel.includes('whatsapp')) {
        return `
            <span class="convo-channel-badge channel-whatsapp">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.582 2.128 2.182-.573c.978.58 1.911.928 3.145.929 3.178 0 5.767-2.587 5.768-5.766.001-3.187-2.575-5.77-5.764-5.771zm3.392 8.244c-.144.405-.837.774-1.17.824-.312.045-.694.044-2.18-.553-1.898-.762-3.13-2.697-3.224-2.824-.093-.127-.775-1.033-.775-1.969 0-.936.491-1.397.666-1.587.175-.19.382-.238.51-.238.127 0 .254.002.366.007.118.005.277-.045.433.329.162.388.553 1.348.602 1.447.049.099.082.215.016.346-.066.133-.1.215-.198.33-.099.115-.208.257-.297.346-.099.098-.202.205-.087.402.115.197.512.845 1.099 1.368.756.673 1.393.882 1.59.98.197.098.312.082.427-.049.115-.131.492-.574.623-.771.131-.197.262-.164.442-.098.18.066 1.146.541 1.343.64.197.098.328.147.377.23.049.082.049.475-.095.88z"/>
                </svg>
                WhatsApp
            </span>
        `;
    }

    if (channel.includes('instagram')) {
        return `
            <span class="convo-channel-badge channel-instagram">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <rect x="2" y="2" width="20" height="20" rx="5" ry="5"></rect>
                    <path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"></path>
                    <line x1="17.5" y1="6.5" x2="17.51" y2="6.5"></line>
                </svg>
                Instagram
            </span>
        `;
    }

    if (channel.includes('facebook') || channel.includes('messenger')) {
        return `
            <span class="convo-channel-badge channel-facebook">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"></path>
                </svg>
                Messenger
            </span>
        `;
    }

    if (channel.includes('telegram')) {
        return `
            <span class="convo-channel-badge channel-telegram">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path d="M21.928 2.552a1.5 1.5 0 0 0-1.637-.291L2.83 9.774a1.5 1.5 0 0 0-.087 2.768l4.897 2.115 1.848 5.674a1.5 1.5 0 0 0 2.456.56l2.946-2.652 4.673 3.424a1.5 1.5 0 0 0 2.378-.868L23.957 4.14a1.5 1.5 0 0 0-.029-.588zM9.54 13.918l8.36-6.425-6.732 7.747-.323 3.018-1.305-4.34z"/>
                </svg>
                Telegram
            </span>
        `;
    }

    return `
        <span class="convo-channel-badge channel-website">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <circle cx="12" cy="12" r="10"></circle>
                <line x1="2" y1="12" x2="22" y2="12"></line>
                <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path>
            </svg>
            Website Chat
        </span>
    `;
}

function getVisitorIconSvg(size = 18) {
    return `
        <svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
            <circle cx="12" cy="7" r="4"></circle>
        </svg>
    `;
}

function getInitials(name) {
    if (!name || typeof name !== 'string') return 'U';
    const parts = name.trim().split(/\s+/);
    if (parts.length >= 2) {
        return (parts[0][0] + parts[1][0]).toUpperCase();
    }
    return name.slice(0, 2).toUpperCase();
}

function getAvatarColor(name) {
    const palettes = [
        'background: #eef2ff; color: #4f46e5;',
        'background: #ecfdf5; color: #059669;',
        'background: #fffbeb; color: #d97706;',
        'background: #eff6ff; color: #2563eb;',
        'background: #fdf2f8; color: #db2777;',
        'background: #f5f3ff; color: #7c3aed;'
    ];

    let hash = 0;
    for (let i = 0; i < (name || '').length; i++) {
        hash = (hash << 5) - hash + name.charCodeAt(i);
        hash |= 0;
    }
    const idx = Math.abs(hash) % palettes.length;
    return palettes[idx];
}

function formatRelativeTime(val) {
    if (!val) return '';
    const date = new Date(String(val).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return '';

    const diffMs = Date.now() - date.getTime();
    const diffMins = Math.floor(diffMs / 60000);
    if (diffMins < 1) return 'Just now';
    if (diffMins < 60) return `${diffMins} min ago`;

    const diffHours = Math.floor(diffMins / 60);
    if (diffHours < 24) return `${diffHours} hour${diffHours > 1 ? 's' : ''} ago`;

    const diffDays = Math.floor(diffHours / 24);
    if (diffDays < 7) return `${diffDays}d ago`;

    return date.toLocaleDateString('en-IN', { month: 'short', day: 'numeric' });
}

function formatClockTime(val) {
    if (!val) return '';
    const date = new Date(String(val).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return '';
    return date.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', hour12: true });
}

function formatFullDateTime(val) {
    if (!val) return '';
    const date = new Date(String(val).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return '';
    return date.toLocaleString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
        hour12: true
    });
}

function capitalizeFirst(val) {
    const str = String(val || '').trim();
    if (!str) return '';
    return str.charAt(0).toUpperCase() + str.slice(1);
}

function escapeHtml(val) {
    return String(val || '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
}
