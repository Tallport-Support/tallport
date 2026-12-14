import { render } from 'preact';
import { html } from 'htm/preact';
import { signal } from '@preact/signals';
import { appUpdated } from './api.js';
import { appConfig, label } from './config.js';

/*
 * Pages the browser draws itself, area by area: an address an area knows (route()) is drawn beside
 * the settings sidebar, a column per level, as a mailbox's settings page beside the list of its
 * pages, or as a page beside the app's sidebar (a page column, or the search's plain content); its
 * data from the API (the server's page brings only its first data, seed()). From a page drawn here
 * the others of the same place (Settings, a mailbox's settings, or the app's) open in place, Back
 * and Forward too; other pages load as before (Livewire). A page that can't be drawn here (not
 * theirs to see) loads from the server, which says why.
 *
 * Livewire keeps a copy of each page it showed, for Back, under the entry it last made or went
 * back to. Pages open in place only from one drawn here (or from Back and Forward), so whatever
 * Livewire keeps under an address drawn here is a page drawn here, which draws itself anew.
 */

const routes = [];
let seq = 0;
/** The levels drawn ({ key, element }, in order; a page: the one), and where (root()). */
let shown = [];
let shownIn = null;
/** The page drawn or being drawn: its drill-down and address. */
let at = { root: null, address: null };
/** The page as loaded in full, until it's drawn. */
let first = true;
/** A page handed to Livewire (away()), which isn't drawn here. */
let passing = false;

/**
 * An address the app draws (its path, :name for each part, as the app's urls give it) and how:
 * open(params) gives the page, or null to load it from the server: { title, fullTitle (the
 * window's, else the title's), then for Settings current: [the sidebar row's address, 'page' or
 * 'true'] and levels: [{ key, title, width ('narrow', 'medium' or 'wide'), back: { href, text },
 * actions, content }], or for a page (beside a list): pane: { key, title, width, back, navClass,
 * actions, tabs: [{ href, text, current }] with tabsLabel, listFirst (the list shows first in a
 * narrow window), align ('start' or 'center'), content }, or for plain content: main: { key,
 * content } }. params has the address's parts and its query (a name given twice: the last; the
 * whole URL is open's second argument). A page may bring its own nav in place of the way back, title
 * and tabs (nav), and a save bar (footer: it says there are unsaved changes once something in the page
 * changed, until saved()); plain content may have a card beside it (aside: a customer's). A page
 * of the app's may bring the workspace's list (list: { label, toolbar, content }), toolbar
 * (toolbar) and inspector (inspector: { label, toolbar, content }), hide the footer (noFooter; it's
 * hidden beside a list) and name the sidebar's current row (current: [its address, 'page']; none:
 * no row); what's to be done as it's drawn (it is the page now), enter(), and once it shows and has
 * its address, shown(); that it's the page shown already (same: its entry stays). Or it says where to go
 * instead (redirect: an address), or that nothing changes (stay: it said why).
 * where(params), when given, says which addresses of the
 * pattern are drawn here (the others are the server's); place(params) where it's drawn (one of
 * root()'s data-app-routes; none: Settings'), as only a page of the same place opens in place of
 * another.
 */
export function route(pattern, open, where = null, place = null) {
    const keys = [];
    const path = new URL(pattern, window.location.href).pathname
        .replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
        .replace(/:(\w+)/g, (all, key) => {
            keys.push(key);
            return '([^/]+)';
        });
    routes.push({ regex: new RegExp('^' + path + '/?$'), keys, open, where, place });
}

/** The route an address is drawn by, with its params; null when the server draws it. */
export function match(address) {
    const url = new URL(address, window.location.href);
    if (url.origin !== window.location.origin) {
        return null;
    }
    for (const candidate of routes) {
        const found = candidate.regex.exec(url.pathname);
        if (found) {
            const params = Object.fromEntries(url.searchParams);
            candidate.keys.forEach((key, index) => {
                params[key] = decodeURIComponent(found[index + 1]);
            });
            if (candidate.where && !candidate.where(params)) {
                continue;
            }
            return { route: candidate, params, url, place: candidate.place ? candidate.place(params) : '' };
        }
    }
    return null;
}

