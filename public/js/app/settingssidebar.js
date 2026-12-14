import { render } from 'preact';
import { html } from 'htm/preact';
import { useEffect, useLayoutEffect, useRef } from 'preact/hooks';
import { signal, computed } from '@preact/signals';
import { Avatar, BackLink, Search } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, result } from './api.js';
import { sidebarRow } from './router.js';
import { Raw, SidebarFooter } from './sidebar.js';

/*
 * Settings' sidebar (BrowserApp::settingsSidebarData()): the user's account and its pages, the app's
 * settings and Manage, with what modules add, and Settings' search, which finds pages by their names
 * and what's on them (each row's search words); Return opens the first found. At its foot the
 * notifications and the account menu, as beside the inbox. As the server's page brought it (mount()),
 * else asked for (Sidebar/get); its current row the router's, else the page's.
 */

const data = signal(null);
const query = signal('');
let host = null;
let asked = null;
/** Whether the data is the server's page's, just brought (not asked for again when the browser draws the sidebar at once). */
let fresh = false;

const pathOf = url => new URL(url, window.location.href).pathname;

/** The row of the page shown: the router's, else the server's page's ({ path, kind }). */
const currentRow = computed(() => {
    if (sidebarRow.value) {
        return sidebarRow.value;
    }
    const seeded = data.value && data.value.current;
    return seeded ? { path: pathOf(seeded[0]), kind: seeded[1] } : null;
});

/** The sidebar's data anew (shown as it was meanwhile). */
function refresh() {
    asked = asked || api([['Sidebar/get', { kind: 'settings' }, 's']])
        .then(answers => {
            data.value = { ...result(answers, 's').sidebar, current: null };
        })
        .catch(() => {})
        .finally(() => {
            asked = null;
        });
    return asked;
}

function Row({ row }) {
    const current = currentRow.value;
    return html`<a href=${row.url} class="f-sidebar__item" data-search=${row.search} aria-label=${row.label}
        aria-current=${current && current.path === pathOf(row.url) ? current.kind : undefined}>
        <${Icon} name=${row.icon} /><span class="f-sidebar__identity">${row.text}</span>
        ${row.badge && html`<span class="f-badge f-badge--warning">${row.badge}</span>`}
    </a>`;
}

function rows(list) {
    return list.map((row, index) => (row.html !== undefined
        ? html`<${Raw} key=${'html' + index} as="ul" class="app-sidebar__module-items" html=${row.html} />`
        : html`<${Row} key=${row.url} row=${row} />`));
}

/**
 * What the words typed find: the rows whose names, or what's on their pages (data-search), have
 * every word; modules' rows, their groups and the headings only with something found in them.
 */
function filter(nav, text) {
    const terms = text.toLowerCase().trim().split(/\s+/).filter(Boolean);
    let found = 0;
    nav.querySelectorAll('a.f-sidebar__item').forEach(item => {
        const words = ((item.getAttribute('data-search') || '') + ' ' + item.textContent).toLowerCase();
        item.hidden = !terms.every(term => words.includes(term));
        found += item.hidden ? 0 : 1;
    });
    nav.querySelectorAll('.app-sidebar__module-items > li').forEach(group => {
        group.hidden = !group.querySelector('a.f-sidebar__item:not([hidden])');
    });
    nav.querySelectorAll('.f-sidebar__heading').forEach(heading => {
        let visible = false;
        for (let next = heading.nextElementSibling; next && !next.classList.contains('f-sidebar__heading'); next = next.nextElementSibling) {
            if (next.matches('a.f-sidebar__item:not([hidden])') || next.querySelector('a.f-sidebar__item:not([hidden])')) {
                visible = true;
                break;
            }
        }
        heading.hidden = !visible;
    });
    const none = nav.querySelector('.app-sidebar__no-results');
    if (none) {
        none.hidden = found > 0 || !terms.length;
    }
}

/**
 * Settings' sidebar, its rows straight in its nav (FruitUI's sidebar); as the first level of
 * Settings' drill-down (column), the brand and the way back to the inbox at its top.
 */
export function SettingsSidebar({ column = false }) {
    const marker = useRef();
    const seeded = data.value;
    useEffect(() => {
        if (!seeded) {
            refresh();
        }
    }, []);
    // The rows the words typed find (some are modules', drawn by them), anew as the rows change.
    useLayoutEffect(() => {
        const nav = marker.current && marker.current.closest('nav');
        if (nav) {
            filter(nav, query.value);
        }
    }, [seeded, query.value]);
    const config = appConfig();
    const open = event => {
        if (event.key !== 'Enter') {
            return;
        }
        const first = event.currentTarget.closest('nav').querySelector('a.f-sidebar__item:not([hidden])');
        if (first) {
            event.preventDefault();
            first.click();
        }
    };
    const account = seeded && seeded.account;
    return html`
        ${column && html`<div class="app-sidebar__brand-row">
            <${Raw} as="div" class="app-sidebar__brand-host" html=${config.frame.brand} />
            <${BackLink} href=${config.urls.start} class="app-sidebar__back">${label('inbox_back')}<//>
        </div>`}
        <div class="f-sidebar__header app-sidebar__header" role="search" ref=${marker}>
            <${Search} name="settings_q" id="settings-search" class="app-settings-search" label=${label('search_settings')}
                placeholder=${label('search_settings')} value=${query.value} onInput=${event => { query.value = event.currentTarget.value; }}
                onKeyDown=${open} />
        </div>
        ${account && html`<a href=${account.url} class="f-sidebar__item app-sidebar__account-card" data-search=${account.search}>
            ${account.photo ? html`<${Avatar} src=${account.photo} class="app-sidebar__account-photo" />` : html`<${Avatar} class="app-sidebar__account-photo">${account.initials}<//>`}
            <span class="f-sidebar__identity"><strong>${account.name}</strong><small>${account.email}</small></span>
        </a>`}
        ${seeded && seeded.groups.map((group, index) => (group.heading === null
            ? html`<div key=${index} class="app-sidebar__account-pages" role="group" aria-label=${group.label}>${rows(group.rows)}</div>`
            : [html`<p key=${'h' + index} class="f-sidebar__heading">${group.heading}</p>`, ...rows(group.rows)]))}
        <p class="app-sidebar__no-results f-help" hidden>${label('no_settings_found')}</p>
        <div class="f-sidebar__footer app-sidebar__footer"><${SidebarFooter} /></div>`;
}

/** The server's page's Settings sidebar, drawn in its nav from what it brought; again the next time one comes. */
export function mount() {
    const nav = document.getElementById('app-sidebar');
    const seed = nav && nav.querySelector(':scope > .app-settings-sidebar-data');
    if (host && host !== nav) {
        render(null, host);
        host = null;
    }
    if (!seed) {
        return;
    }
    try {
        data.value = JSON.parse(seed.textContent);
    } catch (error) {
        // Asked for.
    }
    seed.remove();
    fresh = true;
    query.value = '';
    nav.textContent = '';
    render(html`<${SettingsSidebar} column=${nav.classList.contains('app-sidebar--column')} />`, nav);
    host = nav;
}

/** Settings' sidebar as the browser draws it again (shell.js): shown as it was, its data asked for anew. */
export function renew() {
    query.value = '';
    if (fresh) {
        fresh = false;
    } else if (data.value) {
        refresh();
    }
}
