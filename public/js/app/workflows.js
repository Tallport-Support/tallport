import { html } from 'htm/preact';
import { useEffect, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Alert, Badge, Button, EmptyState, Field, FormSection, Menu, MenuItem, Select, Switch, confirm } from 'fruitui/preact';
import { addLabels, appConfig, label } from './config.js';
import { api, byId, result } from './api.js';
import { route, seed } from './router.js';
import { Icon } from './icons.js';
import { editorMessages, useEditorModule } from './composer.js';
import { switchToMarkdown, varsMenu } from './mailboxmessages.js';
import { described, go, loadSettings, mailboxRoute, navigate, settings, toast, why } from './mailboxsettings.js';
import { useOrder } from './order.js';

/*
 * Workflows, all mailboxes' (App\Misc\BrowserApp::workflowsData(), with the mailboxes for its
 * tabs) or a mailbox's, a page of its settings, both drawn by router.js (routes()): which page as
 * workflowPage, the list as 'workflows' (with how many of all mailboxes' run first), the one open
 * as 'workflow', what the editor offers as 'editor' (Workflow/editor), with Workflow/*. The list
 * is put in order by dragging a row by its handle, or with Move Up and Move Down in its menu,
 * automatic and manual ones apart; a workflow is saved with its button.
 */

/** The page's: the workflows (Workflow/get, without conditions and actions), the one open (all of it). */
const workflows = signal(null);
const workflow = signal(null);
/** How many of all mailboxes' run first (a mailbox's list), and what the editor offers (a workflow's page). */
let globalCount = 0;
let editor = null;
/** All mailboxes' page's data (allPage()), and whether it's open rather than a mailbox's (its settings'). */
const allData = signal(null);
let allOpen = false;
let loadedFrom = null;
/** The latest of all mailboxes' pages asked for: one asked for before it leaves the page shown alone. */
let asked = 0;

/** The open workflows page's data: all mailboxes', or the mailbox's settings'. */
function load() {
    const data = allOpen ? allData.value : loadSettings('mailboxes.workflows');
    if (data && data !== loadedFrom) {
        loadedFrom = data;
        const responses = byId(data.methodResponses || []);
        const list = id => {
            try {
                return result(responses, id).list;
            } catch (error) {
                return null;
            }
        };
        workflows.value = list('workflows');
        workflow.value = (list('workflow') || [])[0] || null;
        globalCount = workflows.value ? result(responses, 'workflows').globalCount || 0 : 0;
        try {
            editor = result(responses, 'editor');
        } catch (error) {
            editor = null;
        }
    }
    return data && data.workflowPage ? data : null;
}

/** The list's address: the mailbox's Workflows page, or all mailboxes'. */
function listUrl(data) {
    const page = data.mailboxId && settings.value && settings.value.pages.find(item => item.id === 'mailboxes.workflows');
    return page ? page.url : appConfig().urls.workflows;
}

const LIST_PROPERTIES = ['name', 'type', 'isActive', 'isComplete', 'ranOn'];
const TYPES = ['automatic', 'manual'];

/** A mailbox's list, a new workflow or one (id), as mailboxPage() opens it: one there is. */
function workflowsPage(kind, id = null) {
    return {
        current: 'mailboxes.workflows',
        key: 'workflows:' + kind + ':' + id,
        width: kind === 'list' ? 'narrow' : 'medium',
        data: { workflowPage: kind, workflowId: id },
        calls: mailbox => [
            ['Workflow/get', { mailboxId: mailbox, properties: LIST_PROPERTIES }, 'workflows'],
            ...(id ? [['Workflow/get', { mailboxId: mailbox, ids: [id] }, 'workflow']] : []),
            ...(kind !== 'list' ? [['Workflow/editor', { mailboxId: mailbox }, 'editor']] : []),
        ],
        allowed: () => {
            addLabels('workflows');
            allOpen = false;
            load();
            return Boolean(workflows.value && (kind === 'list' || editor) && (kind !== 'edit' || workflow.value));
        },
        fullTitle: (mailbox, item) => ({ list: item.label, new: label('new_workflow') }[kind] ?? workflow.value.name) + ' - ' + mailbox.name,
        content: () => html`<div class="mailbox-settings-host"><${kind === 'list' ? WorkflowList : WorkflowForm} /></div>`,
    };
}

