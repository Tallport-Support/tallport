import { toast } from 'fruitui/preact';
import { appConfig, label } from './config.js';
import * as store from './store.js';
import { rowIds, view } from './list.js';
import { go } from './router.js';

/*
 * Conversations and folders opened from the app's parts (Newer and Older, after a change, after
 * sending), at their addresses: the router draws them in place (inboxpage.js). And what every page
 * does: offline, it says so; printed, it prints.
 */

// The app's codes (App\Conversation).
const ACTIVE = 1;

const offline = () => navigator.onLine === false;

/** A conversation's address beside a folder (App\Misc\Addresses), else its link to share. */
export function conversationUrl(conversation, folderId = view.value.folderId) {
    const folder = folderId ? store.folders.value[folderId] : null;
    return folder ? folder.url + '/' + conversation.number : appConfig().urls.conversation.replace(':id', conversation.id);
}

/** Its window's title (as conversations/view's): the number, the subject and the customer. */
export function conversationTitle(conversation) {
    const customer = conversation.customer.id ? conversation.customer.name || conversation.customer.email : '';
    return '#' + conversation.number + ' ' + conversation.subject + (customer ? ' - ' + customer : '');
}

/** The conversation last opened in a folder, which it opens at again (as the server remembers); with id, it's that one now. */
export function remembered(folderId, id = null) {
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

/** Offline, what isn't kept here: the page says it can't show it. */
export function unavailable() {
    const notice = document.querySelector('.app-offline');
    toast(notice ? notice.getAttribute('data-unavailable') : label('error'), { tone: 'danger' });
}

/** Another conversation beside the list ({ folderId, history: 'push' or 'replace' }). */
export async function openConversation(id, { folderId = view.value.folderId, history = 'push' } = {}) {
    id = String(id);
    let conversation = store.conversation(id);
    if (!conversation && !offline()) {
        // Not known here yet: its number for its address beside the folder.
        await store.refresh([id]).catch(() => {});
        conversation = store.conversation(id);
    }
    return go(conversation ? conversationUrl(conversation, folderId) : appConfig().urls.conversation.replace(':id', id), { replace: history === 'replace' });
}

/** Another folder, at the conversation it opens at. */
export function openFolder(folderId, { history = 'push' } = {}) {
    const folder = store.folders.value[String(folderId)];
    return folder ? go(folder.url, { replace: history === 'replace' }) : Promise.resolve();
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

export function listen() {
    // Offline: what the browser keeps still shows; what needs the server is disabled (each part
    // of the app says so itself), and the page says why.
    const notice = () => document.querySelectorAll('.app-offline').forEach(element => {
        element.hidden = !offline();
    });
    window.addEventListener('offline', notice);
    window.addEventListener('online', notice);

    // Each page (also one opened with wire:navigate); a conversation printed (conversations/view).
    document.addEventListener('livewire:navigated', () => {
        notice();
        if (document.querySelector('[data-app-pane]') && new URLSearchParams(window.location.search).get('print')) {
            setTimeout(() => window.print(), 300);
        }
    });
}
