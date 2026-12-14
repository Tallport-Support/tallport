import { render } from 'preact';
import { html } from 'htm/preact';
import * as store from './store.js';
import { List, view, current, refreshSoon, seedList, start, rowIds } from './list.js';
import { Pane } from './pane.js';
import { Toolbar } from './toolbar.js';
import { Inspector } from './inspector.js';
import { ListToolbar, setMuted } from './listbar.js';
import * as messages from './messages.js';
import * as composer from './composer.js';
import * as details from './details.js';
import * as navigate from './navigate.js';
import * as uploads from './uploads.js';
import { NewConversation, NewCustomer } from './new.js';
import { Search } from './search.js';
import { CustomerCard, CustomerFooter, CustomerPage, CustomerTabs, seedCustomerPage } from './customer.js';
import { Notifications } from './notifications.js';
import { TeamDetails, TeamRoom, TeamToolbar } from './teamchat.js';
import { Report } from './reports.js';
import { SystemStatus } from './system.js';
import { Log } from './logs.js';
import { ModuleDetails, ModuleList } from './modules.js';
import { NewUser, Profile, UserDetails, UserList, UserPermissions } from './accounts.js';
import { ChangePassword, NotificationSettings, Preferences } from './preferences.js';
import { ApiKeys, Security } from './security.js';
import { MailboxGeneral, MailboxList, MailboxPermissions, NewMailbox, SettingsMenu } from './mailboxsettings.js';
import { MailboxEmail } from './mailboxemail.js';
import { MailboxMatrix, MailboxNostr, MailboxTelegram, MailboxWebChat } from './mailboxchannels.js';
import { MailboxAutoReply, MailboxGreeting } from './mailboxmessages.js';
import { MailboxAi, MailboxDocumentation } from './mailboxai.js';
import { MailboxSavedReplies, MailboxSavedReply } from './savedreplies.js';
import { WorkflowForm, WorkflowList } from './workflows.js';
import { AppSettings } from './appsettings.js';
import { WebhookLevel } from './apisettings.js';
import { KnowledgeBase } from './kb.js';

/*
 * The app the browser runs (App\Misc\BrowserApp): on the mailbox and conversation pages, a folder's
 * list of conversations (conversations/partials/app_list) with its toolbar, and the open
 * conversation beside it with its toolbar and customer; others open in place (navigate.js). And a
 * new conversation (new.js), the search page (search.js), a customer's pages (customer.js) and a
 * team chat (teamchat.js).
 */

let mounted = null;
let paneMounted = null;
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
    const livewire = () => {
        // Changed elsewhere (a Livewire list of search results): those conversations anew.
        window.Livewire.on('conversation-changed', event => {
            const data = Array.isArray(event) ? event[0] : event;
            store.refresh(((data && data.ids) || []).map(String));
        });
        // New messages (realtime.js).
        window.Livewire.on('conversations-changed', refreshSoon);
        // A message arrived, a translation or summary ready (realtime.js): the open conversation's messages anew.
        window.Livewire.on('conversation-thread-created', () => {
            if (current.value) {
                messages.refresh(current.value).catch(() => {});
            }
        });
    };
    // Opened in place (navigate.js): the ones after it fetched ahead.
    document.addEventListener('tallport:conversation-opened', aheadSoon);
    if (window.Livewire) {
        livewire();
    } else {
        document.addEventListener('livewire:init', livewire, { once: true });
    }
}

/** The list on this page (each page wire:navigate shows has its own). */
function mount() {
    const host = document.querySelector('[data-app-list]');
    if (mounted && mounted !== host) {
        render(null, mounted);
        mounted = null;
    }
    if (!host || host === mounted) {
        return;
    }
    once();
    const data = document.querySelector('.app-list-data');
    let responses = [];
    try {
        responses = data ? JSON.parse(data.textContent) : [];
    } catch (error) {
        // The list comes from the copy or the API.
    }
    const query = store.seed(responses);
    seedList(host.dataset.folderId, query);
    view.value = { folderId: String(host.dataset.folderId), filter: view.value.folderId === String(host.dataset.folderId) ? view.value.filter : { unread: false, status: null, assigneeId: null } };
    // The conversation beside it: the page's (kept current by conversations.js, also in a page
    // Livewire restores on Back), else the one it was rendered with.
    current.value = document.body.getAttribute('data-conversation_id') || host.dataset.currentId || null;
    // A page restored from Livewire's history: drawn anew.
    host.textContent = '';
    render(html`<${List} />`, host);
    mounted = host;
}

/** The open conversation on this page, from the page's answers (BrowserApp::paneData()) at once. */
function mountPane() {
    const host = document.querySelector('[data-app-pane]');
    if (paneMounted && paneMounted !== host) {
        render(null, paneMounted);
        paneMounted = null;
    }
    if (!host || host === paneMounted) {
        return;
    }
    once();
    const data = document.querySelector('.app-pane-data');
    try {
        const responses = data ? JSON.parse(data.textContent) : [];
        messages.seed(responses);
        composer.seed(responses);
        details.seed(responses);
    } catch (error) {
        // The messages come from the copy or the API.
    }
    // Without a list (a narrow window), the page's conversation.
    if (!mounted) {
        current.value = document.body.getAttribute('data-conversation_id') || null;
    }
    host.textContent = '';
    render(html`<${Pane} />`, host);
    paneMounted = host;
    aheadSoon();
}

