import { format, isSameDay, isSameYear, addDays, subDays } from 'date-fns';
import { clock, humanize, toDate } from './order-dispatch';
import { stopCustomers } from './order-customers';
import { itemTotals, quantityOf } from './item-quantity';

/**
 * What the order details say (V1), worked out from the order, its tracker and its proofs. Each
 * answer is null or left out when nothing is known: the window shows no row for it.
 */

/** A stop's customer is told apart by one of these, in the order of their first stop. */
const CUSTOMER_TONES = ['emerald', 'violet', 'orange', 'sky', 'indigo', 'cyan'];

const MINUTE = 60000;
const minutesBetween = (from, to) => Math.round((to.getTime() - from.getTime()) / MINUTE);
const present = (value) => value !== null && value !== undefined && value !== '';

/** `14 min`, `1 h 05 min`. */
export function minutesLine(minutes) {
    const total = Math.max(0, Math.round(Number(minutes)));
    if (!Number.isFinite(total)) {
        return null;
    }
    return total < 60 ? `${total} min` : `${Math.floor(total / 60)} h ${String(total % 60).padStart(2, '0')} min`;
}

/** `Today 09:20`, `Yesterday 18:00`, `3 Dec, 09:20`. */
export function dayTime(value, now = new Date()) {
    const date = toDate(value);
    if (!date) {
        return null;
    }
    const time = format(date, 'HH:mm');
    if (isSameDay(date, now)) {
        return `Today ${time}`;
    }
    if (isSameDay(date, subDays(now, 1))) {
        return `Yesterday ${time}`;
    }
    if (isSameDay(date, addDays(now, 1))) {
        return `Tomorrow ${time}`;
    }
    return format(date, isSameYear(date, now) ? 'd MMM, HH:mm' : 'd MMM yyyy, HH:mm');
}

/** `8 s ago`, `3 min ago`, `2 h ago`, `4 days ago`. */
export function ageLine(seconds) {
    if (!present(seconds)) {
        return null;
    }
    const age = Number(seconds);
    if (!Number.isFinite(age) || age < 0) {
        return null;
    }
    if (age < 60) {
        return `${Math.round(age)} s ago`;
    }
    if (age < 3600) {
        return `${Math.floor(age / 60)} min ago`;
    }
    if (age < 86400) {
        return `${Math.floor(age / 3600)} h ago`;
    }
    const days = Math.floor(age / 86400);
    return `${days} ${days === 1 ? 'day' : 'days'} ago`;
}

export const isPickup = (stop) => stop.role === 'pickup' || stop.waypoint?.type === 'pickup';

const entitiesOf = (order) => [...(order?.payload?.entities ?? [])];
const hasStops = (order) => (order?.payload?.waypoints?.length ?? 0) > 0;

/** The items for a stop: those sent to it, and at the only pickup all of them. */
export function itemsAt(stop, order, stops = []) {
    const entities = entitiesOf(order);
    const own = entities.filter((entity) => {
        if (entity.destination_uuid) {
            return entity.destination_uuid === stop.place?.id;
        }
        // From one place to another there is only one place an item can be for.
        return stop.role === 'dropoff' && !hasStops(order);
    });
    if (!own.length && isPickup(stop) && stops.filter(isPickup).length <= 1) {
        return entities;
    }
    return own;
}

function itemsLine(stop, items) {
    if (!items.length) {
        return null;
    }
    const { countLine } = itemTotals(items);
    if (isPickup(stop)) {
        return `${stop.completed ? 'Picked up' : 'Pick up'} ${countLine}`;
    }
    return `${stop.completed ? 'Dropped' : 'Drop'} ${countLine}`;
}

const idOf = (record) => record?.uuid ?? record?.id ?? null;

/** The order's customers with the stops each has, coloured when there are several. */
export function customersOf(order) {
    const customers = stopCustomers(order);
    if (!customers.length) {
        const customer = order?.customer;
        return customer ? [{ id: idOf(customer), customer, stops: [], tone: null, isBilled: true }] : [];
    }
    const several = customers.length > 1;
    const all = customers.map((entry, index) => ({
        ...entry,
        tone: several ? CUSTOMER_TONES[index % CUSTOMER_TONES.length] : null,
        isBilled: entry.id === idOf(order.customer),
    }));
    // Billed for stops that are all for others.
    if (several && order.customer && !all.some(({ isBilled }) => isBilled)) {
        all.unshift({ id: idOf(order.customer), customer: order.customer, stops: [], tone: null, isBilled: true });
    }
    return all;
}

