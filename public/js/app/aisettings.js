import { html } from 'htm/preact';
import { useRef, useState } from 'preact/hooks';
import { Alert, Button, Disclosure, Field, FormSection, Select, Switch, Table, confirm } from 'fruitui/preact';
import { label } from './config.js';
import { described, go } from './mailboxsettings.js';
import { choices, fields, useAutoSave } from './appsettings.js';

/*
 * Settings › AI and AI Provided by the Host (App\Misc\BrowserApp::appSettingsData(), App\Jmap\Types\AiSettings),
 * saved as they change, as General is (js/app/appsettings.js). A set of keys: its providers, each
 * feature's primary and backup model (with how their last calls went), and the documentation's
 * embeddings. AI also has whether to use the installation's own keys when the host provides AI,
 * how documentation is split and found, and how conversations use the AI. AI Provided by the Host
 * is the operator's (HOSTING.md): its keys, the host… properties.
 */

/** A set's property: the installation's own as it is, the host's with "host" before it. */
const named = (host, property) => (host ? 'host' + property[0].toUpperCase() + property.slice(1) : property);

const preset = id => choices.presets.find(one => one.id === id) || choices.presets[0];

/** A provider as people tell it apart: its name, and its address when it isn't the usual. */
function providerName(provider) {
    let host = '';
    try {
        host = provider.baseUrl ? new URL(provider.baseUrl).host : '';
    } catch (error) {
        host = '';
    }
    return preset(provider.provider).name + (host ? ' · ' + host : '');
}

