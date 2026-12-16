import { h } from 'preact';
import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { signal, computed, batch, effect, untracked } from '@preact/signals';
import {
    ItemList, ItemLink, ListHeader, SelectionBar, Menu, MenuItem, MenuLink, MenuRadio, MenuCheckbox, MenuGroup,
    MenuSeparator, ContextMenu, EmptyState, Checkbox, Button, Badge, copyText, toast,
} from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label, choice } from './config.js';
import { ago, dateTitle } from './time.js';
import { api, result, ref } from './api.js';
import * as store from './store.js';
import * as actions from './actions.js';

/*
 * A folder's conversations (the mailbox and conversation pages' list), drawn here from what the
 * app knows (store.js): from the browser's copy when it holds the whole folder (sorted and
 * filtered here), else a page at a time from the API (Conversation/query). Rows are links to the
 * conversation beside the list (inboxpage.js opens it in place); a change shows at once
 * (actions.js), a row out of the folder leaves it.
 */

const PAGE = 100;
const NO_FILTER = { unread: false, status: null, assigneeId: null };

/** What's in view: the folder and its filter. */
export const view = signal({ folderId: null, filter: NO_FILTER });
/** The conversation open beside the list. */
export const current = signal(null);
/** A folder opened whose conversation isn't known yet (openFolder()): the one beside its list is on its way. */
export const picking = signal(false);
export const selected = signal([]);
const shownCount = signal(PAGE);
const menuTarget = signal(null);
/** A minute's tick: the rows' times follow. */
const clock = signal(0);
/** The server's lists (a folder, its order and filter): { ids, total, loading, stale }. */
const serverLists = signal({});

function types() {
    return appConfig().folder_types;
}

function me() {
    return appConfig().user;
}

function folderOf(id) {
    return store.folders.value[id] || null;
}

function filtered(filter) {
    return filter.unread || filter.status !== null || filter.assigneeId !== null;
}

function listKey(folder, filter) {
    return [folder.id, folder.sortBy, folder.isSortAscending ? 1 : 0, filter.unread ? 1 : 0, filter.status ?? '', filter.assigneeId ?? ''].join('|');
}

/** Whether a conversation, as shown, is in a folder of this kind (a change made here may take it out). */
function stays(conversation, folder) {
    const kind = types();
    const open = (conversation.status === 1 || conversation.status === 2) && conversation.state === 2;
    if (conversation.state === 3) {
        return folder.type === kind.deleted;
    }
    switch (folder.type) {
        case kind.deleted:
            return false;
        case kind.drafts:
            return conversation.state === 1;
        case kind.unassigned:
            return open && !conversation.assigneeId;
        case kind.mine:
            return open && conversation.assigneeId === me();
        case kind.assigned:
            return open && !!conversation.assigneeId && conversation.assigneeId !== me();
        case kind.starred:
            return !!conversation.keywords.$flagged;
        case kind.closed:
            return conversation.status === 3;
        case kind.spam:
            return conversation.status === 4;
        default:
            return true;
    }
}

/**
 * Whether a folder's list has a conversation: as the server last said, or as a change made here
 * leaves it. Conversations don't say whether they're in Sent (it has no total either): its list
 * does, and one in it stays.
 */
export function inFolder(conversation, folder) {
    if (store.previewed(conversation.id) || folder.totalConversations === null) {
        return stays(conversation, folder);
    }
    return !!(conversation.folderIds && conversation.folderIds[folder.id]);
}

function passes(conversation, filter) {
    return (!filter.unread || !conversation.keywords.$seen)
        && (filter.status === null || conversation.status === filter.status)
        && (filter.assigneeId === null || conversation.assigneeId === filter.assigneeId);
}

/** In a folder's order (Folder.sort): null first going up, last going down (as the database). */
function compare(a, b, sort) {
    for (const { property, isAscending } of sort) {
        const x = a[property];
        const y = b[property];
        if (x === y) {
            continue;
        }
        const order = x === null || x === undefined ? -1 : (y === null || y === undefined ? 1 : (property === 'subject' ? String(x).localeCompare(y) : (x < y ? -1 : 1)));
        if (order) {
            return isAscending ? order : -order;
        }
    }
    return 0;
}

/** Whether the browser's copy holds the whole folder: its list is then drawn from it. */
function local(folder) {
    return store.copyReady.value && !!folder.sort && store.holds(folder.id);
}