/** `Stop 4`, `Stops 1, 2 and 5`. */
export function stopsLine(stops) {
    if (!stops.length) {
        return null;
    }
    const names = stops.map(String);
    return names.length === 1 ? `Stop ${names[0]}` : `Stops ${names.slice(0, -1).join(', ')} and ${names.at(-1)}`;
}

/** A saved place's address starts with its name, which is said above it already. */
function addressBeside(name, address) {
    if (!address || address === name) {
        return null;
    }
    const rest = name && address.toLowerCase().startsWith(name.toLowerCase()) ? address.slice(name.length).replace(/^[\s,-]+/, '') : address;
    return rest || null;
}

/**
 * The stops as the window lists them. `mark` is `done`, `late`, `next` or `ahead`; `note` says
 * how the stop is doing against its window, with its `noteTone`.
 */
export function stopRows(order, dispatch, now = new Date()) {
    const customers = customersOf(order);
    const several = customers.length > 1;
    const stops = dispatch.stops;

    return stops.map((stop) => {
        const items = itemsAt(stop, order, stops);
        const customer = stop.waypoint?.customer ?? order?.customer ?? null;
        const isLate = !stop.completed && stop.spare !== null && stop.spare < 0;

        let time = stop.time;
        let note = null;
        let noteTone = 'muted';
        if (stop.completed) {
            time = clock(stop.doneAt);
            note = 'Done';
            noteTone = 'ok';
        } else if (isLate) {
            note = `${minutesLine(-stop.spare)} late`;
            noteTone = 'critical';
        } else if (stop.tight) {
            note = `${minutesLine(stop.spare)} to spare`;
            noteTone = 'warn';
        } else if (stop.isNext && stop.eta) {
            note = `in ${minutesLine(minutesBetween(now, stop.eta))}`;
        } else if (stop.eta && stop.window) {
            note = 'in window';
        }

        const address = addressBeside(stop.name, stop.place?.address);
        const line = itemsLine(stop, items);
        return {
            ...stop,
            items,
            customer,
            customerName: customer?.name ?? order?.customer_name ?? null,
            customerTone: several ? (customers.find(({ id }) => id === idOf(customer))?.tone ?? null) : null,
            address,
            mark: stop.completed ? 'done' : isLate ? 'late' : stop.isNext ? 'next' : 'ahead',
            markLabel: stop.completed ? 'Done' : `Stop ${stop.label}`,
            sub: (several ? [customer?.name, line] : [line, stop.window]).filter(Boolean).join(' · ') || address,
            time,
            note,
            noteTone,
        };
    });
}

/** The first stop that will be late, from its live arrival time, and how many more will be. */
export function lateAlert(rows) {
    const late = rows.filter(({ mark }) => mark === 'late');
    if (!late.length) {
        return null;
    }
    const [stop, ...others] = late;
    return {
        stop,
        title: `${stop.name} will be ${minutesLine(-stop.spare)} late`,
        detail: [`Expected ${stop.time}, its window closes ${clock(stop.windowEnd)}.`, others.length ? `${others.map(({ name }) => name).join(', ')} will be late too.` : null]
            .filter(Boolean)
            .join(' '),
    };
}

const latest = (dates) => dates.filter(Boolean).reduce((last, date) => (!last || date > last ? date : last), null);

/** When the order was finished: its closing activity, else the last stop done. */
export function finishedAt(order, rows) {
    const closing = [...(order?.tracking_statuses ?? [])].filter((status) => ['completed', 'canceled'].includes(String(status.code ?? '').toLowerCase()));
    return latest(closing.map((status) => toDate(status.created_at))) ?? latest(rows.map((row) => toDate(row.doneAt)));
}

/** How far the order has come: a segment for each stop, and when it is or was done. */
export function progressOf(order, dispatch, rows, isClosed = false) {
    const done = rows.filter(({ completed }) => completed).length;
    const isUnderWay = Boolean(order?.started) && !isClosed;
    const ends = isClosed ? finishedAt(order, rows) : toDate(dispatch.tracker?.eta?.completion_at);
    const nextIndex = rows.findIndex(({ completed }) => !completed);
    return {
        done,
        total: rows.length,
        endsLabel: ends ? (isClosed ? (order?.status === 'canceled' ? 'Canceled' : 'Finished') : 'Done by') : null,
        ends: ends ? (isSameDay(ends, new Date()) ? clock(ends) : dayTime(ends)) : null,
        segments: rows.map((row, index) => ({ key: row.key, state: row.completed ? 'done' : isUnderWay && index === nextIndex ? 'now' : 'ahead' })),
    };
}

