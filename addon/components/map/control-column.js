import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { debug } from '@ember/debug';
import { task } from 'ember-concurrency';

/** The keys that toggle the column's panels; Shift+L is Layers, L alone Scope. */
export const PANEL_KEYS = { o: 'orders', l: 'scope', L: 'layers' };

/**
 * The panel a key press toggles, or null: none while typing in a field or with a
 * modifier other than Shift held.
 *
 * @param {KeyboardEvent} event
 * @returns {String|null}
 */
export function panelForKey(event) {
    if (!event || event.metaKey || event.ctrlKey || event.altKey || event.defaultPrevented) {
        return null;
    }

    const target = event.target;
    if (target?.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target?.tagName)) {
        return null;
    }

    const key = event.shiftKey ? String(event.key).toUpperCase() : String(event.key).toLowerCase();
    return PANEL_KEYS[key] ?? null;
}

/**
 * The bounds of every driver and vehicle the map knows a position for, as
 * [[south, west], [north, east]], or null with none.
 *
 * @param {Array<Object>} records
 * @returns {Array|null}
 */
export function boundsOf(records = []) {
    let south = Infinity;
    let west = Infinity;
    let north = -Infinity;
    let east = -Infinity;

    for (const record of records) {
        const coordinates = record?.location?.coordinates;
        const lng = Array.isArray(coordinates) ? coordinates[0] : record?.longitude;
        const lat = Array.isArray(coordinates) ? coordinates[1] : record?.latitude;
        // 0,0 is where a record without a position lands; leave it out.
        if (!Number.isFinite(lat) || !Number.isFinite(lng) || (lat === 0 && lng === 0)) {
            continue;
        }
        south = Math.min(south, lat);
        north = Math.max(north, lat);
        west = Math.min(west, lng);
        east = Math.max(east, lng);
    }

    return Number.isFinite(south)
        ? [
              [south, west],
              [north, east],
          ]
        : null;
}

/**
 * `Map::ControlColumn` — the live map's controls on the canvas (Q1, Q2).
 *
 * One vertical column, bottom right above the taskbar: Active orders (with the live
 * count), Scope and Layers, then fit all and zoom. Each of the first three toggles
 * its panel and stays pressed while it is open; O, L and Shift+L do the same.
 * Active orders and Layers open beside the column, Scope as the bottom sheet.
 * It replaces the legacy left toolbar on the canvas; the classic layout keeps that.
 */
export default class MapControlColumnComponent extends Component {
    @service mapManager;
    @service mapDrawer;
    @service orderListOverlay;
    @service fetch;
    @service intl;

    @tracked isLayersOpen = false;
    @tracked activeOrderCount = 0;

    constructor() {
        super(...arguments);
        this.loadActiveOrderCount.perform();
        document.addEventListener('keydown', this.onKeydown);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        document.removeEventListener('keydown', this.onKeydown);
    }

    get isOrdersOpen() {
        return Boolean(this.orderListOverlay.isOpen);
    }

    get isScopeOpen() {
        return this.mapDrawer.isMinimized === false;
    }

    /** The overlay's own count once it has loaded, else the metric. */
    get orderCount() {
        if (this.orderListOverlay.isOpen && this.orderListOverlay.loaded) {
            return this.orderListOverlay.activeOrdersCount;
        }
        return this.activeOrderCount;
    }

    @task *loadActiveOrderCount() {
        try {
            const metrics = yield this.fetch.get('fleet-ops/metrics', { discover: ['active_live_orders'] });
            this.activeOrderCount = Number(metrics?.active_live_orders ?? 0);
        } catch (error) {
            debug('Could not load the active order count: ' + error?.message);
        }
    }

    @action toggleOrders() {
        this.orderListOverlay.toggle();
    }

    @action toggleScope() {
        if (this.mapDrawer.drawer) {
            this.mapDrawer.toggle();
        }
    }

    @action toggleLayers() {
        this.isLayersOpen = !this.isLayersOpen;
    }

    @action closeLayers() {
        this.isLayersOpen = false;
    }

    @action zoomIn() {
        return this.mapManager.zoomIn?.();
    }

    @action zoomOut() {
        return this.mapManager.zoomOut?.();
    }

    /** Fit every driver and vehicle with a position into view. */
    @action fitAll() {
        const livemap = this.mapManager.livemap ?? {};
        const bounds = boundsOf([...Array.from(livemap.drivers ?? []), ...Array.from(livemap.vehicles ?? [])]);
        if (bounds) {
            return this.mapManager.fitBounds(bounds, { padding: [48, 48], maxZoom: 15, animate: true });
        }
    }

    onKeydown = (event) => {
        if (event.key === 'Escape' && this.isLayersOpen) {
            this.isLayersOpen = false;
            return;
        }

        const panel = panelForKey(event);
        if (!panel) {
            return;
        }

        event.preventDefault();
        if (panel === 'orders') {
            this.toggleOrders();
        } else if (panel === 'scope') {
            this.toggleScope();
        } else {
            this.toggleLayers();
        }
    };
}
