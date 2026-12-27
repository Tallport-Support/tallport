import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import {
    Alert, Attachment, Avatar, Badge, Button, Disclosure, Divider, EmptyState, History, Menu, MenuGroup, MenuItem, MenuLink,
    MenuSeparator, Message, MessageEvent, More, Spinner, Thread, confirm, copyText, toast,
} from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { ago, dayKey, dayName, full } from './time.js';
import { api, result } from './api.js';
import * as store from './store.js';
import * as actions from './actions.js';
import { current, picking } from './list.js';
import { messagesOf, ensure, failed, fetching, patch, refresh, translating } from './messages.js';
import { Composer, SendingList, editDraft, discardDraft, editorMessages, useEditorModule } from './composer.js';
import { openOriginal, openSendLog } from './messagedialogs.js';
import { Thumbnail } from './viewer.js';
import { openConversation } from './navigate.js';
import { ensureDetails, refreshCustomer } from './details.js';

/*
 * The open conversation beside the list: its heading, history and composer (composer.js), drawn
 * here from what the app knows (store.js, messages.js), in the email view (newest first, the
 * composer under the heading) or the chat view (a channel's: oldest first, a day at a time, the
 * composer docked below). Opening one is navigate.js's.
 */

// The app's codes (App\Thread, App\Conversation).
const CUSTOMER = 1;
const MESSAGE = 2;
const NOTE = 3;
const LINEITEM = 4;
const USER_CHANGED = 2;
const DRAFT = 1;
const PUBLISHED = 2;
const PHONE = 2;
const CONVERSATION_TYPES = { 1: 'email', 2: 'phone', 4: 'custom' };
const THREAD_TYPES = { 1: 'customer', 2: 'message', 3: 'note', 4: 'lineitem' };

/** The page asks for one message only (Print). */
const printing = () => new URLSearchParams(window.location.search).get('print');
const printThread = () => new URLSearchParams(window.location.search).get('print_thread_id');

/** A word with :name values that are nodes (a link, bold text) put in. */
function fill(key, values) {
    const text = label(key);
    const parts = [];
    let rest = text;
    while (rest) {
        let first = null;
        for (const name of Object.keys(values)) {
            const at = rest.indexOf(':' + name);
            if (at !== -1 && (!first || at < first.at)) {
                first = { at, name };
            }
        }
        if (!first) {
            parts.push(rest);
            break;
        }
        parts.push(rest.slice(0, first.at), values[first.name]);
        rest = rest.slice(first.at + first.name.length + 1);
    }
    return parts;
}

const raw = content => ({ __html: content || '' });
const urls = () => appConfig().urls;
const url = (name, values = {}) => Object.entries(values).reduce((address, [key, value]) => address.replace(':' + key, encodeURIComponent(value)), urls()[name]);
const conversationLink = link => html`<a href=${url('conversation', { id: link.conversationId }) + '#thread-' + link.messageId}>#${link.number}</a>`;
const isAdmin = () => appConfig().is_admin;

/** Whether the conversation shows as a chat: a channel's (Telegram, Nostr, web chat), unless printed. */
const chatView = conversation => !!conversation.channel && !printing();

/** The open conversation and its view, else (an empty folder) that none is. */
export function Pane() {
    const id = current.value;
    store.revision.value;
    const conversation = id ? store.conversation(String(id)) : null;
    useEffect(() => {
        if (id && conversation) {
            ensure(String(id));
        }
        // (Online again: what was missing.)
    }, [id, conversation?.paneVersion, store.online.value]);
    useEffect(() => {
        if (id) {
            store.askPresence([String(id)]);
        }
    }, [id]);
    if (!id && !picking.value) {
        return html`<${EmptyState} class="split-view__empty" icon=${html`<${Icon} name="mail-open" />`} title=${label('no_conversation')}>${label('choose_conversation')}<//>`;
    }
    if (!conversation) {
        return html`<div id="conv-layout" class="conv-layout--loading" aria-busy="true"></div>`;
    }
    const type = CONVERSATION_TYPES[conversation.type] || 'email';
    if (chatView(conversation)) {
        return html`<div id="conv-layout" class=${'conv-chat conv-type-' + type}>
            <${ChatHeading} conversation=${conversation} />
            <${ChatHistory} conversation=${conversation} />
            <${Composer} key=${conversation.id} conversation=${conversation} chat=${true} />
        </div>`;
    }
    return html`<div id="conv-layout" class=${'conv-type-' + type}>
        <div id="conv-layout-header">
            <div id="conv-subject">
                <header class="conv-heading"><${Heading} conversation=${conversation} /></header>
                <${Composer} key=${conversation.id} conversation=${conversation} chat=${false} />
            </div>
        </div>
        <div class="conv-thread"><${EmailHistory} conversation=${conversation} /></div>
    </div>`;
}

/** The email view's heading: status, number and mailbox, the star, the subject, who wrote in, the summary, a research warning and who else has it open. */
function Heading({ conversation }) {
    const mailbox = store.mailboxes.value[conversation.mailboxId];
    const status = appConfig().statuses[conversation.status];
    return html`<div class=${'conv-heading__top' + (conversation.isFollowing ? ' conv-following' : '')}>
        <div class="conv-heading__overline">
            <span class="conv-heading__overline-start">
                <span>${status ? status.name : ''} · #${conversation.number}</span>
                ${conversation.channelName
                    ? html`<span class="conv-heading__mailbox"><${Icon} name="message-circle" aria-hidden="true" /><span>${mailbox ? mailbox.name + ' · ' : ''}${conversation.channelName}</span></span>`
                    : html`<span class="conv-heading__mailbox"><${Icon} name="mail" aria-hidden="true" /><span>${mailbox ? mailbox.name : ''}${mailbox && mailbox.email ? ' · ' + mailbox.email : ''}</span></span>`}
            </span>
            <span class="conv-heading__tools"><${Star} conversation=${conversation} /></span>
        </div>
        <${Subject} conversation=${conversation} />
        ${conversation.customer && conversation.customer.name ? html`<p class="conv-heading__customer">${conversation.customer.name}${conversation.customer.email && conversation.customer.email !== conversation.customer.name ? ' · ' + conversation.customer.email : ''}</p>` : null}
        <${Summary} conversation=${conversation} />
        <${ResearchWarning} conversation=${conversation} />
        <${PresenceLine} conversation=${conversation} />
    </div>`;
}

