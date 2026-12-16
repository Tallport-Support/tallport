import { render } from 'preact';
import { html } from 'htm/preact';
import { Confirmer, RemoteDialog, Toaster, confirm, dialog, listen as listenAll, toast } from 'fruitui/preact';
import { appConfig } from './config.js';
import { ShortcutsSheet } from './shortcuts.js';
import { Viewer } from './viewer.js';

/*
 * What shows over the pages, whichever is drawn: the keyboard shortcuts (shortcuts.js), the attachment
 * viewer (viewer.js), and toasts, questions before an action and dialogs (FruitUI's), each from
 * anywhere: the app's modules, and through window.FruitUI its other scripts (tallport.js) and modules'.
 */

/** The outlets in the page, with the toast it opens with ({ message, tone }, or null). */
export function start(opening = null) {
    const words = appConfig().frame.words;
    const host = document.createElement('div');
    document.body.append(host);
    render(html`
        <${ShortcutsSheet} />
        <${Viewer} />
        <${Toaster} message=${opening && opening.message} tone=${opening && opening.tone} />
        <${Confirmer} confirmLabel=${words.ok} cancelLabel=${words.cancel} />
        <${RemoteDialog} closeLabel=${words.close} loadingLabel=${words.loading} errorMessage=${words.failed} retryLabel=${words.retry} />`, host);
    window.FruitUI = { toast, confirm, dialog };
    listenAll();
    // An alert of a module's page (partials/flash_messages), closed with its button.
    document.addEventListener('click', event => {
        const button = event.target.closest && event.target.closest('[data-flash-close]');
        if (button) {
            button.closest('.flash-alert').remove();
        }
    });
}
