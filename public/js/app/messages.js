import { signal } from '@preact/signals';
import { api, ref, result } from './api.js';
import * as store from './store.js';

/*
 * Conversations' messages (Message/get), oldest first, with the paneVersion they are of: from
 * memory, the browser's copy (public/js/inbox.js) or the API. When a conversation's paneVersion
 * changes (a sync), its messages are fetched again the next time it's shown, or ahead.
 *
 * A change made here shows at once (patch()): a note deleted is gone, a message being translated
 * says so, until the server's messages replace it.
 */

const loaded = new Map();
const loading = new Map();
/** Conversations whose messages couldn't be had (asked last): no connection, or offline without a copy. */
const missing = new Set();
const patches = new Map();

/** Changes with every change, for what's drawn from messages. */
export const messagesRevision = signal(0);

/** Translations on their way (App\Events\RealtimeConvTranslating): the HTML so far, by message ID. */
export const translating = signal({});

function changed() {
    messagesRevision.value++;
}

/**
 * A conversation's messages as shown ({version, list, current}): current when they are of its
 * paneVersion now; null before any are known.
 */
export function messagesOf(id) {
    messagesRevision.value;
    const found = loaded.get(String(id));
    if (!found) {
        return null;
    }
    const conversation = store.conversation(String(id));
    const list = found.list
        .map(message => (patches.has(message.id) ? { ...message, ...patches.get(message.id) } : message))
        .filter(message => !message.gone);
    return { version: found.version, list, current: !conversation || conversation.paneVersion === found.version };
}

/** Whether a conversation's messages are being fetched. */
export function fetching(id) {
    messagesRevision.value;
    return loading.has(String(id));
}

/** Whether a conversation's messages couldn't be had, and none are kept. */
export function failed(id) {
    messagesRevision.value;
    return missing.has(String(id)) && !loaded.has(String(id));
}

/**
 * A conversation's messages as its paneVersion has them: kept ones at once, the server's when
 * those are of another version (or missing); null when they can't be had (failed()). Each
 * conversation once at a time.
 */
export function ensure(id) {
    id = String(id);
    const conversation = store.conversation(id);
    const have = loaded.get(id);
    if (have && conversation && have.version === conversation.paneVersion) {
        return Promise.resolve(have);
    }
    if (loading.has(id)) {
        return loading.get(id);
    }
    const promise = (async () => {
        if (!have && window.TallportInbox) {
            const kept = await window.TallportInbox.messages(id);
            if (kept && !loaded.has(id)) {
                loaded.set(id, kept);
                changed();
                const now = store.conversation(id);
                if (now && now.paneVersion === kept.version) {
                    return kept;
                }
            }
        }
        if (navigator.onLine === false) {
            return loaded.get(id) ?? null;
        }
        return fetchMessages([id]).then(found => found[id] ?? null);
    })().catch(() => loaded.get(id) ?? null).then(found => {
        found ? missing.delete(id) : missing.add(id);
        return found;
    }).finally(() => {
        loading.delete(id);
        changed();
    });
    loading.set(id, promise);
    changed();
    return promise;
}

/** Whether a conversation's messages are kept here or in the browser's copy (offline, it opens only then). */
export async function available(id) {
    id = String(id);
    if (loaded.has(id)) {
        return true;
    }
    return !!(window.TallportInbox && (await window.TallportInbox.messages(id)));
}

/** Fetched again now (after a change made here). */
export function refresh(id) {
    return fetchMessages([String(id)]).then(found => found[String(id)] ?? null);
}

/**
 * Conversations' messages from the API, each with the conversation (its paneVersion), in one
 * request: kept in memory and in the copy.
 */
async function fetchMessages(ids) {
    const calls = [['Conversation/get', { ids }, 'c']];
    ids.forEach((id, i) => {
        calls.push(['Message/query', { filter: { conversationId: id } }, 'q' + i]);
        calls.push(['Message/get', { '#ids': ref('q' + i, 'Message/query', '/ids') }, 'g' + i]);
    });
    return take(await api(calls), ids);
}

/** The answers to fetchMessages()'s calls (by ID), kept. */
function take(responses, ids) {
    const conversations = result(responses, 'c');
    store.put(conversations.list);
    store.remove(conversations.notFound);
    const versions = {};
    for (const object of conversations.list) {
        versions[object.id] = object.paneVersion;
    }
    const found = {};
    let progress = translating.value;
    ids.forEach((id, i) => {
        if (!(id in versions)) {
            return;
        }
        const fresh = { version: versions[id], list: result(responses, 'g' + i).list };
        loaded.set(id, fresh);
        for (const message of fresh.list) {
            patches.delete(message.id);
            // Translated since: what came through realtime is done with.
            if (!message.isTranslating && progress[message.id] !== undefined) {
                progress = { ...progress };
                delete progress[message.id];
            }
        }
        found[id] = fresh;
        if (window.TallportInbox) {
            window.TallportInbox.saveMessages(id, fresh.version, fresh.list);
        }
    });
    translating.value = progress;
    changed();
    return found;
}

/**
 * Conversations the user may open next (the next in the list, the top of the folder): their
 * messages fetched ahead, a few at a time, when kept ones are missing or out of date.
 */
let aheadQueue = [];
let aheadBusy = false;
export function ahead(ids) {
    aheadQueue = ids.map(String).filter((id, i, all) => all.indexOf(id) === i);
    aheadNext();
}

async function aheadNext() {
    if (aheadBusy || navigator.onLine === false) {
        return;
    }
    const wanted = [];
    while (aheadQueue.length && wanted.length < 5) {
        const id = aheadQueue.shift();
        const conversation = store.conversation(id);
        if (!conversation || loading.has(id)) {
            continue;
        }
        let have = loaded.get(id);
        if (!have && window.TallportInbox) {
            have = await window.TallportInbox.messages(id);
            if (have && !loaded.has(id)) {
                loaded.set(id, have);
            }
        }
        if (!have || have.version !== conversation.paneVersion) {
            wanted.push(id);
        }
    }
    if (!wanted.length) {
        return;
    }
    aheadBusy = true;
    try {
        await fetchMessages(wanted);
    } catch (error) {
        // Fetched when opened instead.
    }
    aheadBusy = false;
    (window.requestIdleCallback || setTimeout)(aheadNext);
}

/** Messages shown otherwise until the server's messages come: { id: properties }. Returns its undo. */
export function patch(changes) {
    const before = new Map();
    for (const [id, properties] of Object.entries(changes)) {
        before.set(id, patches.get(id));
        patches.set(id, { ...(patches.get(id) || {}), ...properties });
    }
    changed();
    return () => {
        for (const [id, previous] of before) {
            if (previous === undefined) {
                patches.delete(id);
            } else {
                patches.set(id, previous);
            }
        }
        changed();
    };
}

/** A translation on its way (push.js): the HTML so far, when it's newer than what's shown. */
const translatingAt = {};
export function translationProgress({ messageId, content, at }) {
    const id = String(messageId);
    if ((translatingAt[id] || 0) > at) {
        return;
    }
    translatingAt[id] = at;
    translating.value = { ...translating.value, [id]: content };
}

export function listen() {
    window.addEventListener('tallport:translating', event => translationProgress(event.detail || {}));
    // Links in messages open in a new tab.
    document.addEventListener('click', event => {
        const link = event.target.closest && event.target.closest('.thread-content a[href]');
        if (link) {
            link.target = '_blank';
        }
    });
}
