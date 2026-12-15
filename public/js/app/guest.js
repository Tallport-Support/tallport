import { render } from 'preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { html } from 'htm/preact';
import { Alert, Avatar, Button, Checkbox, Field, Select, listen } from 'fruitui/preact';
import { Icon } from './icons.js';
import { addLabels, appConfig, label } from './config.js';
import { renewToken } from './api.js';
import * as passkeys from './passkeys.js';

/*
 * The pages before signing in (the guest view, App\Misc\BrowserApp::guest()): the login, the
 * two-factor code, a forgotten password and its reset, and an invited user's setup. Each is a form
 * sent from here: a refused one says why beside its fields, an accepted one opens the page that was
 * asked for. What modules add to them (the login_form.* and user.setup.* hooks) comes as HTML.
 */

const config = appConfig();
const host = document.querySelector('[data-app-guest]');

/** The page in view. */
let page = config.page;

/** Another of these pages in place, at its address. */
function show(name, { message = null, replace = false } = {}) {
    window.history[replace ? 'replaceState' : 'pushState']({ guest: name }, '', config.urls[name]);
    draw(name, message);
}

/** The app, at the page asked for before signing in. */
function enter(url) {
    window.location.href = url;
}

/**
 * A request to the server: what it answered, or { errors } by field and the { message } to show. The
 * session may have ended while the page was open: once more, with the new one's token.
 */
async function request(url, body = null, renewed = false) {
    const failed = message => ({ errors: {}, message });
    let response;
    try {
        response = await fetch(url, {
            method: body ? 'POST' : 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                ...(body && !(body instanceof FormData) && { 'Content-Type': 'application/json' }),
            },
            body: body && !(body instanceof FormData) ? JSON.stringify(body) : body,
        });
    } catch (error) {
        return failed(label('ajax_error'));
    }
    if (response.status === 419 && !renewed && await renewToken()) {
        return request(url, body, true);
    }
    if (response.redirected) {
        // Signed in meanwhile, in another tab.
        return { redirect: response.url };
    }
    const answer = await response.json().catch(() => null);
    if (response.ok && answer) {
        return answer;
    }
    if (answer && answer.errors) {
        return { errors: Object.fromEntries(Object.entries(answer.errors).map(([name, messages]) => [name, [].concat(messages)[0]])), message: null };
    }
    const wait = response.status === 429 && response.headers.get('Retry-After');
    return failed(wait ? label('too_many_attempts', { seconds: wait }) : label('error'));
}

/**
 * A form: sends its fields as they are in the page (a password manager may fill them without
 * saying), and gives the answer to accepted(), busy until the next page shows.
 */
function useForm(url, accepted, encode = Object.fromEntries) {
    const [state, setState] = useState({ busy: false, errors: {}, message: null });
    const ref = useRef(null);
    const onSubmit = async event => {
        event.preventDefault();
        if (state.busy) {
            return;
        }
        setState(was => ({ ...was, busy: true }));
        const answer = await request(url, encode(new FormData(ref.current)));
        if (answer.errors) {
            setState({ busy: false, errors: answer.errors, message: answer.message });
        } else {
            accepted(answer);
        }
    };
    useEffect(() => {
        const refused = ref.current && ref.current.querySelector('[aria-invalid="true"]');
        if (refused) {
            refused.focus();
        }
    }, [state.errors]);
    // About what isn't a field here (a module's check).
    const others = Object.entries(state.errors).filter(([name]) => !ref.current || !ref.current.elements[name]).map(([, message]) => message);
    const messages = others.concat(state.message || []);
    return {
        form: { ref, onSubmit, method: 'post', action: url, class: 'f-stack' },
        field: name => ({ name, error: state.errors[name] || null }),
        busy: state.busy,
        // Above the form: what went wrong, else what was done (notice) until something does.
        above: (notice = null) => messages.length > 0
            ? html`<${Alert} tone="danger" role="alert">${messages.join(' ')}<//>`
            : notice && !Object.keys(state.errors).length && html`<${Alert} tone="success" role="status">${notice}<//>`,
        setState,
    };
}

/** HTML a module adds to a form. */
function Added({ content }) {
    return content ? html`<div dangerouslySetInnerHTML=${{ __html: content }}></div>` : null;
}

/** The attributes a module gives the login's button, printed as in HTML. */
function attributes(text) {
    const element = document.createElement('div');
    element.innerHTML = '<button ' + text + '></button>';
    return Object.fromEntries(Array.from(element.firstElementChild.attributes, ({ name, value }) => [name, value]));
}