/** The list last shown ({ view, rows }): it stays while the server's is on its way for the same view. */
let last = null;

/**
 * The rows, as shown: { rows, known, total, more } (known: false while the server's first page comes).
 */
const listed = computed(() => {
    store.revision.value;
    const { folderId, filter } = view.value;
    const folder = folderOf(folderId);
    if (!folder) {
        return { rows: [], known: false, total: 0, more: false };
    }
    const open = current.value;
    const shows = conversation => conversation && (conversation.id === open || passes(conversation, filter)) && inFolder(conversation, folder);
    if (local(folder)) {
        const rows = store.all().filter(shows).sort((a, b) => compare(a, b, folder.sort));
        last = { view: view.value, rows };
        return { rows, known: true, total: rows.length, more: false, local: true };
    }
    const list = serverLists.value[listKey(folder, filter)];
    if (!list || !list.loaded) {
        if (!last || last.view !== view.value) {
            return { rows: [], known: false, total: 0, more: false };
        }
        const rows = last.rows.map(conversation => store.conversation(conversation.id)).filter(shows);
        return { rows, known: true, total: rows.length, more: false };
    }
    const rows = list.ids.map(store.conversation).filter(shows);
    last = { view: view.value, rows };
    return { rows, known: true, total: list.total - (list.ids.length - rows.length), more: list.ids.length < list.total };
});

/** Whether a folder's list can be shown now (offline, only these open). */
export function available(folderId) {
    const folder = folderOf(String(folderId));
    const list = folder && serverLists.value[listKey(folder, NO_FILTER)];
    return !!folder && (local(folder) || !!(list && list.loaded));
}

/** The filter's conditions, as Conversation/query takes them. */
function conditions(folder, filter) {
    const found = { folderId: folder.id };
    if (filter.unread) {
        found.isUnread = true;
    }
    if (filter.status !== null) {
        found.status = filter.status;
    }
    if (filter.assigneeId !== null) {
        found.assigneeId = filter.assigneeId;
    }
    return found;
}

/** The server's list from `position` (0: anew, as far as it was), with its conversations and who has them open. */
async function fetchList(folder, filter, position = 0) {
    const key = listKey(folder, filter);
    const had = serverLists.value[key];
    if (had && had.loading) {
        return;
    }
    const limit = position ? PAGE : Math.min(500, Math.max(PAGE, had ? had.ids.length : 0));
    serverLists.value = { ...serverLists.value, [key]: { ids: [], total: 0, ...had, loading: true } };
    const ids = ref('query', 'Conversation/query', '/ids');
    try {
        const responses = await api([
            ['Conversation/query', { filter: conditions(folder, filter), position, limit, calculateTotal: true }, 'query'],
            ['Conversation/get', { '#ids': ids }, 'get'],
            ['Presence/get', { '#ids': ids }, 'presence'],
        ]);
        const query = result(responses, 'query');
        batch(() => {
            store.put(result(responses, 'get').list);
            try {
                store.putPresence(result(responses, 'presence').list);
            } catch (error) {
                // Shown without it.
            }
            const before = serverLists.value[key];
            const kept = position && before ? before.ids.slice(0, position) : [];
            serverLists.value = { ...serverLists.value, [key]: { ids: kept.concat(query.ids), total: query.total, loading: false, loaded: true } };
        });
    } catch (error) {
        const lists = { ...serverLists.value };
        if (had) {
            lists[key] = { ...had, loading: false };
        } else {
            // Asked again when the folder is opened again.
            delete lists[key];
            toast(label('error'), { tone: 'danger' });
        }
        serverLists.value = lists;
    }
}

/** The list in view, from the server when the copy doesn't hold it and it isn't here yet (online). */
function ensure() {
    const { folderId, filter } = view.value;
    const folder = folderOf(folderId);
    if (folder && navigator.onLine !== false && !local(folder) && !serverLists.value[listKey(folder, filter)]) {
        fetchList(folder, filter);
    }
}

let refreshTimer = null;
/** Something changed on the server: the server's list in view fetched anew, the others when next shown. */
export function refreshSoon() {
    clearTimeout(refreshTimer);
    refreshTimer = setTimeout(() => {
        const { folderId, filter } = view.value;
        const folder = folderOf(folderId);
        const key = folder ? listKey(folder, filter) : null;
        const kept = {};
        if (key && serverLists.value[key]) {
            kept[key] = serverLists.value[key];
        }
        serverLists.value = kept;
        if (folder && !local(folder) && kept[key]) {
            fetchList(folder, filter);
        }
    }, 300);
}

