/**
 * Driver pay plans: money in minor units, the empty rule, and the plain-words sentences the
 * console shows for a rule (the drawer on Settings › Driver pay, the bonus rows, overrides).
 * Every amount is an integer in the currency's minor unit (cents, pence), like the API.
 */

export const BASE_TYPES = ['fee_share', 'fixed', 'hourly', 'none'];
export const EXTRA_KEYS = ['per_km', 'per_waypoint', 'per_item', 'attempt', 'waiting', 'tips'];

/** How many decimals the currency has (2 for GBP, 0 for JPY). */
export function minorDigits(currency) {
    try {
        return new Intl.NumberFormat('en', { style: 'currency', currency: currency || 'USD' }).resolvedOptions().maximumFractionDigits;
    } catch (error) {
        return 2;
    }
}

/** "£6.00" from 600. Empty string for no amount. */
export function formatMoney(minor, currency = 'USD') {
    if (minor === null || minor === undefined || minor === '' || isNaN(Number(minor))) {
        return '';
    }
    const code = currency || 'USD';
    const digits = minorDigits(code);
    const value = Number(minor) / Math.pow(10, digits);
    try {
        return new Intl.NumberFormat(undefined, { style: 'currency', currency: code, minimumFractionDigits: digits, maximumFractionDigits: digits }).format(value);
    } catch (error) {
        return `${value.toFixed(digits)} ${code}`;
    }
}

/** "+£5.00" / "−£5.00" for an adjustment. */
export function formatSignedMoney(minor, currency = 'USD') {
    const amount = Number(minor) || 0;
    return `${amount < 0 ? '−' : '+'}${formatMoney(Math.abs(amount), currency)}`;
}

export function emptyRule() {
    return {
        base: { type: 'fee_share', amount: 0, percent: 25, fee_basis: 'delivery_fee', hourly_basis: 'on_job' },
        extras: {
            per_km: { on: false, amount: 0 },
            per_waypoint: { on: false, amount: 0 },
            per_item: { on: false, amount: 0 },
            attempt: { on: false, amount: 0 },
            waiting: { on: false, amount_per_min: 0, free_minutes: 10 },
            tips: { on: true },
        },
        limits: { min: 0, max: null },
        bonuses: [],
    };
}

/** A full rule from whatever the server sent: missing pieces take the empty rule's values. */
export function normaliseRule(rule = {}) {
    const empty = emptyRule();
    const source = rule ?? {};
    const extras = {};
    for (const key of EXTRA_KEYS) {
        extras[key] = { ...empty.extras[key], ...(source.extras?.[key] ?? {}) };
    }
    return {
        base: { ...empty.base, ...(source.base ?? {}) },
        extras,
        limits: { ...empty.limits, ...(source.limits ?? {}) },
        bonuses: Array.isArray(source.bonuses) ? source.bonuses.map((bonus) => ({ ...bonus })) : [],
    };
}

/** A copy that can be changed without touching the original. */
export function cloneRule(rule) {
    return JSON.parse(JSON.stringify(normaliseRule(rule)));
}

/** Read "base.percent" or "extras.per_km.amount" from a rule. */
export function getPath(object, path) {
    return String(path)
        .split('.')
        .reduce((value, key) => (value === null || value === undefined ? undefined : value[key]), object);
}

/** A copy of the object with "a.b.c" set to value (every level along the way copied). */
export function setPath(object, path, value) {
    const [key, ...rest] = String(path).split('.');
    const copy = Array.isArray(object) ? [...object] : { ...(object ?? {}) };
    copy[key] = rest.length ? setPath(copy[key], rest.join('.'), value) : value;
    return copy;
}

/** Merge a partial rule (an override) over a full one. */
export function mergeRule(rule, override) {
    if (!override || typeof override !== 'object') {
        return rule;
    }
    const merge = (target, source) => {
        const out = Array.isArray(target) ? [...target] : { ...(target ?? {}) };
        for (const key of Object.keys(source)) {
            const value = source[key];
            out[key] = value && typeof value === 'object' && !Array.isArray(value) ? merge(out[key], value) : value;
        }
        return out;
    };
    return merge(rule, override);
}

