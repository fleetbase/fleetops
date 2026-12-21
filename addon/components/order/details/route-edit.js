import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { next } from '@ember/runloop';
import { task } from 'ember-concurrency';
import OrderFormCanvasRouteComponent, { kmLine, minuteLine } from '../form/canvas-route';
import { pointOf } from '../../../utils/map-in-view';
import { clock } from '../../../utils/order-dispatch';
import { itemsOf, sendItemTo } from '../../../utils/stop-items';
import { stopMarker, stopsLine } from '../../../utils/order-details';
import { customerFields } from '../../../utils/order-customers';
import { bestInsertIndex, planStops, routeLegs, routeTotals } from '../../../utils/route-plan';
import preparePlaceForSave from '../../../utils/prepare-place-for-save';
import routeDraft, { StopDraft, draftRouteStops, reorderLine, routeChanges, routeInput, strandedItems } from '../../../utils/route-draft';

const ROUTE_COLOR = '#2563eb';
const DONE_COLOR = '#15803d';
const NOW_COLOR = '#7c8aa0';
const APPROACH_LINE = 'edit-route-approach';
const DONE_LINE = 'edit-route-done';
const NOW_LINE = 'edit-route-now';
const PROPOSED_LINE = 'edit-route-proposed';
/** The white edge under a line, as the route itself has one. */
const edgeOf = (id) => `${id}-edge`;
const doneMarker = (index) => `edit-route-done-${index}`;

/**
 * The order's stops, edited where they are listed: drag one to another place in the route, move
 * its pin, take it off, add one, or have the best order worked out. The map and every time follow
 * as it goes. It works on a copy (`routeDraft`): the order and its driver know nothing until the
 * route is saved. Stops already done stay as they are.
 *
 * @arg resource the order
 * @arg stops its rows (`stopRows`)
 * @arg driven the part of the route already driven, as drawn
 * @arg optimizes works out the best order at once
 * @arg isAway the window is minimized: the map is not this route's
 * @arg flyout what is open beside the sheet, for the room it leaves on the map
 * @arg onSaved called with what puts the old route back, once the new one is saved
 * @arg onCancel
 * @arg draft of the whole order, which this is then only the route of: nothing is saved here, and
 *      a stop opens beside the sheet (`onOpenStop`), its flyout as in the new order's form
 * @arg was, itemsLock what the fly-out shows of the changes and of what is locked
 */
export default class OrderDetailsRouteEditComponent extends OrderFormCanvasRouteComponent {
    @service orderActions;
    /** Counts the changes: the draft's own list is not tracked. */
    @tracked revision = 0;

    constructor() {
        super(...arguments);
        this.was = [...this.args.stops];
        this.original = routeInput(this.args.resource, this.was);
        this.draft = this.args.draft ?? routeDraft(this.args.resource, this.was);
    }

    readShape() {
        this.multipleWaypoints = true;
    }

    willDestroy() {
        this.leaveMap();
        super.willDestroy(...arguments);
        // Places made for this route only; the server has its own once it is saved.
        const { pickup, dropoff, waypoints } = this.draft.payload;
        const places = [pickup, dropoff, ...waypoints.map(({ place }) => place)].filter((place) => place?.isNew);
        next(() => places.forEach((place) => !place.isDestroyed && place.unloadRecord()));
    }

    @action async didInsert() {
        if (this.args.isAway) {
            return;
        }
        await this.previewRoute();
        if (this.args.optimizes && this.canOptimize && !this.isDestroying) {
            this.propose.perform();
        }
    }

    // -------------------------------------------------------------------------
    // The stops
    // -------------------------------------------------------------------------

    get order() {
        return this.draft;
    }

    get doneRows() {
        return this.was.filter(({ completed }) => completed);
    }

    get stops() {
        // eslint-disable-next-line no-unused-expressions
        this.revision;
        return draftRouteStops(this.draft, this.was);
    }

    get routePoints() {
        const places = [...this.stops.map(({ place }) => place), this.payload.return];
        return places.filter((place) => place?.hasValidCoordinates).map((place) => ({ place }));
    }

    /** Where the route goes on from: the driver, else the last stop that is done. */
    get startPoint() {
        if (!this.order.started) {
            return null;
        }
        const at = pointOf(this.order.driver_assigned) ?? pointOf(this.doneRows.at(-1)?.place);
        return at ? [at.lat, at.lng] : null;
    }

    timesOf(stop) {
        return stop.record ?? (stop.slot === 'dropoff' ? this.order : {});
    }

