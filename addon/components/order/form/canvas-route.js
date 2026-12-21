import OrderFormRouteComponent from './route';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { cancel, later, schedule } from '@ember/runloop';
import { task } from 'ember-concurrency';
import Point from '@fleetbase/fleetops-data/utils/geojson/point';
import { MAP_OBSTACLES } from '../../../services/map-manager';
import { customerFields, settleCustomers, setOrderCustomer, stopCustomers } from '../../../utils/order-customers';
import { itemTotals } from '../../../utils/item-quantity';
import { draftStops, itemsOf, sendItemTo } from '../../../utils/stop-items';
import { bestInsertIndex, kmBetween, moveToDay, planStops, routeLegs, routeTotals } from '../../../utils/route-plan';
import { pointOf } from '../../../utils/map-in-view';
import addressAt, { ADDRESS_KEYS } from '../../../utils/address-at';
import layoutMarkerCaptions from '../../../utils/marker-captions';
import preparePlaceForSave from '../../../utils/prepare-place-for-save';
import { clock } from './canvas-schedule';

const ROUTE_COLOR = '#2563eb';
const PICKUP_COLOR = '#15803d';
const MUTED_COLOR = '#64748b';
const APPROACH_LINE = 'new-order-approach';
const OPTIMIZED_LINE = 'new-order-optimized';
const MOVED_LINE = 'new-order-moved';
const DRIVER_MARKER = 'new-order-driver';
const ADHOC_CIRCLE = 'new-order-adhoc';
const PICKED_MARKER = 'new-order-picked';
/** With more stops than this the map shows numbers only. */
const CAPTION_LIMIT = 12;
/** How far a pin can be nudged and still be at the same address. */
const SAME_ADDRESS_KM = 0.15;
const SAVED_PLACE_KM = 0.1;
const ITEM_FIELDS = ['name', 'type', 'description', 'weight', 'weight_unit', 'length', 'width', 'height', 'dimensions_unit', 'declared_value', 'currency', 'sku'];
const CARRIED_FIELDS = ['type', 'service_time', 'notes', 'pod_method', 'pod_required'];

export const kmLine = (km) => `${km.toFixed(1)} km`;
export const minuteLine = (minutes) => (minutes >= 90 ? `${Math.floor(minutes / 60)} h ${Math.round(minutes % 60)} min` : `${Math.max(1, Math.round(minutes))} min`);
const initialsOf = (name) =>
    String(name ?? '')
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => part.charAt(0).toUpperCase())
        .join('');

/**
 * F1 · The route: a pickup and a drop-off, or any number of stops, each a line that opens beside
 * the sheet. The map draws it with the time each stop is reached, and is used to choose and move
 * places: click it to pick one, drag a marker to correct one.
 *
 * - `@flyout`: `{ kind: 'stop', stop: key }` when a stop is open; `@onOpenStop(key)`, `@onClose`
 * - `@onReady(this)`: the form copies another order's stops through it
 */
export default class OrderFormCanvasRouteComponent extends OrderFormRouteComponent {
    @service fetch;
    @service abilities;
    @service modalsManager;
    /** What is being chosen on the map; see `startPick`. */
    @tracked pick = null;
    /** A shorter order of the stops, until it is applied or turned down. */
    @tracked proposal = null;
    /** What applying one saved, with the order to go back to. */
    @tracked optimized = null;
    @tracked approach = null;
    @tracked isDrawing = false;
    @tracked hasNoRoute = false;
    @tracked returnsToStart = false;
    @tracked drawnAt = new Date();
    #draw = 0;
    #pickRequest = 0;
    #refit = null;

    constructor() {
        super(...arguments);
        this.readShape();
        this.args.onReady?.(this);
        window.addEventListener('resize', this.refit);
    }

    /** Whether it is a pickup and a drop-off or a list of stops, and whether it ends where it began. */
    readShape() {
        const payload = this.args.resource?.payload;
        const hasStops = (payload?.waypoints?.length ?? 0) > 0;
        this.multipleWaypoints = hasStops;
        this.returnsToStart = hasStops && Boolean(payload.return) && payload.return === payload.waypoints[0]?.place;
    }