/**
 * Another folder (or the same): its list at once when known. Returns the conversation it opens at
 * ({ id, url }; id 0: none, an empty folder), or null when not known yet (whenKnown()).
 * wanted: the one to open (Back and Forward); remembered: the one last open in it, when still
 * there, else the first, as the server has the list now (not a copy of before).
 */
export function openFolder(folderId, { wanted = null, remembered = null } = {}) {
    folderId = String(folderId);
    const folder = folderOf(folderId);
    if (!folder) {
        return null;
    }
    if (view.value.folderId !== folderId) {
        batch(() => {
            view.value = { folderId, filter: NO_FILTER };
            selected.value = [];
            shownCount.value = PAGE;
        });
    }
    untracked(ensure);
    const { rows, known } = listed.value;
    const scroll = document.querySelector('[data-app-list] .split-view__list');
    if (scroll) {
        scroll.scrollTop = 0;
    }
    const url = conversation => folder.url + '/' + conversation.number;
    if (wanted) {
        const row = rows.find(conversation => conversation.id === String(wanted));
        current.value = String(wanted);
        return { id: String(wanted), url: row ? url(row) : null };
    }
    if (!known) {
        return null;
    }
    // Not a draft conversation: that opens in its composer (new.js), from its row.
    const pickable = rows.filter(conversation => conversation.state !== 1);
    const last = pickable.find(conversation => conversation.id === String(remembered));
    if (!last && !store.fresh.value) {
        return null;
    }
    const opened = last || pickable[0];
    current.value = opened ? opened.id : null;
    return opened ? { id: opened.id, url: url(opened) } : { id: 0, url: folder.url };
}

/** The targets of a row's menu: the selection when the row is in it, else the row. */
function targetsOf(element) {
    const id = element && element.dataset ? element.dataset.conversation_id : null;
    if (!id) {
        return [];
    }
    return selected.value.includes(id) ? selected.value : [id];
}

/**
 * After rows leave the list (a change took them out of the folder): the keyboard stays in it, on
 * the row after them (or before).
 */
function keepFocus(ids) {
    const list = document.querySelector('[data-app-list] .conv-list__items');
    if (!list) {
        return;
    }
    const focused = document.activeElement;
    const rows = Array.from(list.querySelectorAll(':scope > li.conv-row'));
    const leaving = rows.filter(row => ids.includes(row.dataset.conversation_id));
    if (!leaving.length || !(!focused || focused === document.body || leaving.some(row => row.contains(focused)) || focused.closest('.f-context-menu'))) {
        return;
    }
    const first = rows.indexOf(leaving[0]);
    const last = rows.indexOf(leaving[leaving.length - 1]);
    const next = rows.slice(last + 1).concat(rows.slice(0, first).reverse()).find(row => !ids.includes(row.dataset.conversation_id));
    const nextId = next ? next.dataset.conversation_id : null;
    // Also once the menu has closed (it gives the focus back to its row, gone now).
    for (const delay of [0, 50, 200]) {
        setTimeout(() => {
            const link = nextId && list.querySelector('a.conv-row__link[data-conversation_id="' + nextId + '"]');
            const active = document.activeElement;
            if (link && (!active || active === document.body || active.closest('.f-context-menu') || !active.isConnected)) {
                link.focus();
            }
        }, delay);
    }
}

/** A change from the menus: what it acts on stops being selected. */
function act(ids, run) {
    keepFocus(ids);
    selected.value = selected.value.filter(id => !ids.includes(id));
    return run(ids);
}

function sortTitles(folder) {
    const kind = types();
    const date = folder.type === kind.closed ? label('closed') : (folder.type === kind.drafts ? label('last_updated') : (folder.type === kind.deleted ? label('deleted') : label('waiting_since')));
    return { date, activity: label('last_activity'), sent: label('date_sent'), number: label('number'), subject: label('conversation') };
}