/** The chat view's heading, led by the person: their picture and name, the channel, where they write from. */
function ChatHeading({ conversation }) {
    const mailbox = store.mailboxes.value[conversation.mailboxId];
    const status = appConfig().statuses[conversation.status];
    const customer = conversation.customer || {};
    const messages = messagesOf(conversation.id);
    const latest = messages ? messages.list.slice().reverse().find(message => message.type === CUSTOMER && message.nostrSender) : null;
    return html`<header class="conv-heading conv-heading--chat">
        <div class="conv-heading__top">
            <div class="conv-heading__overline">
                <span>${status ? status.name : ''} · #${conversation.number}</span>
                <span class="conv-heading__tools"><${Star} conversation=${conversation} /></span>
            </div>
        </div>
        ${customer.id ? html`<${Avatar} class="conv-heading__avatar" src=${customer.photoUrl || null}>${customer.initials}<//>` : null}
        <p class="conv-heading__customer">${customer.id ? html`<strong>${customer.name}</strong>` : null}</p>
        <div class="conv-heading__details">
            ${conversation.channelName
                ? html`<p class="conv-heading__mailbox"><${Icon} name="message-circle" aria-hidden="true" /><span>${conversation.channelName}${mailbox ? ' · ' + mailbox.name : ''}</span></p>`
                : html`<p class="conv-heading__mailbox"><${Icon} name="mail" aria-hidden="true" /><span>${mailbox ? mailbox.name : ''}${mailbox && mailbox.email ? ' · ' + mailbox.email : ''}</span></p>`}
            ${latest ? html`<div class="conv-heading__device"><${NostrSender} sender=${latest.nostrSender} /></div>` : null}
        </div>
        <${ResearchWarning} conversation=${conversation} />
        <${PresenceLine} conversation=${conversation} />
    </header>`;
}

function Star({ conversation }) {
    const starred = !!(conversation.keywords && conversation.keywords.$flagged);
    return html`<button
        type="button"
        class="f-button f-button--ghost f-button--icon f-button--small conv-star"
        aria-pressed=${starred ? 'true' : 'false'}
        aria-label=${label('star_conversation')}
        title=${label(starred ? 'unstar_conversation' : 'star_conversation')}
        onClick=${() => actions.star([conversation.id], !starred)}
    ><${Icon} name="star" class="f-icon conv-star__off" aria-hidden="true" /><${Icon} name="star" fill="currentColor" class="f-icon conv-star__on" aria-hidden="true" /></button>`;
}

/** The subject, edited in place (a click on it), saved with Enter or the button. */
function Subject({ conversation }) {
    const [editing, setEditing] = useState(false);
    const [busy, setBusy] = useState(false);
    const input = useRef();
    useEffect(() => {
        if (editing && input.current) {
            input.current.value = conversation.subject;
            input.current.focus();
        }
    }, [editing]);
    const save = async () => {
        const subject = input.current.value.trim();
        if (!subject || subject === conversation.subject) {
            setEditing(false);
            return;
        }
        setBusy(true);
        const done = store.preview({ [conversation.id]: { subject } });
        try {
            const answer = result(await api([['Conversation/set', { update: { [conversation.id]: { subject } } }, 'set']]), 'set');
            const refused = answer.notUpdated && answer.notUpdated[conversation.id];
            if (refused) {
                toast(refused.description || label('error'), { tone: 'danger' });
            } else {
                await store.refresh([conversation.id]);
            }
        } catch (error) {
            toast(label('error'), { tone: 'danger' });
        }
        done();
        setBusy(false);
        setEditing(false);
    };
    return html`<div class=${'conv-subjtext' + (editing ? ' conv-subj-editing' : '')}>
        <h2 onClick=${() => setEditing(true)}>${conversation.subject}</h2>
        <div class="f-input-group conv-subj-editor">
            <input
                type="text"
                id="conv-subj-value"
                class="f-input"
                ref=${input}
                aria-label=${label('subject')}
                onKeyDown=${event => {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        save();
                    } else if (event.key === 'Escape') {
                        event.preventDefault();
                        setEditing(false);
                    }
                }}
            />
            <button class="f-button f-button--primary" type="button" aria-busy=${busy ? 'true' : undefined} aria-label=${label('save')} onClick=${save}><${Icon} name="check" aria-hidden="true" /></button>
        </div>
    </div>`;
}

/**
 * The AI's summary (App\Ai\Summaries): where the conversation stands, a slim line; for a long one
 * it opens to what's been tried and what's open.
 */
function Summary({ conversation }) {
    const summary = conversation.summary;
    if (!summary) {
        return null;
    }
    return html`<div class="thread thread-type-ai-summary ai-summary-line" id="thread-ai-summary" title=${summary.at ? full(summary.at) : undefined}>
        <${Icon} name="sparkles" class="f-icon ai-assistant-icon" aria-hidden="true" /><span class="f-sr-only">${label('summary')}: </span>
        ${summary.background.length
            ? html`<details class="f-disclosure f-disclosure--quiet ai-summary-line__text">
                <summary>${summary.oneLiner}</summary>
                <ul class="ai-assistant-summary-list">${summary.background.map(item => html`<li>${item}</li>`)}</ul>
            </details>`
            : html`<span class="ai-summary-line__text">${summary.oneLiner}</span>`}
    </div>`;
}

/**
 * Whether it reads like research by competitors, reviewers or the press (App\Ai\Research), and the
 * details it asks for that the documentation doesn't publish: for the team only. Research keeps it,
 * also on the customer's later conversations; Genuine hides it (with Undo).
 */
function ResearchWarning({ conversation }) {
    const research = conversation.research;
    const [busy, setBusy] = useState(false);
    if (!research) {
        return null;
    }
    const answer = async (value, previous = research.answer) => {
        setBusy(true);
        const done = store.preview({ [conversation.id]: { research: value === 'genuine' ? null : { ...research, answer: value, answeredBy: value ? store.me() : null } } });
        try {
            const answered = result(await api([['Conversation/set', { update: { [conversation.id]: { 'research/answer': value } } }, 'set']]), 'set');
            const refused = answered.notUpdated && answered.notUpdated[conversation.id];
            if (refused) {
                toast(refused.description || label('error'), { tone: 'danger' });
            } else {
                await store.refresh([conversation.id]);
                if (value === 'genuine') {
                    toast(label('research_hidden'), { tone: 'success', action: { label: label('undo'), run: () => answer(previous || null) } });
                }
            }
        } catch (error) {
            toast(label('error'), { tone: 'danger' });
        }
        done();
        setBusy(false);
    };
    const who = research.answeredBy ? store.users.value[research.answeredBy] : null;
    const title = research.answer === 'research' && who ? label('research_marked', { user: who.name })
        : research.earlier && !research.level ? label('research_earlier', { number: research.earlier })
        : research.level === 'possible' ? label('research_possible')
        : research.isResearch ? label('research_likely') : null;
    const sensitive = research.sensitive.length ? label('research_sensitive', { details: research.sensitive.join(', ') }) : null;
    const facts = research.level && research.questions ? [
        label('research_questions', { count: research.questions }),
        label('research_subjects', { count: research.subjects }),
        label('research_answered', { count: research.documented }),
    ].join(' · ') : null;
    const buttons = research.isResearch ? html`
        ${research.answer !== 'research' && html`<${Button} size="small" title=${label('research_answer_help')} disabled=${busy} onClick=${() => answer('research')}>${label('research_answer')}<//>`}
        <${Button} size="small" title=${label('research_genuine_help')} disabled=${busy} onClick=${() => answer('genuine')}>${label('research_genuine')}<//>` : null;
    return html`<${Alert} tone="warning" class="research-warning" icon=${html`<${Icon} name="shield-alert" />`} actions=${buttons}>
        ${title && html`<p><strong>${title}</strong> ${label('research_advice')}</p>`}
        ${title && research.signals.length ? html`<details class="f-disclosure f-disclosure--quiet">
            <summary>${label('research_why')}</summary>
            <ul>${research.signals.map(signal => html`<li key=${signal}>${label('research_' + signal)}</li>`)}</ul>
            ${facts && html`<p>${facts}</p>`}
        </details>` : null}
        ${sensitive && html`<p>${sensitive}</p>`}
    <//>`;
}

