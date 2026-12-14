import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { Card, DateField, Segment, Segmented, Select, Skeleton, Table, Tooltip } from 'fruitui/preact';
import { Icon } from './icons.js';
import { addLabels, appConfig, label } from './config.js';
import { api, byId, result } from './api.js';
import { go, route, seed } from './router.js';

/*
 * A report (the Reports pages, App\Misc\BrowserApp::reportData()), drawn by router.js (routes()):
 * its filters at once, then its figures, chart and tables (Report/run), counted anew when a filter,
 * the chart or its grouping changes. The address keeps the filters (as the old form named them):
 * a change is a new address, drawn in place, so Back, reloading and the other report keep them too.
 */

/** The filter's address names. */
const PARAMS = { period: 'period', from: 'from', to: 'to', mailboxId: 'mailbox', type: 'type', userId: 'user' };

/** The filter as the address has it: from and to only for a custom period. */
function filterParams(filter) {
    const params = new URLSearchParams();
    for (const [key, name] of Object.entries(PARAMS)) {
        if (filter[key] && (filter.period === 'custom' || !['from', 'to'].includes(key))) {
            params.set(name, filter[key]);
        }
    }
    return params;
}

function address(filter, chart) {
    const params = filterParams(filter);
    if (chart.type) {
        params.set('chart', chart.type);
    }
    if (chart.groupBy) {
        params.set('group_by', chart.groupBy);
    }
    const query = params.toString();
    return window.location.pathname + (query ? '?' + query : '');
}

/** The filter and chart an address's query (search) has. */
function fromSearch(search) {
    const params = new URLSearchParams(search);
    const filter = {};
    for (const [key, name] of Object.entries(PARAMS)) {
        if (params.get(name)) {
            filter[key] = params.get(name);
        }
    }
    const chart = {};
    if (params.get('chart')) {
        chart.type = params.get('chart');
    }
    if (params.get('group_by')) {
        chart.groupBy = params.get('group_by');
    }
    return { filter, chart };
}

const searchOf = address => new URL(address, window.location.href).searchParams.toString();

/** Each report's first answer (its filter's choices), as its page came with it or as asked for. */
const firsts = {};

/**
 * A report (name) for an address's query (params), in place of the other and of itself with
 * other filters; tabs for both, keeping the filter, not the chart.
 */
async function reportPage(name, params) {
    addLabels('report');
    const seeded = seed('.app-report-data');
    if (seeded && seeded.name === name) {
        try {
            firsts[name] = result(byId(seeded.methodResponses), 'report');
        } catch (error) {
            // Asked for below.
        }
    }
    const search = new URLSearchParams(params).toString();
    const wanted = fromSearch(search);
    if (!firsts[name]) {
        const answers = await api([['Report/run', { name, filter: given(wanted.filter), chart: given(wanted.chart), figures: false }, 'report']]);
        firsts[name] = result(answers, 'report');
    }
    const urls = appConfig().urls;
    const query = filterParams(wanted.filter).toString();
    const tab = other => ({ href: urls['report_' + other] + (query ? '?' + query : ''), text: label('tab_' + other), current: other === name });
    return {
        title: label(name + '_report'),
        pane: {
            key: 'report:' + name, title: label('reports'), width: 'wide', tabs: [tab('conversations'), tab('productivity')], tabsLabel: label('reports'),
            content: html`<div class="page-content rpt-report"><${Report} name=${name} first=${firsts[name]} search=${search} /></div>`,
        },
    };
}

/** The addresses drawn here: the reports. */
export function routes() {
    const urls = appConfig().urls;
    route(urls.report_conversations, params => reportPage('conversations', params), null, () => 'reports');
    route(urls.report_productivity, params => reportPage('productivity', params), null, () => 'reports');
}

/** What a filter or chart sends: what has a value. */
function given(values) {
    return Object.fromEntries(Object.entries(values).filter(([, value]) => value !== null && value !== undefined && value !== ''));
}

const number = value => (typeof value === 'number' ? value.toLocaleString(appConfig().locale) : value);

/** "2 d 3 h", "3 h 5 min", "12 min" (App\Reports\Report::duration() did so). */
export function duration(seconds) {
    if (seconds === null || seconds === undefined) {
        return '–';
    }
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    if (days) {
        return label('duration_d', { value: days }) + (hours ? ' ' + label('duration_h', { value: hours }) : '');
    }
    if (hours) {
        return label('duration_h', { value: hours }) + (minutes ? ' ' + label('duration_min', { value: minutes }) : '');
    }
    return label('duration_min', { value: minutes });
}

/** The top of the chart's scale: four whole, round steps. */
export function niceMax(value) {
    const raw = Math.max(1, value / 4);
    const power = 10 ** Math.floor(Math.log10(raw));
    for (const factor of [1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10]) {
        const step = factor * power;
        if (step >= raw && Number.isInteger(step)) {
            return step * 4;
        }
    }
    return 10 * power * 4;
}

