import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Button, Field, FormSection, Menu, MenuGroup, MenuItem, Select, Switch, confirm } from 'fruitui/preact';
import { appConfig, label } from './config.js';
import { api, byId, result } from './api.js';
import { editorMessages, useEditorModule } from './composer.js';
import { described, loadSettings, mailboxRoute, settings, toast, why } from './mailboxsettings.js';

/*
 * A mailbox's Greeting and Auto Reply (the page's messages as 'messages', with their choices),
 * drawn by router.js (routes()), each saved with its button with
 * AutomaticMessages/set: the mailbox's message in languages, then a group per channel the mailbox
 * has (the mailbox's, its own in languages too, or none). Languages are added and removed on the
 * page, and saved with it; Translate from Default (AutomaticMessages/translate) fills them in.
 */

/** The channels whose greeting has a line on when it shows. */
const GREETING_FOOTERS = ['webchat', 'telegram', 'matrix'];

/** The page's messages (AutomaticMessages/get), and what the pages offer. */
const messages = signal(null);
let choices = null;
let messagesFrom = null;

/** The page's data and its messages: page, its ID (only its own). */
function load(page) {
    const data = loadSettings(page);
    if (data && data !== messagesFrom) {
        messagesFrom = data;
        try {
            const answer = result(byId(data.methodResponses), 'messages');
            messages.value = answer.list[0] || null;
            choices = answer.choices;
        } catch (error) {
            messages.value = null;
        }
    }
    return data;
}

/** Greeting or Auto Reply (kind: its property), as mailboxPage() opens it. */
function messagesPage(current, kind, Content) {
    return {
        current,
        calls: id => [['AutomaticMessages/get', { ids: [id], properties: [kind, 'canTranslate'] }, 'messages']],
        fullTitle: (mailbox, item) => item.label + ' - ' + mailbox.name,
        content: () => html`<div class="mailbox-settings-host"><${Content} /></div>`,
    };
}

/** The addresses drawn here: Greeting and Auto Reply, in place of the mailbox's other pages. */
export function routes() {
    const urls = appConfig().urls;
    mailboxRoute(urls.mailbox_greeting, messagesPage('mailboxes.greeting', 'greeting', MailboxGreeting));
    mailboxRoute(urls.mailbox_auto_reply, messagesPage('mailboxes.auto_reply', 'autoReply', MailboxAutoReply));
}

/** A text's first line, as a version's row shows it (HTML as its text). */
function firstLine(value, isHtml) {
    const text = isHtml ? textOf(value) : String(value || '');
    return (text.trim().split('\n')[0] || '').trim();
}

/** HTML as plain text, its paragraphs and line breaks kept. */
function textOf(value) {
    return new DOMParser().parseFromString(String(value || '').replace(/<br\s*\/?>|<\/p>/gi, '\n'), 'text/html').body.textContent.trim();
}

/** A group's versions as saved: a chat's text, or an email's subject and message (and whether it's written in Markdown). */
function versions(texts, editor) {
    return Object.entries(texts).map(([language, text]) => (editor
        ? { language, subject: text.subject, message: text.isMarkdown ? (text.messageMarkdown ?? '') : text.message, markdown: text.isMarkdown, switched: false }
        : { language, text }));
}

/** The page's groups as saved: the mailbox's first, then its channels'. */
function groupsOf(kind, saved) {
    const page = saved[kind];
    const greeting = kind === 'greeting';
    const base = greeting ? 'greeting' : 'auto-reply';
    return [
        { key: 'mailbox', editor: !greeting, subject: !greeting && page.hasSubject, base, mode: greeting ? page.mode : null, versions: versions(page.texts, !greeting) },
        ...page.channels.map(channel => ({
            key: channel.key, label: channel.label, editor: !!channel.isEmail, subject: !!channel.isEmail, base: base + '-' + channel.key, mode: channel.mode,
            versions: versions(channel.texts, !!channel.isEmail),
        })),
    ];
}

/** A version's text as the page sends it. */
function textOut(group, version) {
    if (!group.editor) {
        return version.text;
    }
    return { ...(group.subject ? { subject: version.subject } : {}), [version.markdown || version.switched ? 'messageMarkdown' : 'message']: version.message };
}

/** Whether a version has no text yet (an email's message in Markdown as written, in HTML as its text). */
const isEmpty = (group, version) => {
    if (!group.editor) {
        return !String(version.text || '').trim();
    }
    return version.markdown || version.switched ? !String(version.message || '').trim() : textOf(version.message) === '';
};

