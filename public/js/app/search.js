import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import {
    Avatar, Button, Checkbox, Combobox, DateField, Disclosure, EmptyState, Field, ItemLink, ItemList, Menu, MenuCheckbox, MenuLink,
    Search as SearchField, Select,
} from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, byId, ref, result } from './api.js';
import * as store from './store.js';
import { selected } from './list.js';
import { Results } from './results.js';
import { go, route, seed } from './router.js';

/*
 * The search page (conversations/search): what the user searches for (its operators too,
 * App\Search\SearchQuery), the filters chosen from the Filters menu, and what's found: the
 * conversations (a page at a time, the words found marked in their excerpts) and the customers,
 * each a tab with its count. Drawn by router.js (routes()): a search is an address
 * (/search?q=…&f[…]=…&mode=customers), drawn in place (Conversation/query with text,
 * SearchSnippet/get, Customer/query), so Back and a reload show the same; the first results come
 * with the page (BrowserApp::searchData()). A conversation's number (#123) opens it. The last
 * searches are kept in the browser (recent()).
 */

const RECENT_KEY = 'tallport.search.recent';
const RECENT = 4;

/** The filters, in the menu's order: [key in the address (f[key]), label]. */
const FILTERS = [
    ['assigned', 'assigned_filter'], ['customer', 'customer'], ['mailbox', 'mailbox_field'], ['status', 'status'], ['state', 'state'],
    ['subject', 'subject'], ['attachments', 'attachments'], ['attachment name', 'attachment_name'], ['type', 'type'], ['body', 'body'],
    ['number', 'number'], ['following', 'following'], ['id', 'id'], ['after', 'after'], ['before', 'before'],
];
/** What the results can be sorted by, else best match first: [property, label]. */
const SORTS = { activity: ['lastActivityAt', 'last_activity'], sent: ['lastSentAt', 'date_sent'], number: ['number', 'number'], subject: ['subject', 'conversation'] };
/** Customers are filtered by mailbox only. */
const CUSTOMER_FILTERS = ['mailbox'];
const UNASSIGNED = '-1';

/** The searches made last, newest first. */
function recent() {
    try {
        return JSON.parse(localStorage.getItem(RECENT_KEY) || '[]').filter(text => typeof text === 'string');
    } catch (error) {
        return [];
    }
}

function remember(text) {
    if (!text) {
        return;
    }
    try {
        localStorage.setItem(RECENT_KEY, JSON.stringify([text].concat(recent().filter(other => other !== text)).slice(0, RECENT)));
    } catch (error) {
        // Not kept.
    }
}

/**
 * The filters as the address has them (f[key]) from Conversation/query's conditions, and back
 * (as BrowserApp::searchFilter()): { key: value } with values as the fields hold them.
 */
function fromConditions(conditions) {
    const f = {};
    for (const [name, value] of Object.entries(conditions)) {
        switch (name) {
            case 'assigneeId': f.assigned = value === null ? UNASSIGNED : value; break;
            case 'customerId': f.customer = value; break;
            case 'mailboxId': f.mailbox = value; break;
            case 'statuses': f.status = value.map(String); break;
            case 'states': f.state = value.map(String); break;
            case 'attachmentName': f['attachment name'] = value; break;
            case 'hasAttachment': f.attachments = value ? 'yes' : 'no'; break;
            case 'isFollowing': f.following = 'yes'; break;
            default: f[name] = String(value);
        }
    }
    return f;
}

function toConditions(f, keys) {
    const conditions = {};
    for (const [key, value] of Object.entries(f)) {
        if (!keys.includes(key) || value === '' || value === null || (Array.isArray(value) && !value.length)) {
            continue;
        }
        switch (key) {
            case 'assigned': conditions.assigneeId = value === UNASSIGNED ? null : value; break;
            case 'customer': conditions.customerId = value; break;
            case 'mailbox': conditions.mailboxId = value; break;
            case 'status': conditions.statuses = value.map(Number); break;
            case 'state': conditions.states = value.map(Number); break;
            case 'attachment name': conditions.attachmentName = value.trim(); break;
            case 'attachments': conditions.hasAttachment = value === 'yes'; break;
            case 'following': conditions.isFollowing = true; break;
            case 'type': conditions.type = Number(value); break;
            case 'number':
            case 'id':
                if (/^\d+$/.test(value.trim())) {
                    conditions[key] = Number(value.trim());
                }
                break;
            default:
                if (value.trim()) {
                    conditions[key] = value.trim();
                }
        }
    }
    return conditions;
}

