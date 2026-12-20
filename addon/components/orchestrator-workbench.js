import Component from '@glimmer/component';
import { isArray } from '@ember/array';
import { inject as service } from '@ember/service';
import { tracked, cached } from '@glimmer/tracking';
import { action } from '@ember/object';
import { cancel, later, scheduleOnce, next } from '@ember/runloop';
import { debug } from '@ember/debug';
import { task } from 'ember-concurrency';
import { format as formatDate, addDays, parseISO } from 'date-fns';
import { colorForId, waypointIconHtml } from '../utils/route-colors';
import { addressBeside } from '../utils/marker-card-content';
import { rescheduleOrders } from '../utils/reschedule-orders';

/**
 * Canvas (Map-Canvas+): the steps of the Orchestrator window, in order, and
 * the zone each snaps its window to. Review sits under the map it draws on.
 */
/** The numbered steps in the window body (O1–O3); Plans (O9) opens from the bar and isn't one of them. */
export const CANVAS_STEPPER = ['pool', 'resources', 'plan', 'review', 'commit'];
export const CANVAS_STEPS = [...CANVAS_STEPPER, 'plans'];
export const CANVAS_STEP_ZONES = { pool: 'left-third', resources: 'left-third', plan: 'left-third', review: 'bottom-half', commit: 'left-third', plans: 'left-third' };

/** The local calendar day (Y-m-d) of a date, or null. */
export function localDay(value) {
    if (!value) return null;
    const date = value instanceof Date ? value : new Date(value);
    return isNaN(date.getTime()) ? null : formatDate(date, 'yyyy-MM-dd');
}