/** Who else has it open: their faces and "Noah Williams is replying, Mia Patel is viewing". */
function PresenceLine({ conversation }) {
    const viewers = (store.presence.value[conversation.id] || []).filter(viewer => viewer.userId !== store.me());
    const users = store.users.value;
    if (!viewers.length) {
        return null;
    }
    return html`<p class="conv-presence-line" data-replying=${viewers.some(viewer => viewer.replying) ? '' : undefined}>
        <span class="conv-presence-line__faces" aria-hidden="true">${viewers.map(viewer => {
            const user = users[viewer.userId] || {};
            return html`<${Avatar} key=${viewer.userId} class="conv-presence-line__face" src=${user.photoUrl || null}>${user.initials || ''}<//>`;
        })}</span>
        <span class="conv-presence-line__text">${viewers.map(viewer => label(viewer.replying ? 'replying' : 'viewing', { user: (users[viewer.userId] || {}).name || viewer.firstName || '' })).join(', ')}</span>
    </p>`;
}

/** In place of a history that couldn't be had. */
function Missing({ conversation }) {
    if (!failed(conversation.id) || fetching(conversation.id)) {
        return null;
    }
    const again = () => {
        ensure(conversation.id);
        ensureDetails(conversation.id);
    };
    return store.online.value
        ? html`<${EmptyState} actions=${html`<${Button} onClick=${again}>${label('try_again')}<//>`}>${label('page_failed')}<//>`
        : html`<${EmptyState}>${label('offline_unavailable')}<//>`;
}

/** The email view's history: newest first, what the composer is sending above it. */
function EmailHistory({ conversation }) {
    const messages = messagesOf(conversation.id);
    const list = messages ? messages.list.slice().reverse() : [];
    const only = printThread();
    useFocus(conversation, messages);
    return html`<div class="conv-thread-host" aria-busy=${(messages ? !messages.current && fetching(conversation.id) : !failed(conversation.id)) ? 'true' : undefined}>
        <${Missing} conversation=${conversation} />
        <${SendingList} conversation=${conversation} chat=${false} />
        <${Thread} id="conv-layout-main" aria-label=${label('conversation_history')}>
            ${list.filter(message => !only || message.id === only).map((message, i) => html`<${Entry}
                key=${message.id}
                message=${message}
                older=${list[i + 1] || null}
                oldest=${i === list.length - 1}
                conversation=${conversation}
                chat=${false}
            />`)}
        <//>
    </div>`;
}

