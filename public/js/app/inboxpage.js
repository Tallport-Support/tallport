import { html } from 'htm/preact';
import { useLayoutEffect } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Alert, Search } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, result } from './api.js';
import * as store from './store.js';
import { List, available as listAvailable, current, picking, view, openFolder as showFolder, refreshSoon, whenKnown } from './list.js';
import { Pane } from './pane.js';
import { Toolbar } from './toolbar.js';
import { Inspector, InspectorBar } from './inspector.js';
import { ListToolbar } from './listbar.js';
import * as messages from './messages.js';
import { route } from './router.js';
import { draftPage } from './new.js';
import { conversationTitle, conversationUrl, remembered, unavailable } from './navigate.js';
import { sidebarFolders, unreadIn } from './sidebar.js';

/*
 * The inbox: a folder's list of conversations (list.js) with its toolbar (listbar.js) and search,
 * and the open conversation beside it (pane.js) with its toolbar and customer (toolbar.js,
 * inspector.js), drawn by the router in place of the app's other pages and of each other: a row, a
 * folder in the sidebar, Newer and Older, Back and Forward. Its addresses are the server's
 * (App\Misc\Addresses): a folder's, a conversation's beside it (perhaps at a message), and the link
 * to share (beside the conversation's own folder). It shows what the app knows (the browser's copy
 * as the page loads), else what the API says. The server hears what's opened (Conversation/open,
 * Folder/select). A draft conversation opens in its composer (new.js); a conversation printed or
 * embedded (?print=1, ?x_embed=1) alone, in the window without the app.
 */

const DRAFT = 1;

const urls = () => appConfig().urls;
const offline = () => navigator.onLine === false;
const narrow = () => window.matchMedia('(max-width: 900px)').matches;
const path = address => new URL(address, window.location.href).pathname.replace(/\/$/, '');

/** The alerts above the list (appConfig().alerts), those not closed. */
const alerts = signal(null);

/** The main.js work the inbox needs (the store and lists kept current), started once. */
let starting = () => {};
let opening = 0;
let openTimer = null;
/** Whether the inbox is the page shown. */
let showing = false;
/** The folder the server heard of last: where the user works (Folder/select). */
let selected = null;

/** The folder an address names (its path), as the app knows it: from the store, else the sidebar's. */
function folderAt(address) {
    const wanted = path(address);
    const known = Object.values(store.folders.value).find(folder => path(folder.url) === wanted);
    if (known) {
        return known.id;
    }
    const shown = sidebarFolders().find(folder => path(folder.url) === wanted);
    return shown ? shown.id : null;
}

/** A mailbox's address without a folder (/mailbox/support, older /mailbox/1): its Unassigned. */
function unassignedOf(mailbox) {
    const word = appConfig().folder_words[0];
    const base = path(urls().mailbox.replace(':id', encodeURIComponent(mailbox)));
    const found = folderAt(base + '/' + word);
    if (found || !/^\d+$/.test(mailbox)) {
        return found;
    }
    const folder = Object.values(store.folders.value).find(item => String(item.mailboxId) === mailbox && path(item.url).endsWith('/' + word));
    if (folder) {
        return folder.id;
    }
    const shown = sidebarFolders().find(item => item.mailboxId === mailbox && path(item.url).endsWith('/' + word));
    return shown ? shown.id : null;
}

/** Folders, mailboxes and people, when the app doesn't know them yet: the browser's copy's, else the API's. */
async function knowOthers() {
    await store.copied();
    if (Object.keys(store.folders.value).length) {
        return true;
    }
    if (offline()) {
        return false;
    }
    await store.refreshOthers();
    return true;
}

/** A folder by the ID find() gives, or null; one the app doesn't know (made since the browser's copy) once the API is asked. */
async function folderBy(find) {
    const known = store.folders.value[find()];
    if (known || offline()) {
        return known || null;
    }
    await store.refreshOthers();
    return store.folders.value[find()] || null;
}

