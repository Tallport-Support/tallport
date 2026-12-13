import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { Alert, Button, Checkbox, Dialog, Field, Search, Select, confirm, toast } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, ref, result } from './api.js';

/*
 * The open conversation's dialogs: Merge and Move (its toolbar's More menu) and Change Customer
 * (the inspector's customer menu), through the API (Conversation/merge, move and changeCustomer).
 * Each gives the answer to done() once closed; what follows is its opener's.
 */

// The app's codes (App\Conversation).
const SPAM = 4;
const PUBLISHED = 2;

const conversationLink = id => appConfig().urls.conversation.replace(':id', encodeURIComponent(id));

/** Conversations (Conversation/query's arguments) with their number and subject, in its order. */
async function conversations(query) {
    const responses = await api([
        ['Conversation/query', query, 'q'],
        ['Conversation/get', { '#ids': ref('q', 'Conversation/query', '/ids'), properties: ['id', 'number', 'subject'] }, 'g'],
    ]);
    const found = Object.fromEntries(result(responses, 'g').list.map(item => [item.id, item]));
    return result(responses, 'q').ids.map(id => found[id]).filter(Boolean);
}

/**
 * Merge: conversations found by number, or the customer's previous ones in this mailbox, into
 * this one. The one just found comes first, ticked.
 */
