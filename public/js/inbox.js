/*
 * The local inbox: a copy of the user's conversations in the browser (IndexedDB), kept up to
 * date through the API (JMAP, App\Jmap): Conversation/query for what's kept, Conversation/changes
 * for what changed since, with the folders, mailboxes and people the lists show. A folder opened
 * in place draws its list from it at once (conversations.js), until the server's list is there.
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

    var VERSION = 3;
    var PANES = 200;
    var TEMPORARY_DAYS = 3;
    var POLL_MS = 60000;
    var PAGE_PAUSE_MS = 250;
    // Conversations a Conversation/get (the server's maxObjectsInGet), and changes a sync.
    var PAGE = 500;
    // A list row's dates (conversations.js) by the conversation's.
    var DATES = { lastActivityAt: 'last_activity', lastReplyAt: 'last_reply', lastSentAt: 'last_sent', updatedAt: 'updated', closedAt: 'closed', userUpdatedAt: 'user_updated', createdAt: 'created' };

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
                // Before the API (version 3): list rows by number IDs. From the start.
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
            var tx = db.transaction(['conversations', 'meta', 'panes'], 'readwrite');
            tx.objectStore('conversations').clear();
            tx.objectStore('meta').clear();
            tx.objectStore('panes').clear();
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
        });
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
                    return put(result(responses, 'get').list, false);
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
            return put(result(responses, 'created').list.concat(result(responses, 'updated').list), true).then(function () {
                return remove(changes.destroyed);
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

    /** In a folder's order (Folder.sort): null first going up, last going down (as the database). */
    function compare(a, b, sort) {
        for (var i = 0; i < sort.length; i++) {
            var property = sort[i].property;
            var x = a[property];
            var y = b[property];
            if (x === y) {
                continue;
            }
            var result = x === null || x === undefined ? -1 : (y === null || y === undefined ? 1 : (property == 'subject' ? String(x).localeCompare(y) : (x < y ? -1 : 1)));
            if (result) {
                return sort[i].isAscending ? result : -result;
            }
        }
        return 0;
    }

    /** A translation with plural forms (|), as trans_choice() picks one (Laravel's MessageSelector). */
    function choose(line, number) {
        var parts = line.split('|');
        var condition = /^[\{\[]([^\[\]\{\}]*)[\}\]]/;
        for (var i = 0; i < parts.length; i++) {
            var match = parts[i].match(/^[\{\[]([^\[\]\{\}]*)[\}\]]([\s\S]*)/);
            if (!match) {
                continue;
            }
            var range = match[1].split(',');
            if (range.length > 1 ? ((range[1] == '*' && number >= range[0]) || (range[0] == '*' && number <= range[1]) || (number >= range[0] && number <= range[1])) : range[0] == number) {
                return match[2].trim();
            }
        }
        parts = parts.map(function (part) { return part.replace(condition, ''); });
        var index = window.Lang && Lang._getPluralForm ? Lang._getPluralForm(number, config.locale) : (number == 1 ? 0 : 1);
        return (parts.length == 1 || parts[index] === undefined ? parts[0] : parts[index]).trim();
    }

    /** A conversation as a list row (conversations.js), with its mailbox and assignee. */
    function row(conversation, mailboxes, users) {
        var mailbox = mailboxes[conversation.mailboxId] || { name: '', accent: 'blue' };
        var assignee = conversation.assigneeId && conversation.assigneeId != String(config.user) ? users[conversation.assigneeId] : null;
        var drawn = {
            id: conversation.id,
            number: conversation.number,
            status: conversation.status,
            state: conversation.state,
            type: conversation.type,
            channel: conversation.channel,
            channel_name: conversation.channelName,
            mark: [mailbox.accent, config.labels.mailbox.replace(':name', mailbox.name)],
            unread: !conversation.keywords.$seen,
            starred: !!conversation.keywords.$flagged,
            customer: conversation.customer,
            subject: conversation.subject,
            translated_subject: conversation.translatedSubject,
            list_preview: conversation.listPreview,
            assignee: assignee ? assignee.name : null,
            attachments: conversation.hasAttachment,
        };
        Object.keys(DATES).forEach(function (property) {
            drawn[DATES[property]] = conversation[property] ? Date.parse(conversation[property]) / 1000 : null;
        });
        return drawn;
    }

    function decryptMeta(name) {
        return getMeta(name).then(function (box) { return box ? decrypt(box) : null; });
    }

    /**
     * A folder's first page from the copy, in its list's order (Folder.sort), or null when the
     * copy may not have all of it: the server's list then.
     */
    function list(folder_id, size) {
        if (!dbName) {
            return Promise.resolve(null);
        }
        folder_id = String(folder_id);
        return Promise.all([decryptMeta('folders'), decryptMeta('mailboxes'), decryptMeta('users')]).then(function (meta) {
            var folder = meta[0] && meta[0][folder_id];
            if (!folder || !folder.sort) {
                return null;
            }
            var total = folder.totalConversations || 0;
            return store('conversations').then(function (s) {
                return request(s.index('folders').getAll(IDBKeyRange.only(folder_id)));
            }).then(function (entries) {
                if (entries.length < Math.min(size, total)) {
                    return null;
                }
                return Promise.all(entries.map(function (entry) { return decrypt(entry.box); })).then(function (conversations) {
                    conversations.sort(function (a, b) { return compare(a, b, folder.sort); });
                    return {
                        rows: conversations.slice(0, size).map(function (conversation) { return row(conversation, meta[1] || {}, meta[2] || {}); }),
                        spec: {
                            type: folder.type,
                            time: DATES[folder.timeProperty] || 'last_reply',
                            total: total,
                            count: choose(config.labels.conversations, total).replace(':count', total),
                        },
                        config: config,
                    };
                });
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
        if (!dbName || !version) {
            return Promise.resolve();
        }
        return encrypt(parts).then(function (box) {
            return store('panes', 'readwrite').then(function (s) {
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

    /**
     * A folder's list header (sort and filter) as the server last showed it, encrypted (it names
     * people), so a list drawn from the copy has its own (conversations.js).
     */
    function saveHeader(folder_id, html) {
        if (!dbName || !html) {
            return Promise.resolve();
        }
        return encrypt(html).then(function (box) {
            return setMeta('header:' + folder_id, box);
        }).catch(function () {});
    }

    function header(folder_id) {
        if (!dbName) {
            return Promise.resolve(null);
        }
        return getMeta('header:' + folder_id).then(function (box) {
            return box ? decrypt(box) : null;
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

    function start() {
        config = read();
        if (!config) {
            return;
        }
        // The server's hint (realtime.js).
        window.addEventListener('tallport:inbox-changed', changed);
        if (!canKeep()) {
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
                }
            };
        }
        lead();
    }

    window.TallportInbox = {
        forget: function () { return dbName ? forget() : Promise.resolve(); },
        changed: syncSoon,
        list: list,
        pane: pane,
        paneWanted: paneWanted,
        fetchPane: fetchPane,
        header: header,
        saveHeader: saveHeader,
        savePane: savePane,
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