function stateOfItem(stop, rows) {
    if (stop?.completed && !isPickup(stop)) {
        return { label: 'Delivered', tone: 'ok' };
    }
    return rows.some((row) => isPickup(row) && row.completed) ? { label: 'On board', tone: 'neutral' } : null;
}

const itemRow = (entity, stop, rows) => ({
    entity,
    name: entity.name || humanize(entity.type) || 'Item',
    quantity: quantityOf(entity),
    weight: Number(entity.weight) > 0 ? `${Number(entity.weight)} ${entity.weight_unit ?? 'kg'}` : null,
    value: Number(entity.declared_value) > 0 ? Number(entity.declared_value) : null,
    currency: entity.currency ?? null,
    code: entity.sku ?? entity.internal_id ?? entity.tracking ?? null,
    state: stateOfItem(stop, rows),
});

/** One stop's items as table rows. */
export function itemRows(stop, rows) {
    return stop.items.map((entity) => itemRow(entity, stop, rows));
}

/** Every item under the stop it is for; those for no stop come last. */
export function itemGroups(order, rows) {
    const seen = new Set();
    const groups = rows
        .filter((row) => !isPickup(row))
        .map((row) => {
            const items = row.items.filter((entity) => !seen.has(entity));
            items.forEach((entity) => seen.add(entity));
            return { key: row.key, title: `${row.label} · ${row.name}`, stop: row, items: items.map((entity) => itemRow(entity, row, rows)) };
        })
        .filter(({ items }) => items.length);
    const rest = entitiesOf(order).filter((entity) => !seen.has(entity));
    if (rest.length) {
        groups.push({ key: 'none', title: groups.length ? 'No stop chosen' : null, stop: null, items: rest.map((entity) => itemRow(entity, null, rows)) });
    }
    return groups;
}

/** What was captured, as it is shown: a picture where there is one, else what was scanned or written. */
export function proofTile(proof) {
    const isSignature = proof.type === 'signature';
    const image = isSignature ? (proof.raw ?? proof.url) : proof.type === 'scan' ? null : proof.url;
    return {
        id: proof.id ?? proof.public_id,
        image: image ?? null,
        href: image ?? proof.url ?? null,
        isSignature,
        // Added after the stop was finished: said, with who did it.
        late: proof.data?.added_late ? `Added later${proof.data.added_by ? ` by ${proof.data.added_by}` : ''}` : null,
        label: proof.remarks || { signature: 'Signature', photo: 'Photo', scan: 'Scan' }[proof.type] || 'Proof',
        time: clock(proof.created_at),
    };
}

/** The proofs of one stop: its own, those of its items, and at the end of a one-drop order the order's. */
export function proofsAt(stop, order, proofs) {
    const ids = new Set([stop.waypoint ? stop.waypoint.waypoint_public_id : stop.place?.public_id, ...(isPickup(stop) ? [] : stop.items.map((entity) => entity.public_id))].filter(Boolean));
    const ownsOrders = stop.role === 'dropoff' && !hasStops(order);
    return (proofs ?? []).filter((proof) => ids.has(proof.subject_id) || (ownsOrders && proof.subject_type === 'order'));
}

/** Every proof as a tile, with the number of its stop, in the order of the stops; those of the whole order last. */
export function proofTiles(order, stops, proofs) {
    const seen = new Set();
    const several = stops.some(({ role }) => role === 'waypoint');
    const tiles = stops.flatMap((stop) =>
        proofsAt(stop, order, proofs)
            .filter((proof) => !seen.has(proof))
            .map((proof) => {
                seen.add(proof);
                return { ...proofTile(proof), stop: several ? stop.label : null };
            })
    );
    return [...tiles, ...(proofs ?? []).filter((proof) => !seen.has(proof)).map(proofTile)];
}

/**
 * The proof of every stop: what was added, what is missing though the stop is done, and what is
 * still to come.
 */
export function proofSections(order, stops, proofs, isClosed) {
    const seen = new Set();
    const sections = stops.map((stop) => {
        const mine = proofsAt(stop, order, proofs).filter((proof) => !seen.has(proof));
        mine.forEach((proof) => seen.add(proof));
        const wanted = isPickup(stop) ? null : proofWanted(stop, order);
        const isDone = stop.completed || isClosed;
        const isMissing = Boolean(isDone && stop.completed && wanted && !mine.length);
        const expected = stop.time && !stop.completed ? ` Expected ${stop.time}.` : '';
        return {
            stop,
            tiles: mine.map(proofTile),
            isMissing,
            missing: isMissing ? (wanted === 'signature' ? 'No signature' : wanted === 'photo' ? 'No photo' : 'No proof') : null,
            canAdd: stop.completed,
            line: mine.length || isMissing ? null : isDone ? 'None was added.' : wanted ? `Needs a ${wanted}.${expected}` : 'Not asked for here.',
        };
    });
    return { sections, rest: (proofs ?? []).filter((proof) => !seen.has(proof)).map(proofTile) };
}

