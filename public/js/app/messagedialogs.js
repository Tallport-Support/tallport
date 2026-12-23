import { html } from 'htm/preact';
import { render } from 'preact';
import { useEffect, useState } from 'preact/hooks';
import { Alert, Badge, CopyButton, Dialog, Disclosure, Segment, Segmented, Skeleton, Table } from 'fruitui/preact';
import { Icon } from './icons.js';
import { label } from './config.js';
import { api, result } from './api.js';

/*
 * A message's dialogs (its menu, and its send status): Outgoing Emails (Message/sendLog) and Show
 * Original (Message/original), each opened on its own and gone once closed.
 */

/** Opens a dialog (a component given close) apart from the page. */
function open(Component, props) {
    const container = document.createElement('div');
    document.body.appendChild(container);
    const close = () => {
        render(null, container);
        container.remove();
    };
    render(html`<${Component} ...${props} close=${close} />`, container);
}

export const openSendLog = (message, title) => open(SendLogDialog, { message, title });
export const openOriginal = message => open(OriginalDialog, { message });

/** What a Message/ method answers for the message, loaded once the dialog opens (an error closes it). */
function useAnswer(method, message, close) {
    const [answer, setAnswer] = useState(null);
    useEffect(() => {
        api([[method, { id: String(message.id) }, 'm']])
            .then(responses => setAnswer(result(responses, 'm')))
            .catch(error => {
                window.Tallport.toast(error.description || label('error_occurred'), 'danger');
                close();
            });
    }, []);
    return answer;
}

const Done = ({ close }) => html`<button type="button" class="f-button f-button--primary" autofocus onClick=${close}>${label('done')}</button>`;

