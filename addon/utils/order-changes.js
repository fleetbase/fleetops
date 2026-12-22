import { format, isToday, isValid } from 'date-fns';
import { driverSkills, podOptions, vehicleTypes } from './fleet-ops-options';
import { itemTotals } from './item-quantity';
import { priorityOf, priorityStep } from './order-priority';
import { routeChanges, routeInput } from './route-draft';

/**
 * What is different between an order and the draft of it that is being edited: each change with
 * how it was, how it is now, and what puts it back; and from that what is saved.
 *
 *     const before = readDraft(draft, rows);
 *     // ...the draft is edited...
 *     draftChanges(before, draft)     // [{ key, label, was, now, undo }]
 *     draftInput(before, draft)       // { order, route, entities }
 */

/** Read so that a template follows it, whatever kind of record it is. */
const read = (record, key) => (typeof record?.get === 'function' ? record.get(key) : record?.[key]) ?? null;
const write = (record, values) => (typeof record.setProperties === 'function' ? record.setProperties(values) : Object.assign(record, values));
const copy = (value) => (value && typeof value === 'object' && !(value instanceof Date) ? JSON.parse(JSON.stringify(value)) : value);
const idOf = (record) => record?.uuid ?? record?.id ?? null;
const same = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);
const text = (value) => String(value ?? '').trim();
const dateOf = (value) => {
    const date = value ? new Date(value) : null;
    return date && isValid(date) ? date : null;
};
const iso = (value) => dateOf(value)?.toISOString() ?? null;
const hour = (value) => (dateOf(value) ? format(dateOf(value), 'HH:mm') : null);
const count = (number, word) => `${number} ${word}${number === 1 ? '' : 's'}`;
const labelIn = (options, value) => options.find((option) => option.value === value)?.label ?? value;
const vehicleName = (vehicle) => vehicle?.displayName ?? vehicle?.display_name ?? vehicle?.plate_number ?? null;
const skillsOf = (skills) => [...(skills ?? [])].map((skill) => skill?.value ?? skill);

const dayAndHour = (value) => {
    const date = dateOf(value);
    return date ? format(date, isToday(date) ? "'Today' HH:mm" : 'd MMM HH:mm') : 'Not set';
};
const windowLine = (from, to) => (from || to ? `${from ? hour(from) : '…'}–${to ? hour(to) : '…'}` : 'Any time');
const proofLine = (method) => (method ? labelIn(podOptions, method) : null);

const metaLine = (was, now) => {
    const say = (keys, word) => (keys.length ? `${keys.join(', ')} ${word}` : null);
    const names = Object.keys(now);
    return [
        say(
            names.filter((key) => !(key in was)),
            'added'
        ),
        say(
            names.filter((key) => key in was && !same(was[key], now[key])),
            'changed'
        ),
        say(
            Object.keys(was).filter((key) => !(key in now)),
            'removed'
        ),
    ]
        .filter(Boolean)
        .join(', ');
};

/**
 * The order's own fields. `is`: what tells two values apart. `line`: how a person reads it, `now` where that says too little.
 * `input`: what is saved. `with`: what goes back together with it.
 */