    startFor(stops, approach) {
        const [first] = stops;
        const before = this.was.find(({ completed }) => !completed);
        // The first stop is still the one it was: the time known for it holds.
        const isMoved = Number(new Date(this.order.scheduled_at ?? 0)) !== Number(new Date(this.args.resource.scheduled_at ?? 0));
        if (before?.eta && !isMoved && first?.was === before && first.place === before.place) {
            return before.eta;
        }
        const scheduled = this.order.scheduled_at ? new Date(this.order.scheduled_at) : null;
        if (!this.order.started && scheduled > this.drawnAt) {
            return scheduled;
        }
        return new Date(this.drawnAt.getTime() + (approach?.minutes ?? 0) * 60000);
    }

    planOf(stops, route, approach) {
        if (!stops.length || !stops.every(({ place }) => place?.hasValidCoordinates) || (!route && stops.length > 1)) {
            return null;
        }
        const timed = stops.map((stop) => this.timesOf(stop));
        return planStops(this.payload.return ? [...timed, {}] : timed, routeLegs(route), this.startFor(stops, approach));
    }

    planFor(route) {
        return this.planOf(this.stops, route, this.approach);
    }

    get rows() {
        const { plan, stops } = this;
        const ownStops = this.payload.waypoints.length;
        return stops.map((stop, index) => {
            const reached = plan?.[index];
            const { time_window_start: opens, time_window_end: closes } = this.timesOf(stop);
            return {
                ...stop,
                mark: reached?.state === 'late' ? 'late' : index === 0 && this.order.started ? 'next' : 'ahead',
                window: opens || closes ? `${clock(opens) ?? '…'}–${clock(closes) ?? '…'}` : stop.slot === 'pickup' || stop.isPickup ? 'Pickup' : 'No time window',
                time: reached ? clock(reached.arrives) : null,
                note: this.noteFor({ ...stop, isPickup: false }, reached),
                canDrag: Boolean(stop.record) && ownStops > 1,
                canRemove: Boolean(stop.record) && this.was.length > 2 && stops.length + this.doneRows.length > 2,
            };
        });
    }

    get openRow() {
        return this.rows.find(({ key }) => key === this.openStop?.key) ?? null;
    }

    /** How the changes to the stop that is open are named. */
    get openWasKey() {
        return `stop:${this.payload.waypoints.indexOf(this.openStop?.record)}`;
    }

    /** The order was given another time or driver in the rest of its form. */
    @action async orderChanged() {
        await this.findApproach();
        if (!this.isDestroying && !this.args.isAway) {
            this.redraw();
        }
    }

    get stopRows() {
        return this.rows.filter(({ record }) => record);
    }

    get pickupRow() {
        return this.rows.find(({ slot }) => slot === 'pickup') ?? null;
    }

    get dropoffRow() {
        return this.rows.find(({ slot }) => slot === 'dropoff') ?? null;
    }

    get canOptimize() {
        const { stops } = this;
        return this.payload.waypoints.length > 1 && stops.every(({ place }) => place?.hasValidCoordinates) && this.abilities.can('fleet-ops optimize order');
    }

    // -------------------------------------------------------------------------
    // Changing them
    // -------------------------------------------------------------------------

    changed() {
        this.optimized = null;
        this.revision++;
        this.previewRoute();
        if (this.args.draft) {
            this.requestServiceQuoteRefresh('route.changed');
        }
    }

    newStop(place, attributes = {}) {
        return StopDraft.create({ type: 'dropoff', ...customerFields(this.order.customer), ...attributes, place });
    }

    @action setPlace(stop, chosen) {
        const place = preparePlaceForSave(this.store, chosen) ?? null;
        // The order's own items stay as they are until the route is saved; the server takes them along.
        const items = this.args.draft ? itemsOf(stop, this.payload.entities) : [];
        items.forEach((item) => sendItemTo(item, { place }));
        if (stop.record) {
            stop.record.set('place', place);
        } else {
            this.payload.set(stop.slot, place);
        }
        this.changed();
    }

    /** Without a place of its own in the route, a new stop goes where it adds the least. */
    @action addStop(chosen, { type = null, index = null } = {}) {
        if (!chosen) {
            return;
        }
        const place = preparePlaceForSave(this.store, chosen);
        const at = index ?? (place.hasValidCoordinates ? this.insertIndexAt([place.latitude, place.longitude]) : this.stops.length);
        const own = at - (this.payload.pickup ? 1 : 0);
        this.payload.waypoints.insertAt(Math.min(Math.max(0, own), this.payload.waypoints.length), this.newStop(place, { type: type ?? 'dropoff' }));
        this.changed();
    }

