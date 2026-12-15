import { html } from 'htm/preact';
import { useEffect, useRef } from 'preact/hooks';
import { signal } from '@preact/signals';
import {
    Attachment, Autocomplete, Avatar, Button, Chip, Composer, Divider, EmptyState, History, Menu, MenuRadio, Message, Search, Spinner,
    Thread, toast,
} from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, ref, result, upload } from './api.js';
import { size } from './composer.js';
import { unavailable } from './navigate.js';
import { go, load, route } from './router.js';
import { sends } from './shortcuts.js';
import { newestOf } from './teamnotice.js';
import { clock, dayKey, dayName, full } from './time.js';

/*
 * A mailbox's team chat: its toolbar (the room's name, the other rooms, its
 * members, a search of the messages shown), the room (a window of its messages, a divider for each
 * day and one at the first that was new when it opened, the composer docked below) and its details
 * where the inspector is (people, pinned messages, recent files). Drawn by the router in place of
 * the app's other pages (another room's too) at once, as the browser had it (kept) or still empty,
 * and as the API has it once it answers; opening a room makes it the one Team Chat opens
 * (TeamRoom/set isCurrent), which is fetched ahead (aheadSoon()). New and pinned messages come by
 * push (push.js: tallport:team-message).
 * What the user sees at the bottom of the newest window is read (TeamRoom/set). Files are uploaded
 * as they're attached (upload()) and sent with the message.
 */

/** The room drawn ({ mailboxId }), and which drawing of a room this is (an answer for another is dropped). */
let data = null;
let drawing = 0;
/** What the API says about the room drawn is here, or it didn't answer: what changes the room waits for it. */
let opened = Promise.resolve();
/** Whether it answered ('loading' until then, 'failed' without: shown when the browser had nothing of the room). */
const state = signal('ready');
/** Rooms as they were here last, by ID, to draw at once: { room, messages (its newest), total, pinned }. */
const kept = new Map();
/** The room Team Chat opens ({ id, name }): config()'s, then the one opened here last. */
let currentRoom = null;
let aheadTimer = null;
/** The rooms (the switcher's, with their unread messages) and this one. */
const rooms = signal([]);
const room = signal(null);
/** The window of messages shown, where it starts among the room's and how many those are. */
const messages = signal([]);
const shownAt = signal({ position: 0, total: 0 });
const pinned = signal([]);
/** The first message that was new when the room opened (the "New" divider). */
const firstNewId = signal(null);
const search = signal('');
const loading = signal(false);
/** A message to bring into view (a pinned one, opened from the details). */
const focusId = signal(null);
/** The composer: its text, its files ({ key, name, blobId, uploading, done }) and whether it sends. */
const body = signal('');
const files = signal([]);
const sending = signal(false);
/** Messages fetched, by ID; the last one read here. */
const known = new Map();
let acknowledged = 0;
let fileKey = 0;
/** The history's behaviour (FruitUI's History handle). */
const history = { current: null };

const urls = () => appConfig().urls;
/** How many messages a window has, how many more a page brings, and the largest file (config()'s team_chat). */
const settings = () => appConfig().team_chat;
const mailboxId = () => data.mailboxId;
const me = () => String(appConfig().user);
const newest = () => shownAt.value.position + messages.value.length >= shownAt.value.total;

/** The calls for a room: itself and its newest messages (first of them), the others' names and its pins. */
function calls(id) {
    const count = settings().first;
    return [
        ['TeamRoom/get', { ids: null, properties: ['name', 'unread'] }, 'rooms'],
        ['TeamRoom/get', { ids: [id] }, 'room'],
        ['TeamMessage/query', { filter: { mailboxId: id }, position: -count, limit: count, calculateTotal: true }, 'query'],
        ['TeamMessage/get', { '#ids': ref('query', 'TeamMessage/query', '/ids') }, 'messages'],
        ['TeamMessage/query', { filter: { mailboxId: id, isPinned: true } }, 'pinnedQuery'],
        ['TeamMessage/get', { '#ids': ref('pinnedQuery', 'TeamMessage/query', '/ids') }, 'pinned'],
    ];
}

