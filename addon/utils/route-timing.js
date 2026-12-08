/**
 * Helpers for Scope › Routes (fleetbase/fleetbase#377): the day's routes (manifests) as
 * the server's `manifests/day` returns them, each with a `state` and stops that carry a
 * `timing` (ManifestTiming on the server).
 */

/** The route filters, in the order the tab shows them. */
export const ROUTE_FILTERS = ['active', 'scheduled', 'delayed', 'completed'];

/** Each state a route filter keeps: active is every route being driven, late or not. */
const FILTER_STATES = {
    active: ['in_progress', 'delayed'],
    scheduled: ['scheduled'],
    delayed: ['delayed'],
    completed: ['completed'],
};

/** Stop timings, in the order the legend lists them. */
export const STOP_TIMINGS = ['on_time', 'delayed', 'not_visited', 'current', 'upcoming'];

export function matchesFilter(route, filter) {
    const states = FILTER_STATES[filter];
    return states ? states.includes(route?.state) : true;
}

export function matchesQuery(route, query) {
    const needle = String(query ?? '')
        .trim()
        .toLowerCase();
    if (!needle) {
        return true;
    }

    return [route?.id, route?.driver?.name, route?.vehicle?.name, route?.vehicle?.plate_number].some((value) =>
        String(value ?? '')
            .toLowerCase()
            .includes(needle)
    );
}

/** How many routes each filter keeps. */
export function filterCounts(routes = []) {
    return Object.fromEntries(ROUTE_FILTERS.map((filter) => [filter, routes.filter((route) => matchesFilter(route, filter)).length]));
}

/** The stop to show as next: the one marked current, else the first not done. */
export function nextStop(route) {
    const stops = route?.stops ?? [];
    return stops.find((stop) => stop.id === route?.current_stop_id) ?? stops.find((stop) => !['completed', 'skipped'].includes(stop.status)) ?? null;
}

/** Minutes, rounded, from seconds; null for none. */
export function lateMinutes(seconds) {
    const minutes = Math.round(Number(seconds ?? 0) / 60);
    return minutes > 0 ? minutes : null;
}

/** The glyph a stop's square shows for its timing. */
export function stopGlyph(timing) {
    return { on_time: '✓', delayed: '!', not_visited: '×' }[timing] ?? '';
}
