import { html } from 'htm/preact';
import { useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Badge, Button, Checkbox, Disclosure, Field, FormSection, Table, confirm } from 'fruitui/preact';
import { addLabels, appConfig, choice, label } from './config.js';
import { api, byId, result } from './api.js';
import { described, go, navigate, toast } from './mailboxsettings.js';
import { seed } from './router.js';
import { fields, page, saved, useAutoSave } from './appsettings.js';
import { full } from './time.js';

/*
 * Settings › API & Webhooks (App\Jmap\Types\ApiSettings and Webhooks), drawn in the browser
 * (appsettings.js, router.js): the global key, with another made on request; the websites that may call the API from
 * a browser, saved as they change; users' keys, to revoke; and the webhooks as rows, each opening a
 * level of its own (webhookLevel()) that saves as it changes. A new webhook
 * is added with its button, then opens as its own level.
 */

/** The webhooks as rows (id, url, events), kept current as the open one changes. */
const webhooks = signal(null);
let rowsFrom = null;

/** A webhook's address ('new': one to add). */
function webhookUrl(id) {
    return appConfig().urls.webhook.replace(':id', id);
}

/** The webhook open beside the section ("new" for one to add), null when none is. */
function openWebhook() {
    const found = window.location.pathname.match(/\/webhook\/(new|\d+)\/?$/);
    return found ? found[1] : null;
}

function rows() {
    const data = page.value;
    if (data && data.answers !== rowsFrom) {
        rowsFrom = data.answers;
        try {
            webhooks.value = result(data.answers, 'webhooks').list;
        } catch (error) {
            webhooks.value = [];
        }
    }
    return webhooks.value || [];
}

async function refreshRows() {
    try {
        webhooks.value = result(await api([['Webhook/get', { properties: ['id', 'url', 'events'] }, 'w']]), 'w').list;
    } catch (error) {
        // The rows stay as they were.
    }
}

/** A read-only value to copy (a key), on a row. */
const readonly = (id, title, value, description = null) => html`<${Field} label=${title} for=${id} layout="row" description=${description}>
    <input class="f-input" id=${id} value=${value} readOnly aria-describedby=${description ? id + '-description' : undefined} />
<//>`;

