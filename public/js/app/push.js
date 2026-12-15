import { api } from './api.js';
import { appConfig, label } from './config.js';
import * as store from './store.js';
import { replyText } from './composer.js';

/*
 * What happens elsewhere, as it does: the server's push (App\Jmap\EventSource, JMAP's event
 * source). One connection for the browser, held by one tab (navigator.locks; the next takes over
 * when it closes) and shared with the others (BroadcastChannel). Each tab turns what comes into the
 * app's events: the conversations changed (the local inbox syncs, inbox.js; the list follows), who
 * else is viewing or replying (store.js), the open conversation's new messages and translations
 * (main.js, messages.js), notifications (notifications.js) and Team Chat's messages (teamchat.js,
 * sidebar.js). Each tab says itself which conversation it is viewing (Presence/report).
 */

const EVENTS = ['state', 'presence', 'message', 'translating', 'notification', 'teamMessage'];
/** Quiet this long (no event, no ping: the server pings every 15 seconds): the connection is gone, another opened. */
const SILENT_MS = 40000;
/** Not back after this long: "Lost internet connection". */
const LOST_MS = 15000;
/** Away this long: what may have been missed is fetched anew. */
const CATCH_UP_MS = 60000;
/** Reporting the conversation viewed (App\Jmap\Types\Presence::report()). */
const REPORT_MS = 10000;
/** Typed in the last this long: replying. */
const REPLYING_MS = 10000;

let channel = null;
let lastId = 0;
let conversationState = null;
let lostShown = false;

const openConversation = () => document.body.getAttribute('data-conversation_id');

/** The open conversation's messages anew (main.js). */
function threadCreated() {
    window.dispatchEvent(new Event('tallport:conversation-thread-created'));
}

/** After missed events: what could have changed, fetched anew. */
function catchUp() {
    if (openConversation()) {
        threadCreated();
    }
    // The local inbox syncs (inbox.js), the sidebar's counts with it; Team Chat's (sidebar.js).
    window.dispatchEvent(new Event('tallport:inbox-changed'));
    window.dispatchEvent(new Event('tallport:catch-up'));
}

// The tab's title blinks until the window gets the focus (a new message in the open conversation).
let titleTimer = null;
function blinkTitle(text) {
    if (document.hasFocus() || titleTimer) {
        return;
    }
    const original = document.title;
    let shown = false;
    titleTimer = setInterval(() => {
        document.title = shown ? original : text;
        shown = !shown;
    }, 600);
    window.addEventListener('focus', () => {
        clearInterval(titleTimer);
        titleTimer = null;
        document.title = original;
    }, { once: true });
}

/** An event in this tab; leader: the tab that holds the connection (the browser's notification once). */
function handle(name, data, leader) {
    const open = openConversation();
    switch (name) {
    case 'state': {
        const state = (data.changed || {})[appConfig().api.account];
        if (state && state.Conversation && state.Conversation !== conversationState) {
            conversationState = state.Conversation;
            window.dispatchEvent(new Event('tallport:inbox-changed'));
        }
        break;
    }
    case 'presence':
        window.dispatchEvent(new CustomEvent('tallport:presence', { detail: data }));
        break;
    case 'message':
        if (data.conversationId !== open) {
            break;
        }
        // A message that couldn't be sent (shown as such), the AI's translation or summary ready.
        if (data.sendFailed || data.aiUpdated) {
            threadCreated();
        }
        if (data.messageId && !document.getElementById('thread-' + data.messageId)) {
            threadCreated();
            blinkTitle('✉ ' + label('new_message'));
        }
        // Its assignee or status may have changed: the toolbar and the list follow.
        store.refresh([data.conversationId]);
        break;
    case 'translating':
        if (data.conversationId === open) {
            for (const translation of data.translations || []) {
                window.dispatchEvent(new CustomEvent('tallport:translating', { detail: { ...translation, at: data.at } }));
            }
        }
        break;
    case 'notification':
        if (data.web) {
            window.dispatchEvent(new CustomEvent('tallport:notification'));
        }
        if (leader && data.browser && data.browser.text && window.Push) {
            const url = data.browser.url;
            window.Push.create(data.browser.text, {
                body: '',
                icon: window.Vars.public_url + '/img/logo-icon-white-300.png',
                tag: url,
                timeout: 5000,
                onClick() {
                    if (url) {
                        window.open(url, '_blank').focus();
                        this.close();
                    }
                },
            });
        }
        break;
    case 'teamMessage':
        // The room shows it if it's open; it may be showing older messages, so the count follows.
        window.dispatchEvent(new CustomEvent('tallport:team-message', { detail: data }));
        window.dispatchEvent(new CustomEvent('team-chat-unread', { detail: { unread: data.unread, newest: data.newest } }));
        break;
    case 'connection':
        if (data.lost && !lostShown) {
            lostShown = true;
            window.Tallport.toast(label('lost_connection'), 'danger');
        } else if (!data.lost && lostShown) {
            lostShown = false;
            window.Tallport.toast(label('connection_restored'));
        }
        if (data.catchUp) {
            catchUp();
        }
        break;
    }
}

/** An event in this tab and the others. */
function share(name, data) {
    handle(name, data, true);
    if (channel) {
        channel.postMessage({ name, data, id: lastId });
    }
}