/** The address of a search. */
function address({ text, f, mode }) {
    const params = new URLSearchParams();
    params.set('q', text);
    for (const [key, value] of Object.entries(f)) {
        if (Array.isArray(value)) {
            value.forEach(one => params.append('f[' + key + '][]', one));
        } else if (value !== '' && value !== null) {
            params.set('f[' + key + ']', value);
        }
    }
    if (mode === 'customers') {
        params.set('mode', 'customers');
    }
    return appConfig().urls.search + '?' + params.toString();
}

/** A search from an address's query. */
function fromAddress(query) {
    const params = new URLSearchParams(query);
    const f = {};
    for (const [name, value] of params) {
        const match = /^f\[([^\]]+)\](\[\])?$/.exec(name);
        if (match) {
            if (match[2]) {
                f[match[1]] = (f[match[1]] || []).concat([value]);
            } else {
                f[match[1]] = value;
            }
        }
    }
    return { text: (params.get('q') || '').trim(), f, mode: params.get('mode') === 'customers' ? 'customers' : 'conversations' };
}

/** The calls that search: the conversations (from position, sorted) with their excerpts, and the customers. */
function calls({ text, f }, page, { conversations = 0, customers = 0, onlyConversations = false, onlyCustomers = false, sort = null } = {}) {
    const filter = { text, ...toConditions(f, FILTERS.map(([key]) => key)) };
    const customerFilter = { text, ...toConditions(f, CUSTOMER_FILTERS) };
    const ids = ref('query', 'Conversation/query', '/ids');
    return [
        ...(onlyCustomers ? [] : [
            ['Conversation/query', { filter, position: conversations, limit: page, calculateTotal: true, ...(sort ? { sort: [{ property: SORTS[sort.field][0], isAscending: sort.ascending }] } : {}) }, 'query'],
            ['Conversation/get', { '#ids': ids }, 'conversations'],
            ['SearchSnippet/get', { filter, '#conversationIds': ids }, 'snippets'],
        ]),
        ...(onlyConversations ? [] : [
            ['Customer/query', { filter: customerFilter, position: customers, limit: page, calculateTotal: true }, 'customerQuery'],
            ['Customer/get', { '#ids': ref('customerQuery', 'Customer/query', '/ids'), properties: ['id', 'name', 'initials', 'photoUrl', 'emails', 'phones'] }, 'customers'],
        ]),
    ];
}

/** What a search found, from its responses (more: added to what's shown). */
function found(responses, was = null) {
    const take = (id, fallback) => {
        try {
            return result(responses, id);
        } catch (error) {
            return fallback;
        }
    };
    const query = take('query', null);
    const customerQuery = take('customerQuery', null);
    if (query) {
        store.put(take('conversations', { list: [] }).list);
    }
    const snippets = {};
    for (const snippet of take('snippets', { list: [] }).list) {
        snippets[snippet.conversationId] = snippet.preview;
    }
    return {
        conversations: query
            ? { ids: (was ? was.conversations.ids : []).concat(query.ids), total: query.total, loading: false }
            : (was ? was.conversations : { ids: [], total: 0, loading: false }),
        snippets: { ...(was ? was.snippets : {}), ...snippets },
        customers: customerQuery
            ? { ids: (was ? was.customers.ids : []).concat(customerQuery.ids), total: customerQuery.total, loading: false, list: { ...(was ? was.customers.list : {}), ...Object.fromEntries(take('customers', { list: [] }).list.map(customer => [customer.id, customer])) } }
            : (was ? was.customers : { ids: [], total: 0, loading: false, list: {} }),
    };
}