/** Settings › API & Webhooks. */
export function ApiSettings() {
    const state = useAutoSave();
    const { text } = fields(state);
    const current = saved.value;
    const [busy, setBusy] = useState(false);
    const newKey = async () => {
        if (!(await confirm({ title: label('new_api_key_confirm'), confirm: label('new_api_key'), tone: 'danger' }))) {
            return;
        }
        setBusy(true);
        try {
            const answer = result(await api([['ApiSettings/newKey', {}, 'k']]), 'k');
            saved.value = { ...saved.value, apiKey: answer.apiKey };
            toast(label('new_api_key_done'));
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
        setBusy(false);
    };
    const revoke = async key => {
        if (!(await confirm({ title: label('api_revoke_confirm'), confirm: label('api_revoke'), tone: 'danger' }))) {
            return;
        }
        try {
            result(await api([['ApiSettings/revokeKey', { id: key.id }, 'r']]), 'r');
            const keys = saved.value.userKeys;
            const index = keys.findIndex(one => one.id === key.id);
            const next = keys[index + 1] || keys[index - 1];
            saved.value = { ...saved.value, userKeys: keys.filter(one => one.id !== key.id) };
            toast(label('api_revoked'));
            // Focus stays in the list: the next key's Revoke, else the words that none are left.
            setTimeout(() => document.getElementById(next ? 'revoke-key-' + next.id : 'api-no-keys')?.focus());
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
    };
    const open = openWebhook();
    return html`<form id="page-form" class="settings-form" onSubmit=${event => event.preventDefault()}>
        <${FormSection} title=${label('api_section')} level=${3}>
            ${readonly('settings-apiKey', label('api_key'), current.apiKey, label('api_key_help') + ' ' + label('api_key_header'))}
            ${text('corsHosts', label('cors_hosts'), { placeholder: 'https://example.org' }, label('cors_hosts_help'))}
            <div class="f-form-row">
                <${Button} onClick=${newKey} disabled=${busy} aria-busy=${busy ? 'true' : undefined}>${label('new_api_key')}<//>
            </div>
        <//>
        <${FormSection} title=${label('api_keys')} level=${3}>
            ${current.userKeys.length ? html`<div class="f-table__scroll" tabindex="0" role="region" aria-label=${label('api_keys')}>
                <${Table}>
                    <thead>
                        <tr>
                            <th>${label('api_user')}</th>
                            <th>${label('api_key_name')}</th>
                            <th>${label('api_key_token')}</th>
                            <th>${label('api_access')}</th>
                            <th>${label('api_mailboxes')}</th>
                            <th>${label('api_last_used')}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        ${current.userKeys.map(key => html`<tr key=${key.id}>
                            <td data-label=${label('api_user')}>${key.userName}</td>
                            <th scope="row">${key.name}</th>
                            <td data-label=${label('api_key_token')}><code>…${key.tokenPreview}</code></td>
                            <td data-label=${label('api_access')}>${label(key.access === 'write' ? 'api_read_write' : 'api_read_only')}</td>
                            <td data-label=${label('api_mailboxes')}>${key.mailboxes ? key.mailboxes.join(' | ') : label('api_all')}</td>
                            <td data-label=${label('api_last_used')}>${key.lastUsedAt ? full(key.lastUsedAt) : label('api_never')}</td>
                            <td><${Button} id=${'revoke-key-' + key.id} variant="danger" size="small" onClick=${() => revoke(key)}>${label('api_revoke')}<//></td>
                        </tr>`)}
                    </tbody>
                <//>
            </div>` : html`<p class="f-muted" id="api-no-keys" tabIndex="-1">${label('api_no_keys')}</p>`}
        <//>
        <${FormSection} title=${label('webhooks')} level=${3} footer=${label('webhooks_footer')}>
            ${readonly('settings-webhookSecret', label('webhook_secret'), current.webhookSecret)}
            ${rows().map(webhook => html`<a key=${webhook.id} class="f-form-row f-form-row--link" href=${webhookUrl(webhook.id)}
                onClick=${go} aria-current=${open === webhook.id ? 'page' : undefined}>
                <span class="webhook-row__url">${webhook.url}</span>
                <span class="f-form-row__value">${choice('webhook_events_count', webhook.events.length, { count: webhook.events.length })}</span>
            </a>`)}
            <div class="f-form-row">
                <a class="f-button" href=${webhookUrl('new')} onClick=${go}
                    aria-current=${open === 'new' ? 'page' : undefined}>${label('add_webhook')}</a>
            </div>
        <//>
    </form>`;
}

/** The level's data: the webhook (null to add one) and the choices. */
/** The webhook open: { id (null for one to add), webhook, choices }. */
const level = signal(null);

/**
 * A webhook ('new' for one to add) as a level beside API & Webhooks (back: the way to it), from
 * the data the page came with or the API; null when there's no such webhook.
 */
export async function webhookLevel(id, back) {
    const seeded = seed('.app-webhook-data');
    const answers = seeded ? byId(seeded.methodResponses) : await api([['Webhook/get', { ids: id === 'new' ? [] : [id] }, 'webhook']]);
    const got = result(answers, 'webhook');
    const webhook = got.list[0] || null;
    if (id !== 'new' && !webhook) {
        return null;
    }
    addLabels('settings');
    level.value = { id: webhook ? webhook.id : null, webhook, choices: got.choices };
    return { key: 'webhook-' + id, title: label(webhook ? 'webhook' : 'add_webhook'), back, content: html`<${WebhookLevel} />` };
}

/** How the last delivery went. */
function LastRun({ webhook }) {
    if (!webhook.lastRunAt) {
        return html`<${Badge}>${label('webhook_not_used')}<//>`;
    }
    return html`<${Badge} tone=${webhook.lastRunError ? 'danger' : 'success'}>${webhook.lastRunError || 'OK'}<//>
        <small class="f-muted">${full(webhook.lastRunAt)}</small>`;
}

/** A webhook as a level beside API & Webhooks: saved as it changes; a new one added with its button. */
function WebhookLevel() {
    const loaded = level.value;
    if (!loaded) {
        return null;
    }
    return html`<${WebhookForm} key=${loaded.id || 'new'} loaded=${loaded} />`;
}

function WebhookForm({ loaded }) {
    const { choices } = loaded;
    const [webhook, setWebhook] = useState(loaded.webhook);
    const [form, setForm] = useState(() => (webhook
        ? { url: webhook.url, events: webhook.events, mailboxIds: webhook.mailboxIds || [] }
        : { url: '', events: [], mailboxIds: [] }));
    // The form as it is now, also before it's drawn again (a click right after typing).
    const latest = useRef(form);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const patchOf = values => ({ ...values, ...('mailboxIds' in values ? { mailboxIds: values.mailboxIds.length ? values.mailboxIds : null } : {}) });
    // An existing webhook saves each change; what's refused is said at its field.
    const save = async values => {
        try {
            const answers = await api([['Webhook/set', { update: { [webhook.id]: patchOf(values) } }, 's'], ['Webhook/get', { ids: [webhook.id] }, 'g']]);
            const refused = result(answers, 's').notUpdated;
            if (refused && refused[webhook.id]) {
                setErrors(refused[webhook.id].messages || {});
                return;
            }
            setErrors({});
            setWebhook(result(answers, 'g').list[0]);
            refreshRows();
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
    };
    const change = (values, now) => {
        latest.current = { ...latest.current, ...values };
        setForm(latest.current);
        if (webhook && now) {
            save(values);
        }
    };
    const toggle = (name, value, on) => {
        const list = on ? [...latest.current[name], value] : latest.current[name].filter(one => one !== value);
        change({ [name]: list }, true);
    };
    const add = async event => {
        event.preventDefault();
        setBusy(true);
        try {
            const answer = result(await api([['Webhook/set', { create: { w: patchOf(latest.current) } }, 's']]), 's');
            if (answer.created && answer.created.w) {
                refreshRows();
                navigate(webhookUrl(answer.created.w.id), label('webhook_saved'));
                return;
            }
            setErrors((answer.notCreated && answer.notCreated.w && answer.notCreated.w.messages) || {});
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
        setBusy(false);
    };
    const remove = async () => {
        if (!(await confirm({ title: label('delete_webhook_confirm'), confirm: label('webhook_delete'), tone: 'danger' }))) {
            return;
        }
        try {
            result(await api([['Webhook/set', { destroy: [webhook.id] }, 'd']]), 'd');
            refreshRows();
            navigate(appConfig().urls.settings_section.replace(':section', 'api'), label('webhook_deleted'));
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
    };
    const error = name => errors[name] || null;
    const deliveries = webhook ? webhook.failedDeliveries : [];
    return html`<form class="settings-form" onSubmit=${webhook ? event => event.preventDefault() : add}>
        <${FormSection}>
            ${webhook && html`<div class="f-form-row">
                <span>${label('webhook_status')}</span>
                <div class="f-row"><${LastRun} webhook=${webhook} /></div>
            </div>`}
            <${Field} label=${label('webhook_url')} for="webhook_url" layout="row" error=${error('url')}>
                <input class="f-input" type="url" id="webhook_url" value=${form.url} maxLength="255" required placeholder="https://example.org/webhook"
                    aria-invalid=${error('url') ? 'true' : undefined} aria-describedby=${described('webhook_url', false, error('url'))}
                    onInput=${event => change({ url: event.currentTarget.value }, false)} onChange=${event => change({ url: event.currentTarget.value }, true)} />
            <//>
        <//>
        <${FormSection} title=${label('webhook_events')} level=${3}>
            <fieldset class="f-fieldset" aria-describedby=${error('events') ? 'webhook_events-error' : undefined}>
                <legend class="f-sr-only">${label('webhook_events')}</legend>
                ${choices.events.map(event => html`<${Checkbox} key=${event} checked=${form.events.includes(event)}
                    onChange=${changed => toggle('events', event, changed.currentTarget.checked)}><code>${event}</code><//>`)}
                ${error('events') && html`<p class="f-error" id="webhook_events-error">${error('events')}</p>`}
            </fieldset>
        <//>
        <${FormSection} title=${label('webhook_mailboxes')} level=${3} footer=${label('webhook_mailboxes_footer')}>
            <fieldset class="f-fieldset">
                <legend class="f-sr-only">${label('webhook_mailboxes')}</legend>
                ${choices.mailboxes.map(mailbox => html`<${Checkbox} key=${mailbox.id} checked=${form.mailboxIds.includes(mailbox.id)}
                    onChange=${changed => toggle('mailboxIds', mailbox.id, changed.currentTarget.checked)}>${mailbox.name}<//>`)}
                ${error('mailboxIds') && html`<p class="f-error">${error('mailboxIds')}</p>`}
            </fieldset>
        <//>
        ${webhook && deliveries.length > 0 && html`<${Disclosure} title=${label('webhook_failed') + ' (' + deliveries.length + ')'}>
            <div class="f-table__scroll" tabindex="0" role="region" aria-label=${label('webhook_failed')}>
                <${Table}>
                    <thead>
                        <tr>
                            <th>${label('webhook_date')}</th>
                            <th>${label('webhook_event')}</th>
                            <th>${label('webhook_status')}</th>
                            <th>${label('webhook_error')}</th>
                            <th>${label('webhook_attempts')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${deliveries.map((delivery, index) => html`<tr key=${index}>
                            <th scope="row">${full(delivery.at)}</th>
                            <td data-label=${label('webhook_event')}><code>${delivery.event}</code></td>
                            <td data-label=${label('webhook_status')}><${Badge} tone=${delivery.delivered ? 'success' : 'danger'}>${delivery.statusCode || '—'}<//></td>
                            <td data-label=${label('webhook_error')}>${delivery.error}</td>
                            <td data-label=${label('webhook_attempts')}>${delivery.finished ? delivery.attempts : delivery.attempts + ' / ' + choices.maxAttempts}</td>
                        </tr>`)}
                    </tbody>
                <//>
            </div>
        <//>`}
        ${!webhook && html`<div class="f-row settings-form__actions">
            <${Button} type="submit" variant="primary" disabled=${busy} aria-busy=${busy ? 'true' : undefined}>${label('add_webhook')}<//>
        </div>`}
        ${webhook && html`<${FormSection} title=${label('webhook_danger')} level=${3}>
            <div class="f-form-row">
                <${Button} variant="danger" onClick=${remove}>${label('delete_webhook')}<//>
            </div>
        <//>`}
    </form>`;
}
