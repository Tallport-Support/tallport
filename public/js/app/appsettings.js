import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { AccentPicker, Button, Checkbox, Field, FormSection, Select, Switch } from 'fruitui/preact';
import { addLabels, appConfig, label } from './config.js';
import { api, byId, result, upload } from './api.js';
import { described, toast } from './mailboxsettings.js';
import { load, route, seed } from './router.js';
import { ServiceFields } from './mailboxemail.js';
import { NotificationTable } from './preferences.js';
import { editorMessages, useEditorModule } from './composer.js';
import { switchToMarkdown } from './mailboxmessages.js';
import { AiHostSettings, AiSettings } from './aisettings.js';
import { ApiSettings, webhookLevel } from './apisettings.js';

/*
 * Settings › General, Mail Settings, Alerts, Retention and Appearance (App\Jmap\Types\AppSettings),
 * drawn in the browser (router.js), and the pages of AI (js/app/aisettings.js, AiSettings) and API & Webhooks
 * (js/app/apisettings.js, ApiSettings). General, Mail Settings and Alerts save as they change: a field when
 * it's left, a choice at once. Refused, it says why at the field, and that change is sent again
 * with the next. A setting the environment (.env) sets is shown disabled, with why. The system's
 * mail and fetching are the operator's: others see only the no-reply addresses on Mail Settings.
 * Retention and Appearance save with their button: Retention shows what a run would do with its
 * periods first; Appearance's emails' header and footer go to customers, never half-written.
 */

const ID = 'singleton';

/** Tallport's sections (SettingsController::BROWSER_SECTIONS; a module's is the server's), and the API's type of those not AppSettings. */
const SECTIONS = ['general', 'emails', 'alerts', 'ai', 'ai_host', 'api', 'retention', 'branding'];
const TYPES = { ai: 'AiSettings', ai_host: 'AiSettings', api: 'ApiSettings' };

/** The section shown ({ page: its name, type, operator, answers }), and its settings as saved with their choices. */
export const page = signal(null);
export const saved = signal(null);
export let choices = null;

/** A section's settings: as the page came with them, else from the API (API & Webhooks with the webhooks). */
async function loadSection(section) {
    const type = TYPES[section] || 'AppSettings';
    const seeded = seed('.app-settings-data');
    const answers = seeded ? byId(seeded.methodResponses) : await api(type === 'ApiSettings'
        ? [['ApiSettings/get', {}, 'settings'], ['Webhook/get', { properties: ['id', 'url', 'events'] }, 'webhooks']]
        : [[type + '/get', { section }, 'settings']]);
    const got = result(answers, 'settings');
    addLabels('preferences', 'settings');
    saved.value = got.list[0];
    choices = got.choices || {};
    page.value = { page: section, type, operator: appConfig().is_operator, answers };
}

/** A section as a level beside the sidebar, with a webhook beside API & Webhooks (webhookId, 'new' for one to add). */
async function sectionPage(section, webhookId = null) {
    const config = appConfig();
    if (!config.is_admin || (section === 'ai_host' && !config.is_operator)) {
        return null;
    }
    await loadSection(section);
    const title = label('section_' + section);
    const address = config.urls.settings_section.replace(':section', section);
    const levels = [{ key: 'settings-' + section, title, width: section === 'api' ? 'medium' : 'narrow', content: html`<${AppSettings} />` }];
    if (webhookId) {
        const level = await webhookLevel(webhookId, { href: address, text: title });
        if (!level) {
            return null;
        }
        levels.push(level);
    }
    return { title, fullTitle: label('settings') + ' - ' + title, current: [address, webhookId ? 'true' : 'page'], levels };
}

/** The addresses drawn here (a module's sections are the server's). */
export function routes() {
    const urls = appConfig().urls;
    route(urls.settings, () => sectionPage('general'));
    route(urls.settings_section, ({ section }) => sectionPage(section), ({ section }) => SECTIONS.includes(section));
    route(urls.webhook, ({ id }) => sectionPage('api', id), ({ id }) => /^(new|\d+)$/.test(id));
}

/** Saves a change and keeps the settings as saved: null, or why it was refused ({ messages, description }). */
async function save(patch) {
    try {
        const type = page.value.type;
        const answers = await api([[type + '/set', { update: { [ID]: patch } }, 's'], [type + '/get', {}, 'g']]);
        const refused = result(answers, 's').notUpdated;
        saved.value = result(answers, 'g').list[0];
        return refused && refused[ID] ? refused[ID] : null;
    } catch (error) {
        return { description: label('error_occurred') };
    }
}

