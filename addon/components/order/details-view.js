import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action, get } from '@ember/object';
import { isArray } from '@ember/array';
import { rawTimeout, task } from 'ember-concurrency';
import { OrderDispatch, clock, humanize, initials } from '../../utils/order-dispatch';
import { dayWord, distanceLine, statusWord, stopWords } from '../../utils/manifest-fit';
import CommentSource from '@fleetbase/ember-ui/utils/comment-source';
import { countComments } from '@fleetbase/ember-ui/utils/comment-list';
import { ageLine, codeImage, customersOf, detailFacts, lateAlert, labelsOf, progressOf, proofSections, proofTiles, proofsToCome, stopRows, stopsLine } from '../../utils/order-details';
import { itemTotals } from '../../utils/item-quantity';
import { trackingPath } from '../tracking-page';

/** Times count down between these. */
const TICK_MS = 30 * 1000;
/** Arrival times are asked for again this often while the driver is under way. */
const TRACKER_MS = 60 * 1000;
/** The buttons under the header: past this many, the rest are under More. */
const MOST_BUTTONS = 6;
/** Proofs shown in the sheet itself. */
const PROOF_TILES = 4;

/**
 * Whether the order moved on since its window last loaded. It opens before its history is there,
 * and the history arriving is no news: it is what the server already answered from.
 *
 * @param {{ id: String, status: String, history: Number }} seen
 * @param {{ id: String, status: String, history: Number }} now
 */
export function isNewActivity(seen, now) {
    return seen.id !== now.id || seen.status !== now.status || (seen.history !== now.history && seen.history > 0);
}

/**
 * `Order::DetailsView`: an order on the canvas (V1). One scroll with what matters: how far it has
 * come, which stop will be late, the stops, who it is assigned to, its customers and its facts.
 * Anything long opens beside it, one at a time: a stop, the chat, the activity, the items, the
 * proof and files, the service quote and the pages extensions add.
 *
 * The map behind it shows only this order. Which fly-out is open is the details controller's, as
 * the map's markers open stops too.
 *
 * @arg resource The order
 * @arg controller The details controller
 * @arg isClosed
 */
export default class OrderDetailsViewComponent extends Component {
    @service orderPresentation;
    @service fetch;
    @service abilities;
    @service notifications;
    @service store;
    @service orderChats;
    @service orderActions;
    @service customerActions;
    @service vendorActions;
    @service driverActions;
    @service entityActions;
    @service vehicleActions;
    @tracked proofs = [];
    @tracked nextActivity = null;
    @tracked now = new Date();
    @tracked isEditingNotes = false;
    @tracked notes = '';
    /** The metadata being edited, or null. */
    @tracked metaDraft = null;
    /** `{ manifest, stops, suggestion }`: the manifest it is on. */
    @tracked round = null;
    /** Steps saved here so far. */
    @tracked updates = 0;

    chat = this.orderChats.of(this.args.resource);
    comments = new CommentSource(this.store, this.args.resource, 'fleet-ops:order');

    /** What was on screen when it last loaded. */
    #loadedFor = {};
    #trackedAt = 0;

    constructor() {
        super(...arguments);
        this.chat.hold();
        this.comments.load();
        this.load();
        this.tick.perform();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.chat.letGo();
    }

    // -------------------------------------------------------------------------
    // The order
    // -------------------------------------------------------------------------

    get order() {
        return this.args.resource;
    }

    /** The extension presentation profile applying to this order, if any. */
    get profile() {
        return this.orderPresentation.profileFor(this.order);
    }

    /** The profile's canvas sheet (`{ actions, sections, hidden, launchers }`), or null for the standard sheet. */
    get sheet() {
        return this.orderPresentation.sheetFor(this.order);
    }

    /** Whether a native block of the sheet shows; a profile's sheet may leave some out. Callable from the template. */
    shows = (block) => !this.sheet?.hidden.includes(block);

    get isClosed() {
        return this.args.isClosed === true;
    }

    /** Rebuilt when the order's tracker or payload changes (the getters below read through it). */
    get dispatch() {
        return new OrderDispatch(this.order);
    }

    get stops() {
        return stopRows(this.order, this.dispatch, this.now);
    }

    get progress() {
        return progressOf(this.order, this.dispatch, this.stops, this.isClosed);
    }

