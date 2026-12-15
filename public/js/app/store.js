import { signal, batch } from '@preact/signals';
import { api, result } from './api.js';
import { appConfig } from './config.js';

/*
 * What the app knows: conversations, with the folders, mailboxes and people the lists show, and
 * who else has conversations open. It comes from the browser's copy (public/js/inbox.js) and its
 * syncs, and the API.
 *
 * A change made here shows at once (preview()): a patch over the conversation until the server's
 * answer replaces it, or it's undone. `revision` changes with every change, for what's drawn from
 * conversations; folders, mailboxes, users and presence are signals themselves.
 */

const conversations = new Map();
const previews = new Map();
let previewCount = 0;

export const revision = signal(0);
export const folders = signal({});
export const mailboxes = signal({});
export const users = signal({});
export const presence = signal({});
/** The browser keeps a copy and has read it (the lists can then be drawn from it). */
export const copyReady = signal(false);
/**
 * What's known is as the server has it: its answer, or a copy synced just now; a copy of before is
 * once its sync is in (or takes long).
 */
export const fresh = signal(false);
const FRESH = 2 * 60 * 1000;
const SYNC_WAIT = 4000;
/** Connected: what needs the server is disabled while offline. */
export const online = signal(navigator.onLine !== false);

function changed() {
    revision.value++;
}

function keyed(list) {
    const found = {};
    for (const object of list || []) {
        found[object.id] = object;
    }
    return found;
}

/** Conversations as the server gives them. */
export function put(list) {
    if (!list || !list.length) {
        return;
    }
    for (const object of list) {
        conversations.set(object.id, object);
    }
    weigh();
    changed();
}

/** Some properties of conversations, as the server's answer to a change says them. */
export function merge(id, properties) {
    const object = conversations.get(id);
    if (object && properties) {
        conversations.set(id, applyPatch(object, properties));
    }
}

export function remove(ids) {
    let gone = false;
    for (const id of ids || []) {
        gone = conversations.delete(id) || gone;
    }
    if (gone) {
        changed();
    }
}

export function has(id) {
    return conversations.has(id);
}

/** Folders, mailboxes and people, as the API gives them (Folder/get, Mailbox/get, User/get). */
export function putOthers({ folders: folderList, mailboxes: mailboxList, users: userList }) {
    batch(() => {
        if (folderList) {
            folders.value = keyed(folderList);
            weigh(true);
        }
        if (mailboxList) {
            mailboxes.value = keyed(mailboxList);
        }
        if (userList) {
            users.value = { ...users.value, ...keyed(userList) };
        }
    });
}

/** A patch (JMAP's: "keywords/$seen": true) applied to a conversation. */
export function applyPatch(object, patch) {
    const next = { ...object, keywords: { ...object.keywords } };
    for (const [path, value] of Object.entries(patch)) {
        if (path.startsWith('keywords/')) {
            const keyword = path.slice('keywords/'.length);
            if (value) {
                next.keywords[keyword] = true;
            } else {
                delete next.keywords[keyword];
            }
        } else if (path === 'keywords') {
            next.keywords = { ...value };
        } else {
            next[path] = value;
        }
    }
    return next;
}

/** A conversation as shown: the server's, with the changes made here since. */
export function conversation(id) {
    const object = conversations.get(id);
    if (!object) {
        return null;
    }
    const patches = previews.get(id);
    return patches ? patches.reduce((shown, entry) => applyPatch(shown, entry.patch), object) : object;
}

/** Whether a change made here waits for the server's answer. */
export function previewed(id) {
    return previews.has(id);
}

/** Every conversation known, as shown. */
export function all() {
    return Array.from(conversations.keys(), conversation);
}

/**
 * Folders whose every conversation is known here. Judged by their totals when those come: a change
 * says what left a folder before the next sync says how many it has now.
 */
const whole = new Set();

/** totals: the folders' totals are new (else more conversations are known). */
function weigh(totals = false) {
    const counts = {};
    for (const object of conversations.values()) {
        for (const id of Object.keys(object.folderIds || {})) {
            counts[id] = (counts[id] || 0) + 1;
        }
    }
    for (const folder of Object.values(folders.value)) {
        if (folder.totalConversations !== null && (counts[folder.id] || 0) >= folder.totalConversations) {
            whole.add(folder.id);
        } else if (totals) {
            whole.delete(folder.id);
        }
    }
}

/** Whether every conversation in a folder is known here. */
export function holds(folderId) {
    return whole.has(folderId);
}

/**
 * A change shown at once, before the server answers: { id: patch }. Returns its end: done() when
 * the server's answer is in (or undone), which takes the patch away.
 */
export function preview(patches) {
    const token = ++previewCount;
    for (const [id, patch] of Object.entries(patches)) {
        previews.set(id, (previews.get(id) || []).concat([{ token, patch }]));
    }
    changed();
    return function done() {
        let any = false;
        for (const id of Object.keys(patches)) {
            const left = (previews.get(id) || []).filter(entry => entry.token !== token);
            any = true;
            if (left.length) {
                previews.set(id, left);
            } else {
                previews.delete(id);
            }
        }
        if (any) {
            changed();
        }
    };
}

