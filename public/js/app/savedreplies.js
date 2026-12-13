import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Attachment, Badge, Button, EmptyState, Field, FormSection, Menu, MenuItem, Select, Spinner, confirm } from 'fruitui/preact';
import { label } from './config.js';
import { api, byId, result, upload } from './api.js';
import { Icon } from './icons.js';
import { editorMessages, size, useEditorModule } from './composer.js';
import { switchToMarkdown, varsMenu } from './mailboxmessages.js';
import { described, go, loadSettings, navigate, settings, toast, why } from './mailboxsettings.js';

/*
 * A mailbox's Saved Replies (App\Misc\BrowserApp::mailboxSettingsData(): which page as
 * savedReplyPage, the list as 'savedReplies', the one open as 'savedReply', the editor's choices
 * as savedReplyChoices), with SavedReply/*. The list is put in order by dragging a row by its
 * handle, or with Move Up and Move Down in its menu, within its level; a saved reply is saved with
 * its button, its files uploaded as they're attached.
 */

/** The page's: the mailbox's saved replies (SavedReply/get, no texts), the one open (all of it). */
const savedReplies = signal(null);
const savedReply = signal(null);
let loadedFrom = null;

function load() {
    const data = loadSettings();
    if (data && data !== loadedFrom) {
        loadedFrom = data;
        const responses = byId(data.methodResponses);
        const list = id => {
            try {
                return result(responses, id).list;
            } catch (error) {
                return null;
            }
        };
        savedReplies.value = list('savedReplies');
        savedReply.value = (list('savedReply') || [])[0] || null;
    }
    return data;
}

/** The list's address (the mailbox's Saved Replies page), a saved reply's and a new one's. */
function listUrl() {
    const page = settings.value && settings.value.pages.find(item => item.id === 'mailboxes.saved_replies');
    return page ? page.url : '';
}
const editUrl = id => listUrl() + '/' + id;
const newUrl = () => listUrl() + '/new';

const LIST_PROPERTIES = ['name', 'parentId', 'depth', 'isCategory', 'isGlobal', 'isDefault', 'files'];

/** Saved Replies: the list, in order, those under a category after it. */
export function MailboxSavedReplies() {
    const data = load();
    return data && savedReplies.value ? html`<${SavedRepliesList} mailboxId=${data.mailboxId} />` : null;
}