const FIELDS = [
    {
        key: 'order_config',
        label: 'Order type',
        keys: ['order_config', 'order_config_uuid', 'type'],
        is: ({ order_config: type }) => idOf(type),
        line: ({ order_config: type, type: key }) => read(type, 'name') ?? key ?? 'None',
        input: ({ order_config: type }) => ({ order_config_uuid: idOf(type) }),
    },
    {
        key: 'customer',
        label: 'Customer',
        keys: ['customer', 'customer_uuid', 'customer_type'],
        is: ({ customer }) => idOf(customer),
        line: ({ customer }) => read(customer, 'name') ?? 'None',
        input: ({ customer }) => ({ customer_uuid: idOf(customer) }),
    },
    {
        key: 'facilitator',
        label: 'Facilitator',
        keys: ['facilitator'],
        is: ({ facilitator }) => idOf(facilitator),
        line: ({ facilitator }) => read(facilitator, 'name') ?? 'Our own fleet',
        input: ({ facilitator }) => ({ facilitator_uuid: idOf(facilitator) }),
    },
    { key: 'internal_id', label: 'Internal ID', keys: ['internal_id'], is: (values) => text(values.internal_id), line: (values) => text(values.internal_id) || 'None' },
    {
        key: 'adhoc',
        label: 'Offer to drivers nearby',
        keys: ['adhoc', 'adhoc_distance', 'adhoc_strategy'],
        with: ['driver_assigned', 'vehicle_assigned'],
        is: ({ adhoc, adhoc_distance: metres, adhoc_strategy: strategy }) => (adhoc ? [Number(metres), strategy || null] : false),
        line: ({ adhoc, adhoc_distance: metres }) => (adhoc ? `Within ${Number(metres).toLocaleString()} m` : 'Off'),
        input: ({ adhoc, adhoc_distance: metres, adhoc_strategy: strategy }) => ({ adhoc: Boolean(adhoc), adhoc_distance: metres, adhoc_strategy: strategy || null }),
    },
    {
        key: 'proof',
        label: 'Proof',
        keys: ['pod_required', 'pod_method'],
        is: ({ pod_required: required, pod_method: method }) => (required ? [method] : false),
        line: ({ pod_required: required, pod_method: method }) => (required ? (proofLine(method) ?? 'Any') : 'None'),
        input: ({ pod_required: required, pod_method: method }) => ({ pod_required: Boolean(required), pod_method: required ? method : null }),
    },
    {
        key: 'driver',
        label: 'Driver',
        keys: ['driver_assigned'],
        with: ['vehicle_assigned'],
        is: ({ driver_assigned: driver }) => idOf(driver),
        line: ({ driver_assigned: driver }) => read(driver, 'name') ?? 'No driver yet',
        input: ({ driver_assigned: driver }) => ({ driver_assigned_uuid: idOf(driver) }),
    },
    {
        key: 'vehicle',
        label: 'Vehicle',
        keys: ['vehicle_assigned'],
        is: ({ vehicle_assigned: vehicle }) => idOf(vehicle),
        line: ({ vehicle_assigned: vehicle }) => vehicleName(vehicle) ?? 'None',
        input: ({ vehicle_assigned: vehicle }) => ({ vehicle_assigned_uuid: idOf(vehicle) }),
    },
    {
        key: 'schedule',
        label: 'Dispatch at',
        keys: ['scheduled_at'],
        is: (values) => iso(values.scheduled_at),
        line: (values) => dayAndHour(values.scheduled_at),
        input: (values) => ({ scheduled_at: iso(values.scheduled_at) }),
    },
    {
        key: 'window',
        label: 'Delivery',
        keys: ['time_window_start', 'time_window_end'],
        is: (values) => [iso(values.time_window_start), iso(values.time_window_end)],
        line: (values) => windowLine(values.time_window_start, values.time_window_end),
        input: (values) => ({ time_window_start: iso(values.time_window_start), time_window_end: iso(values.time_window_end) }),
    },
    {
        key: 'skills',
        label: 'Skills',
        keys: ['required_skills'],
        is: (values) => skillsOf(values.required_skills).sort(),
        line: (values) =>
            skillsOf(values.required_skills)
                .map((skill) => labelIn(driverSkills, skill))
                .join(', ') || 'Any driver',
        input: (values) => ({ required_skills: copy([...(values.required_skills ?? [])]) }),
    },
    {
        key: 'vehicle_type',
        label: 'Vehicle types',
        keys: ['required_vehicle_type'],
        is: (values) => text(values.required_vehicle_type),
        line: (values) =>
            text(values.required_vehicle_type)
                .split(',')
                .filter(Boolean)
                .map((type) => labelIn(vehicleTypes, type.trim()))
                .join(', ') || 'Any',
    },
    {
        key: 'priority',
        label: 'Priority',
        keys: ['orchestrator_priority'],
        is: (values) => priorityOf(values.orchestrator_priority),
        line: (values) => `${priorityStep(values.orchestrator_priority).label}, ${priorityOf(values.orchestrator_priority)}`,
    },
    { key: 'notes', label: 'Notes', keys: ['notes'], is: (values) => text(values.notes), line: (values) => text(values.notes) || 'None' },
    {
        key: 'meta',
        label: 'Metadata',
        keys: ['meta'],
        is: (values) => values.meta ?? {},
        line: (values) => count(Object.keys(values.meta ?? {}).length, 'key'),
        /** Which of them, as their number may well be the same. */
        now: (was, values) => metaLine(was.meta ?? {}, values.meta ?? {}),
        input: (values) => ({ meta: copy(values.meta ?? {}) }),
    },
];

