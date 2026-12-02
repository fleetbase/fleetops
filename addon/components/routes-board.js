import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { debug } from '@ember/debug';
import { scheduleOnce } from '@ember/runloop';
import { task, timeout } from 'ember-concurrency';
import { colorForId, darkenColor, waypointIconHtml } from '../utils/route-colors';
import { decodePolyline } from '../utils/tracking-live-source';

/** Coalesce a burst of `manifest.changed` (an optimise, a drag) into one reload. */
const LIVE_DEBOUNCE_MS = 700;
/** How long a row stays green ("Just changed") and the live toast stays up. */
const FLASH_MS = 6000;
const TOAST_MS = 10000;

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

    @tracked manifests = [];
    @tracked pendingProposals = 0;
    @tracked loaded = false;
    @tracked liveTick = 0;
    @tracked live = false;
    @tracked justChanged = [];
    @tracked toast = null;

    layerGroup = null;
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

    @task({ restartable: true }) *load() {
        try {
            const response = yield this.fetch.get('fleet-ops/manifests/day', { date: this.date });
            this.manifests = response?.manifests ?? [];
            this.pendingProposals = response?.pending_proposals ?? 0;
        } catch (error) {
            this.notifications.serverError(error);
        }
        this.loaded = true;
        this.draw();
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
                main.bindTooltip(row.driver?.name ?? row.id, { sticky: true });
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
                marker.bindTooltip(`${row.driver?.name ?? row.id} · ${waypoint.sequence}. ${(waypoint.name ?? '').trim()}`);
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