/** What a new proof of a stop is of: the stop, or the whole order when it has one drop only. */
export const proofSubject = (stop) => stop.waypoint?.waypoint_public_id ?? (stop.role === 'dropoff' ? null : (stop.place?.public_id ?? null));

/** A QR code or barcode the server gives as bare base64. */
export const codeImage = (code) => (code ? (String(code).startsWith('data:') ? code : `data:image/png;base64,${code}`) : null);

/** The labels to print: the order's, one for each stop that has its own, one for each item. */
export function labelsOf(order, stops) {
    const items = [...(order?.payload?.entities ?? [])].filter((entity) => entity?.public_id);
    const own = stops.filter(({ waypoint }) => waypoint?.waypoint_public_id);
    return {
        hasManyStops: own.length > 1,
        hasManyItems: items.length > 1,
        stops: own.map((stop) => ({ id: stop.waypoint.waypoint_public_id, label: `${stop.label} · ${stop.name}` })),
        items: items.map((entity) => ({ id: entity.public_id, label: entity.name || entity.type || 'Item', entity })),
    };
}

/** `Stops 3, 4 and 5 still to come.`, while the order wants proof. */
export function proofsToCome(order, rows) {
    const wants = rows.filter((row) => !row.completed && !isPickup(row) && (order?.pod_required || row.waypoint?.pod_required));
    if (!wants.length) {
        return null;
    }
    return rows.some(({ role }) => role === 'waypoint') ? `${stopsLine(wants.map(({ label }) => label))} still to come.` : 'Proof of delivery is still to come.';
}

const proofName = (method) => ({ photo: 'photo', signature: 'signature', scan: 'scan' })[String(method ?? '').toLowerCase()] ?? 'proof of delivery';

/** What the driver must add at a stop, or null. */
export function proofWanted(stop, order) {
    const required = stop.waypoint?.pod_required || order?.pod_required;
    return required ? proofName(stop.waypoint?.pod_method || order?.pod_method) : null;
}

/** The order's own fields, those it has. `mono`: a reference to copy or search for. */
export function detailFacts(order, now = new Date()) {
    const by = (at, name) => (at && name ? `${at}, by ${name}` : at);
    const start = toDate(order?.time_window_start);
    const end = toDate(order?.time_window_end);
    const between = start && end ? (isSameDay(start, end) ? `${dayTime(start, now)}–${clock(end)}` : `${dayTime(start, now)} – ${dayTime(end, now)}`) : null;
    const skills = Array.isArray(order?.required_skills) ? order.required_skills.map((skill) => skill?.name ?? skill).join(', ') : order?.required_skills;
    const priority = order?.orchestrator_priority;

    return [
        { key: 'order-id', label: 'Order ID', value: order?.public_id, mono: true },
        { key: 'internal-id', label: 'Internal ID', value: order?.internal_id, mono: true },
        { key: 'tracking', label: 'Tracking number', value: order?.tracking, mono: true },
        { key: 'type', label: 'Order type', value: order?.order_config?.name ?? humanize(order?.type) },
        { key: 'created', label: 'Created', value: by(dayTime(order?.created_at, now), order?.created_by_name) },
        { key: 'scheduled', label: 'Scheduled', value: dayTime(order?.scheduled_at, now) },
        { key: 'dispatched', label: 'Dispatched', value: dayTime(order?.dispatched_at, now) },
        { key: 'started', label: 'Started', value: dayTime(order?.started_at, now) },
        { key: 'window', label: 'Deliver between', value: between },
        { key: 'after', label: 'Deliver after', value: start && !end ? dayTime(start, now) : null },
        { key: 'before', label: 'Deliver before', value: end && !start ? dayTime(end, now) : null },
        { key: 'priority', label: 'Priority', value: Number(priority) > 0 ? `${Number(priority)} of 100` : null },
        { key: 'skills', label: 'Skills', value: skills },
        { key: 'proof', label: 'Proof', value: order?.pod_required ? humanize(order.pod_method) || 'Required' : null },
    ].filter(({ value }) => present(value));
}

const kmLine = (metres) => {
    if (!present(metres)) {
        return null;
    }
    const km = Number(metres) / 1000;
    return Number.isFinite(km) ? `${km < 100 ? km.toFixed(1) : Math.round(km)} km` : null;
};