function Input({ name, title, description = null, error, focus = false, class: extra = '', ...rest }) {
    const ref = useRef(null);
    useEffect(() => {
        if (focus) {
            ref.current.focus();
        }
    }, []);
    const described = [description && name + '-description', error && name + '-error'].filter(Boolean).join(' ');
    return html`<${Field} label=${title} for=${name} description=${description} error=${error}>
        <input ref=${ref} class=${('f-input ' + extra).trim()} id=${name} name=${name} aria-invalid=${error ? 'true' : undefined} aria-describedby=${described || undefined} ...${rest} />
    <//>`;
}

function Submit({ busy, children, ...rest }) {
    return html`<${Button} ...${rest} type="submit" variant="primary" aria-busy=${busy ? 'true' : undefined}>${children}<//>`;
}

function Title({ children }) {
    return html`<h1 class="f-title-3 auth-card__title">${children}</h1>`;
}

function Login({ said }) {
    const added = config.login;
    const { form, field, busy, above, setState } = useForm(config.urls.login, answer => answer.two_factor ? show('two_factor') : enter(answer.redirect));
    const [checking, setChecking] = useState(false);
    const withPasskey = async () => {
        setChecking(true);
        setState({ busy: false, errors: {}, message: null });
        let answer = await request(config.urls.passkey_options);
        if (answer.options) {
            const credential = await passkeys.get(answer.options);
            if (!credential) {
                setChecking(false);
                return;
            }
            answer = await request(config.urls.passkey_login, { credential, remember: form.ref.current.elements.remember.checked });
        }
        if (answer.redirect) {
            enter(answer.redirect);
            return;
        }
        setState({ busy: false, errors: {}, message: answer.message || label('passkey_failed') });
        setChecking(false);
    };
    const forgot = event => {
        if (event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            show('password_request');
        }
    };
    return html`
        <${Added} content=${added.before} />
        <form ...${form}>
            ${above(said)}
            <${Input} ...${field('email')} type="email" title=${label('email_address')} autocomplete="email" required focus />
            <${Input} ...${field('password')} type="password" title=${label('password')} autocomplete="current-password" required />
            <${Checkbox} name="remember" value="1">${label('remember_me')}<//>
            <${Added} content=${added.before_submit} />
            <div class="auth-card__actions">
                <${Submit} ...${attributes(added.submit_attrs)} class=${added.submit_class} busy=${busy}>${label('login')}<//>
                ${passkeys.supported() && html`<${Button} aria-busy=${checking ? 'true' : undefined} onClick=${withPasskey}><${Icon} name="fingerprint-pattern" /> ${label('passkey_login')}<//>`}
                ${added.password_reset && html`<a class="f-button f-button--ghost" href=${config.urls.password_request} onClick=${forgot}>${label('forgot_password')}</a>`}
            </div>
        </form>
        <${Added} content=${added.after} />`;
}

function TwoFactor() {
    const [recovery, setRecovery] = useState(false);
    const { form, field, busy, above } = useForm(config.urls.two_factor, answer => enter(answer.redirect));
    return html`<form ...${form}>
        ${above()}
        ${recovery
            ? html`<${Input} key="recovery" ...${field('recovery_code')} type="text" title=${label('recovery_code')} autocomplete="off" required focus />`
            : html`<${Input} key="code" ...${field('code')} type="text" title=${label('code')} description=${label('code_help')} inputmode="numeric" autocomplete="one-time-code" required focus />`}
        <${Checkbox} name="remember_device" value="1">${label('remember_device', { days: config.trusted_days })}<//>
        <div class="auth-card__actions">
            <${Submit} busy=${busy}>${label('login')}<//>
            ${!recovery && html`<${Button} variant="ghost" onClick=${() => setRecovery(true)}>${label('use_recovery_code')}<//>`}
        </div>
    </form>`;
}

function PasswordRequest() {
    const [sent, setSent] = useState(null);
    const { form, field, busy, above, setState } = useForm(config.urls.password_email, answer => {
        setState({ busy: false, errors: {}, message: null });
        setSent(answer.message);
    });
    return html`
        <${Title}>${label('title_password_request')}<//>
        <form ...${form}>
            ${above(sent)}
            <${Input} ...${field('email')} type="email" title=${label('email_address')} autocomplete="email" required focus />
            <div class="auth-card__actions"><${Submit} busy=${busy}>${label('send_reset_link')}<//></div>
        </form>`;
}

function PasswordReset() {
    const { form, field, busy, above } = useForm(config.urls.password_reset, answer => show('login', { message: answer.message, replace: true }));
    return html`
        <${Title}>${label('title_password_reset')}<//>
        <form ...${form}>
            ${above()}
            <input type="hidden" name="token" value=${config.reset.token} />
            <${Input} ...${field('email')} type="email" title=${label('email_address')} autocomplete="email" defaultValue=${config.reset.email} required focus />
            <${Input} ...${field('password')} type="password" title=${label('password')} autocomplete="new-password" minlength="8" required />
            <${Input} ...${field('password_confirmation')} type="password" title=${label('confirm_password')} autocomplete="new-password" minlength="8" required />
            <div class="auth-card__actions"><${Submit} busy=${busy}>${label('title_password_reset')}<//></div>
        </form>`;
}

/** An invited user's password and profile; without config.setup, an invitation that isn't there any more. */
function UserSetup() {
    const setup = config.setup;
    return setup ? html`<${SetupForm} setup=${setup} />` : html`<${Title}>${label('setup_problem')}<//><p>${label('no_invite')}</p>`;
}

