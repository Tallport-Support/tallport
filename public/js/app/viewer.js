import { html } from 'htm/preact';
import { useEffect, useState } from 'preact/hooks';
import { signal } from '@preact/signals';
import { Button, Dialog, Spinner } from 'fruitui/preact';
import { label } from './config.js';
import { photo, thumbnail } from './heic.js';
import { Icon } from './icons.js';

/*
 * The attachment viewer: pictures, PDFs, text, audio, video and attached emails in a dialog, one
 * after another. Any element with data-attachment-id and data-mime (and data-email-url, data-heic,
 * data-converted-url) that is or has an .attachment-link opens in it: the messages' files (pane.js),
 * the pictures in their text (App\Misc\MessageImages) and the list beside the conversation
 * (inspector.js).
 */

/** What's open: { files, index }, or null. */
const open = signal(null);

const TEXT_TYPES = ['text/plain', 'text/x-diff', 'application/json'];
const TEXT_EXTENSIONS = ['txt', 'diff', 'patch', 'json', 'log'];

/** What the viewer shows a file as, or '' when it doesn't. */
function kindOf(file) {
    const extension = file.url.split('?')[0].split('.').pop().toLowerCase();
    if (file.emailUrl) {
        return 'email';
    }
    if (file.isHeic || (file.type.startsWith('image/') && !file.type.includes('svg'))) {
        return 'image';
    }
    if (file.type === 'application/pdf' || (TEXT_TYPES.includes(file.type) && TEXT_EXTENSIONS.includes(extension))) {
        return 'frame';
    }
    return ['audio', 'video'].find(kind => file.type.startsWith(kind + '/')) || '';
}

function fileOf(item) {
    const link = item.matches('.attachment-link') ? item : item.querySelector('.attachment-link');
    const data = item.dataset;
    const file = {
        id: data.attachmentId,
        type: (data.mime || '').toLowerCase(),
        name: data.fileName || link.textContent.trim(),
        url: link.getAttribute('href'),
        emailUrl: data.emailUrl || null,
        isHeic: 'heic' in data,
        convertedUrl: data.convertedUrl || null,
    };
    return { ...file, kind: kindOf(file) };
}

/** What the page has for the viewer, each file once: it's under its message and in the list too. */
function filesOnPage() {
    const files = new Map();
    for (const item of document.querySelectorAll('[data-attachment-id][data-mime]')) {
        const file = fileOf(item);
        if (file.kind && !files.has(file.id)) {
            files.set(file.id, file);
        }
    }
    return [...files.values()];
}

/** A click on a file opens it here; one this doesn't show, or with a key held, as any link. */
export function listen() {
    document.addEventListener('click', event => {
        const link = event.target.closest && event.target.closest('.attachment-link');
        const item = link && link.closest('[data-attachment-id][data-mime]');
        if (!item || event.ctrlKey || event.metaKey || event.shiftKey || !fileOf(item).kind) {
            return;
        }
        event.preventDefault();
        const files = filesOnPage();
        open.value = { files, index: files.findIndex(file => file.id === item.dataset.attachmentId) };
    });
}

/** A HEIC photo, once it's decoded. */
function Photo({ file }) {
    const [src, setSrc] = useState(null);
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        photo(file).then(setSrc, () => setFailed(true));
    }, []);
    if (failed) {
        return html`<p class="f-help">${label('error_occurred')}</p>`;
    }
    return src ? html`<img src=${src} alt=${file.name} />` : html`<p class="f-help" role="status"><${Spinner} /> ${label('loading')}</p>`;
}

function Media({ file }) {
    switch (file.kind) {
        case 'image':
            return file.isHeic ? html`<${Photo} file=${file} />` : html`<img src=${file.url} alt=${file.name} />`;
        case 'frame':
            return html`<iframe src=${file.url} title=${file.name}></iframe>`;
        case 'email':
            return html`<iframe sandbox="allow-popups allow-downloads" src=${file.emailUrl} title=${file.name}></iframe>`;
        default:
            return html`<${file.kind} src=${file.url} aria-label=${file.name} controls />`;
    }
}

/** The viewer, over the page (outlets.js). */
export function Viewer() {
    const shown = open.value;
    const go = step => {
        const { files, index } = open.value;
        if (files[index + step]) {
            open.value = { files, index: index + step };
        }
    };
    // At the document: a button that goes disabled under the focus gives it up.
    useEffect(() => {
        if (!shown) {
            return undefined;
        }
        const onKey = event => {
            const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
            // Audio and video have their own use for them.
            if (step && !event.target.closest?.('audio, video')) {
                go(step);
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [!shown]);
    const close = () => {
        open.value = null;
    };
    if (!shown) {
        return null;
    }
    const { files, index } = shown;
    const file = files[index];
    return html`<${Dialog} open=${true} onClose=${close} size="large" class="f-dialog--scroll" aria-labelledby="attachment-viewer-title" closedby="any">
        <header class="f-dialog__header f-dialog__header--truncate">
            <h2 id="attachment-viewer-title" title=${file.name}>${file.name}</h2>
            <${Button} variant="ghost" class="f-button--icon" aria-label=${label('close')} title=${label('close')} onClick=${close}><${Icon} name="x" aria-hidden="true" /><//>
        </header>
        <div class="f-dialog__body">
            <div class="attachment-viewer" key=${file.id}><${Media} file=${file} /></div>
        </div>
        <footer class="f-dialog__footer attachment-viewer__footer">
            ${files.length > 1 ? html`
                <${Button} disabled=${index === 0} onClick=${() => go(-1)}>${label('previous')}<//>
                <${Button} disabled=${index === files.length - 1} onClick=${() => go(1)}>${label('next')}<//>` : null}
            <span class="f-toolbar__spacer"></span>
            <a class="f-button f-button--primary" href=${file.url} download=${file.name}>${label('download')}</a>
        </footer>
    <//>`;
}

/** A picture's thumbnail (attachment: the API's, App\Jmap\Types\Messages); a paperclip when it can't be shown. */
export function Thumbnail({ attachment }) {
    const [drawn, setDrawn] = useState(null);
    const [failed, setFailed] = useState(false);
    const draws = !attachment.thumbnailUrl && attachment.isHeic;
    useEffect(() => {
        if (draws) {
            thumbnail(attachment).then(setDrawn, () => setFailed(true));
        }
    }, [draws]);
    return html`${failed ? html`<${Icon} name="paperclip" class="f-icon attachment-thumbnail__icon" aria-hidden="true" />` : null}<img
        src=${attachment.thumbnailUrl || drawn || undefined} class=${failed ? 'attachment-thumbnail__failed' : undefined} alt="" width="256" height="160"
        loading="lazy" decoding="async" onError=${() => setFailed(true)} />`;
}