    willDestroy() {
        this.#draw++;
        cancel(this.#refit);
        window.removeEventListener('resize', this.refit);
        this.stopPicking();
        this.clearExtras();
        this.mapManager.off('moveend', this.layoutCaptions);
        super.willDestroy(...arguments);
    }

    @action didInsert() {
        if (this.coordinates.length) {
            this.previewRoute();
        }
    }

    get order() {
        return this.args.resource;
    }

    get payload() {
        return this.order.payload;
    }

    // -------------------------------------------------------------------------
    // Stops and when they are reached
    // -------------------------------------------------------------------------

    get stops() {
        return draftStops(this.order, this.multipleWaypoints);
    }

    get openStop() {
        return this.args.flyout?.kind === 'stop' ? (this.stops.find(({ key }) => key === this.args.flyout.stop) ?? null) : null;
    }

    get startsAt() {
        const scheduled = this.order.scheduled_at ? new Date(this.order.scheduled_at) : null;
        return scheduled && scheduled > this.drawnAt ? scheduled : new Date(this.drawnAt.getTime() + (this.approach?.minutes ?? 0) * 60000);
    }

    planFor(route) {
        const stops = this.stops;
        if (!route || !stops.every(({ place }) => place?.hasValidCoordinates)) {
            return null;
        }
        const timed = stops.map(({ record, slot }) => record ?? (slot === 'dropoff' ? this.order : {}));
        return planStops(this.payload.return ? [...timed, {}] : timed, routeLegs(route), this.startsAt);
    }

    get plan() {
        return this.planFor(this.route);
    }

    noteFor(stop, reached) {
        if (!reached) {
            return null;
        }
        if (stop.isPickup && reached.state !== 'late') {
            return Number(stop.record?.service_time) > 0 ? { text: `leaves ${clock(reached.leaves)}`, tone: 'muted' } : null;
        }
        return {
            late: { text: `${minuteLine(-reached.spare)} late`, tone: 'critical' },
            tight: { text: `${reached.spare} min to spare`, tone: 'warn' },
            ok: { text: 'in window', tone: 'ok' },
            free: null,
        }[reached.state];
    }

    get rows() {
        const { plan, stops } = this;
        const legs = routeLegs(this.route);
        const entities = this.payload.entities;
        const customers = stopCustomers(this.order);
        const isPerStop = customers.length > 1;
        const pickups = stops.filter(({ isPickup }) => isPickup).length;

        return stops.map((stop, index) => {
            const { record, slot, place } = stop;
            const own = itemsOf(stop, entities);
            const items = stop.isPickup && !own.length && pickups === 1 ? itemTotals(entities) : itemTotals(own);
            const verb = stop.isPickup ? 'Pick up' : 'Drop';
            const timed = record ?? (slot === 'dropoff' ? this.order : null);
            const window = timed?.time_window_start || timed?.time_window_end ? `${clock(timed.time_window_start) || '…'}–${clock(timed.time_window_end) || '…'}` : null;
            const does = items.count ? `${verb} ${items.countLine}` : stop.isPickup ? 'Pickup' : 'Drop-off';
            const customer = customers.findIndex(({ stops: numbers }) => numbers.includes(index + 1));
            const leg = plan && index < stops.length - 1 ? legs[index] : null;

            return {
                ...stop,
                title: place ? stop.name : slot ? `Choose the ${slot === 'pickup' ? 'pickup' : 'drop-off'}` : 'Choose a place',
                role: slot ? (slot === 'pickup' ? 'Pickup' : 'Drop-off') : null,
                line: isPerStop ? does : [slot && !items.count ? null : does, window].filter(Boolean).join(' · '),
                customer: isPerStop && customer >= 0 ? { name: customers[customer].customer?.name, tone: customer % 5 } : null,
                time: plan ? clock(plan[index].arrives) : null,
                note: this.noteFor(stop, plan?.[index]),
                leg: leg ? `${kmLine(leg.km)} · ${minuteLine(leg.minutes)}` : null,
                isOpen: this.openStop?.key === stop.key,
                needsPlace: !place,
            };
        });
    }

    get totals() {
        return routeTotals(this.route);
    }

    get routeSummary() {
        return this.totals ? `${kmLine(this.totals.km)} · ${minuteLine(this.totals.minutes)}` : null;
    }

    /** Below the map's left corner: how far, how long, and when the last stop is done. */
    get bar() {
        if (!this.totals) {
            return null;
        }
        const last = this.plan?.at(-1);
        const ring = this.order.adhoc ? this.adhocRing : null;
        return {
            distance: kmLine(this.totals.km),
            driving: minuteLine(this.totals.minutes),
            done: last ? clock(last.leaves) : null,
            saved: this.optimized ? `saves ${this.optimized.saves}` : null,
            ring: ring ? `${ring.metres.toLocaleString()} m` : null,
            free: ring ? `${ring.free} free ${ring.free === 1 ? 'driver' : 'drivers'}` : null,
        };
    }

    get backLeg() {
        const legs = routeLegs(this.route);
        const leg = this.returnsToStart && legs.length === this.stops.length ? legs.at(-1) : null;
        return leg ? `+${kmLine(leg.km)}` : null;
    }

    get canOptimize() {
        return this.multipleWaypoints && this.stops.length >= 3 && this.stops.every(({ place }) => place?.hasValidCoordinates);
    }

    // -------------------------------------------------------------------------
    // Changing the stops
    // -------------------------------------------------------------------------

    /** After any change to which stops there are, or where. */
    changed(reason) {
        settleCustomers(this.order);
        if (this.returnsToStart) {
            this.payload.set('return', this.payload.waypoints[0]?.place ?? null);
        }
        this.optimized = null;
        this.previewRoute();
        this.requestServiceQuoteRefresh(reason);
    }

    newStop(place, attributes = {}) {
        const record = this.store.createRecord('waypoint', { type: 'dropoff', ...customerFields(this.order.customer), ...attributes });
        this.putPlace(record, place);
        return record;
    }

    putPlace(record, place) {
        record.setProperties({
            place,
            street1: place?.street1,
            street2: place?.street2,
            city: place?.city,
            province: place?.province,
            postal_code: place?.postal_code,
            country: place?.country,
            location: place?.location,
        });
    }

    /** A stop's place, with its items following it there. */
    @action setPlace(stop, chosen) {
        const place = preparePlaceForSave(this.store, chosen) ?? null;
        const items = itemsOf(stop, this.payload.entities);
        if (stop.record) {
            this.putPlace(stop.record, place);
        } else {
            this.payload.set(stop.slot, place);
        }
        items.forEach((item) => sendItemTo(item, { place }));
        this.changed('route.place.changed');
    }

    @action setReturn(place) {
        this.payload.set('return', preparePlaceForSave(this.store, place) ?? null);
        this.changed('route.return.changed');
    }

    /** The first stop is where the goods are collected; the rest are drops. */
    @action addStop(chosen, { type = null, index = null } = {}) {
        if (!chosen) {
            return;
        }
        const { waypoints } = this.payload;
        const record = this.newStop(preparePlaceForSave(this.store, chosen), { type: type ?? (waypoints.length ? 'dropoff' : 'pickup') });
        if (index === null || index >= waypoints.length) {
            waypoints.pushObject(record);
        } else {
            waypoints.insertAt(index, record);
        }
        this.changed('route.waypoint.added');
    }

    @action addStopFromSearch(place) {
        this.addStop(place);
    }

    /** The next stop, or the first of the two addresses that is still empty. */
    takePlace(place) {
        if (this.multipleWaypoints) {
            this.addStop(place);
            return;
        }
        const empty = this.stops.find((stop) => !stop.place);
        if (empty) {
            this.setPlace(empty, place);
        }
    }

    /** A place that is not saved yet, made as the next stop. */
    @action createStop(term) {
        this.args.onCreate({ what: 'place', use: this.addStopFromSearch, saveLabel: `Save and add as stop ${this.stops.length + 1}` }, term);
    }

    @action removeStop(stop) {
        if (this.openStop?.key === stop.key) {
            this.args.onClose();
        }
        itemsOf(stop, this.payload.entities).forEach((item) => sendItemTo(item, null));
        if (stop.record) {
            this.payload.waypoints.removeObject(stop.record);
        } else {
            this.payload.set(stop.slot, null);
        }
        this.changed('route.waypoint.removed');
    }

    @action duplicateStop(stop) {
        const { record } = stop;
        const copy = this.newStop(record.place, {
            ...customerFields(record.customer),
            ...Object.fromEntries([...CARRIED_FIELDS, 'time_window_start', 'time_window_end'].map((key) => [key, record[key]])),
        });
        this.payload.waypoints.insertAt(stop.index + 1, copy);
        this.changed('route.waypoint.added');
        this.args.onOpenStop(copy);
    }

    @action setStopType(stop, type) {
        stop.record.set('type', type);
        this.redraw();
        this.requestServiceQuoteRefresh('route.waypoint.type.changed');
    }

    @action sortStops({ sourceList, sourceIndex, targetList, targetIndex }) {
        if (sourceList === targetList && sourceIndex === targetIndex) {
            return;
        }
        const item = sourceList.objectAt(sourceIndex);
        sourceList.removeAt(sourceIndex);
        targetList.insertAt(targetIndex, item);
        this.changed('route.waypoints.reordered');
    }

    @action toggleReturn(isOn) {
        this.returnsToStart = isOn;
        this.payload.set('return', null);
        this.changed('route.return.changed');
    }

    /** The two addresses become the first two stops, and back. Going back drops the others, so it asks. */
    @action setMode(isMultiple) {
        if (isMultiple === this.multipleWaypoints) {
            return;
        }
        if (isMultiple) {
            const { pickup, dropoff } = this.payload;
            const { time_window_start, time_window_end } = this.order;
            this.payload.setProperties({ pickup: null, dropoff: null });
            this.multipleWaypoints = true;
            if (pickup) {
                this.payload.waypoints.pushObject(this.newStop(pickup, { type: 'pickup' }));
            }
            if (dropoff) {
                this.payload.waypoints.pushObject(this.newStop(dropoff, { time_window_start, time_window_end }));
            }
            this.finishMode();
            return;
        }

        const dropped = this.stops.length - 2;
        if (dropped > 0) {
            this.modalsManager.confirm({
                title: 'Keep the first two stops?',
                body: `Pickup and drop-off has two addresses. The other ${dropped === 1 ? 'stop is' : `${dropped} stops are`} removed from this order.`,
                acceptButtonText: 'Keep the first two',
                confirm: (modal) => {
                    modal.done();
                    this.keepTwo();
                },
            });
            return;
        }
        this.keepTwo();
    }

    keepTwo() {
        const [first, second, ...others] = this.stops;
        const { entities, waypoints } = this.payload;
        setOrderCustomer(this.order, this.order.customer);
        others.forEach((stop) => itemsOf(stop, entities).forEach((item) => sendItemTo(item, second ?? null)));
        const { time_window_start: start, time_window_end: end } = second?.record ?? {};
        waypoints.clear();
        this.multipleWaypoints = false;
        this.returnsToStart = false;
        this.payload.setProperties({ pickup: first?.place ?? null, dropoff: second?.place ?? null, return: null });
        if (start || end) {
            this.order.setProperties({ time_window_start: start ?? null, time_window_end: end ?? null });
        }
        this.finishMode();
    }

    finishMode() {
        this.args.onMode?.(this.multipleWaypoints);
        this.args.onClose();
        this.changed('route.waypoints.toggled');
    }

    /** An imported file fills in the stops; the form follows it. */
    @action followPayload() {
        const hasStops = (this.payload?.waypoints?.length ?? 0) > 0;
        if (hasStops && !this.multipleWaypoints) {
            this.multipleWaypoints = true;
            this.args.onMode?.(true);
            this.previewRoute();
        }
    }

    /** Copies another order's stops and items: the places, customers, times of day, proof and notes. */
    async copyFrom(order, parts = ['stops', 'items']) {
        const payload = await order.payload;
        const entities = [...((await payload?.entities) ?? [])];
        const waypoints = [...(payload?.waypoints ?? [])];
        const day = this.order.scheduled_at ?? new Date();
        const takesStops = parts.includes('stops');

        this.args.onClose();
        if (takesStops) {
            this.payload.waypoints.clear();
            this.returnsToStart = false;
            this.multipleWaypoints = waypoints.length > 0;
            this.args.onMode?.(this.multipleWaypoints);
            this.payload.setProperties({ pickup: payload.pickup ?? null, dropoff: payload.dropoff ?? null, return: payload.return ?? null });

            waypoints.forEach((waypoint) => {
                const customer = parts.includes('customer') || !this.order.customer ? (waypoint.customer ?? this.order.customer) : this.order.customer;
                this.payload.waypoints.pushObject(
                    this.newStop(waypoint.place, {
                        ...customerFields(customer),
                        ...Object.fromEntries(CARRIED_FIELDS.map((key) => [key, waypoint[key]])),
                        time_window_start: moveToDay(waypoint.time_window_start, day),
                        time_window_end: moveToDay(waypoint.time_window_end, day),
                    })
                );
            });
        }
        if (parts.includes('items')) {
            // Where an item goes is one of the stops it came with.
            const kept = takesStops ? [...ITEM_FIELDS, 'destination_uuid'] : ITEM_FIELDS;
            this.payload.entities.clear();
            entities.forEach((entity) => {
                const quantity = entity.meta?.quantity;
                this.payload.entities.pushObject(
                    this.store.createRecord('entity', { ...Object.fromEntries(kept.map((key) => [key, entity[key]])), ...(quantity ? { meta: { quantity } } : {}) })
                );
            });
        }
        this.changed('route.copied');
    }

    // -------------------------------------------------------------------------
    // The map
    // -------------------------------------------------------------------------

    /** Keeps the route in the part of the map no window or fly-out covers. */
    get fit() {
        const free = this.mapManager.visibleStretch(null, 160);
        const left = free ? free.left : 60;
        const right = free ? window.innerWidth - free.right : 60;
        return { paddingTopLeft: [Math.max(0, left) + 56, 110], paddingBottomRight: [Math.max(0, right) + 56, 150], maxZoom: 15, singlePointZoom: 14, panBy: [0, 0] };
    }

    /** The stop each drawn point is, in the order they are drawn; null for the return address. */
    get drawnStops() {
        const stops = this.stops.filter(({ place }) => place?.hasValidCoordinates);
        return this.payload.return?.hasValidCoordinates ? [...stops, null] : stops;
    }

    markerFor(index, route) {
        const stop = this.drawnStops[index];
        if (!stop) {
            // Going back to the first stop: its marker is there already.
            return this.returnsToStart ? null : { waypointLabel: 'R', waypointColor: '#c2410c', title: 'Return', caption: { title: 'Return', line: this.payload.return?.name } };
        }
        const reached = this.planFor(route)?.[stop.index];
        const note = this.noteFor(stop, reached);
        const color = stop.isPickup ? PICKUP_COLOR : ROUTE_COLOR;
        return {
            waypointLabel: stop.label,
            waypointColor: color,
            title: stop.name,
            zIndexOffset: 2200 - index,
            isOn: this.openStop?.key === stop.key,
            caption: this.stops.length <= CAPTION_LIMIT ? { title: stop.name, line: reached ? clock(reached.arrives) : null, note: note?.text, tone: note?.tone } : null,
            onClick: () => this.args.onOpenStop(stop.key),
            draggable: true,
            onDragEnd: (to) => this.moved(stop, to),
        };
    }

    drawOptions(options = {}) {
        const line = (color, weight, opacity) => ({ color, weight, opacity, lineCap: 'round', lineJoin: 'round' });
        const isMuted = Boolean(this.proposal);
        return {
            engine: this.routeEngine.getDisplayEngine('osrm'),
            places: this.places,
            markerWaypoints: this.coordinates,
            fitOptions: this.fit,
            polylineOptions: { styles: isMuted ? [line(MUTED_COLOR, 4, 0.75)] : [line('#ffffff', 9, 0.95), line(ROUTE_COLOR, 5, 1)] },
            createMarker: (_point, index, route) => this.markerFor(index, route),
            ...options,
        };
    }

    @action async previewRoute() {
        const draw = ++this.#draw;
        this.endPick();
        this.clearProposal();
        this.route = null;
        this.hasNoRoute = false;
        this.drawnAt = new Date();
        const { coordinates } = this;
        if (!coordinates.length) {
            this.replaceControl(null);
            this.clearExtras();
            return;
        }

        this.isDrawing = true;
        let found = null;
        const [control] = await Promise.all([this.mapManager.addRoutingControl(coordinates, this.drawOptions({ onRouteFound: (route) => (found = route) })), this.findApproach(draw)]);
        if (draw !== this.#draw || this.isDestroying) {
            this.mapManager.removeRoutingControl(control);
            return;
        }

        this.isDrawing = false;
        // The map may not have been there when the form opened; it is once it has drawn a route.
        this.mapManager.off('moveend', this.layoutCaptions);
        this.mapManager.on('moveend', this.layoutCaptions);
        this.replaceControl(control);
        if (found && coordinates.length > 1) {
            this.setRoute(found);
        }
        if (!control) {
            // The routing engine did not answer: the stops are still shown where they are.
            this.hasNoRoute = true;
            const bounds = [
                [Math.min(...coordinates.map(([lat]) => lat)), Math.min(...coordinates.map(([, lng]) => lng))],
                [Math.max(...coordinates.map(([lat]) => lat)), Math.max(...coordinates.map(([, lng]) => lng))],
            ];
            const bare = { engine: null, waypoints: coordinates, coordinates: [], bounds, summary: {}, legs: [] };
            this.replaceControl(await this.mapManager.addRoutingControl(coordinates, this.drawOptions({ route: bare })));
        }
        if (this.approach) {
            this.redraw();
            this.fitRoute();
        }
        this.drawExtras();
        this.layoutCaptions();
    }

    replaceControl(control) {
        if (this.routingControl) {
            this.mapManager.removeRoutingControl(this.routingControl);
        }
        this.routingControl = control;
    }

    /** Draws the same route again, for what its markers say. */
    @action async redraw() {
        const { route } = this;
        if (!route || !this.routingControl) {
            return;
        }
        const draw = this.#draw;
        const control = await this.mapManager.addRoutingControl(this.coordinates, this.drawOptions({ route, position: false }));
        if (draw !== this.#draw || this.isDestroying) {
            this.mapManager.removeRoutingControl(control);
            return;
        }
        this.replaceControl(control);
        this.layoutCaptions();
    }

    /** A fly-out opened or closed: the route moves to what is left of the map. */
    @action flyoutChanged() {
        if (this.isPlacing) {
            this.endPick();
        }
        this.redraw();
        this.refit();
    }

    /** Once the fly-out or the window has settled, so the map's free part is what is left of it. */
    @action refit() {
        cancel(this.#refit);
        this.#refit = later(() => {
            if (this.isDestroying || this.pick || this.isPlacing || !this.coordinates.length) {
                return;
            }
            this.fitRoute();
            this.layoutCaptions();
        }, 220);
    }

