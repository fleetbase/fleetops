/** What the new order can make without leaving it, and the records it is made as. */
export const KINDS = {
    customer: [
        { key: 'company', label: 'Company', model: 'vendor', permission: 'fleet-ops create vendor' },
        { key: 'person', label: 'Person', model: 'contact', permission: 'fleet-ops create contact' },
    ],
    facilitator: [
        { key: 'company', label: 'Company', model: 'vendor', permission: 'fleet-ops create vendor' },
        { key: 'person', label: 'Person', model: 'contact', permission: 'fleet-ops create contact' },
        { key: 'carrier', label: 'Carrier', model: null, permission: null },
    ],
    place: [{ key: 'place', label: 'Place', model: 'place', permission: 'fleet-ops create place' }],
};

/** The kinds of `what` the user may make; a carrier is chosen, not made. */
export function kindsFor(what, can) {
    const kinds = KINDS[what].filter(({ permission }) => !permission || can(permission));
    return kinds.some(({ model }) => model) ? kinds : [];
}

/** What was typed fills in the name, or the address when it reads like one. */
export function draftAttributes(what, kind, term = '') {
    const text = String(term ?? '').trim();
    if (kind === 'place') {
        return /\d/.test(text) ? { street1: text } : { name: text || null };
    }
    const own = kind === 'person' ? { type: what === 'customer' ? 'customer' : 'contact' } : { status: 'active' };
    return { ...own, name: text || null };
}

/** What is still missing before it can be saved; null when nothing is. */
export function draftNeeds(kind, record) {
    if (kind === 'place') {
        if (!String(record?.street1 ?? '').trim()) {
            return 'Needs an address';
        }
        return record.hasValidCoordinates ? null : 'Not on the map yet';
    }
    return String(record?.name ?? '').trim() ? null : 'Needs a name';
}
