/*
 * The local inbox: a copy of the user's conversations in the browser (IndexedDB), kept up to
 * date through the API (JMAP, App\Jmap): Conversation/query for what's kept, Conversation/changes
 * for what changed since, with the folders, mailboxes and people the lists show. The app's lists
 * (public/js/app/store.js) read it once (snapshot()) and then hear each sync's changes, in every
 * tab (tallport:inbox-synced); a conversation opened in place shows its snapshot at once.
 *
 * - What's kept: unread conversations, those assigned to the user and open, starred, open, and
 *   the last few days of everything, each up to a ceiling; others fetched besides go after 3 days.
 * - Encrypted: each conversation with the session's key (AES-GCM, not extractable); only IDs,
 *   dates and folder IDs stay readable, for the indexes. A new session can't read an old copy,
 *   which is wiped and synced anew; logging out deletes it.
 * - One tab syncs (Web Locks); the server's hint on the realtime channel (or a minute) says when.
 * - The sidebar's counts come from its syncs, in every tab (sidebar()); a browser that can't keep
 *   the copy fetches the folders and mailboxes alone for them.
 */
(function () {
    'use strict';

    var VERSION = 4;
    var PANES = 200;
    var TEMPORARY_DAYS = 3;
    var POLL_MS = 60000;
    var PAGE_PAUSE_MS = 250;
    // Conversations a Conversation/get (the server's maxObjectsInGet), and changes a sync.
    var PAGE = 500;

    var config = null;
    var dbName = null;
    var dbPromise = null;
    var keyPromise = null;
    var channel = null;
    // This tab syncs; something changed while it did (once more after); the wait between syncs ended.
    var leading = false;
    var again = false;
    var waiting = null;

    function read() {
        var body = document.body;
        if (!body || !body.dataset.inbox) {
            return null;
        }
        try {
            var data = JSON.parse(body.dataset.inbox);
            // The key stays in this script, not on the page.
            body.removeAttribute('data-inbox');
            return data;
        } catch (e) {
            return null;
        }
    }

    /** Whether this browser can keep the copy; without, only the sidebar's counts follow. */
    function canKeep() {
        return !!(window.indexedDB && window.crypto && crypto.subtle && navigator.locks);
    }

    function request(req) {
        return new Promise(function (resolve, reject) {
            req.onsuccess = function () { resolve(req.result); };
            req.onerror = function () { reject(req.error); };
        });
    }

    function open() {
        if (!dbPromise) {
            var req = indexedDB.open(dbName, VERSION);
            req.onupgradeneeded = function (event) {
                var db = req.result;
                // Before the API (version 3): list rows by number IDs; before messages (4). From the start.
                Array.prototype.slice.call(db.objectStoreNames).forEach(function (name) {
                    db.deleteObjectStore(name);
                });
                var conversations = db.createObjectStore('conversations', { keyPath: 'id' });
                conversations.createIndex('mailbox', 'mailbox_id');
                conversations.createIndex('folders', 'folders', { multiEntry: true });
                conversations.createIndex('activity', 'last_activity');
                db.createObjectStore('meta', { keyPath: 'k' });
                // Snapshots of conversations as they were shown (conversations.js).
                db.createObjectStore('panes', { keyPath: 'id' }).createIndex('saved', 'saved');
                // Conversations' messages (Message/get), as the app draws them (public/js/app/messages.js).
                db.createObjectStore('messages', { keyPath: 'id' }).createIndex('saved', 'saved');
            };
            dbPromise = request(req);
        }
        return dbPromise;
    }

    function store(name, mode) {
        return open().then(function (db) { return db.transaction(name, mode || 'readonly').objectStore(name); });
    }

    function key() {
        if (!keyPromise) {
            var raw = Uint8Array.from(atob(config.key), function (c) { return c.charCodeAt(0); });
            keyPromise = crypto.subtle.importKey('raw', raw, 'AES-GCM', false, ['encrypt', 'decrypt']);
        }
        return keyPromise;
    }

    function encrypt(value) {
        var iv = crypto.getRandomValues(new Uint8Array(12));
        return key().then(function (k) {
            return crypto.subtle.encrypt({ name: 'AES-GCM', iv: iv }, k, new TextEncoder().encode(JSON.stringify(value)));
        }).then(function (data) { return { iv: iv, data: data }; });
    }

    function decrypt(box) {
        return key().then(function (k) {
            return crypto.subtle.decrypt({ name: 'AES-GCM', iv: box.iv }, k, box.data);
        }).then(function (data) { return JSON.parse(new TextDecoder().decode(data)); });
    }

    function getMeta(name) {
        return store('meta').then(function (s) { return request(s.get(name)); }).then(function (entry) { return entry ? entry.v : undefined; });
    }

    function setMeta(name, value) {
        return store('meta', 'readwrite').then(function (s) { return request(s.put({ k: name, v: value })); });
    }

    /** Everything gone (a new session, another scope, a cursor too old): synced anew. */
    function wipe() {
        return open().then(function (db) {
            var tx = db.transaction(['conversations', 'meta', 'panes', 'messages'], 'readwrite');
            tx.objectStore('conversations').clear();
            tx.objectStore('meta').clear();
            tx.objectStore('panes').clear();
            tx.objectStore('messages').clear();
            return new Promise(function (resolve) { tx.oncomplete = resolve; tx.onerror = resolve; });
        });
    }

    /** The copy was made in this session (its key reads it); else it starts over. */
    function checkKey() {
        return getMeta('check').then(function (box) {
            if (!box) {
                return encrypt('tallport').then(function (box) { return setMeta('check', box); });
            }
            return decrypt(box).catch(function () {
                return wipe().then(function () { return encrypt('tallport'); }).then(function (box) { return setMeta('check', box); });
            });
        });
    }

    /** The start of the days kept whatever else, as the API writes dates. */
    function recentFrom() {
        return new Date(Date.now() - config.recent_days * 86400000).toISOString().replace(/\.\d+Z$/, 'Z');
    }

    /** Kept whatever its age: unread, open, or starred. */
    function kept(conversation) {
        var open = (conversation.status == 1 || conversation.status == 2) && conversation.state == 2;
        return !conversation.keywords.$seen || open || !!conversation.keywords.$flagged;
    }

    /**
     * Conversations as stored: readable ID, mailbox, folders, activity, "keep" and when fetched;
     * the rest encrypted. Kept: what's kept, the recent, and those already here.
     */
    function put(conversations, onlyKept) {
        if (!conversations.length) {
            return Promise.resolve();
        }
        var now = Date.now() / 1000;
        return Promise.all(conversations.map(function (conversation) {
            return encrypt(conversation).then(function (box) {
                return {
                    id: conversation.id,
                    mailbox_id: conversation.mailboxId,
                    folders: Object.keys(conversation.folderIds || {}),
                    last_activity: conversation.lastActivityAt || '',
                    keep: kept(conversation) ? 1 : 0,
                    fetched: now,
                    box: box,
                };
            });
        })).then(function (entries) {
            return store('conversations', 'readwrite').then(function (s) {
                return Promise.all(entries.map(function (entry) {
                    if (!onlyKept || entry.keep || entry.last_activity >= recentFrom()) {
                        return request(s.put(entry));
                    }
                    // Outside what's kept: only updated when it's here already.
                    return request(s.get(entry.id)).then(function (existing) {
                        return existing ? request(s.put(entry)) : null;
                    });
                }));
            });
        });
    }

    function remove(ids) {
        if (!ids.length) {
            return Promise.resolve();
        }
        return store('conversations', 'readwrite').then(function (s) {
            return Promise.all(ids.map(function (id) { return request(s.delete(id)); }));
        });
    }

    /** Conversations no longer kept, fetched more than a few days ago, go. */
    function purge() {
        var from = recentFrom();
        var fetchedBefore = Date.now() / 1000 - TEMPORARY_DAYS * 86400;
        return store('conversations', 'readwrite').then(function (s) {
            return new Promise(function (resolve) {
                var cursor = s.index('activity').openCursor(IDBKeyRange.upperBound(from, true));
                cursor.onsuccess = function () {
                    var c = cursor.result;
                    if (!c) {
                        return resolve();
                    }
                    if (!c.value.keep && c.value.fetched < fetchedBefore) {
                        c.delete();
                    }
                    c.continue();
                };
                cursor.onerror = function () { resolve(); };
            });
        });
    }

    /** API method calls ([name, arguments, id]) in one request: their responses by ID. */
    function api(calls) {
        calls.forEach(function (call) {
            call[1].accountId = config.account;
        });
        return fetch(config.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': Tallport.csrf() },
            body: JSON.stringify({ using: config.using, methodCalls: calls }),
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('sync ' + response.status);
            }
            return response.json();
        }).then(function (data) {
            var responses = {};
            data.methodResponses.forEach(function (response) {
                responses[response[2]] = response;
            });
            return responses;
        });
    }

    /** A call's result; its error (a type) thrown. */
    function result(responses, id) {
        var response = responses[id];
        if (!response || response[0] == 'error') {
            var error = new Error('sync ' + id);
            error.type = response ? response[1].type : null;
            throw error;
        }
        return response[1];
    }

    /** What the lists show besides conversations, each time: folders, mailboxes and people. */
    var OTHERS = { folders: 'Folder/get', mailboxes: 'Mailbox/get', users: 'User/get' };
    function others() {
        return Object.keys(OTHERS).map(function (id) { return [OTHERS[id], { ids: null }, id]; });
    }

    function byId(responses, id) {
        var objects = {};
        result(responses, id).list.forEach(function (object) {
            objects[object.id] = object;
        });
        return objects;
    }

    function saveOthers(responses) {
        var objects = {};
        return Promise.all(Object.keys(OTHERS).map(function (id) {
            objects[id] = byId(responses, id);
            return encrypt(objects[id]).then(function (box) { return setMeta(id, box); });
        })).then(function () {
            sidebar(objects.folders, objects.mailboxes);
            announce({ folders: result(responses, 'folders').list, mailboxes: result(responses, 'mailboxes').list, users: result(responses, 'users').list });
        });
    }

    /**
     * What a sync fetched (conversations, folders, mailboxes, people) and the conversations gone,
     * for the app's lists (store.js): here and in the other tabs, which don't sync.
     */
    function announce(detail) {
        window.dispatchEvent(new CustomEvent('tallport:inbox-synced', { detail: detail }));
        if (channel) {
            channel.postMessage({ synced: detail });
        }
    }

    /**
     * The sidebar's counts (tallportSidebarCounts(), tallport.js) from the folders and mailboxes the
     * API gave: unread, the dot, and the totals that show Drafts and Deleted; here and in the other
     * tabs, which don't sync. Only from a sync, never from the copy: the page's are newer.
     */
    function sidebar(folders, mailboxes) {
        var counts = { folders: {}, mailboxes: {}, totals: {}, for_you: { folders: {}, mailboxes: {} } };
        Object.keys(folders).forEach(function (id) {
            counts.folders[id] = folders[id].unreadConversations;
            counts.totals[id] = folders[id].totalConversations;
            counts.for_you.folders[id] = folders[id].hasActiveForUser;
        });
        Object.keys(mailboxes).forEach(function (id) {
            counts.mailboxes[id] = mailboxes[id].unreadConversations;
            counts.for_you.mailboxes[id] = mailboxes[id].hasActiveForUser;
        });
        window.tallportSidebarCounts(counts);
        if (channel) {
            channel.postMessage({ sidebar: counts });
        }
    }

    /** Without a copy (canKeep()): the folders and mailboxes alone, for the sidebar. */
    function refresh() {
        return api([['Folder/get', { ids: null }, 'folders'], ['Mailbox/get', { ids: null }, 'mailboxes']]).then(function (responses) {
            sidebar(byId(responses, 'folders'), byId(responses, 'mailboxes'));
        }).catch(function () {});
    }

    function pause(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    /** The folder in view (the list's), whose conversations come first in a first sync. */
    function folderInView() {
        var params = new URLSearchParams(location.search);
        var list = document.querySelector('.table-conversations');
        return params.get('folder_id') || (list && list.getAttribute('data-folder_id')) || '';
    }

    /**
     * A first sync: the IDs of the folder in view and of what's kept (newest first, each up to a
     * ceiling), then those conversations, quietly, a page at a time.
     */
    function full() {
        var user = String(config.user);
        var calls = [];
        var folder = folderInView();
        if (folder) {
            calls.push(['Conversation/query', { filter: { folderId: String(folder) }, limit: 50 }, 'view']);
        }
        var keeps = [
            [{ isUnread: true }, 1000],
            [{ assigneeId: user, isOpen: true }, 1000],
            [{ isStarred: true }, 1000],
            // Open in a shared folder (Unassigned, Assigned): their lists draw from the copy too.
            [{ isOpen: true }, 2000],
            [{ lastActivityAfter: recentFrom() }, 2000],
        ];
        keeps.forEach(function (keep, i) {
            calls.push(['Conversation/query', { filter: keep[0], sort: [{ property: 'lastActivityAt', isAscending: false }], limit: keep[1] }, 'kept' + i]);
        });
        return api(calls.concat(others())).then(function (responses) {
            var state = null;
            var ids = [];
            var seen = {};
            calls.forEach(function (call) {
                var query = result(responses, call[2]);
                // The first (oldest): what changes after it comes again.
                state = state || query.queryState;
                query.ids.forEach(function (id) {
                    if (!seen[id]) {
                        seen[id] = true;
                        ids.push(id);
                    }
                });
            });
            var page = function (offset) {
                if (offset >= ids.length) {
                    return Promise.resolve();
                }
                return api([['Conversation/get', { ids: ids.slice(offset, offset + PAGE) }, 'get']]).then(function (responses) {
                    var list = result(responses, 'get').list;
                    return put(list, false).then(function () {
                        announce({ conversations: list });
                    });
                }).then(function () {
                    return offset + PAGE < ids.length ? pause(PAGE_PAUSE_MS).then(function () { return page(offset + PAGE); }) : null;
                });
            };
            return saveOthers(responses).then(function () {
                return page(0);
            }).then(function () {
                return setMeta('state', state);
            });
        });
    }

    /** What changed since the state; one the server can't tell (what they may see changed, too old): from the start. */
    function since(state) {
        var changed = function (path) {
            return { resultOf: 'changes', name: 'Conversation/changes', path: path };
        };
        return api([
            ['Conversation/changes', { sinceState: state, maxChanges: PAGE }, 'changes'],
            ['Conversation/get', { '#ids': changed('/created') }, 'created'],
            ['Conversation/get', { '#ids': changed('/updated') }, 'updated'],
        ].concat(others())).then(function (responses) {
            var changes;
            try {
                changes = result(responses, 'changes');
            } catch (e) {
                if (e.type == 'cannotCalculateChanges') {
                    return wipe().then(checkKey).then(full);
                }
                throw e;
            }
            var fetched = result(responses, 'created').list.concat(result(responses, 'updated').list);
            return put(fetched, true).then(function () {
                return remove(changes.destroyed);
            }).then(function () {
                announce({ conversations: fetched, destroyed: changes.destroyed });
            }).then(function () {
                return saveOthers(responses);
            }).then(function () {
                return setMeta('state', changes.newState);
            }).then(function () {
                return changes.hasMoreChanges ? since(changes.newState) : null;
            });
        });
    }

    function sync() {
        return getMeta('state').then(function (state) {
            return state === undefined ? full() : since(state);
        }).then(function () {
            if (channel) {
                channel.postMessage('changed');
            }
            return setMeta('synced', Date.now());
        });
    }

    /**
     * The tab that syncs: holds the lock while open; the next tab takes over when it closes.
     */
    function lead() {
        navigator.locks.request(dbName, function () {
            leading = true;
            return checkKey().then(purge).then(function loop() {
                again = false;
                return sync().catch(function () {
                    // Offline, signed out or a server error: the next hint or minute tries again.
                }).then(function () {
                    return new Promise(function (resolve) {
                        if (again) {
                            resolve();
                            return;
                        }
                        var timer = setTimeout(function () { waiting(); }, POLL_MS);
                        waiting = function () {
                            clearTimeout(timer);
                            waiting = null;
                            resolve();
                        };
                    });
                }).then(loop);
            });
        });
    }

    /**
     * Something changed (the server's hint, or here): the tab that syncs does, once more after the
     * sync it's in; without a copy, the sidebar's counts.
     */
    function changed() {
        if (!dbName) {
            refresh();
        } else if (!leading) {
            if (channel) {
                channel.postMessage('sync');
            }
        } else if (waiting) {
            waiting();
        } else {
            again = true;
        }
    }

    function decryptMeta(name) {
        return getMeta(name).then(function (box) { return box ? decrypt(box) : null; });
    }

    function values(objects) {
        return objects ? Object.keys(objects).map(function (id) { return objects[id]; }) : null;
    }

    /**
     * Everything the copy holds, for the app's lists (store.js): its conversations, folders,
     * mailboxes and people; null without a copy.
     */
    function snapshot() {
        if (!dbName) {
            return Promise.resolve(null);
        }
        return Promise.all([
            decryptMeta('folders'), decryptMeta('mailboxes'), decryptMeta('users'),
            store('conversations').then(function (s) { return request(s.getAll()); }),
        ]).then(function (found) {
            return Promise.all(found[3].map(function (entry) { return decrypt(entry.box); })).then(function (conversations) {
                return { conversations: conversations, folders: values(found[0]), mailboxes: values(found[1]), users: values(found[2]) };
            });
        }).catch(function () {
            return null;
        });
    }

    /**
     * A conversation as it was shown (its pane, toolbar and customer: HTML), encrypted, with
     * what it showed (App\Inbox\Sync::paneVersions()); the most recent few hundred.
     */
    function savePane(id, version, parts) {
        return saveRecent('panes', id, version, parts);
    }

    /** A conversation's messages, with the paneVersion they are of; the most recent few hundred. */
    function saveMessages(id, version, list) {
        return saveRecent('messages', id, version, list);
    }

    /** A conversation's messages as kept ({version, list}), or null. */
    function messages(id) {
        if (!dbName) {
            return Promise.resolve(null);
        }
        return store('messages').then(function (s) { return request(s.get(String(id))); }).then(function (found) {
            return found ? decrypt(found.box).then(function (list) { return { version: found.version, list: list }; }) : null;
        }).catch(function () {
            return null;
        });
    }

    function saveRecent(name, id, version, value) {
        if (!dbName || !version) {
            return Promise.resolve();
        }
        return encrypt(value).then(function (box) {
            return store(name, 'readwrite').then(function (s) {
                return request(s.put({ id: String(id), version: version, saved: Date.now(), box: box })).then(function () {
                    return request(s.count());
                }).then(function (count) {
                    if (count <= PANES) {
                        return null;
                    }
                    // The oldest go.
                    return new Promise(function (resolve) {
                        var cursor = s.index('saved').openCursor();
                        var left = count - PANES;
                        cursor.onsuccess = function () {
                            var c = cursor.result;
                            if (!c || left-- <= 0) {
                                return resolve();
                            }
                            c.delete();
                            c.continue();
                        };
                        cursor.onerror = function () { resolve(); };
                    });
                });
            });
        }).catch(function () {});
    }

    /**
     * A conversation's snapshot, when it still shows what the conversation has (its
     * paneVersion is the same); else null.
     */
    function pane(id) {
        if (!dbName) {
            return Promise.resolve(null);
        }
        id = String(id);
        return Promise.all([
            store('panes').then(function (s) { return request(s.get(id)); }),
            store('conversations').then(function (s) { return request(s.get(id)); }),
        ]).then(function (found) {
            if (!found[0] || !found[1]) {
                return null;
            }
            return decrypt(found[1].box).then(function (conversation) {
                return conversation.paneVersion === found[0].version ? decrypt(found[0].box) : null;
            });
        }).catch(function () {
            return null;
        });
    }

    /**
     * The version to fetch a conversation ahead in (its paneVersion), when its snapshot is
     * missing or of another; else null (or when it isn't in the copy).
     */
    function paneWanted(id) {
        if (!dbName) {
            return Promise.resolve(null);
        }
        id = String(id);
        return Promise.all([
            store('panes').then(function (s) { return request(s.get(id)); }),
            store('conversations').then(function (s) { return request(s.get(id)); }),
        ]).then(function (found) {
            if (!found[1]) {
                return null;
            }
            return decrypt(found[1].box).then(function (conversation) {
                var version = conversation.paneVersion;
                return version && (!found[0] || found[0].version !== version) ? version : null;
            });
        }).catch(function () {
            return null;
        });
    }

    /** A conversation rendered to fetch it ahead (InboxController::pane()), or null. */
    function fetchPane(id) {
        return fetch(config.pane_url + '/' + parseInt(id), { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }).then(function (response) {
            return response.ok ? response.json() : null;
        });
    }

    /** Changed here (a Livewire action): synced now, not at the server's hint a few seconds on. */
    var soon = null;
    function syncSoon() {
        clearTimeout(soon);
        soon = setTimeout(changed, 100);
    }

    /** Signed out: the copy goes (the session's key with it). */
    function forget() {
        var deleting = (dbPromise || Promise.resolve(null)).then(function (db) {
            if (db) {
                db.close();
            }
            return request(indexedDB.deleteDatabase(dbName)).catch(function () {});
        });
        // Never holds up the logout for long.
        return Promise.race([deleting, pause(1000)]);
    }

    // Started (the page loaded): whether it keeps a copy is known then.
    var started;
    var ready = new Promise(function (resolve) { started = resolve; });

    function start() {
        config = read();
        if (!config) {
            started();
            return;
        }
        // The server's hint (realtime.js).
        window.addEventListener('tallport:inbox-changed', changed);
        if (!canKeep()) {
            started();
            return;
        }
        dbName = 'tallport-inbox-' + config.install + '-' + config.user;
        channel = 'BroadcastChannel' in window ? new BroadcastChannel(dbName) : null;
        if (channel) {
            channel.onmessage = function (event) {
                if (event.data === 'sync' && leading) {
                    changed();
                } else if (event.data && event.data.sidebar) {
                    window.tallportSidebarCounts(event.data.sidebar);
                } else if (event.data && event.data.synced) {
                    window.dispatchEvent(new CustomEvent('tallport:inbox-synced', { detail: event.data.synced }));
                }
            };
        }
        lead();
        started();
    }

    window.TallportInbox = {
        forget: function () { return dbName ? forget() : Promise.resolve(); },
        changed: syncSoon,
        keeps: function () { return !!dbName; },
        ready: ready,
        snapshot: snapshot,
        pane: pane,
        paneWanted: paneWanted,
        fetchPane: fetchPane,
        savePane: savePane,
        messages: messages,
        saveMessages: saveMessages,
    };

    // Livewire starts before the page is loaded.
    document.addEventListener('livewire:init', function () {
        Livewire.hook('commit', function (hook) {
            if (hook.commit.calls && hook.commit.calls.length) {
                hook.succeed(syncSoon);
            }
        });
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
