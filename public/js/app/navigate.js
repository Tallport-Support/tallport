import { toast } from 'fruitui/preact';
import { api, appUpdated, result } from './api.js';
import { appConfig, label } from './config.js';
import * as store from './store.js';
import { current, view, openFolder as showFolder, refreshSoon, rowIds, whenKnown } from './list.js';
import { available } from './messages.js';

/*
 * Conversations and folders opened in place beside the list: a row, Newer and Older, a folder in
 * the sidebar, Back and Forward. The rest of the page stays; the address, the title and the page's
 * data follow, and the server hears of it (Conversation/open, Folder/select). Offline, only what
 * the browser keeps opens. After an update (the API's session changed) the page loads anew instead.
 */

// The app's codes (App\Conversation).
const ACTIVE = 1;
const DRAFT = 1;

let openSeq = 0;
let openTimer = null;

const offline = () => navigator.onLine === false;

/** A conversation's address beside a folder (App\Misc\Addresses), else its link to share. */
export function conversationUrl(conversation, folderId = view.value.folderId) {
    const folder = folderId ? store.folders.value[folderId] : null;
    return folder ? folder.url + '/' + conversation.number : appConfig().urls.conversation.replace(':id', conversation.id);
}

/** The conversation last opened in a folder, which it opens at again (as the server remembers). */
function remembered(folderId, id = null) {
    try {
        const opened = JSON.parse(sessionStorage.getItem('tallport_folder_opened') || '{}');
        if (id) {
            opened[folderId] = id;
            sessionStorage.setItem('tallport_folder_opened', JSON.stringify(opened));
        }
        return opened[folderId] || null;
    } catch (error) {
        return null;
    }
}

function unavailable() {
    const notice = document.querySelector('.app-offline');
    toast(notice ? notice.getAttribute('data-unavailable') : label('error'), { tone: 'danger' });
}

/** The sidebar and the page say which folder is open; the list's search looks in its mailbox. */
function markFolder(folderId) {
    const folder = store.folders.value[folderId];
    document.querySelectorAll('.app-sidebar a[data-folder_id][aria-current]').forEach(link => link.removeAttribute('aria-current'));
    const link = document.querySelector('.app-sidebar a[data-folder_id="' + folderId + '"]');
    if (link) {
        link.setAttribute('aria-current', 'page');
    }
    const mailboxId = folder && folder.mailboxId ? folder.mailboxId : folderId;
    document.body.setAttribute('data-mailbox_id', mailboxId);
    document.body.setAttribute('data-folder_id', folderId);
    const search = document.querySelector('.conv-list-search');
    let scope = search ? search.querySelector('input[name="f[mailbox]"]') : null;
    if (search && Number(mailboxId) > 0) {
        if (!scope) {
            scope = document.createElement('input');
            scope.type = 'hidden';
            scope.name = 'f[mailbox]';
            search.prepend(scope);
        }
        scope.value = mailboxId;
    } else if (scope) {
        scope.remove();
    }
}

/** Without a conversation (an empty folder), the page hides the toolbar and the customer (style.css). */
function workspaceEmpty(empty) {
    const workspace = document.querySelector('.app-workspace');
    if (workspace) {
        workspace.classList.toggle('app-workspace--empty', empty);
    }
}

function conversationTitle(conversation) {
    return '#' + conversation.number + ' ' + conversation.subject + (conversation.customer.id ? ' - ' + conversation.customer.name : '');
}

/** The page says which conversation is open (realtime.js, modules); the title and the address follow. */
function showConversation(id, folderId, history) {
    const conversation = store.conversation(id);
    document.body.setAttribute('data-conversation_id', id);
    document.body.removeAttribute('data-page-url');
    if (conversation) {
        document.body.setAttribute('data-mailbox_id', conversation.mailboxId);
    }
    if (folderId) {
        document.body.setAttribute('data-folder_id', folderId);
    }
    const address = conversation ? conversationUrl(conversation, folderId) : appConfig().urls.conversation.replace(':id', id);
    const state = { tallport_conversation: { id: Number(id), folder_id: folderId || '' }, tallport_folder: { folder_id: folderId || '' } };
    if (history === 'push') {
        window.history.pushState(state, '', address);
    } else {
        window.history.replaceState({ ...(window.history.state || {}), ...state }, '', address);
    }
    if (conversation) {
        document.title = conversationTitle(conversation);
        document.dispatchEvent(new CustomEvent('tallport:conversation-opened', { detail: {
            id: Number(id), mailbox_id: Number(conversation.mailboxId), folder_id: folderId, url: address, title: document.title, version: conversation.paneVersion,
        } }));
    }
}

