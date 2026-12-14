import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Avatar, Badge, Button, Checkbox, Dialog, Field, FormSection, Search, Select, Switch, confirm } from 'fruitui/preact';
import { addLabels, appConfig, choice, label } from './config.js';
import { api, byId, result, upload } from './api.js';
import { go, route, seed } from './router.js';
import { passwordLevel } from './preferences.js';
import { securityLevel } from './security.js';

/*
 * Settings › Users and one's own Profile (App\Jmap\Types\UserAccounts), drawn in the browser
 * (router.js): the accounts and mailboxes are shared by the levels: the list, the person, their
 * Permissions and Security, New User, and the Profile with Change Your Password. A change is saved
 * as it's made (text on leaving the field) with UserAccount/set; one refused shows why below it.
 * One's own Preferences, Notifications and password are preferences.js, Security security.js.
 */

/** The page shown: the person open (userId) and their page whose row is current (section). */
const page = signal(null);
/** The accounts (by ID, in the list's order) and the mailboxes. */
const accounts = signal(new Map());
const mailboxes = signal([]);
let extras = { permissionList: null, aiDraftsPerDay: null };
/** Whether the accounts are everyone's the user sees (Settings › Users), not only their own. */
let everyone = false;

function fill(answers, all) {
    const got = result(answers, 'accounts');
    accounts.value = new Map(got.list.map(account => [account.id, account]));
    extras = { permissionList: got.permissionList, aiDraftsPerDay: got.aiDraftsPerDay };
    mailboxes.value = attempt(() => result(answers, 'mailboxes').list) || [];
    everyone = all;
}

/**
 * The accounts (everyone's with all, else at least one's own) and the mailboxes: as the page came
 * with them, else from the API; those known already show at once, then as fetched.
 */
async function load(all) {
    const seeded = seed('.app-users-data');
    if (seeded) {
        fill(byId(seeded.methodResponses), all);
        return;
    }
    const wanted = all || everyone;
    const fetched = api([
        ['UserAccount/get', wanted ? {} : { ids: [appConfig().user] }, 'accounts'],
        ['Mailbox/get', { properties: ['id', 'name', 'assignableUserIds'] }, 'mailboxes'],
    ]).then(answers => fill(answers, wanted));
    if (everyone || (!all && accounts.value.has(appConfig().user))) {
        fetched.catch(() => {});
        return;
    }
    await fetched;
}

function attempt(read) {
    try {
        return read();
    } catch (error) {
        return null;
    }
}

function url(name, id) {
    return appConfig().urls['user_' + name].replace(':id', encodeURIComponent(id));
}

function toast(message, tone = 'success') {
    if (message) {
        window.Tallport.toast(message, tone);
    }
}

/** A person's name as it is now (changed on their page). */
function Name({ id }) {
    const account = accounts.value.get(id);
    return account ? account.name : '';
}

/**
 * Settings › Users as levels: the list, the person open (userId) and their page (section:
 * 'permissions', 'security'), or New User (section 'create').
 */
async function usersPage(userId, section) {
    const config = appConfig();
    if (!config.may_manage_users || (section === 'permissions' && !config.is_admin) || (section === 'security' && (!config.is_admin || userId === config.user))) {
        return null;
    }
    await load(true);
    if (userId !== null && !accounts.value.has(userId)) {
        // Not known yet (just made).
        await refresh(userId);
    }
    const account = userId === null ? null : accounts.value.get(userId);
    if (userId !== null && !account) {
        return null;
    }
    addLabels('users');
    const urls = config.urls;
    const levels = [{
        key: 'users', title: label('users'), back: { href: urls.settings, text: label('settings') },
        actions: html`<a class="f-button f-button--small" href=${urls.user_create}>${label('new_user')}</a>`,
        content: html`<${UserList} />`,
    }];
    let title = label('manage_users');
    let fullTitle = null;
    if (section === 'create') {
        levels.push({ key: 'user-create', title: label('create_new_user'), back: { href: urls.users, text: label('users') }, content: html`<${NewUser} />` });
        title = label('new_user');
    } else if (account) {
        levels.push({ key: 'user-' + userId, title: () => Name({ id: userId }) || account.name, back: { href: urls.users, text: label('users') }, content: html`<${UserDetails} />` });
        title = account.name;
        fullTitle = label('edit_user') + ' - ' + account.name;
        const back = { href: url('profile', userId), text: html`<${Name} id=${userId} />` };
        if (section === 'permissions') {
            levels.push({ key: 'user-permissions', title: label('permissions'), back, content: html`<${UserPermissions} />` });
            title = label('permissions') + ' - ' + account.name;
            fullTitle = label('user_permissions') + ' - ' + account.name;
        } else if (section === 'security') {
            const level = await securityLevel(userId, back);
            if (!level) {
                return null;
            }
            levels.push(level);
            title = level.title;
            fullTitle = level.title + ' - ' + account.name;
        }
    }
    page.value = { userId, section };
    return { title, fullTitle, current: [urls.users, userId || section ? 'true' : 'page'], levels };
}