/**
 * All mailboxes' list, a new workflow or one (id), in place of one another, with a tab for each
 * mailbox (its Workflows, a page of its settings): the page's data as the server's page came with
 * it, else asked for; null for one there isn't.
 */
async function allPage(kind, id = null) {
    const mine = ++asked;
    addLabels('workflows');
    const seeded = seed('.app-workflows-data');
    let data = seeded && seeded.workflowPage === kind && seeded.workflowId === id ? seeded : null;
    if (!data) {
        const calls = [
            ['Workflow/get', { mailboxId: null, properties: LIST_PROPERTIES }, 'workflows'],
            ...(id ? [['Workflow/get', { mailboxId: null, ids: [id] }, 'workflow']] : []),
            ...(kind !== 'list' ? [['Workflow/editor', { mailboxId: null }, 'editor']] : []),
            ['Mailbox/get', { ids: null, properties: ['name', 'slug'] }, 'mailboxes'],
        ];
        const answers = await api(calls);
        if (mine !== asked) {
            return null;
        }
        data = { page: 'workflows', mailboxId: null, workflowPage: kind, workflowId: id, methodResponses: Object.values(answers) };
    }
    allOpen = true;
    allData.value = data;
    load();
    if (!workflows.value || (kind !== 'list' && !editor) || (kind === 'edit' && !workflow.value)) {
        return null;
    }
    const urls = appConfig().urls;
    let mailboxes = [];
    try {
        mailboxes = result(byId(data.methodResponses), 'mailboxes').list;
    } catch (error) {
        mailboxes = [];
    }
    const title = { list: label('workflows'), new: label('new_workflow') }[kind] ?? workflow.value.name;
    return {
        title: label('workflows'),
        fullTitle: title + ' - ' + label('all_mailboxes'),
        pane: {
            key: 'workflows:' + kind + ':' + id, title: label('workflows'), width: kind === 'list' ? 'narrow' : 'medium',
            tabs: [
                { href: urls.workflows, text: label('all_mailboxes'), current: true },
                ...mailboxes.map(mailbox => ({ href: urls.mailbox_workflows.replace(':id', encodeURIComponent(mailbox.slug)), text: mailbox.name })),
            ],
            tabsLabel: label('workflows'),
            content: html`<div class="page-content"><${kind === 'list' ? WorkflowList : WorkflowForm} /></div>`,
        },
    };
}

/**
 * The addresses drawn here: a mailbox's list, a new workflow and one, in place of the mailbox's
 * other pages; all mailboxes', in place of one another.
 */
export function routes() {
    const urls = appConfig().urls;
    const numeric = id => /^\d+$/.test(id);
    mailboxRoute(urls.mailbox_workflows, workflowsPage('list'));
    mailboxRoute(urls.mailbox_workflow_new, workflowsPage('new'));
    mailboxRoute(urls.mailbox_workflow, ({ workflow: id }) => workflowsPage('edit', id), () => false, ({ workflow: id }) => numeric(id));
    const place = () => 'workflows';
    route(urls.workflows, () => allPage('list'), null, place);
    route(urls.workflow_new, () => allPage('new'), null, place);
    route(urls.workflow, ({ workflow: id }) => allPage('edit', id), ({ workflow: id }) => numeric(id), place);
}

/** Workflows: automatic ones, then manual ones, each in their order. */
function WorkflowList() {
    const data = load();
    // The list's own (a workflow's page shares its place in the mailbox's pages).
    return data && data.workflowPage === 'list' && workflows.value ? html`<${List} data=${data} />` : null;
}

