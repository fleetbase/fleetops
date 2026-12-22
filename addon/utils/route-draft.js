import EmberObject from '@ember/object';
import { A } from '@ember/array';

/** What a stop keeps while its place or its turn changes. */
const STOP_FIELDS = ['type', 'customer', 'customer_uuid', 'customer_type', 'time_window_start', 'time_window_end', 'service_time', 'notes', 'pod_method', 'pod_required'];
const pick = (record, keys) => Object.fromEntries(keys.map((key) => [key, record?.[key] ?? null]));
const idOf = (place) => place?.id ?? place?.uuid ?? null;

/** A stop of a draft. A Service Quote asked for the draft takes it with its whole place. */
export class StopDraft extends EmberObject {
    toJSON() {
        const place = this.get('place');
        return { ...stopInput(this, place, this.get('waypoint_public_id')), place: place?.serialize?.() ?? place };
    }
}

/**
 * An order's route while it is being edited: a copy, so the order stays as it is until the route
 * is saved. Stops already done are not in it; they stay where they were.
 *
 * @param {Object} order
 * @param {Array} rows its stops (`stopRows`)
 */
export default function routeDraft(order, rows) {
    const open = rows.filter(({ completed }) => !completed);
    const slot = (role) => open.find((row) => row.role === role)?.place ?? null;
    const copy = (row) =>
        StopDraft.create({
            ...pick(row.waypoint, STOP_FIELDS),
            place: row.place,
            waypoint_public_id: row.waypoint?.waypoint_public_id ?? null,
            /** Its row, for what is known of the stop as it was. */
            was: row,
        });

    return EmberObject.create({
        ...pick(order, ['customer', 'scheduled_at', 'started', 'time_window_start', 'time_window_end', 'driver_assigned']),
        payload: EmberObject.create({
            pickup: slot('pickup'),
            dropoff: slot('dropoff'),
            return: order.payload?.return ?? null,
            waypoints: A(open.filter(({ role }) => role === 'waypoint').map(copy)),
            entities: order.payload?.entities ?? [],
        }),
    });
}

const nameOf = (place, fallback) => place?.name || place?.street1 || place?.address || fallback;
const read = (record, key) => (typeof record?.get === 'function' ? record.get(key) : record?.[key]) ?? null;

/** The stops still ahead in a draft, in turn; `was`: the row each one had. */
export function draftRouteStops(draft, rows) {
    const payload = read(draft, 'payload');
    const done = rows.filter(({ role, completed }) => completed && role === 'waypoint').length;
    const end = (slot) => {
        const place = read(payload, slot);
        return place ? [{ key: slot, slot, record: null, place, label: slot === 'pickup' ? 'P' : 'D', isPickup: slot === 'pickup', was: rows.find(({ role }) => role === slot) }] : [];
    };
    const own = [...(read(payload, 'waypoints') ?? [])].map((record, index) => ({
        key: record,
        slot: null,
        record,
        place: read(record, 'place'),
        label: String(done + index + 1),
        isPickup: read(record, 'type') === 'pickup',
        was: record.was ?? null,
    }));
    return [...end('pickup'), ...own, ...end('dropoff')].map((stop, index) => ({ ...stop, index, name: nameOf(stop.place, `Stop ${stop.label}`) }));
}

/** What a saved route says of a place: its id, or all of it when it is new. */
function placeInput(place) {
    if (!place) {
        return null;
    }
    return place.isNew ? place.serialize() : idOf(place);
}

function stopInput(record, place, waypointId) {
    const { customer, ...fields } = pick(record, STOP_FIELDS);
    return {
        ...fields,
        type: fields.type ?? 'dropoff',
        customer_uuid: fields.customer_uuid ?? customer?.uuid ?? customer?.id ?? null,
        customer_type: fields.customer_type ?? undefined,
        pod_required: fields.pod_required ?? undefined,
        waypoint_public_id: waypointId ?? undefined,
        ...(place?.isNew ? { place: place.serialize() } : { place_uuid: idOf(place) }),
    };
}

/** The whole route as it is saved: the stops done, then the draft's (all as they were without one). */
export function routeInput(order, rows, draft = null) {
    const { payload } = order;
    const isDone = (role) => rows.some((row) => row.role === role && row.completed);
    const end = (role) => placeInput(draft && !isDone(role) ? draft.payload[role] : payload[role]);
    const waypoints = rows.filter(({ role, completed }) => role === 'waypoint' && (completed || !draft)).map((row) => stopInput(row.waypoint, row.place, row.waypoint?.waypoint_public_id));
    const open = draft ? [...draft.payload.waypoints].map((record) => stopInput(record, record.place, record.waypoint_public_id)) : [];
    return { pickup: end('pickup'), dropoff: end('dropoff'), return: placeInput(payload.return), waypoints: [...waypoints, ...open] };
}

/**
 * What is different from the route as it is.
 *
 * @returns {String[]} `Stop removed`, `2 stops added`, `Order changed` …
 */
export function routeChanges(rows, draft) {
    const open = rows.filter(({ completed }) => !completed);
    const before = open.filter(({ role }) => role === 'waypoint');
    const after = [...draft.payload.waypoints];
    const kept = after.filter(({ was }) => was);
    const moved =
        kept.filter(({ was, place }) => idOf(was.place) !== idOf(place)).length +
        ['pickup', 'dropoff'].filter((role) => {
            const row = open.find((entry) => entry.role === role);
            return row && idOf(row.place) !== idOf(draft.payload[role]);
        }).length;
    const left = before.filter((row) => kept.some(({ was }) => was === row));
    const stops = (count, what) => (count ? `${count === 1 ? 'Stop' : `${count} stops`} ${what}` : null);

    return [
        stops(before.length - kept.length, 'removed'),
        stops(after.length - kept.length, 'added'),
        stops(moved, 'moved'),
        kept.some(({ was }, index) => was !== left[index]) ? 'Order changed' : null,
    ].filter(Boolean);
}

/**
 * Items left without a stop when the ones taken off are gone.
 *
 * @returns {{ name: String, count: Number }[]} each place taken off that items still go to
 */
export function strandedItems(rows, draft) {
    const { pickup, dropoff, waypoints, entities } = draft.payload;
    const kept = [...waypoints];
    const places = new Set([pickup, dropoff, ...kept.map(({ place }) => place)].map(idOf));
    return rows
        .filter((row) => !row.completed && row.role === 'waypoint' && !kept.some(({ was }) => was === row) && !places.has(idOf(row.place)))
        .map((row) => ({ name: row.name, count: [...entities].filter(({ destination_uuid: to }) => to && to === idOf(row.place)).length }))
        .filter(({ count }) => count);
}

/** `Holland Village moves before Rochester.`: the first stop that comes sooner than it did. */
export function reorderLine(before, after) {
    const index = after.findIndex((stop, at) => stop !== before[at]);
    if (index === -1) {
        return null;
    }
    const more = after.filter((stop, at) => stop !== before[at]).length;
    const name = (stop) => stop.place?.name || stop.place?.street1 || 'A stop';
    const first = `${name(after[index])} moves before ${name(before[index])}.`;
    return more > 2 ? `${first} ${more} stops change places.` : first;
}