    /** The map is showing where a new place goes. */
    get isPlacing() {
        return this.args.flyout?.kind === 'create' && this.args.flyout.what === 'place';
    }

    fitRoute() {
        const all = [this.route?.bounds, this.approach?.bounds].filter(Boolean);
        if (all.length) {
            const bounds = [0, 1].map((corner) => [0, 1].map((axis) => Math[corner ? 'max' : 'min'](...all.map((box) => box[corner][axis]))));
            this.mapManager.positionWaypoints(bounds, { ...this.fit, isBounds: true });
        }
    }

    layoutCaptions = () => {
        // eslint-disable-next-line ember/no-incorrect-calls-with-inline-anonymous-functions
        schedule('afterRender', () => layoutMarkerCaptions(`${MAP_OBSTACLES}, .fleetops-map-hud`));
    };

    /** The way from the driver to the first stop, when a driver is chosen and their position is known. */
    async findApproach(draw = this.#draw) {
        const driver = this.order.adhoc ? null : pointOf(this.order.driver_assigned);
        const [first] = this.coordinates;
        let approach = null;
        if (driver && first) {
            try {
                const route = await this.routeEngine.compute(this.routeEngine.getDisplayEngine('osrm'), [[driver.lat, driver.lng], first]);
                approach = { ...routeTotals(route), bounds: route.bounds, coordinates: route.coordinates, driver: this.order.driver_assigned, at: driver };
            } catch {
                approach = null;
            }
        }
        if (draw === this.#draw && !this.isDestroying) {
            this.approach = approach;
        }
    }

