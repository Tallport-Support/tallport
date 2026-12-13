import { appConfig, label } from './config.js';

/*
 * Dates as the lists show them, in the user's language and time zone (App\User::dateDiffForHumans()).
 */

/** How long ago, in short: "Just now", "5m", "3h", "2d", then the date ("Mar 4", "Mar 4, 2025"). */
export function ago(date) {
    if (!date) {
        return '';
    }
    const config = appConfig();
    const time = Date.parse(date);
    const seconds = Math.floor((Date.now() - time) / 1000);
    if (seconds <= 60) {
        return label('just_now');
    }
    const days = Math.floor(seconds / 86400);
    if (days > 7) {
        const parts = {};
        for (const part of new Intl.DateTimeFormat(config.locale, { timeZone: config.timezone, month: 'short', day: 'numeric', year: 'numeric' }).formatToParts(new Date(time))) {
            parts[part.type] = part.value;
        }
        const thisYear = new Intl.DateTimeFormat('en', { timeZone: config.timezone, year: 'numeric' }).format(new Date());
        return parts.month + ' ' + parts.day + (parts.year !== thisYear ? ', ' + parts.year : '');
    }
    if (days) {
        return config.times.d[days];
    }
    const hours = Math.floor(seconds / 3600);
    return hours ? config.times.h[hours] : config.times.m[Math.max(1, Math.floor(seconds / 60))];
}

/** How long ago or from now, in words, as Carbon's diffForHumans() says it ("5 minutes ago", "in 40 minutes"). */
export function relative(date) {
    if (!date) {
        return '';
    }
    const seconds = Math.round((Date.parse(date) - Date.now()) / 1000);
    const units = [['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60], ['second', 1]];
    const [unit, size] = units.find(([, size]) => Math.abs(seconds) >= size) || units[units.length - 1];
    return new Intl.RelativeTimeFormat(appConfig().locale, { numeric: 'auto' }).format(Math.trunc(seconds / size), unit);
}

/** A date and time in full, in the user's time zone and clock, as User::dateFormat() writes it ("Sep 29, 2026 23:38"). */
export function full(date) {
    const config = appConfig();
    const parts = {};
    for (const part of new Intl.DateTimeFormat('en', {
        timeZone: config.timezone, month: 'short', day: 'numeric', year: 'numeric', hour: config.hour12 ? 'numeric' : '2-digit', minute: '2-digit', hour12: config.hour12,
    }).formatToParts(new Date(Date.parse(date)))) {
        parts[part.type] = part.value;
    }
    const hour = config.hour12 ? parts.hour.padStart(2, '0') : parts.hour;
    return parts.month + ' ' + parts.day + ', ' + parts.year + ' ' + hour + ':' + parts.minute + (config.hour12 ? parts.dayPeriod.toLowerCase() : '');
}

/** The time of day, in the user's time zone and clock, as full() writes it ("23:38", "11:38pm"). */
export function clock(date) {
    const text = full(date);
    return text.slice(text.lastIndexOf(' ') + 1);
}

/** Who started a conversation or wrote last, and when (Conversation::getDateTitle()). */
export function dateTitle(conversation) {
    const person = who => label(who === 'user' ? 'user' : 'customer');
    if (conversation.messageCount === 1) {
        return label('created_by', { person: person(conversation.createdBy) }) + ' ' + full(conversation.createdAt);
    }
    return label('last_reply_by', { person: conversation.lastReplyBy ? person(conversation.lastReplyBy) : '' }) + ' ' + full(conversation.lastReplyAt || conversation.createdAt);
}

/** The day of a date in the user's time zone ("2026-12-12"). */
export function dayKey(date) {
    return new Intl.DateTimeFormat('en-CA', { timeZone: appConfig().timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(Date.parse(date)));
}

/** A day for a heading (App\Misc\Helper::dayName()): Today, Yesterday, or "Monday, October 5" (with the year when it's another year). */
export function dayName(date) {
    const config = appConfig();
    const day = dayKey(date);
    if (day === dayKey(new Date().toISOString())) {
        return label('today');
    }
    if (day === dayKey(new Date(Date.now() - 86400000).toISOString())) {
        return label('yesterday');
    }
    const sameYear = day.slice(0, 4) === dayKey(new Date().toISOString()).slice(0, 4);
    const name = new Intl.DateTimeFormat(config.locale, {
        timeZone: config.timezone, weekday: 'long', month: 'long', day: 'numeric', year: sameYear ? undefined : 'numeric',
    }).format(new Date(Date.parse(date)));
    return name.charAt(0).toLocaleUpperCase(config.locale) + name.slice(1);
}
