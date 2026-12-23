import { html } from 'htm/preact';
import { useEffect, useState } from 'preact/hooks';
import { Menu, MenuCheckbox, MenuGroup, MenuItem, MenuLink, MenuRadio, MenuSeparator, confirm, toast } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, result } from './api.js';
import * as store from './store.js';
import * as actions from './actions.js';
import { current, inFolder, rowIds, view } from './list.js';
import { detailsOf, ensureDetails, patchDetails } from './details.js';
import { conversationUrl, openConversation, openNext } from './navigate.js';
import { MergeDialog, MoveDialog } from './convdialogs.js';
import { focusComposer } from './composer.js';

/*
 * The open conversation's toolbar: Reply, Note, Delete and Draft with AI, the More menu (Follow,
 * Forward, Merge and Move (js/app/convdialogs.js), Print, manual workflows, Block Visitor, Legal Hold), the assignee and the
 * status, Newer and Older, and the customer inspector's button (narrow windows). What it may offer
 * comes from Details/get (details.js); changes go through Conversation/set (actions.js), shown at once.
 */

// The app's codes (App\Conversation).
const ACTIVE = 1;
const PENDING = 2;
const SPAM = 4;
const PUBLISHED = 2;
const DELETED = 3;
const DRAFT = 1;
/** Before the first details come: what most conversations offer. */
let lastActions = null;

function StatusDot({ status }) {
    const tone = (appConfig().statuses[status] || {}).tone || 'neutral';
    return html`<span class=${'f-badge f-badge--' + tone + ' conv-status-dot'} aria-hidden="true"></span>`;
}

/**
 * After a change: on to the next conversation when it left the folder in view (unless the user
 * stays); rows: the list as it was.
 */
function afterChange(id, changed, rows, { stay = false } = {}) {
    if (!changed.length || stay || appConfig().stay_in_conversation) {
        return;
    }
    const folder = store.folders.value[view.value.folderId];
    const now = store.conversation(id);
    if (current.value === id && folder && now && !inFolder(now, folder)) {
        openNext(id, { rows, activeOnly: true });
    }
}