/** A provider's fields: change(values, now) keeps a change, saved at once or when the field is left (saveNow). */
function ProviderFields({ id, provider, change, saveNow, error }) {
    const chosen = preset(provider.provider);
    const input = (field, title, more = {}, description = null) => {
        const fieldId = id + '-' + field;
        return html`<${Field} label=${title} for=${fieldId} description=${description} error=${error(field)}>
            <input class="f-input" id=${fieldId} value=${provider[field] ?? ''} aria-invalid=${error(field) ? 'true' : undefined}
                aria-describedby=${described(fieldId, description, error(field))} onInput=${event => change({ [field]: event.currentTarget.value })}
                onChange=${saveNow} ...${more} />
        <//>`;
    };
    return html`<div class="settings-form">
        <${Field} label=${label('ai_provider')} for=${id + '-provider'} error=${error('provider')}>
            <${Select} id=${id + '-provider'} value=${provider.provider} aria-describedby=${described(id + '-provider', false, error('provider'))}
                onChange=${event => change({ provider: event.currentTarget.value }, true)}>
                ${choices.presets.map(one => html`<option key=${one.id} value=${one.id}>${one.name}</option>`)}
            <//>
        <//>
        ${input('apiKey', label('api_key'), { type: 'password', autocomplete: 'new-password' })}
        ${input('baseUrl', label('ai_base_url'), { type: 'url', placeholder: chosen.baseUrl }, label('ai_base_url_help'))}
        ${chosen.fastMode && html`<${Field} label=${label('ai_fast_mode')} for=${id + '-fastMode'} layout="row" description=${chosen.fastMode}>
            <${Switch} id=${id + '-fastMode'} checked=${!!provider.fastMode} aria-describedby=${id + '-fastMode-description'}
                onChange=${event => change({ fastMode: event.currentTarget.checked }, true)} />
        <//>`}
    </div>`;
}

/** A set of keys: its providers, each feature's models, the documentation's embeddings. */
function Keys({ state, host }) {
    const { form, set, saveNow, errors } = state;
    const { text, select } = fields(state);
    const name = property => named(host, property);
    const providers = form[name('providers')];
    const models = form[name('models')];
    const status = form[name('modelStatus')];
    const [adding, setAdding] = useState(null);
    // Where focus goes once the new provider's fields show, or a provider is added or removed.
    const addArea = useRef(null);
    const focusLater = selector => setTimeout(() => addArea.current && addArea.current.querySelector(selector)?.focus());
    const providerError = key => field => errors[name('providers') + '/' + key + '/' + field] || null;
    const change = index => (values, now = false) => set(name('providers'), providers.map((one, at) => (at === index ? { ...one, ...values } : one)), now);
    const remove = async index => {
        if (await confirm({ title: label('ai_remove_provider'), message: label('ai_remove_provider_help'), confirm: label('remove'), tone: 'danger' })) {
            set(name('providers'), providers.filter((one, at) => at !== index), true);
            focusLater('button');
        }
    };
    const add = () => {
        set(name('providers'), [...providers, adding], true);
        setAdding(null);
        focusLater('button');
    };
    // A backup is saved once complete: its provider with a model, or None.
    const setModel = (feature, slot, values, now = false) => {
        const current = models[feature][slot] || { provider: '', model: '' };
        set(name('models'), { ...models, [feature]: { ...models[feature], [slot]: { ...current, ...values } } }, now);
    };
    const slots = [['primary', label('ai_primary')], ['backup', label('ai_backup')]];
    const embedding = form[name('embeddingProvider')];
    const embeddingPreset = embedding === 'same' ? preset(providers[0] && providers[0].provider) : preset(embedding);
    return html`
        <${FormSection} title=${label('ai_providers')} level=${3} footer=${label('ai_providers_footer')}>
            ${providers.map((provider, index) => {
                const key = provider.id || 'new';
                return html`<${Disclosure} key=${key} class="ai-provider-block" title=${providerName(provider)}>
                    <${ProviderFields} id=${'settings-' + name('providers') + '-' + key} provider=${provider} change=${change(index)} saveNow=${saveNow}
                        error=${providerError(key)} />
                    ${(host || providers.length > 1) && html`<div class="f-row">
                        <${Button} size="small" variant="danger" onClick=${() => remove(index)}
                            aria-describedby=${'settings-' + name('providers') + '-' + key + '-remove'}>${label('ai_remove_provider')}<//>
                        <span class="f-help" id=${'settings-' + name('providers') + '-' + key + '-remove'}>${label('ai_remove_provider_help')}</span>
                    </div>`}
                <//>`;
            })}
            <div ref=${addArea}>${adding ? html`<div class="ai-provider-new">
                <${ProviderFields} id=${'settings-' + name('providers') + '-adding'} provider=${adding} saveNow=${() => {}} error=${() => null}
                    change=${values => setAdding(previous => ({ ...previous, ...values }))} />
                <div class="f-row">
                    <${Button} size="small" variant="primary" onClick=${add}
                        disabled=${preset(adding.provider).requiresApiKey && !adding.apiKey}>${label('add')}<//>
                    <${Button} size="small" onClick=${() => {
                        setAdding(null);
                        focusLater('button');
                    }}>${label('cancel')}<//>
                </div>
            </div>` : html`<${Button} size="small" onClick=${() => {
                setAdding({ provider: 'openai', apiKey: '', baseUrl: '', fastMode: false });
                focusLater('select');
            }}>${label('ai_add_provider')}<//>`}</div>
        <//>
        <${FormSection} title=${label('ai_models')} level=${3} footer=${label('ai_models_footer')}>
            <div class="f-table__scroll" tabindex="0" role="region" aria-label=${label('ai_models')}>
                <${Table} class="ai-models">
                    <thead>
                        <tr>
                            <th>${label('ai_feature')}</th>
                            ${slots.map(([slot, title]) => html`<th key=${slot}>${title}</th>`)}
                        </tr>
                    </thead>
                    <tbody>
                        ${choices.features.map(([feature, featureName]) => html`<tr key=${feature}>
                            <th scope="row">${featureName}</th>
                            ${slots.map(([slot, title]) => {
                                const model = models[feature][slot] || { provider: '', model: '' };
                                const calls = status[feature][slot];
                                const error = errors[name('models') + '/' + feature + '/' + slot] || null;
                                return html`<td key=${slot} data-label=${title}>
                                    <div class="ai-model-choice">
                                        <${Select} value=${model.provider} aria-label=${featureName + ': ' + title + ' · ' + label('ai_provider')}
                                            onChange=${event => setModel(feature, slot, { provider: event.currentTarget.value },
                                                slot === 'primary' || event.currentTarget.value === '' || !!model.model)}>
                                            ${slot === 'backup' && html`<option value="">${label('none')}</option>`}
                                            ${providers.filter(one => one.id).map(one => html`<option key=${one.id} value=${one.id}>${providerName(one)}</option>`)}
                                        <//>
                                        <input class="f-input" value=${model.model} maxLength="255" aria-label=${featureName + ': ' + title}
                                            placeholder=${slot === 'primary' ? choices.defaultModel : ''} disabled=${slot === 'backup' && !model.provider}
                                            aria-invalid=${error ? 'true' : undefined} onInput=${event => setModel(feature, slot, { model: event.currentTarget.value })}
                                            onChange=${saveNow} />
                                    </div>
                                    ${error && html`<p class="f-error">${error}</p>`}
                                    ${calls && html`<a href=${calls.url} onClick=${go}
                                        class=${'ai-model-status' + (calls.failing ? ' ai-model-status--failing' : '')}>${calls.text}</a>`}
                                </td>`;
                            })}
                        </tr>`)}
                    </tbody>
                <//>
            </div>
        <//>
        <${FormSection} title=${label('ai_docs_section')} level=${3}>
            ${!form[name('embeddingsAvailable')] && html`<${Alert} tone="warning">${label('ai_no_embeddings')}<//>`}
            ${select(name('embeddingProvider'), label('ai_embedding_provider'),
                [['same', label('ai_same_provider')], ...choices.presets.filter(one => one.embeddingModel).map(one => [one.id, one.name])])}
            ${text(name('embeddingApiKey'), label('ai_embedding_api_key'), { type: 'password', autocomplete: 'new-password' }, label('ai_embedding_api_key_help'))}
            ${text(name('embeddingBaseUrl'), label('ai_embedding_base_url'), { type: 'url', placeholder: embedding === 'same' ? '' : embeddingPreset.baseUrl },
                label('ai_embedding_base_url_help'))}
            ${text(name('embeddingModel'), label('ai_embedding_model'), { maxLength: 255, placeholder: embeddingPreset.embeddingModel || '' })}
        <//>`;
}