/**
 * The data the server's page came with (its JSON in selector), else null. Read once and taken out,
 * so a copy Livewire keeps for Back doesn't bring it again as it was.
 */
export function seed(selector) {
    const element = document.querySelector(selector);
    if (!element) {
        return null;
    }
    element.remove();
    try {
        return JSON.parse(element.textContent);
    } catch (error) {
        return null;
    }
}

/** Where pages are drawn (layouts/app): the settings' drill-down, a page column (a mailbox's settings, the app's pages) or plain content (Search). */
function root() {
    return document.querySelector('[data-app-routes]');
}

/** Whether a page (match()) is of the place root() draws: '' Settings', 'mailbox:ID mailbox:slug' a mailbox's settings, and so on. */
function fits(found) {
    const target = root();
    return !!found && !!target && (target.getAttribute('data-app-routes') || '').split(' ').includes(found.place);
}

/** Whether the page is one drawn here. */
function drawn() {
    const target = root();
    return !!target && target === shownIn && shown.length > 0;
}

function toast(message, tone) {
    if (message && window.Tallport && window.Tallport.toast) {
        window.Tallport.toast(message, tone);
    }
}

/** The server's page: by Livewire while it does it, else loaded in full; with replace, in place of this entry. */
function away(address, { replace = false, message = null, tone = 'success' } = {}) {
    if (replace) {
        window.location.replace(address);
        return;
    }
    if (window.Livewire && window.Livewire.navigate) {
        if (message) {
            document.addEventListener('livewire:navigated', () => setTimeout(() => toast(message, tone)), { once: true });
        }
        passing = true;
        window.Livewire.navigate(address);
        passing = false;
        return;
    }
    window.location.href = address;
}

/**
 * Draws an address here: history 'push' (a new entry), 'replace' (this entry's address) or null
 * (Back or Forward: the entry's own). With a message, says what happened once there. One that
 * can't be drawn here is the server's page (with keep, the page stays as it is).
 */
async function draw(address, { history = 'push', message = null, tone = 'success', keep = false } = {}) {
    const mine = ++seq;
    const found = match(address);
    let page = null;
    try {
        // Another place's page (another mailbox's, Settings' from a mailbox): the server's.
        page = fits(found) ? await found.route.open(found.params, found.url) : null;
    } catch (error) {
        page = null;
    }
    if (mine !== seq || !root()) {
        return;
    }
    if (!page) {
        if (!keep) {
            away(address, { replace: history !== 'push', message, tone });
        }
        return;
    }
    if (page.redirect) {
        // Back or Forward to the address: the entry becomes the one it goes to.
        return draw(page.redirect, { history: history || 'replace', message, tone, keep });
    }
    if (page.stay) {
        return;
    }
    if (page.same && history === 'push') {
        history = 'replace';
    }
    if (page.enter) {
        page.enter();
    }
    const url = new URL(address, window.location.href);
    const path = url.pathname + url.search + url.hash;
    if (history === 'push') {
        window.history.pushState({ tallport_route: true }, '', path);
    } else if (history === 'replace') {
        window.history.replaceState({ ...(window.history.state || {}), tallport_route: true }, '', path);
    }
    show(page, found.place);
    toast(message, tone);
    if (page.shown) {
        page.shown();
    }
}

/** Whether go() draws an address in place (from a page drawn here, one of the same place). */
export function inPlace(address) {
    return drawn() && !appUpdated() && fits(match(address));
}

/**
 * Goes to an address: in place from a page drawn here when it's one too, else the server's page.
 * With a message, says what happened (a toast) once there.
 */