function SetupForm({ setup }) {
    // As a form's data: with the photo.
    const { form, field, busy, above } = useForm(window.location.href, answer => enter(answer.redirect), data => data);
    const timezone = field('timezone');
    const timezones = setup.timezones.some(([value]) => value === setup.timezone) ? setup.timezones : [[setup.timezone, setup.timezone], ...setup.timezones];
    return html`
        <${Title}>${label('welcome', { company_name: setup.company, first_name: setup.first_name })}<//>
        <form ...${form} encType="multipart/form-data">
            <p class="f-muted">${label('setup_profile')}</p>
            ${above()}
            <${Input} ...${field('email')} type="email" title=${label('your_email')} autocomplete="email" defaultValue=${setup.email} maxlength="100" required focus />
            <${Input} ...${field('password')} type="password" title=${label('create_password')} description=${label('password_help')} autocomplete="new-password" minlength="8" required />
            <${Input} ...${field('password_confirmation')} type="password" title=${label('confirm_password')} autocomplete="new-password" minlength="8" required />
            <${Added} content=${setup.before_job_title} />
            <${Input} ...${field('job_title')} type="text" title=${label('job_title')} autocomplete="organization-title" defaultValue=${setup.job_title} placeholder=${label('optional')} maxlength="100" />
            <${Input} ...${field('phone')} type="tel" title=${label('phone_number')} autocomplete="tel" defaultValue=${setup.phone} placeholder=${label('optional')} maxlength="60" />
            <${Field} label=${label('timezone')} for="timezone" error=${timezone.error}>
                <${Select} id="timezone" name="timezone" required aria-invalid=${timezone.error ? 'true' : undefined}>
                    ${timezones.map(([value, name]) => html`<option key=${value} value=${value} selected=${value === setup.timezone} disabled=${value.startsWith('--SEPARATOR')}>${name}</option>`)}
                <//>
            <//>
            <fieldset class="f-fieldset">
                <legend>${label('time_format')}</legend>
                ${setup.time_formats.map(([value, name]) => html`<label key=${value} class="f-check"><input type="radio" name="time_format" value=${value} defaultChecked=${value === setup.time_format} /><span>${name}</span></label>`)}
            </fieldset>
            ${setup.photo_url && html`<div class="f-row"><${Avatar} src=${setup.photo_url} label=${label('profile_image')} /></div>`}
            <${Input} ...${field('photo_url')} type="file" class="f-file" accept="image/jpeg,image/png,image/gif" title=${label('photo')} description=${label('photo_help')} />
            <div class="auth-card__actions"><${Submit} busy=${busy}>${label('save_profile')}<//></div>
        </form>`;
}

const pages = { login: Login, two_factor: TwoFactor, password_request: PasswordRequest, password_reset: PasswordReset, user_setup: UserSetup };

function draw(name, message = null) {
    page = name;
    document.title = label('title_' + name) + ' - ' + config.app_name;
    render(html`<${pages[name]} key=${name} said=${message} />`, host);
}

addLabels('guest');
// A busy button ignores clicks.
listen();
host.textContent = '';
draw(config.page);
window.history.replaceState({ guest: config.page }, '', window.location.href);
window.addEventListener('popstate', event => {
    const name = event.state && event.state.guest;
    if (name && pages[name] && name !== page) {
        draw(name);
    }
});
