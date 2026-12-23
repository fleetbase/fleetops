import { humanizeStatus } from './orders-canvas-context';

/**
 * Pills for the B2 detail sheet header (`SheetHead`). A pill is
 * `{ key, label, tone }`, tone one of ok, info, warn, critical or neutral.
 */

const QUIET_STATUSES = ['available', 'active', 'in_stock', 'operational', 'resolved', 'completed', 'closed'];
const OK_STATUSES = ['online', 'connected', 'done'];
const WARN_STATUSES = [
    'maintenance',
    'in_maintenance',
    'in_service',
    'out_of_service',
    'pending',
    'scheduled',
    'in_progress',
    'open',
    'low_stock',
    'on_hold',
    'needs_attention',
    'warning',
    'idle',
];
const CRITICAL_STATUSES = [
    'inactive',
    'retired',
    'decommissioned',
    'disposed',
    'sold',
    'stolen',
    'offline',
    'disconnected',
    'out_of_stock',
    'overdue',
    'failed',
    'critical',
    'cancelled',
    'canceled',
];

/**
 * The status pill, or null for a status that needs no attention ("active" goes unsaid).
 *
 * @param {String} status
 * @param {Object} [options]
 * @param {Array<String>} [options.quiet] Statuses that earn no pill
 * @returns {{key: String, label: String, tone: String}|null}
 */
export function statusPill(status, { quiet = QUIET_STATUSES } = {}) {
    const value = String(status ?? '')
        .trim()
        .toLowerCase()
        .replace(/[\s-]+/g, '_');
    if (!value || quiet.includes(value)) {
        return null;
    }

    let tone = 'info';
    if (OK_STATUSES.includes(value)) tone = 'ok';
    else if (WARN_STATUSES.includes(value)) tone = 'warn';
    else if (CRITICAL_STATUSES.includes(value)) tone = 'critical';

    return { key: 'status', label: humanizeStatus(value), tone };
}

const PRIORITY_TONES = { low: 'neutral', medium: 'info', normal: 'info', high: 'warn', urgent: 'critical', critical: 'critical' };

/**
 * The priority pill ("High priority"), or null without a priority.
 *
 * @param {String} priority
 * @returns {{key: String, label: String, tone: String}|null}
 */
export function priorityPill(priority) {
    const value = String(priority ?? '')
        .trim()
        .toLowerCase();
    if (!value) {
        return null;
    }

    return { key: 'priority', label: `${humanizeStatus(value)} priority`, tone: PRIORITY_TONES[value] ?? 'info' };
}

/**
 * A pill naming a related record ("Driver · Amara Chen"), or a warning one when
 * it is missing ("No driver"). Pass `missing: null` to show nothing instead.
 *
 * @param {String} key
 * @param {String} label e.g. "Driver"
 * @param {String} [name]
 * @param {Object} [options]
 * @param {String|null} [options.missing] Text when there is no name
 * @returns {{key: String, label: String, tone: String}|null}
 */
export function relationPill(key, label, name, { missing } = {}) {
    if (name) {
        return { key, label: `${label} · ${name}`, tone: 'info' };
    }

    if (missing === null) {
        return null;
    }

    return { key, label: missing ?? `No ${label.toLowerCase()}`, tone: 'warn' };
}

/**
 * Online / offline, for resources that report a connection.
 *
 * @param {Boolean} online
 * @param {String} [detail] e.g. "38 km/h", shown after "Online"
 * @returns {{key: String, label: String, tone: String}}
 */
export function onlinePill(online, detail) {
    if (!online) {
        return { key: 'online', label: 'Offline', tone: 'neutral' };
    }

    return { key: 'online', label: detail ? `● Online · ${detail}` : '● Online', tone: 'ok' };
}

/** The meta line: present parts joined with " · ". */
export function metaLine(...parts) {
    return parts
        .flat()
        .map((part) => (part === null || part === undefined ? '' : String(part).trim()))
        .filter(Boolean)
        .join(' · ');
}

/** Drops the null pills. */
export function pills(...list) {
    return list.flat().filter(Boolean);
}