export function Toolbar() {
    const id = current.value;
    store.revision.value;
    const conversation = id ? store.conversation(String(id)) : null;
    const online = store.online.value;
    useEffect(() => {
        if (conversation) {
            ensureDetails(conversation.id);
        }
    }, [id, conversation?.paneVersion, conversation?.customer?.id, online]);
    // Merge or Move, open for a conversation.
    const [dialog, setDialog] = useState(null);
    if (!conversation || conversation.state === DRAFT) {
        return html`<div id="conv-toolbar" class="conv-toolbar"></div>`;
    }
    const found = detailsOf(conversation.id);
    const details = found && found.details;
    if (details) {
        lastActions = details.actions;
    }
    const allowed = (details && details.actions) || lastActions || { reply: true, note: true, forward: true, delete: appConfig().may_delete, follow: true, print: true };
    const deleted = conversation.state === DELETED;
    const disabled = !online;
    const compose = mode => {
        window.dispatchEvent(new CustomEvent('composer-open', { detail: { mode } }));
        focusComposer();
    };
    const remove = async () => {
        const rows = rowIds();
        const ok = await confirm({ title: label('delete_conversation_confirm'), confirm: label('delete'), tone: 'danger' });
        if (!ok) {
            return;
        }
        if (deleted) {
            // Deleted forever, from the Deleted folder.
            let set;
            try {
                set = result(await api([['Conversation/set', { destroy: [conversation.id] }, 'set']]), 'set');
            } catch (error) {
                toast(label('error'), { tone: 'danger' });
                return;
            }
            const refused = Object.values(set.notDestroyed || {})[0];
            if (refused) {
                toast(refused.description || label('error'), { tone: 'danger' });
                return;
            }
            toast(label('conversation_deleted'), { tone: 'success' });
            window.TallportInbox && window.TallportInbox.changed();
            openNext(conversation.id, { rows });
            store.remove([conversation.id]);
            return;
        }
        const changed = await actions.change({ [conversation.id]: { state: DELETED } }, { message: label('conversation_deleted'), undo: true });
        if (changed.length && current.value === conversation.id) {
            openNext(conversation.id, { rows });
        }
    };
    const setStatus = async status => {
        const rows = rowIds();
        afterChange(conversation.id, await actions.setStatus([conversation.id], status), rows);
    };
    const assign = async userId => {
        const rows = rowIds();
        afterChange(conversation.id, await actions.assign([conversation.id], userId), rows, { stay: userId === store.me() });
    };
    const restore = () => actions.change({ [conversation.id]: { state: PUBLISHED } }, { message: label('conversation_restored') });
    const follow = following => actions.change({ [conversation.id]: { isFollowing: following } }, { message: label(following ? 'following' : 'unfollowed') });
    const setDetails = async (patch, shown, message) => {
        const undo = patchDetails(conversation.id, shown);
        try {
            const set = result(await api([['Details/set', { update: { [conversation.id]: patch } }, 'set']]), 'set');
            const refused = Object.values(set.notUpdated || {})[0];
            if (refused) {
                undo();
                toast(refused.description || label('error'), { tone: 'danger' });
                return;
            }
            toast(message, { tone: 'success' });
        } catch (error) {
            undo();
            toast(label('error'), { tone: 'danger' });
        }
    };
    const runWorkflow = async workflow => {
        const rows = rowIds();
        let ran;
        try {
            ran = result(await api([['Workflow/run', { workflowId: String(workflow.id), conversationId: String(conversation.id) }, 'r']]), 'r');
        } catch (error) {
            toast(error.description || label('error'), { tone: 'danger' });
            return;
        }
        toast(ran.message, { tone: 'success' });
        window.TallportInbox && window.TallportInbox.changed();
        if (!ran.visible) {
            // No longer theirs to see.
            openNext(conversation.id, { rows });
            store.remove([conversation.id]);
            return;
        }
        await store.refresh([conversation.id]);
        ensureDetails(conversation.id, { force: true });
        afterChange(conversation.id, [conversation.id], rows);
    };
    const merged = answer => {
        if (answer.merged) {
            toast(label('conversations_merged'), { tone: 'success' });
            window.TallportInbox && window.TallportInbox.changed();
            store.refresh([conversation.id, ...answer.merged]);
            ensureDetails(conversation.id, { force: true });
        }
        const refused = [...new Set(Object.values(answer.notMerged || {}).map(why => why.description).filter(Boolean))];
        if (refused.length) {
            toast(refused.join(' '), { tone: 'danger' });
        }
    };
    const moved = async answer => {
        const rows = rowIds();
        toast(label('conversation_moved'), { tone: 'success' });
        window.TallportInbox && window.TallportInbox.changed();
        if (!answer.visible) {
            // In a mailbox not theirs.
            openNext(conversation.id, { rows });
            store.remove([conversation.id]);
            return;
        }
        await store.refresh([conversation.id]);
        ensureDetails(conversation.id, { force: true });
        afterChange(conversation.id, [conversation.id], rows);
    };
    const opened = dialog && dialog.id === conversation.id ? dialog.kind : null;
    return html`<div id="conv-toolbar" class="conv-toolbar">
        <div class="conv-actions f-toolbar__group">
            ${allowed.reply && html`<${ToolbarButton} class="conv-reply" icon="reply" title=${label('reply')} disabled=${disabled} onClick=${() => compose('reply')} />`}
            ${allowed.note && html`<${ToolbarButton} class="conv-add-note" icon="square-pen" title=${label('note')} disabled=${disabled} onClick=${() => compose('note')} />`}
            ${allowed.delete && html`<${ToolbarButton} class=${(deleted ? 'conv-delete-forever' : 'conv-delete') + ' conv-action-wide'} icon="trash-2"
                title=${label(deleted ? 'delete_forever' : 'delete')} disabled=${disabled} onClick=${remove} />`}
            ${details && details.aiDrafts && html`<${ToolbarButton} class="ai-draft-action" icon="sparkles" disabled=${disabled}
                title=${details.aiAgentAsking ? label('ai_agent_asking') : label('draft_with_ai')} aria-label=${label('draft_with_ai')}
                aria-disabled=${details.aiAgentAsking ? 'true' : undefined}
                onClick=${() => !details.aiAgentAsking && window.dispatchEvent(new CustomEvent('ai-draft-request'))} />`}
            <${Menu} title=${label('more_actions')} class="conv-action conv-more-actions"
                trigger=${html`<${Icon} name="ellipsis" />`}
                triggerProps=${{ class: 'f-button--ghost f-button--icon', 'aria-label': label('more_actions'), title: label('more_actions'), 'aria-disabled': disabled ? 'true' : undefined }}>
                ${allowed.delete && html`<${MenuItem} class=${(deleted ? 'conv-delete-forever' : 'conv-delete') + ' conv-action-narrow'} onClick=${remove}><${Icon} name="trash-2" /> ${label(deleted ? 'delete_forever' : 'delete')}<//>`}
                ${allowed.follow && (conversation.isFollowing
                    ? html`<${MenuItem} class="conv-follow" data-follow-action="unfollow" onClick=${() => follow(false)}><${Icon} name="bell" /> ${label('unfollow')}<//>`
                    : html`<${MenuItem} class="conv-follow" data-follow-action="follow" onClick=${() => follow(true)}><${Icon} name="bell" /> ${label('follow')}<//>`)}
                ${allowed.forward && html`<${MenuItem} class="conv-forward" onClick=${() => compose('forward')}><${Icon} name="forward" /> ${label('forward')}<//>`}
                ${allowed.merge && html`<${MenuItem} class="conv-merge" onClick=${() => setDialog({ kind: 'merge', id: conversation.id })}><${Icon} name="merge" /> ${label('merge')}<//>`}
                ${allowed.move && html`<${MenuItem} class="conv-move" onClick=${() => setDialog({ kind: 'move', id: conversation.id })}><${Icon} name="arrow-right-from-line" /> ${label('move')}<//>`}
                ${allowed.print && html`<${MenuLink} href=${conversationUrl(conversation) + '?print=1'} target="_blank"><${Icon} name="printer" /> ${label('print')}<//>`}
                ${details && details.workflows.length > 0 && [
                    html`<${MenuSeparator} />`,
                    html`<${MenuGroup} label=${label('run_workflow')}>
                        ${details.workflows.map(workflow => html`<${MenuItem} class="workflow-run" data-workflow-id=${workflow.id} onClick=${() => runWorkflow(workflow)}>
                            <${Icon} name="shuffle" /> ${workflow.name}<//>`)}
                    <//>`,
                ]}
                ${details && details.visitor && [
                    html`<${MenuSeparator} />`,
                    html`<${MenuCheckbox} checked=${details.visitor.isBlocked} onClick=${() => setDetails({ 'visitor/isBlocked': !details.visitor.isBlocked },
                        { visitor: { ...details.visitor, isBlocked: !details.visitor.isBlocked } }, label(details.visitor.isBlocked ? 'visitor_unblocked' : 'visitor_blocked'))}>${label('block_visitor')}<//>`,
                ]}
                ${details && details.isOnLegalHold !== null && [
                    // Retention (Settings » Retention) never deletes a conversation on legal hold.
                    html`<${MenuSeparator} />`,
                    html`<${MenuCheckbox} checked=${details.isOnLegalHold} onClick=${() => setDetails({ isOnLegalHold: !details.isOnLegalHold },
                        { isOnLegalHold: !details.isOnLegalHold }, label(details.isOnLegalHold ? 'legal_hold_lifted' : 'legal_hold_on'))}>${label('legal_hold')}<//>`,
                ]}
            <//>
        </div>
        <span class="f-toolbar__spacer"></span>
        <ul class="conv-info">
            ${!deleted && html`<li><${Assignee} conversation=${conversation} disabled=${disabled} onAssign=${assign} /></li>`}
            <li><${Status} conversation=${conversation} details=${details} disabled=${disabled} onStatus=${setStatus} onRestore=${restore} /></li>
            <li class="conv-next-prev"><${Neighbours} conversation=${conversation} /></li>
            <li class="conv-customer-toggle"><${InspectorToggle} /></li>
        </ul>
        ${opened === 'merge' && html`<${MergeDialog} conversation=${conversation} close=${() => setDialog(null)} done=${merged} />`}
        ${opened === 'move' && html`<${MoveDialog} conversation=${conversation} close=${() => setDialog(null)} done=${moved} />`}
    </div>`;
}

function ToolbarButton({ icon, title, class: extra, ...rest }) {
    return html`<button type="button" class=${'f-button f-button--ghost f-button--icon conv-action ' + extra} title=${title} aria-label=${title} ...${rest}>
        <${Icon} name=${icon} />
    </button>`;
}

/** Anyone, Me, then whom else its mailbox's conversations can be assigned to. */
function Assignee({ conversation, disabled, onAssign }) {
    const me = store.me();
    const users = store.users.value;
    const mailbox = store.mailboxes.value[conversation.mailboxId];
    const others = ((mailbox && mailbox.assignableUserIds) || []).filter(userId => userId !== me && users[userId]);
    const name = !conversation.assigneeId ? label('anyone') : (conversation.assigneeId === me ? label('me') : (users[conversation.assigneeId] || {}).name || '');
    const item = (userId, text) => html`<${MenuItem} data-user_id=${userId || '-1'} class=${conversation.assigneeId === userId ? 'active' : ''}
        aria-current=${conversation.assigneeId === userId ? 'true' : undefined} onClick=${() => conversation.assigneeId !== userId && onAssign(userId)}>${text}<//>`;
    return html`<${Menu} title=${label('assignee')} id="conv-assignee" class="conv-user"
        trigger=${html`<${Icon} name="user" /> <span class="conv-info-val"><span>${name}</span></span>`}
        triggerProps=${{ class: 'f-button--small', title: label('assignee') + ': ' + name, 'aria-disabled': disabled ? 'true' : undefined }}>
        ${item(null, label('anyone'))}
        ${item(me, label('me'))}
        ${others.map(userId => item(userId, users[userId].name))}
    <//>`;
}