const CHART = { width: 800, height: 220, left: 40, bottom: 24, top: 10 };
const round = value => Math.round(value * 10) / 10;

/** The period (filled) and the previous one, as lines; each point's numbers on hover. */
function Chart({ chart }) {
    const { labels, current, previous } = chart;
    const count = labels.length;
    const max = niceMax(Math.max(1, ...current, ...previous));
    const plotWidth = CHART.width - CHART.left - 10;
    const plotHeight = CHART.height - CHART.top - CHART.bottom;
    const x = index => round(CHART.left + (count > 1 ? (index * plotWidth) / (count - 1) : plotWidth / 2));
    const y = value => round(CHART.top + plotHeight - (value * plotHeight) / max);
    const points = data => data.map((value, index) => x(index) + ',' + y(value)).join(' ');
    // Labels thinned out to fit.
    const step = Math.max(1, Math.ceil(count / 12));
    const name = (chart.types.find(([type]) => type === chart.type) || [])[1] || '';
    return html`<svg class="rpt-chart" viewBox=${`0 0 ${CHART.width} ${CHART.height}`} role="img" aria-label=${name}>
        ${[0, 0.25, 0.5, 0.75, 1].map(part => html`
            <line key=${'g' + part} class="rpt-chart__grid" x1=${CHART.left} x2=${CHART.width - 10} y1=${y(max * part)} y2=${y(max * part)} />
            <text key=${'s' + part} class="rpt-chart__label" x=${CHART.left - 6} y=${y(max * part) + 4} text-anchor="end">${round(max * part)}</text>`)}
        ${labels.map((text, index) => index % step === 0 && html`<text key=${'l' + index} class="rpt-chart__label" x=${x(index)} y=${CHART.height - 6} text-anchor="middle">${text}</text>`)}
        <polyline class="rpt-chart__previous" points=${points(previous)} />
        <polygon class="rpt-chart__area" points=${`${x(0)},${y(0)} ${points(current)} ${x(count - 1)},${y(0)}`} />
        <polyline class="rpt-chart__current" points=${points(current)} />
        ${current.map((value, index) => html`<circle key=${'p' + index} class="rpt-chart__point" cx=${x(index)} cy=${y(value)} r="3">
            <title>${labels[index]}: ${value} (${label('previous_period')}: ${previous[index] ?? 0})</title>
        </circle>`)}
    </svg>`;
}

function Change({ change }) {
    if (change === null || change === undefined) {
        return null;
    }
    return html`<small class=${'rpt-change' + (change > 0 ? ' rpt-up' : change < 0 ? ' rpt-down' : '')} title=${label('compared')}>${change > 0 ? '+' : ''}${change}%</small>`;
}

