import { html } from 'htm/preact';
import { useEffect, useState } from 'preact/hooks';
import { Alert, Badge, Button, CopyButton, Dialog, Disclosure, Field, FormSection, Segment, Segmented, Select, Skeleton, Switch, confirm, dialog } from 'fruitui/preact';
import { Icon } from './icons.js';
import { addLabels, appConfig, choice, label } from './config.js';
import { api, result } from './api.js';
import { route } from './router.js';

/*
 * System Status (system/status, App\Jmap\Types\SystemStatus), drawn by router.js: what needs attention, the facts, the
 * background tasks and jobs, Maintenance and Files, from System/status after the page (some checks
 * take a while); its actions through System/run, then the status anew. Updating Tallport goes
 * through SystemController::ajax(), which keeps answering a page opened before the update.
 */

/** The operator's two pages in Settings. */
function systemPage(key, heading, Page) {
    const config = appConfig();
    if (!config.is_admin || !config.is_operator) {
        return null;
    }
    addLabels('system');
    const title = label(heading);
    return { title, current: [config.urls[key], 'page'], levels: [{ key, title, width: 'narrow', content: html`<${Page} />` }] };
}

export function routes() {
    route(appConfig().urls.system, async () => systemPage('system', 'status', SystemStatus));
    route(appConfig().urls.system_updates, async () => systemPage('system_updates', 'software_update', SoftwareUpdate));
}

async function call(name, args) {
    return result(await api([[name, args, 'c']]), 'c');
}

function toast(message, tone = 'success') {
    if (message) {
        window.Tallport.toast(message, tone);
    }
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
    return html`<${Button} size="small" aria-busy=${busy ? 'true' : undefined} onClick=${click} ...${rest}>${children}<//>`;
}

function Command({ value }) {
    return html`<div class="system-problem__command"><code>${value}</code><${CopyButton} value=${value}
        messages=${{ copy: label('copy'), copied: label('copied'), failed: label('copy_failed') }} /></div>`;
}

const help = text => (Array.isArray(text) ? text : text ? [text] : []).map(line => html`<p class="f-help">${line}</p>`);

function Check({ check }) {
    return html`<span class="system-status__check" title=${check.title || undefined}><${Icon} name="circle-check" /> ${check.text}</span>`;
}

/** A fact: its name and help, and its value, check or badge. */
function Row({ row }) {
    if (row.kind === 'protocol') {
        const https = window.location.protocol === 'https:';
        return html`<div class="f-form-row" id=${row.id}>
            <div>
                <span>${row.label}</span>
                ${!https && html`<p class="f-help" id="protocol_push_notifications">${row.help}</p>`}
                ${https && row.command && html`<div id="session_secure_cookie" class="system-status__command">
                    <span class="f-help">${row.command.intro}:</span> <${Command} value=${row.command.value} />
                </div>`}
            </div>
            <span class="f-row">${https ? html`<span class="f-muted" id="system-app-protocol">HTTPS</span>` : html`<${Badge} tone="warning">HTTP<//>`}</span>
        </div>`;
    }
    return html`<div class="f-form-row" id=${row.id}>
        <div>
            ${row.url ? html`<a href=${row.url}>${row.label}</a>` : html`<span>${row.label}</span>`}
            ${help(row.help)}
        </div>
        ${row.check ? html`<${Check} check=${row.check} />`
            : row.badge ? html`<${Badge} tone=${row.badge.tone}>${row.badge.text}<//>`
            : html`<span class="f-muted">${row.value}</span>`}
    </div>`;
}

/** A problem and its fix. */
function Problem({ problem, runAction, refresh }) {
    const actions = {
        migrateDb: html`<${ActionButton} run=${() => runAction('migrateDb')}>${label('update_database')}<//>`,
        retryAllFailedJobs: html`<${ActionButton} run=${() => runAction('retryAllFailedJobs')}>${label('retry_all')}<//>`,
        checkAgain: html`<${ActionButton} run=${refresh}>${label('check_again')}<//>`,
    };
    return html`<div class="f-form-row system-problem">
        <div class="system-problem__main">
            <${Icon} name="triangle-alert" class=${'f-icon system-problem__icon system-problem__icon--' + problem.tone} />
            <div class="system-problem__body">
                <strong>${problem.text}</strong>
                ${help(problem.explanation)}
                ${help(problem.help)}
                ${problem.commandIntro && html`<p class="f-help">${problem.commandIntro}</p>`}
                ${problem.command && html`<${Command} value=${problem.command} />`}
                ${problem.link && html`<p class="f-help"><a href=${problem.link.url}>${problem.link.text}</a></p>`}
            </div>
        </div>
        ${problem.action && actions[problem.action]}
    </div>`;
}