/** Told to the server after a moment without another (switching quickly tells only the last). */
function openLater(id, folderId) {
    clearTimeout(openTimer);
    if (offline()) {
        return;
    }
    openTimer = setTimeout(async () => {
        try {
            const opened = result(await api([['Conversation/open', { id, folderId: folderId || null }, 'open']]), 'open');
            // It was unread: the lists and the sidebar's counts follow.
            if (opened.wasUnread) {
                window.TallportInbox && window.TallportInbox.changed();
                refreshSoon();
            }
        } catch (error) {
            // Not theirs to see (any more): nothing more to do; the pane says what it can.
        }
    }, 200);
}

/** Another conversation in place beside the list ({ folderId, history: 'push' or 'replace' }). */
export async function openConversation(id, { folderId = view.value.folderId, history = 'push' } = {}) {
    id = String(id);
    const conversation = store.conversation(id);
    if (appUpdated() || (conversation && conversation.state === DRAFT)) {
        // A draft is written on its own page.
        window.location.href = conversation ? conversationUrl(conversation, folderId) : appConfig().urls.conversation.replace(':id', id);
        return;
    }
    const seq = ++openSeq;
    if (offline() && !(await available(id))) {
        unavailable();
        return;
    }
    if (seq !== openSeq) {
        return;
    }
    current.value = id;
    workspaceEmpty(false);
    remembered(folderId, id);
    showConversation(id, folderId, history);
    if (!conversation && !offline()) {
        // Not known here yet: fetched, then the page follows.
        store.refresh([id]).then(() => {
            const now = store.conversation(id);
            if (seq !== openSeq || !now) {
                return;
            }
            if (now.state === DRAFT) {
                window.location.href = conversationUrl(now, folderId);
                return;
            }
            showConversation(id, folderId, 'replace');
        }, () => {});
    }
    openLater(id, folderId);
}

/** A folder without a conversation open: as its page. */
function showNone(folder) {
    current.value = null;
    workspaceEmpty(true);
    document.body.removeAttribute('data-conversation_id');
    document.body.setAttribute('data-page-url', folder.url);
    const mailbox = folder.mailboxId ? store.mailboxes.value[folder.mailboxId] : null;
    const link = document.querySelector('.app-folder-link[data-folder_id="' + folder.id + '"]');
    const count = Number((link || document.body).getAttribute('data-unread-count') || 0);
    document.title = (count ? '(' + count + ') ' : '') + folder.name + ' - ' + (mailbox ? mailbox.name : label('all_mailboxes')) + ' - ' + appConfig().app_name;
    const state = { ...(window.history.state || {}), tallport_folder: { folder_id: folder.id } };
    delete state.tallport_conversation;
    window.history.replaceState(state, '', folder.url);
}

/**
 * Another folder in place: its list at once when known, at the conversation it opens at (wanted,
 * else the one last open in it, else its first), or without one when it's empty.
 */
export async function openFolder(folderId, { history = 'push', wanted = null } = {}) {
    folderId = String(folderId);
    const folder = store.folders.value[folderId];
    if (!folder) {
        return false;
    }
    if (appUpdated()) {
        window.location.href = folder.url;
        return true;
    }
    const seq = ++openSeq;
    const off = offline();
    let opened = showFolder(folderId, { wanted, remembered: remembered(folderId), onlyKnown: off });
    if (!opened && off) {
        unavailable();
        return false;
    }
    markFolder(folderId);
    if (history === 'push') {
        window.history.pushState({ tallport_folder: { folder_id: folderId } }, '', folder.url);
    }
    if (!off) {
        api([['Folder/select', { id: folderId }, 'select']]).catch(() => {});
    }
    if (!opened) {
        await whenKnown();
        if (seq !== openSeq) {
            return true;
        }
        opened = showFolder(folderId, { wanted, remembered: remembered(folderId) });
    }
    if (opened && opened.id && (!off || (await available(String(opened.id))))) {
        if (seq === openSeq) {
            openConversation(String(opened.id), { folderId, history: 'replace' });
        }
    } else if (seq === openSeq) {
        showNone(folder);
    }
    return true;
}

/**
 * On to the next conversation after it left the folder (or is gone): the one below it in the list
 * as it was (rows; with activeOnly the next active one), else the folder.
 */
export function openNext(id, { rows = rowIds(), activeOnly = false } = {}) {
    const below = rows.slice(rows.indexOf(String(id)) + 1).map(store.conversation)
        .filter(conversation => conversation && conversation.id !== String(id) && (!activeOnly || conversation.status === ACTIVE));
    const folderId = view.value.folderId;
    if (below.length) {
        openConversation(below[0].id, { folderId });
    } else if (folderId) {
        openFolder(folderId, { history: 'replace' });
    }
}