/** Markup of a map pin, shared by Leaflet (divIcon html) and Google (content element). */
function pinHtml(kind, { color = '#94A3B8', label = '', selected = false, dashed = false, faded = false } = {}) {
    const text = String(label ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
    return `<span class="fleetops-orch-pin is-${kind}${selected ? ' is-selected' : ''}${dashed ? ' is-dashed' : ''}${faded ? ' is-faded' : ''}" style="--orch-pin:${color}">${text}</span>`;
}

const PIN_SIZES = { pool: 12, start: 24, stop: 20, unplaced: 18, ring: 40, focus: 34, drop: 28, mark: 24 };

/**
 * Prefix of everything the window draws on the shared map. The live map sweeps
 * markers and overlays it doesn't know, except transient ones under `route:`,
 * so the plan's layers live there (and stay the workbench's to clear).
 */
const MAP_ID_PREFIX = 'route:orchestrator:';

/**
 * The same pin as an SVG image, for Google maps without a map id (classic
 * markers take an icon URL, not an element). Sized to PIN_SIZES and centred.
 */
function pinSvgUrl(kind, { color = '#94A3B8', label = '', selected = false, dashed = false, faded = false } = {}) {
    const size = PIN_SIZES[kind] ?? 16;
    const c = size / 2;
    const text = String(label ?? '').replace(/[&<>"]/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[ch]);
    const dash = dashed ? ' stroke-dasharray="3 2"' : '';
    const font = 'font-family="system-ui,sans-serif" font-weight="700" text-anchor="middle" dominant-baseline="central"';
    let body;
    if (kind === 'ring') {
        body = `<circle cx="${c}" cy="${c}" r="${c - 3}" fill="none" stroke="#fff" stroke-width="5"/><circle cx="${c}" cy="${c}" r="${c - 3}" fill="none" stroke="#2563EB" stroke-width="3"/>`;
    } else if (kind === 'start') {
        body =
            `<rect x="1" y="1" width="${size - 2}" height="${size - 2}" rx="7" fill="#fff" stroke="${color}" stroke-width="2"${dash}/>` +
            (text ? `<text x="${c}" y="${c}" font-size="10" fill="${color}" ${font}>${text}</text>` : '');
    } else if (kind === 'drop') {
        body =
            `<circle cx="${c}" cy="${c}" r="${c - 2}" fill="${color}" stroke="#fff" stroke-width="3"/>` +
            (text ? `<text x="${c}" y="${c}" font-size="12" fill="#fff" ${font}>${text}</text>` : '');
    } else if (kind === 'mark') {
        body =
            `<rect x="2" y="2" width="${size - 4}" height="${size - 4}" rx="6" fill="${color}" stroke="#fff" stroke-width="2.5"/>` +
            (text ? `<text x="${c}" y="${c}" font-size="11" fill="#fff" ${font}>${text}</text>` : '');
    } else if (kind === 'focus') {
        body =
            `<rect x="2" y="2" width="${size - 4}" height="${size - 4}" rx="10" fill="${color}" stroke="#fff" stroke-width="3"/>` +
            (text ? `<text x="${c}" y="${c}" font-size="15" fill="#fff" ${font}>${text}</text>` : '');
    } else if (kind === 'unplaced') {
        body = `<rect x="4" y="4" width="${size - 8}" height="${size - 8}" fill="#D97706" stroke="#fff" stroke-width="2" transform="rotate(45 ${c} ${c})"/>`;
    } else {
        const r = c - 1;
        body =
            (selected ? `<circle cx="${c}" cy="${c}" r="${r}" fill="#fff"/>` : '') +
            `<circle cx="${c}" cy="${c}" r="${selected ? r - 2 : r}" fill="${color}" stroke="#fff" stroke-width="2"${dash}/>` +
            (text ? `<text x="${c}" y="${c}" font-size="10" fill="#fff" ${font}>${text}</text>` : '');
    }
    // An order not ticked while others are: smaller and faint.
    if (faded) body = `<g opacity="0.3" transform="translate(${c} ${c}) scale(0.65) translate(${-c} ${-c})">${body}</g>`;
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 ${size} ${size}">${body}</svg>`;
    return `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(svg)}`;
}

/**
 * OrchestratorWorkbenchComponent
 *
 * The Dispatcher Workbench — primary UI for the Orchestrator module.
 *
 * Layout:
 *   Left panel   — Orchestrator::OrderPool (filterable order list)
 *   Centre        — Leaflet map + optional phase builder panel
 *   Right panel  — Orchestrator::ResourcePanel (pre-run) or
 *                  Orchestrator::PlanViewer (post-run)
 *
 * Modes (via PhaseBuilder):
 *   assign_vehicles — allocate orders to vehicles using VROOM
 *   assign_drivers  — match drivers to vehicles (greedy shift-aware)
 *   optimize_routes — re-sequence stops for minimum distance/time
 *   allocate        — legacy single-pass assign driver+vehicle (default)
 *
 * The workbench delegates rendering of each panel to dedicated sub-components
 * and only owns cross-cutting state: data, plan, selections, map, and phases.
 */
/**
 * The points worth framing: those within reach of the rest. A point much farther from
 * the middle than the others (a vehicle parked in another country) is left out, so one
 * stray start doesn't zoom the map out to a continent.
 *
 * @param {Array<[Number, Number]>} points
 * @returns {Array<[Number, Number]>}
 */
export function trimOutliers(points) {
    const valid = points.filter(([lat, lng]) => Number.isFinite(lat) && Number.isFinite(lng));
    if (valid.length < 3) return valid;
    const median = (values) => {
        const sorted = [...values].sort((a, b) => a - b);
        return sorted[Math.floor(sorted.length / 2)];
    };
    const midLat = median(valid.map((p) => p[0]));
    const midLng = median(valid.map((p) => p[1]));
    const km = ([lat, lng]) => Math.hypot((lat - midLat) * 111, (lng - midLng) * 111 * Math.cos((midLat * Math.PI) / 180));
    const reach = Math.max(25, median(valid.map(km)) * 4);
    const kept = valid.filter((point) => km(point) <= reach);
    return kept.length ? kept : valid;
}

export default class OrchestratorWorkbenchComponent extends Component {
    @service store;
    @service fetch;
    @service notifications;
    @service intl;
    @service modalsManager;
    @service location;
    @service mapManager;
    @service mapSettings;
    @service routeEngine;
    @service canvasShell;
    @service workspace;
    @service resourceRegistry;
    @service hostRouter;
    @service('order-allocation') allocationService;

    /** Routing controls added to the map for the current proposed plan. */
    _routingControls = [];

    // ── Data ──────────────────────────────────────────────────────────────────

    @tracked unassignedOrders = [];
    @tracked availableVehicles = [];
    @tracked availableDrivers = [];
    @tracked availableEngines = [];
    /** The engine selected in Orchestrator settings; new phases start with it. */
    @tracked defaultEngine = null;

    // ── Plan state ────────────────────────────────────────────────────────────

    @tracked proposedPlan = null;
    /** The server's id for the last plan run, sent with the commit. */
    @tracked planRunId = null;
    @tracked routeSummaries = {};
    @tracked unassignedAfterRun = [];
    @tracked orchestratorRunMessage = null;
    @tracked runError = null;
    @tracked isCommitted = false;
    @tracked manualOverrides = {};
    /**
     * Set of phase mode strings that have been executed in the current run.
     * Used to determine grouping/display mode (e.g. show driver when assign_drivers ran).
     */
    @tracked ranPhaseTypes = new Set();

    // ── Phase builder ─────────────────────────────────────────────────────────

    /**
     * User-composed list of phases to execute in sequence.
     * Each phase: { id, mode, label, engine, allocationStrategy, orderStatuses, balanceWorkload,
     *               respectSkills, respectCapacity, returnToDepot, autoCommit }
     */
    @tracked phases = [];

    /** Whether the phase builder panel is visible (replaces old options panel). */
    @tracked showPhaseBuilder = false;

    /** Whether the card fields settings panel is visible. */
    @tracked showCardFieldsSettings = false;

    // ── Configurable card fields ──────────────────────────────────────────────

    /**
     * Loaded from company settings. Shape:
     *   { standard: string[], byConfig: { [configUuid]: string[] }, meta: string[] }
     */
    @tracked cardFields = null;

    // ── UI state ──────────────────────────────────────────────────────────────

    @tracked leftPanelCollapsed = false;
    @tracked rightPanelCollapsed = false;
    @tracked leftPanelWidth = 290;
    @tracked rightPanelWidth = 330;

    // ── Resize state (not tracked — only used during drag) ────────────────────
    _resizing = null;

    @tracked selectedOrderIds = new Set();
    @tracked selectedVehicleIds = new Set();
    @tracked selectedDriverIds = new Set();
    /** A run plans by drivers (their vehicles go with them) or by vehicles, never a mix. */
    @tracked resourceMode = 'drivers';
    /** Drivers only: plan without their assigned vehicles' capacity and skills. */
    @tracked ignoreVehicleConstraints = false;

    // ── Map ───────────────────────────────────────────────────────────────────

    @tracked mapCenter = { lat: 1.369, lng: 103.8864 };
    @tracked mapZoom = 11;
    @tracked leafletMap = null;

    // ── Drag ──────────────────────────────────────────────────────────────────

    @tracked _draggingOrder = null;

    // ── Canvas (Map-Canvas+) ──────────────────────────────────────────────────
    // The classic layout reads none of this; the canvas window does.

    /** pool | resources | plan | review | plans */
    @tracked step = 'pool';
    /** The day the window plans (Y-m-d): its pool and the routes' scheduled_date. */
    @tracked day = localDay(new Date());
    /** The import sheet beside the window. */
    @tracked importOpen = false;
    /** Review: routes | timeline | board */
    @tracked reviewView = 'routes';
    /** Review: vehicles whose route is rejected; their orders go back to the pool on commit. */
    @tracked rejectedVehicleIds = new Set();
    /** The last run's summary: pickups_first loads, start_at starts, warnings. */
    @tracked runSummary = null;
    /** Why the engine left each order out: { [orderId]: { reason, message } } */
    @tracked unassignedReasons = {};
    /** Review: now | at | draft */
    @tracked publishMode = 'now';
    /** Review: the time (HH:mm, on the plan's day) routes publish at when publishMode is `at`. */
    @tracked publishTime = '06:00';
    /** The stop chosen on the map or in the review: { vehicleId, orderId } */
    @tracked selectedStop = null;
    /** Plan constraints the canvas applies to every phase. */
    @tracked planConstraints = { respectCapacity: true, respectSkills: true, returnToDepot: false, balanceWorkload: false };
    /**
     * Engine options in waiting (the engine agent adds them): load all pickups
     * first, and where a route starts. Sent as phase options `pickups_first`
     * and `start_at` ('current_location' | 'home_hub').
     */
    @tracked pickupsFirst = false;
    @tracked startAt = 'current_location';
    /** Plans: the day's runs, the one opened and its orders. */
    @tracked runs = [];
    @tracked openedRun = null;
    @tracked openedRunOrders = [];
    /**
     * The day's planning data per resource (orchestrator/resources): capacity, skills,
     * start and home hub per vehicle, skills and shift per driver, keyed by public id.
     */
    @tracked resourceInfo = { vehicles: {}, drivers: {} };
    /** The day's routes already made (manifests/day), to compare the plan with. */
    @tracked currentRoutes = null;
    /** Resources opened from an unplaced order's fix: `vehicles` (add one) or `start` (pick a start). */
    @tracked resourcesHighlight = null;
    /** The element the window floats (summary, unplaced) and the import sheet portal into. */
    @tracked canvasContentElement = null;
    /** The canvas window's body, read for its edges when the map fits. */
    canvasBodyElement = null;

    // ── Lifecycle ─────────────────────────────────────────────────────────────

    constructor() {
        super(...arguments);
        // ── Map center diagnostic ──────────────────────────────────────────────
        // Track whether _centerMapOnOrders() has run so getUserLocation() cannot
        // override it even if it resolves before loadOrders completes.
        this._mapCenteredOnOrders = false;

        const lat = this.location.getLatitude();
        const lng = this.location.getLongitude();
        // eslint-disable-next-line no-console
        debug(`[Orchestrator] constructor: location service initial coords => ${lat}, ${lng}`);
        if (lat != null && lng != null) {
            this.mapCenter = { lat, lng };
        }
        // getUserLocation resolves to browser/IP geolocation — only use it as a
        // fallback when _centerMapOnOrders() has not yet run (i.e. no orders loaded).
        this.location
            .getUserLocation()
            .then(({ latitude, longitude }) => {
                // eslint-disable-next-line no-console
                debug(`[Orchestrator] getUserLocation resolved => ${latitude}, ${longitude} | _mapCenteredOnOrders = ${this._mapCenteredOnOrders}`);
                if (!this._mapCenteredOnOrders) {
                    // eslint-disable-next-line no-console
                    debug('[Orchestrator] applying geolocation as map center (no orders centered yet)');
                    this.mapCenter = { lat: latitude, lng: longitude };
                    if (this.leafletMap?.setView) {
                        this.leafletMap.setView([latitude, longitude], this.mapZoom);
                    }
                } else {
                    // eslint-disable-next-line no-console
                    debug('[Orchestrator] geolocation ignored — map already centered on orders');
                }
            })
            .catch(() => {});
        this.loadData.perform();
        this.loadEngines.perform();
        this.loadCardFields.perform();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        if (this._refitTimer) cancel(this._refitTimer);
        if (this._canvasActive) {
            this._clearCanvasMap();
            this._clearSelectionRing();
            // The live map goes back to whole zoom steps once the Orchestrator closes.
            try {
                this.mapManager.adapter?.setFractionalZoom?.(false);
            } catch {
                // the map may be gone
            }
            this.canvasShell?.setChips?.([]);
        }
    }

    // ── Data loading ──────────────────────────────────────────────────────────

    @task *loadData() {
        const loads = [this.loadOrders.perform(), this.loadAvailableVehicles.perform(), this.loadAvailableDrivers.perform()];
        if (this.isCanvas) loads.push(this.loadResources.perform());
        yield Promise.all(loads);
        this._scheduleMapDraw();
    }

    @task({ restartable: true }) *loadOrders() {
        try {
            // Use the dedicated orchestrator/orders endpoint which returns the
            // OrchestratorOrderResource — a richer payload that includes
            // custom_field_values without impacting the tabular orders view.
            // The canvas plans one day: the server sends that day's orders and the undated ones.
            const params = { unassigned: true, limit: 500 };
            if (this.isCanvas && this.day) {
                params.date = this.day;
                params.include_undated = 1;
            }
            const result = yield this.fetch.get('fleet-ops/orchestrator/orders', params);
            this.unassignedOrders = result?.orders ?? [];
            this._centerMapOnOrders();
            this._scheduleMapDraw();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *loadAvailableVehicles() {
        try {
            const vehicles = yield this.store.query('vehicle', { limit: 300 });
            this.availableVehicles = vehicles.toArray();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @task *loadAvailableDrivers() {
        try {
            const drivers = yield this.store.query('driver', { limit: 300, compact: 1 });
            this.availableDrivers = drivers.toArray();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Canvas: the day's capacity, skills, shift and home hub of every vehicle and driver. */
    @task({ restartable: true }) *loadResources() {
        try {
            const result = yield this.fetch.get('fleet-ops/orchestrator/resources', { date: this.day, limit: 300 });
            const byId = (list) => Object.fromEntries((Array.isArray(list) ? list : []).filter((item) => item?.id).map((item) => [item.id, item]));
            this.resourceInfo = { vehicles: byId(result?.vehicles), drivers: byId(result?.drivers) };
            this._scheduleMapDraw();
        } catch (error) {
            debug('[Orchestrator] no resources for the day: ' + error?.message);
            this.resourceInfo = { vehicles: {}, drivers: {} };
        }
    }

    /** Canvas: the routes the day already has, to compare the plan with (geometry left out). */
    @task({ restartable: true }) *loadCurrentRoutes() {
        try {
            const result = yield this.fetch.get('fleet-ops/manifests/day', { date: this.day, geometry: 0 });
            this.currentRoutes = Array.isArray(result?.manifests) ? result.manifests : [];
        } catch (error) {
            debug('[Orchestrator] no current routes: ' + error?.message);
            this.currentRoutes = [];
        }
    }

    @task *loadEngines() {
        try {
            const result = yield this.fetch.get('fleet-ops/orchestrator/engines');
            this.availableEngines = result?.engines ?? [{ id: 'greedy', name: 'Greedy (built-in)' }];
        } catch {
            this.availableEngines = [{ id: 'greedy', name: 'Greedy (built-in)' }];
        }
        try {
            const settings = yield this.fetch.get('fleet-ops/settings/orchestrator-settings');
            this.defaultEngine = settings?.allocation_engine ?? null;
        } catch {
            this.defaultEngine = null;
        }
    }

    @task *loadCardFields() {
        try {
            const result = yield this.fetch.get('fleet-ops/settings/orchestrator-card-fields').catch(() => null);
            this.cardFields = result?.settings ?? null;
        } catch {
            this.cardFields = null;
        }
    }

    // ── Orchestration ─────────────────────────────────────────────────────────

    /**
     * Run all configured phases in sequence. If no phases are configured,
     * falls back to a single legacy 'allocate' run.
     */
    @task *runOrchestration() {
        // Clear any routing controls from a previous run before starting a new one
        this._clearRoutingControls();
        this.proposedPlan = null;
        this.planRunId = null;
        this.isCommitted = false;
        this.manualOverrides = {};
        this.routeSummaries = {};
        this.unassignedAfterRun = [];
        this.orchestratorRunMessage = null;
        this.runError = null;
        this.unassignedReasons = {};
        this.runSummary = null;
        this.rejectedVehicleIds = new Set();
        this.selectedStop = null;
        const phasesToRun = this._phasesToRun();

        yield this._executePhases.perform(phasesToRun);
        this._afterRun();
    }

    /**
     * The phases a run takes: the composed ones, else the legacy single pass.
     * On the canvas the Plan step's constraints and start options apply to each.
     */
    _phasesToRun() {
        const phases = this.phases.length > 0 ? this.phases : [this._legacyPhase()];
        if (!this.isCanvas) {
            return phases;
        }
        return phases.map((phase) => ({ ...phase, ...this.planConstraints, pickupsFirst: this.pickupsFirst, startAt: this.startAt }));
    }

    /**
     * Run the phases again on some orders only (Review's "Re-run on these"),
     * keeping the rest of the plan: the new assignments merge into it.
     */
    @task({ drop: true }) *rerunOrders(orderIds) {
        const ids = (orderIds ?? []).filter(Boolean);
        if (!ids.length) return;
        for (const phase of this._phasesToRun()) {
            yield this._runSinglePhase.perform(phase, { orderIds: ids });
        }
        this._afterRun();
    }

    /** Canvas: a plan came back — review it on the map. */
    _afterRun() {
        if (!this.isCanvas) return;
        if (this.hasProposedPlan) {
            this.setStep('review');
            this.loadCurrentRoutes.perform();
        }
        this._fitOnDraw = true;
        this._scheduleMapDraw();
        this._syncChips();
    }

    @task *_executePhases(phases) {
        for (const phase of phases) {
            yield this._runSinglePhase.perform(phase);
            // If phase has autoCommit, commit immediately before next phase
            if (phase.autoCommit && this.proposedPlan?.length) {
                yield this.commitPlan.perform();
            }
        }
    }

    @task *_runSinglePhase(phase, scope = {}) {
        // The canvas plans one day: its pool, not every unassigned order.
        const pool = this.isCanvas ? this.dayOrders : this.unassignedOrders;
        const orderIds = scope.orderIds ?? (this.selectedOrderIds.size > 0 ? [...this.selectedOrderIds] : pool.map((o) => o.public_id));

        const vehicleIdsFromVehicleTab = [...this.selectedVehicleIds];
        const vehicleIdsFromDriverTab = [...this.selectedDriverIds].map((driverId) => this._driverVehicleId(driverId)).filter(Boolean);

        const resolvedVehicleIds = [...new Set([...vehicleIdsFromVehicleTab, ...vehicleIdsFromDriverTab])];
        // Nothing chosen: every vehicle. Drivers chosen whose vehicles can't be told here: no
        // vehicle list, so the server takes the chosen drivers' vehicles, never the whole fleet.
        const anyChosen = this.selectedVehicleIds.size > 0 || this.selectedDriverIds.size > 0;
        const vehicleIds = resolvedVehicleIds.length > 0 ? resolvedVehicleIds : anyChosen ? [] : this.availableVehicles.map((v) => v.public_id);

        const driverIds = this.selectedDriverIds.size > 0 ? [...this.selectedDriverIds] : null;

        try {
            const payload = {
                order_ids: orderIds,
                vehicle_ids: vehicleIds,
                mode: phase.mode,
                order_statuses: phase.orderStatuses ?? ['created'],
                options: {
                    // Without an explicit engine the server runs the one selected in Orchestrator settings.
                    engine: phase.engine ?? null,
                    allocation_strategy: phase.allocationStrategy ?? 'route_aware',
                    vehicle_packing: phase.vehiclePacking ?? 'minimize_vehicles',
                    balance_workload: phase.balanceWorkload ?? false,
                    respect_skills: phase.respectSkills ?? true,
                    respect_capacity: phase.respectCapacity ?? true,
                    return_to_depot: phase.returnToDepot ?? false,
                    // Upcoming engine options (keys to be confirmed when the engine lands):
                    // load every pickup before the first drop, and where each route starts.
                    pickups_first: phase.pickupsFirst ?? false,
                    start_at: phase.startAt ?? 'current_location',
                    ignore_vehicle_constraints: this.resourceMode === 'drivers' && this.ignoreVehicleConstraints,
                },
                // Pass any assignments from prior phases so the server can use
                // them for phase-aware order/vehicle resolution without requiring
                // a DB commit between phases.
                prior_assignments: this.proposedPlan?.length ? this.proposedPlan : [],
            };
            if (driverIds) {
                payload.driver_ids = driverIds;
            }
            // The canvas plans a day: the run is stored against it, so the Plans list finds it.
            if (this.isCanvas && this.day) {
                payload.scheduled_date = this.day;
            }

            const result = yield this.fetch.post('fleet-ops/orchestrator/run', payload);

            // Merge results — later phases can override earlier assignments
            const newAssignments = result.assignments ?? [];
            const existing = this.proposedPlan ?? [];
            const merged = [...existing];
            for (const assignment of newAssignments) {
                const idx = merged.findIndex((a) => a.order_id === assignment.order_id);
                if (idx >= 0) {
                    merged[idx] = { ...merged[idx], ...assignment };
                } else {
                    merged.push(assignment);
                }
            }
            this.proposedPlan = merged;
            this.unassignedAfterRun = result.unassigned ?? [];
            // Why each order was left out, keyed by order id (a re-run on some orders adds to it).
            const reasons = result.unassigned_reasons && typeof result.unassigned_reasons === 'object' ? result.unassigned_reasons : {};
            this.unassignedReasons = scope.orderIds ? { ...this.unassignedReasons, ...reasons } : { ...reasons };
            this.runSummary = result.summary && typeof result.summary === 'object' ? result.summary : this.runSummary;
            // The server keeps each run; committing names the last one so the
            // run is marked committed and the Plans list can open it again.
            this.planRunId = result.plan_run_id ?? null;
            // Track which phase modes have been executed so the UI can adapt
            // (e.g. group by driver when assign_drivers has run).
            const ranTypes = new Set(this.ranPhaseTypes);
            ranTypes.add(phase.mode);
            this.ranPhaseTypes = ranTypes;
            if (result.message) {
                this.orchestratorRunMessage = result.message;
            }
            // The server substituted another engine (e.g. VROOM unavailable) — say so.
            if (result.warning) {
                this.orchestratorRunMessage = result.warning;
                this.notifications.warning(result.warning, { autoClear: true, clearDuration: 10000 });
            }
            // If the run returned zero assignments, surface the error/message to
            // the user immediately — otherwise the right panel stays blank with
            // no feedback (PlanViewer is only rendered when hasProposedPlan).
            if (!newAssignments.length) {
                const errorMsg = result.message ?? this.intl.t('orchestrator.no-assignments-returned');
                this.runError = errorMsg;
                this.notifications.warning(errorMsg, { autoClear: true, clearDuration: 6000 });
            } else {
                this.runError = null;
            }
            // Fit the map to the full planned route bounds after the plan is set.
            // Deferred so planByVehicle getter has time to recompute first.
            // The canvas draws on the shared map once the run is over (_afterRun).
            if (!this.isCanvas) {
                later(this, () => this._drawRoutingControls(), 200);
            }

            // Update route summaries
            const summaries = { ...this.routeSummaries };
            for (const assignment of newAssignments) {
                if (assignment.vehicle_id && !summaries[assignment.vehicle_id]) {
                    summaries[assignment.vehicle_id] = {
                        duration: assignment.route_duration ?? null,
                        distance: assignment.route_distance ?? null,
                    };
                }
            }
            this.routeSummaries = summaries;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Commit the (possibly modified) proposed plan and generate manifests. */
    @task *commitPlan() {
        if (!this.proposedPlan?.length) return;

        const isCanvas = this.isCanvas;
        let finalAssignments = this.proposedPlan.map((assignment) => {
            const override = this.manualOverrides[assignment.order_id];
            return override ? { ...assignment, ...override } : assignment;
        });
        // The canvas commits the accepted routes only; a rejected route's orders stay in the pool.
        if (isCanvas && this.rejectedVehicleIds.size) {
            finalAssignments = finalAssignments.filter((assignment) => !this.rejectedVehicleIds.has(assignment.vehicle_id));
        }
        if (!finalAssignments.length) return;

        // Drivers only see published routes; the classic screen has no separate
        // publish step, so its routes are published as they are committed. The
        // canvas asks: now, at a time on the plan's day, or kept as drafts.
        const body = { assignments: finalAssignments, publish: true, plan_run_id: this.planRunId };
        if (isCanvas) {
            body.scheduled_date = this.day;
            body.publish = this.publishMode === 'now';
            if (this.publishMode === 'at' && this.publishTime) {
                body.publish_at = `${this.day} ${this.publishTime}:00`;
            }
        }
        const committedRunId = this.planRunId;

        try {
            const result = yield this.fetch.post('fleet-ops/orchestrator/commit', body);

            this.notifications.success(this.intl.t('orchestrator.committed', { count: result?.committed?.length ?? finalAssignments.length }));
            this.isCommitted = true;
            this.proposedPlan = null;
            this.planRunId = null;
            this.unassignedAfterRun = [];
            this.manualOverrides = {};
            this.routeSummaries = {};
            this.unassignedReasons = {};
            this.rejectedVehicleIds = new Set();
            this.selectedStop = null;
            yield this.loadData.perform();
            // Canvas: the committed plan is the day's record — open it in Plans.
            if (isCanvas) {
                this.setStep('plans');
                yield this.loadRuns.perform();
                if (committedRunId) {
                    yield this.openRun.perform(committedRunId);
                }
            }
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action discardPlan() {
        this._clearRoutingControls();
        this.unassignedReasons = {};
        this.rejectedVehicleIds = new Set();
        this.selectedStop = null;
        if (this.isCanvas) {
            this.unassignedAfterRun = [];
            this.setStep('plan');
        }
        this.proposedPlan = null;
        this.planRunId = null;
        this.unassignedAfterRun = [];
        this.manualOverrides = {};
        this.isCommitted = false;
        this.routeSummaries = {};
        this.orchestratorRunMessage = null;
        this.ranPhaseTypes = new Set();
    }
    @action clearRunError() {
        this.runError = null;
        this.proposedPlan = null;
        this.planRunId = null;
        this.unassignedAfterRun = [];
        this.orchestratorRunMessage = null;
        this.ranPhaseTypes = new Set();
    }

    // ── Phase management ──────────────────────────────────────────────────────

    @action onPhasesChange(phases) {
        this.phases = phases;
    }

    @action onRunPhases(phases) {
        this.phases = phases;
        this.runOrchestration.perform();
    }

    _legacyPhase() {
        return {
            id: 'legacy',
            mode: 'allocate',
            label: 'Allocate',
            engine: null,
            allocationStrategy: 'route_aware',
            orderStatuses: ['created'],
            balanceWorkload: false,
            respectSkills: true,
            respectCapacity: true,
            returnToDepot: false,
            autoCommit: false,
        };
    }

    // ── Panel toggles ─────────────────────────────────────────────────────────

    @action toggleLeftPanel() {
        this.leftPanelCollapsed = !this.leftPanelCollapsed;
    }
    @action toggleRightPanel() {
        this.rightPanelCollapsed = !this.rightPanelCollapsed;
    }

    @action togglePhaseBuilder() {
        this.showPhaseBuilder = !this.showPhaseBuilder;
        this.showCardFieldsSettings = false;
    }

    @action toggleCardFieldsSettings() {
        this.showCardFieldsSettings = !this.showCardFieldsSettings;
        this.showPhaseBuilder = false;
    }

    @action onCardFieldsSaved() {
        this.showCardFieldsSettings = false;
        this.loadCardFields.perform();
    }

    /** Canvas: the Pool's card fields were saved from its popover; show them. */
    @action reloadCardFields() {
        return this.loadCardFields.perform();
    }

    // ── Import ────────────────────────────────────────────────────────────────

    @action openImportModal() {
        this.modalsManager.show('modals/orchestrator-import', {
            title: this.intl.t('orchestrator.import-orders'),
            modalClass: 'modal-xl fleetops-order-import',
            modalHeaderClass: 'import-modal-header',
            hideAcceptButton: true,
            onImportComplete: () => this.loadOrders.perform(),
        });
    }

    // ── Run message ───────────────────────────────────────────────────────────

    @action dismissRunMessage() {
        this.orchestratorRunMessage = null;
    }

    // ── Order selection ───────────────────────────────────────────────────────

    @action toggleOrderSelection(order) {
        const ids = new Set(this.selectedOrderIds);
        ids.has(order.public_id) ? ids.delete(order.public_id) : ids.add(order.public_id);
        this.selectedOrderIds = ids;
        // Ticking orders frames them, once the last tick has settled.
        this._refitSoon();
        this._scheduleMapDraw();
    }

    _refitSoon() {
        if (!this._canvasActive) return;
        if (this._refitTimer) cancel(this._refitTimer);
        this._refitTimer = later(
            this,
            () => {
                this._refitTimer = null;
                if (this.isDestroying || this.isDestroyed) return;
                this._fitOnDraw = true;
                this._scheduleMapDraw();
            },
            450
        );
    }

    /** Tick exactly these orders (Pool: an earlier import's orders at once). */
    @action setOrderSelection(ids) {
        this.selectedOrderIds = new Set(ids ?? []);
        this._refitSoon();
        this._scheduleMapDraw();
    }

    @action clearOrderSelection() {
        this.selectedOrderIds = new Set();
        this._scheduleMapDraw();
    }

    /**
     * Move the ticked orders to another day (and time): their windows move with them, those
     * moved off this day leave its pool. See utils/reschedule-orders.
     */
    @task({ drop: true }) *rescheduleSelected(choice) {
        const ids = this.selectedOrderIds;
        const orders = (this.unassignedOrders ?? []).filter((order) => ids.has(order.public_id));
        if (!orders.length || !choice?.day) return false;
        const { done, failed } = yield rescheduleOrders(this.fetch, orders, choice);
        const day = formatDate(new Date(`${choice.day}T12:00:00`), 'EEE d MMM');
        if (failed.length) {
            this.notifications.warning(this.intl.t('orchestrator.reschedule.partly', { done: done.length, failed: failed.length, day }));
        } else {
            this.notifications.success(this.intl.t('orchestrator.reschedule.done', { count: done.length, day }));
        }
        const moved = new Set(done.map(({ order }) => order.public_id));
        this.selectedOrderIds = new Set([...ids].filter((id) => !moved.has(id)));
        yield this.loadOrders.perform();
        return true;
    }

    // ── Vehicle selection ─────────────────────────────────────────────────────

    @action toggleVehicleSelection(vehicle) {
        // Planning by drivers: a vehicle's pin picks its driver.
        if (this.resourceMode === 'drivers') {
            const driver = this.availableDrivers.find((d) => this._driverVehicleId(d) === vehicle.public_id);
            if (driver) this.toggleDriverSelection(driver);
            return;
        }
        const ids = new Set(this.selectedVehicleIds);
        ids.has(vehicle.public_id) ? ids.delete(vehicle.public_id) : ids.add(vehicle.public_id);
        this.selectedVehicleIds = ids;
        this._scheduleMapDraw();
    }

    @action clearVehicleSelection() {
        this.selectedVehicleIds = new Set();
        this._scheduleMapDraw();
    }

    // ── Driver selection ──────────────────────────────────────────────────────

    @action toggleDriverSelection(driver) {
        const ids = new Set(this.selectedDriverIds);
        ids.has(driver.public_id) ? ids.delete(driver.public_id) : ids.add(driver.public_id);
        this.selectedDriverIds = ids;
        this._scheduleMapDraw();
    }

    @action clearDriverSelection() {
        this.selectedDriverIds = new Set();
        this.selectedVehicleIds = new Set();
        this._scheduleMapDraw();
    }

    // ── Drag-and-drop ─────────────────────────────────────────────────────────

    @action onOrderDragStart(order, event) {
        this._draggingOrder = order;
        event.dataTransfer.setData('text/plain', order.public_id);
        event.dataTransfer.effectAllowed = 'move';
    }

    @action onAssignedOrderDragStart(order, event) {
        this._draggingOrder = order;
        event.dataTransfer.setData('text/plain', order.public_id);
        event.dataTransfer.effectAllowed = 'move';
    }

    @action onDragOver(event) {
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
    }

    @action onDropOnVehicle(vehicleId, driverId, event) {
        event.preventDefault();
        const orderId = event.dataTransfer.getData('text/plain');
        if (!orderId) return;

        this.manualOverrides = {
            ...this.manualOverrides,
            [orderId]: { vehicle_id: vehicleId, driver_id: driverId, _overridden: true },
        };

        const existingAssignment = this.proposedPlan?.find((a) => a.order_id === orderId);
        if (existingAssignment) {
            this.proposedPlan = this.proposedPlan.map((a) => (a.order_id === orderId ? { ...a, vehicle_id: vehicleId, driver_id: driverId, _overridden: true } : a));
        } else {
            const order = this.unassignedOrders.find((o) => o.public_id === orderId);
            const vehicle = this.availableVehicles.find((v) => v.public_id === vehicleId);
            if (order && vehicle) {
                const newAssignment = {
                    order_id: orderId,
                    vehicle_id: vehicleId,
                    driver_id: driverId,
                    sequence: (this.proposedPlan?.filter((a) => a.vehicle_id === vehicleId).length ?? 0) + 1,
                    _overridden: true,
                };
                this.proposedPlan = [...(this.proposedPlan ?? []), newAssignment];
            }
        }
        this._draggingOrder = null;
        // Canvas: an order placed by hand is no longer one the engine couldn't place.
        if (this.isCanvas) {
            this.unassignedAfterRun = (this.unassignedAfterRun ?? []).filter((id) => (id?.public_id ?? id) !== orderId);
            this._scheduleMapDraw();
            this._syncChips();
        }
    }

    // ── Map ───────────────────────────────────────────────────────────────────

    @action onMapLoad({ target: map }) {
        this.leafletMap = map;
        this.mapManager.setActiveProvider('leaflet');
        this.mapManager.setMapInstance(map);
        // If orders have already loaded before the map mounted, re-center now
        // using the same fitBounds strategy as _centerMapOnOrders().
        if (this._mapCenteredOnOrders) {
            this._centerMapOnOrders();
        } else {
            map.setView([this.mapCenter.lat, this.mapCenter.lng], this.mapZoom);
        }
    }

    /**
     * Draw one OSRM road-snapped polyline per vehicle group onto the Leaflet map.
     *
     * Instead of using leaflet-routing-machine (which only supports a single
     * routing control per map — see https://github.com/perliedman/leaflet-routing-machine/issues/219)
     * we call the OSRM route/v1 HTTP API directly, decode the encoded polyline
     * geometry, and draw each group's route as a plain L.polyline. This gives us
     * one independent coloured polyline per vehicle group with no interference.
     *
     * Called automatically (deferred 200ms) after a run completes so that
     * planByVehicle has time to recompute first.
     */
    async _drawRoutingControls() {
        this._clearRoutingControls();
        const groups = this.planByVehicle;
        if (!groups.length) return;
        const allLatLngs = [];

        for (const group of groups) {
            const waypoints = group.routeWaypoints;
            if (!waypoints || waypoints.length < 2) continue;
            try {
                const routeHandle = await this.mapManager.addRoutingControl(waypoints, {
                    engine: this.routeEngine.getDisplayEngine('osrm'),
                    suppressMarkers: true,
                    position: false,
                    tag: `orchestrator:${group.vehicle?.public_id ?? group.vehicleId ?? group.vehicle_uuid ?? 'unknown'}`,
                    polylineOptions: {
                        color: group.routeColor,
                        weight: 4,
                        opacity: 0.85,
                    },
                });
                if (!routeHandle?.route?.coordinates?.length) continue;
                this._routingControls.push(routeHandle);
                allLatLngs.push(...routeHandle.route.coordinates);
            } catch {
                // Non-fatal: routing may fail for individual vehicles if OSRM
                // cannot find a route (e.g. ferry-only legs, missing road data)
            }
        }

        // Fit the map to show all drawn routes.
        if (allLatLngs.length >= 2) {
            try {
                this.mapManager.fitBounds(allLatLngs, { padding: [40, 40], maxZoom: 14 });
            } catch {
                // ignore fitBounds errors
            }
        }
    }

    /**
     * Remove all route polylines that were added for the current plan.
     */
    _clearRoutingControls() {
        for (const routeHandle of this._routingControls) {
            try {
                this.mapManager.removeRoutingControl(routeHandle);
            } catch {
                // ignore removal errors
            }
        }
        this._routingControls = [];
    }

    _centerMapOnOrders() {
        const orders = this.unassignedOrders;
        if (!orders.length) return;
        // Use _getOrderStops so multi-drop (waypoints) orders are included
        const allStops = orders.flatMap((o) => this._getOrderStops(o));
        const lats = allStops.map((s) => s.lat).filter(Boolean);
        const lngs = allStops.map((s) => s.lng).filter(Boolean);
        if (!lats.length) return;
        // Mark that we have centered on orders so getUserLocation() cannot override.
        this._mapCenteredOnOrders = true;
        // Use fitBounds so the map zooms to show ALL markers regardless of how
        // geographically spread they are. A raw centroid of stops in Sydney,
        // Singapore and Mongolia would land in Brunei — fitBounds avoids this.
        const minLat = Math.min(...lats);
        const maxLat = Math.max(...lats);
        const minLng = Math.min(...lngs);
        const maxLng = Math.max(...lngs);
        // Update mapCenter to the geographic centre of the bounding box so the
        // LeafletMap @lat/@lng args stay in sync.
        const lat = (minLat + maxLat) / 2;
        const lng = (minLng + maxLng) / 2;
        this.mapCenter = { lat, lng };
        if (this.leafletMap) {
            if (lats.length === 1) {
                // Single point — setView with a sensible zoom level.
                this.leafletMap.setView([lat, lng], 14);
            } else {
                // Multiple points — fit the bounding box with padding.
                this.leafletMap.fitBounds(
                    [
                        [minLat, minLng],
                        [maxLat, maxLng],
                    ],
                    { padding: [40, 40], maxZoom: 14 }
                );
            }
        }
    }

    // ── Computed helpers ──────────────────────────────────────────────────────

    get selectedOrderIdsArray() {
        return [...this.selectedOrderIds];
    }
    get selectedVehicleIdsArray() {
        return [...this.selectedVehicleIds];
    }
    get selectedDriverIdsArray() {
        return [...this.selectedDriverIds];
    }

    get hasProposedPlan() {
        return isArray(this.proposedPlan) && this.proposedPlan.length > 0;
    }

    get hasUnassigned() {
        return this.unassignedAfterRun.length > 0;
    }

    /**
     * True when an assign_drivers phase has been executed in the current run.
     * Used by the plan viewer to show driver as the primary label on route cards
     * and timeline rows instead of vehicle.
     */
    get hasDriverPhase() {
        return this.ranPhaseTypes.has('assign_drivers');
    }

    get planByVehicle() {
        if (!this.proposedPlan?.length) return [];
        const grouped = this._groupByVehicle(this.proposedPlan);
        return Object.entries(grouped).map(([vehicleId, group]) => {
            // Derive a deterministic color from the vehicle public_id so the same
            // vehicle always gets the same color across runs and page refreshes.
            const routeColor = colorForId(group.vehicle?.public_id ?? vehicleId);
            // Build the ordered [[lat, lng], ...] waypoint array for the OSRM route API.
            const routeWaypoints = this._buildRouteWaypoints(group.orders);
            // Annotate each order's stops with sequential letter labels that match
            // the route list card labels (A, B, C…). The route list uses
            // {{@getStopLabel idx}} where idx is the order's 0-based position in
            // group.orders. Each stop within that order gets a sub-label:
            //   - Single-stop orders: just the order letter (A, B, C…)
            //   - Multi-stop orders: order letter + stop number (A1, A2, B1…)
            const annotatedOrders = group.orders.map((item, orderIdx) => {
                const orderLabel = this.getStopLabel(orderIdx);
                const stops = this._getOrderStops(item.order);
                const labelledStops = stops.map((stop, stopIdx) => ({
                    ...stop,
                    // Single-stop orders: use just the letter. Multi-stop: letter + number.
                    label: stops.length === 1 ? orderLabel : `${orderLabel}${stopIdx + 1}`,
                }));
                return {
                    ...item,
                    _labelledStops: labelledStops,
                    // Convenience accessors for the template — avoids needing a
                    // sub/minus helper to compute the last index.
                    _firstStop: labelledStops[0] ?? null,
                    _lastStop: labelledStops[labelledStops.length - 1] ?? null,
                };
            });
            return {
                ...group,
                orders: annotatedOrders,
                routeColor,
                summary: this.routeSummaries[vehicleId] ?? {},
                routeWaypoints,
            };
        });
    }
    /**
     * Build an ordered [[lat, lng], ...] waypoint array for a vehicle's stop list.
     * Starts at the vehicle/driver's current location (if known), then threads
     * through each stop in sequence order. This array is passed directly to
     * leafletMapManager.addRoutingControl() which calls OSRM to draw the actual
     * road path on the map.
     *
     * @param {Array}  orders  - Sorted stop items { order, sequence, arrival }
     * @returns {Array|null}   - [[lat,lng], ...] or null if fewer than 2 valid points
     */
    _buildRouteWaypoints(orders) {
        const points = [];
        // Only include the actual order stop coordinates (pickup + dropoff / waypoints).
        // Do NOT prepend the driver/vehicle current GPS location — that adds an extra
        // OSRM waypoint that is not part of the selected orders and produces incorrect
        // route geometry (e.g. 3 points for a 1-order plan with 2 stops).
        for (const item of orders) {
            const stops = this._getOrderStops(item.order);
            for (const stop of stops) {
                if (stop.lat && stop.lng) {
                    points.push([stop.lat, stop.lng]);
                }
            }
        }
        return points.length >= 2 ? points : null;
    }

    /**
     * Extract { lat, lng } from a place object.
     *
     * Handles multiple serialization formats:
     *   1. GeoJSON Point with type:    { type: 'Point', coordinates: [lng, lat] }
     *   2. GeoJSON Point without type: { coordinates: [lng, lat] }
     *      (LaravelMysqlSpatial SpatialExpression may omit the type field)
     *   3. Ember Data model / plain object with latitude/longitude properties
     *   4. Flat lat/lng on the location object itself
     *   5. Numeric array [lat, lng] (some internal formats)
     *
     * Note: GeoJSON uses [lng, lat] order, not [lat, lng].
     *
     * @param {Object} place
     * @returns {{ lat: number, lng: number } | null}
     */
    _placeCoords(place) {
        if (!place) return null;
        const loc = place.location;
        if (loc) {
            // GeoJSON Point — with or without the type field.
            // LaravelMysqlSpatial SpatialExpression may serialize without type.
            if (isArray(loc.coordinates) && loc.coordinates.length >= 2) {
                const lng = parseFloat(loc.coordinates[0]);
                const lat = parseFloat(loc.coordinates[1]);
                // Use isFinite to accept 0 as a valid coordinate (not just truthy)
                if (isFinite(lat) && isFinite(lng) && (lat !== 0 || lng !== 0)) {
                    return { lat, lng };
                }
            }
            // Flat lat/lng on the location object itself
            if (loc.lat !== undefined && loc.lng !== undefined) {
                const lat = parseFloat(loc.lat);
                const lng = parseFloat(loc.lng);
                if (isFinite(lat) && isFinite(lng) && (lat !== 0 || lng !== 0)) {
                    return { lat, lng };
                }
            }
            // Numeric array [lat, lng] (some internal formats)
            if (isArray(loc) && loc.length >= 2) {
                const lat = parseFloat(loc[0]);
                const lng = parseFloat(loc[1]);
                if (isFinite(lat) && isFinite(lng) && (lat !== 0 || lng !== 0)) {
                    return { lat, lng };
                }
            }
        }
        // Direct latitude/longitude properties (Ember Data model or plain object)
        const directLat = parseFloat(place.latitude ?? place.lat);
        const directLng = parseFloat(place.longitude ?? place.lng);
        if (isFinite(directLat) && isFinite(directLng) && (directLat !== 0 || directLng !== 0)) {
            return { lat: directLat, lng: directLng };
        }
        return null;
    }

    /**
     * Normalise an order's stops into a flat array of { lat, lng, address, label }
     * regardless of whether the order uses pickup/dropoff or a waypoints array.
     *
     * Works with both plain JSON objects (from orchestrator/orders endpoint) and
     * Ember Data model records. Handles GeoJSON Point location format.
     *
     * - Pickup/dropoff orders: returns [pickup, dropoff] (either may be absent)
     * - Multi-drop orders (payload.waypoints): returns each waypoint's place in
     *   sequence order, labelled by stop number (1, 2, 3…)
     *
     * @param {Object} order
     * @returns {Array<{lat: number, lng: number, address: string, label: string}>}
     */
    _getOrderStops(order) {
        const payload = order?.payload;
        if (!payload) return [];

        // Multi-drop: payload has a non-empty waypoints array and no pickup/dropoff.
        // NOTE: isMultiDrop is an Ember Data computed property and won't exist on
        // plain JSON objects returned by the orchestrator/orders endpoint.
        const waypoints = payload.waypoints;
        const hasWaypoints = isArray(waypoints) && waypoints.length > 0;
        const isMultiDrop = payload.isMultiDrop === true || (hasWaypoints && !payload.pickup && !payload.dropoff);
        if (isMultiDrop && hasWaypoints) {
            const sorted = [...waypoints].sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
            return sorted
                .map((wp, idx) => {
                    const place = wp.place ?? wp;
                    const coords = this._placeCoords(place);
                    if (!coords) return null;
                    return { ...coords, address: place.address ?? '', name: place.name ?? '', label: String(idx + 1), stopType: 'waypoint' };
                })
                .filter(Boolean);
        }

        // Standard pickup → dropoff order
        const stops = [];
        const pickup = payload.pickup;
        const dropoff = payload.dropoff;
        const pickupCoords = this._placeCoords(pickup);
        const dropoffCoords = this._placeCoords(dropoff);
        // Shared order-level metadata attached to each stop so the template
        // can render notes, time windows, and POD requirements without
        // needing to traverse back up to the parent order.
        const orderNotes = order?.notes || null;
        const timeWindowStart = order?.time_window_start || order?.scheduled_at || null;
        const timeWindowEnd = order?.time_window_end || null;
        const requiresPod = !!(order?.require_pod ?? order?.meta?.require_pod);
        // Address fallbacks: the orchestrator/orders endpoint may return an empty
        // place.address string. Fall back to order-level pickup_name / dropoff_name
        // fields which are always populated from the API resource.
        if (pickupCoords) {
            const addr = pickup?.address || order?.pickup_name || order?.payload?.pickup?.name || '';
            stops.push({
                ...pickupCoords,
                address: addr,
                name: pickup?.name || order?.pickup_name || '',
                label: 'P',
                stopType: 'pickup',
                notes: orderNotes,
                timeWindowStart,
                timeWindowEnd,
                requiresPod,
            });
        }
        if (dropoffCoords) {
            const addr = dropoff?.address || order?.dropoff_name || order?.payload?.dropoff?.name || '';
            stops.push({
                ...dropoffCoords,
                address: addr,
                name: dropoff?.name || order?.dropoff_name || '',
                label: 'D',
                stopType: 'dropoff',
                notes: orderNotes,
                timeWindowStart,
                timeWindowEnd,
                requiresPod,
            });
        }
        return stops;
    }

    /**
     * HBS-callable wrapper around _getOrderStops.
     * Returns a normalised stop array for any order type.
     *
     * @param {Object} order
     * @returns {Array<{lat, lng, address, label}>}
     */
    @action getOrderStops(order) {
        return this._getOrderStops(order);
    }

    /**
     * Build the HTML string for a waypoint marker.
     * Used via the ember-leaflet {{div-icon html=(this.waypointIconHtml ...)}} helper
     * in the HBS template — ember-leaflet's {{div-icon}} constructs the proper
     * L.DivIcon instance, so we only need to return the HTML string here.
     *
     * @param {string} label   - Marker label ("P", "D", or a stop number)
     * @param {string} bgColor - CSS background color
     * @returns {string}
     */
    @action waypointIconHtml(label, bgColor) {
        return waypointIconHtml(label, bgColor);
    }

    /**
     * Return a letter label (A, B, C, ...) for a stop at the given 0-based index.
     * Matches the labels shown on the map markers so the user can cross-reference
     * the route list with the map easily.
     *
     * @param {number} index - 0-based stop index
     * @returns {string} e.g. 'A', 'B', 'C', ..., 'Z', 'AA', 'AB', ...
     */
    @action getStopLabel(index) {
        const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        let label = '';
        let n = index;
        do {
            label = alphabet[n % 26] + label;
            n = Math.floor(n / 26) - 1;
        } while (n >= 0);
        return label;
    }

    _groupByVehicle(assignments) {
        const groups = {};
        for (const assignment of assignments) {
            const { vehicle_id } = assignment;
            if (!groups[vehicle_id]) {
                const vehicle = this.availableVehicles.find((v) => v.public_id === vehicle_id);
                // vehicle.driver is an async belongsTo proxy — resolve from availableDrivers by driver_id
                const driver = this.availableDrivers.find((d) => d.public_id === assignment.driver_id) ?? this.availableDrivers.find((d) => this._driverVehicleId(d) === vehicle_id);
                groups[vehicle_id] = { vehicle, driver, orders: [] };
            }
            const order = this.unassignedOrders.find((o) => o.public_id === assignment.order_id);
            if (order) {
                groups[vehicle_id].orders.push({
                    order,
                    sequence: assignment.sequence,
                    arrival: assignment.arrival,
                    _overridden: assignment._overridden ?? false,
                });
            }
        }
        for (const g of Object.values(groups)) {
            g.orders.sort((a, b) => (a.sequence ?? 0) - (b.sequence ?? 0));
        }
        return groups;
    }

    get phaseCount() {
        return this.phases.length;
    }

    // ── Formatters ────────────────────────────────────────────────────────────

    formatDuration(seconds) {
        if (!seconds) return '';
        const h = Math.floor(seconds / 3600);
        const m = Math.floor((seconds % 3600) / 60);
        return h > 0 ? `${h}h ${m}m` : `${m}m`;
    }

    formatDistance(metres) {
        if (!metres) return '';
        return metres >= 1000 ? `${(metres / 1000).toFixed(1)} km` : `${metres} m`;
    }

    /* The classic layout's markers: see Map::PlainCards. */

    @action orderStopCard(order, stop, item = null) {
        const isWaypoint = stop.stopType === 'waypoint';
        return this._stopCard(stop, {
            title: order.tracking ?? order.public_id,
            number: stop.label,
            role: isWaypoint ? null : stop.label === 'P' ? 'pickup' : 'dropoff',
            order: { id: order.public_id, tracking: order.tracking ?? order.public_id },
            customer: order.customer_name ?? order.customer?.name,
            window: this.formatTimeWindow(order.time_window_start, order.time_window_end),
            eta: item?.arrival ? this.formatUnixTime(item.arrival) : null,
        });
    }

    @action async openMarkerRecord({ type, record }) {
        try {
            await this.resourceRegistry.open(record, { resourceType: type });
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    formatUnixTime(unix) {
        if (!unix) return '';
        return new Date(unix * 1000).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
    }
    /**
     * Format an ISO 8601 datetime string as a short HH:MM time.
     * Used to display time_window_start / time_window_end on stop rows.
     *
     * @param {string|null} iso - ISO 8601 string or null
     * @returns {string}
     */
    @action formatIsoTime(iso) {
        if (!iso) return '';
        try {
            return new Date(iso).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
        } catch {
            return '';
        }
    }
    /**
     * Build a compact time-window label from ISO start/end strings.
     * Examples: "09:00", "09:00 – 11:00"
     *
     * @param {string|null} start
     * @param {string|null} end
     * @returns {string}
     */
    @action formatTimeWindow(start, end) {
        const s = this.formatIsoTime(start);
        const e = this.formatIsoTime(end);
        if (s && e && s !== e) return `${s} – ${e}`;
        return s || e || '';
    }

    // ── Panel resize ──────────────────────────────────────────────────────────

    /**
     * Begin dragging the left panel resize handle.
     * Attaches mousemove/mouseup listeners to the document for the duration
     * of the drag so the resize works even when the cursor leaves the handle.
     */
    @action startLeftResize(event) {
        event.preventDefault();
        const startX = event.clientX;
        const startWidth = this.leftPanelWidth;

        const onMove = (e) => {
            const delta = e.clientX - startX;
            const next = Math.min(480, Math.max(200, startWidth + delta));
            this.leftPanelWidth = next;
        };
        const onUp = () => {
            document.removeEventListener('mousemove', onMove);
            document.removeEventListener('mouseup', onUp);
            document.body.style.cursor = '';
            document.body.style.userSelect = '';
        };

        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
        document.addEventListener('mousemove', onMove);
        document.addEventListener('mouseup', onUp);
    }

    /**
     * Begin dragging the right panel resize handle.
     * Dragging left increases the panel width (delta is inverted).
     */
    @action startRightResize(event) {
        event.preventDefault();
        const startX = event.clientX;
        const startWidth = this.rightPanelWidth;

        const onMove = (e) => {
            const delta = startX - e.clientX; // inverted: drag left = wider
            const next = Math.min(560, Math.max(240, startWidth + delta));
            this.rightPanelWidth = next;
        };
        const onUp = () => {
            document.removeEventListener('mousemove', onMove);
            document.removeEventListener('mouseup', onUp);
            document.body.style.cursor = '';
            document.body.style.userSelect = '';
        };

        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
        document.addEventListener('mousemove', onMove);
        document.addEventListener('mouseup', onUp);
    }

    // ══ Canvas (Map-Canvas+) ═══════════════════════════════════════════════════
    // The window over the shared live map: steps in its bar, the plan drawn on
    // the map through mapManager, the window snapped to suit each step.

    get isCanvas() {
        return Boolean(this.canvasShell?.isCanvas);
    }

    /** The stepper: number, label, a status line, and whether it is done, current or out of reach. */
    get canvasSteps() {
        const t = (key, options) => this.intl.t(`orchestrator.canvas.${key}`, options);
        const current = CANVAS_STEPPER.indexOf(this.step);
        const hasPlan = this.hasProposedPlan;
        const status = {
            pool: this.importOpen ? t('status-importing') : t('status-orders', { count: this.runOrderCount }),
            resources: t('status-drivers', { count: this.runDriverCount }),
            plan: t('status-phases', { count: this.phases?.length || 1 }),
            review: hasPlan ? t('status-routes', { count: this.planTotals.routes }) : '—',
            commit: hasPlan ? t('status-publish') : '—',
        };
        return CANVAS_STEPPER.map((id, index) => ({
            id,
            number: index + 1,
            label: t(`step-${id}`),
            status: status[id],
            current: id === this.step,
            done: current > -1 && index < current,
            disabled: (id === 'review' || id === 'commit') && !hasPlan,
        }));
    }

    get stepIndex() {
        return CANVAS_STEPS.indexOf(this.step);
    }

    @action setStep(step) {
        if (!CANVAS_STEPS.includes(step) || step === this.step) return;
        if ((step === 'review' || step === 'commit') && !this.hasProposedPlan) return;
        if (this.step === 'resources') this.resourcesHighlight = null;
        this.step = step;
        this._snapForStep();
        this._fitOnDraw = true;
        if (step === 'plans') {
            this.loadRuns.perform();
        }
        this._scheduleMapDraw();
        this._syncChips();
    }

    /** The bar's Plans button: the day's runs, or back to the steps. */
    @action togglePlans() {
        if (this.step === 'plans') {
            this.setStep(this._stepBeforePlans ?? 'pool');
            if (this.step === 'plans') this.setStep('pool');
            return;
        }
        this._stepBeforePlans = this.step;
        this.setStep('plans');
    }

    /**
     * Snap the window to the step's zone. The Orchestrator sizes its own window (it is
     * registered as page-sized, so it has no snap menu), so the step's zone always wins.
     */
    /** Where the window sits for the current step: the board fills the canvas; routes and timeline sit under the map. */
    get _stepZone() {
        return this.step === 'review' && this.reviewView === 'board' ? null : (CANVAS_STEP_ZONES[this.step] ?? 'left-third');
    }

    _snapForStep() {
        const workspace = this.workspace;
        const tab = workspace?.activeTab;
        if (!tab?.id || typeof workspace.snapTab !== 'function') return;
        const zone = this._stepZone;
        if ((tab.window?.zone ?? null) === zone && !tab.window?.minimized) return;
        workspace.snapTab(tab.id, zone);
    }

    @action onCanvasInsert(element) {
        this._canvasActive = true;
        this.canvasBodyElement = element;
        // Deferred: the portal target is read by this render's template.
        next(this, () => {
            if (this.isDestroying || this.isDestroyed) return;
            this.canvasContentElement = element.closest('.fb-canvas-content') ?? document.querySelector('.fb-canvas-content');
            this._snapForStep();
            this._fitOnDraw = true;
            this._scheduleMapDraw();
            this._syncChips();
        });
    }

    /** The live map (re)started under the window, e.g. on a direct load: draw on it again. */
    @action onMapReadyChange() {
        if (!this._canvasActive || !this.mapManager.isReady) return;
        this._fitOnDraw = true;
        this._scheduleMapDraw();
    }

    @action onCanvasDestroy() {
        this._canvasActive = false;
        this.drawCanvasMap.cancelAll();
        this._clearCanvasMap();
        this._clearSelectionRing();
        this.canvasShell?.setChips?.([]);
    }

    // ── The day ───────────────────────────────────────────────────────────────

    get dayDate() {
        return parseISO(this.day);
    }

    get dayLabel() {
        return formatDate(this.dayDate, 'EEE d MMM');
    }

    get dayRelative() {
        const today = localDay(new Date());
        if (this.day === today) return this.intl.t('orchestrator.canvas.today');
        if (this.day === localDay(addDays(new Date(), 1))) return this.intl.t('orchestrator.canvas.tomorrow');
        return null;
    }

    @action shiftDay(days) {
        this.setDay(localDay(addDays(this.dayDate, days)));
    }

    /** Plan another day (Y-m-d): its pool, resources, current routes and plans. */
    @action setDay(day) {
        if (!day || day === this.day) return;
        this.day = day;
        this.openedRun = null;
        this.openedRunOrders = [];
        this.selectedOrderIds = new Set();
        this.currentRoutes = null;
        this._fitOnDraw = true;
        if (this.isCanvas) {
            this.loadOrders.perform();
            this.loadResources.perform();
            if (this.hasProposedPlan) this.loadCurrentRoutes.perform();
        }
        if (this.step === 'plans') {
            this.loadRuns.perform();
        }
        this._scheduleMapDraw();
        this._syncChips();
    }

    /** The pool for the day: unassigned orders scheduled on it, and those with no date. */
    @cached
    get dayOrders() {
        // The canvas loads the day from the server (date + include_undated): its pool is what came back.
        if (this.isCanvas) return this.unassignedOrders ?? [];
        const day = this.day;
        return (this.unassignedOrders ?? []).filter((order) => {
            const orderDay = localDay(order.scheduled_at);
            return orderDay === null || orderDay === day;
        });
    }

    get undatedCount() {
        return this.dayOrders.filter((order) => !order.scheduled_at).length;
    }

    /** How many orders the next run takes: the ticked ones, else the whole pool. */
    get runOrderCount() {
        return this.selectedOrderIds.size > 0 ? this.selectedOrderIds.size : this.dayOrders.length;
    }

    // ── Import (a sheet beside the window) ────────────────────────────────────

    /** A file dropped on the pool comes along to the sheet. */
    importFile = null;

    @action openImport(file = null) {
        if (!this.isCanvas) {
            return this.openImportModal();
        }
        this.importFile = file instanceof File ? file : null;
        this.importOpen = true;
    }

    @action closeImport() {
        this.importOpen = false;
        this.importFile = null;
    }

    @action onImported() {
        this.importOpen = false;
        this.importFile = null;
        this.loadOrders.perform();
    }

    @action orderKg(order) {
        return this._orderKg(order);
    }

    // ── Resources ─────────────────────────────────────────────────────────────

    @action setVehicleSelection(ids) {
        this.selectedVehicleIds = new Set(ids ?? []);
        this._scheduleMapDraw();
    }

    @action setDriverSelection(ids) {
        this.selectedDriverIds = new Set(ids ?? []);
        this._scheduleMapDraw();
    }

    /** Drivers or vehicles: switching clears the other's ticks, so a run never mixes them. */
    @action setResourceMode(mode) {
        const next = mode === 'vehicles' ? 'vehicles' : 'drivers';
        if (next === this.resourceMode) return;
        this.resourceMode = next;
        this.selectedVehicleIds = new Set();
        this.selectedDriverIds = new Set();
        this._scheduleMapDraw();
    }

    @action setIgnoreVehicleConstraints(value) {
        this.ignoreVehicleConstraints = Boolean(value);
    }

    @action setStartAt(value) {
        this.startAt = value === 'home_hub' ? 'home_hub' : 'current_location';
    }

    /**
     * A driver's vehicle, by public id. Driver records carry the vehicle's uuid, not its
     * public id, so it comes from the planning resources or the loaded vehicles.
     *
     * @param {Object|String} driverOrId A driver, or its public id
     * @returns {String|null}
     */
    _driverVehicleId(driverOrId) {
        const driver = typeof driverOrId === 'string' ? this.availableDrivers.find((d) => d.public_id === driverOrId) : driverOrId;
        const id = driver?.public_id ?? (typeof driverOrId === 'string' ? driverOrId : null);
        const fromResources = id ? this.resourceInfo?.drivers?.[id]?.vehicle_id : null;
        if (fromResources) return fromResources;
        if (driver?.vehicle_id) return driver.vehicle_id;
        const uuid = driver?.vehicle_uuid;
        return uuid ? (this.availableVehicles.find((v) => v.uuid === uuid || v.id === uuid)?.public_id ?? null) : null;
    }

    /** The vehicles a run would send: ticked ones and the ticked drivers' vehicles, else all. */
    @cached
    get runVehicles() {
        const ids = new Set(this.selectedVehicleIds);
        for (const driverId of this.selectedDriverIds) {
            const vehicleId = this._driverVehicleId(driverId);
            if (vehicleId) ids.add(vehicleId);
        }
        return ids.size ? this.availableVehicles.filter((v) => ids.has(v.public_id)) : this.availableVehicles;
    }

    get runDriverCount() {
        if (this.selectedDriverIds.size) return this.selectedDriverIds.size;
        return this.runVehicles.filter((v) => v.driver?.id || v.driver_name).length;
    }

    get runCapacityKg() {
        return this.runVehicles.reduce((sum, v) => sum + this._capacityKg(v), 0);
    }

    /** The weight of the orders the next run takes, in kg. */
    get runWeightKg() {
        const ids = this.selectedOrderIds;
        const orders = ids.size ? this.dayOrders.filter((o) => ids.has(o.public_id)) : this.dayOrders;
        return orders.reduce((sum, order) => sum + this._orderKg(order), 0);
    }

    /** "1,240 kg of 3,000 kg capacity", for the Plan step. */
    get runLoadLabel() {
        const weight = Math.round(this.runWeightKg);
        const capacity = Math.round(this.runCapacityKg);
        if (!weight && !capacity) return null;
        return this.intl.t('orchestrator.canvas.load-of-capacity', { weight: weight.toLocaleString(), capacity: capacity ? capacity.toLocaleString() : '—' });
    }

    /** What the engines fill a vehicle to, by weight: the day's capacity, else the payload capacity. */
    _capacityKg(vehicle) {
        const info = this.resourceInfo?.vehicles?.[vehicle?.public_id];
        const kg = parseFloat(info?.capacity?.weight_kg);
        if (isFinite(kg) && kg > 0) return kg;
        return parseFloat(vehicle?.payload_capacity) || 0;
    }

    /** The vehicle's home hub for the day, with its position: { id, name, address, lat, lng } or null. */
    _homeOf(vehicleId) {
        const home = this.resourceInfo?.vehicles?.[vehicleId]?.home_place;
        if (!home) return null;
        const lat = parseFloat(home.location?.latitude);
        const lng = parseFloat(home.location?.longitude);
        const located = isFinite(lat) && isFinite(lng) && (lat !== 0 || lng !== 0);
        return { id: home.id, name: home.name || home.address || home.id, address: home.address ?? '', lat: located ? lat : null, lng: located ? lng : null };
    }

    /** The shift the route keeps: the driver's for the day, else the vehicle's window. */
    _shiftOf(vehicle, driverId) {
        const info = this.resourceInfo ?? {};
        const id = driverId ?? info.vehicles?.[vehicle?.public_id]?.driver_id ?? null;
        const shift = id ? info.drivers?.[id]?.shift : null;
        if (shift?.start || shift?.end) return { start: shift.start ?? null, end: shift.end ?? null };
        return { start: vehicle?.time_window_start ?? null, end: vehicle?.time_window_end ?? null };
    }

    // ── Plan ──────────────────────────────────────────────────────────────────

    @action setConstraint(key, value) {
        this.planConstraints = { ...this.planConstraints, [key]: Boolean(value) };
    }

    @action setPickupsFirst(value) {
        this.pickupsFirst = Boolean(value);
    }

    // ── Review ────────────────────────────────────────────────────────────────

    @action setReviewView(view) {
        this.reviewView = ['timeline', 'board'].includes(view) ? view : 'routes';
        this._snapForStep();
    }

    @action toggleRejected(vehicleId, rejected) {
        const ids = new Set(this.rejectedVehicleIds);
        const reject = rejected ?? !ids.has(vehicleId);
        reject ? ids.add(vehicleId) : ids.delete(vehicleId);
        this.rejectedVehicleIds = ids;
        this._scheduleMapDraw();
        this._syncChips();
    }

    @action setPublishMode(mode) {
        this.publishMode = ['now', 'at', 'draft'].includes(mode) ? mode : 'now';
    }

    @action setPublishTime(event) {
        this.publishTime = event?.target?.value ?? event ?? '06:00';
    }

    @action selectStop(vehicleId, orderId) {
        const same = this.selectedStop?.vehicleId === vehicleId && this.selectedStop?.orderId === orderId;
        this.selectedStop = same ? null : { vehicleId, orderId };
        this._focusKey = null;
        this._drawSelectionRing();
    }

    @action rerunUnplaced() {
        return this.rerunOrders.perform(this.unplacedOrders.map((item) => item.id));
    }

    // ── Unplaced: quick fixes per reason ──────────────────────────────────────

    /** The drivers a skill can go to: those of the run's vehicles first, then the rest. */
    get skillDrivers() {
        const inRun = new Set(this.runVehicles.map((v) => v.public_id));
        const info = this.resourceInfo?.drivers ?? {};
        return [...this.availableDrivers]
            .map((driver) => ({
                id: driver.public_id,
                name: driver.name ?? driver.public_id,
                inRun: inRun.has(this._driverVehicleId(driver)),
                skills: info[driver.public_id]?.skills ?? (Array.isArray(driver.skills) ? driver.skills : []),
            }))
            .sort((a, b) => Number(b.inRun) - Number(a.inRun) || String(a.name).localeCompare(String(b.name)));
    }

    /** Give a driver the skills the orders need (driver `skills`), then plan those orders again. */
    @task({ drop: true }) *giveSkill(orderIds, driverId, skills) {
        const driver = this.skillDrivers.find((d) => d.id === driverId);
        const wanted = (skills ?? []).filter(Boolean);
        if (!driver || !wanted.length) return;
        try {
            const next = [...new Set([...(driver.skills ?? []), ...wanted])];
            yield this.fetch.put(`drivers/${driverId}`, { driver: { skills: next } });
            this.notifications.success(this.intl.t('orchestrator.canvas.fix-skill-given', { name: driver.name, skills: wanted.join(', ') }));
            yield this.loadResources.perform();
            // The driver's vehicle must be in the run for the skill to count.
            const vehicleId = this._driverVehicleId(driverId);
            if (vehicleId && (this.selectedVehicleIds.size || this.selectedDriverIds.size) && !this.runVehicles.some((v) => v.public_id === vehicleId)) {
                if (this.resourceMode === 'drivers') {
                    this.selectedDriverIds = new Set([...this.selectedDriverIds, driverId]);
                } else {
                    this.selectedVehicleIds = new Set([...this.selectedVehicleIds, vehicleId]);
                }
            }
            yield this.rerunOrders.perform(orderIds);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Widen an order's time window (the order's own update), then plan it again. */
    @task({ drop: true }) *widenWindow(orderId, start, end) {
        const order = this.unassignedOrders.find((o) => o.public_id === orderId);
        if (!order || !start || !end) return;
        const at = (clock) => {
            const date = new Date(`${localDay(order.time_window_start ?? order.scheduled_at) ?? this.day}T${clock}:00`);
            return isNaN(date.getTime()) ? null : date.toISOString();
        };
        const windowStart = at(start);
        const windowEnd = at(end);
        if (!windowStart || !windowEnd || windowEnd <= windowStart) {
            this.notifications.warning(this.intl.t('orchestrator.canvas.fix-window-invalid'));
            return;
        }
        try {
            yield this.fetch.put(`orders/${orderId}`, { order: { time_window_start: windowStart, time_window_end: windowEnd } });
            this.unassignedOrders = this.unassignedOrders.map((o) => (o.public_id === orderId ? { ...o, time_window_start: windowStart, time_window_end: windowEnd } : o));
            this.notifications.success(this.intl.t('orchestrator.canvas.fix-window-saved', { order: order.tracking ?? orderId, window: `${start} – ${end}` }));
            yield this.rerunOrders.perform([orderId]);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    /** Resources, to add a vehicle (`vehicles`) or choose where routes start (`start`); the plan stays. */
    @action openResourcesFor(highlight) {
        this.setStep('resources');
        this.resourcesHighlight = highlight === 'start' ? 'start' : 'vehicles';
    }

    @action dismissResourcesHighlight() {
        this.resourcesHighlight = null;
    }

    /** An order's own page, to fix what the engine needs (coordinates, a payload). */
    @action openOrder(orderId) {
        return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', orderId);
    }

    // ── Compared with the day's current routes ────────────────────────────────

    /**
     * Per route of the plan, against the driver's route already on the day (the commit adds
     * the plan's stops to it): `{ isNew, stops, km, finish, later, label }` by vehicle id.
     * The figures are the plan's: stops and km it adds, and how its finish compares with the
     * current route's.
     */
    @cached
    get routeChanges() {
        const current = this.currentRoutes;
        if (!Array.isArray(current)) return {};
        const t = (key, options) => this.intl.t(`orchestrator.canvas.${key}`, options);
        const base = this.dayDate;
        const changes = {};
        for (const row of this.reviewRows) {
            if (row.unused) continue;
            const existing = current.find((m) => (row.driverId && m.driver?.id === row.driverId) || m.vehicle?.id === row.vehicleId) ?? null;
            if (!existing) {
                changes[row.vehicleId] = { isNew: true, label: t('compare-new'), title: t('compare-new-title') };
                continue;
            }
            const open = Math.max((existing.total ?? 0) - (existing.done ?? 0), 0);
            const km = (row.distanceM || 0) / 1000;
            const was = this._minutesOf(existing.finish_at, base);
            const diff = was !== null && row.finishMin !== null ? Math.round(row.finishMin - was) : null;
            const parts = [t('compare-stops', { count: row.stopCount })];
            if (km) parts.push(t('compare-km', { km: km.toFixed(1) }));
            if (diff) parts.push(t(diff > 0 ? 'compare-later' : 'compare-earlier', { minutes: Math.abs(diff) }));
            changes[row.vehicleId] = {
                isNew: false,
                later: diff !== null && diff > 0,
                label: parts.join(' · '),
                title: t('compare-title', { id: existing.id, stops: open, finish: was !== null ? this._clock(was) : '—' }),
            };
        }
        return changes;
    }

    /** "3 routes change, 2 new" over the accepted routes, once the day's routes are known. */
    get changeSummary() {
        if (!Array.isArray(this.currentRoutes)) return null;
        const changes = this.routeChanges;
        let added = 0;
        let changed = 0;
        for (const row of this.acceptedRows) {
            const change = changes[row.vehicleId];
            if (!change) continue;
            change.isNew ? (added += 1) : (changed += 1);
        }
        return this.intl.t('orchestrator.canvas.compare-summary', { changed, added });
    }

    /** The plan as committed: overrides applied. */
    @cached
    get finalAssignments() {
        return (this.proposedPlan ?? []).map((assignment) => {
            const override = this.manualOverrides[assignment.order_id];
            return override ? { ...assignment, ...override } : assignment;
        });
    }

    /** One row per route of the proposed plan, with its figures and issues. */
    @cached
    get reviewRows() {
        if (!this.hasProposedPlan) return [];
        const rows = this._buildRows(this.finalAssignments, this.unassignedOrders, { rejected: this.rejectedVehicleIds, summary: this.runSummary });
        // Ticked vehicles the engine left empty: say so, as the plan doesn't use them.
        if (this.selectedVehicleIds.size) {
            const used = new Set(rows.map((row) => row.vehicleId));
            for (const vehicleId of this.selectedVehicleIds) {
                if (used.has(vehicleId)) continue;
                const vehicle = this.availableVehicles.find((v) => v.public_id === vehicleId);
                if (!vehicle) continue;
                rows.push({
                    ...this._rowIdentity(vehicle, null, vehicleId),
                    unused: true,
                    stops: [],
                    stopCount: 0,
                    startMin: null,
                    finishMin: null,
                    shiftStart: null,
                    shiftEnd: null,
                    load: null,
                    issues: [this.intl.t('orchestrator.canvas.not-used')],
                });
            }
        }
        return rows;
    }

    get acceptedRows() {
        return this.reviewRows.filter((row) => !row.unused && !row.rejected);
    }

    get acceptedOrderCount() {
        return this.acceptedRows.reduce((sum, row) => sum + row.stopCount, 0);
    }

    get rejectedOrderCount() {
        return this.reviewRows.filter((row) => row.rejected).reduce((sum, row) => sum + row.stopCount, 0);
    }

    get planTotals() {
        const rows = this.reviewRows.filter((row) => !row.unused);
        const distance = rows.reduce((sum, row) => sum + (row.distanceM || 0), 0);
        const duration = rows.reduce((sum, row) => sum + (row.durationS || 0), 0);
        const placed = rows.reduce((sum, row) => sum + row.stopCount, 0);
        return {
            placed,
            total: placed + this.unplacedOrders.length,
            routes: rows.length,
            distance: this.formatDistance(distance),
            driving: this.formatDuration(duration),
        };
    }

    /** The orders the engine couldn't place, with its reason for each. */
    @cached
    get unplacedOrders() {
        return (this.unassignedAfterRun ?? []).map((entry) => {
            const id = entry?.public_id ?? entry;
            const order = this.unassignedOrders.find((o) => o.public_id === id) ?? null;
            const reason = this.unassignedReasons?.[id] ?? null;
            const window = order ? this.formatTimeWindow(order.time_window_start, order.time_window_end) : '';
            const weight = order ? this._orderKg(order) : 0;
            return {
                id,
                order,
                tracking: order?.tracking ?? id,
                address: order ? (this._getOrderStops(order).at(-1)?.address ?? '') : '',
                reason: reason?.reason ?? null,
                message: reason?.message ?? this.intl.t('orchestrator.canvas.no-reason'),
                // Why each vehicle of the run could not take it, when the server says.
                details: (reason?.details ?? []).map((detail) => {
                    const label = [detail.vehicle_label, detail.driver_name].filter(Boolean).join(' · ');
                    const message = detail.message ?? '';
                    return { key: `${detail.vehicle_id ?? label}`, label: label && !message.includes(detail.vehicle_label ?? '\u0000') ? label : '', message, reason: detail.reason ?? null };
                }),
                window,
                weight: weight ? `${Math.round(weight).toLocaleString()} kg` : '',
            };
        });
    }

    /** The day as hours, for the Timeline: its range, ticks, rows and the unplaced row. */
    @cached
    get reviewTimeline() {
        return this._timeline(this.reviewRows, this.unplacedOrders);
    }

    // ── Plans ─────────────────────────────────────────────────────────────────

    @task({ restartable: true }) *loadRuns() {
        try {
            const result = yield this.fetch.get('fleet-ops/orchestrator/runs', { date: this.day });
            this.runs = result?.runs ?? [];
        } catch (error) {
            this.runs = [];
            this.notifications.serverError(error);
        }
    }

    @task({ restartable: true }) *openRun(id) {
        try {
            const result = yield this.fetch.get(`fleet-ops/orchestrator/runs/${id}`);
            const run = result?.run ?? null;
            if (!run) return;
            const ids = new Set(run.order_ids ?? []);
            (run.assignments ?? []).forEach((a) => ids.add(a.order_id));
            let orders = this.unassignedOrders.filter((o) => ids.has(o.public_id));
            // A committed plan's orders are assigned now, so the pool doesn't hold them.
            if (orders.length < ids.size) {
                const all = yield this.fetch.get('fleet-ops/orchestrator/orders', { limit: 1000 });
                orders = (all?.orders ?? []).filter((o) => ids.has(o.public_id));
            }
            this.openedRun = run;
            this.openedRunOrders = orders;
            this._fitOnDraw = true;
            this._scheduleMapDraw();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action closeRun() {
        this.openedRun = null;
        this.openedRunOrders = [];
        this._scheduleMapDraw();
    }

    @cached
    get openedRunRows() {
        const run = this.openedRun;
        if (!run) return [];
        const summary = run.summary && typeof run.summary === 'object' && !Array.isArray(run.summary) ? run.summary : null;
        return this._buildRows(run.assignments ?? [], this.openedRunOrders, { summary });
    }

    /** A draft run goes back into Review as the proposed plan. */
    @action openRunInReview(run) {
        const source = run?.assignments ? run : this.openedRun;
        if (!source?.assignments?.length) return;
        this._clearRoutingControls();
        this.proposedPlan = source.assignments.map((a) => ({ ...a }));
        this.planRunId = source.id ?? null;
        this.unassignedAfterRun = source.unassigned ?? [];
        this.unassignedReasons = source.unassigned_reasons && typeof source.unassigned_reasons === 'object' ? { ...source.unassigned_reasons } : {};
        this.manualOverrides = {};
        this.rejectedVehicleIds = new Set();
        this.isCommitted = false;
        const summaries = {};
        for (const a of source.assignments) {
            if (a.vehicle_id && !summaries[a.vehicle_id]) {
                summaries[a.vehicle_id] = { duration: a.route_duration ?? null, distance: a.route_distance ?? null };
            }
        }
        this.routeSummaries = summaries;
        this.ranPhaseTypes = new Set([source.mode].filter(Boolean));
        this.runSummary = source.summary && typeof source.summary === 'object' && !Array.isArray(source.summary) ? source.summary : null;
        if (source.scheduled_date && source.scheduled_date !== this.day) {
            this.day = source.scheduled_date;
            // The pool and resources are the day's: load the run's day.
            this.loadOrders.perform();
            this.loadResources.perform();
        }
        this.openedRun = null;
        this.openedRunOrders = [];
        this.setStep('review');
        this.loadCurrentRoutes.perform();
    }

    /** Open a run from the list: a draft opens in Review, a committed one draws on the map. */
    @action async chooseRun(run) {
        if (this.openedRun?.id === run.id) {
            return this.closeRun();
        }
        await this.openRun.perform(run.id);
    }

    @action reviewDraft() {
        return this.openRunInReview(this.openedRun);
    }

    /**
     * Open Routes for the plan's routes: the day, and the run's first route open in its sheet
     * (Routes shows one route at a time, so the others are in its rail).
     */
    @action adjustInRoutes(manifest = null) {
        const queryParams = { date: this.openedRun?.scheduled_date ?? this.day };
        const id = typeof manifest === 'string' ? manifest : (this.openedRun?.manifest_ids?.[0] ?? null);
        if (id) queryParams.manifest = id;
        return this.hostRouter.transitionTo('console.fleet-ops.operations.routes.index', { queryParams });
    }

    @action newPlan() {
        this.closeRun();
        this.setStep('pool');
    }

    // ── Rows, shared by Review and Plans ──────────────────────────────────────

    _rowIdentity(vehicle, driver, vehicleId) {
        const name = driver?.name ?? vehicle?.driver?.name ?? vehicle?.driver_name ?? null;
        const code = vehicle?.call_sign || vehicle?.plate_number || vehicle?.public_id || vehicleId;
        const model = [vehicle?.make, vehicle?.model].filter(Boolean).join(' ') || vehicle?.display_name || '';
        return {
            vehicleId,
            driverId: driver?.public_id ?? null,
            vehicle,
            driver,
            name: name ?? vehicle?.display_name ?? vehicleId,
            vehicleLabel: [code, model].filter(Boolean).join(' · '),
            initials: this._initials(name ?? vehicle?.display_name ?? code),
            color: colorForId(vehicle?.public_id ?? vehicleId ?? ''),
        };
    }

    _initials(name) {
        return (
            String(name ?? '')
                .split(/\s+/)
                .filter(Boolean)
                .slice(0, 2)
                .map((part) => part[0].toUpperCase())
                .join('') || '•'
        );
    }

    /** Weight of an order in kg, from its entities (the orders endpoint sends no payload weight). */
    _orderKg(order) {
        // The server weighs the order as the capacity engines do: { value (kg), unit, source }.
        const weighed = parseFloat(order?.weight?.value);
        if (isFinite(weighed) && weighed > 0) return weighed;
        const payload = order?.payload ?? {};
        const direct = parseFloat(payload.capacity_weight_kg ?? order?.meta?.weight_kg);
        if (isFinite(direct) && direct > 0) return direct;
        return (payload.entities ?? []).reduce((sum, entity) => {
            const w = parseFloat(entity?.weight);
            if (!isFinite(w)) return sum;
            const unit = String(entity.weight_unit ?? 'kg').toLowerCase();
            const kg = unit === 'g' ? w / 1000 : unit === 'lb' || unit === 'lbs' ? w * 0.4536 : unit === 'oz' ? w * 0.02835 : w;
            return sum + kg;
        }, 0);
    }

    /** Minutes after midnight of a clock time ("08:00", "08:00:00") or of a date on `base`. */
    _minutesOf(value, base) {
        if (value === null || value === undefined || value === '') return null;
        const text = String(value);
        if (/\d{4}-\d{2}-\d{2}/.test(text)) {
            const date = new Date(text);
            return isNaN(date.getTime()) ? null : Math.round((date.getTime() - base.getTime()) / 60000);
        }
        const match = text.match(/(\d{1,2}):(\d{2})/);
        return match ? Number(match[1]) * 60 + Number(match[2]) : null;
    }

    _clock(minutes) {
        if (minutes === null || minutes === undefined || !isFinite(minutes)) return '';
        const m = ((Math.round(minutes) % 1440) + 1440) % 1440;
        return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
    }

    /**
     * Group assignments into routes: one row per vehicle with its stops in
     * sequence, their times (minutes after the day's midnight), load and issues.
     */
    _buildRows(assignments, orders, { rejected = new Set(), summary = null } = {}) {
        const byVehicle = new Map();
        for (const assignment of assignments ?? []) {
            const vehicleId = assignment.vehicle_id;
            if (!vehicleId) continue;
            if (!byVehicle.has(vehicleId)) byVehicle.set(vehicleId, []);
            byVehicle.get(vehicleId).push(assignment);
        }
        const base = this.dayDate;
        const rows = [];
        for (const [vehicleId, list] of byVehicle) {
            list.sort((a, b) => (a.sequence ?? 0) - (b.sequence ?? 0));
            const vehicle = this.availableVehicles.find((v) => v.public_id === vehicleId) ?? null;
            const driverId = list.find((a) => a.driver_id)?.driver_id ?? null;
            const driver = (driverId && this.availableDrivers.find((d) => d.public_id === driverId)) || this.availableDrivers.find((d) => this._driverVehicleId(d) === vehicleId) || null;
            const identity = this._rowIdentity(vehicle, driver, vehicleId);
            const stops = [];
            let kg = 0;
            let moved = 0;
            let late = 0;
            for (const assignment of list) {
                const order = orders.find((o) => o.public_id === assignment.order_id) ?? null;
                const points = order ? this._getOrderStops(order) : [];
                const last = points.at(-1) ?? null;
                const arrival = assignment.arrival ? Math.round((assignment.arrival * 1000 - base.getTime()) / 60000) : null;
                const service = parseFloat(order?.meta?.service_time_min) || 10;
                const windowStart = this._minutesOf(order?.time_window_start, base);
                const windowEnd = this._minutesOf(order?.time_window_end, base);
                const isLate = arrival !== null && windowEnd !== null && arrival > windowEnd;
                if (isLate) late += 1;
                if (assignment._overridden) moved += 1;
                kg += order ? this._orderKg(order) : 0;
                const pickupEta = assignment.pickup_arrival ? this._clock(Math.round((assignment.pickup_arrival * 1000 - base.getTime()) / 60000)) : '';
                const waypoints = points.map((point, index) => {
                    const kind = point.stopType ?? (index === points.length - 1 ? 'dropoff' : 'pickup');
                    const isLast = index === points.length - 1;
                    return {
                        kind,
                        name: point.name || '',
                        address: addressBeside(point, point.name ?? '') ?? point.address,
                        eta: isLast ? this._clock(arrival) : kind === 'pickup' ? pickupEta : '',
                    };
                });
                stops.push({
                    orderId: assignment.order_id,
                    number: stops.length + 1,
                    order,
                    waypoints,
                    // The itinerary line: the first pickup and the drop-off, and how many more stops between.
                    pickupPoint: waypoints.find((point) => point.kind === 'pickup') ?? null,
                    dropPoint: waypoints.at(-1) ?? null,
                    morePoints: Math.max(waypoints.length - 2, 0),
                    customer: order?.customer_name ?? order?.customer?.name ?? '',
                    weight: order && this._orderKg(order) ? `${this._orderKg(order)} kg` : '',
                    tracking: order?.tracking ?? assignment.order_id,
                    address: last?.address ?? '',
                    lat: last?.lat ?? null,
                    lng: last?.lng ?? null,
                    pickups: points.length > 1 ? points.slice(0, -1) : [],
                    arrival,
                    eta: this._clock(arrival),
                    service,
                    windowStart,
                    windowEnd,
                    window: this.formatTimeWindow(order?.time_window_start, order?.time_window_end),
                    late: isLate,
                    overridden: Boolean(assignment._overridden),
                    driveFromPrev: assignment.duration ?? null,
                });
            }
            const first = list[0];
            const startMin =
                first?.arrival && first?.duration !== undefined ? Math.round(((first.arrival - (first.duration ?? 0)) * 1000 - base.getTime()) / 60000) : (stops[0]?.arrival ?? null);
            const lastStop = stops.at(-1);
            const finishMin = lastStop?.arrival !== null && lastStop?.arrival !== undefined ? lastStop.arrival + lastStop.service : null;
            const capacity = this._capacityKg(vehicle ?? { public_id: vehicleId });
            // Load needs the vehicle's capacity; an order with no weight counts as 0 kg.
            const load = capacity > 0 ? Math.round((kg / capacity) * 100) : null;
            const shift = this._shiftOf(vehicle ?? { public_id: vehicleId }, identity.driverId ?? driverId);
            const shiftStart = this._minutesOf(shift.start, base);
            const shiftEnd = this._minutesOf(shift.end, base);
            const distanceM = list.find((a) => a.route_distance)?.route_distance ?? this.routeSummaries?.[vehicleId]?.distance ?? null;
            const durationS = list.find((a) => a.route_duration)?.route_duration ?? this.routeSummaries?.[vehicleId]?.duration ?? null;
            const issues = [];
            if (finishMin !== null && shiftEnd !== null && finishMin > shiftEnd) {
                issues.push(this.intl.t('orchestrator.canvas.issue-past-shift', { finish: this._clock(finishMin), end: this._clock(shiftEnd) }));
            }
            if (load !== null && load > 100) {
                issues.push(this.intl.t('orchestrator.canvas.issue-over-capacity', { load }));
            } else if (load !== null && load >= 90) {
                issues.push(this.intl.t('orchestrator.canvas.issue-load', { load }));
            }
            if (late) issues.push(this.intl.t('orchestrator.canvas.issue-late', { count: late }));
            if (moved) issues.push(this.intl.t('orchestrator.canvas.issue-moved', { count: moved }));
            const isRejected = rejected.has(vehicleId);
            const home = this._homeOf(vehicleId);
            const { loads, start } = this._routeExtras(summary, vehicleId, stops, home);
            // Where the vehicle is now: the route's start unless it starts at its home hub.
            const vLat = parseFloat(vehicle?.latitude);
            const vLng = parseFloat(vehicle?.longitude);
            const origin = isFinite(vLat) && isFinite(vLng) && (vLat !== 0 || vLng !== 0) ? { lat: vLat, lng: vLng } : null;
            rows.push({
                loads,
                start,
                home,
                origin,
                ...identity,
                driverId: identity.driverId ?? driverId,
                stops,
                stopCount: stops.length,
                waypointCount: stops.reduce((sum, stop) => sum + Math.max(stop.waypoints.length, 1), 0),
                distanceM,
                durationS,
                distance: this.formatDistance(distanceM),
                driving: this.formatDuration(durationS),
                kg,
                load,
                loadWidth: load === null ? 0 : Math.min(load, 100),
                loadTitle:
                    load === null
                        ? this.intl.t('orchestrator.canvas.load-no-capacity')
                        : this.intl.t('orchestrator.canvas.load-of', { kg: Math.round(kg * 10) / 10, capacity: Math.round(capacity) }),
                startMin,
                finishMin,
                startFinish: startMin !== null && finishMin !== null ? `${this._clock(startMin)} – ${this._clock(finishMin)}` : '',
                finish: finishMin !== null ? this._clock(finishMin) : '',
                shiftStart,
                shiftEnd,
                issues,
                hasWarning: issues.length > 0,
                rejected: isRejected,
                selected: this.selectedStop?.vehicleId === vehicleId,
            });
        }
        return rows;
    }

    /** Where a place id of the run's summary is: the pickup of one of the route's orders. */
    _placeFor(placeId, stops) {
        if (!placeId) return null;
        for (const stop of stops) {
            const payload = stop.order?.payload;
            for (const place of [payload?.pickup, payload?.dropoff, ...(payload?.waypoints ?? []).map((w) => w?.place ?? w)]) {
                if (place && (place.public_id === placeId || place.id === placeId || place.uuid === placeId)) {
                    const coords = this._placeCoords(place);
                    return { name: place.name || place.address || placeId, lat: coords?.lat ?? null, lng: coords?.lng ?? null };
                }
            }
        }
        return { name: placeId, lat: null, lng: null };
    }

    /**
     * From the run's summary: the route's loads when pickups go first (one
     * "Load at <place> · N orders" row before its deliveries) and where it starts.
     */
    _routeExtras(summary, vehicleId, stops, home = null) {
        const loads = (summary?.pickups_first?.routes?.[vehicleId]?.loads ?? []).map((load) => {
            const place = this._placeFor(load.place_id, stops);
            return { ...load, name: place?.name ?? load.place_id, lat: place?.lat, lng: place?.lng, count: (load.order_ids ?? []).length };
        });
        const entry = (summary?.start_at?.vehicles ?? []).find((v) => v.vehicle_id === vehicleId) ?? null;
        let start = null;
        if (entry) {
            // The home hub is seldom one of the route's own places: take it from the day's resources.
            const isHub = home && (entry.place_id === home.id || entry.start === 'home_hub');
            const place = isHub ? home : entry.place_id ? this._placeFor(entry.place_id, stops) : null;
            start = { mode: entry.start, fallback: entry.fallback ?? null, name: place?.name ?? null, lat: place?.lat ?? null, lng: place?.lng ?? null, isHome: entry.start === 'home_hub' };
        }
        return { loads, start };
    }

    /** The run's warnings (summary.warnings), as text for the message area. */
    get runWarnings() {
        const warnings = this.runSummary?.warnings;
        return Array.isArray(warnings) ? warnings.map((w) => w?.message ?? w?.code).filter(Boolean) : [];
    }

    /** Lay rows over the day: a percentage for every time, ticks each hour. */
    _timeline(rows, unplaced = []) {
        const routes = rows.filter((row) => !row.unused);
        let from = 6 * 60;
        let to = 19 * 60;
        for (const row of routes) {
            if (row.startMin !== null) from = Math.min(from, Math.floor(row.startMin / 60) * 60);
            if (row.finishMin !== null) to = Math.max(to, Math.ceil(row.finishMin / 60) * 60);
        }
        const span = Math.max(to - from, 60);
        const pct = (minutes) => Math.max(0, Math.min(100, ((minutes - from) / span) * 100));
        const ticks = [];
        for (let m = from; m <= to; m += 60) {
            ticks.push({ label: this._clock(m), left: pct(m) });
        }
        const selected = this.selectedStop;
        const timelineRows = rows.map((row) => {
            const blocks = (row.stops ?? []).map((stop) => {
                const at = stop.arrival ?? row.startMin ?? from;
                return {
                    ...stop,
                    // Where the order goes, for the block's tooltip: pickup → drop-off.
                    route:
                        (stop.waypoints ?? [])
                            .map((point) => point.name || point.address)
                            .filter(Boolean)
                            .join(' → ') || stop.address,
                    left: pct(at),
                    width: (stop.service / span) * 100,
                    windowLeft: stop.windowStart !== null ? pct(stop.windowStart) : null,
                    windowWidth: stop.windowStart !== null && stop.windowEnd !== null ? Math.max(pct(stop.windowEnd) - pct(stop.windowStart), 0.4) : null,
                    selected: selected?.vehicleId === row.vehicleId && selected?.orderId === stop.orderId,
                };
            });
            const startLeft = row.startMin !== null ? pct(row.startMin) : (blocks[0]?.left ?? 0);
            const endLeft = row.finishMin !== null ? pct(row.finishMin) : (blocks.at(-1)?.left ?? 0);
            return {
                ...row,
                blocks,
                startLeft,
                lineWidth: Math.max(endLeft - startLeft, 0),
                shiftBefore: row.shiftStart !== null ? pct(row.shiftStart) : null,
                shiftAfter: row.shiftEnd !== null ? pct(row.shiftEnd) : null,
                lateWidth: row.shiftEnd !== null && row.finishMin !== null && row.finishMin > row.shiftEnd ? pct(row.finishMin) - pct(row.shiftEnd) : 0,
                lateLabel:
                    row.shiftEnd !== null && row.finishMin !== null && row.finishMin > row.shiftEnd
                        ? this.intl.t('orchestrator.canvas.min-late', { minutes: row.finishMin - row.shiftEnd })
                        : null,
            };
        });
        const base = this.dayDate;
        const unplacedChips = unplaced.map((item, index) => {
            const start = this._minutesOf(item.order?.time_window_start, base);
            const end = this._minutesOf(item.order?.time_window_end, base);
            return {
                ...item,
                left: start !== null ? pct(start) : Math.min(2 + index * 18, 90),
                windowWidth: start !== null && end !== null ? Math.max(pct(end) - pct(start), 0.6) : null,
            };
        });
        const now = new Date();
        const nowMin = localDay(now) === this.day ? now.getHours() * 60 + now.getMinutes() : null;
        return {
            from,
            to,
            ticks,
            rows: timelineRows,
            unplaced: unplacedChips,
            nowLeft: nowMin !== null && nowMin >= from && nowMin <= to ? pct(nowMin) : null,
            nowLabel: nowMin !== null ? this._clock(nowMin) : null,
        };
    }

    // ── Chips in the context bar ──────────────────────────────────────────────

    _syncChips() {
        if (!this._canvasActive) return;
        scheduleOnce('afterRender', this, this._applyChips);
    }

    _applyChips() {
        if (this.isDestroying || this.isDestroyed || !this._canvasActive) return;
        const t = (key, options) => this.intl.t(`orchestrator.canvas.${key}`, options);
        const poolChip = { label: t('chip-pool', { count: this.dayOrders.length }), tone: 'info' };
        const chips = this.step === 'pool' ? [poolChip] : [{ label: t(`chip-${this.step}`), tone: 'info' }];
        if (this.step === 'review' && this.unplacedOrders.length) {
            chips.push({ label: t('chip-unplaced', { count: this.unplacedOrders.length }), tone: 'warn' });
        } else if (this.step !== 'plans' && this.step !== 'pool') {
            chips.push(poolChip);
        }
        this.canvasShell?.setChips?.(chips);
    }

    // ── The shared map ────────────────────────────────────────────────────────
    // Everything drawn is named `route:orchestrator:<generation>:…`, so a redraw (or a
    // marker that arrives after its generation was cleared) never touches
    // another page's layers or the next generation's.

    _scheduleMapDraw() {
        if (!this._canvasActive) return;
        scheduleOnce('afterRender', this, this._requestMapDraw);
        // What changes the map (the pool loading, a selection) changes the chips' counts too.
        this._syncChips();
    }

    _requestMapDraw() {
        if (this.isDestroying || this.isDestroyed || !this._canvasActive) return;
        this.drawCanvasMap.perform();
    }

    _clearCanvasMap() {
        const map = this.mapManager;
        this._mapGen = (this._mapGen ?? 0) + 1;
        for (const { kind, id } of this._drawn ?? []) {
            try {
                if (kind === 'marker') {
                    map.removeMarker?.(id);
                } else {
                    map.removeOverlay?.(id);
                }
            } catch (error) {
                debug('[Orchestrator] could not clear ' + id + ': ' + error?.message);
            }
        }
        this._drawn = [];
    }

    /**
     * The label and card of a stop being planned: its order, who it is for, where and when.
     *
     * @param {Object} stop    `{ name, address }`
     * @param {Object} details `{ title, number, role, order: { id, tracking }, orders, customer, window, eta, route, note, badge, onClick }`
     */
    _stopCard(stop, { title, number, role, order, orders, customer, window, eta, route, note, badge, onClick }) {
        const name = stop?.name || stop?.address || title;
        const t = (key) => this.intl.t(`live-map.card.${key}`);
        return {
            name,
            labelName: [title, name].filter((part, index, all) => part && all.indexOf(part) === index).join(' · '),
            line: note ?? ([eta && this.intl.t('orchestrator.canvas.eta', { time: eta }), window, customer ?? route].filter(Boolean).join(' · ') || null),
            icon: 'location-dot',
            number,
            identifier: role ? t(role) : null,
            badge,
            badgeTone: 'warn',
            note,
            live: [{ label: t('arrives'), value: eta }],
            facts: [
                { label: t(orders ? 'orders' : 'order'), value: orders ?? order?.tracking },
                { label: t('customer'), value: customer },
                { label: t('window'), value: window },
                { label: t('address'), value: addressBeside(stop, name) },
                { label: t('route'), value: route },
            ],
            onOpen: order?.id ? () => this.openOrder(order.id) : null,
            openLabel: t('open-order'),
            onClick,
        };
    }

    _addPin(key, lat, lng, kind, options = {}) {
        if (!isFinite(lat) || !isFinite(lng)) return;
        const gen = this._mapGen;
        const id = `${MAP_ID_PREFIX}${gen}:${key}`;
        const html = pinHtml(kind, options);
        const size = PIN_SIZES[kind] ?? 16;
        const L = typeof window !== 'undefined' ? window.L : null;
        const content = document.createElement('div');
        content.innerHTML = html;
        this._drawn.push({ kind: 'marker', id });
        let added;
        try {
            added = this.mapManager.addMarker?.(id, lat, lng, {
                card: options.card,
                zIndexOffset: options.z ?? 0,
                content: content.firstElementChild,
                icon: L?.divIcon ? L.divIcon({ html, className: 'fleetops-orch-marker', iconSize: [size, size], iconAnchor: [size / 2, size / 2] }) : undefined,
                ...this._classicIcon(kind, options),
            });
        } catch (error) {
            debug('[Orchestrator] could not draw a pin: ' + error?.message);
        }
        // Google adds markers asynchronously: one that lands after a redraw is taken off again.
        if (added && typeof added.then === 'function') {
            added.then(() => gen !== this._mapGen && this.mapManager.removeMarker?.(id)).catch(() => {});
        }
    }

    /** Google without a map id draws classic markers, which take an image, not an element. */
    _classicIcon(kind, options = {}) {
        if (this.mapManager.adapter?._supportsAdvancedMarkers !== false) return {};
        const size = PIN_SIZES[kind] ?? 16;
        return { iconUrl: pinSvgUrl(kind, options), iconSize: [size, size] };
    }

    _addLine(key, points, options = {}) {
        if (!points || points.length < 2) return;
        const id = `${MAP_ID_PREFIX}${this._mapGen}:${key}`;
        try {
            this.mapManager.addPolyline?.(id, points, {
                color: options.color ?? '#3B82F6',
                weight: options.weight ?? 4,
                opacity: options.opacity ?? 0.9,
                zIndex: options.zIndex,
                card: options.card,
                leafletOptions: { lineCap: 'round', lineJoin: 'round', interactive: Boolean(options.card), dashArray: options.dashed ? '6 8' : null },
            });
            this._drawn.push({ kind: 'overlay', id });
        } catch (error) {
            debug('[Orchestrator] could not draw a line: ' + error?.message);
        }
        return id;
    }

    _removeDrawn(id) {
        try {
            this.mapManager.removeOverlay?.(id);
        } catch {
            // already gone
        }
        this._drawn = (this._drawn ?? []).filter((entry) => entry.id !== id);
    }

    @task({ restartable: true }) *drawCanvasMap() {
        // The live map may still be starting (a page opened directly): draw once it is.
        if (!this.mapManager.isReady || !this.mapManager.adapter?._map) {
            try {
                yield this.mapManager.waitForMap?.({ timeoutMs: 15000 });
            } catch {
                return;
            }
        }
        this._clearCanvasMap();
        const step = this.step;
        const points = [];
        const isReview = step === 'review' || step === 'commit';
        const rows = isReview ? this.reviewRows : step === 'plans' ? this.openedRunRows : [];
        if (isReview) {
            this._drawRoutes(rows, points);
            for (const item of this.unplacedOrders) {
                const stop = item.order ? this._getOrderStops(item.order).at(-1) : null;
                if (stop) {
                    this._addPin(`unplaced:${item.id}`, stop.lat, stop.lng, 'unplaced', {
                        color: '#F59E0B',
                        label: '!',
                        card: this._stopCard(stop, {
                            title: item.tracking,
                            role: 'dropoff',
                            order: item,
                            customer: item.order.customer_name ?? item.order.customer?.name,
                            window: item.window,
                            badge: this.intl.t('orchestrator.canvas.couldnt-place'),
                            note: item.message,
                        }),
                        z: 900,
                    });
                    points.push([stop.lat, stop.lng]);
                }
            }
        } else if (step === 'plans') {
            this._drawRoutes(rows, points);
        } else {
            // Pool and Plan frame the orders being planned (the ticked ones, else the pool);
            // Resources frames the chosen starts. A start far from the work is drawn, not framed.
            const orderPoints = [];
            const startPoints = [];
            if (step === 'pool' || step === 'plan') this._drawPool(orderPoints, { onlyTicked: step === 'plan' });
            if (step === 'resources' || step === 'plan') this._drawStarts(startPoints, step === 'resources');
            const ticked = this._selectedOrderPoints();
            points.push(...(step === 'resources' ? startPoints : ticked.length ? ticked : orderPoints));
        }
        this._drawSelectionRing();
        if (this._fitOnDraw && points.length) {
            this._fitOnDraw = false;
            this._fitMap(trimOutliers(points));
        }
        if (isReview || step === 'plans') {
            yield* this._roadLines(rows);
        } else if (step === 'pool' || step === 'plan') {
            yield* this._poolRoadLegs();
        }
    }

    /** Every stop of the ticked orders, to frame them. */
    _selectedOrderPoints() {
        const selected = this.selectedOrderIds;
        if (!selected.size) return [];
        return this.dayOrders.filter((order) => selected.has(order.public_id)).flatMap((order) => this._getOrderStops(order).map((stop) => [stop.lat, stop.lng]));
    }

    /**
     * The pool on the map. Nothing ticked: every order's drop-off and the pickups they share.
     * Orders ticked: each ticked order's pickup and drop-off, joined, and the rest as faint dots
     * to tick from (Pool) or not at all (Plan, `onlyTicked`).
     */
    _drawPool(points, { onlyTicked = false } = {}) {
        const selected = this.selectedOrderIds;
        const anyTicked = selected.size > 0;
        const pickups = new Set();
        const legs = [];
        for (const order of this.dayOrders) {
            const stops = this._getOrderStops(order);
            const last = stops.at(-1);
            if (!last) continue;
            // In Plan with nothing ticked the run takes the whole pool: every order is shown as in it.
            const isSelected = selected.has(order.public_id) || (onlyTicked && !anyTicked);
            if (anyTicked && !isSelected && onlyTicked) continue;
            const tracking = order.tracking ?? order.public_id;
            const customer = order.customer_name ?? order.customer?.name;
            const window = this.formatTimeWindow(order.time_window_start, order.time_window_end);
            if (!anyTicked || isSelected) {
                for (const stop of stops.slice(0, -1)) {
                    const key = `${stop.lat.toFixed(5)},${stop.lng.toFixed(5)}`;
                    // A pickup of the pool is shared: only a ticked order's is that order's own.
                    const pickupCard = this._stopCard(stop, {
                        title: this.intl.t('orchestrator.canvas.pickup'),
                        role: 'pickup',
                        order: isSelected ? { id: order.public_id, tracking } : null,
                        customer: isSelected ? customer : null,
                    });
                    if (!pickups.has(key)) {
                        pickups.add(key);
                        // A ticked order's pickup: a large P square; else a small dashed dot.
                        this._addPin(
                            `pickup:${key}`,
                            stop.lat,
                            stop.lng,
                            isSelected ? 'focus' : 'pool',
                            isSelected ? { color: '#7C3AED', label: 'P', card: pickupCard, z: 950 } : { color: '#64748B', dashed: true, card: pickupCard }
                        );
                    }
                    if (isSelected) {
                        legs.push({
                            key: `${order.public_id}:${key}`,
                            from: [stop.lat, stop.lng],
                            to: [last.lat, last.lng],
                            card: {
                                name: tracking,
                                line: `${stop.name || stop.address} → ${last.name || last.address}`,
                                color: '#2563EB',
                                labelOnly: true,
                            },
                        });
                    }
                }
            }
            const faded = anyTicked && !isSelected;
            const dropCard = this._stopCard(last, {
                title: tracking,
                role: 'dropoff',
                order: { id: order.public_id, tracking },
                customer,
                window,
                note: this.intl.t(isSelected ? 'orchestrator.canvas.tip-ticked' : 'orchestrator.canvas.tip-tick'),
                onClick: () => this.toggleOrderSelection(order),
            });
            // A ticked order's drop-off: a large D; the rest small, and faint while others are ticked.
            this._addPin(
                `pool:${order.public_id}`,
                last.lat,
                last.lng,
                isSelected ? 'focus' : 'pool',
                isSelected ? { color: '#2563EB', label: 'D', card: dropCard, z: 1000 } : { color: faded ? '#CBD5E1' : '#94A3B8', faded, card: dropCard }
            );
            points.push([last.lat, last.lng]);
        }
        this._poolLegs = legs;
        for (const leg of legs) this._drawPoolLeg(leg, this._geometry?.get(`leg:${leg.key}`) ?? [leg.from, leg.to]);
    }

    /** A ticked order's leg: a white casing under a bold line, so it reads over satellite and traffic colours. */
    _drawPoolLeg(leg, coordinates) {
        for (const id of leg.lineIds ?? []) this._removeDrawn(id);
        leg.lineIds = [
            this._addLine(`pool-case:${leg.key}`, coordinates, { color: '#FFFFFF', weight: 10, opacity: 0.95, zIndex: 899, card: leg.card }),
            this._addLine(`pool-leg:${leg.key}`, coordinates, { color: '#2563EB', weight: 6, opacity: 1, zIndex: 900, card: leg.card }),
        ].filter(Boolean);
    }

    /** The ticked orders' pickup → drop-off legs by road, fetched once each and swapped for the straight line. */
    *_poolRoadLegs() {
        this._geometry ??= new Map();
        const gen = this._mapGen;
        for (const leg of this._poolLegs ?? []) {
            const key = `leg:${leg.key}`;
            if (this._geometry.has(key)) continue;
            try {
                const result = yield this.routeEngine.compute(this.routeEngine.getDisplayEngine('osrm'), [leg.from, leg.to]);
                const coordinates = result?.coordinates?.length > 1 ? result.coordinates : null;
                this._geometry.set(key, coordinates);
                if (!coordinates || gen !== this._mapGen) continue;
                this._drawPoolLeg(leg, coordinates);
            } catch (error) {
                this._geometry.set(key, null);
                debug('[Orchestrator] no road line for ' + leg.key + ': ' + error?.message);
            }
        }
    }

    _drawStarts(points, showUnselected) {
        const chosen = new Set(this.runVehicles.map((v) => v.public_id));
        const explicit = this.selectedVehicleIds.size > 0 || this.selectedDriverIds.size > 0;
        for (const vehicle of this.availableVehicles) {
            const lat = parseFloat(vehicle.latitude);
            const lng = parseFloat(vehicle.longitude);
            if (!vehicle.hasValidCoordinates && !(isFinite(lat) && isFinite(lng) && (lat !== 0 || lng !== 0))) continue;
            const isChosen = chosen.has(vehicle.public_id);
            if (!isChosen && !showUnselected) continue;
            const identity = this._rowIdentity(vehicle, null, vehicle.public_id);
            this._addPin(`start:${vehicle.public_id}`, lat, lng, 'start', {
                color: isChosen && explicit ? identity.color : isChosen ? identity.color : '#64748B',
                dashed: !isChosen,
                label: isChosen ? identity.initials : '',
                card: {
                    name: identity.name,
                    line: [identity.vehicleLabel, this.intl.t(isChosen ? 'orchestrator.canvas.tip-in-plan' : 'orchestrator.canvas.tip-not-in-plan')].filter(Boolean).join(' · '),
                    color: identity.color,
                    labelOnly: true,
                    onClick: () => this.toggleVehicleSelection(vehicle),
                },
                z: isChosen ? 800 : 0,
            });
            if (isChosen) points.push([lat, lng]);
        }
        if (this.startAt === 'home_hub') this._drawHubs(points);
    }

    /** Routes start at their home hubs: one ⌂ pin per hub of the chosen vehicles, and framed. */
    _drawHubs(points) {
        const drawn = new Set();
        for (const vehicle of this.runVehicles) {
            const home = this._homeOf(vehicle.public_id);
            if (!home || home.lat === null) continue;
            // A hub is shared by the vehicles based there: drawn once, in no route's colour.
            const key = `${home.id}`;
            if (drawn.has(key)) continue;
            drawn.add(key);
            this._addPin(`hub:${key}`, home.lat, home.lng, 'start', {
                color: '#475569',
                label: '⌂',
                card: { name: this.intl.t('orchestrator.canvas.starts-home', { place: home.name }), icon: 'house', labelOnly: true },
                z: 850,
            });
            points.push([home.lat, home.lng]);
        }
    }

    _drawRoutes(rows, points) {
        for (const row of rows) {
            if (row.unused) continue;
            const origin = this._routeStart(row);
            const line = [...(origin ? [origin] : []), ...row.stops.filter((s) => isFinite(s.lat) && isFinite(s.lng)).map((s) => [s.lat, s.lng])];
            const color = row.rejected ? '#64748B' : row.color;
            if (origin && !row.start?.isHome) {
                this._addPin(`origin:${row.vehicleId}`, origin[0], origin[1], 'start', {
                    color,
                    label: row.initials ?? '',
                    card: { name: row.name, line: this.intl.t('orchestrator.canvas.starts-current'), color, labelOnly: true },
                    z: 650,
                });
            }
            const cached = this._geometryFor(row);
            row._card = {
                name: [row.name, row.vehicleLabel].filter(Boolean).join(' · '),
                line: [this.intl.t('orchestrator.canvas.tip-route', { orders: row.stopCount, stops: row.waypointCount }), row.startFinish].filter(Boolean).join(' · '),
                color,
                labelOnly: true,
            };
            this._drawRouteLine(row, cached ?? line);
            for (const load of row.loads ?? []) {
                if (isFinite(load.lat) && isFinite(load.lng) && load.lat !== null) {
                    this._addPin(`load:${row.vehicleId}:${load.position}`, load.lat, load.lng, 'start', {
                        color,
                        label: 'L',
                        card: { name: this.intl.t('orchestrator.canvas.load-at', { place: load.name, count: load.count }), line: row.name, icon: 'boxes-stacked', labelOnly: true },
                        z: 700,
                    });
                }
            }
            if (row.start?.isHome && row.start.lat !== null && isFinite(row.start.lat)) {
                this._addPin(`home:${row.vehicleId}`, row.start.lat, row.start.lng, 'start', {
                    color,
                    label: '⌂',
                    card: { name: this.intl.t('orchestrator.canvas.starts-home', { place: row.start.name ?? '' }), line: row.name, icon: 'house', labelOnly: true },
                    z: 750,
                });
            }
            // Each pickup place once per route, as a bold P listing the orders collected there.
            const pickupPlaces = new Map();
            for (const stop of row.stops) {
                for (const pickup of stop.pickups) {
                    if (!isFinite(pickup.lat) || !isFinite(pickup.lng)) continue;
                    const key = `${pickup.lat.toFixed(5)},${pickup.lng.toFixed(5)}`;
                    const place = pickupPlaces.get(key) ?? { pickup, numbers: [] };
                    place.numbers.push(stop.tracking);
                    pickupPlaces.set(key, place);
                }
            }
            for (const [key, { pickup, numbers }] of pickupPlaces) {
                this._addPin(`pickup:${row.vehicleId}:${key}`, pickup.lat, pickup.lng, 'mark', {
                    color,
                    label: 'P',
                    card: this._stopCard(pickup, {
                        title: this.intl.t('orchestrator.canvas.pickup'),
                        role: 'pickup',
                        orders: numbers.slice(0, 6).join(', ') + (numbers.length > 6 ? ` +${numbers.length - 6}` : ''),
                        route: row.name,
                    }),
                    z: 450,
                });
            }
            for (const stop of row.stops) {
                this._addPin(`stop:${row.vehicleId}:${stop.orderId}`, stop.lat, stop.lng, 'drop', {
                    color,
                    label: stop.number,
                    card: this._stopCard(stop.waypoints.at(-1) ?? stop, {
                        title: `${stop.number}. ${stop.tracking}`,
                        number: stop.number,
                        role: 'dropoff',
                        order: { id: stop.orderId, tracking: stop.tracking },
                        customer: stop.customer,
                        window: stop.window,
                        eta: stop.eta,
                        route: row.name,
                        onClick: () => this.selectStop(row.vehicleId, stop.orderId),
                    }),
                    z: 500 + stop.number,
                });
                if (isFinite(stop.lat)) points.push([stop.lat, stop.lng]);
            }
        }
    }

    /** A planned route: a white casing under a bold line in the driver's colour, so it reads over satellite and traffic. */
    _drawRouteLine(row, coordinates) {
        for (const id of row._lineIds ?? []) this._removeDrawn(id);
        const color = row.rejected ? '#64748B' : row.color;
        row._lineIds = [
            row.rejected ? null : this._addLine(`route-case:${row.vehicleId}`, coordinates, { color: '#FFFFFF', weight: 9, opacity: 0.9, zIndex: 400, card: row._card }),
            this._addLine(`route:${row.vehicleId}`, coordinates, {
                color,
                weight: row.rejected ? 4 : 5,
                dashed: row.rejected,
                opacity: row.rejected ? 0.6 : 1,
                zIndex: 401,
                card: row._card,
            }),
        ].filter(Boolean);
    }

    _geometryKey(row) {
        return `${row.vehicleId}|${this._routeStart(row)?.join(',') ?? ''}|${row.stops.map((s) => s.orderId).join(',')}`;
    }

    /** Where a route begins on the map: its home hub when it starts there, else the vehicle's position. */
    _routeStart(row) {
        if (row.start?.isHome && row.start.lat !== null && isFinite(row.start.lat)) return [row.start.lat, row.start.lng];
        return row.origin ? [row.origin.lat, row.origin.lng] : null;
    }

    _geometryFor(row) {
        return this._geometry?.get(this._geometryKey(row)) ?? null;
    }

    /** Fetch each route's road line once (per vehicle and stop order) and swap it for the straight one. */
    *_roadLines(rows) {
        this._geometry ??= new Map();
        const gen = this._mapGen;
        for (const row of rows) {
            if (row.unused || !row.stops.length) continue;
            const key = this._geometryKey(row);
            if (this._geometry.has(key)) continue;
            const drops = row.stops.filter((s) => isFinite(s.lat) && isFinite(s.lng));
            // Pickups first: the loads, then the deliveries; else each order's pickup before its drop.
            const loads = (row.loads ?? []).filter((l) => l.lat !== null && isFinite(l.lat)).map((l) => [l.lat, l.lng]);
            const origin = this._routeStart(row);
            const route = loads.length ? [...loads, ...drops.map((s) => [s.lat, s.lng])] : drops.flatMap((s) => [...s.pickups.map((p) => [p.lat, p.lng]), [s.lat, s.lng]]);
            const waypoints = origin ? [origin, ...route] : route;
            if (waypoints.length < 2) continue;
            try {
                const result = yield this.routeEngine.compute(this.routeEngine.getDisplayEngine('osrm'), waypoints);
                const coordinates = result?.coordinates?.length > 1 ? result.coordinates : null;
                this._geometry.set(key, coordinates);
                if (!coordinates || gen !== this._mapGen) continue;
                this._drawRouteLine(row, coordinates);
            } catch (error) {
                this._geometry.set(key, null);
                debug('[Orchestrator] no road line for ' + row.vehicleId + ': ' + error?.message);
            }
        }
    }

    _clearSelectionRing() {
        if (this._ringId) {
            try {
                this.mapManager.removeMarker?.(this._ringId);
            } catch {
                // already gone
            }
            this._ringId = null;
        }
    }

    /** Ring the chosen stop on the map. */
    _drawSelectionRing() {
        this._clearSelectionRing();
        const chosen = this.selectedStop;
        if (!chosen || !this._canvasActive) return;
        const rows = this.step === 'plans' ? this.openedRunRows : this.reviewRows;
        const stop = rows.find((r) => r.vehicleId === chosen.vehicleId)?.stops.find((s) => s.orderId === chosen.orderId);
        if (!stop || !isFinite(stop.lat)) return;
        this._ringSeq = (this._ringSeq ?? 0) + 1;
        const id = `${MAP_ID_PREFIX}ring:${this._ringSeq}`;
        const html = pinHtml('ring');
        const L = typeof window !== 'undefined' ? window.L : null;
        const content = document.createElement('div');
        content.innerHTML = html;
        this._ringId = id;
        const added = this.mapManager.addMarker?.(id, stop.lat, stop.lng, {
            zIndexOffset: 2000,
            content: content.firstElementChild,
            icon: L?.divIcon ? L.divIcon({ html, className: 'fleetops-orch-marker', iconSize: [40, 40], iconAnchor: [20, 20] }) : undefined,
            ...this._classicIcon('ring'),
        });
        if (added && typeof added.then === 'function') {
            added.then(() => this._ringId !== id && this.mapManager.removeMarker?.(id)).catch(() => {});
        }
        // Close in on the leg into this stop: from the stop before (or the route's start), by its pickup.
        const row = rows.find((r) => r.vehicleId === chosen.vehicleId);
        const index = row.stops.indexOf(stop);
        const before = index > 0 ? row.stops[index - 1] : null;
        const from = before && isFinite(before.lat) ? [before.lat, before.lng] : this._routeStart(row);
        const leg = [...(from ? [from] : []), ...(stop.pickups ?? []).filter((p) => isFinite(p.lat)).map((p) => [p.lat, p.lng]), [stop.lat, stop.lng]];
        // Only when the choice changes: a redraw leaves the map where the dispatcher moved it.
        const focusKey = `${chosen.vehicleId}|${chosen.orderId}`;
        if (this._focusKey === focusKey) return;
        this._focusKey = focusKey;
        this._fitMap(trimOutliers(leg), { maxZoom: 17 });
    }

    /** Fit the points into the part of the map the window leaves free. */
    /**
     * Fit the points into the part of the map the window leaves free. The free part is taken from
     * the zone the step puts the window in, not where it is now: a step change fits while the
     * window is still moving there.
     */
    _fitMap(points, { maxZoom = 16 } = {}) {
        if (!points?.length) return;
        const lats = points.map((p) => p[0]);
        const lngs = points.map((p) => p[1]);
        const bounds = [
            [Math.min(...lats), Math.min(...lngs)],
            [Math.max(...lats), Math.max(...lngs)],
        ];
        const frame = this.canvasBodyElement?.closest?.('.fb-window')?.getBoundingClientRect?.();
        const stage = this.canvasContentElement?.getBoundingClientRect?.();
        const zone = this._stepZone;
        const settled = (this.workspace?.activeTab?.window?.zone ?? null) === zone;
        const options = { padding: [40, 40], maxZoom, animate: true, fractionalZoom: true };
        if (stage && zone === 'bottom-half') {
            const top = settled && frame ? frame.top : stage.top + stage.height / 2;
            // Clear of the top bar and the summary above, and of the window below (pins stand out past their point).
            options.paddingTopLeft = [56, 88];
            options.paddingBottomRight = [56, Math.max(stage.bottom - top + 48, 56)];
        } else if (stage && zone === 'left-third') {
            const right = settled && frame ? frame.right : stage.left + Math.min(520, stage.width / 3);
            options.paddingTopLeft = [Math.max(right - stage.left + 48, 48), 88];
            options.paddingBottomRight = [64, 72];
        }
        try {
            this.mapManager.fitBounds?.(bounds, options);
        } catch (error) {
            debug('[Orchestrator] could not fit the map: ' + error?.message);
        }
    }
}