/** Settings › AI: the installation's own keys (unless the host's are used), documentation, conversations. */
export function AiSettings() {
    const state = useAutoSave();
    const { form } = state;
    const { number, select, toggle } = fields(state);
    const own = !form.hostProvides || form.ownKeys;
    return html`<form id="page-form" class="settings-form" onSubmit=${event => event.preventDefault()}>
        ${form.hostProvides && html`<${FormSection}>${toggle('ownKeys', label('ai_own_keys'), label('ai_own_keys_help'))}<//>`}
        ${own && html`<${Keys} state=${state} host=${false} />`}
        <${FormSection}>
            ${number('chunkSize', label('ai_chunk_size'), { min: 500, max: 20000 })}
            ${number('chunkOverlap', label('ai_chunk_overlap'), { min: 0, max: 5000 })}
            ${number('retrievalLimit', label('ai_retrieval_limit'), { min: 1, max: 20 })}
        <//>
        <${FormSection} title=${label('conversations')} level=${3}>
            ${select('language', label('ai_language'), choices.languages, label('ai_language_help'))}
            ${number('summaryStart', label('ai_summary_start'), { min: 0, max: 10 }, label('ai_summary_start_help'))}
            ${number('draftsPerDay', label('ai_drafts_per_day'), { min: 0, max: 10000 }, label('ai_drafts_per_day_help'))}
            ${own && number('dailyTokens', label('ai_daily_tokens'), { min: 0, max: 1000000000 }, label('ai_daily_tokens_help'))}
            ${number('translationsPerCustomerHour', label('ai_translations_per_hour'), { min: 0, max: 10000 }, label('ai_translations_per_hour_help'))}
        <//>
    </form>`;
}

/** Settings › AI Provided by the Host: the host's keys and its daily limit (the operator's). */
export function AiHostSettings() {
    const state = useAutoSave();
    const { number } = fields(state);
    return html`<form id="page-form" class="settings-form" onSubmit=${event => event.preventDefault()}>
        <${Keys} state=${state} host=${true} />
        <${FormSection}>
            ${number('hostDailyTokens', label('ai_daily_tokens'), { min: 0, max: 1000000000 }, label('ai_daily_tokens_help'))}
        <//>
    </form>`;
}
