/**
 * MapManagerService
 *
 * Provider-agnostic central map service for Fleet-Ops. Replaces the
 * Leaflet-specific `leaflet-map-manager` as the single point of contact
 * for all map operations across the application.
 *
 * The service resolves the correct adapter at initialization time based on
 * the configured `mapProvider` setting (default: 'leaflet'). All method
 * calls are delegated to the active adapter, which translates them into
 * the underlying library's API.
 *
 * Usage:
 *   @service mapManager;
 *   this.mapManager.flyTo(lat, lng, 15);
 *
 * Switching providers:
 *   Set `mapProvider` in config/environment.js or via the settings API.
 *   The adapter is resolved once at `initializeMap` time.
 *
 * @module services/map-manager
 */
import Service from '@ember/service';
import { tracked } from '@glimmer/tracking';
import { isArray } from '@ember/array';
import { inject as service } from '@ember/service';
import { getOwner } from '@ember/application';
import { action } from '@ember/object';
import { debug } from '@ember/debug';
import { next } from '@ember/runloop';
import { centerPlacing, pointOf, visibleMapStretch } from '../utils/map-in-view';

/** The live map behind the canvas's windows, and what is drawn over it. */
const BACKDROP_MAP = '.fleetops-backdrop-live-map-inner';
// The Orders map page is a window too, but one the map shows through.
export const MAP_OBSTACLES =
    '.fb-canvas .fb-window:not(:has(.next-map-container-layout-map)), .fb-canvas .fb-sheet, .fb-canvas .fb-flyout:not(.is-away), .fb-canvas .fb-split-pane, .fleetops-map-controls-column, .fleetops-active-orders-panel';
const PULSE_MS = 2600;

export default class MapManagerService extends Service {
    @service universe;
    @service notifications;
    @service mapSettings;
    @service routeEngine;
    @service leafletContextmenuManager;

    /**
     * The active map provider adapter instance.
     * @type {MapAdapterInterface}
     */
    @tracked adapter = null;

    /**
     * The name of the active provider (e.g. 'leaflet', 'google').
     * @type {string}
     */
    @tracked providerName = 'leaflet';

    /**
     * Reference to the live map component instance.
     * @type {*}
     */
    @tracked _livemap = null;

    /**
     * Whether the map has been fully initialized and is ready for interaction.
     * @type {boolean}
     */
    @tracked isReady = false;
    @tracked routeControls = new Map();

    /**
     * Internal deferred promise that resolves when the map is ready.
     */
    #mapReadyPromise = null;
    #resolveMapReady = null;
    #expectedMoves = new Set();

    constructor() {
        super(...arguments);
        this.#resetReadyDeferred();
        this.providerName = this.getConfiguredProvider();
    }

    // ─── Provider Resolution ───────────────────────────────────────────────────

    /**
     * Resolve and activate the adapter for the given provider name.
     * Falls back to 'leaflet' if the requested provider is not registered.
     *
     * @param {string} [provider='leaflet']
     * @returns {MapAdapterInterface}
     */
    resolveAdapter(provider = 'leaflet') {
        const owner = getOwner(this);
        const lookupName = `service:map-adapter/${provider}`;
        const previousAdapter = this.adapter;
        let adapter = owner.lookup(lookupName);
        let resolvedProvider = provider;

        if (!adapter) {
            debug(`[MapManager] No adapter found for provider "${provider}", falling back to "leaflet".`);
            adapter = owner.lookup('service:map-adapter/leaflet');
            resolvedProvider = 'leaflet';
        }

        if (!adapter) {
            throw new Error(`[MapManager] Could not resolve any map adapter. Ensure "service:map-adapter/leaflet" is registered.`);
        }

        if (previousAdapter && previousAdapter !== adapter) {
            previousAdapter.destroyMap?.();
        }

        this.adapter = adapter;
        this.providerName = resolvedProvider;
        debug(`[MapManager] Resolved adapter: ${resolvedProvider}`);
        return adapter;
    }