/** A room as the API says it is (as kept has them); null when it isn't the user's. */
async function fetched(id, open = false) {
    // Opened: Team Chat opens this room next time (isCurrent).
    const responses = await api([...(open ? [['TeamRoom/set', { update: { [id]: { isCurrent: true } } }, 'open']] : []), ...calls(id)]);
    const current = result(responses, 'room').list[0];
    if (!current) {
        return null;
    }
    rooms.value = result(responses, 'rooms').list;
    return { room: current, messages: result(responses, 'messages').list, total: result(responses, 'query').total, pinned: result(responses, 'pinned').list };
}

/** The room drawn last, as it is now: drawn at once when it's opened again. */
function keep() {
    if (data && state.value === 'ready' && newest()) {
        kept.set(data.mailboxId, {
            room: { ...room.value, lastReadId: acknowledged ? String(acknowledged) : null },
            messages: messages.value.slice(-settings().first),
            total: shownAt.value.total,
            pinned: pinned.value,
        });
    }
}

/** The room's messages and the rest of it, in place of those shown. */
function fill({ room: current, messages: list, total, pinned: pins }) {
    known.clear();
    put(list);
    room.value = current;
    messages.value = list;
    shownAt.value = { position: total - list.length, total };
    pinned.value = pins;
    acknowledged = Number(current.lastReadId || 0);
    const first = list.find(message => Number(message.id) > acknowledged && message.userId !== me());
    firstNewId.value = first ? first.id : null;
}

/** A room drawn: as it was here last (before), else empty; then as the API has it (answer). */
function open(id, name, before, answer) {
    const mine = ++drawing;
    data = { mailboxId: id };
    currentRoom = { id, name };
    state.value = 'loading';
    loading.value = true;
    search.value = '';
    focusId.value = null;
    body.value = '';
    files.value = [];
    sending.value = false;
    fill(before || { room: { id, name, unread: 0, lastReadId: null, members: [], recentFiles: [] }, messages: [], total: 0, pinned: [] });
    opened = answer.then(now => {
        if (mine !== drawing) {
            return;
        }
        loading.value = false;
        if (now) {
            fill(now);
            state.value = 'ready';
        } else {
            // Not the user's (any more): the server's page says why.
            kept.delete(id);
            load(address(id));
        }
    }, () => {
        if (mine === drawing) {
            loading.value = false;
            state.value = 'failed';
        }
    });
}

const address = id => urls().team_chat.replace(':id', encodeURIComponent(id));

/**
 * A room's page; null when the room isn't the user's (the server's page says why). One whose name
 * is known here is drawn at once, another once the API answers; offline, one the browser has.
 */
async function teamPage({ id }) {
    keep();
    const before = kept.get(id);
    if (!before && navigator.onLine === false) {
        unavailable();
        return { stay: true };
    }
    const answer = fetched(id, true);
    answer.catch(() => {});
    let named = (before && before.room) || rooms.value.find(other => other.id === id) || (currentRoom && currentRoom.id === id ? currentRoom : null);
    if (!named) {
        const now = await answer;
        if (!now) {
            return null;
        }
        named = now.room;
    }
    return {
        title: label('team_title', { mailbox: named.name }),
        enter: () => open(id, named.name, before, answer),
        main: { key: 'team-' + id, content: html`<${TeamRoom} />` },
        toolbar: html`<${TeamToolbar} />`,
        inspector: { label: label('details'), toolbar: html`<${DetailsBar} />`, content: html`<${TeamDetails} />` },
        noFooter: true,
        current: [urls().chat, 'page'],
    };
}