/** Where a conversation shows beside the list (not a narrow window's list page). */
function beside() {
    const content = document.getElementById('app-content');
    return !!document.querySelector('[data-app-pane]') && !!document.querySelector('[data-app-list]') && !!content && content.getClientRects().length > 0;
}

const plainClick = event => event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;

let folderFocus = null;

export function listen() {
    document.addEventListener('click', event => {
        // A row of the list: in place where the conversation shows beside it.
        const row = event.target.closest && event.target.closest('[data-app-list] a.conv-row__link[data-conversation_id]');
        if (row && !event.defaultPrevented && plainClick(event) && row.target !== '_blank' && beside()) {
            event.preventDefault();
            openConversation(row.getAttribute('data-conversation_id'), { folderId: view.value.folderId });
            return;
        }
        // A folder in the sidebar: in place beside the list, else (a narrow window, a page without a
        // list) its page, marked at once and keeping the focus.
        const link = event.target.closest && event.target.closest('a.app-folder-link[data-folder_id]');
        if (!link || event.defaultPrevented || !plainClick(event)) {
            return;
        }
        event.preventDefault();
        const folderId = link.getAttribute('data-folder_id');
        if (!beside() || window.matchMedia('(max-width: 900px)').matches) {
            if (offline()) {
                unavailable();
                return;
            }
            markFolder(folderId);
            folderFocus = document.activeElement === link ? folderId : null;
            if (document.querySelector('[data-app-list]')) {
                showFolder(folderId, {});
            }
            window.Livewire ? window.Livewire.navigate(link.href) : (window.location.href = link.href);
            return;
        }
        openFolder(folderId);
    });

    // Back and Forward between conversations and folders opened in place.
    window.addEventListener('popstate', event => {
        const state = event.state || {};
        if (!document.querySelector('[data-app-pane]') || !(state.tallport_folder || state.tallport_conversation)) {
            return;
        }
        const folderId = state.tallport_folder ? String(state.tallport_folder.folder_id || '') : '';
        if (folderId && folderId !== view.value.folderId) {
            openFolder(folderId, { history: null, wanted: state.tallport_conversation ? String(state.tallport_conversation.id) : null });
        } else if (state.tallport_conversation) {
            openConversation(String(state.tallport_conversation.id), { folderId: folderId || view.value.folderId, history: 'replace' });
        } else if (folderId) {
            openFolder(folderId, { history: null });
        }
    });

    // Offline: what the browser keeps still shows; what needs the server is disabled (each part
    // of the app says so itself), and the page says why.
    const notice = () => document.querySelectorAll('.app-offline').forEach(element => {
        element.hidden = !offline();
    });
    window.addEventListener('offline', notice);
    window.addEventListener('online', notice);

    // Each page (also one opened with wire:navigate).
    let first = true;
    document.addEventListener('livewire:navigated', () => {
        const firstPage = first;
        first = false;
        notice();
        const focused = folderFocus && document.querySelector('.app-sidebar a[data-folder_id="' + folderFocus + '"]');
        folderFocus = null;
        if (focused) {
            focused.focus({ preventScroll: true });
        }
        if (!document.querySelector('[data-app-pane]')) {
            return;
        }
        const id = document.body.getAttribute('data-conversation_id');
        const folderId = document.body.getAttribute('data-folder_id') || '';
        // Back to this page after others opened in place opens it again (with Livewire's own entry kept).
        const state = { ...(window.history.state || {}), tallport_folder: { folder_id: folderId } };
        if (id) {
            state.tallport_conversation = { id: Number(id), folder_id: folderId };
            remembered(folderId, id);
        }
        window.history.replaceState(state, '');
        if (!id) {
            workspaceEmpty(true);
            return;
        }
        workspaceEmpty(false);
        // Shown after wire:navigate (perhaps prefetched on hover): now it's seen
        // (ConversationsController::view() does this for a page loaded in full).
        if (!firstPage) {
            const notificationId = new URLSearchParams(window.location.search).get('mark_as_read');
            clearTimeout(openTimer);
            api([['Conversation/open', { id, folderId: folderId || null, notificationId: notificationId || null }, 'open']]).then(responses => {
                if (result(responses, 'open').wasUnread) {
                    window.TallportInbox && window.TallportInbox.changed();
                    refreshSoon();
                }
            }).catch(() => {});
        }
        if (new URLSearchParams(window.location.search).get('print')) {
            setTimeout(() => window.print(), 300);
        }
    });
}
