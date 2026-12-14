import { h, render } from 'preact';
import { html } from 'htm/preact';
import { useEffect } from 'preact/hooks';
import { signal, computed } from '@preact/signals';
import { ContextMenu, Menu, MenuCheckbox, MenuLink, MenuSeparator } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, result } from './api.js';
import { sidebarRow } from './router.js';
import { setMuted } from './listbar.js';
import { Notifications } from './notifications.js';

/*
 * The app's sidebar (partials/app_sidebar): Team Chat, All Mailboxes' folders and each mailbox's,
 * as the server decides them (BrowserApp::sidebarData(), with what modules add), and how many are
 * unread; at its foot the notifications and the account menu, in Settings too. The counts follow
 * the local inbox's syncs (tallport:sidebar-counts, inbox.js), Team Chat's its messages
 * (team-chat-unread: push.js, teamchat.js), the row of the page shown the router (sidebarRow).
 * Kept while pages are drawn in place; its scroll kept when another page loads.
 */

/** What the page said or the API (BrowserApp::sidebarData()); null until either did. */
const data = signal(null);
const counts = signal({});
const teamUnread = signal(null);
/** Mailboxes muted or not since the page said (tallport-mute). */
const muted = signal({});
/** The groups open: mailboxes by id, their More by 'more:' and the id. */
const openGroups = signal(new Set());
/** The mailbox whose row's context menu is open. */
const menuFor = signal(null);
let host = null;
let asked = null;
/** The sidebar's scroll, kept for the next page (loaded in full) with the same sidebar. */
const SCROLL_KEY = 'tallport:sidebar-scroll';
/** Which sidebar the page has: Settings' (settingssidebar.js), or the app's. */
const sidebarKind = nav => (nav && nav.querySelector('.app-settings-search') ? 'settings' : 'app');

const urls = () => appConfig().urls;
const pathOf = url => new URL(url, window.location.href).pathname;

/** The row of the page shown: the router's, else the page's own ({ path, kind }; path null: none). */
const currentRow = computed(() => {
    if (sidebarRow.value) {
        return sidebarRow.value;
    }
    const seeded = data.value && data.value.current;
    return seeded ? { path: pathOf(seeded), kind: 'page' } : null;
});

/** Every folder in the sidebar, with its mailbox's id (All Mailboxes': -1). */
export function sidebarFolders() {
    const seeded = data.value;
    if (!seeded) {
        return [];
    }
    const groups = (seeded.all ? [{ id: '-1', folders: seeded.all }] : []).concat(seeded.mailboxes);
    return groups.flatMap(group => group.folders.map(folder => ({ ...folder, mailboxId: group.id })));
}

/** How many conversations are unread in a folder, as the sidebar says. */
export function unreadIn(folderId) {
    return Number((counts.value.folders || {})[folderId] || 0);
}

const forYou = (kind, id) => !!((counts.value.for_you || {})[kind] || {})[id];
const isMuted = mailbox => muted.value[mailbox.id] ?? mailbox.isMuted;

/** A row's name for screen readers: with its unread count or its dot, and muted notifications; else its own text. */
function rowLabel(name, count, dot, quiet = false) {
    let text = count ? label('row_unread', { count, mailbox: name }) : (dot ? label('row_read', { mailbox: name }) : null);
    if (quiet) {
        text = label('row_muted', { label: text || name });
    }
    return text || undefined;
}

/** How many are unread, or a dot where active conversations for the user are all read (FruitUI's dot badge). */
function Count({ count, dot, class: extra }) {
    if (count) {
        return html`<span class=${'f-badge ' + extra}>${count}</span>`;
    }
    return dot ? html`<span class=${'f-badge f-badge--dot ' + extra} role="img" aria-label=${label('for_you_read')} title=${label('for_you_read')}></span>` : null;
}

/** Modules' HTML (their hooks' output) as it is. */
export function Raw({ html: content, as = 'span', ...rest }) {
    return content ? h(as, { ...rest, dangerouslySetInnerHTML: { __html: content } }) : null;
}

function setOpen(name, open) {
    if (openGroups.value.has(name) !== open) {
        const next = new Set(openGroups.value);
        open ? next.add(name) : next.delete(name);
        openGroups.value = next;
    }
}

/** A group of rows that opens and closes (FruitUI's sidebar group), as the user left it. */
function Group({ name, class: extra, summary, summaryProps = {}, children, ...rest }) {
    return html`<details class=${'f-sidebar__group ' + extra} open=${openGroups.value.has(name)} onToggle=${event => setOpen(name, event.currentTarget.open)} ...${rest}>
        <summary class="f-sidebar__item" ...${summaryProps}>${summary}<svg class="f-icon f-sidebar__chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 18 6-6-6-6" /></svg></summary>
        ${children}
    </details>`;
}

