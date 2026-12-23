/**
 * When a route that is still being drawn up gets to its stops: from the routing engine's legs,
 * the time it leaves, how long each stop takes and the stops' time windows.
 */

/** A window that closes less than this many minutes after the arrival is tight. */
export const TIGHT_MINUTES = 10;

const numberOf = (value) => {
    const number = Number(typeof value === 'object' && value !== null ? value.value : value);
    return Number.isFinite(number) ? number : null;
};

/**
 * A route's distance and time in km and minutes, whichever engine made it: Valhalla reports
 * kilometres, the others metres.
 */
export function routeTotals(route) {
    const summary = route?.summary;
    const distance = numberOf(summary?.totalDistance);
    const seconds = numberOf(summary?.totalTime);
    if (!distance && !seconds) {
        return null;
    }
    return { km: (distance ?? 0) / (route.engine === 'valhalla' ? 1 : 1000), minutes: (seconds ?? 0) / 60 };
}

/**
 * Each leg's distance and time, or an empty list when the engine gave none. An engine that
 * merges the legs between stops gets its route split where it passes them, by distance.
 */
export function routeLegs(route) {
    const legs = [...(route?.legs ?? [])].map((leg) => {
        if (leg?.summary && typeof leg.summary === 'object') {
            return { km: numberOf(leg.summary.length) ?? 0, minutes: (numberOf(leg.summary.time) ?? 0) / 60 };
        }
        const metres = numberOf(leg?.distance) ?? numberOf(leg?.distanceMeters) ?? 0;
        const seconds = numberOf(leg?.duration) ?? (numberOf(leg?.durationMillis) ?? 0) / 1000;
        return { km: metres / 1000, minutes: seconds / 60 };
    });
    return legs.length < (route?.waypoints?.length ?? 0) - 1 ? splitLegs(route) : legs;
}

function splitLegs(route) {
    const { coordinates = [], waypoints } = route;
    const totals = routeTotals(route);
    if (!totals || coordinates.length < 2) {
        return [];
    }

    const along = [0];
    for (let index = 1; index < coordinates.length; index++) {
        along.push(along[index - 1] + kmBetween(coordinates[index - 1], coordinates[index]));
    }
    let from = 0;
    const passes = waypoints.map((point, order) => {
        if (order === 0 || order === waypoints.length - 1) {
            return order === 0 ? 0 : along.at(-1);
        }
        let nearest = from;
        for (let index = from; index < coordinates.length; index++) {
            if (kmBetween(coordinates[index], point) < kmBetween(coordinates[nearest], point)) {
                nearest = index;
            }
        }
        from = nearest;
        return along[nearest];
    });
    return passes.slice(1).map((at, index) => {
        const share = along.at(-1) ? (at - passes[index]) / along.at(-1) : 0;
        return { km: totals.km * share, minutes: totals.minutes * share };
    });
}

const dateOf = (value) => {
    const date = value ? new Date(value) : null;
    return date && !Number.isNaN(date.getTime()) ? date : null;
};
const plus = (date, minutes) => new Date(date.getTime() + minutes * 60000);

/**
 * @param {Object[]} stops with `time_window_start`, `time_window_end` and `service_time` (seconds)
 * @param {Array<{ km: Number, minutes: Number }>} legs between them, one fewer than the stops
 * @param {Date} start when the first stop is reached, or its window opens if that is later
 * @returns {Array<{ arrives: Date, leaves: Date, spare: Number|null, state: String }>|null} null when
 *     the legs do not match the stops. `state`: `late`, `tight`, `ok` or `free` (no window)
 */
export function planStops(stops, legs, start) {
    if (!stops.length || legs.length < stops.length - 1 || !dateOf(start)) {
        return null;
    }

    let at = dateOf(start);
    return stops.map((stop, index) => {
        if (index > 0) {
            at = plus(at, legs[index - 1].minutes);
        }
        const opens = dateOf(stop?.time_window_start);
        const closes = dateOf(stop?.time_window_end);
        const arrives = index === 0 && opens && opens > at ? opens : at;
        const begins = opens && opens > arrives ? opens : arrives;
        const leaves = plus(begins, (Number(stop?.service_time) || 0) / 60);
        at = leaves;

        const spare = closes ? Math.round((closes.getTime() - arrives.getTime()) / 60000) : null;
        const state = spare === null ? (opens ? 'ok' : 'free') : spare < 0 ? 'late' : spare < TIGHT_MINUTES ? 'tight' : 'ok';
        return { arrives, leaves, spare, state };
    });
}

const RADIUS_KM = 6371;
const radians = (degrees) => (degrees * Math.PI) / 180;

/** Kilometres between two `[lat, lng]` points in a straight line. */
export function kmBetween([lat1, lng1], [lat2, lng2]) {
    const a = Math.sin(radians(lat2 - lat1) / 2) ** 2 + Math.cos(radians(lat1)) * Math.cos(radians(lat2)) * Math.sin(radians(lng2 - lng1) / 2) ** 2;
    return 2 * RADIUS_KM * Math.asin(Math.min(1, Math.sqrt(a)));
}

/** How far from the drawn line a driver can be and still be on it. */
const ON_ROUTE_KM = 0.3;

/**
 * The part of a drawn route already behind the driver: up to the last stop done, and on to the
 * driver where that is on the line. `done` are the stops done, in the order they were driven.
 */
export function drivenPart(coordinates, done, driver = null) {
    let reached = 0;
    const nearestAhead = (point) => {
        let best = null;
        let least = Infinity;
        for (let index = reached; index < coordinates.length; index++) {
            const distance = kmBetween(coordinates[index], point);
            // The first time the line passes, not a later one a few metres nearer.
            if (distance < least - 0.01) {
                least = distance;
                best = index;
            }
        }
        return { index: best ?? reached, distance: least };
    };
    done.forEach((point) => (reached = nearestAhead(point).index));
    if (done.length && driver) {
        const at = nearestAhead(driver);
        reached = at.distance <= ON_ROUTE_KM ? at.index : reached;
    }
    return reached > 0 ? coordinates.slice(0, reached + 1) : [];
}

/**
 * Where in a route a new point adds the least distance (in straight lines), as the index it
 * takes. Never first: the route starts where it starts.
 */
export function bestInsertIndex(points, point) {
    if (points.length < 2) {
        return points.length;
    }
    let best = points.length;
    let least = kmBetween(points.at(-1), point);
    for (let index = 1; index < points.length; index++) {
        const extra = kmBetween(points[index - 1], point) + kmBetween(point, points[index]) - kmBetween(points[index - 1], points[index]);
        if (extra < least) {
            least = extra;
            best = index;
        }
    }
    return best;
}

/** A typed time ("10:30") on `day`; null for an empty one. */
export function timeOnDay(time, day) {
    const match = /^(\d{1,2}):(\d{2})/.exec(time ?? '');
    if (!match) {
        return null;
    }
    const date = new Date(dateOf(day) ?? new Date());
    date.setHours(Number(match[1]), Number(match[2]), 0, 0);
    return date;
}

/** The same time of day on another day. */
export function moveToDay(value, day) {
    const date = dateOf(value);
    const target = dateOf(day);
    if (!date || !target) {
        return date;
    }
    const moved = new Date(target);
    moved.setHours(date.getHours(), date.getMinutes(), 0, 0);
    return moved;
}