/** The emails sent for a message (to customers, and notifications to users), or a chat reply's tries on its channel. */
function SendLogDialog({ message, title, close }) {
    const answer = useAnswer('Message/sendLog', message, close);
    const status = entry => html`<span class=${entry.tone === 'danger' ? 'text-danger' : entry.tone === 'success' ? 'text-success' : undefined}>${entry.status}${entry.smtpQueueId ? ` (SMTP ID: ${entry.smtpQueueId})` : ''}</span>
        ${entry.message ? html`<div class="f-help">${entry.message}</div>` : null}`;
    const rows = (groups, withRemarks) => groups.flatMap(group => group.entries.map((entry, index) => html`<tr>
        ${index === 0 ? html`<td rowspan=${group.entries.length}>${group.email}</td>` : null}
        ${withRemarks ? html`<td>${entry.isAutoReply ? `[${label('auto_reply_remark')}]` : ''}</td>` : null}
        <td>${entry.date}</td>
        <td>${status(entry)}</td>
    </tr>`));
    let body = html`<${Skeleton} lines=${4} />`;
    if (answer) {
        const channel = answer.channel;
        body = !answer.customers.length && !answer.users.length && !channel
            ? html`<${Alert} tone="warning">${answer.notSent || label('no_send_attempts')}<//>`
            : html`
                ${channel ? html`<h3 class="f-headline send-log-heading">${channel.title}</h3>
                    <${Table} class="send-log-table">
                        <tr><th>${label('date')}</th><th>${label('status')}</th></tr>
                        ${channel.entries.map(entry => html`<tr>
                            <td>${entry.date}</td>
                            <td><${Badge} tone=${entry.tone}>${entry.status}<//>
                                ${entry.message ? html`<div class="f-help">${entry.message}</div>` : null}
                                ${entry.details.length ? html`<div class="f-help">${entry.details.join(' · ')}</div>` : null}</td>
                        </tr>`)}
                    <//>` : null}
                ${answer.customers.length ? html`<h3 class="f-headline send-log-heading">${label('emails_to_customers')}</h3>
                    <${Table} class="send-log-table">
                        <tr><th>${label('customer')}</th><th>${label('remarks')}</th><th>${label('date')}</th><th>${label('status')}</th></tr>
                        ${rows(answer.customers, true)}
                    <//>` : null}
                ${answer.users.length ? html`<h3 class="f-headline send-log-heading">${label('notification_emails_to_users')}</h3>
                    <${Table} class="send-log-table">
                        <tr><th>${label('user')}</th><th>${label('date')}</th><th>${label('status')}</th></tr>
                        ${rows(answer.users, false)}
                    <//>` : null}`;
    }
    return html`<${Dialog} open size="large" onClose=${close} aria-labelledby="send-log-title" class="send-log">
        <header class="f-dialog__header"><h2 id="send-log-title">${title || label('outgoing_emails')}</h2></header>
        <div class="f-dialog__body" aria-busy=${answer ? undefined : 'true'}>${body}</div>
        <footer class="f-dialog__footer"><span class="f-toolbar__spacer"></span><${Done} close=${close} /></footer>
    <//>`;
}

/** Show Original: the email as it reads (in a sandboxed frame), its source, and its headers. */
function OriginalDialog({ message, close }) {
    const answer = useAnswer('Message/original', message, close);
    const [view, setView] = useState('message');
    const copyMessages = { copied: label('copied'), failed: label('copy_failed') };
    let body = html`<${Skeleton} lines=${4} />`;
    if (answer) {
        const notStored = !answer.isFetched ? html`<${Alert}>${label('original_not_stored')}<//>` : null;
        const views = [['message', label('message')], ['source', label('source')]].concat(answer.headers ? [['headers', label('headers')]] : []);
        const allHeaders = label('all_headers', { count: answer.allHeaders.length });
        body = html`
            <${Segmented} legend=${label('original_message')} legendHidden=${true}>
                ${views.map(([value, text]) => html`<${Segment} name="show-original-view" value=${value} checked=${view === value} onChange=${() => setView(value)}>${text}<//>`)}
            <//>
            ${view === 'message' ? html`<div class="show-original__panel">
                ${notStored}
                <iframe sandbox="" srcdoc=${answer.bodyHtml} class="preview-iframe show-original__preview" title=${label('message')}></iframe>
            </div>` : null}
            ${view === 'source' ? html`<div class="show-original__panel">
                ${notStored}
                <div class="show-original__copy"><${CopyButton} size="small" value=${answer.source} messages=${copyMessages}>${label('copy_source')}<//></div>
                <pre class="original-source">${answer.source}</pre>
            </div>` : null}
            ${view === 'headers' && answer.headers ? html`<div class="show-original__panel">
                <${Table} class="original-headers" aria-label=${label('summary')}>
                    <tbody>
                        ${answer.summary.map(([name, value]) => html`<tr><th scope="row">${name}</th><td>${name === 'Message-ID' ? html`<code>${value}</code>` : value}</td></tr>`)}
                        <tr>
                            <th scope="row">${label('authentication')}</th>
                            <td>${answer.authentication === null
                                ? html`<span class="f-muted">${label('not_checked')}</span>`
                                : html`<span class="f-row original-headers__badges">${answer.authentication.map(check => html`<${Badge} tone=${check.tone}>${check.method} ${check.result}<//>`)}</span>`}</td>
                        </tr>
                        ${answer.deliveredVia ? html`<tr><th scope="row">${label('delivered_via')}</th><td>${answer.deliveredVia}</td></tr>` : null}
                    </tbody>
                <//>
                <${Disclosure} title=${allHeaders} class="original-headers__all">
                    <div class="show-original__copy"><${CopyButton} size="small" value=${answer.headers} messages=${copyMessages}>${label('copy_headers')}<//></div>
                    <${Table} class="original-headers" aria-label=${allHeaders}>
                        <tbody>${answer.allHeaders.map(([name, value]) => html`<tr><th scope="row">${name}</th><td><code>${value}</code></td></tr>`)}</tbody>
                    <//>
                <//>
            </div>` : null}`;
    }
    return html`<${Dialog} open size="large" onClose=${close} aria-labelledby="show-original-title" class="show-original">
        <header class="f-dialog__header"><h2 id="show-original-title">${label('original_message')}</h2></header>
        <div class="f-dialog__body" aria-busy=${answer ? undefined : 'true'}>${body}</div>
        <footer class="f-dialog__footer">
            ${answer && answer.emlUrl ? html`<a href=${answer.emlUrl} class="f-button" download=""><${Icon} name="download" /> ${label('download_eml')}</a>` : null}
            <span class="f-toolbar__spacer"></span>
            <${Done} close=${close} />
        </footer>
    <//>`;
}