const ORDER_KEYS = [...new Set(FIELDS.flatMap(({ keys }) => keys))];

/** What a stop says besides where it is. Its customer is compared apart. */
const STOP_FIELDS = [
    { key: 'type', label: '', is: (values) => values.type ?? 'dropoff', line: (values) => (values.type === 'pickup' ? 'Pickup' : 'Drop-off'), keys: ['type'] },
    {
        key: 'window',
        label: 'window',
        keys: ['time_window_start', 'time_window_end'],
        is: (values) => [iso(values.time_window_start), iso(values.time_window_end)],
        line: (values) => windowLine(values.time_window_start, values.time_window_end),
    },
    {
        key: 'minutes',
        label: 'time there',
        keys: ['service_time'],
        is: (values) => Number(values.service_time) || 0,
        line: (values) => (Number(values.service_time) ? `${Math.round(values.service_time / 60)} min` : 'Not set'),
    },
    { key: 'proof', label: 'proof', keys: ['pod_method', 'pod_required'], is: (values) => values.pod_method || null, line: (values) => proofLine(values.pod_method) ?? 'As the order' },
    { key: 'note', label: 'note', keys: ['notes'], is: (values) => text(values.notes), line: (values) => text(values.notes) || 'None' },
];

const STOP_KEYS = [...STOP_FIELDS.flatMap(({ keys }) => keys), 'customer', 'customer_uuid', 'customer_type', 'place'];

const ITEM_KEYS = [
    'name',
    'type',
    'description',
    'internal_id',
    'sku',
    'declared_value',
    'currency',
    'weight',
    'weight_unit',
    'length',
    'width',
    'height',
    'dimensions_unit',
    'price',
    'sale_price',
    'photo_uuid',
    'meta',
    'destination_uuid',
    '_import_id',
];

const values = (record, keys) => Object.fromEntries(keys.map((key) => [key, read(record, key)]));
const listOf = (record, key) => [...(read(record, key) ?? [])];

/** Which stop an item goes to: the same one however its place was changed. */
function stopOf(item, payload) {
    const destination = read(item, 'destination_uuid');
    const importId = read(item, '_import_id');
    const isAt = (place) => place && (destination ? idOf(place) === destination : Boolean(importId) && place._import_id === importId);
    const record = listOf(payload, 'waypoints').find((stop) => isAt(read(stop, 'place')));
    return record ?? ['pickup', 'dropoff'].find((end) => isAt(read(payload, end))) ?? destination;
}

/** The draft as it is now, to compare it with later. */
export function readDraft(draft, rows) {
    const payload = read(draft, 'payload');
    return {
        rows,
        order: { ...values(draft, ORDER_KEYS), meta: copy(read(draft, 'meta')), required_skills: copy(listOf(draft, 'required_skills')) },
        ends: values(payload, ['pickup', 'dropoff']),
        stops: listOf(payload, 'waypoints').map((record) => ({ record, values: values(record, STOP_KEYS) })),
        items: listOf(payload, 'entities').map((record) => ({ record, values: { ...values(record, ITEM_KEYS), meta: copy(read(record, 'meta')) }, stop: stopOf(record, payload) })),
        itemsLine: itemTotals(listOf(payload, 'entities')).line,
    };
}

function orderChanges(before, draft) {
    const now = values(draft, ORDER_KEYS);
    return FIELDS.filter(({ is }) => !same(is(before.order), is(now))).map((field) => ({
        key: field.key,
        label: field.label,
        was: field.line(before.order),
        now: field.now?.(before.order, now) ?? field.line(now),
        /** Windows follow the dispatch time to another day: the same hours are no change of theirs. */
        isQuiet: field.key === 'window' && field.line(before.order) === field.line(now),
        undo: () => {
            const keys = [...field.keys, ...(field.with ?? [])];
            if (field.key === 'schedule') {
                undoQuietWindows(before, draft);
            }
            write(draft, copyBack(before.order, keys));
            if (field.key === 'customer') {
                before.stops.forEach((stop) => write(stop.record, copyBack(stop.values, ['customer', 'customer_uuid', 'customer_type'])));
            }
        },
    }));
}

