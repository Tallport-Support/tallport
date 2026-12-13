import { html } from 'htm/preact';
import { useEffect, useRef } from 'preact/hooks';
import { ItemList, ItemLink, ListHeader, EmptyState, Checkbox } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { ago, dateTitle } from './time.js';
import * as store from './store.js';
import { Badges, RowMenu, Selection, StatusDot, selected } from './list.js';

/*
 * Conversations found (the search page's, js/app/search.js) or a customer's (js/app/customer.js):
 * rows as the folders' lists draw them, each opening its conversation in a new tab, with the rows'
 * menu and, where they can be chosen, the selection bar. Drawn from what the app knows of them
 * (store.js); more as the end comes into view (more).
 */

/** No folder: every badge shows (deleted, a draft, closed, spam). */
const NO_FOLDER = { id: null, type: null, mailboxId: null };

const url = id => appConfig().urls.conversation.replace(':id', encodeURIComponent(id));

function Row({ conversation, snippet, showCustomer, selectable, timeProperty, isSelected }) {
    const mailboxes = store.mailboxes.value;
    const mailbox = mailboxes[conversation.mailboxId];
    // Which mailbox, when there's more than one.
    const marked = Object.keys(mailboxes).length > 1;
    const status = appConfig().statuses[conversation.status];
    const users = store.users.value;
    const assignee = conversation.assigneeId && conversation.assigneeId !== appConfig().user ? users[conversation.assigneeId] : null;
    const meta = [];
    if (conversation.channel || conversation.type === 2) {
        const channel = conversation.channel ? conversation.channelName : label('phone');
        meta.push(html`<span class="conv-channel" title=${channel}><${Icon} name=${conversation.channel ? 'message-square' : 'phone'} /><span class="f-sr-only">${channel}</span></span>`);
    }
    if (assignee) {
        meta.push(html`<span class="conv-owner-name"><${Icon} name="user" /> <span class="conv-owner-name__text">${assignee.name}</span></span>`);
    }
    if (conversation.hasAttachment) {
        meta.push(html`<${Icon} name="paperclip" aria-label=${label('attachments')} role="img" />`);
    }
    if (status && conversation.status !== 1) {
        meta.push(html`<span class="conv-row__status"><${StatusDot} status=${conversation.status} />${status.name}</span>`);
    }
    const subject = conversation.translatedSubject ? html`<span title=${conversation.subject}>${conversation.translatedSubject}</span>` : conversation.subject;
    // The search's excerpt: the server's HTML, the words found in <mark> (App\Search\ConversationSearch::snippet()).
    const preview = snippet ? html`<span class="search-snippet" dangerouslySetInnerHTML=${{ __html: snippet }}></span>` : conversation.listPreview;
    return html`<li class=${'conv-row' + (conversation.status === 1 ? ' conv-active' : '') + (conversation.status === 4 ? ' conv-spam' : '')} data-conversation_id=${conversation.id}>
        ${selectable && html`<${Checkbox} class="conv-checkbox" id=${'cb-' + conversation.id} name=${'cb_' + conversation.id} value=${conversation.id} checked=${isSelected}
            onChange=${event => {
                const on = event.currentTarget.checked;
                selected.value = on ? selected.value.concat([conversation.id]) : selected.value.filter(id => id !== conversation.id);
            }}><span class="f-sr-only">${label('select_conversation')}: ${conversation.subject}</span><//>`}
        <${ItemLink} href=${url(conversation.id)} target="_blank" data-conversation_id=${conversation.id} class="conv-row__link"
            unread=${!conversation.keywords.$seen} unreadLabel=${label('unread')}
            mark=${marked ? ((mailbox && mailbox.accent) || 'blue') : null} markLabel=${marked ? label('mailbox', { name: mailbox ? mailbox.name : '' }) : null}
            title=${showCustomer ? (conversation.customer.name || conversation.customer.email) : subject}
            trailing=${ago(conversation[timeProperty] || conversation.updatedAt)} slots=${{ trailing: { title: dateTitle(conversation) }, meta: { class: 'conv-row__meta' } }}
            subtitle=${html`<${Badges} conversation=${conversation} folder=${NO_FOLDER} /><span class="conv-number">#${conversation.number}</span> ${showCustomer ? subject : ''}`}
            preview=${preview}
            meta=${meta.length ? meta : null} />
    </li>`;
}

/** The next page as the end of the list comes into view. */
function More({ onMore }) {
    const ref = useRef();
    useEffect(() => {
        const observer = new IntersectionObserver(entries => entries.some(entry => entry.isIntersecting) && onMore(), { rootMargin: '400px 0px' });
        observer.observe(ref.current);
        return () => observer.disconnect();
    }, [onMore]);
    return html`<div class="conv-list__more" ref=${ref} aria-hidden="true"></div>`;
}

/**
 * The conversations ({ ids, total, loading }), with their excerpts (snippets: { id: HTML }); the
 * customer's name first (showCustomer) else the subject; dated by timeProperty; chosen with
 * checkboxes (selectable) for the selection bar; the header's tools (header: a Sort By menu).
 */
export function Results({ list, snippets = {}, showCustomer = true, selectable = true, timeProperty = 'lastActivityAt', header = null, onMore }) {
    store.revision.value;
    const rows = list.ids.map(store.conversation).filter(Boolean);
    const chosen = selected.value;
    if (!rows.length) {
        return list.loading
            ? html`<section class="table-conversations conv-list search-list" aria-busy="true" aria-label=${label('conversations')}></section>`
            : html`<${EmptyState} icon=${html`<${Icon} name="inbox" />`}>${label('empty')}<//>`;
    }
    return html`<section class="table-conversations conv-list search-list" aria-label=${label('conversations')} aria-busy=${list.loading ? 'true' : undefined}>
        ${(selectable || header) && html`<${ListHeader} class="conv-list__header" selection=${selectable ? html`<${Selection} folder=${NO_FOLDER} rows=${rows} />` : null}>${header}<//>`}
        <${ItemList} class="conv-list__items" selection=${selectable ? 'multiple' : undefined} aria-label=${label('conversations')}>
            ${rows.map(conversation => html`<${Row} key=${conversation.id} conversation=${conversation} snippet=${snippets[conversation.id]}
                showCustomer=${showCustomer} selectable=${selectable} timeProperty=${timeProperty} isSelected=${chosen.includes(conversation.id)} />`)}
        <//>
        ${list.ids.length < list.total && !list.loading && html`<${More} onMore=${onMore} />`}
        <${RowMenu} />
    </section>`;
}