    @action removeStop(stop) {
        if (this.openStop?.key === stop.key) {
            this.args.onClose();
        }
        this.payload.waypoints.removeObject(stop.record);
        this.changed();
    }

    insertIndexAt(point) {
        const { startPoint, stops } = this;
        const points = stops.filter(({ place }) => place?.hasValidCoordinates).map(({ place }) => [place.latitude, place.longitude]);
        const index = startPoint ? bestInsertIndex([startPoint, ...points], point) - 1 : bestInsertIndex(points, point);
        const least = this.payload.pickup ? 1 : 0;
        const most = this.payload.dropoff ? stops.length - 1 : stops.length;
        return Math.min(Math.max(index, least), most);
    }

    @action flyoutMoved() {
        if (this.args.draft) {
            this.flyoutChanged();
        } else {
            this.refit();
        }
    }

    get changes() {
        // eslint-disable-next-line no-unused-expressions
        this.revision;
        return routeChanges(this.was, this.draft);
    }

    get stranded() {
        // eslint-disable-next-line no-unused-expressions
        this.revision;
        return strandedItems(this.was, this.draft);
    }

    get changeLine() {
        return this.changes.length ? this.changes.join(', ') : 'No changes yet';
    }

    // -------------------------------------------------------------------------
    // How it goes: now, with a new stop, in another order
    // -------------------------------------------------------------------------

    async approachTo(place) {
        const { startPoint } = this;
        if (!startPoint || !place?.hasValidCoordinates) {
            return null;
        }
        try {
            const route = await this.routeEngine.compute(this.routeEngine.getDisplayEngine('osrm'), [startPoint, [place.latitude, place.longitude]]);
            return { ...routeTotals(route), bounds: route.bounds, coordinates: route.coordinates };
        } catch {
            return null;
        }
    }

    async findApproach() {
        const [first] = this.stops;
        const approach = await this.approachTo(first?.place);
        if (!this.isDestroying && this.stops[0]?.place === first?.place) {
            this.approach = approach;
        }
    }

    factsOf(stops, route, approach) {
        const plan = this.planOf(stops, route, approach);
        const totals = routeTotals(route);
        const last = plan?.[stops.length - 1];
        return {
            plan,
            km: (totals?.km ?? 0) + (approach?.km ?? 0),
            minutes: (totals?.minutes ?? 0) + (approach?.minutes ?? 0),
            late: plan ? plan.filter(({ state }) => state === 'late').length : null,
            done: last ? clock(last.leaves) : null,
        };
    }

    async measure(stops) {
        const points = stops.map(({ place }) => [place.latitude, place.longitude]);
        if (this.payload.return?.hasValidCoordinates) {
            points.push([this.payload.return.latitude, this.payload.return.longitude]);
        }
        const [route, approach] = await Promise.all([this.routeEngine.compute(this.routeEngine.getDisplayEngine('osrm'), points), this.approachTo(stops[0].place)]);
        return { route, approach, ...this.factsOf(stops, route, approach) };
    }

    get facts() {
        const { route, stops } = this;
        return route || stops.length === 1 ? this.factsOf(stops, route, this.approach) : null;
    }

    get toGo() {
        const km = this.facts?.km;
        return km ? kmLine(km) : null;
    }

    get bar() {
        const { facts } = this;
        return facts ? { toGo: kmLine(facts.km), late: facts.late, done: facts.done, isOptimized: Boolean(this.optimized) } : null;
    }

    /** What a stop at the picked point does to the rest of the route. */
    async weighPick(request) {
        const { kind, index, point, address } = this.pick;
        if (kind !== 'add' || index === null) {
            return;
        }
        const { stops } = this;
        const fits = index === 0 ? 'Fits best as the next stop' : `Fits best after stop ${stops[index - 1].label}`;
        this.pick = { ...this.pick, fits };
        const place = { hasValidCoordinates: true, latitude: point.lat, longitude: point.lng, ...address };
        const added = [...stops.slice(0, index), { record: { place }, place }, ...stops.slice(index)];
        try {
            const before = this.facts;
            const after = await this.measure(added);
            if (!this.isPicking(request) || !before) {
                return;
            }
            const late = added
                .map((stop, at) => ({ label: stop.label, name: stop.name, reached: after.plan?.[at] }))
                .filter(({ label, reached }) => label && reached?.state === 'late')
                .map(({ label, name, reached }) => ({ label, name, note: `${minuteLine(-reached.spare)} late` }));
            const more = [after.km - before.km, after.minutes - before.minutes].map((value) => Math.max(0, value));
            this.pick = { ...this.pick, weight: { detour: `+${kmLine(more[0])} · +${minuteLine(more[1])}`, late } };
        } catch {
            // Without a road there is nothing to weigh; the stop can still be added.
        }
    }