export function go(address, { replace = false, message = null, tone = 'success' } = {}) {
    if (inPlace(address)) {
        // To where it is: this entry (as the browser does for a link to its page).
        const here = new URL(address, window.location.href).href === window.location.href;
        return draw(address, { history: replace || here ? 'replace' : 'push', message, tone });
    }
    ++seq;
    away(address, { message, tone });
    return Promise.resolve();
}

/** The server's page, also for an address drawn here (what only it shows changed, such as the layout's). */
export function load(address, { message = null, tone = 'success' } = {}) {
    ++seq;
    away(address, { message, tone });
}

const BACK_ICON = html`<svg class="f-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>`;

/** A level: its title row (the way back, the title, its actions) above its own scrolling page. */
function Level({ level, titleId }) {
    const width = level.width === 'wide' ? ' f-page--wide' : level.width === 'medium' ? '' : ' f-page--narrow';
    return html`<header class="f-drilldown__header">
            ${level.back && html`<a class="f-button f-button--ghost f-back" href=${level.back.href}>${BACK_ICON}<span>${level.back.text}</span></a>`}
            <h2 class="f-drilldown__title" id=${titleId} tabindex="-1">${level.title}</h2>
            ${level.actions && html`<div class="f-drilldown__actions">${level.actions}</div>`}
        </header>
        <div class="f-pane__scroll"><div class=${'f-page' + width}><div class="f-page__body">${level.content}</div></div></div>`;
}

/** Whether something in the page with a save bar changed since it showed or was saved. */
const unsaved = signal(false);

/** The page's changes are saved: its save bar stops saying there are unsaved ones. */
export function saved() {
    unsaved.value = false;
}

const changed = () => {
    unsaved.value = true;
};

/**
 * A page (x-page-nav's markup): its way back, title, actions and tabs (or its own nav) above its
 * content, and its save bar (layouts/app's page_footer).
 */
function Pane({ pane }) {
    return html`${pane.nav ? html`<div class="f-page__nav">${pane.nav}</div>` : html`<${PaneNav} pane=${pane} />`}
        <div class="f-page__body" onInput=${changed} onChange=${changed}><div class="content">${pane.content}</div></div>
        ${pane.footer && html`<footer class="f-page__footer">
            <p class="f-help" role="status">${unsaved.value && html`<span>${label('unsaved_changes')}</span>`}</p>
            ${pane.footer}
        </footer>`}`;
}

function PaneNav({ pane }) {
    return html`<div class="f-page__nav"><div class=${'fruit-ui page-nav' + (pane.navClass ? ' ' + pane.navClass : '')}>
            <div class="page-nav__header">
                ${pane.back && html`<div class="page-nav__back"><a class="f-button f-button--ghost f-back" href=${pane.back.href}>${BACK_ICON}<span>${pane.back.text}</span></a></div>`}
                <div class="page-nav__title"><h1 class="app-pane-title" tabindex="-1">${pane.title}</h1></div>
                ${pane.actions && html`<div class="page-nav__actions">${pane.actions}</div>`}
            </div>
            ${pane.tabs && html`<nav class="f-section-nav" aria-label=${pane.tabsLabel || pane.title}>
                ${pane.tabs.map(tab => html`<a key=${tab.href} href=${tab.href} aria-current=${tab.current ? 'page' : undefined}>${tab.text}</a>`)}
            </nav>`}
        </div></div>`;
}

/**
 * The page's levels after the sidebar's: a level the page had already stays as it is (its state
 * too), the others are drawn anew and what else was there goes (the server's levels, those of a
 * copy Livewire kept).
 */