/** One's own Profile, and its Change Your Password (section 'password'). */
async function ownPage(section) {
    await load(false);
    const me = appConfig().user;
    if (!accounts.value.has(me)) {
        return null;
    }
    addLabels('users');
    const urls = appConfig().urls;
    const levels = [{ key: 'own-profile', title: label('profile'), content: html`<${Profile} />` }];
    if (section === 'password') {
        levels.push(passwordLevel());
    }
    page.value = { userId: me, section };
    return { title: levels[levels.length - 1].title, current: [urls.own_profile, section ? 'true' : 'page'], levels };
}

/** The addresses drawn here. */
export function routes() {
    const urls = appConfig().urls;
    route(urls.users, () => usersPage(null, null));
    route(urls.user_create, () => usersPage(null, 'create'));
    // Oneself in Settings › Users, managed: for those who manage users (others have their Profile).
    route(urls.user_profile, ({ id }) => usersPage(id, null));
    route(urls.user_permissions, ({ id }) => usersPage(id, 'permissions'));
    route(urls.user_security, ({ id }) => usersPage(id, 'security'));
    route(urls.own_profile, () => ownPage(null));
    route(urls.own_password, () => ownPage('password'));
}

/** Saves a change to an account and gets it as saved: null, or why it was refused ({ messages, description }). */
async function save(id, patch) {
    try {
        const answers = await api([['UserAccount/set', { update: { [id]: patch } }, 's'], ['UserAccount/get', { ids: [id] }, 'g']]);
        const answer = result(answers, 's');
        const saved = result(answers, 'g').list[0];
        if (saved) {
            accounts.value = new Map(accounts.value).set(id, saved);
        }
        return answer.notUpdated && answer.notUpdated[id] ? answer.notUpdated[id] : null;
    } catch (error) {
        return { description: label('error') };
    }
}

/** Gets an account anew (after an email changed its invite). */
async function refresh(id) {
    try {
        const saved = result(await api([['UserAccount/get', { ids: [id] }, 'g']]), 'g').list[0];
        if (saved) {
            accounts.value = new Map(accounts.value).set(id, saved);
        }
    } catch (error) {
        // Shown as it was.
    }
}

/** Why a property was refused. */
function why(refused, name) {
    return (refused.messages && refused.messages[name]) || refused.description || label('error');
}

/** A text with a value in bold in place of :name. */
function bold(text, name, value) {
    const at = text.indexOf(':' + name);
    return at < 0 ? text : html`${text.slice(0, at)}<strong>${value}</strong>${text.slice(at + name.length + 1)}`;
}

/** A text with its <strong> parts in bold (the role descriptions). */
function strong(text) {
    return text.split(/<strong>(.*?)<\/strong>/).map((part, index) => (index % 2 ? html`<strong key=${index}>${part}</strong>` : part));
}

function described(id, description, error) {
    return [description && id + '-description', error && id + '-error'].filter(Boolean).join(' ') || undefined;
}

/** A text field saved on leaving it (or Enter); what was refused shows below it, the typed text kept. */
function TextField({ account, name, title, type = 'text', description = null, ...rest }) {
    const value = account[name] === null || account[name] === undefined ? '' : String(account[name]);
    const [text, setText] = useState(value);
    const [error, setError] = useState(null);
    const saved = useRef(value);
    useEffect(() => {
        setText(value);
        saved.current = value;
        setError(null);
    }, [account.id]);
    const commit = async () => {
        if (text === saved.current) {
            return;
        }
        const refused = await save(account.id, { [name]: type === 'number' ? (text === '' ? null : Number(text)) : text });
        if (refused) {
            setError(why(refused, name));
            return;
        }
        // As saved (tags stripped, an email tidied).
        const now = accounts.value.get(account.id);
        const shown = now && now[name] !== null && now[name] !== undefined ? String(now[name]) : '';
        saved.current = shown;
        setText(shown);
        setError(null);
    };
    const id = 'account-' + name;
    return html`<${Field} label=${title} for=${id} layout="row" description=${description} error=${error}>
        <input type=${type} class="f-input" id=${id} value=${text} aria-invalid=${error ? 'true' : undefined} aria-describedby=${described(id, description, error)}
            onInput=${event => setText(event.currentTarget.value)} onBlur=${commit}
            onKeyDown=${event => event.key === 'Enter' && event.currentTarget.blur()} ...${rest} />
    <//>`;
}

