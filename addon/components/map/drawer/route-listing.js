import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { debug } from '@ember/debug';
import { task, rawTimeout } from 'ember-concurrency';
import { boundsOf } from '../control-column';
import { decodePolyline } from '../../../utils/tracking-live-source';
import { ROUTE_FILTERS, STOP_TIMINGS, matchesFilter, matchesQuery, filterCounts, nextStop, lateMinutes, stopGlyph } from '../../../utils/route-timing';

/** How often the tab refreshes the day's routes while it is open, in ms. */
export const REFRESH_MS = 60000;

/** The ids the chosen route's line and stops are drawn under on the live map. */
export const ROUTE_OVERLAY = 'scope-route';

/** Each stop timing's colour on the map, as in the strip. */
export const TIMING_COLORS = { on_time: '#16a34a', delayed: '#d97706', not_visited: '#dc2626', current: '#2563eb', upcoming: '#64748b' };

/**
 * The line to draw for a route: its road route (an encoded polyline) when it has one,
 * else straight lines through its stops, dashed.
 *
 * @returns {{line: Array<Array<Number>>, road: Boolean}}
 */
export function routeLine(polyline, stops = []) {
    const road = polyline ? decodePolyline(polyline).filter(([lat, lng]) => Number.isFinite(lat) && Number.isFinite(lng) && Math.abs(lat) <= 90 && Math.abs(lng) <= 180) : [];
    if (road.length > 1) {
        return { line: road, road: true };
    }
    const points = stops.map((stop) => [stop.location?.latitude, stop.location?.longitude]).filter(([lat, lng]) => Number.isFinite(lat) && Number.isFinite(lng));
    return { line: points, road: false };
}

function stopMarkerHtml(number, color) {
    return `<div style="width:24px;height:24px;border-radius:50%;background:${color};border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.45);color:#fff;font:700 11px/20px ui-sans-serif,system-ui,sans-serif;text-align:center">${number}</div>`;
}

