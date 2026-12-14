import { html } from 'htm/preact';
import { useEffect, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import {
    AccentPicker, Alert, Badge, Button, CopyButton, Dialog, Disclosure, Field, FormSection, Segment, Segmented, Switch, Checkbox, confirm,
} from 'fruitui/preact';
import { appConfig, label } from './config.js';
import { api, byId, result } from './api.js';
import { described, go, loadSettings, mailboxRoute, settings, toast, why } from './mailboxsettings.js';
import { full, relative } from './time.js';

/*
 * A mailbox's channels besides Email (the channel's settings as 'channel'), drawn by router.js
 * (routes()): Website Chat, Telegram and Nostr, each saved with its button, and Matrix, signed in
 * to; with MailboxWebChat/*, MailboxTelegram/*, MailboxMatrix/* and MailboxNostr/*.
 */

/** The open channel's settings (MailboxWebChat/get, MailboxTelegram/get, MailboxMatrix/get or MailboxNostr/get). */
const channel = signal(null);
let channelFrom = null;

/** The page's data and its channel's settings: page, its ID (only its own). */
function load(page) {
    const data = loadSettings(page);
    if (data && data !== channelFrom) {
        channelFrom = data;
        try {
            channel.value = result(byId(data.methodResponses), 'channel').list[0] || null;
        } catch (error) {
            channel.value = null;
        }
    }
    return data;
}

/** A channel's page, as mailboxPage() opens it: its settings (type/get) and its content. */
function channelPage(current, type, Content) {
    return {
        current,
        calls: id => [[type + '/get', { ids: [id] }, 'channel']],
        content: () => html`<div class="mailbox-settings-host"><${Content} /></div>`,
    };
}

/** The addresses drawn here: the channels' pages, in place of the mailbox's other pages. */
export function routes() {
    const urls = appConfig().urls;
    mailboxRoute(urls.mailbox_web_chat, channelPage('mailboxes.web_chat', 'MailboxWebChat', MailboxWebChat));
    mailboxRoute(urls.mailbox_telegram, channelPage('mailboxes.telegram', 'MailboxTelegram', MailboxTelegram));
    mailboxRoute(urls.mailbox_matrix, channelPage('mailboxes.matrix', 'MailboxMatrix', MailboxMatrix));
    mailboxRoute(urls.mailbox_nostr, channelPage('mailboxes.nostr', 'MailboxNostr', MailboxNostr));
}

/**
 * Saves a change to the channel (type: MailboxWebChat or MailboxTelegram) and gets it again, and the
 * list of the mailbox's pages (its value there may change): { refused, updated }, refused null when saved.
 */
async function save(type, patch) {
    const id = channel.value.id;
    try {
        const answers = await api([
            [type + '/set', { update: { [id]: patch } }, 's'],
            [type + '/get', { ids: [id] }, 'g'],
            ['MailboxSettings/get', { ids: [id], properties: ['pages'] }, 'p'],
        ]);
        const answer = result(answers, 's');
        const saved = result(answers, 'g').list[0];
        if (saved) {
            channel.value = saved;
        }
        const pages = result(answers, 'p').list[0];
        if (pages && settings.value) {
            settings.value = { ...settings.value, pages: pages.pages };
        }
        return { refused: answer.notUpdated && answer.notUpdated[id] ? answer.notUpdated[id] : null, updated: answer.updated && answer.updated[id] };
    } catch (error) {
        return { refused: { description: label('error_occurred') }, updated: null };
    }
}

/**
 * Runs one of the channel's methods (type: MailboxMatrix or MailboxNostr) for the mailbox and gets
 * the channel again: its answer, or why it failed ({ error }).
 */
async function act(type, method, args = {}) {
    const id = channel.value.id;
    try {
        const answers = await api([
            [type + '/' + method, { mailboxId: id, ...args }, 'r'],
            [type + '/get', { ids: [id] }, 'g'],
        ]);
        const saved = result(answers, 'g').list[0];
        if (saved) {
            channel.value = saved;
        }
        return result(answers, 'r');
    } catch (error) {
        return { error: label('error_occurred') };
    }
}

/** A row of facts: its name, and its value on the right. */
const Fact = ({ name, children }) => html`<div class="f-form-row"><span>${name}</span><span class="f-form-row__value">${children}</span></div>`;

const copyMessages = () => ({ copy: label('copy'), copied: label('copied'), failed: label('copy_failed') });

/** Its automatic messages, each a row leading to the channel's group on the Greeting or Auto Reply page. */
function AutomaticMessages({ rows }) {
    return rows && html`<${FormSection} title=${label('automatic_messages')} level=${3} footer=${label('messages_footer')}>
        ${rows.map(row => html`<a key=${row.url} class="f-form-row f-form-row--link" href=${row.url} onClick=${go}>
            <span>${row.label}</span><span class="f-form-row__value">${row.value}</span></a>`)}
    <//>`;
}

const LIMITS = [['newChats', 'new_chats', 100000], ['messages', 'chat_messages', 1000000], ['uploadsMb', 'files_mb', 1000000]];

/** The form for the chat's settings as saved (an empty limit is saved as its default). */
const chatForm = chat => ({
    isEnabled: chat.isEnabled, origins: chat.origins.join('\n'), replyTime: chat.replyTime, accent: chat.accent,
    limits: Object.fromEntries(LIMITS.map(([name]) => [name, String(chat.limits[name])])),
});

/**
 * Website Chat, saved with its button (what visitors see): on or off, its websites, what visitors see
 * and its limits; once saved, the code for websites, its own page and its secrets.
 */
function MailboxWebChat() {
    const data = load('mailboxes.web_chat');
    const chat = channel.value;
    const [form, setForm] = useState(() => (chat ? chatForm(chat) : null));
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    if (!data || !chat || !form || chat.isEnabled === undefined) {
        return null;
    }
    const set = (name, value) => setForm(previous => ({ ...previous, [name]: value }));
    const setLimit = (name, value) => setForm(previous => ({ ...previous, limits: { ...previous.limits, [name]: value } }));
    const error = name => errors[name] || null;
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        const { refused } = await save('MailboxWebChat', {
            isEnabled: form.isEnabled, origins: form.origins.split(/[\s,]+/).filter(Boolean), replyTime: form.replyTime, accent: form.accent,
            limits: Object.fromEntries(LIMITS.map(([name]) => [name, form.limits[name] === '' ? null : Number(form.limits[name])])),
        });
        setBusy(false);
        setErrors(refused ? refused.messages || {} : {});
        if (!refused) {
            setForm(chatForm(channel.value));
            toast(label('settings_saved'));
        } else if (!refused.messages) {
            toast(why(refused), 'danger');
        }
    };
    const accents = (data.choices && data.choices.accents) || [];
    return html`<div class="settings-form">
        <p class="f-help">${label('web_chat_help')}</p>
        <form id="page-form" class="settings-form" onSubmit=${submit}>
            <${FormSection}>
                <${Field} label=${label('enabled')} for="web_chat_enabled" layout="row">
                    <${Switch} id="web_chat_enabled" checked=${form.isEnabled} onChange=${event => set('isEnabled', event.currentTarget.checked)} />
                <//>
                <${Field} label=${label('websites')} for="web_chat_origins" description=${label('websites_help')} error=${error('origins')}>
                    <textarea class="f-input f-textarea" id="web_chat_origins" rows="3" placeholder="https://www.example.com" value=${form.origins}
                        aria-invalid=${error('origins') ? 'true' : undefined} aria-describedby=${described('web_chat_origins', true, error('origins'))}
                        onInput=${event => set('origins', event.currentTarget.value)}></textarea>
                <//>
            <//>
            <${FormSection} title=${label('what_visitors_see')} level=${3}>
                <${Field} label=${label('reply_time')} for="web_chat_reply_time" layout="row" description=${label('reply_time_help')} error=${error('replyTime')}>
                    <input class="f-input" id="web_chat_reply_time" maxLength="100" value=${form.replyTime} aria-invalid=${error('replyTime') ? 'true' : undefined}
                        aria-describedby=${described('web_chat_reply_time', true, error('replyTime'))} onInput=${event => set('replyTime', event.currentTarget.value)} />
                <//>
                <div class="f-form-row">
                    <span>${label('accent_color')}</span>
                    <${AccentPicker} value=${form.accent} onChange=${value => set('accent', value)}
                        messages=${Object.fromEntries(['label', ...accents].map(name => [name, label(name === 'label' ? 'accent_color' : name)]))} />
                </div>
            <//>
            <${FormSection} title=${label('limits_per_hour')} level=${3} footer=${label('limits_help')}>
                ${LIMITS.map(([name, text, max]) => html`<${Field} key=${name} label=${label(text)} for=${'web_chat_limit_' + name} layout="row" error=${error('limits/' + name)}>
                    <input type="number" class="f-input" id=${'web_chat_limit_' + name} min="1" max=${max} value=${form.limits[name]}
                        aria-invalid=${error('limits/' + name) ? 'true' : undefined} aria-describedby=${described('web_chat_limit_' + name, false, error('limits/' + name))}
                        onInput=${event => setLimit(name, event.currentTarget.value)} />
                <//>`)}
            <//>
            <footer class="f-form-row settings-form__actions">
                <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('save')}<//>
            </footer>
        </form>
        ${chat.snippet && html`
            <${FormSection} title=${label('on_your_website')} level=${3} footer=${label('snippet_help')}>
                <div class="f-form-row">
                    <pre>${chat.snippet}</pre>
                    <${CopyButton} size="small" value=${chat.snippet} messages=${copyMessages()}>${label('copy')}<//>
                </div>
                <${Field} label=${label('chat_link')} for="web_chat_link" description=${label('chat_link_help')}>
                    <div class="f-input-group">
                        <input class="f-input" id="web_chat_link" value=${chat.link} readOnly aria-describedby="web_chat_link-description" />
                        <${CopyButton} value=${chat.link} messages=${copyMessages()}>${label('copy')}<//>
                    </div>
                <//>
            <//>
            <${FormSection} title=${label('through_domain')} level=${3} footer=${label('through_domain_help')}>
                <${Secret} name="proxy" title=${label('proxy_secret')} value=${chat.proxySecret} rotateConfirm=${label('rotate_proxy_confirm')} />
                <a class="f-form-row f-form-row--link" href=${appConfig().urls.web_chat_examples + '/proxy'} target="_blank" rel="noopener">
                    <span>${label('examples')}</span><span class="f-form-row__value">nginx, Caddy, Apache, Cloudflare, Netlify, Vercel, PHP</span></a>
            <//>
            <${FormSection} title=${label('signed_in_visitors')} level=${3} footer=${label('signed_in_help')}>
                <${Secret} name="identity" title=${label('secret')} value=${chat.identitySecret} rotateConfirm=${label('rotate_secret_confirm')} />
                <a class="f-form-row f-form-row--link" href=${appConfig().urls.web_chat_examples + '/sign-in'} target="_blank" rel="noopener">
                    <span>${label('examples')}</span><span class="f-form-row__value">PHP, Node.js, Python</span></a>
            <//>`}
        <${AutomaticMessages} rows=${chat.automaticMessages} />
    </div>`;
}

/** One of the chat's secrets: copied, or made anew (what used the old one stops working); made when there is none. */
function Secret({ name, title, value, rotateConfirm }) {
    const [busy, setBusy] = useState(false);
    const make = async () => {
        if (value && !(await confirm({ title: rotateConfirm, confirm: label('rotate'), tone: 'danger' }))) {
            return;
        }
        setBusy(true);
        try {
            const answer = result(await api([['MailboxWebChat/newSecret', { mailboxId: channel.value.id, secret: name }, 'n']]), 'n');
            channel.value = { ...channel.value, [name + 'Secret']: answer.secret };
            toast(value ? label('secret_rotated') : label('secret_made'));
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
        setBusy(false);
    };
    return html`<div class="f-form-row">
        <span>${title}</span>
        <span class="f-row">
            ${value && html`<${CopyButton} size="small" value=${value} messages=${copyMessages()}>${label('copy')}<//>`}
            <${Button} size="small" variant=${value ? 'danger' : 'default'} aria-busy=${busy ? 'true' : undefined} onClick=${make}>${value ? label('rotate') : label('make_secret')}<//>
        </span>
    </div>`;
}

/**
 * Telegram: how Telegram sees the bot, and its settings, saved with the button, which connects it
 * again (or lets it go when turned off).
 */
function MailboxTelegram() {
    const data = load('mailboxes.telegram');
    const bot = channel.value;
    const [form, setForm] = useState(() => (bot ? { isEnabled: bot.isEnabled, token: bot.token, ignoreStart: bot.ignoreStart } : null));
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    if (!data || !bot || !form || bot.isEnabled === undefined) {
        return null;
    }
    const set = (name, value) => setForm(previous => ({ ...previous, [name]: value }));
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        const { refused, updated } = await save('MailboxTelegram', form);
        setBusy(false);
        setErrors(refused ? refused.messages || {} : {});
        if (refused) {
            if (!refused.messages) {
                toast(why(refused), 'danger');
            }
            return;
        }
        // Saved, but Telegram refused to connect it: why, above.
        if (updated && updated.connection) {
            channel.value = { ...channel.value, connection: updated.connection };
            toast(updated.connection.error, 'danger');
            return;
        }
        setForm(previous => ({ ...previous, token: channel.value.token }));
        toast(label('settings_saved'));
    };
    const tokenError = errors.token || null;
    return html`<div class="settings-form">
        <p class="f-help">${label('telegram_help')}</p>
        <${Connection} connection=${bot.connection} enabled=${bot.isEnabled} />
        <form id="page-form" class="settings-form" onSubmit=${submit}>
            <${FormSection} title=${label('bot')} level=${3}>
                <${Field} label=${label('enabled')} for="telegram_enabled" layout="row">
                    <${Switch} id="telegram_enabled" checked=${form.isEnabled} onChange=${event => set('isEnabled', event.currentTarget.checked)} />
                <//>
                <${Field} label=${label('bot_token')} for="telegram_token" layout="row" description=${label('bot_token_help')} error=${tokenError}>
                    <input type="password" class="f-input" id="telegram_token" value=${form.token} autocomplete="new-password" maxLength="255"
                        aria-invalid=${tokenError ? 'true' : undefined} aria-describedby=${described('telegram_token', true, tokenError)}
                        onInput=${event => set('token', event.currentTarget.value)} />
                <//>
                <${Checkbox} id="telegram_ignore_start" checked=${form.ignoreStart} onChange=${event => set('ignoreStart', event.currentTarget.checked)}>${label('ignore_start')}<//>
            <//>
            <footer class="f-form-row settings-form__actions">
                <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('save')}<//>
            </footer>
        </form>
        <${AutomaticMessages} rows=${bot.automaticMessages} />
    </div>`;
}

/** How Telegram sees the bot: its name, whether its messages come here, those waiting and its last error; or why Telegram couldn't be asked. */
function Connection({ connection, enabled }) {
    if (!connection) {
        return null;
    }
    if (connection.error) {
        return html`<${Alert} tone="danger">${connection.error}<//>`;
    }
    return html`<${Alert} tone=${enabled && !connection.receiving ? 'warning' : 'info'}>
        ${label('bot')}: <a href=${connection.bot.url} target="_blank" rel="noopener noreferrer">@${connection.bot.username}</a>
        ${enabled && html`
            <br />
            ${connection.receiving ? html`${label('receiving')}.${connection.pendingMessages ? ` ${label('messages_waiting')}: ${connection.pendingMessages}.` : ''}` : label('not_receiving')}
            ${connection.lastError && html`<br />${label('last_error')} (${full(connection.lastErrorAt)}): ${connection.lastError}`}`}
    <//>`;
}

