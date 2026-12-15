import { html } from 'htm/preact';
import { signal } from '@preact/signals';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { sidebarRow } from './router.js';

/*
 * Beside the logo: the newest team chat message the user hasn't read (TeamMessage::newestUnread()),
 * its writer and its first words, so they see whether to open the chat. It's there in any window,
 * however low, and moves nothing: two lines in the height the row has anyway. It leads to its room,
 * and stays until it's read or dismissed (then until the next one); a newer one takes its place. The
 * sidebar (sidebar.js) says which it is: the page's, then push's and the team chat's.
 */

const newest = signal(null);
/** The last one dismissed in this browser (its ID), for every tab. */
const dismissed = signal(0);
const key = () => 'tallport:team-notice-' + appConfig().user;

function recall() {
    try {
        dismissed.value = Number(window.localStorage.getItem(key())) || 0;
    } catch (error) {
        // This tab's only.
    }
}

/** The newest unread message, or null: none. */
export function say(message) {
    recall();
    newest.value = message || null;
}

/** The newest of the rooms' (TeamRoom/get's newestUnread). */
export function newestOf(rooms) {
    return rooms.map(room => room.newestUnread).filter(Boolean).sort((a, b) => Number(b.id) - Number(a.id))[0] || null;
}

function dismiss(message) {
    dismissed.value = Number(message.id);
    try {
        window.localStorage.setItem(key(), message.id);
    } catch (error) {
        // This tab's only.
    }
}

window.addEventListener('storage', event => {
    if (event.key === key()) {
        recall();
    }
});

const roomUrl = message => appConfig().urls.team_chat.replace(':id', encodeURIComponent(message.mailboxId));

export function TeamNotice() {
    const message = newest.value;
    // Drawn anew with each page: its own room shows it already.
    const shown = message && Number(message.id) > dismissed.value
        && !(sidebarRow.value && new URL(roomUrl(message), window.location.href).pathname === window.location.pathname);
    return html`<div class="team-notice" role="status">
        ${shown && html`<a class="team-notice__message" href=${roomUrl(message)} title=${label('team_title', { mailbox: message.mailboxName }) + '\n' + message.text}>
                <strong>${message.author}</strong> <span dir="auto">${message.text}</span>
            </a>
            <button type="button" class="f-button f-button--ghost f-button--icon f-button--small team-notice__dismiss" aria-label=${label('dismiss')} title=${label('dismiss')}
                onClick=${() => dismiss(message)}><${Icon} name="x" /></button>`}
    </div>`;
}