/** The statuses (not Active or Pending in a chat that can't be answered); Not Spam for spam; Restore when deleted. */
function Status({ conversation, details, disabled, onStatus, onRestore }) {
    const statuses = appConfig().statuses;
    if (conversation.state === DELETED) {
        return html`<${Menu} title=${label('status')} id="conv-status" class="conv-status"
            trigger=${html`<${Icon} name="trash-2" /> <span class="conv-info-val"><span>${label('deleted')}</span></span>`}
            triggerProps=${{ class: 'f-button--small', 'aria-disabled': disabled ? 'true' : undefined }}>
            <${MenuItem} class="conv-restore-trigger" onClick=${onRestore}>${label('restore')}<//>
        <//>`;
    }
    const name = (statuses[conversation.status] || {}).name || '';
    const unavailable = details && details.chatUnavailable;
    return html`<${Menu} title=${label('status')} id="conv-status" class="conv-status"
        trigger=${html`<${StatusDot} status=${conversation.status} /> <span class="conv-info-val"><span>${name}</span></span>`}
        triggerProps=${{ class: 'f-button--small', title: label('status') + ': ' + name, 'aria-label': label('status') + ': ' + name, 'aria-disabled': disabled ? 'true' : undefined }}>
        ${conversation.status === SPAM
            ? html`<${MenuItem} data-status="not_spam" onClick=${() => onStatus((details && details.unspamStatus) || ACTIVE)}>${label('not_spam')}<//>`
            : Object.keys(statuses).map(Number).filter(status => !(unavailable && (status === ACTIVE || status === PENDING))).map(status => html`<${MenuRadio}
                checked=${conversation.status === status} data-status=${status} onClick=${() => conversation.status !== status && onStatus(status)}>
                <${StatusDot} status=${status} /> ${statuses[status].name}<//>`)}
    <//>`;
}