/**
 * Matrix: signing in (the homeserver, checked first, then the account and its password), then the
 * account, turned off or on at once, a device verification and device keys to review; synced every
 * few seconds while the page is open.
 */
function MailboxMatrix() {
    const data = load('mailboxes.matrix');
    const matrix = channel.value;
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(null);
    const status = matrix && matrix.account ? matrix.account.status : null;
    useEffect(() => {
        if (status !== 'ready' && status !== 'verification') {
            return undefined;
        }
        const timer = setInterval(() => {
            if (!document.hidden) {
                act('MailboxMatrix', 'poll').then(answer => answer.error && setError(answer.error));
            }
        }, 5000);
        return () => clearInterval(timer);
    }, [status]);
    if (!data || !matrix || matrix.homeserver === undefined) {
        return null;
    }
    const perform = async (name, method, args) => {
        setBusy(name);
        const answer = await act('MailboxMatrix', method, args);
        setBusy(null);
        setError(answer.error || null);
        return answer;
    };
    const problem = error || matrix.problem;
    return html`<div class="settings-form">
        <p class="f-help">${label('matrix_help')}</p>
        ${problem && html`<${Alert} tone="danger" role="alert">${problem}<//>`}
        ${matrix.account
            ? html`<${MatrixAccount} matrix=${matrix} perform=${perform} busy=${busy} />`
            : html`<${MatrixLogin} key=${matrix.matrixUser} matrix=${matrix} perform=${perform} busy=${busy} clearError=${() => setError(null)} />`}
        <${AutomaticMessages} rows=${matrix.automaticMessages} />
    </div>`;
}

/** Signing in: the homeserver, checked (Next), then the account and its password, sent only to the checked homeserver. */
function MatrixLogin({ matrix, perform, busy, clearError }) {
    const [homeserver, setHomeserver] = useState(matrix.homeserver);
    const [checked, setChecked] = useState(null);
    const [user, setUser] = useState(matrix.matrixUser);
    const [password, setPassword] = useState('');
    const check = async event => {
        event.preventDefault();
        const answer = await perform('check', 'checkHomeserver', { homeserver });
        if (!answer.error && answer.homeserver) {
            setChecked(answer.homeserver);
        }
    };
    const connect = async event => {
        event.preventDefault();
        await perform('connect', 'connect', { homeserver: checked, user, password });
        setPassword('');
    };
    if (!checked) {
        return html`<form class="settings-form" onSubmit=${check}>
            <${FormSection}>
                <${Field} label=${label('homeserver_url')} for="matrix_homeserver" layout="row">
                    <input class="f-input" id="matrix_homeserver" inputMode="url" placeholder="matrix.example.org" required maxLength="1024" value=${homeserver}
                        onInput=${event => setHomeserver(event.currentTarget.value)} />
                <//>
            <//>
            <footer class="f-form-row settings-form__actions">
                <${Button} type="submit" variant="primary" aria-busy=${busy === 'check' ? 'true' : undefined}>${label('next')}<//>
            </footer>
        </form>`;
    }
    return html`<form class="settings-form" onSubmit=${connect}>
        <${FormSection}>
            <div class="f-form-row">
                <span>${label('homeserver_url')}</span>
                <span class="f-row"><span class="f-form-row__value">${checked}</span>
                    <${Button} size="small" onClick=${() => { setChecked(null); clearError(); }}>${label('change')}<//></span>
            </div>
            <${Field} label=${label('matrix_account')} for="matrix_user" layout="row">
                <input class="f-input" id="matrix_user" placeholder="support / @support:example.org" autocomplete="username" required maxLength="255" autoFocus
                    value=${user} onInput=${event => setUser(event.currentTarget.value)} />
            <//>
            <${Field} label=${label('password')} for="matrix_password" layout="row">
                <input type="password" class="f-input" id="matrix_password" autocomplete="current-password" required value=${password}
                    onInput=${event => setPassword(event.currentTarget.value)} />
            <//>
        <//>
        <footer class="f-form-row settings-form__actions">
            <${Button} type="submit" variant="primary" aria-busy=${busy === 'connect' ? 'true' : undefined}>${label('connect')}<//>
        </footer>
    </form>`;
}

/** The connected account: on or off, this device, a verification under way, keys to review, and signing out or a new device. */
function MatrixAccount({ matrix, perform, busy }) {
    const account = matrix.account;
    const verification = matrix.verification;
    const enable = async event => {
        const { refused } = await save('MailboxMatrix', { isEnabled: event.currentTarget.checked });
        if (refused) {
            toast(why(refused), 'danger');
        }
    };
    const reset = async () => {
        if (await confirm({ title: label('reset_confirm'), confirm: label('reset_device'), tone: 'danger' })) {
            perform('reset', 'resetDevice');
        }
    };
    const verify = action => perform(action, 'verify', { action, transaction: verification.transaction });
    const state = account.status === 'disabled' ? label('disabled') : account.isReady ? label('connected') : label('verify_device');
    return html`
        <${FormSection} footer=${account.status === 'verification' ? label('unverified_help') : null}>
            <${Field} label=${label('enabled')} for="matrix_enabled" layout="row">
                <${Switch} id="matrix_enabled" checked=${account.status !== 'disabled'} onChange=${enable} />
            <//>
            <${Fact} name=${label('matrix_account')}>${account.userId}<//>
            <${Fact} name=${label('homeserver_url')}>${account.homeserver}<//>
            <${Fact} name=${label('status')}><${Badge} tone=${account.isVerified ? 'success' : 'warning'}>${state}<//><//>
            <${Fact} name=${label('device')}><code>${account.deviceId}</code><//>
            ${account.fingerprint && html`<${Fact} name="Ed25519"><code>${account.fingerprint}</code><//>`}
            ${account.lastSyncedAt && html`<${Fact} name=${label('last_sync')}>${relative(account.lastSyncedAt)}<//>`}
        <//>
        ${account.status === 'verification' && html`<${FormSection} title=${label('verify_device')} level=${3} footer=${label('verify_from_client')}>
            ${verification && html`
                <${Fact} name=${label('device')}><code>${verification.peer}</code><//>
                ${verification.phase === 'requested' ? html`<div class="f-form-row">
                    <span class="f-row">
                        <${Button} size="small" variant="primary" aria-busy=${busy === 'accept' ? 'true' : undefined} onClick=${() => verify('accept')}>${label('accept')}<//>
                        <${Button} size="small" aria-busy=${busy === 'cancel' ? 'true' : undefined} onClick=${() => verify('cancel')}>${label('cancel')}<//>
                    </span>
                </div>` : verification.numbers && !verification.confirmed ? html`<div class="f-form-row">
                    <div>
                        <span>${label('compare_numbers')}</span>
                        <p class="f-title-2">${verification.numbers.join(' — ')}</p>
                    </div>
                    <span class="f-row">
                        <${Button} size="small" variant="primary" aria-busy=${busy === 'confirm' ? 'true' : undefined} onClick=${() => verify('confirm')}>${label('numbers_match')}<//>
                        <${Button} size="small" aria-busy=${busy === 'cancel' ? 'true' : undefined} onClick=${() => verify('cancel')}>${label('cancel')}<//>
                    </span>
                </div>` : html`<div class="f-form-row">
                    <span>${label('waiting_client')}</span>
                    <${Button} size="small" aria-busy=${busy === 'cancel' ? 'true' : undefined} onClick=${() => verify('cancel')}>${label('cancel')}<//>
                </div>`}`}
        <//>`}
        ${matrix.reviews.map(review => html`<${FormSection} key=${review.id} title=${label('review_keys')} level=${3} footer=${label('review_help')}>
            <${Fact} name=${label('matrix_account')}>${review.user}<//>
            <div class="f-form-row"><code class="channel-key">${review.master}</code></div>
            ${review.devices.map(device => html`<div class="f-form-row" key=${device.id}>
                <div>
                    <span>${device.id}</span>
                    <p class="f-help">Ed25519: <code class="channel-key">${device.signing}</code></p>
                    <p class="f-help">Curve25519: <code class="channel-key">${device.curve}</code></p>
                </div>
            </div>`)}
            <div class="f-form-row">
                <${Button} size="small" aria-busy=${busy === 'review' + review.id ? 'true' : undefined}
                    onClick=${() => perform('review' + review.id, 'approveDevices', { reviewId: review.id, fingerprint: review.fingerprint })}>${label('checked_keys')}<//>
            </div>
        <//>`)}
        <${FormSection} footer=${label('reset_help')}>
            <div class="f-form-row">
                <span class="f-row">
                    <${Button} size="small" aria-busy=${busy === 'disconnect' ? 'true' : undefined} onClick=${() => perform('disconnect', 'disconnect')}>${label('disconnect')}<//>
                    <${Button} size="small" variant="danger" aria-busy=${busy === 'reset' ? 'true' : undefined} onClick=${reset}>${label('reset_device')}<//>
                </span>
            </div>
        <//>`;
}