/** An on/off setting saved as it changes; a refusal shows below it, the switch as it was. */
function ToggleField({ account, name, title, description = null, disabled = false }) {
    const [error, setError] = useState(null);
    const change = async event => {
        const refused = await save(account.id, { [name]: event.currentTarget.checked });
        setError(refused ? why(refused, name) : null);
    };
    const id = 'account-' + name;
    return html`<${Field} label=${title} for=${id} layout="row" description=${description} error=${error}>
        <${Switch} id=${id} checked=${!!account[name]} disabled=${disabled} aria-describedby=${described(id, description, error)} onChange=${change} />
    <//>`;
}

function RoleField({ account }) {
    const [error, setError] = useState(null);
    const locked = account.isYou || !account.myRights.mayChangeAccount;
    const change = async event => {
        const refused = await save(account.id, { role: event.currentTarget.value });
        setError(refused ? why(refused, 'role') : null);
    };
    return html`<${Field} label=${label('role')} for="account-role" layout="row" error=${error}
        description=${account.isYou ? label('own_role') : locked ? null : html`${strong(label('roles_admin_help'))}<br />${strong(label('roles_user_help'))}`}>
        <${Select} id="account-role" value=${account.role} disabled=${locked} onChange=${change} aria-describedby=${described('account-role', !locked || account.isYou, error)}>
            <option value="user">${label('role_user')}</option>
            <option value="admin">${label('role_admin')}</option>
        <//>
    <//>`;
}

/** A person: their photo or initials, name and a line below it. */
function Person({ account, detail }) {
    return html`<span class="users-row__person">
        ${account.photoUrl ? html`<${Avatar} src=${account.photoUrl} />` : html`<${Avatar}>${account.initials}<//>`}
        <span class="users-row__name"><span>${account.name}${account.isYou && html` <span class="f-muted">${label('you_marker')}</span>`}</span><small class="f-help">${detail}</small></span>
    </span>`;
}

/** Settings › Users: a row per person (search when there are several), the open one current. */
export function UserList() {
    const data = page.value;
    const [query, setQuery] = useState('');
    if (!data) {
        return null;
    }
    const people = [...accounts.value.values()];
    const words = query.trim().toLowerCase();
    const shown = people.filter(account => !words || (account.firstName + ' ' + account.lastName + ' ' + account.email).toLowerCase().includes(words));
    return html`
        ${people.length > 1 && html`<${Search} id="search-users" label=${label('search_users')} placeholder=${label('search_users')} value=${query}
            onInput=${event => setQuery(event.currentTarget.value)} />`}
        <${FormSection}>
            ${shown.map(account => html`<a key=${account.id} href=${url('profile', account.id)}
                class=${'f-form-row f-form-row--link users-row' + (account.invite !== 'activated' || account.disabled ? ' entity-list__inactive' : '')}
                aria-current=${account.id === data.userId ? (data.section ? 'true' : 'page') : undefined}>
                <${Person} account=${account} detail=${account.email} />
            </a>`)}
            ${!shown.length && html`<div class="f-form-row"><p class="f-help">${label('no_matching_users')}</p></div>`}
        <//>`;
}