/** Fetch Emails Now: the command's output in the dialog. */
function FetchNow({ open, close }) {
    const [days, setDays] = useState(3);
    const [unseen, setUnseen] = useState(true);
    const [debug, setDebug] = useState(false);
    const [running, setRunning] = useState(false);
    const [output, setOutput] = useState('');
    useEffect(() => {
        if (open) {
            setOutput('');
        }
    }, [open]);
    const submit = async event => {
        event.preventDefault();
        setRunning(true);
        setOutput('');
        try {
            const answer = await call('System/run', { action: 'fetchEmails', days: Math.max(1, Number(days) || 1), unseen, debug });
            setOutput(answer.output || label('done'));
        } catch (error) {
            toast(label('error'), 'danger');
        } finally {
            setRunning(false);
        }
    };
    return html`<${Dialog} open=${open} onClose=${close} aria-labelledby="fetch-now-title">
        <form onSubmit=${submit}>
            <header class="f-dialog__header"><h2 id="fetch-now-title">${label('fetch_emails_now')}</h2></header>
            <div class="f-dialog__body f-stack">
                <${Field} label=${label('days')} for="fetch-now-days" description=${label('days_help')}>
                    <input type="number" id="fetch-now-days" class="f-input" min="1" value=${days} onInput=${event => setDays(event.currentTarget.value)} />
                <//>
                <div>
                    <${Segmented} legend=${label('messages')}>
                        <${Segment} name="fetch_now_unseen" value="1" checked=${unseen} onChange=${() => setUnseen(true)}>${label('unread_only')}<//>
                        <${Segment} name="fetch_now_unseen" value="0" checked=${!unseen} onChange=${() => setUnseen(false)}>${label('all')}<//>
                    <//>
                    <p class="f-help">${label('all_help')}</p>
                </div>
                <${Switch} id="fetch-now-debug" checked=${debug} onChange=${event => setDebug(event.currentTarget.checked)} description=${label('debug_help')}>${label('debug_output')}<//>
                ${output && html`<pre class="system-tools__output" role="status">${output}</pre>`}
            </div>
            <footer class="f-dialog__footer">
                <${Button} onClick=${close}>${output ? label('done') : label('cancel')}<//>
                <${Button} type="submit" variant="primary" aria-busy=${running ? 'true' : undefined}>${label('fetch')}<//>
            </footer>
        </form>
    <//>`;
}

function Tasks({ status, openFetch }) {
    return html`<${FormSection} title=${label('background_tasks')} id="cron">
        ${status.tasks.map(task => html`<div class="f-form-row" key=${task.help}>
            <div>
                <span>${task.name}</span>
                <p class="f-help">${task.help}</p>
                ${task.note && html`<p class="f-help">${task.note}</p>`}
            </div>
            <span class="f-row system-status__task-state">
                ${task.value && html`<span class="f-muted">${task.value}</span>`}
                ${!task.running && !task.restarting && html`<${Badge} tone="danger">${label('not_running')}<//>`}
                ${task.fetchNow && html`<${Button} size="small" onClick=${openFetch}>${label('fetch_now')}<//>`}
            </span>
        </div>`)}
        <${Disclosure} title=${label('cant_use_cron')}>
            <p class="f-help">${label('crontab_intro')}</p>
            <${Command} value=${status.crontab} />
            <p class="f-help">${label('web_cron')}:</p>
            <${Command} value=${status.webCronUrl} />
        <//>
    <//>`;
}