    /** The driver, the schedule or the ad hoc options changed. */
    @action async optionsChanged() {
        await this.findApproach();
        if (!this.isDestroying && this.coordinates.length) {
            this.drawExtras();
            this.redraw();
            this.fitRoute();
        }
    }

    get adhocRing() {
        const metres = Number(this.order.adhoc_distance);
        const [first] = this.coordinates;
        if (!first || !(metres > 0)) {
            return null;
        }
        const free = this.store.peekAll('driver').filter((driver) => {
            const at = driver.online && !driver.current_job_id && !driver.current_job_uuid ? pointOf(driver) : null;
            return at && kmBetween(first, [at.lat, at.lng]) * 1000 <= metres;
        }).length;
        return { first, metres, free };
    }

    drawExtras() {
        this.clearExtras();
        if (this.approach?.coordinates?.length) {
            const { at, coordinates, driver, km, minutes } = this.approach;
            this.mapManager.addPolyline(APPROACH_LINE, coordinates, { color: PICKUP_COLOR, weight: 4, dashed: true });
            this.mapManager.addMarker(DRIVER_MARKER, at.lat, at.lng, {
                ...this.mapManager.pinOptions({
                    waypointLabel: initialsOf(driver.name),
                    waypointColor: MUTED_COLOR,
                    title: driver.name,
                    caption: { title: driver.name, line: `${kmLine(km ?? 0)} · ${minuteLine(minutes ?? 0)} to stop 1` },
                }),
                zIndexOffset: 2100,
            });
        }
        const ring = this.order.adhoc ? this.adhocRing : null;
        if (ring) {
            this.mapManager.addCircle(ADHOC_CIRCLE, ...ring.first, ring.metres, {
                color: PICKUP_COLOR,
                fillOpacity: 0.1,
                weight: 2,
                leafletOptions: { dashArray: '6 6', interactive: false },
            });
        }
    }