function Metrics({ metrics }) {
    return html`<div class="rpt-metrics">
        ${Object.entries(metrics).map(([key, metric]) => html`<${Card} key=${key} class="rpt-metric">
            <div class="rpt-metric-title">
                ${label('metric_' + key)}
                <${Tooltip} text=${label('metric_' + key + '_help')} textId=${'rpt-help-' + key}>
                    <button type="button" class="f-button f-button--ghost f-button--icon" aria-label=${label('metric_' + key)} aria-describedby=${'rpt-help-' + key}><${Icon} name="info" /></button>
                <//>
            </div>
            <div class="rpt-metric-value">${metric.value === null ? '–' : number(metric.value)}<${Change} change=${metric.change} /></div>
        <//>`)}
    </div>`;
}

function ChartBox({ chart, setChart }) {
    return html`<div class="rpt-chart-box">
        <div class="rpt-chart-header f-row">
            <${Select} class="rpt-chart-type" aria-label=${label('chart')} value=${chart.type} onChange=${event => setChart({ type: event.currentTarget.value })}>
                ${chart.types.map(([type, name]) => html`<option key=${type} value=${type}>${name}</option>`)}
            <//>
            <span class="rpt-chart-legend"><i class="rpt-legend-current"></i> ${label('this_period')} <i class="rpt-legend-previous"></i> ${label('previous_period')}</span>
            ${chart.groupBys.length > 1 && html`<${Segmented} legend=${label('group_by')} legendHidden=${true}>
                ${chart.groupBys.map(groupBy => html`<${Segment} key=${groupBy} name="group_by" value=${groupBy} checked=${chart.groupBy === groupBy}
                    onChange=${() => setChart({ groupBy })}>${label('group_' + groupBy)}<//>`)}
            <//>`}
        </div>
        <${Chart} chart=${chart} />
    </div>`;
}

const nothing = () => html`<p class="f-muted">${label('nothing_in_period')}</p>`;

/** How the times (or numbers of replies) spread over rows, with the median (or average). */
function SpreadTable({ title, table }) {
    return html`<section>
        <h2 class="f-title-3 rpt-section-title">${title}</h2>
        ${table.count ? html`<${Table} class="rpt-table">
            <tbody>
                ${table.rows.map(row => html`<tr key=${row.title}>
                    <td>${row.title}</td>
                    <td class="rpt-bar-col"><span class="rpt-bar" style=${{ width: row.percent + '%' }}></span></td>
                    <td class="rpt-num">${row.percent}%</td>
                    <td class="rpt-num">${row.change !== null && html`<small class="f-muted">${row.change > 0 ? '+' : ''}${row.change}</small>`}</td>
                </tr>`)}
                <tr class="rpt-table-summary">
                    ${'median' in table
                        ? html`<td colspan="2">${label('median')}</td><td class="rpt-num" colspan="2">${duration(table.median)}</td>`
                        : html`<td colspan="2">${label('average')}</td><td class="rpt-num" colspan="2">${number(table.average)}</td>`}
                </tr>
            </tbody>
        <//>` : nothing()}
    </section>`;
}

/** A link that filters the report (opening it in a new tab works too). */
function FilterLink({ filter, chart, onFilter, change, children }) {
    return html`<a href=${address({ ...filter, ...change }, chart)} onClick=${event => {
        if (!event.metaKey && !event.ctrlKey && !event.shiftKey && event.button === 0) {
            event.preventDefault();
            onFilter(change);
        }
    }}>${children}</a>`;
}

function ConversationsTables({ tables, links }) {
    return html`
        ${tables.mailboxes.length > 0 && html`
            <h2 class="f-title-3 rpt-section-title">${label('mailboxes')}</h2>
            <div class="f-table__scroll">
                <${Table} class="rpt-table">
                    <thead>
                        <tr>
                            <th>${label('report_mailbox')}</th>
                            <th class="rpt-num">${label('new_conversations')}</th>
                            <th class="rpt-num">${label('messages_received')}</th>
                            <th class="rpt-num">${label('replies_sent')}</th>
                            <th class="rpt-num">${label('metric_closed')}</th>
                            <th class="rpt-num">${label('first_response_time')}</th>
                            <th class="rpt-num">${label('resolution_time')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${tables.mailboxes.map(row => html`<tr key=${row.mailboxId}>
                            <td><${FilterLink} ...${links} change=${{ mailboxId: row.mailboxId }}>${row.name}<//></td>
                            <td class="rpt-num">${number(row.new)}</td>
                            <td class="rpt-num">${number(row.messages)}</td>
                            <td class="rpt-num">${number(row.replies)}</td>
                            <td class="rpt-num">${number(row.closed)}</td>
                            <td class="rpt-num">${duration(row.firstResponseTime)}</td>
                            <td class="rpt-num">${duration(row.resolutionTime)}</td>
                        </tr>`)}
                    </tbody>
                <//>
            </div>
            <p class="f-help">${label('medians_help')}</p>`}
        <section class="rpt-customers">
            <h2 class="f-title-3 rpt-section-title">${label('most_active_customers')}</h2>
            ${tables.customers.length ? html`<${Table} class="rpt-table">
                <tbody>
                    ${tables.customers.map(row => html`<tr key=${row.customerId}>
                        <td><a href=${appConfig().urls.customer.replace(':id', row.customerId)}>${row.name}</a></td>
                        <td class="rpt-num">${number(row.messages)}</td>
                    </tr>`)}
                </tbody>
            <//>` : nothing()}
        </section>`;
}

function ProductivityTables({ tables, links }) {
    return html`
        <div class="rpt-tables">
            <${SpreadTable} title=${label('first_response_time')} table=${tables.firstResponseTime} />
            <${SpreadTable} title=${label('response_time')} table=${tables.responseTime} />
            <${SpreadTable} title=${label('resolution_time')} table=${tables.resolutionTime} />
            <${SpreadTable} title=${label('replies_to_resolve')} table=${tables.repliesToResolve} />
        </div>
        <p class="f-help">${label('response_times_help')}</p>
        <h2 class="f-title-3 rpt-section-title">${label('users')}</h2>
        ${tables.users.length ? html`<div class="f-table__scroll">
            <${Table} class="rpt-table">
                <thead>
                    <tr>
                        <th>${label('user')}</th>
                        <th class="rpt-num">${label('replies_sent')}</th>
                        <th class="rpt-num">${label('metric_closed')}</th>
                        <th class="rpt-num">${label('customers_helped')}</th>
                        <th class="rpt-num">${label('first_response_time')}</th>
                        <th class="rpt-num">${label('response_time')}</th>
                    </tr>
                </thead>
                <tbody>
                    ${tables.users.map(row => html`<tr key=${row.userId}>
                        <td><${FilterLink} ...${links} change=${{ userId: row.userId }}>${row.name}<//></td>
                        <td class="rpt-num">${number(row.replies)}</td>
                        <td class="rpt-num">${number(row.closed)}</td>
                        <td class="rpt-num">${number(row.customersHelped)}</td>
                        <td class="rpt-num">${duration(row.firstResponseTime)}</td>
                        <td class="rpt-num">${duration(row.responseTime)}</td>
                    </tr>`)}
                </tbody>
            <//>
        </div>` : nothing()}`;
}

/** The filters: a choice counts the report anew; a date chosen makes the period custom. */
function Filters({ filter, choices, change }) {
    const choose = key => event => change({ [key]: event.currentTarget.value });
    const date = key => event => event.currentTarget.value && change({ [key]: event.currentTarget.value, period: 'custom' });
    return html`<form class="rpt-filters f-row" onSubmit=${event => event.preventDefault()}>
        <${Select} aria-label=${label('period')} value=${filter.period} onChange=${choose('period')}>
            ${choices.periods.map(([value, name]) => html`<option key=${value} value=${value}>${name}</option>`)}
        <//>
        <${DateField} aria-label=${label('from')} value=${filter.from} onChange=${date('from')} />
        <span class="f-muted">–</span>
        <${DateField} aria-label=${label('to')} value=${filter.to} onChange=${date('to')} />
        ${choices.mailboxes.length > 0 && html`<${Select} aria-label=${label('report_mailbox')} value=${filter.mailboxId || ''} onChange=${choose('mailboxId')}>
            <option value="">${label('all_mailboxes')}</option>
            ${choices.mailboxes.map(([value, name]) => html`<option key=${value} value=${value}>${name}</option>`)}
        <//>`}
        <${Select} aria-label=${label('type')} value=${filter.type || ''} onChange=${choose('type')}>
            <option value="">${label('all_types')}</option>
            ${choices.types.map(([value, name]) => html`<option key=${value} value=${value}>${name}</option>`)}
        <//>
        ${choices.users.length > 0 && html`<${Select} aria-label=${label('user')} value=${filter.userId || ''} onChange=${choose('userId')}>
            <option value="">${label('all_users')}</option>
            ${choices.users.map(([value, name]) => html`<option key=${value} value=${value}>${name}</option>`)}
        <//>`}
    </form>`;
}

/** A report for its address's query (search): counted anew when that changes. */
function Report({ name, first, search }) {
    const [state, setState] = useState(() => ({ filter: first.filter, choices: first.choices, chart: fromSearch(search).chart, figures: null }));
    const [busy, setBusy] = useState(true);
    const asked = useRef(0);
    const ran = useRef(null);

    /** The report counted for this filter and chart. */
    async function run(filter, chart) {
        const ask = ++asked.current;
        setState(was => ({ ...was, filter, chart }));
        setBusy(true);
        try {
            const answer = await api([['Report/run', { name, filter: given(filter), chart: given(chart) }, 'report']]);
            if (ask !== asked.current) {
                return;
            }
            const report = result(answer, 'report');
            setState({ filter: report.filter, choices: report.choices, chart, figures: report });
            // As applied (a mailbox not theirs dropped): the address and the tabs follow.
            const applied = address(report.filter, chart);
            if (searchOf(applied) !== ran.current) {
                ran.current = searchOf(applied);
                go(applied, { replace: true });
            }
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

    // Its address, the first or a new one (a change, Back or Forward): counted for it.
    useEffect(() => {
        if (ran.current === search) {
            return;
        }
        ran.current = search;
        const wanted = fromSearch(search);
        run(wanted.filter, wanted.chart);
    }, [search]);

    if (!state.choices) {
        return null;
    }
    const { filter, choices, chart, figures } = state;
    // A filter changed (a new address): the chart keeps its type, its grouping chosen anew.
    const change = values => go(address({ ...filter, ...values }, { type: chart.type }));
    const setChart = values => go(address(filter, { ...chart, ...values }));
    const links = { filter, chart: { type: chart.type }, onFilter: change };
    return html`
        <${Filters} filter=${filter} choices=${choices} change=${change} />
        <div class="rpt-results" aria-busy=${busy ? 'true' : 'false'}>
            ${figures ? html`
                <${Metrics} metrics=${figures.metrics} />
                <${ChartBox} chart=${figures.chart} setChart=${setChart} />
                ${name === 'conversations'
                    ? html`<${ConversationsTables} tables=${figures.tables} links=${links} />`
                    : html`<${ProductivityTables} tables=${figures.tables} links=${links} />`}`
            : html`<${Skeleton} lines=${8} />`}
        </div>`;
}
