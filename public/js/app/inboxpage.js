import { html } from 'htm/preact';
import { useLayoutEffect } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Alert, Search } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, byId, result } from './api.js';
import * as store from './store.js';
import { List, current, view, openFolder as showFolder, refreshSoon, seedList, whenKnown } from './list.js';
import { Pane } from './pane.js';
import { Toolbar } from './toolbar.js';
import { Inspector, InspectorBar } from './inspector.js';
import { ListToolbar } from './listbar.js';
import * as messages from './messages.js';
import * as composer from './composer.js';
import * as details from './details.js';
import { route, seed } from './router.js';
import { draftPage } from './new.js';
import { conversationTitle, conversationUrl, remembered, unavailable } from './navigate.js';
import { sidebarFolders, unreadIn } from './sidebar.js';

/*
 * The inbox: a folder's list of conversations (list.js) with its toolbar (listbar.js) and search,
 * and the open conversation beside it (pane.js) with its toolbar and customer (toolbar.js,
 * inspector.js), drawn by the router in place of the app's other pages and of each other: a row, a
 * folder in the sidebar, Newer and Older, Back and Forward. Its addresses are the server's
 * (App\Misc\Addresses): a folder's, a conversation's beside it (perhaps at a message), and the link
 * to share (beside the conversation's own folder). The server's page brings its first data
 * (BrowserApp::inboxData()); then what the app knows, else the API. The server hears what's opened
 * (Conversation/open, Folder/select). A draft conversation opens in its composer (new.js); a
 * conversation printed or embedded (?print=1, ?x_embed=1) alone, in the window without the app.
 */

const DRAFT = 1;

const urls = () => appConfig().urls;
const offline = () => navigator.onLine === false;
const narrow = () => window.matchMedia('(max-width: 900px)').matches;
const path = address => new URL(address, window.location.href).pathname.replace(/\/$/, '');

/** What the page's alerts say (sending failing, what the last request said), as the server's page gave them. */
const alerts = signal(null);

/** The main.js work the inbox needs (the store and lists kept current), started once. */
let starting = () => {};
let opening = 0;
let openTimer = null;
/** Whether the inbox is the page shown. */
let showing = false;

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

/** Folders, mailboxes and people, when the app doesn't know them yet (a page loaded without the inbox). */
async function knowOthers() {
    if (Object.keys(store.folders.value).length) {
        return true;
    }
    if (offline()) {
        return false;
    }
    const responses = await api([
        ['Folder/get', { ids: null }, 'folders'],
        ['Mailbox/get', { ids: null }, 'mailboxes'],
        ['User/get', { ids: null }, 'users'],
    ]);
    store.putOthers({ folders: result(responses, 'folders').list, mailboxes: result(responses, 'mailboxes').list, users: result(responses, 'users').list });
    return true;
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
 * What an address opens: { folderId, id, threadId, opened } (opened: the server heard of it), a
 * draft conversation ({ draft, folderId }), or null for the server's page (one that isn't theirs,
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
        let conversation = store.conversation(params.id);
        if (offline()) {
            return conversation && conversation.state !== DRAFT && (await messages.available(params.id))
                ? { folderId: view.value.folderId || null, id: params.id, threadId, opened: false } : { stay: true };
        }
        if (!conversation) {
            await store.refresh([params.id]);
            conversation = store.conversation(params.id);
        }
        if (!conversation) {
            return null;
        }
        if (conversation.state === DRAFT) {
            return { draft: conversation, folderId: draftsOf(conversation) };
        }
        const opened = result(await api([['Conversation/open', { id: params.id, folderId: null, notificationId: params.mark_as_read || null }, 'open']]), 'open');
        if (opened.wasUnread) {
            changed();
        }
        return opened.folderId && store.folders.value[opened.folderId] ? { folderId: opened.folderId, id: params.id, threadId, opened: true } : null;
    }
    const folderId = params.folder ? folderAt(path(url.href).split('/').slice(0, params.number ? -(params.thread ? 2 : 1) : undefined).join('/'))
        : unassignedOf(params.mailbox);
    const folder = folderId ? store.folders.value[folderId] : null;
    if (!folder) {
        return null;
    }
    if (!params.number) {
        return { folderId: folder.id, id: null, threadId: null, opened: false };
    }
    const conversation = await byNumber(params.number, folder);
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

/** The server's page's data (BrowserApp::inboxData()), into the app. */
async function fromSeed(data) {
    const query = store.seed(data.list || []);
    seedList(data.folderId, query);
    if (data.pane) {
        try {
            messages.seed(data.pane);
            composer.seed(data.pane);
            details.seed(data.pane);
        } catch (error) {
            // The messages come from the copy or the API.
        }
    }
    alerts.value = data.alerts || [];
    if (!store.folders.value[data.folderId] && !(await knowOthers())) {
        return { stay: true };
    }
    return {
        folderId: data.folderId, id: data.conversationId, threadId: data.threadId, opened: !!data.opened, address: data.address,
    };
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

/** The page says which conversation is open (push.js, modules, the composer), and the workspace shows it or the list. */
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
        workspace.classList.toggle('app-workspace--empty', !id);
        workspace.classList.toggle('split-view--open', !!id);
        if (!id) {
            delete workspace.dataset.view;
        }
    }
}

