import { html } from 'htm/preact';
import { useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { AccentPicker, Button, Dialog, Field, FormSection, Select, Switch } from 'fruitui/preact';
import { addLabels, label } from './config.js';
import { api, byId, result } from './api.js';

/*
 * One's own Preferences, Notifications and Change Your Password (App\Misc\BrowserApp::preferencesData(),
 * App\Jmap\Types\Preferences). Preferences and notifications save as they change, with
 * Preferences/set, silently unless refused; a new language shows after a reload. The password
 * is saved with its button (UserAccount/changePassword).
 */

const ID = 'singleton';

/** The page's data, and the settings as saved with their choices. */
const page = signal(null);
const preferences = signal(null);
let choices = null;
let loadedFrom = null;

function load() {
    const element = document.querySelector('.app-preferences-data');
    if (element && element !== loadedFrom) {
        loadedFrom = element;
        let data = null;
        try {
            data = JSON.parse(element.textContent);
        } catch (error) {
            data = null;
        }
        addLabels(data && data.labels);
        let got = null;
        try {
            got = data && data.page !== 'password' ? result(byId(data.methodResponses), 'preferences') : null;
        } catch (error) {
            got = null;
        }
        preferences.value = got ? got.list[0] : null;
        choices = got ? got.choices : null;
        page.value = data;
    }
    return page.value;
}

function toast(message, tone = 'success') {
    if (message) {
        window.Tallport.toast(message, tone);
    }
}

/** Saves a change and keeps the settings as saved; true when saved, otherwise it says why. */
async function save(patch) {
    try {
        const answers = await api([['Preferences/set', { update: { [ID]: patch } }, 's'], ['Preferences/get', {}, 'g']]);
        const refused = result(answers, 's').notUpdated;
        preferences.value = result(answers, 'g').list[0];
        if (refused && refused[ID]) {
            toast(refused[ID].description || label('error_occurred'), 'danger');
            return false;
        }
        return true;
    } catch (error) {
        toast(label('error_occurred'), 'danger');
        return false;
    }
}

/** Opens a page in place, as wire:navigate does; with a modifier key, where the browser opens it. */
function go(event) {
    if (event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    event.preventDefault();
    navigate(event.currentTarget.href);
}

function navigate(href, message = null) {
    if (message) {
        document.addEventListener('livewire:navigated', () => setTimeout(() => toast(message)), { once: true });
    }
    window.Livewire && window.Livewire.navigate ? window.Livewire.navigate(href) : (window.location.href = href);
}

function SelectField({ name, title, options, description = null, value = undefined, onChange = undefined }) {
    const id = 'preferences-' + name;
    const current = value === undefined ? String(preferences.value[name]) : value;
    return html`<${Field} label=${title} for=${id} layout="row" description=${description}>
        <${Select} id=${id} value=${current} aria-describedby=${description ? id + '-description' : undefined}
            onChange=${onChange || (event => save({ [name]: event.currentTarget.value }))}>
            ${options.map(([optionValue, optionName]) => html`<option key=${optionValue} value=${optionValue}
                disabled=${optionValue.startsWith('--SEPARATOR')}>${optionName}</option>`)}
        <//>
    <//>`;
}

/** Settings › Preferences: language and time, replies, translation, the accent. */
export function Preferences() {
    const data = load();
    const settings = preferences.value;
    if (!data || !settings || !choices) {
        return null;
    }
    const timezones = choices.timezones.some(([value]) => value === settings.timezone)
        ? choices.timezones : [[settings.timezone, settings.timezone], ...choices.timezones];
    const accent = accent => {
        document.documentElement.dataset.fruitAccent = accent || choices.installationAccent;
        save({ accent });
    };
    const languages = async event => {
        const language = event.currentTarget.value;
        // Shown in it after a reload.
        if (await save({ language })) {
            window.location.reload();
        }
    };
    return html`
        <${FormSection} title=${label('general')} level=${3}>
            <${SelectField} name="language" title=${label('language')} options=${choices.languages} onChange=${languages} />
            <${SelectField} name="timezone" title=${label('timezone')} options=${timezones} />
            <${SelectField} name="timeFormat" title=${label('time_format')} options=${[['12', label('time_12')], ['24', label('time_24')]]}
                onChange=${event => save({ timeFormat: Number(event.currentTarget.value) })} />
            <${Field} label=${label('keyboard_shortcuts')} for="preferences-keyboardShortcuts" layout="row" description=${label('keyboard_shortcuts_help')}>
                <${Switch} id="preferences-keyboardShortcuts" checked=${settings.keyboardShortcuts} aria-describedby="preferences-keyboardShortcuts-description"
                    onChange=${event => save({ keyboardShortcuts: event.currentTarget.checked })} />
            <//>
        <//>
        <${FormSection} title=${label('replies')} level=${3}>
            <${SelectField} name="replyStatus" title=${label('reply_status')} options=${choices.replyStatuses} />
            <${SelectField} name="replyEditor" title=${label('reply_editor')} description=${label('reply_editor_help')}
                options=${[['rich', label('rich_text')], ['markdown', 'Markdown']]} />
            <${SelectField} name="stayInConversation" title=${label('stay')} description=${label('stay_help')}
                options=${[['false', label('stay_in_folder')], ['true', label('stay_in_conversation')]]}
                onChange=${event => save({ stayInConversation: event.currentTarget.value === 'true' })} />
        <//>
        <${FormSection} title=${label('translation')} level=${3}>
            <${Field} label=${label('untranslated')} for="preferences-untranslatedLanguages" layout="row" description=${label('untranslated_help')}>
                <${Select} id="preferences-untranslatedLanguages" multiple size="6" aria-describedby="preferences-untranslatedLanguages-description"
                    onChange=${event => save({ untranslatedLanguages: [...event.currentTarget.selectedOptions].map(option => option.value) })}>
                    ${choices.untranslatedLanguages.map(([code, name]) => html`<option key=${code} value=${code}
                        selected=${settings.untranslatedLanguages.includes(code)}>${name}</option>`)}
                <//>
            <//>
        <//>
        <${FormSection} title=${label('appearance')} level=${3}>
            <${Field} label=${label('installation_accent')} for="preferences-accent-default" layout="row">
                <${Switch} id="preferences-accent-default" checked=${settings.accent === null}
                    onChange=${event => accent(event.currentTarget.checked ? null : choices.installationAccent)} />
            <//>
            <div class="f-form-row">
                <span>${label('accent')}</span>
                <${AccentPicker} value=${settings.accent || choices.installationAccent} disabled=${settings.accent === null} onChange=${accent}
                    messages=${Object.fromEntries(['label', ...choices.accents].map(name => [name, label(name === 'label' ? 'accent' : name)]))} />
            </div>
        <//>`;
}

/** Whether the browser may show notifications; asked for when one is turned on. */
function mayNotify() {
    return new Promise(resolve => {
        const push = window.Push;
        if (!push || push.Permission.has()) {
            resolve(true);
            return;
        }
        push.Permission.request(() => resolve(true), () => resolve(false));
    });
}

/** Settings › Notifications: what one is told of, by email and in the browser; saved as it changes. */
export function NotificationSettings() {
    const data = load();
    const [blocked, setBlocked] = useState(false);
    const settings = preferences.value;
    if (!data || !settings || !choices) {
        return null;
    }
    const change = async (medium, events) => {
        if (medium === 'browser' && events.length > settings.notifications.browser.length) {
            if (location.protocol !== 'https:') {
                toast(label('push_https'), 'danger');
                return;
            }
            if (!(await mayNotify())) {
                setBlocked(true);
                return;
            }
        }
        save({ notifications: { [medium]: events } });
    };
    return html`
        <${NotificationTable} events=${choices.events} chosen=${settings.notifications} onChange=${change} title=${label('notifications')} />
        <${Dialog} open=${blocked} onClose=${() => setBlocked(false)} aria-label=${label('browser')}>
            <div class="f-dialog__body"><img src=${data.urls.enablePush} alt="" /></div>
            <footer class="f-dialog__footer">
                <${Button} variant="primary" autofocus onClick=${() => setBlocked(false)}>${label('close')}<//>
            </footer>
        <//>`;
}

/**
 * What one is told of (choices.events, by group), by email and in the browser: chosen, the events
 * of each ({ email, browser }); onChange(medium, events) with a medium's new events. Also new
 * users' defaults (Settings › Alerts).
 */
export function NotificationTable({ events, chosen, onChange, title }) {
    const mediums = ['email', 'browser'];
    const all = Object.values(events).flat();
    const toggle = (medium, event, on) => {
        const others = chosen[medium].filter(one => one !== event);
        onChange(medium, on ? [...others, event] : others);
    };
    const heading = (group, withAll) => html`<tr class="table-header">
        <th>${label({ general: 'notify_general', customerReplied: 'notify_customer', userReplied: 'notify_user' }[group])}</th>
        ${mediums.map(medium => html`<td key=${medium} class="subs-cb">${withAll && html`
            <span id=${'subs-medium-' + medium}>${label(medium)}</span><br />
            <input type="checkbox" class="f-check" aria-labelledby=${'subs-medium-' + medium}
                checked=${all.every(event => chosen[medium].includes(event))}
                onChange=${event => onChange(medium, event.currentTarget.checked ? all : [])} />`}</td>`)}
    </tr>`;
    return html`<div class="f-table__scroll" tabindex="0" role="region" aria-label=${title}>
        <table class="f-table subscriptions-table">
            ${Object.entries(events).map(([group, ofGroup], index) => html`
                ${heading(group, index === 0)}
                ${ofGroup.map(event => html`<tr key=${event}>
                    <th scope="row" id=${'subs-event-' + event}>${label('event_' + event)}</th>
                    ${mediums.map(medium => html`<td key=${medium} class=${'subs-cb subscriptions-' + medium} data-label=${label(medium)}>
                        <input type="checkbox" class="f-check" aria-labelledby=${'subs-medium-' + medium + ' subs-event-' + event}
                            checked=${chosen[medium].includes(event)}
                            onChange=${changed => toggle(medium, event, changed.currentTarget.checked)} />
                    </td>`)}
                </tr>`)}`)}
        </table>
    </div>`;
}

/** Profile › Change Your Password: the current one with the new one, typed twice; saved with its button. */
export function ChangePassword() {
    const data = load();
    const [form, setForm] = useState({ currentPassword: '', password: '', passwordConfirmation: '' });
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    if (!data) {
        return null;
    }
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        try {
            const answer = result(await api([['UserAccount/changePassword', form, 'p']]), 'p');
            if (answer.changed) {
                navigate(data.urls.ownProfile, label('password_saved'));
                return;
            }
            setErrors(answer.messages || {});
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
        setBusy(false);
    };
    const field = (name, title, rest = {}) => {
        const id = 'password-' + name;
        return html`<${Field} label=${title} for=${id} layout="row" error=${errors[name] || null}>
            <input type="password" class="f-input" id=${id} value=${form[name]} required aria-invalid=${errors[name] ? 'true' : undefined}
                aria-describedby=${errors[name] ? id + '-error' : undefined}
                onInput=${event => setForm({ ...form, [name]: event.currentTarget.value })} ...${rest} />
        <//>`;
    };
    return html`<form id="page-form" class="settings-form" onSubmit=${submit}>
        <${FormSection}>
            ${field('currentPassword', label('current_password'), { autoComplete: 'current-password', autofocus: true })}
            ${field('password', label('new_password'), { autoComplete: 'new-password', minLength: 8 })}
            ${field('passwordConfirmation', label('confirm_password'), { autoComplete: 'new-password', minLength: 8 })}
        <//>
        <div class="f-row settings-form__actions">
            <a href=${data.urls.ownProfile} class="f-button f-button--ghost" onClick=${go}>${label('cancel')}</a>
            <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('save_password')}<//>
        </div>
    </form>`;
}