const LISTENER = {
    running: ['success', 'running'], restarting: ['accent', 'restarting'], stale: ['danger', 'not_responding'], stopped: ['danger', 'stopped'],
    never: ['warning', 'not_started'], disabled: ['neutral', 'off'],
};
const RELAY = { connected: ['success', 'relay_connected'], connecting: ['warning', 'relay_connecting'], reconnecting: ['warning', 'relay_reconnecting'], none: ['neutral', 'relay_none'] };

/** The form for the channel's settings as saved: relays one per line. */
const nostrForm = nostr => ({
    isEnabled: nostr.isEnabled, inboxRelays: nostr.inboxRelays.join('\n'), announceRelays: nostr.announceRelays.join('\n'),
    profileName: nostr.profileName, profileAbout: nostr.profileAbout, nip05: nostr.nip05,
});

/**
 * Nostr: the mailbox's identity, the relay listener (and what each relay holds, when checked), its
 * keys (each change asks for the user's password), and its settings, saved with the button.
 */
function MailboxNostr() {
    const data = load('mailboxes.nostr');
    const nostr = channel.value;
    const [form, setForm] = useState(() => (nostr && nostr.isEnabled !== undefined ? nostrForm(nostr) : null));
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(null);
    const [notice, setNotice] = useState(null);
    const [nsec, setNsec] = useState(null);
    const [checked, setChecked] = useState(null);
    const [dialog, setDialog] = useState(null);
    if (!data || !nostr || !form) {
        return null;
    }
    const set = (name, value) => setForm(previous => ({ ...previous, [name]: value }));
    const error = name => errors[name] || null;
    const relays = text => text.split(/[\s,]+/).filter(Boolean);
    const submit = async event => {
        event.preventDefault();
        setBusy('save');
        const { refused } = await save('MailboxNostr', {
            isEnabled: form.isEnabled, inboxRelays: relays(form.inboxRelays), announceRelays: relays(form.announceRelays),
            profileName: form.profileName, profileAbout: form.profileAbout, nip05: form.nip05,
        });
        setBusy(null);
        setErrors(refused ? refused.messages || {} : {});
        if (!refused) {
            setForm(nostrForm(channel.value));
            toast(label('settings_saved'));
        } else if (!refused.messages) {
            toast(why(refused), 'danger');
        }
    };
    const perform = async (name, method, args) => {
        setBusy(name);
        const answer = await act('MailboxNostr', method, args);
        setBusy(null);
        return answer;
    };
    const announce = async () => {
        const answer = await perform('announce', 'announce');
        toast(answer.error || answer.message, answer.error ? 'danger' : 'success');
    };
    const checkRelays = async () => {
        const answer = await perform('check', 'checkRelays');
        if (answer.error) {
            toast(answer.error, 'danger');
        }
        setChecked(answer.relays && answer.relays.length ? answer.relays : null);
    };
    const keyChanged = answer => {
        setDialog(null);
        if (answer.nsec) {
            setNsec(answer.nsec);
        } else {
            setNotice(answer.message);
        }
    };
    const identity = nostr.identity;
    return html`<div class="settings-form">
        <p class="f-help">${label('nostr_help')}</p>
        ${identity && html`<${NostrIdentity} identity=${identity} />`}
        <${NostrListener} nostr=${nostr} busy=${busy === 'check'} checkRelays=${checkRelays} />
        ${checked && html`<${RelayCheck} rows=${checked} />`}
        ${nsec && html`<${Alert} tone="warning">
            <strong>${label('private_key')}</strong> <small>${label('private_key_note')}</small>
            <pre class="channel-key">${nsec}</pre>
            <${CopyButton} size="small" value=${nsec} messages=${copyMessages()}>${label('copy')}<//>
        <//>`}
        ${notice && html`<${Alert} tone="success" role="status">${notice}<//>`}
        ${identity
            ? html`<${NostrKeys} nostr=${nostr} open=${setDialog} />`
            : html`<${FirstKey} perform=${perform} busy=${busy} done=${answer => setNotice(answer.message)} />`}
        <form id="page-form" class="settings-form" onSubmit=${submit}>
            <${FormSection}>
                <${Field} label=${label('enabled')} for="nostr_enabled" layout="row" error=${error('isEnabled')}>
                    <${Switch} id="nostr_enabled" checked=${form.isEnabled} aria-invalid=${error('isEnabled') ? 'true' : undefined}
                        aria-describedby=${described('nostr_enabled', false, error('isEnabled'))}
                        onChange=${event => set('isEnabled', event.currentTarget.checked)} />
                <//>
            <//>
            <${FormSection} title=${label('relays')} level=${3}>
                ${[['inboxRelays', 'nostr_inbox_relays', 'inbox_relays'], ['announceRelays', 'nostr_announce_relays', 'announce_relays']].map(([name, id, text]) => html`
                    <${Field} key=${name} label=${label(text)} for=${id} description=${label(text + '_help')} error=${error(name)}>
                        <textarea class="f-input f-textarea" id=${id} rows="4" placeholder="wss://" value=${form[name]} aria-invalid=${error(name) ? 'true' : undefined}
                            aria-describedby=${described(id, true, error(name))} onInput=${event => set(name, event.currentTarget.value)}></textarea>
                    <//>`)}
            <//>
            <${FormSection} title=${label('public_profile')} level=${3}>
                <${Field} label=${label('name')} for="nostr_profile_name" layout="row" error=${error('profileName')}>
                    <input class="f-input" id="nostr_profile_name" maxLength="255" placeholder=${settings.value ? settings.value.name : ''} value=${form.profileName}
                        aria-invalid=${error('profileName') ? 'true' : undefined} aria-describedby=${described('nostr_profile_name', false, error('profileName'))}
                        onInput=${event => set('profileName', event.currentTarget.value)} />
                <//>
                <${Field} label=${label('about')} for="nostr_profile_about" error=${error('profileAbout')}>
                    <textarea class="f-input f-textarea" id="nostr_profile_about" rows="3" value=${form.profileAbout} aria-invalid=${error('profileAbout') ? 'true' : undefined}
                        aria-describedby=${described('nostr_profile_about', false, error('profileAbout'))} onInput=${event => set('profileAbout', event.currentTarget.value)}></textarea>
                <//>
                <${Field} label=${label('address')} for="nostr_nip05" description=${label('nip05_help')} error=${error('nip05')}>
                    <input class="f-input" id="nostr_nip05" maxLength="255" placeholder="support@yourdomain.com" value=${form.nip05} aria-invalid=${error('nip05') ? 'true' : undefined}
                        aria-describedby=${described('nostr_nip05', true, error('nip05'))} onInput=${event => set('nip05', event.currentTarget.value)} />
                <//>
                ${identity && identity.addressDomain && identity.isAddressServedHere && html`<div class="f-form-row">
                    <${Badge} tone="success">${label('served_automatically', { domain: identity.addressDomain })}<//></div>`}
            <//>
            ${nostr.nip05File && html`<${FormSection} title=${label('host_file', { url: nostr.nip05File.url })} level=${3} footer=${label('host_file_help')}>
                <div class="f-form-row">
                    <pre>${nostr.nip05File.json}</pre>
                    <${CopyButton} size="small" value=${nostr.nip05File.json} messages=${copyMessages()}>${label('copy')}<//>
                </div>
            <//>`}
            <footer class="f-form-row settings-form__actions">
                ${identity && html`<${Button} title=${label('publish_title')} aria-busy=${busy === 'announce' ? 'true' : undefined} onClick=${announce}>${label('publish_now')}<//>`}
                <${Button} type="submit" variant="primary" aria-busy=${busy === 'save' ? 'true' : undefined}>${label('save')}<//>
            </footer>
        </form>
        <${FormSection} title=${label('how_it_works')} level=${3}>
            ${['how_listener', 'how_customers', 'how_replies'].map(key => html`<div class="f-form-row" key=${key}><span class="f-help">${label(key)}</span></div>`)}
        <//>
        <${AutomaticMessages} rows=${nostr.automaticMessages} />
        ${dialog && html`<${KeyDialog} dialog=${dialog} close=${() => setDialog(null)} done=${keyChanged} />`}
    </div>`;
}

/** The mailbox's identity: its key, its address and where that is served, and the messages that came and went. */
function NostrIdentity({ identity }) {
    return html`<${FormSection} title=${label('identity')} level=${3}>
        <${Fact} name=${label('public_key')}>
            <code class="channel-key">${identity.npub}</code> <${CopyButton} size="small" value=${identity.npub} messages=${copyMessages()} />
        <//>
        <${Fact} name=${label('hex')}>
            <small class="f-muted channel-key">${identity.pubkey}</small> <${CopyButton} size="small" value=${identity.pubkey} messages=${copyMessages()} />
        <//>
        ${identity.keyCreatedAt && html`<${Fact} name=${label('key_since')}>${full(identity.keyCreatedAt)}<//>`}
        ${identity.address && html`<${Fact} name=${label('address')}>
            ${identity.address} ${identity.isAddressServedHere ? html`<${Badge} tone="success">${label('served_here')}<//>`
                : html`<${Badge} tone="warning">${label('needs_file', { domain: identity.addressDomain })}<//>`}
        <//>`}
        <${Fact} name=${label('messages')}>
            ${label('in_out', { in: identity.received, out: identity.sent })}${identity.failed > 0 && html`, <span class="f-error nostr-inline">${label('failed_count', { failed: identity.failed })}</span>`}
        <//>
        <${Fact} name=${label('last_message')}>${identity.lastMessageAt ? full(identity.lastMessageAt) : label('never')}<//>
        <${Fact} name=${label('last_announced')}>${identity.lastAnnouncedAt ? full(identity.lastAnnouncedAt) : label('never')}<//>
    <//>`;
}

