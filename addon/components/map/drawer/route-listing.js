import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { debug } from '@ember/debug';
import { htmlSafe } from '@ember/template';
import { scheduleOnce } from '@ember/runloop';
import { task, rawTimeout } from 'ember-concurrency';
import { format } from 'date-fns';
import { boundsOf } from '../control-column';
import { decodePolyline } from '../../../utils/tracking-live-source';
import { colorForId } from '../../../utils/route-colors';
import RouteDriver from '../../../utils/route-driver';
import { routeLineCard, routeStopCard } from '../../../utils/marker-card-content';
import { ROUTE_FILTERS, STOP_TIMINGS, matchesFilter, matchesQuery, filterCounts, nextStop, lateMinutes, stopGlyph } from '../../../utils/route-timing';

/** How often the tab refreshes the day's routes while it is open, in ms. */
export const REFRESH_MS = 60000;

/**
 * The ids the day's routes are drawn under on the live map. Under `route:`, which the live map
 * leaves alone on its refresh (anything else it sweeps).
 */
export const ROUTE_OVERLAY = 'route:scope';

/** The pages of an order, open or being written, over the live map. */
const ORDER_ROUTE = /\.operations\.orders\.index\.(details|new)(\.|$)/;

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

/** Where the List | Lanes choice is kept between visits. */
export const VIEW_KEY = 'fleetops:scope-routes-view';

/** The hours of the lanes' axis in view at once (Q3: 07:00 – 19:00); the rest of the day scrolls. */
export const MIN_AXIS_HOURS = 12;

const HOUR_MS = 3600000;
const DONE_STATUSES = ['completed', 'skipped'];

function hhmm(ms) {
    return Number.isFinite(ms) ? format(new Date(ms), 'HH:mm') : null;
}

function msOf(value) {
    const ms = value ? new Date(value).getTime() : NaN;
    return Number.isFinite(ms) ? ms : null;
}

function initialsOf(name) {
    return String(name ?? '')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join('');
}

/**
 * Each stop's place on the lanes' time axis, plan and live: the plan is its arrival
 * estimate; live is when it was reached (done), its plan (not visited), else its plan
 * moved by how late the route runs now. A stop with no time takes the place between
 * its neighbours'. Another day than today (`live: false`) has no "now" to run late against:
 * its stops stay at their plan.
 *
 * @returns {Array<{stop: Object, index: Number, plan: Number|null, live: Number|null}>}
 */
export function laneTimes(route, now = Date.now(), { live: running = true } = {}) {
    const shift = running ? Math.max(0, Number(route?.late_s ?? 0)) * 1000 : 0;
    const rows = (route?.stops ?? []).map((stop, index) => {
        const plan = msOf(stop.estimated_arrival);
        let live = null;
        if (stop.status === 'completed') {
            live = msOf(stop.actual_arrival) ?? plan;
        } else if (stop.status === 'arrived') {
            live = msOf(stop.actual_arrival) ?? (plan === null ? now : Math.min(now, plan + shift));
        } else if (plan !== null) {
            live = stop.status === 'skipped' ? plan : plan + shift;
        }
        return { stop, index, plan, live };
    });
    // A stop with no time sits between its neighbours, else a quarter of an hour on from the nearest.
    const known = rows.filter((row) => row.live !== null);
    const STEP = 15 * 60000;
    for (const row of rows) {
        if (row.live !== null) continue;
        const before = [...known].reverse().find((other) => other.index < row.index);
        const after = known.find((other) => other.index > row.index);
        if (before && after) {
            row.live = before.live + ((after.live - before.live) * (row.index - before.index)) / (after.index - before.index);
        } else if (before) {
            row.live = before.live + STEP * (row.index - before.index);
        } else if (after) {
            row.live = after.live - STEP * (after.index - row.index);
        } else {
            row.live = now + STEP * row.index;
        }
    }
    return rows;
}

/** The lanes' time axis reaches this far past the day either side for stops outside it, in hours. */
export const AXIS_OVERHANG_HOURS = 12;

/**
 * The axis (whole hours) the lanes share: the whole day (Y-m-d `day`, today when none), so
 * the timeline scrolls to any hour of it, stretched to every stop's plan and live time that
 * falls outside it (a route carried over, a stop past midnight), by AXIS_OVERHANG_HOURS at most.
 * MIN_AXIS_HOURS of it are in view at once; the rest scrolls.
 */
export function laneAxis(routes = [], now = Date.now(), day = null) {
    const dayStart = day ? new Date(`${day}T00:00:00`) : new Date(now);
    dayStart.setHours(0, 0, 0, 0);
    const dayEnd = new Date(dayStart);
    dayEnd.setDate(dayEnd.getDate() + 1);
    let min = dayStart.getTime();
    let max = dayEnd.getTime();
    for (const route of routes) {
        for (const row of laneTimes(route, now, { live: !day || day === format(new Date(now), 'yyyy-MM-dd') })) {
            for (const ms of [row.plan, row.live]) {
                if (Number.isFinite(ms)) {
                    min = Math.min(min, ms);
                    max = Math.max(max, ms);
                }
            }
        }
    }
    const start = new Date(Math.max(min, dayStart.getTime() - AXIS_OVERHANG_HOURS * HOUR_MS));
    start.setMinutes(0, 0, 0);
    const startMs = start.getTime();
    const endMs = Math.min(max, dayEnd.getTime() + AXIS_OVERHANG_HOURS * HOUR_MS);
    const hours = Math.max(MIN_AXIS_HOURS, Math.ceil((endMs - startMs) / HOUR_MS));
    return { start: startMs, end: startMs + hours * HOUR_MS, hours };
}

