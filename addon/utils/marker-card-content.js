import { format, isValid } from 'date-fns';
import { OrderDispatch, clock, kilometres } from './order-dispatch';

/** What Fleet-Ops' own markers say that are no record of their own; see utils/marker-cards. */

const joined = (parts) => parts.filter(Boolean).join(' · ') || null;

const text = (value) => String(value ?? '').trim();

/** The least a route is behind its plan before it is said, in seconds. */
const LATE_FROM_S = 60;

function nameOf(place) {
    return text(place?.name) || text(place?.street1) || text(place?.address) || text(place?.public_id);
}

/** A place's address without its name in front of it, or null when that is all there is. */
export function addressBeside(place, name = nameOf(place)) {
    const address = text(place?.address) || [place?.street1, place?.city, place?.postal_code].map(text).filter(Boolean).join(', ');
    const rest = address.toLowerCase().startsWith(name.toLowerCase()) ? address.slice(name.length).replace(/^[\s,\-–·]+/, '') : address;

    return rest || null;
}

/** The street line under a place's name. */
function streetBeside(place, name) {
    const street = text(place?.street1);
    return street && street !== name ? street : addressBeside(place, name);
}

/** "Stop 2", or "Pickup", "Drop-off" and "Return" for an order's ends. */
function roleTitle(intl, { role, stopNumber }) {
    return role === 'waypoint' ? intl.t('live-map.card.stop', { number: stopNumber ?? 1 }) : intl.t(`live-map.card.${role ?? 'dropoff'}`);
}

const pointOf = (place) => {
    const [lat, lng] = [Number(place?.latitude), Number(place?.longitude)];
    return Number.isFinite(lat) && Number.isFinite(lng) ? { lat, lng } : null;
};

/** How far the driver still drives to a stop, in metres: the tracker's legs up to it. Null when one is unknown. */
function distanceTo(place, tracker) {
    const legs = tracker?.route?.legs ?? [];
    const last = legs.findIndex(({ stop }) => stop && (stop.uuid === place.id || (stop.public_id && stop.public_id === place.public_id)));
    if (last < 0 || !tracker.driver?.location) {
        return null;
    }

    const metres = legs.slice(0, last + 1).reduce((sum, leg) => sum + Number(leg.distance_m ?? NaN), 0);
    return Number.isFinite(metres) ? metres : null;
}

/**
 * A stop of an order's route: which one it is and when it is reached, then its place, its order
 * and who it is for.
 *
 * @param {Object} routePoint From `buildRoutePointsFromPayload`
 * @param {String} label What its marker reads
 * @param {Object} [order] The order, once it exists: its tracker says when and how far
 */
export function orderStopCard(intl, routePoint, label, order = null) {
    const { place, role } = routePoint;
    const name = nameOf(place);
    const title = roleTitle(intl, routePoint);
    const dispatch = order ? new OrderDispatch(order) : null;
    const stops = dispatch?.stops ?? [];
    const stop = stops.find((candidate) => candidate.role === role && candidate.place === place && (role !== 'waypoint' || candidate.label === label)) ?? null;
    const { time, window, completed } = stop ?? {};
    const away = stop && !completed && order?.started ? distanceTo(place, dispatch.tracker) : null;
    const done = completed ? intl.t(role === 'pickup' ? 'live-map.card.picked-up' : 'live-map.card.delivered') : null;
    const badge = done ?? { Late: intl.t('live-map.card.late'), Tight: intl.t('live-map.card.tight') }[stop?.state.label] ?? (stop?.isNext ? intl.t('live-map.card.next-stop') : null);
    const customer = stop?.customer ?? order?.customer ?? null;
    const reference = order ? (order.tracking ?? order.internal_id ?? order.public_id) : null;

    return {
        resourceType: 'map-marker',
        name,
        line: done ?? (time ? intl.t('live-map.card.arrives-at', { time }) : window ? intl.t('live-map.card.planned-at', { time: window }) : streetBeside(place, name)),
        labelName: `${title} · ${name}`,
        icon: 'location-dot',
        number: label,
        identifier: title,
        badge,
        badgeTone: done ? 'ok' : ({ Late: 'bad', Tight: 'warn' }[stop?.state.label] ?? 'info'),
        live: [
            { label: intl.t('live-map.card.arrives'), value: time },
            { label: intl.t('live-map.card.away'), value: away === null ? null : `${kilometres(away)} km` },
            { label: intl.t('live-map.card.planned'), value: window },
        ],
        facts: [
            { label: intl.t('live-map.card.order'), value: reference },
            { label: intl.t('live-map.card.customer'), related: customer?.id ? customer : null, relatedType: customer ? 'customer' : null, value: customer?.name ?? order?.customer_name },
            { label: intl.t('live-map.card.address'), value: addressBeside(place, name) },
        ],
        opens: place?.id && !place.isNew ? { record: place, type: 'place' } : null,
        point: pointOf(place),
    };
}

