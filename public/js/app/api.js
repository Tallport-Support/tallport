import { appConfig } from './config.js';

/*
 * The app's API (App\Jmap, JMAP): method calls in one request, each able to use an earlier one's
 * result (ref()).
 */

/** Method calls ([name, arguments, id]) in one request: their responses by ID. A failed request throws. */
export async function api(calls, renewed = false) {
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
    // The session was renewed meanwhile (a long sleep, "remember me"): with the page's token anew.
    if (response.status === 419 && !renewed && await renewToken()) {
        return api(calls, true);
    }
    if (!response.ok) {
        throw new Error('API ' + response.status);
    }
    const body = await response.json();
    if (body.sessionState && settings.session && body.sessionState !== settings.session) {
        updated = true;
    }
    return byId(body.methodResponses);
}

let renewing = null;

/**
 * The session's CSRF token anew, from the page fetched again (for this module, guest.js and
 * Tallport.post: the meta element); signed out, the page itself (the login). Whether there is one.
 */
export function renewToken() {
    renewing = renewing || fetch(window.location.href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
        .then(response => {
            if (response.redirected) {
                window.location.reload();
                return '';
            }
            return response.ok ? response.text() : '';
        })
        .then(html => {
            const fresh = html && new DOMParser().parseFromString(html, 'text/html').querySelector('meta[name="csrf-token"]');
            const meta = document.querySelector('meta[name="csrf-token"]');
            if (fresh && meta && fresh.getAttribute('content')) {
                meta.setAttribute('content', fresh.getAttribute('content'));
                return true;
            }
            return false;
        })
        .catch(() => false)
        .finally(() => {
            renewing = null;
        });
    return renewing;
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