    get late() {
        return this.isClosed ? null : lateAlert(this.stops);
    }

    get canUpdate() {
        return !this.isClosed && this.abilities.can('fleet-ops update order');
    }

    // -------------------------------------------------------------------------
    // Fly-outs
    // -------------------------------------------------------------------------

    get flyout() {
        return this.args.controller?.openFlyoutKey ?? null;
    }

    get openStop() {
        return this.stops.find((stop) => `stop:${stop.key}` === this.flyout) ?? null;
    }

    get commentCount() {
        return countComments(this.comments.comments);
    }

    get launchers() {
        const items = itemTotals(this.order?.payload?.entities).count;
        const proofs = this.proofs.length + (this.order?.files?.length ?? 0);
        const { controller } = this.args;
        const own = [
            { key: 'chat', label: 'Chat', icon: 'message', count: this.chat.unread > 99 ? '99+' : this.chat.unread || null, isLoud: true },
            { key: 'activity', label: 'Activity', icon: 'wave-square' },
            { key: 'items', label: 'Items', icon: 'box', count: items || null },
            { key: 'proof', label: 'Proof', icon: 'camera', count: proofs || null },
            { key: 'quote', label: 'Quote', icon: 'coins' },
        ].map((button) => ({
            ...button,
            label: this.sheet?.labels?.[button.key] ?? button.label,
            isOn: this.flyout === button.key || (button.key === 'activity' && controller?.page?.key === 'activity'),
            open: () => controller?.toggleFlyout(button.key),
        }));
        const pages = (controller?.extensionPages ?? []).map((page) => ({
            key: page.key,
            label: page.label,
            icon: page.icon ?? 'puzzle-piece',
            isOn: controller.page?.key === page.key,
            open: () => controller.togglePage(page),
        }));
        // A profile's sheet keeps only the fly-out buttons it names; extension pages always stay.
        const kept = this.sheet?.launchers;
        const all = [...(kept ? own.filter(({ key }) => kept.includes(key)) : own), ...pages];
        if (all.length <= MOST_BUTTONS) {
            return { buttons: all, more: [] };
        }
        return { buttons: all.slice(0, MOST_BUTTONS - 1), more: all.slice(MOST_BUTTONS - 1) };
    }

    get isMoreOn() {
        return this.launchers.more.some(({ isOn }) => isOn);
    }

    /** The driver's Activity rail starts with what comes next. */
    get lead() {
        if (this.isClosed) {
            return [];
        }
        const items = [];
        const next = this.dispatch.nextStop;
        if (this.nextActivity) {
            items.push({
                key: 'next',
                kind: 'next',
                title: this.nextActivity.status ?? humanize(this.nextActivity.code),
                time: 'Up next',
                detail: this.nextActivity.details || null,
            });
        }
        if (this.order?.started && next) {
            const km = this.dispatch.remainingKm;
            items.push({
                key: 'now',
                kind: 'now',
                title: `On the way to ${next.name}`,
                time: 'Now',
                detail: [next.time ? `Expected ${next.time}` : null, km !== null ? `${km} km to go` : null].filter(Boolean).join(' · ') || null,
            });
        }
        return items;
    }

    @action open(key) {
        this.args.controller?.toggleFlyout(key);
    }

    @action openStopRow(stop) {
        this.args.controller?.toggleStop(stop);
    }

    @action showLateStop() {
        this.args.controller?.showStop(this.late.stop);
    }

    /** Write to a customer, or to the driver: the chat opens on their thread. */
    @action message(kind) {
        this.chat.pick(kind);
        this.args.controller?.showFlyout('chat');
    }

    @action messageCustomer(customer) {
        this.message(this.chat.kindFor(customer?.uuid ?? customer?.id));
    }

    // -------------------------------------------------------------------------
    // People
    // -------------------------------------------------------------------------

    get driver() {
        const order = this.order;
        const driver = order?.driver_assigned;
        const name = driver?.name ?? order?.driver_name;
        if (!name) {
            return null;
        }
        const tracker = this.dispatch.tracker?.driver;
        const online = driver?.online ?? tracker?.online;
        const age = ageLine(tracker?.location_age_seconds);
        return {
            name,
            record: driver,
            initials: initials(name),
            phone: driver?.phone || null,
            line: ['Driver', online === true ? 'online' : online === false ? 'offline' : null, age ? `updated ${age}` : null].filter(Boolean).join(' · '),
        };
    }

