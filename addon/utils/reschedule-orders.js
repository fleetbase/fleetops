import { format as formatDate } from 'date-fns';

/**
 * Moving orders to another day (and time), before an import and after: Orchestrator's pool,
 * the orders table's bulk actions and the import sheet's rows.
 *
 * A choice is `{ day: 'Y-m-d', time: 'HH:mm' | null }`: the day every order moves to, and the
 * time it is scheduled at there, or none to keep each order's own time of day. An order's time
 * window moves with it, by as much as its scheduled time moved, so it keeps its length and its
 * place around the scheduled time.
 */

function dateOf(value) {
    if (value === null || value === undefined || value === '') return null;
    const date = value instanceof Date ? value : new Date(value);
    return Number.isNaN(date.getTime()) ? null : date;
}

/** A Y-m-d day and HH:mm clock as a local moment. */
function at(day, clock = '00:00') {
    return dateOf(`${day}T${clock}:00`);
}

/**
 * Where an order lands: its new `scheduled_at` and, when it has a time window, the window
 * moved by as much (ISO strings). An order with no time keeps none of its own: it is
 * scheduled at the start of the day unless the choice sets a time.
 *
 * @returns {{ scheduled_at: String, time_window_start: String|null, time_window_end: String|null, movesWindow: Boolean }|null}
 */
export function rescheduledTimes(order, { day, time = null } = {}) {
    if (!day) return null;
    const scheduled = dateOf(order?.scheduled_at);
    const windowStart = dateOf(order?.time_window_start);
    const windowEnd = dateOf(order?.time_window_end);
    const anchor = scheduled ?? windowStart ?? windowEnd;
    const clock = time || (anchor ? formatDate(anchor, 'HH:mm') : null);
    const next = at(day, clock ?? '00:00');
    if (!next) return null;
    const shift = anchor ? next.getTime() - anchor.getTime() : 0;
    const moved = (date) => (date ? new Date(date.getTime() + shift).toISOString() : null);
    return {
        scheduled_at: next.toISOString(),
        time_window_start: moved(windowStart),
        time_window_end: moved(windowEnd),
        movesWindow: Boolean((windowStart || windowEnd) && shift),
    };
}

/**
 * Reschedule saved orders: each one's `scheduled_at` through the scheduler's endpoint (which
 * also takes a planned order off its route for the old day), then its time window through the
 * order's own update when it has one. A few at a time; one that fails leaves the others be.
 *
 * @param {Service} fetch
 * @param {Array} orders - Orders (records or plain) with an id or public_id, scheduled_at and time window
 * @param {Object} choice - `{ day, time }`
 * @returns {Promise<{ done: Array, failed: Array<{ order, error }> }>}
 */
export async function rescheduleOrders(fetch, orders = [], choice = {}) {
    const done = [];
    const failed = [];
    const queue = [...orders];
    const worker = async () => {
        while (queue.length) {
            const order = queue.shift();
            const id = order?.public_id ?? order?.id;
            const next = rescheduledTimes(order, choice);
            if (!id || !next) continue;
            try {
                await fetch.patch('orders/schedule', { order: id, scheduled_at: next.scheduled_at });
                if (next.movesWindow) {
                    await fetch.put(`orders/${id}`, { order: { time_window_start: next.time_window_start, time_window_end: next.time_window_end } });
                }
                done.push({ order, ...next });
            } catch (error) {
                failed.push({ order, error });
            }
        }
    };
    await Promise.all(Array.from({ length: Math.min(4, queue.length) }, worker));
    return { done, failed };
}

/**
 * A spreadsheet's date or time cell moved to another day: the day replaced, its time of day
 * kept (or set to `time`). A cell with a time only ("09:00") keeps it, as it already means
 * the order's day; an empty cell takes the day (and time).
 */
export function rescheduleCell(value, { day, time = null } = {}, { isWindow = false } = {}) {
    const text = String(value ?? '').trim();
    if (!text) {
        return isWindow ? text : time ? `${day} ${time}` : day;
    }
    if (/^\d{1,2}:\d{2}(:\d{2})?(\s*[ap]m)?$/i.test(text)) {
        return text;
    }
    const iso = text.match(/^\d{4}-\d{2}-\d{2}(?:[T\s](\d{1,2}:\d{2})(?::\d{2})?)?/);
    const parsed = iso ? null : dateOf(text);
    const clock = iso ? iso[1] : parsed && (parsed.getHours() || parsed.getMinutes()) ? formatDate(parsed, 'HH:mm') : null;
    if (isWindow) {
        return clock ? `${day} ${clock}` : day;
    }
    const next = time || clock;
    return next ? `${day} ${next}` : day;
}

/**
 * An import row moved to another day: its scheduled date, and its time window cells that
 * carry a date. With a new `time`, a window with a date moves by as much as the order did.
 */
export function rescheduleRow(row, choice) {
    const out = { ...row };
    out.scheduled_at = rescheduleCell(row.scheduled_at, choice);
    // With a new time, the windows move by as much as the order's own time did.
    const clockBefore = String(row.scheduled_at ?? '').match(/(?:^|[T\s])(\d{1,2}:\d{2})/)?.[1];
    const shiftMs = choice.time && clockBefore ? at(choice.day, choice.time) - at(choice.day, clockBefore.padStart(5, '0')) : 0;
    for (const field of ['time_window_start', 'time_window_end']) {
        const raw = String(row[field] ?? '').trim();
        if (!raw) continue;
        const timeOnly = /^\d{1,2}:\d{2}(:\d{2})?$/.test(raw);
        const moved = rescheduleCell(raw, choice, { isWindow: true });
        const date = shiftMs ? (timeOnly ? at(choice.day, raw.match(/^(\d{1,2}:\d{2})/)[1].padStart(5, '0')) : dateOf(String(moved).replace(' ', 'T'))) : null;
        out[field] = date ? formatDate(new Date(date.getTime() + shiftMs), timeOnly ? 'HH:mm' : 'yyyy-MM-dd HH:mm') : moved;
    }
    return out;
}

/** Today and the next days, Y-m-d, for quick picks. */
export function dayFrom(offset = 0, from = new Date()) {
    const date = new Date(from);
    date.setDate(date.getDate() + offset);
    return formatDate(date, 'yyyy-MM-dd');
}