function List({ data }) {
    const all = workflows.value;
    const mailboxId = data.mailboxId;
    const level = item => all.filter(one => one.type === item.type);
    // A type's workflows in a new order: saved, then the list again.
    const sort = async ids => {
        try {
            const answers = await api([
                ['Workflow/sort', { mailboxId, ids }, 's'],
                ['Workflow/get', { mailboxId, properties: LIST_PROPERTIES }, 'g'],
            ]);
            result(answers, 's');
            workflows.value = result(answers, 'g').list;
        } catch (error) {
            toast(label('error_occurred'), 'danger');
        }
    };
    const { move, handle, rowClass, rowProps } = useOrder({ level, sort, row: id => '.order-row[data-workflow_id="' + id + '"]' });

    // All mailboxes' run first: where they are, for admins.
    const global = globalCount ? html`<p class="f-help workflows-global">${label('global_first', { count: globalCount })}
        ${appConfig().is_admin && html` <a href=${appConfig().urls.workflows}>${label('all_mailboxes')}</a>`}</p>` : null;
    const newButton = html`<a class="f-button" id="workflows-new" href=${listUrl(data) + '/new'} onClick=${go}>${label('new_workflow')}</a>`;
    if (!all.length) {
        return html`<div class="settings-form">
            ${global}
            <${EmptyState} icon=${html`<${Icon} name="arrow-left-right" />`} actions=${newButton}>${label('workflows_empty')}<//>
        </div>`;
    }
    const types = TYPES.filter(type => all.some(one => one.type === type));
    return html`<div class="settings-form">
        <div class="f-row">${newButton}</div>
        ${global}
        ${types.map((type, index) => {
            const items = level({ type });
            return html`<${FormSection} key=${type} title=${label(type)} level=${3} footer=${index === types.length - 1 ? label('workflows_order') : null}>
                ${items.map((item, at) => html`<div key=${item.id} class=${'f-form-row order-row' + rowClass(item)} data-workflow_id=${item.id} ...${rowProps(item)}>
                    <span class="order-row__main">
                        <span class="order-row__handle" title=${label('drag_order')} aria-hidden="true" ...${handle}><${Icon} name="menu" /></span>
                        <a class="order-row__link" href=${listUrl(data) + '/' + item.id} onClick=${go} draggable="false">
                            <span class="order-row__name">${item.name}</span>
                        </a>
                    </span>
                    ${!item.isComplete ? html`<${Badge} tone="warning">${label('incomplete')}<//>` : !item.isActive && html`<${Badge}>${label('inactive')}<//>`}
                    ${item.ranOn !== null && html`<span class="f-help">${label('ran_on', { count: item.ranOn })}</span>`}
                    ${items.length > 1 && html`<${Menu} title=${item.name} trigger=${html`<${Icon} name="ellipsis" />`}
                        triggerProps=${{ class: 'f-button--ghost f-button--icon f-button--small', 'aria-label': label('more_for', { name: item.name }), title: label('more') }}>
                        <${MenuItem} disabled=${at === 0} onClick=${() => move(item, -1)}>${label('move_up')}<//>
                        <${MenuItem} disabled=${at === items.length - 1} onClick=${() => move(item, 1)}>${label('move_down')}<//>
                    <//>`}
                </div>`)}
            <//>`;
        })}
    </div>`;
}

/** A workflow, or a new one: saved with its button, then the list. */
function WorkflowForm() {
    const data = load();
    if (!data || data.workflowPage === 'list' || !workflows.value || !editor || (data.workflowPage === 'edit' && !workflow.value)) {
        return null;
    }
    return html`<${Form} key=${workflow.value ? workflow.value.id : 'new'} data=${data} current=${data.workflowPage === 'edit' ? workflow.value : null} />`;
}

let rowKey = 0;

/** A condition or an action by its type (choices.conditions or .actions), or null. */
function itemOf(config, type) {
    for (const group of Object.values(config || {})) {
        if (type && group.items && Object.prototype.hasOwnProperty.call(group.items, type)) {
            return group.items[type];
        }
    }
    return null;
}

/** Reply, email to the customer, forward, note: the email's fields, with their defaults. */
function makeEmail(type, value) {
    const email = { to: '', cc: '', bcc: '', subject: '', body: '', ...(value && typeof value === 'object' ? value : {}) };
    email.no_signature = !!email.no_signature && email.no_signature !== '0';
    const histories = type === 'forward' ? ['last', 'full'] : ['', 'none', 'last', 'full'];
    if (!email.conv_history || !histories.includes(email.conv_history)) {
        email.conv_history = type === 'email_customer' ? 'none' : (type === 'forward' ? 'full' : '');
    }
    // Sender name: Assignee or Mailbox (replies only), Mailbox, the Workflow user (Actions::SENDER_*).
    const senders = type === 'reply' ? ['1', '2', '3'] : ['2', '3'];
    email.sender_name = String(email.sender_name || '');
    if (!senders.includes(email.sender_name)) {
        email.sender_name = type === 'reply' ? '1' : '2';
    }
    // Markdown, unless the text was written in rich text before.
    email.markdown = email.body_markdown != null || !String(email.body || '').trim();
    email.text = (email.markdown ? email.body_markdown : email.body) || '';
    return email;
}

/** A row's state from its stored data ({type, operator, value}): the choices the editor shows. */
function makeRow(config, stored) {
    const row = { key: ++rowKey, type: stored.type || '', operator: '', value: '', number: '', metric: 'd', email: null };
    const item = itemOf(config, row.type);
    if (!item) {
        return row;
    }
    const value = stored.value;
    if (item.operators) {
        const operators = Object.keys(item.operators);
        row.operator = operators.includes(String(stored.operator)) ? String(stored.operator) : operators[0];
    }
    if (item.values_type === 'date') {
        row.number = value && value.number ? String(value.number) : '';
        row.metric = value && value.metric ? value.metric : 'd';
    } else if (item.values_type === 'email') {
        row.email = makeEmail(row.type, value);
    } else if (item.values && item.values.length) {
        const choices = item.values.map(pair => pair[0]);
        if (item.multiple) {
            row.value = [].concat(value ?? []).map(String).filter(choice => choices.includes(choice));
        } else {
            row.value = value !== undefined && value !== null && choices.includes(String(value)) ? String(value) : choices[0];
        }
    } else if (!item.values) {
        row.value = typeof value === 'string' ? value : '';
    }
    return row;
}

/** An editor's groups from stored ones: at least one, with a row. */
function makeGroups(config, stored) {
    return (stored && stored.length ? stored : [[{}]]).map(rows => ({ key: ++rowKey, rows: (rows.length ? rows : [{}]).map(one => makeRow(config, one)) }));
}

/** An email action's value: the fields it has, filled in. */
function emailValue(row) {
    const email = {};
    const type = row.type;
    const fields = [...(type === 'forward' ? ['to'] : []), ...(type !== 'note' ? ['cc', 'bcc'] : []), ...(type === 'email_customer' ? ['subject'] : [])];
    for (const name of fields) {
        if (row.email[name]) {
            email[name] = row.email[name];
        }
    }
    email[row.email.markdown ? 'body_markdown' : 'body'] = row.email.text;
    if ((type === 'reply' || type === 'email_customer') && row.email.no_signature) {
        email.no_signature = '1';
    }
    if (type !== 'note') {
        for (const name of ['conv_history', 'sender_name']) {
            if (row.email[name] !== '') {
                email[name] = row.email[name];
            }
        }
    }
    return email;
}

/** The groups of an editor as stored: [[{type, operator, value}, ...], ...]; rows without a type left out. */
function stored(config, groups) {
    return groups.map(group => group.rows.flatMap(row => {
        const item = itemOf(config, row.type);
        if (!item) {
            return [];
        }
        const one = { type: row.type };
        if (item.operators) {
            one.operator = row.operator;
        }
        if (item.values_type === 'date') {
            one.value = { number: String(row.number ?? ''), metric: row.metric };
        } else if (item.values_type === 'email') {
            one.value = emailValue(row);
        } else if (item.values && item.values.length) {
            one.value = item.multiple ? [...row.value] : row.value;
        } else if (!item.values) {
            one.value = row.value;
        }
        return [one];
    })).filter(rows => rows.length);
}

function Form({ data, current }) {
    const choices = editor;
    const mailboxId = data.mailboxId;
    const list = listUrl(data);
    const [name, setName] = useState(current ? current.name : '');
    const [type, setType] = useState(current ? current.type : 'automatic');
    const [isActive, setActive] = useState(current ? current.isActive : true);
    const [maxExecutions, setMaxExecutions] = useState(String(current ? current.maxExecutions : 1));
    const [applyToPrevious, setApplyToPrevious] = useState(current ? current.applyToPrevious : false);
    const [conditions, setConditions] = useState(() => makeGroups(choices.conditions, current && current.conditions));
    const [actions, setActions] = useState(() => makeGroups(choices.actions, current && current.actions));
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(null);
    useEffect(() => {
        if (!current) {
            document.getElementById('workflow_name').focus();
        }
    }, []);
    const automatic = type === 'automatic';

    const submit = async event => {
        event.preventDefault();
        if (busy) {
            return;
        }
        setBusy('save');
        const properties = {
            name, type, isActive, applyToPrevious,
            maxExecutions: /^\d+$/.test(maxExecutions.trim()) ? Number(maxExecutions) : null,
            conditions: automatic ? stored(choices.conditions, conditions) : [],
            actions: stored(choices.actions, actions),
        };
        let refused = null;
        try {
            const answers = await api([['Workflow/set', current ? { mailboxId, update: { [current.id]: properties } } : { mailboxId, create: { workflow: properties } }, 's']]);
            const answer = result(answers, 's');
            refused = current ? (answer.notUpdated && answer.notUpdated[current.id]) || null : (answer.notCreated && answer.notCreated.workflow) || null;
        } catch (error) {
            refused = { description: label('error_occurred') };
        }
        setBusy(null);
        setErrors(refused && refused.messages ? refused.messages : {});
        if (!refused) {
            navigate(list, label(automatic && isActive && applyToPrevious ? 'workflow_saved_existing' : 'workflow_saved'));
            return;
        }
        if (!refused.messages) {
            toast(why(refused), 'danger');
            return;
        }
        const first = ['name', 'maxExecutions', 'conditions', 'actions'].find(property => refused.messages[property]);
        const target = document.getElementById({ name: 'workflow_name', maxExecutions: 'workflow_max_executions', conditions: 'workflow_conditions-error', actions: 'workflow_actions-error' }[first]);
        target && target.focus();
    };
    const remove = async () => {
        if (!(await confirm({ title: label('delete_workflow'), confirm: label('delete'), tone: 'danger' }))) {
            return;
        }
        setBusy('delete');
        try {
            const answer = result(await api([['Workflow/set', { mailboxId, destroy: [current.id] }, 's']]), 's');
            if (answer.notDestroyed && answer.notDestroyed[current.id]) {
                throw new Error();
            }
        } catch (error) {
            setBusy(null);
            toast(label('error_occurred'), 'danger');
            return;
        }
        navigate(list, label('workflow_deleted'));
    };

    return html`<form id="page-form" class="settings-form workflow-form" onSubmit=${submit}>
        <${FormSection} title=${current ? current.name : label('new_workflow')} level=${3}
            footer=${current && current.ranOn !== null ? label('ran_on', { count: current.ranOn }) : null}>
            <${Field} label=${label('name')} for="workflow_name" layout="row" error=${errors.name || null}>
                <input class="f-input" id="workflow_name" maxLength="75" required value=${name}
                    aria-invalid=${errors.name ? 'true' : undefined} aria-describedby=${described('workflow_name', false, errors.name)}
                    onInput=${event => setName(event.currentTarget.value)} />
            <//>
            <${Field} label=${label('workflow_type')} for="workflow_type" layout="row" description=${label(automatic ? 'automatic_help' : 'manual_help')}>
                <${Select} id="workflow_type" value=${type} aria-describedby="workflow_type-description" onChange=${event => setType(event.currentTarget.value)}>
                    ${TYPES.map(one => html`<option key=${one} value=${one}>${label(one)}</option>`)}
                <//>
            <//>
            <${Field} label=${label('workflow_active')} for="workflow_active" layout="row">
                <${Switch} id="workflow_active" checked=${isActive} onChange=${event => setActive(event.currentTarget.checked)} />
            <//>
            ${automatic && html`
                <${Field} label=${label('max_executions')} for="workflow_max_executions" layout="row" description=${label('max_executions_help')} error=${errors.maxExecutions || null}>
                    <input class="f-input workflow-form__number" type="number" id="workflow_max_executions" min="1" max="1000000" required value=${maxExecutions}
                        aria-invalid=${errors.maxExecutions ? 'true' : undefined} aria-describedby=${described('workflow_max_executions', true, errors.maxExecutions)}
                        onInput=${event => setMaxExecutions(event.currentTarget.value)} />
                <//>
                <div class="f-choice">
                    <label class="f-check"><input type="checkbox" role="checkbox" id="workflow_apply_to_previous" checked=${applyToPrevious}
                        aria-describedby="workflow_apply_to_previous-choice-description" onChange=${event => setApplyToPrevious(event.currentTarget.checked)} />
                        <span>${label('existing_conversations')}</span></label>
                    <p class="f-help f-choice__description" id="workflow_apply_to_previous-choice-description">${label('existing_help')}</p>
                </div>
                ${applyToPrevious && html`<${Alert} tone="warning">${label('existing_warning')}<//>`}`}
        <//>
        ${automatic && html`<${FormSection} title=${label('conditions')} level=${3} footer=${label('conditions_help')}>
            <${RowsEditor} mode="conditions" config=${choices.conditions} groups=${conditions} setGroups=${setConditions} choices=${choices} error=${errors.conditions} />
        <//>`}
        <${FormSection} title=${label('workflow_actions')} level=${3} footer=${label('actions_help')}>
            <${RowsEditor} mode="actions" config=${choices.actions} groups=${actions} setGroups=${setActions} choices=${choices} error=${errors.actions} />
        <//>
        ${current && html`<${FormSection} title=${label('danger_zone')} level=${3}>
            <div class="f-form-row">
                <p class="f-help">${label('delete_workflow')}</p>
                <${Button} variant="danger" aria-busy=${busy === 'delete' ? 'true' : undefined} onClick=${remove}>${label('delete')}<//>
            </div>
        <//>`}
        <footer class="f-form-row settings-form__actions">
            <a class="f-button f-button--ghost" href=${list} onClick=${go}>${label('cancel')}</a>
            <${Button} type="submit" variant="primary" aria-busy=${busy === 'save' ? 'true' : undefined}>${label('save')}<//>
        </footer>
    </form>`;
}

/**
 * The conditions (AND groups of OR rows) or actions (a row each) of the form: each row's type, its
 * operator and value, an email's fields; rows added and removed.
 */
function RowsEditor({ mode, config, groups, setGroups, choices, error }) {
    const conditions = mode === 'conditions';
    const changeRow = (group, row, patch) => setGroups(now => now.map(one => one.key !== group.key ? one
        : { ...one, rows: one.rows.map(each => each.key !== row.key ? each : { ...each, ...patch }) }));
    const setRowType = (group, row, type) => setGroups(now => now.map(one => one.key !== group.key ? one
        : { ...one, rows: one.rows.map(each => each.key !== row.key ? each : { ...makeRow(config, { type }), key: each.key }) }));
    const removeRow = (group, row) => setGroups(now => now.map(one => one.key !== group.key ? one : { ...one, rows: one.rows.filter(each => each.key !== row.key) })
        .filter(one => one.rows.length));
    const addRow = group => setGroups(now => now.map(one => one.key !== group.key ? one : { ...one, rows: [...one.rows, makeRow(config, {})] }));
    const addGroup = () => setGroups(now => [...now, { key: ++rowKey, rows: [makeRow(config, {})] }]);

    return html`<div class="wf-editor" id=${'workflow_' + mode}>
        ${error && html`<p class="f-error" id=${'workflow_' + mode + '-error'} tabIndex="-1">${error}</p>`}
        ${groups.map((group, index) => html`<div key=${group.key} class="wf-group-wrap">
            ${index > 0 && html`<div class="wf-joint" aria-hidden="true">${label('and')}</div>`}
            <div class="f-card wf-group">
                ${group.rows.map((row, at) => html`<div key=${row.key}>
                    ${at > 0 && html`<div class="wf-joint" aria-hidden="true">${label('or')}</div>`}
                    <${Row} mode=${mode} config=${config} row=${row} choices=${choices}
                        change=${patch => changeRow(group, row, patch)} setType=${type => setRowType(group, row, type)} remove=${() => removeRow(group, row)} />
                </div>`)}
                ${conditions && html`<div><${Button} size="small" variant="ghost" onClick=${() => addRow(group)}>${label('add_or')}<//></div>`}
            </div>
        </div>`)}
        <div><${Button} size="small" onClick=${addGroup}>${label(conditions ? 'add_and' : 'add_action')}<//></div>
    </div>`;
}

/** A condition or an action: its type, operator, value; an email action's fields under it. */
function Row({ mode, config, row, choices, change, setType, remove }) {
    const item = itemOf(config, row.type);
    const select = label(mode === 'conditions' ? 'select_condition' : 'select_action');
    const operator = item && item.operators ? item.operators[row.operator] : null;
    const valueLabel = item ? item.title + (operator ? ': ' + operator : '') : '';
    let value = null;
    if (item && item.values_type === 'date') {
        value = html`<input class="f-input wf-number" type="number" min="1" value=${row.number} aria-label=${valueLabel}
            onInput=${event => change({ number: event.currentTarget.value })} />
            <${Select} value=${row.metric} aria-label=${valueLabel} onChange=${event => change({ metric: event.currentTarget.value })}>
                <option value="i">${label('minutes')}</option>
                <option value="h">${label('hours')}</option>
                <option value="d">${label('days')}</option>
            <//>`;
    } else if (item && item.values_type !== 'email' && item.values && item.values.length && item.multiple) {
        value = html`<span class="wf-choices" role="group" aria-label=${valueLabel}>
            ${item.values.map(([key, title]) => html`<label class="f-check" key=${key}><input type="checkbox" role="checkbox" checked=${row.value.includes(key)}
                onChange=${event => change({ value: event.currentTarget.checked ? [...row.value, key] : row.value.filter(one => one !== key) })} /><span>${title}</span></label>`)}
        </span>`;
    } else if (item && item.values_type !== 'email' && item.values && item.values.length) {
        value = html`<${Select} value=${row.value} aria-label=${valueLabel} onChange=${event => change({ value: event.currentTarget.value })}>
            ${item.values.map(([key, title]) => html`<option key=${key} value=${key}>${title}</option>`)}
        <//>`;
    } else if (item && item.values_type !== 'email' && !item.values) {
        value = html`<input class="f-input wf-text" value=${row.value} placeholder=${item.placeholder || ''} aria-label=${valueLabel}
            onInput=${event => change({ value: event.currentTarget.value })} />`;
    }

    return html`<div class="wf-row">
        <div class="wf-row__fields">
            <${Select} value=${row.type} aria-label=${select} onChange=${event => setType(event.currentTarget.value)}>
                <option value="">${select}</option>
                ${Object.entries(config).map(([key, group]) => {
                    const options = Object.entries(group.items || {}).map(([type, one]) => html`<option key=${type} value=${type}>${one.title}</option>`);
                    return group.title ? html`<optgroup key=${key} label=${group.title}>${options}</optgroup>` : options;
                })}
            <//>
            ${item && item.operators && html`<${Select} value=${row.operator} aria-label=${item.title} onChange=${event => change({ operator: event.currentTarget.value })}>
                ${Object.entries(item.operators).map(([key, title]) => html`<option key=${key} value=${key}>${title}</option>`)}
            <//>`}
            ${value}
            <button type="button" class="f-button f-button--ghost f-button--icon f-button--small wf-remove" aria-label=${label('remove')} title=${label('remove')}
                onClick=${remove}><${Icon} name="x" aria-hidden="true" /></button>
        </div>
        ${item && item.values_type === 'email' && row.email && html`<${EmailFields} row=${row} choices=${choices} change=${change} />`}
    </div>`;
}

/** Reply, email to the customer, forward, note: the email's fields. */
function EmailFields({ row, choices, change }) {
    const Editor = useEditorModule()?.Editor;
    const email = row.email;
    const type = row.type;
    const id = 'wf-' + row.key;
    const set = patch => change({ email: { ...email, ...patch } });
    const toMarkdown = () => {
        const value = switchToMarkdown(id + '-body');
        if (value !== null) {
            set({ markdown: true, text: value });
        }
    };
    const text = (name, title) => html`<${Field} label=${title} for=${id + '-' + name} layout="row">
        <input class="f-input" id=${id + '-' + name} value=${email[name] || ''} onInput=${event => set({ [name]: event.currentTarget.value })} />
    <//>`;
    return html`<div class="wf-email">
        ${type === 'forward' && text('to', label('to'))}
        ${type !== 'note' && text('cc', label('cc'))}
        ${type !== 'note' && text('bcc', label('bcc'))}
        ${type === 'email_customer' && text('subject', label('subject'))}
        <${Field} label=${label('message')} for=${id + '-body'}>
            <div aria-busy=${!Editor ? 'true' : undefined}>
                ${Editor && html`<${Editor} id=${id + '-body'} value=${email.text} mode=${email.markdown ? 'markdown' : 'rich'} rows=${6}
                    messages=${editorMessages()} extras=${varsMenu(choices.editorVars, id + '-body')} wrapper=${{ class: 'tallport-editor', 'data-upload': 'page' }}
                    onInput=${event => set({ text: event.currentTarget.value })} />`}
            </div>
        <//>
        ${!email.markdown && Editor && html`<div class="f-row editor-switch">
            <${Button} size="small" onClick=${toMarkdown} aria-describedby=${id + '-switch-note'}>${label('switch_markdown')}<//>
            <span class="f-help" id=${id + '-switch-note'}>${label('before_markdown')}</span>
        </div>`}
        ${(type === 'reply' || type === 'email_customer') && html`<div class="f-choice">
            <label class="f-check"><input type="checkbox" role="checkbox" checked=${email.no_signature}
                onChange=${event => set({ no_signature: event.currentTarget.checked })} /><span>${label('without_signature')}</span></label>
        </div>`}
        ${type !== 'note' && html`
            <${Field} label=${label('conv_history')} for=${id + '-history'} layout="row">
                <${Select} id=${id + '-history'} value=${email.conv_history} onChange=${event => set({ conv_history: event.currentTarget.value })}>
                    ${type !== 'forward' && html`<option value="">${label('use_global_setting')}</option>`}
                    ${type !== 'forward' && html`<option value="none">${label('history_none')}</option>`}
                    <option value="last">${label('last_message')}</option>
                    <option value="full">${label('full_history')}</option>
                <//>
            <//>
            <${Field} label=${label('sender_name')} for=${id + '-sender'} layout="row">
                <${Select} id=${id + '-sender'} value=${email.sender_name} onChange=${event => set({ sender_name: event.currentTarget.value })}>
                    ${type === 'reply' && html`<option value="1">${label('sender_assignee')}</option>`}
                    <option value="2">${label('sender_mailbox')}</option>
                    <option value="3">${label('sender_workflow')}</option>
                <//>
            <//>`}
    </div>`;
}
