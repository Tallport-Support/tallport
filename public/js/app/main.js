import { render } from 'preact';
import { html } from 'htm/preact';
import * as store from './store.js';
import { current, start, rowIds } from './list.js';
import * as messages from './messages.js';
import * as composer from './composer.js';
import * as navigate from './navigate.js';
import * as uploads from './uploads.js';
import * as newConversation from './new.js';
import * as search from './search.js';
import * as customer from './customer.js';
import * as sidebar from './sidebar.js';
import * as settingsSidebar from './settingssidebar.js';
import * as shell from './shell.js';
import * as teamChat from './teamchat.js';
import * as reports from './reports.js';
import * as system from './system.js';
import * as logs from './logs.js';
import * as modules from './modules.js';
import * as accounts from './accounts.js';
import * as preferences from './preferences.js';
import * as security from './security.js';
import * as router from './router.js';
import { appConfig } from './config.js';
import * as mailboxSettings from './mailboxsettings.js';
import * as mailboxEmail from './mailboxemail.js';
import * as mailboxChannels from './mailboxchannels.js';
import * as mailboxMessages from './mailboxmessages.js';
import * as mailboxAi from './mailboxai.js';
import * as savedReplies from './savedreplies.js';
import * as workflows from './workflows.js';
import * as appSettings from './appsettings.js';
import * as kb from './kb.js';
import * as dashboard from './dashboard.js';
import * as inbox from './inboxpage.js';
import * as push from './push.js';

/*
 * The app the browser runs (App\Misc\BrowserApp): the inbox (a folder's list of conversations and
 * the open conversation beside it, inboxpage.js), Settings, the search, a customer's pages, a new
 * conversation, a team chat and the app's other pages, drawn area by area (router.js) beside the
 * sidebar (sidebar.js, Settings' settingssidebar.js) in the window that fits them (shell.js); and
 * on a module's page (the server's), a mailbox's settings menu.
 */

const parts = new Map();
let started = false;
let aheadTimer = null;

/** The messages of the conversations the user may open next: the next in the list and the top of it. */
function aheadSoon() {
    clearTimeout(aheadTimer);
    aheadTimer = setTimeout(() => {
        const open = current.value ? String(current.value) : null;
        const rows = rowIds().map(String);
        const next = open ? rows[rows.indexOf(open) + 1] : null;
        messages.ahead([next].concat(rows.slice(0, 10)).filter(id => id && id !== open));
    }, 1500);
}

function once() {
    if (started) {
        return;
    }
    started = true;
    store.listen();
    messages.listen();
    start();
    // The browser's copy, read once inbox.js has started (the page loaded): lists it holds whole
    // are then drawn from it.
    if (window.TallportInbox) {
        window.TallportInbox.ready.then(() => store.fromCopy());
    }
    // A message arrived, a translation or summary ready, or events were missed (push.js): the
    // open conversation's messages anew.
    window.addEventListener('tallport:conversation-thread-created', () => {
        if (current.value) {
            messages.refresh(current.value).catch(() => {});
        }
    });
    // Opened (inboxpage.js): the ones after it fetched ahead.
    document.addEventListener('tallport:conversation-opened', aheadSoon);
}

/** A part of a server's page drawn here (a mailbox's settings menu), on each page that has its element. */
function mountPart(selector, component) {
    const host = document.querySelector(selector);
    const was = parts.get(selector);
    if (was && was !== host) {
        render(null, was);
        parts.delete(selector);
    }
    if (!host || host === was) {
        return;
    }
    host.textContent = '';
    render(html`<${component} />`, host);
    parts.set(selector, host);
}

function mountAll() {
    sidebar.mount();
    settingsSidebar.mount();
    mountPart('[data-app-mailbox-menu]', mailboxSettings.SettingsMenu);
}

// The pages drawn here (router.js), by area.
if (appConfig()) {
    accounts.routes();
    preferences.routes();
    security.routes();
    appSettings.routes();
    logs.routes();
    modules.routes();
    system.routes();
    mailboxSettings.routes();
    mailboxEmail.routes();
    mailboxChannels.routes();
    mailboxMessages.routes();
    mailboxAi.routes();
    savedReplies.routes();
    workflows.routes();
    reports.routes();
    kb.routes();
    dashboard.routes();
    search.routes();
    customer.routes();
    newConversation.routes();
    teamChat.routes();
    inbox.routes(once);
}

navigate.listen();
uploads.listen();
sidebar.listen();
router.useFrames(shell);
router.listen();
mountAll();
router.start();
composer.showSentBefore();
push.start();
// A page drawn in place of another: the parts of the one before go.
document.addEventListener('tallport:routed', mountAll);
