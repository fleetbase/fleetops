import { clock } from './order-dispatch';

const STATUS_WORDS = { draft: 'Draft', published: 'Published', active: 'Published', in_progress: 'Under way' };

export const statusWord = (status) => STATUS_WORDS[status] ?? 'Manifest';

/** `45 min`, `3 h 5 min`, `6 days`. */
export function spanLine(seconds) {
    const minutes = Math.max(1, Math.round(seconds / 60));
    if (minutes >= 2880) {
        return `${Math.round(minutes / 1440)} days`;
    }
    return minutes >= 90 ? `${Math.floor(minutes / 60)} h ${minutes % 60} min` : `${minutes} min`;
}

export const distanceLine = (metres) => `${(metres / 1000).toFixed(1)} km`;
const added = (value, line) => (value < 0 ? `−${line(-value)}` : `+${line(value)}`);

/** One manifest of the day, as `manifests/best-fit` answers it. */
export function candidateRow(candidate) {
    const count = candidate.stop_count;
    return {
        id: candidate.manifest_id,
        driver: candidate.driver_name ?? 'No driver',
        name: [candidate.driver_name, candidate.number].filter(Boolean).join(' · '),
        line: [statusWord(candidate.status), `${count} ${count === 1 ? 'stop' : 'stops'}`, candidate.vehicle_name].filter(Boolean).join(' · '),
        short: added(candidate.added_distance_m, distanceLine),
        isDraft: candidate.status === 'draft',
    };
}

/**
 * The manifest with the order's stops at one place in it.
 *
 * @param {Object} fit as `orders/{id}/manifest-fit/{manifest}` answers
 * @param {Number} position
 */
export function fitView(fit, position) {
    const run = fit.runs[position];
    const lateBy = (stop, at) => (stop.closes && at ? Math.max(0, (new Date(at) - new Date(stop.closes)) / 1000) : 0);
    const stops = fit.stops.map((stop, index) => {
        const late = lateBy(stop, run.arrives[index]);
        const time = clock(run.arrives[index]);
        const before = clock(fit.arrives[index]);
        return {
            key: stop.id,
            name: stop.name,
            location: stop.location,
            isLocked: stop.locked,
            isPickup: stop.role === 'pickup',
            time,
            was: before === time ? null : before,
            lateBy: late,
            wasLateBy: lateBy(stop, fit.arrives[index]),
        };
    });
    const own = fit.own.map((stop, index) => ({
        key: stop.id,
        name: stop.name,
        location: stop.location,
        isOwn: true,
        isPickup: stop.role === 'pickup',
        time: clock(run.own_arrives[index]),
        was: null,
        lateBy: lateBy(stop, run.own_arrives[index]),
        wasLateBy: 0,
    }));
    const rows = [...stops.slice(0, position), ...own, ...stops.slice(position)].map((row, index) => ({
        ...row,
        label: String(fit.passed + index + 1),
        lateLine: row.lateBy >= 60 ? `${spanLine(row.lateBy)} late` : null,
        mark: row.lateBy >= 60 ? 'late' : row.isPickup ? 'pickup' : 'ahead',
    }));
    const isLater = (row) => row.lateBy - row.wasLateBy >= 60;
    const late = rows.filter(({ lateBy: by }) => by >= 60);
    const [firstOwn] = own;

    return {
        position,
        rows,
        before: rows.slice(0, position),
        own: rows.slice(position, position + own.length),
        after: rows.slice(position + own.length),
        facts: [
            { label: 'Extra distance', value: added(run.added_distance_m, distanceLine) },
            { label: 'Extra time', value: added(run.added_total_s, spanLine) },
            { label: 'Late stops', value: fit.runs[position].own_arrives.some(Boolean) ? (late.length ? String(late.length) : 'None') : '–', isLate: late.length > 0 },
        ],
        detour: `${added(run.added_distance_m, distanceLine)} · ${added(run.added_total_s, spanLine)}`,
        warning: lateWarning(rows.filter(isLater)),
        isTimed: Boolean(firstOwn?.time),
        isBest: position === fit.position,
        isLast: position === fit.stops.length,
        numbers: own.map((_stop, index) => fit.passed + position + index + 1),
    };
}

/** `Holland Village would be 16 min late, Alexandra 1 min.`: only what this order would cause. */
function lateWarning(rows) {
    if (!rows.length) {
        return null;
    }
    const [first, ...others] = rows;
    const lead = `${first.name} would be ${spanLine(first.lateBy)} late`;
    const rest = others.slice(0, 2).map((row) => `${row.name} ${spanLine(row.lateBy)}`);
    const more = others.length - rest.length;
    return { lead, rest: [...rest, more > 0 ? `${more} more` : null].filter(Boolean).join(', ') };
}

/** A place the stops may have: the nearest one that is allowed. */
export function allowedPosition(fit, position) {
    const first = fit.runs.find(({ allowed }) => allowed)?.position ?? fit.runs.length - 1;
    return Math.min(Math.max(position, first), fit.runs.length - 1);
}

/** `stop 3`, `stops 3 and 4`, `stops 3 to 6`. */
export function stopWords(numbers) {
    if (numbers.length < 2) {
        return `stop ${numbers[0] ?? ''}`.trim();
    }
    return numbers.length === 2 ? `stops ${numbers[0]} and ${numbers[1]}` : `stops ${numbers[0]} to ${numbers.at(-1)}`;
}

/** `Today`, `Tomorrow`, or `Tue 23 Dec`. */
export function dayWord(date, now = new Date()) {
    if (!date) {
        return null;
    }
    const day = new Date(`${date}T00:00:00`);
    const days = Math.round((day - new Date(now.getFullYear(), now.getMonth(), now.getDate())) / 86400000);
    return { 0: 'Today', 1: 'Tomorrow', '-1': 'Yesterday' }[days] ?? day.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' });
}

/** A day `offset` days from now, as `Y-m-d`. */
export function dayFrom(offset, now = new Date()) {
    const day = new Date(now.getFullYear(), now.getMonth(), now.getDate() + offset);
    return [day.getFullYear(), String(day.getMonth() + 1).padStart(2, '0'), String(day.getDate()).padStart(2, '0')].join('-');
}
