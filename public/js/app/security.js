import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Alert, Badge, Button, Checkbox, CopyButton, EmptyState, Field, FormSection, Segment, Segmented, Table, confirm } from 'fruitui/preact';
import { addLabels, appConfig, label } from './config.js';
import { api, byId, result } from './api.js';
import { route, seed } from './router.js';
import { Icon } from './icons.js';
import { full } from './time.js';

/*
 * A user's Security and one's own API Keys (App\Jmap\Types\Security and ApiKeys), drawn in the
 * browser (router.js). They need the password confirmed again: until then the API refuses them
 * (passwordRequired) and the page asks for it in place (UserAccount/confirmPassword).
 */

/** The page shown ({ page: 'security' or 'apiKeys', userId, own }); the security shown (Security/get's object), or the keys and the mailboxes they can be for. */
const page = signal(null);
const security = signal(null);
const keys = signal(null);
let mailboxes = [];

/** A call's result (part of it), or null when the password is to be confirmed again; refused otherwise, thrown. */
function gated(answers, id, part) {
    try {
        return part(result(answers, id));
    } catch (error) {
        if (error.type === 'passwordRequired') {
            return null;
        }
        throw error;
    }
}

/**
 * A user's Security as a level: one's own beside the sidebar, someone else's after their level in
 * Settings › Users (accounts.js; with the way back to it). Null when it's not theirs to see.
 */
export async function securityLevel(userId, back = null) {
    const seeded = seed('.app-security-data');
    const answers = seeded ? byId(seeded.methodResponses) : await api([['Security/get', { ids: [userId] }, 'security']]);
    let settings;
    try {
        settings = gated(answers, 'security', got => got.list[0] || false);
    } catch (error) {
        return null;
    }
    if (settings === false) {
        return null;
    }
    addLabels('security');
    security.value = settings;
    keys.value = null;
    page.value = { page: 'security', userId, own: userId === appConfig().user };
    return { key: back ? 'user-security' : 'own-security', title: label('security'), back, content: html`<${Security} />` };
}

/** One's own API Keys, a level beside the sidebar. */
async function apiKeysPage() {
    const seeded = seed('.app-security-data');
    const answers = seeded ? byId(seeded.methodResponses)
        : await api([['ApiKey/get', {}, 'keys'], ['Mailbox/get', { properties: ['id', 'name'] }, 'mailboxes']]);
    keys.value = gated(answers, 'keys', got => got.list);
    mailboxes = read(answers, 'mailboxes', got => got.list) || [];
    security.value = null;
    page.value = { page: 'apiKeys', userId: appConfig().user, own: true };
    addLabels('security');
    return { title: label('api_keys'), current: [appConfig().urls.own_api_keys, 'page'], levels: [
        { key: 'own-api-keys', title: label('api_keys'), width: 'medium', content: html`<${ApiKeys} />` },
    ] };
}

/** The addresses drawn here (someone else's Security is accounts.js's). */
export function routes() {
    const urls = appConfig().urls;
    route(urls.own_security, async () => {
        const level = await securityLevel(appConfig().user);
        return level && { title: level.title, current: [urls.own_security, 'page'], levels: [level] };
    });
    route(urls.own_api_keys, apiKeysPage);
}

/** Part of a call's result, or null when it was refused. */
function read(responses, id, part) {
    try {
        return part(result(responses, id)) || null;
    } catch (error) {
        return null;
    }
}

function toast(message, tone = 'success') {
    window.Tallport.toast(message, tone);
}

/** Method calls: their responses, or null when the request failed (it says so). */
async function call(calls) {
    try {
        return await api(calls);
    } catch (error) {
        toast(label('error'), 'danger');
        return null;
    }
}

/**
 * A call's result, or null when refused: with the password to confirm again, the page asks for it;
 * otherwise it says something went wrong.
 */
function answer(responses, id) {
    try {
        return result(responses, id);
    } catch (error) {
        if (error.type === 'passwordRequired') {
            security.value = null;
            keys.value = null;
        } else {
            toast(label('error'), 'danger');
        }
        return null;
    }
}