    /**
     * Determine the configured provider from runtime settings.
     *
     * @returns {string}
     */
    getConfiguredProvider() {
        return this.mapSettings.mapProvider ?? 'leaflet';
    }

    // ─── Lifecycle ─────────────────────────────────────────────────────────────

    /**
     * Initialize the map in the given DOM element.
     * Resolves the adapter from config if not already resolved.
     *
     * @param {HTMLElement} element
     * @param {Object} [options={}]
     * @returns {*} The native map instance
     */
    @action initializeMap(element, options = {}) {
        const provider = options.provider ?? this.getConfiguredProvider();

        if (!this.adapter || this.providerName !== provider) {
            this.resolveAdapter(provider);
        }

        const map = this.adapter.initializeMap(element, {
            ...options,
            apiKey: options.apiKey ?? this.mapSettings.googleMapsApiKey,
            mapId: options.mapId ?? this.mapSettings.googleMapsMapId,
            mapTypeId: options.mapTypeId ?? this.mapSettings.googleMapsMapType,
            showTrafficLayer: options.showTrafficLayer ?? this.mapSettings.showGoogleMapsTrafficLayer,
            showTransitLayer: options.showTransitLayer ?? this.mapSettings.showGoogleMapsTransitLayer,
            theme: options.theme ?? this.mapSettings.resolvedMapTheme,
        });

        return Promise.resolve(map).then((nativeMap) => {
            this.isReady = true;
            this.#resolveMapReady?.(nativeMap);
            debug('[MapManager] Map initialized');
            return nativeMap;
        });
    }

    /**
     * Destroy the map and reset state.
     */
    @action destroyMap() {
        this.adapter?.destroyMap();
        this.isReady = false;
        this._livemap = null;
        this.#resetReadyDeferred();
        debug('[MapManager] Map destroyed');
    }

    /**
     * Notify the adapter that the container has been resized.
     */
    @action invalidateSize() {
        this.adapter?.invalidateSize();
    }

    /**
     * Show the map in the company's map theme as it resolves now (see map-settings).
     *
     * @returns {String} 'unchanged', 'restyled', or 'recreate' when the map has to be
     *   made again (a Google map with a Map ID)
     */
    @action applyMapTheme() {
        if (typeof this.adapter?.applyTheme !== 'function') {
            return 'unchanged';
        }

        return this.adapter.applyTheme(this.mapSettings.resolvedMapTheme);
    }

    @action applyViewSettingsFromSettings() {
        if (this.providerName !== 'google' || typeof this.adapter?.applyViewSettings !== 'function') {
            return;
        }

        return this.adapter.applyViewSettings({
            mapTypeId: this.mapSettings.googleMapsMapType,
            showTrafficLayer: this.mapSettings.showGoogleMapsTrafficLayer,
            showTransitLayer: this.mapSettings.showGoogleMapsTransitLayer,
        });
    }

    /**
     * Set the live map component reference.
     *
     * @param {*} livemap
     */
    @action setLivemap(livemap) {
        this._livemap = livemap;
    }

    /**
     * Wait until the map is fully initialized.
     *
     * @param {Object} [options={}]
     * @param {number} [options.timeoutMs=8000]
     * @returns {Promise<*>}
     */
    waitForMap({ timeoutMs = 8000 } = {}) {
        if (this.isReady && this.adapter?._map) {
            return Promise.resolve(this.adapter._map);
        }

        let to;
        const p = Promise.race([
            this.#mapReadyPromise,
            new Promise((_, rej) => {
                if (timeoutMs != null) {
                    to = setTimeout(() => rej(new Error('[MapManager] waitForMap timed out')), timeoutMs);
                }
            }),
        ]);

        return p.finally(() => {
            if (to) clearTimeout(to);
        });
    }

    async ensureInteractive({ timeoutMs = 8000 } = {}) {
        const map = await this.waitForMap({ timeoutMs });
        if (typeof this.adapter?.ensureInteractive === 'function') {
            return this.adapter.ensureInteractive({ timeoutMs, map });
        }

        return map;
    }

