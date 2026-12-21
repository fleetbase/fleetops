import { clock, humanize, toDate } from './order-dispatch';
import { minutesLine } from './order-details';
import { driverSkills, vehicleTypes } from './fleet-ops-options';

/**
 * What the assign fly-outs say about who could take an order, from what the server knows of them
 * (`orders/{id}/candidates`). It never rules anybody out: what does not fit is said in a
 * sentence, and the dispatcher decides.
 */

const kilos = (value) => Number(value).toLocaleString('en', { maximumFractionDigits: 1 });
const named = (options) => (value) => options.find((option) => same(option.value, value))?.label ?? humanize(value);
const typeName = named(vehicleTypes);
export const skillName = named(driverSkills);
const either = (words) => (words.length > 1 ? `${words.slice(0, -1).join(', ')} or ${words.at(-1)}` : (words[0] ?? ''));
const same = (a, b) => String(a).trim().toLowerCase() === String(b).trim().toLowerCase();
/** `a Van`, `an Open truck`. */
const one = (word) => `${/^[aeiou]/i.test(word) ? 'an' : 'a'} ${word}`;
const listed = (words) => (words.length > 1 ? `${words.slice(0, -1).join(', ')} and ${words.at(-1)}` : (words[0] ?? ''));

/** Past this the hours say nothing: it is another city, and the distance says so. */
const FAR_SECONDS = 6 * 3600;
const kmLine = (metres) => (metres < 10000 ? `${(metres / 1000).toFixed(1)} km` : `${Math.round(metres / 1000).toLocaleString('en')} km`);
const minutesOf = (drive) => minutesLine(Math.max(60, drive.seconds) / 60);

/** `5.6 km · 8 min`; `about` when it is a straight line rather than the road. */
export function driveLine(drive) {
    if (!drive) {
        return null;
    }
    return [kmLine(drive.metres), drive.seconds > FAR_SECONDS ? null : `${drive.is_estimate ? 'about ' : ''}${minutesOf(drive)}`].filter(Boolean).join(' · ');
}

/** The weight on board once the order is on it, and whether that is too much. */
export function loadAfter(carrying, capacity, needs) {
    const total = Number(carrying ?? 0) + Number(needs.weight_kg ?? 0);
    if (!total && !capacity) {
        return { line: null, over: 0 };
    }
    return { line: capacity ? `${kilos(total)} of ${kilos(capacity)} kg` : `${kilos(total)} kg`, over: capacity && total > capacity ? total - capacity : 0 };
}

/** When they would reach the first stop if they left now, against its window. */
export function reach(drive, needs, now = new Date()) {
    if (!drive) {
        return null;
    }
    const at = new Date(now.getTime() + drive.seconds * 1000);
    const from = toDate(needs.window_start);
    const to = toDate(needs.window_end);
    const isLate = Boolean(to && at > to);
    const note = isLate ? 'after its window' : from && at < from ? 'before its window' : from || to ? 'in window' : null;
    return { at, isLate, line: [clock(at), note].filter(Boolean).join(', ') };
}

const typesOf = (needs) => needs.vehicle_types ?? [];

function typeProblem(vehicle, needs) {
    const types = typesOf(needs);
    if (!types.length || types.some((type) => vehicle?.type && same(vehicle.type, type))) {
        return null;
    }
    const wanted = `The order asks for ${one(either(types.map(typeName)))}`;
    if (!vehicle) {
        return `${wanted}, and they have no vehicle.`;
    }
    return vehicle.type ? `${wanted}, and this is ${one(typeName(vehicle.type))}.` : `${wanted}, and this vehicle has no type set.`;
}

const overLine = (over) => `That is ${kilos(over)} kg more than it carries.`;