/** The day of a date ("Sep 29, 2026"), as full() writes it. */
function day(date) {
    const text = full(date);
    return text.slice(0, text.lastIndexOf(' '));
}

/** The password, asked for again in place of the settings: confirmed, they're loaded (onConfirmed). */
function PasswordGate({ description, onConfirmed }) {
    const [password, setPassword] = useState('');
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const input = useRef(null);
    useEffect(() => input.current && input.current.focus(), []);
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        const answers = await call([['UserAccount/confirmPassword', { password }, 'c']]);
        const confirmed = answers && answer(answers, 'c');
        if (confirmed && confirmed.confirmed) {
            await onConfirmed();
            return;
        }
        if (confirmed) {
            setPassword('');
            setError(confirmed.messages.password);
            input.current && input.current.focus();
        }
        setBusy(false);
    };
    // The hidden username: whose password this is, for password managers.
    const form = html`<form class="f-stack password-gate__form" onSubmit=${submit}>
        <input type="text" class="f-sr-only" autocomplete="username" value=${appConfig().email} readonly tabindex="-1" aria-hidden="true" />
        <${Field} label=${label('password')} for="password-gate-password" error=${error}>
            <input type="password" class="f-input" id="password-gate-password" name="password" ref=${input} value=${password} required
                autocomplete="current-password" aria-invalid=${error ? 'true' : undefined} aria-describedby=${error ? 'password-gate-password-error' : undefined}
                onInput=${event => setPassword(event.currentTarget.value)} />
        <//>
        <div class="f-row password-gate__actions">
            <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('confirm')}<//>
        </div>
    </form>`;
    return html`<${EmptyState} role="region" aria-labelledby="password-gate-title" class="password-gate" icon=${html`<${Icon} name="lock" />`}
        title=${html`<h2 id="password-gate-title">${label('confirm_title')}</h2>`} actions=${form}>${description}<//>`;
}

/** The user's security as it is now. */
async function loadSecurity() {
    const answers = await call([['Security/get', { ids: [page.value.userId] }, 'g']]);
    const got = answers && answer(answers, 'g');
    if (got) {
        security.value = got.list[0];
    }
}

/** A change to the security, then the security as it is now: the change's result, or null when refused. */
async function change(name, args = {}) {
    const answers = await call([[name, args, 'c'], ['Security/get', { ids: [page.value.userId] }, 'g']]);
    if (!answers) {
        return null;
    }
    const done = answer(answers, 'c');
    const got = read(answers, 'g', got => got.list[0]);
    if (done && got) {
        security.value = got;
    }
    return done;
}

