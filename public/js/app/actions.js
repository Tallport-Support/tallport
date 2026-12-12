import { toast, confirm } from 'fruitui/preact';
import { api, result } from './api.js';
import { appConfig, label } from './config.js';
import * as store from './store.js';

/*
 * What the user does to conversations (Conversation/set): shown at once, then sent; the server's
 * answer settles it, a refusal undoes it with its reason. What can be undone says so in a toast
 * with Undo, which sends the conversations back as they were.
 */

/** Properties a change can also make change on the server (closing may take the assignee). */
const ALSO = ['status', 'assigneeId', 'state'];

function before(id, patch) {
    const shown = store.conversation(id);
    const back = {};
    if (!shown) {
        return back;
    }
    for (const path of Object.keys(patch)) {
        if (path.startsWith('keywords/')) {
            back[path] = shown.keywords[path.slice('keywords/'.length)] ? true : null;
        } else {
            back[path] = shown[path] ?? null;
        }
    }
    return back;
}

/** The rest of the page follows: the open conversation and the list's heading (Livewire), the copy. */
function followed(ids) {
    if (window.Livewire) {
        window.Livewire.dispatch('conversation-changed', { ids: ids.map(Number) });
    }
    if (window.TallportInbox) {
        window.TallportInbox.changed();
    }
}

/**
 * Patches ({ id: patch }) shown at once, then sent. `message`: a toast once done, with Undo when
 * `undo` (the patches back are worked out here). Returns the IDs changed.
 */
export async function change(patches, { message = null, undo = false } = {}) {
    const ids = Object.keys(patches);
    if (!ids.length) {
        return [];
    }
    const backs = {};
    for (const id of ids) {
        backs[id] = before(id, patches[id]);
    }
    const shown = {};
    for (const id of ids) {
        shown[id] = store.conversation(id);
    }
    const done = store.preview(patches);
    let set;
    try {
        set = result(await api([['Conversation/set', { update: patches }, 'set']]), 'set');
    } catch (error) {
        done();
        toast(label('error'), { tone: 'danger' });
        return [];
    }
    const updated = set.updated || {};
    const changed = Object.keys(updated);
    for (const id of changed) {
        store.merge(id, patches[id]);
        if (updated[id]) {
            store.merge(id, updated[id]);
            // What else changed goes back too.
            for (const property of ALSO) {
                if (property in updated[id] && !(property in backs[id]) && shown[id]) {
                    backs[id][property] = shown[id][property] ?? null;
                }
            }
        }
    }
    done();
    const refused = Object.values(set.notUpdated || {});
    if (refused.length) {
        toast(refused[0].description || label('error'), { tone: 'danger' });
    }
    if (changed.length) {
        followed(changed);
        if (message) {
            const back = {};
            for (const id of changed) {
                back[id] = backs[id];
            }
            toast(message, undo ? { tone: 'success', action: { label: label('undo'), run: () => change(back) } } : { tone: 'success' });
        }
    }
    return changed;
}

/** The same patch for each. */
function each(ids, patch) {
    const patches = {};
    for (const id of ids) {
        patches[id] = typeof patch === 'function' ? patch(id) : patch;
    }
    return patches;
}

export function markRead(ids, read) {
    return change(each(ids, { 'keywords/$seen': read ? true : null }));
}

export function star(ids, starred) {
    return change(each(ids, { 'keywords/$flagged': starred ? true : null }), { message: label(starred ? 'starred' : 'unstarred'), undo: true });
}

export function setStatus(ids, status) {
    return change(each(ids, { status }), { message: label('status_updated'), undo: true });
}

/** userId: a user's ID, or null for Anyone. */
export function assign(ids, userId) {
    return change(each(ids, { assigneeId: userId }), { message: label('assignee_updated'), undo: true });
}

/** To the Deleted folder, once confirmed. */
export async function remove(ids) {
    const ok = await confirm({ title: label('delete_confirm'), confirm: label('delete'), tone: 'danger' });
    if (!ok) {
        return [];
    }
    return change(each(ids, { state: 3 }), { message: label('deleted_toast'), undo: true });
}

/** A conversation's link to share. */
export function shareUrl(id) {
    return appConfig().share_url.replace(/0$/, String(id));
}