/** The chat view's history: oldest first, a divider and a list for each day, the summary on top. */
function ChatHistory({ conversation }) {
    const messages = messagesOf(conversation.id);
    // A reply being written stays in its composer: drafts aren't messages here.
    const list = messages ? messages.list.filter(message => message.state !== DRAFT) : [];
    useFocus(conversation, messages);
    const days = [];
    for (const message of list) {
        const day = dayKey(message.createdAt);
        if (!days.length || days[days.length - 1].day !== day) {
            days.push({ day, messages: [] });
        }
        days[days.length - 1].messages.push(message);
    }
    return html`<div class="conv-thread-host" aria-busy=${!messages && !failed(conversation.id) ? 'true' : undefined}>
        <${History} key=${conversation.id} label=${label('conversation_history')} latestLabel=${label('jump_to_latest')} class="conv-thread conv-history">
            <${Missing} conversation=${conversation} />
            ${conversation.summary ? html`<${Thread} id="conv-layout-main" aria-label=${label('summary')}><li><${Summary} conversation=${conversation} /></li><//>` : null}
            ${days.map(({ day, messages: dayMessages }) => {
                const name = dayName(dayMessages[0].createdAt);
                return [
                    html`<${Divider} key=${'divider-' + day}>${name}<//>`,
                    html`<${Thread} key=${'day-' + day} density="compact" aria-label=${name}>
                        ${dayMessages.map((message, i) => html`<${Entry}
                            key=${message.id}
                            message=${message}
                            older=${list[list.indexOf(message) - 1] || null}
                            continued=${i > 0 && continues(message, dayMessages[i - 1])}
                            conversation=${conversation}
                            chat=${true}
                        />`)}
                    <//>`,
                ];
            })}
            <${SendingList} conversation=${conversation} chat=${true} />
        <//>
    </div>`;
}

/** The message its address names (/mailbox/support/drafts/1042/58231): in view, marked a moment. */
let focusedFor = null;
function useFocus(conversation, messages) {
    useEffect(() => {
        const wanted = document.body.getAttribute('data-focus-thread');
        const key = conversation.id + '/' + wanted;
        if (!wanted || !messages || focusedFor === key || String(document.body.getAttribute('data-conversation_id')) !== conversation.id) {
            return;
        }
        const element = document.getElementById('thread-' + wanted);
        if (!element) {
            return;
        }
        focusedFor = key;
        element.scrollIntoView({ block: 'center' });
        // Keyboard and screen readers start there too.
        element.setAttribute('tabindex', '-1');
        element.focus({ preventScroll: true });
        element.classList.add('thread-focused');
        setTimeout(() => element.classList.remove('thread-focused'), 3000);
    }, [conversation.id, messages]);
}

/** Whether a chat message continues the one before it (App\Thread::continues()): the same person's, minutes apart. */
function continues(message, previous) {
    for (const one of [message, previous]) {
        if (![CUSTOMER, MESSAGE].includes(one.type) || one.state !== PUBLISHED || one.isAutoReply) {
            return false;
        }
    }
    const samePerson = message.type === previous.type && (message.type === CUSTOMER
        ? message.author && previous.author && message.author.id === previous.author.id
        : message.createdByUserId === previous.createdByUserId);
    return !!samePerson && Math.abs(Date.parse(message.createdAt) - Date.parse(previous.createdAt)) < 300000;
}

/** One entry of the history: an event, the auto reply the customer got, or a message, note or draft. */
function Entry(props) {
    const { message } = props;
    let entry;
    if (message.isAutoReply) {
        entry = html`<${AutoReply} ...${props} />`;
    } else if (message.type === LINEITEM) {
        entry = html`<${EventEntry} ...${props} />`;
    } else {
        entry = html`<${MessageEntry} ...${props} />`;
    }
    return html`<li>${entry}</li>`;
}

/** Its time, linking to it, in full on hover (and when it was sent, when that was a while before). */
function Time({ message }) {
    let title = full(message.createdAt);
    if (message.sentAt) {
        title = label('received', { date: title }) + '\n' + label('sent', { date: full(message.sentAt) });
    }
    return html`<a href=${'#thread-' + message.id} class="thread-date" title=${title}>${printing() ? full(message.createdAt) : ago(message.createdAt)}</a>`;
}

function OutgoingEmailsItem({ message }) {
    return html`<${MenuItem} onClick=${() => openSendLog(message)}>${label('outgoing_emails')}<//>`;
}

function AdminMenu({ message, small }) {
    if (!isAdmin() || printing()) {
        return null;
    }
    return html`<${Menu}
        title=${label('more_actions')}
        class="thread-options"
        trigger=${html`<${Icon} name="ellipsis" aria-hidden="true" />`}
        triggerProps=${{ class: 'f-button--ghost f-button--icon' + (small ? ' f-button--small' : ''), 'aria-label': label('more_actions') }}
    ><${OutgoingEmailsItem} message=${message} /><//>`;
}

/** The auto reply the customer got: the mailbox's message, its first lines (it's long). */
function AutoReply({ message, chat }) {
    const author = message.author || {};
    return html`<${Message}
        layout=${chat ? 'inline' : 'stacked'}
        direction="outgoing"
        class="thread thread-type-lineitem thread-auto-reply"
        id=${'thread-' + message.id}
        data-thread_id=${message.id}
        datetime=${message.createdAt}
        avatar=${html`<${Avatar} src=${author.photoUrl || null}>${author.initials}<//>`}
        author=${author.name}
        meta=${html`<${Badge}>${label('auto_reply')}<//>`}
        time=${html`<${Time} message=${message} />`}
        actions=${isAdmin() && !printing() ? html`<${AdminMenu} message=${message} small=${true} />` : null}
        actionsLabel=${label('message_actions')}
    >
        <div class="thread-body">
            <${More} showLabel=${label('show_more')} hideLabel=${label('show_less')}><div class="thread-content f-prose" dir="auto"><${Body} message=${message} /></div><//>
        </div>
    <//>`;
}

/** An event between messages (assignments, status changes, merges), in the server's words. */
function EventEntry({ message }) {
    return html`<${MessageEvent}
        class=${'thread thread-type-lineitem thread-state-' + (message.state === DRAFT ? 'draft' : 'published')}
        id=${'thread-' + message.id}
        data-thread_id=${message.id}
        datetime=${message.createdAt}
        time=${html`<${Time} message=${message} />`}
        actions=${isAdmin() && !printing() ? html`<${AdminMenu} message=${message} small=${false} />` : null}
        actionsLabel=${label('event_actions')}
    ><span dangerouslySetInnerHTML=${raw(message.eventHtml)}></span><//>`;
}

