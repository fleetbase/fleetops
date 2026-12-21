import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { debug } from '@ember/debug';
import { task } from 'ember-concurrency';

/** The keys that toggle the column's panels; Shift+L is Layers, L alone Scope. */
/** Where Escape belongs to what is open there, not to Layers. */
const ESCAPE_OWNERS = '[role="menu"], [role="dialog"], .modal';

/** Escape closes Layers, unless it comes from a menu or dialog over it (a row's ⋯, Edit details), which closes first. */
export function escapeClosesLayers(event) {
    return event?.key === 'Escape' && !event.target?.closest?.(ESCAPE_OWNERS);
}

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

/** A host's own right-hand sheets, and the sheets those opened inside themselves. */
const SHEETS = ':scope > .fb-sheet.is-right, :scope > .fb-sheet .fb-sheet.is-right';

/**
 * How far in from the right edge of `container` its open right-hand sheets reach: the
 * distance from its right edge to the leftmost sheet's left edge, or 0 with none open.
 * The map's floating panels (this column, Active orders, Scope) sit that much further in,
 * beside the sheet instead of over it.
 *
 * Sheets opened from the map itself (a new service area or zone) open in the window body,
 * beside the container: pass it as a host as well. A sheet opened from inside one of those
 * (an account form over the new order) counts too; one nested in anything else does not.
 *
 * @param {HTMLElement} container The view section container the sheets open in
 * @param {HTMLElement[]} [hosts] Every element whose sheets count (default: the container)
 * @returns {Number}
 */
export function sheetInset(container, hosts = [container]) {
    if (!container?.getBoundingClientRect) {
        return 0;
    }

    const right = container.getBoundingClientRect().right;
    let inset = 0;
    for (const host of hosts) {
        for (const sheet of host?.querySelectorAll?.(SHEETS) ?? []) {
            if (sheet.classList.contains('is-hidden') || !sheet.offsetWidth) {
                continue;
            }
            inset = Math.max(inset, right - sheet.getBoundingClientRect().left);
        }
    }
    return Math.max(0, Math.round(inset));
}

/** The widest gap between the map and the screen's right edge the auto-hide strip spans. */
export const EDGE_GAP = 24;

/**
 * Where the auto-hide strip goes when the map stops just short of the screen's right edge
 * (the canvas keeps a gutter round its windows): from 24px inside the column out to the
 * screen edge, so pushing the pointer into the corner finds it. Null while the map ends
 * at the edge, well inside the screen, or behind a sheet; the strip then stays inside the map.
 *
 * @param {DOMRect} controls The column's box
 * @param {DOMRect} chrome The map's box
 * @param {Number} viewportWidth
 * @param {Number} viewportHeight
 * @param {Number} inset What sheetInset measured
 * @returns {{top: Number, bottom: Number, width: Number, gap: Number}|null}
 */
export function edgeStrip(controls, chrome, viewportWidth, viewportHeight, inset = 0) {
    const gap = viewportWidth - chrome.right;
    if (inset > 0 || gap <= 0 || gap > EDGE_GAP) {
        return null;
    }
    return {
        top: Math.round(controls.top - 16),
        bottom: Math.round(viewportHeight - controls.bottom - 12),
        width: Math.round(viewportWidth - controls.right + 24),
        gap: Math.round(gap),
    };
}

/**
 * `Map::ControlColumn` — the live map's controls on the canvas (Q1, Q2).
 *
 * One vertical column, bottom right above the taskbar: Active orders (with the live
 * count), Scope and Layers, then fit all and zoom. Each of the first three toggles
 * its panel and stays pressed while it is open; O, L and Shift+L do the same.
 * Active orders and Layers open beside the column, Scope as the bottom sheet.
 * It replaces the legacy left toolbar on the canvas; the classic layout keeps that.
 *
 * While a sheet (a new order, an order) is open on the right, the column and its panels
 * move in beside it (`--fleetops-sheet-inset` on the map chrome). With auto-hide on
 * (Layers › Map controls) the column waits off the map's edge until the pointer reaches
 * the bottom right corner, and stays while a panel of its is open.
 */
export default class MapControlColumnComponent extends Component {
    @service mapManager;
    @service mapDrawer;
    @service orderListOverlay;
    @service fetch;
    @service intl;
    @service mapLayers;

    @tracked isLayersOpen = false;
    @tracked activeOrderCount = 0;

    #container = null;
    /** The window body: sheets opened from the map itself (a new service area or zone) land here, beside the container. */
    #windowBody = null;
    #chrome = null;
    #controls = null;
    #frame = null;
    #childObserver = null;
    #sheetObserver = null;
    #resizeObserver = null;

    constructor() {
        super(...arguments);
        this.loadActiveOrderCount.perform();
        // Capture: Escape closes Layers before anything else open (a sheet) hears it.
        document.addEventListener('keydown', this.onKeydown, true);
    }

    willDestroy() {
        super.willDestroy(...arguments);
        document.removeEventListener('keydown', this.onKeydown, true);
        this.unwatchSheets();
    }

    get isAutohide() {
        return Boolean(this.mapLayers.autohideControls);
    }

    /** Hidden or not, the column shows while a panel it opened beside it is open. */
    get isRevealed() {
        return this.isLayersOpen || this.isOrdersOpen;
    }

