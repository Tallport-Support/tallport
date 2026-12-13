import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Alert, Avatar, Button, CopyButton, Disclosure, EmptyState, FormSection, confirm } from 'fruitui/preact';
import { addLabels, label } from './config.js';
import { api, byId, result } from './api.js';
import { Cell } from './logs.js';

/*
 * Settings › Modules (App\Misc\BrowserApp::modulesData(), App\Jmap\Types\Modules): the installed
 * modules come with the page, their new versions are asked for once it's open (Module/checkUpdates)
 * and shared by the list and the module beside it. An action that changed what runs (activating,
 * deactivating, a new version) reloads the page, its reports kept for the reloaded page to show;
 * one that didn't shows them in place.
 */

const KEPT = 'tallport.moduleReports';

/** The modules' new versions once checked: { list: [{ id, name, version }], errors }. */
const updates = signal(null);

function pageData() {
    const element = document.querySelector('.app-modules-data');
    try {
        return element ? JSON.parse(element.textContent) : null;
    } catch (error) {
        return null;
    }
}

function modules(data) {
    try {
        return data ? result(byId(data.methodResponses), 'modules') : null;
    } catch (error) {
        return null;
    }
}

function moduleUrl(data, id) {
    return data.moduleUrl.replace(':alias', encodeURIComponent(id));
}

async function call(name, args) {
    try {
        return result(await api([[name, args, 'c']]), 'c');
    } catch (error) {
        toast(label('error'), 'danger');
        return null;
    }
}

function toast(message, tone = 'success') {
    if (message) {
        window.Tallport.toast(message, tone);
    }
}

