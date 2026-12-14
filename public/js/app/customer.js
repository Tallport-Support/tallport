import { html } from 'htm/preact';
import { useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Alert, Button, Field, FormSection, Menu, MenuLink, Select, Switch, confirm, toast } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, byId, ref, result, upload } from './api.js';
import * as store from './store.js';
import { customerOf, detailsRevision, putCustomer } from './details.js';
import { Snippet } from './inspector.js';
import { Results } from './results.js';
import { CustomerPicker } from './search.js';
import { full } from './time.js';

/*
 * A customer's pages (customers/profile): their conversations beside their card, Edit Profile
 * (saved with Customer/set, a new photo uploaded first), Merge (another
 * customer into them, Customer/merge) and their Nostr keys (NostrKey/set), each a page of its own
 * with the tabs between them. Drawn from the API's answers given with the page
 * (BrowserApp::customerData()).
 */

const urls = () => appConfig().urls;
const url = (name, id) => urls()[name].replace(':id', encodeURIComponent(id));

/** The page's data, read again on each page (BrowserApp::customerData()). */
let element = null;
let data = null;
const keys = signal([]);
const saving = signal(false);
const conversations = signal({ ids: [], total: 0, loading: false });

function page() {
    const found = document.querySelector('.app-customer-data');
    if (found && found !== element) {
        element = found;
        try {
            data = JSON.parse(found.textContent);
        } catch (error) {
            data = { methodResponses: [] };
        }
        const responses = byId(data.methodResponses);
        const take = (id, fallback) => {
            try {
                return result(responses, id);
            } catch (error) {
                return fallback;
            }
        };
        const customer = take('customer', { list: [] }).list[0];
        if (customer) {
            putCustomer(customer);
        }
        keys.value = take('keys', { list: [] }).list;
        store.putOthers({ mailboxes: take('mailboxes', {}).list, users: take('users', {}).list });
        store.put(take('conversations', { list: [] }).list);
        const query = take('query', { ids: [], total: 0 });
        conversations.value = { ids: query.ids, total: query.total, loading: false };
        saving.value = false;
    }
    return data;
}

/** Another of the customer's pages, opened in place (the toast for what happened shown there). */
function go(address, message = null) {
    if (message) {
        document.addEventListener('livewire:navigated', () => setTimeout(() => toast(message)), { once: true });
    }
    window.Livewire && window.Livewire.navigate ? window.Livewire.navigate(address) : (window.location.href = address);
}