export function MergeDialog({ conversation, close, done }) {
    const [number, setNumber] = useState('');
    const [found, setFound] = useState([]);
    const [current, setCurrent] = useState(null);
    const [previous, setPrevious] = useState([]);
    const [selected, setSelected] = useState([]);
    const [status, setStatus] = useState('');
    const [missing, setMissing] = useState(null);
    const [busy, setBusy] = useState(false);
    useEffect(() => {
        const customerId = conversation.customer && conversation.customer.id;
        if (!customerId) {
            return undefined;
        }
        let gone = false;
        conversations({
            filter: { operator: 'AND', conditions: [
                { mailboxId: conversation.mailboxId }, { customerId }, { state: PUBLISHED }, { operator: 'NOT', conditions: [{ status: SPAM }] },
            ] },
            sort: [{ property: 'createdAt', isAscending: false }],
            limit: 500,
        }).then(list => !gone && setPrevious(list.filter(item => item.id !== conversation.id)), () => {});
        return () => {
            gone = true;
        };
    }, [conversation.id]);

    const search = async () => {
        const wanted = number.replace(/^#/, '').trim();
        setStatus('');
        setMissing(null);
        if (wanted === '') {
            return;
        }
        let item = null;
        try {
            // A number that isn't one would be searched as text: only that number counts.
            const list = /^\d+$/.test(wanted) ? await conversations({ filter: { text: '#' + wanted }, limit: 5 }) : [];
            item = list.find(other => other.id !== conversation.id && String(other.number) === wanted) || null;
        } catch (error) {
            toast(label('error'), { tone: 'danger' });
            return;
        }
        if (!item) {
            setCurrent(null);
            setMissing(label('merge_none', { number: wanted }));
            return;
        }
        setCurrent(item.id);
        setStatus(label('merge_found', { number: item.number }));
        setFound(list => [item, ...list.filter(other => other.id !== item.id)]);
        setSelected(list => (list.includes(item.id) ? list : [...list, item.id]));
    };
    const merge = async () => {
        setBusy(true);
        let answer;
        try {
            answer = result(await api([['Conversation/merge', { id: conversation.id, otherIds: selected }, 'm']]), 'm');
        } catch (error) {
            setBusy(false);
            toast(error.description || label('error'), { tone: 'danger' });
            return;
        }
        close();
        done(answer);
    };

    // Each shows once: those found on top, unless among the previous ones (the one just found is).
    const previousIds = previous.map(item => item.id);
    const shown = found.filter(item => item.id === current || !previousIds.includes(item.id));
    const rest = previous.filter(item => item.id !== current);
    const row = item => html`<li key=${item.id}>
        <${Checkbox} class="conv-merge-id" id=${'merge-' + item.id} value=${item.id} checked=${selected.includes(item.id)}
            onChange=${event => {
                const checked = event.currentTarget.checked;
                setSelected(list => (checked ? [...list.filter(id => id !== item.id), item.id] : list.filter(id => id !== item.id)));
            }}><span class="conv-merge-number">#${item.number}</span> ${item.subject}<//>
        <a class="f-button f-button--ghost f-button--small f-button--icon" href=${conversationLink(item.id)} target="_blank"
            aria-label=${label('open_conversation') + ' #' + item.number} title=${label('open_conversation') + ' #' + item.number}><${Icon} name="external-link" /></a>
    </li>`;
    return html`<${Dialog} open onClose=${close} aria-labelledby="merge-conv-title">
        <header class="f-dialog__header"><h2 id="merge-conv-title">${label('merge_conversations')}</h2></header>
        <div class="f-dialog__body f-stack modal-form">
            <${Alert} tone="warning">
                <p><strong>${label('merge_warning')}</strong></p>
                <p>${label('merge_help', { number: conversation.number })}</p>
            <//>
            <${Field} label=${label('merge_search') + ' (#)'} for="merge-conv-number" error=${missing}>
                <div class="f-input-group">
                    <input class="f-input" id="merge-conv-number" inputmode="numeric" value=${number} autoFocus
                        aria-invalid=${missing ? 'true' : undefined}
                        onInput=${event => setNumber(event.currentTarget.value)}
                        onKeyDown=${event => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                search();
                            }
                        }} />
                    <${Button} type="button" onClick=${search}>${label('search')}<//>
                </div>
            <//>
            <p class="f-sr-only" role="status">${status}</p>
            ${shown.length > 0 && html`<ul class="conv-merge-list">${shown.map(row)}</ul>`}
            ${rest.length > 0 && html`<div>
                <span class="f-label">${label('previous_conversations')}</span>
                <ul class="conv-merge-list">${rest.map(row)}</ul>
            </div>`}
        </div>
        <footer class="f-dialog__footer">
            <${Button} type="button" onClick=${close}>${label('cancel')}<//>
            <${Button} type="button" variant="primary" class="btn-merge-conv" disabled=${!selected.length} aria-busy=${busy ? 'true' : undefined}
                onClick=${merge}>${label('merge')}<//>
        </footer>
    <//>`;
}

/** Move: to one of the user's mailboxes (Mailbox/get's mayMoveInto), or one given by its address. */
export function MoveDialog({ conversation, close, done }) {
    const [mailboxes, setMailboxes] = useState(null);
    const [mailboxId, setMailboxId] = useState('');
    const [email, setEmail] = useState('');
    const [busy, setBusy] = useState(false);
    useEffect(() => {
        let gone = false;
        api([['Mailbox/get', { ids: null, properties: ['id', 'name', 'email', 'mayMoveInto'] }, 'm']]).then(responses => {
            const list = result(responses, 'm').list.filter(mailbox => mailbox.mayMoveInto && mailbox.id !== conversation.mailboxId);
            if (!gone) {
                setMailboxes(list);
                setMailboxId(list.length ? list[0].id : '');
            }
        }, () => !gone && setMailboxes([]));
        return () => {
            gone = true;
        };
    }, [conversation.id]);
    const move = async event => {
        event.preventDefault();
        const address = email.trim();
        if (!address && !mailboxId) {
            return;
        }
        setBusy(true);
        let answer;
        try {
            answer = result(await api([['Conversation/move', address ? { id: conversation.id, mailboxEmail: address } : { id: conversation.id, mailboxId }, 'm']]), 'm');
        } catch (error) {
            setBusy(false);
            toast(error.description || label('error'), { tone: 'danger' });
            return;
        }
        close();
        done(answer);
    };
    return html`<${Dialog} open onClose=${close} aria-labelledby="move-conv-title">
        <form onSubmit=${move}>
            <header class="f-dialog__header"><h2 id="move-conv-title">${label('move_conversation')}</h2></header>
            <div class="f-dialog__body f-stack modal-form">
                <${Field} label=${label('select_mailbox')} for="move-conv-mailbox-id">
                    <${Select} id="move-conv-mailbox-id" value=${mailboxId} disabled=${email.trim() !== '' || !mailboxes || !mailboxes.length}
                        onChange=${event => setMailboxId(event.currentTarget.value)}>
                        ${(mailboxes || []).map(mailbox => html`<option key=${mailbox.id} value=${mailbox.id}>${mailbox.name}${mailbox.email ? ' (' + mailbox.email + ')' : ''}</option>`)}
                    <//>
                <//>
                <${Field} label=${label('mailbox_email')} for="move-conv-mailbox-email">
                    <input type="email" class="f-input" id="move-conv-mailbox-email" value=${email} onInput=${event => setEmail(event.currentTarget.value)} />
                <//>
            </div>
            <footer class="f-dialog__footer">
                <${Button} type="button" onClick=${close}>${label('cancel')}<//>
                <${Button} type="submit" variant="primary" class="btn-move-conv" disabled=${!email.trim() && !mailboxId} aria-busy=${busy ? 'true' : undefined}>${label('move')}<//>
            </footer>
        </form>
    <//>`;
}

/** Change Customer: one found by name or email (Customer/query), or a new one. */
export function ChangeCustomerDialog({ conversation, close, done }) {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState([]);
    const [searched, setSearched] = useState(false);
    const [creating, setCreating] = useState(false);
    const [form, setForm] = useState({ firstName: '', lastName: '', email: '' });
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);
    const latest = useRef(0);
    const timer = useRef(null);
    useEffect(() => () => clearTimeout(timer.current), []);
    const search = text => {
        setQuery(text);
        clearTimeout(timer.current);
        timer.current = setTimeout(async () => {
            const asked = ++latest.current;
            const q = text.trim();
            if (q.length < 2) {
                setResults([]);
                setSearched(false);
                return;
            }
            let rows = [];
            try {
                const responses = await api([
                    ['Customer/query', { filter: { text: q }, limit: 20 }, 'q'],
                    ['Customer/get', { '#ids': ref('q', 'Customer/query', '/ids'), properties: ['id', 'name', 'emails'] }, 'g'],
                ]);
                // An address each: the conversation's own isn't another customer.
                for (const customer of result(responses, 'g').list) {
                    for (const { email } of customer.emails) {
                        if (email !== conversation.customer.email) {
                            rows.push({ email, text: customer.name && customer.name !== email ? customer.name + ' <' + email + '>' : email });
                        }
                    }
                }
            } catch (error) {
                rows = [];
            }
            if (asked === latest.current) {
                setResults(rows);
                setSearched(true);
            }
        }, 250);
    };
    const change = async (args, inForm) => {
        setBusy(true);
        setError(null);
        let answer;
        try {
            answer = result(await api([['Conversation/changeCustomer', { id: conversation.id, ...args }, 'c']]), 'c');
        } catch (error) {
            setBusy(false);
            if (inForm) {
                setError(error.description || label('error'));
            } else {
                toast(error.description || label('error'), { tone: 'danger' });
            }
            return;
        }
        close();
        done(answer);
    };
    const choose = async email => {
        if (await confirm({ title: label('confirm_change_customer', { customer_email: email }), confirm: label('change_customer') })) {
            change({ email });
        }
    };
    const field = (name, text, type = 'text', required = false) => html`<${Field} label=${text} for=${'change-customer-' + name}>
        <input type=${type} class="f-input" id=${'change-customer-' + name} value=${form[name]} required=${required}
            onInput=${event => {
                const value = event.currentTarget.value;
                setForm(current => ({ ...current, [name]: value }));
            }} />
    <//>`;
    return html`<${Dialog} open onClose=${close} aria-labelledby="change-customer-title">
        <header class="f-dialog__header"><h2 id="change-customer-title">${label('change_customer')}</h2></header>
        <div class="f-dialog__body f-stack modal-form">
            <${Search} label=${label('customer_search')} placeholder=${label('customer_search') + '…'} value=${query} autocomplete="off" autoFocus
                onInput=${event => search(event.currentTarget.value)} />
            ${results.length > 0 && html`<ul class="f-item-list change-customer-results">
                ${results.map(row => html`<li key=${row.email}><button type="button" class="f-item-row" onClick=${() => choose(row.email)}>
                    <span class="f-item-row__title">${row.text}</span></button></li>`)}
            </ul>`}
            ${searched && !results.length && html`<p class="f-muted customer-not-found-title">${label('customer_none_create')}</p>`}
            ${creating
                ? html`<form class="f-stack" onSubmit=${event => {
                    event.preventDefault();
                    change({ firstName: form.firstName, lastName: form.lastName, email: form.email }, true);
                }}>
                    <h3 class="f-headline">${label('create_customer')}</h3>
                    ${error && html`<${Alert} tone="danger" role="alert">${error}<//>`}
                    ${field('firstName', label('first_name'), 'text', true)}
                    ${field('lastName', label('last_name'))}
                    ${field('email', label('email'), 'email', true)}
                    <div class="modal-form__actions">
                        <${Button} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${label('save')}<//>
                    </div>
                </form>`
                : html`<div><${Button} type="button" variant="ghost" size="small" onClick=${() => setCreating(true)}>${label('create_customer')}<//></div>`}
        </div>
        <footer class="f-dialog__footer">
            <${Button} type="button" onClick=${close}>${label('cancel')}<//>
        </footer>
    <//>`;
}
