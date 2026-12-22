import EmberObject from '@ember/object';
import { A } from '@ember/array';
import { tracked } from '@glimmer/tracking';
import routeDraft from './route-draft';

/** What an item is sent with. */
const ITEM_FIELDS = [
    'uuid',
    '_import_id',
    'destination_uuid',
    'name',
    'type',
    'description',
    'internal_id',
    'sku',
    'price',
    'sale_price',
    'declared_value',
    'currency',
    'weight',
    'weight_unit',
    'length',
    'width',
    'height',
    'dimensions_unit',
    'photo_uuid',
    'photo_url',
    'meta',
];

const copyOf = (value) => (value && typeof value === 'object' ? JSON.parse(JSON.stringify(value)) : (value ?? null));
const pick = (record, keys) => Object.fromEntries(keys.map((key) => [key, copyOf(record?.[key])]));

class ItemDraft extends EmberObject {
    toJSON() {
        return pick(this, ITEM_FIELDS);
    }
}

class PayloadDraft extends EmberObject {
    @tracked pickup = null;
    @tracked dropoff = null;
    @tracked return = null;
    @tracked waypoints = A();
    @tracked entities = A();
    @tracked type = null;

    /** As `[longitude, latitude]`, like the payload's own. */
    get payloadCoordinates() {
        return [this.pickup, ...this.get('waypoints').map((stop) => stop.get('place')), this.dropoff]
            .filter((place) => place?.latitude && place?.longitude && !place.hasInvalidCoordinates)
            .map((place) => [place.longitude, place.latitude]);
    }
}

/** What an order holds of its own that its form changes. */
const FIELDS = [
    'customer',
    'customer_uuid',
    'customer_type',
    'facilitator',
    'order_config',
    'order_config_uuid',
    'type',
    'internal_id',
    'driver_assigned',
    'vehicle_assigned',
    'scheduled_at',
    'time_window_start',
    'time_window_end',
    'required_vehicle_type',
    'orchestrator_priority',
    'pod_required',
    'pod_method',
    'adhoc',
    'adhoc_distance',
    'adhoc_strategy',
    'notes',
    'dispatched',
    'started',
];

/**
 * An order while it is being edited: a copy with everything its form changes, so the order, the
 * lists and the map that show it stay as they are until it is saved. The form's sections take it
 * for the order itself. Its files are the order's own: those are kept as they are added.
 */
export class OrderDraft extends EmberObject {
    /** Permissions are asked for by it. */
    static modelName = 'order';
    isNew = false;

    @tracked customer = null;
    @tracked customer_uuid = null;
    @tracked customer_type = null;
    @tracked facilitator = null;
    @tracked order_config = null;
    @tracked order_config_uuid = null;
    @tracked type = null;
    @tracked internal_id = null;
    @tracked driver_assigned = null;
    @tracked vehicle_assigned = null;
    @tracked scheduled_at = null;
    @tracked time_window_start = null;
    @tracked time_window_end = null;
    @tracked required_skills = [];
    @tracked required_vehicle_type = null;
    @tracked orchestrator_priority = null;
    @tracked pod_required = false;
    @tracked pod_method = null;
    @tracked adhoc = false;
    @tracked adhoc_distance = null;
    @tracked adhoc_strategy = null;
    @tracked notes = null;
    @tracked meta = {};
    @tracked service_quote_uuid = null;
    @tracked servicable = false;
    @tracked optimized = false;
    @tracked dispatched = false;
    @tracked started = false;
    @tracked cfManager = null;

    get driver() {
        return this.driver_assigned;
    }

    set driver(driver) {
        this.driver_assigned = driver;
    }

    get files() {
        return this.source.files;
    }

    get route() {
        return this.source.route;
    }
}

/**
 * @param {Object} order
 * @param {Array} rows its stops (`stopRows`); those already done are not in the draft
 */
export default function orderDraft(order, rows) {
    const { pickup, dropoff, waypoints, return: back } = routeDraft(order, rows).payload;
    const payload = PayloadDraft.create();
    payload.setProperties({
        pickup,
        dropoff,
        waypoints,
        return: back,
        type: order.payload?.type ?? null,
        entities: A([...(order.payload?.entities ?? [])].map((item) => ItemDraft.create({ ...pick(item, ITEM_FIELDS), uuid: item.uuid ?? item.id }))),
    });

    const draft = OrderDraft.create({ source: order, id: order.id, public_id: order.public_id, tracking: order.tracking });
    draft.setProperties({
        ...Object.fromEntries(FIELDS.map((key) => [key, order[key] ?? null])),
        required_skills: copyOf(order.required_skills) ?? [],
        meta: copyOf(order.meta) ?? {},
        payload,
    });
    return draft;
}