function stopMarkerHtml(number, color, size = 24) {
    return `<div style="width:${size}px;height:${size}px;border-radius:50%;background:${color};border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.45);color:#fff;font:700 ${size > 26 ? 13 : 11}px/${size - 4}px ui-sans-serif,system-ui,sans-serif;text-align:center">${number}</div>`;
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
    @service notifications;
    @service abilities;
    @service socket;

    @tracked routes = [];
    @tracked loaded = false;
    @tracked filter = 'active';
    @tracked query = '';
    @tracked selectedId = null;
    @tracked inlineToolbar = null;

    /* Lanes (Q3, O6) */
    @tracked view = 'list';
    /** The day shown (Y-m-d); none is today. */
    @tracked date = null;
    @tracked now = Date.now();
    @tracked chosenStopId = null;
    @tracked lanePlan = null;
    @tracked declining = false;
    @tracked declineReason = '';
    @tracked drag = null;
    @tracked dropTarget = null;
    @tracked fits = null;
    /** What taking the dragged order off its route saves (best fit's `source`), or null. */
    @tracked fitSource = null;
    @tracked lateOpen = false;
    @tracked lateOrder = null;
    @tracked lateFits = null;
    @tracked lateChoice = null;

    /** Road lines fetched for chosen routes, by route id. */
    #geometry = new Map();
    #drawn = [];
    #ring = null;
    #driver = null;
    #fitted = false;
    #besideOrder = false;
    #grid = null;
    #scrollPending = true;

    constructor() {
        super(...arguments);
        try {
            this.view = window.localStorage?.getItem(VIEW_KEY) === 'lanes' ? 'lanes' : 'list';
        } catch {
            this.view = 'list';
        }
        this.#besideOrder = this.isOrderOpen;
        this.poll.perform();
        this.mapDrawer.on?.('minimized', this.onDrawerClosed);
        this.mapDrawer.on?.('toggled', this.onDrawerToggled);
        this.hostRouter.on?.('routeDidChange', this.onRouteChanged);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.mapDrawer.off?.('minimized', this.onDrawerClosed);
        this.mapDrawer.off?.('toggled', this.onDrawerToggled);
        this.hostRouter.off?.('routeDidChange', this.onRouteChanged);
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
        this.chosenStopId = null;
        this.lanePlan = null;
        this.removeRoute();
    };

    onDrawerToggled = (context) => {
        if (context?.isMinimized) {
            this.onDrawerClosed();
        } else {
            // Open again: the day's routes come back onto the map.
            this.drawRoutes.perform();
        }
    };

    /** An order (or a new one) has the map to itself: only a route chosen here meanwhile is drawn with it. */
    get isOrderOpen() {
        return ORDER_ROUTE.test(String(this.hostRouter.currentRouteName ?? ''));
    }

    /** Opening an order takes the day's routes off the map; closing it brings them back while the tab shows. */
    onRouteChanged = () => {
        const { isOrderOpen } = this;
        if (isOrderOpen === this.#besideOrder) return;
        this.#besideOrder = isOrderOpen;
        this.onDrawerClosed();
        if (!isOrderOpen && !this.mapDrawer.isMinimized) {
            this.drawRoutes.perform();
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
        const day = this.day;
        try {
            const response = yield this.fetch.get('fleet-ops/manifests/day', { geometry: 0, date: day });
            if (day !== this.day) return;
            this.routes = Array.isArray(response?.manifests) ? response.manifests : [];
            this.mapDrawer.setCount?.('Routes', this.routes.length);
            // Closed, it draws nothing: `onDrawerToggled` does when it opens.
            if (!this.mapDrawer.isMinimized) {
                this.drawRoutes.perform();
            }
        } catch (error) {
            debug("Could not load the day's routes: " + error?.message);
        } finally {
            // A load for a day no longer shown (stepped past, or cancelled) leaves the new one loading.
            if (day === this.day) this.loaded = true;
            this.now = Date.now();
        }
        if (this.#scrollPending) {
            scheduleOnce('afterRender', this, this.scrollToAnchor);
        }
        // The chosen lane's plan (its locks and the driver's proposals) keeps up with the minute's refresh.
        if (this.view === 'lanes' && this.selectedId && !this.loadLanePlan.isRunning) {
            this.loadLanePlan.perform(this.selectedId);
        }
    }

    get today() {
        return format(new Date(this.now), 'yyyy-MM-dd');
    }

    /** The day shown, Y-m-d. */
    get day() {
        return this.date ?? this.today;
    }

    get isToday() {
        return this.day === this.today;
    }

    get emptyLabel() {
        return this.isToday
            ? this.intl.t('live-map-drawer.route-listing.empty')
            : this.intl.t('live-map-drawer.route-listing.empty-day', { day: format(new Date(`${this.day}T12:00:00`), 'EEE d MMM') });
    }

    /**
     * Show another day's routes (past or planned ahead): the chosen route and stop are let go,
     * the day loads at once and the lanes scroll to its first stop (to now, today). Another
     * day shows every route, as Active means little away from today.
     */
    @action setDay(day) {
        const next = day && day !== this.today ? day : null;
        if (next === this.date) return;
        this.date = next;
        this.selectedId = null;
        this.chosenStopId = null;
        this.lanePlan = null;
        this.removeRoute();
        this.routes = [];
        this.loaded = false;
        if (next) this.filter = 'all';
        this.#fitted = false;
        this.#scrollPending = true;
        this.poll.perform();
    }

    @action setGrid(element) {
        this.#grid = element;
        scheduleOnce('afterRender', this, this.scrollToAnchor);
    }

    /** Scroll the lanes to an hour before now (today) or before the day's first stop. */
    scrollToAnchor() {
        const grid = this.#grid;
        if (!grid?.isConnected || !this.loaded) return;
        this.#scrollPending = false;
        const axis = this.axis;
        let anchor = this.isToday ? this.now : null;
        if (anchor === null) {
            const times = this.laneRoutes.flatMap((route) => laneTimes(route, this.now, { live: this.isToday }).map((row) => row.plan ?? row.live)).filter(Number.isFinite);
            anchor = times.length ? Math.min(...times) : new Date(`${this.day}T07:00:00`).getTime() + HOUR_MS;
        }
        const track = grid.querySelector('.fleetops-lanes-axis');
        if (!track) return;
        const left = ((anchor - HOUR_MS - axis.start) / (axis.end - axis.start)) * track.offsetWidth;
        grid.scrollLeft = Math.max(0, left);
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

    /* -- Lanes (Q3): one lane per driver on an hour axis --------------------------- */

    @action setView(view) {
        this.view = view;
        try {
            window.localStorage?.setItem(VIEW_KEY, view);
        } catch {
            // Private mode: the choice lasts this visit.
        }
        if (view === 'lanes' && this.selectedId) {
            this.loadLanePlan.perform(this.selectedId);
        }
    }

    get viewOptions() {
        return ['list', 'lanes'].map((view) => ({
            view,
            label: this.intl.t(`live-map-drawer.route-listing.view.${view}`),
            checked: this.view === view,
            icon: view === 'list' ? 'list' : 'bars-staggered',
        }));
    }

    get laneRoutes() {
        return this.routes.filter((route) => matchesFilter(route, this.filter) && matchesQuery(route, this.query));
    }

    get axis() {
        return laneAxis(this.laneRoutes, this.now, this.day);
    }

    /** Where a time sits on the axis, 0 – 100. */
    pct(ms, axis = this.axis) {
        const { start, end } = axis;
        return Math.min(100, Math.max(0, ((ms - start) / (end - start)) * 100));
    }

    get hours() {
        const { start, hours } = this.axis;
        // The hour now is in falls under the now label, so it is left blank; midnight shows its day.
        const nowHour = this.showNow ? Math.floor(this.now / HOUR_MS) : null;
        return Array.from({ length: hours }, (_, index) => {
            const ms = start + index * HOUR_MS;
            const date = new Date(ms);
            const label = Math.floor(ms / HOUR_MS) === nowHour ? '' : date.getHours() === 0 ? format(date, 'EEE d') : hhmm(ms);
            return { label, isDay: date.getHours() === 0, style: htmlSafe(`left: ${(index / hours) * 100}%`) };
        });
    }

    get gridStyle() {
        return htmlSafe(`--fleetops-lane-hours: ${this.axis.hours}; --fleetops-lane-view-hours: ${MIN_AXIS_HOURS}; --fleetops-lane-now: ${this.pct(this.now) / 100};`);
    }

    /** Now is on the axis: the red line through the lanes. */
    get showNow() {
        const { start, end } = this.axis;
        return this.now >= start && this.now <= end;
    }

    get nowLabel() {
        return hhmm(this.now);
    }

    get canMove() {
        try {
            return this.abilities.can('fleet-ops update order');
        } catch {
            return false;
        }
    }

    /** The lanes: each route's chips at their live time; the chosen one with its plan above. */
    get lanes() {
        const now = this.now;
        const plan = this.lanePlan?.manifest?.id === this.selectedId ? this.lanePlan : null;
        const locks = new Map((plan?.stops ?? []).filter((stop) => stop.locked).map((stop) => [stop.id, stop.locked_by === 'driver' ? 'pinned' : 'locked']));
        const proposal = (plan?.proposals ?? []).find((entry) => ['sequence', 'pin'].includes(entry.change));
        const proposedIds = new Set();
        if (proposal) {
            const before = (proposal.detail?.before ?? []).map((entry) => entry.id);
            (proposal.detail?.after ?? []).forEach((entry, index) => {
                if (before[index] !== entry.id) proposedIds.add(entry.id);
            });
        }

        const axis = this.axis;
        const pct = (ms) => this.pct(ms, axis);
        return this.laneRoutes.map((route) => {
            const selected = route.id === this.selectedId;
            const color = colorForId(route.driver?.id ?? route.id);
            const times = laneTimes(route, now, { live: this.isToday });
            const late = lateMinutes(route.late_s);
            const lives = times.map((row) => row.live).filter(Number.isFinite);
            const first = lives.length ? Math.min(...lives) : null;
            const last = lives.length ? Math.max(...lives) : null;
            const nowPct = pct(now);
            const firstPct = first === null ? null : pct(first);
            const lastPct = last === null ? null : pct(last);
            const chips = times.map(({ stop, index, plan: planned, live }) => {
                const timing = stop.timing ?? 'upcoming';
                const open = !DONE_STATUSES.includes(stop.status) && stop.status !== 'arrived';
                const title = this.intl.t('live-map-drawer.route-listing.lanes.chip-title', {
                    number: index + 1,
                    name: stop.name ?? '',
                    timing: this.intl.t(`live-map-drawer.route-listing.timing.${timing}`),
                    plan: hhmm(planned) ?? '—',
                    live: hhmm(live) ?? '—',
                });
                return {
                    stop,
                    number: index + 1,
                    timing,
                    title,
                    chosen: selected && stop.id === this.chosenStopId,
                    lock: selected ? (locks.get(stop.id) ?? null) : null,
                    proposed: selected && proposedIds.has(stop.id),
                    movable: this.canMove && open && (stop.kind ?? 'order_point') === 'order_point',
                    livePct: pct(live),
                    planPct: Number.isFinite(planned) ? pct(planned) : null,
                    style: htmlSafe(`left: ${pct(live)}%`),
                    planStyle: Number.isFinite(planned) ? htmlSafe(`left: ${pct(planned)}%`) : null,
                    late: Number.isFinite(planned) && live - planned > 5 * 60000,
                };
            });
            const proposedChips = chips.filter((chip) => chip.proposed);
            const proposedFrom = proposedChips.length ? Math.min(...proposedChips.map((chip) => chip.livePct)) : null;
            const proposedTo = proposedChips.length ? Math.max(...proposedChips.map((chip) => chip.livePct)) : null;
            const plans = chips.map((chip) => chip.planPct).filter((value) => value !== null);
            const span = (from, to) => (from === null || to === null || to <= from ? null : htmlSafe(`left: ${from}%; width: ${to - from}%`));
            const carriedOver = route.carried_over && route.scheduled_date ? format(new Date(`${route.scheduled_date}T12:00:00`), 'd MMM') : null;

            return {
                route,
                id: route.id,
                selected,
                isDropTarget: this.drag && this.dropTarget === route.id && this.drag.manifestId !== route.id,
                driver: route.driver?.name ?? this.intl.t('live-map-drawer.route-listing.no-driver'),
                initials: initialsOf(route.driver?.name) || '—',
                chipStyle: htmlSafe(`--route: ${color}`),
                done: route.done ?? 0,
                total: route.total ?? 0,
                late,
                lateLabel: late
                    ? this.intl.t('live-map-drawer.route-listing.lanes.late', { minutes: late })
                    : route.state === 'completed'
                      ? this.intl.t('live-map-drawer.route-listing.state.completed')
                      : this.intl.t('live-map-drawer.route-listing.timing.on_time'),
                subtitle: [route.id, route.vehicle?.plate_number ?? route.vehicle?.name, `${route.done ?? 0}/${route.total ?? 0}`].filter(Boolean).join(' · '),
                pending: route.pending_proposals ?? 0,
                carriedOver,
                pastStyle: span(firstPct, Math.min(nowPct, lastPct ?? nowPct)),
                aheadStyle: span(Math.max(nowPct, firstPct ?? nowPct), lastPct),
                planLineStyle: plans.length > 1 ? span(Math.min(...plans), Math.max(...plans)) : null,
                proposalStyle: proposedFrom !== null ? htmlSafe(`left: calc(${proposedFrom}% - 15px); width: calc(${proposedTo - proposedFrom}% + 30px)`) : null,
                proposalLabelStyle: proposedFrom !== null ? htmlSafe(`left: calc(${proposedFrom}% - 6px)`) : null,
                chips,
                connectors: selected ? chips.filter((chip) => chip.planPct !== null).map((chip) => ({ x1: `${chip.planPct}%`, x2: `${chip.livePct}%`, late: chip.late })) : [],
                lineStyle: htmlSafe(`--route: ${color}`),
                summary: this.intl.t('live-map-drawer.route-listing.strip-label', {
                    done: route.done ?? 0,
                    total: route.total ?? 0,
                    delayed: (route.stops ?? []).filter((stop) => stop.timing === 'delayed').length,
                    missed: (route.stops ?? []).filter((stop) => stop.timing === 'not_visited').length,
                }),
            };
        });
    }

    get hiddenLaneCount() {
        return this.routes.length - this.laneRoutes.length;
    }

    get hiddenLaneSummary() {
        const hidden = this.routes.filter((route) => !this.laneRoutes.includes(route));
        const scheduled = hidden.filter((route) => route.state === 'scheduled').length;
        const completed = hidden.filter((route) => route.state === 'completed').length;
        return this.intl.t('live-map-drawer.route-listing.lanes.more', { count: hidden.length, scheduled, completed });
    }

    @action showAllLanes() {
        this.filter = 'all';
        this.query = '';
    }

    get selectedRoute() {
        return this.routes.find((route) => route.id === this.selectedId) ?? null;
    }

    /** The chosen lane: its route drawn on the map and its plan read (locks, proposals, orders). */
    @action chooseLane(lane) {
        this.chosenStopId = null;
        this.removeRing();
        this.declining = false;
        const result = this.selectRoute({ id: lane.id, route: lane.route });
        if (this.selectedId) {
            this.loadLanePlan.perform(this.selectedId);
        } else {
            this.lanePlan = null;
        }
        return result;
    }

    /** A click on a lane's track chooses it; the chosen lane stays chosen. */
    @action focusLane(lane) {
        if (lane.id !== this.selectedId) {
            return this.chooseLane(lane);
        }
    }

    @task({ restartable: true }) *loadLanePlan(id) {
        try {
            const plan = yield this.fetch.get(`fleet-ops/manifests/${id}/plan`);
            if (this.selectedId === id) {
                this.lanePlan = plan;
            }
        } catch (error) {
            debug('Could not load the lane plan: ' + error?.message);
        }
    }

    /** A stop on a lane: its route is chosen, the stop ringed on the map and flown to. */
    @action chooseStop(lane, chip, event) {
        event?.stopPropagation();
        if (this.selectedId !== lane.id) {
            this.chooseLane(lane);
        }
        this.chosenStopId = chip.stop.id;
        const { latitude, longitude } = chip.stop.location ?? {};
        if (Number.isFinite(latitude) && Number.isFinite(longitude)) {
            this.mapManager.flyTo(latitude, longitude, 16, { animate: true, duration: 0.8 });
            this.drawRing.perform(latitude, longitude);
        }
    }

    @task({ restartable: true }) *drawRing(latitude, longitude) {
        this.removeRing();
        const html = '<span class="fleetops-lane-ring" aria-hidden="true"></span>';
        const content = document.createElement('div');
        content.innerHTML = html;
        const L = typeof window !== 'undefined' ? window.L : null;
        this.#ring = `${ROUTE_OVERLAY}:ring`;
        yield this.mapManager.addMarker?.(this.#ring, latitude, longitude, {
            zIndexOffset: 3000,
            content: content.firstElementChild,
            icon: L?.divIcon ? L.divIcon({ html, className: 'fleetops-scope-stop-marker', iconSize: [40, 40], iconAnchor: [20, 20] }) : undefined,
        });
    }

    removeRing() {
        if (!this.#ring) return;
        try {
            this.mapManager.removeMarker?.(this.#ring);
        } catch (error) {
            debug('Could not clear the ring: ' + error?.message);
        }
        this.#ring = null;
    }

    /** The chosen stop, with what the plan knows of it (its order, window and lock). */
    get chosenStop() {
        const route = this.selectedRoute;
        const stop = (route?.stops ?? []).find((entry) => entry.id === this.chosenStopId);
        if (!stop) return null;
        const planStop = (this.lanePlan?.stops ?? []).find((entry) => entry.id === stop.id) ?? null;
        const times = laneTimes(route, this.now, { live: this.isToday }).find((row) => row.stop.id === stop.id);
        const late = times && Number.isFinite(times.plan) ? Math.round((times.live - times.plan) / 60000) : 0;
        const roleKey = stop.kind && stop.kind !== 'order_point' ? `manifest-panel.kind.${stop.kind}` : `manifest-panel.role.${stop.role ?? 'waypoint'}`;
        return {
            stop,
            planStop,
            number: (route.stops ?? []).indexOf(stop) + 1,
            timing: stop.timing ?? 'upcoming',
            role: this.intl.t(roleKey),
            order: planStop?.order ?? null,
            plan: hhmm(times?.plan),
            live: hhmm(times?.live),
            liveLabel: stop.status === 'completed' ? this.intl.t('live-map-drawer.route-listing.lanes.arrived') : this.intl.t('manifest-panel.canvas.eta'),
            late: late > 0 ? late : null,
            due: planStop?.window_end ? hhmm(msOf(planStop.window_end)) : null,
            locked: Boolean(planStop?.locked),
            canLock: Boolean(planStop) && !DONE_STATUSES.includes(stop.status),
        };
    }

    get proposal() {
        const plan = this.lanePlan?.manifest?.id === this.selectedId ? this.lanePlan : null;
        return plan?.proposals?.[0] ?? null;
    }

    get proposalAsked() {
        const created = msOf(this.proposal?.created_at);
        return created ? this.intl.t('live-map-drawer.route-listing.lanes.asked', { time: hhmm(created) }) : '';
    }

    @task *toggleLock() {
        const chosen = this.chosenStop;
        const plan = this.lanePlan;
        if (!chosen?.planStop || !plan) return;
        try {
            this.lanePlan = yield this.fetch.post(
                `fleet-ops/manifests/${plan.manifest.id}/stops/${chosen.stop.id}/lock`,
                { locked: !chosen.planStop.locked, revision: plan.manifest.revision },
                { rawError: true }
            );
        } catch (error) {
            this.refused(error);
            this.loadLanePlan.perform(plan.manifest.id);
        }
    }

    @task *approve() {
        const proposal = this.proposal;
        if (!proposal) return;
        try {
            this.lanePlan = yield this.fetch.post(`fleet-ops/manifest-proposals/${proposal.id}/approve`, {}, { rawError: true });
            this.notifications.success(this.intl.t('manifest-panel.proposals.approved'));
            yield this.load.perform();
        } catch (error) {
            this.refused(error);
        }
    }

    @action startDecline() {
        this.declining = true;
        this.declineReason = '';
    }

    @action cancelDecline() {
        this.declining = false;
    }

    @action setDeclineReason(event) {
        this.declineReason = event.target.value;
    }

    @task *decline() {
        const proposal = this.proposal;
        if (!proposal) return;
        try {
            const plan = yield this.fetch.post(`fleet-ops/manifest-proposals/${proposal.id}/decline`, { reason: this.declineReason || undefined }, { rawError: true });
            if (plan?.manifest) this.lanePlan = plan;
            this.declining = false;
            this.notifications.success(this.intl.t('manifest-panel.proposals.declined'));
            yield this.load.perform();
        } catch (error) {
            this.refused(error);
        }
    }

    refused(error) {
        const message = typeof error?.error === 'string' ? error.error : Array.isArray(error?.errors) ? error.errors[0] : error?.message;
        this.notifications.error(message ?? this.intl.t('manifest-panel.failed'));
    }

    @action openOrder() {
        const id = this.chosenStop?.order?.id;
        if (id) {
            return this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', id);
        }
    }

    @action openSelected() {
        if (this.selectedId) {
            return this.hostRouter.transitionTo('console.fleet-ops.operations.routes.index', { queryParams: { manifest: this.selectedId } });
        }
    }

    /* -- Managing the day (O6): move an order to another driver's lane --------------- */

    @action dragStart(lane, chip, event) {
        if (!chip.movable) {
            event.preventDefault();
            return;
        }
        event.stopPropagation();
        try {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', chip.stop.id);
        } catch {
            // Some browsers refuse data on synthetic drags.
        }
        this.drag = { manifestId: lane.id, stopId: chip.stop.id, number: chip.number, name: chip.stop.name, order: null };
        this.fits = null;
        this.fitSource = null;
        this.prepareMove.perform(lane.id, chip.stop.id);
    }

    /** The dragged stop's order (from its route's plan) and where it would fit on every other route (best fit). */
    @task({ restartable: true }) *prepareMove(manifestId, stopId) {
        let plan = this.lanePlan?.manifest?.id === manifestId ? this.lanePlan : null;
        if (!plan) {
            plan = yield this.fetch.get(`fleet-ops/manifests/${manifestId}/plan`);
        }
        const order = (plan?.stops ?? []).find((stop) => stop.id === stopId)?.order ?? null;
        if (!order?.id || !this.drag || this.drag.stopId !== stopId) return null;
        this.drag = { ...this.drag, order };
        try {
            const response = yield this.fetch.get('fleet-ops/manifests/best-fit', { order: order.id });
            this.fits = Array.isArray(response?.candidates) ? response.candidates : [];
            this.fitSource = response?.source && typeof response.source === 'object' ? response.source : null;
        } catch (error) {
            debug('Could not price the move: ' + error?.message);
            this.fits = [];
            this.fitSource = null;
        }
        return order;
    }

    @action dragOver(lane, event) {
        if (!this.drag || this.drag.manifestId === lane.id) return;
        event.preventDefault();
        if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
        if (this.dropTarget !== lane.id) {
            this.dropTarget = lane.id;
        }
    }

    @action dragLeave(lane, event) {
        if (this.dropTarget === lane.id && !event.currentTarget.contains(event.relatedTarget)) {
            this.dropTarget = null;
        }
    }

    @action dragEnd() {
        if (!this.moveOrder.isRunning) {
            this.drag = null;
            this.dropTarget = null;
        }
    }

    /** What a drop on the lane under the pointer would do, as best fit prices it. */
    get impact() {
        const drag = this.drag;
        const target = this.dropTarget && this.routes.find((route) => route.id === this.dropTarget);
        if (!drag || !target) return null;
        const driver = target.driver?.name ?? this.intl.t('live-map-drawer.route-listing.no-driver');
        const title = this.intl.t('live-map-drawer.route-listing.lanes.move-title', { order: drag.order?.tracking_number ?? drag.order?.id ?? drag.name ?? '', name: driver });
        if (this.fits === null) {
            return { title, detail: this.intl.t('live-map-drawer.route-listing.lanes.pricing') };
        }
        const fit = this.fits.find((candidate) => candidate.manifest_id === target.id);
        return {
            title,
            detail: fit ? this.fitDetail(fit, target) : this.intl.t('live-map-drawer.route-listing.lanes.no-price'),
            saving: this.sourceSaving(this.fitSource),
            late: fit?.added_late_s > 0,
        };
    }

    /** What the order's current route saves without it: "Siti −24 min · −6.0 km". */
    sourceSaving(source) {
        if (!source) return null;
        const minutes = Math.round(Number(source.minutes_saved ?? Number(source.saved_duration_s ?? 0) / 60));
        const km = Number(source.km_saved ?? Number(source.saved_distance_m ?? 0) / 1000);
        if (!minutes && !km) return null;
        const route = this.routes.find((candidate) => candidate.id === source.manifest_id);
        const name = route?.driver?.name ?? this.intl.t('live-map-drawer.route-listing.no-driver');
        return this.intl.t('live-map-drawer.route-listing.lanes.source-saves', { name, minutes: Math.abs(minutes), km: Math.abs(km).toFixed(1) });
    }

    /** "+16 min · +6.8 km · ends 15:26" */
    fitDetail(fit, route) {
        const finish = msOf(route?.finish_at);
        const ends = finish ? hhmm(finish + (Number(route?.late_s ?? 0) + Number(fit.added_duration_s ?? 0)) * 1000) : null;
        const parts = [
            this.intl.t('live-map-drawer.route-listing.lanes.added-min', { minutes: Math.round(Number(fit.added_duration_s ?? 0) / 60) }),
            this.intl.t('live-map-drawer.route-listing.lanes.added-km', { km: Number(fit.extra_km ?? 0).toFixed(1) }),
        ];
        if (ends) parts.push(this.intl.t('live-map-drawer.route-listing.lanes.ends', { time: ends }));
        if (fit.added_late_s > 0) parts.push(this.intl.t('live-map-drawer.route-listing.lanes.makes-late', { minutes: Math.round(fit.added_late_s / 60) }));
        return parts.join(' · ');
    }

    @action drop(lane, event) {
        event.preventDefault();
        const drag = this.drag;
        this.dropTarget = null;
        if (!drag || drag.manifestId === lane.id) {
            this.drag = null;
            return;
        }
        this.moveOrder.perform(drag, lane);
    }

    /** The order's stops still to do move to the lane's route, where best fit puts them (manifests/{id}/orders). */
    @task *moveOrder(drag, lane) {
        try {
            let order = drag.order;
            if (!order && this.prepareMove.last) {
                order = yield this.prepareMove.last;
            }
            if (!order?.id) {
                this.notifications.warning(this.intl.t('live-map-drawer.route-listing.lanes.no-order'));
                return;
            }
            const fit = (this.fits ?? []).find((candidate) => candidate.manifest_id === lane.id);
            const body = { order: order.id };
            if (fit && Number.isInteger(fit.position)) body.position = fit.position;
            yield this.fetch.post(`fleet-ops/manifests/${lane.id}/orders`, body, { rawError: true });
            this.notifications.success(this.intl.t('live-map-drawer.route-listing.lanes.moved', { order: order.tracking_number ?? order.id, name: lane.driver }));
            yield this.load.perform();
            if (this.selectedId) this.loadLanePlan.perform(this.selectedId);
        } catch (error) {
            this.refused(error);
        } finally {
            this.drag = null;
            this.fits = null;
            this.fitSource = null;
        }
    }

    /* -- Managing the day (O6): a late order, where it fits best ----------------------- */

    @action toggleLate() {
        this.lateOpen = !this.lateOpen;
        this.lateOrder = null;
        this.lateFits = null;
        this.lateChoice = null;
    }

    @action chooseLateOrder(order) {
        this.lateOrder = order;
        this.lateFits = null;
        this.lateChoice = null;
        if (order) this.findFits.perform(order);
    }

    @task({ restartable: true }) *findFits(order) {
        try {
            const response = yield this.fetch.get('fleet-ops/manifests/best-fit', { order: order.public_id ?? order.id }, { rawError: true });
            this.lateFits = Array.isArray(response?.candidates) ? response.candidates : [];
            this.lateChoice = this.lateFits[0]?.manifest_id ?? null;
        } catch (error) {
            this.lateFits = [];
            this.refused(error);
        }
    }

    get lateCandidates() {
        return (this.lateFits ?? []).slice(0, 3).map((fit) => {
            const route = this.routes.find((entry) => entry.id === fit.manifest_id);
            const after = (route?.stops ?? []).find((stop) => stop.id === fit.after_stop_id);
            const where = after ? this.intl.t('live-map-drawer.route-listing.lanes.after', { name: after.name ?? '' }) : this.intl.t('live-map-drawer.route-listing.lanes.first');
            return {
                fit,
                id: fit.manifest_id,
                name: fit.driver_name ?? this.intl.t('live-map-drawer.route-listing.no-driver'),
                where,
                detail: this.fitDetail(fit, route),
                chipStyle: htmlSafe(`--route: ${colorForId(fit.driver_id ?? fit.manifest_id)}`),
                checked: this.lateChoice === fit.manifest_id,
            };
        });
    }

    get lateChoiceName() {
        const fit = (this.lateFits ?? []).find((candidate) => candidate.manifest_id === this.lateChoice);
        return fit ? (fit.driver_name ?? this.intl.t('live-map-drawer.route-listing.no-driver')).split(' ')[0] : null;
    }

    @action setLateChoice(id) {
        this.lateChoice = id;
    }

    @task *insertLate() {
        const order = this.lateOrder;
        const fit = (this.lateFits ?? []).find((candidate) => candidate.manifest_id === this.lateChoice);
        if (!order || !fit) return;
        try {
            yield this.fetch.post(`fleet-ops/manifests/${fit.manifest_id}/orders`, { order: order.public_id ?? order.id, position: fit.position }, { rawError: true });
            this.notifications.success(this.intl.t('live-map-drawer.route-listing.lanes.inserted', { name: fit.driver_name ?? '' }));
            this.lateOpen = false;
            this.lateOrder = null;
            this.lateFits = null;
            yield this.load.perform();
        } catch (error) {
            this.refused(error);
        }
    }

    @action setQuery(event) {
        this.query = event.target.value;
    }

    /** Focus a route on the map (the others fade) and fit it into view; choosing it again shows them all. */
    @action selectRoute(row) {
        this.selectedId = this.selectedId === row.id ? null : row.id;
        const route = this.selectedId ? row.route : null;
        this.fitRoutes(route ? [route] : this.routes, route ? 16 : 14);
        return this.drawRoutes.perform();
    }

    /** Fit routes into the map above the Scope sheet, closely (between whole zoom steps). */
    fitRoutes(routes, maxZoom) {
        const points = routes.flatMap((route) => (route.stops ?? []).map((stop) => stop.location).filter(Boolean));
        if (routes.length === 1 && routes[0].driver?.location) points.push(routes[0].driver.location);
        const bounds = boundsOf(points);
        if (!bounds) return;
        const sheet = document.querySelector('.next-drawer-panel')?.getBoundingClientRect();
        const bottom = sheet && sheet.height ? Math.max(48, window.innerHeight - sheet.top + 64) : 48;
        try {
            this.mapManager.fitBounds(bounds, { paddingTopLeft: [96, 96], paddingBottomRight: [72, bottom], maxZoom, animate: true, fractionalZoom: true });
        } catch (error) {
            debug('Could not fit the routes: ' + error?.message);
        }
    }

    /** Each route's road line, fetched once per revision (the minute's refresh leaves them out). */
    *loadGeometry() {
        const missing = this.routes.filter((route) => (route.stops ?? []).length >= 2 && !this.#geometry.has(`${route.id}:${route.revision}`));
        if (!missing.length) return;
        try {
            const response = yield this.fetch.get('fleet-ops/manifests/day', { geometry: 1, date: this.day });
            for (const route of response?.manifests ?? []) {
                this.#geometry.set(`${route.id}:${route.revision}`, route.route?.polyline ?? null);
            }
        } catch (error) {
            debug('Could not load the route lines: ' + error?.message);
        }
        for (const route of missing) {
            if (!this.#geometry.has(`${route.id}:${route.revision}`)) this.#geometry.set(`${route.id}:${route.revision}`, null);
        }
    }

    /**
     * The day's routes on the live map while the tab is open, each in its colour (as on the Routes
     * page): a bold line over a white casing and numbered stops; with one chosen, the others fade to
     * thin lines and dots and its driver shows live, dashed to their next stop.
     */
    @task({ restartable: true }) *drawRoutes() {
        yield* this.loadGeometry();
        if (this.isDestroying || this.isDestroyed) return;

        this.clearRoute();
        const map = this.mapManager;
        const L = typeof window !== 'undefined' ? window.L : null;
        // The first time the tab draws, the day's routes come into view.
        if (!this.#fitted && this.routes.length && !this.selectedId && !this.isOrderOpen) {
            this.#fitted = true;
            this.fitRoutes(this.routes, 14);
        }
        const chosen = this.routes.find((route) => route.id === this.selectedId) ?? null;
        const others = this.isOrderOpen ? [] : this.routes.filter((route) => route !== chosen);
        const ordered = chosen ? [...others, chosen] : others;
        const roundJoins = { lineCap: 'round', lineJoin: 'round' };

        for (const route of ordered) {
            const selected = route === chosen;
            const faded = Boolean(chosen) && !selected;
            const color = colorForId(route.driver?.id ?? route.id);
            const name = route.driver?.name ?? route.id;
            const pick = () => this.selectedId !== route.id && this.selectRoute({ id: route.id, route });
            const { line, road } = routeLine(this.#geometry.get(`${route.id}:${route.revision}`), route.stops);
            const card = routeLineCard(this.intl, { name, color, total: route.total, done: route.done, onClick: selected ? null : pick });

            if (line.length > 1) {
                if (!faded) {
                    this.#add('overlay', `${route.id}:casing`, (id) =>
                        map.addPolyline?.(id, line, {
                            color: '#FFFFFF',
                            weight: selected ? 11 : 8,
                            opacity: 0.9,
                            zIndex: selected ? 410 : 300,
                            card,
                            leafletOptions: roundJoins,
                        })
                    );
                }
                this.#add('overlay', `${route.id}:line`, (id) =>
                    map.addPolyline?.(id, line, {
                        color,
                        weight: selected ? 6 : faded ? 3 : 4.5,
                        opacity: faded ? 0.35 : 1,
                        zIndex: selected ? 411 : faded ? 200 : 301,
                        dashed: !road,
                        card,
                        leafletOptions: { ...roundJoins, dashArray: road ? null : '8 8' },
                    })
                );
            }

            for (const [index, stop] of (route.stops ?? []).entries()) {
                const { latitude, longitude } = stop.location ?? {};
                if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) continue;
                const size = selected ? 30 : faded ? 10 : 24;
                const fill = color;
                const html = faded ? `<span class="fleetops-routes-dot is-faded" style="--route:${color};width:${size}px;height:${size}px"></span>` : stopMarkerHtml(index + 1, fill, size);
                const content = document.createElement('div');
                content.innerHTML = html;
                yield this.#add('marker', `${route.id}:stop:${index}`, (id) =>
                    map.addMarker?.(id, latitude, longitude, {
                        zIndexOffset: selected ? 1000 + index : faded ? 0 : 500,
                        content: content.firstElementChild,
                        ...(faded
                            ? {
                                  iconUrl: `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(
                                      `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}"><circle cx="${size / 2}" cy="${size / 2}" r="${size / 2 - 1.5}" fill="${color}" stroke="#fff" stroke-width="2" opacity="0.5"/></svg>`
                                  )}`,
                                  iconSize: [size, size],
                              }
                            : { waypointLabel: String(index + 1), waypointColor: fill }),
                        icon: L?.divIcon ? L.divIcon({ html, className: 'fleetops-scope-stop-marker', iconSize: [size, size], iconAnchor: [size / 2, size / 2] }) : undefined,
                        card: routeStopCard(this.intl, stop, {
                            number: index + 1,
                            route,
                            onClick: selected ? null : pick,
                            openOrder: ({ id }) => this.hostRouter.transitionTo('console.fleet-ops.operations.orders.index.details', id),
                        }),
                    })
                );
            }
        }

        // The chosen route's driver, live.
        if (chosen?.driver) {
            this.#driver ??= new RouteDriver({ mapManager: map, socket: this.socket, prefix: ROUTE_OVERLAY, intl: this.intl });
            this.#driver.show({ driver: chosen.driver, color: colorForId(chosen.driver.id ?? chosen.id), next: nextStop(chosen) });
        } else {
            this.#driver?.clear();
        }
    }

    #add(kind, suffix, draw) {
        const id = `${ROUTE_OVERLAY}:${suffix}`;
        this.#drawn.push({ kind, id });
        return draw(id);
    }

    /** Stop drawing and take the routes (and the driver) off the map. */
    removeRoute() {
        this.drawRoutes.cancelAll();
        this.drawRing.cancelAll();
        this.removeRing();
        this.clearRoute();
        this.#driver?.clear();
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
        if (this.selectedId !== row.id) {
            this.selectedId = row.id;
            this.drawRoutes.perform();
        }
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