/** Every leaf of a partial rule as [path, value]: "base.percent" → 30. */
export function leaves(object, prefix = '') {
    if (!object || typeof object !== 'object' || Array.isArray(object)) {
        return prefix ? [[prefix, object]] : [];
    }
    return Object.keys(object).flatMap((key) => leaves(object[key], prefix ? `${prefix}.${key}` : key));
}

/** "Mon–Sun", "Mon, Wed, Fri" for ISO weekdays 1–7. */
export function formatDays(days, intl) {
    const list = (Array.isArray(days) ? days : []).map(Number).sort();
    if (list.length === 0 || list.length === 7) {
        return intl.t('driver-pay.days-every');
    }
    const name = (day) => intl.t(`driver-pay.day-short-${day}`);
    const isRun = list.every((day, index) => index === 0 || day === list[index - 1] + 1);
    if (isRun && list.length > 2) {
        return `${name(list[0])}–${name(list[list.length - 1])}`;
    }
    return list.map(name).join(', ');
}

/** The sentence under a bonus: "+£1.50 a job finished between 20:00 and 23:59, Mon–Sun." */
export function describeBonus(bonus, currency, intl) {
    const amount = formatMoney(bonus.amount ?? 0, currency);
    if (bonus.type === 'weekly_target') {
        return intl.t('driver-pay.bonus-weekly-sentence', { amount, jobs: bonus.jobs ?? 0 });
    }
    return intl.t('driver-pay.bonus-window-sentence', { amount, from: bonus.from ?? '', to: bonus.to ?? '', days: formatDays(bonus.days, intl) });
}

/** The short form for the drawer: "+£1.50 a job 20:00–23:59" / "+£40 for 60 jobs a week". */
export function describeBonusShort(bonus, currency, intl) {
    const amount = formatMoney(bonus.amount ?? 0, currency);
    if (bonus.type === 'weekly_target') {
        return intl.t('driver-pay.bonus-weekly-short', { amount, jobs: bonus.jobs ?? 0 });
    }
    return intl.t('driver-pay.bonus-window-short', { amount, from: bonus.from ?? '', to: bonus.to ?? '' });
}

/** What the base pays, in words: "25% of the delivery fee (before tax)". */
export function describeBase(rule, currency, intl) {
    const base = normaliseRule(rule).base;
    switch (base.type) {
        case 'fixed':
            return intl.t('driver-pay.base-fixed-sentence', { amount: formatMoney(base.amount, currency) });
        case 'hourly':
            return intl.t(base.hourly_basis === 'shift' ? 'driver-pay.base-hourly-shift-sentence' : 'driver-pay.base-hourly-job-sentence', { amount: formatMoney(base.amount, currency) });
        case 'none':
            return intl.t('driver-pay.base-none-sentence');
        default:
            return intl.t('driver-pay.base-share-sentence', { percent: base.percent ?? 0, basis: intl.t(`driver-pay.fee-basis-${base.fee_basis ?? 'delivery_fee'}`) });
    }
}

/** The extras that are on, as chips: "£0.30 / km", "Tips in full". */
export function describeExtras(rule, currency, intl) {
    const extras = normaliseRule(rule).extras;
    const chips = [];
    for (const key of EXTRA_KEYS) {
        const extra = extras[key];
        if (!extra?.on) {
            continue;
        }
        if (key === 'tips') {
            chips.push(intl.t('driver-pay.chip-tips'));
        } else if (key === 'waiting') {
            chips.push(intl.t('driver-pay.chip-waiting', { amount: formatMoney(extra.amount_per_min ?? 0, currency), minutes: extra.free_minutes ?? 0 }));
        } else {
            chips.push(intl.t(`driver-pay.chip-${key}`, { amount: formatMoney(extra.amount ?? 0, currency) }));
        }
    }
    return chips;
}

/** "At least £6.00 a job · no maximum". */
export function describeLimits(rule, currency, intl) {
    const limits = normaliseRule(rule).limits;
    const min = Number(limits.min) > 0 ? intl.t('driver-pay.limit-min', { amount: formatMoney(limits.min, currency) }) : intl.t('driver-pay.limit-no-min');
    const max = Number(limits.max) > 0 ? intl.t('driver-pay.limit-max', { amount: formatMoney(limits.max, currency) }) : intl.t('driver-pay.limit-no-max');
    return `${min} · ${max}`;
}