async function sortBy(folder, field) {
    let ascending = !['date', 'activity', 'sent'].includes(field);
    if (folder.sortBy === field) {
        ascending = !folder.isSortAscending;
    }
    selected.value = [];
    try {
        const responses = await api([['Folder/set', { update: { [folder.id]: { sortBy: field, isSortAscending: ascending } } }, 'set'], ['Folder/get', { ids: null }, 'folders']]);
        store.putOthers({ folders: result(responses, 'folders').list });
    } catch (error) {
        toast(label('error'), { tone: 'danger' });
    }
}

function setFilter(change) {
    batch(() => {
        view.value = { ...view.value, filter: { ...view.value.filter, ...change } };
        selected.value = [];
        shownCount.value = PAGE;
    });
}

/** Who a folder's list can be filtered by: the user first, as Me. */
function assignees(folder) {
    const users = store.users.value;
    const mailboxes = folder.mailboxId ? [store.mailboxes.value[folder.mailboxId]].filter(Boolean) : Object.values(store.mailboxes.value);
    const ids = new Set();
    for (const mailbox of mailboxes) {
        for (const id of mailbox.assignableUserIds || []) {
            ids.add(id);
        }
    }
    const found = Array.from(ids).map(id => users[id]).filter(Boolean);
    found.sort((a, b) => (a.id === me() ? 0 : 1) - (b.id === me() ? 0 : 1));
    return found;
}

function userName(user) {
    return user.id === me() ? label('me') : user.name;
}

export function StatusDot({ status }) {
    if (status === null || status === undefined) {
        return html`<span class="conv-status-dot conv-status-dot--mixed" aria-hidden="true"></span>`;
    }
    const tone = (appConfig().statuses[status] || {}).tone || 'neutral';
    return html`<span class=${'f-badge f-badge--' + tone + ' conv-status-dot'} aria-hidden="true"></span>`;
}

function Header({ folder, filter, rows }) {
    const titles = sortTitles(folder);
    const sortField = titles[folder.sortBy] ? folder.sortBy : 'date';
    const arrow = folder.isSortAscending ? '↓' : '↑';
    const kind = types();
    const statuses = appConfig().statuses;
    const filterStatuses = folder.statuses || [];
    const showAssigned = folder.type === kind.assigned || folder.type === kind.closed || !kind.known.includes(folder.type);
    const people = showAssigned ? assignees(folder) : [];
    const assignee = filter.assigneeId !== null ? people.find(user => user.id === filter.assigneeId) : null;
    const active = [
        filter.unread ? label('unread') : null,
        filter.status !== null && statuses[filter.status] ? statuses[filter.status].name : null,
        assignee ? userName(assignee) : null,
    ].filter(Boolean);
    return html`<${ListHeader} class="conv-list__header" selection=${html`<${Selection} folder=${folder} rows=${rows} />`}>
        <${Menu} title=${label('sort_by')} class="conv-list__sort" triggerProps=${{ class: 'f-button--ghost f-button--small' }} trigger=${titles[sortField] + ' ' + arrow}>
            ${Object.entries(titles).map(([field, title]) => html`<${MenuLink} key=${field} href="#" class="conv-col-sort" aria-current=${sortField === field ? 'true' : undefined}
                onClick=${event => { event.preventDefault(); sortBy(folder, field); }}>${title}${sortField === field ? ' ' + arrow : ''}</${MenuLink}>`)}
        </${Menu}>
        <${Menu} title=${label('filter')} class=${active.length ? 'conv-list__filter filtered' : 'conv-list__filter'}
            triggerProps=${{ class: 'f-button--ghost f-button--small', 'aria-label': active.length ? label('filter') + ': ' + active.join(', ') : label('filter') }}
            trigger=${html`<${Icon} name="funnel" /> ${active.length ? active.join(', ') : label('filter')}<span class="f-menu__chevron" aria-hidden="true"></span>`}>
            <${MenuGroup} label=${label('show')}>
                <${MenuCheckbox} checked=${filter.unread} onClick=${() => setFilter({ unread: !filter.unread })}>${label('unread')}</${MenuCheckbox}>
            </${MenuGroup}>
            ${filterStatuses.length > 1 && html`<${MenuGroup} label=${label('status')}>
                <${MenuRadio} checked=${filter.status === null} onClick=${() => setFilter({ status: null })}>${label('any_status')}</${MenuRadio}>
                ${filterStatuses.map(status => html`<${MenuRadio} key=${status} checked=${filter.status === status} onClick=${() => setFilter({ status })}>${statuses[status] ? statuses[status].name : status}</${MenuRadio}>`)}
            </${MenuGroup}>`}
            ${showAssigned && html`<${MenuGroup} label=${label('assigned_to')}>
                <${MenuRadio} checked=${filter.assigneeId === null} onClick=${() => setFilter({ assigneeId: null })}>${label('anyone')}</${MenuRadio}>
                ${people.map(user => html`<${MenuRadio} key=${user.id} checked=${filter.assigneeId === user.id} onClick=${() => setFilter({ assigneeId: user.id })}>${userName(user)}</${MenuRadio}>`)}
            </${MenuGroup}>`}
            ${active.length > 0 && html`<${MenuSeparator} /><${MenuItem} onClick=${() => setFilter(NO_FILTER)}>${label('clear_filters')}</${MenuItem}>`}
        </${Menu}>
    </${ListHeader}>`;
}