    clearExtras() {
        this.mapManager.removeMarker(DRIVER_MARKER);
        [APPROACH_LINE, ADHOC_CIRCLE, MOVED_LINE, OPTIMIZED_LINE].forEach((id) => this.mapManager.removeOverlay(id));
    }

    // -------------------------------------------------------------------------
    // A shorter order
    // -------------------------------------------------------------------------

    /** Asks an engine for a better order and shows both. Nothing changes until it is applied. */
    @task({ drop: true }) *optimize(engine) {
        const current = this.totals;
        const { order, payload } = this;
        const waypoints = [...payload.waypoints];
        try {
            const result = yield this.routeOptimization.optimize(engine, {
                context: 'create_order',
                order,
                payload,
                waypoints,
                coordinates: waypoints.map(({ place }) => [place.longitude, place.latitude]),
            });
            const sorted = result.sortedWaypoints ?? [];
            if (sorted.length !== waypoints.length || sorted.every((waypoint, index) => waypoint === waypoints[index])) {
                this.notifications.info('Your stops are already in the best order.');
                return;
            }
            const points = sorted.map(({ place }) => [place.latitude, place.longitude]);
            if (this.returnsToStart) {
                points.push(points[0]);
            }
            const route = yield this.routeEngine.compute(this.routeEngine.getDisplayEngine('osrm'), points);
            const totals = routeTotals(route);
            const saved = { km: current.km - totals.km, minutes: current.minutes - totals.minutes };
            if (saved.km < 0.1 && saved.minutes < 1) {
                this.notifications.info('Your stops are already in the best order.');
                return;
            }
            this.args.onClose();
            this.proposal = {
                engine: this.routeOptimization.availableServices.find(({ key }) => key === engine)?.name ?? engine,
                sorted,
                saved,
                before: `${kmLine(current.km)} · ${minuteLine(current.minutes)}`,
                after: `${kmLine(totals.km)} · ${minuteLine(totals.minutes)}`,
                saves: [saved.km >= 0.1 ? kmLine(saved.km) : null, saved.minutes >= 1 ? minuteLine(saved.minutes) : null].filter(Boolean).join(' · '),
            };
            yield this.redraw();
            this.mapManager.addPolyline(OPTIMIZED_LINE, route.coordinates, { color: ROUTE_COLOR, weight: 5 });
        } catch (error) {
            this.notifications.error(error?.message ?? this.intl.t('fleet-ops.operations.orders.index.new.route-error'));
        }
    }