    /** The vehicle chosen for the order, else the one its driver has. */
    get vehicle() {
        const vehicle = this.order?.vehicle_assigned ?? this.driversVehicle;
        const model = vehicle?.displayName ?? vehicle?.display_name;
        const plate = vehicle?.plate_number;
        const name = plate && model && !model.includes(plate) ? `${plate} · ${model}` : (model ?? plate ?? this.order?.vehicle_name);
        return name ? { name, record: vehicle } : null;
    }

    get driversVehicle() {
        const vehicle = this.order?.driver_assigned?.vehicle;
        return vehicle?.content !== undefined ? vehicle.content : (vehicle ?? null);
    }

    get vehicleLine() {
        if (this.order?.vehicle_assigned) {
            return 'Vehicle · chosen for this order';
        }
        return this.vehicle ? 'Vehicle · the driver’s own' : this.driver ? 'Vehicle · their driver has none' : 'Vehicle · comes with the driver, or choose one';
    }

    /** Out with the drivers nearby, and nobody took it yet. */
    get isOffered() {
        return Boolean(this.order?.adhoc && this.order?.dispatched);
    }

    get manifest() {
        const { manifest, stops = [] } = this.round ?? {};
        return manifest
            ? {
                  ...manifest,
                  title: [manifest.number, dayWord(manifest.date)?.replace(/^To|^Yes/, (start) => start.toLowerCase())].filter(Boolean).join(', '),
                  line: `Manifest · ${statusWord(manifest.status).toLowerCase()}, ${stopWords(stops)} of ${manifest.stop_count}`,
              }
            : null;
    }

    get suggestion() {
        const suggestion = this.round?.suggestion;
        return suggestion && !this.driver && this.flyout !== 'manifest' ? { name: suggestion.driver_name, extra: distanceLine(suggestion.added_distance_m) } : null;
    }

    get facilitator() {
        const facilitator = this.order?.facilitator;
        const name = facilitator?.name ?? this.order?.facilitator_name;
        return name ? { name, record: facilitator, initials: initials(name) } : null;
    }

    get customers() {
        const customers = customersOf(this.order);
        const several = customers.length > 1;
        return customers.map((entry) => {
            const name = entry.customer?.name ?? this.order?.customer_name ?? 'Customer';
            const theirs = stopsLine(entry.stops);
            return {
                ...entry,
                name,
                initials: initials(name),
                phone: entry.customer?.phone || null,
                line: several
                    ? [theirs, entry.isBilled ? 'billed' : 'sees only its own stops'].filter(Boolean).join(' · ')
                    : [entry.customer?.phone, entry.customer?.email].filter(Boolean).join(' · ') || 'For the whole order',
            };
        });
    }

    get hasSeveralCustomers() {
        return this.customers.length > 1;
    }

    get trackingUrl() {
        return this.order?.tracking ? `${window.location.origin}${trackingPath(null, this.order.tracking)}` : null;
    }

    /** One page for everyone: it shows each customer their own stops once they say who they are. */
    @action async copyFact(fact) {
        try {
            await navigator.clipboard.writeText(String(fact.value));
            this.notifications.success(`${fact.label} copied.`);
        } catch {
            this.notifications.warning(`The browser did not allow copying. Select ${fact.value} and copy it.`);
        }
    }

    @action copyTrackingLink() {
        return this.args.controller?.copyTrackingLink();
    }

    @action viewCustomer(customer) {
        const type = String(customer?.customer_type ?? customer?.constructor?.modelName ?? '');
        const actions = type.includes('vendor') ? this.vendorActions : this.customerActions;
        return actions.panel.view(customer);
    }

    @action editDetails() {
        this.args.controller?.editOrder();
    }

    // -------------------------------------------------------------------------
    // The route, proof, codes and labels
    // -------------------------------------------------------------------------

    get canChangeRoute() {
        return this.canUpdate && this.stops.length > 0;
    }

    get canOptimize() {
        return !this.isClosed && this.stops.length > 2 && this.abilities.can('fleet-ops optimize order');
    }

    @action editRoute() {
        this.args.controller?.editRoute();
    }

    @action optimizeRoute() {
        this.args.controller?.optimizeRoute();
    }

