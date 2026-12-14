import { api, result, upload } from './api.js';
import { label } from './config.js';

/*
 * Files put in the composer and in editors: uploaded (api.js upload()), then kept by the server, a
 * conversation's as attachments (Message/upload), others as images anyone may load
 * (EditorImage/upload). An editor says which with data-upload="message" or "page".
 */

/** A file for a conversation's composer: { attachmentId, url }. Refused or failed: throws. */
export async function uploadForMessage(file, attach) {
    const blob = await upload(file);
    return result(await api([['Message/upload', { blobId: blob.blobId, name: file.name || 'image', attach: !!attach }, 'u']]), 'u');
}

/** An image for an editor outside a conversation: its address. */
async function uploadImage(file) {
    const blob = await upload(file);
    return result(await api([['EditorImage/upload', { blobId: blob.blobId, name: file.name || 'image' }, 'u']]), 'u').url;
}

/** Images pasted or dropped into an editor (FruitUI's fruit-editor-upload): uploaded, then put where they were dropped. */
export function listen() {
    document.addEventListener('fruit-editor-upload', event => {
        const editor = event.target.closest('[data-upload]');
        if (!editor) {
            return;
        }
        for (const file of event.detail.files) {
            const kept = editor.getAttribute('data-upload') === 'message' ? uploadForMessage(file, false).then(answer => answer.url) : uploadImage(file);
            kept.then(url => event.detail.insert(url, file.name), error => window.Tallport.toast(error.description || label('error_occurred'), 'danger'));
        }
    });
}
