import { html } from 'htm/preact';
import { signal } from '@preact/signals';
import { Button, Dialog } from 'fruitui/preact';
import { appConfig, label } from './config.js';

/*
 * The keyboard shortcuts, which a user can turn off in Preferences: each clicks what it stands for,
 * where the page shows it. ? (or Ctrl+/, also while typing) shows them in a sheet, as the account
 * menu does. And the keys that send what's being written (App\Misc\KeyboardShortcuts), which the
 * sheet shows and the composers follow.
 */

/** Whether they're on: as the page loaded, then as Preferences changes it. */
export const enabled = signal(false);
/** The sheet, over the page. */
const showing = signal(false);

// The app's codes (App\Conversation).
const STATUSES = { a: 1, p: 2, c: 3, s: 4, n: 'not_spam' };
const apple = () => /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);

export function showShortcuts() {
    showing.value = true;
}

/**
 * Whether a key sends what's being written: in a chat ('chat') or another message ('message').
 * Not while an input method composes, nor what something else handled (a picked mention).
 */
export function sends(event, kind) {
    if (event.key !== 'Enter' || event.isComposing || event.defaultPrevented || event.altKey) {
        return false;
    }
    const mod = event.metaKey || event.ctrlKey;
    return appConfig().send_keys[kind].some(combo => {
        const parts = combo.split('+');
        return parts.includes('Shift') === event.shiftKey && parts.includes('Mod') === mod;
    });
}

const visible = element => element.getClientRects().length > 0;

/** Clicks the first one there is (links and menu items too; those shown, with `shown`). */
function click(selector, shown = false) {
    const element = Array.from(document.querySelectorAll(selector)).find(found => !shown || visible(found));
    if (element) {
        element.click();
    }
    return !!element;
}

/** Follows a link, as a click does (opened in place); not one at the list's end. */
function follow(link) {
    if (!link || link.getAttribute('aria-disabled') === 'true') {
        return false;
    }
    link.click();
    return true;
}

const newConversation = () => follow(document.querySelector('a.new-conversation-link'));
/** Whether a message is being written: its composer is open; a chat's, always there, has something in it. */
const writing = () => Array.from(document.querySelectorAll('.form-reply'))
    .some(form => visible(form) && (!form.closest('.conv-composer-docked') || !!form.querySelector('#body')?.value));

/** In a conversation (toolbar.js), by key; those beneath not while a message is being written. */
const CONVERSATION = {
    r: () => click('.conv-reply', true),
    n: () => click('.conv-add-note', true),
    f: () => click('.conv-forward'),
    m: () => click('.conv-merge'),
    v: () => click('.conv-move'),
    // Follow (not unfollow).
    o: () => click('.conv-follow[data-follow-action="follow"]', true),
    a: () => click('#conv-assignee > summary'),
    s: () => click('#conv-status > summary'),
};
const READING = {
    e: () => click('.edit-draft-trigger', true),
    d: () => click('.conv-delete', true),
    j: () => follow(document.querySelectorAll('.conv-next-prev a')[0]),
    k: () => follow(document.querySelectorAll('.conv-next-prev a')[1]),
    q: newConversation,
};

function pressed(event) {
    if (!enabled.value) {
        return;
    }
    const { key, target } = event;
    const typing = target.matches && (target.matches('input, select, textarea') || target.isContentEditable);
    const help = event.ctrlKey && key === '/' && !event.metaKey && !event.altKey;
    if (help || (key === '?' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey)) {
        showing.value = !showing.value;
        event.preventDefault();
        return;
    }
    if (event.ctrlKey || event.metaKey || event.altKey) {
        return;
    }
    const status = document.getElementById('conv-status');
    let done = false;
    if (status && status.open) {
        // S, then A, P, C, S or N.
        done = key in STATUSES && click('#conv-status [data-status="' + STATUSES[key] + '"]');
    } else if (typing || document.querySelector('dialog[open]')) {
        return;
    } else if (key === '*') {
        // (Typed with Shift on most keyboards.)
        done = click('.conv-star', true);
    } else if (event.shiftKey) {
        return;
    } else if (document.querySelector('.conv-next-prev')) {
        done = (CONVERSATION[key] && CONVERSATION[key]()) || (READING[key] && !writing() && READING[key]());
    } else if (key === 'c') {
        done = newConversation();
    }
    if (!done && key === '/') {
        const search = document.getElementById('search-dt');
        if (search) {
            search.focus();
            done = true;
        }
    }
    if (done) {
        event.preventDefault();
    }
}