/** A message's body and its signature, folded. */
function Body({ message }) {
    return html`<div class="thread-body-html" dangerouslySetInnerHTML=${raw(message.bodyHtml)}></div>${message.signatureHtml
        ? html`<${Disclosure} variant="quiet" title=${label('signature')} class="thread-signature"><div dangerouslySetInnerHTML=${raw(message.signatureHtml)}></div><//>`
        : null}`;
}

/** A message from the customer (incoming) or the team (outgoing), a note, or a draft. */
function MessageEntry({ message, older, oldest, conversation, chat, continued = false }) {
    const [showOriginal, setShowOriginal] = useState(false);
    const [editing, setEditing] = useState(null);
    const me = store.me();
    const isDraft = message.type === MESSAGE && message.state === DRAFT;
    const isNote = message.type === NOTE;
    const author = message.author || {};
    const translation = message.translation;
    const progress = translating.value[message.id];

    // Next to the author: "You" for the viewer's own, then the assignee it left (a reply's change
    // has no line of its own). Not the status: the toolbar has it.
    const showUser = !older || message.assigneeId !== older.assigneeId || older.actionType === USER_CHANGED;
    const metaLine = [];
    if (message.type !== CUSTOMER && message.createdByUserId === me) {
        metaLine.push(label('you'));
    }
    if (!isDraft && showUser && [CUSTOMER, MESSAGE, NOTE].includes(message.type)) {
        const assignee = message.assigneeId ? store.users.value[message.assigneeId] : null;
        metaLine.push(message.assigneeId ? (assignee ? label('assigned') + ' ' + assignee.name : '') : label('unassigned'));
    }

    let original = null;
    const slots = {};
    if (translation && translation.mode === 'written') {
        slots.original = { label: translation.otherLanguageName ? label('sent_in', { language: translation.otherLanguageName }) : label('as_sent'), lang: translation.otherLanguage || undefined };
        original = html`<${Body} message=${message} />`;
    } else if (translation) {
        // A quick translation (made on the server) till the AI's.
        slots.original = { label: translation.otherLanguageName ? label(translation.quick ? 'quick_translation_from' : 'translated_from', { language: translation.otherLanguageName }) : label('as_written'), lang: translation.otherLanguage || undefined };
        original = html`<${Body} message=${message} />`;
    } else if (message.untranslated) {
        slots.original = { label: label('not_translated') };
        original = message.untranslated;
    }

    const headers = !chat && message.headers ? html`<${Headers} message=${message} oldest=${oldest} conversation=${conversation} />` : null;
    if (headers) {
        slots.headers = { class: 'thread-recipients' };
    }

    let status = null;
    if (message.sendError) {
        slots.status = { tone: 'danger', class: 'thread-send-error' };
        status = html`${label('not_sent')}${message.sendError.bouncedBy
            ? html` (${fill('bounced', { link: conversationLink(message.sendError.bouncedBy) })})`
            : message.sendError.problemHtml ? html` (<span dangerouslySetInnerHTML=${raw(message.sendError.problemHtml)}></span>)` : null}
            ${message.sendError.canRetry && !printing() ? html`<${Button} variant="ghost" class="btn-thread-retry" onClick=${event => retry(message, event.currentTarget)}>${label('retry')}<//>` : null}
            ${!printing() ? html`<${Button} variant="ghost" onClick=${() => openSendLog(message, conversation.channel ? label('log') : label('outgoing_emails'))}>${label('view_log')}<//>` : null}`;
    } else if (message.deliveryNotice) {
        slots.status = { tone: message.deliveryNotice.kind === 'delivered' ? 'neutral' : 'warning', class: 'thread-delivery-notice', 'data-kind': message.deliveryNotice.kind };
        status = html`${message.deliveryNotice.text}${message.deliveryNotice.detailsHtml ? html` (<span dangerouslySetInnerHTML=${raw(message.deliveryNotice.detailsHtml)}></span>)` : null}
            ${!printing() ? html`<${Button} variant="ghost" onClick=${() => openSendLog(message)}>${label('view_log')}<//>` : null}`;
    }

    // A quick translation: the AI's on its way, or why it isn't coming.
    const quickNote = translation && translation.quick && translation.note;
    const footer = message.isTranslating || message.openedAt || quickNote
        ? html`${message.isTranslating
            ? translation && translation.quick
                ? html`<span class="ai-translation-waiting" role="status"><${Spinner} /> ${label('improving_translation')}</span>`
                : progress
                ? html`<span class="ai-translation-waiting ai-translation-waiting--writing" aria-busy="true" dangerouslySetInnerHTML=${raw(progress)}></span>`
                : html`<span class="ai-translation-waiting" role="status"><${Spinner} /> ${label('translating')}</span>`
            : null}${quickNote ? html`<span class="f-footnote f-muted">${quickNote}</span>` : null}${message.openedAt ? html`<span class="f-footnote f-muted">${label('customer_viewed', { when: ago(message.openedAt) })}</span>` : null}`
        : null;

    return html`<${Message}
        layout=${chat ? 'inline' : 'stacked'}
        continued=${continued && chat && !isNote}
        variant=${isNote ? 'note' : 'default'}
        direction=${message.type === MESSAGE ? 'outgoing' : 'incoming'}
        mine=${message.type === MESSAGE && message.createdByUserId === me}
        class=${'thread thread-type-' + (isDraft ? 'draft' : THREAD_TYPES[message.type])}
        id=${'thread-' + message.id}
        data-thread_id=${message.id}
        datetime=${message.createdAt}
        lang=${translation ? translation.language : undefined}
        slots=${slots}
        original=${original}
        attachments=${message.attachments.length ? html`<${Attachments} message=${message} />` : null}
        avatar=${html`<${Avatar} src=${author.photoUrl || null}>${author.initials}<//>`}
        author=${html`<${Author} message=${message} />`}
        meta=${html`${isDraft ? html`<${Badge} tone="warning">${label('draft')}<//> ${message.isForward ? label('are_forwarding') : ''}` : null}${isNote ? html`<${Badge} tone="warning">${label('note')}<//>` : null}${!isDraft && message.isForward ? html`<${Badge} tone="accent">${label('forward')}<//>` : null}${conversation.type === PHONE && message.isFirst ? html`<${Badge}>${label('phone')}<//>` : null}${!chat && metaLine.filter(Boolean).length ? ' ' + metaLine.filter(Boolean).join(' · ') : null}`}
        headers=${headers}
        status=${status}
        time=${!continued || !chat ? html`<${Time} message=${message} />` : null}
        footer=${footer}
        actions=${printing() ? null : html`<${MessageActions} message=${message} conversation=${conversation} isDraft=${isDraft} onEdit=${() => edit(message, setEditing)} />`}
        actionsLabel=${label('message_actions')}
    >
        <div class="thread-body">
            ${message.deliveryReport ? html`<${DeliveryReport} message=${message} />` : null}
            ${!message.deliveryReport && message.bounceFor
                ? html`<${Alert} tone="warning">${message.bounceFor.conversationId ? fill('bounce_for', { link: conversationLink(message.bounceFor) }) : label('bounce')}<//>`
                : null}
            ${message.forwardedFrom
                ? html`<${Alert}>${label('forwarded')} ${fill('original_conversation', { forward_parent_conversation_number: conversationLink(message.forwardedFrom) })}<//>`
                : null}
            ${message.forwardedTo
                ? html`<${Alert} tone="warning">${fill('forwarded_by', {
                    person: message.forwardedTo.byName,
                    forward_child_conversation_number: html`<a href=${url('conversation', { id: message.forwardedTo.conversationId })}>#${message.forwardedTo.number}</a>`,
                })}<//>`
                : null}
            ${message.translatingNow ? html`<p class="f-help ai-translating" role="status"><${Spinner} /> ${label('translating')}</p>` : null}
            ${message.externalImages && !printing() ? html`<${ExternalImages} message=${message} />` : null}
            ${editing ? html`<${MessageEditor} message=${message} editing=${editing} done=${() => setEditing(null)} />` : message.deliveryReport ? null : html`<div class="thread-content f-prose" dir="auto">${isDraft
                ? html`<div dangerouslySetInnerHTML=${raw(message.bodyHtml)}></div>`
                : translation
                    ? html`<div dangerouslySetInnerHTML=${raw(translation.html)}></div>${translation.truncated ? html`<br /><small class="f-muted">${label('only_first', { count: appConfig().translation_chars })}</small>` : null}`
                    : html`<${Body} message=${message} />`}</div>`}
            ${message.edited ? html`<div class="thread-meta">
                <span class="f-footnote f-muted">${message.edited.byName ? label('edited_by', { whom: message.edited.byName, when: ago(message.edited.at) }) : label('edited', { when: ago(message.edited.at) })}</span>${' '}
                ${showOriginal
                    ? html`<a href="#" class="f-footnote thread-original-hide" onClick=${event => { event.preventDefault(); setShowOriginal(false); }}>${label('hide')}</a>
                        <div class="thread-original f-prose" dangerouslySetInnerHTML=${raw(message.edited.originalHtml)}></div>`
                    : html`<a href="#" class="f-footnote thread-original-show" onClick=${event => { event.preventDefault(); setShowOriginal(true); }}>${label('show_before_editing')}</a>`}
            </div>` : null}
            ${message.workflow && !isDraft ? html`<div class="thread-meta"><${Icon} name="shuffle" aria-hidden="true" /> ${fill('workflow', { workflow: html`<strong>${message.workflow.name}</strong>` })}</div>` : null}
        </div>
    <//>`;
}

