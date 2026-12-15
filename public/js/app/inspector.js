import { html } from 'htm/preact';
import { Component, createRef } from 'preact';
import { useEffect, useState } from 'preact/hooks';
import { Avatar, Badge, Button, Menu, MenuItem, MenuLink, Select } from 'fruitui/preact';
import { Icon } from './icons.js';
import { appConfig, label } from './config.js';
import { api, result } from './api.js';
import * as store from './store.js';
import { current } from './list.js';
import { messagesOf, refresh } from './messages.js';
import { ChangeCustomerDialog } from './convdialogs.js';
import { customerOf, detailsOf, ensureDetails, refreshCustomer } from './details.js';

/*
 * The open conversation's customer inspector: the customer (photo, name, what they do, the channels
 * they write from and their details: emails, phones, websites, where they are, their local time,
 * the language replies are translated into, Nostr devices, notes), their other conversations in
 * the mailbox, the conversation's attachments, what modules add (the tallport:inspector event) and
 * the AI tokens it used. Drawn from Customer/get and Details/get (details.js) and its messages.
 */

const PUBLISHED = 2;
const PHONE = 2;
const urls = () => appConfig().urls;
const url = (name, values = {}) => Object.entries(values).reduce((address, [key, value]) => address.replace(':' + key, encodeURIComponent(value)), urls()[name]);

/** A time now in a time zone given as an offset (+02:00), in the user's format. */
function localTime(offset) {
    const parts = /^([+-])(\d{2}):?(\d{2})$/.exec(offset || '');
    if (!parts) {
        return '';
    }
    const minutes = (parts[1] === '-' ? -1 : 1) * (Number(parts[2]) * 60 + Number(parts[3]));
    return new Intl.DateTimeFormat(appConfig().locale, { hour: '2-digit', minute: '2-digit', hour12: appConfig().hour12, timeZone: 'UTC' })
        .format(new Date(Date.now() + minutes * 60000));
}

/** The inspector's toolbar: back to the conversation (a narrow window shows one or the other), its title. */
export function InspectorBar() {
    return [
        html`<button type="button" class="f-button f-button--ghost f-button--icon app-inspector-back" aria-label=${label('back')} title=${label('back')}
            onClick=${event => {
                event.currentTarget.closest('.app-workspace').dataset.view = '';
            }}><${Icon} name="chevron-left" /></button>`,
        html`<h2 class="app-inspector-title">${label('customer')}</h2>`,
    ];
}

export function Inspector() {
    const id = current.value;
    store.revision.value;
    const conversation = id ? store.conversation(String(id)) : null;
    useEffect(() => {
        if (conversation) {
            ensureDetails(conversation.id);
        }
        // (Online again: what was missing.)
    }, [id, conversation?.paneVersion, conversation?.customer?.id, store.online.value]);
    if (!conversation) {
        return html`<div id="conv-layout-customer"></div>`;
    }
    const found = detailsOf(conversation.id);
    const current_ = found && found.customerId === (conversation.customer.id || null) ? found : null;
    const details = current_ && current_.details;
    const customer = current_ ? customerOf(current_.customerId) : null;
    return html`<div id="conv-layout-customer" aria-busy=${current_ ? undefined : 'true'}>
        ${customer && html`<div class="conv-customer-block">
            <${CustomerMenu} customer=${customer} conversation=${conversation} />
            <${Snippet} customer=${customer} mainEmail=${conversation.customer.email} details=${details} />
        </div>`}
        ${customer && current_.previous.ids.length > 0 && html`<${Previous} customer=${customer} previous=${current_.previous} />`}
        <${Attachments} conversation=${conversation} />
        ${current_ && html`<${Extensions} key=${conversation.id + '-' + (current_.customerId || '')} conversation=${conversation} customerId=${current_.customerId} />`}
        ${details && details.aiTokens > 0 && html`<p class="conv-ai-usage">${label('ai_tokens', { count: details.aiTokens.toLocaleString(appConfig().locale) })}</p>`}
    </div>`;
}