    /** At a glance; the fly-out has them all. */
    get proof() {
        const tiles = proofTiles(this.order, this.stops, this.proofs);
        const toCome = this.isClosed ? null : proofsToCome(this.order, this.stops);
        const { sections } = proofSections(this.order, this.stops, this.proofs, this.isClosed);
        const missing = sections.filter(({ isMissing }) => isMissing).map(({ stop }) => stop.label);
        return {
            missing: missing.length ? (this.stops.length > 2 ? `${stopsLine(missing)} ${missing.length > 1 ? 'have' : 'has'} no proof.` : 'There is no proof.') : null,
            tiles: tiles.slice(0, PROOF_TILES),
            more: Math.max(0, tiles.length - PROOF_TILES),
            toCome,
            none: tiles.length || toCome || missing.length ? null : this.isClosed ? 'None was added.' : 'Not asked for on this order.',
        };
    }

    get qrCode() {
        return codeImage(this.order?.tracking_number?.qr_code ?? this.order?.qr_code);
    }

    get barcode() {
        return codeImage(this.order?.tracking_number?.barcode ?? this.order?.barcode);
    }

    get labels() {
        return labelsOf(this.order, this.stops);
    }

    @action printOrderLabel() {
        this.orderActions.viewLabel(this.order);
    }

    @action printEvery(what) {
        this.orderActions.viewEveryLabel(this.order, what);
    }

    @action printStopLabel(id) {
        this.orderActions.viewLabel({ public_id: id });
    }

    // -------------------------------------------------------------------------
    // Facts
    // -------------------------------------------------------------------------

    get facts() {
        return detailFacts(this.order, this.now);
    }

    /** Collect on delivery: the amount is formatted where it is shown. */
    get collect() {
        const payload = this.order?.payload;
        const amount = Number(payload?.cod_amount);
        return amount > 0
            ? { amount, currency: payload.cod_currency ?? get(this.order, 'purchase_rate.service_quote.content')?.currency, method: humanize(payload.cod_payment_method) || null }
            : null;
    }

    get tracking() {
        const { tracker, confidenceWord, nextStop } = this.dispatch;
        if (!tracker || this.isClosed) {
            return null;
        }
        const ends = clock(tracker.eta?.completion_at);
        const late = this.stops.filter(({ mark }) => mark === 'late');
        const warnings = [
            late.length ? `${stopsLine(late.map(({ label }) => label))} ${late.length === 1 ? 'is' : 'are'} late` : null,
            tracker.insights?.is_location_stale ? 'The driver’s location is old' : null,
            tracker.insights?.is_off_route ? 'The driver is off the route' : null,
            tracker.warnings?.includes('missing_driver_location') && this.driver ? 'No location from the driver yet' : null,
        ].filter(Boolean);
        const generated = tracker.generated_at ? (this.now.getTime() - new Date(tracker.generated_at).getTime()) / 1000 : null;
        return {
            confidence: confidenceWord ? { label: `${humanize(confidenceWord)} confidence`, tone: { high: 'ok', medium: 'warn', low: 'critical' }[confidenceWord] } : null,
            age: ageLine(Math.max(0, generated ?? NaN)),
            facts: [
                { key: 'next', label: 'Next stop', value: nextStop ? [nextStop.name, nextStop.time].filter(Boolean).join(', ') : null },
                { key: 'ends', label: 'Finished by', value: ends },
                { key: 'warnings', label: 'Warnings', value: warnings.length ? warnings.join('. ') : null, tone: 'critical', isWide: true },
            ].filter(({ value }) => value),
        };
    }

    get metadata() {
        const meta = this.order?.meta;
        if (!meta || typeof meta !== 'object' || isArray(meta)) {
            return [];
        }
        return Object.entries(meta)
            .filter(([key]) => !key.startsWith('_'))
            .map(([key, value]) => ({ key, value: value !== null && typeof value === 'object' ? JSON.stringify(value) : String(value ?? '') }));
    }

    /** What the system keeps in it is not shown, and stays as it is. */
    get visibleMeta() {
        return Object.fromEntries(Object.entries(this.order?.meta ?? {}).filter(([key]) => !key.startsWith('_')));
    }

    @action editMetadata() {
        this.metaDraft = this.visibleMeta;
    }

    @action writeMetadata(meta) {
        this.metaDraft = meta;
    }

    @action cancelMetadata() {
        this.metaDraft = null;
    }