/** The relay listener: its state, the cron job, each inbox relay's connection, legacy messages and its log. */
function NostrListener({ nostr, busy, checkRelays }) {
    const listener = nostr.listener;
    const [tone, text] = LISTENER[listener.state] || ['neutral', listener.state];
    const legacy = nostr.legacy;
    const alerts = {
        stopped: ['danger', label('listener_stopped', { ago: relative(listener.stoppedAt), reason: listener.stopReason || '?' })],
        stale: ['danger', label('listener_stale', { ago: relative(listener.heartbeatAt) })],
        never: ['warning', label('listener_never')],
    };
    const alert = alerts[listener.state];
    return html`
        ${alert && html`<${Alert} tone=${alert[0]}>${alert[1]}<//>`}
        ${listener.cronOk === false && html`<${Alert} tone="danger">${label('cron_down', { ago: relative(listener.cronLastRun) })}<//>`}
        ${legacy && html`<${Alert} tone="warning">${label('legacy_dms', { count: legacy.count, ago: relative(legacy.lastAt), npub: legacy.from })} ${label('legacy_help')}<//>`}
        <${FormSection} title=${label('listener')} level=${3} footer=${listener.cronOk === true ? label('cron_ran', { ago: relative(listener.cronLastRun) }) : null}>
            <div class="f-form-row">
                <div>
                    <${Badge} tone=${tone}>${label(text)}<//>
                    ${listener.state === 'disabled' && html`<p class="f-help">${label('listener_off')}</p>`}
                    ${listener.state === 'running' && html`<p class="f-help">
                        ${label('listener_running', { pid: listener.pid || '?', host: listener.host || '?', started: relative(listener.startedAt), ends: relative(listener.endsAt) })}
                        ${' '}${label('last_heartbeat', { ago: relative(listener.heartbeatAt) })}</p>`}
                    ${listener.state === 'restarting' && html`<p class="f-help">${label('listener_restarting', { ago: relative(listener.stoppedAt) })}</p>`}
                </div>
            </div>
            ${listener.state !== 'disabled' && listener.relays.map(relay => html`<${ListenerRelay} key=${relay.url} relay=${relay} />`)}
            ${listener.state !== 'disabled' && html`<div class="f-form-row">
                <span class="f-help">${label('check_relays_help')}</span>
                <${Button} size="small" aria-busy=${busy ? 'true' : undefined} onClick=${checkRelays}>${label('check_relays')}<//>
            </div>`}
            ${listener.log !== '' && html`<${Disclosure} title=${label('show_log')}>
                <p class="f-muted">storage/logs/nostr-listen.log</p>
                <pre class="nostr-log">${listener.log}</pre>
            <//>`}
        <//>`;
}