/** The selection bar: what to do with the selected conversations (as the conversation's toolbar). */
export function Selection({ folder, rows }) {
    const ids = selected.value;
    const chosen = rows.filter(conversation => ids.includes(conversation.id));
    const shared = chosen.length && chosen.every(conversation => conversation.status === chosen[0].status) ? chosen[0].status : null;
    const statuses = appConfig().statuses;
    const statusLabel = shared !== null ? label('status') + ': ' + statuses[shared].name : label('status');
    const mailbox = folder.mailboxId ? store.mailboxes.value[folder.mailboxId] : null;
    const users = store.users.value;
    const icon = { class: 'f-button--ghost f-button--icon' };
    const others = mailbox ? (mailbox.assignableUserIds || []).filter(id => id !== me()).map(id => users[id]).filter(Boolean) : [];
    return html`<${SelectionBar} id="conversations-bulk-actions" class="conv-bulk-actions" count=${ids.length} template=${label('selected')} label=${label('selected_conversations')}>
        ${mailbox && html`<${Menu} title=${label('assignee')} class="conv-user" triggerProps=${{ ...icon, 'aria-label': label('assignee'), title: label('assignee') }} trigger=${html`<${Icon} name="user" />`}>
            <${MenuItem} data-user_id="-1" onClick=${() => act(ids, chosenIds => actions.assign(chosenIds, null))}>${label('anyone')}</${MenuItem}>
            <${MenuItem} data-user_id=${me()} onClick=${() => act(ids, chosenIds => actions.assign(chosenIds, me()))}>${label('me')}</${MenuItem}>
            ${others.map(user => html`<${MenuItem} key=${user.id} data-user_id=${user.id} onClick=${() => act(ids, chosenIds => actions.assign(chosenIds, user.id))}>${user.name}</${MenuItem}>`)}
        </${Menu}>`}
        <${Menu} title=${label('status')} class="conv-status" triggerProps=${{ ...icon, 'aria-label': statusLabel, title: statusLabel }} trigger=${html`<${StatusDot} status=${shared} />`}>
            ${Object.keys(statuses).map(Number).map(status => html`<${MenuRadio} key=${status} checked=${shared === status} data-status=${status}
                onClick=${() => act(ids, chosenIds => actions.setStatus(chosenIds, status))}><${StatusDot} status=${status} /> ${statuses[status].name}</${MenuRadio}>`)}
        </${Menu}>
        ${appConfig().may_delete && html`<${Button} variant="ghost" class="f-button--icon conv-delete" aria-label=${label('delete')} title=${label('delete')}
            onClick=${() => actions.remove(ids).then(changed => changed.length && (selected.value = selected.value.filter(id => !changed.includes(id))))}><${Icon} name="trash-2" /></${Button}>`}
        <${Menu} title=${label('more')} class="conv-bulk-more" triggerProps=${{ ...icon, 'aria-label': label('more'), title: label('more') }} trigger=${html`<${Icon} name="ellipsis" />`}>
            <${MenuItem} onClick=${() => act(ids, chosenIds => actions.markRead(chosenIds, true))}>${label('mark_read')}</${MenuItem}>
            <${MenuItem} onClick=${() => act(ids, chosenIds => actions.markRead(chosenIds, false))}>${label('mark_unread')}</${MenuItem}>
        </${Menu}>
        <${Button} variant="ghost" class="f-button--icon conv-checkbox-clear" aria-label=${label('clear_selection')} title=${label('clear_selection')} onClick=${() => (selected.value = [])}><${Icon} name="x" /></${Button}>
    </${SelectionBar}>`;
}