/** Greeting: the mailbox's (built-in, its own or none) and each channel's that can greet. */
function MailboxGreeting() {
    const data = load('mailboxes.greeting');
    return data && messages.value && messages.value.greeting ? html`<${MessagesForm} kind="greeting" saved=${messages.value} />` : null;
}

/** Auto Reply: the mailbox's (its switch for all channels) and each channel's. */
function MailboxAutoReply() {
    const data = load('mailboxes.auto_reply');
    return data && messages.value && messages.value.autoReply ? html`<${MessagesForm} kind="autoReply" saved=${messages.value} />` : null;
}

function MessagesForm({ kind, saved }) {
    const greeting = kind === 'greeting';
    const [groups, setGroups] = useState(() => groupsOf(kind, saved));
    const [enabled, setEnabled] = useState(() => (greeting ? true : saved.autoReply.isEnabled));
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(null);
    const focusNext = useRef(null);
    const Editor = useEditorModule()?.Editor;
    const names = Object.fromEntries(choices.languages.map(language => [language.code, language.name]));
    const nameOf = language => (language === 'default' ? label('default_version') : names[language] || language);
    const mailbox = groups[0];
    // The mailbox's own versions can't be changed while its auto reply is off.
    const off = !greeting && !enabled;

    useEffect(() => {
        // From a channel's page (#greeting-telegram): its choice, once the page has shown.
        const section = window.location.hash ? document.getElementById(window.location.hash.slice(1)) : null;
        const select = section && section.querySelector('select');
        select && setTimeout(() => select.focus());
    }, []);
    useEffect(() => {
        if (focusNext.current) {
            const target = document.getElementById(focusNext.current);
            focusNext.current = null;
            target && target.querySelector('summary').focus();
        }
    });

    const change = (key, update) => setGroups(previous => previous.map(group => (group.key === key ? { ...group, ...update(group) } : group)));
    const changeVersion = (key, language, values) => change(key, group => ({ versions: group.versions.map(version => (version.language === language ? { ...version, ...values } : version)) }));
    const chooseMode = (group, mode) => change(group.key, current => {
        const own = current.versions[0];
        const source = mailbox.versions[0];
        // Its own, still empty: starting from the mailbox's.
        if (mode !== 'own' || !isEmpty(current, own) || isEmpty(mailbox, source)) {
            return { mode };
        }
        const copied = current.editor ? { subject: source.subject, message: source.message, markdown: source.markdown || source.switched, switched: false }
            : { text: mailbox.editor && !(source.markdown || source.switched) ? textOf(source.message) : (mailbox.editor ? source.message : source.text) };
        return { mode, versions: [{ ...own, ...copied }, ...current.versions.slice(1)] };
    });
    const add = (group, language) => {
        const first = group.versions[0];
        focusNext.current = group.base + '--' + language;
        change(group.key, current => ({ versions: [...current.versions, { ...first, language, markdown: first.markdown || first.switched, switched: false, open: true }] }));
    };
    const remove = async (group, version) => {
        const name = nameOf(version.language);
        if (!(await confirm({ title: label('remove_version_title', { language: name }), message: label('remove_version_help'), confirm: label('remove'), tone: 'danger' }))) {
            return;
        }
        focusNext.current = group.base + '--default';
        change(group.key, current => ({ versions: current.versions.filter(item => item.language !== version.language) }));
    };
    const translate = async group => {
        const source = group.versions[0];
        const targets = group.versions.slice(1);
        if (isEmpty(group, source)) {
            toast(label('write_default_first'), 'danger');
            return;
        }
        const list = new Intl.ListFormat(appConfig().locale, { type: 'conjunction' }).format(targets.map(version => nameOf(version.language)));
        if (!(await confirm({ title: label('translate_into', { languages: list }), message: label('translate_replaces'), confirm: label('translate_confirm') }))) {
            return;
        }
        const format = group.editor ? (source.markdown || source.switched ? 'markdown' : 'html') : 'text';
        const message = group.editor ? source.message : source.text;
        const subject = group.subject ? source.subject : null;
        setBusy('translate-' + group.key);
        // A request per language at once: each is a while.
        const answers = await Promise.all(targets.map(async version => {
            try {
                return result(await api([['AutomaticMessages/translate', { mailboxId: saved.id, message, subject, format, languages: [version.language] }, 't']]), 't');
            } catch (error) {
                return { error: label('error_occurred') };
            }
        }));
        setBusy(null);
        targets.forEach((version, index) => {
            const translation = answers[index].translations ? answers[index].translations[version.language] : null;
            if (!translation) {
                return;
            }
            if (group.editor) {
                const id = group.base + '--' + version.language + '-message';
                window.dispatchEvent(new CustomEvent('fruit-editor-set', { detail: { target: id, [format]: translation.message } }));
                const field = document.getElementById(id);
                changeVersion(group.key, version.language, { message: field ? field.value : translation.message, ...(subject !== null ? { subject: translation.subject ?? version.subject } : {}) });
            } else {
                changeVersion(group.key, version.language, { text: translation.message });
            }
        });
        const failed = answers.find(answer => answer.error);
        if (failed) {
            toast(failed.error, 'danger');
            return;
        }
        toast(label('translated_into', { languages: list }));
    };
    const submit = async event => {
        event.preventDefault();
        setBusy('save');
        const texts = group => Object.fromEntries(group.versions.map(version => [version.language, textOut(group, version)]));
        const channels = Object.fromEntries(groups.slice(1).map(group => [group.key, { mode: group.mode, texts: texts(group) }]));
        const patch = greeting
            ? { greeting: { mode: mailbox.mode, texts: texts(mailbox), channels } }
            : { autoReply: { isEnabled: enabled, ...(enabled ? { texts: texts(mailbox) } : {}), channels } };
        const id = saved.id;
        let refused = null;
        try {
            const answers = await api([
                ['AutomaticMessages/set', { update: { [id]: patch } }, 's'],
                ['AutomaticMessages/get', { ids: [id], properties: [kind, 'canTranslate'] }, 'g'],
                ['MailboxSettings/get', { ids: [id], properties: ['pages'] }, 'p'],
            ]);
            const answer = result(answers, 's');
            refused = answer.notUpdated && answer.notUpdated[id] ? answer.notUpdated[id] : null;
            const pages = result(answers, 'p').list[0];
            if (!refused && pages && settings.value) {
                settings.value = { ...settings.value, pages: pages.pages };
            }
        } catch (error) {
            refused = { description: label('error_occurred') };
        }
        setBusy(null);
        const found = refused && refused.messages ? refused.messages : {};
        setErrors(found);
        if (!refused) {
            toast(label('settings_saved'));
            return;
        }
        if (!refused.messages) {
            toast(why(refused), 'danger');
            return;
        }
        // Each refused version open, the first one's field focused.
        const fields = Object.keys(found).map(key => {
            const [, group, language, part] = key.split('/');
            const base = (groups.find(item => item.key === group) || {}).base;
            const version = base && document.getElementById(base + '--' + language);
            if (version) {
                version.open = true;
            }
            return base + '--' + language + (part === 'subject' ? '-subject' : '-message');
        });
        const first = fields.map(id => document.getElementById(id)).find(Boolean);
        if (first) {
            const editor = first.closest('.f-editor');
            const text = editor && editor.querySelector('[role=textbox]');
            (text || first).focus();
        }
    };

    const groupProps = group => ({
        group, kind, choices, Editor, errors, busy, nameOf, canTranslate: saved.canTranslate, change: changeVersion, add, remove, translate,
        disabled: group.key === 'mailbox' && off,
    });
    const channels = groups.slice(1);
    return html`<form id="page-form" class="settings-form" onSubmit=${submit}>
        ${greeting ? html`
            <${FormSection} title=${label('mailbox_greeting')} level=${3} footer=${label('greeting_footer')}>
                <fieldset class="f-fieldset">
                    <legend class="f-sr-only">${label('mailbox_greeting')}</legend>
                    ${['tallport', 'own', 'off'].map(mode => {
                        const id = 'greeting-mode-' + mode;
                        const radio = html`<label class="f-check">
                            <input type="radio" role="radio" id=${id} name="greeting_mode" value=${mode} checked=${mailbox.mode === mode}
                                aria-describedby=${mode === 'tallport' ? id + '-choice-description' : undefined}
                                onChange=${() => change('mailbox', () => ({ mode }))} />
                            <span>${label('greeting_' + mode)}</span>
                        </label>`;
                        return mode === 'tallport' ? html`<div class="f-choice" key=${mode}>${radio}<p class="f-help f-choice__description" id=${id + '-choice-description'}>${label('greeting_tallport_help')}</p></div>` : radio;
                    })}
                </fieldset>
            <//>
            ${mailbox.mode === 'own' && html`<${FormSection} title=${label('your_greeting')} level=${3}><${Versions} ...${groupProps(mailbox)} /><//>`}
        ` : html`
            <${FormSection} title=${label('mailbox_auto_reply')} level=${3} footer=${label('auto_reply_footer')}>
                <${Field} label=${label('send_auto_reply')} for="auto_reply_enabled" layout="row" description=${label('send_auto_reply_help')}>
                    <${Switch} id="auto_reply_enabled" checked=${enabled} aria-describedby="auto_reply_enabled-description" onChange=${event => setEnabled(event.currentTarget.checked)} />
                <//>
                <${Versions} ...${groupProps(mailbox)} />
            <//>`}
        ${channels.map(group => html`<${ChannelGroup} key=${group.key} greeting=${greeting} mailboxOff=${greeting ? mailbox.mode === 'off' : off}
            chooseMode=${chooseMode} ...${groupProps(group)} />`)}
        ${!channels.length && html`<p class="f-help">${label(greeting ? 'no_greeting_channels' : 'no_channels')}</p>`}
        <footer class="f-form-row settings-form__actions">
            <${Button} type="submit" variant="primary" aria-busy=${busy === 'save' ? 'true' : undefined}>${label('save')}<//>
        </footer>
    </form>`;
}

/** A channel's choice (the mailbox's, its own or none), and its own versions while it has them. */
function ChannelGroup({ greeting, mailboxOff, chooseMode, ...props }) {
    const group = props.group;
    const id = (greeting ? 'greeting-' : 'auto-reply-') + group.key;
    const noteShown = group.mode === 'mailbox' && mailboxOff;
    return html`<${FormSection} id=${id} title=${group.label} level=${3} footer=${greeting && GREETING_FOOTERS.includes(group.key) ? label('greeting_footer_' + group.key) : null}>
        <${Field} label=${label(greeting ? 'greeting' : 'auto_reply_title')} for=${id + '-mode'} layout="row">
            <${Select} id=${id + '-mode'} value=${group.mode} aria-describedby=${noteShown ? id + '-mode-note' : undefined} onChange=${event => chooseMode(group, event.currentTarget.value)}>
                <option value="mailbox">${label('mode_mailbox')}</option>
                <option value="own">${label('mode_own')}</option>
                <option value="off">${label('none')}</option>
            <//>
            ${noteShown && html`<p class="f-help" id=${id + '-mode-note'}>${label(greeting ? 'greeting_off_note' : 'auto_reply_off_note')}</p>`}
        <//>
        ${group.mode === 'own' && html`<${Versions} ...${props} />`}
    <//>`;
}