/** The addresses drawn here: a room, and Team Chat (the room the user opened last). */
export function routes() {
    currentRoom = settings().current;
    route(urls().team_chat, teamPage, params => /^\d+$/.test(params.id));
    route(urls().chat, () => currentRoom ? { redirect: address(currentRoom.id) } : null);
}

/** The room Team Chat opens, fetched for when it is, once the page has what it needs itself. */
export function aheadSoon(wait = 3000) {
    clearTimeout(aheadTimer);
    aheadTimer = setTimeout(async () => {
        const mine = drawing;
        const id = currentRoom && currentRoom.id;
        try {
            const now = id && !document.hidden && !shows() && await fetched(id);
            // Opened meanwhile: that has its own.
            if (now && mine === drawing) {
                keep();
                kept.set(id, now);
                data = null;
            }
        } catch (error) {
            // Fetched once it's opened.
        }
    }, wait);
}

/** Whether a room is on the page now. */
const shows = () => !!data && !!document.querySelector('.team-room');

function put(list) {
    for (const message of list) {
        known.set(message.id, message);
    }
}

/**
 * A window of the room's messages (position, or anchor and anchorOffset), fetching those not yet
 * here; other calls go in the same request, their answers taken (take) before the window is drawn.
 */
async function show(args, extra = [], take = null) {
    const mine = drawing;
    await opened;
    if (mine !== drawing) {
        return null;
    }
    loading.value = true;
    try {
        const responses = await api([['TeamMessage/query', { filter: { mailboxId: mailboxId() }, limit: settings().window, calculateTotal: true, ...args }, 'q'], ...extra]);
        if (take) {
            take(responses);
        }
        const query = result(responses, 'q');
        const missing = query.ids.filter(id => !known.has(id));
        if (missing.length) {
            put(result(await api([['TeamMessage/get', { ids: missing }, 'm']]), 'm').list);
        }
        if (mine !== drawing) {
            return null;
        }
        messages.value = query.ids.map(id => known.get(id)).filter(Boolean);
        shownAt.value = { position: query.position, total: query.total };
        return responses;
    } finally {
        loading.value = false;
    }
}

const pinnedCalls = () => [
    ['TeamMessage/query', { filter: { mailboxId: mailboxId(), isPinned: true } }, 'pq'],
    ['TeamMessage/get', { '#ids': ref('pq', 'TeamMessage/query', '/ids') }, 'p'],
];
const roomsCall = () => ['TeamRoom/get', { ids: null, properties: ['name', 'unread', 'newestUnread'] }, 'rooms'];
const unreadNotificationsCall = () => ['Notification/query', { filter: { isRead: false }, limit: 0, calculateTotal: true }, 'n'];

/** The sidebar's Team Chat badge, the message beside the logo and the bell follow (push.js, notifications.js). */
function sidebar(responses) {
    rooms.value = result(responses, 'rooms').list;
    window.dispatchEvent(new CustomEvent('team-chat-unread', { detail: {
        unread: rooms.value.reduce((sum, other) => sum + other.unread, 0), newest: newestOf(rooms.value),
    } }));
    window.dispatchEvent(new CustomEvent('tallport:notifications-unread', { detail: result(responses, 'n').total }));
}

/** A message written or pinned (realtime): the window again (the newest, if shown), the pins and the details. */
let refreshing = null;
let again = false;
const changed = new Set();
function refresh(id) {
    if (id) {
        known.delete(id);
        changed.add(id);
    }
    if (refreshing) {
        again = true;
        return;
    }
    refreshing = (async () => {
        do {
            again = false;
            const ids = [...changed];
            changed.clear();
            const extra = [...pinnedCalls(), ['TeamRoom/get', { ids: [mailboxId()] }, 'room']];
            if (ids.length) {
                extra.push(['TeamMessage/get', { ids }, 'x']);
            }
            await opened;
            // From the first one shown on, as many as a window has; a full one moves along with the newest.
            const full = newest() && messages.value.length >= settings().window;
            const responses = await show({ position: full ? -settings().window : shownAt.value.position }, extra, answers => {
                if (ids.length) {
                    put(result(answers, 'x').list);
                }
            });
            if (!responses) {
                return;
            }
            pinned.value = result(responses, 'p').list;
            room.value = result(responses, 'room').list[0] || room.value;
            state.value = 'ready';
        } while (again);
    })().catch(() => {}).finally(() => {
        refreshing = null;
    });
}