function Presence({ viewers }) {
    const users = store.users.value;
    const named = viewers.map(viewer => ({ ...viewer, firstName: (users[viewer.userId] && users[viewer.userId].firstName) || viewer.firstName || '' }));
    return html`<span class="conv-presence" data-replying=${named.some(viewer => viewer.replying) ? '' : undefined}
        ><${Icon} name="eye" class="f-icon conv-presence__viewing" /><${Icon} name="square-pen" class="f-icon conv-presence__replying" /><span class="conv-presence__text"
        >${named.map(viewer => label(viewer.replying ? 'replying' : 'viewing', { user: viewer.firstName })).join(' · ')}</span></span>`;
}

/** The full name remains available when the time and icons leave little room. */
export function RowCustomer({ customer }) {
    const name = customer.name || customer.email;
    return html`<span title=${name}>${name}</span>`;
}

/** The subject leads a customer's history and follows the sender in folders and search. */
export function RowSubject({ conversation }) {
    return html`<span class="conv-row__subject" title=${conversation.translatedSubject ? conversation.subject : undefined}>${conversation.translatedSubject || conversation.subject}</span>`;
}

/** The channel and files stay beside the time, leaving the last line for people and status. */
export function RowTime({ conversation, timeProperty }) {
    const channel = conversation.channel ? conversation.channelName : (conversation.type === 2 ? label('phone') : null);
    return html`<span class="conv-row__time">
        ${channel && html`<span class="conv-channel" title=${channel}><${Icon} name=${conversation.channel ? 'message-square' : 'phone'} /><span class="f-sr-only">${channel}</span></span>`}
        ${conversation.hasAttachment && html`<span title=${label('attachments')}><${Icon} name="paperclip" aria-label=${label('attachments')} role="img" /></span>`}
        ${ago(conversation[timeProperty] || conversation.updatedAt)}
    </span>`;
}

export function Badges({ conversation, folder }) {
    const kind = types();
    const parts = [];
    if (conversation.isExpired) {
        parts.push(html`<${Badge} tone="warning" class="conv-expired" title=${label('expired_title')}>${label('expired')}</${Badge}> `);
    }
    if (conversation.status === 3 && folder.type !== kind.closed) {
        parts.push(html`<${Icon} name="lock" class="f-icon conv-badge" title=${label('closed')} aria-label=${label('closed')} role="img" /> `);
    }
    if (conversation.status === 4 && folder.type !== kind.spam) {
        parts.push(html`<${Icon} name="ban" class="f-icon conv-badge" title=${label('spam')} aria-label=${label('spam')} role="img" /> `);
    }
    if (conversation.state === 3 && folder.type !== kind.deleted) {
        parts.push(html`<${Badge} class="conv-deleted">${label('deleted')}</${Badge}> `);
    }
    if (conversation.state === 1 && folder.type !== kind.drafts) {
        parts.push(html`<${Icon} name="copy" class="f-icon conv-badge" title=${label('drafts')} aria-label=${label('drafts')} role="img" /> `);
    }
    return parts;
}

/** A row drawn again only when what it shows changed (as preact/compat's memo). */
function memo(component, same) {
    function Memoed(props) {
        this.shouldComponentUpdate = next => !same(this.props, next);
        return h(component, props);
    }
    Memoed.displayName = 'Memo(' + (component.displayName || component.name) + ')';
    return Memoed;
}