function timeOf(value) {
    if (!value) {
        return null;
    }
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? null : date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

/**
 * `Map::Drawer::RouteListing` — Scope › Routes (fleetbase/fleetbase#377).
 *
 * Every route (manifest) of the day with its state (in progress, delayed, scheduled,
 * completed), the driver and vehicle, stops done, the next stop and its ETA, the
 * finish time with how late it runs, and a strip with one square per stop: on time,
 * delayed, not visited, current or upcoming. Filter by state, search by route, driver
 * or vehicle. Choosing a route fits its stops into view; a stop flies to it; ↗ opens
 * the route on the Routes page.
 *
 * The rows come from `manifests/day` (no geometry), refreshed every minute while open.
 * The chosen route is drawn on the live map (its road line, else straight lines through
 * its stops, and each stop numbered in its timing's colour); only its own geometry is
 * fetched, once. Choosing it again, closing Scope or leaving clears it.
 *
 * On the canvas its filters and search sit in the Scope header (`mapDrawer.toolbarSlot`).
 */
export default class MapDrawerRouteListingComponent extends Component {
    @service fetch;
    @service mapManager;
    @service hostRouter;
    @service intl;
    @service mapDrawer;

    @tracked routes = [];
    @tracked loaded = false;
    @tracked filter = 'active';
    @tracked query = '';
    @tracked selectedId = null;
    @tracked inlineToolbar = null;

    /** Road lines fetched for chosen routes, by route id. */
    #geometry = new Map();
    #drawn = [];

    constructor() {
        super(...arguments);
        this.poll.perform();
        this.mapDrawer.on?.('minimized', this.onDrawerClosed);
        this.mapDrawer.on?.('toggled', this.onDrawerToggled);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.mapDrawer.off?.('minimized', this.onDrawerClosed);
        this.mapDrawer.off?.('toggled', this.onDrawerToggled);
        this.removeRoute();
    }

    /** Where the toolbar renders: the Scope header on the canvas, else its own row. */
    get toolbarTarget() {
        return this.mapDrawer.toolbarSlot ?? this.inlineToolbar;
    }

    get inHeader() {
        return Boolean(this.mapDrawer.toolbarSlot);
    }

    @action setInlineToolbar(element) {
        this.inlineToolbar = element;
    }

    onDrawerClosed = () => {
        this.selectedId = null;
        this.removeRoute();
    };

    onDrawerToggled = (context) => {
        if (context?.isMinimized) {
            this.onDrawerClosed();
        }
    };

    @task({ restartable: true }) *poll() {
        while (true) {
            yield this.load.perform();
            // rawTimeout: a plain timer, so a test's settled() does not wait on the next refresh.
            yield rawTimeout(REFRESH_MS);
        }
    }

    @task *load() {
        try {
            const response = yield this.fetch.get('fleet-ops/manifests/day', { geometry: 0 });
            this.routes = Array.isArray(response?.manifests) ? response.manifests : [];
            this.mapDrawer.setCount?.('Routes', this.routes.length);
        } catch (error) {
            debug("Could not load the day's routes: " + error?.message);
        } finally {
            this.loaded = true;
        }
    }

    get counts() {
        return filterCounts(this.routes);
    }

    get filters() {
        return ROUTE_FILTERS.map((filter) => ({
            filter,
            label: this.intl.t(`live-map-drawer.route-listing.filter.${filter}`),
            count: this.counts[filter],
            pressed: this.filter === filter,
        }));
    }

    get legend() {
        return STOP_TIMINGS.map((timing) => ({ timing, glyph: stopGlyph(timing), label: this.intl.t(`live-map-drawer.route-listing.timing.${timing}`) }));
    }

    get rows() {
        return this.routes
            .filter((route) => matchesFilter(route, this.filter) && matchesQuery(route, this.query))
            .map((route) => {
                const next = nextStop(route);
                const late = lateMinutes(route.late_s);
                return {
                    route,
                    id: route.id,
                    state: route.state,
                    stateLabel: this.intl.t(`live-map-drawer.route-listing.state.${route.state ?? 'scheduled'}`),
                    driver: route.driver?.name ?? this.intl.t('live-map-drawer.route-listing.no-driver'),
                    vehicle: route.vehicle?.name ?? route.vehicle?.plate_number ?? null,
                    progress: `${route.done ?? 0} / ${route.total ?? 0}`,
                    next: route.state === 'completed' || !next ? null : { name: next.name, eta: timeOf(next.estimated_arrival) },
                    finish: route.state === 'completed' ? timeOf(route.completed_at) : timeOf(route.finish_at),
                    late,
                    selected: route.id === this.selectedId,
                    stops: (route.stops ?? []).map((stop, index) => ({
                        stop,
                        timing: stop.timing ?? 'upcoming',
                        glyph: stopGlyph(stop.timing),
                        title: this.intl.t('live-map-drawer.route-listing.stop-title', {
                            number: index + 1,
                            name: stop.name ?? '',
                            timing: this.intl.t(`live-map-drawer.route-listing.timing.${stop.timing ?? 'upcoming'}`),
                        }),
                    })),
                    summary: this.intl.t('live-map-drawer.route-listing.strip-label', {
                        done: route.done ?? 0,
                        total: route.total ?? 0,
                        delayed: (route.stops ?? []).filter((stop) => stop.timing === 'delayed').length,
                        missed: (route.stops ?? []).filter((stop) => stop.timing === 'not_visited').length,
                    }),
                };
            });
    }

    @action setFilter(filter) {
        this.filter = filter;
    }

    @action setQuery(event) {
        this.query = event.target.value;
    }

    /** Draw the route on the map and fit it into view; choosing it again clears it. */
    @action selectRoute(row) {
        if (this.selectedId === row.id) {
            this.selectedId = null;
            this.removeRoute();
            return;
        }

        this.selectedId = row.id;
        const bounds = boundsOf((row.route.stops ?? []).map((stop) => ({ latitude: stop.location?.latitude, longitude: stop.location?.longitude })));
        if (bounds) {
            this.mapManager.fitBounds(bounds, { padding: [48, 48], maxZoom: 15, animate: true });
        }
        return this.drawRoute.perform(row.route);
    }

    /** The chosen route's road line (fetched once), then its line and numbered stops. */
    @task({ restartable: true }) *drawRoute(route) {
        let polyline = route.route?.polyline ?? this.#geometry.get(route.id);
        if (polyline === undefined && (route.stops ?? []).length >= 2) {
            try {
                const response = yield this.fetch.get('fleet-ops/manifests/day', { manifest: route.id, geometry: 1 });
                polyline = response?.manifests?.[0]?.route?.polyline ?? null;
            } catch (error) {
                debug('Could not load the route line: ' + error?.message);
                polyline = null;
            }
            this.#geometry.set(route.id, polyline);
        }

        if (this.selectedId !== route.id || this.isDestroying) {
            return;
        }

        this.clearRoute();
        const { line, road } = routeLine(polyline, route.stops);
        const map = this.mapManager;
        if (line.length > 1) {
            const roundJoins = { lineCap: 'round', lineJoin: 'round', interactive: false };
            map.addPolyline?.(`${ROUTE_OVERLAY}:casing`, line, { color: '#1e3a8a', weight: 9, opacity: 0.55, leafletOptions: roundJoins });
            map.addPolyline?.(`${ROUTE_OVERLAY}:line`, line, { color: '#3b82f6', weight: 5, opacity: 1, leafletOptions: { ...roundJoins, dashArray: road ? null : '8 8' } });
            this.#drawn.push({ kind: 'overlay', id: `${ROUTE_OVERLAY}:casing` }, { kind: 'overlay', id: `${ROUTE_OVERLAY}:line` });
        }

        const L = typeof window !== 'undefined' ? window.L : null;
        for (const [index, stop] of (route.stops ?? []).entries()) {
            const { latitude, longitude } = stop.location ?? {};
            if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
                continue;
            }
            const id = `${ROUTE_OVERLAY}:stop:${index}`;
            const color = TIMING_COLORS[stop.timing] ?? TIMING_COLORS.upcoming;
            const html = stopMarkerHtml(index + 1, color);
            const content = document.createElement('div');
            content.innerHTML = html;
            this.#drawn.push({ kind: 'marker', id });
            // Leaflet takes `icon`, Google's advanced markers `content`, its classic ones the waypoint label.
            yield map.addMarker?.(id, latitude, longitude, {
                title: `${index + 1}. ${stop.name ?? ''}`,
                zIndexOffset: 1000 + index,
                content: content.firstElementChild,
                waypointLabel: String(index + 1),
                waypointColor: color,
                icon: L?.divIcon ? L.divIcon({ html, className: 'fleetops-scope-stop-marker', iconSize: [24, 24], iconAnchor: [12, 12] }) : undefined,
            });
        }
    }

    /** Stop drawing and take the chosen route off the map. */
    removeRoute() {
        this.drawRoute.cancelAll();
        this.clearRoute();
    }

    clearRoute() {
        const map = this.mapManager;
        for (const { kind, id } of this.#drawn) {
            try {
                if (kind === 'marker') {
                    map.removeMarker?.(id);
                } else {
                    map.removeOverlay?.(id);
                }
            } catch (error) {
                debug('Could not clear the route: ' + error?.message);
            }
        }
        this.#drawn = [];
    }

    @action flyToStop(row, stop, event) {
        event?.stopPropagation();
        this.selectedId = row.id;
        const { latitude, longitude } = stop.location ?? {};
        if (Number.isFinite(latitude) && Number.isFinite(longitude)) {
            this.mapManager.flyTo(latitude, longitude, 16, { animate: true, duration: 0.8 });
        }
    }

    @action openRoute(row, event) {
        event?.stopPropagation();
        return this.hostRouter.transitionTo('console.fleet-ops.operations.routes.index', { queryParams: { manifest: row.id } });
    }
}
