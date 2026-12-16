import * as store from './store.js';
import { current, start, rowIds } from './list.js';
import * as messages from './messages.js';
import * as composer from './composer.js';
import * as navigate from './navigate.js';
import * as uploads from './uploads.js';
import * as viewer from './viewer.js';
import * as newConversation from './new.js';
import * as search from './search.js';
import * as customer from './customer.js';
import * as sidebar from './sidebar.js';
import * as settingsSidebar from './settingssidebar.js';
import * as shell from './shell.js';
import * as outlets from './outlets.js';
import { modulePage } from './modulepage.js';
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
import * as shortcuts from './shortcuts.js';

/*
 * The app the browser runs (App\Misc\BrowserApp): the inbox (a folder's list of conversations and
 * the open conversation beside it, inboxpage.js), Settings, the search, a customer's pages, a new
 * conversation, a team chat and the app's other pages, drawn area by area (router.js) beside the
 * sidebar (sidebar.js, Settings' settingssidebar.js) in the window that fits them (shell.js), or a
 * module's page in it (modulepage.js); toasts, questions and dialogs over them (outlets.js).
 */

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
    // Lists the browser's copy holds whole are drawn from it.
    store.copied();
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

// The pages drawn here (router.js), by area.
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

// The window the page loaded has, its sidebar and what the page before said happened.
const loaded = appConfig().window;
if (loaded.sidebar) {
    (loaded.kind === 'settings' ? settingsSidebar : sidebar).seed(loaded.sidebar);
}
outlets.start(router.toastLeft() || loaded.toast);
navigate.listen();
uploads.listen();
viewer.listen();
sidebar.listen();
router.useFrames(shell);
router.listen();
router.start(loaded, modulePage(loaded.kind));
composer.showSentBefore();
shortcuts.listen();
push.start();
// Team Chat's room, for when it's opened (not in a page shown alone).
if (loaded.kind !== 'bare') {
    teamChat.aheadSoon();
}