/** A customer to choose (the Customer filter): searched by name or email as the user types. */
export function CustomerPicker({ id, name, value, chosen, exclude = null, required = false, placeholder, onChange }) {
    const [options, setOptions] = useState(chosen ? [chosen] : []);
    const asked = useRef(0);
    const suggest = async event => {
        const text = (event.detail.query || '').trim();
        if (text.length < 2) {
            return;
        }
        const ask = ++asked.current;
        try {
            const responses = await api([
                ['Customer/query', { filter: { text }, limit: 20 }, 'q'],
                ['Customer/get', { '#ids': ref('q', 'Customer/query', '/ids'), properties: ['id', 'name', 'emails'] }, 'g'],
            ]);
            if (ask !== asked.current) {
                return;
            }
            const list = result(responses, 'g').list.filter(customer => customer.id !== exclude);
            // The chosen one stays.
            setOptions(options.filter(option => option.id === value).concat(list.filter(customer => customer.id !== value)));
        } catch (error) {
            // The options stay.
        }
    };
    const timer = useRef(null);
    return html`<${Combobox} id=${id} name=${name} search="server" required=${required} noMatches=${label('no_matches')} placeholder=${placeholder}
        wrapper=${{ 'onfruit-suggest': event => { clearTimeout(timer.current); timer.current = setTimeout(() => suggest(event), 250); } }}
        value=${value || ''} onChange=${event => onChange(event.currentTarget.value, options.find(option => option.id === event.currentTarget.value) || null)}>
        <option value="" hidden></option>
        ${options.map(customer => html`<option key=${customer.id} value=${customer.id}>${[customer.name, customer.emails && customer.emails[0] ? '<' + customer.emails[0].email + '>' : ''].filter(Boolean).join(' ')}</option>`)}
    <//>`;
}

/** Sort By: a date newest first, again the other way. */
function SortMenu({ sort, onSort }) {
    const arrow = sort ? (sort.ascending ? '↓' : '↑') : '';
    return html`<${Menu} title=${label('sort_by')} class="conv-list__sort" triggerProps=${{ class: 'f-button--ghost f-button--small' }}
        trigger=${sort ? label(SORTS[sort.field][1]) + ' ' + arrow : label('sort_by')}>
        ${Object.entries(SORTS).map(([field, [, name]]) => html`<${MenuLink} key=${field} href="#" class="conv-col-sort" aria-current=${sort && sort.field === field ? 'true' : undefined}
            onClick=${event => { event.preventDefault(); onSort(field); }}>${label(name)}${sort && sort.field === field ? ' ' + arrow : ''}<//>`)}
    <//>`;
}

/** A filter's field, removed with its button. */
function Filter({ name, f, data, chosenCustomer, set, remove }) {
    const value = f[name] ?? (name === 'status' || name === 'state' ? [] : '');
    const id = 'search-filter-' + name.replace(' ', '-');
    const title = label((FILTERS.find(([key]) => key === name) || [name, name])[1]);
    const options = (list, empty = true) => html`<${Select} id=${id} value=${value} onChange=${event => set(name, event.currentTarget.value)}>
        ${empty && html`<option value=""></option>`}
        ${list.map(([code, text]) => html`<option key=${code} value=${String(code)}>${text}</option>`)}
    <//>`;
    const codes = list => html`<fieldset class="f-fieldset">
        <legend>${title}</legend>
        ${list.map(([code, text]) => html`<${Checkbox} key=${code} name=${'f[' + name + '][]'} value=${String(code)} checked=${value.includes(String(code))}
            onChange=${event => set(name, event.currentTarget.checked ? value.concat([String(code)]) : value.filter(other => other !== String(code)))}>${text}<//>`)}
    </fieldset>`;
    const field = control => html`<${Field} label=${title} control=${id}>${control}<//>`;
    let control;
    switch (name) {
        case 'assigned':
            control = field(options([[UNASSIGNED, label('unassigned')]].concat(Object.values(store.users.value).map(user => [user.id, user.name]))));
            break;
        case 'customer':
            control = field(html`<${CustomerPicker} id=${id} name="f[customer]" value=${value} chosen=${chosenCustomer} onChange=${(customerId, chosen) => set(name, chosen || (customerId ? { id: customerId } : null))} />`);
            break;
        case 'mailbox':
            control = field(options(Object.values(store.mailboxes.value).map(mailbox => [mailbox.id, mailbox.name])));
            break;
        case 'status':
            control = codes(Object.entries(appConfig().statuses).map(([code, status]) => [code, status.name]));
            break;
        case 'state':
            control = codes(data.states);
            break;
        case 'attachments':
            control = field(options([['yes', label('yes')], ['no', label('no')]]));
            break;
        case 'type':
            control = field(options(data.types));
            break;
        case 'following':
            control = field(options([['yes', label('yes')]]));
            break;
        case 'after':
        case 'before':
            control = field(html`<${DateField} id=${id} value=${value} onChange=${event => set(name, event.currentTarget.value)}
                labels=${{ choose: label('choose_date'), previous: label('previous_month'), next: label('next_month') }} />`);
            break;
        default:
            control = field(html`<input type="text" class="f-input" id=${id} value=${value} onInput=${event => set(name, event.currentTarget.value)} />`);
    }
    return html`<div class="search-filter" data-filter=${name}>
        ${control}
        <${Button} variant="ghost" size="small" class="f-button--icon search-filter__remove" onClick=${() => remove(name)}
            aria-label=${label('remove_filter')} title=${label('remove_filter')}><${Icon} name="x" /><//>
    </div>`;
}