/** Settings › Security: two-factor authentication and passkeys; someone else's, for an admin. */
export function Security() {
    const data = page.value;
    if (!data || data.page !== 'security') {
        return null;
    }
    const settings = security.value;
    if (!settings) {
        return html`<${PasswordGate} description=${label('gate_security')} onConfirmed=${loadSecurity} />`;
    }
    return html`<div class="settings-form">
        ${settings.mustTurnOn && html`<${Alert} tone="warning">${label('must_turn_on')}<//>`}
        <${TwoFactor} settings=${settings} own=${data.own} />
        <${Passkeys} settings=${settings} own=${data.own} />
    </div>`;
}

function TwoFactor({ settings, own }) {
    // The recovery codes, once asked for (or just made).
    const [codes, setCodes] = useState(null);
    const [code, setCode] = useState('');
    const [codeError, setCodeError] = useState(null);
    const state = settings.twoFactor;
    const recovery = async renew => {
        const done = await change('Security/recoveryCodes', { renew });
        if (done) {
            setCodes(done.recoveryCodes);
        }
    };
    const confirmCode = async event => {
        event.preventDefault();
        const done = await change('Security/confirmTwoFactor', { code });
        if (done && done.confirmed) {
            setCode('');
            setCodeError(null);
            setCodes(done.recoveryCodes);
        } else if (done) {
            setCodeError(done.messages.code);
        }
    };
    const turnOff = async () => {
        if (await change('Security/turnOffTwoFactor')) {
            setCodes(null);
        }
    };
    const forget = async () => {
        if (await change('Security/forgetDevices')) {
            toast(label('forgotten'));
        }
    };
    const reset = async () => {
        if (await change('Security/reset', { userId: settings.id })) {
            toast(label('reset_done'));
        }
    };

    let body = null;
    if (!own) {
        body = html`<div class="f-form-row">
                <span class="f-label">${label('passkeys')}</span>
                <span>${settings.passkeys.length}</span>
            </div>
            ${(state === 'on' || settings.passkeys.length > 0) && html`<div class="f-form-row">
                <p class="f-help">${label('reset_help')}</p>
                <${Button} variant="danger" disabled=${!settings.mayReset} onClick=${reset}>${label('reset')}<//>
                ${!settings.mayReset && html`<p class="f-help">${label('other_admin')}</p>`}
            </div>`}`;
    } else if (state === 'on') {
        body = html`${codes && html`<div class="f-stack">
                <strong>${label('recovery_codes')}</strong>
                <p class="f-help">${label('recovery_help')}</p>
                <pre class="two-factor-recovery-codes">${codes.join('\n')}</pre>
            </div>`}
            <div class="f-row">
                ${!codes && html`<${Button} onClick=${() => recovery(false)}>${label('show_codes')}<//>`}
                <${Button} onClick=${() => recovery(true)}>${label('new_codes')}<//>
                ${!settings.twoFactorRequired && html`<${Button} variant="ghost" onClick=${turnOff}>${label('turn_off')}<//>`}
            </div>
            ${settings.trustedDevices > 0 && html`<div class="f-form-row">
                <span>${label('remembered', { count: settings.trustedDevices })}</span>
                <${Button} variant="ghost" size="small" onClick=${forget}>${label('forget')}<//>
            </div>`}`;
    } else if (state === 'setup' && settings.setup) {
        // Turned on, to be confirmed with a code. The QR code is the server's SVG.
        body = html`<div class="f-stack">
                <p>${label('scan')}</p>
                <div class="two-factor-qr-code" dangerouslySetInnerHTML=${{ __html: settings.setup.qrCode }}></div>
                <p>${label('key')}: <code>${settings.setup.key}</code></p>
            </div>
            <form class="f-stack" onSubmit=${confirmCode}>
                <${Field} label=${label('enter_code')} for="code" layout="row" error=${codeError}>
                    <input class="f-input" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required value=${code}
                        aria-invalid=${codeError ? 'true' : undefined} aria-describedby=${codeError ? 'code-error' : undefined}
                        onInput=${event => setCode(event.currentTarget.value)} />
                <//>
                <div class="f-form-row settings-form__actions">
                    <${Button} variant="ghost" onClick=${turnOff}>${label('cancel')}<//>
                    <${Button} type="submit" variant="primary">${label('confirm')}<//>
                </div>
            </form>`;
    } else {
        body = html`<div class="f-form-row">
            <${Button} variant="primary" onClick=${() => change('Security/turnOnTwoFactor')}>${label('turn_on')}<//>
        </div>`;
    }

    return html`<${FormSection} title=${label('two_factor')} level=${3}>
        <div class="f-form-row">
            <p class="f-help">${label('two_factor_help')}</p>
            ${state === 'on' ? html`<${Badge} tone="success">${label('on')}<//>` : (state === 'off' || !own) && html`<${Badge}>${label('off')}<//>`}
        </div>
        ${body}
    <//>`;
}