/** Dates and plain objects are put back as copies: what is put back can be edited again. */
const copyBack = (from, keys) => Object.fromEntries(keys.map((key) => [key, key === 'meta' || key === 'required_skills' ? copy(from[key]) : from[key]]));

function undoQuietWindows(before, draft) {
    const keys = ['time_window_start', 'time_window_end'];
    const put = (record, was) => {
        if (windowLine(...keys.map((key) => was[key])) === windowLine(...keys.map((key) => read(record, key)))) {
            write(record, copyBack(was, keys));
        }
    };
    put(draft, before.order);
    before.stops.forEach((stop) => put(stop.record, stop.values));
}

function stopChanges(before, draft) {
    const payload = read(draft, 'payload');
    const done = before.rows.filter(({ role, completed }) => role === 'waypoint' && completed).length;
    const customerWas = idOf(before.order.customer);
    const customerNow = idOf(read(draft, 'customer'));

    return listOf(payload, 'waypoints').flatMap((record, index) => {
        const known = before.stops.find((stop) => stop.record === record);
        if (!known) {
            return [];
        }
        const now = values(record, STOP_KEYS);
        const name = `Stop ${done + index + 1}`;
        const changes = STOP_FIELDS.filter(({ is }) => !same(is(known.values), is(now))).map((field) => ({
            key: `stop:${index}:${field.key}`,
            label: `${name} ${field.label}`.trim(),
            was: field.line(known.values),
            now: field.line(now),
            isQuiet: field.key === 'window' && field.line(known.values) === field.line(now),
            isRoute: true,
            undo: () => write(record, copyBack(known.values, field.keys)),
        }));

        const own = [idOf(known.values.customer) ?? customerWas, idOf(now.customer) ?? customerNow];
        const follows = own[0] === customerWas && own[1] === customerNow;
        if (own[0] !== own[1]) {
            changes.push({
                key: `stop:${index}:customer`,
                label: `${name} customer`,
                was: read(known.values.customer, 'name') ?? read(before.order.customer, 'name') ?? 'None',
                now: read(now.customer, 'name') ?? 'None',
                isQuiet: follows,
                isRoute: true,
                undo: () => write(record, copyBack(known.values, ['customer', 'customer_uuid', 'customer_type'])),
            });
        }
        return changes;
    });
}

function routeChange(before, draft) {
    const payload = read(draft, 'payload');
    // Read through the draft, so what shows the changes follows them.
    listOf(payload, 'waypoints').forEach((record) => read(record, 'place'));
    const lines = routeChanges(before.rows, draft);
    if (!lines.length) {
        return [];
    }
    const line = lines.map((part, index) => (index ? part.charAt(0).toLowerCase() + part.slice(1) : part)).join(', ');
    return [
        {
            key: 'route',
            label: 'Route',
            was: null,
            now: line,
            isRoute: true,
            undo: () => {
                before.stops.forEach((stop) => write(stop.record, { place: stop.values.place }));
                write(payload, before.ends);
                const stops = payload.waypoints;
                stops.replace(
                    0,
                    stops.length,
                    before.stops.map(({ record }) => record)
                );
                // Items that went along with a stop go back with it.
                before.items.forEach(({ record, values: was, stop }) => {
                    if (stopOf(record, payload) !== stop && ![...before.stops.map((known) => known.record), 'pickup', 'dropoff'].includes(stopOf(record, payload))) {
                        write(record, copyBack(was, ['destination_uuid', '_import_id']));
                    }
                });
            },
        },
    ];
}

/** What tells an item from how it was, other than where it goes. */
function itemIs(item) {
    const keys = ITEM_KEYS.filter((key) => !['destination_uuid', '_import_id', 'meta'].includes(key));
    return [keys.map((key) => (item[key] === null || item[key] === '' ? null : String(item[key]))), item.meta ?? {}];
}