const Row = memo(function Row({ conversation, folder, isCurrent, isSelected, viewers }) {
    const kind = types();
    const users = store.users.value;
    const mailbox = store.mailboxes.value[conversation.mailboxId];
    const allMailboxes = Number(folder.id) < 0;
    const assignee = conversation.assigneeId && conversation.assigneeId !== me() ? users[conversation.assigneeId] : null;
    const showStatus = folder.type !== kind.closed && folder.type !== kind.spam && conversation.status !== 1;
    const status = appConfig().statuses[conversation.status];
    const meta = [];
    if (assignee) {
        meta.push(html`<span class="conv-owner-name"><${Icon} name="user" /> <span class="conv-owner-name__text">${assignee.name}</span></span>`);
    }
    if (viewers && viewers.length) {
        meta.push(html`<${Presence} viewers=${viewers} />`);
    }
    if (showStatus && status) {
        meta.push(html`<span class="conv-row__status"><${StatusDot} status=${conversation.status} />${status.name}</span>`);
    }
    const subject = html`<${RowSubject} conversation=${conversation} />`;
    const dated = ![kind.closed, kind.drafts, kind.deleted].includes(folder.type);
    return html`<li class=${'conv-row' + (conversation.status === 1 ? ' conv-active' : '') + (conversation.status === 4 ? ' conv-spam' : '')} data-conversation_id=${conversation.id}>
        <${Checkbox} class="conv-checkbox" id=${'cb-' + conversation.id} name=${'cb_' + conversation.id} value=${conversation.id} checked=${isSelected}
            onChange=${event => {
                const on = event.currentTarget.checked;
                selected.value = on ? selected.value.concat([conversation.id]) : selected.value.filter(id => id !== conversation.id);
            }}><span class="f-sr-only">${label('select_conversation')}: ${conversation.subject}</span></${Checkbox}>
        <${ItemLink} href=${folder.url + '/' + conversation.number} data-conversation_id=${conversation.id} class="conv-row__link"
            current=${isCurrent} unread=${!conversation.keywords.$seen && !isCurrent} unreadLabel=${label('unread')}
            mark=${allMailboxes ? ((mailbox && mailbox.accent) || 'blue') : null} markLabel=${allMailboxes ? label('mailbox', { name: mailbox ? mailbox.name : '' }) : null}
            title=${html`<${RowCustomer} customer=${conversation.customer} />`}
            trailing=${html`<${RowTime} conversation=${conversation} timeProperty=${folder.timeProperty} />`}
            slots=${{ trailing: { title: dated ? dateTitle(conversation) : undefined }, meta: { class: 'conv-row__meta' } }}
            subtitle=${html`<${Badges} conversation=${conversation} folder=${folder} />${subject}`}
            preview=${conversation.listPreview}
            meta=${meta.length ? meta : null} />
    </li>`;
}, (a, b) => a.conversation === b.conversation && a.folder === b.folder && a.isCurrent === b.isCurrent && a.isSelected === b.isSelected
    && a.viewers === b.viewers && a.clock === b.clock && a.users === b.users && a.mailboxes === b.mailboxes);

/** The rows' menu (one for all): a selected row's acts on the selection. */
export function RowMenu() {
    const target = menuTarget.value;
    const ids = targetsOf(target);
    const shown = ids.map(store.conversation).filter(Boolean);
    const anyUnread = shown.some(conversation => !conversation.keywords.$seen);
    const allStarred = shown.length > 0 && shown.every(conversation => conversation.keywords.$flagged);
    const allClosed = shown.length > 0 && shown.every(conversation => conversation.status === 3);
    const url = ids.length ? actions.shareUrl(ids[0]) : '#';
    const title = ids.length > 1 ? choice('actions_for', ids.length) : label('actions');
    const copy = () => {
        copyText(url).then(() => toast(label('copied')));
    };
    return html`<${ContextMenu} targets="li.conv-row" title=${title} onTarget=${element => (menuTarget.value = element)}>
        <${MenuLink} href=${url} target="_blank">${label('open_new_tab')}</${MenuLink}>
        <${MenuItem} onClick=${copy}>${label('copy_link')}</${MenuItem}>
        <${MenuSeparator} />
        <${MenuItem} onClick=${() => act(ids, chosen => actions.markRead(chosen, anyUnread))}>${label(anyUnread ? 'mark_read' : 'mark_unread')}</${MenuItem}>
        <${MenuItem} onClick=${() => act(ids, chosen => actions.star(chosen, !allStarred))}>${label(allStarred ? 'unstar' : 'star')}</${MenuItem}>
        <${MenuItem} onClick=${() => act(ids, chosen => actions.assign(chosen, me()))}>${label('assign_to_me')}</${MenuItem}>
        <${MenuSeparator} />
        <${MenuItem} onClick=${() => act(ids, chosen => actions.setStatus(chosen, allClosed ? 1 : 3))}>${label(allClosed ? 'reopen' : 'close')}</${MenuItem}>
    </${ContextMenu}>`;
}

/**
 * More rows as the end of the list comes into view: those already here, a page at a time, then
 * the server's next page when it has more.
 */