/** An inbox relay as the listener sees it: connected since, its messages, and whether it is subscribed or why not. */
function ListenerRelay({ relay }) {
    const [tone, text] = RELAY[relay.state] || ['neutral', relay.state];
    const details = relay.state === 'connected'
        ? (relay.isCaughtUp ? label('subscribed') : label('waiting_relay')) + (relay.isAuthed ? ', ' + label('authenticated') : '')
        : relay.state === 'reconnecting' ? label('retry_in', { s: relay.retryIn ?? '?' }) : '';
    return html`<div class="f-form-row">
        <div>
            <code class="channel-key">${relay.url}</code>
            <p class="f-help">
                ${label('messages')}: ${relay.messages}${relay.lastEventAt && ` (${label('last')} ${relative(relay.lastEventAt)})`}
                ${details && ` · ${details}`}
            </p>
            ${relay.error && html`<p class="f-error">${relay.error}</p>`}
        </div>
        <span class="f-row">
            ${relay.state === 'connected' && relay.since && html`<small class="f-muted">${label('since')} ${relative(relay.since)}</small>`}
            <${Badge} tone=${tone}>${label(text)}<//>
        </span>
    </div>`;
}

/** What each relay holds for the mailbox (Check Relays): gift wraps, legacy messages, its profile and DM relay list. */
function RelayCheck({ rows }) {
    return html`<${FormSection} title=${label('check_relays')} level=${3} footer=${label('check_relays_footer')}>
        ${rows.map(row => html`<div class="f-form-row" key=${row.url}>
            <div>
                <code class="channel-key">${row.url}</code>${row.isInbox && html` <small class="f-muted">${label('inbox')}</small>`}
                <p class="f-help">
                    ${[
                        `${label('gift_wraps')}: ${row.wraps}`, `${label('legacy_nip04')}: ${row.legacy}`,
                        `${label('profile')}: ${row.hasProfile ? label('found') : label('missing')}`,
                        `${label('dm_relays')}: ${row.dmRelays === null ? label('missing') : row.dmRelays.join(' ')}`,
                    ].join(' · ')}
                    ${row.unseenWraps > 0 && html` <${Badge} tone="warning">${label('not_yet_received', { n: row.unseenWraps })}<//>`}
                </p>
                ${row.error && html`<p class="f-error">${row.error}</p>`}
            </div>
            <${Badge} tone=${row.ok ? 'success' : 'danger'}>${row.ok ? label('ok') : label('failed')}<//>
        </div>`)}
    <//>`;
}