/** Who wrote it: the customer or the user (a link to them), or another mailbox's address. */
function Author({ message }) {
    const author = message.author || {};
    if (!author.name) {
        return null;
    }
    if (author.type === 'external' || !author.url || printing()) {
        return author.name;
    }
    return html`<a href=${author.url}>${author.name}</a>`;
}

/** Senders and recipients worth showing (not in the chat view: the device is in its heading). */
function Headers({ message, oldest, conversation }) {
    const headers = message.headers;
    const showTo = headers.to.length && (headers.showTo || oldest || printing());
    return html`${message.nostrSender ? html`<${NostrSender} sender=${message.nostrSender} />` : null}${headers.showFrom
        ? html`<span class=${headers.fromWarning ? 'text-warning' : undefined}>${label('from')}: ${headers.fromHeader ? headers.fromHeader + ' → ' : ''}${headers.from}</span>`
        : null}${showTo ? html`<span>${label('to')}: ${headers.to.join(', ')}</span>` : null}${headers.cc.length
        ? html`<span>${label('cc')}: ${headers.cc.join(', ')}</span>`
        : null}${headers.bcc.length ? html`<span>${label('bcc')}: ${headers.bcc.join(', ')}</span>` : null}`;
}

/** Where a Nostr message came from: the device's name, and the app when a module says. */
function NostrSender({ sender }) {
    return html`<div class="nostr-thread-from">
        <strong>${label('from')}:</strong>${' '}
        <span class="nostr-device-label" data-nostr-pubkey=${sender.pubkey}>${sender.label}</span>
        ${sender.source ? html`<span class="nostr-message-source">${sender.source}</span>` : null}
    </div>`;
}