    clearProposal() {
        this.proposal = null;
        this.mapManager.removeOverlay(OPTIMIZED_LINE);
    }

    @action keepOrder() {
        this.clearProposal();
        this.redraw();
    }

    @action applyProposal() {
        const { sorted, saves } = this.proposal;
        const previous = [...this.payload.waypoints];
        this.putStops(sorted);
        this.order.set('optimized', true);
        this.changed('route.optimized');
        this.optimized = { previous, saves };
    }

    @action undoOptimized() {
        this.putStops(this.optimized.previous);
        this.order.set('optimized', false);
        this.changed('route.waypoints.reordered');
    }

    putStops(stops) {
        this.payload.waypoints.clear();
        this.payload.waypoints.pushObjects(stops);
    }

    // -------------------------------------------------------------------------
    // Choosing on the map
    // -------------------------------------------------------------------------

    /** Clicks on the map choose the place of `stop`, or of a new stop without one. */
    @action startPick(stop = null) {
        this.endPick();
        if (stop) {
            const at = pointOf(stop.place);
            if (at && !this.mapManager.showInView(stop.place, { zoom: 16 })) {
                this.mapManager.flyTo(at.lat, at.lng, 16);
            }
        } else {
            this.args.onClose();
        }
        this.pick = { kind: stop ? 'stop' : 'add', stop };
        document.documentElement.classList.add('fleetops-is-picking');
        this.mapManager.on('click', this.onMapClick);
    }

