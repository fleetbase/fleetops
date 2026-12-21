/** What a new order can take from another. Dates, the driver, proof and tracking stay with the old one. */
export const COPY_PARTS = [
    { key: 'type', label: 'Type and options', hint: 'Order type, facilitator, ad hoc, proof, priority, skills and vehicle type' },
    { key: 'customer', label: 'Customer', hint: 'Who the order is for, and whose each stop is' },
    { key: 'stops', label: 'Stops', hint: 'Addresses, times and what the driver should know' },
    { key: 'items', label: 'Items', hint: 'What is moved, with its size and weight' },
    { key: 'notes', label: 'Notes and metadata' },
];

export const ALL_PARTS = COPY_PARTS.map(({ key }) => key);

/** An order's own settings that make sense on another one. */
const OPTION_FIELDS = ['adhoc', 'adhoc_distance', 'adhoc_strategy', 'pod_required', 'pod_method', 'orchestrator_priority', 'required_skills', 'required_vehicle_type'];

/** The values of `type and options`, less what the order has none of. */
export function copiedOptions(order) {
    return Object.fromEntries(
        OPTION_FIELDS.map((key) => [key, order?.[key]])
            .filter(([, value]) => value !== null && value !== undefined)
            .map(([key, value]) => [key, Array.isArray(value) ? [...value] : value])
    );
}

/** Metadata a person gave, not what the system keeps in it. */
export function copiedMeta(meta) {
    return Object.fromEntries(Object.entries(meta && typeof meta === 'object' ? meta : {}).filter(([key]) => !key.startsWith('_')));
}

const nameOf = (place) => place?.name || place?.street1 || place?.address || null;

/** An order in a line: its number, customer, first and last stop, and how many it has. */
export function copySummary(order) {
    const { payload } = order ?? {};
    const places = [payload?.pickup, ...[...(payload?.waypoints ?? [])].map((waypoint) => waypoint?.place ?? waypoint), payload?.dropoff].filter(Boolean);
    const first = nameOf(places[0]);
    const last = places.length > 1 ? nameOf(places[places.length - 1]) : null;
    return {
        number: order?.tracking || order?.public_id || '',
        customer: order?.customer?.name ?? order?.customer_name ?? '—',
        route: [first, last].filter(Boolean).join(' → ') || '—',
        stops: places.length,
    };
}