/** The server answers 0 for a speed and a heading that were never reported, so both at 0 says nothing; a phone sends -1. */
function motionOf(position) {
    const [speed, heading] = [Number(position.speed), Number(position.heading)];
    const hasSpeed = position.speed !== null && position.speed !== undefined && speed >= 0 && (speed > 0 || heading > 0);

    return {
        speed: hasSpeed ? `${Math.round(speed * 3.6)} km/h` : null,
        heading: heading > 0 ? `${Math.round(heading % 360)}°` : null,
    };
}

/** A point a driver or vehicle was at. `index` counts from 0. */
export function positionCard(intl, position, index, total) {
    const { speed, heading } = motionOf(position);
    const date = position.created_at ? new Date(position.created_at) : null;
    const at = date && isValid(date) ? date : null;
    const altitude = Number(position.altitude);

    return {
        resourceType: 'map-marker',
        name: intl.t('live-map.card.position', { number: index + 1 }),
        line: joined([at && format(at, 'HH:mm'), speed]),
        tone: 'off',
        icon: null,
        image: { icon: 'clock-rotate-left', iconClass: 'is-past' },
        identifier: total ? intl.t('live-map.card.of', { total }) : null,
        note: at && format(at, 'd MMM, HH:mm:ss'),
        live: [
            { label: intl.t('live-map.card.speed'), value: speed },
            { label: intl.t('live-map.card.heading'), value: heading },
            { label: intl.t('live-map.card.altitude'), value: altitude ? `${Math.round(altitude)} m` : null },
        ],
        facts: [{ label: intl.t('live-map.card.location'), value: [position.latitude, position.longitude].map((value) => Number(value).toFixed(4)).join(', ') }],
        // They lie one on the other along the way: a pile of them says nothing.
        alone: true,
    };
}

/**
 * A stop of a driver's route for the day.
 *
 * @param {Object} stop      As the day's routes list it
 * @param {Object} options
 * @param {Number} options.number
 * @param {Object} options.route      Its route: `{ driver, vehicle }`
 * @param {Object} [options.details]  The same stop from the route's plan: its address, window and order
 * @param {Function} [options.onClick] Instead of the card: choosing its route
 * @param {Function} [options.openOrder] `(order)`
 */
export function routeStopCard(intl, stop, { number, route, details = null, onClick = null, openOrder = null }) {
    const name = text(stop.name) || text(details?.address);
    const late = Number(stop.late_s) >= LATE_FROM_S ? Math.round(Number(stop.late_s) / 60) : null;
    const arrived = clock(stop.actual_arrival);
    const planned = clock(stop.estimated_arrival ?? stop.eta ?? details?.eta);
    const [from, until] = [clock(details?.window_start), clock(details?.window_end)];
    const order = details?.order ?? null;
    const timing = stop.timing ? intl.t(`live-map-drawer.route-listing.timing.${stop.timing}`) : null;

    return {
        resourceType: 'map-marker',
        name,
        labelName: `${intl.t('live-map.card.stop', { number })} · ${name}`,
        line:
            joined([arrived ? intl.t('live-map.card.arrived-at', { time: arrived }) : planned && intl.t('live-map.card.planned-at', { time: planned }), timing]) ?? text(route.driver?.name),
        icon: 'location-dot',
        number,
        identifier: ['pickup', 'dropoff', 'return'].includes(stop.role) ? intl.t(`live-map.card.${stop.role}`) : intl.t('live-map.card.stop', { number }),
        badge: timing,
        badgeTone: { on_time: 'ok', delayed: 'warn', not_visited: 'bad', current: 'info' }[stop.timing],
        live: [
            { label: intl.t('live-map.card.arrived'), value: arrived },
            { label: intl.t('live-map.card.planned'), value: planned },
            { label: intl.t('live-map.card.late'), value: late ? intl.t('live-map.card.for-minutes', { count: late }) : null },
        ],
        facts: [
            { label: intl.t('live-map.card.order'), value: order?.tracking_number, open: order?.id && openOrder ? () => openOrder(order) : null },
            { label: intl.t('live-map.card.window'), value: from || until ? `${from ?? '…'}–${until ?? '…'}` : null },
            { label: intl.t('live-map.card.address'), value: details?.address ? addressBeside(details, name) : null },
            { label: intl.t('live-map.card.driver'), value: route.driver?.name },
            { label: intl.t('live-map.card.vehicle'), value: route.vehicle?.plate_number ?? route.vehicle?.name },
        ],
        point: pointOf(stop.location),
        onClick,
    };
}

/** A route's line: whose it is and how far along. A click chooses the route. */
export function routeLineCard(intl, { name, color, total, done = null, onClick = null }) {
    return {
        resourceType: 'map-marker',
        name,
        line: joined([intl.t('live-map.card.route-of', { count: total ?? 0 }), done === null ? null : intl.t('live-map.card.route-done', { count: done })]),
        color,
        tone: 'on',
        labelOnly: true,
        onClick,
    };
}

/** A place, or any point, on a map that is about nothing else: its record is open already. */
export function placeLabel(place, { name = nameOf(place), line = streetBeside(place, name) } = {}) {
    return { name, line: line === name ? null : line, icon: 'location-dot', labelOnly: true };
}
