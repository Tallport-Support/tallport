import { html } from 'htm/preact';
import { useEffect, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Badge, Button, DescriptionList, Dialog, EmptyState, FormSection, Pagination, Search, Select, Table, Alert, confirm } from 'fruitui/preact';
import { Icon } from './icons.js';
import { addLabels, appConfig, label } from './config.js';
import { api, byId, result } from './api.js';
import { route, seed } from './router.js';

/*
 * Manage › Logs and a log beside them (App\Misc\BrowserApp::logData(), drawn by router.js): the
 * logs (Log/get) and the log's page for the address (Log/query), the first with the page. A filter
 * or another page asks Log/query again; the address keeps them (as the old forms named them), so
 * Back and reloading show the same entries. Clear Log… and the log files' Delete go through
 * Log/clear.
 */

/** The filter's address names. */
const PARAMS = { feature: 'feature', outcome: 'outcome', model: 'model', mailboxId: 'mailbox_id', level: 'level', search: 'q', file: 'file', threadId: 'thread_id' };

/** The log Manage › Logs opens with (SecureController::logs()). */
const FIRST_LOG = 'out_emails';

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

/** The filter an address asks for (its query's params). */
function filterOf(params) {
    const filter = {};
    for (const [key, name] of Object.entries(PARAMS)) {
        if (typeof params[name] === 'string' && params[name] !== '') {
            filter[key] = params[name];
        }
    }
    return filter;
}

const given = filter => Object.fromEntries(Object.entries(filter).filter(([, value]) => value));

/** The logs and the log shown: { name, logs (Log/get's), log (Log/query's), wanted (a filter being asked for), busy }. */
const shown = signal(null);
/** Entries on a page of each log, as Log/get gave them. */
const limits = {};
/** The latest ask for a log's page: an older answer is dropped. */
let asked = 0;

const logUrl = name => appConfig().urls.log.replace(':name', encodeURIComponent(name));

function remember(logs) {
    logs.list.forEach(item => {
        limits[item.id] = item.limit;
    });
}

/** Manage › Logs with a log beside them (name; params: the address's filter and page), or null when it isn't the user's. */
async function logPage(name, params) {
    const config = appConfig();
    if (!config.is_admin || (name === 'app' && !config.is_operator)) {
        return null;
    }
    addLabels('logs');
    ++asked;
    const seeded = seed('.app-log-data');
    let answers;
    if (seeded) {
        answers = byId(seeded.methodResponses);
    } else {
        const page = Math.max(1, parseInt(params.page, 10) || 1);
        if (page > 1 && !limits[name]) {
            remember(result(await api([['Log/get', {}, 'logs']]), 'logs'));
        }
        answers = await api([
            ['Log/get', {}, 'logs'],
            ['Log/query', { name, filter: filterOf(params), position: (page - 1) * (limits[name] || 0) }, 'log'],
        ]);
    }
    const logs = result(answers, 'logs');
    const log = result(answers, 'log');
    remember(logs);
    shown.value = { name, logs: logs.list, log, wanted: null, busy: false };
    return {
        title: label('logs'),
        fullTitle: label('logs') + ' - ' + log.title,
        current: [config.urls.logs, 'true'],
        levels: [
            { key: 'logs', title: label('logs'), width: 'narrow', back: { href: config.urls.settings, text: label('settings') }, content: html`<${LogList} />` },
            { key: 'log-' + name, title: log.title, width: 'wide', back: { href: config.urls.logs, text: label('logs') }, content: html`<${LogView} />` },
        ],
    };
}

/** The addresses drawn here. */
export function routes() {
    const urls = appConfig().urls;
    route(urls.logs, params => logPage(FIRST_LOG, params));
    route(urls.log, params => logPage(params.name, params), ({ name }) => /^[a-z0-9_]{1,64}$/.test(name));
}

/** The logs, the open one current. */
function LogList() {
    const { name, logs } = shown.value;
    return html`<${FormSection} aria-label=${label('logs')}>
        ${logs.map(item => html`<a key=${item.id} class="f-form-row f-form-row--link" href=${logUrl(item.id)}
            aria-current=${item.id === name ? 'page' : undefined}><span>${item.title}</span></a>`)}
    <//>`;
}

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

/** A log: its filters, its entries a page at a time, and its file's actions (App Logs). */
function LogView() {
    const { name, log, wanted, busy } = shown.value;
    const [details, setDetails] = useState(null);
    const filter = wanted || given(log.filter || {});

    /** The log's page for this filter; the address follows (push: a new entry). */
    async function load(next, page, push) {
        const ask = ++asked;
        if (push) {
            history.pushState({ tallport_route: true }, '', address(next, page));
        }
        const path = window.location.pathname;
        shown.value = { ...shown.value, wanted: next, busy: true };
        try {
            const answer = await api([['Log/query', { name, filter: given(next), position: (page - 1) * log.limit }, 'log']]);
            if (ask !== asked) {
                return;
            }
            const got = result(answer, 'log');
            shown.value = { ...shown.value, log: got, wanted: null, busy: false };
            if (window.location.pathname === path) {
                history.replaceState(history.state, '', address(given(got.filter || {}), got.position / got.limit + 1));
            }
        } catch (error) {
            if (ask === asked) {
                shown.value = { ...shown.value, wanted: null, busy: false };
                window.Tallport.toast(label('error'), 'danger');
            }
        }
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
            await clearing({ name }, filter);
        }
    };
    const deleteFile = async all => {
        const ok = await confirm({ title: label(all ? 'delete_files' : 'delete_log_file'), confirm: label(all ? 'delete_all' : 'delete'), tone: 'danger' });
        if (ok) {
            await clearing(all ? { name, all: true } : { name, file: log.file.name }, { ...filter, file: '', level: '' });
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
            <a class="f-button f-button--small" href=${log.file.download} download><${Icon} name="download" /> ${label('download')}</a>
            <span class="f-toolbar__spacer"></span>
            <${Button} variant="ghost" size="small" onClick=${() => deleteFile(false)}>${label('delete')}<//>
            ${log.file.others && html`<${Button} variant="danger" size="small" onClick=${() => deleteFile(true)}>${label('delete_all')}<//>`}
        </div>`}
        <${Details} entry=${details} close=${() => setDetails(null)} />`;
}
