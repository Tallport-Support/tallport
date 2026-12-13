import { html } from 'htm/preact';
import { Button, Menu, MenuCheckbox, MenuLink, confirm } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, choice, label } from './config.js';
import * as store from './store.js';
import { view } from './list.js';
import { api, result } from './api.js';
import { navigate } from './mailboxsettings.js';

/*
 * The list pane's toolbar: the folder, its mailbox and how many conversations it holds; Empty Trash
 * or Delete All in Deleted and Spam; New Conversation; and, in one of a mailbox's folders, the
 * mailbox's commands (its settings, the user's notifications for it). It follows the folder in view.
 */

const urls = () => appConfig().urls;

export function ListToolbar() {
    const folderId = view.value.folderId;
    const folder = folderId ? store.folders.value[folderId] : null;
    if (!folder) {
        return null;
    }
    const kinds = appConfig().folder_types;
    const mailbox = folder.mailboxId ? store.mailboxes.value[folder.mailboxId] : null;
    const mailboxName = mailbox ? mailbox.name : label('all_mailboxes');
    // In the mailbox in view; from All Mailboxes, the one used last (App\Misc\Sidebar).
    const newMailboxId = mailbox ? mailbox.id : appConfig().new_conversation_mailbox_id;
    const total = folder.totalConversations;
    const emptying = (folder.type === kinds.deleted || folder.type === kinds.spam) && total > 0;
    return html`
        <div class="app-list-title">
            <h1>${folder.name}</h1>
            <p>${mailbox && mailbox.isMuted && html`<${Icon} name="bell-off" class="f-icon mailbox-mute-icon" data-muted-mailbox=${mailbox.id} />`}${mailbox && mailbox.isMuted ? ' ' : ''}${mailboxName}${total !== null && total !== undefined ? ' · ' + choice('count', total) : ''}</p>
        </div>
        <span class="f-toolbar__spacer"></span>
        ${emptying && html`<${Button} variant="danger" size="small" class="mailbox-empty-folder" onClick=${event => emptyFolder(event.currentTarget, folder)}>${label(folder.type === kinds.deleted ? 'empty_trash' : 'delete_all')}<//>`}
        ${newMailboxId && html`<a href=${urls().new_conversation.replace(':mailbox', newMailboxId)} class="f-button f-button--ghost f-button--icon new-conversation-link"
            aria-label=${label('new_conversation')} title=${label('new_conversation')}><${Icon} name="square-pen" /></a>`}
        ${mailbox && html`<${Menu} title=${mailbox.name} class="app-list-mailbox-menu"
            trigger=${html`<${Icon} name="ellipsis" />`}
            triggerProps=${{ class: 'f-button--ghost f-button--icon', 'aria-label': label('more_for', { name: mailbox.name }), title: label('more') }}>
            ${mailbox.maySeeSettings && html`<${MenuLink} wire:navigate="" href=${urls().mailbox_settings.replace(':id', mailbox.id)}>${label('mailbox_settings')}<//>`}
            <${MenuCheckbox} checked=${!!mailbox.isMuted} onClick=${event => mute(event.currentTarget, mailbox)}>${label('mute_notifications')}<//>
        <//>`}`;
}

/**
 * Empty Trash or Delete All, once confirmed (Folder/empty): the folder's list again, without them
 * (not the page as it is: one of them may be open).
 */
async function emptyFolder(button, folder) {
    const ok = await confirm({ title: label('delete_confirm'), confirm: label('delete'), tone: 'danger' });
    if (!ok) {
        return;
    }
    window.Tallport.busy(button, true);
    try {
        result(await api([['Folder/empty', { id: String(folder.id) }, 'e']]), 'e');
    } catch (error) {
        window.Tallport.busy(button, false);
        window.Tallport.toast(error.description || label('error'), 'danger');
        return;
    }
    navigate(folder.url, label('deleted_toast'));
}

/**
 * The user's notifications for a mailbox muted or not (Mailbox/set): its bells and sidebar row
 * follow (tallport-mute). Also the sidebar's (js/mailboxes.js, through window.TallportApp).
 */
export async function setMuted(mailboxId, muted) {
    try {
        const answer = result(await api([['Mailbox/set', { update: { [String(mailboxId)]: { isMuted: muted } } }, 'm']]), 'm');
        if (answer.notUpdated) {
            throw new Error();
        }
    } catch (error) {
        window.Tallport.toast(label('error'), 'danger');
        return false;
    }
    // (The app's mailboxes follow it too: store.js.)
    window.dispatchEvent(new CustomEvent('tallport-mute', { detail: { mailbox_id: Number(mailboxId), muted } }));
    return true;
}

async function mute(button, mailbox) {
    window.Tallport.busy(button, true);
    await setMuted(mailbox.id, !mailbox.isMuted);
    window.Tallport.busy(button, false);
}