function Passkeys({ settings, own }) {
    const [name, setName] = useState('');
    const [busy, setBusy] = useState(false);
    const add = async event => {
        event.preventDefault();
        const passkeys = window.Tallport.passkeys;
        if (!passkeys.supported()) {
            toast(label('passkeys_unsupported'), 'danger');
            return;
        }
        setBusy(true);
        const answers = await call([['Security/passkeyOptions', {}, 'o']]);
        const got = answers && answer(answers, 'o');
        let credential = null;
        if (got) {
            try {
                const options = PublicKeyCredential.parseCreationOptionsFromJSON
                    ? PublicKeyCredential.parseCreationOptionsFromJSON(got.options)
                    : passkeys.decodeOptions(got.options);
                credential = await navigator.credentials.create({ publicKey: options });
            } catch (error) {
                // Cancelled in the browser.
                credential = null;
            }
        }
        if (credential) {
            const done = await change('Security/addPasskey', { name, credential: passkeys.encodeCredential(credential) });
            if (done && done.added) {
                setName('');
            } else if (done) {
                toast(label('passkey_failed'), 'danger');
            }
        }
        setBusy(false);
    };
    return html`<${FormSection} title=${label('passkeys')} level=${3}>
        <p class="f-help">${label('passkeys_help')}</p>
        ${settings.passkeys.length > 0 && html`<div class="f-table__scroll" tabindex="0" role="region" aria-label=${label('passkeys')}>
            <${Table}>
                <thead>
                    <tr>
                        <th>${label('name')}</th>
                        <th>${label('added')}</th>
                        <th>${label('last_used')}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    ${settings.passkeys.map(passkey => html`<tr key=${passkey.id}>
                        <th scope="row">${passkey.name}</th>
                        <td data-label=${label('added')}>${day(passkey.createdAt)}</td>
                        <td data-label=${label('last_used')}>${passkey.lastUsedAt ? full(passkey.lastUsedAt) : label('never')}</td>
                        <td>${own && html`<${Button} size="small" variant="ghost"
                            onClick=${() => change('Security/removePasskey', { passkeyId: passkey.id })}>${label('remove')}<//>`}</td>
                    </tr>`)}
                </tbody>
            <//>
        </div>`}
        ${own && html`<form id="passkey-add-form" onSubmit=${add}>
            <div class="f-form-row">
                <input type="text" class="f-input passkey-name" id="passkey-name" maxlength="255" placeholder=${label('passkey_name')} aria-label=${label('name')}
                    required value=${name} onInput=${event => setName(event.currentTarget.value)} />
                <${Button} type="submit" aria-busy=${busy ? 'true' : undefined}>${label('add_passkey')}<//>
            </div>
        </form>`}
    <//>`;
}

/** The user's keys as they are now. */
async function loadKeys() {
    const answers = await call([['ApiKey/get', {}, 'k']]);
    const got = answers && answer(answers, 'k');
    if (got) {
        keys.value = got.list;
    }
}

/** A change to the keys, then the keys as they are now: the change's result, or null when refused. */
async function changeKeys(args) {
    const answers = await call([['ApiKey/set', args, 's'], ['ApiKey/get', {}, 'k']]);
    if (!answers) {
        return null;
    }
    const done = answer(answers, 's');
    const list = read(answers, 'k', got => got.list);
    if (done && list) {
        keys.value = list;
    }
    return done;
}

const NEW_KEY = { name: '', access: 'read', mailboxIds: [] };

/** Profile › API Keys: one's own keys, a new one shown once, and a form for another. */
export function ApiKeys() {
    const data = page.value;
    const [token, setToken] = useState(null);
    const [form, setForm] = useState(NEW_KEY);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    if (!data || data.page !== 'apiKeys') {
        return null;
    }
    if (!keys.value) {
        return html`<${PasswordGate} description=${label('gate_api_keys')} onConfirmed=${loadKeys} />`;
    }
    const set = (name, value) => setForm(was => ({ ...was, [name]: value }));
    const create = async event => {
        event.preventDefault();
        setBusy(true);
        const done = await changeKeys({ create: { key: { ...form, mailboxIds: form.mailboxIds.length ? form.mailboxIds : null } } });
        if (done && done.created) {
            setToken(done.created.key.token);
            setForm(NEW_KEY);
            setErrors({});
        } else if (done) {
            setErrors(done.notCreated.key.messages || {});
        }
        setBusy(false);
    };
    const revoke = async key => {
        if (!(await confirm({ title: label('revoke_confirm'), confirm: label('revoke'), tone: 'danger' }))) {
            return;
        }
        const done = await changeKeys({ destroy: [key.id] });
        if (done && done.destroyed) {
            toast(label('revoked'));
        }
    };
    const names = ids => ids ? mailboxes.filter(mailbox => ids.includes(mailbox.id)).map(mailbox => mailbox.name).join(' | ') : label('all');
    const columns = ['name', 'key', 'access', 'mailboxes', 'last_used'].map(name => label(name));

    return html`<div class="settings-form settings-form--wide">
        <p class="f-help">${label('api_help')}</p>

        ${token && html`<${Alert} tone="success">
            ${label('new_key_shown')}
            <div class="f-row api-key-new">
                <input type="text" class="f-input" value=${token} readonly aria-label=${label('api_key')} onClick=${event => event.currentTarget.select()} />
                <${CopyButton} value=${token} messages=${{ copy: label('copy'), copied: label('copied'), failed: label('copy_failed') }} />
            </div>
        <//>`}

        ${keys.value.length > 0 && html`<${FormSection} title=${label('api_keys')} level=${3}>
            <div class="f-table__scroll" tabindex="0" role="region" aria-label=${label('api_keys')}>
                <${Table}>
                    <thead>
                        <tr>${columns.map(title => html`<th key=${title}>${title}</th>`)}<th></th></tr>
                    </thead>
                    <tbody>
                        ${keys.value.map(key => html`<tr key=${key.id}>
                            <th scope="row">${key.name}</th>
                            <td data-label=${columns[1]}><code>…${key.tokenPreview}</code></td>
                            <td data-label=${columns[2]}>${label(key.access)}</td>
                            <td data-label=${columns[3]}>${names(key.mailboxIds)}</td>
                            <td data-label=${columns[4]}>${key.lastUsedAt ? full(key.lastUsedAt) : label('never')}</td>
                            <td><${Button} size="small" variant="danger" onClick=${() => revoke(key)}>${label('revoke')}<//></td>
                        </tr>`)}
                    </tbody>
                <//>
            </div>
        <//>`}

        <form class="settings-form" onSubmit=${create}>
            <${FormSection} title=${label('new_key')} level=${3}>
                <${Field} label=${label('name')} for="api-key-name" layout="row" error=${errors.name || null}>
                    <input type="text" class="f-input" id="api-key-name" maxlength="255" required placeholder=${label('what_for')} value=${form.name}
                        aria-invalid=${errors.name ? 'true' : undefined} aria-describedby=${errors.name ? 'api-key-name-error' : undefined}
                        onInput=${event => set('name', event.currentTarget.value)} />
                <//>
                <${Segmented} legend=${label('access')}>
                    ${['read', 'write'].map(access => html`<${Segment} key=${access} name="api-key-access" value=${access} checked=${form.access === access}
                        onChange=${() => set('access', access)}>${label(access)}<//>`)}
                <//>
                <fieldset class="f-fieldset">
                    <legend>${label('mailboxes')}</legend>
                    ${mailboxes.map(mailbox => html`<${Checkbox} key=${mailbox.id} id=${'api-key-mailbox-' + mailbox.id} value=${mailbox.id}
                        checked=${form.mailboxIds.includes(mailbox.id)}
                        onChange=${event => set('mailboxIds', event.currentTarget.checked ? [...form.mailboxIds, mailbox.id] : form.mailboxIds.filter(id => id !== mailbox.id))}>${mailbox.name}<//>`)}
                    <p class="f-help">${label('api_all_mailboxes')}</p>
                    ${errors.mailboxIds && html`<p class="f-error">${errors.mailboxIds}</p>`}
                </fieldset>
            <//>
            <footer class="f-form-row settings-form__actions">
                <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('create_key')}<//>
            </footer>
        </form>
    </div>`;
}