const details = job => job.details.map((detail, index) => html`${index > 0 && ' · '}${detail.url ? html`<a href=${detail.url} target="_blank">${detail.text}</a>` : detail.text}`);

function Jobs({ status, runAction }) {
    const [queue, setQueue] = useState(status.failedQueues[0] || '');
    const queued = status.queuedJobs;
    const failed = status.failedJobs;
    const viewDetails = async job => {
        try {
            const answer = await call('System/run', { action: 'jobDetails', jobId: job.id });
            const pre = text => {
                const element = document.createElement('pre');
                element.textContent = text;
                return element.outerHTML;
            };
            dialog({ title: job.name, html: (answer.command ? pre(answer.command) : '') + pre(answer.exception), size: 'large' });
        } catch (error) {
            toast(label('error'), 'danger');
        }
    };
    return html`
        <${FormSection} title=${label('queued_jobs') + (queued.length ? ' · ' + queued.length : '')} id="jobs" footer=${queued.length ? label('queued_help') : null}>
            ${queued.length ? queued.map(job => html`<div class="f-form-row system-status__job" key=${job.id}>
                <div><span>${job.name}</span><p class="f-help">${details(job)}</p></div>
                <span class="f-row system-status__job-actions">
                    ${job.logUrl && html`<a href=${job.logUrl} target="_blank" class="f-button f-button--ghost f-button--small">${label('view_log')}</a>`}
                    <${ActionButton} variant="ghost" run=${() => runAction('cancelJob', { jobId: job.id })}>${label('cancel')}<//>
                    ${job.mayRetry && html`<${ActionButton} run=${() => runAction('retryJob', { jobId: job.id })}>${label('retry')}<//>`}
                </span>
            </div>`) : html`<div class="f-form-row"><span class="f-muted">${label('no_queued_jobs')}</span></div>`}
        <//>
        <${FormSection} title=${label('failed_jobs') + (failed.length ? ' · ' + failed.length : '')} id="failed-jobs" footer=${queued.length || failed.length ? label('jobs_cleaned') : null}>
            ${failed.length > 0 && html`<div class="f-form-row">
                <div>
                    <span>${choice('jobs_failed', failed.length)}</span>
                    <p class="f-help">${label('failed_help')}</p>
                </div>
                <span class="f-row">
                    <${Select} class="system-status__queue" aria-label=${label('queue')} value=${queue} onChange=${event => setQueue(event.currentTarget.value)}>
                        ${status.failedQueues.map(name => html`<option key=${name} value=${name}>${label('queue')}: ${name}</option>`)}
                    <//>
                    <${ActionButton} variant="ghost" run=${() => runAction('deleteFailedJobs', { queue })}>${label('delete')}<//>
                    <${ActionButton} run=${() => runAction('retryFailedJobs', { queue })}>${label('retry')}<//>
                </span>
            </div>`}
            ${failed.length ? failed.map(job => html`<div class="f-form-row system-status__job" key=${job.id}>
                <div><span>${job.name}</span><p class="f-help">${details(job)}</p></div>
                <span class="f-row system-status__job-actions">
                    ${job.logUrl && html`<a href=${job.logUrl} target="_blank" class="f-button f-button--ghost f-button--small">${label('view_log')}</a>`}
                    <${Button} variant="ghost" size="small" onClick=${() => viewDetails(job)}>${label('view_details_button')}<//>
                </span>
            </div>`) : html`<div class="f-form-row"><span class="f-muted">${label('no_failed_jobs')}</span></div>`}
        <//>`;
}

