import { html } from 'htm/preact';
import { useLayoutEffect, useRef } from 'preact/hooks';
import { appConfig, label } from './config.js';
import { besideSettings } from './mailboxsettings.js';

/*
 * A module's page: the server's, a view of its own (layouts/app, App\Misc\BrowserApp::modulePage()),
 * shown in the app's window as it came: among a mailbox's settings beside the list of its pages, in
 * Settings a level beside its sidebar, else in the app's page pane. From it the app's pages open in
 * place; back to it, it loads again (router.js).
 */

/** The page as it came, where the window shows it. */
function Came({ element }) {
    const host = useRef();
    useLayoutEffect(() => {
        host.current.append(element);
    }, []);
    return html`<div ref=${host}></div>`;
}

/** The module's page the server sent, for the router to show (the kind of window it's in: BrowserApp::window()); null when it's the app's. */
export function modulePage(kind) {
    const element = document.querySelector('[data-app-page]');
    if (!element) {
        return null;
    }
    const given = JSON.parse(element.getAttribute('data-app-page'));
    element.remove();
    const page = { title: given.title, fullTitle: document.title, current: given.current ? [given.current, 'page'] : null };
    const content = html`<${Came} element=${element} />`;
    if (kind === 'settings') {
        const back = { href: appConfig().urls.settings, text: label('settings') };
        return { ...page, levels: [{ key: 'module', title: given.title, width: 'narrow', back, content }] };
    }
    if (kind === 'app' && given.mailbox) {
        return { ...page, ...besideSettings(given.mailbox, given.title, content) };
    }
    return { ...page, main: { key: 'module', content } };
}
