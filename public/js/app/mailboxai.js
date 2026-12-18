import { html } from 'htm/preact';
import { useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Alert, Badge, Button, CopyButton, Field, FormSection, Search, Select, Switch, Table, confirm } from 'fruitui/preact';
import { appConfig, choice as plural, label } from './config.js';
import { api, byId, result } from './api.js';
import { Icon } from './icons.js';
import { described, go, loadSettings, mailboxRoute, settings, toast, why } from './mailboxsettings.js';
import { full } from './time.js';

/*
 * A mailbox's AI and its Documentation (the AI as 'ai' with what it offers, the documentation as
 * 'documentation'), drawn by router.js (routes()), with MailboxAi/* and MailboxDocumentation/*. The AI is saved as it changes; the documentation's pages, GitHub tokens
 * and API key change with their buttons.
 */

/** The open page's: MailboxAi/get (and what the page offers) or MailboxDocumentation/get. */
const ai = signal(null);
let aiChoices = null;
const documentation = signal(null);
let loadedFrom = null;

/** The page's data and its settings: page, its ID (only its own). */
function load(page) {
    const data = loadSettings(page);
    if (data && data !== loadedFrom) {
        loadedFrom = data;
        const responses = byId(data.methodResponses);
        const first = id => {
            try {
                return result(responses, id).list[0] || null;
            } catch (error) {
                return null;
            }
        };
        ai.value = first('ai');
        aiChoices = ai.value ? result(responses, 'ai').choices : null;
        documentation.value = first('documentation');
    }
    return data;
}

/** AI or Documentation, as mailboxPage() opens it: its settings (type/get as id) and its content. */
function aiPage(current, type, id, Content, width = 'narrow') {
    return {
        current,
        width,
        calls: mailbox => [[type + '/get', { ids: [mailbox] }, id]],
        fullTitle: (mailbox, item) => item.label + ' - ' + mailbox.name,
        content: () => html`<div class="mailbox-settings-host"><${Content} /></div>`,
    };
}

/** The addresses drawn here: AI and Documentation, in place of the mailbox's other pages. */
export function routes() {
    const urls = appConfig().urls;
    mailboxRoute(urls.mailbox_ai, aiPage('mailboxes.ai', 'MailboxAi', 'ai', MailboxAi));
    mailboxRoute(urls.mailbox_documentation, aiPage('mailboxes.documentation', 'MailboxDocumentation', 'documentation', MailboxDocumentation, 'medium'));
}

const copyMessages = () => ({ copy: label('copy'), copied: label('copied'), failed: label('copy_failed') });

/** The mailbox's pages again (their values change: the AI's summary, the documentation's count). */
const pagesCall = id => ['MailboxSettings/get', { ids: [id], properties: ['pages'] }, 'p'];

function showPages(answers) {
    try {
        const pages = result(answers, 'p').list[0];
        if (pages && settings.value) {
            settings.value = { ...settings.value, pages: pages.pages };
        }
    } catch (error) {
        // The page's own answer still counts.
    }
}

/** AI: its features, agent, language, translation and customer context, saved as they change. */
function MailboxAi() {
    const data = load('mailboxes.ai');
    return data && ai.value ? html`<${AiForm} key=${ai.value.id} current=${ai.value} choices=${aiChoices} />` : null;
}