function showLevels(target, levels) {
    const drop = from => {
        shown.slice(from).forEach(old => {
            render(null, old.element);
            old.element.remove();
        });
        shown = shown.slice(0, from);
    };
    levels.forEach((level, index) => {
        if (shown[index] && shown[index].key !== level.key) {
            drop(index);
        }
        if (!shown[index]) {
            const element = document.createElement('section');
            element.className = 'f-drilldown__column';
            element.id = 'level-' + level.key;
            element.setAttribute('data-app-level', level.key);
            element.setAttribute('aria-labelledby', 'level-' + level.key + '-title');
            target.appendChild(element);
            shown.push({ key: level.key, element });
        }
        render(html`<${Level} level=${level} titleId=${'level-' + level.key + '-title'} />`, shown[index].element);
    });
    drop(levels.length);
    const live = new Set(shown.map(level => level.element));
    target.querySelectorAll(':scope > .f-drilldown__column:not(.f-sidebar)').forEach(element => live.has(element) || element.remove());
}

/**
 * A page beside a list, in place of the one there (the server's, or another drawn here: its state
 * goes); in a narrow window the list or the page shows, as the page says.
 */
function showPane(target, pane) {
    const same = shown.length && shown[0].key === pane.key;
    if (!shown.length) {
        target.textContent = '';
    }
    shown = [{ key: pane.key, element: target }];
    target.classList.remove('f-page--narrow', 'f-page--wide');
    if (pane.width !== 'medium') {
        target.classList.add(pane.width === 'wide' ? 'f-page--wide' : 'f-page--narrow');
    }
    if (!same) {
        saved();
    }
    render(html`<${Pane} key=${pane.key} pane=${pane} />`, target);
    const workspace = target.closest('.app-workspace');
    if (workspace) {
        workspace.classList.toggle('split-view--open', !pane.listFirst);
    }
    if (!same) {
        const scroller = target.closest('.f-pane__scroll');
        if (scroller) {
            scroller.scrollTop = 0;
        }
        // The focus was in the page that went: on to this one's title.
        const title = target.querySelector('.app-pane-title');
        if (title && (!document.activeElement || document.activeElement === document.body)) {
            title.focus({ preventScroll: true });
        }
    }
}

/**
 * Plain content (Search), or content beside its card (aside), in place of the page there (the
 * server's, or another drawn here: its state goes).
 */
function showMain(target, main) {
    const same = shown.length && shown[0].key === main.key;
    if (!shown.length) {
        target.textContent = '';
    }
    shown = [{ key: main.key, element: target }];
    const content = main.aside
        ? html`<div class="sidebar-2col">${main.aside}</div><div class="content-2col">${main.content}</div>`
        : main.content;
    render(html`<${Main} key=${main.key}>${content}<//>`, target);
    if (!same) {
        const scroller = target.closest('.f-pane__scroll');
        if (scroller) {
            scroller.scrollTop = 0;
        }
    }
}

const Main = ({ children }) => children;

/** The kind of root an element is: a page column, content beside its card, or plain content. */
function kindOf(element) {
    return element.classList.contains('f-page') ? 'column' : element.classList.contains('layout-2col') ? 'split' : 'content';
}

/**
 * The root as the page needs it, a page column (f-page), content beside its card (layout-2col) or
 * plain content: the server's or another kind's element replaced by one of the kind, with what was
 * drawn in it.
 */
function shaped(target, kind, align) {
    if (kindOf(target) === kind) {
        return target;
    }
    const element = document.createElement('div');
    if (kind === 'column') {
        element.className = 'f-page app-page' + (align === 'start' ? ' f-page--start' : '');
        element.style.setProperty('--f-page-background', 'var(--f-grouped-background)');
    } else {
        element.className = kind === 'split' ? 'layout-2col' : 'content';
    }
    element.setAttribute('data-app-routes', target.getAttribute('data-app-routes'));
    shown.forEach(old => render(null, old.element));
    shown = [];
    target.replaceWith(element);
    shownIn = element;
    return element;
}

/** Region elements the server drew (their content goes when a page is drawn in them); those drawn in. */
const taken = new WeakSet();
const regions = new Set();

/**
 * A region of the workspace with what the page draws in it (made where it goes when the server's
 * page had none), or gone when the page has nothing for it (with keep, there and empty).
 */