/** The connection, in the tab that holds it: open until the tab closes, opened again when it drops. */
function connect() {
    let source = null;
    let silent = null;
    let lostTimer = null;
    let retryTimer = null;
    let downSince = 0;
    let retryMs = 2000;

    const alive = () => {
        clearTimeout(silent);
        silent = setTimeout(() => {
            source.close();
            failed();
        }, SILENT_MS);
    };
    const opened = () => {
        alive();
        retryMs = 2000;
        clearTimeout(lostTimer);
        if (downSince) {
            const away = Date.now() - downSince;
            downSince = 0;
            if (lostShown || away > CATCH_UP_MS) {
                share('connection', { lost: false, catchUp: away > CATCH_UP_MS });
            }
        }
    };
    const failed = () => {
        if (!downSince) {
            downSince = Date.now();
            lostTimer = setTimeout(() => share('connection', { lost: true }), LOST_MS);
        }
        // An answer that isn't events (signed out, an error): the browser won't try again itself.
        if (source.readyState === EventSource.CLOSED) {
            clearTimeout(silent);
            clearTimeout(retryTimer);
            retryTimer = setTimeout(open, retryMs);
            retryMs = Math.min(retryMs * 2, 60000);
        }
    };
    // The browser knows the network went: down at once (an open response may hang unnoticed);
    // back: connected again at once.
    window.addEventListener('offline', () => {
        source.close();
        failed();
    });
    window.addEventListener('online', () => {
        if (source.readyState === EventSource.CLOSED) {
            clearTimeout(retryTimer);
            retryMs = 2000;
            open();
        }
    });
    const open = () => {
        // Events after the last one heard (when the browser connects again itself: Last-Event-ID).
        source = new EventSource(appConfig().push.url + '&since=' + lastId);
        source.onopen = opened;
        source.onerror = failed;
        source.addEventListener('ping', alive);
        for (const name of EVENTS) {
            source.addEventListener(name, event => {
                alive();
                lastId = Number(event.lastEventId) || lastId;
                let data = null;
                try {
                    data = JSON.parse(event.data);
                } catch (error) {
                    return;
                }
                share(name, data);
            });
        }
    };
    open();
}

/**
 * What this tab is viewing, said every REPORT_MS while the window has the focus or a reply is being
 * written (typed in its message in the last REPLYING_MS, or a message there not sent yet, the reply
 * template alone not counting; an open composer alone isn't), and at once when replying starts or
 * stops. Without reports the view ends (App\Console\Commands\CheckConvViewers).
 */
function reportViewing() {
    let typedAt = 0;
    let sentReplying = false;
    let hadFocus = document.hasFocus();
    let stopTimer = null;

    const isReplying = () => {
        const message = document.querySelector('.conv-composer .conv-reply-body');
        const text = replyText();
        if (!message || text === null) {
            return false;
        }
        return Date.now() - typedAt < REPLYING_MS || (text !== '' && text !== message.getAttribute('data-template-text'));
    };
    const report = () => {
        const id = openConversation();
        const focused = document.hasFocus();
        const replying = !!id && isReplying();
        const regained = focused && !hadFocus;
        hadFocus = focused;
        // Replying stopped while away: said once, so others see it.
        if (!id || (!focused && !replying && !sentReplying)) {
            sentReplying = false;
            return;
        }
        sentReplying = replying;
        api([['Presence/report', { conversationId: id, isReplying: replying, focusRegained: regained }, 'p']]).catch(() => {});
    };

    document.addEventListener('input', event => {
        // Not while the AI agent's draft goes in (composer.js).
        if (!event.target.closest || !event.target.closest('.conv-composer .conv-reply-body') || event.target.closest('[data-template-pending]')) {
            return;
        }
        typedAt = Date.now();
        if (!sentReplying && isReplying()) {
            report();
        }
        clearTimeout(stopTimer);
        stopTimer = setTimeout(() => {
            if (sentReplying && !isReplying()) {
                report();
            }
        }, REPLYING_MS + 500);
    }, true);
    document.addEventListener('tallport:conversation-opened', report);
    window.addEventListener('focus', report);
    window.addEventListener('blur', () => {
        hadFocus = false;
    });
    setInterval(report, REPORT_MS);
}

/**
 * Back after being away (another window, a hidden tab): reads in another tab have no event, so what
 * may have changed is fetched anew. A click into a frame on the page (an attachment's preview)
 * blurs the window too: not away.
 */
function catchUpOnReturn() {
    let away = false;
    const back = () => {
        if (away && document.visibilityState === 'visible') {
            away = false;
            catchUp();
        }
    };
    window.addEventListener('blur', () => {
        if (!document.activeElement || document.activeElement.tagName !== 'IFRAME') {
            away = true;
        }
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            away = true;
        } else {
            back();
        }
    });
    window.addEventListener('focus', back);
}

export function start() {
    const config = appConfig();
    if (!config || !config.push || !window.EventSource) {
        return;
    }
    lastId = Number(config.push.since) || 0;
    const key = 'tallport-push-' + config.user;
    if ('BroadcastChannel' in window && navigator.locks) {
        channel = new BroadcastChannel(key);
        channel.onmessage = event => {
            const message = event.data || {};
            if (message.name) {
                lastId = Math.max(lastId, Number(message.id) || 0);
                handle(message.name, message.data || {}, false);
            }
        };
        // Held until the tab closes.
        navigator.locks.request(key, () => new Promise(() => connect()));
    } else {
        connect();
    }
    reportViewing();
    catchUpOnReturn();
}
