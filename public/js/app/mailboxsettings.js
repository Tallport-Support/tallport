import { html } from 'htm/preact';
import { useEffect, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { AccentPicker, Avatar, Badge, Button, Checkbox, Dialog, Field, FormSection, Menu, MenuItem, MenuLink, MenuSeparator, Select, Switch, Table } from 'fruitui/preact';
import { addLabels, appConfig, choice, label } from './config.js';
import { api, byId, result, upload } from './api.js';
import { Icon } from './icons.js';
import { go as goTo, load, route } from './router.js';

/*
 * Settings › Mailboxes and a mailbox's settings: the list with New Mailbox and Delete Mailbox (Mailbox/set), and in the
 * mailbox the list of its pages, General (saved with its button: its name and image go to customers)
 * and Permissions (saved as they change), with MailboxSettings/get and /set; the list and these
 * pages drawn by router.js (mailboxPage()). Its Email is in mailboxemail.js, Website Chat, Telegram,
 * Matrix and Nostr in mailboxchannels.js and so on, drawn the same way; a module's page among them is
 * the server's, with the list beside it (besideSettings(), modulepage.js).
 */

/** Settings › Mailboxes: the mailboxes, in its order. */
const mailboxes = signal([]);

/** A mailbox's settings: its page's data with their choices, and the settings (MailboxSettings/get). */
const settingsPage = signal(null);
export const settings = signal(null);

/** What every page of a mailbox's settings shows (the list of its pages). */
const PAGE_PROPERTIES = ['id', 'name', 'slug', 'pages', 'modulePages', 'myRights'];

/** General and Permissions, as mailboxPage() opens them. */
const GENERAL_PAGE = {
    current: 'mailboxes.general',
    properties: ['isArchived', 'accent', 'photoUrl', 'defaultAssignee', 'undoSeconds', 'chatStartNew', 'chatReopenDays'],
    content: () => html`<div class="mailbox-settings-host"><${MailboxGeneral} /></div>`,
};
const PERMISSIONS_PAGE = {
    current: 'mailboxes.permissions',
    properties: ['access', 'people', 'permissionList'],
    width: 'wide',
    fullTitle: mailbox => label('mailbox_permissions') + ' - ' + mailbox.name,
    content: () => html`<div class="page-content"><div class="settings-form settings-form--wide"><${MailboxPermissions} /></div></div>`,
};

/** The latest page asked for (mailboxPage()): one asked for before it leaves the settings shown alone. */
let asked = 0;

/** Where the focus goes once the list loads again after a delete: a row's mailbox ID, or 'new'. */
let focusAfter = null;

/** The open page's data with the settings; for a page (its ID in the list of its pages) only its own: another page's comes in just before it opens. */
export function loadSettings(page = null) {
    return page && settingsPage.value && settingsPage.value.current !== page ? null : settingsPage.value;
}

/** A mailbox's settings as asked for: the page's data, the settings and their choices. */
function useSettings(data) {
    const answer = attempt(() => result(byId(data.methodResponses), 'settings'));
    settings.value = (answer && answer.list[0]) || null;
    settingsPage.value = { ...data, choices: (answer && answer.choices) || {} };
}

/** Settings › Mailboxes (New Mailbox open with ?new): admins'. */
async function listPage(params) {
    const config = appConfig();
    if (!config.is_admin) {
        return null;
    }
    addLabels('mailboxes');
    const answers = await api([['Mailbox/get', { properties: ['id', 'name', 'slug', 'email', 'accent', 'isArchived'] }, 'mailboxes']]);
    mailboxes.value = result(answers, 'mailboxes').list;
    const openNew = 'new' in params;
    return {
        title: label('mailboxes'),
        current: [config.urls.mailboxes, 'page'],
        levels: [{
            key: 'mailboxes', title: label('mailboxes'), width: 'narrow', back: { href: config.urls.settings, text: label('settings') },
            actions: html`<${NewMailbox} openNew=${openNew} />`, content: html`<${MailboxList} />`,
        }],
    };
}

/** A mailbox's ID from its address's part (its ID or short name); null when the user sees no such mailbox. */
async function mailboxId(slug) {
    if (settings.value && (settings.value.slug === slug || settings.value.id === slug)) {
        return settings.value.id;
    }
    const found = result(await api([['Mailbox/get', { ids: null, properties: ['id', 'slug'] }, 'm']]), 'm').list
        .find(mailbox => mailbox.slug === slug || mailbox.id === slug);
    return found ? found.id : null;
}

/**
 * A page of a mailbox's settings beside the list of its pages (slug: the address's), in place of
 * any other: page.current (its ID in the list of its pages), its own MailboxSettings properties and
 * other calls (calls(id)), what else its page's data says (data), whether the user may open it
 * (allowed(), once its answers are in), its width (narrow unless it says), full title
 * (fullTitle(mailbox, its row)), key (its own: page.current) and content. One the user may not open
 * is the server's.
 */
export async function mailboxPage(slug, page, listFirst = false) {
    const mine = ++asked;
    addLabels('mailboxes');
    const open = await mailboxId(slug);
    if (!open || mine !== asked) {
        return null;
    }
    const answers = await api([
        ['MailboxSettings/get', { ids: [open], properties: [...PAGE_PROPERTIES, ...(page.properties || [])] }, 'settings'],
        ...(page.calls ? page.calls(open) : []),
    ]);
    if (mine !== asked) {
        return null;
    }
    useSettings({ mailboxId: open, current: page.current, currentModule: null, ...(page.data || {}), methodResponses: Object.values(answers) });
    const mailbox = settings.value;
    const item = mailbox && settingsPage.value.current === page.current && mailbox.pages.find(one => one.id === page.current);
    if (!item || (page.allowed && !page.allowed())) {
        return null;
    }
    return {
        title: item.label + ' - ' + mailbox.name,
        fullTitle: page.fullTitle ? page.fullTitle(mailbox, item) : null,
        list: pageList(mailbox.name),
        pane: { ...SETTINGS_PANE, key: page.key || page.current, title: item.label, width: page.width || 'narrow', listFirst, content: page.content(), back: backToList(mailbox.slug) },
    };
}

/** What every page of a mailbox's settings has beside the list: it starts at the pane's edge, its way back shown in a narrow window. */
const SETTINGS_PANE = { navClass: 'mailbox-settings-nav', align: 'start' };

const backToList = slug => ({ href: appConfig().urls.mailbox_settings.replace(':id', encodeURIComponent(slug)), text: label('settings') });

/** The list of a mailbox's pages in the list's place, under the mailbox's name. */
function pageList(name) {
    return {
        label: label('mailbox_settings'),
        toolbar: html`<div class="app-list-title"><h1>${label('settings')}</h1><p>${name}</p></div>`,
        content: html`<nav class="mailbox-settings f-pane__scroll" aria-label=${label('mailbox_settings')}>
            <div class="f-page f-page--start" style="--f-page-background: var(--f-grouped-background)">
                <div class="f-page__body"><div class="mailbox-settings-host"><${SettingsMenu} /></div></div>
            </div>
        </nav>`,
    };
}

/** A module's page (its content) among a mailbox's settings ({ id, name, url: the page's in the list }): the list beside it, once it's known. */
export function besideSettings(mailbox, title, content) {
    const mine = ++asked;
    addLabels('mailboxes');
    api([['MailboxSettings/get', { ids: [mailbox.id], properties: PAGE_PROPERTIES }, 'settings']]).then(answers => {
        if (mine === asked) {
            useSettings({ mailboxId: mailbox.id, current: null, currentModule: mailbox.url, methodResponses: Object.values(answers) });
        }
    }).catch(() => {});
    return { list: pageList(mailbox.name), pane: { ...SETTINGS_PANE, key: 'module', title, width: 'narrow', content, back: backToList(mailbox.id) } };
}

/**
 * A page of a mailbox's settings at an address (':id': the mailbox's short name, or its ID in older
 * links: its address is by the name), drawn in place of any other, the list first where listFirst()
 * says: page, or page(params) for an address with more parts, where(params) saying which are drawn here.
 */
export function mailboxRoute(pattern, page, listFirst = () => false, where = null) {
    const path = new URL(pattern, window.location.href).pathname;
    route(pattern, async (params, url) => {
        const opened = await mailboxPage(params.id, typeof page === 'function' ? page(params) : page, listFirst());
        const slug = opened && settings.value.slug;
        return opened && {
            ...opened,
            address: path.replace(/:(\w+)/g, (all, key) => encodeURIComponent(key === 'id' ? slug : params[key])) + url.search + url.hash,
        };
    }, where);
}

/** Where settings start in a narrow window: the list first. */
const narrow = () => window.matchMedia('(max-width: 900px)').matches;

/** The addresses drawn here (mailboxemail.js and mailboxchannels.js draw their pages too). */
export function routes() {
    const urls = appConfig().urls;
    route(urls.mailboxes, params => listPage(params));
    mailboxRoute(urls.mailbox_settings, GENERAL_PAGE, narrow);
    mailboxRoute(urls.mailbox_general, GENERAL_PAGE);
    mailboxRoute(urls.mailbox_permissions, PERMISSIONS_PAGE);
}

function attempt(read) {
    try {
        return read();
    } catch (error) {
        return null;
    }
}

function url(name, mailbox) {
    return appConfig().urls[{ settings: 'mailbox_settings', general: 'mailbox_general', mailbox: 'mailbox' }[name]].replace(':id', encodeURIComponent(mailbox.slug));
}

export function toast(message, tone = 'success') {
    if (message) {
        window.Tallport.toast(message, tone);
    }
}

/** Opens a page in place where the app draws it; with a modifier key, where the browser opens it. */
export function go(event) {
    if (event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    event.preventDefault();
    navigate(event.currentTarget.href);
}

/** Goes to a page (in place where the app draws it, router.js), then says what happened there. */
export function navigate(href, message = null) {
    goTo(href, { message });
}

/** Why a property was refused. */
export function why(refused, name) {
    return (refused && refused.messages && refused.messages[name]) || (refused && refused.description) || label('error_occurred');
}

export function described(id, description, error) {
    return [description && id + '-description', error && id + '-error'].filter(Boolean).join(' ') || undefined;
}

/**
 * Saves a change to the open mailbox's settings and gets those shown again (the list of its pages
 * too, whose values may change): null, or why it was refused ({ messages, description }).
 */
async function save(patch, properties) {
    const id = settings.value.id;
    try {
        const answers = await api([
            ['MailboxSettings/set', { update: { [id]: patch } }, 's'],
            ['MailboxSettings/get', { ids: [id], properties: ['pages', ...properties] }, 'g'],
        ]);
        const answer = result(answers, 's');
        const saved = result(answers, 'g').list[0];
        if (saved) {
            settings.value = { ...settings.value, ...saved };
        }
        return answer.notUpdated && answer.notUpdated[id] ? answer.notUpdated[id] : null;
    } catch (error) {
        return { description: label('error_occurred') };
    }
}

/** Deleting a mailbox, with the password (unless the user has none of their own yet). */
function DeleteDialog({ mailbox, close }) {
    const askPassword = appConfig().has_own_password;
    const [password, setPassword] = useState('');
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        try {
            const answer = result(await api([['Mailbox/set', { destroy: [mailbox.id], password }, 'd']]), 'd');
            if (answer.destroyed && answer.destroyed.includes(mailbox.id)) {
                const at = mailboxes.value.findIndex(item => item.id === mailbox.id);
                const next = mailboxes.value[at + 1] || mailboxes.value[at - 1];
                focusAfter = next ? next.id : 'new';
                close(true);
                mailboxes.value = mailboxes.value.filter(item => item.id !== mailbox.id);
                toast(label('mailbox_deleted'));
                return;
            }
            const refused = answer.notDestroyed && answer.notDestroyed[mailbox.id];
            if (refused && refused.messages && refused.messages.password) {
                setError(refused.messages.password);
            } else {
                toast(why(refused), 'danger');
            }
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
        setBusy(false);
    };
    return html`<${Dialog} open onClose=${() => close(false)} aria-labelledby="delete-mailbox-title">
        <form onSubmit=${submit}>
            <header class="f-dialog__header"><h2 id="delete-mailbox-title">${label('delete_title', { mailbox_name: mailbox.name })}</h2></header>
            <div class="f-dialog__body f-stack">
                <p>${label('delete_help')}</p>
                ${askPassword && html`<${Field} label=${label('confirm_password')} for="delete_mailbox_password" error=${error}>
                    <input type="password" class="f-input" id="delete_mailbox_password" autocomplete="current-password" value=${password} autoFocus
                        aria-invalid=${error ? 'true' : undefined} aria-describedby=${described('delete_mailbox_password', null, error)}
                        onInput=${event => setPassword(event.currentTarget.value)} />
                <//>`}
            </div>
            <footer class="f-dialog__footer">
                <${Button} type="button" onClick=${() => close(false)}>${label('cancel')}<//>
                <${Button} type="submit" variant="danger" aria-busy=${busy ? 'true' : undefined}>${label('delete_mailbox')}<//>
            </footer>
        </form>
    <//>`;
}

/** Settings › Mailboxes: a row per mailbox leading to its settings, with a menu (its settings, the mailbox, Delete Mailbox). */
function MailboxList() {
    const [deleting, setDeleting] = useState(null);
    // A mailbox deleted: the focus on the row after it (or New Mailbox).
    useEffect(() => {
        if (focusAfter) {
            const target = focusAfter === 'new' ? document.getElementById('mailboxes-new')
                : document.querySelector('.mailbox-row[data-mailbox_id="' + focusAfter + '"] .mailbox-row__link');
            focusAfter = null;
            target && target.focus();
        }
    }, [mailboxes.value]);
    // Closed, the focus goes back to the row's menu button once the dialog has gone (deleted: the
    // list loads again).
    const close = deleted => {
        const trigger = deleting && document.querySelector('.mailbox-row[data-mailbox_id="' + deleting.id + '"] summary');
        setDeleting(null);
        if (!deleted && trigger) {
            setTimeout(() => trigger.focus());
        }
    };
    return html`
        <${FormSection} class="mailboxes-list" aria-label=${label('mailboxes')} footer=${label('list_footer')}>
            ${mailboxes.value.map(mailbox => html`<div key=${mailbox.id} class="f-form-row mailbox-row" data-mailbox_id=${mailbox.id}>
                <a href=${url('settings', mailbox)} onClick=${go} class="mailbox-row__main mailbox-row__link">
                    <${Icon} name="mail" class="f-icon mailbox-row__icon" data-fruit-mark=${mailbox.accent} />
                    <span class="mailbox-row__identity">
                        <span class="mailbox-row__name"><span class="mailbox-row__label">${mailbox.name}</span>${mailbox.isArchived && html` <${Badge}>${label('archived')}<//>`}</span>
                        <span class="mailbox-row__address">${mailbox.email || label('no_email')}</span>
                    </span>
                </a>
                <${Menu} title=${mailbox.name} trigger=${html`<${Icon} name="ellipsis" />`}
                    triggerProps=${{ class: 'f-button--ghost f-button--icon f-button--small', 'aria-label': label('more_for', { name: mailbox.name }), title: label('more') }}>
                    <${MenuLink} href=${url('settings', mailbox)} onClick=${go}>${label('mailbox_settings')}<//>
                    <${MenuLink} href=${url('mailbox', mailbox)} onClick=${go}>${label('open_mailbox')}<//>
                    <${MenuSeparator} />
                    <${MenuItem} variant="danger" onClick=${() => setDeleting(mailbox)}>${label('delete_mailbox_menu')}<//>
                <//>
            </div>`)}
        <//>
        ${deleting && html`<${DeleteDialog} key=${deleting.id} mailbox=${deleting} close=${close} />`}`;
}

/** New Mailbox: asks for its name, then opens its General settings (its email and other channels are set up there). */
function NewMailbox({ openNew }) {
    const [open, setOpen] = useState(openNew);
    const [name, setName] = useState('');
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        try {
            const answer = result(await api([['Mailbox/set', { create: { mailbox: { name } } }, 'c']]), 'c');
            const created = answer.created && answer.created.mailbox;
            if (created) {
                setOpen(false);
                navigate(url('general', created), label('created'));
                return;
            }
            setError(why(answer.notCreated && answer.notCreated.mailbox, 'name'));
        } catch (error) {
            setError(label('error_occurred'));
        }
        setBusy(false);
    };
    return html`<${Button} size="small" id="mailboxes-new" onClick=${() => setOpen(true)}>${label('new_mailbox')}<//>
        <${Dialog} open=${open} onClose=${() => setOpen(false)} aria-labelledby="new-mailbox-title">
            <form onSubmit=${submit}>
                <header class="f-dialog__header"><h2 id="new-mailbox-title">${label('new_mailbox')}</h2></header>
                <div class="f-dialog__body f-stack">
                    <${Field} label=${label('mailbox_name')} for="new_mailbox_name" error=${error}>
                        <input class="f-input" id="new_mailbox_name" value=${name} maxLength="40" required autoFocus
                            aria-invalid=${error ? 'true' : undefined} aria-describedby=${described('new_mailbox_name', null, error)}
                            onInput=${event => setName(event.currentTarget.value)} />
                    <//>
                </div>
                <footer class="f-dialog__footer">
                    <${Button} type="button" onClick=${() => setOpen(false)}>${label('cancel')}<//>
                    <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('create')}<//>
                </footer>
            </form>
        <//>`;
}

/**
 * A mailbox's pages in the list column, the open one current: General, then its further pages with
 * their current values, its channels and its automatic messages each a group under its title, and
 * modules' pages last (opened as they were, not in place).
 */
export function SettingsMenu() {
    const data = loadSettings();
    const mailbox = settings.value;
    if (!data || !mailbox) {
        return null;
    }
    const titles = { channels: label('channels'), messages: label('automatic_messages') };
    const groups = [{ title: null, pages: [] }];
    for (const page of mailbox.pages) {
        const title = titles[page.group] || null;
        if (groups[groups.length - 1].title !== title) {
            groups.push({ title, pages: [] });
        }
        groups[groups.length - 1].pages.push(page);
    }
    if (groups[groups.length - 1].title !== null) {
        groups.push({ title: null, pages: [] });
    }
    const modules = mailbox.modulePages || [];
    return groups.map((group, index) => {
        const last = index === groups.length - 1;
        if (!group.pages.length && !(last && modules.length)) {
            return null;
        }
        return html`<${FormSection} key=${index} title=${group.title} level=${2}>
            ${group.pages.map(page => html`<a key=${page.id} class="f-form-row f-form-row--link" href=${page.url} onClick=${go}
                aria-current=${data.current === page.id ? 'page' : undefined}><span>${page.label}</span>${page.value !== null
                    && html`<span class=${'f-form-row__value' + (page.problem ? ' mailbox-pages__problem' : '')}>${page.value}</span>`}</a>`)}
            ${last && modules.map(link => html`<a key=${link.url} class="f-form-row f-form-row--link" href=${link.url}
                aria-current=${data.currentModule === link.url ? 'page' : undefined}><span>${link.label}</span></a>`)}
        <//>`;
    });
}

const GENERAL = ['name', 'isArchived', 'accent', 'defaultAssignee', 'undoSeconds', 'chatStartNew', 'chatReopenDays'];

/** A mailbox's General settings, saved with its button: name, archived, color and image; default assignee, Undo Send; chat. */
function MailboxGeneral() {
    const data = loadSettings('mailboxes.general');
    const mailbox = settings.value;
    const [form, setForm] = useState(() => (mailbox ? Object.fromEntries(GENERAL.map(name => [name, mailbox[name]])) : null));
    const [photo, setPhoto] = useState({ blobId: null, remove: false, busy: false });
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    if (!data || !mailbox || !form || mailbox.defaultAssignee === undefined) {
        return null;
    }
    const rights = mailbox.myRights;
    // Changes one after another, each on the last (not on what this drawing saw).
    const set = (name, value) => setForm(previous => ({ ...previous, [name]: value }));
    const choose = async event => {
        const input = event.currentTarget;
        const file = input.files && input.files[0];
        if (!file) {
            setPhoto(previous => ({ ...previous, blobId: null }));
            return;
        }
        setPhoto(previous => ({ ...previous, busy: true }));
        try {
            const blob = await upload(file);
            setPhoto({ blobId: blob.blobId, remove: false, busy: false });
            setErrors(previous => ({ ...previous, photoBlobId: null }));
        } catch (error) {
            input.value = '';
            setPhoto(previous => ({ ...previous, blobId: null, busy: false }));
            setErrors(previous => ({ ...previous, photoBlobId: label('error_occurred') }));
        }
    };
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        const patch = {
            accent: form.accent, defaultAssignee: form.defaultAssignee, undoSeconds: Number(form.undoSeconds), chatStartNew: form.chatStartNew,
            chatReopenDays: form.chatReopenDays === '' ? null : Number(form.chatReopenDays),
        };
        if (rights.mayRename) {
            patch.name = form.name;
            patch.isArchived = form.isArchived;
        }
        if (photo.blobId) {
            patch.photoBlobId = photo.blobId;
        } else if (photo.remove) {
            patch.photoBlobId = null;
        }
        const refused = await save(patch, [...GENERAL, 'photoUrl']);
        if (!refused) {
            // Its name, color and state show elsewhere on the page too: the server's page anew.
            load(window.location.href, { message: label('settings_saved') });
            return;
        }
        setErrors(refused.messages || {});
        if (!refused.messages) {
            toast(why(refused), 'danger');
        }
        setBusy(false);
    };
    const error = name => errors[name] || null;
    const input = (name, id, more = {}) => html`<input class="f-input" id=${id} value=${form[name] ?? ''} aria-invalid=${error(name) ? 'true' : undefined}
        aria-describedby=${described(id, more.description, error(name))} onInput=${event => set(name, event.currentTarget.value)} ...${more.attributes} />`;
    const accents = data.choices.accents || [];
    return html`<form id="mailbox-form" class="settings-form" onSubmit=${submit}>
        <${FormSection} title=${label('mailbox_section')} level=${3}>
            ${rights.mayRename ? html`
                <${Field} label=${label('mailbox_name')} for="name" layout="row" error=${error('name')}>
                    ${input('name', 'name', { attributes: { maxLength: 40, required: true } })}
                <//>
                <${Field} label=${label('archived')} for="mailbox_state" layout="row" error=${error('isArchived')}>
                    <${Switch} id="mailbox_state" checked=${form.isArchived} onChange=${event => set('isArchived', event.currentTarget.checked)} />
                <//>`
            : html`<div class="f-form-row"><span class="f-label">${label('mailbox_name')}</span><span>${mailbox.name}</span></div>`}
            <div class="f-form-row">
                <div>
                    <span class="f-label" id="mailbox-accent-label">${label('color')}</span>
                    <p class="f-help">${label('color_help')}</p>
                </div>
                <${AccentPicker} value=${form.accent} onChange=${value => set('accent', value)}
                    messages=${Object.fromEntries(['label', ...accents].map(name => [name, label(name === 'label' ? 'color' : name)]))} />
            </div>
            ${mailbox.photoUrl && html`<div class="f-form-row">
                <span>${label('image')}</span>
                <span class="f-row">
                    <${Avatar} src=${mailbox.photoUrl} label=${label('image')} />
                    <${Checkbox} id="photo_remove" checked=${photo.remove} onChange=${event => setPhoto({ ...photo, remove: event.currentTarget.checked })}>${label('remove')}<//>
                </span>
            </div>`}
            <${Field} label=${mailbox.photoUrl ? label('replace_image') : label('image')} for="photo" layout="row" description=${label('image_help')} error=${error('photoBlobId')}>
                <input type="file" class="f-input f-file" id="photo" accept="image/jpeg,image/png,image/gif" disabled=${photo.busy} aria-busy=${photo.busy ? 'true' : undefined}
                    aria-invalid=${error('photoBlobId') ? 'true' : undefined} aria-describedby=${described('photo', true, error('photoBlobId'))} onChange=${choose} />
            <//>
        <//>
        <${FormSection} title=${label('conversations')} level=${3}>
            <${Field} label=${label('default_assignee')} for="ticket_assignee" layout="row" error=${error('defaultAssignee')}>
                <${Select} id="ticket_assignee" value=${form.defaultAssignee} required onChange=${event => set('defaultAssignee', event.currentTarget.value)}>
                    <option value="keepCurrent">${label('keep_current')}</option>
                    <option value="anyone">${label('anyone')}</option>
                    <option value="replyingIfUnassigned">${label('replying_unassigned')}</option>
                    <option value="replying">${label('person_replying')}</option>
                <//>
            <//>
            <${Field} label=${label('undo_send')} for="undo_seconds" layout="row" description=${label('undo_help')} error=${error('undoSeconds')}>
                <${Select} id="undo_seconds" value=${String(form.undoSeconds)} required aria-describedby=${described('undo_seconds', true, error('undoSeconds'))}
                    onChange=${event => set('undoSeconds', Number(event.currentTarget.value))}>
                    ${(data.choices.undoSeconds || []).map(seconds => html`<option key=${seconds} value=${String(seconds)}>${seconds ? choice('seconds', seconds, { count: seconds }) : label('off')}</option>`)}
                <//>
            <//>
        <//>
        <${FormSection} title=${label('chat')} level=${3} id="chat">
            <${Checkbox} id="chat_start_new" checked=${form.chatStartNew} onChange=${event => set('chatStartNew', event.currentTarget.checked)}>${label('chat_start_new')}<//>
            <${Field} label=${label('reopen_window')} for="chat_reopen_days" description=${label('reopen_help')} error=${error('chatReopenDays')}>
                ${input('chatReopenDays', 'chat_reopen_days', { description: true, attributes: { type: 'number', min: 1, max: 3650, required: true } })}
            <//>
        <//>
        <footer class="f-form-row settings-form__actions">
            <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined} disabled=${photo.busy}>${label('save')}<//>
        </footer>
    </form>`;
}

/**
 * A mailbox's Permissions, saved as they change: who opens it (admins open every mailbox), and
 * everyone's Hide from Assign list and permissions in it. Someone with the Permissions permission
 * doesn't change their own.
 */
function MailboxPermissions() {
    const data = loadSettings('mailboxes.permissions');
    const mailbox = settings.value;
    if (!data || !mailbox || !mailbox.people) {
        return null;
    }
    const users = mailbox.people.filter(person => !person.isAdmin);
    const people = mailbox.people.map(person => ({ id: person.id, hideFromAssign: person.hideFromAssign, permissions: person.permissions }));
    const change = async patch => {
        // Shown at once; the saved settings follow.
        settings.value = { ...mailbox, ...patch, people: patch.people ? mailbox.people.map(person => ({ ...person, ...patch.people.find(changed => changed.id === person.id) })) : mailbox.people };
        const refused = await save({ access: mailbox.access, people, ...patch }, ['access', 'people']);
        if (refused) {
            toast(why(refused, Object.keys(refused.messages || {})[0]), 'danger');
        }
    };
    const person = (id, changes) => change({ people: people.map(entry => (entry.id === id ? { ...entry, ...changes } : entry)) });
    const allowed = (entry, permission, on) => (on ? [...entry.permissions, permission] : entry.permissions.filter(other => other !== permission));
    return html`
        <${FormSection} title=${label('users')} level=${3} footer=${label('admins_not_listed')}>
            <fieldset class="f-fieldset" id="permissions-fields">
                <legend>${label('selected_users')}</legend>
                ${users.map(user => html`<${Checkbox} key=${user.id} id=${'user-' + user.id} value=${user.id} checked=${mailbox.access.includes(user.id)}
                    onChange=${event => change({ access: event.currentTarget.checked ? [...mailbox.access, user.id] : mailbox.access.filter(id => id !== user.id) })}>${user.name}<//>`)}
            </fieldset>
            <div class="f-form-row"><div class="f-row">
                <${Button} variant="ghost" size="small" onClick=${() => change({ access: users.map(user => user.id) })}>${label('all')}<//>
                <${Button} variant="ghost" size="small" onClick=${() => change({ access: [] })}>${label('none')}<//>
            </div></div>
        <//>
        <${FormSection} title=${label('access_settings')} level=${3}>
            <div class="f-table__scroll" tabindex="0" role="region" aria-label=${label('access_settings')}>
                <${Table} class="mailbox-access-table">
                    <thead>
                        <tr>
                            <th></th>
                            <th>${label('hide_from_assign')}</th>
                            ${mailbox.permissionList.map(permission => html`<th key=${permission.id}>${permission.name}</th>`)}
                        </tr>
                    </thead>
                    <tbody>
                        ${mailbox.people.map(entry => html`<tr key=${entry.id}>
                            <th scope="row">${entry.name}${entry.isAdmin && html` <${Badge} tone="accent">${label('administrator')}<//>`}</th>
                            <td data-label=${label('hide_from_assign')}><input type="checkbox" class="f-check" checked=${entry.hideFromAssign}
                                aria-label=${entry.name + ': ' + label('hide_from_assign')} onChange=${event => person(entry.id, { hideFromAssign: event.currentTarget.checked })} /></td>
                            ${mailbox.permissionList.map(permission => html`<td key=${permission.id} data-label=${permission.name}>
                                <input type="checkbox" class="f-check" checked=${entry.permissions.includes(permission.id)} aria-label=${entry.name + ': ' + permission.name}
                                    disabled=${entry.isAdmin || (entry.isYou && !mailbox.myRights.mayChangeOwnPermissions)}
                                    onChange=${event => person(entry.id, { permissions: allowed(entry, permission.id, event.currentTarget.checked) })} />
                            </td>`)}
                        </tr>`)}
                    </tbody>
                <//>
            </div>
        <//>`;
}
