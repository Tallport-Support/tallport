import { html } from 'htm/preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { Button, EmptyState, Field, FormSection, ItemLink, ItemList, Search, Select, confirm } from 'fruitui/preact';
import { addLabels, appConfig, label } from './config.js';
import { api, byId, ref, result } from './api.js';
import { route, seed } from './router.js';
import { Icon } from './icons.js';
import { editorMessages, useEditorModule } from './composer.js';
import { switchToMarkdown } from './mailboxmessages.js';
import { described, go, navigate, toast, why } from './mailboxsettings.js';

/*
 * The knowledge base (App\Misc\BrowserApp::kbData(), KbArticle/*), drawn by router.js (routes()):
 * the articles, found as you type (the address keeps the search, q, beside the category its tab
 * chose); an article; an article written or changed, saved with its button. The first page shown
 * comes with its data; the others ask for theirs.
 */

const LIST_PROPERTIES = ['title', 'category', 'mailboxName', 'updatedAt'];

/** A page's answer, or null. */
function brought(data, id) {
    try {
        return result(data.answers, id);
    } catch (error) {
        return null;
    }
}

const address = (template, id) => template.replace(':id', encodeURIComponent(id));

/** A day as the lists write it ("Mar 4, 2026"), in the user's language and time zone. */
function day(date) {
    const config = appConfig();
    return date ? new Intl.DateTimeFormat(config.locale, { timeZone: config.timezone, month: 'short', day: 'numeric', year: 'numeric' }).format(new Date(Date.parse(date))) : '';
}

/** What a page asks for (as App\Misc\BrowserApp::kbData() brings it): the articles found, or one. */
function calls(data) {
    if (data.page !== 'index') {
        return [['KbArticle/get', { ids: data.id ? [data.id] : [] }, 'article']];
    }
    const filter = { ...(data.q ? { text: data.q } : {}), ...(data.category ? { category: data.category === '-' ? null : data.category } : {}) };
    return [
        ['KbArticle/query', { filter }, 'query'],
        ['KbArticle/get', { '#ids': ref('query', 'KbArticle/query', '/ids'), properties: LIST_PROPERTIES }, 'articles'],
    ];
}

/**
 * A knowledge base page (index, article, new or edit) for its address: its title, the categories
 * as tabs, New Article or Edit when the user may. Null (the server's page) for one not found or
 * not theirs to write.
 */
async function kbPage(page, params) {
    addLabels('kb');
    const data = {
        page,
        id: params.id || null,
        q: page === 'index' ? (params.q || '').trim() : '',
        category: page === 'index' || page === 'new' ? params.category || '' : '',
    };
    const seeded = seed('.app-kb-data');
    data.answers = seeded && ['page', 'id', 'q', 'category'].every(key => seeded[key] === data[key])
        ? byId(seeded.methodResponses) : await api(calls(data));
    const answer = brought(data, page === 'index' ? 'articles' : 'article');
    const article = answer && ['article', 'edit'].includes(page) ? answer.list[0] || null : null;
    if (!answer || (['article', 'edit'].includes(page) && !article) || (['new', 'edit'].includes(page) && !answer.choices.canManage)
        || (page === 'edit' && !article.canEdit)) {
        return null;
    }
    const urls = appConfig().urls;
    const current = page === 'index' ? data.category : article ? article.category || '' : null;
    const tabs = [{ href: urls.kb, text: label('all_articles'), current: page === 'index' && current === '' }]
        .concat(answer.choices.categories.map(name => ({ href: urls.kb + '?' + new URLSearchParams({ category: name }), text: name, current: name === current })));
    const actions = page === 'index' && answer.choices.canManage
        ? html`<a class="f-button" href=${urls.kb_new + (data.category && data.category !== '-' ? '?' + new URLSearchParams({ category: data.category }) : '')}>${label('new_article')}</a>`
        : page === 'article' && article.canEdit ? html`<a class="f-button" href=${address(urls.kb_edit, article.id)}>${label('edit')}</a>` : null;
    const Page = page === 'index' ? Articles : page === 'article' ? Article : ArticleForm;
    return {
        title: page === 'index' ? label('knowledge_base') : page === 'new' ? label('new_article') : article.title,
        pane: {
            key: ['kb', page, data.id, data.category, data.q].join(':'), title: label('knowledge_base'), width: 'medium', tabs, tabsLabel: label('knowledge_base'), actions,
            content: html`<div class="page-content kb"><${Page} data=${data} /></div>`,
        },
    };
}

/** The addresses drawn here: the knowledge base's pages. */
export function routes() {
    const urls = appConfig().urls;
    const place = () => 'app';
    route(urls.kb, params => kbPage('index', params), null, place);
    route(urls.kb_new, params => kbPage('new', params), null, place);
    route(urls.kb_article, params => kbPage('article', params), null, place);
    route(urls.kb_edit, params => kbPage('edit', params), null, place);
}