/** The mailbox's first key: made here, or imported. */
function FirstKey({ perform, busy, done }) {
    const [nsec, setNsec] = useState('');
    const [error, setError] = useState(null);
    const run = async (name, method, args) => {
        const answer = await perform(name, method, args);
        setError(answer.error || null);
        if (!answer.error) {
            setNsec('');
            done(answer);
        }
    };
    return html`<${FormSection} title=${label('keys')} level=${3}>
        <${Alert} tone="warning">${label('no_keypair')}<//>
        <div class="f-form-row">
            <${Button} variant="primary" aria-busy=${busy === 'generate' ? 'true' : undefined} onClick=${() => run('generate', 'generateKey')}>${label('generate_keypair')}<//>
        </div>
        <form onSubmit=${event => { event.preventDefault(); run('import', 'importKey', { nsec }); }}>
            <${Field} label=${label('import_key')} for="nostr_nsec" description=${label('import_key_help')} error=${error}>
                <div class="f-input-group">
                    <input type="password" id="nostr_nsec" class="f-input" placeholder="nsec1…" autocomplete="off" required value=${nsec}
                        aria-invalid=${error ? 'true' : undefined} aria-describedby=${described('nostr_nsec', true, error)} onInput=${event => setNsec(event.currentTarget.value)} />
                    <${Button} type="submit" aria-busy=${busy === 'import' ? 'true' : undefined}>${label('import')}<//>
                </div>
            <//>
        </form>
    <//>`;
}