    stopPicking() {
        this.#pickRequest++;
        document.documentElement.classList.remove('fleetops-is-picking');
        this.mapManager.off('click', this.onMapClick);
        this.mapManager.removeMarker(PICKED_MARKER);
        this.mapManager.removeOverlay(MOVED_LINE);
    }

    endPick() {
        if (this.pick) {
            this.stopPicking();
            this.pick = null;
        }
    }

    @action cancelPick() {
        this.endPick();
        this.redraw();
        this.fitRoute();
    }

    onMapClick = (event) => {
        const { lat, lng } = event?.latlng ?? {};
        if (Number.isFinite(lat) && Number.isFinite(lng)) {
            this.pickPoint({ lat, lng });
        }
    };

    async pickPoint(point) {
        const request = ++this.#pickRequest;
        const { stop, kind } = this.pick;
        this.pick = { kind, stop, point, isLoading: true };
        this.mapManager.removeMarker(PICKED_MARKER);
        this.mapManager.addMarker(PICKED_MARKER, point.lat, point.lng, {
            ...this.mapManager.pinOptions({ waypointLabel: stop?.label ?? '+', waypointColor: ROUTE_COLOR, isOn: true, title: 'The place you picked' }),
            zIndexOffset: 3000,
            draggable: true,
            onDragEnd: (to) => this.pickPoint(to),
        });

        const [address, saved] = await Promise.all([addressAt(this.fetch, point), this.savedPlaceAt(point)]);
        if (request !== this.#pickRequest || this.isDestroying) {
            return;
        }
        const index = kind === 'add' ? this.insertIndexAt([point.lat, point.lng]) : null;
        this.pick = {
            kind,
            stop,
            point,
            address,
            saved,
            index,
            title: address.street1 || address.address || `${point.lat.toFixed(5)}, ${point.lng.toFixed(5)}`,
            isFirst: kind === 'add' && !this.stops.length,
            fits: index ? `Fits best after stop ${index}` : null,
        };
        this.weighPick?.(request);
    }