/** A conversation by the number its address shows, in a folder's mailbox (any, for All Mailboxes). */
async function byNumber(number, folder) {
    const mailboxId = Number(folder.id) > 0 ? String(folder.mailboxId) : null;
    const known = store.all().find(conversation => String(conversation.number) === number && (!mailboxId || String(conversation.mailboxId) === mailboxId));
    if (known || offline()) {
        return known || null;
    }
    const responses = await api([
        ['Conversation/query', { filter: mailboxId ? { number, mailboxId } : { number }, limit: 1 }, 'q'],
        ['Conversation/get', { '#ids': { resultOf: 'q', name: 'Conversation/query', path: '/ids' } }, 'g'],
    ]);
    const list = result(responses, 'g').list;
    store.put(list);
    return list[0] || null;
}

/** The Drafts folder a draft conversation is in (its mailbox's), as the app knows it. */
function draftsOf(conversation) {
    const type = appConfig().folder_types.drafts;
    const folder = Object.keys(conversation.folderIds || {}).map(id => store.folders.value[id])
        .find(known => known && known.type === type && String(known.mailboxId) === String(conversation.mailboxId));
    return folder ? folder.id : null;
}

/**
 * What an address opens: { folderId (null: in none), id, threadId, opened (the server heard of it) },
 * a draft conversation ({ draft, folderId }), or null for the server's page (one that isn't theirs,
 * an address the app doesn't know), or { stay } offline when it's not kept here.
 */
async function target(params, url) {
    const hash = /^#thread-(\d+)$/.exec(url.hash || '');
    const threadId = params.thread || (hash ? hash[1] : null);
    if (!(await knowOthers())) {
        return { stay: true };
    }
    // The link to share: beside the conversation's own folder (Conversation/open says which).
    if (params.id) {
        if (offline()) {
            const kept = store.conversation(params.id);
            return kept && kept.state !== DRAFT && (await messages.available(params.id))
                ? { folderId: view.value.folderId || null, id: params.id, threadId, opened: false } : { stay: true };
        }
        const responses = await api([
            ['Conversation/open', { id: params.id, folderId: null, notificationId: params.mark_as_read || null }, 'open'],
            ['Conversation/get', { ids: [params.id] }, 'get'],
        ]);
        const opened = result(responses, 'open');
        store.put(result(responses, 'get').list);
        if (opened.wasUnread) {
            changed();
        }
        const conversation = store.conversation(params.id);
        if (conversation && conversation.state === DRAFT) {
            return { draft: conversation, folderId: draftsOf(conversation) };
        }
        const folder = opened.folderId ? await folderBy(() => opened.folderId) : null;
        return conversation && { folderId: folder ? folder.id : null, id: params.id, threadId, opened: true };
    }
    const folder = await folderBy(() => (params.folder
        ? folderAt(path(url.href).split('/').slice(0, params.number ? -(params.thread ? 2 : 1) : undefined).join('/'))
        : unassignedOf(params.mailbox)));
    if (!folder) {
        return null;
    }
    if (offline() && !listAvailable(folder.id)) {
        return { stay: true };
    }
    if (!params.number) {
        return { folderId: folder.id, id: null, threadId: null, opened: false };
    }
    let conversation = await byNumber(params.number, folder);
    if (conversation && conversation.state === DRAFT && !store.fresh.value && !offline()) {
        // A draft in a copy of before: it may have been sent since.
        await store.refresh([conversation.id]);
        conversation = store.conversation(conversation.id);
    }
    if (!conversation) {
        return offline() ? { stay: true } : null;
    }
    if (offline() && (conversation.state === DRAFT || !(await messages.available(conversation.id)))) {
        return { stay: true };
    }
    if (conversation.state === DRAFT) {
        return { draft: conversation, folderId: folder.id };
    }
    return { folderId: folder.id, id: conversation.id, threadId, opened: false };
}

/** It was unread: the lists and the sidebar's counts follow. */
function changed() {
    window.TallportInbox && window.TallportInbox.changed();
    refreshSoon();
}

