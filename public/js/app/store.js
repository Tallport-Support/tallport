import { signal, batch } from '@preact/signals';
import { api, byId, result } from './api.js';
import { appConfig } from './config.js';

/*
 * What the app knows: conversations, with the folders, mailboxes and people the lists show, and
 * who else has conversations open. It comes from the page's answers (BrowserApp::listData()), the
 * browser's copy (public/js/inbox.js) and its syncs, and the API.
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

/** How many known conversations a folder's list has, as the server last said (not the changes made here). */
export function countIn(folderId) {
    let count = 0;
    for (const object of conversations.values()) {
        if (object.folderIds && object.folderIds[folderId]) {
            count++;
        }
    }
    return count;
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

/** Folders, mailboxes and people fetched again (a list's order changed). */
export async function refreshOthers() {
    const responses = await api([['Folder/get', { ids: null }, 'folders']]);
    putOthers({ folders: result(responses, 'folders').list });
}

/**
 * The page's answers (BrowserApp::listData()): folders, mailboxes, people, a folder's first
 * conversations and who has them open. Returns the folder's query result.
 */
export function seed(methodResponses) {
    const responses = byId(methodResponses);
    let query = null;
    batch(() => {
        try {
            putOthers({
                folders: result(responses, 'folders').list,
                mailboxes: result(responses, 'mailboxes').list,
                users: result(responses, 'users').list,
            });
            put(result(responses, 'conversations').list);
            query = result(responses, 'query');
            putPresence(result(responses, 'presence').list);
        } catch (error) {
            // A part missing: what's there shows; the rest comes from the copy or the API.
        }
    });
    return query;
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
/** Who has these conversations open, asked once for each, a few at a time (the realtime channel says who comes and goes). */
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
            // Shown without it; the realtime channel says who comes and goes.
        }
    }, 150);
}

/** Someone opened or left a conversation, or started or stopped replying (realtime.js). */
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

/**
 * The browser's copy (inbox.js): read once, then each sync's changes (in this tab, or in the one
 * that syncs, through it).
 */
export async function fromCopy() {
    const inbox = window.TallportInbox;
    if (!inbox || !inbox.keeps()) {
        return;
    }
    const snapshot = await inbox.snapshot();
    if (!snapshot) {
        return;
    }
    batch(() => {
        // What the server said since the page's answers stays.
        for (const object of snapshot.conversations) {
            if (!conversations.has(object.id)) {
                conversations.set(object.id, object);
            }
        }
        changed();
        if (snapshot.folders && !Object.keys(folders.value).length) {
            putOthers(snapshot);
        }
        copyReady.value = true;
    });
}

/** A sync's changes (inbox.js): the conversations it fetched, those gone, and the folders and the rest. */
function synced({ conversations: list, destroyed, folders: folderList, mailboxes: mailboxList, users: userList }) {
    batch(() => {
        put(list);
        remove(destroyed);
        putOthers({ folders: folderList, mailboxes: mailboxList, users: userList });
    });
}

export function listen() {
    window.addEventListener('tallport:inbox-synced', event => synced(event.detail || {}));
    window.addEventListener('tallport:presence', event => viewer(event.detail || {}));
    window.addEventListener('online', () => (online.value = true));
    window.addEventListener('offline', () => (online.value = false));
    // A mailbox's notifications muted or not (here, or in the sidebar: public/js/mailboxes.js).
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