/** Shown: Drafts and Deleted only with something in them, or open (the syncs' totals, else the page's). */
function visible(folder) {
    if (!folder.hideEmpty) {
        return true;
    }
    const totals = counts.value.totals;
    const total = totals && folder.id in totals ? totals[folder.id] : folder.total;
    const row = currentRow.value;
    return !!(total || unreadIn(folder.id) || (row && row.path === pathOf(folder.url)));
}

function FolderRow({ folder, mailboxId }) {
    const count = unreadIn(folder.id);
    const dot = forYou('folders', folder.id);
    const row = currentRow.value;
    return html`<a href=${folder.url} class="f-sidebar__item app-folder-link" aria-current=${row && row.path === pathOf(folder.url) ? row.kind : undefined}
        aria-label=${rowLabel(folder.name, count, dot)} hidden=${!visible(folder)} data-folder_id=${folder.id}
        data-mailbox_id=${Number(mailboxId) < 0 ? mailboxId : undefined} data-unread-count=${count}>
        <${Icon} name=${folder.icon} /><span class="f-sidebar__identity">${folder.name}</span><${Count} count=${count} dot=${dot} class="active-count" />
    </a>`;
}

/** A mailbox's folders (or All Mailboxes'), Spam and Deleted under More. */
function Folders({ mailboxId, folders }) {
    const more = folders.filter(folder => folder.more);
    const rows = list => list.map(folder => html`<${FolderRow} key=${folder.id} folder=${folder} mailboxId=${mailboxId} />`);
    return html`<div class="app-sidebar__folders" data-mailbox_id=${mailboxId}>
        ${rows(folders.filter(folder => !folder.more))}
        ${more.length > 0 && html`<${Group} name=${'more:' + mailboxId} class="app-sidebar__more" hidden=${!more.some(visible)}
            summary=${html`<${Icon} name="ellipsis" /><span class="f-sidebar__identity">${label('more')}</span>`}>
            ${rows(more)}
        <//>`}
    </div>`;
}

function MailboxGroup({ mailbox }) {
    const count = Number((counts.value.mailboxes || {})[mailbox.id] || 0);
    const dot = forYou('mailboxes', mailbox.id);
    const quiet = isMuted(mailbox);
    return html`<${Group} name=${mailbox.id} class="app-sidebar__mailbox" data-mailbox_id=${mailbox.id}
        summaryProps=${{ 'data-fruit-mark': mailbox.accent, 'aria-label': rowLabel(mailbox.name, count, dot, quiet) }}
        summary=${html`<${Icon} name=${mailbox.isArchived ? 'lock' : 'mail'} />
            <span class="f-sidebar__identity mailbox-name"><${Raw} html=${mailbox.beforeName} />${mailbox.name}<${Raw} html=${mailbox.afterName} /></span>
            ${quiet && html`<${Icon} name="bell-off" class="f-icon app-sidebar__muted" data-muted-mailbox=${mailbox.id} />`}
            <${Count} count=${count} dot=${dot} class="app-sidebar__mailbox-count" />`}>
        <${Folders} mailboxId=${mailbox.id} folders=${mailbox.folders} />
        <${Raw} as="div" html=${data.value.afterButtons} />
    <//>`;
}

/**
 * A mailbox's commands on its row (a secondary click, Shift+F10 or the menu key), as in the list's
 * toolbar while one of its folders is open (listbar.js): its settings, the user's notifications for
 * it, and modules' commands.
 */
function MailboxMenu() {
    const mailbox = menuFor.value;
    const pick = target => {
        const group = target && target.closest('details[data-mailbox_id]');
        menuFor.value = group ? data.value.mailboxes.find(item => item.id === group.getAttribute('data-mailbox_id')) || null : null;
    };
    const toggle = async (button, chosen) => {
        window.Tallport.busy(button, true);
        await setMuted(chosen.id, !isMuted(chosen));
        window.Tallport.busy(button, false);
    };
    return html`<${ContextMenu} title=${mailbox ? mailbox.name : label('mailbox_heading')} targets="details.app-sidebar__mailbox > summary" onTarget=${pick}>
        ${mailbox && mailbox.settingsUrl && html`<${MenuLink} href=${mailbox.settingsUrl}>${label('mailbox_settings')}<//>`}
        ${mailbox && html`<${MenuCheckbox} checked=${!!isMuted(mailbox)} onClick=${event => toggle(event.currentTarget, mailbox)}>${label('mute_notifications')}<//>`}
        ${mailbox && html`<${Raw} as="ul" class="app-sidebar__module-items" html=${mailbox.buttons} />`}
    <//>`;
}

