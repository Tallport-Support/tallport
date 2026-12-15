import { html } from 'htm/preact';
import { useEffect, useLayoutEffect, useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Alert, Button, Checkbox, Composer as ComposerForm, Field, Select, confirm, toast } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, ref, result } from './api.js';
import * as store from './store.js';
import { go as goTo, inPlace, route } from './router.js';
import { customerCard, detailsRevision } from './details.js';
import { CustomerCard, InspectorBar } from './inspector.js';
import {
    AddressField, AttachmentList, Footer, Pickers, confirmAttachments, editorMessages, embedImage, hasText, noreplyText, showToast, showToastNext,
    tokens, uploadFile, useEditorModule, uuid,
} from './composer.js';

/*
 * A new conversation (conversations/create): an email to customers, or a phone conversation noted
 * down, in a mailbox the user works in. Its draft is saved as the user writes (a conversation in
 * the Drafts folder then, with a number and an address of its own) and sent with Message/send (kind
 * new); the customer it goes to shows in the inspector (NewCustomer). What it needs comes from
 * Composer/get (new-<mailbox ID>, or the draft conversation's ID) and Mailbox/get, and what its
 * address asks it to start with from Composer/prefill. Drawn by the router in place of the app's
 * other pages: a new one at its own address, a draft one continued at its conversation's
 * (inboxpage.js opens it here, draftPage()).
 */

const CLOSED = 3;
const ACTIVE = 1;
const PENDING = 2;
const EMAIL = 'email';
const PHONE = 'phone';

const urls = () => appConfig().urls;
const field = () => document.getElementById('body');

/** The customer it goes to ({ customerId, email, mailboxId }), for the inspector. */
const recipient = signal(null);

/** Composers fetched, by ID (new-<mailbox ID>). */
const contexts = new Map();

const composerOf = responses => {
    try {
        return result(responses, 'composer').list[0] || null;
    } catch (error) {
        return null;
    }
};

/** What an address asks a new conversation to start with, as Composer/prefill takes it; null: nothing. */
function asked({ to, subject, body, from_thread_id: messageId }) {
    const given = Object.entries({ to, subject, body, messageId }).filter(([, value]) => value);
    return given.length ? Object.fromEntries(given) : null;
}

/** A page with the form: the composer asked for (id) and the mailboxes, with what else is called for; null: not theirs. */
async function answers(id, calls = []) {
    const responses = await api([
        ['Composer/get', { ids: [id] }, 'composer'],
        ['Mailbox/get', { ids: null, properties: ['id', 'name', 'email'] }, 'mailboxes'],
        ...calls,
    ]);
    return composerOf(responses) ? responses : null;
}

function page(key, data, current = null) {
    return {
        title: label('new_conversation'),
        current,
        main: { key, content: html`<div class="conv-app-new"><${NewConversation} data=${data} /></div>` },
        inspector: { label: label('customer'), toolbar: html`<${InspectorBar} />`, content: html`<div class="conv-inspector-host"><${NewCustomer} /></div>` },
    };
}

/**
 * A new conversation's page, with what its address asks it to start with (to, subject, body, or a
 * message's: from_thread_id). Discard goes back to where the user came from; opened at its own
 * address (Back or Forward too), to the message's conversation, else its mailbox. Null when the
 * mailbox isn't the user's (the server's page says why).
 */
async function newPage(params) {
    const { mailbox } = params;
    const from = window.location.href;
    const wanted = asked(params);
    const responses = await answers('new-' + mailbox, wanted ? [['Composer/prefill', wanted, 'prefill']] : []);
    if (!responses) {
        return null;
    }
    const prefill = wanted ? result(responses, 'prefill') : null;
    const opened = new URL(urls().new_conversation.replace(':mailbox', encodeURIComponent(mailbox)), from).pathname;
    const home = prefill && prefill.conversationId
        ? urls().conversation.replace(':id', prefill.conversationId)
        : urls().mailbox.replace(':id', encodeURIComponent(mailbox));
    return page('new-' + mailbox + (wanted ? '-' + JSON.stringify(wanted) : ''), { responses, prefill, back: new URL(from).pathname === opened ? home : from });
}

/**
 * A draft conversation continued (conversation: as the store has it), at its address. Discard goes
 * back to where it was opened from; opened at its own address (the page loaded, Back or Forward),
 * to back.folder.
 */
