import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { debug } from '@ember/debug';
import { task, rawTimeout } from 'ember-concurrency';
import { boundsOf } from '../control-column';
import { ROUTE_FILTERS, STOP_TIMINGS, matchesFilter, matchesQuery, filterCounts, nextStop, lateMinutes, stopGlyph } from '../../../utils/route-timing';

/** How often the tab refreshes the day's routes while it is open, in ms. */
export const REFRESH_MS = 60000;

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
 */
export default class MapDrawerRouteListingComponent extends Component {
    @service fetch;
    @service mapManager;
    @service hostRouter;
    @service intl;

    @tracked routes = [];
    @tracked loaded = false;
    @tracked filter = 'active';
    @tracked query = '';
    @tracked selectedId = null;

    constructor() {
        super(...arguments);
        this.poll.perform();
    }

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

    /** Fit the route's stops into view. */
    @action selectRoute(row) {
        this.selectedId = row.id;
        const bounds = boundsOf((row.route.stops ?? []).map((stop) => ({ latitude: stop.location?.latitude, longitude: stop.location?.longitude })));
        if (bounds) {
            this.mapManager.fitBounds(bounds, { padding: [48, 48], maxZoom: 15, animate: true });
        }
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