/**
 * A part of the page drawn here (the toolbars and the customer, a new conversation), on each page
 * that has its element; with start, the app's lists and conversations kept current too.
 */
function mountPart(selector, component, start = true) {
    const host = document.querySelector(selector);
    const was = parts.get(selector);
    if (was && was !== host) {
        render(null, was);
        parts.delete(selector);
    }
    if (!host || host === was) {
        return;
    }
    if (start) {
        once();
    }
    host.textContent = '';
    render(html`<${component} />`, host);
    parts.set(selector, host);
}

/** The page's other scripts (realtime.js) reach the app here. */
window.TallportApp = {
    /** Conversations fetched anew (changed elsewhere). */
    refresh: ids => store.refresh(ids.map(String)),
    /** A mailbox's notifications muted or not (the sidebar's menu): whether it's done. */
    mute: setMuted,
};

function mountAll() {
    mount();
    mountPane();
    mountPart('[data-app-list-toolbar]', ListToolbar);
    mountPart('[data-app-toolbar]', Toolbar);
    mountPart('[data-app-inspector]', Inspector);
    mountPart('[data-app-new]', NewConversation, false);
    mountPart('[data-app-new-customer]', NewCustomer, false);
    mountPart('[data-app-search]', Search, false);
    if (document.querySelector('.app-customer-data')) {
        seedCustomerPage();
    }
    mountPart('[data-app-customer-tabs]', CustomerTabs, false);
    mountPart('[data-app-customer-card]', CustomerCard, false);
    mountPart('[data-app-customer]', CustomerPage, false);
    mountPart('[data-app-customer-footer]', CustomerFooter, false);
    mountPart('[data-app-notifications]', Notifications, false);
    mountPart('[data-app-team-toolbar]', TeamToolbar, false);
    mountPart('[data-app-team-room]', TeamRoom, false);
    mountPart('[data-app-team-details]', TeamDetails, false);
    mountPart('[data-app-report]', Report, false);
    mountPart('[data-app-system-status]', SystemStatus, false);
    mountPart('[data-app-log]', Log, false);
    mountPart('[data-app-modules]', ModuleList, false);
    mountPart('[data-app-module]', ModuleDetails, false);
    mountPart('[data-app-users]', UserList, false);
    mountPart('[data-app-user]', UserDetails, false);
    mountPart('[data-app-user-permissions]', UserPermissions, false);
    mountPart('[data-app-user-create]', NewUser, false);
    mountPart('[data-app-profile]', Profile, false);
    mountPart('[data-app-preferences]', Preferences, false);
    mountPart('[data-app-notification-settings]', NotificationSettings, false);
    mountPart('[data-app-password]', ChangePassword, false);
    mountPart('[data-app-security]', Security, false);
    mountPart('[data-app-api-keys]', ApiKeys, false);
    mountPart('[data-app-mailboxes]', MailboxList, false);
    mountPart('[data-app-mailbox-new]', NewMailbox, false);
    mountPart('[data-app-mailbox-menu]', SettingsMenu, false);
    mountPart('[data-app-mailbox-general]', MailboxGeneral, false);
    mountPart('[data-app-mailbox-permissions]', MailboxPermissions, false);
    mountPart('[data-app-mailbox-email]', MailboxEmail, false);
    mountPart('[data-app-mailbox-web-chat]', MailboxWebChat, false);
    mountPart('[data-app-mailbox-telegram]', MailboxTelegram, false);
    mountPart('[data-app-mailbox-matrix]', MailboxMatrix, false);
    mountPart('[data-app-mailbox-nostr]', MailboxNostr, false);
    mountPart('[data-app-mailbox-greeting]', MailboxGreeting, false);
    mountPart('[data-app-mailbox-auto-reply]', MailboxAutoReply, false);
    mountPart('[data-app-mailbox-ai]', MailboxAi, false);
    mountPart('[data-app-mailbox-documentation]', MailboxDocumentation, false);
    mountPart('[data-app-saved-replies]', MailboxSavedReplies, false);
    mountPart('[data-app-saved-reply]', MailboxSavedReply, false);
    mountPart('[data-app-workflows]', WorkflowList, false);
    mountPart('[data-app-workflow]', WorkflowForm, false);
    mountPart('[data-app-settings]', AppSettings, false);
    mountPart('[data-app-webhook]', WebhookLevel, false);
    mountPart('[data-app-kb]', KnowledgeBase, false);
}

// On every page: one opened later with wire:navigate may have the app.
navigate.listen();
uploads.listen();
mountAll();
document.addEventListener('livewire:navigated', mountAll);
