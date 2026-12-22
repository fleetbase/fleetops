import { format, isToday, isValid } from 'date-fns';
import getCurrency from '@fleetbase/ember-ui/utils/get-currency';

/** What a booking's status is called, and the tone of its pill. */
export const BOOKING_STATUSES = {
    proposed: { label: 'Waiting for a yes', tone: 'warn' },
    skipped: { label: 'Skipped', tone: 'info' },
    unanswered: { label: 'No answer yet', tone: 'warn' },
    pending: { label: 'Finding a driver', tone: 'info' },
    in_transit: { label: 'On the way', tone: 'ok' },
    out_for_delivery: { label: 'Out for delivery', tone: 'ok' },
    delivered: { label: 'Delivered', tone: 'ok' },
    exception: { label: 'Problem', tone: 'critical' },
    returned: { label: 'Returned', tone: 'warn' },
    cancelled: { label: 'Cancelled', tone: 'critical' },
};

/** `booking`, when given: a booking still `pending` whose carrier named a driver is no longer looking for one. */
export function bookingStatus(status, booking = null) {
    if (status === 'pending' && booking?.driver?.name) {
        return { label: 'Driver on the way to pickup', tone: 'ok' };
    }
    return BOOKING_STATUSES[status] ?? { label: String(status ?? '—').replace(/_/g, ' '), tone: 'info' };
}

/**
 * How a currency's minor units are kept, as MoneyInput and format-currency keep them: cents for a
 * currency with decimals, whole units for one without (yen, won), so 1 for those and 100 for the rest.
 */
export function minorUnitFactor(currency) {
    const data = currency ? getCurrency(String(currency).toUpperCase()) : null;
    return data && !data.decimalSeparator ? 1 : 100;
}

/** An amount kept in minor units, as money: 1980, "SGD" → "SGD 19.80"; 1980, "JPY" → "JPY 1,980". */
export function carrierMoney(amount, currency) {
    if (amount === null || amount === undefined || amount === '') {
        return '—';
    }
    const factor = minorUnitFactor(currency);
    const value = Number(amount) / factor;
    if (!Number.isFinite(value)) {
        return '—';
    }
    const digits = factor === 1 ? 0 : 2;
    return `${currency ? `${String(currency).toUpperCase()} ` : ''}${value.toLocaleString(undefined, { minimumFractionDigits: digits, maximumFractionDigits: digits })}`;
}

/** What somebody typed as money, in minor units; null when it is empty or no amount. */
export function minorUnits(text, currency) {
    if (text === null || text === undefined || String(text).trim() === '') {
        return null;
    }
    const value = Number(String(text).replace(/,/g, ''));
    return Number.isFinite(value) && value >= 0 ? Math.round(value * minorUnitFactor(currency)) : null;
}

/** Minor units as the text of an amount field. */
export function majorUnits(amount, currency) {
    const factor = minorUnitFactor(currency);
    return amount === null || amount === undefined ? '' : (Number(amount) / factor).toFixed(factor === 1 ? 0 : 2);
}

/** A time a carrier gave: "14:35" today, "21 Dec 14:35" on another day. */
export function carrierTime(value) {
    const date = value ? new Date(value) : null;
    if (!date || !isValid(date)) {
        return '';
    }
    return format(date, isToday(date) ? 'HH:mm' : 'd MMM HH:mm');
}

/** The order as the quote endpoint wants it while it is still being written. */
export function orderDraft(order) {
    const payload = order?.payload;
    // a saved place goes by its id; one picked on the map and not saved yet as its address and point
    const id = (place) => {
        if (!place) {
            return null;
        }
        const saved = place.id ?? place.uuid ?? place.public_id ?? null;
        if (saved) {
            return saved;
        }
        const { name, street1, street2, city, province, postal_code, country, phone, latitude, longitude } = place;
        return Number.isFinite(Number(latitude)) && Number.isFinite(Number(longitude)) ? { name, street1, street2, city, province, postal_code, country, phone, latitude, longitude } : null;
    };
    const waypoints = [...(payload?.waypoints ?? [])].map((waypoint) => id(waypoint?.place ?? waypoint)).filter(Boolean);
    return {
        // the customer's number is the one a driver calls at a drop-off that has none
        customer: order?.customer?.id ?? order?.customer_uuid ?? null,
        pickup: id(payload?.pickup),
        dropoff: id(payload?.dropoff),
        waypoints,
        entities: [...(payload?.entities ?? [])].map((entity) => ({
            name: entity.name,
            description: entity.description,
            weight: entity.weight,
            weight_unit: entity.weight_unit,
            length: entity.length,
            width: entity.width,
            height: entity.height,
            dimensions_unit: entity.dimensions_unit,
            declared_value: entity.declared_value,
        })),
        scheduled_at: order?.scheduled_at ? new Date(order.scheduled_at).toISOString() : null,
        pod_required: Boolean(order?.pod_required),
        pod_method: order?.pod_method ?? null,
        notes: order?.notes ?? null,
    };
}

/** The places of a draft as one string: quotes are asked again when it changes. */
export function draftKey(draft) {
    const place = (one) => (one && typeof one === 'object' ? `${one.latitude},${one.longitude}` : one);
    return [
        place(draft.pickup),
        ...draft.waypoints.map(place),
        place(draft.dropoff),
        draft.scheduled_at,
        draft.entities.length,
        draft.entities.reduce((sum, entity) => sum + (Number(entity.weight) || 0), 0),
    ].join('|');
}

/** Every rate of every offer as one row, the cheapest first, with the cheapest and the soonest marked. */
export function offerRows(offers) {
    const rows = [];
    for (const offer of offers ?? []) {
        for (const rate of offer.rates ?? []) {
            rows.push({ key: `${offer.account}:${rate.service}`, offer, rate });
        }
    }
    rows.sort((a, b) => a.rate.amount - b.rate.amount);
    const timed = rows.filter(({ rate }) => rate.arrives_at);
    const soonest = timed.length ? timed.reduce((best, row) => (new Date(row.rate.arrives_at) < new Date(best.rate.arrives_at) ? row : best)) : null;
    return rows.map((row, index) => ({
        ...row,
        isCheapest: index === 0 && rows.length > 1,
        isSoonest: soonest === row && rows.length > 1,
        cost: carrierMoney(row.rate.amount, row.rate.currency),
        quote: carrierMoney(row.rate.customer_price, row.rate.currency),
        margin: carrierMoney(row.rate.margin, row.rate.currency),
        arrives: carrierTime(row.rate.arrives_at) || (row.rate.transit_days ? `${row.rate.transit_days} d` : '—'),
        // under the name in a card: what the carrier says of the service, else the account it comes from
        about: row.rate.meta?.description || row.offer.name,
        // under the price in a card: when it arrives, else what the carrier noted (the distance)
        when: carrierTime(row.rate.arrives_at) || (row.rate.transit_days ? `${row.rate.transit_days} d` : row.rate.note || ''),
    }));
}
