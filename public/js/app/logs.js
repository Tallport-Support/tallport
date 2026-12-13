import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { Badge, Button, DescriptionList, Dialog, EmptyState, Pagination, Search, Select, Table, Alert, confirm } from 'fruitui/preact';
import { Icon } from './icons.js';
import { addLabels, label } from './config.js';
import { api, byId, result } from './api.js';

/*
 * A log (Manage › Logs, App\Misc\BrowserApp::logData()): its first page comes with the page;
 * a filter or another page asks Log/query again. The address keeps the filter and page (as the
 * old forms named them), so Back and reloading show the same entries. Clear Log… and the log
 * files' Delete go through Log/clear.
 */

/** The filter's address names. */
const PARAMS = { feature: 'feature', outcome: 'outcome', model: 'model', mailboxId: 'mailbox_id', level: 'level', search: 'q', file: 'file', threadId: 'thread_id' };

function pageData() {
    const element = document.querySelector('.app-log-data');
    try {
        return element ? JSON.parse(element.textContent) : null;
    } catch (error) {
        return null;
    }
}

function address(filter, page) {
    const params = new URLSearchParams();
    for (const [key, name] of Object.entries(PARAMS)) {
        if (filter[key]) {
            params.set(name, filter[key]);
        }
    }
    if (page > 1) {
        params.set('page', page);
    }
    const query = params.toString();
    return window.location.pathname + (query ? '?' + query : '');
}

function fromAddress() {
    const params = new URLSearchParams(window.location.search);
    const filter = {};
    for (const [key, name] of Object.entries(PARAMS)) {
        if (params.get(name)) {
            filter[key] = params.get(name);
        }
    }
    return { filter, page: Math.max(1, parseInt(params.get('page'), 10) || 1) };
}

const given = filter => Object.fromEntries(Object.entries(filter).filter(([, value]) => value));

/** A cell: a text, or parts (a link, muted text, a badge, a block of text). */
export function Cell({ cell }) {
    if (typeof cell === 'string') {
        return cell;
    }
    return (cell || []).map((part, index) => {
        const space = index > 0 && !part.break && !part.pre ? ' ' : '';
        if (part.pre) {
            return html`<pre class="logs-pre" key=${index}>${part.text}</pre>`;
        }
        const content = part.badge
            ? html`<${Badge} tone=${part.badge} variant=${part.outline ? 'outline' : 'filled'}>${part.text}<//>`
            : part.url
                ? html`<a href=${part.url} title=${part.title || undefined} target=${part.newTab ? '_blank' : undefined}>${part.text}</a>`
                : part.muted ? html`<span class="f-muted">${part.text}</span>` : part.text;
        return html`${part.break ? html`<br />` : space}${content}`;
    });
}

function Details({ entry, close }) {
    return html`<${Dialog} open=${!!entry} onClose=${close} aria-labelledby="log-entry-title">
        ${entry && html`
            <header class="f-dialog__header"><h2 id="log-entry-title">${entry.detailsTitle}</h2></header>
            <div class="f-dialog__body">
                <${DescriptionList}>
                    ${entry.details.map(([term, value], index) => html`<div key=${index}><dt>${term}</dt><dd><${Cell} cell=${value} /></dd></div>`)}
                <//>
            </div>
            <form method="dialog" class="f-dialog__footer"><${Button} type="submit" variant="primary">${label('done')}<//></form>`}
    <//>`;
}

function Entries({ log, openDetails }) {
    const columns = log.columns;
    return html`<div class="f-table__scroll" tabindex="0" role="region" aria-label=${log.title}>
        <${Table} class="logs-table">
            <thead>
                <tr>
                    ${columns.map(column => html`<th key=${column.id}>${column.title}</th>`)}
                    <th><span class="f-sr-only">${label('log_details')}</span></th>
                </tr>
            </thead>
            <tbody>
                ${log.entries.map(entry => html`<tr key=${entry.id}>
                    ${columns.map((column, index) => index === 0
                        ? html`<th scope="row" key=${column.id}><${Cell} cell=${entry.cells[column.id]} /></th>`
                        : column.id === log.long
                            ? html`<td key=${column.id} class="logs-table__long" data-label=${column.title}><span><${Cell} cell=${entry.cells[column.id]} /></span></td>`
                            : html`<td key=${column.id} data-label=${column.title}><${Cell} cell=${entry.cells[column.id]} /></td>`)}
                    <td>${entry.details && html`<${Button} variant="ghost" size="small" onClick=${() => openDetails(entry)}>${label('log_details')}<//>`}</td>
                </tr>`)}
            </tbody>
        <//>
    </div>`;
}