    /** Where a new stop at this point goes. */
    insertIndexAt(point) {
        return bestInsertIndex(this.coordinates.slice(0, this.stops.length), point);
    }

    /** Whether this is still the point being looked at. */
    isPicking(request) {
        return request === this.#pickRequest && Boolean(this.pick) && !this.isDestroying;
    }

    /** A saved place within a hundred metres, so the same address is not saved twice. */
    async savedPlaceAt({ lat, lng }) {
        try {
            const places = await this.store.query('place', { nearby: { latitude: lat, longitude: lng, radius: SAVED_PLACE_KM }, limit: 10 });
            const distance = (place) => kmBetween([lat, lng], [place.latitude, place.longitude]);
            const near = [...places].filter((place) => place.hasValidCoordinates && distance(place) <= SAVED_PLACE_KM);
            return near.sort((a, b) => distance(a) - distance(b))[0] ?? null;
        } catch {
            return null;
        }
    }

    @action usePicked(place, type = null) {
        const { kind, stop, address, point, index } = this.pick;
        const chosen = place ?? this.store.createRecord('place', { ...address, location: new Point(point.lng, point.lat) });
        this.endPick();
        if (kind === 'stop') {
            this.setPlace(stop, chosen);
        } else {
            this.addStop(chosen, { type, index });
        }
    }

    // -------------------------------------------------------------------------
    // Moving a marker
    // -------------------------------------------------------------------------

    moved(stop, to) {
        const { place } = stop;
        const from = pointOf(place);
        this.endPick();
        if (place.isNew) {
            // A place nothing else uses yet is simply where it was put.
            place.set('location', new Point(to.lng, to.lat));
            this.changed('route.place.moved');
            if (kmBetween([from.lat, from.lng], [to.lat, to.lng]) > SAME_ADDRESS_KM) {
                this.readdress(place, to);
            }
            return;
        }
        this.pick = { kind: 'moved', stop, to, title: `Pin moved ${Math.round(kmBetween([from.lat, from.lng], [to.lat, to.lng]) * 1000).toLocaleString()} m` };
        this.mapManager.addPolyline(
            MOVED_LINE,
            [
                [from.lat, from.lng],
                [to.lat, to.lng],
            ],
            { color: ROUTE_COLOR, weight: 2, dashed: true }
        );
    }

    /** A pin nudged to the gate keeps its address; one taken down the road gets the address it is at now. */
    async readdress(place, to) {
        const address = await addressAt(this.fetch, to);
        const at = pointOf(place);
        if (this.isDestroying || at?.lat !== to.lat || at?.lng !== to.lng || !Object.keys(address).length) {
            return;
        }
        ADDRESS_KEYS.forEach((key) => place.set(key, address[key] ?? null));
        this.changed('route.place.moved');
    }

    get canMoveSavedPlace() {
        return this.abilities.can('fleet-ops update place');
    }

    /** This order gets the address with its own position; the saved place stays where it is. */
    @action moveForOrder() {
        const { stop, to } = this.pick;
        const { place } = stop;
        const own = new Set(['public_id', 'company_uuid', '_import_id', 'location', 'eta', 'created_at', 'updated_at', 'deleted_at']);
        const attributes = {};
        place.constructor.eachAttribute((name) => {
            if (!own.has(name)) {
                attributes[name] = place[name];
            }
        });
        this.endPick();
        this.setPlace(stop, this.store.createRecord('place', { ...attributes, location: new Point(to.lng, to.lat) }));
    }

    @task({ drop: true }) *moveSavedPlace() {
        const { stop, to } = this.pick;
        const { place } = stop;
        const before = place.location;
        place.set('location', new Point(to.lng, to.lat));
        try {
            yield place.save();
            this.endPick();
            this.changed('route.place.moved');
        } catch (error) {
            place.set('location', before);
            this.notifications.serverError(error);
        }
    }
}