export async function draftPage(conversation, back) {
    const id = String(conversation.id);
    const from = window.location.href;
    const responses = await answers(id);
    if (!responses) {
        return null;
    }
    const own = new URL(from).pathname === new URL(back.address, from).pathname;
    return page('draft-' + id, { responses, prefill: null, back: own ? back.folder : from }, back.folder ? [back.folder, 'true'] : null);
}

/** The address drawn here: a new conversation in a mailbox. */
export function routes() {
    route(urls().new_conversation, newPage, params => /^\d+$/.test(params.mailbox));
}

/** Another page, the toast for what happened shown there. */
function go(address, answer) {
    if (inPlace(address)) {
        goTo(address).then(() => showToast(answer));
        return;
    }
    showToastNext(answer);
    window.location.href = address;
}

/** What it starts with: the draft as written, else what the page was asked for. */
function fresh(context, prefill, mailbox) {
    const draft = context.draft;
    const start = draft || prefill || {};
    return {
        mailboxId: context.mailboxId,
        conversationId: draft ? context.id : null,
        draftId: draft ? draft.id : null,
        number: draft ? draft.number : null,
        author: draft ? draft.author : null,
        submissionKey: uuid(),
        // Email only in a mailbox with email (a channel it may not have).
        type: start.type === PHONE || (mailbox && mailbox.email === '') ? PHONE : EMAIL,
        from: start.from || context.fromDefault,
        to: (start.to || []).join('\n'),
        cc: (start.cc || []).join('\n'),
        bcc: (start.bcc || []).join('\n'),
        copies: (start.cc || []).length + (start.bcc || []).length > 0,
        multiple: false,
        customerId: start.customerId || null,
        name: start.name || '',
        phone: start.phone || '',
        email: start.email || '',
        subject: start.subject || '',
        // A draft as written; a text it starts with is rich text.
        markdown: draft ? draft.markdown : (start.body ? false : !!context.markdown),
        body: start.body || '',
        attachments: start.attachments || [],
        savedReplyId: '',
        status: context.status,
        assigneeId: context.assigneeId,
    };
}

/** A new conversation, or a draft one continued, from what its page brought (data). */
export function NewConversation({ data: given }) {
    const [data] = useState(given);
    const [context, setContext] = useState(() => composerOf(data.responses));
    if (!context) {
        return html`<div id="conv-layout-main" class="conv-new-form"><${Alert} tone="danger">${label('error')}<//></div>`;
    }
    let mailboxes = [];
    try {
        mailboxes = result(data.responses, 'mailboxes').list;
    } catch (error) {
        // Only the one it's in.
    }
    return html`<${NewForm} data=${data} context=${context} setContext=${setContext} mailboxes=${mailboxes} />`;
}

