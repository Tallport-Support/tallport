import { html } from 'htm/preact';
import { useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Alert, Badge, Button, Checkbox, CopyButton, Field, FormSection, Menu, MenuGroup, MenuItem, Select, Switch, TokenField, confirm } from 'fruitui/preact';
import { appConfig, label } from './config.js';
import { api, byId, result } from './api.js';
import { Icon } from './icons.js';
import { editorMessages, tokens, useEditorModule } from './composer.js';
import { load as loadPage } from './router.js';
import { described, go, loadSettings, mailboxRoute, settings, toast, why } from './mailboxsettings.js';

/*
 * A mailbox's Email, a channel like the others (its page's data: emailTab), drawn by router.js
 * (routes()): its tabs, what it can't do yet, and the open tab: Address (saved with its button:
 * what its emails to customers say goes to customers), Sending or Fetching (saved as they change,
 * each with its test), with MailboxEmail/get (and what the tabs offer: choices), /set and its
 * other methods.
 */

/** The mailbox's Email (MailboxEmail/get), the open tab's properties, and what the tabs offer. */
const email = signal(null);
let choices = null;
let emailFrom = null;

/** Each tab's properties (App\Jmap\Types\MailboxEmail::TAB_PROPERTIES), besides those every tab shows. */
const TAB_PROPERTIES = {
    address: ['email', 'aliases', 'aliasesReply', 'fromName', 'fromNameCustom', 'autoBcc', 'emailHeader', 'signature', 'signatureMarkdown', 'automaticMessages'],
    sending: ['email', 'sendingMethod', 'smtpServer', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption', 'serviceSettings', 'webhookUrls', 'sendingOauth', 'sendTestTo'],
    fetching: [
        'email', 'fetchingProtocol', 'fetchingServer', 'fetchingPort', 'fetchingUsername', 'fetchingPassword', 'fetchingEncryption', 'imapFolders',
        'validateCertificate', 'sentFolder', 'afterFetch', 'afterFetchFolder', 'fetchingOauth',
    ],
};

function load() {
    const data = loadSettings('mailboxes.email');
    if (data && data !== emailFrom) {
        emailFrom = data;
        try {
            const answer = result(byId(data.methodResponses), 'email');
            email.value = answer.list[0] || null;
            choices = answer.choices;
        } catch (error) {
            email.value = null;
        }
    }
    return data;
}

/** A tab of the mailbox's Email, as mailboxPage() opens it: one the user may open. */
function tabPage(tab) {
    return {
        current: 'mailboxes.email',
        data: { emailTab: tab },
        calls: id => [['MailboxEmail/get', { ids: [id], properties: ['tabs', 'canSend', 'canReceive', 'myRights', ...TAB_PROPERTIES[tab]] }, 'email']],
        allowed: () => {
            load();
            return Boolean(email.value && email.value.tabs.some(item => item.id === tab));
        },
        content: () => html`<div class="mailbox-settings-host"><${MailboxEmail} /></div>`,
    };
}

/** The addresses drawn here: its tabs, in place of one another and of the mailbox's other pages. */
export function routes() {
    const urls = appConfig().urls;
    mailboxRoute(urls.mailbox_email, tabPage('address'));
    mailboxRoute(urls.mailbox_email_sending, tabPage('sending'));
    mailboxRoute(urls.mailbox_email_fetching, tabPage('fetching'));
}

/**
 * Saves a change and gets the tab's properties again, and the list of the mailbox's pages (whose
 * Email value may change): null, or why it was refused ({ messages, description }).
 */
async function save(patch) {
    const id = email.value.id;
    try {
        const answers = await api([
            ['MailboxEmail/set', { update: { [id]: patch } }, 's'],
            ['MailboxEmail/get', { ids: [id], properties: Object.keys(email.value).filter(name => name !== 'id') }, 'g'],
            ['MailboxSettings/get', { ids: [id], properties: ['pages'] }, 'p'],
        ]);
        const answer = result(answers, 's');
        const saved = result(answers, 'g').list[0];
        if (saved) {
            email.value = { ...email.value, ...saved };
        }
        const pages = result(answers, 'p').list[0];
        if (pages && settings.value) {
            settings.value = { ...settings.value, pages: pages.pages };
        }
        return answer.notUpdated && answer.notUpdated[id] ? answer.notUpdated[id] : null;
    } catch (error) {
        return { description: label('error_occurred') };
    }
}

/** One of its other methods (a test, its folders, new webhook URLs, disconnecting OAuth); a refusal throws. */
async function call(name, args = {}) {
    return result(await api([[name, { mailboxId: email.value.id, ...args }, 'c']]), 'c');
}

const tabUrl = id => (email.value.tabs.find(tab => tab.id === id) || {}).url;

/** A mailbox's Email: its tabs, what it can't do yet, and the open tab. */
function MailboxEmail() {
    const data = load();
    const current = email.value;
    if (!data || !data.emailTab || !current) {
        return null;
    }
    const Tab = { address: AddressTab, sending: SendingTab, fetching: FetchingTab }[data.emailTab];
    return html`
        <nav id="connection-settings" class="f-section-nav connection-nav" aria-label=${label('email')}>
            ${current.tabs.map(tab => html`<a key=${tab.id} href=${tab.url} onClick=${go} aria-current=${tab.id === data.emailTab ? 'page' : undefined}>${tab.id !== data.emailTab && tab.needsAttention
                ? html`<${Icon} name="triangle-alert" class="f-icon connection-nav__warning" />${tab.label}<span class="f-sr-only">, ${label('needs_attention')}</span>`
                : tab.label}</a>`)}
        </nav>
        <${Warnings} tab=${data.emailTab} />
        <${Tab} key=${current.id} choices=${choices} />`;
}

/** What it can't do yet, and a way to set it up (not on that very tab), for those who may. */
function Warnings({ tab }) {
    const current = email.value;
    const [closed, setClosed] = useState([]);
    if (!current.myRights.mayChangeConnection || !current.email) {
        return null;
    }
    const warnings = [];
    if (tab !== 'sending' && !current.canSend) {
        warnings.push({ id: 'sending', title: label('cant_send'), text: label('cant_send_help'), action: label('set_up_sending') });
    }
    if (tab !== 'fetching' && !current.canReceive) {
        warnings.push({ id: 'fetching', title: label('cant_receive'), text: label('cant_receive_help', { email: current.email }), action: label('set_up_fetching') });
    }
    return warnings.filter(warning => !closed.includes(warning.id)).map(warning => html`<${Alert} key=${warning.id} tone="warning" class="flash-alert" actions=${html`
        ${tabUrl(warning.id) && html`<a class="f-button f-button--small" href=${tabUrl(warning.id)} onClick=${go}>${warning.action}</a>`}
        <button type="button" class="f-button f-button--ghost f-button--icon f-button--small" aria-label=${label('close')}
            onClick=${() => setClosed(list => [...list, warning.id])}><${Icon} name="x" /></button>`}>
        <p><strong>${warning.title}</strong></p>
        <p>${warning.text}</p>
    <//>`);
}

const defaultHeader = () => '-- ' + label('reply_above') + ' --';

/**
 * Address: its address and aliases, and what its emails to customers say (From name, Auto Bcc, the
 * header above replies, the signature in Markdown or, written before, rich text), saved with its
 * button; its automatic messages below.
 */
function AddressTab({ choices }) {
    const current = email.value;
    const rights = current.myRights;
    const [form, setForm] = useState(() => ({
        email: current.email || '', aliases: current.aliases, aliasesReply: current.aliasesReply, fromName: current.fromName,
        fromNameCustom: current.fromNameCustom, autoBcc: current.autoBcc, headerOn: !!current.emailHeader, emailHeader: current.emailHeader || '',
    }));
    // What the header becomes when switched on again.
    const header = useRef(current.emailHeader || defaultHeader());
    const markdown = current.signatureMarkdown !== null && current.signatureMarkdown !== undefined;
    const signature = useRef(markdown ? current.signatureMarkdown : current.signature);
    const [switched, setSwitched] = useState(false);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const Editor = useEditorModule()?.Editor;
    const set = (name, value) => setForm(previous => ({ ...previous, [name]: value }));
    const error = name => errors[name] || null;
    const toggleHeader = on => setForm(previous => {
        if (!on && previous.emailHeader) {
            header.current = previous.emailHeader;
        }
        return { ...previous, headerOn: on, emailHeader: on ? header.current : '' };
    });
    const toMarkdown = () => {
        window.dispatchEvent(new CustomEvent('fruit-editor-mode', { detail: { target: 'signature', mode: 'markdown' } }));
        const field = document.getElementById('signature');
        const editor = field && field.closest('.f-editor');
        // Refused (disabled or read-only): it stays as it is.
        if (!editor || editor.dataset.fruitMode !== 'markdown') {
            return;
        }
        setSwitched(true);
        const text = editor.querySelector('[role=textbox]');
        text && text.focus();
    };
    const insert = name => window.dispatchEvent(new CustomEvent('fruit-editor-insert', { detail: { target: 'signature', html: '{%' + name + '%}', markdown: '{%' + name + '%}' } }));
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        const patch = {};
        if (rights.mayChangeAddress) {
            patch.email = form.email.trim();
        }
        if (rights.mayChangeSettings) {
            Object.assign(patch, {
                aliases: form.aliases, aliasesReply: form.aliasesReply, fromName: form.fromName, fromNameCustom: form.fromNameCustom,
                autoBcc: form.autoBcc, emailHeader: form.headerOn ? form.emailHeader : '',
            });
        }
        const field = document.getElementById('signature');
        if (rights.mayChangeSignature && field) {
            patch[markdown || switched ? 'signatureMarkdown' : 'signature'] = field.value;
        }
        const refused = await save(patch);
        if (!refused) {
            // Its address shows elsewhere on the page too (its pages, its tabs).
            loadPage(window.location.href, { message: label('settings_saved') });
            return;
        }
        setErrors(refused.messages || {});
        if (!refused.messages) {
            toast(why(refused), 'danger');
        }
        setBusy(false);
    };
    const input = (name, id, more = {}) => html`<input class="f-input" id=${id} value=${form[name] ?? ''} aria-invalid=${error(name) ? 'true' : undefined}
        aria-describedby=${described(id, more.description, error(name))} onInput=${event => set(name, event.currentTarget.value)} ...${more.attributes} />`;
    const vars = choices.editorVars.length ? html`<${Menu} title=${label('insert_variable')} class="editor-vars"
        trigger=${html`${label('insert_variable')}<span class="f-menu__chevron" aria-hidden="true"></span>`} triggerProps=${{ class: 'f-button--ghost' }}>
        ${choices.editorVars.map(group => html`<${MenuGroup} key=${group.label} label=${group.label}>
            ${group.vars.map(item => html`<${MenuItem} key=${item.name} onClick=${() => insert(item.name)}>${item.label}<//>`)}
        <//>`)}
    <//>` : null;
    const signatureError = error('signature') || error('signatureMarkdown');
    return html`<form id="mailbox-email-form" class="settings-form" onSubmit=${submit}>
            <${FormSection} title=${label('address')} level=${3}>
                ${rights.mayChangeAddress ? html`<${Field} label=${label('email_address')} for="email" layout="row" description=${label('email_address_help')} error=${error('email')}>
                    ${input('email', 'email', { description: true, attributes: { type: 'email', maxLength: 128 } })}
                <//>` : html`<div class="f-form-row"><span class="f-label">${label('email_address')}</span><span>${current.email || label('no_email')}</span></div>`}
                ${rights.mayChangeSettings && html`
                    <${Field} label=${label('aliases')} for="aliases" layout="row" description=${label('aliases_help')} error=${error('aliases')}>
                        ${input('aliases', 'aliases', { description: true, attributes: { placeholder: 'alias1@example.org, alias2@example.org(' + label('mailbox_name') + ')' } })}
                    <//>
                    <${Checkbox} id="aliases_reply" checked=${form.aliasesReply} onChange=${event => set('aliasesReply', event.currentTarget.checked)}>${label('aliases_reply')}<//>`}
            <//>
            <${FormSection} title=${label('emails_to_customers')} level=${3}>
                ${rights.mayChangeSettings && html`
                    <${Field} label=${label('from_name')} for="from_name" layout="row" description=${label('from_name_help')} error=${error('fromName')}>
                        <${Select} id="from_name" value=${form.fromName} required aria-describedby=${described('from_name', true, error('fromName'))}
                            onChange=${event => set('fromName', event.currentTarget.value)}>
                            <option value="mailbox">${label('mailbox_name')}</option>
                            <option value="user">${label('from_user')}</option>
                            <option value="custom">${label('from_custom')}</option>
                        <//>
                    <//>
                    ${form.fromName === 'custom' && html`<${Field} label=${label('custom_from_name')} for="from_name_custom" layout="row" error=${error('fromNameCustom')}>
                        ${input('fromNameCustom', 'from_name_custom', { attributes: { maxLength: 128 } })}
                    <//>`}
                    <${Field} label=${label('auto_bcc')} for="auto_bcc" layout="row" description=${label('auto_bcc_help') + ' ' + label('separate_emails')} error=${error('autoBcc')}>
                        ${input('autoBcc', 'auto_bcc', { description: true, attributes: { maxLength: 255 } })}
                    <//>
                    <${Field} label=${label('email_header')} for="before_reply" layout="row" description=${label('email_header_help')} error=${error('emailHeader')}>
                        <div class="f-input-group">
                            <span class="f-input-group__addon"><input type="checkbox" class="f-check" id="before-reply-toggle" checked=${form.headerOn}
                                aria-label=${label('email_header')} onChange=${event => toggleHeader(event.currentTarget.checked)} /></span>
                            ${input('emailHeader', 'before_reply', { description: true, attributes: { disabled: !form.headerOn, placeholder: header.current, maxLength: 255 } })}
                        </div>
                    <//>`}
                ${rights.mayChangeSignature && html`
                    <${Field} label=${label('email_signature')} for="signature" class="signature-editor" error=${signatureError}>
                        <div aria-busy=${!Editor ? 'true' : undefined}>
                            ${Editor && html`<${Editor} id="signature" value=${signature.current} mode=${markdown ? 'markdown' : 'rich'} rows=${8}
                                messages=${editorMessages()} extras=${vars} wrapper=${{ class: 'tallport-editor', 'data-upload': 'page' }}
                                aria-invalid=${signatureError ? 'true' : undefined} aria-describedby=${signatureError ? 'signature-error' : undefined} />`}
                        </div>
                    <//>
                    ${!markdown && Editor && html`<div class="f-row editor-switch">
                        ${!switched && html`<${Button} size="small" onClick=${toMarkdown} aria-describedby="signature-switch-note">${label('switch_markdown')}<//>`}
                        <span class="f-help" id="signature-switch-note">${switched ? label('switched_markdown') : label('before_markdown')}</span>
                    </div>`}`}
            <//>
            <footer class="f-form-row settings-form__actions">
                <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('save')}<//>
            </footer>
        </form>
        ${current.automaticMessages && html`<${FormSection} title=${label('automatic_messages')} level=${3} footer=${label('messages_footer')}>
            ${current.automaticMessages.map(row => html`<a key=${row.url} class="f-form-row f-form-row--link" href=${row.url} onClick=${go}>
                <span>${row.label}</span><span class="f-form-row__value">${row.value}</span></a>`)}
        <//>`}`;
}

/**
 * A tab saved as it changes, as a whole (what's checked is all of it): a text field when it's
 * left, a choice at once, once the changes settle. Refused, it says why on the field's row and
 * nothing is saved; pending while a change isn't saved yet (its test waits).
 */
function useAutoSave(names) {
    const [form, setForm] = useState(() => Object.fromEntries(names.map(name => [name, email.value[name]])));
    const latest = useRef(form);
    const timer = useRef(null);
    const version = useRef(0);
    const [errors, setErrors] = useState({});
    const [pending, setPending] = useState(false);
    const saveNow = () => {
        clearTimeout(timer.current);
        timer.current = setTimeout(async () => {
            const saving = version.current;
            const refused = await save(latest.current);
            setErrors(refused ? refused.messages || {} : {});
            if (refused && !refused.messages) {
                toast(why(refused), 'danger');
            }
            if (saving === version.current) {
                setPending(!!refused);
            }
        }, 300);
    };
    const set = (name, value, now = false) => {
        latest.current = { ...latest.current, [name]: value };
        version.current++;
        setForm(latest.current);
        setPending(true);
        if (now) {
            saveNow();
        }
    };
    return { form, set, save: saveNow, errors, pending };
}

/** Its OAuth on a tab (Microsoft, Google): connected, or how to connect it (in a new tab), and Disconnect. */
function Oauth({ oauth, from, providers }) {
    const disconnect = async () => {
        try {
            const answer = await call('MailboxEmail/disconnect', { from });
            if (answer.logoutUrl) {
                window.location.href = answer.logoutUrl;
                return;
            }
            loadPage(window.location.href);
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
    };
    return html`<div class="f-help">
        ${providers.filter(provider => !oauth.provider || oauth.provider === provider.id).map(provider => html`<p key=${provider.id}>
            ${oauth.provider === provider.id ? html`<${Badge} tone="success">${provider.name}<//>` : provider.name}
            ${oauth.connectUrls && html` – <a href=${oauth.connectUrls[provider.id]} target="_blank">${label('connect')}</a>`}
            ${oauth.provider === provider.id && html` – <${Button} variant="ghost" size="small" onClick=${disconnect}>${label('disconnect')}<//>`}
        </p>`)}
    </div>`;
}

/** A test's log (the mail server's conversation), when it failed. */
const Log = ({ id, log }) => (log ? html`<pre id=${id}>${log}</pre>` : null);

const SENDING = ['sendingMethod', 'smtpServer', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption', 'serviceSettings'];

/** Sending: the method and its settings (SMTP's, a sending service's with its webhook), saved as they change; a test email. */
function SendingTab({ choices }) {
    const current = email.value;
    const { form, set, save: saveNow, errors, pending } = useAutoSave(SENDING);
    const [to, setTo] = useState(current.sendTestTo);
    const [testing, setTesting] = useState(false);
    const [log, setLog] = useState('');
    const error = name => errors[name] || null;
    const oauth = !!current.sendingOauth.provider;
    const text = (name, id, attributes = {}) => html`<input class="f-input" id=${id} value=${form[name] ?? ''} aria-invalid=${error(name) ? 'true' : undefined}
        aria-describedby=${described(id, false, error(name))} onInput=${event => set(name, event.currentTarget.value)} onChange=${saveNow} ...${attributes} />`;
    const methods = [
        { id: 'phpMail', name: label('php_mail') }, { id: 'sendmail', name: label('sendmail') }, { id: 'smtp', name: label('smtp') },
        ...choices.services.map(service => ({ id: service.id, name: service.name })),
    ];
    const service = choices.services.find(item => item.id === form.sendingMethod);
    const test = async () => {
        setTesting(true);
        setLog('');
        try {
            const answer = await call('MailboxEmail/testSending', { to });
            if (answer.sent) {
                toast(label('email_sent'));
            } else {
                toast(answer.message || label('error_occurred'), 'danger');
                setLog(answer.log);
            }
        } catch (failed) {
            toast(label('error_occurred'), 'danger');
        }
        setTesting(false);
    };
    const untestable = !current.canSend || pending;
    return html`<form id="page-form" class="settings-form" onSubmit=${event => event.preventDefault()}>
        <p class="f-help">${label('webmail_help', { '%mailbox_email%': current.email })}</p>
        <${FormSection} title=${label('sending_emails')} level=${3}>
            <fieldset class="f-fieldset" aria-describedby=${error('sendingMethod') ? 'out_method-error' : undefined}>
                <legend>${label('method')}</legend>
                ${methods.map(method => html`<label key=${method.id} class="f-check">
                    <input type="radio" role="radio" name="out_method" id=${'out_method_' + method.id} value=${method.id} checked=${form.sendingMethod === method.id}
                        onChange=${() => set('sendingMethod', method.id, true)} />
                    <span>${method.name}</span>
                </label>`)}
            </fieldset>
            ${error('sendingMethod') && html`<p class="f-error" id="out_method-error">${error('sendingMethod')}</p>`}
            ${form.sendingMethod === 'sendmail' && html`<p class="f-help"><strong>${label('sendmail_path')}</strong> ${choices.sendmailPath}</p>`}
        <//>
        ${form.sendingMethod === 'smtp' && html`<${FormSection} title=${label('smtp')} level=${3} id="smtp-options">
            <${Field} label=${label('smtp_server')} for="out_server" layout="row" error=${error('smtpServer')}>
                ${text('smtpServer', 'out_server', { maxLength: 255, required: true })}
            <//>
            <${Field} label=${label('port')} for="out_port" layout="row" error=${error('smtpPort')}>
                <input class="f-input" type="number" id="out_port" value=${form.smtpPort ?? ''} min="1" max="65535" required aria-invalid=${error('smtpPort') ? 'true' : undefined}
                    aria-describedby=${described('out_port', false, error('smtpPort'))} onChange=${saveNow}
                    onInput=${event => set('smtpPort', event.currentTarget.value === '' ? null : Number(event.currentTarget.value))} />
            <//>
            <${Field} label=${label('username')} for="out_username" layout="row" error=${error('smtpUsername')}>
                ${text('smtpUsername', 'out_username', { maxLength: 255, autocomplete: 'new-password', disabled: oauth })}
            <//>
            <${Field} label=${label('password')} for="out_password" layout="row" error=${error('smtpPassword')}>
                ${text('smtpPassword', 'out_password', { type: 'password', maxLength: 255, autocomplete: 'new-password', disabled: oauth })}
            <//>
            <${Oauth} oauth=${current.sendingOauth} from="sending" providers=${choices.oauthProviders} />
            <${Field} label=${label('encryption')} for="out_encryption" layout="row" error=${error('smtpEncryption')}>
                <${Select} id="out_encryption" value=${form.smtpEncryption} required onChange=${event => set('smtpEncryption', event.currentTarget.value, true)}>
                    <option value="none">${label('none')}</option>
                    <option value="ssl">SSL</option>
                    <option value="tls">TLS (+StartTLS)</option>
                <//>
            <//>
        <//>`}
        ${service && html`<${Service} key=${service.id} service=${service} form=${form} set=${set} saveNow=${saveNow} errors=${errors} choices=${choices} />`}
        <${FormSection} title=${label('test')} level=${3}>
            <${Field} label=${label('send_test_to')} for="send_test" layout="row" description=${label('send_test_help')}>
                <div class="f-input-group">
                    <input id="send_test" type="email" class="f-input" value=${to} maxLength="128" disabled=${untestable} aria-describedby="send_test-description"
                        onInput=${event => setTo(event.currentTarget.value)} />
                    <button id="send-test-trigger" class="f-button" type="button" disabled=${untestable} aria-busy=${testing ? 'true' : undefined} onClick=${test}>${label('send_test')}</button>
                </div>
            <//>
            <${Log} id="send_test_log" log=${log} />
        <//>
    </form>`;
}

/**
 * A sending service's settings (App\Misc\MailProviders), a mailbox's or the system's (Settings ›
 * Mail Settings): values by name, changed with change(name, value, now), saved when a field is left
 * (saveNow); error(name) says why one was refused.
 */
export function ServiceFields({ service, values, change, saveNow, error, choices }) {
    const field = (name, title, attributes = {}, description = null) => html`<${Field} label=${title} for=${'out_api_' + name} layout="row" description=${description} error=${error(name)}>
        <input class="f-input" id=${'out_api_' + name} value=${values[name] ?? ''} autocomplete=${attributes.type === 'password' ? 'new-password' : 'off'}
            aria-invalid=${error(name) ? 'true' : undefined} aria-describedby=${described('out_api_' + name, description, error(name))}
            onInput=${event => change(name, event.currentTarget.value)} onChange=${saveNow} ...${attributes} />
    <//>`;
    const select = (name, title, options) => html`<${Field} label=${title} for=${'out_api_' + name} layout="row" error=${error(name)}>
        <${Select} id=${'out_api_' + name} value=${values[name]} onChange=${event => change(name, event.currentTarget.value, true)}>
            ${options.map(option => html`<option key=${option.id} value=${option.id}>${option.name}</option>`)}
        <//>
    <//>`;
    return html`
        ${service.id === 'ses' && html`
            ${field('ses_key', label('access_key_id'), { maxLength: 128 })}
            ${field('ses_secret', label('secret_access_key'), { type: 'password', maxLength: 255 })}
            ${select('ses_region', label('region'), choices.sesRegions.map(region => ({ id: region, name: region })))}`}
        ${service.id === 'mailgun' && html`
            ${field('mailgun_domain', label('domain'), { maxLength: 255 })}
            ${field('mailgun_secret', label('api_key'), { type: 'password', maxLength: 255 })}
            ${select('mailgun_region', label('region'), choices.mailgunRegions)}`}
        ${service.id === 'postmark' && html`
            ${field('postmark_token', label('server_token'), { type: 'password', maxLength: 255 })}
            ${field('postmark_stream', label('message_stream'), { maxLength: 100, placeholder: 'outbound' }, label('message_stream_help'))}`}
        ${service.id === 'resend' && field('resend_key', label('api_key'), { type: 'password', maxLength: 255 })}`;
}

/** A mailbox's sending service: its settings, and the webhook URL for its delivery events. */
function Service({ service, form, set, saveNow, errors, choices }) {
    const current = email.value;
    const values = form.serviceSettings || {};
    const error = name => errors['serviceSettings/' + name] || null;
    const change = (name, value, now = false) => set('serviceSettings', { ...values, [name]: value }, now);
    const field = (name, title, attributes = {}) => html`<${Field} label=${title} for=${'out_api_' + name} layout="row" error=${error(name)}>
        <input class="f-input" id=${'out_api_' + name} value=${values[name] ?? ''} autocomplete=${attributes.type === 'password' ? 'new-password' : 'off'}
            aria-invalid=${error(name) ? 'true' : undefined} aria-describedby=${described('out_api_' + name, null, error(name))}
            onInput=${event => change(name, event.currentTarget.value)} onChange=${saveNow} ...${attributes} />
    <//>`;
    const regenerate = async () => {
        if (!(await confirm({ title: label('regenerate_confirm', { provider: service.name }), confirm: label('regenerate'), tone: 'danger' }))) {
            return;
        }
        try {
            const answer = await call('MailboxEmail/newWebhookUrls');
            email.value = { ...email.value, webhookUrls: answer.webhookUrls };
            toast(label('new_webhook'));
        } catch (failed) {
            toast(label('error_occurred'), 'danger');
        }
    };
    const url = current.webhookUrls[service.id];
    const help = service.id === 'ses' ? label('ses_webhook_help') : label('webhook_help', { provider: service.name });
    return html`<${FormSection} title=${service.name} level=${3} id=${'service-' + service.id}>
        <${ServiceFields} service=${service} values=${values} change=${change} saveNow=${saveNow} error=${error} choices=${choices} />
        <${Field} label=${label('webhook_url')} for=${'out_webhook_' + service.id} layout="row" description=${help}>
            <div class="f-input-group">
                <input id=${'out_webhook_' + service.id} type="text" class="f-input" value=${url} readOnly aria-describedby=${'out_webhook_' + service.id + '-description'} />
                <${CopyButton} value=${url} messages=${{ copy: label('copy'), copied: label('copied'), failed: label('copy_failed') }} />
                <${Button} class="out-webhook-regenerate" onClick=${regenerate}>${label('regenerate')}<//>
            </div>
        <//>
        ${service.webhookKey && field(service.webhookKey, label('webhook_key'), { type: 'password', maxLength: 255 })}
    <//>`;
}

const FETCHING = [
    'fetchingProtocol', 'fetchingServer', 'fetchingPort', 'fetchingUsername', 'fetchingPassword', 'fetchingEncryption', 'imapFolders',
    'validateCertificate', 'sentFolder', 'afterFetch', 'afterFetchFolder',
];

/**
 * Fetching: how its email arrives, fetched from a mail server (IMAP, POP3, a module's way) or
 * delivered by the mail server, saved as it changes; the server's folders, and a connection test.
 */
function FetchingTab({ choices }) {
    const current = email.value;
    const { form, set, save: saveNow, errors, pending } = useAutoSave(FETCHING);
    const [folders, setFolders] = useState([]);
    const [busy, setBusy] = useState(null);
    const [log, setLog] = useState('');
    const error = name => errors[name] || null;
    const oauth = !!current.fetchingOauth.provider;
    const text = (name, id, attributes = {}, description = null) => html`<input class="f-input" id=${id} value=${form[name] ?? ''} aria-invalid=${error(name) ? 'true' : undefined}
        aria-describedby=${described(id, description, error(name))} onInput=${event => set(name, event.currentTarget.value)} onChange=${saveNow} ...${attributes} />`;
    const getFolders = async () => {
        setBusy('folders');
        try {
            const answer = await call('MailboxEmail/imapFolders');
            setFolders(answer.folders);
            toast(answer.folders.length ? label('imap_folders') + ': ' + answer.folders.join(', ') : answer.message, answer.connected ? 'success' : 'danger');
        } catch (failed) {
            toast(label('error_occurred'), 'danger');
        }
        setBusy(null);
    };
    const check = async () => {
        setBusy('check');
        setLog('');
        try {
            const answer = await call('MailboxEmail/testFetching');
            if (answer.connected) {
                toast(answer.message || label('connection_established'));
            } else {
                toast(answer.message || label('error_occurred'), 'danger');
                setLog(answer.log);
            }
        } catch (failed) {
            toast(label('error_occurred'), 'danger');
        }
        setBusy(null);
    };
    const delivered = form.fetchingProtocol === 'mailServer';
    return html`<form id="form-fetching" class="settings-form" onSubmit=${event => event.preventDefault()}>
        <${FormSection} title=${label('fetching_emails')} level=${3}>
            <div class="f-form-row">
                <span class="f-label">${label('status')}</span>
                ${current.canReceive ? html`<${Badge} tone="success">${label('active')}<//>` : html`<${Badge} tone="warning">${label('inactive')}<//>`}
            </div>
            <${Field} label=${label('fetch_from')} for="email" layout="row">
                <div class="f-row">
                    <input id="email" type="email" class="f-input connection-fetch-from" value=${current.email} disabled />
                    ${tabUrl('address') && html`<a href=${tabUrl('address')} onClick=${go} class="f-button f-button--ghost f-button--small" title=${label('change_address')}>${label('change')}</a>`}
                </div>
            <//>
            <${Field} label=${label('protocol')} for="in_protocol" layout="row" error=${error('fetchingProtocol')}>
                <${Select} id="in_protocol" value=${form.fetchingProtocol} required onChange=${event => set('fetchingProtocol', event.currentTarget.value, true)}>
                    ${choices.protocols.map(protocol => html`<option key=${protocol.id} value=${protocol.id}>${protocol.name}</option>`)}
                <//>
            <//>
        <//>
        ${delivered ? html`<${FormSection} title=${label('mail_server')} level=${3}>
            <p class="f-help">${label('mail_server_help')}</p>
            <pre class="connection-transport">${current.email}    tallport:</pre>
        <//>` : html`<${FormSection} title=${label('server')} level=${3}>
            <${Field} label=${label('server')} for="in_server" layout="row" error=${error('fetchingServer')}>
                ${text('fetchingServer', 'in_server', { maxLength: 255 })}
            <//>
            <${Field} label=${label('port')} for="in_port" layout="row" error=${error('fetchingPort')}>
                <input class="f-input" type="number" id="in_port" value=${form.fetchingPort ?? ''} min="1" max="65535" required aria-invalid=${error('fetchingPort') ? 'true' : undefined}
                    aria-describedby=${described('in_port', false, error('fetchingPort'))} onChange=${saveNow}
                    onInput=${event => set('fetchingPort', event.currentTarget.value === '' ? null : Number(event.currentTarget.value))} />
            <//>
            <${Field} label=${label('username')} for="in_username" layout="row" error=${error('fetchingUsername')}>
                ${text('fetchingUsername', 'in_username', { maxLength: 100, autocomplete: 'new-password', disabled: oauth })}
            <//>
            <${Field} label=${label('password')} for="in_password" layout="row" error=${error('fetchingPassword')}>
                ${text('fetchingPassword', 'in_password', { type: 'password', maxLength: 255, autocomplete: 'new-password', disabled: oauth })}
            <//>
            <${Oauth} oauth=${current.fetchingOauth} from="fetching" providers=${choices.oauthProviders} />
            <${Field} label=${label('encryption')} for="in_encryption" layout="row" error=${error('fetchingEncryption')}>
                <${Select} id="in_encryption" value=${form.fetchingEncryption} onChange=${event => set('fetchingEncryption', event.currentTarget.value, true)}>
                    <option value="none">${label('none')}</option>
                    <option value="ssl">SSL</option>
                    <option value="tls">${choices.startTls ? 'TLS' : 'TLS (+StartTLS)'}</option>
                    ${choices.startTls && html`<option value="starttls">TLS (+StartTLS)</option>`}
                <//>
            <//>
            <${Field} label=${label('imap_folders')} for="in_imap_folders" layout="row" error=${error('imapFolders')}>
                <div class="f-row connection-imap-folders">
                    <${TokenField} id="in_imap_folders" value=${(form.imapFolders || []).join('\n')} submit="list"
                        messages=${{
                            placeholder: 'INBOX', removeLabel: label('remove_value'), removedMessage: label('removed_value'), countMessage: label('count_items'),
                            invalidMessage: label('check_value'), lengthMessage: label('at_most_characters'), suggestionsLabel: label('suggestions'),
                            suggestionsCountMessage: label('count_suggestions'), noSuggestions: label('no_suggestions'),
                        }}
                        options=${folders.map(folder => html`<option key=${folder} value=${folder}>${folder}</option>`)}
                        onInput=${event => set('imapFolders', tokens(event.target.value), true)} />
                    <button type="button" class="f-button f-button--ghost f-button--small" id="retrieve-imap-folders" title=${label('get_folders_help')}
                        disabled=${pending} aria-busy=${busy === 'folders' ? 'true' : undefined} onClick=${getFolders}>${label('get_folders')}</button>
                </div>
            <//>
            <${Field} label=${label('validate_cert')} for="in_validate_cert" layout="row" description=${label('validate_cert_help')}>
                <${Switch} id="in_validate_cert" checked=${form.validateCertificate} aria-describedby="in_validate_cert-description"
                    onChange=${event => set('validateCertificate', event.currentTarget.checked, true)} />
            <//>
            <${Field} label=${label('sent_folder')} for="imap_sent_folder" layout="row" description=${label('sent_folder_help')} error=${error('sentFolder')}>
                ${text('sentFolder', 'imap_sent_folder', { maxLength: 50, placeholder: 'Sent' }, true)}
            <//>
            <${Field} label=${label('after_fetch')} for="after_fetch_action" layout="row" description=${label('after_fetch_help')} error=${error('afterFetch')}>
                <div class="f-stack">
                    <${Select} id="after_fetch_action" value=${form.afterFetch} aria-describedby=${described('after_fetch_action', true, error('afterFetch'))}
                        onChange=${event => set('afterFetch', event.currentTarget.value, true)}>
                        <option value="leave">${label('after_mark_read')}</option>
                        <option value="move">${label('after_move')}</option>
                        <option value="remove">${label('after_remove')}</option>
                    <//>
                    ${form.afterFetch === 'move' && html`
                        ${text('afterFetchFolder', 'after_fetch_folder', { maxLength: 255, placeholder: label('imap_folder'), 'aria-label': label('imap_folder') })}
                        ${error('afterFetchFolder') && html`<p class="f-error" id="after_fetch_folder-error">${error('afterFetchFolder')}</p>`}`}
                </div>
            <//>
        <//>
        <${FormSection} title=${label('test')} level=${3}>
            <div class="f-form-row">
                <p class="f-help">${label('check_help')}</p>
                <button type="button" class="f-button" id="check-connection" disabled=${pending || !current.canReceive}
                    aria-busy=${busy === 'check' ? 'true' : undefined} onClick=${check}>${label('check_connection')}</button>
            </div>
            <${Log} id="fetch_test_log" log=${log} />
        <//>`}
    </form>`;
}