/** The articles (of the category chosen beside them), by category, found again as the search changes. */
function Articles({ data }) {
    const [found, setFound] = useState(() => {
        const answer = brought(data, 'articles');
        return answer ? { list: answer.list, text: data.q } : null;
    });
    const [search, setSearch] = useState(data.q);
    const [busy, setBusy] = useState(false);
    const asked = useRef(0);
    const timer = useRef(null);

    const find = async text => {
        const ask = ++asked.current;
        const wanted = text.trim();
        const filter = { ...(wanted ? { text: wanted } : {}), ...(data.category ? { category: data.category === '-' ? null : data.category } : {}) };
        setBusy(true);
        try {
            const answers = await api([
                ['KbArticle/query', { filter }, 'q'],
                ['KbArticle/get', { '#ids': ref('q', 'KbArticle/query', '/ids'), properties: LIST_PROPERTIES }, 'a'],
            ]);
            if (ask !== asked.current) {
                return;
            }
            setFound({ list: result(answers, 'a').list, text: wanted });
            const params = new URLSearchParams(window.location.search);
            wanted ? params.set('q', wanted) : params.delete('q');
            const query = params.toString();
            history.replaceState(history.state, '', window.location.pathname + (query ? '?' + query : ''));
        } catch (error) {
            if (ask === asked.current) {
                toast(label('error_occurred'), 'danger');
            }
        } finally {
            if (ask === asked.current) {
                setBusy(false);
            }
        }
    };
    useEffect(() => () => clearTimeout(timer.current), []);

    if (!found) {
        return null;
    }
    const input = event => {
        const text = event.currentTarget.value;
        setSearch(text);
        clearTimeout(timer.current);
        timer.current = setTimeout(() => find(text), 250);
    };
    const submit = event => {
        event.preventDefault();
        clearTimeout(timer.current);
        find(search);
    };
    const groups = [];
    for (const article of found.list) {
        const key = article.category || '';
        if (!groups.length || groups[groups.length - 1].key !== key) {
            groups.push({ key, articles: [] });
        }
        groups[groups.length - 1].articles.push(article);
    }
    return html`<form class="kb-search" role="search" onSubmit=${submit}>
            <${Search} label=${label('kb_search')} placeholder=${label('kb_search')} value=${search} onInput=${input} />
        </form>
        <div class="kb-articles" aria-busy=${busy ? 'true' : undefined}>
            ${!groups.length
                ? (found.text || data.category
                    ? html`<p class="f-muted" role="status">${label('no_articles')}</p>`
                    : html`<${EmptyState} icon=${html`<${Icon} name="book-open" />`}>${label('kb_empty')}<//>`)
                : groups.map(group => html`<section class="kb-group" key=${group.key}>
                    ${!data.category && html`<h2 class="f-title-3 kb-group__title">${group.key || label('no_category')}</h2>`}
                    <${ItemList}>
                        ${group.articles.map(article => html`<li key=${article.id}>
                            <${ItemLink} href=${address(appConfig().urls.kb_article, article.id)} onClick=${go} title=${article.title}
                                trailing=${day(article.updatedAt)} subtitle=${article.mailboxName || label('all_mailboxes')} />
                        </li>`)}
                    <//>
                </section>`)}
        </div>`;
}

/** An article: its title, where it's used, its last change and its text. */
function Article({ data }) {
    const answer = brought(data, 'article');
    const article = answer && answer.list[0];
    if (!article) {
        return null;
    }
    return html`<article class="kb-article">
        <h2 class="f-title-1 kb-article__title">${article.title}</h2>
        <p class="f-muted">${article.mailboxName || label('all_mailboxes')} · ${label('updated_by', { date: day(article.updatedAt), person: article.updatedBy || '—' })}</p>
        <div class="f-prose kb-article-body" dangerouslySetInnerHTML=${{ __html: article.body }}></div>
    </article>`;
}

const FIELDS = { title: 'kb_title', category: 'kb_category', mailboxId: 'kb_mailbox' };

/** An article, or a new one: saved with its button, then shown. */
function ArticleForm({ data }) {
    const answer = brought(data, 'article');
    const current = answer && data.page === 'edit' ? answer.list[0] || null : null;
    const choices = answer ? answer.choices : null;
    const Editor = useEditorModule()?.Editor;
    const [title, setTitle] = useState(current ? current.title : '');
    const [category, setCategory] = useState(current ? (current.category || '') : (data.category !== '-' ? data.category : ''));
    // A new one: of all mailboxes for administrators, else of their first.
    const [mailboxId, setMailboxId] = useState(() => current ? (current.mailboxId || '') : (!choices || choices.allMailboxes ? '' : (choices.mailboxes[0] || { id: '' }).id));
    const [body, setBody] = useState(current ? (current.isMarkdown ? (current.bodyMarkdown ?? '') : current.body) : '');
    // Rich text written before Markdown stays so, unless switched.
    const [markdown, setMarkdown] = useState(current ? current.isMarkdown : true);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(null);
    useEffect(() => {
        if (!current && choices) {
            document.getElementById('kb_title').focus();
        }
    }, []);

    if (!choices || (data.page === 'edit' && !current)) {
        return null;
    }
    const urls = appConfig().urls;
    const back = current ? address(urls.kb_article, current.id) : urls.kb;
    const bodyId = 'kb_body';
    const toMarkdown = () => {
        const value = switchToMarkdown(bodyId);
        if (value !== null) {
            setBody(value);
            setMarkdown(true);
        }
    };

    const submit = async event => {
        event.preventDefault();
        if (busy) {
            return;
        }
        setBusy('save');
        const properties = { title, category: category.trim() || null, [markdown ? 'bodyMarkdown' : 'body']: body };
        // Moved only when changed: someone who can't choose All Mailboxes can still change its text.
        if (!current || mailboxId !== (current.mailboxId || '')) {
            properties.mailboxId = mailboxId || null;
        }
        let refused = null;
        let id = current ? current.id : null;
        try {
            const set = result(await api([['KbArticle/set', current ? { update: { [current.id]: properties } } : { create: { article: properties } }, 's']]), 's');
            refused = current ? (set.notUpdated && set.notUpdated[current.id]) || null : (set.notCreated && set.notCreated.article) || null;
            id = id || (set.created && set.created.article ? set.created.article.id : null);
        } catch (error) {
            refused = { description: label('error_occurred') };
        }
        setBusy(null);
        setErrors(refused && refused.messages ? refused.messages : {});
        if (!refused) {
            navigate(address(urls.kb_article, id), label('article_saved'));
            return;
        }
        const field = refused.messages && Object.keys(FIELDS).find(name => refused.messages[name]);
        if (!field) {
            toast(why(refused), 'danger');
            return;
        }
        document.getElementById(FIELDS[field]).focus();
    };
    const remove = async () => {
        if (!(await confirm({ title: label('delete_article'), confirm: label('delete'), tone: 'danger' }))) {
            return;
        }
        setBusy('delete');
        try {
            const set = result(await api([['KbArticle/set', { destroy: [current.id] }, 's']]), 's');
            if (set.notDestroyed && set.notDestroyed[current.id]) {
                throw new Error(set.notDestroyed[current.id].type);
            }
        } catch (error) {
            setBusy(null);
            toast(label('error_occurred'), 'danger');
            return;
        }
        navigate(urls.kb, label('article_deleted'));
    };

    const field = (name, id, text, control, description = null) => html`<${Field} label=${text} for=${id} layout="row" description=${description} error=${errors[name] || null}>
        ${control({ id, 'aria-invalid': errors[name] ? 'true' : undefined, 'aria-describedby': described(id, description, errors[name]) })}
    <//>`;
    return html`<form id="page-form" class="settings-form kb-edit" onSubmit=${submit}>
        <${FormSection} title=${current ? current.title : label('new_article')} level=${2}>
            ${field('title', 'kb_title', label('article_title'), props => html`<input class="f-input" ...${props} maxLength="191" required value=${title}
                onInput=${event => setTitle(event.currentTarget.value)} />`)}
            ${field('category', 'kb_category', label('category'), props => html`<input class="f-input" ...${props} maxLength="100" list="kb-categories" value=${category}
                onInput=${event => setCategory(event.currentTarget.value)} />`, label('category_pick'))}
            <datalist id="kb-categories">${choices.categories.map(name => html`<option key=${name} value=${name} />`)}</datalist>
            ${field('mailboxId', 'kb_mailbox', label('kb_mailbox'), props => html`<${Select} ...${props} value=${mailboxId} onChange=${event => setMailboxId(event.currentTarget.value)}>
                ${(choices.allMailboxes || (current && !current.mailboxId)) && html`<option value="">${label('all_mailboxes')}</option>`}
                ${choices.mailboxes.map(mailbox => html`<option key=${mailbox.id} value=${mailbox.id}>${mailbox.name}</option>`)}
            <//>`)}
            <${Field} label=${label('article')} for=${bodyId}>
                <div aria-busy=${!Editor ? 'true' : undefined}>
                    ${Editor && html`<${Editor} id=${bodyId} value=${body} mode=${markdown ? 'markdown' : 'rich'} rows=${14}
                        messages=${editorMessages()} wrapper=${{ class: 'tallport-editor', 'data-upload': 'page' }}
                        onInput=${event => setBody(event.currentTarget.value)} />`}
                </div>
            <//>
            ${!markdown && Editor && html`<div class="f-row editor-switch">
                <${Button} size="small" onClick=${toMarkdown} aria-describedby="kb_body-switch-note">${label('switch_markdown')}<//>
                <span class="f-help" id="kb_body-switch-note">${label('before_markdown')}</span>
            </div>`}
        <//>
        ${current && current.canEdit && html`<${FormSection} title=${label('danger_zone')} level=${3}>
            <div class="f-form-row">
                <p class="f-help">${label('delete_article')}</p>
                <${Button} variant="danger" aria-busy=${busy === 'delete' ? 'true' : undefined} onClick=${remove}>${label('delete')}<//>
            </div>
        <//>`}
        <footer class="f-form-row settings-form__actions">
            <a class="f-button f-button--ghost" href=${back} onClick=${go}>${label('cancel')}</a>
            <${Button} type="submit" variant="primary" aria-busy=${busy === 'save' ? 'true' : undefined}>${label('save')}<//>
        </footer>
    </form>`;
}