function NewForm({ data, context, setContext, mailboxes }) {
    const Editor = useEditorModule()?.Editor;
    const [form, setForm] = useState(() => fresh(context, data.prefill, mailboxes.find(mailbox => mailbox.id === context.mailboxId)));
    const formRef = useRef(form);
    const body = useRef(form.body);
    const initial = useRef(form.body);
    const dirty = useRef(false);
    const left = useRef(false);
    const saving = useRef(Promise.resolve());
    const [saved, setSaved] = useState(false);
    const [uploading, setUploading] = useState([]);
    const [busy, setBusy] = useState(false);
    const [warnings, setWarnings] = useState({ noreply: [], delivery: [] });
    const [matches, setMatches] = useState([]);
    const [plainPaste, setPlainPaste] = useState(() => {
        try {
            return window.localStorage.getItem('editor_plain_text_paste_' + store.me()) === '1';
        } catch (error) {
            return false;
        }
    });
    const root = useRef();
    const files = useRef();
    const phone = form.type === PHONE;
    const mailbox = mailboxes.find(item => item.id === form.mailboxId);
    const hasEmail = !mailbox || mailbox.email !== '';

    const update = patch => {
        formRef.current = { ...formRef.current, ...(typeof patch === 'function' ? patch(formRef.current) : patch) };
        setForm(formRef.current);
    };
    const set = patch => {
        update(patch);
        dirty.current = true;
    };

    useEffect(() => {
        contexts.set('new-' + context.mailboxId, context);
    }, []);

    /** What it says, as Message/set and Message/send take it. */
    const written = () => {
        const now = formRef.current;
        const message = {
            kind: 'new',
            mailboxId: now.mailboxId,
            type: now.type,
            subject: now.subject,
            attachments: now.attachments.map(attachment => ({ id: attachment.id, embed: !!attachment.embed })),
            savedReplyId: now.savedReplyId ? String(now.savedReplyId) : '',
        };
        message[now.markdown ? 'bodyMarkdown' : 'bodyHtml'] = body.current;
        if (now.type === PHONE) {
            Object.assign(message, { customerId: now.customerId || null, name: now.name, phone: now.phone, email: now.email });
        } else {
            Object.assign(message, { to: tokens(now.to), cc: tokens(now.cc), bcc: tokens(now.bcc), from: now.from || '' });
        }
        return message;
    };

    /**
     * The files of the message it's made from (Composer/prefill's copyOf) copied, now that it's
     * saved or sent. One gone meanwhile leaves the list: false then (it said so).
     */
    const copyFiles = async () => {
        const ids = formRef.current.attachments.filter(attachment => attachment.copyOf).map(attachment => attachment.copyOf);
        if (!ids.length) {
            return true;
        }
        const { copied, notCopied } = result(await api([['Message/copyAttachments', { ids }, 'copy']]), 'copy');
        update(now => ({ attachments: now.attachments.map(attachment => (attachment.copyOf ? copied[attachment.copyOf] : attachment)).filter(Boolean) }));
        if (notCopied.length) {
            toast(label('attachment_not_found'), { tone: 'danger' });
        }
        return !notCopied.length;
    };

    /** The draft saved, one save at a time: once something is written, it's a conversation with an address. */
    const save = force => {
        saving.current = saving.current.then(async () => {
            const now = formRef.current;
            if (!force && !now.draftId && !hasText(body.current, now.markdown) && !now.attachments.length
                && !tokens(now.to).length && !now.subject.trim() && !now.name.trim()) {
                return;
            }
            dirty.current = false;
            try {
                await copyFiles();
                const message = written();
                const call = now.draftId
                    ? ['Message/set', { update: { [now.draftId]: (({ kind, ...rest }) => rest)(message) } }, 'set']
                    : ['Message/set', { create: { draft: message } }, 'set'];
                const answer = result(await api([call]), 'set');
                const refused = (answer.notCreated && answer.notCreated.draft) || (answer.notUpdated && answer.notUpdated[now.draftId]);
                if (refused) {
                    toast(refused.description || label('error'), { tone: 'danger' });
                    return;
                }
                const made = answer.created && answer.created.draft;
                if (made) {
                    update({ draftId: made.id, conversationId: made.conversationId, number: made.number });
                    if (!left.current) {
                        window.history.replaceState(window.history.state, '', urls().conversation.replace(':id', made.conversationId));
                    }
                }
                setSaved(true);
                setTimeout(() => setSaved(false), 4000);
            } catch (error) {
                dirty.current = true;
            }
        });
        return saving.current;
    };

    // Saved as the user writes, and when they leave it.
    useEffect(() => {
        const timer = setInterval(() => {
            if (dirty.current) {
                save(false);
            }
        }, (window.fs_draft_autosave_period || 12) * 1000);
        // Left (another page drawn in its place): saved, the other page's address kept.
        return () => {
            clearInterval(timer);
            const unsaved = dirty.current && !left.current;
            left.current = true;
            if (unsaved) {
                save(false);
            }
        };
    }, []);

    /** Another mailbox: its addresses and choices; a draft goes along. */
    const chooseMailbox = async id => {
        if (id === formRef.current.mailboxId) {
            return;
        }
        let next = contexts.get('new-' + id);
        if (!next) {
            try {
                next = result(await api([['Composer/get', { ids: ['new-' + id] }, 'c']]), 'c').list[0];
            } catch (error) {
                next = null;
            }
            if (!next) {
                toast(label('error'), { tone: 'danger' });
                return;
            }
            contexts.set('new-' + id, next);
        }
        const now = formRef.current;
        const chosen = mailboxes.find(item => item.id === id);
        const assignable = userId => userId === store.me() || next.assignees.some(user => user.id === userId);
        setContext(next);
        update({
            mailboxId: id,
            from: '',
            type: chosen && chosen.email === '' ? PHONE : now.type,
            assigneeId: next.assigneeId ?? (now.assigneeId && assignable(now.assigneeId) ? now.assigneeId : null),
        });
        if (now.draftId) {
            save(true);
        } else {
            window.history.replaceState(window.history.state, '', urls().new_conversation.replace(':mailbox', id));
        }
    };

    // A phone conversation's customer: those whose name matches what's typed, until one is chosen.
    useEffect(() => {
        const text = form.name.trim();
        if (!phone || form.customerId || text.length < 2) {
            setMatches([]);
            return;
        }
        let stale = false;
        const timer = setTimeout(async () => {
            try {
                const responses = await api([
                    ['Customer/query', { filter: { text } }, 'q'],
                    ['Customer/get', { '#ids': ref('q', 'Customer/query', '/ids'), properties: ['firstName', 'lastName', 'name', 'emails', 'phones'] }, 'g'],
                ]);
                if (!stale) {
                    setMatches(result(responses, 'g').list);
                }
            } catch (error) {
                // No suggestions.
            }
        }, 250);
        return () => {
            stale = true;
            clearTimeout(timer);
        };
    }, [form.name, form.customerId, phone]);
    const chooseCustomer = customer => {
        const now = formRef.current;
        set({
            customerId: customer.id,
            name: [customer.firstName, customer.lastName].filter(Boolean).join(' ') || customer.name,
            phone: now.phone || (customer.phones[0] ? customer.phones[0].value : ''),
            email: now.email || (customer.emails[0] ? customer.emails[0].email : ''),
        });
        setMatches([]);
    };

    // The customer it goes to (one address, or the phone conversation's customer) beside it, and
    // warnings for addresses that don't read replies or that emails failed to reach.
    const to = phone ? [] : tokens(form.to);
    const recipients = phone ? [] : to.concat(tokens(form.cc));
    const all = recipients.concat(phone ? [] : tokens(form.bcc));
    const single = phone ? form.email.trim() : (to.length === 1 ? to[0] : '');
    const key = [all.join('\n'), recipients.join('\n'), single, phone ? form.customerId : '', form.mailboxId].join('|');
    useEffect(() => {
        let stale = false;
        const timer = setTimeout(async () => {
            const ids = Array.from(new Set(all.concat(single ? [single] : [])));
            let found = [];
            try {
                found = ids.length ? result(await api([['Address/get', { ids }, 'a']]), 'a').list : [];
            } catch (error) {
                // Sending works without them.
            }
            if (stale) {
                return;
            }
            setWarnings({
                noreply: found.filter(address => address.isNoreply && all.includes(address.id)).map(address => address.id),
                delivery: found.filter(address => address.deliveryWarning && recipients.includes(address.id)).map(address => address.deliveryWarning),
            });
            const address = found.find(item => item.id === single);
            const customerId = (phone && formRef.current.customerId) || (address && address.customerId) || null;
            recipient.value = customerId ? { customerId, email: single, mailboxId: formRef.current.mailboxId } : null;
        }, 300);
        return () => {
            stale = true;
            clearTimeout(timer);
        };
    }, [key]);
    useEffect(() => () => {
        recipient.value = null;
    }, []);

    /** Files to it (uploads, a saved reply's). */
    const addAttachments = list => {
        const added = list.filter(attachment => attachment && attachment.id).map(attachment => ({
            id: String(attachment.id), name: String(attachment.name || ''), size: Number(attachment.size || 0), url: String(attachment.url || ''), embed: !!attachment.embed,
        }));
        if (added.length) {
            set(now => ({ attachments: now.attachments.concat(added) }));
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
            if (uploaded && !attach) {
                embedImage(uploaded.url, file.name, insert);
            }
            if (uploaded && uploaded.attachment) {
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

    // Saved replies (the editor's picker): which one, and its files.
    useEffect(() => {
        const onSavedReply = event => {
            const detail = (Array.isArray(event.detail) ? event.detail[0] : event.detail) || {};
            update({ savedReplyId: String(detail.id || '') });
            addAttachments(detail.attachments || []);
        };
        window.addEventListener('composer-saved-reply', onSavedReply);
        return () => window.removeEventListener('composer-saved-reply', onSavedReply);
    }, []);

    /** Sent (with a status from the send menu), after the uploads and the attachment reminder. */
    const submit = async status => {
        const now = formRef.current;
        if (uploading.length || busy) {
            return;
        }
        const element = root.current.querySelector('form');
        if (element && !element.reportValidity()) {
            return;
        }
        if (!hasText(body.current, now.markdown)) {
            toast(label('please_enter_message'), { tone: 'danger' });
            return;
        }
        if (!(await confirmAttachments(body.current, { markdown: now.markdown, attachments: now.attachments, phrases: context.attachmentPhrases }))) {
            return;
        }
        dirty.current = false;
        setBusy(true);
        await saving.current;
        let answer;
        try {
            if (!(await copyFiles())) {
                setBusy(false);
                dirty.current = true;
                return;
            }
            const latest = formRef.current;
            const message = {
                ...written(),
                draftId: latest.draftId,
                submissionKey: latest.submissionKey,
                status: status ?? latest.status,
                assigneeId: latest.assigneeId || null,
                multipleConversations: latest.type === EMAIL && latest.multiple && tokens(latest.to).length > 1,
            };
            if (latest.conversationId) {
                message.conversationId = latest.conversationId;
            }
            answer = result(await api([['Message/send', { send: { message } }, 'send']]), 'send');
        } catch (error) {
            answer = null;
        }
        const refused = !answer || (answer.notSent && answer.notSent.message);
        if (refused) {
            setBusy(false);
            dirty.current = true;
            toast((refused && refused.description) || label('error'), { tone: 'danger' });
            return;
        }
        const sent = answer.sent.message;
        left.current = true;
        window.TallportInbox && window.TallportInbox.changed();
        go(sent.nextUrl, sent.toast);
    };

    /** The draft discarded, and back where the user came from. */
    const discard = async () => {
        if (!(await confirm({ title: label('discard_draft'), confirm: label('discard'), tone: 'danger' }))) {
            return;
        }
        dirty.current = false;
        left.current = true;
        await saving.current;
        const draftId = formRef.current.draftId;
        if (!draftId) {
            go(data.back, null);
            return;
        }
        try {
            const answer = result(await api([['Message/set', { destroy: [draftId] }, 'set']]), 'set');
            const refused = answer.notDestroyed && answer.notDestroyed[draftId];
            if (refused) {
                left.current = false;
                toast(refused.description || label('error'), { tone: 'danger' });
                return;
            }
        } catch (error) {
            left.current = false;
            toast(label('error'), { tone: 'danger' });
            return;
        }
        // The draft conversation went with it: not in the lists any more.
        if (formRef.current.conversationId) {
            store.remove([String(formRef.current.conversationId)]);
        }
        window.TallportInbox && window.TallportInbox.changed();
        go(data.back, { text: label('deleted_draft') });
    };

    // The editor: its text as it changes, saved when it's left; images put in it uploaded; the send keys.
    const changed = event => {
        if (event.target === field()) {
            body.current = event.target.value;
            dirty.current = true;
        }
    };
    const blurred = event => {
        if (event.target === field() && dirty.current) {
            save(false);
        }
    };
    useEffect(() => {
        const element = root.current;
        const embed = event => {
            event.stopPropagation();
            for (const file of event.detail.files) {
                sendFile(file, false, event.detail.insert);
            }
        };
        const keydown = event => {
            if (event.target.closest && event.target.closest('.f-editor') && window.tallportSendKey && window.tallportSendKey(event, 'message')) {
                event.preventDefault();
                event.stopPropagation();
                submit();
            }
        };
        element.addEventListener('fruit-editor-upload', embed);
        element.addEventListener('keydown', keydown, true);
        return () => {
            element.removeEventListener('fruit-editor-upload', embed);
            element.removeEventListener('keydown', keydown, true);
        };
    });

    const extras = [
        html`<span class="editor-attach"><button type="button" class="f-button f-button--ghost f-button--icon" aria-label=${label('upload_attachments')} title=${label('upload_attachments')} onClick=${() => files.current.click()}><${Icon} name="paperclip" aria-hidden="true" /></button>
            <input type="file" multiple hidden ref=${files} onChange=${event => {
                for (const file of event.target.files) {
                    sendFile(file, true);
                }
                event.target.value = '';
            }} /></span>`,
        html`<${Pickers} context=${context} conversation=${{ id: form.conversationId || '' }} inline=${false} body=${body} markdown=${form.markdown} />`,
        html`<button type="button" class="f-button f-button--ghost f-button--icon" aria-pressed=${plainPaste ? 'true' : 'false'} aria-label=${label('paste_plain')} title=${label('paste_plain')} onClick=${() => {
            const on = !plainPaste;
            setPlainPaste(on);
            try {
                on ? window.localStorage.setItem('editor_plain_text_paste_' + store.me(), '1') : window.localStorage.removeItem('editor_plain_text_paste_' + store.me());
            } catch (error) {
                // Kept for this page only.
            }
        }}><${Icon} name="clipboard" aria-hidden="true" /></button>`,
        html`<span class="f-toolbar__spacer draft-saved"><span role="status">${saved ? label('saved') : ''}</span></span>`,
        html`<span class="composer-draft-actions">
            <button type="button" class="f-button f-button--ghost f-button--icon note-btn-save-draft" aria-label=${label('save_draft')} title=${label('save_draft')} onClick=${() => save(true)}><${Icon} name="check" aria-hidden="true" /></button>
            <button type="button" class="f-button f-button--ghost f-button--icon note-btn-discard" aria-label=${label('discard')} title=${label('discard')} onClick=${discard}><${Icon} name="trash-2" aria-hidden="true" /></button>
        </span>`,
    ];

    return html`<div id="conv-layout" class="conv-new" ref=${root}>
        <div id="conv-layout-header">
            <div id="conv-toolbar" class="f-toolbar conv-header-bar conv-new-header">
                <h1 class="f-title-2">${label('new_conversation')}</h1>
                ${hasEmail ? html`<fieldset class="f-fieldset conv-switch">
                    <legend class="f-sr-only">${label('type')}</legend>
                    <div class="f-segmented">
                        ${[[EMAIL, 'email-conv-switch', label('email')], [PHONE, 'phone-conv-switch', label('phone')]].map(([value, id, text]) => html`<label>
                            <input type="radio" name="conv_type" id=${id} value=${value} checked=${form.type === value} onChange=${() => set({ type: value })} /><span>${text}</span>
                        </label>`)}
                    </div>
                </fieldset>` : null}
                <span class="f-toolbar__spacer"></span>
                <span class="conv-info f-muted">#<strong class="conv-new-number">${form.number || label('number_pending')}</strong></span>
            </div>
        </div>
        <div id="conv-layout-main" class="conv-new-form">
            <div class=${'conv-block' + (phone ? ' conv-note-block conv-phone-block' : '')}>
                <${ComposerForm} class="form-reply conv-composer" id="form-create" aria-label=${label('new_conversation')} onSubmit=${event => {
                    event.preventDefault();
                    submit();
                }}>
                    <div class="conv-composer__recipients">
                        ${mailboxes.length > 1 ? html`<${Field} label=${label('mailbox_field')} for="new-mailbox" layout="inline" class="conv-new-mailbox">
                            <${Select} id="new-mailbox" value=${form.mailboxId} onChange=${event => chooseMailbox(event.target.value)}>
                                ${mailboxes.map(item => html`<option value=${item.id}>${item.email ? item.name + ' · ' + item.email : item.name}</option>`)}
                            <//>
                        <//>` : null}
                        ${form.author ? html`<p class="f-muted conv-new-author">${label('author')}: ${form.author}</p>` : null}
                        ${phone ? html`
                            <${Field} label=${label('customer_name')} for="name" layout="inline" class="conv-new-phone-field">
                                <input id="name" class="f-input" autocomplete="off" required value=${form.name} onInput=${event => set({ name: event.target.value, customerId: null })} />
                            <//>
                            ${matches.length ? html`<ul class="f-item-list conv-new-customers">
                                ${matches.map(customer => html`<li key=${customer.id}><button type="button" class="f-item-row" onClick=${() => chooseCustomer(customer)}>
                                    <span class="f-item-row__title">${customer.name}${customer.emails[0] ? ' <' + customer.emails[0].email + '>' : ''}</span>
                                </button></li>`)}
                            </ul>` : null}
                            <${Field} label=${label('phone')} for="phone" layout="inline" class="conv-new-phone-field">
                                <input type="tel" id="phone" class="f-input" placeholder=${label('optional')} value=${form.phone} onInput=${event => set({ phone: event.target.value })} />
                            <//>
                            <${Field} label=${label('email')} for="to_email" layout="inline" class="conv-new-phone-field">
                                <input type="email" id="to_email" class="f-input" placeholder=${label('optional')} value=${form.email} onInput=${event => set({ email: event.target.value })} />
                            <//>
                        ` : html`
                            ${context.from.length ? html`<${Field} label=${label('from')} for="from_alias" layout="inline" class="conv-from-alias">
                                <${Select} id="from_alias" value=${form.from} onChange=${event => set({ from: event.target.value })}>
                                    ${context.from.map(alias => html`<option value=${alias.email}>${alias.name}</option>`)}
                                <//>
                            <//>` : null}
                            <${Field} label=${label('to')} for="to" layout="inline" class="conv-recipient" id="field-to">
                                <${AddressField} id="to" value=${form.to} onChange=${value => set({ to: value })} />
                                ${!form.copies ? html`<${Button} variant="ghost" size="small" id="toggle-cc" aria-controls="cc-row bcc-row" aria-expanded="false" onClick=${() => {
                                    update({ copies: true });
                                    setTimeout(() => document.querySelector('#cc-row input')?.focus());
                                }}>${label('cc')}/${label('bcc')}<//>` : null}
                            <//>
                            ${form.copies ? html`<${Field} label=${label('cc')} for="cc" layout="inline" class="conv-recipient field-cc" id="cc-row">
                                <${AddressField} id="cc" value=${form.cc} onChange=${value => set({ cc: value })} />
                            <//>
                            <${Field} label=${label('bcc')} for="bcc" layout="inline" class="conv-recipient field-cc" id="bcc-row">
                                <${AddressField} id="bcc" value=${form.bcc} onChange=${value => set({ bcc: value })} />
                            <//>` : null}
                            ${to.length > 1 ? html`<${Checkbox} id="multiple_conversations" checked=${form.multiple} onChange=${event => update({ multiple: event.target.checked })}>${label('send_separately')}<//>` : null}
                            ${warnings.noreply.map(email => html`<${Alert} tone="warning" class="noreply-alert">${noreplyText(email)}<//>`)}
                            ${warnings.delivery.map(text => html`<${Alert} tone="warning" class="delivery-problem-alert">${text}<//>`)}
                        `}
                        <${Field} label=${label('subject')} for="subject" layout="inline">
                            <input id="subject" name="subject" class="f-input" maxlength="998" required value=${form.subject} onInput=${event => set({ subject: event.target.value })} />
                        <//>
                    </div>
                    <${AttachmentList} attachments=${form.attachments} uploading=${uploading} remove=${id => set(now => ({ attachments: now.attachments.filter(one => one.id !== id) }))} />
                    <div class="conv-reply-body" key=${form.markdown ? 'markdown' : 'rich'} aria-busy=${!Editor ? 'true' : undefined}>
                        ${Editor ? html`<${Editor}
                            id="body"
                            value=${initial.current}
                            formats=${null}
                            mode=${form.markdown ? 'markdown' : 'rich'}
                            layout="stacked"
                            enter=${(appConfig().editor_enter || {}).message || 'newline'}
                            paste=${plainPaste ? 'plain' : 'rich'}
                            rows=${8}
                            aria-label=${label('message')}
                            messages=${editorMessages()}
                            extras=${extras}
                            onInput=${changed}
                            onChange=${blurred}
                        />` : null}
                    </div>
                    <${Footer} context=${context} form=${form} update=${update} isNote=${false} isForward=${false} hasChannel=${false}
                        sendLabel=${label(phone ? 'create' : 'send')} sendStatuses=${[CLOSED, ACTIVE, PENDING]} kindIndex=${phone ? 1 : 0} busy=${busy} submit=${submit} />
                <//>
            </div>
        </div>
    </div>`;
}

/** The customer it goes to, in the inspector: shown once known, else the inspector is hidden. */
export function NewCustomer() {
    const wanted = recipient.value;
    detailsRevision.value;
    const [shown, setShown] = useState(null);
    const key = wanted ? wanted.customerId + '/' + wanted.mailboxId : '';
    useEffect(() => {
        if (!wanted) {
            setShown(null);
            return;
        }
        let stale = false;
        customerCard(wanted.customerId, wanted.mailboxId).then(previous => {
            if (!stale) {
                setShown(previous ? { key, previous } : null);
            }
        }, () => {});
        return () => {
            stale = true;
        };
    }, [key]);
    const visible = !!(wanted && shown && shown.key === key);
    // Before it's painted (the inspector doesn't flash in); gone with it (another page drawn in its place).
    useLayoutEffect(() => {
        const workspace = document.querySelector('.app-workspace');
        if (workspace) {
            workspace.classList.toggle('app-workspace--empty', !visible);
        }
        return () => workspace && workspace.classList.remove('app-workspace--empty');
    }, [visible]);
    return html`<div id="conv-layout-customer">
        ${visible ? html`<${CustomerCard} customerId=${wanted.customerId} email=${wanted.email} previous=${shown.previous} />` : null}
    </div>`;
}
