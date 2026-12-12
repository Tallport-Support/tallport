import { render } from 'preact';
import { html } from 'htm/preact';
import * as store from './store.js';
import { List, view, current, openFolder, refreshSoon, seedList, start, rowIds } from './list.js';

/*
 * The app the browser runs (App\Misc\BrowserApp): for now a folder's list of conversations, drawn
 * here on the mailbox and conversation pages (conversations/partials/app_list). The page's other
 * parts (Livewire, conversations.js) reach it through window.TallportApp.
 */

let mounted = null;
let started = false;

function once() {
    if (started) {
        return;
    }
    started = true;
    store.listen();
    start();
    // The browser's copy, read once inbox.js has started (the page loaded): lists it holds whole
    // are then drawn from it.
    if (window.TallportInbox) {
        window.TallportInbox.ready.then(() => store.fromCopy());
    }
    const livewire = () => {
        // Changed elsewhere (the open conversation's toolbar): those conversations anew.
        window.Livewire.on('conversation-changed', event => {
            const data = Array.isArray(event) ? event[0] : event;
            store.refresh(((data && data.ids) || []).map(String));
        });
        // New messages (realtime.js), a conversation read by opening it (ConversationPane).
        window.Livewire.on('conversations-changed', refreshSoon);
    };
    if (window.Livewire) {
        livewire();
    } else {
        document.addEventListener('livewire:init', livewire, { once: true });
    }
}

/** The list on this page (each page wire:navigate shows has its own). */
function mount() {
    const host = document.querySelector('[data-app-list]');
    if (mounted && mounted !== host) {
        render(null, mounted);
        mounted = null;
    }
    if (!host || host === mounted) {
        return;
    }
    once();
    const data = document.querySelector('.app-list-data');
    let responses = [];
    try {
        responses = data ? JSON.parse(data.textContent) : [];
    } catch (error) {
        // The list comes from the copy or the API.
    }
    const query = store.seed(responses);
    seedList(host.dataset.folderId, query);
    view.value = { folderId: String(host.dataset.folderId), filter: view.value.folderId === String(host.dataset.folderId) ? view.value.filter : { unread: false, status: null, assigneeId: null } };
    // The conversation beside it: the page's (kept current by conversations.js, also in a page
    // Livewire restores on Back), else the one it was rendered with.
    current.value = document.body.getAttribute('data-conversation_id') || host.dataset.currentId || null;
    // A page restored from Livewire's history: drawn anew.
    host.textContent = '';
    render(html`<${List} />`, host);
    mounted = host;
}

window.TallportApp = {
    /** Another folder in place: the conversation it opens at ({ id, url }, id 0: none), or null when not known yet. */
    openFolder: (folderId, options) => openFolder(folderId, options || {}),
    /** The conversation open beside the list. */
    current: id => {
        current.value = id ? String(id) : null;
    },
    /** A change shown at once ({ property: value }, as Conversation/set's patches); returns its end. */
    preview: (id, patch) => store.preview({ [String(id)]: patch }),
    /** Conversations fetched anew (changed elsewhere). */
    refresh: ids => store.refresh(ids.map(String)),
    /** The rows' IDs, in order. */
    rows: () => rowIds(),
};

mount();
document.addEventListener('livewire:navigated', mount);