function inPlace(event) {
    if (event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    event.preventDefault();
    go(event.currentTarget.href);
}

/** The page's changes are saved: the footer stops saying there are unsaved ones. */
function clean() {
    const host = document.querySelector('.app-page');
    if (host && window.Alpine) {
        window.Alpine.$data(host).dirty = false;
    }
}

/** The page's answers taken in (before its parts are drawn). */
export function seedCustomerPage() {
    page();
}

/** A customer page's tabs. */
export function CustomerTabs() {
    const { tab, customerId, nostr } = page();
    const count = keys.value.length;
    const link = (name, id, text, extra = null) => html`<a href=${url(name, id)} aria-current=${tab === name.replace('customer_', '').replace('customer', 'edit') ? 'page' : undefined} onClick=${inPlace}>${text}${extra}</a>`;
    return html`<div class="fruit-ui page-nav">
        <nav class="f-section-nav" aria-label=${label('customer_profile')}>
            ${link('customer', customerId, label('edit_profile'))}
            ${link('customer_conversations', customerId, label('conversations'))}
            ${(count > 0 || nostr || tab === 'nostr') && link('customer_nostr', customerId, label('nostr'), count > 0 ? html` <span class="f-badge">${count}</span>` : null)}
            ${tab === 'merge' && link('customer_merge', customerId, label('merge'))}
        </nav>
    </div>`;
}

/** The customer at a glance beside their conversations, with Merge in its menu. */
export function CustomerCard() {
    const { customerId } = page();
    detailsRevision.value;
    const customer = customerOf(customerId);
    if (!customer) {
        return null;
    }
    return html`<${Menu} title=${label('settings')} class="customer-profile-menu"
            trigger=${html`<${Icon} name="settings" />`} triggerProps=${{ class: 'f-button--ghost f-button--icon f-button--small', 'aria-label': label('settings') }}>
            <${MenuLink} href=${url('customer_merge', customer.id)} onClick=${inPlace}>${label('merge')}<//>
        <//>
        <${Snippet} customer=${customer} mainEmail=${null} details=${null} />`;
}

/** The page's buttons: Save Profile (and Merge) on Edit Profile, Merge on Merge. */
export function CustomerFooter() {
    const { tab, customerId } = page();
    const busy = saving.value ? 'true' : undefined;
    if (tab === 'merge') {
        return html`<${Button} type="submit" form="customer-form" variant="primary" aria-busy=${busy}>${label('merge')}<//>`;
    }
    return html`<a href=${url('customer_merge', customerId)} class="f-button f-button--ghost" onClick=${inPlace}>${label('merge')}</a>
        <${Button} type="submit" form="customer-form" variant="primary" aria-busy=${busy}>${label('save_profile')}<//>`;
}

/** The page's content: its conversations, Edit Profile, Merge or Nostr. */
export function CustomerPage() {
    const { tab, customerId } = page();
    detailsRevision.value;
    const customer = customerOf(customerId);
    if (!customer) {
        return null;
    }
    switch (tab) {
        case 'edit':
            return html`<${ProfileForm} key=${customer.id} customer=${customer} options=${data.options} />`;
        case 'merge':
            return html`<${MergeForm} key=${customer.id} customer=${customer} />`;
        case 'nostr':
            return html`<${NostrKeys} key=${customer.id} customer=${customer} />`;
        default:
            return html`<${Results} list=${conversations.value} showCustomer=${false} selectable=${false} timeProperty="createdAt" onMore=${() => more(customerId)} />`;
    }
}

/** Their next conversations. */
async function more(customerId) {
    const list = conversations.value;
    if (list.loading || list.ids.length >= list.total) {
        return;
    }
    conversations.value = { ...list, loading: true };
    try {
        const responses = await api([
            ['Conversation/query', { filter: { customerId }, sort: [{ property: 'createdAt', isAscending: false }], position: list.ids.length, limit: data.page, calculateTotal: true }, 'q'],
            ['Conversation/get', { '#ids': ref('q', 'Conversation/query', '/ids') }, 'g'],
        ]);
        store.put(result(responses, 'g').list);
        const query = result(responses, 'q');
        conversations.value = { ids: list.ids.concat(query.ids), total: query.total, loading: false };
    } catch (error) {
        conversations.value = { ...list, loading: false };
    }
}

/** What the form edits, from the customer. */
function formOf(customer) {
    return {
        firstName: customer.firstName, lastName: customer.lastName, company: customer.company, jobTitle: customer.jobTitle,
        notes: customer.notes, language: customer.language || '', languages: customer.languages.slice(), legalHold: !!customer.legalHold,
        emails: customer.emails.length ? customer.emails.map(email => email.email) : [''],
        phones: customer.phones.map(phone => ({ typeId: phone.typeId, value: phone.value })),
        websites: customer.websites.slice(),
        socialProfiles: customer.socialProfiles.map(profile => ({ typeId: profile.typeId, value: profile.value })),
        country: customer.country, state: customer.state, city: customer.city, address: customer.address, zip: customer.zip,
    };
}

/** A list of values (emails, phones, websites, social profiles): a row each, removed with its button, one added below. */
function MultiField({ title, items, blank, add, row, onChange }) {
    return html`<div class="f-field customer-multi">
        <span class="f-label">${title}</span>
        ${items.map((item, i) => html`<div class="f-row customer-multi__item" key=${i}>
            ${row(item, value => onChange(items.map((other, j) => (j === i ? value : other))))}
            <${Button} variant="ghost" class="f-button--icon" aria-label=${label('delete')} title=${label('delete')}
                onClick=${() => onChange(items.length > 1 || blank === null ? items.filter((other, j) => j !== i) : [blank])}><${Icon} name="x" /><//>
        </div>`)}
        <p class="f-help"><${Button} variant="ghost" size="small" onClick=${() => onChange(items.concat([blank ?? ''].map(value => (typeof value === 'object' ? { ...value } : value))))}>${add}<//></p>
    </div>`;
}

/** A value with its type (phones, social profiles). */
function Typed({ types, item, kind, onChange }) {
    return html`<div class="f-input-group">
        <select class="f-input" aria-label=${label('type')} value=${String(item.typeId)} onChange=${event => onChange({ ...item, typeId: Number(event.currentTarget.value) })}>
            ${types.map(([code, name]) => html`<option key=${code} value=${String(code)}>${name}</option>`)}
        </select>
        <input type=${kind} class="f-input" aria-label=${label(kind === 'tel' ? 'phone' : 'social_profiles')} value=${item.value}
            onInput=${event => onChange({ ...item, value: event.currentTarget.value })} />
    </div>`;
}

/** Edit Profile: their profile, languages, legal hold (administrators), contacts and address. */
function ProfileForm({ customer, options }) {
    const [form, setForm] = useState(() => formOf(customer));
    const [problem, setProblem] = useState(null);
    const photo = useRef();
    const set = (name, value) => setForm(was => ({ ...was, [name]: value }));
    const text = (name, title, more = {}) => html`<${Field} label=${title} control=${'customer-' + name} layout="row">
        <input type="text" class="f-input" id=${'customer-' + name} value=${form[name]} onInput=${event => set(name, event.currentTarget.value)} ...${more} />
    <//>`;
    const optional = { placeholder: label('optional') };
    const languages = appConfig().languages || [];
    const hold = customer.legalHold;
    const holdSince = hold ? label('hold_since', {
        date: new Intl.DateTimeFormat(appConfig().locale, { month: 'short', day: 'numeric', year: 'numeric', timeZone: appConfig().timezone }).format(new Date(hold.since)),
        user: hold.by,
    }) + ' ' : '';

    const save = async event => {
        event.preventDefault();
        if (saving.value) {
            return;
        }
        saving.value = true;
        setProblem(null);
        try {
            // A new photo: uploaded, then saved with the rest (photoBlobId).
            const file = photo.current && photo.current.files[0];
            let photoBlobId = null;
            if (file) {
                try {
                    photoBlobId = (await upload(file)).blobId;
                } catch (error) {
                    setProblem(error.description || label('error'));
                    return;
                }
            }
            const patch = {
                ...form,
                language: form.language || null,
                emails: form.emails.map(email => email.trim()).filter(Boolean),
                websites: form.websites.map(website => website.trim()).filter(Boolean),
                phones: form.phones.filter(phone => phone.value.trim()),
                socialProfiles: form.socialProfiles.filter(profile => profile.value.trim()),
            };
            if (!appConfig().is_admin) {
                delete patch.legalHold;
            }
            if (photoBlobId) {
                patch.photoBlobId = photoBlobId;
            }
            const responses = await api([
                ['Customer/set', { update: { [customer.id]: patch } }, 's'],
                ['Customer/get', { ids: [customer.id] }, 'g'],
            ]);
            const answer = result(responses, 's');
            const refused = answer.notUpdated && answer.notUpdated[customer.id];
            const fresh = result(responses, 'g').list[0];
            if (refused) {
                setProblem(refused.description || label('error'));
                return;
            }
            const moved = ((answer.updated || {})[customer.id] || {}).emailsMovedFrom || [];
            if (photo.current) {
                photo.current.value = '';
            }
            putCustomer(fresh);
            setForm(formOf(fresh));
            clean();
            toast([label('customer_saved')].concat(moved.map(email => label('email_moved', {
                tag_email_begin: '', email: email.email, tag_email_end: '', a_begin: '', customer: email.name, a_end: '',
            }))).join(' '));
        } catch (error) {
            setProblem(label('error'));
        } finally {
            saving.value = false;
        }
    };

    return html`<form id="customer-form" class="settings-form customer-form" onSubmit=${save} novalidate>
        ${problem && html`<${Alert} tone="danger" role="alert">${problem}<//>`}
        <${FormSection} title=${label('profile')}>
            ${text('firstName', label('first_name'), { maxlength: 255 })}
            ${text('lastName', label('last_name'), { maxlength: 255 })}
            ${text('company', label('company'), { ...optional, maxlength: 255 })}
            ${text('jobTitle', label('job_title'), { ...optional, maxlength: 100 })}
            <${Field} label=${label('photo')} control="customer-photo" description="(JPG, GIF, PNG)" layout="row">
                <input type="file" class="f-input" id="customer-photo" accept="image/jpeg,image/png,image/gif" ref=${photo} aria-describedby="customer-photo-description" />
            <//>
            <${Field} label=${label('notes')} control="customer-notes">
                <textarea class="f-input" id="customer-notes" rows="2" value=${form.notes} onInput=${event => set('notes', event.currentTarget.value)}></textarea>
            <//>
        <//>
        <${FormSection} title=${label('languages')}>
            <${Field} label=${label('language')} control="customer-language" layout="row">
                <${Select} id="customer-language" value=${form.language} onChange=${event => set('language', event.currentTarget.value)}>
                    <option value="">${label('detect_automatically')}</option>
                    ${languages.map(([code, name]) => html`<option key=${code} value=${code}>${name}</option>`)}
                <//>
            <//>
            <${Field} label=${label('no_translation_needed')} control="customer-languages" description=${label('sent_as_written')} layout="row">
                <${Select} id="customer-languages" multiple size="6" aria-describedby="customer-languages-description"
                    onChange=${event => set('languages', Array.from(event.currentTarget.selectedOptions).map(option => option.value))}>
                    ${languages.map(([code, name]) => html`<option key=${code} value=${code} selected=${form.languages.includes(code)}>${name}</option>`)}
                <//>
            <//>
        <//>
        ${appConfig().is_admin && html`<${FormSection} title=${label('retention')}>
            <${Field} label=${label('legal_hold')} control="customer-legal-hold" layout="row">
                <${Switch} id="customer-legal-hold" checked=${form.legalHold} description=${holdSince + label('hold_never_delete')}
                    onChange=${event => set('legalHold', event.currentTarget.checked)} />
            <//>
        <//>`}
        <${FormSection} title=${label('contact')}>
            <${MultiField} title=${label('email')} items=${form.emails} blank="" add=${label('add_email')} onChange=${value => set('emails', value)}
                row=${(item, change) => html`<input type="email" class="f-input" maxlength="191" aria-label=${label('email')} value=${item} onInput=${event => change(event.currentTarget.value)} />`} />
            <${MultiField} title=${label('phone')} items=${form.phones} blank=${null} add=${label('add_phone')} onChange=${value => set('phones', value.map(phone => phone || { typeId: options.phoneTypes[0][0], value: '' }))}
                row=${(item, change) => html`<${Typed} types=${options.phoneTypes} item=${item} kind="tel" onChange=${change} />`} />
            <${MultiField} title=${label('website')} items=${form.websites} blank=${null} add=${label('add_website')} onChange=${value => set('websites', value.map(website => website ?? ''))}
                row=${(item, change) => html`<input type="url" class="f-input" maxlength="100" aria-label=${label('website')} value=${item} onInput=${event => change(event.currentTarget.value)} />`} />
            <${MultiField} title=${label('social_profiles')} items=${form.socialProfiles} blank=${null} add=${label('add_social_profile')}
                onChange=${value => set('socialProfiles', value.map(profile => profile || { typeId: options.socialProfiles[0][0], value: '' }))}
                row=${(item, change) => html`<${Typed} types=${options.socialProfiles} item=${item} kind="text" onChange=${change} />`} />
        <//>
        <${FormSection} title=${label('address')}>
            <${Field} label=${label('country')} control="customer-country" layout="row">
                <${Select} id="customer-country" value=${form.country} onChange=${event => set('country', event.currentTarget.value)}>
                    <option value=""></option>
                    ${options.countries.map(([code, name]) => html`<option key=${code} value=${code}>${name}</option>`)}
                <//>
            <//>
            ${text('state', label('state'), { ...optional, maxlength: 255 })}
            ${text('city', label('city'), { ...optional, maxlength: 255 })}
            ${text('address', label('address'), { ...optional, maxlength: 255 })}
            ${text('zip', label('zip'), { ...optional, maxlength: 12 })}
        <//>
    </form>`;
}

/** Merge: another customer chosen, merged into this one. */
function MergeForm({ customer }) {
    const [otherId, setOtherId] = useState('');
    const [problem, setProblem] = useState(null);
    const merge = async event => {
        event.preventDefault();
        if (saving.value) {
            return;
        }
        if (!otherId) {
            setProblem(label('search_customer'));
            return;
        }
        saving.value = true;
        setProblem(null);
        try {
            const responses = await api([['Customer/merge', { id: customer.id, otherId }, 'm']]);
            const answer = responses.m;
            if (!answer || answer[0] === 'error') {
                setProblem((answer && answer[1].description) || label('error'));
                saving.value = false;
                return;
            }
            clean();
            go(url('customer', customer.id), label('customers_merged'));
        } catch (error) {
            setProblem(label('error'));
            saving.value = false;
        }
    };
    return html`<form id="customer-form" class="settings-form" onSubmit=${merge}>
        ${problem && html`<${Alert} tone="danger" role="alert">${problem}<//>`}
        <${Field} label=${label('merge_with')} control="merge-customer">
            <${CustomerPicker} id="merge-customer" name="customer2_id" value=${otherId} exclude=${customer.id} required placeholder=${label('search_customer') + '…'}
                onChange=${id => setOtherId(id)} />
        <//>
    </form>`;
}

/** A key's label, saved with its button. */
function KeyLabel({ nostrKey, onSave }) {
    const [value, setValue] = useState(nostrKey.label || '');
    return html`<form class="f-input-group" onSubmit=${event => { event.preventDefault(); onSave(value); }}>
        <input type="text" class="f-input" value=${value} placeholder=${label('label_placeholder')} maxlength="255" aria-label=${label('label')} onInput=${event => setValue(event.currentTarget.value)} />
        <button type="submit" class="f-button f-button--icon" title=${label('save_label')} aria-label=${label('save_label')}><${Icon} name="check" /></button>
    </form>`;
}

/** Their Nostr keys: labeled, removed, and one linked by hand. */
function NostrKeys({ customer }) {
    const [pubkey, setPubkey] = useState('');
    const [keyLabel, setKeyLabel] = useState('');
    const [busy, setBusy] = useState(false);
    const list = keys.value;
    const change = async (args, done) => {
        try {
            const answer = result(await api([
                ['NostrKey/set', args, 's'],
                ['NostrKey/query', { filter: { customerId: customer.id } }, 'q'],
                ['NostrKey/get', { '#ids': ref('q', 'NostrKey/query', '/ids') }, 'g'],
            ]).then(responses => {
                keys.value = result(responses, 'g').list;
                return responses;
            }), 's');
            const refused = Object.values(answer.notCreated || {}).concat(Object.values(answer.notUpdated || {}), Object.values(answer.notDestroyed || {}))[0];
            if (refused) {
                toast(refused.description || label('error'), { tone: 'danger' });
                return false;
            }
            toast(done);
            return true;
        } catch (error) {
            toast(label('error'), { tone: 'danger' });
            return false;
        }
    };
    const remove = async nostrKey => {
        if (await confirm({ title: label('remove_key_confirm'), confirm: label('remove'), tone: 'danger' })) {
            change({ destroy: [nostrKey.id] }, label('key_removed'));
        }
    };
    const add = async event => {
        event.preventDefault();
        setBusy(true);
        if (await change({ create: { k: { customerId: customer.id, pubkey: pubkey.trim(), label: keyLabel } } }, label('key_added'))) {
            setPubkey('');
            setKeyLabel('');
        }
        setBusy(false);
    };
    return html`<div class="settings-form settings-form--wide">
        <${FormSection} title=${label('nostr')} footer=${label('nostr_footer')}>
            ${list.length ? html`<div class="f-table__scroll" tabindex="0" role="region" aria-label=${label('nostr')}>
                <table class="f-table nostr-keys-table">
                    <thead><tr>
                        <th>${label('label')}</th><th>${label('public_key')}</th><th>${label('source')}</th><th>${label('last_message')}</th>
                        <th><span class="f-sr-only">${label('remove')}</span></th>
                    </tr></thead>
                    <tbody>
                        ${list.map(nostrKey => html`<tr key=${nostrKey.id}>
                            <td data-label=${label('label')}><${KeyLabel} nostrKey=${nostrKey} onSave=${value => change({ update: { [nostrKey.id]: { label: value } } }, label('label_updated'))} /></td>
                            <th scope="row"><code title=${nostrKey.pubkey}>${nostrKey.npub}</code>${nostrKey.displayName && html`<br /><small class="f-muted">${nostrKey.displayName}</small>`}</th>
                            <td data-label=${label('source')}>${nostrKey.source}</td>
                            <td data-label=${label('last_message')}>${nostrKey.lastSeenAt ? full(nostrKey.lastSeenAt) : ''}</td>
                            <td><${Button} variant="ghost" class="f-button--icon" title=${label('remove')} aria-label=${label('remove')} onClick=${() => remove(nostrKey)}><${Icon} name="x" /><//></td>
                        </tr>`)}
                    </tbody>
                </table>
            </div>` : html`<p class="f-help">${label('no_keys')}</p>`}
        <//>
        <form class="settings-form settings-form--wide" onSubmit=${add}>
            <${FormSection} title=${label('link_key')}>
                <${Field} label=${label('public_key')} control="nostr-pubkey" description=${label('key_help')} layout="row">
                    <input type="text" class="f-input" id="nostr-pubkey" placeholder="npub1…" required value=${pubkey} aria-describedby="nostr-pubkey-description" onInput=${event => setPubkey(event.currentTarget.value)} />
                <//>
                <${Field} label=${label('label')} control="nostr-label" layout="row">
                    <input type="text" class="f-input" id="nostr-label" placeholder=${label('key_label_placeholder')} maxlength="255" value=${keyLabel} onInput=${event => setKeyLabel(event.currentTarget.value)} />
                <//>
            <//>
            <footer class="f-form-row settings-form__actions">
                <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('add_key')}<//>
            </footer>
        </form>
    </div>`;
}