function AiForm({ current, choices }) {
    const [form, setForm] = useState(() => ({
        features: current.features, agentChannels: current.agentChannels.filter(channel => channel.isOn).map(channel => channel.key),
        language: current.language, glossary: current.glossary, chatTranslation: current.chatTranslation, emailTranslation: current.emailTranslation,
        translationNote: current.translationNote, customerContext: current.customerContext,
    }));
    const [errors, setErrors] = useState({});
    const queue = useRef(Promise.resolve());
    const configured = current.isConfigured;
    const error = name => errors[name] || null;
    // One change at a time, in order: refused, it says why on its field.
    const save = patch => {
        queue.current = queue.current.then(async () => {
            const names = Object.keys(patch).flatMap(name => (name === 'customerContext' ? Object.keys(patch[name]).map(part => name + '/' + part) : [name]));
            let refused = null;
            try {
                const answers = await api([['MailboxAi/set', { update: { [current.id]: patch } }, 's'], pagesCall(current.id)]);
                const answer = result(answers, 's');
                refused = answer.notUpdated && answer.notUpdated[current.id] ? answer.notUpdated[current.id] : null;
                if (!refused) {
                    showPages(answers);
                }
            } catch (failure) {
                refused = { description: label('error_occurred') };
            }
            setErrors(previous => {
                const next = { ...previous };
                names.forEach(name => delete next[name]);
                return { ...next, ...(refused && refused.messages ? refused.messages : {}) };
            });
            if (refused && !refused.messages) {
                toast(why(refused), 'danger');
            }
        });
    };
    const set = (name, value, now = true) => {
        setForm(previous => ({ ...previous, [name]: value }));
        if (now) {
            save({ [name]: value });
        }
    };
    const feature = (name, on) => {
        const features = { ...form.features, [name]: on };
        setForm(previous => ({ ...previous, features }));
        save({ features: { [name]: on } });
    };
    const setContext = (name, value, now = false) => {
        setForm(previous => ({ ...previous, customerContext: { ...previous.customerContext, [name]: value } }));
        if (now) {
            save({ customerContext: { [name]: value } });
        }
    };
    const translating = form.chatTranslation || form.emailTranslation;
    const drafts = form.features.drafts;
    const featureRow = (name, title, help) => html`<${Field} label=${title} for=${'ai_' + name} layout="row" description=${help}>
        <${Switch} id=${'ai_' + name} checked=${form.features[name]} aria-describedby=${'ai_' + name + '-description'} onChange=${event => feature(name, event.currentTarget.checked)} />
    <//>`;
    return html`
        ${!configured && html`<${Alert} tone="info" actions=${html`<a class="f-button f-button--small" href=${choices.setUpUrl} onClick=${go}>${label('set_up_ai')}</a>`}>
            ${label('ai_not_set_up')}
        <//>`}
        <form id="page-form" class="settings-form" onSubmit=${event => event.preventDefault()}>
            <fieldset class="mailbox-ai" disabled=${!configured}>
                <${FormSection} title=${label('ai_features')} level=${3}>
                    ${featureRow('summaries', label('summaries'), label('summaries_help'))}
                    ${featureRow('translations', label('translations'), label('translations_help'))}
                    ${featureRow('drafts', label('drafts'), label('drafts_help'))}
                    ${featureRow('closing', label('close_when_resolved'), label('close_when_resolved_help'))}
                    ${featureRow('research', label('research_warnings'), label('research_warnings_help'))}
                <//>
                <${FormSection} title=${label('ai_agent')} level=${3} footer=${label('ai_agent_footer')}>
                    ${current.agentChannels.map(channel => html`<${Field} key=${channel.key} label=${channel.label} for=${'ai_agent_' + channel.key} layout="row"
                        description=${channel.isSetUp ? null : label('not_set_up')}>
                        <${Switch} id=${'ai_agent_' + channel.key} checked=${channel.isSetUp && form.agentChannels.includes(channel.key)} disabled=${!channel.isSetUp}
                            aria-describedby=${channel.isSetUp ? undefined : 'ai_agent_' + channel.key + '-description'}
                            onChange=${event => set('agentChannels', event.currentTarget.checked ? [...form.agentChannels, channel.key] : form.agentChannels.filter(key => key !== channel.key))} />
                    <//>`)}
                <//>
                <${FormSection} title=${label('language')} level=${3}>
                    <${Field} label=${label('language')} for="ai_language" layout="row" description=${label('ai_language_help')} error=${error('language')}>
                        <${Select} id="ai_language" value=${form.language} aria-describedby=${described('ai_language', true, error('language'))}
                            onChange=${event => set('language', event.currentTarget.value)}>
                            <option value="">${label('default_language', { language: current.defaultLanguage })}</option>
                            ${choices.languages.map(language => html`<option key=${language.code} value=${language.code}>${language.option}</option>`)}
                        <//>
                    <//>
                    <${Field} label=${label('glossary')} for="ai_glossary" description=${label('glossary_help')} error=${error('glossary')}>
                        <textarea class="f-input f-textarea" id="ai_glossary" rows="4" maxLength="3000" placeholder=${'Acme\nserver = Server'} value=${form.glossary}
                            aria-invalid=${error('glossary') ? 'true' : undefined} aria-describedby=${described('ai_glossary', true, error('glossary'))}
                            onInput=${event => set('glossary', event.currentTarget.value, false)} onChange=${event => save({ glossary: event.currentTarget.value })}></textarea>
                    <//>
                <//>
                <${FormSection} title=${label('translation')} level=${3}>
                    <${Field} label=${label('translate_chats')} for="ai_chat_translation" layout="row" description=${label('translate_chats_help')}>
                        <${Switch} id="ai_chat_translation" checked=${form.chatTranslation} aria-describedby="ai_chat_translation-description"
                            onChange=${event => set('chatTranslation', event.currentTarget.checked)} />
                    <//>
                    <${Field} label=${label('translate_emails')} for="ai_email_translation" layout="row" description=${label('translate_emails_help')}>
                        <${Switch} id="ai_email_translation" checked=${form.emailTranslation} aria-describedby="ai_email_translation-description"
                            onChange=${event => set('emailTranslation', event.currentTarget.checked)} />
                    <//>
                    <div class="f-choice">
                        <label class="f-check"><input type="checkbox" role="checkbox" id="ai_translation_note" checked=${form.translationNote} disabled=${!translating}
                            aria-describedby="ai_translation_note-choice-description" onChange=${event => set('translationNote', event.currentTarget.checked)} />
                            <span>${label('mark_translated')}</span></label>
                        <p class="f-help f-choice__description" id="ai_translation_note-choice-description">${label('mark_translated_help')}</p>
                    </div>
                <//>
                <fieldset class="mailbox-ai__context" disabled=${!drafts}>
                    <${CustomerContext} current=${current} choices=${choices} context=${form.customerContext} setContext=${setContext} error=${error}
                        save=${(name, value) => save({ customerContext: { [name]: value } })} />
                    <p class="f-form-section__footer mailbox-ai__context-footer">${drafts ? label('context_footer_on') + ' ' + label('context_footer_tasks') : label('context_footer_off')}</p>
                </fieldset>
            </fieldset>
        </form>`;
}

/** Customer Context: where drafting asks about the customer, how it signs, how replies should sound; and its test. */
function CustomerContext({ current, choices, context, setContext, save, error }) {
    const [email, setEmail] = useState('');
    const [emailError, setEmailError] = useState(null);
    const [busy, setBusy] = useState(false);
    const [answer, setAnswer] = useState(null);
    const text = (name, id, attributes = {}) => html`<input class="f-input" id=${id} value=${context[name] ?? ''}
        aria-invalid=${error('customerContext/' + name) ? 'true' : undefined} aria-describedby=${described(id, false, error('customerContext/' + name))}
        onInput=${event => setContext(name, event.currentTarget.value)} onChange=${event => save(name, event.currentTarget.value)} ...${attributes} />`;
    const size = bytes => (bytes < 1024 ? bytes + ' B' : (bytes / 1024).toFixed(1) + ' KB');
    const test = async () => {
        if (!email.trim()) {
            setEmailError(label('enter_customer_email'));
            document.getElementById('ai_context_test').focus();
            return;
        }
        setEmailError(null);
        setBusy(true);
        let got;
        try {
            got = result(await api([['MailboxAi/testContext', {
                mailboxId: current.id, email: email.trim(), url: context.url, secretKey: context.secretKey, signatureHeader: context.signatureHeader,
            }, 't']]), 't');
        } catch (failure) {
            got = { error: label('error_occurred') };
        }
        setBusy(false);
        // A status line, then the answer (an error's without).
        const ok = !got.error;
        const values = { status: got.httpStatus, size: size(got.bytes || 0), time: got.ms };
        setAnswer({
            ok,
            line: ok ? label('test_success', values) : (got.httpStatus ? label('test_failure', values) + ' ' : '') + got.error,
            body: ok ? got.signatureHeader + ': ' + got.signature + '\n\n' + got.body : '',
        });
    };
    return html`<${FormSection} title=${label('customer_context')} level=${3}>
        <${Field} label=${label('url')} for="ai_context_url" layout="row" error=${error('customerContext/url')}>
            ${text('url', 'ai_context_url', { type: 'url', maxLength: 2048, placeholder: 'https://example.com/customer-context' })}
        <//>
        <${Field} label=${label('secret_key')} for="ai_context_secret" layout="row" error=${error('customerContext/secretKey')}>
            ${text('secretKey', 'ai_context_secret', { type: 'password', maxLength: 255, autocomplete: 'new-password' })}
        <//>
        <${Field} label=${label('signature_header')} for="ai_context_header" layout="row">
            <${Select} id="ai_context_header" value=${context.signatureHeader}
                onChange=${event => { setContext('signatureHeader', event.currentTarget.value); save('signatureHeader', event.currentTarget.value); }}>
                ${choices.signatureHeaders.map(header => html`<option key=${header} value=${header}>${header}</option>`)}
            <//>
        <//>
        <${Field} label=${label('reply_guidance')} for="ai_context_guidance" description=${label('reply_guidance_help')} error=${error('customerContext/guidance')}>
            <textarea class="f-input f-textarea" id="ai_context_guidance" rows="5" maxLength="6000" value=${context.guidance}
                aria-invalid=${error('customerContext/guidance') ? 'true' : undefined} aria-describedby=${described('ai_context_guidance', true, error('customerContext/guidance'))}
                onInput=${event => setContext('guidance', event.currentTarget.value)} onChange=${event => save('guidance', event.currentTarget.value)}></textarea>
        <//>
        <${Field} label=${label('test')} for="ai_context_test" description=${label('context_test_help')} error=${emailError}>
            <div class="f-input-group">
                <input id="ai_context_test" type="email" class="f-input" placeholder=${label('customer_email')} value=${email}
                    aria-invalid=${emailError ? 'true' : undefined} aria-describedby=${described('ai_context_test', true, emailError)}
                    onInput=${event => { setEmail(event.currentTarget.value); setEmailError(null); }}
                    onKeyDown=${event => { if (event.key === 'Enter') { event.preventDefault(); test(); } }} />
                <${Button} aria-busy=${busy ? 'true' : undefined} onClick=${test}>${label('test')}<//>
            </div>
        <//>
        <div class="ai-context-test-result">
            <p class=${'ai-context-test-status' + (answer && !answer.ok ? ' ai-context-test-status--error' : '')} role="status">
                ${answer && html`<span class="ai-context-test-status__line">
                    <${Icon} name=${answer.ok ? 'circle-check' : 'triangle-alert'} aria-hidden="true" />
                    <span>${answer.line}</span>
                </span>`}
            </p>
            ${answer && answer.body && html`<details class="ai-context-test-response" open>
                <summary>${label('show_response')}</summary>
                <pre tabindex="0" aria-label=${label('test_result')}>${answer.body}</pre>
            </details>`}
        </div>
    <//>`;
}

