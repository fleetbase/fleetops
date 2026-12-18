import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { debug } from '@ember/debug';
import { scheduleOnce } from '@ember/runloop';
import { task, timeout } from 'ember-concurrency';
import { format } from 'date-fns';
import { colorForId, darkenColor, waypointIconHtml } from '../utils/route-colors';
import { decodePolyline } from '../utils/tracking-live-source';
import { matchesFilter, matchesQuery, lateMinutes, STOP_TIMINGS } from '../utils/route-timing';
import { boundsOf } from './map/control-column';
import { CONTEXT_ONLY_LAYERS, ROUTES_BACKDROP_OWNER } from '../utils/canvas-shell';
import RouteDriver from '../utils/route-driver';
import { nextStop } from '../utils/route-timing';
import escapeHtml from '../utils/escape-html';

/** Coalesce a burst of `manifest.changed` (an optimise, a drag) into one reload. */
const LIVE_DEBOUNCE_MS = 700;
/** How long a row stays green ("Just changed") and the live toast stays up. */
const FLASH_MS = 6000;
const TOAST_MS = 10000;

/**
 * The ids the canvas Routes page draws under on the shared live map (S1). Under `route:`, which
 * the live map treats as transient and leaves alone: anything else it sweeps on its next refresh.
 */
export const ROUTES_OVERLAY = 'route:routes-page';

/** The rail's filters (S1): every route, then the Scope filters it shares. */
export const RAIL_FILTERS = ['all', 'active', 'delayed', 'completed'];

/** The colour of a driver's proposed order on the map (dashed), as in the legend. */
const PROPOSED_COLOR = '#c4b5fd';

function timeOf(value, shiftMs = 0) {
    if (!value) return null;
    const date = new Date(new Date(value).getTime() + shiftMs);
    return Number.isNaN(date.getTime()) ? null : format(date, 'HH:mm');
}

