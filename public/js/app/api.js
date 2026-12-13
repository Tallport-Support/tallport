import { appConfig } from './config.js';

/*
 * The app's API (App\Jmap, JMAP): method calls in one request, each able to use an earlier one's
 * result (ref()).
 */

/** Method calls ([name, arguments, id]) in one request: their responses by ID. A failed request throws. */
export async function api(calls) {
    const settings = appConfig().api;
    const response = await fetch(settings.url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': window.Tallport && Tallport.csrf ? Tallport.csrf() : '',
        },
        body: JSON.stringify({
            using: settings.using,
            methodCalls: calls.map(([name, args, id]) => [name, { accountId: settings.account, ...args }, id]),
        }),
    });
    if (!response.ok) {
        throw new Error('API ' + response.status);
    }
    const body = await response.json();
    if (body.sessionState && settings.session && body.sessionState !== settings.session) {
        updated = true;
    }
    return byId(body.methodResponses);
}

/** A file uploaded for a later call (the session's uploadUrl, App\Jmap\Blobs): { blobId, type, size }. A refused upload throws. */
export async function upload(file) {
    const settings = appConfig().api;
    const response = await fetch(settings.upload.replace('{accountId}', encodeURIComponent(settings.account)), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': file.type || 'application/octet-stream',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': window.Tallport && Tallport.csrf ? Tallport.csrf() : '',
        },
        body: file,
    });
    if (!response.ok) {
        throw new Error('Upload ' + response.status);
    }
    return response.json();
}

let updated = false;

/**
 * Whether the server's session changed since the page loaded (an update: App\Jmap\Session's
 * version): the app then loads anew at the next conversation or folder opened, so new markup
 * doesn't meet old code.
 */
export function appUpdated() {
    return updated;
}

/** Responses ([name, result, id]) by ID. */
export function byId(responses) {
    const found = {};
    for (const response of responses || []) {
        found[response[2]] = response;
    }
    return found;
}

/** A call's result; its error thrown, with its type and description. */
export function result(responses, id) {
    const response = responses[id];
    if (!response || response[0] === 'error') {
        const error = new Error('API ' + id);
        error.type = response ? response[1].type : null;
        error.description = response ? response[1].description || null : null;
        throw error;
    }
    return response[1];
}

/** A result reference: an argument taken from an earlier call's response. */
export function ref(resultOf, name, path) {
    return { resultOf, name, path };
}