function region(workspace, selector, make, content, key, keep = false) {
    let element = workspace.querySelector(':scope > ' + selector);
    if (!content) {
        if (element) {
            render(null, element);
            regions.delete(element);
            if (keep) {
                element.textContent = '';
            } else {
                element.remove();
            }
        }
        return null;
    }
    if (!element) {
        element = make();
        taken.add(element);
    }
    if (!taken.has(element)) {
        element.textContent = '';
        taken.add(element);
    }
    render(html`<${Main} key=${key}>${content}<//>`, element);
    regions.add(element);
    return element;
}

/**
 * The workspace as an app's page has it (layouts/app): its list (a toolbar and a pane) before it,
 * its toolbar above it, its inspector (a toolbar and a pane) beside it, the footer, and the
 * sidebar's current row. Settings' bar stays.
 */
function showRegions(page) {
    const workspace = document.querySelector('.app-workspace');
    const content = document.getElementById('app-content');
    if (!workspace || !content || workspace.querySelector(':scope > .settings-toolbar')) {
        return;
    }
    const key = (page.pane || page.main).key;
    const make = (tag, className, put) => () => {
        const element = document.createElement(tag);
        element.className = className;
        put(element);
        return element;
    };
    // The list stays (hidden) without one, as its splitter needs it (layouts/app).
    const list = page.list || {};
    const listPane = region(workspace, 'section.app-workspace__list', make('section', 'f-pane f-pane--column f-pane--border-end app-workspace__list', element => {
        element.id = 'app-list';
        content.before(element);
    }), list.content, key, true);
    region(workspace, 'header.app-workspace__list-toolbar', make('header', 'f-toolbar app-workspace__list-toolbar', element => listPane.before(element)),
        list.content && list.toolbar, key);
    if (listPane) {
        listPane.setAttribute('aria-label', list.label);
        listPane.classList.toggle('app-workspace__pane--full', !list.toolbar);
    }
    workspace.toggleAttribute('data-list', !!listPane);
    const toolbar = region(workspace, 'header.app-workspace__toolbar', make('header', 'f-toolbar app-workspace__toolbar', element => content.before(element)), page.toolbar, key);
    content.classList.toggle('app-workspace__pane--full', !toolbar);
    const inspector = page.inspector || {};
    const bar = region(workspace, 'header.app-workspace__inspector-toolbar',
        make('header', 'f-toolbar app-workspace__inspector-toolbar', element => content.after(element)), inspector.content && inspector.toolbar, key);
    // The inspector stays (hidden) without one, as its splitter needs it (layouts/app).
    const pane = region(workspace, 'aside.app-workspace__inspector', make('aside', 'f-pane f-pane--scroll f-pane--border-start app-workspace__inspector', element => {
        element.id = 'app-inspector';
        (bar || content).after(element);
    }), inspector.content, key, true);
    if (pane) {
        pane.setAttribute('aria-label', inspector.label);
    }
    workspace.toggleAttribute('data-inspector', !!pane);
    if (!pane) {
        delete workspace.dataset.view;
    }
    const footer = content.querySelector('.footer');
    if (footer) {
        footer.hidden = !!page.noFooter || !!listPane;
    }
    const current = page.current ? new URL(page.current[0], window.location.href).pathname : null;
    document.querySelectorAll('#app-sidebar a.f-sidebar__item').forEach(link => {
        if (current && new URL(link.href, window.location.href).pathname === current) {
            link.setAttribute('aria-current', page.current[1]);
        } else {
            link.removeAttribute('aria-current');
        }
    });
}

