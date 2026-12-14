import { html } from 'htm/preact';
import { Badge, Card, EmptyState } from 'fruitui/preact';
import { addLabels, appConfig, label } from './config.js';
import { api, byId, result } from './api.js';
import { Icon } from './icons.js';
import { route, seed } from './router.js';
import { Raw } from './sidebar.js';

/*
 * The dashboard (Dashboard/get): a card per mailbox with how many are waiting in its main folders
 * and since when, the way into it, a new conversation and its settings; one not ready yet says so,
 * with the way to set it up. Modules add to it (their hooks' HTML). Drawn by the router in place of
 * the app's other pages; the app's start is All Mailboxes where there is one (the dashboard stays
 * at ?dashboard=1, as the brand opens it).
 */

function MailboxCard({ mailbox }) {
    return html`<${Card} class=${'dash-card' + (!mailbox.isReady || mailbox.isArchived ? ' dash-card-inactive' : '')} data-mailbox-id=${mailbox.id}>
        <${Raw} html=${mailbox.beforeName} />
        <h2 class="f-title-3 dash-card__title"><a href=${mailbox.url} class="mailbox-name"><${Icon} name="bell-off" class="f-icon mailbox-mute-icon"
            data-muted-mailbox=${mailbox.id} hidden=${!mailbox.isMuted} /> ${mailbox.name}</a>${mailbox.isArchived && html` <${Badge}>${label('archived')}<//>`}</h2>
        ${mailbox.email && html`<div class="f-muted dash-card__email">${mailbox.email}</div>`}
        ${mailbox.isReady
            ? html`<div class="dash-card-list">
                ${mailbox.folders.map((folder, index) => html`<a key=${folder.id} href=${folder.url} class=${'dash-card-list-item' + (folder.count ? '' : ' dash-card-item-empty')}
                    title=${folder.count ? label('waiting_since') : label('view_conversations')}>
                    ${folder.name}
                    ${folder.waitingSince && html`<span class="waiting-since">${folder.waitingSince}</span>`}
                    <${Badge} tone=${folder.count && index < 2 ? 'accent' : 'neutral'}>${folder.count}<//>
                </a>`)}
            </div>`
            : html`<p class="f-help">${label('not_configured')}</p>
                ${mailbox.configureUrl && html`<div><a href=${mailbox.configureUrl} class="f-button f-button--small">${label('configure')}</a></div>`}`}
        <div class="dash-card__footer f-row">
            <a href=${mailbox.url} class="f-button f-button--small">${label('open_mailbox')}</a>
            ${mailbox.newConversationUrl && html`<a href=${mailbox.newConversationUrl} class="f-button f-button--small f-button--ghost">${label('new_conversation')}</a>`}
            ${mailbox.settingsUrl && html`<a href=${mailbox.settingsUrl} class="f-button f-button--small f-button--ghost f-button--icon dash-card__settings"
                title=${label('mailbox_settings')} aria-label=${label('mailbox_settings')}><${Icon} name="settings" /></a>`}
        </div>
    <//>`;
}

function Dashboard({ data }) {
    return html`<div class="fruit-ui page-nav">
            <div class="page-nav__header"><div class="page-nav__title"><h1>${data.title}<${Raw} html=${data.headingAppend} /></h1></div></div>
        </div>
        <div class="page-content">
            <${Raw} as="div" html=${data.before} />
            ${data.mailboxes.length
                ? html`<div class="dash-cards">${data.mailboxes.map(mailbox => html`<${MailboxCard} key=${mailbox.id} mailbox=${mailbox} />`)}</div>`
                : data.mayManage
                    ? html`<a href=${data.manageUrl} class="f-button f-button--primary">${label('manage_mailboxes')}</a>`
                    : html`<${EmptyState} icon=${html`<${Icon} name="house" />`}>${label('welcome_home')}<//>`}
            <${Raw} as="div" html=${data.after} />
        </div>`;
}

/** The dashboard, or the app's start in its place (All Mailboxes) when the address doesn't ask for it. */
async function dashboardPage(params) {
    const urls = appConfig().urls;
    if (!('dashboard' in params) && urls.start !== urls.dashboard) {
        return { redirect: urls.start };
    }
    addLabels('dashboard');
    const seeded = seed('.app-dashboard-data');
    const data = result(seeded ? byId(seeded.methodResponses) : await api([['Dashboard/get', {}, 'd']]), 'd');
    return { title: label('dashboard'), main: { key: 'dashboard', content: html`<${Dashboard} data=${data} />` } };
}

/** The address drawn here. */
export function routes() {
    route(appConfig().urls.dashboard, dashboardPage);
}