/**
 * What a choice hides, by its value: their changes not saved yet are dropped, as they couldn't be
 * seen to be put right.
 */
const HIDES = {
    customNumber: on => (on ? [] : ['nextNumber']),
    customerPhotos: service => (service === 'none' ? ['customerPhotoDefault'] : []),
    sendingMethod: () => ['smtpServer', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption', 'serviceSettings'],
    alertFetch: on => (on ? [] : ['alertFetchPeriod']),
    alertLogs: on => (on ? [] : ['alertLogNames', 'alertLogsPeriod', 'fetchErrorsThreshold']),
    ownKeys: on => (on ? [] : ['providers', 'models', 'embeddingProvider', 'embeddingApiKey', 'embeddingBaseUrl', 'embeddingModel', 'dailyTokens']),
};

/** Why a property was refused where its field isn't (null when every one is shown at its field). */
function unseen(messages) {
    const name = Object.keys(messages).find(key => !document.getElementById(key.startsWith('serviceSettings/') ? 'out_api_' + key.slice(16) : 'settings-' + key.replaceAll('/', '-')));
    return name ? messages[name] : null;
}

/**
 * The form, saved as it changes: set(name, value) keeps a change, saved when the field is left
 * (saveNow) or at once (set(…, true)). Changes not saved yet (pending) go with the next save;
 * the others show as saved.
 */
export function useAutoSave() {
    const [form, setForm] = useState(() => ({ ...saved.value }));
    const latest = useRef(form);
    const changed = useRef(new Set());
    const timer = useRef(null);
    const [errors, setErrors] = useState({});
    const [pending, setPending] = useState(false);
    const saveNow = () => {
        clearTimeout(timer.current);
        timer.current = setTimeout(async () => {
            const names = [...changed.current];
            if (!names.length) {
                return;
            }
            changed.current = new Set();
            const refused = await save(Object.fromEntries(names.map(name => [name, latest.current[name]])));
            if (refused) {
                names.forEach(name => changed.current.add(name));
                setErrors(refused.messages || {});
                if (!refused.messages || unseen(refused.messages)) {
                    toast((refused.messages && unseen(refused.messages)) || refused.description || label('error_occurred'), 'danger');
                }
            } else {
                setErrors({});
                // As saved (trimmed, a password as asterisks), but what's being changed.
                latest.current = Object.fromEntries(Object.entries(saved.value).map(([name, value]) => [name, changed.current.has(name) ? latest.current[name] : value]));
                setForm(latest.current);
            }
            setPending(changed.current.size > 0);
        }, 300);
    };
    const set = (name, value, now = false) => {
        const hidden = HIDES[name] ? HIDES[name](value) : [];
        hidden.forEach(one => changed.current.delete(one));
        latest.current = { ...latest.current, ...Object.fromEntries(hidden.map(one => [one, saved.value[one]])), [name]: value };
        if (hidden.length) {
            setErrors(previous => Object.fromEntries(Object.entries(previous).filter(([key]) => !hidden.includes(key.split('/')[0]))));
        }
        changed.current.add(name);
        setForm(latest.current);
        setPending(true);
        if (now) {
            saveNow();
        }
    };
    return { form, set, saveNow, errors, pending };
}

/** Settings › General, Mail Settings or Alerts, as the page is. */
export function AppSettings() {
    const data = page.value;
    if (!data || !saved.value || !choices) {
        return null;
    }
    const Section = {
        general: General, emails: MailSettings, alerts: Alerts, ai: AiSettings, ai_host: AiHostSettings, api: ApiSettings, retention: RetentionSettings,
        branding: Appearance,
    }[data.page];
    return Section ? html`<${Section} key=${data.page} />` : null;
}

/** The fields' parts, on the form ({ form, set, saveNow, errors }). */
export function fields({ form, set, saveNow, errors }) {
    const error = name => errors[name] || null;
    const locked = name => (form.locked && form.locked[name]) || null;
    const id = name => 'settings-' + name;
    const row = (name, title, control, description = null) => html`<${Field} label=${title} for=${id(name)} layout="row"
        description=${[description, locked(name)].filter(Boolean).join(' ') || null} error=${error(name)}>${control}<//>`;
    const attributes = (name, description) => ({
        id: id(name),
        disabled: !!locked(name),
        'aria-invalid': error(name) ? 'true' : undefined,
        'aria-describedby': described(id(name), description || locked(name), error(name)),
    });
    const text = (name, title, more = {}, description = null) => row(name, title, html`<input class="f-input" value=${form[name] ?? ''}
        ...${attributes(name, description)} onInput=${event => set(name, event.currentTarget.value)} onChange=${saveNow} ...${more} />`, description);
    const number = (name, title, more = {}, description = null) => row(name, title, html`<input class="f-input" type="number" value=${form[name] ?? ''}
        ...${attributes(name, description)} onChange=${saveNow} ...${more}
        onInput=${event => set(name, event.currentTarget.value === '' ? null : Number(event.currentTarget.value))} />`, description);
    const select = (name, title, options, description = null, value = String(form[name] ?? ''), parse = text => text) => row(name, title, html`<${Select} value=${value}
        ...${attributes(name, description)} onChange=${event => set(name, parse(event.currentTarget.value), true)}>
            ${options.map(([optionValue, optionName]) => html`<option key=${optionValue} value=${optionValue}
                disabled=${String(optionValue).startsWith('--SEPARATOR')}>${optionName}</option>`)}
        <//>`, description);
    const toggle = (name, title, description = null) => row(name, title, html`<${Switch} checked=${!!form[name]} ...${attributes(name, description)}
        onChange=${event => set(name, event.currentTarget.checked, true)} />`, description);
    const radios = (name, title, options) => html`<fieldset class="f-fieldset" disabled=${!!locked(name)}
        aria-describedby=${described(id(name), locked(name), error(name))}>
        <legend>${title}</legend>
        ${options.map(([value, optionName]) => html`<label key=${String(value)} class="f-check">
            <input type="radio" role="radio" name=${id(name)} checked=${form[name] === value} onChange=${() => set(name, value, true)} />
            <span>${optionName}</span>
        </label>`)}
        ${locked(name) && html`<p class="f-help" id=${id(name) + '-description'}>${locked(name)}</p>`}
        ${error(name) && html`<p class="f-error" id=${id(name) + '-error'}>${error(name)}</p>`}
    </fieldset>`;
    const checks = (name, options) => html`
        ${options.map(([value, optionName]) => html`<${Checkbox} key=${String(value)} disabled=${!!locked(name)} checked=${form[name].includes(value)}
            onChange=${event => set(name, event.currentTarget.checked ? [...form[name], value] : form[name].filter(one => one !== value), true)}>${optionName}<//>`)}
        ${error(name) && html`<p class="f-error">${error(name)}</p>`}`;
    return { error, locked, id, text, number, select, toggle, radios, checks };
}

const histories = () => [['none', label('history_none')], ['last', label('history_last')], ['full', label('history_full')]];

/** General: the company, language and time, conversation numbers, what users may do, emails, the attachment reminder. */
function General() {
    const state = useAutoSave();
    const { form, set, saveNow } = state;
    const { error, locked, id, text, number, select, toggle, radios, checks } = fields(state);
    const timezones = choices.timezones.some(([value]) => value === form.timezone) ? choices.timezones : [[form.timezone, form.timezone], ...choices.timezones];
    return html`<form id="page-form" class="settings-form" onSubmit=${event => event.preventDefault()}>
        <${FormSection} title=${label('general')} level=${3}>
            ${text('companyName', label('company_name'), { maxLength: 60, required: true })}
            ${select('language', label('default_language'), choices.languages)}
            ${select('timezone', label('timezone'), timezones)}
            ${radios('timeFormat', label('time_format'), [[12, label('time_12')], [24, label('time_24')]])}
        <//>
        <${FormSection} title=${label('conversations')} level=${3}>
            ${radios('customNumber', label('conversation_number'), [[false, label('number_id')], [true, label('number_custom') + '…']])}
            ${form.customNumber && number('nextNumber', label('next_number'), { min: 1 }, label('next_number_help'))}
        <//>
        <${FormSection} title=${label('user_permissions')} level=${3} footer=${locked('userPermissions')}>
            ${checks('userPermissions', choices.permissions)}
        <//>
        <${FormSection} title=${label('emails_to_customers')} level=${3}>
            ${select('customerHistory', label('conv_history'), histories())}
            ${number('maxMessageSize', label('max_message_size') + ' (MB)', { min: 1, max: 1024 })}
            ${toggle('openTracking', label('open_tracking'))}
            ${select('customerPhotos', label('customer_photos'), [['none', label('none')], ...choices.photoServices], label('customer_photos_help'))}
            ${form.customerPhotos !== 'none' && select('customerPhotoDefault', label('without_photo'), [['', label('initials')], ...choices.photoDefaults])}
            ${toggle('poweredBy', label('spread_word'), label('spread_word_help'))}
        <//>
        <${FormSection} title=${label('emails_to_users')} level=${3}>
            ${select('userHistory', label('conv_history'), histories())}
        <//>
        <${FormSection} title=${label('reminder_words')} level=${3} footer=${label('attachment_reminder_help')}>
            <${Field} label=${label('words')} for=${id('attachmentReminder')} error=${error('attachmentReminder')}>
                <textarea class="f-input" id=${id('attachmentReminder')} rows="4" value=${form.attachmentReminder}
                    aria-invalid=${error('attachmentReminder') ? 'true' : undefined} aria-describedby=${described(id('attachmentReminder'), false, error('attachmentReminder'))}
                    onInput=${event => set('attachmentReminder', event.currentTarget.value)} onChange=${saveNow}></textarea>
            <//>
        <//>
    </form>`;
}

/** Mail Settings: how system emails are sent (with a test) and how often mailboxes are fetched (the operator's), the no-reply addresses. */
function MailSettings() {
    const data = page.value;
    const state = useAutoSave();
    const { form, set, saveNow, errors, pending } = state;
    const { error, id, text, number, select } = fields(state);
    const [to, setTo] = useState(form.sendTestTo || '');
    const [testing, setTesting] = useState(false);
    const [log, setLog] = useState('');
    const service = data.operator && choices.services.find(one => one.id === form.sendingMethod);
    const methods = [['phpMail', label('php_mail')], ['sendmail', label('sendmail')], ['smtp', label('smtp')], ...choices.services.map(one => [one.id, one.name])];
    const schedules = [1, 2, 3, 5, 10, 15, 30, 60].map(minutes => [String(minutes),
        minutes === 1 ? label('every_minute') : minutes === 60 ? label('hourly') : label('every_minutes', { number: minutes })]);
    const test = async () => {
        setTesting(true);
        setLog('');
        try {
            const answers = await api([['AppSettings/testSending', { to }, 't']]);
            if (answers.t && answers.t[0] === 'error') {
                toast(answers.t[1].description || label('error_occurred'), 'danger');
            } else if (answers.t[1].sent) {
                toast(label('email_sent'));
            } else {
                toast(answers.t[1].message || label('error_occurred'), 'danger');
                setLog(answers.t[1].log);
            }
        } catch (failed) {
            toast(label('error_occurred'), 'danger');
        }
        setTesting(false);
    };
    const services = form.serviceSettings || {};
    return html`<form id="page-form" class="settings-form" onSubmit=${event => event.preventDefault()}>
        ${data.operator && html`
            <${FormSection} title=${label('system_emails')} level=${3} footer=${label('system_emails_help') + ' ' + label('system_webmail_help')}>
                ${text('mailFrom', label('mail_from'), { type: 'email', required: true, maxLength: 255 })}
                ${select('sendingMethod', label('send_method'), methods)}
                ${form.sendingMethod === 'sendmail' && html`<p class="f-help"><strong>${label('sendmail_path')}</strong> ${choices.sendmailPath}</p>`}
            <//>
            ${form.sendingMethod === 'smtp' && html`<${FormSection} title=${label('smtp')} level=${3} id="smtp-options">
                ${text('smtpServer', label('smtp_server'), { maxLength: 255, required: true })}
                ${number('smtpPort', label('port'), { min: 1, max: 65535, required: true })}
                ${text('smtpUsername', label('username'), { maxLength: 100, autocomplete: 'new-password' })}
                ${text('smtpPassword', label('password'), { type: 'password', maxLength: 255, autocomplete: 'new-password' })}
                ${select('smtpEncryption', label('encryption'), [['none', label('none')], ['ssl', 'SSL'], ['tls', 'TLS']])}
            <//>`}
            ${service && html`<${FormSection} key=${service.id} title=${service.name} level=${3} id=${'service-' + service.id}>
                <${ServiceFields} service=${service} values=${services} saveNow=${saveNow} choices=${choices}
                    change=${(name, value, now = false) => set('serviceSettings', { ...services, [name]: value }, now)}
                    error=${name => errors['serviceSettings/' + name] || null} />
            <//>`}
            <${FormSection} title=${label('send_test')} level=${3}>
                <${Field} label=${label('send_test_to')} for="send_test" layout="row" description=${label('send_test_help')}>
                    <div class="f-input-group">
                        <input id="send_test" type="email" class="f-input" value=${to} maxLength="128" disabled=${pending} aria-describedby="send_test-description"
                            onInput=${event => setTo(event.currentTarget.value)} />
                        <button id="send-test-trigger" class="f-button" type="button" disabled=${pending || testing} aria-busy=${testing ? 'true' : undefined}
                            onClick=${test}>${label('send_test')}</button>
                    </div>
                <//>
                ${log && html`<pre id="send_test_log">${log}</pre>`}
            <//>
            <${FormSection} title=${label('fetching_emails')} level=${3}>
                ${select('fetchSchedule', label('fetching_interval'), schedules, null, String(form.fetchSchedule), Number)}
            <//>`}
        <${FormSection} title=${label('noreply_addresses')} level=${3}>
            <${Field} label=${label('addresses')} for=${id('noreplyAddresses')} error=${error('noreplyAddresses')}>
                <textarea class="f-input" id=${id('noreplyAddresses')} rows="5" value=${form.noreplyAddresses} placeholder=${'notifications@example.com\nmailer-daemon'}
                    aria-invalid=${error('noreplyAddresses') ? 'true' : undefined}
                    aria-describedby=${described(id('noreplyAddresses'), true, error('noreplyAddresses'))}
                    onInput=${event => set('noreplyAddresses', event.currentTarget.value)} onChange=${saveNow}></textarea>
                <p class="f-help" id=${id('noreplyAddresses') + '-description'}>
                    ${label('noreply_help')} ${label('always_included')}: <code>${choices.noreplyDefaults.join(', ')}</code>
                </p>
            <//>
        <//>
    </form>`;
}

/** Alerts: what admins are told of by email (fetching problems, new log records) and new users' notifications. */
function Alerts() {
    const state = useAutoSave();
    const { form, set } = state;
    const { locked, number, text, select, toggle, checks } = fields(state);
    const periods = [['hour', label('hourly')], ['day', label('daily')], ['week', label('weekly')], ['month', label('monthly')]];
    return html`<form id="page-form" class="settings-form" onSubmit=${event => event.preventDefault()}>
        <${FormSection} title=${label('admin_alerts')} level=${3}>
            ${toggle('alertFetch', label('fetching_problems'), label('fetching_problems_help'))}
            ${form.alertFetch && number('alertFetchPeriod', label('check_interval'), { min: 5, required: true })}
            ${toggle('alertLogs', label('logs_monitoring'), label('logs_monitoring_help'))}
            ${form.alertLogs && html`
                <fieldset class="f-fieldset">
                    <legend>${label('logs_to_monitor')}</legend>
                    ${checks('alertLogNames', choices.logs)}
                </fieldset>
                ${select('alertLogsPeriod', label('check_frequency'), periods)}
                ${number('fetchErrorsThreshold', label('fetch_threshold'), { min: 1 }, label('fetch_threshold_help'))}`}
            ${text('alertRecipients', label('extra_recipients'), { maxLength: 1000 }, label('extra_recipients_help'))}
        <//>
        <${FormSection} title=${label('default_subscriptions')} level=${3}>
            <${NotificationTable} events=${choices.events} chosen=${form.defaultNotifications} title=${label('default_subscriptions')}
                onChange=${(medium, events) => set('defaultNotifications', { ...form.defaultNotifications, [medium]: events }, true)} />
        <//>
    </form>`;
}

/** Saves the changes made with a page's button: null, or why they were refused ({ messages, description }). */
async function saveAll(patch) {
    const refused = await save(patch);
    if (refused && !refused.messages) {
        toast(refused.description || label('error_occurred'), 'danger');
    }
    return refused;
}

/** A select of a period's choices ([value, as said]). */
function Period({ name, title, value, description = null, error = null, onChange }) {
    const id = 'settings-' + name;
    return html`<${Field} label=${title} for=${id} layout="row" description=${description} error=${error}>
        <${Select} id=${id} value=${String(value)} aria-describedby=${described(id, description, error)}
            onChange=${event => onChange(Number(event.currentTarget.value))}>
            ${choices.retentionPeriods[name].map(([period, said]) => html`<option key=${period} value=${period}>${said}</option>`)}
        <//>
    <//>`;
}

/** Retention: how long conversations, customers, team chat and logs are kept; saved with its button. */
function RetentionSettings() {
    const names = Object.keys(choices.retentionPeriods);
    const [form, setForm] = useState(() => Object.fromEntries(['retentionEnabled', ...names].map(name => [name, saved.value[name]])));
    const [preview, setPreview] = useState(null);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const periods = JSON.stringify(Object.fromEntries(names.map(name => [name, form[name]])));
    // What a run would do with the periods as they are, saved or not.
    useEffect(() => {
        let current = true;
        const timer = setTimeout(async () => {
            try {
                const answer = result(await api([['AppSettings/previewRetention', { settings: JSON.parse(periods) }, 'p']]), 'p');
                current && setPreview(answer);
            } catch (error) {
                current && setPreview(null);
            }
        }, 250);
        return () => {
            current = false;
            clearTimeout(timer);
        };
    }, [periods]);
    const set = (name, value) => setForm(previous => ({ ...previous, [name]: value }));
    const period = (name, title, description = null) => html`<${Period} name=${name} title=${title} value=${form[name]} description=${description}
        error=${errors[name] || null} onChange=${value => set(name, value)} />`;
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        const refused = await saveAll(form);
        setBusy(false);
        setErrors((refused && refused.messages) || {});
        if (!refused) {
            toast(label('settings_updated'));
        }
    };
    return html`<form id="page-form" class="settings-form" onSubmit=${submit}>
        <${FormSection} title=${label('retention')} level=${3} footer=${label('retention_footer')}>
            <${Field} label=${label('delete_old')} for="settings-retentionEnabled" layout="row" description=${label('delete_old_help')}>
                <${Switch} id="settings-retentionEnabled" checked=${form.retentionEnabled} aria-describedby="settings-retentionEnabled-description"
                    onChange=${event => set('retentionEnabled', event.currentTarget.checked)} />
            <//>
            <div class="f-form-row retention-preview" aria-live="polite">
                <span>${saved.value.retentionEnabled ? label('next_run') : label('if_on')}</span>
                <span class=${'f-help' + (preview ? '' : ' f-muted')}>${preview && label('retention_preview', preview)}</span>
            </div>
        <//>
        <${FormSection} title=${label('conversations')} level=${3} footer=${label('conversations_footer')}>
            ${period('retentionKeepMonths', label('keep_closed'), label('keep_closed_help'))}
            ${period('retentionGraceDays', label('delete_expired'), label('delete_expired_help'))}
            ${period('retentionMaxAgeYears', label('max_age'), label('max_age_help'))}
        <//>
        <${FormSection} title=${label('deleted_spam')} level=${3}>
            ${period('retentionTrashDays', label('empty_deleted'), label('empty_deleted_help'))}
            ${period('retentionSpamDays', label('delete_spam'))}
        <//>
        <${FormSection} title=${label('retention_customers')} level=${3}>
            ${period('retentionCustomerMonths', label('delete_customers'), label('delete_customers_help'))}
        <//>
        <${FormSection} title=${label('retention_team_chat')} level=${3}>
            ${period('retentionTeamChatMonths', label('delete_team_chat'), label('delete_team_chat_help'))}
        <//>
        <${FormSection} title=${label('retention_logs')} level=${3} footer=${label('logs_footer')}>
            ${period('retentionSendLogMonths', label('outgoing_emails'), label('outgoing_emails_help'))}
            ${period('retentionNotificationMonths', label('notifications'))}
            ${period('retentionActivityLogDays', label('activity_log'))}
        <//>
        <footer class="f-form-row settings-form__actions">
            <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined} disabled=${busy}>${label('save')}<//>
        </footer>
    </form>`;
}

/** Tallport's mark, in the current colour. */
const Mark = ({ className }) => html`<span class=${'branding-mark ' + className} aria-hidden="true"
    style=${{ maskImage: 'url(' + choices.logoMark + ')', WebkitMaskImage: 'url(' + choices.logoMark + ')' }}></span>`;

const IMAGE_GROUPS = [
    ['header_logo', '22 × 22, JPG PNG GIF SVG', [['logo', 'light'], ['logoDark', 'dark']]],
    ['login_banner', '184 × 36, JPG PNG GIF SVG', [['banner', 'light'], ['bannerDark', 'dark']]],
    ['favicon', '16 × 16 / 32 × 32, ICO PNG', [['favicon', 'image_file']]],
];

const TEXTS = ['footer', 'emailHeader', 'emailFooter'];

/** An image: the one in use (Tallport's without one), a file to replace it, and Remove. */
function BrandingImage({ name, title, chosen, choose, error }) {
    const url = saved.value[name + 'Url'];
    const id = 'branding_' + name;
    const shown = chosen.preview || (chosen.remove ? null : url);
    const fallback = name.startsWith('logo') ? html`<${Mark} className="branding-default branding-default--logo" />`
        : name.startsWith('banner') ? html`<span class="banner__default branding-default"><${Mark} className="banner__logo" />Tallport</span>`
            : html`<img src=${choices.favicon} alt="" class="branding-default" />`;
    return html`<div class=${'f-stack branding-image__item' + (name.endsWith('Dark') ? ' branding-image__item--dark' : '')}>
        <div class="branding-image">${shown ? html`<img src=${shown} alt="" />` : fallback}</div>
        <${Field} label=${title} for=${id} error=${error}>
            <input type="file" class="f-input f-file" id=${id} accept=${choices.imageTypes[name].map(type => '.' + type).join(',')}
                aria-invalid=${error ? 'true' : undefined} aria-describedby=${described(id, false, error)} aria-busy=${chosen.uploading ? 'true' : undefined}
                onChange=${event => choose(event.currentTarget.files[0] || null, event.currentTarget)} />
        <//>
        ${url && html`<${Checkbox} checked=${!!chosen.remove} disabled=${!!chosen.preview}
            onChange=${event => choose(null, null, event.currentTarget.checked)}>${label('remove_image')}<//>`}
    </div>`;
}

/** Appearance: the images, accent, name and footer of the pages, and the emails' header, footer and CSS; saved with its button. */
function Appearance() {
    const data = page.value;
    const Editor = useEditorModule()?.Editor;
    const current = saved.value;
    const [form, setForm] = useState(() => ({
        accent: current.accent, title: current.title, css: current.css, emailCss: current.emailCss, widgetPoweredBy: current.widgetPoweredBy,
        ...Object.fromEntries(TEXTS.map(name => [name, current[name + 'Markdown'] ?? current[name]])),
    }));
    // Rich text written before Markdown stays so, unless switched.
    const [markdown, setMarkdown] = useState(() => Object.fromEntries(TEXTS.map(name => [name, current[name + 'Markdown'] !== null])));
    // By image: { blobId, preview, uploading } for a file chosen, { remove: true } to remove it.
    const [images, setImages] = useState({});
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const set = (name, value) => setForm(previous => ({ ...previous, [name]: value }));
    const choose = name => async (file, input, remove = false) => {
        setErrors(previous => ({ ...previous, [name + 'BlobId']: null }));
        if (!file) {
            setImages(previous => ({ ...previous, [name]: remove ? { remove: true } : {} }));
            return;
        }
        // A data: URL: the pages' Content-Security-Policy doesn't allow blob: images.
        const preview = await new Promise(resolve => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = () => resolve(null);
            reader.readAsDataURL(file);
        });
        setImages(previous => ({ ...previous, [name]: { preview, uploading: true } }));
        try {
            const blob = await upload(file);
            setImages(previous => ({ ...previous, [name]: { preview, blobId: blob.blobId } }));
        } catch (error) {
            input.value = '';
            setImages(previous => ({ ...previous, [name]: {} }));
            setErrors(previous => ({ ...previous, [name + 'BlobId']: label('error_occurred') }));
        }
    };
    const toMarkdown = name => {
        const value = switchToMarkdown('branding_' + name);
        if (value !== null) {
            set(name, value);
            setMarkdown(previous => ({ ...previous, [name]: true }));
        }
    };
    const accent = value => {
        document.documentElement.dataset.fruitAccent = value;
        set('accent', value);
    };
    const submit = async event => {
        event.preventDefault();
        if (busy || Object.values(images).some(image => image.uploading)) {
            return;
        }
        const patch = { accent: form.accent, title: form.title, css: form.css, emailCss: form.emailCss };
        if (data.operator) {
            patch.widgetPoweredBy = form.widgetPoweredBy;
        }
        for (const name of TEXTS) {
            Object.assign(patch, markdown[name] ? { [name + 'Markdown']: form[name] } : { [name]: form[name], [name + 'Markdown']: null });
        }
        for (const [name, image] of Object.entries(images)) {
            if (image.blobId || image.remove) {
                patch[name + 'BlobId'] = image.blobId || null;
            }
        }
        setBusy(true);
        const refused = await saveAll(patch);
        if (!refused) {
            // The pages show it: the server's page again.
            load(window.location.href, { message: label('settings_updated') });
            return;
        }
        setBusy(false);
        setErrors(refused.messages || {});
    };
    const editor = (name, title, description = null) => html`<${Field} label=${title} for=${'branding_' + name} description=${description}
        error=${errors[name] || errors[name + 'Markdown'] || null}>
        <div aria-busy=${!Editor ? 'true' : undefined}>
            ${Editor && html`<${Editor} id=${'branding_' + name} value=${form[name]} mode=${markdown[name] ? 'markdown' : 'rich'} rows=${3}
                messages=${editorMessages()} wrapper=${{ class: 'tallport-editor', 'data-upload': 'page' }}
                aria-describedby=${description ? 'branding_' + name + '-description' : undefined} onInput=${event => set(name, event.currentTarget.value)} />`}
        </div>
    <//>
    ${!markdown[name] && Editor && html`<div class="f-row editor-switch">
        <${Button} size="small" onClick=${() => toMarkdown(name)} aria-describedby=${'branding_' + name + '-switch'}>${label('switch_markdown')}<//>
        <span class="f-help" id=${'branding_' + name + '-switch'}>${label('before_markdown')}</span>
    </div>`}`;
    const css = (name, rows) => html`<${Field} label=${label('custom_css')} for=${'branding_' + name} error=${errors[name] || null}>
        <textarea class="f-input branding-css" id=${'branding_' + name} rows=${rows} value=${form[name]} spellcheck="false"
            onInput=${event => set(name, event.currentTarget.value)}></textarea>
    <//>`;
    return html`<form id="page-form" class="settings-form" onSubmit=${submit}>
        <${FormSection} title=${label('branding')} level=${3}>
            ${IMAGE_GROUPS.map(([title, help, items]) => html`<fieldset key=${title} class="f-fieldset branding-images">
                <legend>${label(title)}</legend>
                <p class="f-help">${help}</p>
                <div class="branding-images__row">
                    ${items.map(([name, appearance]) => html`<${BrandingImage} key=${name} name=${name} title=${label(appearance)}
                        chosen=${images[name] || {}} choose=${choose(name)} error=${errors[name + 'BlobId'] || null} />`)}
                </div>
            </fieldset>`)}
            <div class="f-form-row">
                <div>
                    <span>${label('accent')}</span>
                    <p class="f-help">${label('accent_help')}</p>
                </div>
                <${AccentPicker} value=${form.accent} onChange=${accent}
                    messages=${Object.fromEntries(['label', ...choices.accents].map(name => [name, label(name === 'label' ? 'accent' : name)]))} />
            </div>
            <${Field} label=${label('tab_name')} for="branding_title" layout="row" description=${label('tab_name_help')} error=${errors.title || null}>
                <input class="f-input" id="branding_title" value=${form.title} placeholder=${choices.appName} maxLength="100"
                    aria-describedby="branding_title-description" onInput=${event => set('title', event.currentTarget.value)} />
            <//>
            ${editor('footer', label('page_footer'), label('page_footer_help'))}
            ${css('css', 6)}
        <//>
        <${FormSection} title=${label('emails_to_customers')} level=${3}>
            ${editor('emailHeader', label('email_header'), label('email_header_help'))}
            ${editor('emailFooter', label('page_footer'))}
            ${css('emailCss', 5)}
        <//>
        ${data.operator && html`<${FormSection} title=${label('widgets')} level=${3}>
            <${Field} label=${label('powered_by')} for="branding_powered_by" layout="row" description=${label('powered_by_help')}>
                <${Switch} id="branding_powered_by" checked=${form.widgetPoweredBy} aria-describedby="branding_powered_by-description"
                    onChange=${event => set('widgetPoweredBy', event.currentTarget.checked)} />
            <//>
        <//>`}
        <footer class="f-form-row settings-form__actions">
            <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined} disabled=${busy}>${label('save')}<//>
        </footer>
    </form>`;
}
