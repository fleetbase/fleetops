import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { debug } from '@ember/debug';
import { task, timeout } from 'ember-concurrency';
import { colorForId, darkenColor } from '../utils/route-colors';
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
    drawnFor = null;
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

    @action didChangeSelection() {
        this.draw();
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

    /** The map the routes are drawn on: a Leaflet map (the Google adapter is not drawn on). */
    get map() {
        const map = this.args.map;
        return map && typeof map.addLayer === 'function' && typeof map.fitBounds === 'function' ? map : null;
    }

    clearLayers() {
        try {
            if (this.layerGroup && this.map) {
                this.map.removeLayer(this.layerGroup);
            }
        } catch (error) {
            debug(`[routes-board] clear layers: ${error.message}`);
        }
        this.layerGroup = null;
    }

    draw() {
        const L = this.leaflet;
        const map = this.map;
        if (!L || !map) return;

        this.clearLayers();
        const group = L.layerGroup();
        const selectedId = this.args.manifestId;
        const bounds = [];

        for (const row of this.rows) {
            const dimmed = selectedId && row.id !== selectedId;
            const color = row.color;
            const stops = (row.stops ?? []).filter((stop) => stop.location);
            let line = row.route?.polyline ? decodePolyline(row.route.polyline) : [];
            const roadLine = line.length > 1;
            if (!roadLine) {
                line = stops.map((stop) => [stop.location.latitude, stop.location.longitude]);
            }

            if (line.length > 1) {
                L.polyline(line, { color: darkenColor(color, 36), weight: dimmed ? 4 : 8, opacity: dimmed ? 0.15 : 0.7, lineCap: 'round', lineJoin: 'round' }).addTo(group);
                const main = L.polyline(line, {
                    color,
                    weight: dimmed ? 2 : 4,
                    opacity: dimmed ? 0.35 : 1,
                    dashArray: roadLine ? null : '6 8',
                    lineCap: 'round',
                    lineJoin: 'round',
                }).addTo(group);
                main.on('click', () => this.select(row));
                if (!dimmed) bounds.push(...line);
            }

            for (const stop of stops) {
                const done = stop.status === 'completed' || stop.status === 'skipped';
                const size = dimmed ? 16 : 22;
                const html = `<div style="width:${size}px;height:${size}px;border-radius:50%;background:${done ? '#9CA3AF' : color};border:2px solid #fff;display:flex;align-items:center;justify-content:center;color:#fff;font:700 ${dimmed ? 9 : 11}px ui-sans-serif,system-ui,sans-serif;box-shadow:0 1px 4px rgba(0,0,0,.4);opacity:${dimmed ? 0.5 : 1}">${stop.sequence}</div>`;
                const marker = L.marker([stop.location.latitude, stop.location.longitude], {
                    icon: L.divIcon({ html, className: 'routes-board-stop-marker', iconSize: [size, size], iconAnchor: [size / 2, size / 2] }),
                    zIndexOffset: dimmed ? 0 : 500,
                }).addTo(group);
                marker.bindTooltip(`${row.driver?.name ?? row.id} · ${stop.sequence}. ${stop.name ?? ''}`);
                marker.on('click', () => this.select(row));
            }
        }

        group.addTo(map);
        this.layerGroup = group;

        // Fit once per day and per chosen route, not on every live reload.
        const key = `${this.date}|${selectedId ?? ''}`;
        if (bounds.length && this.drawnFor !== key) {
            this.drawnFor = key;
            try {
                map.fitBounds(L.latLngBounds(bounds), { padding: [60, 60], maxZoom: 15 });
            } catch (error) {
                debug(`[routes-board] fit bounds: ${error.message}`);
            }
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