    // ─── Viewport ──────────────────────────────────────────────────────────────

    /**
     * Says the map is about to be moved (an order opening puts its route on it), so the live map
     * loads the area it ends up on, not the one it starts on as well.
     *
     * @param {number} [withinMs] given up on after this, whether or not it was said to be done
     * @returns {Function} call it once the map was moved, or will not be
     */
    expectMove(withinMs = 4000) {
        let done;
        const move = new Promise((resolve) => (done = resolve));
        this.#expectedMoves.add(move);
        const timer = setTimeout(done, withinMs);
        move.then(() => {
            clearTimeout(timer);
            this.#expectedMoves.delete(move);
        });

        return done;
    }

    get isMoveExpected() {
        return this.#expectedMoves.size > 0;
    }

    /** Resolves when the moves expected now were made and the map stands still; at once when there are none. */
    async whenMoved(settleMs = 500) {
        if (!this.isMoveExpected) {
            return;
        }

        await Promise.all(this.#expectedMoves);
        await new Promise((resolve) => {
            // A move made without animation is over already, and has no end to wait for.
            setTimeout(resolve, settleMs);
            this.once('moveend', resolve);
        });
    }

    setCenter(lat, lng, zoom) {
        return this.adapter?.setCenter(lat, lng, zoom);
    }

    flyTo(lat, lng, zoom, options = {}) {
        return this.adapter?.flyTo(lat, lng, zoom, options);
    }

    fitBounds(bounds, options = {}) {
        return this.adapter?.fitBounds(bounds, options);
    }

    panTo(lat, lng, options = {}) {
        return this.adapter?.panTo(lat, lng, options);
    }

    zoomIn() {
        return this.adapter?.zoomIn();
    }

    zoomOut() {
        return this.adapter?.zoomOut();
    }

    getZoom() {
        return this.adapter?.getZoom();
    }

    getCenter() {
        return this.adapter?.getCenter();
    }

    getBounds() {
        return this.adapter?.getBounds();
    }

    get livemap() {
        return this._livemap;
    }

    // ─── Markers ───────────────────────────────────────────────────────────────

    addMarker(id, lat, lng, options = {}) {
        const added = this.adapter?.addMarker(id, lat, lng, options);
        if (this.#focused.has(id)) {
            Promise.resolve(added).then(() => this.#applyFocus(id));
        }
        return added;
    }

    /** Markers drawn larger, on a round badge: the open order's driver. */
    #focused = new Set();

    /**
     * Draws a marker larger, on a round badge with a ring, so it stands out from the map:
     * a vehicle seen from above is a thin sliver at its usual size. It stays so when the
     * marker is drawn again, until it is turned off.
     *
     * @param {String} id
     * @param {Boolean} [on=true]
     */
    setMarkerFocus(id, on = true) {
        if (!id) {
            return;
        }
        if (on) {
            this.#focused.add(id);
        } else {
            this.#focused.delete(id);
        }
        this.#applyFocus(id);
    }

    /**
     * A marker drawn larger (`setMarkerFocus`) with a ring that keeps pulsing out of it, to say
     * "this one" until it is turned off. False while the marker is not on the map yet.
     */
    setMarkerBeacon(id, on = true) {
        this.setMarkerFocus(id, on);
        const marker = this.getMarker(id);
        const element = marker?.content ?? marker?.__focusBadge?.element ?? marker?.getElement?.();
        element?.classList?.toggle('fleetops-map-marker-beacon', on);
        return Boolean(element);
    }

    #applyFocus(id) {
        const on = this.#focused.has(id);
        if (typeof this.adapter?.setMarkerFocus === 'function') {
            return this.adapter.setMarkerFocus(id, on);
        }
        // A Leaflet marker's drawing is its icon.
        this.getMarker(id)?.getElement?.()?.classList?.toggle('fleetops-map-marker-focus', on);
    }

    /** Options for `addMarker` that draw a numbered pin, as a route's stops are: `waypointLabel`, `waypointColor`, `caption`, `isOn`. */
    pinOptions(options) {
        return this.adapter?.pinOptions?.(options) ?? options;
    }

    updateMarkerPosition(id, lat, lng, animated = true, duration = 500) {
        return this.adapter?.updateMarkerPosition(id, lat, lng, animated, duration);
    }

    setMarkerRotation(id, degrees) {
        return this.adapter?.setMarkerRotation(id, degrees);
    }

    removeMarker(id) {
        return this.adapter?.removeMarker(id);
    }

    getMarker(id) {
        return this.adapter?.getMarker(id) ?? null;
    }

    setMarkerVisible(id, visible) {
        return this.adapter?.setMarkerVisible?.(id, visible);
    }

    /** Says something beside a marker, `{ title, line, note, tone }`, until told null. */
    setMarkerCaption(id, caption) {
        return this.adapter?.setMarkerCaption?.(id, caption);
    }

    hasMarker(id) {
        return this.adapter?.hasMarker(id) ?? false;
    }

    // ─── Overlays ──────────────────────────────────────────────────────────────

    addPolygon(id, coordinates, options = {}) {
        return this.adapter?.addPolygon(id, coordinates, options);
    }

    addPolyline(id, coordinates, options = {}) {
        return this.adapter?.addPolyline(id, coordinates, options);
    }

    addCircle(id, lat, lng, radiusMeters, options = {}) {
        return this.adapter?.addCircle(id, lat, lng, radiusMeters, options);
    }

    removeOverlay(id) {
        return this.adapter?.removeOverlay(id);
    }

    setPolylinePath(id, coordinates) {
        return this.adapter?.setPolylinePath?.(id, coordinates);
    }

    clearOverlays() {
        return this.adapter?.clearOverlays();
    }

    getOverlay(id) {
        return this.adapter?.getOverlay(id) ?? null;
    }

    // ─── Routing Controls ─────────────────────────────────────────────────────

    async addRoutingControl(waypoints, options = {}) {
        if (!isArray(waypoints) || waypoints.length === 0) return null;

        try {
            await this.ensureInteractive({ timeoutMs: options.timeoutMs ?? 8000 });
            const engine = options.engine ?? this.routeEngine.getDisplayEngine('osrm');
            // `options.route`: a route computed already, to draw again without asking the engine.
            const route =
                options.route ??
                (waypoints.length === 1
                    ? {
                          engine: typeof engine === 'string' ? engine : this.routeEngine.getDisplayEngine('osrm'),
                          waypoints,
                          coordinates: [],
                          bounds: null,
                          summary: { totalDistance: 0, totalTime: 0 },
                          legs: [],
                          raw: null,
                      }
                    : await this.routeEngine.compute(engine, waypoints, options));
            const routeControl = await this.adapter?.addRoutingControl?.(route, {
                ...options,
                engine,
            });

            if (routeControl) {
                this.routeControls.set(routeControl.id, routeControl);
            }

            if (options.position !== false) {
                this.positionWaypoints(route.bounds ?? route.waypoints, {
                    ...(options.fitOptions ?? {}),
                    isBounds: Boolean(route.bounds),
                });
            }

            options.onRouteFound?.(route);
            return routeControl;
        } catch (error) {
            options.onRoutingError?.(error);
            debug(`[MapManager] Routing control failed: ${error.message}`);
            return null;
        }
    }

    async replaceRoutingControl(waypoints, existingHandle, options = {}) {
        const removeOptions = options.removeOptions ?? {};
        if (existingHandle) {
            await this.removeRoutingControl(existingHandle, removeOptions);
        }

        return this.addRoutingControl(waypoints, options);
    }

    removeRoutingControl(handle, options = {}) {
        const routeControl = typeof handle === 'string' ? this.routeControls.get(handle) : handle;
        if (!routeControl) return false;

        const removed = this.adapter?.removeRoutingControl?.(routeControl, options) ?? false;
        this.routeControls.delete(routeControl.id);
        return removed;
    }

    clearRoutingControls(filter = null) {
        for (const handle of this.routeControls.values()) {
            if (typeof filter === 'function' && filter(handle) === false) {
                continue;
            }

            this.removeRoutingControl(handle);
        }
    }

    clearRoutingControlsByTag(tag) {
        if (!tag) {
            return;
        }

        this.clearRoutingControls((handle) => handle?.tag === tag);
    }

    positionWaypoints(waypointsOrBounds, options = {}) {
        return this.adapter?.positionWaypoints?.(waypointsOrBounds, options);
    }

    focusResource(record, zoom = 16, options = {}) {
        if (!record) return null;

        const { paddingBottomRight = [0, 0], moveend } = options;
        const layer = record?.leafletLayer ?? this.getMarker(record?.id) ?? this.getOverlay(record?.id);
        const bounds = this.#extractLayerBounds(layer);
        const point = this.#extractLayerPoint(layer) ?? this.#extractRecordPoint(record);

        if (typeof moveend === 'function') {
            this.once('moveend', () => next(this, moveend));
        }

        if (bounds) {
            return this.fitBounds(bounds, { paddingBottomRight, maxZoom: zoom, animate: true });
        }

        if (point) {
            return this.flyTo(point.lat, point.lng, zoom, { animate: true, duration: 0.8 });
        }

        return null;
    }

    /**
     * The part of the backdrop map the canvas leaves in view, between its bars, in viewport px.
     * The whole map where there is no canvas; null with no such map on the page.
     */
    viewArea() {
        const map = document.querySelector(BACKDROP_MAP);
        if (!map) {
            return null;
        }

        const bounds = map.getBoundingClientRect();
        const canvas = document.querySelector('.fb-canvas');
        if (!canvas) {
            return { left: bounds.left, top: bounds.top, right: bounds.right, bottom: bounds.bottom };
        }

        // The stage's insets leave room for a pinned menu too; the canvas' own are the chrome's.
        const insets = getComputedStyle(canvas.querySelector('.fb-canvas-stage') ?? canvas);
        const inset = (name, fallback) => parseFloat(insets.getPropertyValue(name)) || fallback;
        return {
            left: bounds.left + inset('--fb-inset-left', 72),
            right: bounds.right - inset('--fb-inset-right', 12),
            top: bounds.top + inset('--fb-inset-top', 64),
            bottom: bounds.bottom - inset('--fb-inset-bottom', 80),
        };
    }

    /**
     * The widest stretch of the view area no window covers, across its middle or across `row`
     * (`{ top, bottom }`, viewport px). Null when none is wide enough.
     */
    visibleStretch(row = null, minWidth = undefined) {
        const area = this.viewArea();
        if (!area) {
            return null;
        }

        const obstacles = [...document.querySelectorAll(MAP_OBSTACLES)].map((element) => element.getBoundingClientRect()).filter((rect) => rect.width > 0 && rect.height > 0);
        return visibleMapStretch(row ? { ...area, ...row } : area, obstacles, minWidth);
    }

    /** The box of a marker's picture in px from the map's top left, or null while it is not drawn. */
    markerBox(id) {
        return this.adapter?.markerBox?.(id) ?? null;
    }

    /** The same for a point on the map, `{ lat, lng }`. */
    pointBox(at) {
        return this.adapter?.pointBox?.(at) ?? null;
    }

    /** See `MapAdapterInterface.bindShapeCard`. */
    bindShapeCard(id, layer, card) {
        return this.adapter?.bindShapeCard?.(id, layer, card);
    }

    /**
     * Shows a record on the map behind the windows, in the part of it they leave in view: the
     * map moves once so the record lands in the middle of the widest uncovered stretch, and a
     * ring marks it there. Nothing moves, and it answers false, when there is no such map
     * (the classic layout, a page without the live map), no stretch of it wide enough (a
     * maximized window), or no point to show: the caller shows its modal instead.
     *
     * @param {Object} record Anything with a `location` or a `latitude` and `longitude`
     * @param {Object} [options]
     * @param {Number} [options.zoom=16] The least zoom to show it at; a closer view is kept
     * @returns {Boolean} Whether it was shown
     */
    showInView(record, { zoom = 16, openCard = false } = {}) {
        const point = pointOf(record);
        const canvas = document.querySelector('.fb-canvas');
        const map = canvas && document.querySelector(BACKDROP_MAP);
        const current = point && map ? this.getZoom() : null;
        if (!Number.isFinite(current)) {
            return false;
        }

        const bounds = map.getBoundingClientRect();
        const stretch = this.visibleStretch();
        if (!stretch) {
            return false;
        }

        const targetZoom = Math.max(current, zoom);
        const center = centerPlacing(point, targetZoom, stretch.x - (bounds.left + bounds.width / 2), stretch.y - (bounds.top + bounds.height / 2));
        this.flyTo(center.lat, center.lng, targetZoom, { animate: true, duration: 0.8 });
        this.#pulseAt(stretch.x, stretch.y);
        if (openCard) {
            this.#openCard(record.id);
        }
        return true;
    }

    /** Opens a record's marker card once the map has arrived and drawn its marker. */
    #openCard(id, attempts = 12) {
        setTimeout(() => {
            if (!this._livemap?.markerCards?.show(id) && attempts > 1) {
                this.#openCard(id, attempts - 1);
            }
        }, 400);
    }

