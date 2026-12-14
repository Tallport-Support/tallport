import { html } from 'htm/preact';
import { useEffect, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Alert, Avatar, Button, CopyButton, Disclosure, EmptyState, FormSection, confirm } from 'fruitui/preact';
import { addLabels, appConfig, label } from './config.js';
import { api, byId, result } from './api.js';
import { Cell } from './logs.js';
import { route, seed } from './router.js';

/*
 * Settings › Modules (App\Misc\BrowserApp::modulesData(), App\Jmap\Types\Modules), drawn by
 * router.js: the installed modules (with the page, else Module/get), their new versions asked
 * for once it's open (Module/checkUpdates)
 * and shared by the list and the module beside it. An action that changed what runs (activating,
 * deactivating, a new version) reloads the page, its reports kept for the reloaded page to show;
 * one that didn't shows them in place.
 */

const KEPT = 'tallport.moduleReports';

/** The modules' new versions once checked: { list: [{ id, name, version }], errors }. */
const updates = signal(null);

/** The modules shown, and the one open beside them: { alias, answer (Module/get's) }. */
const shown = signal(null);

function moduleUrl(id) {
    return appConfig().urls.module.replace(':alias', encodeURIComponent(id));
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

/** Settings › Modules with the module open beside them (alias), or null when it isn't there or the user's. */
async function modulesPage(alias) {
    const config = appConfig();
    if (!config.is_admin || !config.is_operator) {
        return null;
    }
    addLabels('modules');
    const seeded = seed('.app-modules-data');
    const answer = result(seeded ? byId(seeded.methodResponses) : await api([['Module/get', {}, 'modules']]), 'modules');
    const module = alias ? answer.list.find(item => item.id === alias) : null;
    if (alias && !module) {
        return null;
    }
    shown.value = { alias, answer };
    const levels = [{ key: 'modules', title: label('modules'), width: 'narrow', back: { href: config.urls.settings, text: label('settings') }, content: html`<${ModuleList} />` }];
    if (module) {
        levels.push({ key: 'module-' + module.id, title: module.name, width: 'narrow', back: { href: config.urls.modules, text: label('modules') }, content: html`<${ModuleDetails} />` });
    }
    return { title: module ? module.name : label('modules'), current: [config.urls.modules, module ? 'true' : 'page'], levels };
}

/** The addresses drawn here. */
export function routes() {
    const urls = appConfig().urls;
    route(urls.modules, () => modulesPage(null));
    route(urls.module, ({ alias }) => modulesPage(alias));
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

function Updates({ show }) {
    const checked = updates.value;
    if (!checked) {
        return null;
    }
    const all = () => upgrade(checked.list.map(update => update.id), '', show);
    return html`
        ${checked.list.length > 0 && html`<${Alert} tone="warning" class="modules-updates"
            actions=${html`<${ActionButton} size="small" run=${all}>${label('update_now')} (${checked.list.length})<//>`}>
            ${label('updates_available')}:
            <ul>${checked.list.map(update => html`<li key=${update.id}><a href=${moduleUrl(update.id)}>${update.name} (${update.version})</a></li>`)}</ul>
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
function ModuleList() {
    const { alias, answer } = shown.value;
    const [stored] = useState(() => kept(''));
    const [reports, setReports] = useState(stored && stored.reports);
    useEffect(() => {
        if (stored && stored.message) {
            toast(stored.message);
        }
        if (answer && answer.list.length && !updates.value) {
            call('Module/checkUpdates', {}).then(checked => {
                updates.value = checked || { list: [], errors: [] };
            });
        }
    }, []);
    return html`
        ${(reports || []).map((report, index) => html`<${Report} report=${report} named=${true} key=${index} />`)}
        ${!answer.list.length ? html`<${EmptyState} title=${label('no_modules')} />` : html`
            <${Updates} show=${setReports} />
            ${answer.brokenLinks.length > 0 && html`<${BrokenLinks} links=${answer.brokenLinks} command=${answer.installCommand} />`}
            <${FormSection} title=${label('installed_modules')} level=${3}>
                ${answer.list.map(module => html`<a key=${module.id} class="f-form-row f-form-row--link" href=${moduleUrl(module.id)}
                    aria-current=${module.id === alias ? 'page' : undefined}>
                    <span class="users-row__person">
                        <${Avatar} src=${module.img} class="module-row__img" />
                        <span class="users-row__name"><span>${module.name}</span><small class="f-help">${label('version')} ${module.version}</small></span>
                    </span>
                    <span class="f-form-row__value">${state(module)}</span>
                </a>`)}
            <//>`}`;
}

/** A module beside the list: what it is and needs, its new version, activating, deactivating, deleting. */
function ModuleDetails() {
    const { alias, answer } = shown.value;
    const module = answer.list.find(item => item.id === alias);
    const [reports, setReports] = useState(() => {
        const stored = kept(alias);
        return stored && stored.reports;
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
        if (!await confirm({ title: label('confirm_delete'), confirm: label('delete'), tone: 'danger' })) {
            return;
        }
        const answer = await call('Module/set', { destroy: [module.id] });
        if (answer && answer.destroyed && answer.destroyed.includes(module.id)) {
            keep('', null, label('module_deleted'));
            return reload(appConfig().urls.modules);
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