/** Deleting a person: who gets their conversations in each mailbox, then typing DELETE. */
function DeleteDialog({ account, open, close }) {
    const [typed, setTyped] = useState('');
    const [assign, setAssign] = useState({});
    const [busy, setBusy] = useState(false);
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        try {
            const answer = result(await api([['UserAccount/set', { destroy: [account.id], onDestroyAssign: assign }, 'd']]), 'd');
            if (answer.destroyed && answer.destroyed.includes(account.id)) {
                close();
                const left = new Map(accounts.value);
                left.delete(account.id);
                accounts.value = left;
                go(appConfig().urls.users, { message: label('user_deleted') + ': ' + account.name });
                return;
            }
            toast((answer.notDestroyed && answer.notDestroyed[account.id].description) || label('error'), 'danger');
        } catch (error) {
            toast(label('error'), 'danger');
        }
        setBusy(false);
    };
    return html`<${Dialog} open=${open} onClose=${close} aria-labelledby="delete-user-title">
        <form onSubmit=${submit}>
            <header class="f-dialog__header"><h2 id="delete-user-title">${label('delete_user')}</h2></header>
            <div class="f-dialog__body f-stack">
                <p>${bold(label('delete_assign'), 'name', account.name)}</p>
                ${mailboxes.value.map(mailbox => html`<${Field} key=${mailbox.id} label=${mailbox.name} for=${'assign-' + mailbox.id} layout="row">
                    <${Select} id=${'assign-' + mailbox.id} value=${assign[mailbox.id] || ''}
                        onChange=${event => setAssign({ ...assign, [mailbox.id]: event.currentTarget.value || null })}>
                        <option value="">${label('anyone')}</option>
                        ${mailbox.assignableUserIds.filter(id => id !== account.id && accounts.value.has(id))
                            .map(id => html`<option key=${id} value=${id}>${accounts.value.get(id).name}</option>`)}
                    <//>
                <//>`)}
                <p>${bold(label('delete_type'), 'delete', 'DELETE')}</p>
                <input class="f-input" autocomplete="off" value=${typed} onInput=${event => setTyped(event.currentTarget.value)}
                    placeholder=${label('type_delete', { delete: '"DELETE"' })} aria-label=${label('type_delete', { delete: '"DELETE"' })} />
            </div>
            <footer class="f-dialog__footer">
                <${Button} type="button" onClick=${close}>${label('cancel')}<//>
                <${Button} type="submit" variant="danger" disabled=${typed !== 'DELETE'} aria-busy=${busy ? 'true' : undefined}>${label('delete_user')}<//>
            </footer>
        </form>
    <//>`;
}

/** Emailing the person: the invite, or a link to set a new password. */
function SignIn({ account }) {
    const [busy, setBusy] = useState(false);
    const send = async (method, done) => {
        setBusy(true);
        try {
            const answer = result(await api([[method, { id: account.id }, 'e']]), 'e');
            toast(answer.sent ? done || answer.message : answer.message || label('error'), answer.sent ? 'success' : 'danger');
            if (answer.sent) {
                await refresh(account.id);
            }
        } catch (error) {
            toast(label('error'), 'danger');
        }
        setBusy(false);
    };
    const reset = async () => {
        if (await confirm({ title: label('confirm_reset_password'), confirm: label('reset_password') })) {
            send('UserAccount/resetPassword');
        }
    };
    const locked = !account.myRights.mayChangeAccount;
    const button = (text, click) => html`<${Button} variant="ghost" disabled=${locked} aria-busy=${busy ? 'true' : undefined} onClick=${click}>${text}<//>`;
    return html`<${FormSection}><div class="f-form-row">
        ${account.invite === 'activated' ? button(label('reset_password'), reset)
            : account.invite === 'sent' ? button(label('resend_invite'), () => send('UserAccount/sendInvite', label('invite_resent')))
                : button(label('send_invite'), () => send('UserAccount/sendInvite', label('invite_sent')))}
    </div><//>`;
}