function Maintenance({ status, runAction, output }) {
    const signOut = async () => {
        const ok = await confirm({ title: label('sign_out_title'), message: label('sign_out_message'), confirm: label('sign_out_everyone'), tone: 'danger' });
        if (ok) {
            await runAction('logoutUsers');
            window.location.reload();
        }
    };
    return html`
        <${FormSection} title=${label('maintenance')} id="maintenance">
            <div class="f-form-row">
                <div><span>${label('clear_cache')}</span><p class="f-help">${label('clear_cache_help')}</p></div>
                <${ActionButton} run=${() => runAction('clearCache')}>${label('clear_cache')}<//>
            </div>
            <div class="f-form-row">
                <div><span>${label('update_database')}</span><p class="f-help">${status.migrationsWaiting ? label('db_waiting') : label('db_current')}</p></div>
                <${ActionButton} run=${() => runAction('migrateDb')} disabled=${!status.migrationsWaiting}>${label('update_database')}<//>
            </div>
            <div class="f-form-row">
                <div><span>${label('sign_out_everyone')}</span><p class="f-help">${label('sign_out_help')}</p></div>
                <${ActionButton} variant="danger" run=${signOut}>${label('sign_out_button')}<//>
            </div>
        <//>
        ${output && html`<pre class="system-tools__output" role="status">${output}</pre>`}`;
}

const FILE_GROUPS = ['unexpected', 'changed', 'missing'];