/** Its files: images as thumbnails, opening in the viewer (viewer.js). */
function Attachments({ message }) {
    const mayDelete = appConfig().may_delete_attachments && !printing();
    return html`${message.attachments.map(attachment => html`<span
        key=${attachment.id}
        class="conv-attachment"
        data-attachment-id=${attachment.id}
        data-mime=${attachment.type}
        data-file-name=${attachment.name}
        data-email-url=${attachment.emailUrl || undefined}
        data-heic=${attachment.isHeic ? '' : undefined}
        data-converted-url=${attachment.convertedUrl || undefined}
    >
        <${Attachment}
            href=${attachment.url}
            class="attachment-link"
            target="_blank"
            thumbnail=${attachment.hasThumbnail ? html`<${Thumbnail} attachment=${attachment} />` : undefined}
            slots=${{ thumbnail: { class: 'attachment-thumbnail' } }}
            leading=${attachment.hasThumbnail ? undefined : html`<${Icon} name="paperclip" aria-hidden="true" />`}
            detail=${attachment.sizeName}
            actions=${mayDelete ? html`<${Button} variant="ghost" class="f-button--icon app-attachment-delete" aria-label=${label('delete') + ': ' + attachment.name} title=${label('delete')} onClick=${() => deleteAttachment(message, attachment)}><${Icon} name="trash-2" aria-hidden="true" /><//>` : undefined}
            actionsLabel=${label('attachment_actions')}
        >${attachment.name}<//>
    </span>`)}${message.downloadAllUrl
        ? html`<${Attachment} href=${message.downloadAllUrl} download=${true} leading=${html`<${Icon} name="download" aria-hidden="true" />`}>${label('download_all')}<//>`
        : null}`;
}

async function deleteAttachment(message, attachment) {
    if (!(await confirm({ title: label('delete_file', { file_name: attachment.name }), confirm: label('delete'), tone: 'danger' }))) {
        return;
    }
    const undo = patch({ [message.id]: { attachments: message.attachments.filter(item => item.id !== attachment.id) } });
    try {
        result(await api([['Message/deleteAttachment', { id: String(attachment.id) }, 'd']]), 'd');
    } catch (error) {
        undo();
        window.Tallport.toast(error.description || label('error_occurred'), 'danger');
        return;
    }
    refresh(message.conversationId);
}

/** Clone Conversation: a new one with a copy of the message (Conversation/clone), opened. */
async function cloneConversation(message) {
    let cloned;
    try {
        cloned = result(await api([['Conversation/clone', { messageId: String(message.id) }, 'c']]), 'c');
    } catch (error) {
        window.Tallport.toast(error.description || label('error_occurred'), 'danger');
        return;
    }
    window.TallportInbox && window.TallportInbox.changed();
    openConversation(cloned.id);
}

/**
 * Images from other servers aren't shown: shown for this message (Message/showImages), or always
 * for the customer (Customer/set showsExternalImages), then the messages again with them.
 */
function ExternalImages({ message }) {
    const show = async (always, button) => {
        window.Tallport.busy(button, true);
        try {
            if (always) {
                const responses = await api([['Customer/set', { update: { [message.externalImages.customerId]: { showsExternalImages: true } } }, 'c']]);
                const answer = result(responses, 'c');
                if (answer.notUpdated) {
                    throw Object.values(answer.notUpdated)[0];
                }
                refreshCustomer(message.externalImages.customerId);
            } else {
                result(await api([['Message/showImages', { id: String(message.id) }, 'm']]), 'm');
            }
        } catch (error) {
            window.Tallport.busy(button, false);
            window.Tallport.toast(error.description || label('error_occurred'), 'danger');
            return;
        }
        refresh(message.conversationId);
    };
    return html`<${Alert}
        tone="warning"
        class="external-images-notice"
        actions=${html`<${Button} variant="ghost" size="small" class="external-images-show" onClick=${event => show(false, event.currentTarget)}>${label('show_images')}<//>${message.externalImages.customerId
            ? html`<${Button} variant="ghost" size="small" class="external-images-always" onClick=${event => show(true, event.currentTarget)}>${label('always_show_images', { customer: message.externalImages.customerName })}<//>`
            : null}`}
    >${label('images_not_shown')}<//>`;
}

/** A delivery report: which email failed (or arrived), to whom and why, then the original email and the report, folded. */
function DeliveryReport({ message }) {
    const report = message.deliveryReport;
    const tone = report.kind === 'delivered' ? 'success' : report.kind === 'delayed' ? 'warning' : 'danger';
    const icon = { delivered: 'mail-check', delayed: 'clock', complaint: 'flag', suppressed: 'ban' }[report.kind] || 'mail-x';
    const original = report.original || {};
    return html`<div class="f-stack delivery-report-block">
        <${Alert} tone=${tone} class="delivery-report" data-kind=${report.kind} icon=${html`<${Icon} name=${icon} />`}>
            <p class="delivery-report__headline"><strong dangerouslySetInnerHTML=${raw(report.headlineHtml)}></strong></p>
            <p class="delivery-report__reason">${report.reason}</p>
            ${report.reporter ? html`<p class="f-footnote f-muted delivery-report__reporter">${report.reporter}</p>` : null}
            ${report.status || report.diagnostic ? html`<p class="f-footnote f-muted delivery-report__technical">${report.status ? html`<code>${report.status}</code> ` : null}${report.diagnostic || ''}</p>` : null}
            ${report.otherConversations || report.otherChannels.length ? html`<p class="f-footnote delivery-report__customer">
                ${report.otherConversations ? html`<a href=${report.otherConversations.url}>${label('other_conversations', { count: report.otherConversations.count })}</a>` : null}
                ${report.otherConversations && report.otherChannels.length ? ' · ' : null}
                ${report.otherChannels.length ? label('other_channels', { channels: report.otherChannels.join(', ') }) : null}
            </p>` : null}
            ${report.reportFor ? html`<p class="f-footnote delivery-report__reply">${fill(report.kind === 'delivered' ? 'delivery_notice_for' : 'bounce_for', { link: conversationLink(report.reportFor) })}</p>` : null}
        <//>
        ${report.original ? html`<${Disclosure} title=${label('original_message')} class="delivery-report__original">
            <dl class="f-description-list">
                ${[['from', 'from'], ['to', 'to'], ['subject', 'subject']].filter(([key]) => original[key]).map(([key, name]) => html`<div><dt>${label(name)}</dt><dd>${original[key]}</dd></div>`)}
                ${original.date ? html`<div><dt>${label('date')}</dt><dd>${full(original.date)}</dd></div>` : null}
            </dl>
            ${report.originalBodyHtml ? html`<hr /><div class="thread-content f-prose delivery-report__original-body" dir="auto" dangerouslySetInnerHTML=${raw(report.originalBodyHtml)}></div>
                ${report.originalAttachments.length ? html`<div class="f-row">${report.originalAttachments.map(attachment => html`<${Attachment} href=${attachment.url} target="_blank" class="delivery-report__attachment" leading=${html`<${Icon} name="paperclip" aria-hidden="true" />`} detail=${attachment.sizeName}>${attachment.name}<//>`)}</div>` : null}` : null}
        <//>` : null}
        <${Disclosure} title=${label('delivery_report')} class="delivery-report__text">
            <div class="thread-content f-prose" dir="auto" dangerouslySetInnerHTML=${raw(report.textHtml)}></div>
            ${report.details ? html`<pre class="delivery-report__details" tabindex="0" role="region" aria-label=${label('delivery_report')}>${report.details}</pre>` : null}
        <//>
    </div>`;
}

/** A draft's Edit and Discard (the composer's), or a message's menu. */
function MessageActions({ message, conversation, isDraft, onEdit }) {
    if (isDraft) {
        return html`<button type="button" class="f-button f-button--small edit-draft-trigger" onClick=${() => editDraft(message)}>${label('edit')}</button>
            <button type="button" class="f-button f-button--small f-button--ghost discard-draft-trigger" onClick=${() => discardDraft(message)}>${label('discard')}</button>`;
    }
    const isReply = [CUSTOMER, MESSAGE].includes(message.type);
    const senderTime = message.senderTime;
    return html`<${Menu}
        title=${label('more_actions')}
        class="thread-options"
        trigger=${html`<${Icon} name="ellipsis" aria-hidden="true" />`}
        triggerProps=${{ class: 'f-button--ghost f-button--icon f-button--small', 'aria-label': label('more_actions') }}
    >
        ${senderTime ? [html`<${MenuGroup} label=${label('sender_time', { time: senderTime.time, offset: senderTime.offset })}><//>`, html`<${MenuSeparator} />`] : null}
        ${message.mayTranslate ? html`<${MenuItem} class="thread-translate-trigger" onClick=${() => translate(message)}>${label('translate')}<//>` : null}
        ${message.mayEdit ? html`<${MenuItem} class="thread-edit-trigger" onClick=${onEdit}>${label('edit')}<//>` : null}
        ${message.mayDelete ? html`<${MenuItem} class="thread-delete-trigger" onClick=${() => deleteNote(message)}>${label('delete')}<//>` : null}
        <${MenuLink} href=${url('new_conversation', { mailbox: conversation.mailboxId }) + '?from_thread_id=' + message.id} class="new-conv">${label('new_conversation')}<//>
        ${message.type === CUSTOMER ? html`<${MenuItem} class="clone-conv" onClick=${() => cloneConversation(message)}>${label('clone_conversation')}<//>` : null}
        <${MenuItem} class="thread-copy-link" onClick=${() => {
            const address = actions.shareUrl(conversation.id) + '/' + message.id;
            copyText(address).then(() => toast(label('copied')));
        }}>${label('copy_link')}<//>
        ${isAdmin() ? html`<${OutgoingEmailsItem} message=${message} />` : null}
        ${isReply ? html`<${MenuItem} onClick=${() => openOriginal(message)}>${label('show_original')}<//>` : null}
        ${isReply || message.type === NOTE ? html`<${MenuLink} href=${url('conversation', { id: conversation.id }) + '?print_thread_id=' + message.id + '&print=1'} target="_blank">${label('print')}<//>` : null}
    <//>`;
}