function itemChanges(before, draft) {
    const payload = read(draft, 'payload');
    const items = listOf(payload, 'entities');
    const added = items.filter((record) => !before.items.some((known) => known.record === record)).length;
    const removed = before.items.filter(({ record }) => !items.includes(record)).length;
    const edited = before.items.filter(({ record, values: was, stop }) => {
        if (!items.includes(record)) {
            return false;
        }
        const isMoved = read(record, 'destination_uuid') !== was.destination_uuid && stopOf(record, payload) !== stop;
        return isMoved || !same(itemIs(was), itemIs(values(record, ITEM_KEYS)));
    }).length;
    if (!added && !removed && !edited) {
        return [];
    }
    return [
        {
            key: 'items',
            label: 'Items',
            was: before.itemsLine,
            now: [added && `${added} added`, removed && `${removed} taken off`, edited && `${edited} edited`].filter(Boolean).join(', '),
            undo: () => {
                before.items.forEach(({ record, values: was }) => write(record, { ...was, meta: copy(was.meta) }));
                const { entities } = payload;
                entities.replace(
                    0,
                    entities.length,
                    before.items.map(({ record }) => record)
                );
            },
        },
    ];
}

/**
 * Every difference, those to be shown and the quiet ones that only follow from them.
 *
 * @returns {{ key: String, label: String, was: ?String, now: String, isQuiet: ?Boolean, isRoute: ?Boolean, undo: Function }[]}
 */
export function draftChanges(before, draft) {
    return [...orderChanges(before, draft), ...routeChange(before, draft), ...stopChanges(before, draft), ...itemChanges(before, draft)];
}

/** Only what is different, as `orders/{id}/edit` takes it. A changed route is sent whole, and so are the items. */
export function draftInput(before, draft, source) {
    const now = values(draft, ORDER_KEYS);
    const fields = FIELDS.filter(({ is }) => !same(is(before.order), is(now))).map(({ keys, input }) =>
        input ? input(now) : Object.fromEntries(keys.map((key) => [key, now[key] === '' ? null : now[key]]))
    );
    const changes = draftChanges(before, draft);
    return {
        ...(fields.length ? { order: Object.assign({}, ...fields) } : {}),
        ...(changes.some(({ isRoute }) => isRoute) ? { route: routeInput(source, before.rows, draft) } : {}),
        ...(changes.some(({ key }) => key === 'items') ? { entities: listOf(read(draft, 'payload'), 'entities').map(itemInput) } : {}),
    };
}

function itemInput(record) {
    const { _import_id: importId, ...fields } = values(record, ITEM_KEYS);
    return {
        ...copy(fields),
        ...(read(record, 'isNew') || !read(record, 'uuid') ? {} : { uuid: read(record, 'uuid') }),
        ...(importId && !fields.destination_uuid ? { _import_id: importId } : {}),
    };
}

/** Who hears of it once it is saved, and what: said before it is. */
export function toldLine(changes, before, draft) {
    const nameOf = (driver) => read(driver, 'name') ?? 'The driver';
    const was = before.order.driver_assigned;
    const now = read(draft, 'driver_assigned');
    if (idOf(was) !== idOf(now)) {
        return [now ? `${nameOf(now)} is told the order is theirs.` : null, was ? `${nameOf(was)} is told it is not theirs any more.` : null].filter(Boolean).join(' ') || null;
    }
    if (!now || !changes.length) {
        return null;
    }
    const has = (test) => changes.some((change) => !change.isQuiet && test(change));
    const parts = [
        has(({ key }) => key === 'route') ? 'the new route' : null,
        has(({ key, isRoute }) => isRoute && key !== 'route') ? 'what changed at the stops' : null,
        has(({ key }) => key === 'items') ? 'the new items' : null,
        has(({ key }) => key === 'schedule') ? 'the new start time' : null,
        has(({ key }) => key === 'notes') ? 'the note' : null,
    ].filter(Boolean);
    if (!parts.length) {
        return 'Nobody is told: none of it concerns the driver.';
    }
    return `${nameOf(now)} is told: ${parts.length > 1 ? `${parts.slice(0, -1).join(', ')} and ${parts.at(-1)}` : parts[0]}.`;
}