/** A combination's keys, as the user's keyboard labels them. */
function keysOf(combo) {
    const names = apple() ? { Mod: '⌘', Enter: 'Return', Shift: '⇧' } : { Mod: 'Ctrl' };
    return combo.split('+').map(key => names[key] || key);
}

/**
 * The sheet's groups: [heading, [what, its keys, another way]]. Keys: one or a combination
 * ("Mod+Enter"), or two one after the other ("S A").
 */
function groups() {
    const { statuses, send_keys: send, chat_new_line: newLine } = appConfig();
    const status = name => label('status') + ': ' + name;
    return [
        ['shortcuts_conversation', [
            [label('reply'), 'R'], [label('note'), 'N'], [label('forward'), 'F'], [label('edit_draft'), 'E'], [label('assign'), 'A'],
            [status(statuses[1].name), 'S A'], [status(statuses[2].name), 'S P'], [status(statuses[3].name), 'S C'], [status(statuses[4].name), 'S S'],
            [status(label('not_spam')), 'S N'], [label('star_or_unstar'), '*'], [label('follow'), 'O'], [label('merge'), 'M'], [label('move'), 'V'],
            [label('delete'), 'D'], [label('newer'), 'J'], [label('older'), 'K'], [label('new_conversation'), 'Q'],
        ]],
        ['shortcuts_writing', [[label('send_chat'), send.chat[0]], [label('chat_new_line'), newLine], [label('send_message'), send.message[0]]]],
        ['shortcuts_list', [[label('new_conversation'), 'C']]],
        ['shortcuts_everywhere', [[label('search'), '/'], [label('keyboard_shortcuts'), '?', 'Ctrl+/']]],
    ];
}

function Keys({ keys }) {
    return keys.split(' ').map((combo, index) => [
        index > 0 && html` <span class="keyboard-shortcuts__then">${label('then')}</span> `,
        keysOf(combo).map(key => html`<kbd>${key}</kbd>`),
    ]);
}

/** A reference, closed with Done, Esc, ? or a click outside it. */
export function ShortcutsSheet() {
    const close = () => {
        showing.value = false;
    };
    if (!showing.value) {
        return null;
    }
    const [conversation, ...remaining] = groups().map(([heading, shortcuts]) => html`<section class="keyboard-shortcuts__group">
        <h3 class="f-headline">${label(heading)}</h3>
        <dl class="keyboard-shortcuts__list">
            ${shortcuts.map(([what, keys, other]) => html`<div>
                <dt>${what}</dt>
                <dd><${Keys} keys=${keys} />${other && html` <span class="keyboard-shortcuts__then">${label('or')}</span> <${Keys} keys=${other} />`}</dd>
            </div>`)}
        </dl>
    </section>`);
    return html`<${Dialog} open=${true} onClose=${close} size="large" class="f-dialog--scroll" id="keyboard-shortcuts"
        aria-labelledby="keyboard-shortcuts-title" closedby="any">
        <header class="f-dialog__header"><h2 id="keyboard-shortcuts-title">${label('keyboard_shortcuts')}</h2></header>
        <div class="f-dialog__body keyboard-shortcuts">
            ${conversation}
            <div class="keyboard-shortcuts__column">${remaining}</div>
        </div>
        <form class="f-dialog__footer keyboard-shortcuts__footer" method="dialog">
            <a href=${appConfig().urls.own_preferences} class="f-help" onClick=${close}>${label('shortcuts_turn_off')}</a>
            <${Button} type="submit" variant="primary" autofocus>${label('done')}<//>
        </form>
    <//>`;
}

export function listen() {
    enabled.value = appConfig().account.shortcuts;
    document.addEventListener('keydown', pressed);
}