/**
 * What the bar on the map says. `mode` is `live` while the order is under way, `before` until it
 * starts and `done` once it is over. `at` is how far along the track it is, from 0 to 1.
 */
export function liveBar(order, dispatch, rows, { isClosed = false, now = new Date() } = {}) {
    const tracker = dispatch.tracker;
    const route = tracker?.route ?? {};
    const seconds = route.duration_in_traffic_s ?? route.duration_s;
    const started = toDate(order?.started_at) ?? (order?.started ? toDate(order?.dispatched_at) : null);

    if (isClosed) {
        const ended = finishedAt(order, rows);
        const timed = rows.filter((row) => row.completed && row.doneAt && row.windowEnd);
        const onTime = timed.filter((row) => toDate(row.doneAt) <= toDate(row.windowEnd)).length;
        const done = rows.filter(({ completed }) => completed).length;
        return {
            mode: 'done',
            label: order?.status === 'canceled' ? 'Canceled' : 'Finished',
            from: clock(started),
            to: clock(ended),
            at: 1,
            facts: [
                started && ended && ended > started ? { key: 'took', label: 'Took', value: minutesLine(minutesBetween(started, ended)) } : null,
                timed.length ? { key: 'on-time', label: 'On time', value: `${onTime} of ${timed.length}` } : { key: 'stops', label: 'Stops done', value: `${done} of ${rows.length}` },
            ].filter(Boolean),
        };
    }

    if (!order?.started) {
        const reaches = toDate(tracker?.eta?.start_at);
        const scheduled = toDate(order?.scheduled_at);
        return {
            mode: 'before',
            label: order?.dispatched_at ? 'Dispatched, not started' : 'Not started',
            from: scheduled && !reaches ? dayTime(scheduled, now) : null,
            to: null,
            at: 0,
            facts: [
                reaches ? { key: 'first', label: 'At first stop', value: clock(reaches) } : null,
                Number(route.distance_m) > 0 ? { key: 'route', label: 'Route', value: kmLine(route.distance_m) } : null,
                Number(seconds) > 0 ? { key: 'driving', label: 'Driving', value: minutesLine(seconds / 60) } : null,
            ].filter(Boolean),
        };
    }

    const ends = toDate(tracker?.eta?.completion_at);
    const span = started && ends ? ends.getTime() - started.getTime() : 0;
    const toGo = kmLine(tracker?.progress?.remaining_distance_m ?? route.distance_m);
    return {
        mode: 'live',
        label: `Live, ${clock(now)}`,
        from: clock(started),
        to: clock(ends),
        at: span > 0 ? Math.min(1, Math.max(0, (now.getTime() - started.getTime()) / span)) : null,
        facts: [
            toGo ? { key: 'to-go', label: 'To go', value: toGo } : null,
            Number(seconds) > 0 ? { key: 'driving', label: 'Driving left', short: 'Left', value: minutesLine(seconds / 60) } : null,
        ].filter(Boolean),
    };
}

/** At most `most` of the positions, evenly spread, the first and last among them. */
export function thinned(positions, most = 160) {
    if (positions.length <= most) {
        return positions;
    }
    const step = (positions.length - 1) / (most - 1);
    return Array.from({ length: most }, (_, index) => positions[Math.round(index * step)]);
}

/** What the map says beside a stop's marker, and the marker itself. */
export function stopMarker(row, { isOpen = false } = {}) {
    const color = { done: '#15803d', late: '#b91c1c' }[row.mark] ?? '#2563eb';
    const doneWord = isPickup(row) ? 'Picked up' : 'Delivered';
    return {
        waypointLabel: row.mark === 'done' ? '✓' : row.label,
        waypointColor: color,
        ...(row.mark === 'ahead' ? { isOutlined: true } : {}),
        isOn: isOpen,
        caption: {
            title: row.name,
            ...(row.mark === 'done'
                ? { note: [doneWord, row.time].filter(Boolean).join(' '), tone: 'ok' }
                : row.time
                  ? {
                        line: row.mark === 'next' ? `Next, ${row.time}` : row.time,
                        ...(['critical', 'warn'].includes(row.noteTone) || row.note === 'in window' ? { note: row.note, tone: row.noteTone } : {}),
                    }
                  : { line: row.window ?? null }),
        },
    };
}

/** What the map says beside the driver: whether they are online, and how old the location is. */
export function driverCaption(driver, tracker = null) {
    const name = driver?.name;
    if (!name) {
        return null;
    }
    const online = driver.online ?? tracker?.online;
    const state = online === false ? 'Offline' : online === true ? 'Online' : null;
    return { title: name, line: [state, ageLine(tracker?.location_age_seconds)].filter(Boolean).join(' · ') };
}