/** Settings › Users › a person: who they are, the account, their other pages, emailing them, deleting them. */
export function UserDetails() {
    const data = page.value;
    const [deleting, setDeleting] = useState(false);
    const account = data && accounts.value.get(data.userId);
    if (!account) {
        return null;
    }
    const { mayChange, mayManage, mayChangeAccount } = account.myRights;
    const links = mayManage || account.isYou;
    return html`
        <${FormSection}><div class="f-form-row"><${Person} account=${account} detail=${account.email} /></div><//>
        <${FormSection} title=${label('account')} level=${3} footer=${mayChange ? null : label('other_admin')}>
            ${account.invite !== 'activated' && html`<div class="f-form-row"><span class="f-label">${label('status')}</span>
                <${Badge}>${label(account.invite === 'sent' ? 'invite_sent_state' : 'invite_none_state')}<//></div>`}
            <${TextField} account=${account} name="firstName" title=${label('first_name')} maxLength="20" required readOnly=${!mayChange} />
            <${TextField} account=${account} name="lastName" title=${label('last_name')} maxLength="30" readOnly=${!mayChange} />
            <${TextField} account=${account} name="email" type="email" title=${label('email')} maxLength="100" required readOnly=${!mayChangeAccount} />
            ${mayManage && html`
                <${RoleField} account=${account} />
                ${account.invite === 'activated' && html`<${ToggleField} account=${account} name="disabled" title=${label('disabled')}
                    description=${account.isYou ? label('own_sign_in') : label('disabled_help')} disabled=${account.isYou || !mayChangeAccount} />`}
                ${account.role !== 'admin' && html`<${ToggleField} account=${account} name="onlyAssigned" title=${label('only_assigned')} disabled=${!mayChangeAccount} />`}
                <${TextField} account=${account} name="aiDraftsPerDay" type="number" title=${label('ai_drafts')} description=${label('ai_drafts_help')}
                    min="0" max="10000" placeholder=${extras.aiDraftsPerDay === null ? undefined : String(extras.aiDraftsPerDay)} readOnly=${!mayChangeAccount} />`}
        <//>
        ${links && html`<${FormSection} footer=${account.isYou ? label('oneself_help') : null}>
            ${mayManage && html`<a class="f-form-row f-form-row--link" href=${url('permissions', account.id)}
                aria-current=${data.section === 'permissions' ? 'page' : undefined}><span>${label('permissions')}</span>
                <span class="f-form-row__value">${account.role === 'admin' ? label('all_mailboxes') : choice('mailbox_count', account.mailboxIds.length, { count: account.mailboxIds.length })}</span></a>`}
            ${account.isYou
                ? html`<a class="f-form-row f-form-row--link" href=${appConfig().urls.own_profile}><span>${label('your_profile')}</span>
                    <span class="f-form-row__value">${label('your_profile_help')}</span></a>`
                : mayManage && html`<a class="f-form-row f-form-row--link" href=${url('security', account.id)}
                    aria-current=${data.section === 'security' ? 'page' : undefined}><span>${label('security')}</span></a>`}
        <//>`}
        ${mayManage && !account.isYou && html`<${SignIn} account=${account} />`}
        ${mayManage && html`<${FormSection} title=${label('danger_zone')} level=${3}><div class="f-form-row">
            ${account.isYou || !mayChangeAccount
                ? html`<div>
                    <${Button} id="delete-user-trigger" variant="danger" disabled aria-describedby="delete-user-why">${label('delete_user')}<//>
                    <p class="f-help" id="delete-user-why">${account.isYou ? label('not_yourself') : label('other_admin')}</p>
                </div>`
                : html`<${Button} id="delete-user-trigger" variant="danger" onClick=${() => setDeleting(true)}>${label('delete_user')}<//>`}
        </div><//>`}
        ${mayManage && !account.isYou && mayChangeAccount && html`<${DeleteDialog} account=${account} open=${deleting} close=${() => setDeleting(false)} />`}`;
}

/** A person's Permissions: the mailboxes they open, and each permission as the default, Allowed or Not Allowed. */
export function UserPermissions() {
    const data = page.value;
    const account = data && accounts.value.get(data.userId);
    if (!account || !account.mailboxIds) {
        return null;
    }
    const all = mailboxes.value;
    const change = async patch => {
        const refused = await save(account.id, patch);
        if (refused) {
            toast(refused.description || label('error'), 'danger');
        }
    };
    const own = id => (account.permissions[id] === null || account.permissions[id] === undefined ? '' : account.permissions[id] ? '1' : '0');
    return html`
        ${all.length > 0 && html`<${FormSection} title=${label('mailboxes')} level=${3} footer=${account.role === 'admin' ? label('admins_open_all') : null}>
            <fieldset class="f-fieldset">
                <legend>${label('has_access', { first_name: account.firstName })}</legend>
                ${all.map(mailbox => html`<${Checkbox} key=${mailbox.id} id=${'mailbox-' + mailbox.id} value=${mailbox.id} checked=${account.mailboxIds.includes(mailbox.id)}
                    onChange=${event => change({ mailboxIds: event.currentTarget.checked ? [...account.mailboxIds, mailbox.id] : account.mailboxIds.filter(id => id !== mailbox.id) })}>${mailbox.name}<//>`)}
            </fieldset>
            <div class="f-form-row"><div class="f-row">
                <${Button} variant="ghost" size="small" onClick=${() => change({ mailboxIds: all.map(mailbox => mailbox.id) })}>${label('all')}<//>
                <${Button} variant="ghost" size="small" onClick=${() => change({ mailboxIds: [] })}>${label('none')}<//>
            </div></div>
        <//>`}
        ${account.role !== 'admin' && extras.permissionList && html`<${FormSection} title=${label('user_permissions')} level=${3}>
            ${extras.permissionList.map(permission => html`<${Field} key=${permission.id} label=${permission.name} for=${'user_permission_' + permission.id} layout="row">
                <${Select} id=${'user_permission_' + permission.id} value=${own(permission.id)}
                    onChange=${event => change({ permissions: { [permission.id]: event.currentTarget.value === '' ? null : event.currentTarget.value === '1' } })}>
                    <option value="">${label(permission.defaultAllowed ? 'default_allowed' : 'default_not_allowed')}</option>
                    <option value="1">${label('allowed')}</option>
                    <option value="0">${label('not_allowed')}</option>
                <//>
            <//>`)}
        <//>`}`;
}

/** Settings › Users › New User: created with its button, then opened. */
export function NewUser() {
    const data = page.value;
    const [form, setForm] = useState({ role: 'user', firstName: '', lastName: '', email: '', mailboxIds: [], sendInvite: true, password: '' });
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    if (!data) {
        return null;
    }
    const me = [...accounts.value.values()].find(account => account.isYou);
    const admin = !!(me && me.myRights.mayManage);
    const set = (name, value) => setForm(was => ({ ...was, [name]: value }));
    const submit = async event => {
        event.preventDefault();
        setBusy(true);
        const properties = { firstName: form.firstName, lastName: form.lastName, email: form.email, mailboxIds: form.mailboxIds, sendInvite: form.sendInvite };
        if (admin) {
            properties.role = form.role;
        }
        if (!form.sendInvite) {
            properties.password = form.password;
        }
        try {
            const answer = result(await api([['UserAccount/set', { create: { user: properties } }, 'c']]), 'c');
            const created = answer.created && answer.created.user;
            if (created) {
                await go(url('profile', created.id), { message: label('user_created') });
                if (created.inviteError) {
                    setTimeout(() => toast(created.inviteError, 'danger'), 100);
                }
                return;
            }
            const refused = (answer.notCreated && answer.notCreated.user) || {};
            setErrors(refused.messages || { form: refused.description || label('error') });
        } catch (error) {
            setErrors({ form: label('error') });
        }
        setBusy(false);
    };
    const text = (name, title, more = {}) => html`<${Field} label=${title} for=${'new-' + name} layout="row" error=${errors[name]}>
        <input class="f-input" id=${'new-' + name} value=${form[name]} aria-invalid=${errors[name] ? 'true' : undefined}
            aria-describedby=${described('new-' + name, null, errors[name])} onInput=${event => set(name, event.currentTarget.value)} ...${more} />
    <//>`;
    return html`<form id="page-form" class="settings-form" onSubmit=${submit}>
        ${errors.form && html`<p class="f-error">${errors.form}</p>`}
        ${admin && html`<${FormSection} title=${label('account')} level=${3}>
            <${Field} label=${label('role')} for="new-role" layout="row" description=${html`${strong(label('roles_admin_help'))}<br />${strong(label('roles_user_help'))}`}>
                <${Select} id="new-role" value=${form.role} required onChange=${event => set('role', event.currentTarget.value)} aria-describedby="new-role-description">
                    <option value="user">${label('role_user')}</option>
                    <option value="admin">${label('role_admin')}</option>
                <//>
            <//>
        <//>`}
        <${FormSection} title=${label('profile')} level=${3}>
            ${text('firstName', label('first_name'), { maxLength: 20, required: true, autoFocus: !admin })}
            ${text('lastName', label('last_name'), { maxLength: 30 })}
            ${text('email', label('email'), { type: 'email', maxLength: 100, required: true })}
        <//>
        ${mailboxes.value.length > 0 && html`<${FormSection} title=${label('mailboxes')} level=${3}>
            <fieldset class="f-fieldset" id="permissions-fields">
                <legend>${label('which_mailboxes')}</legend>
                ${mailboxes.value.map(mailbox => html`<${Checkbox} key=${mailbox.id} id=${'mailbox-' + mailbox.id} value=${mailbox.id} checked=${form.mailboxIds.includes(mailbox.id)}
                    onChange=${event => set('mailboxIds', event.currentTarget.checked ? [...form.mailboxIds, mailbox.id] : form.mailboxIds.filter(id => id !== mailbox.id))}>${mailbox.name}<//>`)}
            </fieldset>
            <div class="f-form-row"><div class="f-row">
                <${Button} variant="ghost" size="small" onClick=${() => set('mailboxIds', mailboxes.value.map(mailbox => mailbox.id))}>${label('all')}<//>
                <${Button} variant="ghost" size="small" onClick=${() => set('mailboxIds', [])}>${label('none')}<//>
            </div>${errors.mailboxIds && html`<p class="f-error">${errors.mailboxIds}</p>`}</div>
        <//>`}
        <${FormSection} title=${label('password')} level=${3}>
            <${Field} label=${label('send_invite_email')} for="new-send-invite" layout="row" description=${label('invite_later')}>
                <${Switch} id="new-send-invite" checked=${form.sendInvite} aria-describedby="new-send-invite-description" onChange=${event => set('sendInvite', event.currentTarget.checked)} />
            <//>
            ${!form.sendInvite && text('password', label('password'), { type: 'password', maxLength: 255, required: true, autoComplete: 'new-password' })}
        <//>
        <div class="f-row settings-form__actions">
            <a href=${appConfig().urls.users} class="f-button f-button--ghost">${label('cancel')}</a>
            <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('create_user')}<//>
        </div>
    </form>`;
}

/** One's own Profile: name, alternate emails, job title, phone and photo, and the way to change the password. */
export function Profile() {
    const data = page.value;
    const [photoError, setPhotoError] = useState(null);
    const [busy, setBusy] = useState(false);
    const account = data && accounts.value.get(data.userId);
    if (!account) {
        return null;
    }
    const choose = async event => {
        const input = event.currentTarget;
        const file = input.files && input.files[0];
        if (!file) {
            return;
        }
        setBusy(true);
        let refused = null;
        try {
            const blob = await upload(file);
            refused = await save(account.id, { photoBlobId: blob.blobId });
        } catch (error) {
            refused = { description: label('error') };
        }
        setPhotoError(refused ? why(refused, 'photoBlobId') : null);
        input.value = '';
        setBusy(false);
    };
    const remove = async () => {
        if (await confirm({ title: label('confirm_delete_photo'), confirm: label('delete_photo'), tone: 'danger' })) {
            const refused = await save(account.id, { photoBlobId: null });
            setPhotoError(refused ? why(refused, 'photoBlobId') : null);
        }
    };
    const optional = { placeholder: label('optional') };
    return html`
        <${FormSection} title=${label('profile')} level=${3}>
            <${TextField} account=${account} name="firstName" title=${label('first_name')} maxLength="20" required />
            <${TextField} account=${account} name="lastName" title=${label('last_name')} maxLength="30" />
            <${Field} label=${label('email')} for="account-own-email" layout="row">
                <input type="email" class="f-input" id="account-own-email" value=${account.email} readOnly />
            <//>
            <${TextField} account=${account} name="emails" title=${label('alternate_emails')} description=${label('alternate_emails_help')} ...${optional} />
            <${TextField} account=${account} name="jobTitle" title=${label('job_title')} maxLength="100" ...${optional} />
            <${TextField} account=${account} name="phone" title=${label('phone_number')} maxLength="60" ...${optional} />
            ${account.photoUrl && html`<div id="user-profile-photo" class="f-form-row">
                <span>${label('photo')}</span>
                <span class="f-row">
                    <${Avatar} src=${account.photoUrl} label=${label('photo')} />
                    <${Button} variant="ghost" size="small" id="user-photo-delete" onClick=${remove}>${label('delete_photo')}<//>
                </span>
            </div>`}
            <${Field} label=${account.photoUrl ? label('replace_photo') : label('photo')} for="photo_url" layout="row" description=${label('photo_help')} error=${photoError}>
                <input type="file" class="f-input f-file" id="photo_url" accept="image/jpeg,image/png,image/gif" disabled=${busy} aria-busy=${busy ? 'true' : undefined}
                    aria-describedby=${described('photo_url', true, photoError)} onChange=${choose} />
            <//>
        <//>
        <${FormSection}>
            <a class="f-form-row f-form-row--link" href=${appConfig().urls.own_password} aria-current=${data.section === 'password' ? 'page' : undefined}>
                <span>${label('change_password')}</span></a>
        <//>`;
}
