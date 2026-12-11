import { toDate as calendarDate, dateLocale } from './vehicle-papers';

/**
 * Dates on the driver panel's Documents and Devices sections, written the way the
 * board writes them: "today, 10:07", "yesterday, 16:03", "30 Nov, 16:03", "30 Nov 2025".
 * `withTime: false` drops the time: "today", "1 Dec".
 */
function parse(value) {
    if (!value) {
        return null;
    }
    if (value instanceof Date) {
        return value;
    }
    const parsed = new Date(value);
    return isNaN(parsed.getTime()) ? calendarDate(value) : parsed;
}

function sameDay(a, b) {
    return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();
}

function format(date, locale, options) {
    try {
        return new Intl.DateTimeFormat(locale, options).format(date);
    } catch (error) {
        return new Intl.DateTimeFormat('en-GB', options).format(date);
    }
}

export default function formatWhen(value, intl, { withTime = true } = {}) {
    const date = parse(value);
    if (!date) {
        return '';
    }
    const locale = dateLocale(intl);
    const now = new Date();
    const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
    const time = format(date, locale, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });

    let day;
    if (sameDay(date, now)) {
        return withTime ? intl.t('driver-panel.today-at', { time }) : intl.t('driver-panel.today');
    } else if (sameDay(date, yesterday)) {
        return withTime ? intl.t('driver-panel.yesterday-at', { time }) : intl.t('driver-panel.yesterday');
    } else if (date.getFullYear() === now.getFullYear()) {
        day = format(date, locale, { day: 'numeric', month: 'short' });
    } else {
        return format(date, locale, { day: 'numeric', month: 'short', year: 'numeric' });
    }

    return withTime ? `${day}, ${time}` : day;
}
