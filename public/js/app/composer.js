import { html } from 'htm/preact';
import { useEffect, useLayoutEffect, useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import {
    Alert, Button, Composer as ComposerForm, Field, FloatingDisclosure, Menu, MenuGroup, MenuItem, MenuRadio, MenuSeparator,
    More, Search, Select, Spinner, Suggestion, TokenField, Typing, confirm, toast,
} from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, result } from './api.js';
import * as store from './store.js';
import * as messages from './messages.js';
import { openConversation } from './navigate.js';
import { go } from './router.js';
import { refreshSoon } from './list.js';
import { uploadForMessage } from './uploads.js';
import { sends } from './shortcuts.js';

/*
 * The open conversation's composer: a reply, a note or a forward, its recipients, files and
 * draft, and the status and assignee it leaves the conversation with; in the chat view a message
 * field docked below the history (Enter sends). What it needs to know comes from Composer/get
 * (App\Jmap\Types\Composers), drafts are saved and sent through Message/set and Message/send.
 *
 * The page's other scripts reach it as they reached the server's composer: the toolbar's Reply,
 * Note and Forward ("composer-open" events), saved replies and articles (fruit-editor-insert on the
 * editor, #body), push.js (who is writing a reply: .conv-composer .conv-reply-body,
 * replyText()), shortcuts.js (.form-reply).
 */

const CLOSED = 3;
const ACTIVE = 1;
const PENDING = 2;
const NOTE = 3;
const DRAFT = 1;
/** A draft being written is saved this often. */
export const DRAFT_MS = 12000;

/** The draft the page's address names (?show_draft=, Undo Send's): read once, before the app gives the conversation its folder's address. */
let shownDraft = new URLSearchParams(window.location.search).get('show_draft');

/** Messages being sent, shown in the history until it has them (pane.js). */
export const sending = signal([]);

/** What Composer/get said, by conversation: { version (its paneVersion), data }. */
const contexts = new Map();
const contextRevision = signal(0);

async function loadContext(id, version) {
    try {
        const answer = result(await api([['Composer/get', { ids: [id] }, 'c']]), 'c');
        contexts.set(id, { version, data: answer.list[0] || null });
    } catch (error) {
        // Tried again with the next change.
        contexts.set(id, { version: 'failed', data: contexts.get(id)?.data || null });
    }
    contextRevision.value++;
}

/** The composer's knowledge of a conversation, fetched anew when the conversation changes. */
function useContext(conversation) {
    contextRevision.value;
    const have = contexts.get(conversation.id);
    useEffect(() => {
        if (!have || have.version !== conversation.paneVersion) {
            loadContext(conversation.id, conversation.paneVersion);
        }
    }, [conversation.id, conversation.paneVersion]);
    return have ? have.data : null;
}