/** Told to the server after a moment without another (switching quickly tells only the last). */
function openLater(id, folderId, notificationId = null) {
    clearTimeout(openTimer);
    if (offline()) {
        return;
    }
    openTimer = setTimeout(async () => {
        try {
            const opened = result(await api([['Conversation/open', { id, folderId: folderId || null, notificationId }, 'open']]), 'open');
            if (opened.wasUnread) {
                changed();
            }
        } catch (error) {
            // Not theirs to see (any more): nothing more to do; the pane says what it can.
        }
    }, 200);
}

/** The window's title: the conversation's, else the folder's (with how many are unread). */
function titleOf(folderId, id) {
    const conversation = id ? store.conversation(id) : null;
    if (conversation) {
        return conversationTitle(conversation);
    }
    const folder = store.folders.value[folderId];
    const mailbox = folder && folder.mailboxId ? store.mailboxes.value[folder.mailboxId] : null;
    const count = unreadIn(folderId);
    return (count ? '(' + count + ') ' : '') + (folder ? folder.name : '') + ' - ' + (mailbox ? mailbox.name : label('all_mailboxes')) + ' - ' + appConfig().app_name;
}

/** The page says which conversation is open (push.js, modules, the composer), and the workspace shows it or the list (or that it's on its way: picking). */
function mark(folderId, id, threadId) {
    const folder = store.folders.value[folderId];
    const conversation = id ? store.conversation(id) : null;
    const body = document.body;
    if (id) {
        body.setAttribute('data-conversation_id', id);
    } else {
        body.removeAttribute('data-conversation_id');
    }
    body.setAttribute('data-mailbox_id', conversation ? conversation.mailboxId : (folder && folder.mailboxId ? folder.mailboxId : folderId));
    body.setAttribute('data-folder_id', folderId);
    if (threadId) {
        body.setAttribute('data-focus-thread', threadId);
    } else {
        body.removeAttribute('data-focus-thread');
    }
    const workspace = document.querySelector('.app-workspace');
    if (workspace) {
        workspace.classList.toggle('app-workspace--empty', !id && !picking.value);
        workspace.classList.toggle('split-view--open', !!id);
        if (!id) {
            delete workspace.dataset.view;
        }
    }
}

/** Where the page now is: its address (kept as Back's entry), the title, and what's open told. */
function settle(folderId, id, threadId) {
    const conversation = id ? store.conversation(id) : null;
    const folder = store.folders.value[folderId];
    const there = conversation ? conversationUrl(conversation, folderId) + (threadId ? '/' + threadId : '') : folder ? folder.url : null;
    if (there) {
        // (A message named by #thread- is in the address now.)
        const hash = /^#thread-/.test(window.location.hash) ? '' : window.location.hash;
        window.history.replaceState({ ...(window.history.state || {}), tallport_route: true }, '', path(there) + hash);
    }
    document.title = titleOf(folderId, id);
    if (conversation) {
        document.dispatchEvent(new CustomEvent('tallport:conversation-opened', { detail: {
            id: Number(id), mailbox_id: Number(conversation.mailboxId), folder_id: folderId, url: there, title: document.title, version: conversation.paneVersion,
        } }));
    }
}

/** The conversation open beside the list (without one, the folder's empty pane). */
function InboxPane() {
    useLayoutEffect(() => {
        showing = true;
        return () => {
            // Another page now: the inbox's marks go.
            showing = false;
            current.value = null;
            picking.value = false;
            clearTimeout(openTimer);
            ['data-conversation_id', 'data-folder_id', 'data-focus-thread'].forEach(name => document.body.removeAttribute(name));
            const workspace = document.querySelector('.app-workspace');
            if (workspace) {
                workspace.classList.remove('app-workspace--empty', 'split-view--open');
            }
        };
    }, []);
    return html`<div class="conv-app-pane"><${Pane} /></div>`;
}