/** The newest messages read, when they're in view at the bottom of the newest window. */
async function acknowledge() {
    const scroller = document.querySelector('.team-room__history');
    const last = messages.value[messages.value.length - 1];
    if (state.value !== 'ready' || !scroller || !last || !newest() || Number(last.id) <= acknowledged || scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight >= 24) {
        return;
    }
    acknowledged = Number(last.id);
    try {
        sidebar(await api([['TeamRoom/set', { update: { [mailboxId()]: { lastReadId: last.id } } }, 's'], roomsCall(), unreadNotificationsCall()]));
    } catch (error) {
        acknowledged = 0;
    }
}

/** Load Older: a page more of them, up to a window of messages (then it moves back). */
function older(more = settings().page) {
    const position = Math.max(0, shownAt.value.position - more);
    const action = () => show({ position, limit: Math.min(settings().window, shownAt.value.position - position + messages.value.length) });
    return history.current ? history.current.preservePosition(action) : action();
}

/** The search is of the messages loaded: a whole window of them, once it's used. */
function searching() {
    const more = settings().window - messages.value.length;
    if (more > 0 && shownAt.value.position > 0 && newest() && !loading.value) {
        older(more).catch(() => {});
    }
}

function newer() {
    const position = shownAt.value.position + settings().page;
    const action = () => show(position + settings().window >= shownAt.value.total ? { position: -settings().window } : { position });
    return history.current ? history.current.preservePosition(action) : action();
}

/** Jump to Latest in an older window: the newest window first. */
function latest(event) {
    if (newest()) {
        return;
    }
    event.preventDefault();
    show({ position: -settings().first }).then(() => requestAnimationFrame(() => {
        if (history.current) {
            history.current.jumpToLatest({ focus: true });
        }
        acknowledge();
    })).catch(() => toast(label('error'), { tone: 'danger' }));
}

/** A pinned message in view (the room in place of the details when narrow), in its window if it isn't shown. */
async function jump(id) {
    const workspace = document.querySelector('.app-workspace');
    if (workspace) {
        workspace.dataset.view = '';
    }
    search.value = '';
    try {
        if (!messages.value.some(message => message.id === id)) {
            await show({ anchor: id, anchorOffset: -Math.floor(settings().window / 2) });
        }
        focusId.value = id;
    } catch (error) {
        toast(label('error'), { tone: 'danger' });
    }
}

/** Pinned for everyone, or not any more: shown at once. */
async function pin(message) {
    await opened;
    const swap = isPinned => {
        put([{ ...known.get(message.id) || message, isPinned }]);
        messages.value = messages.value.map(other => other.id === message.id ? known.get(message.id) : other);
    };
    swap(!message.isPinned);
    try {
        const responses = await api([['TeamMessage/set', { update: { [message.id]: { isPinned: !message.isPinned } } }, 's'], ...pinnedCalls()]);
        const answer = result(responses, 's');
        if (!answer.updated || !(message.id in answer.updated)) {
            throw new Error('Not pinned');
        }
        pinned.value = result(responses, 'p').list;
    } catch (error) {
        swap(message.isPinned);
        toast(label('error'), { tone: 'danger' });
    }
}