/** The filters, the search (App Logs), and Clear Log… for a log that can be cleared. */
function Bar({ log, filter, change, clear }) {
    const [search, setSearch] = useState(filter.search || '');
    useEffect(() => setSearch(filter.search || ''), [filter.search]);
    if (!log.filters.length && !log.search && !log.clearable) {
        return null;
    }
    const submit = event => {
        event.preventDefault();
        change({ search: search.trim() });
    };
    return html`<form class="f-toolbar logs-bar" onSubmit=${submit}>
        ${log.filters.map(choice => html`<${Select} key=${choice.id} class="logs-bar__select" aria-label=${choice.label}
            value=${filter[choice.id] || ''} onChange=${event => change({ [choice.id]: event.currentTarget.value })}>
            ${choice.options.map(([value, text]) => html`<option key=${value} value=${value}>${text}</option>`)}
        <//>`)}
        ${log.search && html`<${Search} label=${log.search.label} value=${search} wrapper=${{ class: 'logs-bar__search' }}
            onInput=${event => setSearch(event.currentTarget.value)} />`}
        <span class="f-toolbar__spacer"></span>
        ${log.clearable && html`<${Button} variant="danger" size="small" onClick=${clear}>${label('clear_log')}<//>`}
    </form>`;
}

export function Log() {
    const data = useRef(pageData()).current;
    const [state, setState] = useState(() => {
        addLabels(data && data.labels);
        let first = null;
        try {
            first = data ? result(byId(data.methodResponses), 'log') : null;
        } catch (error) {
            first = null;
        }
        return { log: first, filter: first ? given(first.filter || {}) : {} };
    });
    const [busy, setBusy] = useState(false);
    const [details, setDetails] = useState(null);
    const asked = useRef(0);

    /** The log's page for this filter; the address follows (push: a new entry). */
    async function load(filter, page, push) {
        const ask = ++asked.current;
        if (push) {
            history.pushState(null, '', address(filter, page));
        }
        setState(was => ({ ...was, filter }));
        setBusy(true);
        try {
            const limit = state.log ? state.log.limit : 20;
            const answer = await api([['Log/query', { name: data.name, filter: given(filter), position: (page - 1) * limit }, 'log']]);
            if (ask !== asked.current) {
                return;
            }
            const log = result(answer, 'log');
            const applied = given(log.filter || {});
            setState({ log, filter: applied });
            history.replaceState(history.state, '', address(applied, log.position / log.limit + 1));
        } catch (error) {
            if (ask === asked.current) {
                window.Tallport.toast(label('error'), 'danger');
            }
        } finally {
            if (ask === asked.current) {
                setBusy(false);
            }
        }
    }

    useEffect(() => {
        if (!data) {
            return undefined;
        }
        const back = () => {
            const wanted = fromAddress();
            load(wanted.filter, wanted.page, false);
        };
        window.addEventListener('popstate', back);
        return () => window.removeEventListener('popstate', back);
    }, []);

    if (!data) {
        return null;
    }
    const { log, filter } = state;
    if (!log) {
        return html`<${EmptyState} icon=${html`<${Icon} name="file-text" />`}>${label('log_empty')}<//>`;
    }
    const page = log.position / log.limit + 1;
    // A filter changed: its first page; another file: its own levels.
    const change = values => load({ ...filter, ...values, ...(values.file ? { level: '' } : {}) }, 1, true);
    const toPage = target => {
        load(filter, target, true);
        window.scrollTo({ top: 0 });
    };

    const clearLog = async () => {
        const ok = await confirm({ title: label('clear_title', { log: log.title }), message: label('clear_message'), confirm: label('clear_button'), tone: 'danger' });
        if (ok) {
            await clearing({ name: data.name }, filter);
        }
    };
    const deleteFile = async all => {
        const ok = await confirm({ title: label(all ? 'delete_files' : 'delete_log_file'), confirm: label(all ? 'delete_all' : 'delete'), tone: 'danger' });
        if (ok) {
            await clearing(all ? { name: data.name, all: true } : { name: data.name, file: log.file.name }, { ...filter, file: '', level: '' });
        }
    };
    async function clearing(args, then) {
        try {
            const answer = result(await api([['Log/clear', args, 'clear']]), 'clear');
            window.Tallport.toast(answer.message, 'success');
        } catch (error) {
            window.Tallport.toast(label('error'), 'danger');
        }
        await load(then, 1, false);
    }

    return html`
        <${Bar} log=${log} filter=${filter} change=${change} clear=${clearLog} />
        <div class="logs-results" aria-busy=${busy ? 'true' : 'false'}>
            ${log.tooLarge
                ? html`<${Alert} tone="warning">${label('too_large')}<//>`
                : log.entries.length
                    ? html`<${Entries} log=${log} openDetails=${setDetails} />
                        <${Pagination} page=${page} total=${log.total} perPage=${log.limit} href=${target => address(filter, target)} onPage=${toPage}
                            messages=${{ label: label('pagination'), range: label('page_range'), previous: label('previous'), next: label('next'), page: label('page_number') }} />`
                    : html`<${EmptyState} icon=${html`<${Icon} name="file-text" />`}>${label('log_empty')}<//>`}
        </div>
        ${log.file && html`<div class="f-row logs-file-actions">
            <a class="f-button f-button--small" href=${log.file.download}><${Icon} name="download" /> ${label('download')}</a>
            <span class="f-toolbar__spacer"></span>
            <${Button} variant="ghost" size="small" onClick=${() => deleteFile(false)}>${label('delete')}<//>
            ${log.file.others && html`<${Button} variant="danger" size="small" onClick=${() => deleteFile(true)}>${label('delete_all')}<//>`}
        </div>`}
        <${Details} entry=${details} close=${() => setDetails(null)} />`;
}