    /**
     * Watch the sheets that open over this map: one observer for sheets coming and going
     * (at any depth: a sheet opens another inside itself), and per sheet its class and size. A frame later the
     * inset is measured once, however many changes came in between.
     */
    @action watchSheets(element) {
        this.#controls = element;
        this.#container = element.closest('.next-view-section-container');
        this.#windowBody = element.closest('.fb-window-body');
        this.#chrome = element.closest('.fleetops-canvas-map-chrome') ?? element.parentElement;
        if (!this.#container || typeof MutationObserver === 'undefined') {
            return;
        }

        // The map resizing (a split, the screen) moves the auto-hide strip's edge.
        window.addEventListener('resize', this.scheduleInset);

        this.#sheetObserver = new MutationObserver(this.scheduleInset);
        this.#resizeObserver = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(this.scheduleInset);
        this.#childObserver = new MutationObserver(this.onChildren);
        this.#childObserver.observe(this.#container, { childList: true, subtree: true });
        if (this.#windowBody && !this.#windowBody.contains(this.#container)) {
            this.#childObserver.observe(this.#windowBody, { childList: true, subtree: true });
        } else if (this.#windowBody) {
            this.#childObserver.observe(this.#windowBody, { childList: true });
        }
        // A sheet slides in: measure again once it has arrived.
        for (const host of this.sheetHosts) {
            host.addEventListener('transitionend', this.onSheetMotion);
            host.addEventListener('animationend', this.onSheetMotion);
        }
        this.observeSheets();
    }

    unwatchSheets() {
        this.#childObserver?.disconnect();
        this.#sheetObserver?.disconnect();
        this.#resizeObserver?.disconnect();
        for (const host of this.sheetHosts) {
            host.removeEventListener('transitionend', this.onSheetMotion);
            host.removeEventListener('animationend', this.onSheetMotion);
        }
        window.removeEventListener('resize', this.scheduleInset);
        if (this.#frame) {
            cancelAnimationFrame(this.#frame);
        }
        this.#chrome?.style.removeProperty('--fleetops-sheet-inset');
        this.#chrome?.style.removeProperty('--fleetops-map-controls-height');
        this.#controls?.removeAttribute('data-edge-strip');
        this.#container = this.#windowBody = this.#chrome = this.#controls = this.#frame = null;
    }

    /** Only a sheet coming or going matters; everything else a page redraws is left alone. */
    onChildren = (records) => {
        const hasSheet = (node) => node.nodeType === 1 && (node.classList.contains('fb-sheet') || Boolean(node.querySelector('.fb-sheet')));
        if (records.some((record) => [...record.addedNodes, ...record.removedNodes].some(hasSheet))) {
            this.observeSheets();
        }
    };

    observeSheets = () => {
        this.#sheetObserver.disconnect();
        this.#resizeObserver?.disconnect();
        for (const sheet of new Set(this.sheetHosts.flatMap((host) => [...host.querySelectorAll(SHEETS)]))) {
            this.#sheetObserver.observe(sheet, { attributes: true, attributeFilter: ['class', 'style'] });
            this.#resizeObserver?.observe(sheet);
        }
        if (this.#chrome) {
            this.#resizeObserver?.observe(this.#chrome);
        }
        this.scheduleInset();
    };

    get sheetHosts() {
        return [this.#container, this.#windowBody].filter(Boolean);
    }

    onSheetMotion = (event) => {
        if (event.target?.classList?.contains('fb-sheet')) {
            this.scheduleInset();
        }
    };

    scheduleInset = () => {
        if (this.#frame || !this.#container) {
            return;
        }
        this.#frame = requestAnimationFrame(() => {
            this.#frame = null;
            if (this.#chrome && this.#container) {
                const inset = sheetInset(this.#container, this.sheetHosts);
                this.#chrome.style.setProperty('--fleetops-sheet-inset', `${inset}px`);
                // Active orders open above the column, on the same edge: they stop short of it.
                const column = this.#controls?.querySelector('.fleetops-map-controls-column');
                this.#chrome.style.setProperty('--fleetops-map-controls-height', `${column?.offsetHeight ?? 0}px`);
                this.placeEdgeStrip(inset);
            }
        });
    };

    /** Let the auto-hide strip out to the screen's edge when the map stops just short of it. */
    placeEdgeStrip(inset) {
        const controls = this.#controls;
        if (!controls) {
            return;
        }
        const root = document.documentElement;
        const strip = edgeStrip(controls.getBoundingClientRect(), this.#chrome.getBoundingClientRect(), root.clientWidth, root.clientHeight, inset);
        controls.toggleAttribute('data-edge-strip', Boolean(strip));
        if (strip) {
            controls.style.setProperty('--fleetops-strip-top', `${strip.top}px`);
            controls.style.setProperty('--fleetops-strip-bottom', `${strip.bottom}px`);
            controls.style.setProperty('--fleetops-strip-width', `${strip.width}px`);
            controls.style.setProperty('--fleetops-strip-gap', `${strip.gap}px`);
        }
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

    /** Active orders and Layers open in the same place beside the column: one at a time. */
    @action toggleOrders() {
        if (!this.isOrdersOpen) {
            this.isLayersOpen = false;
        }
        this.orderListOverlay.toggle();
    }

    @action toggleScope() {
        if (this.mapDrawer.drawer) {
            this.mapDrawer.toggle();
        }
    }

    @action toggleLayers() {
        this.isLayersOpen = !this.isLayersOpen;
        if (this.isLayersOpen && this.isOrdersOpen) {
            this.orderListOverlay.close();
        }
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
        if (this.isLayersOpen && escapeClosesLayers(event)) {
            event.stopPropagation();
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