/** Files attached: uploaded at once, sent with the message. */
function attach(list) {
    for (const file of list) {
        if (files.value.length >= 10) {
            toast(label('too_many_files', { attribute: label('attachments'), max: 10 }), { tone: 'danger' });
            break;
        }
        if (file.size > settings().maxFileSize) {
            toast(label('file_too_large', { attribute: file.name, max: Math.floor(settings().maxFileSize / 1024) }), { tone: 'danger' });
            continue;
        }
        const key = ++fileKey;
        const change = patch => {
            files.value = files.value.map(one => one.key === key ? { ...one, ...patch } : one);
        };
        const done = upload(file).then(blob => change({ blobId: blob.blobId, uploading: false }), () => {
            files.value = files.value.filter(one => one.key !== key);
            toast(label('error'), { tone: 'danger' });
        });
        files.value = [...files.value, { key, name: file.name, blobId: null, uploading: true, done }];
    }
}

async function send(event) {
    event.preventDefault();
    if (sending.value) {
        return;
    }
    sending.value = true;
    const mine = drawing;
    try {
        await Promise.all([opened, ...files.value.map(file => file.done)]);
        const text = body.value;
        const attached = files.value.filter(file => file.blobId);
        if (!text.trim() && !attached.length) {
            return;
        }
        const responses = await api([
            ['TeamMessage/set', { create: { message: { mailboxId: mailboxId(), body: text, attachments: attached.map(file => ({ blobId: file.blobId, name: file.name })) } } }, 's'],
            ['TeamRoom/get', { ids: [mailboxId()] }, 'room'],
            roomsCall(),
            unreadNotificationsCall(),
        ]);
        const answer = result(responses, 's');
        const created = answer.created && answer.created.message;
        if (!created) {
            const refused = answer.notCreated && answer.notCreated.message;
            toast((refused && refused.description) || label('error'), { tone: 'danger' });
            return;
        }
        if (mine !== drawing) {
            return;
        }
        body.value = '';
        files.value = files.value.filter(file => !attached.includes(file));
        firstNewId.value = null;
        acknowledged = Math.max(acknowledged, Number(created.id));
        put([created]);
        if (newest()) {
            messages.value = messages.value.filter(message => message.id !== created.id).concat(created);
            shownAt.value = { ...shownAt.value, total: shownAt.value.position + messages.value.length };
        } else {
            await show({ position: -settings().first });
        }
        room.value = result(responses, 'room').list[0] || room.value;
        sidebar(responses);
        requestAnimationFrame(() => history.current && history.current.jumpToLatest({ smooth: false }));
    } catch (error) {
        toast(label('error'), { tone: 'danger' });
    } finally {
        sending.value = false;
    }
}

// A message written or pinned in a room the user sees (push.js): this room's, if it's open; else
// the one Team Chat opens is fetched again.
window.addEventListener('tallport:team-message', event => {
    const detail = event.detail || {};
    if (shows() && detail.mailboxId === mailboxId()) {
        refresh(detail.messageId || null);
    } else if (!shows() && currentRoom && detail.mailboxId === currentRoom.id) {
        aheadSoon(1000);
    }
});

const avatar = person => person.photoUrl ? html`<${Avatar} src=${person.photoUrl} />` : html`<${Avatar}>${person.initials}<//>`;

/** Days, and "New" from the first new message on; a run of one person's messages minutes apart shows them once. */
function sections(list) {
    const found = [];
    let previous = null;
    for (const message of list) {
        const isNew = firstNewId.value !== null && Number(message.id) >= Number(firstNewId.value);
        const key = isNew ? 'new' : dayKey(message.createdAt);
        let section = found[found.length - 1];
        if (!section || section.key !== key) {
            section = { key, name: isNew ? label('new') : dayName(message.createdAt), isNew, items: [] };
            found.push(section);
            previous = null;
        }
        // A pinned message starts its own run (its name, time and pin show).
        const continued = !!previous && previous.userId === message.userId && !message.isPinned
            && Math.abs(Date.parse(message.createdAt) - Date.parse(previous.createdAt)) < 300000;
        section.items.push({ message, continued });
        previous = message;
    }
    return found;
}

const matches = (message, query) => (message.author.name + ' ' + message.body + ' ' + message.attachments.map(file => file.name).join(' '))
    .toLocaleLowerCase().includes(query);