    /** A ring that marks where a record landed, once the map has moved there. */
    #pulseAt(x, y) {
        const ring = document.createElement('div');
        ring.className = 'fleetops-map-locate-pulse';
        ring.setAttribute('aria-hidden', 'true');
        ring.style.left = `${Math.round(x)}px`;
        ring.style.top = `${Math.round(y)}px`;

        let shown = false;
        const show = () => {
            if (shown) return;
            shown = true;
            document.body.appendChild(ring);
            setTimeout(() => ring.remove(), PULSE_MS);
        };
        this.once('moveend', () => next(show));
        // A move too small to animate may never end: the ring comes anyway.
        setTimeout(show, 1200);
    }

    // ─── Drawing Tools ─────────────────────────────────────────────────────────

    enableDrawingMode(type, options = {}) {
        return this.adapter?.enableDrawingMode(type, options);
    }

    disableDrawingMode() {
        return this.adapter?.disableDrawingMode();
    }

    showDrawControl(config = {}) {
        return this.adapter?.showDrawControl(config);
    }

    hideDrawControl() {
        return this.adapter?.hideDrawControl();
    }

    // ─── Context Menus ─────────────────────────────────────────────────────────

    registerContextMenu(target, items) {
        return this.adapter?.registerContextMenu(target, items);
    }

    removeContextMenu(target) {
        return this.adapter?.removeContextMenu(target);
    }

    // ─── Events ────────────────────────────────────────────────────────────────

    on(event, handler) {
        return this.adapter?.on(event, handler);
    }

    off(event, handler) {
        return this.adapter?.off(event, handler);
    }

    once(event, handler) {
        return this.adapter?.once(event, handler);
    }

    // ─── Utilities ─────────────────────────────────────────────────────────────

    distanceBetween(lat1, lng1, lat2, lng2) {
        return this.adapter?.distanceBetween(lat1, lng1, lat2, lng2);
    }

    addGeoJson(id, geojson, options = {}) {
        return this.adapter?.addGeoJson(id, geojson, options);
    }

    removeGeoJson(id) {
        return this.adapter?.removeGeoJson(id);
    }

    setTileLayer(url, options = {}) {
        return this.adapter?.setTileLayer(url, options);
    }

    // ─── Provider Switching ──────────────────────────────────────────────────────────

    /**
     * Activate a named provider adapter.
     * Called by the live-map component when the map initialises.
     *
     * @param {string} provider  e.g. 'leaflet' | 'google'
     */
    @action setActiveProvider(provider) {
        if (this.providerName === provider && this.adapter) return;
        this.isReady = false;
        this.#resetReadyDeferred();
        this.resolveAdapter(provider);
    }

    /**
     * Bind a host-created native map instance to the active adapter.
     *
     * @param {*} mapInstance
     */
    @action setMapInstance(mapInstance) {
        this.adapter?.setMapInstance?.(mapInstance);
        if (mapInstance) {
            this.isReady = true;
            this.#resolveMapReady?.(mapInstance);
        }
    }

    /**
     * Whether the active provider is Google Maps.
     * Used by templates to conditionally render the correct map branch.
     *
     * @type {boolean}
     */
    get isGoogleMaps() {
        return (this.adapter ? this.providerName : this.getConfiguredProvider()) === 'google';
    }

    #extractLayerBounds(layer) {
        if (!layer) return null;

        if (typeof layer.getBounds === 'function') {
            const bounds = layer.getBounds();

            if (typeof bounds?.getSouth === 'function') {
                return [
                    [bounds.getSouth(), bounds.getWest()],
                    [bounds.getNorth(), bounds.getEast()],
                ];
            }

            if (typeof bounds?.getSouthWest === 'function') {
                const sw = bounds.getSouthWest();
                const ne = bounds.getNorthEast();
                return [
                    [sw.lat(), sw.lng()],
                    [ne.lat(), ne.lng()],
                ];
            }
        }

        return null;
    }

    #extractLayerPoint(layer) {
        if (!layer) return null;

        if (typeof layer.getLatLng === 'function') {
            const latlng = layer.getLatLng();
            if (Number.isFinite(latlng?.lat) && Number.isFinite(latlng?.lng)) {
                return { lat: latlng.lat, lng: latlng.lng };
            }
        }

        const position = layer.position ?? layer.getPosition?.();
        if (position) {
            const lat = typeof position.lat === 'function' ? position.lat() : position.lat;
            const lng = typeof position.lng === 'function' ? position.lng() : position.lng;
            if (Number.isFinite(lat) && Number.isFinite(lng)) {
                return { lat, lng };
            }
        }

        return null;
    }

    #extractRecordPoint(record) {
        const coordinates = record?.location?.coordinates;
        if (isArray(coordinates) && coordinates.length >= 2) {
            const [lng, lat] = coordinates;
            if (Number.isFinite(lat) && Number.isFinite(lng)) {
                return { lat, lng };
            }
        }

        if (Number.isFinite(record?.latitude) && Number.isFinite(record?.longitude)) {
            return { lat: record.latitude, lng: record.longitude };
        }

        return null;
    }

    /**
     * Pass a live `google.maps.Map` instance directly to the Google adapter.
     * Called by `Map::GoogleLiveMap` after the map element is initialised.
     *
     * @param {google.maps.Map} mapInstance
     */
    registerMarker(id, markerObject, meta = {}) {
        const registered = this.adapter?.registerMarker?.(id, markerObject, meta);
        if (this.#focused.has(id)) {
            this.#applyFocus(id);
        }
        return registered;
    }

    /**
     * Register a native polygon object so that geofence and other services
     * can retrieve it by model id.
     *
     * @param {string} id
     * @param {*} polygonObject  Native polygon (L.Polygon or google.maps.Polygon)
     * @param {Object} [meta={}]
     */
    registerPolygon(id, polygonObject, meta = {}) {
        return this.adapter?.registerPolygon?.(id, polygonObject, meta);
    }

    /**
     * Show a polygon by model id.
     *
     * @param {string} id
     */
    showPolygon(id) {
        return this.adapter?.showPolygon?.(id);
    }

    /**
     * Hide a polygon by model id.
     *
     * @param {string} id
     */
    hidePolygon(id) {
        return this.adapter?.hidePolygon?.(id);
    }

    // ─── Context Menu helpers ─────────────────────────────────────────────────────────

    /**
     * Retrieve the registered context-menu items for a given target key.
     * Used by the Google Maps branch to build floating InfoWindow menus.
     *
     * @param {string} target  e.g. 'map', 'driver:DRV-XXXX'
     * @returns {Array}
     */
    getContextMenuItems(target) {
        const registry = this.leafletContextmenuManager.getRegistry(target);
        const items = registry?.contextmenuItems ?? this.adapter?.getContextMenuItems?.(target) ?? [];

        return items.map((item) => ({
            ...item,
            label: item.label ?? item.text,
            action: item.action ?? item.callback,
        }));
    }

    getComposedContextMenuItems(target) {
        const mapItems = this.getContextMenuItems('map');
        if (!target || target === 'map') {
            return mapItems;
        }

        const targetItems = this.getContextMenuItems(target);
        if (!targetItems.length) {
            return mapItems;
        }

        if (!mapItems.length) {
            return targetItems;
        }

        const combinedItems = [...mapItems];
        const firstTargetItem = targetItems[0];

        if (!firstTargetItem?.separator) {
            combinedItems.push({ separator: true });
        }

        combinedItems.push(...targetItems);
        return combinedItems;
    }

    showContextMenu(event, items = []) {
        return this.adapter?.showContextMenu?.(event, items);
    }

    closeContextMenu() {
        return this.adapter?.closeContextMenu?.();
    }

    // ─── Map control shortcuts ──────────────────────────────────────────────────────

    /**
     * Show the current cursor coordinates in a toast / overlay.
     * Delegates to the active adapter.
     */
    @action showCoordinates(event) {
        const result = this.adapter?.showCoordinates?.(event);
        if (result && typeof result === 'object' && Number.isFinite(result.lat) && Number.isFinite(result.lng)) {
            this.notifications.info(`${result.lat}, ${result.lng}`);
        }

        return result;
    }

    /**
     * Re-centre the map on the user's current location.
     */
    @action centerMap(event) {
        return this.adapter?.centerMap?.(event);
    }

    /**
     * Toggle the drawing toolbar visibility.
     */
    @action toggleDrawControl() {
        return this.adapter?.toggleDrawControl?.();
    }

    /**
     * Pan the map by a pixel offset.
     *
     * @param {number} x  Horizontal pixel offset
     * @param {number} y  Vertical pixel offset (default 0)
     */
    panBy(x, y = 0) {
        return this.adapter?.panBy?.(x, y);
    }

    /**
     * Edit an existing polygon overlay.
     * Delegates to the adapter's `editPolygon` implementation.
     *
     * @param {*} layer  Native polygon object
     * @param {Object} [options={}]
     * @returns {Promise<{ type: 'edited'|'cancel', layer: * }>}
     */
    editPolygon(layer, options = {}) {
        return this.adapter?.editPolygon?.(layer, options) ?? Promise.resolve({ type: 'unsupported' });
    }

    // ─── Layer Visibility (delegated to adapter) ───────────────────────────────

    /**
     * Show a layer by its native object reference.
     * Adapters implement this to show/hide provider-specific overlay objects.
     *
     * @param {*} layer - Native layer object
     * @param {Object} [options={}]
     */
    showLayer(layer, options = {}) {
        return this.adapter?.showLayer?.(layer, options);
    }

    /**
     * Hide a layer by its native object reference.
     *
     * @param {*} layer - Native layer object
     * @param {Object} [options={}]
     */
    hideLayer(layer, options = {}) {
        return this.adapter?.hideLayer?.(layer, options);
    }

    removeLayer(layer) {
        return this.adapter?.removeLayer?.(layer);
    }

    // ─── Private ───────────────────────────────────────────────────────────────

    #resetReadyDeferred() {
        this.#mapReadyPromise = new Promise((resolve) => {
            this.#resolveMapReady = resolve;
        });
    }
}