/** A conversation alone (printed: as printed, with the page's print styles). */
function AlonePane({ conversation, printing }) {
    useLayoutEffect(() => {
        const body = document.body;
        current.value = conversation.id;
        body.setAttribute('data-conversation_id', conversation.id);
        body.setAttribute('data-mailbox_id', conversation.mailboxId);
        body.classList.toggle('print', printing);
        return () => {
            // Another page now (one that opens a conversation has said which already).
            if (current.value === conversation.id) {
                current.value = null;
            }
            body.classList.remove('print');
            ['data-conversation_id', 'data-mailbox_id'].forEach(name => body.removeAttribute(name));
        };
    }, [conversation.id]);
    return html`<div class="conv-app-pane"><${Pane} /></div>`;
}

/** The list pane: the search (the folder's mailbox), the alerts, the list. */
function ListPane() {
    const folder = store.folders.value[view.value.folderId] || null;
    const mailboxId = folder && Number(folder.mailboxId) > 0 ? folder.mailboxId : null;
    return html`<form class="conv-list-search" role="search" action=${urls().search}>
            ${mailboxId && html`<input type="hidden" name="f[mailbox]" value=${mailboxId} />`}
            <${Search} name="q" id="search-dt" label=${label('search')} placeholder=${label('search_conversations')} />
        </form>
        <${Alerts} />
        <div class="conv-list-host" data-app-list><${List} /></div>`;
}

/** What an admin should know (sending failing) and what modules add (flash_messages.flashes), each closed with its button. */
function Alerts() {
    const list = alerts.value || appConfig().alerts || [];
    if (!list.length) {
        return null;
    }
    const close = index => {
        alerts.value = list.filter((alert, at) => at !== index);
    };
    return html`<div class="alerts">${list.map((alert, index) => html`<${Alert} key=${index + alert.html} tone=${alert.tone} class="flash-alert"
        actions=${[
            alert.action && html`<a class="f-button f-button--small" href=${alert.action.url}>${alert.action.label}</a>`,
            html`<button type="button" class="f-button f-button--ghost f-button--icon f-button--small" aria-label=${label('close')}
                onClick=${() => close(index)}><${Icon} name="x" /></button>`,
        ]}><div dangerouslySetInnerHTML=${{ __html: alert.html }}></div><//>`)}</div>`;
}

/** A folder, or a conversation beside it, from what the app knows and the API; null for the server's page. */
async function inboxPage(params, url) {
    starting();
    const mine = ++opening;
    let found;
    try {
        found = await target(params, url);
    } catch (error) {
        found = offline() ? { stay: true } : null;
    }
    if (!found) {
        return null;
    }
    if (found.stay) {
        if (mine === opening) {
            unavailable();
        }
        return { stay: true };
    }
    if (found.draft) {
        const drafts = found.folderId ? store.folders.value[found.folderId] : null;
        return draftPage(found.draft, { address: url.href, folder: drafts ? drafts.url : null });
    }
    if (!found.folderId) {
        return alone(found, params);
    }
    const { folderId, threadId, opened } = found;
    const folder = store.folders.value[folderId];
    let id = found.id ? String(found.id) : null;
    // A folder alone: the conversation it opens at beside it (not in a narrow window, where the list
    // shows); once its list is known when it isn't yet.
    const pick = !id && !narrow();
    let pending = false;
    // Its folder clicked again: the page it is (the conversation it opens at shown already).
    const same = showing && view.value.folderId === String(folderId) && (id || (pick ? remembered(folderId) : null)) === current.value;
    return {
        same,
        fullTitle: titleOf(folderId, id),
        main: { key: 'inbox', content: html`<${InboxPane} />` },
        list: { label: label('conversations'), toolbar: html`<${ListToolbar} />`, content: html`<${ListPane} />` },
        toolbar: html`<${Toolbar} />`,
        inspector: { label: label('customer'), toolbar: html`<${InspectorBar} />`, content: html`<div class="conv-inspector-host"><${Inspector} /></div>` },
        current: [folder.url, 'page'],
        enter() {
            const moved = view.value.folderId !== String(folderId);
            if (moved || !id) {
                const shown = showFolder(folderId, { wanted: id, remembered: remembered(folderId) });
                if (pick && shown) {
                    id = shown.id ? String(shown.id) : null;
                }
                pending = pick && !shown;
            }
            picking.value = pending;
            current.value = id;
            if (id) {
                remembered(folderId, id);
            }
            mark(folderId, id, threadId);
            // (The link to share changes nothing: they work where they did.)
            if (selected !== String(folderId) && !opened && !offline()) {
                selected = String(folderId);
                api([['Folder/select', { id: selected }, 'select']]).catch(() => {});
            }
        },
        async shown() {
            // Again: the page before may have taken the workspace's classes as it went (new.js).
            mark(folderId, id, threadId);
            settle(folderId, id, threadId);
            if (id && !opened) {
                openLater(id, folderId, params.mark_as_read || null);
            }
            if (!pending) {
                return;
            }
            await whenKnown();
            if (mine !== opening || !showing || current.value) {
                return;
            }
            const shown = showFolder(folderId, { remembered: remembered(folderId) });
            picking.value = false;
            id = shown && shown.id ? String(shown.id) : null;
            if (id && !(offline() && !(await messages.available(id)))) {
                current.value = id;
                remembered(folderId, id);
                mark(folderId, id, null);
                settle(folderId, id, null);
                openLater(id, folderId);
            } else {
                current.value = null;
                mark(folderId, null, null);
            }
        },
    };
}

