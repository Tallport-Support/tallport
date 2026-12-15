/*
 * Passkeys (WebAuthn), to sign in with (guest.js) or added to one's account (security.js): the server
 * (laravel/passkeys) sends and expects the standard WebAuthn JSON, binary values in base64url.
 */

/** Whether the browser has them. */
export function supported() {
    return !!(window.PublicKeyCredential && navigator.credentials);
}

function toBuffer(value) {
    const text = atob(value.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(value.length / 4) * 4, '='));
    return Uint8Array.from(text, character => character.charCodeAt(0)).buffer;
}

function toBase64(buffer) {
    return btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/** The server's options, for browsers that can't read them (PublicKeyCredential.parse*OptionsFromJSON()). */
function decoded(options) {
    const credentials = list => list && list.map(credential => ({ ...credential, id: toBuffer(credential.id) }));
    return {
        ...options,
        challenge: toBuffer(options.challenge),
        ...(options.user && { user: { ...options.user, id: toBuffer(options.user.id) } }),
        ...(options.excludeCredentials && { excludeCredentials: credentials(options.excludeCredentials) }),
        ...(options.allowCredentials && { allowCredentials: credentials(options.allowCredentials) }),
    };
}

/** A credential as the server reads it, also from browsers without its toJSON(). */
function encoded(credential) {
    if (typeof credential.toJSON === 'function') {
        return credential.toJSON();
    }
    const response = {};
    for (const key of ['clientDataJSON', 'attestationObject', 'authenticatorData', 'signature', 'userHandle']) {
        if (credential.response[key]) {
            response[key] = toBase64(credential.response[key]);
        }
    }
    if (typeof credential.response.getTransports === 'function') {
        response.transports = credential.response.getTransports();
    }
    return {
        id: credential.id,
        rawId: toBase64(credential.rawId),
        type: credential.type,
        response,
        authenticatorAttachment: credential.authenticatorAttachment || null,
        clientExtensionResults: credential.getClientExtensionResults ? credential.getClientExtensionResults() : {},
    };
}

/** A new passkey made by the browser for the server's options; null when the user cancels. */
export async function create(options) {
    try {
        return encoded(await navigator.credentials.create({
            publicKey: PublicKeyCredential.parseCreationOptionsFromJSON ? PublicKeyCredential.parseCreationOptionsFromJSON(options) : decoded(options),
        }));
    } catch (error) {
        return null;
    }
}

/** One of the user's passkeys, chosen in the browser, proven for the server's options; null when the user cancels. */
export async function get(options) {
    try {
        return encoded(await navigator.credentials.get({
            publicKey: PublicKeyCredential.parseRequestOptionsFromJSON ? PublicKeyCredential.parseRequestOptionsFromJSON(options) : decoded(options),
        }));
    } catch (error) {
        return null;
    }
}
