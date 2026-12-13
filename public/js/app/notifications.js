import { html } from 'htm/preact';
import { useEffect } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Avatar, Badge, Button, EmptyState, FloatingDisclosure, Notification, NotificationGroup, Spinner, toast } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, ref, result } from './api.js';
import { ago, dayKey, dayName, full } from './time.js';

/*
 * The sidebar's notifications (partials/app_sidebar_account): the bell, accented while some are
 * unread, and its panel with the newest by day (Notification/query and /get, a page at a time). One
 * opened is read: Conversation/open reads it (its mark_as_read), the team chat a mention. Mark All
 * as Read reads them all (Notification/readAll). Kept while pages change: the page's count is taken
 * once, then the inbox's syncs keep it (tallport:notifications-unread, tallport.js); the panel is
 * fetched on each opening, and again when one comes (tallport:notification, realtime.js).
 */

const PAGE = 25;
/** How many are unread; null until the first page gives it. */
const unread = signal(null);
const notifications = signal([]);
const more = signal(false);
/** 'idle' (never fetched), 'loading', 'loaded' or 'error'. */
const status = signal('idle');
const isOpen = signal(false);
let position = 0;
let asked = 0;

const urls = () => appConfig().urls;

/** The newest notifications (next: the page after those shown), with how many are unread. */
async function load(next = false) {
    if (next && status.value === 'loading') {
        return;
    }
    const ask = ++asked;
    const from = next ? position : 0;
    status.value = 'loading';
    try {
        const responses = await api([
            ['Notification/query', { position: from, limit: PAGE, calculateTotal: true }, 'q'],
            ['Notification/get', { '#ids': ref('q', 'Notification/query', '/ids') }, 'g'],
            ['Notification/query', { filter: { isRead: false }, limit: 0, calculateTotal: true }, 'u'],
        ]);
        if (ask !== asked) {
            return;
        }
        const query = result(responses, 'q');
        const found = result(responses, 'g').list;
        notifications.value = next ? notifications.value.concat(found.filter(one => !notifications.value.some(other => other.id === one.id))) : found;
        position = from + query.ids.length;
        more.value = position < query.total;
        unread.value = result(responses, 'u').total;
        status.value = 'loaded';
    } catch (error) {
        if (ask === asked) {
            status.value = 'error';
        }
    }
}

window.addEventListener('tallport:notification', () => {
    if (isOpen.value) {
        load();
    } else {
        unread.value = (unread.value || 0) + 1;
    }
});
window.addEventListener('tallport:notifications-unread', event => {
    unread.value = event.detail;
});

/** Read here at once; the page it opens reads it on the server. */
function read(notification) {
    if (!notification.isRead) {
        notifications.value = notifications.value.map(one => (one.id === notification.id ? { ...one, isRead: true } : one));
        unread.value = Math.max(0, (unread.value || 0) - 1);
    }
}

async function readAll() {
    const was = { list: notifications.value, count: unread.value };
    notifications.value = notifications.value.map(one => ({ ...one, isRead: true }));
    unread.value = 0;
    try {
        result(await api([['Notification/readAll', {}, 'r']]), 'r');
    } catch (error) {
        notifications.value = was.list;
        unread.value = was.count;
        toast(label('error'), { tone: 'danger' });
    }
}

/** Where a notification leads: its message in the conversation (read on opening), or the team chat. */
function address(notification) {
    if (notification.kind === 'mention') {
        return urls().team_chat.replace(':id', encodeURIComponent(notification.mailboxId));
    }
    return urls().conversation.replace(':id', encodeURIComponent(notification.conversationId))
        + '?mark_as_read=' + encodeURIComponent(notification.id) + (notification.messageId ? '#thread-' + notification.messageId : '');
}