/** Documentation: pages to add, GitHub tokens, the pages with their state, and the API key. */
function MailboxDocumentation() {
    const data = load('mailboxes.documentation');
    return data && documentation.value ? html`<${Documentation} current=${documentation.value} />` : null;
}

function Documentation({ current }) {
    const [urls, setUrls] = useState('');
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(null);
    const [query, setQuery] = useState('');
    const [newKey, setNewKey] = useState(null);
    const [owner, setOwner] = useState('');
    const [token, setToken] = useState('');
    // An action, then the documentation and the mailbox's pages again: what it said, or why not.
    const act = async (method, args, busyKey = method) => {
        setBusy(busyKey);
        let answer;
        try {
            const answers = await api([
                ['MailboxDocumentation/' + method, { mailboxId: current.id, ...args }, 'a'],
                ['MailboxDocumentation/get', { ids: [current.id] }, 'g'],
                pagesCall(current.id),
            ]);
            answer = result(answers, 'a');
            documentation.value = result(answers, 'g').list[0] || documentation.value;
            showPages(answers);
        } catch (failure) {
            answer = { error: label('error_occurred') };
        }
        setBusy(null);
        if (answer.message && !answer.key) {
            toast(answer.message);
        }
        return answer;
    };
    const addPages = async event => {
        event.preventDefault();
        const answer = await act('addPages', { urls });
        setErrors(previous => ({ ...previous, urls: answer.error || null }));
        if (answer.error) {
            document.getElementById('ai_documents_urls').focus();
            return;
        }
        setUrls('');
    };
    const addToken = async event => {
        event.preventDefault();
        const answer = await act('addGithubToken', { owner, token });
        setErrors(previous => ({ ...previous, owner: answer.property === 'owner' ? answer.error : null, token: answer.property === 'token' ? answer.error : null }));
        if (answer.error) {
            document.getElementById(answer.property === 'owner' ? 'github_owner' : 'github_token').focus();
            return;
        }
        setOwner('');
        setToken('');
    };
    const sure = (title, tone = 'danger', confirmLabel = null) => confirm({ title, confirm: confirmLabel || label('delete'), tone });
    const removeToken = async item => {
        if (await sure(label('remove_token'), 'danger', label('remove'))) {
            act('removeGithubToken', { owner: item.owner });
        }
    };
    const issueKey = async () => {
        if (current.apiKey && !(await sure(label('new_key_confirm'), 'danger', label('new_key')))) {
            return;
        }
        const answer = await act('newApiKey', {});
        if (answer.key) {
            setNewKey(answer);
        }
    };
    const revokeKey = async () => {
        if (await sure(label('revoke_confirm'), 'danger', label('revoke'))) {
            setNewKey(null);
            act('revokeApiKey', {});
        }
    };
    const words = query.trim().toLowerCase();
    const documents = current.documents;
    const shown = documents.filter(document => !words || (document.title + ' ' + (document.sourceUrl || document.apiIdentifier || '')).toLowerCase().includes(words));
    return html`<div class="ai-documents">
        <div class="settings-form">
            ${newKey && html`<${Alert} tone="success">
                ${newKey.message}
                <div class="f-row"><code class="channel-key">${newKey.key}</code><${CopyButton} size="small" value=${newKey.key} messages=${copyMessages()}>${label('copy')}<//></div>
            <//>`}
            ${!current.isAvailable && html`<${Alert} tone="warning">${label('docs_unavailable')}<//>`}
            <p class="f-help">${label('docs_help')} ${label('docs_github_help')}</p>
            <form class="settings-form" onSubmit=${addPages}>
                <${FormSection} title=${label('add_pages')} level=${3}>
                    <${Field} label=${label('urls')} for="ai_documents_urls" description=${label('urls_help')} error=${errors.urls || null}>
                        <textarea class="f-input f-textarea" id="ai_documents_urls" rows="4" required value=${urls}
                            placeholder=${'https://docs.example.com/en/setup\nhttps://github.com/example/docs/tree/main/guides'}
                            aria-invalid=${errors.urls ? 'true' : undefined} aria-describedby=${described('ai_documents_urls', true, errors.urls)}
                            onInput=${event => setUrls(event.currentTarget.value)}></textarea>
                    <//>
                <//>
                <footer class="f-form-row settings-form__actions">
                    <${Button} type="submit" variant="primary" aria-busy=${busy === 'addPages' ? 'true' : undefined}>${label('add')}<//>
                </footer>
            </form>
            <${FormSection} title="GitHub" level=${3} footer=${label('github_footer_private') + ' ' + label('github_footer_owners')}>
                ${current.githubTokens.map(item => html`<div class="f-form-row" key=${item.owner}>
                    <span>${item.owner !== '' ? item.owner : label('all_others')}</span>
                    <span class="f-form-row__value"><code>${item.preview}</code>
                        <${Button} size="small" variant="danger" onClick=${() => removeToken(item)}>${label('remove')}<//></span>
                </div>`)}
                <form onSubmit=${addToken}>
                    <${Field} label=${label('owner')} for="github_owner" layout="row" error=${errors.owner || null}>
                        <input class="f-input" id="github_owner" maxLength="39" placeholder=${label('all_others')} value=${owner}
                            aria-invalid=${errors.owner ? 'true' : undefined} aria-describedby=${described('github_owner', false, errors.owner)}
                            onInput=${event => setOwner(event.currentTarget.value)} />
                    <//>
                    <${Field} label=${label('github_token')} for="github_token" layout="row" error=${errors.token || null}>
                        <div class="f-input-group">
                            <input class="f-input" type="password" id="github_token" maxLength="255" autocomplete="new-password" required value=${token}
                                aria-invalid=${errors.token ? 'true' : undefined} aria-describedby=${described('github_token', false, errors.token)}
                                onInput=${event => setToken(event.currentTarget.value)} />
                            <${Button} type="submit" aria-busy=${busy === 'addGithubToken' ? 'true' : undefined}>${label('add')}<//>
                        </div>
                    <//>
                </form>
            <//>
        </div>
        <section class="f-stack" aria-labelledby="documentation-pages">
            <h3 class="f-form-section__title" id="documentation-pages">${label('doc_pages')}</h3>
            ${documents.length ? html`
                <div class="f-row">
                    ${documents.length > 1 && html`<${Search} id="search-documents" wrapper=${{ class: 'ai-documents__search' }} label=${label('search')}
                        placeholder=${label('search')} value=${query} onInput=${event => setQuery(event.currentTarget.value)} />`}
                    <div class="f-row">
                        <${Button} aria-busy=${busy === 'index' ? 'true' : undefined} onClick=${() => act('index', {})}>${label('fetch_changes')}<//>
                        <${Button} variant="ghost" aria-busy=${busy === 'force' ? 'true' : undefined}
                            onClick=${async () => (await confirm({ title: label('index_all_confirm'), confirm: label('index_all') })) && act('index', { force: true }, 'force')}>${label('index_all')}<//>
                    </div>
                </div>
                <div class="f-table__scroll" tabindex="0" role="region" aria-label=${label('documentation')}>
                    <${Table}>
                        <thead>
                            <tr>
                                <th>${label('doc_title')}</th>
                                <th>${label('status')}</th>
                                <th>${label('chunks')}</th>
                                <th>${label('doc_indexed')}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            ${shown.map(document => html`<${DocumentRow} key=${document.id} document=${document} act=${act} busy=${busy} sure=${sure} />`)}
                        </tbody>
                    <//>
                </div>` : html`<p class="f-muted">${label('no_docs')}</p>`}
        </section>
        <${FormSection} title=${label('docs_api')} level=${3} footer=${label('docs_api_footer')}>
            <div class="f-form-row">
                ${current.apiKey ? html`
                    <div>
                        <code>${current.apiKey.preview}</code>
                        <p class="f-help">${label('last_used')}: ${current.apiKey.lastUsedAt ? full(current.apiKey.lastUsedAt) : '–'}</p>
                    </div>
                    <div class="f-row">
                        <${Button} size="small" aria-busy=${busy === 'newApiKey' ? 'true' : undefined} onClick=${issueKey}>${label('new_key')}<//>
                        <${Button} size="small" variant="danger" onClick=${revokeKey}>${label('revoke')}<//>
                    </div>` : html`
                    <span>${label('api_key')}</span>
                    <${Button} size="small" aria-busy=${busy === 'newApiKey' ? 'true' : undefined} onClick=${issueKey}>${label('make_key')}<//>`}
            </div>
            <div class="f-form-row">
                <pre>${current.apiExample}</pre>
                <${CopyButton} size="small" value=${current.apiExample} messages=${copyMessages()}>${label('copy')}<//>
            </div>
        <//>
    </div>`;
}

/** A page: its title and where it's from, its state, its chunks (a folder: its pages), when indexed; Index, Disable or Enable, Delete. */
function DocumentRow({ document, act, busy, sure }) {
    const badge = {
        indexed: html`<${Badge} tone="success">${label('doc_indexed')}<//>`,
        failed: html`<${Badge} tone="danger">${label('doc_failed')}<//>`,
        pending: html`<${Badge}>${label('doc_pending')}<//>`,
    }[document.status];
    const remove = async () => {
        if (await sure(label(document.isFolder ? 'delete_folder_confirm' : 'delete_page_confirm'))) {
            act('delete', { documentId: document.id }, 'delete-' + document.id);
        }
    };
    return html`<tr class=${document.inFolder ? 'ai-documents__file' : undefined}>
        <th scope="row">
            <strong>${document.title}</strong>
            ${!document.isEnabled && html` <${Badge}>${label('disabled')}<//>`}
            <br />
            ${document.apiIdentifier !== null ? html`<span class="f-muted">API: ${document.apiIdentifier}</span>`
                : document.isLink ? html`<a href=${document.sourceUrl} target="_blank" rel="noopener noreferrer">${document.sourceUrl}</a>` : document.sourceUrl}
        </th>
        <td data-label=${label('status')}>
            ${badge}
            ${document.lastError && html`<div class="f-error">${document.lastError}</div>`}
        </td>
        <td data-label=${label('chunks')}>${document.isFolder ? plural('doc_page_count', document.chunks, { count: document.chunks }) : document.chunks}</td>
        <td data-label=${label('doc_indexed')}>${document.lastIndexedAt ? full(document.lastIndexedAt) : '–'}</td>
        <td>
            <div class="f-row">
                ${document.isEnabled && html`<${Button} size="small" aria-busy=${busy === 'index-' + document.id ? 'true' : undefined}
                    onClick=${() => act('index', { documentId: document.id }, 'index-' + document.id)}>${label('index')}<//>`}
                <${Button} size="small" aria-busy=${busy === 'enable-' + document.id ? 'true' : undefined}
                    onClick=${() => act('enable', { documentId: document.id, isEnabled: !document.isEnabled }, 'enable-' + document.id)}>${label(document.isEnabled ? 'disable' : 'enable')}<//>
                ${!document.inFolder && html`<${Button} size="small" variant="danger" aria-busy=${busy === 'delete-' + document.id ? 'true' : undefined}
                    onClick=${remove}>${label('delete')}<//>`}
            </div>
        </td>
    </tr>`;
}
