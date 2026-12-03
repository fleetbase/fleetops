/**
 * Vehicle papers: the words, glyphs and dates shared by the vehicle's Papers tab,
 * Settings › Vehicle papers and Maintenance › Papers.
 *
 * A paper's status is `valid`, `expiring`, `expired` or `no_expiry`; a needed kind with
 * no paper is `missing`; a kind a vehicle doesn't need is `not_needed`; a renewed paper
 * kept as history is `replaced`. Each pairs a colour with a glyph and a word, so no
 * status is told by colour alone.
 */

/** Endpoints, relative to the console's `int/v1` namespace (see server/src/routes.php). */
export const PAPERS_ENDPOINTS = {
    settings: 'fleet-ops/settings/vehicle-papers-settings',
    overview: 'fleet-ops/vehicle-documents/overview',
    count: 'fleet-ops/vehicle-documents/count',
    vehicle: (vehicleId) => `vehicles/${vehicleId}/documents`,
    paper: (vehicleId, paperId) => `vehicles/${vehicleId}/documents/${paperId}`,
};

export const STATUS_GLYPHS = {
    valid: 'check',
    expiring: 'clock',
    expired: 'xmark',
    no_expiry: 'minus',
    missing: 'circle-minus',
    not_needed: 'minus',
    replaced: 'rotate-left',
};

/** Worst first: what the fleet page and the panel's primary action are ordered by. */
export const STATUS_RANK = { expired: 0, missing: 1, expiring: 2, valid: 3, no_expiry: 4, not_needed: 5 };

export const FILTERS = ['all', 'attention', 'ending', 'ended', 'missing'];

export const ACCEPTED_FILE_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/heic'];

export const MAX_FILE_BYTES = 12 * 1024 * 1024;

/** The translation key for a status word: Valid, Ends soon, Ended, Missing, No end date, Not needed, Replaced. */
export function statusKey(status) {
    return `vehicle-documents.status-${status ?? 'no_expiry'}`;
}

/** A `YYYY-MM-DD` (or ISO) date as a local calendar date, so no time zone moves it a day. */
export function toDate(value) {
    if (!value) {
        return null;
    }
    if (value instanceof Date) {
        return value;
    }
    const match = String(value).match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (match) {
        return new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
    }
    const parsed = new Date(value);
    return isNaN(parsed.getTime()) ? null : parsed;
}

/** "14 Dec 2026"; "14 Dec" when `withYear` is false. */
export function formatPaperDate(value, locale = 'en-GB', withYear = true) {
    const date = toDate(value);
    if (!date) {
        return '';
    }
    const options = withYear ? { day: 'numeric', month: 'short', year: 'numeric' } : { day: 'numeric', month: 'short' };
    try {
        return new Intl.DateTimeFormat(locale, options).format(date);
    } catch (error) {
        return new Intl.DateTimeFormat('en-GB', options).format(date);
    }
}

/** The day dates are written in: British order for English, the console's own otherwise. */
export function dateLocale(intl) {
    const locale = (intl?.primaryLocale ?? 'en-us').toLowerCase();
    return locale.startsWith('en') ? 'en-GB' : locale;
}

/** Whole days from today to `value`; negative once it has passed. */
export function daysUntil(value) {
    const date = toDate(value);
    if (!date) {
        return null;
    }
    const today = new Date();
    const start = new Date(today.getFullYear(), today.getMonth(), today.getDate());
    return Math.round((date.getTime() - start.getTime()) / 86400000);
}

/** `<input type="date">` wants `YYYY-MM-DD`. */
export function toInputDate(value) {
    const date = toDate(value);
    if (!date) {
        return '';
    }
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** A blank kind, as a new row in the kinds table. */
export function blankKind() {
    return { id: null, name: '', number_label: '', ends: true, warn_days: 30, needed_by: 'all', vehicle_types: [], driver_carries: true };
}

/** A kind copied so the drawer can change it without touching the table until Save. */
export function copyKind(kind = {}) {
    return {
        ...blankKind(),
        ...kind,
        number_label: kind.number_label ?? '',
        vehicle_types: [...(kind.vehicle_types ?? [])],
    };
}

/** Only the keys the server keeps for a kind. */
export function serializeKind(kind) {
    const numberLabel = (kind.number_label ?? '').trim();
    const neededBy = ['all', 'types', 'none'].includes(kind.needed_by) ? kind.needed_by : 'all';
    const serialized = {
        name: (kind.name ?? '').trim(),
        number_label: numberLabel === '' ? null : numberLabel,
        ends: kind.ends !== false,
        warn_days: Math.min(365, Math.max(1, parseInt(kind.warn_days, 10) || 30)),
        needed_by: neededBy,
        vehicle_types: neededBy === 'types' ? [...(kind.vehicle_types ?? [])] : [],
        driver_carries: kind.driver_carries !== false,
    };
    if (kind.id) {
        serialized.id = kind.id;
    }
    return serialized;
}

/** The default notify block: on, to the organisation's admins, with email and the Monday summary. */
export function defaultNotify(notify = {}) {
    return {
        enabled: notify.enabled ?? true,
        roles: [...(notify.roles ?? [])],
        people: [...(notify.people ?? [])],
        email: notify.email ?? true,
        weekly_summary: notify.weekly_summary ?? true,
    };
}