/** Team Chat (teamchat.js): the room opened last; unread messages in all of them. */
function TeamChatRow() {
    const unread = teamUnread.value || 0;
    const row = currentRow.value;
    return html`<a href=${urls().chat} class="f-sidebar__item app-team-chat-link"
        aria-label=${unread ? label('team_chat_unread', { count: unread }) : undefined} aria-current=${row && row.path === pathOf(urls().chat) ? row.kind : undefined}>
        <${Icon} name="messages-square" /><span class="f-sidebar__identity">${label('team_chat')}</span>
        <span class="f-badge f-badge--accent app-team-chat-badge" hidden=${!unread}>${unread}</span>
    </a>`;
}

export function Sidebar() {
    const seeded = data.value;
    const row = currentRow.value;
    const at = row && row.path ? sidebarFolders().find(folder => pathOf(folder.url) === row.path) : null;
    // The current folder's mailbox (and More, when it's there) opens.
    useEffect(() => {
        if (at) {
            setOpen(at.mailboxId, true);
            if (at.more) {
                setOpen('more:' + at.mailboxId, true);
            }
        }
    }, [at && at.id]);
    if (!seeded) {
        return null;
    }
    return html`
        ${seeded.mailboxes.length > 0 && html`<${TeamChatRow} />`}
        ${seeded.all && html`<p class="f-sidebar__heading">${label('all_mailboxes')}</p>
            <${Folders} mailboxId="-1" folders=${seeded.all} />`}
        <p class="f-sidebar__heading">${seeded.all ? label('mailboxes') : label('mailbox_heading')}</p>
        ${seeded.mailboxes.map(mailbox => html`<${MailboxGroup} key=${mailbox.id} mailbox=${mailbox} />`)}
        <${MailboxMenu} />
        <${Raw} as="ul" class="app-sidebar__module-items" html=${seeded.append} />
        <div class="f-sidebar__footer app-sidebar__footer"><${SidebarFooter} /></div>`;
}

/** Log out: the browser's copy of the inbox forgotten first (inbox.js). */
function logOut(event) {
    event.preventDefault();
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = appConfig().account.logout;
    form.hidden = true;
    const token = document.createElement('input');
    token.type = 'hidden';
    token.name = '_token';
    token.value = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    form.append(token);
    document.body.append(form);
    (window.TallportInbox ? window.TallportInbox.forget() : Promise.resolve()).finally(() => form.submit());
}

/** The sidebar's foot: the notifications, and the account menu (where the user may go, their account). */
export function SidebarFooter() {
    const account = appConfig().account;
    const photo = account.photo
        ? html`<img class="person-photo" src=${account.photo} alt="" />`
        : html`<i class="person-photo person-photo-auto" data-initial=${account.initials}></i>`;
    const shortcuts = event => {
        event.preventDefault();
        document.querySelector('[data-fruit-dialog=keyboard-shortcuts]').showModal();
    };
    return html`<div class="web-notifications-host"><${Notifications} /></div>
        <${Menu} title=${label('account')} placement="above" class="app-sidebar__account"
            trigger=${html`<span class="photo-sm">${photo}</span><span class="app-sidebar__account-name">${account.name}<${Raw} html=${account.nameAppend} /></span>`}
            triggerProps=${{ class: 'f-button--ghost app-sidebar__account-trigger', 'aria-label': label('account') }}>
            ${account.app.map(link => html`<${MenuLink} href=${link.url} class=${link.class}>${link.label}<//>`)}
            <${MenuSeparator} />
            ${account.own.map(link => html`<${MenuLink} href=${link.url}>${link.label}<//>`)}
            <${MenuSeparator} />
            ${account.shortcuts && html`<${MenuLink} href="#" shortcut="?" onClick=${shortcuts}>${label('keyboard_shortcuts')}<//>`}
            <${Raw} as="ul" class="app-sidebar__module-items" html=${account.afterProfile} />
            <${MenuSeparator} />
            <${MenuLink} href="#" id="logout-link" onClick=${logOut}>${label('log_out')}<//>
        <//>`;
}

/** The window's title, on a folder's page: with how many are unread there. */
function retitle() {
    const row = currentRow.value;
    if (!row || !row.path || document.body.getAttribute('data-conversation_id')) {
        return;
    }
    const folder = sidebarFolders().find(item => pathOf(item.url) === row.path);
    if (folder) {
        const count = unreadIn(folder.id);
        document.title = (count ? '(' + count + ') ' : '') + document.title.replace(/^\(\d+\) /, '');
    }
}