/** The room's name, the other rooms, its members, a search of the messages shown, and its details when narrow. */
function TeamToolbar() {
    const current = room.value;
    if (!current) {
        return null;
    }
    const list = rooms.value;
    return [
        html`<div class="app-list-title team-room__title">
            <div class="team-room__heading">
                <h1>${label('team_title', { mailbox: current.name })}</h1>
                ${list.length > 1 ? html`<${Menu} title=${label('team_chat')} class="team-room__switcher" trigger=${html`<${Icon} name="chevron-down" />`}
                        triggerProps=${{ class: 'f-button--ghost f-button--icon f-button--small', 'aria-label': label('switch_team_chat') }}>
                    ${list.map(other => html`<${MenuRadio} key=${other.id} checked=${other.id === current.id}
                            aria-label=${other.unread ? label('room_unread', { mailbox: other.name, count: other.unread }) : undefined}
                            onClick=${() => go(address(other.id))}>
                        ${other.name}${other.unread ? html` <span class="f-badge f-badge--accent">${other.unread}</span>` : null}
                    <//>`)}
                <//>` : null}
            </div>
            <p>${current.members.map(member => member.firstName || member.name).join(', ')}</p>
        </div>`,
        html`<span class="f-toolbar__spacer"></span>`,
        html`<${Search} label=${label('search_loaded')} placeholder=${label('search_loaded')} wrapper=${{ class: 'team-room__search' }}
            value=${search.value} onFocus=${searching} onInput=${event => { search.value = event.target.value; }} />`,
        html`<button type="button" class="f-button f-button--ghost f-button--icon app-inspector-toggle" aria-controls="app-inspector"
            aria-label=${label('show_chat_details')} title=${label('show_chat_details')}
            onClick=${event => {
                event.currentTarget.closest('.app-workspace').dataset.view = 'inspector';
                requestAnimationFrame(() => document.querySelector('.app-inspector-back')?.focus());
            }}><${Icon} name="info" /></button>`,
    ];
}

function Entry({ message, continued }) {
    const name = message.author.name;
    return html`<li data-fruit-history-anchor=${message.id}>
        <${Message} continued=${continued} id=${'team-message-' + message.id} tabindex="-1" datetime=${message.createdAt}
            aria-label=${label(message.isPinned ? 'message_from_pinned' : 'message_from', { name })}
            avatar=${avatar(message.author)} author=${name}
            time=${html`<span title=${full(message.createdAt)}>${clock(message.createdAt)}</span>${message.isPinned ? html` <${Icon} name="pin" class="f-icon team-room__pinned" />` : null}`}
            actionsLabel=${label('message_actions')}
            actions=${html`<${Button} variant="ghost" size="small" class="f-button--icon" aria-pressed=${message.isPinned ? 'true' : 'false'}
                aria-label=${label('pin_message')} title=${label('pin_message')} onClick=${() => pin(message)}><${Icon} name="pin" /><//>`}
            attachments=${message.attachments.length ? message.attachments.map(file => html`<${Attachment} key=${file.id} href=${file.url} target="_blank"
                leading=${html`<${Icon} name="paperclip" />`} detail=${size(file.size)}>${file.name}<//>`) : null}>
            ${message.body !== '' ? html`<p class="team-room__text" dangerouslySetInnerHTML=${{ __html: message.bodyHtml }} />` : null}
        <//>
    </li>`;
}

/** The room: its history, a window of messages at a time, and the composer docked below. */
function TeamRoom() {
    const current = room.value;
    const list = messages.value;
    const scrollTimer = useRef(null);
    // Shown at the bottom of the newest window: read.
    useEffect(() => {
        const frame = requestAnimationFrame(() => acknowledge());
        return () => cancelAnimationFrame(frame);
    }, [list]);
    useEffect(() => {
        if (!focusId.value) {
            return;
        }
        const target = document.getElementById('team-message-' + focusId.value);
        if (target) {
            target.scrollIntoView({ block: 'center' });
            target.focus({ preventScroll: true });
        }
        focusId.value = null;
    }, [focusId.value, list]);
    if (!current) {
        return null;
    }
    const query = search.value.trim().toLocaleLowerCase();
    const shown = query ? list.filter(message => matches(message, query)) : list;
    const scrolled = () => {
        clearTimeout(scrollTimer.current);
        scrollTimer.current = setTimeout(acknowledge, 200);
    };
    const pager = (text, action) => html`<div class="team-room__pager">
        <${Button} variant="ghost" size="small" disabled=${loading.value} onClick=${() => action().catch(() => toast(label('error'), { tone: 'danger' }))}>${text}<//>
    </div>`;
    return html`<div class="team-room">
        <${History} label=${label('team_history', { mailbox: current.name })} latestLabel=${label('jump_to_latest')} handle=${history}
                class="team-room__history" onScroll=${scrolled} onfruit-history-latest=${latest}>
            ${shownAt.value.position > 0 ? pager(label('load_older'), older) : null}
            ${sections(shown).map(section => html`<div class="team-room__section" key=${section.key}>
                <${Divider} tone=${section.isNew ? 'accent' : 'neutral'} ...${section.isNew ? { 'aria-label': label('new_messages') } : {}}>${section.name}<//>
                <${Thread} density="compact" aria-label=${section.name}>
                    ${section.items.map(item => html`<${Entry} key=${item.message.id} message=${item.message} continued=${item.continued} />`)}
                <//>
            </div>`)}
            ${state.value === 'loading' && !list.length ? html`<div class="app-loading" role="status"><${Spinner} /><span class="f-sr-only">${label('loading')}</span></div>` : null}
            ${state.value === 'failed' && !list.length ? html`<${EmptyState} class="team-room__empty"
                    actions=${html`<${Button} onClick=${() => go(address(current.id), { replace: true })}>${label('try_again')}<//>`}>
                ${label('page_failed')}
            <//>` : null}
            ${state.value === 'ready' && !list.length ? html`<${EmptyState} class="team-room__empty" icon=${html`<${Icon} name="messages-square" />`} title=${label('room_empty_title')}>
                ${label('room_empty', { mailbox: current.name })}
            <//>` : null}
            ${!newest() ? pager(label('load_newer'), newer) : null}
            ${query && !shown.length ? html`<p class="f-help team-room__no-results">${label('no_loaded_matches')}</p>` : null}
        <//>
        <${RoomComposer} current=${current} />
    </div>`;
}

/** One line that grows; Enter sends (App\Misc\KeyboardShortcuts), @ mentions a teammate. */
function RoomComposer({ current }) {
    const input = useRef(null);
    const id = 'team-composer-' + current.id;
    const busy = sending.value || files.value.some(file => file.uploading);
    const others = current.members.filter(member => member.id !== me());
    return html`<${Composer} class="team-room__composer" onSubmit=${send}>
        ${files.value.length ? html`<ul class="team-room__files" aria-label=${label('files_to_send')}>
            ${files.value.map(file => html`<li key=${file.key}>
                <${Chip} remove=${label('remove_name', { name: file.name })} slots=${{ remove: { onClick: () => { files.value = files.value.filter(one => one.key !== file.key); } } }}>
                    ${file.uploading ? html`<${Spinner} /> ` : null}${file.name}
                <//>
            </li>`)}
        </ul>` : null}
        <label class="f-sr-only" for=${id}>${label('message_team', { mailbox: current.name })}</label>
        <input type="file" multiple hidden ref=${input} onChange=${event => {
            attach([...event.target.files]);
            event.target.value = '';
        }} />
        <div class="f-composer__field">
            <${Autocomplete} trigger="@" options=${others.map(member => html`<option value=${'@' + member.mentionName}>${member.name}</option>`)}
                    messages=${{ label: label('suggestions'), countMessage: label('count_suggestions'), noSuggestions: label('no_suggestions') }}>
                <textarea id=${id} class="f-input f-composer__input" rows="1" value=${body.value} placeholder=${label('message_team', { mailbox: current.name })}
                    aria-describedby="team-room-help" onInput=${event => { body.value = event.target.value; }}
                    onKeyDown=${event => {
                        if (sends(event, 'chat')) {
                            event.preventDefault();
                            event.target.form.requestSubmit();
                        }
                    }}></textarea>
            <//>
            <${Button} variant="ghost" class="f-button--icon" aria-label=${label('attach_files')} title=${label('attach_files')} onClick=${() => input.current.click()}>
                <${Icon} name="paperclip" />
            <//>
            <${Button} type="submit" variant="primary" class="f-button--icon f-composer__send" aria-label=${label('send')} aria-busy=${busy ? 'true' : undefined}>
                <${Icon} name="send" />
            <//>
        </div>
        <p class="f-sr-only" id="team-room-help">${label('team_help')}</p>
    <//>`;
}

/** The details' toolbar: back to the room (a narrow window shows one or the other), its title. */
function DetailsBar() {
    return [
        html`<button type="button" class="f-button f-button--ghost f-button--icon app-inspector-back" aria-label=${label('back_to_team_chat')} title=${label('back_to_team_chat')}
            onClick=${event => {
                event.currentTarget.closest('.app-workspace').dataset.view = '';
                requestAnimationFrame(() => document.querySelector('.app-inspector-toggle')?.focus());
            }}><${Icon} name="chevron-left" /></button>`,
        html`<h2 class="app-inspector-title">${label('details')}</h2>`,
        html`<span class="f-toolbar__spacer"></span>`,
        html`<${Icon} name="info" class="f-icon team-room__details-icon" />`,
    ];
}

/** The room's details: its people, pinned messages (each opens in the room) and newest files. */
function TeamDetails() {
    const current = room.value;
    // Nothing to say about a room until the API answers.
    if (!current || (state.value !== 'ready' && !current.members.length)) {
        return null;
    }
    return html`<div class="team-details">
        <section class="inspector-section">
            <h3>${label('people')} <span class="f-muted">${current.members.length}</span></h3>
            <ul class="team-details__list team-details__people">
                ${current.members.map(member => html`<li key=${member.id}>
                    ${avatar(member)}<span>${member.name}</span>${member.id === me() ? html`<small class="f-muted">${label('you_label')}</small>` : null}
                </li>`)}
            </ul>
        </section>
        <section class="inspector-section">
            <h3>${label('pinned')} ${pinned.value.length ? html`<span class="f-badge">${pinned.value.length}</span>` : null}</h3>
            ${pinned.value.length ? html`<ul class="team-details__list">
                ${pinned.value.map(message => html`<li key=${message.id}>
                    <button type="button" class="team-details__pin" onClick=${() => jump(message.id)}>
                        <span class="team-details__pin-author"><strong>${message.author.name}</strong> <time datetime=${message.createdAt}>${dayName(message.createdAt)}, ${clock(message.createdAt)}</time></span>
                        <span class="team-details__pin-text">${message.body !== '' ? message.body : message.attachments.map(file => file.name).join(', ')}</span>
                    </button>
                </li>`)}
            </ul>` : html`<p class="f-help">${label('pin_help')}</p>`}
        </section>
        <section class="inspector-section">
            <h3>${label('recent_files')}</h3>
            ${current.recentFiles.length ? current.recentFiles.map(file => html`<${Attachment} key=${file.id} href=${file.url} target="_blank"
                leading=${html`<${Icon} name="paperclip" />`} detail=${(file.authorName ? file.authorName + ' · ' : '') + size(file.size)}>${file.name}<//>`)
                : html`<p class="f-help">${label('files_help')}</p>`}
        </section>
    </div>`;
}