/** The customers found: each a link to their profile. */
function Customers({ customers, onMore }) {
    const more = useRef();
    useEffect(() => {
        if (!more.current) {
            return undefined;
        }
        const observer = new IntersectionObserver(entries => entries.some(entry => entry.isIntersecting) && onMore(), { rootMargin: '400px 0px' });
        observer.observe(more.current);
        return () => observer.disconnect();
    }, [customers.ids.length, customers.loading]);
    const list = customers.ids.map(id => customers.list[id]).filter(Boolean);
    if (!list.length) {
        return customers.loading ? null : html`<${EmptyState} icon=${html`<${Icon} name="users" />`}>${label('no_customers')}<//>`;
    }
    const profile = id => appConfig().urls.customer.replace(':id', encodeURIComponent(id));
    return html`<${ItemList} class="search-customers" aria-label=${label('customers')}>
            ${list.map(customer => html`<li key=${customer.id}>
                <${ItemLink} href=${profile(customer.id)} variant="quiet" title=${customer.name}
                    leading=${html`<${Avatar} src=${customer.photoUrl}>${customer.initials}<//>`}
                    subtitle=${customer.emails[0] ? customer.emails[0].email : (customer.phones[0] ? customer.phones[0].value : null)} />
            </li>`)}
        <//>
        ${customers.ids.length < customers.total && !customers.loading && html`<div class="conv-list__more" ref=${more} aria-hidden="true"></div>`}`;
}

const normal = query => new URLSearchParams(query).toString();

/** Whether the search is drawn (its component), which then searches for each address itself. */
let searching = false;

/**
 * The search for an address: its first results as the page came with them, else asked for (with
 * the mailboxes and users its filters name).
 */
async function searchPage(params, url) {
    const query = normal(url.search);
    const wanted = fromAddress(query);
    let first = null;
    if (!searching) {
        const seeded = seed('.app-search-data');
        first = seeded ? byId(seeded.methodResponses) : await api([
            ['Mailbox/get', { ids: null }, 'mailboxes'],
            ['User/get', { ids: null }, 'users'],
            ...calls(wanted, appConfig().search.page),
            ...(wanted.f.customer ? [['Customer/get', { ids: [wanted.f.customer], properties: ['id', 'name', 'emails'] }, 'filterCustomer']] : []),
        ]);
    }
    return {
        title: (wanted.text ? wanted.text + ' - ' : '') + label('search'),
        main: { key: 'search', content: html`<${Search} first=${first} query=${query} />` },
    };
}

/** The address drawn here: the search. */
export function routes() {
    route(appConfig().urls.search, searchPage, null, () => 'app');
}

