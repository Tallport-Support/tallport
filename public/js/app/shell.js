import { render } from 'preact';
import { html } from 'htm/preact';
import { useEffect } from 'preact/hooks';
import { Alert, BackLink, Drilldown, DrilldownColumn, Splitter, Workspace } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { levelsShown, pageHeading } from './router.js';
import { AppSidebar, Raw, ensure } from './sidebar.js';
import { SettingsSidebar, renew } from './settingssidebar.js';

/*
 * The window around the pages the browser draws (layouts/app's, drawn here): the app's workspace
 * (its sidebar, a page's list, toolbar, content and inspector, with their splitters), Settings'
 * drill-down (its sidebar, then a column per level), or the page alone (printed, or embedded in
 * another page). The router draws the one a page needs in place
 * of the window's (current(), draw()), so Settings and the inbox open in place of each other; what
 * it draws in them is the router's (router.js). The columns keep the widths the user gave them.
 */

/** The columns' widths the user set (the splitters' fruit-resize, tallport.js keeps them), as layouts/app gives them. */
function widths() {
    let set = {};
    try {
        set = JSON.parse(decodeURIComponent((document.cookie.match(/(?:^|; )tallport_columns=([^;]*)/) || [])[1] || '{}')) || {};
    } catch (error) {
        set = {};
    }
    return ['--f-sidebar-width', '--f-list-width', '--f-inspector-width']
        .filter(name => Number.isFinite(Number(set[name])))
        .map(name => name + ': ' + Math.max(100, Math.min(1000, Math.round(Number(set[name])))) + 'px')
        .join('; ') || undefined;
}

/** The sidebar over the page in a narrow window, and away again. */
function toggleSidebar(event) {
    event.currentTarget.setAttribute('aria-expanded', String(document.body.classList.toggle('app-sidebar-open')));
}

/** The app's workspace (layouts/app's): what the router draws goes in its regions, the page in its content. */
function AppFrame() {
    const config = appConfig();
    const pixels = config.frame.pixels;
    return html`<${Workspace} frame="fill" class="app-workspace" style=${widths()} aria-label=${config.app_name} data-app-frame="app">
        <header class="f-toolbar app-workspace__brand">
            <button type="button" class="f-button f-button--ghost f-button--icon app-sidebar-toggle" aria-controls="app-sidebar" aria-expanded="false"
                aria-label=${label('toggle_navigation')} onClick=${toggleSidebar}><${Icon} name="menu" /></button>
            <${Raw} as="div" class="app-sidebar__brand-host" html=${config.frame.brand} />
        </header>
        <nav class="f-pane f-pane--column f-pane--scroll f-pane--border-end f-sidebar app-sidebar" id="app-sidebar" aria-label=${label('navigation')}>
            <${AppSidebar} />
        </nav>
        <section id="app-list" class="f-pane f-pane--column f-pane--border-end app-workspace__list app-workspace__pane--full" aria-label=${label('conversations')}></section>
        <main id="app-content" class="f-pane f-pane--column app-workspace__content app-main app-workspace__pane--full">
            <div class="f-pane__scroll" id="app-content-scroll">
                <${Alert} tone="warning" class="app-offline" role="status" hidden=${navigator.onLine}>${label('offline_copy')}<//>
                <div class="content" data-app-routes=""></div>
                <div class="footer" hidden dangerouslySetInnerHTML=${{ __html: config.frame.footer }}></div>
            </div>
        </main>
        <aside id="app-inspector" class="f-pane f-pane--scroll f-pane--border-start app-workspace__inspector" aria-label=${label('details')}></aside>
        <${Splitter} pane="app-sidebar" flexible="app-content" variable="--f-sidebar-width" min=${200} max=${320} reserve=${360} valueText=${pixels}
            aria-label=${label('navigation')} class="app-workspace__splitter" style="--f-splitter-column: 1" />
        <${Splitter} pane="app-list" flexible="app-content" variable="--f-list-width" min=${280} max=${520} reserve=${360} valueText=${pixels}
            aria-label=${label('conversations')} class="app-workspace__splitter app-workspace__splitter--list" style="--f-splitter-column: 2" />
        <${Splitter} pane="app-inspector" flexible="app-content" variable="--f-inspector-width" min=${220} max=${380} reserve=${360} edge="start"
            valueText=${pixels} aria-label=${label('details')} class="app-workspace__splitter app-workspace__splitter--inspector" />
    <//>`;
}

const WIDTHS = { narrow: ' f-page--narrow', wide: ' f-page--wide', medium: '' };

/**
 * A level: its title row (the way back, the title, its actions) above its own scrolling page. Its
 * title is text, or what gives it as it is now (a person's name, changed on their page).
 */
function Level({ level }) {
    const title = typeof level.title === 'function' ? level.title() : level.title;
    return html`<${DrilldownColumn} id=${'level-' + level.key} data-app-level=${level.key} title=${title}
        back=${level.back && html`<${BackLink} href=${level.back.href}>${level.back.text}<//>`} actions=${level.actions}>
        <div class=${'f-page' + (WIDTHS[level.width] ?? ' f-page--narrow')}><div class="f-page__body">${level.content}</div></div>
    <//>`;
}

/** Settings' drill-down (layouts/app's): its sidebar, then the levels the router shows (levelsShown). */
function SettingsFrame() {
    useEffect(() => {
        renew();
        // The inbox's folders, for it to open in place from here.
        ensure();
    }, []);
    return html`<${Workspace} frame="fill" class="app-drilldown" style=${widths()} aria-label=${label('settings')} data-app-frame="settings">
        <h1 class="f-sr-only">${pageHeading.value}</h1>
        <${Drilldown} data-app-routes="">
            <nav class="f-pane--scroll f-sidebar f-drilldown__column app-sidebar app-sidebar--column" id="app-sidebar" aria-label=${label('navigation')}>
                <${SettingsSidebar} column />
            </nav>
            ${levelsShown.value.map(level => html`<${Level} key=${level.key} level=${level} />`)}
        <//>
    <//>`;
}

/** A page alone (a conversation printed), or any page embedded in another (?x_embed=1): the window without the app. */
function BareFrame() {
    return html`<div class="app-bare" data-app-frame="bare"><div class="content" data-app-routes=""></div></div>`;
}

/**
 * The frame the window shows: 'app' (the app's workspace, the browser's or the server's), 'settings'
 * (the browser's drill-down), 'bare', or null (one of the server's the browser doesn't draw in).
 */
export function current() {
    const own = document.querySelector('#app > [data-app-frame]');
    if (own) {
        return own.getAttribute('data-app-frame');
    }
    const frame = document.querySelector('#app > .f-workspace');
    return frame && frame.classList.contains('app-workspace') && !frame.querySelector(':scope > .settings-toolbar') ? 'app' : null;
}

let drawn = false;

/** The frame of a kind ('app' or 'settings') in place of the window's (the server's goes: what was drawn in it, main.js unmounts). */
export function draw(kind) {
    const app = document.getElementById('app');
    if (!drawn) {
        app.replaceChildren();
        drawn = true;
    }
    document.body.classList.remove('app-sidebar-open');
    const Frame = { settings: SettingsFrame, bare: BareFrame }[kind] || AppFrame;
    render(html`<${Frame} />`, app);
}
