import words from 'tallport/labels';

/**
 * What the page says about the user and their language (App\Misc\BrowserApp::config()): who they
 * are, their time zone and where the API is; and the words the app shows, from their module
 * (App\Misc\BrowserApp::words()).
 */
let config = null;

export function appConfig() {
    if (!config) {
        const element = document.getElementById('app-config');
        config = element ? JSON.parse(element.textContent) : null;
        if (config) {
            config.labels = { ...words.app };
        }
    }
    return config;
}

/** A page's own words, by its name in App\Misc\BrowserApp::PAGE_LABELS, added to the app's (the last given wins). */
export function addLabels(...pages) {
    for (const page of pages) {
        Object.assign(appConfig().labels, words.pages[page] || {});
    }
}

/** A word the app shows, with :name values put in. */
export function label(key, values = {}) {
    let text = appConfig().labels[key] ?? key;
    for (const [name, value] of Object.entries(values)) {
        text = text.replace(':' + name, String(value));
    }
    return text;
}

/**
 * A line with plural forms (|) for a number, as trans_choice() picks one (Laravel's
 * MessageSelector): an explicit {n} or [from,to] form first, else the language's plural rule.
 */
export function choice(key, number, values = {}) {
    const line = appConfig().labels[key] ?? key;
    const condition = /^[{[]([^[\]{}]*)[}\]]/;
    let parts = line.split('|');
    let chosen = null;
    for (const part of parts) {
        const match = part.match(/^[{[]([^[\]{}]*)[}\]]([\s\S]*)/);
        if (!match) {
            continue;
        }
        const range = match[1].split(',');
        const inRange = range.length > 1
            ? (range[1] === '*' && number >= range[0]) || (range[0] === '*' && number <= range[1]) || (number >= range[0] && number <= range[1])
            : Number(range[0]) === number;
        if (inRange) {
            chosen = match[2].trim();
            break;
        }
    }
    if (chosen === null) {
        parts = parts.map(part => part.replace(condition, ''));
        const index = window.Lang && Lang._getPluralForm ? Lang._getPluralForm(number, appConfig().locale) : (number === 1 ? 0 : 1);
        chosen = (parts.length === 1 || parts[index] === undefined ? parts[0] : parts[index]).trim();
    }
    let text = chosen.replace(':count', String(number));
    for (const [name, value] of Object.entries(values)) {
        text = text.replace(':' + name, String(value));
    }
    return text;
}