    @task({ drop: true }) *saveMetadata() {
        const kept = Object.fromEntries(Object.entries(this.order.meta ?? {}).filter(([key]) => key.startsWith('_')));
        try {
            yield this.order.persistProperty('meta', { ...kept, ...this.metaDraft });
            this.metaDraft = null;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action editNotes() {
        this.notes = this.order.notes ?? '';
        this.isEditingNotes = true;
    }

    @action writeNotes(event) {
        this.notes = event.target.value;
    }

    @action cancelNotes() {
        this.isEditingNotes = false;
    }

    @task({ drop: true }) *saveNotes() {
        try {
            yield this.order.persistProperty('notes', this.notes);
            this.isEditingNotes = false;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    // -------------------------------------------------------------------------
    // Loading
    // -------------------------------------------------------------------------

    /** Again when the order's status or history changes (an activity update): neither is set by these loads. */
    @action loadChanges() {
        const now = this.#now();
        if (isNewActivity(this.#loadedFor, now)) {
            this.load();
        } else {
            this.#loadedFor = now;
        }
        this.args.controller?.refreshMarkers?.();
    }

    #now() {
        return { id: this.order?.id, status: this.order?.status, history: this.order?.tracking_statuses?.length ?? 0 };
    }

    /** A step was saved: a stop's may leave the order's own status and history as they were. */
    @action activityUpdated(options) {
        this.updates++;
        this.args.controller?.handleActivityModalFinish(options);
        this.load();
    }

    @action load() {
        this.#loadedFor = this.#now();
        this.loadTracker.perform();
        this.loadProofs.perform();
        this.loadNextActivity.perform();
        this.loadManifest.perform();
    }

    @task({ restartable: true }) *loadTracker() {
        if (!this.order?.id || typeof this.order.loadTrackerData !== 'function') {
            return;
        }
        this.#trackedAt = Date.now();
        try {
            const tracker = yield this.order.loadTrackerData();
            // Only a tracker without a route of its own leaves the arrival times to the older endpoint.
            const isLive = tracker?.lifecycle?.show_live_eta !== false;
            if (isLive && !tracker?.route?.legs?.some(({ eta_at }) => eta_at) && typeof this.order.loadETA === 'function') {
                yield this.order.loadETA();
            }
        } catch {
            // Tracking is optional: the window shows what the order itself knows.
        }
        this.now = new Date();
        this.args.controller?.refreshMarkers?.();
    }

    /** `proofReloadToken` changes when an activity was added with proof. */
    @task({ restartable: true }) *loadProofs() {
        if (!this.order?.id) {
            return;
        }
        try {
            const proofs = yield this.fetch.get(`orders/${this.order.id}/proofs`);
            this.proofs = isArray(proofs) ? proofs : [];
        } catch {
            this.proofs = [];
        }
    }

    /** The driver's round it is on; for an order nobody has, the one it would fit best. */
    @task({ restartable: true }) *loadManifest() {
        if (!this.order?.id || !this.args.controller?.canvasShell?.isCanvas) {
            return;
        }
        try {
            const suggest = !this.isClosed && !this.driver && !this.isOffered && this.abilities.can('fleet-ops assign-driver-for order');
            this.round = yield this.fetch.get(`orders/${this.order.id}/manifest`, suggest ? { suggest: 1 } : {});
        } catch {
            this.round = null;
        }
    }

    /** The activity the order's flow offers next (read only: nothing is changed). */
    @task({ restartable: true }) *loadNextActivity() {
        if (!this.order?.id || this.isClosed) {
            this.nextActivity = null;
            return;
        }
        try {
            const activities = yield this.fetch.get(`orders/next-activity/${this.order.id}`);
            this.nextActivity = isArray(activities) && activities.length ? activities[0] : null;
        } catch {
            this.nextActivity = null;
        }
    }

    /** The minutes left count down, and the arrival times are kept fresh while the driver drives and somebody looks. */
    @task *tick() {
        while (!this.isDestroying) {
            yield rawTimeout(TICK_MS);
            if (document.visibilityState === 'hidden') {
                continue;
            }
            this.now = new Date();
            if (this.order?.started && !this.isClosed && Date.now() - this.#trackedAt >= TRACKER_MS) {
                this.loadTracker.perform();
            } else {
                this.args.controller?.refreshMarkers?.();
            }
        }
    }
}
