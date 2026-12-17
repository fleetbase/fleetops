import OrderFormPayloadComponent from './payload';
import { action } from '@ember/object';

/**
 * W1 · Payload: what is moved, grouped under the stop it goes to, read like a
 * manifest. Type, dimensions, weight and declared value are typed in the row;
 * the item dialog (pencil) still has every other field.
 */
export default class OrderFormCanvasPayloadComponent extends OrderFormPayloadComponent {
    get stops() {
        return (this.args.resource.payload?.waypoints ?? []).map((waypoint, index) => ({
            number: index + 1,
            placeId: waypoint.place?.id ?? null,
            label: waypoint.place?.name || waypoint.place?.street1 || `Stop ${index + 1}`,
        }));
    }

    get destinationOptions() {
        return this.stops.filter((stop) => stop.placeId).map((stop) => ({ value: stop.placeId, label: `Stop ${stop.number} · ${stop.label}` }));
    }

    /** Items by the stop they go to, in stop order, then those with no stop yet. */
    get groups() {
        const entities = this.args.resource.payload?.entities ?? [];
        const groups = [];

        for (const stop of this.stops) {
            const items = stop.placeId ? entities.filter((entity) => entity.destination_uuid === stop.placeId) : [];
            if (items.length) {
                groups.push({ key: stop.placeId, number: stop.number, title: `To stop ${stop.number} · ${stop.label}`, items, ...this.totalsOf(items) });
            }
        }

        const placed = new Set(this.stops.map((stop) => stop.placeId).filter(Boolean));
        const rest = entities.filter((entity) => !entity.destination_uuid || !placed.has(entity.destination_uuid));
        if (rest.length) {
            groups.push({ key: 'unassigned', number: null, title: this.stops.length ? 'No stop yet' : 'Items', items: rest, ...this.totalsOf(rest) });
        }

        return groups;
    }

    totalsOf(items) {
        const kg = items.reduce((sum, entity) => sum + (Number(entity.weight) || 0), 0);
        return {
            countLine: `${items.length} ${items.length === 1 ? 'piece' : 'pieces'}${kg > 0 ? ` · ${kg.toFixed(1)} kg` : ''}`,
        };
    }

    get totals() {
        const entities = this.args.resource.payload?.entities ?? [];
        const kg = entities.reduce((sum, entity) => sum + (Number(entity.weight) || 0), 0);
        const declared = entities.reduce((sum, entity) => sum + (Number(entity.declared_value) || 0), 0);
        const currency = entities.find((entity) => entity.currency)?.currency ?? '';
        return {
            line: `${entities.length} ${entities.length === 1 ? 'piece' : 'pieces'}${kg > 0 ? ` · ${kg.toFixed(1)} kg` : ''}`,
            declared: declared > 0 ? `declared ${currency} ${declared.toLocaleString()}`.replace('  ', ' ') : null,
        };
    }

    @action setField(entity, field, event) {
        this.setEntityQuoteField(entity, field, event?.target?.value ?? event);
    }

    @action setDestination(entity, event) {
        entity.destination_uuid = event?.target?.value || null;
        this.requestServiceQuoteRefresh('entity.destination.changed');
    }

    @action setType(entity, option) {
        this.setEntityValue(entity, 'type', option?.value ?? option);
    }
}