/** The browser's print dialog, once the messages and their images are there (the images, a while at most). */
async function print(id) {
    if (!(await messages.ensure(id))) {
        return;
    }
    await new Promise(resolve => setTimeout(resolve, 300));
    const images = Array.from(document.images, image => image.decode().catch(() => {}));
    await Promise.race([Promise.all(images), new Promise(resolve => setTimeout(resolve, 5000))]);
    window.print();
}

/** A conversation (target()'s) alone, in the window without the app (frame 'bare'). */
function alone({ folderId, id, opened }, params) {
    const printing = !!params.print;
    const conversation = store.conversation(String(id));
    return {
        frame: 'bare',
        fullTitle: conversationTitle(conversation),
        main: { key: 'alone-' + id, content: html`<${AlonePane} conversation=${conversation} printing=${printing} />` },
        enter() {
            current.value = String(id);
        },
        shown() {
            if (!opened) {
                openLater(String(id), folderId, params.mark_as_read || null);
            }
            if (printing) {
                print(String(id));
            }
        },
    };
}

/**
 * A conversation printed or embedded (its address with ?print=1 or ?x_embed=1): alone, in the
 * window without the app, from what the app knows and the API; printed, the browser's print dialog
 * once it shows.
 */
async function alonePage(params, url) {
    starting();
    let found;
    try {
        found = await target(params, url);
    } catch (error) {
        found = offline() ? { stay: true } : null;
    }
    if (found && found.stay) {
        unavailable();
        return { stay: true };
    }
    return found && !found.draft && found.id ? alone(found, params) : null;
}

/**
 * The inbox's addresses (App\Misc\Addresses): All Mailboxes' folders and a mailbox's, a
 * conversation beside one (perhaps at a message), and the link to share; printed or embedded, a
 * conversation alone (alonePage()). Not another page under /mailbox (a module's, Settings').
 */
export function routes(start) {
    starting = start;
    const numbers = params => [params.id, params.number, params.thread].every(part => part === undefined || /^\d+$/.test(part));
    // A folder's word, or the ID of one without (a module's; All Mailboxes': below 0).
    const inFolder = params => numbers(params) && (appConfig().folder_words.includes(params.folder) || /^-?\d+$/.test(params.folder));
    const isAlone = params => !!(params.print || params.x_embed);
    // (Their paths: an embedded page's addresses say so in their query.)
    const folder = path(urls().mailbox).replace(':id', ':mailbox');
    const share = path(urls().conversation);
    route(folder, inboxPage);
    route(folder + '/:folder', inboxPage, inFolder);
    for (const [pattern, where] of [
        [folder + '/:folder/:number', inFolder], [folder + '/:folder/:number/:thread', inFolder],
        [share, numbers], [share + '/:thread', numbers],
    ]) {
        route(pattern, (params, url) => (isAlone(params) ? alonePage : inboxPage)(params, url), where);
    }
}