/** The search for its address's query: searched anew when another search's address is drawn. */
function Search({ first, query }) {
    const choices = appConfig().search;
    const [search, setSearch] = useState(() => fromAddress(query));
    // The filters shown (chosen from the menu, or given).
    const [shown, setShown] = useState(() => Object.keys(search.f));
    const [text, setText] = useState(search.text);
    const [results, setResults] = useState(() => found(first || {}));
    const [busy, setBusy] = useState(false);
    // Best match first until sorted (a new search starts so again).
    const [sort, setSort] = useState(null);
    const [chosenCustomer, setChosenCustomer] = useState(() => {
        try {
            return result(first, 'filterCustomer').list[0] || null;
        } catch (error) {
            return null;
        }
    });
    const asked = useRef(0);
    const ran = useRef(query);
    // The search the results are of.
    const applied = useRef(search);

    useEffect(() => {
        searching = true;
        try {
            store.putOthers({ mailboxes: result(first, 'mailboxes').list, users: result(first, 'users').list });
        } catch (error) {
            // Named as they are known.
        }
        remember(search.text);
        return () => {
            searching = false;
        };
    }, []);

    // Another address (a search made here, a tab, Back or Forward): that search, or only its tab.
    useEffect(() => {
        if (ran.current === query) {
            return;
        }
        ran.current = query;
        const wanted = fromAddress(query);
        if (address({ ...applied.current, mode: wanted.mode }) === address(wanted)) {
            setSearch(was => ({ ...was, mode: wanted.mode }));
            return;
        }
        setSearch(wanted);
        setText(wanted.text);
        setShown(Object.keys(wanted.f));
        run(wanted);
    }, [query]);

    /** A search's address: drawn (searched there), or searched again when it's this one. */
    function open(wanted) {
        if (normal(new URL(address(wanted), window.location.href).search) === ran.current) {
            run(wanted);
        } else {
            go(address(wanted));
        }
    }

    /** A search made: its results anew (sorted). */
    async function run(wanted, sorted = null) {
        const ask = ++asked.current;
        applied.current = wanted;
        selected.value = [];
        setSort(sorted);
        setBusy(true);
        setResults(was => ({ ...was, conversations: { ...was.conversations, loading: true }, customers: { ...was.customers, loading: true } }));
        try {
            const answer = await api(calls(wanted, choices.page, { sort: sorted }));
            if (ask !== asked.current) {
                return;
            }
            const now = found(answer);
            setResults(now);
            remember(wanted.text);
            // A conversation's number: that conversation.
            if (/^#\d+$/.test(wanted.text) && now.conversations.ids.length === 1 && !Object.keys(toConditions(wanted.f, FILTERS.map(([key]) => key))).length) {
                const conversation = store.conversation(now.conversations.ids[0]);
                if (conversation && '#' + conversation.number === wanted.text) {
                    window.location.href = appConfig().urls.conversation.replace(':id', conversation.id);
                }
            }
        } catch (error) {
            window.Tallport.toast(label('error'), 'danger');
            setResults(was => ({ ...was, conversations: { ...was.conversations, loading: false }, customers: { ...was.customers, loading: false } }));
        } finally {
            if (ask === asked.current) {
                setBusy(false);
            }
        }
    }

    /** The next page of conversations or customers. */
    async function more(kind) {
        const list = results[kind];
        if (list.loading || list.ids.length >= list.total) {
            return;
        }
        const ask = asked.current;
        setResults(was => ({ ...was, [kind]: { ...was[kind], loading: true } }));
        try {
            const answer = await api(calls(search, choices.page, kind === 'conversations'
                ? { conversations: list.ids.length, onlyConversations: true, sort }
                : { customers: list.ids.length, onlyCustomers: true }));
            if (ask === asked.current) {
                setResults(was => found(answer, was));
            }
        } catch (error) {
            setResults(was => ({ ...was, [kind]: { ...was[kind], loading: false } }));
        }
    }

    const submit = event => {
        event.preventDefault();
        const wanted = { ...search, text: text.trim() };
        setSearch(wanted);
        open(wanted);
    };
    const setFilter = (name, value) => {
        if (name === 'customer') {
            setChosenCustomer(value);
            value = value ? value.id : '';
        }
        setSearch(was => ({ ...was, f: { ...was.f, [name]: value } }));
    };
    const toggle = name => {
        if (shown.includes(name)) {
            removeFilter(name);
        } else {
            setShown(shown.concat([name]));
        }
    };
    // A filter removed: searched again without it when it had a value.
    const removeFilter = name => {
        setShown(shown.filter(other => other !== name));
        const had = search.f[name];
        const f = { ...search.f };
        delete f[name];
        const wanted = { ...search, f };
        setSearch(wanted);
        if (had !== undefined && had !== '' && !(Array.isArray(had) && !had.length)) {
            open(wanted);
        }
    };
    const sortBy = field => {
        let ascending = !['activity', 'sent'].includes(field);
        if (sort && sort.field === field) {
            ascending = !sort.ascending;
        }
        run(search, { field, ascending });
    };
    const tab = mode => event => {
        event.preventDefault();
        go(address({ ...search, mode }));
    };
    const keys = search.mode === 'customers' ? CUSTOMER_FILTERS : FILTERS.map(([key]) => key);
    const past = recent().filter(other => other !== search.text);
    const count = number => html` <span class="f-badge">${number.toLocaleString(appConfig().locale)}</span>`;
    return html`<div class="section-heading section-search">
            <h1 class="search-title">${label('search')}</h1>
            <form action=${appConfig().urls.search} onSubmit=${submit}>
                <div class="search-field f-row">
                    <${SearchField} name="q" value=${text} label=${label('search')} wrapper=${{ class: 'search-field__input' }} onInput=${event => setText(event.currentTarget.value)} />
                    <${Menu} title=${label('filters')} class="search-filters-menu" triggerProps=${{ class: 'f-button--ghost' }} trigger=${html`<${Icon} name="funnel" /> ${label('filters')}`}>
                        ${FILTERS.filter(([key]) => keys.includes(key)).map(([key, name]) => html`<${MenuCheckbox} key=${key} checked=${shown.includes(key)} onClick=${() => toggle(key)}>${label(name)}<//>`)}
                    <//>
                    <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('search')}<//>
                </div>
                <div id="search-filters">
                    ${shown.filter(name => keys.includes(name)).map(name => html`<${Filter} key=${name} name=${name} f=${search.f} data=${choices}
                        chosenCustomer=${chosenCustomer} set=${setFilter} remove=${removeFilter} />`)}
                </div>
                ${search.mode === 'conversations' && choices.indexed && html`<${Disclosure} title=${label('search_tips')} class="search-tips">
                    <p class="f-help">
                        <code>refund jacket</code> ${label('tip_words')}<br />
                        <code>"exact phrase"</code> ${label('tip_phrase')} · <code>-word</code> ${label('tip_without')}<br />
                        <code>from:</code> ${label('tip_sender')} · <code>to:</code> ${label('tip_recipient')} · <code>subject:</code> · <code>mailbox:</code><br />
                        <code>is:open</code> <code>is:pending</code> <code>is:closed</code> <code>is:spam</code> <code>is:mine</code> <code>is:unassigned</code> <code>is:following</code><br />
                        <code>has:attachment</code> · <code>attachment:invoice</code> · <code>after:2026-01-31</code> · <code>before:2026-03-01</code> · <code>#123</code> ${label('tip_number')}
                    </p>
                <//>`}
            </form>
            ${!text && past.length > 0 && html`<nav class="search-recent" aria-label=${label('recent')}>
                <h2 class="f-headline">${label('recent')}</h2>
                <${ItemList}>
                    ${past.map(other => html`<li key=${other}><${ItemLink} href=${address({ text: other, f: {}, mode: search.mode })} title=${other}
                        onClick=${event => { event.preventDefault(); const wanted = { text: other, f: {}, mode: search.mode }; setText(other); setShown([]); setSearch(wanted); open(wanted); }} /></li>`)}
                <//>
            </nav>`}
        </div>
        <div class="search-results">
            <nav class="f-section-nav search-tabs" aria-label=${label('search')}>
                <a href=${address({ ...search, mode: 'conversations' })} aria-current=${search.mode === 'conversations' ? 'page' : undefined} onClick=${tab('conversations')}>${label('conversations')}${count(results.conversations.total)}</a>
                <a href=${address({ ...search, mode: 'customers' })} aria-current=${search.mode === 'customers' ? 'page' : undefined} onClick=${tab('customers')}>${label('customers')}${count(results.customers.total)}</a>
            </nav>
            ${search.mode === 'conversations'
                ? html`<${Results} list=${results.conversations} snippets=${results.snippets} onMore=${() => more('conversations')}
                    header=${html`<${SortMenu} sort=${sort} onSort=${sortBy} />`} />`
                : html`<${Customers} customers=${results.customers} onMore=${() => more('customers')} />`}
        </div>`;
}