function SavedRepliesList({ mailboxId }) {
    const list = savedReplies.value;
    const [drag, setDrag] = useState(null);
    const [drop, setDrop] = useState(null);
    // A row's menu to focus once the list is drawn again (moved with the keyboard).
    const focusAfter = useRef(null);
    useEffect(() => {
        if (focusAfter.current) {
            const trigger = document.querySelector('.saved-reply-row[data-saved_reply_id="' + focusAfter.current + '"] summary');
            focusAfter.current = null;
            trigger && trigger.focus();
        }
    });
    const siblings = item => list.filter(one => one.parentId === item.parentId);
    // A level in a new order: saved, then the list again.
    const sort = async ids => {
        try {
            const answers = await api([
                ['SavedReply/sort', { mailboxId, ids }, 's'],
                ['SavedReply/get', { mailboxId, properties: LIST_PROPERTIES }, 'g'],
            ]);
            result(answers, 's');
            savedReplies.value = result(answers, 'g').list;
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
    };
    const move = (item, by) => {
        const ids = siblings(item).map(one => one.id);
        const at = ids.indexOf(item.id);
        if (at + by < 0 || at + by >= ids.length) {
            return;
        }
        ids.splice(at, 1);
        ids.splice(at + by, 0, item.id);
        focusAfter.current = item.id;
        sort(ids);
    };
    // A row is draggable while its handle is held (set on the element: no redraw); dragged onto a
    // row of its level, it goes before or after it, by which half it's over.
    const over = (event, item) => {
        if (!drag || drag.id === item.id || drag.parentId !== item.parentId) {
            return;
        }
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        const box = event.currentTarget.getBoundingClientRect();
        const after = event.clientY > box.top + box.height / 2;
        if (!drop || drop.id !== item.id || drop.after !== after) {
            setDrop({ id: item.id, after });
        }
    };
    const dropped = event => {
        event.preventDefault();
        if (drag && drop) {
            const ids = siblings(drag).map(one => one.id).filter(id => id !== drag.id);
            ids.splice(ids.indexOf(drop.id) + (drop.after ? 1 : 0), 0, drag.id);
            sort(ids);
        }
        setDrag(null);
        setDrop(null);
    };

    const newButton = html`<a class="f-button" id="saved-replies-new" href=${newUrl()} onClick=${go}>${label('new_saved_reply')}</a>`;
    if (!list.length) {
        return html`<${EmptyState} icon=${html`<${Icon} name="message-square-more" />`} actions=${newButton}>${label('saved_replies_empty')}<//>`;
    }
    return html`<div class="settings-form">
        <div class="f-row saved-replies-toolbar">${newButton}</div>
        <${FormSection} class="saved-replies-list" aria-label=${label('saved_replies')} footer=${label('saved_replies_order')}>
            ${list.map(item => {
                const level = siblings(item);
                const at = level.indexOf(item);
                const marked = drop && drop.id === item.id ? (drop.after ? ' saved-reply-row--drop-after' : ' saved-reply-row--drop-before') : '';
                return html`<div key=${item.id} class=${'f-form-row saved-reply-row' + (drag && drag.id === item.id ? ' saved-reply-row--dragged' : '') + marked}
                    data-saved_reply_id=${item.id} style=${{ '--depth': item.depth }}
                    onDragStart=${event => {
                        event.dataTransfer.effectAllowed = 'move';
                        event.dataTransfer.setData('text/plain', item.name);
                        setDrag(item);
                    }}
                    onDragEnd=${event => {
                        event.currentTarget.draggable = false;
                        setDrag(null);
                        setDrop(null);
                    }}
                    onDragOver=${event => over(event, item)} onDrop=${dropped}>
                    <span class="saved-reply-row__main">
                        <span class="saved-reply-row__handle" title=${label('drag_order')} aria-hidden="true"
                            onPointerDown=${event => { event.currentTarget.closest('.saved-reply-row').draggable = true; }}
                            onPointerUp=${event => { event.currentTarget.closest('.saved-reply-row').draggable = false; }}><${Icon} name="menu" /></span>
                        <a class="saved-reply-row__link" href=${editUrl(item.id)} onClick=${go} draggable="false">
                            ${item.isCategory && html`<${Icon} name="folder-open" aria-hidden="true" />`}
                            <span class="saved-reply-row__name">${item.name}</span>
                        </a>
                    </span>
                    ${item.isGlobal && html`<${Badge} title=${label('global_badge')}>${label('global')}<//>`}
                    ${item.isDefault && html`<${Badge} tone="accent">${label('default_reply')}<//>`}
                    ${item.files.length ? html`<${Icon} name="paperclip" class="f-icon saved-reply-row__files" aria-label=${label('attachments')} />` : null}
                    ${level.length > 1 && html`<${Menu} title=${item.name} trigger=${html`<${Icon} name="ellipsis" />`}
                        triggerProps=${{ class: 'f-button--ghost f-button--icon f-button--small', 'aria-label': label('more_for', { name: item.name }), title: label('more') }}>
                        <${MenuItem} disabled=${at === 0} onClick=${() => move(item, -1)}>${label('move_up')}<//>
                        <${MenuItem} disabled=${at === level.length - 1} onClick=${() => move(item, 1)}>${label('move_down')}<//>
                    <//>`}
                </div>`;
            })}
        <//>
    </div>`;
}

/** A saved reply, or a new one: saved with its button, then the list. */
export function MailboxSavedReply() {
    const data = load();
    if (!data || !savedReplies.value || (data.savedReplyPage === 'edit' && !savedReply.value)) {
        return null;
    }
    return html`<${SavedReplyForm} key=${savedReply.value ? savedReply.value.id : 'new'} mailboxId=${data.mailboxId}
        current=${data.savedReplyPage === 'edit' ? savedReply.value : null} choices=${data.savedReplyChoices} />`;
}

let fileKey = 0;

function SavedReplyForm({ mailboxId, current, choices }) {
    const Editor = useEditorModule()?.Editor;
    const [name, setName] = useState(current ? current.name : '');
    const [text, setText] = useState(current ? (current.isMarkdown ? (current.textMarkdown ?? '') : current.text) : '');
    // Rich text written before Markdown stays so, unless switched.
    const [markdown, setMarkdown] = useState(current ? current.isMarkdown : true);
    const [parentId, setParentId] = useState(current ? (current.parentId || '') : '');
    const [isGlobal, setGlobal] = useState(current ? current.isGlobal : false);
    const [isDefault, setDefault] = useState(current ? current.isDefault : false);
    const [asWritten, setAsWritten] = useState(current ? current.asWritten : false);
    // Its files: kept ones ({ id, name, size, url }) and those attached now ({ key, name, size, blobId, uploading }).
    const [files, setFiles] = useState(current ? current.files : []);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(null);
    const input = useRef(null);
    useEffect(() => {
        if (!current) {
            document.getElementById('saved_reply_name').focus();
        }
    }, []);

    // Not under itself or what's under it.
    const parents = [];
    let skipping = null;
    for (const item of savedReplies.value) {
        if (skipping !== null && item.depth > skipping) {
            continue;
        }
        skipping = null;
        if (current && item.id === current.id) {
            skipping = item.depth;
            continue;
        }
        parents.push(item);
    }

    const attach = list => {
        for (const file of list) {
            if (files.length >= 20) {
                toast(label('too_many_files', { attribute: label('attachments'), max: 20 }), 'danger');
                break;
            }
            if (file.size > choices.maxFileSize) {
                toast(label('file_too_large', { attribute: file.name, max: Math.floor(choices.maxFileSize / 1024) }), 'danger');
                continue;
            }
            const key = 'n' + (++fileKey);
            const change = patch => setFiles(now => now.map(one => one.key === key ? { ...one, ...patch } : one));
            upload(file).then(blob => change({ blobId: blob.blobId, uploading: false }), () => {
                setFiles(now => now.filter(one => one.key !== key));
                toast(label('error'), 'danger');
            });
            setFiles(now => [...now, { key, name: file.name, size: file.size, blobId: null, uploading: true }]);
        }
    };
    const removeFile = file => setFiles(now => now.filter(one => one !== file));

    const textId = 'saved_reply_text';
    const toMarkdown = () => {
        const value = switchToMarkdown(textId);
        if (value !== null) {
            setText(value);
            setMarkdown(true);
        }
    };

    const submit = async event => {
        event.preventDefault();
        if (busy || files.some(file => file.uploading)) {
            return;
        }
        setBusy('save');
        const properties = {
            name, parentId: parentId || null, isGlobal, isDefault, asWritten,
            [markdown ? 'textMarkdown' : 'text']: text,
            files: files.map(file => file.id ? { id: file.id } : { blobId: file.blobId, name: file.name }),
        };
        let refused = null;
        try {
            const answers = await api([['SavedReply/set', current ? { mailboxId, update: { [current.id]: properties } } : { mailboxId, create: { reply: properties } }, 's']]);
            const answer = result(answers, 's');
            refused = current ? (answer.notUpdated && answer.notUpdated[current.id]) || null : (answer.notCreated && answer.notCreated.reply) || null;
        } catch (error) {
            refused = { description: label('error_occurred') };
        }
        setBusy(null);
        setErrors(refused && refused.messages ? refused.messages : {});
        if (!refused) {
            navigate(listUrl(), label('saved'));
            return;
        }
        if (!refused.messages) {
            toast(why(refused), 'danger');
            return;
        }
        const first = document.getElementById(refused.messages.name ? 'saved_reply_name' : 'saved_reply_attach');
        first && first.focus();
    };
    const remove = async () => {
        if (!(await confirm({ title: label('delete_saved_reply'), confirm: label('delete'), tone: 'danger' }))) {
            return;
        }
        setBusy('delete');
        try {
            const answer = result(await api([['SavedReply/set', { mailboxId, destroy: [current.id] }, 's']]), 's');
            if (answer.notDestroyed && answer.notDestroyed[current.id]) {
                throw new Error();
            }
        } catch (error) {
            setBusy(null);
            toast(label('error_occurred'), 'danger');
            return;
        }
        navigate(listUrl(), label('saved_reply_deleted'));
    };

    return html`<form id="page-form" class="settings-form" onSubmit=${submit}>
        <${FormSection} title=${current ? current.name : label('new_saved_reply')} level=${3}>
            <${Field} label=${label('name')} for="saved_reply_name" layout="row" error=${errors.name || null}>
                <input class="f-input" id="saved_reply_name" maxLength="75" required value=${name}
                    aria-invalid=${errors.name ? 'true' : undefined} aria-describedby=${described('saved_reply_name', false, errors.name)}
                    onInput=${event => setName(event.currentTarget.value)} />
            <//>
            <${Field} label=${label('reply_text')} for=${textId} description=${label('reply_text_help')}>
                <div aria-busy=${!Editor ? 'true' : undefined}>
                    ${Editor && html`<${Editor} id=${textId} value=${text} mode=${markdown ? 'markdown' : 'rich'} rows=${8}
                        messages=${editorMessages()} extras=${varsMenu(choices.editorVars, textId)} wrapper=${{ class: 'tallport-editor', 'data-upload-url': choices.uploadUrl }}
                        aria-describedby=${textId + '-description'} onInput=${event => setText(event.currentTarget.value)} />`}
                </div>
            <//>
            ${!markdown && Editor && html`<div class="f-row editor-switch">
                <${Button} size="small" onClick=${toMarkdown} aria-describedby="saved_reply_switch-note">${label('switch_markdown')}<//>
                <span class="f-help" id="saved_reply_switch-note">${label('before_markdown')}</span>
            </div>`}
            <div class="f-field">
                <span class="f-label" id="saved_reply_files-label">${label('attachments')}</span>
                ${files.length ? html`<div class="f-row saved-reply-files" role="list" aria-labelledby="saved_reply_files-label">
                    ${files.map(file => html`<span role="listitem" key=${file.id || file.key}>
                        <${Attachment} href=${file.url} target=${file.url ? '_blank' : undefined} detail=${size(file.size)}
                            leading=${file.uploading ? html`<${Spinner} />` : html`<${Icon} name="paperclip" aria-hidden="true" />`}
                            actionsLabel=${file.name}
                            actions=${html`<button type="button" class="f-button f-button--ghost f-button--icon f-button--small" aria-label=${label('remove_name', { name: file.name })}
                                title=${label('remove')} onClick=${() => removeFile(file)}><${Icon} name="x" aria-hidden="true" /></button>`}>${file.name}<//>
                    </span>`)}
                </div>` : null}
                <div>
                    <${Button} id="saved_reply_attach" aria-describedby=${errors.files ? 'saved_reply_attach-error' : undefined} onClick=${() => input.current.click()}>
                        <${Icon} name="paperclip" aria-hidden="true" /> ${label('attach_files')}
                    <//>
                    <input type="file" multiple hidden ref=${input} onChange=${event => {
                        attach([...event.target.files]);
                        event.target.value = '';
                    }} />
                </div>
                ${errors.files && html`<p class="f-error" id="saved_reply_attach-error">${errors.files}</p>`}
            </div>
            <${Field} label=${label('category')} for="saved_reply_parent" layout="row" description=${label('category_help')}>
                <${Select} id="saved_reply_parent" value=${parentId} aria-describedby="saved_reply_parent-description" onChange=${event => setParentId(event.currentTarget.value)}>
                    <option value="">—</option>
                    ${parents.map(item => html`<option key=${item.id} value=${item.id}>${'  '.repeat(item.depth) + item.name}</option>`)}
                <//>
            <//>
            ${[
                ['saved_reply_global', 'global', 'global_help', isGlobal, setGlobal],
                ['saved_reply_default', 'default_reply', 'default_reply_help', isDefault, setDefault],
                ['saved_reply_as_written', 'dont_translate', 'dont_translate_help', asWritten, setAsWritten],
            ].map(([id, title, help, checked, set]) => html`<div class="f-choice" key=${id}>
                <label class="f-check"><input type="checkbox" role="checkbox" id=${id} checked=${checked} aria-describedby=${id + '-choice-description'}
                    onChange=${event => set(event.currentTarget.checked)} /><span>${label(title)}</span></label>
                <p class="f-help f-choice__description" id=${id + '-choice-description'}>${label(help)}</p>
            </div>`)}
        <//>
        ${current && html`<${FormSection} title=${label('danger_zone')} level=${3}>
            <div class="f-form-row">
                <p class="f-help">${label('delete_saved_reply')}</p>
                <${Button} variant="danger" aria-busy=${busy === 'delete' ? 'true' : undefined} onClick=${remove}>${label('delete')}<//>
            </div>
        <//>`}
        <footer class="f-form-row settings-form__actions">
            <a class="f-button f-button--ghost" href=${listUrl()} onClick=${go}>${label('cancel')}</a>
            <${Button} type="submit" variant="primary" aria-busy=${busy === 'save' ? 'true' : undefined}
                disabled=${files.some(file => file.uploading)}>${label('save')}<//>
        </footer>
    </form>`;
}