/** Where the page now is: its address (kept as Back's entry), the title, and what's open told. */
function settle(folderId, id, threadId, address = null) {
    const conversation = id ? store.conversation(id) : null;
    const folder = store.folders.value[folderId];
    const there = address || (conversation ? conversationUrl(conversation, folderId) + (threadId ? '/' + threadId : '') : folder ? folder.url : null);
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

/**
 * A folder, or a conversation beside it: as the server's page gives it, else from what the app knows
 * and the API; null for the server's page.
 */
async function inboxPage(params, url) {
    starting();
    const mine = ++opening;
    const given = seed('.app-inbox-data');
    let found;
    try {
        found = given ? await fromSeed(given) : await target(params, url);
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
    const { folderId, threadId, opened } = found;
    const folder = store.folders.value[folderId];
    let id = found.id ? String(found.id) : null;
    // A folder alone: the conversation it opens at beside it, as the server's page does (not in a
    // narrow window, where the list shows); once its list is known when it isn't yet.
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
            current.value = id;
            if (id) {
                remembered(folderId, id);
            }
            mark(folderId, id, threadId);
            if (moved && !given && !offline()) {
                api([['Folder/select', { id: String(folderId) }, 'select']]).catch(() => {});
            }
        },
        async shown() {
            // Again: the page before may have taken the workspace's classes as it went (new.js).
            mark(folderId, id, threadId);
            settle(folderId, id, threadId, given && found.id === id ? found.address : null);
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
            id = shown && shown.id ? String(shown.id) : null;
            if (id && !(offline() && !(await messages.available(id)))) {
                current.value = id;
                remembered(folderId, id);
                mark(folderId, id, null);
                settle(folderId, id, null);
                openLater(id, folderId);
            } else {
                current.value = null;
                id = null;
            }
        },
    };
}

/**
 * A conversation printed or embedded (its address with ?print=1 or ?x_embed=1): alone, in the
 * window without the app (frame 'bare'), as the server's page gives it (BrowserApp::paneData()),
 * else from what the app knows and the API; printed, the browser's print dialog once it shows.
 */
async function alonePage(params, url) {
    starting();
    const given = seed('.app-pane-data');
    let id = null;
    if (given) {
        try {
            messages.seed(given);
            composer.seed(given);
            details.seed(given);
            id = String(result(byId(given), 'c').list[0].id);
        } catch (error) {
            id = null;
        }
    }
    if (!id) {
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
        if (!found || found.draft || !found.id) {
            return null;
        }
        id = String(found.id);
    }
    if (!store.conversation(id) && !offline()) {
        await store.refresh([id]);
    }
    const conversation = store.conversation(id);
    if (!conversation) {
        return null;
    }
    const printing = !!params.print;
    return {
        frame: 'bare',
        fullTitle: conversationTitle(conversation),
        main: { key: 'alone-' + id, content: html`<${AlonePane} conversation=${conversation} printing=${printing} />` },
        enter() {
            current.value = id;
        },
        shown() {
            if (printing) {
                setTimeout(() => window.print(), 300);
            }
        },
    };
}

/**
 * The inbox's addresses (App\Misc\Addresses): All Mailboxes' folders and a mailbox's, a
 * conversation beside one (perhaps at a message), and the link to share; printed or embedded, a
 * conversation alone (alonePage()). Not another page under /mailbox (a module's, Settings').
 */
export function routes(start) {
    starting = start;
    const mailbox = urls().mailbox;
    const all = mailbox.replace(':id', 'all');
    // Printed or embedded, or the server's page gave the conversation alone (it has no folder): alonePage().
    const plain = params => !params.print && !params.x_embed && !document.querySelector('.app-pane-data');
    const number = params => !params.number || /^\d+$/.test(params.number);
    const thread = params => !params.thread || /^\d+$/.test(params.thread);
    const known = prefix => params => plain(params) && number(params) && thread(params)
        && !!(document.querySelector('.app-inbox-data') || folderAt(prefix(params) + '/' + params.folder));
    const allPrefix = () => path(all);
    const mailboxPrefix = params => path(mailbox.replace(':id', encodeURIComponent(params.mailbox)));
    route(all, (params, url) => inboxPage({ ...params, mailbox: 'all' }, url), params => plain(params)
        && !!(document.querySelector('.app-inbox-data') || unassignedOf('all')));
    for (const tail of ['/:folder', '/:folder/:number', '/:folder/:number/:thread']) {
        route(all + tail, inboxPage, known(allPrefix));
    }
    const bare = mailbox.replace(':id', ':mailbox');
    route(bare, inboxPage, params => plain(params) && params.mailbox !== 'all'
        && !!(document.querySelector('.app-inbox-data') || unassignedOf(params.mailbox)));
    for (const tail of ['/:folder', '/:folder/:number', '/:folder/:number/:thread']) {
        route(bare + tail, inboxPage, params => params.mailbox !== 'all' && known(mailboxPrefix)(params));
    }
    const share = urls().conversation;
    const shareWhere = params => plain(params) && /^\d+$/.test(params.id) && thread(params);
    route(share, inboxPage, shareWhere);
    route(share + '/:thread', inboxPage, shareWhere);
    // Printed or embedded: a conversation's addresses (a folder's lead to it).
    const alone = where => params => !plain(params) && where(params);
    route(share, alonePage, alone(params => /^\d+$/.test(params.id) && thread(params)));
    route(share + '/:thread', alonePage, alone(params => /^\d+$/.test(params.id) && thread(params)));
    for (const tail of ['/:folder/:number', '/:folder/:number/:thread']) {
        route(all + tail, alonePage, alone(params => number(params) && thread(params)
            && !!(document.querySelector('.app-pane-data') || folderAt(allPrefix() + '/' + params.folder))));
        route(bare + tail, alonePage, alone(params => params.mailbox !== 'all' && number(params) && thread(params)
            && !!(document.querySelector('.app-pane-data') || folderAt(mailboxPrefix(params) + '/' + params.folder))));
    }
}