/** A hover card for a route or a stop on the map: a bold title over muted lines. */
function tipHtml(title, lines = []) {
    const escape = (value) => String(value ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
    const body = lines
        .filter(Boolean)
        .map((line) => `<div style="opacity:.75">${escape(line)}</div>`)
        .join('');
    return `<div style="font-weight:600">${escape(title)}</div>${body}`;
}

/** A numbered stop on the shared map, in its timing's colours (`.fleetops-stop-num`). */
export function stopNumberHtml(number, timing, color, { size = 24, lock = null } = {}) {
    const badge = lock ? `<span class="fleetops-stop-num-lock is-${lock}" aria-hidden="true"></span>` : '';
    return `<span class="fleetops-stop-num is-map is-${timing ?? 'upcoming'}" style="--route:${color};width:${size}px;height:${size}px">${number}${badge}</span>`;
}

function todayString() {
    const now = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

/**
 * Operations › Routes: the day's drivers' routes (manifests) on the map, one colour per
 * driver (the same colour FleetOps gives that id everywhere: `colorForId`), with a list of
 * the day's routes beside it — driver, vehicle, status, waypoints done of total, the finish
 * estimate and the driver proposals waiting for approval. Choosing one opens its panel
 * (ManifestPanel) and brings its line forward on the map.
 *
 * Live: `manifest.changed` on the company's channel reloads the list (and the open panel,
 * through `liveTick`), so a driver's drag or dispatch's change on another screen shows here.
 *
 * Args: @map (the Leaflet map, once it has loaded), @date (YYYY-MM-DD), @manifestId (the
 * open panel's), @onChangeDate(date), @onSelectManifest(id | null).
 */
export default class RoutesBoardComponent extends Component {
    @service fetch;
    @service socket;
    @service currentUser;
    @service notifications;
    @service intl;
    @service hostRouter;
    @service mapManager;
    @service canvasShell;

    @tracked manifests = [];
    @tracked pendingProposals = 0;
    @tracked loaded = false;
    @tracked liveTick = 0;
    @tracked live = false;
    @tracked justChanged = [];
    @tracked toast = null;
    /* Canvas (S1): the rail's filter and search, and the open route's plan (for its locks and proposals on the map). */
    @tracked filter = 'all';
    @tracked query = '';
    @tracked searchOpen = false;
    @tracked plan = null;
    /** The rail shown (false) or tucked away (true) by hand; null: tucked while a route is open. */
    @tracked railOverride = null;

    layerGroup = null;
    /** What the canvas page drew on the shared map, to take off again. */
    #drawn = [];
    #drawnKey = null;
    #fittedFor = null;
    #focusRing = null;
    #driver = null;
    drawnOn = null;
    drawnFor = null;
    element = null;
    socketConsumer = null;
    socketActive = false;

    constructor() {
        super(...arguments);
        this.load.perform();
        this.subscribe();
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.unsubscribe();
        this.clearLayers();
        if (this.isCanvas) {
            this.drawShared.cancelAll();
            this.clearShared();
            this.clearFocusRing();
            this.#driver?.clear();
        }
    }

    /** The canvas layout (S1): the shared live map, a rail of the day's routes and the route as a sheet. */
    get isCanvas() {
        return Boolean(this.args.canvas);
    }

    get date() {
        return this.args.date || todayString();
    }

    get isToday() {
        return this.date === todayString();
    }

    get rows() {
        return this.manifests.map((manifest) => {
            const color = colorForId(manifest.driver?.id ?? manifest.id);
            return {
                ...manifest,
                color,
                colorStyle: `background-color: ${color};`,
                isSelected: manifest.id === this.args.manifestId,
                justChanged: this.justChanged.includes(manifest.id),
                progress: manifest.total ? Math.round((manifest.done / manifest.total) * 100) : 0,
                progressStyle: `width: ${manifest.total ? Math.round((manifest.done / manifest.total) * 100) : 0}%; background-color: ${color};`,
            };
        });
    }

    /* -- Canvas rail (S1) ------------------------------------------------------------- */

    get filters() {
        return RAIL_FILTERS.map((filter) => ({
            filter,
            label: this.intl.t(`routes-board.canvas.filter.${filter}`),
            count: this.manifests.filter((manifest) => matchesFilter(manifest, filter)).length,
            pressed: this.filter === filter,
        }));
    }

    /** The rail's cards: the rows the filter and search keep, with what each card says. */
    get cards() {
        return this.rows
            .filter((row) => matchesFilter(row, this.filter) && matchesQuery(row, this.query))
            .map((row) => {
                const state = row.state ?? 'scheduled';
                const late = lateMinutes(row.late_s);
                const stops = row.stops ?? [];
                let finish;
                if (state === 'completed') {
                    finish = this.intl.t('routes-board.canvas.done-at', { time: timeOf(row.completed_at ?? row.finish_at) ?? '—' });
                } else if (state === 'scheduled' && !row.done && stops[0]?.estimated_arrival) {
                    finish = this.intl.t('routes-board.canvas.starts', { time: timeOf(stops[0].estimated_arrival) });
                } else if (row.finish_at) {
                    const time = timeOf(row.finish_at, (row.late_s ?? 0) * 1000);
                    finish = late ? this.intl.t('routes-board.canvas.finish-late', { time, late }) : this.intl.t('routes-board.finish', { time });
                }
                return {
                    row,
                    id: row.id,
                    state,
                    stateLabel: this.intl.t(`live-map-drawer.route-listing.state.${state}`),
                    name: row.driver?.name ?? this.intl.t('routes-board.no-driver'),
                    vehicle: row.carried_over ? null : (row.vehicle?.plate_number ?? row.vehicle?.name ?? null),
                    doneOf: this.intl.t('routes-board.done-of', { done: row.done ?? 0, total: row.total ?? 0 }),
                    finish,
                    finishLate: Boolean(late) && state !== 'completed',
                    carriedOver: row.carried_over
                        ? this.intl.t('routes-board.carried-over', { date: row.scheduled_date ? format(new Date(`${row.scheduled_date}T12:00:00`), 'd MMM') : '' })
                        : null,
                    strip: stops.map((stop, index) => ({
                        timing: stop.timing ?? 'upcoming',
                        title: this.intl.t('live-map-drawer.route-listing.stop-title', {
                            number: index + 1,
                            name: stop.name ?? '',
                            timing: this.intl.t(`live-map-drawer.route-listing.timing.${stop.timing ?? 'upcoming'}`),
                        }),
                    })),
                    stripLabel: this.intl.t('live-map-drawer.route-listing.strip-label', {
                        done: row.done ?? 0,
                        total: row.total ?? 0,
                        delayed: stops.filter((stop) => stop.timing === 'delayed').length,
                        missed: stops.filter((stop) => stop.timing === 'not_visited').length,
                    }),
                };
            });
    }

    /** The open route's day row: its state, lateness and each stop's timing for the sheet. */
    get selectedRow() {
        return this.manifests.find((manifest) => manifest.id === this.args.manifestId) ?? null;
    }

    get legend() {
        return STOP_TIMINGS.map((timing) => ({ timing, label: this.intl.t(`live-map-drawer.route-listing.timing.${timing}`) }));
    }

    @action setFilter(filter) {
        this.filter = filter;
    }

    @action toggleSearch() {
        this.searchOpen = !this.searchOpen;
        if (!this.searchOpen) this.query = '';
    }

    @action setQuery(event) {
        this.query = event.target.value;
    }

    @action focusInput(element) {
        element.focus();
    }

    /** Review ›: the first route with a driver change waiting opens. */
    @action reviewPending() {
        const row = this.manifests.find((manifest) => manifest.pending_proposals > 0);
        if (row && typeof this.args.onSelectManifest === 'function') {
            this.args.onSelectManifest(row.id);
        }
    }

    /** The sheet read its route: its locks and the driver's proposed order go on the map. */
    @action receivePlan(plan) {
        this.plan = plan ?? null;
        this.draw();
    }

    @task({ restartable: true }) *load() {
        try {
            const response = yield this.fetch.get('fleet-ops/manifests/day', { date: this.date });
            this.manifests = response?.manifests ?? [];
            this.pendingProposals = response?.pending_proposals ?? 0;
            this.showRouteResources();
        } catch (error) {
            this.notifications.serverError(error);
        }
        this.loaded = true;
        this.draw();
    }

    /** On the canvas the live map shows only the drivers and vehicles of the day's routes. */
    showRouteResources() {
        if (!this.isCanvas) return;
        // The open route's driver is drawn by the page itself (live, in the route's colour), so not twice.
        const open = this.manifests.find((manifest) => manifest.id === this.args.manifestId);
        const drivers = this.manifests.map((manifest) => manifest.driver?.id).filter((id) => id && id !== open?.driver?.id);
        const vehicles = this.manifests.map((manifest) => manifest.vehicle?.id).filter((id) => id && id !== open?.vehicle?.id);
        this.canvasShell.requestLayers?.(ROUTES_BACKDROP_OWNER, {
            layers: [...CONTEXT_ONLY_LAYERS, { id: 'drivers', ids: drivers }, { id: 'vehicles', ids: vehicles }],
        });
    }

    @task({ restartable: true }) *reloadSoon() {
        yield timeout(LIVE_DEBOUNCE_MS);
        this.liveTick += 1;
        yield this.load.perform();
    }

    @action didChangeDate() {
        this.load.perform();
    }

    /** After render, so the route panel that opens or closes with the choice is measured when fitting. */
    @action didChangeSelection() {
        // A route opened or closed: the rail follows again (tucks while one is open).
        this.railOverride = null;
        this.clearFocusRing();
        this.showRouteResources();
        scheduleOnce('afterRender', this, this.draw);
    }

    @action didLoadMap() {
        this.draw();
    }

    @action setDate(event) {
        const value = event?.target?.value;
        if (value && typeof this.args.onChangeDate === 'function') {
            this.args.onChangeDate(value);
        }
    }

    @action shiftDate(days) {
        const [y, m, d] = this.date.split('-').map(Number);
        const next = new Date(y, m - 1, d + days);
        const pad = (n) => String(n).padStart(2, '0');
        if (typeof this.args.onChangeDate === 'function') {
            this.args.onChangeDate(`${next.getFullYear()}-${pad(next.getMonth() + 1)}-${pad(next.getDate())}`);
        }
    }

    /** The rail slides away while a route's sheet is open, unless it was shown or hidden by hand. */
    get railTucked() {
        return this.railOverride ?? Boolean(this.args.manifestId);
    }

    @action toggleRail() {
        this.railOverride = !this.railTucked;
    }

    /** Close in on a stop of the open route: the leg into it, from the stop before. */
    @action focusStop(stop) {
        const row = this.selectedRow;
        const located = (entry) => entry?.location && Number.isFinite(entry.location.latitude) && Number.isFinite(entry.location.longitude);
        const target = (row?.stops ?? []).find((entry) => entry.id === stop?.id) ?? stop;
        if (!located(target)) return;
        const stops = (row?.stops ?? []).filter(located);
        const index = stops.findIndex((entry) => entry.id === target.id);
        const before = index > 0 ? stops[index - 1] : null;
        const points = [before, target].filter(Boolean).map((entry) => entry.location);
        this.focusedStopId = target.id;
        this.drawFocusRing(target);
        this.fitPoints(points, 17);
    }

    @action select(row) {
        if (typeof this.args.onSelectManifest === 'function') {
            this.args.onSelectManifest(row.id === this.args.manifestId ? null : row.id);
        }
    }

    @action closePanel() {
        if (typeof this.args.onSelectManifest === 'function') {
            this.args.onSelectManifest(null);
        }
    }

    @action goToday() {
        if (typeof this.args.onChangeDate === 'function') {
            this.args.onChangeDate(todayString());
        }
    }

    @action openOrchestrator() {
        this.hostRouter.transitionTo('console.fleet-ops.operations.orchestrator');
    }

    @action openToast() {
        const id = this.toast?.manifestId;
        this.toast = null;
        if (id && typeof this.args.onSelectManifest === 'function') {
            this.args.onSelectManifest(id);
        }
    }

    /** The panel changed the route: the list and the map catch up at once. */
    @action panelChanged() {
        this.load.perform();
    }

    /* -- Map ------------------------------------------------------------------------- */

    get leaflet() {
        return window.L || window.leaflet;
    }

    /**
     * The map the routes are drawn on: the page's Leaflet map, once it has loaded. The page's
     * controller outlives the map (it is a singleton), so on a second visit `@map` can still be
     * the previous visit's map, already removed from the page: that one is never drawn on.
     */
    get map() {
        const map = this.args.map;
        if (!map || typeof map.addLayer !== 'function' || typeof map.fitBounds !== 'function') return null;
        const container = typeof map.getContainer === 'function' ? map.getContainer() : null;
        if (!container || !container.isConnected || !map._loaded) return null;
        return map;
    }

    @action setElement(element) {
        this.element = element;
    }

    clearLayers() {
        try {
            if (this.layerGroup && this.drawnOn) {
                this.drawnOn.removeLayer(this.layerGroup);
            }
        } catch (error) {
            debug(`[routes-board] clear layers: ${error.message}`);
        }
        this.layerGroup = null;
    }

    /** The route's line: the road route the server worked out, else straight lines through its waypoints. */
    lineOf(row, waypoints) {
        const road = row.route?.polyline ? decodePolyline(row.route.polyline).filter(([lat, lng]) => Math.abs(lat) <= 90 && Math.abs(lng) <= 180) : [];
        if (road.length > 1) return { line: road, road: true };
        return { line: waypoints.map((waypoint) => [waypoint.location.latitude, waypoint.location.longitude]), road: false };
    }

    /**
     * Every route of the day, one colour per driver, numbered waypoints on each. With a route
     * chosen, it is drawn last (on top), heavier and at full strength; the others fade back.
     */
    draw() {
        if (this.isCanvas) {
            this.drawShared.perform();
            return;
        }
        const L = this.leaflet;
        const map = this.map;
        if (!L || !map) return;

        this.clearLayers();
        if (this.drawnOn !== map) {
            // A new map (a new visit to the page) has not been fitted to anything yet.
            this.drawnOn = map;
            this.drawnFor = null;
        }

        const group = L.layerGroup();
        const selectedId = this.args.manifestId;
        const rows = this.rows;
        const hasSelected = Boolean(selectedId && rows.some((row) => row.id === selectedId));
        // The chosen route last, so its line and markers sit above the others.
        const ordered = hasSelected ? [...rows.filter((row) => row.id !== selectedId), ...rows.filter((row) => row.id === selectedId)] : rows;
        const allPoints = [];
        const selectedPoints = [];

        for (const row of ordered) {
            const selected = hasSelected && row.id === selectedId;
            const faded = hasSelected && !selected;
            const color = row.color;
            const waypoints = (row.stops ?? []).filter((stop) => stop.location && Number.isFinite(stop.location.latitude) && Number.isFinite(stop.location.longitude));
            const { line, road } = this.lineOf(row, waypoints);
            const points = line.length ? line : waypoints.map((waypoint) => [waypoint.location.latitude, waypoint.location.longitude]);

            if (line.length > 1) {
                if (road) {
                    // The console's cased route line (see routeStyleForStatus): a darker, wider casing under the colour.
                    L.polyline(line, {
                        color: darkenColor(color, 36),
                        weight: selected ? 10 : faded ? 5 : 7,
                        opacity: faded ? 0.2 : 0.82,
                        lineCap: 'round',
                        lineJoin: 'round',
                        interactive: false,
                    }).addTo(group);
                }
                const main = L.polyline(line, {
                    color,
                    weight: selected ? 6 : faded ? 3 : 4,
                    opacity: faded ? 0.45 : 1,
                    dashArray: road ? null : '8 8',
                    lineCap: 'round',
                    lineJoin: 'round',
                }).addTo(group);
                main.bindTooltip(escapeHtml(row.driver?.name ?? row.id), { sticky: true });
                main.on('click', () => this.select(row));
            }

            for (const waypoint of waypoints) {
                const done = waypoint.status === 'completed' || waypoint.status === 'skipped';
                const fill = done ? '#9CA3AF' : color;
                const size = faded ? 22 : 32;
                const html = faded
                    ? `<div style="width:${size}px;height:${size}px;background:${fill};border:2px solid #fff;border-radius:50%;display:flex;align-items:center;justify-content:center;color:#fff;font-weight:700;font-size:11px;box-shadow:0 1px 4px rgba(0,0,0,0.4);font-family:ui-sans-serif,system-ui,sans-serif;opacity:0.6;">${waypoint.sequence}</div>`
                    : waypointIconHtml(waypoint.sequence, fill);
                const marker = L.marker([waypoint.location.latitude, waypoint.location.longitude], {
                    icon: L.divIcon({ html, className: 'routes-board-stop-marker', iconSize: [size, size], iconAnchor: [size / 2, size / 2] }),
                    zIndexOffset: selected ? 1000 : faded ? 0 : 500,
                    title: `${waypoint.sequence}. ${(waypoint.name ?? '').trim()}`,
                }).addTo(group);
                marker.bindTooltip(escapeHtml(`${row.driver?.name ?? row.id} · ${waypoint.sequence}. ${(waypoint.name ?? '').trim()}`));
                marker.on('click', () => this.select(row));
            }

            allPoints.push(...points);
            if (selected) selectedPoints.push(...points);
        }

        group.addTo(map);
        this.layerGroup = group;

        // Fit once per map, day and chosen route (to the chosen route when there is one), not on every live reload.
        const fitTo = hasSelected && selectedPoints.length ? selectedPoints : allPoints;
        const key = `${this.date}|${hasSelected ? selectedId : ''}`;
        if (fitTo.length && this.drawnFor !== key) {
            this.drawnFor = key;
            this.fit(map, fitTo);
        }
    }

    /** Fit the map to these points, keeping them clear of the list (left) and the route panel (right) that float over it. */
    fit(map, points) {
        const L = this.leaflet;
        try {
            // The map may have been sized while the page was still laying out.
            map.invalidateSize({ pan: false });
            const mapBox = map.getContainer().getBoundingClientRect();
            const boxOf = (selector) => {
                const box = this.element?.querySelector(selector)?.getBoundingClientRect();
                return box && box.width > 0 && box.height > 0 ? box : null;
            };
            const list = boxOf('.routes-board-list');
            const panel = boxOf('.routes-board-panel');
            const gap = 40;
            let left = list ? Math.max(0, list.right - mapBox.left) + gap : gap;
            let right = panel ? Math.max(0, mapBox.right - panel.left) + gap : gap;
            // On a narrow screen the panels cover most of the map; keep at least a third of it for the route.
            if (mapBox.width - left - right < mapBox.width / 3) {
                left = gap;
                right = gap;
            }
            const bounds = L.latLngBounds(points);
            if (!bounds.isValid()) return;
            map.fitBounds(bounds, { paddingTopLeft: [left, gap], paddingBottomRight: [right, gap], maxZoom: 16 });
        } catch (error) {
            debug(`[routes-board] fit bounds: ${error.message}`);
        }
    }

    /* -- Canvas map (S1): drawn on the shared live map through mapManager ------------ */

    /** What the drawing depends on, so a live reload that changed nothing draws nothing. */
    get drawKey() {
        const plan = this.plan?.manifest?.id === this.args.manifestId ? this.plan : null;
        return JSON.stringify([
            this.args.manifestId ?? null,
            plan ? [plan.manifest.revision, (plan.proposals ?? []).map((proposal) => proposal.id)] : null,
            this.manifests.map((row) => [row.id, row.route?.polyline?.length ?? 0, (row.stops ?? []).map((stop) => `${stop.id}:${stop.timing}`)]),
        ]);
    }

    @task({ restartable: true }) *drawShared() {
        try {
            yield this.mapManager.waitForMap?.();
        } catch (error) {
            debug(`[routes-board] shared map: ${error?.message ?? error}`);
            return;
        }
        if (this.isDestroying || this.isDestroyed) return;

        const key = this.drawKey;
        if (key !== this.#drawnKey) {
            this.clearShared();
            this.#drawnKey = key;
            yield* this.drawRoutes();
        }
        this.fitShared();
        this.showDriver();
    }

    /** The open route's driver, live: where they are, turned to their heading, dashed to their next stop. */
    showDriver() {
        const row = this.args.manifestId ? this.rows.find((entry) => entry.id === this.args.manifestId) : null;
        if (!row?.driver) {
            this.#driver?.clear();
            return;
        }
        this.#driver ??= new RouteDriver({ mapManager: this.mapManager, socket: this.socket, prefix: ROUTES_OVERLAY });
        this.#driver.show({ driver: row.driver, color: row.color, next: nextStop(row) });
    }

    *routesToDraw() {
        const selectedId = this.args.manifestId;
        const rows = this.rows;
        const hasSelected = Boolean(selectedId && rows.some((row) => row.id === selectedId));
        const ordered = hasSelected ? [...rows.filter((row) => row.id !== selectedId), ...rows.filter((row) => row.id === selectedId)] : rows;
        for (const row of ordered) {
            yield { row, selected: hasSelected && row.id === selectedId, faded: hasSelected && row.id !== selectedId };
        }
    }

    /** Every route of the day; the chosen one last (on top), numbered by timing, the others faint. A task step, so a restart stops it. */
    *drawRoutes() {
        const map = this.mapManager;
        const L = this.leaflet;
        const plan = this.plan?.manifest?.id === this.args.manifestId ? this.plan : null;
        const locks = new Map((plan?.stops ?? []).filter((stop) => stop.locked).map((stop) => [stop.id, stop.locked_by === 'driver' ? 'pinned' : 'locked']));
        const roundJoins = { lineCap: 'round', lineJoin: 'round' };

        for (const { row, selected, faded } of this.routesToDraw()) {
            const color = row.color;
            const waypoints = (row.stops ?? []).filter((stop) => stop.location && Number.isFinite(stop.location.latitude) && Number.isFinite(stop.location.longitude));
            const { line, road } = this.lineOf(row, waypoints);
            // A route's line or stop opens it; the open one's stay open.
            const select = () => row.id !== this.args.manifestId && this.select(row);

            const driverName = row.driver?.name ?? row.id;
            const routeTip = tipHtml(driverName, [
                [row.vehicle?.plate_number ?? row.vehicle?.name, `${waypoints.length} stops`].filter(Boolean).join(' · '),
                waypoints
                    .slice(0, 4)
                    .map((waypoint) => `${waypoint.sequence}. ${(waypoint.name ?? '').trim()}`)
                    .join(', ') + (waypoints.length > 4 ? ' …' : ''),
            ]);
            if (line.length > 1) {
                // A white casing under a bold line, as the Orchestrator draws a plan, so it reads over satellite and traffic.
                if (!faded) {
                    this.addOverlay(`${row.id}:casing`, line, {
                        color: '#FFFFFF',
                        weight: selected ? 11 : 8,
                        opacity: 0.9,
                        zIndex: selected ? 410 : 300,
                        tooltip: routeTip,
                        tooltipOptions: { html: true },
                        leafletOptions: { ...roundJoins },
                    });
                }
                const main = this.addOverlay(`${row.id}:line`, line, {
                    color,
                    weight: selected ? 6 : faded ? 3 : 4.5,
                    opacity: faded ? 0.35 : 1,
                    zIndex: selected ? 411 : faded ? 200 : 301,
                    tooltip: routeTip,
                    tooltipOptions: { html: true },
                    leafletOptions: { ...roundJoins, dashArray: road ? null : '8 8' },
                });
                main?.on?.('click', select);
                main?.addListener?.('click', select);
            }

            for (const [index, waypoint] of waypoints.entries()) {
                const id = `${ROUTES_OVERLAY}:${row.id}:stop:${index}`;
                const { latitude, longitude } = waypoint.location;
                const title = `${row.driver?.name ?? row.id} · ${waypoint.sequence}. ${(waypoint.name ?? '').trim()}`;
                const eta = timeOf(waypoint.eta);
                const windowText = waypoint.window_end ? `${timeOf(waypoint.window_start) ?? ''} – ${timeOf(waypoint.window_end)}` : '';
                const tooltip = tipHtml(`${waypoint.sequence}. ${(waypoint.name ?? '').trim()}`, [
                    [waypoint.role ? waypoint.role.charAt(0).toUpperCase() + waypoint.role.slice(1) : '', waypoint.order?.tracking_number].filter(Boolean).join(' · '),
                    [eta ? `ETA ${eta}` : '', windowText].filter(Boolean).join(' · '),
                    driverName,
                ]);
                // Numbered while no route is open, and on the open one; the others fade to dots.
                const numbered = !faded;
                const size = selected ? 30 : faded ? 10 : 24;
                const html = numbered
                    ? stopNumberHtml(waypoint.sequence, waypoint.timing, color, { size, lock: locks.get(waypoint.id) })
                    : `<span class="fleetops-routes-dot ${faded ? 'is-faded' : ''}" style="--route:${color};width:${size}px;height:${size}px"></span>`;
                const content = document.createElement('div');
                content.innerHTML = html;
                this.#drawn.push({ kind: 'marker', id });
                yield map.addMarker?.(id, latitude, longitude, {
                    title: faded ? title : '',
                    tooltip: faded ? undefined : tooltip,
                    tooltipOptions: faded ? undefined : { html: true },
                    zIndexOffset: selected ? 1000 + index : faded ? 0 : 500,
                    content: content.firstElementChild,
                    // Google without a map id draws images: the open route's numbered stops, the others' dots.
                    ...(numbered
                        ? { waypointLabel: String(waypoint.sequence), waypointColor: color }
                        : {
                              iconUrl: `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(
                                  `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}"><circle cx="${size / 2}" cy="${size / 2}" r="${size / 2 - 1.5}" fill="${color}" stroke="#fff" stroke-width="2"${faded ? ' opacity="0.5"' : ''}/></svg>`
                              )}`,
                              iconSize: [size, size],
                          }),
                    icon: L?.divIcon ? L.divIcon({ html, className: 'fleetops-routes-marker', iconSize: [size, size], iconAnchor: [size / 2, size / 2] }) : undefined,
                    onClick: select,
                });
            }
        }

        // The driver's proposed order, dashed (S1's legend: Proposed by driver).
        const proposal = (plan?.proposals ?? []).find((entry) => ['sequence', 'pin'].includes(entry.change) && (entry.detail?.after ?? []).length > 1);
        if (proposal) {
            const where = new Map((plan.stops ?? []).filter((stop) => stop.location).map((stop) => [stop.id, [stop.location.latitude, stop.location.longitude]]));
            const before = (proposal.detail.before ?? []).map((entry) => entry.id);
            const after = proposal.detail.after.map((entry) => entry.id);
            // Only the stretch that changes, from the stop before the first move to the last move.
            const first = after.findIndex((id, index) => before[index] !== id);
            const last = after.length - 1 - [...after].reverse().findIndex((id, index) => before[before.length - 1 - index] !== id);
            const stretch = first >= 0 ? after.slice(Math.max(0, first - 1), last + 1) : [];
            const points = stretch.map((id) => where.get(id)).filter(Boolean);
            if (points.length > 1) {
                this.addOverlay('proposal', points, { color: PROPOSED_COLOR, weight: 3, opacity: 1, dashed: true, leafletOptions: { ...roundJoins, dashArray: '6 6', interactive: false } });
            }
        }
    }

    addOverlay(suffix, line, options) {
        const id = `${ROUTES_OVERLAY}:${suffix}`;
        this.#drawn.push({ kind: 'overlay', id });
        return this.mapManager.addPolyline?.(id, line, options);
    }

    clearShared() {
        const map = this.mapManager;
        for (const { kind, id } of this.#drawn) {
            try {
                if (kind === 'marker') {
                    map.removeMarker?.(id);
                } else {
                    map.removeOverlay?.(id);
                }
            } catch (error) {
                debug(`[routes-board] clear shared map: ${error?.message ?? error}`);
            }
        }
        this.#drawn = [];
        this.#drawnKey = null;
    }

    /** Fit once per day and chosen route, clear of the rail (left) and the route sheet (right). */
    fitShared() {
        const selectedId = this.args.manifestId;
        const key = `${this.date}|${selectedId ?? ''}`;
        if (this.#fittedFor === key) return;

        const rows = selectedId ? this.manifests.filter((row) => row.id === selectedId) : this.manifests;
        const points = rows.flatMap((row) => (row.stops ?? []).map((stop) => stop.location).filter(Boolean));
        // The open route's driver is in view too, with the stops still to come.
        const driverAt = selectedId ? rows[0]?.driver?.location : null;
        if (driverAt) points.push(driverAt);
        if (!boundsOf(points)) return;
        this.#fittedFor = key;
        this.fitPoints(points, 16);
    }

    /**
     * Fit locations ({ latitude, longitude }) into the map the rail and the sheet leave free, closely
     * (between whole zoom steps). The rail counts only while it is shown, the sheet while a route is open.
     */
    fitPoints(points, maxZoom = 16) {
        const bounds = boundsOf(points);
        if (!bounds) return;
        const gap = 48;
        const rail = this.railTucked ? null : this.element?.querySelector('.fleetops-routes-rail')?.getBoundingClientRect();
        const sheet = this.args.manifestId ? document.querySelector('.fleetops-routes-sheet .fb-sheet-panel, .fleetops-routes-sheet')?.getBoundingClientRect() : null;
        const width = window.innerWidth;
        let left = rail && rail.width ? rail.right + gap : gap + 64;
        let right = sheet && sheet.width ? width - sheet.left + gap : gap;
        if (width - left - right < width / 3) {
            left = gap;
            right = gap;
        }
        try {
            this.mapManager.fitBounds(bounds, { paddingTopLeft: [left, gap + 72], paddingBottomRight: [right, gap + 120], maxZoom, animate: true, fractionalZoom: true });
        } catch (error) {
            debug(`[routes-board] fit shared map: ${error?.message ?? error}`);
        }
    }

    /** Ring the stop chosen in the sheet. */
    drawFocusRing(stop) {
        this.clearFocusRing();
        const L = this.leaflet;
        const html = '<span class="fleetops-routes-focus-ring"></span>';
        const content = document.createElement('div');
        content.innerHTML = html;
        const id = `${ROUTES_OVERLAY}:focus`;
        this.#focusRing = id;
        try {
            this.mapManager.addMarker?.(id, stop.location.latitude, stop.location.longitude, {
                zIndexOffset: 3000,
                content: content.firstElementChild,
                icon: L?.divIcon ? L.divIcon({ html, className: 'fleetops-routes-marker', iconSize: [44, 44], iconAnchor: [22, 22] }) : undefined,
                iconUrl: `data:image/svg+xml;charset=UTF-8,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="44" height="44"><circle cx="22" cy="22" r="19" fill="none" stroke="#fff" stroke-width="6"/><circle cx="22" cy="22" r="19" fill="none" stroke="#2563EB" stroke-width="3"/></svg>')}`,
                iconSize: [44, 44],
            });
        } catch (error) {
            debug(`[routes-board] focus ring: ${error?.message ?? error}`);
        }
    }

    clearFocusRing() {
        if (!this.#focusRing) return;
        try {
            this.mapManager.removeMarker?.(this.#focusRing);
        } catch {
            // already gone
        }
        this.#focusRing = null;
    }

    /* -- Live ------------------------------------------------------------------------ */

    async subscribe() {
        const companyId = this.currentUser?.companyId;
        if (!companyId || !this.socket) return;

        try {
            const sc = this.socket.instance();
            const channel = sc.subscribe(`company.${companyId}`);
            this.socketActive = true;
            this.live = true;
            // A consumer of our own: the company channel is shared with the rest of the console, so it is not unsubscribed here.
            this.socketConsumer = channel.createConsumer();
            for await (const message of this.socketConsumer) {
                if (!this.socketActive) break;
                if (message?.event === 'manifest.changed') {
                    this.reloadSoon.perform();
                    this.flash.perform(message.data ?? {});
                }
            }
        } catch (error) {
            debug(`[routes-board] socket: ${error?.message ?? error}`);
        }
    }

    /**
     * A driver's own change: their row turns green for a moment ("Just changed") and a toast
     * says what happened, with Open. Dispatch's and the system's changes only reload.
     */
    @task *flash(data) {
        const id = data.manifest_id;
        if (!id || data.by !== 'driver') return;

        // The list reloads first (reloadSoon), so the name is the one on the fresh row.
        yield timeout(LIVE_DEBOUNCE_MS + 400);
        const row = this.manifests.find((manifest) => manifest.id === id);
        if (!row) return;

        const name = row.driver?.name ?? this.intl.t('routes-board.no-driver');
        let text = this.intl.t(data.reason === 'proposed' ? 'routes-board.live-proposed' : 'routes-board.live-changed', { name });
        if (data.moved_count > 0) {
            text = `${text} · ${this.intl.t('routes-board.live-moved', { count: data.moved_count })}`;
        }
        const toast = { manifestId: id, text };
        this.toast = toast;
        this.justChanged = [...this.justChanged.filter((other) => other !== id), id];

        yield timeout(FLASH_MS);
        this.justChanged = this.justChanged.filter((other) => other !== id);
        yield timeout(TOAST_MS - FLASH_MS);
        if (this.toast === toast) this.toast = null;
    }

    unsubscribe() {
        this.socketActive = false;
        this.live = false;
        try {
            this.socketConsumer?.return();
        } catch (error) {
            debug(`[routes-board] socket consumer: ${error?.message ?? error}`);
        }
        this.socketConsumer = null;
    }
}