/** The page in its place (levels, a page column or plain content); the title and the sidebar's current row follow. */
function show(page, place) {
    let target = root();
    forget(target);
    if (page.pane) {
        target = shaped(target, 'column', page.pane.align);
        showPane(target, page.pane);
    } else if (page.main) {
        target = shaped(target, page.main.aside ? 'split' : 'content');
        showMain(target, page.main);
    } else {
        showLevels(target, page.levels);
    }
    if (place === 'app') {
        showRegions(page);
    }
    at = { root: target, address: window.location.href };
    document.title = page.fullTitle || page.title + ' - ' + appConfig().app_name;
    const heading = document.querySelector('.app-drilldown > h1');
    if (heading) {
        heading.textContent = page.title;
    }
    if (page.current) {
        target.querySelectorAll('.f-sidebar a.f-sidebar__item[aria-current]').forEach(link => link.removeAttribute('aria-current'));
        const row = [...target.querySelectorAll('.f-sidebar a.f-sidebar__item:not(.app-sidebar__account-card)')]
            .find(link => link.getAttribute('href') === page.current[0]);
        if (row) {
            row.setAttribute('aria-current', page.current[1]);
        }
    }
    document.dispatchEvent(new CustomEvent('tallport:routed'));
}

/** What was drawn in a page Livewire has since replaced (target is the page's root() now), its regions too: unmounted. */
function forget(target) {
    if (shownIn !== target) {
        shown.forEach(old => render(null, old.element));
        shown = [];
        shownIn = target;
        regions.forEach(element => {
            if (!element.isConnected) {
                render(null, element);
                regions.delete(element);
            }
        });
    }
}

/** The page loaded (in full or by Livewire): drawn here when its address is one. */
export function start() {
    const target = root();
    const full = first;
    first = false;
    forget(target);
    if (!target || (target === at.root && window.location.href === at.address) || !fits(match(window.location.href))) {
        return;
    }
    at = { root: target, address: window.location.href };
    // Loaded in full, the page stays as it is when it can't be drawn (rather than load again).
    draw(window.location.href, { history: 'replace', keep: full });
}

export function listen() {
    // A link to a page drawn here, and any link of one: in place (the server's pages by Livewire).
    document.addEventListener('click', event => {
        const link = event.target.closest && event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
            || (link.target && link.target !== '_self') || link.hasAttribute('download')) {
            return;
        }
        const url = new URL(link.href, window.location.href);
        if (url.origin !== window.location.origin || (url.hash && url.pathname === window.location.pathname)) {
            return;
        }
        if (match(url.href) || link.closest('[data-app-level]')) {
            event.preventDefault();
            const dialog = link.closest('dialog[open]');
            if (dialog) {
                dialog.close();
            }
            go(url.href);
        }
    });
    // A form that asks for a page drawn here (the list's search): in place, as its link would be.
    document.addEventListener('submit', event => {
        const form = event.target;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || (form.getAttribute('method') || 'get').toLowerCase() !== 'get'
            || (form.target && form.target !== '_self')) {
            return;
        }
        const url = new URL(form.action, window.location.href);
        if (url.origin !== window.location.origin || !match(url.href)) {
            return;
        }
        event.preventDefault();
        url.search = new URLSearchParams(new FormData(form, event.submitter)).toString();
        go(url.href);
    });
    // Livewire's links and its Back and Forward: drawn here when they can be (from a page drawn
    // here, or any entry's address drawn here).
    document.addEventListener('alpine:navigate', event => {
        const detail = event.detail || {};
        const address = detail.url ? String(detail.url) : null;
        if (passing || !address || appUpdated() || !fits(match(address)) || !(detail.history || drawn())) {
            return;
        }
        event.preventDefault();
        draw(address, { history: detail.history ? null : 'push' });
    });
    // Livewire shows another page: one being drawn isn't any more.
    document.addEventListener('alpine:navigating', () => {
        ++seq;
    });
    // Back and Forward to entries of pages drawn here (Livewire's own are above).
    window.addEventListener('popstate', event => {
        const state = event.state || {};
        if (!state.tallport_route || (state.alpine && state.alpine.snapshotIdx)) {
            return;
        }
        if (root() && !appUpdated()) {
            draw(window.location.href, { history: null });
        } else {
            window.location.reload();
        }
    });
}