/** Newer and Older: the conversations above and below it in the list (disabled at its ends). */
function Neighbours({ conversation }) {
    const rows = rowIds();
    const at = rows.indexOf(conversation.id);
    const folder = view.value.folderId ? store.folders.value[view.value.folderId] : null;
    const link = (step, icon, title) => {
        const id = at >= 0 ? rows[at + step] : null;
        const other = id ? store.conversation(id) : null;
        return html`<a href=${other ? conversationUrl(other) : (folder ? folder.url : '#')} class="f-button f-button--ghost f-button--icon" title=${title}
            aria-label=${title} aria-disabled=${other ? undefined : 'true'}
            onClick=${event => {
                if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                event.preventDefault();
                if (other) {
                    openConversation(other.id, { folderId: view.value.folderId });
                }
            }}><${Icon} name=${icon} /></a>`;
    };
    return [link(-1, 'chevron-up', label('newer')), link(1, 'chevron-down', label('older'))];
}

/** The customer inspector, in a narrow window (in a wide one it's always beside). */
function InspectorToggle() {
    const [open, setOpen] = useState(false);
    return html`<button type="button" class="f-button f-button--ghost f-button--icon app-inspector-toggle" aria-expanded=${open ? 'true' : 'false'}
        aria-controls="app-inspector" aria-label=${label('customer')} title=${label('customer')}
        onClick=${event => {
            const workspace = event.currentTarget.closest('.app-workspace');
            workspace.dataset.view = workspace.dataset.view === 'inspector' ? '' : 'inspector';
            setOpen(workspace.dataset.view === 'inspector');
        }}><${Icon} name="circle-user" /></button>`;
}