/** Team Chat's unread messages anew (after missed events, push.js). */
async function catchUp() {
    if (teamUnread.value === null) {
        return;
    }
    try {
        const rooms = result(await api([['TeamRoom/get', { ids: null, properties: ['unread'] }, 'r']]), 'r').list;
        teamUnread.value = rooms.reduce((sum, room) => sum + room.unread, 0);
    } catch (error) {
        // The next message says.
    }
}

/** The sidebar's data as the page or the API gives it: its counts too, its mailbox open. */
function use(fresh) {
    data.value = fresh;
    counts.value = fresh.counts || {};
    teamUnread.value = fresh.teamUnread;
    muted.value = {};
    if (fresh.open && !openGroups.value.has(fresh.open)) {
        setOpen(fresh.open, true);
    }
    // One mailbox alone: open.
    if (!fresh.all && fresh.mailboxes.length === 1) {
        setOpen(fresh.mailboxes[0].id, true);
    }
}

/** The sidebar's data anew (shown as it was meanwhile). */
function refresh() {
    asked = asked || api([['Sidebar/get', { kind: 'app' }, 's']])
        .then(answers => use({ ...result(answers, 's').sidebar, open: null, current: null }))
        .catch(() => {})
        .finally(() => {
            asked = null;
        });
    return asked;
}

/** The app's sidebar's data, asked for once when there's none yet (Settings loaded first: the inbox's folders known before it opens). */
export function ensure() {
    if (!data.value) {
        refresh();
    }
}

/** The app's sidebar as the browser draws it with its frame (shell.js): as it was, then anew. */
export function AppSidebar() {
    useEffect(() => {
        refresh();
    }, []);
    return html`<${Sidebar} />`;
}

/**
 * The sidebar of the server's page (main.js, on each page): drawn from its data when it has new
 * (a page loaded), with the scroll the page before left. One the browser drew with its frame
 * (shell.js) draws itself.
 */
export function mount() {
    const nav = document.getElementById('app-sidebar');
    const framed = !!(nav && nav.closest('[data-app-frame]'));
    const seeded = nav && !framed && nav.querySelector(':scope > .app-sidebar-data');
    if (host && host !== nav) {
        render(null, host);
        host = null;
    }
    if (seeded) {
        let fresh = null;
        try {
            fresh = JSON.parse(seeded.textContent);
        } catch (error) {
            // Not drawn.
        }
        seeded.remove();
        if (fresh) {
            use(fresh);
            // The page's own row until the router draws one.
            sidebarRow.value = null;
            nav.textContent = '';
            render(html`<${Sidebar} />`, nav);
            host = nav;
        }
    }
    let scroll = null;
    try {
        scroll = JSON.parse(window.sessionStorage.getItem(SCROLL_KEY) || 'null');
        window.sessionStorage.removeItem(SCROLL_KEY);
    } catch (error) {
        scroll = null;
    }
    if (nav && scroll && scroll.kind === sidebarKind(nav)) {
        nav.scrollTop = Number(scroll.top) || 0;
    }
}

export function listen() {
    window.addEventListener('tallport:sidebar-counts', event => {
        counts.value = event.detail || {};
        retitle();
    });
    window.addEventListener('team-chat-unread', event => {
        if (teamUnread.value !== null && typeof event.detail.unread === 'number') {
            teamUnread.value = event.detail.unread;
        }
    });
    window.addEventListener('tallport-mute', event => {
        muted.value = { ...muted.value, [String(event.detail.mailbox_id)]: event.detail.muted };
    });
    window.addEventListener('tallport:catch-up', catchUp);
    // Another page loads: the sidebar's scroll stays.
    window.addEventListener('pagehide', () => {
        const nav = document.getElementById('app-sidebar');
        try {
            window.sessionStorage.setItem(SCROLL_KEY, JSON.stringify({ kind: sidebarKind(nav), top: nav ? nav.scrollTop : 0 }));
        } catch (error) {
            // Not kept.
        }
    });
    // A row chosen in a narrow window (the sidebar over the page): the page.
    document.addEventListener('click', event => {
        const link = event.target.closest && event.target.closest('#app-sidebar a[href]');
        if (link && document.body.classList.contains('app-sidebar-open')) {
            document.body.classList.remove('app-sidebar-open');
            const toggle = document.querySelector('.app-sidebar-toggle');
            toggle && toggle.setAttribute('aria-expanded', 'false');
        }
    });
}