/** A reply that failed, sent again. */
async function retry(message, button) {
    window.Tallport.busy(button, true);
    try {
        const answer = result(await api([['Message/retry', { ids: [message.id] }, 'retry']]), 'retry');
        const refused = answer.notRetried && answer.notRetried[message.id];
        if (refused) {
            toast(refused.description || label('error'), { tone: 'danger' });
        }
    } catch (error) {
        toast(label('error'), { tone: 'danger' });
    }
    window.Tallport.busy(button, false);
    refresh(message.conversationId);
}

/** Translated now into the user's language (the request waits for the AI). */
async function translate(message) {
    const undo = patch({ [message.id]: { translatingNow: true } });
    try {
        const answer = result(await api([['Message/translate', { ids: [message.id] }, 'translate']]), 'translate');
        const refused = answer.notTranslated && answer.notTranslated[message.id];
        if (refused) {
            toast(refused.description || label('error'), refused.type === 'sameLanguage' ? {} : { tone: 'danger' });
        }
    } catch (error) {
        toast(label('error'), { tone: 'danger' });
    }
    await refresh(message.conversationId).catch(() => {});
    undo();
}

/** A note deleted (it's gone at once; back when the server refuses). */
async function deleteNote(message) {
    const undo = patch({ [message.id]: { gone: true } });
    try {
        const answer = result(await api([['Message/set', { destroy: [message.id] }, 'set']]), 'set');
        const refused = answer.notDestroyed && answer.notDestroyed[message.id];
        if (refused) {
            undo();
            toast(refused.description || label('error'), { tone: 'danger' });
            return;
        }
    } catch (error) {
        undo();
        toast(label('error'), { tone: 'danger' });
        return;
    }
    refresh(message.conversationId);
}

/** A message edited in place: its text as written (Markdown, or its HTML) fetched for the editor. */
async function edit(message, setEditing) {
    try {
        const answer = result(await api([['Message/get', { ids: [message.id], properties: ['bodyEditable', 'bodyMarkdown'] }, 'get']]), 'get');
        const found = answer.list[0];
        if (!found || found.bodyEditable === null) {
            toast(label('error'), { tone: 'danger' });
            return;
        }
        setEditing({ value: found.bodyEditable, markdown: found.bodyMarkdown !== null });
    } catch (error) {
        toast(label('error'), { tone: 'danger' });
    }
}

/** The editor in place of a message's text, saved through the API (Message/set). */
function MessageEditor({ message, editing, done }) {
    const Editor = useEditorModule()?.Editor;
    const [saving, setSaving] = useState(false);
    const id = 'thread-editor-' + message.id;
    const save = async () => {
        const field = document.getElementById(id);
        const property = editing.markdown ? 'bodyMarkdown' : 'bodyHtml';
        // Unchanged (the editor writes its field only when it's changed): nothing to save, or it would show as edited.
        if (!field || field.value === editing.value) {
            done();
            return;
        }
        setSaving(true);
        try {
            const answer = result(await api([['Message/set', { update: { [message.id]: { [property]: field.value } } }, 'set']]), 'set');
            const refused = answer.notUpdated && answer.notUpdated[message.id];
            if (refused) {
                toast(refused.description || label('error'), { tone: 'danger' });
                setSaving(false);
                return;
            }
        } catch (error) {
            toast(label('error'), { tone: 'danger' });
            setSaving(false);
            return;
        }
        await refresh(message.conversationId).catch(() => {});
        done();
    };
    // Pasted images are uploaded (js/app/uploads.js).
    return html`<div class="thread-editor-container" data-upload="message" onKeyDown=${event => {
        if (event.key === 'Escape' && !event.defaultPrevented) {
            done();
        }
    }}>
        ${Editor ? html`<${Editor} id=${id} class="thread-editor" value=${editing.value} mode=${editing.markdown ? 'markdown' : 'rich'} rows=${8} aria-label=${label('message')} messages=${editorMessages()} />` : html`<${Spinner} />`}
        <div class="thread-editor-actions">
            <${Button} onClick=${done}>${label('cancel')}<//>
            <${Button} variant="primary" class="thread-edit-save" aria-busy=${saving ? 'true' : undefined} onClick=${save}>${label('save')}<//>
        </div>
    </div>`;
}