    // -------------------------------------------------------------------------
    // The best order
    // -------------------------------------------------------------------------

    get engines() {
        return this.routeOptimization.availableServices;
    }

    async bestOrder(stops, keepsWindows) {
        const { startPoint } = this;
        const { order } = await this.fetch.post(`orders/${this.args.resource.id}/best-route`, {
            keep_windows: keepsWindows,
            from: startPoint ? { latitude: startPoint[0], longitude: startPoint[1] } : null,
            starts_at: (this.order.started ? this.drawnAt : this.startFor(stops, null)).toISOString(),
            stops: stops.map((stop, index) => ({
                id: String(index),
                latitude: stop.place.latitude,
                longitude: stop.place.longitude,
                type: stop.isPickup ? 'pickup' : 'dropoff',
                hold: { pickup: 'first', dropoff: 'last' }[stop.slot] ?? null,
                time_window_start: this.timesOf(stop).time_window_start ?? null,
                time_window_end: this.timesOf(stop).time_window_end ?? null,
                service_time: this.timesOf(stop).service_time ?? 0,
            })),
        });
        return order.map((id) => stops[Number(id)]);
    }

    /** The order an engine finds shortest; it knows of no windows and of no fixed ends. */
    async engineOrder(stops, engine) {
        const { payload } = this;
        const waypoints = [...payload.waypoints];
        const { sortedWaypoints = [] } = await this.routeOptimization.optimize(engine, {
            context: 'edit_order_route',
            order: this.order.started ? this.args.resource : { driver_assigned: null },
            payload,
            waypoints,
            coordinates: waypoints.map(({ place }) => [place.longitude, place.latitude]),
        });
        const sorted = sortedWaypoints.map((record) => stops.find((stop) => stop.record === record)).filter(Boolean);
        const breaks = sorted.some((stop, index) => sorted.slice(index + 1).some((later) => later.isPickup && later.index < stop.index));
        return sorted.length === stops.length && !breaks ? sorted : null;
    }

    /** Works out a better order and shows it beside the one there is. Nothing changes until it is used. */
    @task({ restartable: true }) *propose(mode = 'windows', engine = null) {
        const keepsWindows = mode === 'windows';
        const chosen = engine ?? this.proposal?.engine ?? this.engines[0]?.key ?? null;
        const base = { mode, engine: chosen };
        const { stops } = this;
        this.endPick();
        this.proposal = { ...base, isWorking: true };
        try {
            const hasEnds = stops.some(({ slot }) => slot);
            const sorted = (!keepsWindows && chosen && !hasEnds ? yield this.engineOrder(stops, chosen) : null) ?? (yield this.bestOrder(stops, keepsWindows));
            if (sorted.every((stop, index) => stop === stops[index])) {
                this.proposal = { ...base, isBest: true };
                this.drawProposal();
                return;
            }
            const found = yield this.measure(sorted);
            const labels = stops.map(({ label }) => label);
            const now = this.facts;
            const rows = [
                { key: 'now', label: 'Now', ...now },
                { key: 'then', label: 'Optimized', isNew: true, ...found },
            ].map((row) => ({ ...row, km: kmLine(row.km), minutes: minuteLine(row.minutes) }));
            const doneLine = this.doneRows.length ? `${stopsLine(this.doneRows.map(({ label }) => label))} ${this.doneRows.length > 1 ? 'are' : 'is'} done and not touched.` : null;
            this.proposal = {
                ...base,
                rows,
                line: [reorderLine(stops, sorted), doneLine].filter(Boolean).join(' '),
                sorted,
                route: found.route,
                approach: found.approach,
                reached: sorted.map((stop, index) => ({ key: stop.key, label: labels[index], reached: found.plan?.[index] })),
            };
            this.drawProposal();
        } catch (error) {
            this.clearProposal();
            this.notifications.serverError(error, 'The best order could not be worked out.');
        }
    }

