import { tracked } from '@glimmer/tracking';

/** Slower than this, in km/h, counts as standing still: GPS drifts while parked. */
const MOVING_FROM = 1;

const COMPASS = ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'];

const MINUTE = 60;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

/** A finite number, or null. `null` and '' are not zero here: an unknown speed is not a stop. */
function numberOf(value) {
    const number = value === null || value === undefined || value === '' ? NaN : Number(value);
    return Number.isFinite(number) ? number : null;
}

function timeOf(value) {
    const time = value instanceof Date ? value.getTime() : typeof value === 'number' ? value : Date.parse(value ?? '');
    return Number.isFinite(time) ? time : null;
}

/**
 * What a driver or vehicle last reported: kept beside the record, not on it, so a position
 * arriving every few seconds never makes the record look edited, and a reload of the record
 * never loses it.
 */
class LiveReading {
    @tracked speed = null;
    @tracked heading = null;
    /** When it last reported, in ms. */
    @tracked at = null;
    /** Since when it has stood still, in ms: known only once it was seen to stop. */
    @tracked stoppedAt = null;
    /** The order under way: `{ id, reference }`. */
    @tracked order = null;

    get isStopped() {
        return this.speed !== null && this.speed < MOVING_FROM;
    }
}

const readings = new Map();

/** The reading of a record, or of a record's id. Made empty when there is none yet. */
export function readingOf(recordOrId) {
    const id = typeof recordOrId === 'string' ? recordOrId : recordOrId?.id;
    let reading = readings.get(id);
    if (!reading) {
        reading = new LiveReading();
        if (id) {
            readings.set(id, reading);
        }
    }

    return reading;
}

/**
 * A position came in on the record's channel.
 *
 * @param {Object|String} recordOrId
 * @param {{speed: *, heading: *, at: (Date|String|Number)}} update `at` defaults to now
 */
export function recordReading(recordOrId, { speed, heading, at } = {}) {
    const reading = readingOf(recordOrId);
    const time = timeOf(at) ?? Date.now();
    if (reading.at !== null && time < reading.at) {
        return reading;
    }

    const wasMoving = reading.speed !== null && !reading.isStopped;
    reading.speed = speedOf(speed);
    reading.heading = headingOf(heading) ?? reading.heading;
    reading.at = time;
    if (!reading.isStopped) {
        reading.stoppedAt = null;
    } else if (wasMoving) {
        reading.stoppedAt = time;
    }

    return reading;
}

/**
 * What the server knew when the map loaded the record. A live update is newer, so it stands
 * unless this one is.
 */
export function seedReading(recordOrId, { speed, heading, at, order } = {}) {
    const reading = readingOf(recordOrId);
    const time = timeOf(at);
    if (reading.at === null || (time !== null && time > reading.at)) {
        reading.speed = speedOf(speed);
        reading.heading = headingOf(heading);
        reading.at = time;
        reading.stoppedAt = null;
    }
    reading.order = order?.reference ? order : null;

    return reading;
}

/**
 * What the server knew of each driver or vehicle when it answered, for their cards.
 *
 * @param {String} name `drivers` or `vehicles`
 * @param {Object[]} records Their index resources, as plain data
 */
export function seedReadings(name, records) {
    if (!Array.isArray(records)) return;

    for (const record of records) {
        // The server answers 0 for what was never reported; both at 0 means no reading, not a stop.
        const motion = record.speed || record.heading ? { speed: record.speed, heading: record.heading } : {};
        if (name === 'drivers') {
            seedReading(record.uuid ?? record.id, {
                ...motion,
                at: record.last_position_at,
                order: { id: record.current_job_uuid, reference: record.current_order_reference },
            });
        } else if (name === 'vehicles' && record.meta?._index_resource) {
            seedReading(record.uuid ?? record.id, {
                ...motion,
                at: record.meta.position_at,
                order: { id: record.meta.current_order_id, reference: record.meta.current_order_reference },
            });
        }
    }
}

/** A phone that does not know its speed sends -1. */
function speedOf(value) {
    const speed = numberOf(value);
    return speed === null || speed < 0 ? null : speed;
}

function headingOf(value) {
    const heading = numberOf(value);
    return heading === null || heading < 0 ? null : heading % 360;
}

/** 47 → "NE", or null when the heading is unknown. */
export function compassPoint(heading) {
    const degrees = headingOf(heading);
    return degrees === null ? null : COMPASS[Math.round(degrees / 45) % 8];
}

export function speedLabel(speed) {
    const value = numberOf(speed);
    return value === null ? null : `${Math.round(value)} km/h`;
}

/**
 * How long ago or for how long, in the largest whole unit: `{ key, count }` for the
 * `live-map.card.*` translations, or null when the time is unknown.
 */
export function elapsed(since, now = Date.now()) {
    const time = timeOf(since);
    if (time === null) {
        return null;
    }

    const seconds = Math.max(0, Math.floor((now - time) / 1000));
    if (seconds < 5) return { key: 'now', count: 0 };
    if (seconds < MINUTE) return { key: 'seconds', count: seconds };
    if (seconds < HOUR) return { key: 'minutes', count: Math.floor(seconds / MINUTE) };
    if (seconds < DAY) return { key: 'hours', count: Math.floor(seconds / HOUR) };
    return { key: 'days', count: Math.floor(seconds / DAY) };
}