/** Conversations fetched again (after a change elsewhere, such as the open conversation's toolbar). */
export async function refresh(ids) {
    ids = (ids || []).map(String).filter(Boolean);
    if (!ids.length) {
        return;
    }
    const responses = await api([['Conversation/get', { ids }, 'get']]);
    const found = result(responses, 'get');
    put(found.list);
    remove(found.notFound);
}

/** Folders, mailboxes and people from the API: without a copy, or one that lacks a folder. */
export async function refreshOthers() {
    const responses = await api([
        ['Folder/get', { ids: null }, 'folders'],
        ['Mailbox/get', { ids: null }, 'mailboxes'],
        ['User/get', { ids: null }, 'users'],
    ]);
    putOthers({ folders: result(responses, 'folders').list, mailboxes: result(responses, 'mailboxes').list, users: result(responses, 'users').list });
    fresh.value = true;
}

/** Who has conversations open (Presence/get), from the server. */
export function putPresence(list) {
    if (!list || !list.length) {
        return;
    }
    const next = { ...presence.value };
    for (const item of list) {
        next[item.id] = item.viewers.map(viewer => ({ userId: viewer.userId, replying: viewer.isReplying }));
    }
    presence.value = next;
}

let presenceAsked = new Set();
const presenceAskedEver = new Set();
let presenceTimer = null;
/** Who has these conversations open, asked once for each, a few at a time (push says who comes and goes). */
export function askPresence(ids) {
    for (const id of ids) {
        if (!(id in presence.value) && !presenceAskedEver.has(id)) {
            presenceAsked.add(id);
            presenceAskedEver.add(id);
        }
    }
    clearTimeout(presenceTimer);
    presenceTimer = setTimeout(async () => {
        const asked = Array.from(presenceAsked).slice(0, 500);
        presenceAsked = new Set();
        if (!asked.length) {
            return;
        }
        try {
            putPresence(result(await api([['Presence/get', { ids: asked }, 'presence']]), 'presence').list);
        } catch (error) {
            // Shown without it; push says who comes and goes.
        }
    }, 150);
}

/** Someone opened or left a conversation, or started or stopped replying (push.js). */
function viewer({ conversationId, userId, firstName, replying, finished }) {
    const id = String(conversationId);
    const user = String(userId);
    let viewers = (presence.value[id] || []).filter(item => item.userId !== user);
    if (!finished) {
        viewers = viewers.concat([{ userId: user, replying: !!replying, firstName }]);
    }
    viewers.sort((a, b) => (b.replying ? 1 : 0) - (a.replying ? 1 : 0));
    presence.value = { ...presence.value, [id]: viewers };
}

let copying = null;
/**
 * The browser's copy (inbox.js, once it has started: the page loaded), read once; then each sync's
 * changes (in this tab, or in the one that syncs, through it).
 */
export function copied() {
    copying = copying || (window.TallportInbox ? window.TallportInbox.ready.then(fromCopy) : Promise.resolve());
    return copying;
}

async function fromCopy() {
    const inbox = window.TallportInbox;
    if (!inbox.keeps()) {
        return;
    }
    const snapshot = await inbox.snapshot();
    if (!snapshot) {
        return;
    }
    batch(() => {
        // What the server said meanwhile stays.
        for (const object of snapshot.conversations) {
            if (!conversations.has(object.id)) {
                conversations.set(object.id, object);
            }
        }
        weigh();
        changed();
        if (snapshot.folders && !Object.keys(folders.value).length) {
            putOthers(snapshot);
        }
        copyReady.value = true;
        if (navigator.onLine === false || snapshot.synced > Date.now() - FRESH) {
            fresh.value = true;
        }
    });
    setTimeout(() => (fresh.value = true), SYNC_WAIT);
}

/** A sync's changes (inbox.js): the conversations it fetched, those gone, and the folders and the rest. */
function synced({ conversations: list, destroyed, folders: folderList, mailboxes: mailboxList, users: userList }) {
    batch(() => {
        put(list);
        remove(destroyed);
        putOthers({ folders: folderList, mailboxes: mailboxList, users: userList });
        // A sync's last word.
        if (folderList) {
            fresh.value = true;
        }
    });
}

export function listen() {
    window.addEventListener('tallport:inbox-synced', event => synced(event.detail || {}));
    window.addEventListener('tallport:presence', event => viewer(event.detail || {}));
    window.addEventListener('online', () => (online.value = true));
    window.addEventListener('offline', () => (online.value = false));
    // A mailbox's notifications muted or not (here, or in the sidebar: sidebar.js).
    window.addEventListener('tallport-mute', event => {
        const id = String((event.detail || {}).mailbox_id);
        if (mailboxes.value[id]) {
            mailboxes.value = { ...mailboxes.value, [id]: { ...mailboxes.value[id], isMuted: !!event.detail.muted } };
        }
    });
}

/** The user's own ID. */
export function me() {
    return appConfig().user;
}