/** The keys: retired ones (each may be deleted), and showing or replacing the current one; each in a dialog asking for the password. */
function NostrKeys({ nostr, open }) {
    return html`<${FormSection} title=${label('keys')} level=${3} footer=${label('keys_help')}>
        ${nostr.retiredKeys.map(key => html`<div class="f-form-row" key=${key.id}>
            <div>
                <span>${label('retired_key')}</span>
                <p class="f-help"><code class="channel-key" title=${key.pubkey}>${key.npub}</code></p>
                <p class="f-help">
                    ${key.createdAt && `${label('used')}: ${full(key.createdAt)} · `}${key.retiredAt && `${label('retired')}: ${full(key.retiredAt)} · `}
                    ${label('messages')}: ${key.messages}${key.lastMessageAt && ` (${label('last')} ${full(key.lastMessageAt)})`}
                </p>
            </div>
            <${Button} size="small" variant="danger" onClick=${() => open({ kind: 'delete', key })}>${label('delete_key_menu')}<//>
        </div>`)}
        <div class="f-form-row">
            <span class="f-row">
                <${Button} size="small" onClick=${() => open({ kind: 'reveal' })}>${label('show_private_menu')}<//>
                <${Button} size="small" variant="danger" onClick=${() => open({ kind: 'replace' })}>${label('replace_menu')}<//>
            </span>
        </div>
    <//>`;
}