/** Opened in place, as wire:navigate does; with a modifier key, where the browser opens it. */
function go(event) {
    if (event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    event.preventDefault();
    const details = event.currentTarget.closest('details');
    if (details) {
        details.open = false;
    }
    const href = event.currentTarget.href;
    window.Livewire && window.Livewire.navigate ? window.Livewire.navigate(href) : (window.location.href = href);
}

/** What happened, with who did it in bold. */
function Text({ notification }) {
    const name = notification.personName;
    const at = name ? notification.text.indexOf(name) : -1;
    if (at < 0) {
        return notification.text;
    }
    return html`${notification.text.slice(0, at)}<strong>${name}</strong>${notification.text.slice(at + name.length)}`;
}

function Item({ notification }) {
    const person = notification.person;
    return html`<${Notification} href=${address(notification)} title=${full(notification.createdAt)}
        onClick=${event => { read(notification); go(event); }} onAuxClick=${() => read(notification)}
        avatar=${person && html`<${Avatar} src=${person.photoUrl}>${person.initials}<//>`}
        meta=${[notification.preview, ago(notification.createdAt)].filter(Boolean).join(' · ')}
        badge=${notification.isRead ? null : ''}
        slots=${{ badge: { class: 'f-badge--dot f-badge--accent', role: 'img', 'aria-label': label('unread'), title: label('unread') } }}>
        <${Text} notification=${notification} />
    <//>`;
}

/** The notifications by day, newest first. */
function Days() {
    const days = [];
    for (const notification of notifications.value) {
        const key = dayKey(notification.createdAt);
        if (!days.length || days[days.length - 1].key !== key) {
            days.push({ key, heading: dayName(notification.createdAt), list: [] });
        }
        days[days.length - 1].list.push(notification);
    }
    return days.map(day => html`<${NotificationGroup} key=${day.key} heading=${day.heading}>
        ${day.list.map(notification => html`<${Item} key=${notification.id} notification=${notification} />`)}
    <//>`);
}

function Panel() {
    const count = unread.value || 0;
    const list = notifications.value;
    let body;
    if (list.length) {
        body = html`<${Days} />
            ${more.value && html`<div class="web-notifications-more">
                <${Button} variant="ghost" aria-busy=${status.value === 'loading' ? 'true' : undefined} onClick=${() => load(true)}>${label('load_more')}<//>
            </div>`}`;
    } else if (status.value === 'loaded') {
        body = html`<${EmptyState} title=${label('notifications_soon')}>
            <a href=${urls().own_notifications} onClick=${go}>${label('notification_settings')}</a>
        <//>`;
    } else if (status.value === 'error') {
        body = html`<${EmptyState} title=${label('error')} />`;
    } else {
        body = html`<div class="web-notifications-loading"><${Spinner} /></div>`;
    }
    return html`<div class="web-notifications-header">
            <h2>${label('notifications')} ${count > 0 && html`<${Badge} tone="warning" title=${label('unread_notifications')}>${count}<//>`}</h2>
            ${count > 0 && html`<${Button} variant="ghost" size="small" onClick=${readAll}>${label('mark_all_read')}<//>`}
        </div>
        ${body}`;
}

/** The bell and its panel ([data-app-notifications]). */
export function Notifications() {
    if (unread.value === null) {
        const host = document.querySelector('[data-app-notifications]');
        unread.value = host ? Number(host.getAttribute('data-unread')) || 0 : 0;
    }
    // A page's panel starts closed.
    useEffect(() => {
        isOpen.value = false;
    }, []);
    const toggle = event => {
        isOpen.value = event.currentTarget.open;
        if (isOpen.value) {
            load();
        }
    };
    return html`<${FloatingDisclosure} placement="above" class="web-notifications" onToggle=${toggle}
        triggerProps=${{ class: 'f-button f-button--ghost f-button--icon web-notifications-trigger' + (unread.value > 0 ? ' has-unread' : ''), 'aria-label': label('notifications'), title: label('notifications') }}
        trigger=${html`<${Icon} name="bell" />`}>
        <div class="web-notifications-panel">
            ${isOpen.value && html`<${Panel} />`}
        </div>
    <//>`;
}