/** A group's versions, Default first, each a row opening to edit it; Add Language and Translate from Default below. */
function Versions(props) {
    const { group, choices, disabled, canTranslate, busy, add, translate } = props;
    const missing = choices.languages.filter(language => !group.versions.some(version => version.language === language.code));
    return html`
        ${group.versions.map(version => html`<${Version} key=${version.language} version=${version} ...${props} />`)}
        <div class="f-form-row settings-version-add">
            ${missing.length > 0 && html`<${Menu} title=${label('add_language')} trigger=${html`${label('add_language')}<span class="f-menu__chevron" aria-hidden="true"></span>`}
                triggerProps=${{ 'aria-disabled': disabled ? 'true' : undefined }}>
                ${missing.map(language => html`<${MenuItem} key=${language.code} onClick=${() => !disabled && add(group, language.code)}>${language.option}<//>`)}
            <//>`}
            ${canTranslate && group.versions.length > 1 && html`<${Button} disabled=${disabled} aria-busy=${busy === 'translate-' + group.key ? 'true' : undefined}
                onClick=${() => translate(group)}>${label('translate_default')}<//>`}
        </div>`;
}

/** The editor's Insert Variable menu: puts {%name%} in the editor (id). */
export function varsMenu(editorVars, id) {
    const insert = name => window.dispatchEvent(new CustomEvent('fruit-editor-insert', { detail: { target: id, html: '{%' + name + '%}', markdown: '{%' + name + '%}' } }));
    return editorVars.length ? html`<${Menu} title=${label('insert_variable')} class="editor-vars"
        trigger=${html`${label('insert_variable')}<span class="f-menu__chevron" aria-hidden="true"></span>`} triggerProps=${{ class: 'f-button--ghost' }}>
        ${editorVars.map(item => html`<${MenuGroup} key=${item.label} label=${item.label}>
            ${item.vars.map(variable => html`<${MenuItem} key=${variable.name} onClick=${() => insert(variable.name)}>${variable.label}<//>`)}
        <//>`)}
    <//>` : null;
}

/** Switches the editor (id) to Markdown, focused: its text in Markdown, or null when it refused (disabled or read-only). */
export function switchToMarkdown(id) {
    window.dispatchEvent(new CustomEvent('fruit-editor-mode', { detail: { target: id, mode: 'markdown' } }));
    const field = document.getElementById(id);
    const editor = field && field.closest('.f-editor');
    if (!editor || editor.dataset.fruitMode !== 'markdown') {
        return null;
    }
    const text = editor.querySelector('[role=textbox]');
    text && text.focus();
    return field.value;
}

/** One version: its row shows its language and first line; open, its subject (for email) and message, and Remove. */
function Version({ group, version, choices, Editor, errors, disabled, nameOf, change, remove, kind }) {
    const id = group.base + '--' + version.language;
    const prefix = kind + '/' + group.key + '/' + version.language;
    const messageError = errors[prefix] || null;
    const subjectError = errors[prefix + '/subject'] || null;
    const markdown = version.markdown || version.switched;
    const preview = group.editor ? firstLine(version.message, !markdown) : firstLine(version.text, false);
    const set = values => change(group.key, version.language, values);
    const messageId = id + '-message';
    const toMarkdown = () => {
        const message = switchToMarkdown(messageId);
        if (message !== null) {
            set({ switched: true, message });
        }
    };
    const vars = varsMenu(choices.editorVars, messageId);
    return html`<details class="f-disclosure settings-version" id=${id} data-group=${group.key} data-language=${version.language}
        open=${version.open || group.versions.length === 1}>
        <summary><span>${nameOf(version.language)}</span><span class="f-form-row__value">${preview}</span></summary>
        <div class="settings-version__fields">
            ${group.subject && html`<${Field} label=${label('subject_field')} for=${id + '-subject'} description=${label('for_email')} error=${subjectError}>
                <input class="f-input" id=${id + '-subject'} maxLength=${group.key === 'mailbox' && version.language === 'default' ? 128 : 255} value=${version.subject}
                    disabled=${disabled} aria-invalid=${subjectError ? 'true' : undefined} aria-describedby=${described(id + '-subject', true, subjectError)}
                    onInput=${event => set({ subject: event.currentTarget.value })} />
            <//>`}
            ${group.editor ? html`
                <${Field} label=${label('message_field')} for=${messageId} class="auto_reply_message-editor" error=${messageError}
                    description=${markdown ? label('markdown_vars') : label('vars_filled')}>
                    <div aria-busy=${!Editor ? 'true' : undefined}>
                        ${Editor && html`<${Editor} id=${messageId} value=${version.message} mode=${version.markdown ? 'markdown' : 'rich'} rows=${8}
                            messages=${editorMessages()} extras=${vars} wrapper=${{ class: 'tallport-editor', 'data-upload': 'page' }} disabled=${disabled}
                            aria-invalid=${messageError ? 'true' : undefined} aria-describedby=${described(messageId, true, messageError)}
                            onInput=${event => set({ message: event.currentTarget.value })} />`}
                    </div>
                <//>
                ${!version.markdown && Editor && html`<div class="f-row editor-switch">
                    ${!version.switched && html`<${Button} size="small" disabled=${disabled} onClick=${toMarkdown} aria-describedby=${id + '-switch-note'}>${label('switch_markdown')}<//>`}
                    <span class="f-help" id=${id + '-switch-note'}>${version.switched ? label('switched_markdown') : label('before_markdown')}</span>
                </div>`}
            ` : html`
                <${Field} label=${label('message_field')} for=${messageId} description=${label('plain_vars')} error=${messageError}>
                    <textarea class="f-input f-textarea" id=${messageId} rows="3" maxLength="1000" value=${version.text} disabled=${disabled}
                        aria-invalid=${messageError ? 'true' : undefined} aria-describedby=${described(messageId, true, messageError)}
                        onInput=${event => set({ text: event.currentTarget.value })}></textarea>
                <//>`}
            ${version.language !== 'default' && html`<div>
                <${Button} variant="danger" size="small" disabled=${disabled} onClick=${() => remove(group, version)}>${label('remove_version', { language: nameOf(version.language) })}<//>
            </div>`}
        </div>
    </details>`;
}