/** A change to the keys, with the user's password: showing the private key, replacing it (REPLACE typed), or deleting a retired one (DELETE typed). */
function KeyDialog({ dialog, close, done }) {
    const [fields, setFields] = useState({ password: '', confirm: '', nsec: '', mode: 'generate' });
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const set = (name, value) => setFields(previous => ({ ...previous, [name]: value }));
    const kind = dialog.kind;
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        const args = { password: fields.password };
        if (kind !== 'reveal') {
            args.confirm = fields.confirm;
        }
        if (kind === 'replace' && fields.mode === 'import') {
            args.nsec = fields.nsec;
        }
        if (kind === 'delete') {
            args.keyId = dialog.key.id;
        }
        const answer = await act('MailboxNostr', { reveal: 'revealKey', replace: 'replaceKey', delete: 'deleteRetiredKey' }[kind], args);
        setBusy(false);
        if (answer.error) {
            setError(answer.error);
            return;
        }
        done(answer);
    };
    const title = { reveal: label('show_private_key'), replace: label('replace_key'), delete: label('delete_retired_key') }[kind];
    return html`<${Dialog} open onClose=${close} aria-labelledby="nostr-key-title">
        <form onSubmit=${submit}>
            <header class="f-dialog__header"><h2 id="nostr-key-title">${title}</h2></header>
            <div class="f-dialog__body f-stack">
                ${kind === 'reveal' && html`<p>${label('backup_help')}</p>`}
                ${kind === 'replace' && html`<p>${label('replace_help')}</p>
                    <${Segmented} legend=${label('new_key')}>
                        <${Segment} name="nostr_replace_mode" value="generate" checked=${fields.mode === 'generate'} onChange=${() => set('mode', 'generate')}>${label('generate')}<//>
                        <${Segment} name="nostr_replace_mode" value="import" checked=${fields.mode === 'import'} onChange=${() => set('mode', 'import')}>${label('import')}<//>
                    <//>
                    ${fields.mode === 'import' && html`<input type="password" class="f-input" placeholder=${label('nsec_placeholder')} aria-label=${label('import_key')} autocomplete="off"
                        required value=${fields.nsec} onInput=${event => set('nsec', event.currentTarget.value)} />`}`}
                ${kind === 'delete' && html`<p class="f-error">${label('unreadable_forever')}</p><p><code class="channel-key">${dialog.key.npub}</code></p>`}
                ${error && html`<${Alert} tone="danger" role="alert">${error}<//>`}
                <${Field} label=${label('your_password')} for="nostr_key_password">
                    <input type="password" class="f-input" id="nostr_key_password" autocomplete="current-password" required autoFocus value=${fields.password}
                        onInput=${event => set('password', event.currentTarget.value)} />
                <//>
                ${kind !== 'reveal' && html`<${Field} label=${label(kind === 'replace' ? 'type_replace' : 'type_delete')} for="nostr_key_confirm">
                    <input class="f-input" id="nostr_key_confirm" autocomplete="off" required value=${fields.confirm} onInput=${event => set('confirm', event.currentTarget.value)} />
                <//>`}
            </div>
            <footer class="f-dialog__footer">
                <${Button} type="button" onClick=${close}>${label('cancel')}<//>
                <${Button} type="submit" variant=${kind === 'reveal' ? 'primary' : 'danger'} aria-busy=${busy ? 'true' : undefined}>${title}<//>
            </footer>
        </form>
    <//>`;
}