function More({ count, total, more }) {
    const ref = useRef();
    useEffect(() => {
        const observer = new IntersectionObserver(entries => {
            if (!entries.some(entry => entry.isIntersecting)) {
                return;
            }
            shownCount.value = count + PAGE;
            const { folderId, filter } = view.value;
            const folder = folderOf(folderId);
            const list = folder ? serverLists.value[listKey(folder, filter)] : null;
            if (more && count >= total && list && !list.loading) {
                fetchList(folder, filter, list.ids.length);
            }
        }, { rootMargin: '400px 0px' });
        observer.observe(ref.current);
        return () => observer.disconnect();
    }, [count, total, more]);
    return html`<div class="conv-list__more" ref=${ref} aria-hidden="true"></div>`;
}

export function List() {
    const { folderId, filter } = view.value;
    const folder = folderOf(folderId);
    const { rows, known, total, more } = listed.value;
    const open = current.value;
    const presence = store.presence.value;
    // The list whose rows are drawn: its last one leaves (ItemList) before the folder says it's empty.
    const drawn = useRef(null);
    const [, redraw] = useState(0);
    const before = drawn.current;
    drawn.current = null;
    useEffect(() => {
        const ids = rows.slice(0, shownCount.value).map(conversation => conversation.id).filter(id => !(id in presence));
        if (ids.length) {
            store.askPresence(ids);
        }
    });
    if (!folder) {
        return null;
    }
    if (!known) {
        return html`<section class="table-conversations conv-list" aria-busy="true" aria-label=${label('conversations')}></section>`;
    }
    const key = listKey(folder, filter);
    if (rows.length || before === key) {
        drawn.current = key;
    }
    const empty = html`<${EmptyState} icon=${html`<${Icon} name="inbox" />`}>${label('empty')}</${EmptyState}>`;
    if (!rows.length && !filtered(filter) && !drawn.current) {
        return empty;
    }
    // The open one in reach (Newer and Older step from what's drawn).
    const openIndex = rows.findIndex(conversation => conversation.id === open);
    const count = Math.max(shownCount.value, openIndex + 20);
    const ids = selected.value;
    const allMailboxes = Number(folder.id) < 0;
    return html`<section class=${'table-conversations conv-list' + (allMailboxes ? ' show-mailbox' : '')} aria-label=${label('conversations')}
        data-folder_id=${folder.id} data-mailbox_id=${allMailboxes ? folder.id : folder.mailboxId} data-folder-type=${folder.type}>
        <${Header} folder=${folder} filter=${filter} rows=${rows} />
        <div class="f-pane__scroll split-view__list">
            <${ItemList} key=${key} class="conv-list__items" id="conversations" selection="multiple" aria-label=${label('conversations')}
                animated=${true} onEmptied=${() => { drawn.current = null; redraw(count => count + 1); }}>
                ${rows.slice(0, count).map(conversation => html`<${Row} key=${conversation.id} conversation=${conversation} folder=${folder}
                    isCurrent=${conversation.id === open} isSelected=${ids.includes(conversation.id)} viewers=${presence[conversation.id]}
                    clock=${clock.value} users=${store.users.value} mailboxes=${store.mailboxes.value} />`)}
            </${ItemList}>
            ${(rows.length > count || more) && html`<${More} count=${count} total=${rows.length} more=${more} />`}
            <${RowMenu} />
            ${!rows.length && filtered(filter) && empty}
        </div>
    </section>`;
}

/**
 * The list's own work: the server's list in view fetched when the copy doesn't hold it, anew after
 * changes; the rows' times each minute.
 */
export function start() {
    effect(() => {
        view.value;
        store.folders.value;
        store.copyReady.value;
        untracked(ensure);
    });
    setInterval(() => clock.value++, 60000);
    window.addEventListener('tallport:inbox-synced', refreshSoon);
    window.addEventListener('tallport:inbox-changed', refreshSoon);
}

/** The rows drawn (the conversation a folder opens at, Newer and Older). */
export function rowIds() {
    return listed.value.rows.map(conversation => conversation.id);
}

/** Once the list in view is known as the server has it now; after a while regardless. */
export function whenKnown() {
    return new Promise(resolve => {
        let stop = null;
        const timer = setTimeout(() => done(), 15000);
        const done = () => {
            clearTimeout(timer);
            queueMicrotask(() => stop && stop());
            resolve();
        };
        stop = effect(() => {
            if (listed.value.known && store.fresh.value) {
                done();
            }
        });
    });
}