/**
 * A customer's card without a conversation of theirs open (a new conversation's, new.js): them, and
 * their other conversations in the mailbox (details.js customerCard()).
 */
export function CustomerCard({ customerId, email, previous }) {
    const customer = customerOf(customerId);
    if (!customer) {
        return null;
    }
    return html`<div class="conv-customer-block">
            <${CustomerMenu} customer=${customer} conversation=${null} />
            <${Snippet} customer=${customer} mainEmail=${email} details=${null} />
        </div>
        ${previous.ids.length > 0 && html`<${Previous} customer=${customer} previous=${previous} />`}`;
}

/**
 * Edit Profile, Change Customer (a conversation's, not a channel's: js/app/convdialogs.js), images
 * from other servers hidden again.
 */
function CustomerMenu({ customer, conversation }) {
    const [changing, setChanging] = useState(null);
    const changed = () => {
        window.Tallport.toast(label('customer_changed'), 'success');
        window.TallportInbox && window.TallportInbox.changed();
        store.refresh([conversation.id]);
    };
    // Images from other servers in their emails asked about again (Customer/set showsExternalImages).
    const hideImages = async () => {
        try {
            const answer = result(await api([['Customer/set', { update: { [customer.id]: { showsExternalImages: false } } }, 'c']]), 'c');
            if (answer.notUpdated) {
                throw Object.values(answer.notUpdated)[0];
            }
        } catch (error) {
            window.Tallport.toast(error.description || label('error_occurred'), 'danger');
            return;
        }
        refreshCustomer(customer.id);
        if (conversation) {
            refresh(conversation.id);
        }
    };
    return html`<${Menu} title=${label('settings')} class="customer-trigger"
        trigger=${html`<${Icon} name="settings" />`}
        triggerProps=${{ class: 'f-button--ghost f-button--icon f-button--small', 'aria-label': label('settings') }}>
        <${MenuLink} href=${url('customer', { id: customer.id })}>${label('edit_profile')}<//>
        ${conversation && !conversation.channel && html`<${MenuItem} class="change-customer" onClick=${() => setChanging(conversation.id)}>${label('change_customer')}<//>`}
        ${customer.showsExternalImages && html`<${MenuItem} class="external-images-block" onClick=${hideImages}>${label('hide_external_images')}<//>`}
    <//>
    ${conversation && changing === conversation.id && html`<${ChangeCustomerDialog} conversation=${conversation} close=${() => setChanging(null)} done=${changed} />`}`;
}

/** A detail behind its icon, its name for screen readers. */
function Detail({ icon, name, class: extra, title, children }) {
    return html`<li class=${extra} title=${title}><${Icon} name=${icon} />${name && html`<span class="f-sr-only">${name}: </span>`}${children}</li>`;
}

/** The customer at a glance: photo, name and tags, then their details (as in FruitUI's Support example inspector). */
export function Snippet({ customer, mainEmail, details }) {
    const emails = customer.emails.slice().sort((a, b) => (a.email === mainEmail ? 0 : 1) - (b.email === mainEmail ? 0 : 1));
    const names = appConfig().language_names || {};
    const translated = details && details.isTranslated;
    const others = customer.languages.filter(code => code !== customer.language).map(code => names[code] || code).join(', ');
    const reads = others ? label(customer.language ? 'also_reads' : 'reads', { languages: others }) : '';
    const visitor = details && details.visitor;
    const offset = details && details.senderTimeOffset;
    const work = [customer.jobTitle, customer.company].filter(Boolean).join(' · ');
    const items = [];
    for (const email of emails) {
        items.push(html`<${Detail} key=${'e' + email.id} icon="mail" name=${label('email')} class="customer-email"><button type="button" class="contact-main"
            title=${email.email + ' · ' + label('copy')} aria-label=${label('copy') + ': ' + email.email}
            onClick=${() => { window.copyToClipboard && window.copyToClipboard(email.email); window.Tallport.toast(label('copied')); }}>${email.email}</button><//>`);
        if (email.deliveryProblem) {
            // Emails to it failed (App\Misc\DeliveryReports), until cleared.
            items.push(html`<li key=${'p' + email.id} class="customer-delivery-problem"><${Icon} name="triangle-alert" />
                <span><span class="customer-delivery-problem__text" title=${email.deliveryProblem.reason}>${email.deliveryProblem.text}</span>
                <${Button} variant="ghost" size="small" class="customer-delivery-problem__clear" aria-label=${label('clear') + ': ' + email.deliveryProblem.text}
                    onClick=${async event => {
                        const button = event.currentTarget;
                        window.Tallport.busy(button, true);
                        try {
                            result(await api([['Customer/clearDeliveryProblem', { emailId: String(email.id) }, 'c']]), 'c');
                            refreshCustomer(customer.id);
                        } catch (error) {
                            window.Tallport.toast(error.description || label('error'), 'danger');
                        }
                        window.Tallport.busy(button, false);
                    }}>${label('clear')}<//></span></li>`);
        }
    }
    customer.phones.forEach((phone, i) => items.push(html`<${Detail} key=${'t' + i} icon="phone" name=${label('phone')} class="customer-phone"><span><a href=${'tel:' + phone.value}>${phone.value}</a>${phone.type && html` <span class="f-muted">(${phone.type})</span>`}</span><//>`));
    customer.websites.forEach((website, i) => {
        let host = website;
        try {
            host = new URL(website).host || website;
        } catch (error) {
            // Shown as it is.
        }
        items.push(html`<${Detail} key=${'w' + i} icon="globe" name=${label('website')}><a href=${website} target="_blank">${host}</a><//>`);
    });
    if (visitor && visitor.page) {
        items.push(html`<${Detail} key="page" icon="globe" name=${label('page')} class="customer-web-chat-page"><a href=${visitor.page} target="_blank" rel="noopener noreferrer" title=${visitor.page}>${visitor.page.replace(/^https?:\/\//, '')}</a><//>`);
    }
    (visitor ? visitor.data : []).forEach((item, i) => items.push(html`<${Detail} key=${'d' + i} icon="info" class="customer-web-chat-data"><span><span class="f-muted">${item.name}:</span> ${item.value}</span><//>`));
    customer.socialProfiles.forEach((profile, i) => items.push(html`<${Detail} key=${'s' + i} icon="link" name=${label('social_profiles')}><a href=${profile.url} target="_blank">${profile.name}</a><//>`));
    if (customer.location) {
        items.push(html`<${Detail} key="location" icon="map-pin" name=${label('location')}><span>${customer.location}</span><//>`);
    }
    if (customer.address || customer.zip) {
        items.push(html`<${Detail} key="address" icon="house" name=${label('address')}><span>${[customer.address, customer.zip].filter(Boolean).join(', ')}</span><//>`);
    }
    if (offset) {
        items.push(html`<${Detail} key="time" icon="clock" name=${label('local_time')} title=${label('local_time_title')}><span>${localTime(offset)} (GMT${offset})</span><//>`);
    }
    if (translated) {
        // Replies are translated into it (App\Ai\ChatTranslation); Detect Automatically: from their next message.
        items.push(html`<li key="language" class="customer-language"><${Icon} name="languages" /><span>
            <${Select} class="customer-language__select f-input--quiet" aria-label=${label('language')} value=${customer.language || ''}
                onChange=${async event => {
                    const language = event.currentTarget.value || null;
                    try {
                        const answer = result(await api([['Customer/set', { update: { [String(customer.id)]: { language } } }, 's']]), 's');
                        if (answer.notUpdated) {
                            throw new Error();
                        }
                    } catch (error) {
                        window.Tallport.toast(label('error'), 'danger');
                        return;
                    }
                    await refreshCustomer(customer.id);
                    window.dispatchEvent(new CustomEvent('customer-language-changed'));
                }}>
                <option value="">${label('detect_automatically')}</option>
                ${(appConfig().languages || []).map(([code, name]) => html`<option value=${code}>${name}</option>`)}
            <//>
            ${reads && ` · ${reads}`}
        </span></li>`);
    }
    customer.nostrDevices.forEach(device => items.push(html`<li key=${'n' + device.pubkey}><${Icon} name="zap" /><span class="f-sr-only">Nostr: </span><a class="nostr-device-label" data-nostr-pubkey=${device.pubkey} href=${url('customer_nostr', { id: customer.id })}>${device.label}</a></li>`));
    if (customer.notes) {
        items.push(html`<${Detail} key="notes" icon="file-text" name=${label('notes')}><span>${customer.notes}</span><//>`);
    }
    return html`<div class="customer-snippet">
        <div class="customer-snippet__identity">
            <${Avatar} class="customer-snippet__avatar" src=${customer.photoUrl}>${customer.initials}<//>
            ${customer.name && html`<a href=${url('customer', { id: customer.id })} class="customer-snippet__name customer-name">${customer.name}</a>`}
            ${work && html`<p class="f-muted">${work}</p>`}
            <div class="customer-tags">${customer.channels.map(channel => html`<${Badge}>${channel}<//>`)}</div>
        </div>
        ${items.length > 0 && html`<ul class="customer-snippet__details customer-contacts">${items}</ul>`}
    </div>`;
}

/** Their other conversations in the mailbox, newest first (opened in a new tab). */
function Previous({ customer, previous }) {
    return html`<section class="conv-sidebar-block inspector-section">
        <h3>${label('conversations')}</h3>
        <ul class="sidebar-block-list">
            ${previous.ids.map(store.conversation).filter(Boolean).map(other => html`<li key=${other.id}>
                <a href=${url('conversation', { id: other.id })} target="_blank"><${Icon} name=${other.type === PHONE ? 'phone' : 'mail'} /><span>${other.subject}</span></a>
            </li>`)}
        </ul>
        ${previous.total > previous.ids.length && html`<a href=${url('customer_conversations', { id: customer.id })} class="sidebar-block-link">${label('view_all', { number: previous.total })}</a>`}
    </section>`;
}

/** Every attachment of the conversation, newest message first. */
function Attachments({ conversation }) {
    const messages = messagesOf(conversation.id);
    const files = [];
    for (const message of messages ? messages.list.slice().reverse() : []) {
        if (message.state === PUBLISHED) {
            files.push(...message.attachments);
        }
    }
    if (!files.length) {
        return null;
    }
    return html`<section class="conv-sidebar-block attachments-block inspector-section">
        <h3>${label('attachments')} <span class="f-muted">${files.length}</span></h3>
        <ul class="sidebar-block-list attachments-list">
            ${files.map(file => html`<li key=${file.id} data-attachment-id=${file.id} data-mime=${file.type} data-file-name=${file.name}
                data-email-url=${file.emailUrl || undefined} data-heic=${file.isHeic ? '' : undefined} data-converted-url=${file.convertedUrl || undefined}>
                <a href=${file.url} target="_blank" class="attachment-link"><${Icon} name="paperclip" /><span>${file.name} <span class="f-muted">(${file.sizeName})</span></span></a>
            </li>`)}
        </ul>
    </section>`;
}

/**
 * What modules add (CustomApp): an element of their own for each conversation, given to them with
 * the tallport:inspector event on document ({ element, conversationId, customerId, mailboxId }),
 * which they fill as they like. Drawn once: what they put in stays.
 */
class Extensions extends Component {
    element = createRef();

    shouldComponentUpdate() {
        return false;
    }

    componentDidMount() {
        const { conversation, customerId } = this.props;
        document.dispatchEvent(new CustomEvent('tallport:inspector', { detail: {
            element: this.element.current, conversationId: conversation.id, customerId, mailboxId: conversation.mailboxId,
        } }));
    }

    render() {
        return html`<div class="app-inspector-extensions" ref=${this.element}></div>`;
    }
}