    async drawProposal() {
        this.clearProposalLines();
        await this.redraw();
        const { proposal, route } = this;
        if (proposal?.route && !this.isDestroying) {
            const now = [...(this.approach?.coordinates ?? []), ...(route?.coordinates ?? [])];
            const then = [...(proposal.approach?.coordinates ?? []), ...proposal.route.coordinates];
            this.clearLines(APPROACH_LINE);
            this.mapManager.addPolyline(NOW_LINE, now, { color: NOW_COLOR, weight: 4, dashed: true });
            this.drawLine(PROPOSED_LINE, then, ROUTE_COLOR);
        }
    }

    clearProposalLines() {
        this.clearLines(NOW_LINE, PROPOSED_LINE);
    }

    clearProposal() {
        this.proposal = null;
        this.clearProposalLines();
    }

    @action keepOrder() {
        this.propose.cancelAll();
        this.clearProposal();
        this.redraw();
        this.drawExtras();
    }

    @action applyProposal() {
        const previous = [...this.payload.waypoints];
        const sorted = this.proposal.sorted.map(({ record }) => record).filter(Boolean);
        this.putStops(sorted);
        this.changed();
        this.optimized = { previous };
    }

    @action undoOptimized() {
        this.putStops(this.optimized.previous);
        this.changed();
    }

    // -------------------------------------------------------------------------
    // The map
    // -------------------------------------------------------------------------

    markerFor(index) {
        const stop = this.drawnStops[index];
        if (!stop) {
            return { waypointLabel: 'R', waypointColor: '#c2410c', title: 'Return', caption: { title: 'Return', line: this.payload.return?.name } };
        }
        const proposed = this.proposal?.reached?.find(({ key }) => key === stop.key);
        const reached = proposed ? proposed.reached : this.plan?.[stop.index];
        const label = proposed?.label ?? stop.label;
        const note = this.noteFor({ ...stop, isPickup: false }, reached);
        const isFirst = proposed ? this.proposal.reached[0].key === stop.key : stop.index === 0;
        const row = {
            ...stop,
            label,
            mark: reached?.state === 'late' ? 'late' : isFirst && this.order.started ? 'next' : 'ahead',
            time: reached ? clock(reached.arrives) : null,
            note: note?.text,
            noteTone: note?.tone,
        };
        return {
            ...stopMarker(row),
            title: stop.name,
            zIndexOffset: 2200 - index,
            draggable: !this.proposal,
            onDragEnd: (to) => this.moved(stop, to),
        };
    }

    drawOptions(options = {}) {
        const drawn = super.drawOptions(options);
        // The route there is, is the dashed line then.
        return this.proposal?.route ? { ...drawn, polylineOptions: { styles: [{ color: NOW_COLOR, weight: 1, opacity: 0 }] } } : drawn;
    }

    drawLine(id, points, color) {
        this.mapManager.addPolyline(edgeOf(id), points, { color: '#ffffff', weight: 9 });
        this.mapManager.addPolyline(id, points, { color, weight: 5 });
    }

    clearLines(...ids) {
        ids.forEach((id) => [id, edgeOf(id)].forEach((line) => this.mapManager.removeOverlay(line)));
    }

    drawExtras() {
        this.clearExtras();
        const { approach } = this;
        const { driven } = this.args;
        if (driven?.length > 1) {
            this.drawLine(DONE_LINE, driven, DONE_COLOR);
        }
        if (approach?.coordinates?.length && !this.proposal?.route) {
            this.drawLine(APPROACH_LINE, approach.coordinates, ROUTE_COLOR);
        }
        this.doneRows.forEach((row, index) => {
            const at = pointOf(row.place);
            if (at) {
                this.mapManager.addMarker(doneMarker(index), at.lat, at.lng, { ...this.mapManager.pinOptions({ ...stopMarker(row), title: row.name }), zIndexOffset: 1900 });
            }
        });
    }

    clearExtras() {
        super.clearExtras();
        this.clearLines(APPROACH_LINE, DONE_LINE);
        this.doneRows.forEach((_row, index) => this.mapManager.removeMarker(doneMarker(index)));
    }

    leaveMap() {
        this.endPick();
        this.clearProposal();
        this.clearExtras();
        this.replaceControl(null);
    }

    /** Minimized and back: the map is everyone's meanwhile. */
    @action awayChanged() {
        if (this.args.isAway) {
            this.leaveMap();
        } else {
            this.previewRoute();
        }
    }

    // -------------------------------------------------------------------------
    // Saving
    // -------------------------------------------------------------------------

    @task({ drop: true }) *save() {
        try {
            yield this.orderActions.putRoute(this.args.resource, routeInput(this.args.resource, this.was, this.draft));
            yield this.args.onSaved(this.original);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
