/**
 * Which items go to which stop while an order is being made. A saved place is named by its
 * uuid (`destination_uuid`). A new address has none until the order is saved, so the place and
 * its items share an `_import_id`, which the server matches them by.
 */
const set = (record, key, value) => {
    if (typeof record.set === 'function') {
        record.set(key, value);
    } else {
        record[key] = value;
    }
};

const savedId = (place) => (place && !place.isNew && place.id) || null;

export function goesTo(entity, stop) {
    const place = stop?.place;
    if (!place) {
        return false;
    }
    const id = savedId(place);
    if (id && entity.destination_uuid === id) {
        return true;
    }
    return !entity.destination_uuid && Boolean(place._import_id) && entity._import_id === place._import_id;
}

export function itemsOf(stop, entities) {
    return [...(entities ?? [])].filter((entity) => goesTo(entity, stop));
}

/** Items no stop has. */
export function itemsWithoutStop(stops, entities) {
    return [...(entities ?? [])].filter((entity) => !stops.some((stop) => goesTo(entity, stop)));
}

let nextKey = 0;

export function sendItemTo(entity, stop) {
    const place = stop?.place ?? null;
    const id = savedId(place);
    set(entity, 'destination_uuid', id);
    if (id || !place) {
        set(entity, '_import_id', null);
        return;
    }
    if (!place._import_id) {
        set(place, '_import_id', `new-${Date.now().toString(36)}-${++nextKey}`);
    }
    set(entity, '_import_id', place._import_id);
}

const nameOf = (place) => place?.name || place?.street1 || place?.address || null;

/**
 * The stops of an order being made: its waypoints, or its pickup and drop-off.
 *
 * `key` is what a fly-out opens by: the waypoint itself, or `pickup` and `dropoff`.
 */
export function draftStops(order, isMultiple) {
    const payload = order?.payload;
    if (isMultiple) {
        return [...(payload?.waypoints ?? [])].map((record, index) => ({
            key: record,
            record,
            slot: null,
            index,
            label: String(index + 1),
            place: record.place ?? null,
            name: nameOf(record.place) ?? `Stop ${index + 1}`,
            isPickup: record.type === 'pickup',
        }));
    }
    return ['pickup', 'dropoff'].map((slot, index) => ({
        key: slot,
        record: null,
        slot,
        index,
        label: slot === 'pickup' ? 'P' : 'D',
        place: payload?.[slot] ?? null,
        name: nameOf(payload?.[slot]) ?? (slot === 'pickup' ? 'Pickup' : 'Drop-off'),
        isPickup: slot === 'pickup',
    }));
}

/**
 * Items from pasted lines: name, quantity and weight in kg, separated by tabs, semicolons or
 * commas. A line of headings and empty lines are left out.
 */
export function parseItemLines(text) {
    return String(text ?? '')
        .split(/\r?\n/)
        .map((line) => {
            const separator = ['\t', ';', ','].find((mark) => line.includes(mark));
            const [name, quantity, weight] = (separator ? line.split(separator) : [line]).map((part) => part.trim());
            return { name, quantity: parseInt(quantity, 10) || 1, weight: parseFloat(weight) || null, isHeading: Boolean(quantity) && !/\d/.test(quantity) };
        })
        .filter(({ name, isHeading }) => name && !isHeading)
        .map(({ name, quantity, weight }) => ({ name, quantity, weight }));
}
