/*
 * HEIC (iPhone) photos the server can't convert (App\Misc\AttachmentImages): decoded by the browser,
 * natively (Safari) or with heic2any (public/js/heic2any), loaded when the first one needs it.
 * A file: { id, url, convertedUrl }.
 */

// A tiny HEIC picture: browsers that decode it show HEIC themselves.
const SAMPLE = 'data:image/heic;base64,AAAAHGZ0eXBoZWljAAAAAG1pZjFoZWljbWlhZgAAAXxtZXRhAAAAAAAAACFoZGxyAAAAAAAAAABwaWN0AAAAAAAAAAAAAAAAAAAAACJpbG9jAAAAAERAAAEAAQAAAAABoAABAAAAAAAAACoAAAAjaWluZgAAAAAAAQAAABVpbmZlAgAAAAABAABodmMxAAAAAA5waXRtAAAAAAABAAAA/GlwcnAAAADcaXBjbwAAAHVodmNDAQNwAAAAAAAAAAAAHvAA/P34+AAADwNgAAEAGEABDAH//wNwAAADAJAAAAMAAAMAHroCQGEAAQApQgEBA3AAAAMAkAAAAwAAAwAeoCCBBZbqrprm4CGgwIAAAAyAAAADAIRiAAEABkQBwXPBiQAAABNjb2xybmNseAABAA0ABoAAAAAUaXNwZQAAAAAAAABAAAAAQAAAAChjbGFwAAAACAAAAAEAAAAIAAAAAf///8gAAAAC////yAAAAAIAAAAQcGl4aQAAAAADCAgIAAAAGGlwbWEAAAAAAAAAAQABBYECAwWEAAAAMm1kYXQAAAAmKAGvGSFeQkDvXaW//3Hw/2q1/klbfKZKppcE14iZCwOBgI2RnTg=';
const LIBRARY = new URL('../heic2any/', import.meta.url);
let native = null;
let library = null;
const decoded = new Map();

/** Whether this browser shows HEIC itself (checked once). */
function isNative() {
    native ??= new Promise(resolve => {
        const image = new Image();
        image.onload = () => resolve(image.naturalWidth > 0);
        image.onerror = () => resolve(false);
        image.src = SAMPLE;
    });
    return native;
}

/**
 * heic2any. Its decoder makes functions from text, which the page's CSP doesn't allow, nor in the
 * worker heic2any starts (a blob: one has the page's CSP): in a worker from a file of its own
 * (decoder.js) it may.
 */
function heic2any() {
    library ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = new URL('heic2any.min.js', LIBRARY).href;
        script.onload = () => {
            window.__heic2any__worker.terminate();
            window.__heic2any__worker = new Worker(new URL('decoder.js', LIBRARY));
            resolve(window.heic2any);
        };
        script.onerror = () => {
            library = null;
            reject(new Error('heic2any'));
        };
        document.head.append(script);
    });
    return library;
}

/** A photo as a JPEG blob (made once), or null when the file is already a picture browsers show. */
function jpeg(file) {
    if (!decoded.has(file.id)) {
        const made = (async () => {
            const response = await fetch(file.url, { credentials: 'same-origin' });
            if (!response.ok) {
                throw new Error(String(response.status));
            }
            const [blob, convert] = await Promise.all([response.blob(), heic2any()]);
            try {
                return await convert({ blob, toType: 'image/jpeg', quality: 0.85 });
            } catch (error) {
                if (String(error && error.message).includes('already browser readable')) {
                    return null;
                }
                throw error;
            }
        })();
        decoded.set(file.id, made);
        made.catch(() => decoded.delete(file.id));
    }
    return decoded.get(file.id);
}

/** As a data: URL: the pages' CSP allows no blob: images. */
function dataUrl(blob) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result);
        reader.onerror = reject;
        reader.readAsDataURL(blob);
    });
}

/** The address to show a photo at. */
export async function photo(file) {
    if (file.convertedUrl) {
        return file.convertedUrl;
    }
    const blob = (await isNative()) ? null : await jpeg(file);
    return blob ? dataUrl(blob) : file.url;
}

/** The address of a photo's thumbnail, drawn here. */
export async function thumbnail(file) {
    const blob = (await isNative()) ? null : await jpeg(file);
    if (!blob) {
        return file.url;
    }
    const bitmap = await createImageBitmap(blob);
    const canvas = document.createElement('canvas');
    canvas.height = Math.min(320, bitmap.height);
    canvas.width = Math.max(1, Math.round(bitmap.width * canvas.height / bitmap.height));
    canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    return canvas.toDataURL('image/jpeg', 0.85);
}
