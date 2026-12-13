import { signal } from '@preact/signals';
import { api, byId, ref, result } from './api.js';
import * as store from './store.js';

/*
 * What the open conversation's toolbar and customer inspector show besides the conversation: what
 * the user may do with it (Details/get), its customer (Customer/get) and their other conversations
 * in its mailbox (Conversation/query). Fetched in one request when it opens, again when its
 * paneVersion or customer changes, or after a change made here.
 */

// The app's codes (App\Conversation).
const STATUS_SPAM = 4;
const STATE_PUBLISHED = 2;
/** Previous conversations shown (Conversation::PREV_CONVERSATIONS_LIMIT). */
const PREVIOUS = 5;

const details = new Map();
const customers = new Map();
const loading = new Map();

/** Changes with every change, for what's drawn from these. */
export const detailsRevision = signal(0);

function changed() {
    detailsRevision.value++;
}

/**
 * A conversation's details ({ version, customerId, details, previous: { ids, total } }), or null
 * before they're known.
 */
export function detailsOf(id) {
    detailsRevision.value;
    return details.get(String(id)) || null;
}

/** A customer (Customer/get), or null before it's known. */
export function customerOf(id) {
    detailsRevision.value;
    return id ? customers.get(String(id)) || null : null;
}

/** Whether a conversation's details are being fetched. */
export function fetchingDetails(id) {
    detailsRevision.value;
    return loading.has(String(id));
}

/** A conversation's details as its paneVersion and customer have them: kept ones, else the server's. */
export function ensureDetails(id, { force = false } = {}) {
    id = String(id);
    const conversation = store.conversation(id);
    const have = details.get(id);
    if (!conversation || (!force && have && have.version === conversation.paneVersion && have.customerId === (conversation.customer.id || null))) {
        return Promise.resolve(have || null);
    }
    if (loading.has(id)) {
        return loading.get(id);
    }
    if (navigator.onLine === false) {
        return Promise.resolve(have || null);
    }
    const promise = fetchDetails(conversation).catch(() => have || null).finally(() => {
        loading.delete(id);
        changed();
    });
    loading.set(id, promise);
    changed();
    return promise;
}

/**
 * The calls for a conversation's details (BrowserApp::paneData() makes the same): what may be done
 * with it, its customer, and their other conversations as the page showed them (published ones in
 * its mailbox, not spam, newest first).
 */
function calls(conversation) {
    const customerId = conversation.customer.id || null;
    // This one may be among them.
    return [['Details/get', { ids: [conversation.id] }, 'd']].concat(customerId ? customerCalls(customerId, conversation.mailboxId, PREVIOUS + 1) : []);
}

/** A customer, and their conversations in a mailbox (the first of them). */
function customerCalls(customerId, mailboxId, limit) {
    return [
        ['Customer/get', { ids: [customerId] }, 'cu'],
        ['Conversation/query', {
            filter: { operator: 'AND', conditions: [
                { customerId, mailboxId, state: STATE_PUBLISHED },
                { operator: 'NOT', conditions: [{ status: STATUS_SPAM }] },
            ] },
            sort: [{ property: 'createdAt', isAscending: false }],
            limit,
            calculateTotal: true,
        }, 'pq'],
        ['Conversation/get', { '#ids': ref('pq', 'Conversation/query', '/ids') }, 'pg'],
    ];
}

/**
 * A customer's card without a conversation of theirs (a new conversation's): the customer, and their
 * conversations in the mailbox ({ ids, total }).
 */
export async function customerCard(customerId, mailboxId) {
    const responses = await api(customerCalls(String(customerId), String(mailboxId), PREVIOUS));
    const customer = result(responses, 'cu').list[0];
    if (!customer) {
        return null;
    }
    customers.set(customer.id, customer);
    store.put(result(responses, 'pg').list);
    const query = result(responses, 'pq');
    changed();
    return { ids: query.ids, total: query.total };
}

async function fetchDetails(conversation) {
    return take(conversation, await api(calls(conversation)));
}

/** The page's answers (BrowserApp::paneData()): the open conversation's details. */
export function seed(methodResponses) {
    const responses = byId(methodResponses);
    const id = responses.c && responses.c[0] !== 'error' ? (responses.c[1].list[0] || {}).id : null;
    const conversation = id ? store.conversation(id) : null;
    if (conversation && responses.d) {
        try {
            take(conversation, responses);
            changed();
        } catch (error) {
            // Fetched when it shows.
        }
    }
}

function take(conversation, responses) {
    const id = conversation.id;
    const customerId = conversation.customer.id || null;
    const found = result(responses, 'd').list[0] || null;
    let previous = { ids: [], total: 0 };
    if (customerId) {
        const customer = result(responses, 'cu').list[0];
        if (customer) {
            customers.set(customer.id, customer);
        }
        const query = result(responses, 'pq');
        store.put(result(responses, 'pg').list);
        // This one among them (it's counted too).
        const counted = conversation.state === STATE_PUBLISHED && conversation.status !== STATUS_SPAM;
        previous = { ids: query.ids.filter(other => other !== id).slice(0, PREVIOUS), total: Math.max(0, query.total - (counted ? 1 : 0)) };
    }
    const fresh = { version: conversation.paneVersion, customerId, details: found, previous };
    details.set(id, fresh);
    return fresh;
}

/** A conversation's details shown otherwise until the server's come (a change made here); returns its undo. */
export function patchDetails(id, properties) {
    const have = details.get(String(id));
    if (!have || !have.details) {
        return () => {};
    }
    const was = have.details;
    details.set(String(id), { ...have, details: { ...was, ...properties } });
    changed();
    return () => {
        const now = details.get(String(id));
        if (now) {
            details.set(String(id), { ...now, details: was });
            changed();
        }
    };
}

/** A customer as the API gives it, kept (the customer pages', customer.js). */
export function putCustomer(customer) {
    customers.set(customer.id, customer);
    changed();
}

/** A customer fetched again (changed here: their language). */
export async function refreshCustomer(id) {
    const customer = result(await api([['Customer/get', { ids: [String(id)] }, 'cu']]), 'cu').list[0];
    if (customer) {
        customers.set(customer.id, customer);
        changed();
    }
    return customer || null;
}