export function driverRow(driver, needs = {}, now = new Date()) {
    const { vehicle, job, drive } = driver;
    const load = loadAfter(driver.carrying_kg, vehicle?.capacity_kg, needs);
    // With a job at hand they do not leave now, so no arrival is promised.
    const arrival = job || !driver.online ? null : reach(drive, needs, now);
    const freeAt = toDate(job?.free_at);
    const closes = toDate(needs.window_end);
    const isBusyTooLong = Boolean(freeAt && closes && freeAt > closes);
    const isTooLate = isBusyTooLong || arrival?.isLate === true;
    const missing = (needs.skills ?? []).filter((skill) => !(driver.skills ?? []).some((has) => same(has, skill)));
    const ends = toDate(driver.shift_ends_at);
    const problems = [
        missing.length ? `They do not have ${listed(missing.map(skillName))}.` : null,
        typeProblem(vehicle, needs),
        load.over ? overLine(load.over) : null,
        arrival?.isLate ? `They miss the first stop’s window, which closes at ${clock(closes)}.` : null,
        isBusyTooLong ? `They finish ${job.tracking} at about ${clock(freeAt)}, after the first stop’s window.` : null,
        ends && ends <= now ? `Their shift ended at ${clock(ends)}.` : null,
    ].filter(Boolean);
    const met = [...(needs.skills ?? []).map(skillName), typesOf(needs).length && vehicle?.type ? one(typeName(vehicle.type)) : null].filter(Boolean);
    const when = !driver.online ? 'offline' : driver.on_break ? 'on a break' : freeAt ? `free at about ${clock(freeAt)}` : job ? `on ${job.tracking}` : 'free';

    // No distance: they have not shared where they are, or there is no first stop to measure to yet.
    const away = driver.location ? null : 'No location';

    return {
        id: driver.id,
        name: driver.name,
        firstName: String(driver.name ?? '').split(' ')[0],
        location: driver.location,
        metres: drive?.metres ?? null,
        vehicle: vehicle ?? null,
        carrying: Number(driver.carrying_kg ?? 0),
        line: [driver.online ? 'Online' : 'Offline', driver.online ? when : null, vehicle?.plate ?? vehicle?.name ?? 'no vehicle'].filter(Boolean).join(' · '),
        /** The vehicle first, where the driver is being picked for it. */
        vehicleLine: [vehicle ? [vehicle.plate ?? vehicle.name, vehicle.type ? typeName(vehicle.type) : null].filter(Boolean).join(', ') : 'No vehicle', when].join(' · '),
        skills: (driver.skills ?? []).map(skillName),
        short: !driver.online ? 'Offline' : isTooLate ? 'Too late' : drive ? (drive.seconds > FAR_SECONDS ? kmLine(drive.metres) : minutesOf(drive)) : away,
        isQuiet: !driver.online || isTooLate || !drive,
        note: when,
        isFree: Boolean(driver.online && !driver.on_break && !job),
        canDo: !problems.length,
        problems,
        fits: !problems.length && met.length ? `Has ${listed(met)}, as the order asks.` : null,
        facts: [
            { label: 'To the first stop', value: driveLine(drive) ?? away },
            { label: 'Free at', value: freeAt ? `about ${clock(freeAt)}` : null },
            { label: 'Reaches it', value: arrival?.line ?? null },
            { label: 'Orders in hand', value: driver.open_orders ? String(driver.open_orders) : null },
            { label: 'Load after', value: load.line },
            { label: 'Works until', value: ends ? clock(ends) : null },
        ].filter(({ value }) => value),
    };
}

export function vehicleRow(vehicle, needs = {}) {
    const load = loadAfter(vehicle.carrying_kg, vehicle.capacity_kg, needs);
    const type = vehicle.type ? typeName(vehicle.type) : null;
    const problems = [typeProblem(vehicle, needs), load.over ? overLine(load.over) : null].filter(Boolean);
    const name = vehicle.plate && vehicle.name && !vehicle.name.includes(vehicle.plate) ? `${vehicle.plate} · ${vehicle.name}` : (vehicle.name ?? vehicle.plate);

    return {
        id: vehicle.id,
        name,
        firstName: vehicle.plate ?? vehicle.name,
        /** On its pin: plates begin alike, so the last digits. */
        mark: /(\d{1,2})\D*$/.exec(vehicle.plate ?? vehicle.name ?? '')?.[1] ?? null,
        location: vehicle.location,
        metres: vehicle.drive?.metres ?? null,
        line: [type ?? 'No type', vehicle.driver ? `with ${vehicle.driver.name}` : 'nobody has it'].join(' · '),
        short: problems.length ? (load.over ? 'Too heavy' : 'Wrong type') : vehicle.driver ? 'In use' : 'Free',
        isQuiet: Boolean(vehicle.driver || problems.length),
        note: vehicle.driver ? `with ${vehicle.driver.name}` : 'free',
        isFree: !vehicle.driver,
        canDo: !problems.length,
        problems,
        remark: vehicle.driver ? `${vehicle.driver.name} has it. Assigning it here does not take it from them.` : null,
        fits: !problems.length && typesOf(needs).length ? `It is ${one(typeName(vehicle.type))}, as the order asks.` : null,
        facts: [
            { label: 'Load after', value: load.line },
            { label: 'To the first stop', value: driveLine(vehicle.drive) },
            { label: 'Orders in hand', value: vehicle.open_orders ? String(vehicle.open_orders) : null },
        ].filter(({ value }) => value),
    };
}

/** Which one is open to begin with: the one it has, else the first that is free and fits. */
export function firstChoice(rows, currentId = null) {
    return (rows.find(({ id }) => id === currentId) ?? rows.find(({ isFree, canDo }) => isFree && canDo) ?? rows.find(({ canDo }) => canDo) ?? rows[0])?.id ?? null;
}

export function filterRows(rows, filter) {
    return rows.filter((row) => (filter === 'free' ? row.isFree : filter === 'fits' ? row.canDo : true));
}