function Files({ version }) {
    const [found, setFound] = useState(null);
    const check = async action => {
        try {
            const answer = await call('System/run', { action });
            setFound(answer);
        } catch (error) {
            toast(label('error'), 'danger');
        }
    };
    const deleteLeftovers = async () => {
        const ok = await confirm({ title: label('delete_leftovers_title'), message: label('delete_leftovers_message'), confirm: label('delete_leftovers'), tone: 'danger' });
        if (ok) {
            await check('deleteLeftovers');
        }
    };
    const files = found && found.files;
    return html`<${FormSection} title=${label('files')} id="files">
        <div class="f-form-row">
            <div><span>${label('check_files')}</span><p class="f-help">${label('check_files_help', { version })}</p></div>
            <${ActionButton} run=${() => check('checkFiles')}>${label('check_files')}<//>
        </div>
        ${found && found.error && html`<div class="f-form-row"><${Alert} tone="danger">${found.error}<//></div>`}
        ${found && found.message && html`<div class="f-form-row"><p class="system-status__ok" role="status"><${Icon} name="circle-check" /> ${found.message}</p></div>`}
        ${files && !FILE_GROUPS.some(group => files[group].length) && html`<div class="f-form-row"><p class="system-status__ok" role="status"><${Icon} name="circle-check" /> ${label('all_files_match')}</p></div>`}
        ${files && FILE_GROUPS.filter(group => files[group].length).map(group => html`<div class="f-form-row system-files__group" key=${group}>
            <${Disclosure} title=${label(group + '_files') + ' · ' + files[group].length}>
                <p class="f-help">${label(group + '_help')}</p>
                <ul class="system-files__list">
                    ${files[group].map(path => html`<li key=${path}><code>${path}</code>${group === 'unexpected' && files.leftovers.includes(path) && html` <${Badge}>${label('leftover')}<//>`}</li>`)}
                </ul>
            <//>
            ${group === 'unexpected' && files.leftovers.length > 0 && html`<${ActionButton} variant="danger" run=${deleteLeftovers}>${label('delete_leftovers_button')}<//>`}
        </div>`)}
    <//>`;
}

/** Update Now and Check for Updates (SystemController::ajax()). */
function useUpdates(ajax, refresh) {
    const post = data => window.Tallport.post(ajax, data);
    // The background update until it ends; while files are being replaced a request may fail,
    // which only means asking again.
    const finished = () => new Promise(resolve => {
        const ask = () => setTimeout(async () => {
            const response = await post({ action: 'update_status' });
            if (!window.Tallport.isSuccess(response) || !response.finished) {
                ask();
            } else {
                resolve(response);
            }
        }, 3000);
        ask();
    });
    const update = async () => {
        const ok = await confirm({ title: label('update_now'), message: label('confirm_update'), confirm: label('update'), tone: 'danger' });
        if (!ok) {
            return;
        }
        const response = await post({ action: 'update' });
        if (!window.Tallport.isSuccess(response)) {
            toast(response.msg || label('update_failed'), 'danger');
            return;
        }
        window.Tallport.result(response);
        if (response.started) {
            const end = await finished();
            if (!end.succeeded) {
                toast(label('update_failed') + '\n' + (end.log || ''), 'danger');
                return;
            }
        }
        window.location.reload();
    };
    const checkUpdates = async () => {
        const response = await post({ action: 'check_updates' });
        if (window.Tallport.isSuccess(response)) {
            await refresh();
            if (response.new_version_available) {
                return;
            }
        }
        window.Tallport.result(response);
    };
    return { update, checkUpdates };
}

function useSystemData(method) {
    const [status, setStatus] = useState(null);
    const refresh = async () => {
        try {
            setStatus(await call(method, {}));
        } catch (error) {
            toast(label('error'), 'danger');
        }
    };
    useEffect(() => {
        refresh();
    }, []);
    return [status, refresh];
}

function SoftwareUpdate() {
    const [status, refresh] = useSystemData('System/updates');
    const { update, checkUpdates } = useUpdates(appConfig().urls.system_ajax, refresh);
    if (!status) {
        return html`<${Skeleton} lines=${3} />`;
    }
    const { version, updates } = status;
    return html`<div class="system-status f-stack" id="software-update">
        <${FormSection} footer=${updates ? label('updates_help') : label('updating_disabled')}>
            <div class="f-form-row">
                <span>${label('app_version')}</span>
                <span class="f-muted">${version}</span>
            </div>
            ${updates && html`<div class="f-form-row">
                ${updates.available ? html`
                    <div>
                        <strong>${label('new_version')}: ${updates.available}</strong>
                        <p class="f-help"><a href=${updates.url} target="_blank">${label('view_details')}</a></p>
                    </div>
                    <${ActionButton} variant="primary" class="update-trigger" run=${update}>${label('update_now')}<//>`
                : html`
                    ${updates.error ? html`<p class="f-error">${updates.error}</p>` : html`<span>${label('up_to_date')}</span>`}
                    <${ActionButton} class="check-updates-trigger" run=${checkUpdates}>${label('check_for_updates')}<//>`}
            </div>`}
        <//>
    </div>`;
}

function SystemStatus() {
    const [status, refresh] = useSystemData('System/status');
    const [output, setOutput] = useState(null);
    const [fetchOpen, setFetchOpen] = useState(false);
    const restarting = status && status.tasks.some(task => task.restarting);
    useEffect(() => {
        if (restarting) {
            const timer = setTimeout(refresh, 30000);
            return () => clearTimeout(timer);
        }
    }, [status]);

    /** An action, then the status anew: its message, or its output under Maintenance. */
    const runAction = async (action, args = {}) => {
        try {
            const answer = await call('System/run', { action, ...args });
            if (answer.output !== undefined) {
                setOutput(answer.output || null);
            }
            toast(answer.message);
        } catch (error) {
            toast(label('error'), 'danger');
            return;
        }
        await refresh();
    };

    if (!status) {
        return html`<${Skeleton} lines=${12} />`;
    }
    return html`<div class="system-status f-stack">
        ${status.updates && status.updates.available && html`<${Alert} tone="info" id="update">
            <a href=${appConfig().urls.system_updates}>${label('new_version')}: ${status.updates.available}</a>
        <//>`}

        ${restarting && html`<p class="f-help" role="status">${status.justUpdated}</p>`}
        ${status.problems.length ? html`<${FormSection} title=${label('needs_attention')} id="attention">
            ${status.problems.map((problem, index) => html`<${Problem} key=${problem.key + index} problem=${problem} runAction=${runAction} refresh=${refresh} />`)}
        <//>` : !restarting && html`<p class="system-status__ok" role="status"><${Icon} name="circle-check" /> ${label('everything_working')}</p>`}

        ${status.sections.map(section => html`<${FormSection} key=${section.id} title=${section.title} id=${section.id}>
            ${section.rows.map((row, index) => html`<${Row} key=${index} row=${row} />`)}
        <//>`)}

        <${Tasks} status=${status} openFetch=${() => setFetchOpen(true)} />
        <${Jobs} key=${status.failedQueues.join(',')} status=${status} runAction=${runAction} />
        <${Maintenance} status=${status} runAction=${runAction} output=${output} />
        <${Files} version=${status.version} />
        <${FetchNow} open=${fetchOpen} close=${() => setFetchOpen(false)} />
    </div>`;
}