const urls = () => appConfig().urls;
const csrf = () => (window.Tallport && Tallport.csrf ? Tallport.csrf() : '');
export const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
    const r = (Math.random() * 16) | 0;
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
}));
const textOf = value => {
    const div = document.createElement('div');
    div.innerHTML = value || '';
    return (div.textContent || '').trim();
};
/** Visually empty content (<p></p>) counts as empty, images do not. */
export const hasText = (value, markdown) => (markdown ? String(value || '').trim() !== '' : textOf(value) !== '' || /<img\b/i.test(value || ''));
const field = () => document.getElementById('body');
const editorValue = () => (field() ? field().value : '');
const setEditor = (text, markdown) => window.dispatchEvent(new CustomEvent('fruit-editor-set', { detail: { target: 'body', html: text, markdown: markdown ?? text } }));
const insertEditor = (text, markdown) => window.dispatchEvent(new CustomEvent('fruit-editor-insert', { detail: { target: 'body', html: text, markdown: markdown ?? undefined } }));
/** An uploaded image in the text: where the editor asked (insert), else at the cursor. */
export const embedImage = (url, name, insert) => (insert ? insert(url, name)
    : insertEditor('<img src="' + url + '" alt="' + name.replace(/[&<>"]/g, c => '&#' + c.charCodeAt(0) + ';') + '">'));
/** The editor's own text field (FruitUI's), or without one (a chat's message) the field itself. */
function editorSurface() {
    const editor = field() && field().closest('.f-editor');
    return editor ? editor.querySelector('.f-editor__surface [contenteditable="true"]') : field();
}

/** atEnd: the cursor after the text. */
function focusEditor(atEnd) {
    const surface = editorSurface() || field();
    if (!surface) {
        return;
    }
    surface.focus();
    if (atEnd && surface.setSelectionRange) {
        surface.setSelectionRange(surface.value.length, surface.value.length);
    } else if (atEnd) {
        window.getSelection().selectAllChildren(surface);
        window.getSelection().collapseToEnd();
    }
}

/**
 * Reply, Note or Forward (the toolbar, R, N): the composer in view and its editor focused, so typing
 * can start at once, when it has opened and FruitUI's editor has started.
 */
export function focusComposer() {
    const started = Date.now();
    const attempt = () => {
        const surface = editorSurface();
        if (surface) {
            (surface.closest('.conv-action-wrapper') || surface).scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            surface.focus({ preventScroll: true });
        } else if (Date.now() - started < 3000) {
            requestAnimationFrame(attempt);
        }
    };
    requestAnimationFrame(attempt);
}

/** The text of the reply being written; null when none is (push.js: who is replying). */
export function replyText() {
    const composer = document.querySelector('.conv-action-wrapper[data-mode]');
    return composer && composer.getAttribute('data-mode') === 'reply' ? textOf(editorValue()) : null;
}

/** Once the editor drawn for this composer state has started (content sent before then is lost). */
function whenEditor(generation) {
    const started = Date.now();
    return new Promise(resolve => {
        const look = () => {
            const host = document.querySelector('.conv-reply-body[data-editor="' + generation + '"]');
            if ((host && host.querySelector('.f-editor__surface:not([hidden])')) || Date.now() - started > 5000) {
                resolve(!!host);
                return;
            }
            requestAnimationFrame(look);
        };
        look();
    });
}

/** A size as people read it: 12 KB, 3.4 MB. */
export function size(bytes) {
    const units = ['B', 'KB', 'MB', 'GB'];
    let value = Number(bytes) || 0;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return (unit ? value.toFixed(value < 10 ? 1 : 0) : value) + ' ' + units[unit];
}

/** Simple Markdown (paragraphs, lists, bold, italic) as HTML, escaped: an AI draft's. */
/** A file uploaded for a composer: { url, attachment } (the file as the composer holds it, if kept), or null when refused (said). */
export async function uploadFile(file, attach) {
    let kept;
    try {
        kept = await uploadForMessage(file, attach);
    } catch (error) {
        window.Tallport.toast(error.description || label('error_occurred'), 'danger');
        return null;
    }
    return {
        url: kept.url,
        attachment: { id: String(kept.attachmentId), name: file.name, size: file.size, url: kept.url, embed: !attach },
    };
}

/** Text mentioning an attachment (the mailbox's phrases), with none attached: sent anyway? */
export function confirmAttachments(text, { markdown, attachments, phrases }) {
    if (attachments.some(attachment => !attachment.embed)) {
        return Promise.resolve(true);
    }
    const plain = (markdown ? text : textOf(text)).toLowerCase();
    const phrase = (phrases || []).find(item => item && plain.indexOf(item.toLowerCase()) !== -1);
    if (!phrase) {
        return Promise.resolve(true);
    }
    return confirm({ title: label('attachment_reminder', { phrase: '“' + phrase + '”' }), confirm: label('send_anyway') });
}

/** A composer's files (not those in the text) and those still uploading. */
export function AttachmentList({ attachments, uploading, remove }) {
    const files = attachments.filter(attachment => !attachment.embed);
    return [
        files.length ? html`<ul class="conv-composer__attachments">
            ${files.map(attachment => html`<li class="attachment-loaded" key=${attachment.id}>
                <a href=${attachment.url} target="_blank">${attachment.name}</a>
                <span class="f-muted"> (${size(attachment.size)})</span>
                <button type="button" class="f-button f-button--ghost f-button--icon f-button--small" aria-label=${label('remove') + ': ' + attachment.name} title=${label('remove')} onClick=${() => remove(attachment.id)}><${Icon} name="x" aria-hidden="true" /></button>
            </li>`)}
        </ul>` : null,
        uploading.length ? html`<ul class="conv-composer__uploading">${uploading.map(name => html`<li><${Spinner} /> <span>${name}</span></li>`)}</ul>` : null,
    ];
}

export function markdownToHtml(text) {
    let out = '';
    let paragraph = [];
    let list = '';
    const escape = value => {
        const div = document.createElement('div');
        div.textContent = value;
        return div.innerHTML;
    };
    const inline = line => escape(line).replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>').replace(/\*([^*]+)\*/g, '<em>$1</em>');
    const closeParagraph = () => {
        if (paragraph.length) {
            out += '<p>' + paragraph.map(inline).join('<br>') + '</p>';
            paragraph = [];
        }
    };
    const closeList = () => {
        if (list) {
            out += '</' + list + '>';
            list = '';
        }
    };
    String(text || '').replace(/\r\n?/g, '\n').split('\n').forEach(line => {
        line = line.trim();
        const item = line.match(/^[-*]\s+(.+)$/) || line.match(/^\d+[.)]\s+(.+)$/);
        if (!line) {
            closeParagraph();
            closeList();
        } else if (item) {
            const type = /^[-*]/.test(line) ? 'ul' : 'ol';
            closeParagraph();
            if (list !== type) {
                closeList();
                list = type;
                out += '<' + type + '>';
            }
            out += '<li>' + inline(item[1]) + '</li>';
        } else {
            closeList();
            paragraph.push(line);
        }
    });
    closeParagraph();
    closeList();
    return out;
}

/** Server-sent events from a POST (an AI draft, a reply's translation): each event's data, then the end. JSON answers (refused) come as one. */
async function events(url, body, onEvent, signal) {
    const response = await fetch(url, {
        method: 'POST',
        signal,
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf(),
            'X-Requested-With': 'XMLHttpRequest',
            Accept: 'text/event-stream, application/json',
        },
        body: JSON.stringify(body || {}),
    });
    if ((response.headers.get('Content-Type') || '').indexOf('text/event-stream') === -1) {
        onEvent(await response.json().catch(() => ({})), true);
        return;
    }
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    for (;;) {
        const chunk = await reader.read();
        buffer += decoder.decode(chunk.value || new Uint8Array(), { stream: !chunk.done });
        const parts = buffer.split('\n\n');
        buffer = chunk.done ? '' : parts.pop();
        for (const part of parts) {
            if (part.indexOf('data: ') === 0) {
                onEvent(JSON.parse(part.substring(6)), false);
            }
        }
        if (chunk.done) {
            return;
        }
    }
}

/** Notes kept in this browser while they're written, by conversation, for so many days. */
const NOTES_KEY = 'conversation_notes';
const NOTES_DAYS = 30;

function notes() {
    try {
        return JSON.parse(localStorage.getItem(NOTES_KEY)) || {};
    } catch (error) {
        return {};
    }
}

function keepNotes(all) {
    try {
        localStorage.setItem(NOTES_KEY, JSON.stringify(all));
    } catch (error) {
        // Not kept (private mode).
    }
}

/** The note kept for a conversation ({ note, markdown }), or null. */
function keptNote(conversationId) {
    const kept = notes()[conversationId];
    return kept && kept.note && textOf(kept.note) ? kept : null;
}

function rememberNote(conversationId, text, markdown) {
    const all = notes();
    const expired = Date.now() - NOTES_DAYS * 24 * 60 * 60 * 1000;
    for (const key of Object.keys(all)) {
        if (all[key].time && all[key].time < expired) {
            delete all[key];
        }
    }
    if (text && textOf(text)) {
        all[conversationId] = { note: text, markdown: !!markdown, time: Date.now() };
    } else {
        delete all[conversationId];
    }
    keepNotes(all);
}

function forgetNote(conversationId) {
    const all = notes();
    delete all[conversationId];
    keepNotes(all);
}

/** The rich editor, loaded when a composer first shows (it brings TipTap). */
let editorModule = null;
export function useEditorModule() {
    const [loaded, setLoaded] = useState(editorModule);
    useEffect(() => {
        if (!loaded) {
            import('fruitui/preact-editor').then(module => {
                editorModule = module;
                setLoaded(module);
            });
        }
    }, []);
    return loaded;
}

/** FruitUI's words, in the user's language. */
export const editorMessages = () => ({
    formatting: label('text_formatting'), formattingButton: label('formatting'), bold: label('bold'), italic: label('italic'),
    bulletList: label('bullets'), orderedList: label('numbered_list'), blockquote: label('quote'), linkCommand: label('link'),
    imageCommand: label('image'), clear: label('remove_formatting'), undo: label('undo'), redo: label('redo'),
    linkLabel: label('link_address'), imageLabel: label('image_address'), applyLabel: label('apply'), insertLabel: label('insert'),
    removeLinkLabel: label('remove_link'),
});
const tokenMessages = () => ({
    placeholder: label('email_address'), removeLabel: label('remove_value'), removedMessage: label('removed_value'),
    countMessage: label('count_items'), invalidMessage: label('check_value'), lengthMessage: label('at_most_characters'),
    suggestionsLabel: label('suggestions'), suggestionsCountMessage: label('count_suggestions'), noSuggestions: label('no_suggestions'),
});

const SEND_LABELS = {
    [CLOSED]: ['send_closed', 'note_closed', 'forward_closed'],
    [ACTIVE]: ['send_active', 'note_active', 'forward_active'],
    [PENDING]: ['send_pending', 'note_pending', 'forward_pending'],
};

/** The pane's composer for the open conversation (pane.js gives it a key per conversation). */
export function Composer({ conversation, chat }) {
    const context = useContext(conversation);
    // Reply, Note or Forward pressed before the composer knows the conversation: opened as it starts.
    const asked = useRef(null);
    useLayoutEffect(() => {
        if (context) {
            return undefined;
        }
        const onOpen = event => (asked.current = event.detail.mode);
        window.addEventListener('composer-open', onOpen);
        return () => window.removeEventListener('composer-open', onOpen);
    }, [!context]);
    if (!context) {
        return html`<div class="conv-action-wrapper" aria-busy="true"></div>`;
    }
    return html`<${ComposerFor} conversation=${conversation} context=${context} chat=${chat} asked=${asked.current} />`;
}

/** Calls from elsewhere (pane.js: a draft's Edit and Discard) to the composer showing. */
let shown = null;
export function editDraft(message) {
    shown && shown.editDraft(message);
}
export function discardDraft(message) {
    shown && shown.discard(message.id);
}

function fresh(context, conversation, chat) {
    return {
        mode: chat ? 'reply' : '',
        draftId: null,
        submissionKey: uuid(),
        markdown: !!context.markdown,
        to: context.toDefault,
        toList: '',
        cc: (context.cc || []).join('\n'),
        bcc: '',
        copies: (context.cc || []).length > 0,
        from: context.fromDefault,
        status: context.status,
        assigneeId: context.assigneeId,
        convHistory: '',
        savedReplyId: '',
        attachments: [],
        aiTranslation: null,
        translation: null,
        // The reply template or the AI agent's draft as it went in: not a reply being written until changed (push.js).
        templateText: null,
        templatePending: false,
        editor: 0,
    };
}

function ComposerFor({ conversation, context, chat, asked }) {
    const Editor = useEditorModule()?.Editor;
    const [form, setForm] = useState(() => fresh(context, conversation, chat));
    const formRef = useRef(form);
    const body = useRef('');
    const dirty = useRef(false);
    const saving = useRef(Promise.resolve());
    // While a message is being sent: no draft saved (its field is emptied at once in a chat), not over it.
    const sendingNow = useRef(false);
    const [saved, setSaved] = useState(false);
    const [uploading, setUploading] = useState([]);
    const [busy, setBusy] = useState(false);
    const [translating, setTranslating] = useState(false);
    const [warnings, setWarnings] = useState({ noreply: [], delivery: [] });
    const [plainPaste, setPlainPaste] = useState(() => {
        try {
            return window.localStorage.getItem('editor_plain_text_paste_' + store.me()) === '1';
        } catch (error) {
            return false;
        }
    });
    const root = useRef();
    const reply = useRef();
    const files = useRef();
    const draftCard = useRef(null);
    const initial = useRef('');
    const mode = form.mode;
    const isNote = mode === 'note';
    const isForward = mode === 'forward';
    const hasChannel = context.chat;

    const update = patch => {
        formRef.current = { ...formRef.current, ...(typeof patch === 'function' ? patch(formRef.current) : patch) };
        setForm(formRef.current);
    };

    /** A fresh composer in a mode, its editor drawn anew with the text (remount: false keeps the editor, as after a chat message). */
    const reset = (nextMode, text = '', patch = {}, { remount = true } = {}) => {
        if (remount) {
            initial.current = text;
        }
        body.current = text;
        dirty.current = false;
        const next = { ...fresh(context, conversation, chat), mode: nextMode, editor: formRef.current.editor + (remount ? 1 : 0), ...patch };
        if (nextMode === 'note') {
            // A note keeps the status and the assignee.
            next.markdown = patch.markdown ?? true;
            next.status = conversation.status;
            next.assigneeId = conversation.assigneeId || null;
        }
        formRef.current = next;
        setForm(next);
    };

    /** What the composer wrote, as Message/set and Message/send take it. */
    const written = (kind, text = body.current) => {
        const current = formRef.current;
        const message = {
            kind,
            attachments: current.attachments.map(attachment => ({ id: attachment.id, embed: !!attachment.embed })),
            savedReplyId: current.savedReplyId ? String(current.savedReplyId) : '',
            convHistory: current.convHistory,
            from: current.from || '',
        };
        message[current.markdown ? 'bodyMarkdown' : 'bodyHtml'] = text;
        if (kind !== 'note') {
            message.cc = tokens(current.cc);
            message.bcc = tokens(current.bcc);
            message.to = kind === 'forward' ? tokens(current.toList) : current.to || '';
        }
        if (current.aiTranslation) {
            message.aiTranslation = current.aiTranslation;
        }
        return message;
    };

    /** The draft saved (a reply's or a forward's; a note stays in the browser), one save at a time. */
    const save = force => {
        const current = formRef.current;
        if (current.mode === 'note') {
            rememberNote(conversation.id, body.current, current.markdown);
            dirty.current = false;
            return Promise.resolve();
        }
        if (!['reply', 'forward'].includes(current.mode)) {
            return Promise.resolve();
        }
        // The reply template or the AI agent's draft as it was put in: not the user's draft until they change it.
        if (!force && (current.templatePending || (current.templateText !== null && textOf(body.current) === current.templateText))) {
            dirty.current = false;
            return Promise.resolve();
        }
        saving.current = saving.current.then(async () => {
            const now = formRef.current;
            if (sendingNow.current || !['reply', 'forward'].includes(now.mode) || (!force && !now.draftId && !hasText(body.current, now.markdown) && !now.attachments.length)) {
                return;
            }
            dirty.current = false;
            const message = written(now.mode);
            const call = now.draftId
                ? ['Message/set', { update: { [now.draftId]: (({ kind, ...rest }) => rest)(message) } }, 'set']
                : ['Message/set', { create: { draft: { ...message, conversationId: conversation.id } } }, 'set'];
            try {
                const answer = result(await api([call]), 'set');
                const refused = (answer.notCreated && answer.notCreated.draft) || (answer.notUpdated && answer.notUpdated[now.draftId]);
                if (refused) {
                    toast(refused.description || label('error'), { tone: 'danger' });
                    return;
                }
                if (answer.created && answer.created.draft) {
                    update({ draftId: answer.created.draft.id });
                }
                setSaved(true);
                setTimeout(() => setSaved(false), 4000);
            } catch (error) {
                dirty.current = true;
            }
        });
        return saving.current;
    };

    /** Opens a reply, a note or a forward (the toolbar). A reply being written becomes a note and the other way round. */
    const open = async nextMode => {
        const current = formRef.current;
        if (['reply', 'note'].includes(current.mode) && ['reply', 'note'].includes(nextMode) && current.mode !== nextMode) {
            return convertTo(nextMode);
        }
        if (!['reply', 'note', 'forward'].includes(nextMode)) {
            return;
        }
        // An open composer stays as it is; in the chat view an empty one switches.
        if (current.mode && !(chat && current.mode !== nextMode && !hasText(body.current, current.markdown) && !current.draftId)) {
            return;
        }
        if (nextMode === 'forward') {
            reset('forward', '', { convHistory: 'full' });
            // Saved now, so that the copied files belong to the draft.
            try {
                const answer = result(await api([['Message/set', { create: { draft: { ...written('forward', ''), conversationId: conversation.id, forwardAttachments: true } } }, 'set']]), 'set');
                const made = answer.created && answer.created.draft;
                if (made) {
                    update({ draftId: made.id, attachments: made.attachments || [] });
                }
            } catch (error) {
                // Saved with the first change.
            }
            return;
        }
        reset(nextMode);
        if (nextMode === 'reply') {
            loadTemplate(formRef.current.editor);
        }
    };

    /** The reply template (Saved Replies) in an empty reply. */
    const loadTemplate = generation => {
        if (!context.template) {
            return;
        }
        renderSavedReply(context, conversation, null).then(async reply => {
            if (!reply.id || !reply.text) {
                return;
            }
            await whenEditor(generation);
            if (formRef.current.editor !== generation || formRef.current.mode !== 'reply' || hasText(body.current, formRef.current.markdown)) {
                return;
            }
            update({ templatePending: true });
            setEditor(reply.text, reply.textMarkdown);
            addAttachments(reply.attachments || []);
            // The template alone isn't a reply being written (push.js), nor a draft.
            setTimeout(() => {
                body.current = editorValue();
                dirty.current = false;
                update({ templatePending: false, templateText: textOf(body.current) });
            }, 50);
        }, () => {});
    };

    /** A reply turned into a note or the other way round: its text and files stay; a reply's draft goes, a note becomes one. */
    const convertTo = async nextMode => {
        const current = formRef.current;
        const kept = { markdown: current.markdown, attachments: current.attachments };
        const text = body.current;
        if (current.draftId) {
            await saving.current;
            try {
                await api([['Message/set', { destroy: [current.draftId], keepAttachments: true }, 'set']]);
            } catch (error) {
                // Its files stay with what it becomes either way.
            }
            messages.refresh(conversation.id).catch(() => {});
        }
        if (current.mode === 'note') {
            forgetNote(conversation.id);
        }
        const before = nextMode === 'note' && !hasText(text, kept.markdown) && !kept.attachments.length ? keptNote(conversation.id) : null;
        if (before) {
            // Nothing written yet: the note kept before (a chat's field is always open).
            reset('note', before.note, { markdown: !!before.markdown });
            return;
        }
        reset(nextMode, text, kept);
        if (nextMode === 'note') {
            rememberNote(conversation.id, text, kept.markdown);
        } else {
            dirty.current = true;
            save(false);
        }
    };

    /** A draft in the history continued here. */
    const editDraftNow = message => {
        const draft = message.draft;
        if (!draft) {
            return;
        }
        reset(draft.kind, draft.body, {
            markdown: draft.markdown,
            draftId: message.id,
            from: draft.from,
            to: draft.kind === 'forward' ? context.toDefault : draft.to || context.toDefault,
            toList: draft.kind === 'forward' ? (draft.to || []).join('\n') : '',
            cc: (draft.cc || []).join('\n'),
            bcc: (draft.bcc || []).join('\n'),
            copies: (draft.cc || []).length + (draft.bcc || []).length > 0,
            attachments: draft.attachments || [],
        });
        if (!chat) {
            focusComposer();
        }
    };

    /** The draft being written, or one in the history, discarded. */
    const discardNow = async id => {
        const current = formRef.current;
        const isCurrent = !id || id === current.draftId;
        if (!(await confirm({ title: label('discard_draft'), confirm: label('discard'), tone: 'danger' }))) {
            return;
        }
        const target = id || current.draftId;
        if (isCurrent) {
            dirty.current = false;
            await saving.current;
        }
        if (target) {
            try {
                const answer = result(await api([['Message/set', { destroy: [target] }, 'set']]), 'set');
                const refused = answer.notDestroyed && answer.notDestroyed[target];
                if (refused) {
                    toast(refused.description || label('error'), { tone: 'danger' });
                    return;
                }
            } catch (error) {
                toast(label('error'), { tone: 'danger' });
                return;
            }
            messages.refresh(conversation.id).catch(() => {});
        }
        if (isCurrent) {
            if (current.mode === 'note') {
                forgetNote(conversation.id);
            }
            if (chat) {
                reset('reply', '', {}, { remount: false });
                setEditor('');
            } else {
                reset('');
            }
        }
    };

    // Reached from elsewhere: the toolbar (composer-open), the history's drafts, the AI draft.
    const api_ = useRef({});
    api_.current = { open, editDraft: editDraftNow, discard: discardNow, convertTo };
    useLayoutEffect(() => {
        const handle = { open: m => api_.current.open(m), editDraft: m => api_.current.editDraft(m), discard: id => api_.current.discard(id) };
        shown = handle;
        const onOpen = event => handle.open(((Array.isArray(event.detail) ? event.detail[0] : event.detail) || {}).mode);
        window.addEventListener('composer-open', onOpen);
        // Saved replies (its Saved Replies menu): which one, and its files.
        const onSavedReply = event => {
            const detail = (Array.isArray(event.detail) ? event.detail[0] : event.detail) || {};
            update({ savedReplyId: String(detail.id || '') });
            addAttachments(detail.attachments || []);
        };
        const onAttach = event => addAttachments(((Array.isArray(event.detail) ? event.detail[0] : event.detail) || {}).attachments || []);
        window.addEventListener('composer-saved-reply', onSavedReply);
        window.addEventListener('composer-attach', onAttach);
        // The customer's language set in the sidebar: a translation previewed in the one before is dropped.
        const onLanguage = () => {
            update({ translation: null });
            loadContext(conversation.id, conversation.paneVersion);
        };
        window.addEventListener('customer-language-changed', onLanguage);
        if (asked) {
            handle.open(asked);
            focusComposer();
        }
        return () => {
            if (shown === handle) {
                shown = null;
            }
            window.removeEventListener('composer-open', onOpen);
            window.removeEventListener('composer-saved-reply', onSavedReply);
            window.removeEventListener('composer-attach', onAttach);
            window.removeEventListener('customer-language-changed', onLanguage);
        };
    }, []);

    // On opening, once its messages are there: a draft named in the address (?show_draft=), the user's own unsent chat reply, or a note they were writing.
    // Not over what they're writing already.
    const found = messages.messagesOf(conversation.id);
    const started = useRef(false);
    useEffect(() => {
        if (started.current || !found) {
            return;
        }
        started.current = true;
        const wanted = shownDraft;
        shownDraft = null;
        if (wanted) {
            // As the server has it now: the messages kept here may be of before it was taken back.
            messages.refresh(conversation.id).then(answer => {
                const draft = answer && answer.list.find(message => message.id === wanted && message.draft);
                if (draft) {
                    editDraftNow(draft);
                }
            }, () => {});
            return;
        }
        if (chat ? hasText(body.current, formRef.current.markdown) : formRef.current.mode) {
            return;
        }
        const draft = chat ? found.list.slice().reverse().find(message => message.state === DRAFT && message.draft && message.createdByUserId === store.me()) : null;
        if (draft) {
            editDraftNow(draft);
            return;
        }
        const note = keptNote(conversation.id);
        if (!chat && note) {
            // Notes kept before Markdown are rich text.
            reset('note', note.note, { markdown: !!note.markdown });
        }
    }, [found ? found.version : null]);

    // Drafts saved as the user writes, and when they leave it.
    useEffect(() => {
        const timer = setInterval(() => {
            if (dirty.current) {
                save(false);
            }
        }, DRAFT_MS);
        return () => {
            clearInterval(timer);
            if (dirty.current) {
                save(false);
            }
        };
    }, []);

    // The AI agent's draft for the team, there when the conversation opens.
    useEffect(() => {
        if (context.handoverDraft && draftCard.current) {
            draftCard.current.handover(context.handoverDraft);
        }
    }, []);
    const handoverStarted = () => update({ templatePending: true });
    const handoverDone = () => {
        body.current = editorValue() || body.current;
        dirty.current = false;
        update({ templatePending: false, templateText: textOf(body.current) });
    };

    // The empty field's words follow the mode (the editor stays when it changes).
    const placeholders = {
        reply: context.customerName === '' ? label('reply') : label(chat ? 'message_to' : 'reply_to', { name: context.customerName }),
        note: label('note_for_team'),
        forward: label('add_a_message'),
    };
    const placeholder = placeholders[mode] || placeholders.reply;
    useEffect(() => {
        const host = reply.current;
        if (!host) {
            return;
        }
        host.querySelectorAll('textarea, .tiptap').forEach(element => {
            element.setAttribute(element.tagName === 'TEXTAREA' ? 'placeholder' : 'data-placeholder', placeholder);
            if (element.tagName !== 'TEXTAREA') {
                element.setAttribute('aria-placeholder', placeholder);
            }
        });
    }, [placeholder]);

    // Warnings for the recipients: addresses that don't read replies, and those emails failed to reach.
    const recipients = isNote || !mode ? [] : (isForward ? tokens(form.toList) : [form.to || conversation.customer?.email || '']).concat(tokens(form.cc));
    const allRecipients = recipients.concat(isNote || !mode ? [] : tokens(form.bcc)).filter(Boolean);
    const recipientsKey = allRecipients.join('\n') + '|' + recipients.join('\n');
    useEffect(() => {
        if (!allRecipients.length) {
            setWarnings({ noreply: [], delivery: [] });
            return;
        }
        let stale = false;
        const timer = setTimeout(async () => {
            try {
                const answer = result(await api([['Address/get', { ids: Array.from(new Set(allRecipients)) }, 'a']]), 'a');
                if (!stale) {
                    setWarnings({
                        noreply: answer.list.filter(address => address.isNoreply).map(address => address.id),
                        delivery: answer.list.filter(address => address.deliveryWarning && recipients.includes(address.id)).map(address => address.deliveryWarning),
                    });
                }
            } catch (error) {
                // Sending works without them.
            }
        }, 300);
        return () => {
            stale = true;
            clearTimeout(timer);
        };
    }, [recipientsKey]);

    /** Files to the composer (uploads, a saved reply's, a forward's). */
    const addAttachments = list => {
        const added = list.filter(attachment => attachment && attachment.id).map(attachment => ({
            id: String(attachment.id), name: String(attachment.name || ''), size: Number(attachment.size || 0), url: String(attachment.url || ''), embed: !!attachment.embed,
        }));
        if (added.length) {
            update(current => ({ attachments: current.attachments.concat(added) }));
            dirty.current = true;
        }
    };

    const sendFile = async (file, attach, insert) => {
        // Only images are embedded.
        if (!attach && (file.type || '').indexOf('image/') !== 0) {
            attach = true;
        }
        setUploading(list => list.concat([file.name]));
        try {
            const uploaded = await uploadFile(file, attach);
            if (!uploaded) {
                return;
            }
            if (!attach) {
                embedImage(uploaded.url, file.name, insert);
            }
            if (uploaded.attachment) {
                addAttachments([uploaded.attachment]);
            }
        } finally {
            setUploading(list => {
                const next = list.slice();
                next.splice(next.indexOf(file.name), 1);
                return next;
            });
        }
    };

    /** Text mentioning an attachment, with none attached: sent anyway? */
    const attachmentReminder = text => {
        const current = formRef.current;
        return current.mode === 'note' ? Promise.resolve(true)
            : confirmAttachments(text, { markdown: current.markdown, attachments: current.attachments, phrases: context.attachmentPhrases });
    };

    /** Send (with a status from the send menu), after the uploads and the attachment reminder. */
    const submit = async (status, { asWritten = false, translation = null } = {}) => {
        const current = formRef.current;
        if (uploading.length || busy || !current.mode) {
            return;
        }
        const text = body.current;
        if (!hasText(text, current.markdown)) {
            toast(label('please_enter_message'), { tone: 'danger' });
            return;
        }
        if (!translation && !(await attachmentReminder(text))) {
            return;
        }
        // A reply that goes out translated: its translation first, for a look; sent later with the status chosen now.
        if (current.mode === 'reply' && !asWritten && !translation && context.translation && context.translation.needed) {
            preview(text, status);
            return;
        }
        dirty.current = false;
        sendingNow.current = true;
        await saving.current;
        const kind = current.mode;
        const message = written(kind, translation ? translation.html : text);
        if (translation) {
            delete message.bodyMarkdown;
            message.bodyHtml = translation.html;
            message.aiTranslation = current.markdown ? { markdown: text, language: context.aiLanguage } : { html: text, language: context.aiLanguage };
        }
        Object.assign(message, {
            conversationId: conversation.id,
            // As saved by now (a draft created while saving finished).
            draftId: formRef.current.draftId,
            submissionKey: current.submissionKey,
            status: status ?? current.status,
            assigneeId: current.assigneeId || null,
            folderId: document.body.getAttribute('data-folder_id') || '',
            xEmbed: !!new URLSearchParams(window.location.search).get('x_embed'),
            asWritten: asWritten || !!translation,
        });
        // The message shows at once; the chat's field is ready for the next one right away.
        const item = {
            key: current.submissionKey,
            conversationId: conversation.id,
            text: translation ? translation.html : text,
            markdown: current.markdown && !translation,
            note: kind === 'note',
            chat,
        };
        sending.value = sending.value.concat([item]);
        setBusy(true);
        if (chat) {
            setEditor('');
            body.current = '';
            focusEditor();
        }
        const restore = () => {
            sending.value = sending.value.filter(one => one !== item);
            if (chat) {
                setEditor(text, text);
                body.current = text;
            }
            dirty.current = true;
        };
        let answer;
        try {
            answer = result(await api([['Message/send', { send: { message } }, 'send']]), 'send');
        } catch (error) {
            sendingNow.current = false;
            setBusy(false);
            restore();
            toast(label('error'), { tone: 'danger' });
            return;
        }
        sendingNow.current = false;
        setBusy(false);
        const refused = answer.notSent && answer.notSent.message;
        if (refused) {
            restore();
            // Translated after all (the customer's language known since): its translation shown first.
            if (refused.type === 'translationNeeded') {
                if (context.translation) {
                    context.translation.needed = true;
                }
                preview(text, status);
                return;
            }
            toast(refused.description || label('error'), { tone: 'danger' });
            return;
        }
        const sent = answer.sent.message;
        if (kind === 'note') {
            forgetNote(conversation.id);
        }
        const done = () => {
            sending.value = sending.value.filter(one => one !== item);
        };
        store.refresh([conversation.id]);
        messages.refresh(conversation.id).then(done, done);
        refreshSoon();
        if (chat) {
            reset('reply', '', {}, { remount: false });
            if (!document.activeElement || !document.activeElement.closest('.conv-action-wrapper')) {
                focusEditor();
            }
            return;
        }
        reset('');
        showToast(sent.toast);
        next(sent.nextUrl);
    };

    /** Where the user goes after sending (their preference): this conversation, the next, or the folder. */
    const next = address => {
        const here = urls().conversation.replace(':id', conversation.id);
        const path = new URL(address, window.location.href).pathname;
        if (!address || path === new URL(here, window.location.href).pathname) {
            return;
        }
        const conversationPath = new URL(urls().conversation.replace(':id', '0'), window.location.href).pathname.replace(/0$/, '');
        if (path.indexOf(conversationPath) === 0 && /^\d+$/.test(path.slice(conversationPath.length))) {
            // Beside the folder shown.
            openConversation(path.slice(conversationPath.length));
        } else {
            go(address);
        }
    };

    // Translated replies (App\Ai\ChatTranslation): the translation previewed before it's sent.
    const pendingStatus = useRef(null);
    const preview = async (text, status) => {
        const current = formRef.current;
        pendingStatus.current = status ?? null;
        if (current.translation && current.translation.html && !current.translation.error && current.translation.source === text) {
            return sendPreview();
        }
        if (translating) {
            return;
        }
        setTranslating(true);
        update({ translation: null });
        const request = { savedReplyId: current.savedReplyId ? String(current.savedReplyId) : '' };
        request[current.markdown ? 'markdown' : 'html'] = text;
        // A quick translation (made on the server) first: shown while the AI translates, sent only when it can't.
        let quick = null;
        try {
            await events(urls().reply_translation.replace(':id', conversation.id), request, (data, answered) => {
                if (data.quick !== undefined) {
                    quick = data.quick;
                    update({ translation: { source: text, html: '', quick, error: '', streaming: true } });
                } else if (data.translation !== undefined && !data.status) {
                    update({ translation: { source: text, html: data.translation, quick, error: '', streaming: true } });
                } else if (data.status === 'ready') {
                    update({ translation: { source: text, html: data.html, error: '' } });
                } else if (data.status === 'error') {
                    if (answered) {
                        toast(data.msg || label('error'), { tone: 'danger' });
                    } else {
                        update({ translation: { source: text, html: '', quick, error: data.msg || label('error') } });
                    }
                } else if (data.status === 'same' || data.status === 'off') {
                    // In the customer's language already, or no longer translated: sent as it is.
                    if (data.status === 'off' && context.translation) {
                        context.translation.needed = false;
                    }
                    update({ translation: null });
                    setTimeout(() => submit(pendingStatus.current, { asWritten: true }));
                }
            });
        } catch (error) {
            toast(label('error'), { tone: 'danger' });
        }
        setTranslating(false);
    };

    const sendPreview = () => {
        const current = formRef.current;
        const text = body.current;
        if (!current.translation || current.translation.source !== text) {
            return preview(text, pendingStatus.current);
        }
        const translation = current.translation;
        update({ translation: null });
        return submit(pendingStatus.current, { translation });
    };

    // An AI draft goes in a reply: its Markdown as written in a Markdown reply, else its HTML; with its translation. Done when the editor has it.
    const insertDraft = async draft => {
        // Translated on send: what the agent reads is what they write, and the draft as written its translation, not made again.
        const translated = !!(context.translation && context.translation.needed && draft.translation);
        const source = translated ? draft.translation : draft.draft;
        const patch = { aiTranslation: !translated && draft.translation ? { markdown: draft.translation, language: draft.translation_language || context.aiLanguage } : null };
        if (formRef.current.mode !== 'reply') {
            reset('reply', '', patch);
        } else {
            update(patch);
        }
        await whenEditor(formRef.current.editor);
        setEditor(markdownToHtml(source), source);
        await new Promise(resolve => setTimeout(resolve, 50));
        body.current = editorValue();
        if (translated) {
            update({ translation: { source: body.current, html: markdownToHtml(draft.draft), error: '' } });
        }
    };

    // The editor's text as it changes: dirty for the next save; a note kept in the browser.
    const noteTimer = useRef(null);
    const changed = event => {
        if (event.target !== field()) {
            return;
        }
        body.current = event.target.value;
        dirty.current = true;
        if (formRef.current.mode === 'note') {
            clearTimeout(noteTimer.current);
            noteTimer.current = setTimeout(() => rememberNote(conversation.id, body.current, formRef.current.markdown), 500);
        }
        // Changed since it was translated: the preview goes.
        const translation = formRef.current.translation;
        if (translation && !translation.streaming && translation.source !== body.current && !translating) {
            update({ translation: null });
        }
    };
    const blurred = event => {
        if (event.target === field() && dirty.current) {
            save(false);
        }
    };
    // The send keys (App\Misc\KeyboardShortcuts): Cmd/Ctrl+Enter, before the editor takes it for a line break.
    const keydown = event => {
        if (chat || !event.target.closest || !event.target.closest('.f-editor')) {
            return;
        }
        if (sends(event, 'message')) {
            event.preventDefault();
            event.stopPropagation();
            submit();
        }
    };
    // Pasted or dropped images: in the text, or attached when the channel's replies have no images (no insert).
    const embed = event => {
        event.stopPropagation();
        for (const file of event.detail.files) {
            sendFile(file, !event.detail.insert, event.detail.insert);
        }
    };
    useEffect(() => {
        const element = root.current;
        element.addEventListener('fruit-editor-upload', embed);
        element.addEventListener('keydown', keydown, true);
        return () => {
            element.removeEventListener('fruit-editor-upload', embed);
            element.removeEventListener('keydown', keydown, true);
        };
    });

    const unavailable = context.chatUnavailable;
    const showForm = mode && (mode !== 'reply' || !unavailable);
    const kindIndex = isNote ? 1 : isForward ? 2 : 0;
    const sendStatuses = unavailable ? [CLOSED] : [CLOSED, ACTIVE, PENDING];
    const sendLabel = isNote ? label('add_note') : isForward ? label('forward') : chat ? label('send') : (SEND_LABELS[form.status] ? label(SEND_LABELS[form.status][0]) : label('send_reply'));
    const formats = isNote ? null : context.formats;
    const editorKey = [form.editor, chat ? 'inline' : 'stacked', form.markdown ? 'markdown' : 'rich', formats === null ? 'all' : formats.join('-') || 'plain'].join('/');
    const lastNote = lastNoteByOther(conversation);
    const enter = (appConfig().editor_enter || {})[chat ? 'chat' : 'message'] || (chat ? 'submit' : 'newline');

    const draftPanel = context.aiDrafts
        ? html`<${AiDraft} control=${draftCard} conversation=${conversation} context=${context} chat=${chat} mode=${mode} insert=${insertDraft} editorHost=${reply} handoverStarted=${handoverStarted} handoverDone=${handoverDone} />`
        : null;

    const extras = [
        html`<span class="editor-attach"><button type="button" class="f-button f-button--ghost f-button--icon" aria-label=${label('upload_attachments')} title=${label('upload_attachments')} onClick=${() => files.current.click()}><${Icon} name="paperclip" aria-hidden="true" /></button>
            <input type="file" multiple hidden ref=${files} onChange=${event => {
                for (const file of event.target.files) {
                    sendFile(file, true);
                }
                event.target.value = '';
            }} /></span>`,
        html`<${Pickers} context=${context} conversation=${conversation} inline=${chat} body=${body} markdown=${form.markdown} />`,
    ];
    if (chat) {
        if (context.aiDrafts) {
            // Waits while the AI agent is asking the customer (aria-disabled: its tooltip still shows).
            const asking = context.aiAgentAsking;
            extras.push(html`<button type="button" class="f-button f-button--ghost f-button--icon ai-draft-action" onClick=${() => !asking && draftCard.current && draftCard.current.request()}
                aria-label=${label('draft_with_ai')} title=${asking ? label('ai_agent_asking') : label('draft_with_ai')} aria-disabled=${asking ? 'true' : undefined}><${Icon} name="sparkles" aria-hidden="true" /></button>`);
        }
        extras.push(html`<button type="submit" class="f-button f-button--primary f-button--icon f-composer__send" aria-label=${label('send')} title=${label('send')} aria-busy=${busy ? 'true' : undefined}><${Icon} name="send" aria-hidden="true" /></button>`);
    } else {
        if (formats === null || formats.length) {
            extras.push(html`<button type="button" class="f-button f-button--ghost f-button--icon" aria-pressed=${plainPaste ? 'true' : 'false'} aria-label=${label('paste_plain')} title=${label('paste_plain')} onClick=${() => {
                const on = !plainPaste;
                setPlainPaste(on);
                try {
                    on ? window.localStorage.setItem('editor_plain_text_paste_' + store.me(), '1') : window.localStorage.removeItem('editor_plain_text_paste_' + store.me());
                } catch (error) {
                    // Kept for this page only.
                }
            }}><${Icon} name="clipboard" aria-hidden="true" /></button>`);
        }
        extras.push(html`<span class="f-toolbar__spacer draft-saved"><span role="status">${saved ? label('saved') : ''}</span></span>`);
        extras.push(html`<span class="composer-draft-actions">
            ${!isNote ? html`<button type="button" class="f-button f-button--ghost f-button--icon note-btn-save-draft" aria-label=${label('save_draft')} title=${label('save_draft')} onClick=${() => save(true)}><${Icon} name="check" aria-hidden="true" /></button>` : null}
            <button type="button" class="f-button f-button--ghost f-button--icon note-btn-discard" aria-label=${label('discard')} title=${label('discard')} onClick=${() => discardNow(null)}><${Icon} name="trash-2" aria-hidden="true" /></button>
        </span>`);
    }

    return html`<div ref=${root} class=${'conv-action-wrapper' + (chat ? ' conv-composer-docked' : '')} data-mode=${mode}>
        <${TypingLine} conversation=${conversation} />
        ${unavailable ? html`<${Alert} tone="warning">${unavailable}<//>${!isNote ? html`<${Button} onClick=${() => (mode ? convertTo('note') : open('note'))}>${label('add_note')}<//>` : null}` : null}
        ${showForm ? html`<div class=${'conv-block conv-reply-block conv-action-block' + (isNote ? ' conv-note-block' : isForward ? ' conv-forward-block' : '')}>
            <${ComposerForm}
                placement=${chat ? 'bottom' : 'top'}
                class="form-reply conv-composer"
                aria-label=${isNote ? label('note') : isForward ? label('forward') : label('reply')}
                onSubmit=${event => {
                    event.preventDefault();
                    submit();
                }}
            >
                ${chat ? draftPanel : null}
                ${!isNote && !(chat && hasChannel) ? html`<${Recipients} context=${context} conversation=${conversation} form=${form} update=${update} dirty=${dirty} isForward=${isForward} hasChannel=${hasChannel} warnings=${warnings} />` : null}
                ${mode === 'reply' && lastNote ? html`<${Alert} tone="warning" class="alert-switch-to-note">${switchToNote(lastNote, () => convertTo('note'))}<//>` : null}
                ${mode === 'reply' && context.translation ? html`<${TranslationPreview} translation=${form.translation} busy=${translating} context=${context}
                    retry=${() => preview(body.current, pendingStatus.current)}
                    asWritten=${() => {
                        update({ translation: null });
                        submit(pendingStatus.current, { asWritten: true });
                    }}
                    edit=${() => {
                        update({ translation: null });
                        focusEditor();
                    }}
                    send=${sendPreview}
                    sendQuick=${() => {
                        const translation = formRef.current.translation;
                        update({ translation: null });
                        submit(pendingStatus.current, { translation: { html: translation.quick } });
                    }} />` : null}
                <${AttachmentList} attachments=${form.attachments} uploading=${uploading} remove=${id => {
                    update(current => ({ attachments: current.attachments.filter(one => one.id !== id) }));
                    dirty.current = true;
                }} />
                <div class="conv-reply-body" ref=${reply} key=${editorKey} data-editor=${form.editor} aria-busy=${!Editor ? 'true' : undefined}
                    data-template-text=${form.templateText ?? undefined} data-template-pending=${form.templatePending ? '' : undefined}>
                    ${Editor ? html`<${Editor}
                        id="body"
                        value=${initial.current}
                        formats=${formats}
                        mode=${form.markdown ? 'markdown' : 'rich'}
                        layout=${chat ? 'inline' : 'stacked'}
                        enter=${enter}
                        paste=${formats && !formats.length ? 'plain' : plainPaste ? 'plain' : 'rich'}
                        rows=${chat ? undefined : 8}
                        aria-label=${label('message')}
                        aria-describedby=${chat ? 'body-help' : undefined}
                        placeholder=${placeholder}
                        messages=${editorMessages()}
                        extras=${extras}
                        onInput=${changed}
                        onChange=${blurred}
                    />` : null}
                </div>
                ${chat ? html`<p class="f-sr-only" id="body-help">${label('enter_to_send')}</p>` : null}
                ${!chat ? html`<${Footer} context=${context} form=${form} update=${update} isNote=${isNote} isForward=${isForward} hasChannel=${hasChannel}
                    sendLabel=${sendLabel} sendStatuses=${sendStatuses} kindIndex=${kindIndex} busy=${busy} submit=${submit} />` : null}
            <//>
        </div>` : null}
        ${!chat ? draftPanel : null}
    </div>`;
}

/** The addresses written in a token field, one per line. */
export function tokens(value) {
    return String(value || '').split('\n').map(item => item.trim()).filter(Boolean);
}

/** The last entry, when it's a note by someone else: a reply may be meant for them. */
function lastNoteByOther(conversation) {
    const found = messages.messagesOf(conversation.id);
    const last = found && found.list.length ? found.list[found.list.length - 1] : null;
    if (!last || last.type !== NOTE || !last.createdByUserId || last.createdByUserId === store.me()) {
        return null;
    }
    return (last.author && last.author.name) || null;
}

function switchToNote(name, onSwitch) {
    const text = label('switch_to_note', { user_name: name });
    const [before, rest = ''] = text.split('%switch_start%');
    const [link, after = ''] = rest.split('%switch_end%');
    return [before, html`<a href="#" class="switch-to-note" onClick=${event => {
        event.preventDefault();
        onSwitch();
    }}>${link}</a>`, after];
}

/** A toast for what was sent, with its Undo while there's time. */
export function showToast(answer) {
    if (!answer) {
        return;
    }
    const undoable = answer.undoId && Date.parse(answer.undoUntil) > Date.now();
    toast(answer.text, undoable ? {
        tone: 'success',
        action: {
            label: label('undo'),
            // Taken back (Message/undo), then its conversation's page with the draft open.
            run: async () => {
                try {
                    window.location.href = result(await api([['Message/undo', { id: answer.undoId }, 'u']]), 'u').url;
                } catch (error) {
                    toast(error.description || label('error_occurred'), { tone: 'danger' });
                }
            },
        },
    } : { tone: 'success' });
}

const SENT_KEY = 'tallport:sent';

/** The toast for what was sent, on the next page (loaded in full): its Undo too while there's time. */
export function showToastNext(answer) {
    try {
        window.sessionStorage.setItem(SENT_KEY, JSON.stringify(answer));
    } catch (error) {
        // Not said.
    }
}

/** What the page before sent (showToastNext()), said here. */
export function showSentBefore() {
    let answer = null;
    try {
        answer = JSON.parse(window.sessionStorage.getItem(SENT_KEY) || 'null');
        window.sessionStorage.removeItem(SENT_KEY);
    } catch (error) {
        answer = null;
    }
    if (answer) {
        setTimeout(() => showToast(answer));
    }
}

/** Who is writing a reply here, right above the composer, so two people don't answer at once. */
function TypingLine({ conversation }) {
    const viewers = (store.presence.value[conversation.id] || []).filter(viewer => viewer.userId !== store.me() && viewer.replying);
    const writer = viewers[0];
    const name = writer ? ((store.users.value[writer.userId] || {}).name || writer.firstName || '') : '';
    return html`<${Typing} class="conv-typing">${writer ? label('writing_reply', { user: name }) : null}<//>`;
}

/** Mail-style recipient rows: From, To, and Cc and Bcc on demand; warnings below. */
function Recipients({ context, conversation, form, update, dirty, isForward, hasChannel, warnings }) {
    const set = patch => {
        update(patch);
        dirty.current = true;
    };
    return html`<div class="conv-composer__recipients">
        ${context.from.length ? html`<${Field} label=${label('from')} for="from_alias" layout="inline" class="conv-from-alias">
            <${Select} id="from_alias" value=${form.from} onChange=${event => set({ from: event.target.value })}>
                ${context.from.map(alias => html`<option value=${alias.email}>${alias.name}</option>`)}
            <//>
        <//>` : null}
        <${Field} label=${label('to')} for=${isForward ? 'to_email' : 'to'} layout="inline" class="conv-recipient conv-recipient-to">
            ${isForward
                ? html`<${AddressField} key=${'to-' + form.editor} id="to_email" value=${form.toList} onChange=${value => set({ toList: value })} />`
                : context.to.length > 1
                    ? html`<${Select} id="to" value=${form.to} onChange=${event => set({ to: event.target.value })}>
                        ${context.to.map(customer => html`<option value=${customer.email}>${customer.name}</option>`)}
                    <//>`
                    : html`<${TokenField} key=${'to-' + context.toLabel} id="to" readOnly value=${context.toLabel} messages=${tokenMessages()} />`}
            ${!hasChannel && !form.copies ? html`<${Button} variant="ghost" size="small" id="toggle-cc" aria-controls="cc-row bcc-row" aria-expanded="false" onClick=${() => {
                update({ copies: true });
                setTimeout(() => document.querySelector('#cc-row input')?.focus());
            }}>${label('cc')}/${label('bcc')}<//>` : null}
        <//>
        ${!hasChannel && form.copies ? html`<${Field} label=${label('cc')} for="cc" layout="inline" class="conv-recipient field-cc" id="cc-row">
            <${AddressField} key=${'cc-' + form.editor} id="cc" value=${form.cc} onChange=${value => set({ cc: value })} />
        <//>
        <${Field} label=${label('bcc')} for="bcc" layout="inline" class="conv-recipient field-cc" id="bcc-row">
            <${AddressField} key=${'bcc-' + form.editor} id="bcc" value=${form.bcc} onChange=${value => set({ bcc: value })} />
        <//>` : null}
        ${warnings.noreply.map(email => html`<${Alert} tone="warning" class="noreply-alert">${noreplyText(email)}<//>`)}
        ${warnings.delivery.map(text => html`<${Alert} tone="warning" class="delivery-problem-alert">${text}<//>`)}
    </div>`;
}

export function noreplyText(email) {
    const [before, after = ''] = label('noreply').split(':email');
    return [before, html`<strong>${email}</strong>`, after];
}

/** Addresses as tokens, customers suggested as the user types (Address/query). */
export function AddressField({ id, value, onChange }) {
    const [options, setOptions] = useState([]);
    const timer = useRef(null);
    const asked = useRef(0);
    const suggest = event => {
        const query = (event.detail && event.detail.query) || '';
        clearTimeout(timer.current);
        timer.current = setTimeout(async () => {
            const call = ++asked.current;
            if (query.length < 2) {
                setOptions([]);
                return;
            }
            try {
                const responses = await api([
                    ['Address/query', { filter: { text: query } }, 'q'],
                    ['Address/get', { '#ids': { resultOf: 'q', name: 'Address/query', path: '/ids' }, properties: ['name'] }, 'g'],
                ]);
                if (call === asked.current) {
                    setOptions(result(responses, 'g').list);
                }
            } catch (error) {
                // No suggestions.
            }
        }, 200);
    };
    return html`<${TokenField}
        id=${id}
        value=${value}
        search="server"
        messages=${tokenMessages()}
        options=${options.map(option => html`<option key=${option.id} value=${option.id}>${option.name || option.id}</option>`)}
        onInput=${event => onChange(event.target.value)}
        onfruit-suggest=${suggest}
    />`;
}

/** The status and assignee a reply leaves, and Send with its menu (other statuses, how much history the email quotes). */
export function Footer({ context, form, update, isNote, isForward, hasChannel, sendLabel, sendStatuses, kindIndex, busy, submit }) {
    const history = !hasChannel && !isNote && context.history.length > 0;
    const exclude = isForward ? ['global', 'none'] : [];
    return html`<div id="editor_bottom_toolbar" class="f-composer__footer conv-composer__footer">
        <div class="conv-composer__options">
            <label class="conv-composer__field"><span class="editor-btm-text">${label('status')}</span>
                <select name="status" class="f-input" value=${String(form.status)} onChange=${event => update({ status: Number(event.target.value) })}>
                    ${context.statuses.map(status => html`<option value=${String(status.id)}>${status.name}</option>`)}
                </select>
            </label>
            <label class="conv-composer__field"><span class="editor-btm-text">${label('assign_to')}</span>
                <select name="user_id" class="f-input" value=${form.assigneeId || '-1'} onChange=${event => update({ assigneeId: event.target.value === '-1' ? null : event.target.value })}>
                    <option value="-1">${label('anyone')}</option>
                    <option value=${store.me()}>${label('me')}</option>
                    ${context.assignees.map(user => html`<option value=${user.id}>${user.name}</option>`)}
                </select>
            </label>
        </div>
        <div class="f-button-group btn-group-send">
            <button type="submit" class="f-button f-button--primary btn-reply-submit" aria-busy=${busy ? 'true' : undefined}>${sendLabel}</button>
            <${Menu} title=${label('more_send_options')} class="dropdown-send-status"
                trigger=${html`<span class="f-menu__chevron" aria-hidden="true"></span>`}
                triggerProps=${{ class: 'f-button--primary f-button--icon', 'aria-label': label('more_send_options') }}>
                ${sendStatuses.map(status => html`<${MenuItem} data-send-status=${status} onClick=${() => submit(status)}>${label(SEND_LABELS[status][kindIndex])}<//>`)}
                ${history ? [
                    html`<${MenuSeparator} />`,
                    html`<${MenuGroup} label=${label('conversation_history')} class="conv-history">
                        ${context.history.filter(item => !exclude.includes(item.code)).map(item => html`<${MenuRadio} checked=${(form.convHistory || 'global') === item.code} onClick=${() => update({ convHistory: item.code })}>${item.name}<//>`)}
                    <//>`,
                ] : null}
            <//>
        </div>
    </div>`;
}

/**
 * A saved reply as it goes in a reply (id; null: the mailbox's default), its variables filled in for
 * the conversation (SavedReply/render): { id, text, textMarkdown, attachments }.
 */
async function renderSavedReply(context, conversation, id) {
    const answers = await api([['SavedReply/render', {
        mailboxId: String(context.mailboxId), id: id === null ? null : String(id), conversationId: conversation && conversation.id ? String(conversation.id) : null,
    }, 'r']]);
    return result(answers, 'r');
}

/** Saved replies and knowledge base articles, each a searchable list in a floating panel. */
export function Pickers({ context, conversation, inline, body, markdown }) {
    return html`<${Picker}
            class="saved-replies-picker"
            icon="message-square-text"
            title=${label('saved_replies')}
            inline=${inline}
            items=${context.savedReplies.map(item => ({ ...item, search: (item.path + ' ' + item.name).toLowerCase() }))}
            empty=${label('no_saved_replies')}
            render=${(item, query) => [query && item.path ? html`<span class="f-muted">${item.path} › </span>` : null, item.name]}
            pick=${item => renderSavedReply(context, conversation, item.id).then(reply => {
                insertEditor(reply.text || '', reply.textMarkdown);
                window.dispatchEvent(new CustomEvent('composer-saved-reply', { detail: { id: reply.id, attachments: reply.attachments || [] } }));
            }, error => toast(error.description || label('error'), { tone: 'danger' }))}
            footer=${context.canSaveReplies ? close => html`<${SaveAsReply} context=${context} body=${body} markdown=${markdown} close=${close} />` : null}
        />${context.articles.length ? html`<${Picker}
            class="kb-picker"
            icon="book-open"
            title=${label('knowledge_base')}
            inline=${inline}
            items=${context.articles.map(item => ({ ...item, name: item.title, depth: 0, search: ((item.category || '') + ' ' + item.title).toLowerCase() }))}
            categories=${true}
            render=${item => item.title}
            pick=${item => api([['KbArticle/get', { ids: [String(item.id)], properties: ['body', 'bodyMarkdown'] }, 'a']]).then(answers => {
                const article = result(answers, 'a').list[0];
                if (!article) {
                    throw new Error('notFound');
                }
                insertEditor(article.body || '', article.bodyMarkdown);
            }).catch(() => window.Tallport.toast(label('error'), 'danger'))}
        />` : null}`;
}

function Picker({ class: extra, icon, title, inline, items, empty = null, render, pick, footer = null, categories = false }) {
    const [query, setQuery] = useState('');
    const panel = useRef(null);
    const close = () => {
        if (panel.current) {
            panel.current.open = false;
        }
    };
    const q = query.trim().toLowerCase();
    const rows = [];
    let category = false;
    for (const item of items) {
        if (categories && item.category !== category) {
            category = item.category;
            if (category && !q) {
                rows.push(html`<li class="editor-picker__category">${category}</li>`);
            }
        }
        if (!categories && item.category) {
            if (!q) {
                rows.push(html`<li class="editor-picker__category" style=${'padding-inline-start: ' + (8 + item.depth * 14) + 'px'}>${item.name}</li>`);
            }
            continue;
        }
        if (q && item.search.indexOf(q) === -1) {
            continue;
        }
        rows.push(html`<li><button type="button" class="editor-picker__item" style=${'--picker-depth: ' + (item.depth || 0)} onClick=${() => {
            pick(item);
            close();
        }}>${render(item, q)}</button></li>`);
    }
    return html`<${FloatingDisclosure}
        class=${'editor-picker ' + extra}
        placement=${inline ? 'above' : 'below'}
        trigger=${html`<${Icon} name=${icon} aria-hidden="true" />`}
        triggerProps=${{ class: 'f-button f-button--ghost f-button--icon', 'aria-label': title, title }}
        onToggle=${event => {
            panel.current = event.target;
            if (event.target.open) {
                setQuery('');
                setTimeout(() => event.target.querySelector('input[type=search]')?.focus());
            }
        }}
    >
        <${Search} label=${label('search')} placeholder=${label('search') + '…'} value=${query} onInput=${event => setQuery(event.target.value)} />
        <ul class="editor-picker__list">${rows}</ul>
        ${!items.length && empty ? html`<p class="f-help editor-picker__empty">${empty}</p>` : null}
        ${footer ? footer(close) : null}
    <//>`;
}

/** The current reply as a new saved reply. */
function SaveAsReply({ context, body, markdown, close }) {
    const [name, setName] = useState('');
    const save = () => {
        if (!name.trim()) {
            return;
        }
        const reply = { name, [markdown ? 'textMarkdown' : 'text']: body.current };
        api([['SavedReply/set', { mailboxId: String(context.mailboxId), create: { reply } }, 's']]).then(answers => {
            const refused = result(answers, 's').notCreated;
            if (refused && refused.reply) {
                toast(refused.reply.description || label('error'), { tone: 'danger' });
                return;
            }
            toast(label('saved'), { tone: 'success' });
            setName('');
            close();
        }, error => toast(error.description || label('error'), { tone: 'danger' }));
    };
    return html`<div class="f-input-group editor-picker__save">
        <input type="text" class="f-input" maxlength="75" value=${name} placeholder=${label('name')} aria-label=${label('save_as_saved_reply')}
            onInput=${event => setName(event.target.value)}
            onKeyDown=${event => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    save();
                }
            }} />
        <button type="button" class="f-button f-button--primary" onClick=${save}>${label('save')}</button>
    </div>`;
}

/**
 * A translated conversation's reply: its translation before it's sent, in the customer's language. A quick
 * translation (made on the server, App\Ai\QuickTranslation) shows while the AI translates, and can be sent when the AI can't.
 */
function TranslationPreview({ translation, busy, context, retry, asWritten, edit, send, sendQuick }) {
    const quick = translation && translation.quick;
    const name = (context.translation && context.translation.name) || '';
    const quickText = quick ? html`<p class="conv-translation-preview__label">${label('quick_translation_into', { language: name })}</p>
        <${More} showLabel=${label('show_more')} hideLabel=${label('show_less')}><div class="conv-translation-preview__text f-prose" dir="auto" dangerouslySetInnerHTML=${{ __html: quick }}></div><//>` : null;
    return html`<div class="conv-chat-translation" aria-live="polite">
        ${busy && !(translation && (translation.html || quick)) ? html`<p class="f-help conv-translation-busy"><${Spinner} /> ${label('translating')}</p>` : null}
        ${translation && translation.streaming && !quick ? html`<div class="conv-translation-preview__text f-prose" dir="auto" aria-hidden="true" dangerouslySetInnerHTML=${{ __html: translation.html }}></div>` : null}
        ${translation && translation.streaming && quick ? html`<section class="conv-translation-preview conv-translation-preview--quick" aria-label=${label('translation')}>
            ${quickText}
            <p class="f-help conv-translation-busy"><${Spinner} /> ${label('improving_translation')}</p>
        </section>` : null}
        ${translation && !translation.streaming && translation.error ? html`<${Alert} tone="warning" class="conv-translation-preview"
            actions=${html`<${Button} size="small" onClick=${retry}>${label('retry')}<//><${Button} size="small" variant=${quick ? 'default' : 'primary'} onClick=${asWritten}>${label('send_as_written')}<//>${quick ? html`<${Button} size="small" variant="primary" onClick=${sendQuick}>${label('send_quick_translation')}<//>` : null}`}>
            ${label('translation_failed', { error: translation.error })}
            ${quickText}
        <//>` : null}
        ${translation && !translation.streaming && !translation.error && translation.html ? html`<section class="conv-translation-preview conv-translation-preview--ready" aria-label=${label('translation')}>
            <p class="conv-translation-preview__label">${label('will_be_sent_in', { language: (context.translation && context.translation.name) || '' })}</p>
            <${More} showLabel=${label('show_more')} hideLabel=${label('show_less')}><div class="conv-translation-preview__text f-prose" dir="auto" dangerouslySetInnerHTML=${{ __html: translation.html }}></div><//>
            <div class="conv-translation-preview__actions">
                <${Button} size="small" variant="ghost" onClick=${edit}>${label('edit')}<//>
                <${Button} size="small" variant="ghost" onClick=${asWritten}>${label('send_as_written')}<//>
                <${Button} size="small" variant="primary" onClick=${send}>${label('send_translation')}<//>
            </div>
        </section>` : null}
    </div>`;
}

/** A language's name in the page's language ("English"), else its code. */
function languageName(code) {
    try {
        const name = new Intl.DisplayNames([document.documentElement.lang || 'en'], { type: 'language', languageDisplay: 'standard' }).of(code) || code;
        return name.charAt(0).toUpperCase() + name.slice(1);
    } catch (error) {
        return code;
    }
}

const STEPS = { documentation: 'ai_documentation', customer_context: 'ai_customer_context', thinking: 'ai_thinking' };
const CONFIDENCE = { low: 'low_confidence', medium: 'medium_confidence', high: 'high_confidence' };

/**
 * AI Assistant: a reply draft (App\Ai\Drafts), asked for by Draft with AI (the toolbar's, or the chat field's), written into the card as
 * the AI writes it (AiDraftsController::store()), then put into the reply. In a chat it's written straight into the field (locked
 * meanwhile) and the card above it keeps its details. The AI agent's draft for the team is there when the conversation opens.
 */
function AiDraft({ control, conversation, context, chat, mode, insert, editorHost, handoverStarted, handoverDone }) {
    const [state, setState] = useState({ active: false, drafting: false, status: '', failed: false, detail: '', html: '', draft: null });
    const stateRef = useRef(state);
    const set = patch => {
        stateRef.current = { ...stateRef.current, ...patch };
        setState(stateRef.current);
    };
    const step = useRef({ token: 0 });
    const before = useRef({ text: '', written: false });
    const startStep = name => {
        const token = ++step.current.token;
        const started = Date.now();
        const show = () => {
            if (token !== step.current.token || !stateRef.current.drafting) {
                clearInterval(timer);
                return;
            }
            const seconds = Math.floor((Date.now() - started) / 1000);
            set({ status: label(STEPS[name]) + (seconds ? ' ' + seconds + ' s' : '') });
        };
        const timer = setInterval(show, 1000);
        show();
    };
    const stopStep = () => {
        step.current.token++;
    };
    // The chat field (the editor and its buttons) while the draft is written into it.
    const lock = on => {
        const host = editorHost.current;
        if (host) {
            host.inert = on;
            on ? host.setAttribute('aria-busy', 'true') : host.removeAttribute('aria-busy');
        }
        document.querySelectorAll('.ai-draft-action').forEach(button => window.Tallport.busy(button, on));
        if (!on) {
            focusEditor(true);
        }
    };
    const fail = (message, detail) => {
        stopStep();
        if (chat) {
            // What was in the field before goes back.
            if (before.current.written) {
                setEditor(before.current.text);
            }
            set({ drafting: false, status: '', failed: false, detail: '', html: '', draft: null, active: false });
            lock(false);
            toast(message || label('ai_failed'), { tone: 'danger' });
            return;
        }
        set({ drafting: false, status: message || label('ai_failed'), failed: true, detail: detail || '', html: '', draft: null });
    };
    const show = data => {
        stopStep();
        set({ drafting: false, status: '', failed: false, detail: '', draft: data, html: markdownToHtml(data.draft), active: true });
        return chat ? insert(data) : Promise.resolve();
    };
    const request = async () => {
        if (stateRef.current.drafting) {
            return;
        }
        set({ drafting: true, active: !chat, status: label('drafting'), failed: false, detail: '', html: '', draft: null });
        if (chat) {
            before.current = { text: editorValue(), written: false };
            lock(true);
        } else if (mode !== 'reply') {
            window.dispatchEvent(new CustomEvent('composer-open', { detail: { mode: 'reply' } }));
        }
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 285000);
        let finished = false;
        try {
            await events(urls().ai_draft.replace(':id', conversation.id), {}, (data, answered) => {
                if (answered) {
                    finished = true;
                    fail(data.msg);
                } else if (data.step && STEPS[data.step]) {
                    startStep(data.step);
                } else if (data.status === 'success') {
                    finished = true;
                    if (!String(data.draft || '').trim()) {
                        fail((data.staff_notes || []).join('\n'));
                        return;
                    }
                    const shownDraft = show(data);
                    if (chat) {
                        shownDraft.finally(() => lock(false));
                    }
                } else if (data.status === 'error') {
                    finished = true;
                    fail(data.msg, data.detail);
                } else if (typeof data.draft === 'string') {
                    stopStep();
                    set({ status: label('drafting'), html: markdownToHtml(data.draft) });
                    // Translated on send: its translation, once it's being written.
                    const written = context.translation && context.translation.needed ? data.translation : data.draft;
                    if (chat && typeof written === 'string') {
                        before.current.written = true;
                        setEditor(markdownToHtml(written), written);
                    }
                }
            }, controller.signal);
        } catch (error) {
            // Below.
        }
        clearTimeout(timer);
        if (!finished && !stateRef.current.draft) {
            fail();
        }
    };
    const handover = data => {
        if (!chat) {
            set({ active: true });
            window.dispatchEvent(new CustomEvent('composer-open', { detail: { mode: 'reply' } }));
            show(data);
            return;
        }
        // While it goes in, the editor's changes aren't the agent's.
        handoverStarted();
        show(data).finally(() => setTimeout(handoverDone, 100));
    };
    const close = () => {
        stopStep();
        set({ active: false, drafting: false, status: '', failed: false, detail: '', html: '', draft: null });
    };
    control.current = { request, handover };
    useEffect(() => {
        const onRequest = () => request();
        window.addEventListener('ai-draft-request', onRequest);
        // In a chat, the card goes once the field is emptied (sent or discarded).
        const onSet = event => {
            if (chat && event.detail && event.detail.target === 'body' && !event.detail.html && !stateRef.current.drafting) {
                close();
            }
        };
        window.addEventListener('fruit-editor-set', onSet);
        return () => {
            window.removeEventListener('ai-draft-request', onRequest);
            window.removeEventListener('fruit-editor-set', onSet);
        };
    }, []);

    const { draft } = state;
    if (!state.active || (chat && mode !== 'reply')) {
        return null;
    }
    const notesList = draft ? draft.staff_notes || [] : [];
    const documents = draft ? draft.retrieved_documents || [] : [];
    const host = address => {
        try {
            return new URL(address).host;
        } catch (error) {
            return '';
        }
    };
    const busyCard = !draft && !state.failed && !state.html;
    return html`<div class="ai-draft-panel"><${Suggestion}
        title=${label('ai_draft')}
        class=${chat ? 'ai-draft-chat' : undefined}
        aria-busy=${busyCard ? 'true' : 'false'}
        meta=${draft ? languageName(draft.language) + ' · ' + (CONFIDENCE[draft.confidence] ? label(CONFIDENCE[draft.confidence]) : draft.confidence) : null}
        dismiss=${chat
            ? html`<${Button} variant="ghost" class="f-button--icon" aria-label=${label('dismiss_draft_details')} title=${label('dismiss')} onClick=${() => {
                close();
                focusEditor(true);
            }}><${Icon} name="x" aria-hidden="true" /><//>`
            : html`<${Button} variant="ghost" class="f-button--icon" aria-label=${label('close')} title=${label('close')} onClick=${close}><${Icon} name="x" aria-hidden="true" /><//>`}
        status=${state.status || null}
        statusTone=${state.failed ? 'danger' : 'working'}
        slots=${{ status: { class: 'ai-draft-status', role: 'status' } }}
        translation=${!chat && draft && draft.translation ? html`<div class="ai-draft-translation-body">${draft.translation}</div>` : null}
        translationLang=${context.aiLanguage}
        translationLabel=${label('translation')}
        actions=${!chat && (draft || state.failed) ? [
            draft ? html`<${Button} variant="primary" class="ai-draft-insert" onClick=${() => insert(draft)}>${label('insert_into_reply')}<//>` : null,
            html`<${Button} class="ai-draft-again" onClick=${request}>${label('draft_again')}<//>`,
        ] : null}
        details=${draft && (notesList.length || documents.length) ? [
            notesList.length ? html`<section><h4>${label('notes')}</h4><ul>${notesList.map(note => html`<li>${note}</li>`)}</ul></section>` : null,
            documents.length ? html`<section><h4>${label('documentation_used')}</h4><ul class="f-suggestion__sources">${documents.map(doc => /^https?:\/\//i.test(doc.url || '')
                ? html`<li><a href=${doc.url} target="_blank" rel="noopener noreferrer">${doc.title || doc.url}</a><small>${host(doc.url)}</small></li>`
                : html`<li><span>${doc.title}</span></li>`)}</ul></section>` : null,
        ] : null}
        showLabel=${label('show_more')}
        hideLabel=${label('show_less')}
    >${!chat ? html`${state.html ? html`<div class="ai-draft-body" dangerouslySetInnerHTML=${{ __html: state.html }}></div>` : null}${state.detail ? html`<p class="f-muted">${state.detail}</p>` : null}` : null}<//></div>`;
}

/** What the composer is sending, shown in the history until it has the message (pane.js). */
export function SendingList({ conversation, chat }) {
    const items = sending.value.filter(item => item.conversationId === conversation.id);
    return html`<ol role="list" class=${'f-thread conv-sending-host' + (chat ? ' f-thread--compact' : '')}>
        ${items.map(item => html`<li class="conv-sending" key=${item.key}>
            <article class=${'f-message f-message--outgoing f-message--mine' + (chat ? '' : ' f-message--stacked') + (item.note ? ' f-message--note' : '')} aria-busy="true">
                <header class="f-message__header">
                    <span class="f-message__identity"><strong class="f-message__author">${(store.users.value[store.me()] || {}).name || ''}</strong></span>
                    <span class="f-message__time">${label('sending')}…</span>
                </header>
                ${item.markdown
                    ? html`<div class="f-message__body conv-sending__markdown">${item.text}</div>`
                    : html`<div class="f-message__body" dangerouslySetInnerHTML=${{ __html: safe(item.text) }}></div>`}
            </article>
        </li>`)}
    </ol>`;
}

/** The user's own editor text, without scripts or handlers. */
function safe(text) {
    const parsed = new DOMParser().parseFromString(text || '', 'text/html');
    parsed.querySelectorAll('script, style, iframe, object').forEach(element => element.remove());
    parsed.querySelectorAll('*').forEach(element => {
        for (const attribute of Array.from(element.attributes)) {
            if (/^on/i.test(attribute.name)) {
                element.removeAttribute(attribute.name);
            }
        }
    });
    return parsed.body.innerHTML;
}
