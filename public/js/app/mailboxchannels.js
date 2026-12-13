import { html } from 'htm/preact';
import { useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { AccentPicker, Alert, Button, CopyButton, Field, FormSection, Switch, Checkbox, confirm } from 'fruitui/preact';
import { label } from './config.js';
import { api, byId, result } from './api.js';
import { described, go, loadSettings, settings, toast, why } from './mailboxsettings.js';
import { full } from './time.js';

/*
 * A mailbox's channels besides Email (App\Misc\BrowserApp::mailboxSettingsData(): the channel's
 * settings as 'channel'): Website Chat and Telegram, each saved with its button, with
 * MailboxWebChat/get, /set, /newSecret and MailboxTelegram/get, /set.
 */

/** The open channel's settings (MailboxWebChat/get or MailboxTelegram/get). */
const channel = signal(null);
let channelFrom = null;

function load() {
    const data = loadSettings();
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
export function MailboxWebChat() {
    const data = load();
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
    const accents = data.accents || [];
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
                <a class="f-form-row f-form-row--link" href=${data.examplesUrl + '/proxy'} target="_blank" rel="noopener">
                    <span>${label('examples')}</span><span class="f-form-row__value">nginx, Caddy, Apache, Cloudflare, Netlify, Vercel, PHP</span></a>
            <//>
            <${FormSection} title=${label('signed_in_visitors')} level=${3} footer=${label('signed_in_help')}>
                <${Secret} name="identity" title=${label('secret')} value=${chat.identitySecret} rotateConfirm=${label('rotate_secret_confirm')} />
                <a class="f-form-row f-form-row--link" href=${data.examplesUrl + '/sign-in'} target="_blank" rel="noopener">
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
export function MailboxTelegram() {
    const data = load();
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
