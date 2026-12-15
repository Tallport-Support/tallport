/*
 * The website chat's window (webchat/window): drawn with FruitUI's Preact components, from its config
 * (WebChat::windowConfig()) and what Tallport says (WebChatController). After FruitUI's Widget
 * example. One script beside the window (/t/j: FruitUI with Preact, the icons, this), without an
 * import map: every address is relative and one letter, so a website can serve the folder (/t/)
 * through its own domain, and older browsers run it too. No cookies: the visitor's token is kept in
 * the frame's storage (which browsers keep apart per website) and sent as a bearer token.
 */
(() => {
    const { html, render, listen, Alert, Attachment, Avatar, Card, Chip, Composer, History, Menu, MenuItem, MessageEvent, Typing } = window.FruitUI;
    const config = JSON.parse(document.getElementById('chat-config').textContent);
    const text = config.text;
    const params = new URLSearchParams(location.search);
    const language = document.documentElement.lang || undefined;
    const clock = new Intl.DateTimeFormat(language, { hour: 'numeric', minute: '2-digit' });
    // The website the window answers to (the script sends it, the server checked it).
    const host = config.origin;
    const embedded = window.parent !== window && Boolean(host);
    // This browser's: the visitor's token, and whether an answer chimes.
    const tokenKey = 'tallport:' + config.widget;
    const soundKey = 'tallport:sound';

    /** What the window shows; changed with set(), which draws it. */
    const state = {
        online: navigator.onLine,
        // The messages, each { id, kind: team | visitor | event, … } (entryOf()).
        entries: [],
        // The team's first message: to anyone, and by name once the website signs them in (the server's, with each poll).
        greeting: config.greeting,
        hasConversation: false,
        // Their conversation isn't closed: they can end it (end()).
        chatOpen: false,
        // New chats taken now (the widget's hourly limit); a visitor with a conversation keeps it.
        available: config.available,
        // Who is writing to the visitor now (the AI agent), from the server.
        writing: '',
        announcement: '',
        draft: '',
        files: [],
        error: '',
        // Over a limit (App\WebChat\Spam): how long until the next message.
        waitText: '',
        // Replies by email: a confirmed or signed-in address, or one being confirmed with a code.
        email: null,
        emailStep: 'address',
        emailDraft: '',
        emailError: '',
        codeDraft: '',
        codeError: '',
        codeNotice: '',
        codesLeft: 3,
        busy: false,
        sound: params.get('sound') !== 'off',
    };

    // Shown: opened from the launcher, or the whole window on its own.
    let shown = window.parent === window || !host;
    let activeAt = Date.now();
    let timer = null;
    let sequence = 0;
    // The newest message the server says won't change (the team's can still be undone a moment).
    let cursor = 0;
    // The newest of the team's messages the server knows they read, and were told about (told()).
    let readId = 0;
    let toldMemory = 0;
    let tokenMemory = null;
    // The proof of work being found (App\WebChat\Spam), and a wait over a limit.
    let proof = null;
    let waitUntil = 0;
    let waitTimer = null;
    let audio = null;
    let chimed = 0;

    const byId = id => document.getElementById(id);

    function set(changes) {
        Object.assign(state, changes);
        render(html`<${Window} />`, byId('chat'));
    }

    /** The visitor's token: in the frame's storage, or (where storage is refused) for this page only. */
    function token(value) {
        try {
            if (value === undefined) {
                return localStorage.getItem(tokenKey) || tokenMemory;
            }
            if (value === null) {
                localStorage.removeItem(tokenKey);
            } else {
                localStorage.setItem(tokenKey, value);
            }
        } catch (error) {
            // Without storage, for this page.
        }
        if (value !== undefined) {
            tokenMemory = value;
        }
        return tokenMemory;
    }

    async function api(method, path, body) {
        const headers = { Accept: 'application/json' };
        if (token()) {
            headers.Authorization = 'Bearer ' + token();
        }
        const response = await fetch(path + (path.includes('?') ? '&' : '?') + 'widget=' + encodeURIComponent(config.widget), { method, headers, body, credentials: 'omit' });
        if (response.status === 401) {
            token(null);
        }
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            // A server error's own text isn't for visitors.
            throw Object.assign(new Error(response.status < 500 && data.message ? data.message : text.error), { status: response.status, data });
        }
        return data;
    }

    function formOf(fields) {
        const form = new FormData();
        Object.entries(fields).forEach(([name, value]) => form.append(name, value));
        return form;
    }

    /* The website: what the launcher's script (public/t/t.js) says and hears. */

    function post(type, data = {}) {
        if (embedded) {
            parent.postMessage({ tallport: 1, type, ...data }, host);
        }
    }

    /** The launcher takes the window's accent and edge, so it matches in either appearance. */
    function colors() {
        const probe = document.createElement('span');
        document.body.append(probe);
        const resolve = name => {
            probe.style.color = 'var(' + name + ')';
            return getComputedStyle(probe).color;
        };
        const theme = document.documentElement.dataset.theme;
        const found = {
            fill: resolve('--f-accent-fill'),
            fillHover: resolve('--f-accent-fill-hover'),
            canvas: resolve('--f-surface'),
            // The card beside the launcher, for an answer.
            text: resolve('--f-text'),
            secondary: resolve('--f-secondary'),
            dark: theme === 'dark' || (theme !== 'light' && matchMedia('(prefers-color-scheme: dark)').matches),
        };
        probe.remove();
        return found;
    }

    function hear(event) {
        if (!embedded || event.source !== parent || event.origin !== host || event.data?.tallport !== 1) {
            return;
        }
        const data = event.data;
        if (data.type === 'open') {
            opened(data.focus);
        } else if (data.type === 'closed') {
            shown = false;
        } else if (data.type === 'identify') {
            identify(data.token);
        } else if (data.type === 'logout') {
            logout();
        } else if (data.type === 'appearance' && ['system', 'light', 'dark'].includes(data.value)) {
            document.documentElement.dataset.theme = data.value;
            post('theme', colors());
        }
    }

    /** The window opened: what arrived meanwhile is read, and when the visitor opened it, typing can start. */
    function opened(focus) {
        shown = true;
        activeAt = Date.now();
        markRead();
        schedule(0);
        if (focus) {
            byId(matchMedia('(pointer: fine)').matches ? 'widget-message' : 'widget-title').focus();
        }
    }

    function closeOnEscape(event) {
        if (event.key === 'Escape' && embedded && !event.defaultPrevented) {
            event.preventDefault();
            post('close');
        }
    }

    /* Messages from the server. */

    /**
     * Asking for new messages: every few seconds while open and in use, slower while open and idle;
     * only with a conversation, more slowly while closed (for the unread count and an answer's card),
     * and slowest while the website's tab is hidden (for its title and the chime).
     */
    function schedule(delay) {
        clearTimeout(timer);
        if (!token()) {
            return;
        }
        if (delay === undefined) {
            const seen = shown && !document.hidden;
            if (!seen && !state.hasConversation) {
                return;
            }
            const active = seen && Date.now() - activeAt < 120000;
            delay = (active ? config.poll.active : seen ? config.poll.idle : document.hidden ? config.poll.hidden : config.poll.closed) * 1000;
        }
        timer = setTimeout(poll, delay);
    }

    async function poll() {
        try {
            // From a tab in the background: not the visitor being on the website (a reply they don't see goes by email too).
            const data = await api('GET', 'm?after=' + cursor + (document.hidden ? '&hidden=1' : ''));
            const fresh = data.messages.filter(message => !state.entries.some(entry => entry.serverId === message.id));
            const answers = fresh.filter(message => message.kind === 'team');
            // The team's newest answer the visitor hasn't read or been told about (told()): news, once.
            const known = Math.max(told(), data.read || 0);
            const news = answers.filter(message => message.id > known).pop();
            const latest = answers[answers.length - 1];
            cursor = Math.max(cursor, data.cursor || 0);
            set({
                entries: [...state.entries, ...fresh.map(entryOf)],
                hasConversation: data.messages.length > 0 || state.hasConversation,
                greeting: data.greeting ?? state.greeting,
                writing: data.typing || '',
                chatOpen: Boolean(data.open),
                ...emailState(data),
                // Read out while the window is open.
                ...(shown && latest ? { announcement: latest.author + ': ' + latest.body } : {}),
            });
            if (shown) {
                markRead();
            } else {
                post('unread', { count: data.unread, label: data.unread_label, ...(news ? newsOf(news) : {}) });
            }
            if (news) {
                notice(news);
                told(news.id);
            }
        } catch (error) {
            // Asked again later.
        }
        schedule();
    }

    /**
     * The newest of the team's answers the visitor has been told about (announced: the card, the
     * tab's title, the chime; or read), kept in this browser for their token: only newer ones are
     * news. A new page or a sign-in isn't: an answer waiting for them is announced once, on the
     * next page. Raised with a value.
     */
    function told(value) {
        const key = tokenKey + ':told:' + String(token() || '').slice(-16);
        let stored = toldMemory;
        try {
            stored = Math.max(stored, parseInt(localStorage.getItem(key)) || 0);
        } catch (error) {
            // Without storage, for this page.
        }
        if (value === undefined || value <= stored) {
            return stored;
        }
        toldMemory = value;
        try {
            localStorage.setItem(key, String(value));
        } catch (error) {
            // Without storage, for this page.
        }
        return value;
    }

    function markRead() {
        post('unread', { count: 0, label: text.label });
        const last = state.entries.filter(entry => entry.kind === 'team').pop();
        if (!last) {
            return;
        }
        told(last.serverId);
        if (last.serverId > readId) {
            readId = last.serverId;
            api('POST', 'r', formOf({ thread_id: readId })).catch(() => {});
        }
    }

    /**
     * An answer while the window is closed, for the launcher: the website's tab's title while it's
     * in the background ("(1) Alex replied") and the card beside it (who, and the answer's start).
     */
    function newsOf(message) {
        const who = message.team ? message.author : message.author.split(' ')[0];
        return {
            title: text.replied.replace(':name', who),
            preview: { author: message.author, initials: message.initials, text: message.body || message.files.map(file => file.name).join(', '), dismiss: text.dismiss },
        };
    }

    /**
     * An answer the visitor may not see (the window closed, or the website's tab in the background):
     * a soft chime, unless muted; open in a background tab, the tab's title says so too.
     */
    function notice(message) {
        if (!shown || document.hidden) {
            chime();
        }
        if (shown && document.hidden) {
            post('attention', { title: newsOf(message).title });
        }
    }

    /**
     * Two soft notes, once for answers that arrive close together. The visitor has typed in this
     * window, which lets it play sound; without audio the launcher and the title still say it.
     */
    function chime() {
        if (!state.sound || Date.now() - chimed < 8000) {
            return;
        }
        chimed = Date.now();
        try {
            audio ||= new AudioContext();
            audio.resume();
            [[880, 0], [1318.5, 0.12]].forEach(([frequency, after]) => {
                const start = audio.currentTime + after;
                const tone = audio.createOscillator();
                const volume = audio.createGain();
                tone.frequency.value = frequency;
                volume.gain.setValueAtTime(0.0001, start);
                volume.gain.exponentialRampToValueAtTime(0.08, start + 0.02);
                volume.gain.exponentialRampToValueAtTime(0.0001, start + 0.5);
                tone.connect(volume).connect(audio.destination);
                tone.start(start);
                tone.stop(start + 0.55);
            });
        } catch (error) {
            // No audio here.
        }
    }

    /** Sound on or off, kept in this browser; turned on, it plays once so the visitor hears it. */
    function toggleSound() {
        set({ sound: !state.sound });
        try {
            localStorage.setItem(soundKey, state.sound ? 'on' : 'off');
        } catch (error) {
            // The choice holds for this visit.
        }
        chimed = 0;
        chime();
    }

    /** A message from the server as the window keeps it. */
    function entryOf(message) {
        return { ...message, id: 'm' + message.id, serverId: message.id, time: clock.format(new Date(message.time)), state: '' };
    }

    /* Writing. */

    function write(event) {
        activeAt = Date.now();
        set({ draft: event.currentTarget.value });
        // The proof of work for a new chat starts as they begin typing, so page views cost nothing.
        if (!state.hasConversation && !proof) {
            prove().catch(() => {});
        }
    }

    function addFiles(event) {
        const input = event.currentTarget;
        const files = [...state.files];
        let error = '';
        [...input.files].forEach(file => {
            if (file.size > config.maxFileMb * 1024 * 1024) {
                error = text.tooLarge;
            } else if (files.length >= config.maxFiles) {
                error = text.tooMany;
            } else {
                files.push({ id: ++sequence, name: file.name, size: sizeOf(file.size), file });
            }
        });
        input.value = '';
        set({ files, error });
        byId('widget-message').focus();
    }

    function removeFile(file) {
        set({ files: state.files.filter(other => other !== file) });
        byId('widget-message').focus();
    }

    function sizeOf(bytes) {
        return bytes < 1024 * 1024 ? Math.max(1, Math.round(bytes / 1024)) + ' KB' : (bytes / 1024 / 1024).toFixed(1) + ' MB';
    }

    function send(event) {
        event.preventDefault();
        const body = state.draft.trim();
        if (!body && !state.files.length) {
            return;
        }
        activeAt = Date.now();
        const entry = { id: 'local' + ++sequence, kind: 'visitor', author: '', body, files: state.files, time: clock.format(new Date()), state: 'sending' };
        set({ entries: [...state.entries, entry], draft: '', files: [], error: '' });
        deliver(entry);
    }

    /** Sending; offline, the message waits for the connection; a refusal can be tried again. */
    async function deliver(entry, challenge = null) {
        const change = status => set({ entries: state.entries.map(other => other.id === entry.id ? { ...other, state: status } : other) });
        if (!state.online) {
            return change('waiting');
        }
        if (waitUntil > Date.now()) {
            return change('failed');
        }
        change('sending');
        try {
            if (!token()) {
                token((await api('POST', 'v')).token);
            }
            // A new chat needs the proof of work (begun while they typed; again, harder, when asked).
            const proved = state.hasConversation ? null : await prove(challenge);
            const form = formOf({
                body: entry.body,
                // Their language, until detected in what they write (only the first: browsers add English).
                language: navigator.language || '',
                page: params.get('page') || '',
                elapsed: Math.round(performance.now()),
                website: byId('widget-trap')?.value || '',
                ...(proved ? { proof: proved } : {}),
            });
            entry.files.forEach(file => form.append('files[]', file.file));
            const { message } = await api('POST', 'm', form);
            proof = null;
            // Taken: shown as sent, once (a poll may have brought it already); a blocked visitor's isn't kept, and has no ID.
            const sent = message.id ? { ...entryOf(message), id: entry.id } : { ...entry, state: '' };
            set({
                entries: state.entries.filter(other => other.id === entry.id || !message.id || other.serverId !== message.id).map(other => other.id === entry.id ? sent : other),
                hasConversation: true,
                // Their message opens it again too.
                chatOpen: Boolean(message.id) || state.chatOpen,
            });
            schedule(config.poll.active * 1000);
        } catch (error) {
            const data = error.data || {};
            proof = null;
            if (error.status === 428 && data.challenge && !challenge) {
                return deliver(entry, data.challenge);
            }
            if (!navigator.onLine) {
                return change('waiting');
            }
            change('failed');
            if (error.status === 429 && data.wait) {
                wait(data.wait, data.kind);
            } else if (error.status === 503) {
                // New chats aren't taken now: said, and (for a new visitor) nothing to write in.
                set({ available: false, error: text.unavailable });
            } else if (error.status === 422) {
                set({ error: error.message });
            }
        }
    }

    /** The proof of work for a new chat, in a worker: for the given challenge, or a new one. */
    function prove(challenge) {
        if (!challenge && proof) {
            return proof;
        }
        const found = (async () => {
            const asked = challenge || await api('GET', 'p');
            const worker = new Worker('x?v=' + encodeURIComponent(config.workerVersion));
            try {
                return await new Promise((resolve, reject) => {
                    worker.onmessage = event => resolve(event.data.proof);
                    worker.onerror = reject;
                    worker.postMessage(asked);
                });
            } finally {
                worker.terminate();
            }
        })();
        if (!challenge) {
            proof = found;
        }
        return found;
    }

    /**
     * Over a limit: how long until the next message (or files), counted down; said once at the start
     * and once when it's over (not every second).
     */
    function wait(seconds, kind) {
        waitUntil = Date.now() + seconds * 1000;
        clearInterval(waitTimer);
        const tick = () => {
            const left = Math.ceil((waitUntil - Date.now()) / 1000);
            if (left <= 0) {
                clearInterval(waitTimer);
                return set({ waitText: '', announcement: text.waitOver });
            }
            const when = new Intl.RelativeTimeFormat(language, { numeric: 'auto' }).format(left < 90 ? left : Math.ceil(left / 60), left < 90 ? 'second' : 'minute');
            set({ waitText: (kind === 'files' ? text.waitFiles : text.waitMessages).replace(':time', when) });
        };
        tick();
        set({ announcement: state.waitText });
        waitTimer = setInterval(tick, 1000);
    }

    /** They need nothing more: the chat ends (closed for the team); writing again continues it. */
    async function end() {
        try {
            await api('POST', 'd');
            set({ chatOpen: false, announcement: text.ended });
            byId('widget-title').focus();
            schedule(0);
        } catch (error) {
            set({ error: error.message });
        }
    }

    /* Who they are. */

    /**
     * Signed in on the website, which signed who they are: what they wrote here moves to their
     * account, and with nothing written yet, their latest chat continues; shown anew.
     */
    async function identify(identity) {
        if (!identity) {
            return;
        }
        try {
            const data = await api('POST', 'i', formOf({ identity, language: navigator.language || '' }));
            // Someone else: what they were told is their own (told()).
            if (data.token) {
                token(data.token);
                toldMemory = readId = 0;
            }
            clearTimeout(timer);
            cursor = 0;
            set({ entries: [], hasConversation: false, chatOpen: false, writing: '', email: null, emailStep: 'address', emailDraft: '' });
            await poll();
        } catch (error) {
            // They stay who they were.
        }
    }

    /** Signed out on the website: a new, anonymous visitor. */
    function logout() {
        clearTimeout(timer);
        token(null);
        toldMemory = readId = 0;
        cursor = 0;
        set({ entries: [], greeting: config.greeting, draft: '', files: [], error: '', writing: '', announcement: '', hasConversation: false, chatOpen: false,
            email: null, emailStep: 'address', emailDraft: '', emailError: '', codeDraft: '', codeError: '', codeNotice: '', codesLeft: 3 });
        post('unread', { count: 0, label: text.label });
    }

    /* Replies by email too: an address, confirmed with the code sent to it (a mistyped one never receives the conversation). */

    /** Where replies also go, from the server; an address waiting for its code shows that step. */
    function emailState(data) {
        return {
            email: data.email || null,
            ...(data.pending && state.emailStep === 'address' && !state.emailDraft ? { emailDraft: data.pending, emailStep: 'code' } : {}),
            codesLeft: data.codes_left ?? state.codesLeft,
        };
    }

    async function emailPost(path, fields) {
        set({ busy: true });
        try {
            return emailState(await api('POST', path, formOf(fields)));
        } finally {
            set({ busy: false });
        }
    }

    async function sendCode(event) {
        event.preventDefault();
        const input = byId('widget-email');
        if (!state.emailDraft.trim() || !input.checkValidity()) {
            set({ emailError: text.emailInvalid });
            return input.focus();
        }
        try {
            set({ ...await emailPost('e', { email: state.emailDraft.trim() }), codeNotice: text.codeSent, emailStep: 'code' });
            byId('widget-code').focus();
        } catch (error) {
            set({ emailError: error.message });
            input.focus();
        }
    }

    async function sendAgain() {
        try {
            set(await emailPost('e', { email: state.emailDraft.trim() }));
            set({ codeNotice: state.codesLeft > 0 ? text.codeAgain : text.codeLast });
        } catch (error) {
            set({ codeNotice: error.message });
        }
        byId('widget-code').focus();
    }

    function changeAddress() {
        set({ emailStep: 'address', codeDraft: '', codeError: '' });
        byId('widget-email').focus();
    }

    async function confirmCode(event) {
        event.preventDefault();
        if (!/^\d{6}$/.test(state.codeDraft.trim())) {
            set({ codeError: text.codeInvalid });
            return byId('widget-code').focus();
        }
        try {
            set({ ...await emailPost('c', { code: state.codeDraft.trim() }), announcement: text.confirmed });
            byId('widget-message').focus();
        } catch (error) {
            set({ codeError: error.message });
            byId('widget-code').focus();
        }
    }

    /* What it looks like. */

    /** A Lucide icon (public/js/webchat-icons.js). */
    function Icon({ name, class: extra = 'f-icon' }) {
        return html`<svg class=${extra} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"
            aria-hidden="true" dangerouslySetInnerHTML=${{ __html: window.TallportIcons[name] }} />`;
    }

    /** The messages in order, with the greeting and where replies also go; each with whether it begins and ends its writer's run. */
    function timeline() {
        const entries = [...state.entries];
        // Not to a new visitor while new chats aren't taken.
        if (state.greeting && (state.available || state.hasConversation)) {
            entries.unshift({ id: 'greeting', kind: 'team', team: true, author: config.team, initials: config.team.charAt(0).toUpperCase(), photo: config.teamPhoto, body: state.greeting, files: [] });
        }
        // Where replies also go, after the greeting; or, after their first message, the offer (only from a mailbox with email).
        if (config.emailReplies && state.email) {
            entries.splice(state.greeting ? 1 : 0, 0, { id: 'email-event', kind: 'event', body: text.repliesTo.replace(':email', state.email) });
        } else if (config.emailReplies) {
            const first = entries.findIndex(entry => entry.kind === 'visitor');
            if (first >= 0) {
                entries.splice(first + 1, 0, { id: 'email-card', kind: 'email' });
            }
        }
        const together = (one, other) => one && other && ['team', 'visitor'].includes(one.kind) && one.kind === other.kind && one.author === other.author;
        return entries.map((entry, index) => ({ ...entry, first: !together(entry, entries[index - 1]), last: !together(entry, entries[index + 1]) }));
    }

    /**
     * A message's text in parts, its web addresses (http, https, www.) as links: shown as text and
     * links, never as HTML. Punctuation after an address (a sentence's end, a closing bracket
     * without its opening one) isn't part of it.
     */
    function linked(body) {
        const parts = [];
        const pattern = /\b(?:https?:\/\/|www\.)[^\s<>"]+/gi;
        let last = 0;
        let match;
        while ((match = pattern.exec(body))) {
            let address = match[0].replace(/[.,:;!?'’]+$/, '');
            while (/[)\]}]$/.test(address) && (address.match(/[([{]/g) || []).length < (address.match(/[)\]}]/g) || []).length) {
                address = address.slice(0, -1).replace(/[.,:;!?'’]+$/, '');
            }
            parts.push(body.slice(last, match.index));
            parts.push(html`<a href=${/^www\./i.test(address) ? 'https://' + address : address} target="_blank" rel="noopener noreferrer">${address}</a>`);
            last = match.index + address.length;
            pattern.lastIndex = last;
        }
        parts.push(body.slice(last));
        return parts;
    }

    function ChatMessage({ entry }) {
        const visitor = entry.kind === 'visitor';
        return html`<div class="widget-message" data-state=${entry.state || ''}>
            ${!visitor && entry.first && html`<${Avatar} class=${'widget-avatar' + (entry.team ? ' widget-team-mark' : '')} src=${entry.photo}>${entry.initials}<//>`}
            <p class=${'widget-author' + (visitor || !entry.first ? ' f-sr-only' : '')}>${visitor ? text.you : entry.author}</p>
            ${entry.body && html`<p class="widget-bubble">${linked(entry.body)}</p>`}
            ${entry.files.map(file => html`<div key=${file.id} class="widget-attachment">
                ${file.thumbnail
                    // An image shows as a thumbnail and opens in a new tab; other files download.
                    ? html`<${Attachment} href=${file.url} target="_blank" rel="noopener" detail=${file.size} thumbnail=${html`<img src=${file.thumbnail} alt="" loading="lazy" />`}><span>${file.name}</span><//>`
                    : html`<${Attachment} href=${file.url} download=${file.name} detail=${file.size} leading=${html`<${Icon} name="file-text" />`} trailing=${html`<${Icon} name="download" />`}><span>${file.name}</span><//>`}
            </div>`)}
            ${entry.state === 'failed'
                // As FruitUI's failed-send line (.f-message__status).
                ? html`<p class="widget-status"><${Icon} name="circle-alert" class="f-icon widget-status__icon" /><span>${text.failed}</span>
                    <button type="button" class="f-button f-button--ghost f-button--small" onClick=${() => deliver(entry)}>${text.retry}</button></p>`
                : entry.time && (entry.last || entry.state) && html`<p class="widget-meta"><time>${entry.time}</time>${entry.state ? ' · ' + text[entry.state] : ''}</p>`}
        </div>`;
    }

    /** After their first message: the reply can go by email too, once a code confirms the address. */
    function EmailCard() {
        const busy = state.busy ? 'true' : undefined;
        const [before, after] = text.codeText.split(':email');
        return html`<${Card} class="widget-email" aria-labelledby="widget-email-title">
            <h2 id="widget-email-title">${text.emailTitle}</h2>
            ${state.emailStep === 'address' ? html`<form key="address" onSubmit=${sendCode} novalidate>
                <p class="widget-email-text">${text.emailText}</p>
                <label class="f-label" for="widget-email">${text.email}</label>
                <div class="widget-email-row">
                    <input id="widget-email" class="f-input" type="email" autocomplete="email" required value=${state.emailDraft} aria-invalid=${String(state.emailError !== '')}
                        aria-describedby="widget-email-error" onInput=${event => set({ emailDraft: event.currentTarget.value, emailError: '' })} />
                    <button class="f-button" type="submit" aria-busy=${busy}>${text.sendCode}</button>
                </div>
                <p id="widget-email-error" class="f-error" hidden=${!state.emailError}>${state.emailError}</p>
            </form>` : html`<form key="code" onSubmit=${confirmCode} novalidate>
                <p class="widget-email-text">${before}<strong>${state.emailDraft}</strong>${after}</p>
                <label class="f-label" for="widget-code">${text.code}</label>
                <div class="widget-email-row">
                    <input id="widget-code" class="f-input widget-code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required value=${state.codeDraft} aria-invalid=${String(state.codeError !== '')}
                        aria-describedby="widget-code-error widget-code-help" onInput=${event => set({ codeDraft: event.currentTarget.value, codeError: '' })} />
                    <button class="f-button" type="submit" aria-busy=${busy}>${text.confirm}</button>
                </div>
                <p id="widget-code-error" class="f-error" hidden=${!state.codeError}>${state.codeError}</p>
                <p id="widget-code-help" class="f-help" role="status">${state.codeNotice}</p>
                <div class="widget-email-actions">
                    <button class="f-button f-button--ghost f-button--small" type="button" onClick=${sendAgain} disabled=${state.codesLeft <= 0}>${text.again}</button>
                    <button class="f-button f-button--ghost f-button--small" type="button" onClick=${changeAddress}>${text.change}</button>
                </div>
            </form>`}
        <//>`;
    }

    function Header() {
        const button = 'f-button f-button--ghost f-button--icon';
        return html`<header class="widget-header">
            <${Avatar} class="widget-team-mark" src=${config.teamPhoto}>${config.team.charAt(0).toUpperCase()}<//>
            <div class="widget-heading">
                <h1 id="widget-title" tabindex="-1">${config.team}</h1>
                ${config.replyTime && html`<p>${config.replyTime}</p>`}
            </div>
            <button class="${button} widget-sound" type="button" aria-pressed=${String(state.sound)} aria-label=${text.sound} title=${state.sound ? text.soundOn : text.soundOff}
                onClick=${toggleSound}><${Icon} name=${state.sound ? 'volume-2' : 'volume-x'} /></button>
            ${state.chatOpen && html`<${Menu} title=${text.more} trigger=${html`<${Icon} name="ellipsis" />`}
                triggerProps=${{ class: 'f-button--ghost f-button--icon', 'aria-label': text.more, title: text.more }}><${MenuItem} onClick=${end}>${text.end}<//><//>`}
            ${embedded && html`<button class="${button} widget-close" type="button" aria-label=${text.close} title=${text.close} onClick=${() => post('close')}><${Icon} name="x" /></button>`}
        </header>`;
    }

    /** What they write and the files with it; "website" is for bots: only they fill it in. */
    function MessageField() {
        return html`<${Composer} class="widget-composer" onSubmit=${send}>
            <input type="text" name="website" id="widget-trap" class="widget-trap" tabindex="-1" autocomplete="off" aria-hidden="true" />
            ${state.waitText && html`<p class="f-help widget-wait">${state.waitText}</p>`}
            <label class="f-sr-only" for="widget-message">${text.message}</label>
            ${state.error && html`<p class="f-error">${state.error}</p>`}
            ${state.files.length > 0 && html`<ul class="widget-files" role="list" aria-label=${text.files}>
                ${state.files.map(file => html`<li key=${file.id}><${Chip} remove=${text.remove.replace(':name', file.name)} slots=${{ remove: { onClick: () => removeFile(file) } }}>${file.name}<//></li>`)}
            </ul>`}
            <div class="f-composer__field">
                <textarea id="widget-message" class="f-input f-composer__input" rows="1" maxlength=${config.maxLength} placeholder=${text.placeholder} aria-describedby="widget-message-help"
                    value=${state.draft} onInput=${write} onKeyDown=${event => {
                        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                            event.preventDefault();
                            event.currentTarget.form.requestSubmit();
                        }
                    }}></textarea>
                <button class="f-button f-button--ghost f-button--icon" type="button" aria-label=${text.attach} title=${text.attach} onClick=${() => byId('widget-files').click()}><${Icon} name="paperclip" /></button>
                <input type="file" id="widget-files" multiple hidden onChange=${addFiles} />
                <button class="f-button f-button--primary f-button--icon f-composer__send" type="submit" disabled=${state.waitText !== ''} aria-label=${text.send}><${Icon} name="send" /></button>
            </div>
            <p id="widget-message-help" class="f-sr-only">${text.help}</p>
        <//>`;
    }

    function Window() {
        return html`<div class="widget" data-embedded=${embedded ? '' : undefined} onKeyDown=${closeOnEscape}>
            <${Header} />
            <${Alert} tone="warning" class="widget-offline" role="status" hidden=${state.online} icon=${html`<${Icon} name="triangle-alert" />`}>${text.offline}<//>
            <${History} class="widget-history" aria-labelledby="widget-title" label=${text.label} latestLabel=${text.latest}>
                <ol class="widget-messages" role="list">
                    ${timeline().map(entry => html`<li key=${entry.id} class="widget-entry" data-kind=${entry.kind} data-first=${entry.first ? '' : undefined} data-last=${entry.last ? '' : undefined}>
                        ${entry.kind === 'event' ? html`<${MessageEvent} class="widget-event" icon=${html`<${Icon} name=${entry.event === 'ended' ? 'circle-check' : 'mail'} />`}>${entry.body}<//>`
                            : entry.kind === 'email' ? html`<${EmailCard} />`
                            : html`<${ChatMessage} entry=${entry} />`}
                    </li>`)}
                </ol>
            <//>
            <${Typing} class="widget-typing">${state.writing && html`<span>${text.typing.replace(':name', state.writing)}</span>`}<//>
            <p class="f-sr-only" role="status">${state.announcement}</p>
            ${state.available || state.hasConversation
                ? html`<${MessageField} />`
                : html`<p class="f-alert widget-unavailable" role="status">${text.unavailable}</p>`}
        </div>`;
    }

    /* It starts. */

    try {
        state.sound = { on: true, off: false }[localStorage.getItem(soundKey)] ?? state.sound;
    } catch (error) {
        // Without storage the website's choice holds for this visit.
    }
    listen();
    set({});
    addEventListener('message', hear);
    addEventListener('online', () => {
        set({ online: true });
        state.entries.filter(entry => entry.state === 'waiting').forEach(entry => deliver(entry));
    });
    addEventListener('offline', () => set({ online: false }));
    document.addEventListener('visibilitychange', () => schedule(document.hidden ? undefined : 0));
    ['keydown', 'pointerdown'].forEach(type => addEventListener(type, () => { activeAt = Date.now(); }));
    matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => post('theme', colors()));

    const ready = () => post('ready', { label: text.label, available: state.available || state.hasConversation, ...colors() });
    const polled = token() ? poll() : null;
    // While new chats aren't taken, the button shows only for a visitor with a conversation.
    if (polled && !state.available) {
        polled.then(ready);
    } else {
        ready();
    }
})();