/** Opened in place, as wire:navigate does; with a modifier key, where the browser opens it. */
function go(event) {
    if (event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    event.preventDefault();
    const href = event.currentTarget.href;
    window.Livewire && window.Livewire.navigate ? window.Livewire.navigate(href) : (window.location.href = href);
}

/** Reports kept over a reload, for the column they belong to: a module's ID, or '' for the list. */
function keep(where, reports, message = null) {
    sessionStorage.setItem(KEPT, JSON.stringify({ where, reports, message }));
}

function kept(where) {
    try {
        const stored = JSON.parse(sessionStorage.getItem(KEPT) || 'null');
        if (stored && stored.where === where) {
            sessionStorage.removeItem(KEPT);
            return stored;
        }
    } catch (error) {
        sessionStorage.removeItem(KEPT);
    }
    return null;
}

/** Goes to the page anew (the module's code changed what it shows); busy until it has. */
function reload(url = null) {
    url ? (window.location.href = url) : window.location.reload();
    return new Promise(() => {});
}

/** A button that waits for its action: busy meanwhile (FruitUI shows a spinner, ignores clicks). */
function ActionButton({ run, children, ...rest }) {
    const [busy, setBusy] = useState(false);
    const click = async () => {
        setBusy(true);
        try {
            await run();
        } finally {
            setBusy(false);
        }
    };
    return html`<${Button} aria-busy=${busy ? 'true' : undefined} onClick=${click} ...${rest}>${children}<//>`;
}

/** What an action did: its message (with the module's name after Update All), then what its commands printed, folded. */
function Report({ report, named }) {
    return html`<${Alert} tone=${report.ok ? 'success' : 'danger'} class="modules-report">
        ${named && report.name && html`<strong>${report.name}:</strong> `}<${Cell} cell=${report.message} />
        ${report.output && html`<${Disclosure} variant="quiet" title=${label('output')}><pre class="logs-pre">${report.output}</pre><//>`}
    <//>`;
}

function state(module) {
    return module.active ? label('module_active') : label('module_inactive');
}

/** Installs new versions; once one is in, the page reloads, the reports kept for it. */
async function upgrade(ids, where, show) {
    const answer = await call('Module/upgrade', { ids });
    if (!answer) {
        return;
    }
    const reports = Object.values(answer.reports);
    if (reports.some(report => report.ok)) {
        keep(where, reports);
        return reload();
    }
    show(reports);
}

function Updates({ data, show }) {
    const checked = updates.value;
    if (!checked) {
        return null;
    }
    const all = () => upgrade(checked.list.map(update => update.id), '', show);
    return html`
        ${checked.list.length > 0 && html`<${Alert} tone="warning" class="modules-updates"
            actions=${html`<${ActionButton} size="small" run=${all}>${label('update_now')} (${checked.list.length})<//>`}>
            ${label('updates_available')}:
            <ul>${checked.list.map(update => html`<li key=${update.id}><a href=${moduleUrl(data, update.id)} onClick=${go}>${update.name} (${update.version})</a></li>`)}</ul>
        <//>`}
        ${checked.errors.map((error, index) => html`<p class="f-help module-update-error" key=${index}>${error}</p>`)}`;
}

/** Links in public/modules Tallport couldn't make, and the command that makes them. */
function BrokenLinks({ links, command }) {
    return html`<${Alert} tone="danger">
        <strong>${label('broken_links')}</strong>
        <ul>${links.map(([from, to]) => html`<li key=${from}>${from} -> ${to}</li>`)}</ul>
        <p class="f-help">${label('links_help')}</p>
        <div class="system-problem__command"><code>${command}</code><${CopyButton} value=${command}
            messages=${{ copy: label('copy'), copied: label('copied'), failed: label('copy_failed') }} /></div>
    <//>`;
}

/** Settings › Modules: what an action reported, new versions, then a row per module with its state. */
export function ModuleList() {
    const data = useRef(pageData()).current;
    const [answer] = useState(() => {
        addLabels(data && data.labels);
        return modules(data);
    });
    const [shown] = useState(() => kept(''));
    const [reports, setReports] = useState(shown && shown.reports);
    useEffect(() => {
        if (shown && shown.message) {
            toast(shown.message);
        }
        if (answer && answer.list.length && !updates.value) {
            call('Module/checkUpdates', {}).then(checked => {
                updates.value = checked || { list: [], errors: [] };
            });
        }
    }, []);
    if (!answer) {
        return html`<${Alert} tone="danger">${label('error')}<//>`;
    }
    return html`
        ${(reports || []).map((report, index) => html`<${Report} report=${report} named=${true} key=${index} />`)}
        ${!answer.list.length ? html`<${EmptyState} title=${label('no_modules')} />` : html`
            <${Updates} data=${data} show=${setReports} />
            ${answer.brokenLinks.length > 0 && html`<${BrokenLinks} links=${answer.brokenLinks} command=${answer.installCommand} />`}
            <${FormSection} title=${label('installed_modules')} level=${3}>
                ${answer.list.map(module => html`<a key=${module.id} class="f-form-row f-form-row--link" href=${moduleUrl(data, module.id)} onClick=${go}
                    aria-current=${module.id === data.alias ? 'page' : undefined}>
                    <span class="users-row__person">
                        <${Avatar} src=${module.img} class="module-row__img" />
                        <span class="users-row__name"><span>${module.name}</span><small class="f-help">${label('version')} ${module.version}</small></span>
                    </span>
                    <span class="f-form-row__value">${state(module)}</span>
                </a>`)}
            <//>`}`;
}

/** A module beside the list: what it is and needs, its new version, activating, deactivating, deleting. */
export function ModuleDetails() {
    const data = useRef(pageData()).current;
    const [answer] = useState(() => {
        addLabels(data && data.labels);
        return modules(data);
    });
    const module = answer && answer.list.find(item => item.id === data.alias);
    const [reports, setReports] = useState(() => {
        const shown = kept(data ? data.alias : null);
        return shown && shown.reports;
    });
    if (!module) {
        return null;
    }
    const update = updates.value && updates.value.list.find(item => item.id === module.id);

    const setActive = async active => {
        const answer = await call('Module/set', { update: { [module.id]: { active } } });
        if (!answer) {
            return;
        }
        const report = answer.reports[module.id] || { ok: false, message: answer.notUpdated[module.id].description };
        if (answer.updated && module.id in answer.updated) {
            keep(module.id, [report]);
            return reload();
        }
        setReports([report]);
    };
    const remove = async () => {
        if (!await confirm({ message: label('confirm_delete'), confirm: label('delete'), tone: 'danger' })) {
            return;
        }
        const answer = await call('Module/set', { destroy: [module.id] });
        if (answer && answer.destroyed && answer.destroyed.includes(module.id)) {
            keep('', null, label('module_deleted'));
            return reload(data.url);
        }
        if (answer) {
            toast(answer.notDestroyed[module.id].description, 'danger');
        }
    };

    return html`
        ${(reports || []).map((report, index) => html`<${Report} report=${report} key=${index} />`)}
        <${FormSection}>
            <div class="f-form-row">
                <span class="users-row__person">
                    <${Avatar} src=${module.img} class="module-row__img" />
                    <span class="users-row__name"><span>${module.name}</span><small class="f-help">${module.description}</small></span>
                </span>
                <span class="f-form-row__value">${state(module)}</span>
            </div>
            <div class="f-form-row"><span>${label('version')}</span><span class="f-form-row__value">${module.version}</span></div>
            ${module.author && html`<div class="f-form-row"><span>${label('author')}</span>${module.authorUrl
                ? html`<a href=${module.authorUrl} target="_blank" rel="noopener">${module.author}</a>`
                : html`<span class="f-form-row__value">${module.author}</span>`}</div>`}
            ${module.detailsUrl && html`<a class="f-form-row f-form-row--link" href=${module.detailsUrl} target="_blank" rel="noopener"><span>${label('view_details')}</span></a>`}
        <//>
        ${module.needs.map(([what, which], index) => html`<p class="f-error" key=${index}>${what}: <strong>${which}</strong></p>`)}
        ${update && html`<${Alert} tone="warning" class="alert-module-update"
            actions=${html`<${ActionButton} size="small" run=${() => upgrade([module.id], module.id, setReports)}>${label('update_now')}<//>`}>
            ${label('new_version')}: <strong>${update.version}</strong>${module.detailsUrl && html` (<a href=${module.detailsUrl + '?changelog=1'} target="_blank" rel="noopener">${label('view_details')}</a>)`}
        <//>`}
        ${(module.runs || module.active) && html`<${FormSection}><div class="f-form-row">
            ${module.active
                ? html`<${ActionButton} run=${() => setActive(false)}>${label('deactivate')}<//>`
                : html`<${ActionButton} variant="primary" run=${() => setActive(true)}>${label('activate')}<//>`}
        </div><//>`}
        ${!module.active && html`<${FormSection} title=${label('danger_zone')} level=${3}><div class="f-form-row">
            <${ActionButton} variant="danger" run=${remove}>${label('delete')}<//>
        </div><//>`}`;
}
