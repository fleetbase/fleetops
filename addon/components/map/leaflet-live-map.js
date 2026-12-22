import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action, set } from '@ember/object';
import { isArray } from '@ember/array';
import { debug } from '@ember/debug';
import { guidFor } from '@ember/object/internals';
import { camelize, capitalize, dasherize } from '@ember/string';
import { singularize, pluralize } from 'ember-inflector';
import { all } from 'rsvp';
import { task, timeout } from 'ember-concurrency';
import { next } from '@ember/runloop';
import getModelName from '@fleetbase/ember-core/utils/get-model-name';
import ensureLeafletPluginsReady, { hasLeafletPluginsReady } from '../../utils/leaflet-plugin-loader';
import { FIT_VEHICLES_MAX_ZOOM, isZoom, positionedBounds } from '../../utils/map-default-view';
import { FLEET_LAYERS } from '../../services/map-layers';
import { filterLayerRecords } from '../../utils/canvas-shell';
import { seedReadings } from '../../utils/live-readings';
import MarkerCards from '../../utils/marker-cards';

export default class MapLeafletLiveMapComponent extends Component {
    liveViewportReloadDebounceMs = 300;
    liveViewportResourceLimit = 500;
    /** How long a Google map may take to report its first bounds before the live load goes ahead without them. */
    liveViewportBoundsWaitMs = 10000;

    @service mapManager;
    @service mapLayers;
    @service mapSettings;
    @service leafletMapManager;
    @service leafletLayerVisibilityManager;
    @service leafletContextmenuManager;
    @service resourceContextPanel;
    @service serviceAreaActions;
    @service placeActions;
    @service vehicleActions;
    @service driverActions;
    @service movementTracker;
    @service geofence;
    @service location;
    @service fetch;
    @service abilities;
    @service intl;
    @service universe;
    @service('universe/menu-service') menuService;
    @service geofenceEventBus;
    @service currentUser;
    @service sandbox;
    @service resourceRegistry;

    /** properties */
    id = guidFor(this);

    /** tracked properties */
    @tracked ready = false;
    @tracked zoom = this.getValidZoom();
    @tracked latitude = this.location.getLatitude();
    @tracked longitude = this.location.getLongitude();
    @tracked contextmenuItems = [];
    @tracked routes = [];
    @tracked drivers = [];
    @tracked vehicles = [];
    @tracked places = [];
    @tracked leafletPluginsReady = hasLeafletPluginsReady();
    _viewportReloadLocks = new Set();

    /**
     * The area the drivers, vehicles and places were last loaded for: `{ bounds, complete, revision }`.
     * A move that stays inside it reloads nothing, unless a load was cut off at the limit.
     */
    #loadedViewport = null;

    /** Markers whose records the movement tracker follows: marker → record. */
    #trackedMarkers = new Map();

    #sizeObserver = null;
    #idleListener = null;

    /** Set while the first load runs: viewport reloads wait for it, which catches up after. */
    #loading = false;

    /**
     * The drivers, vehicles and places drawn: all of them, unless the canvas backdrop
     * passes `@layerFilter` (a tool such as the Orchestrator showing only its own).
     */
    get shownDrivers() {
        return filterLayerRecords(this.drivers, this.args.layerFilter, 'drivers');
    }

    get shownVehicles() {
        return filterLayerRecords(this.vehicles, this.args.layerFilter, 'vehicles');
    }

    get shownPlaces() {
        return filterLayerRecords(this.places, this.args.layerFilter, 'places');
    }

    /** The label and card of everything on this map. A record's Open is what opens it. */
    markerCards = new MarkerCards({
        boxOf: (id) => this.mapManager.markerBox(id),
        boxAt: (at) => this.mapManager.pointBox(at),
        isShown: ({ type, record }) => !record || this.mapLayers.shows(pluralize(type), record),
        onOpen: ({ type, record }) => this.trigger(`on${capitalize(camelize(type))}Clicked`, record),
        onCenter: ({ record, card }) => {
            const target = record ?? { latitude: card.point.lat, longitude: card.point.lng };
            return this.mapManager.showInView(target) || this.mapManager.focusResource(target);
        },
    });

    constructor() {
        super(...arguments);

        // Store bound function reference for proper cleanup
        this._locationUpdateHandler = this.#handleLocationUpdate.bind(this);

        // Listen for location updates from the location service
        this.universe.on('user.located', this._locationUpdateHandler);

        // Ensure we have valid coordinates on initialization
        this.#updateCoordinatesFromLocation();

        if (this.currentUser.companyId) {
            next(this, () => this.geofenceEventBus.subscribe(this.currentUser.companyId));
        } else {
            this._currentUserLoadedHandler = () => next(this, () => this.geofenceEventBus.subscribe(this.currentUser.companyId));
            this.currentUser.on('user.loaded', this._currentUserLoadedHandler);
        }

        // Subscribe to geofence events so the live map can react to boundary crossings
        this._geofenceEnteredHandler = this.#handleGeofenceEntered.bind(this);
        this._geofenceExitedHandler = this.#handleGeofenceExited.bind(this);
        this.universe.on('fleet-ops.geofence.entered', this._geofenceEnteredHandler);
        this.universe.on('fleet-ops.geofence.exited', this._geofenceExitedHandler);

        // Sample data added or removed: load the drivers, vehicles and places again now.
        this._sampleDataChangedHandler = () => {
            this.#loadedViewport = null;
            this.reloadResourcesInViewport.perform();
        };
        this.universe.on('fleet-ops.sample-data.changed', this._sampleDataChangedHandler);

        if (!this.shouldUseGoogleMaps && !this.leafletPluginsReady) {
            this.prepareLeafletPlugins();
        }

        // A service area or zone deleted anywhere (panel, details, this map's menu) leaves the map.
        this._stopRemovalListener = this.geofence.onRemoved((record, zones) => {
            if (this.geofence.isZone(record)) {
                this.#removeZoneFromMapState(record);
            } else {
                this.#removeServiceAreaFromMapState(record, zones);
            }
            this.rebuildMapContextMenu();
        });
    }

    willDestroy() {
        super.willDestroy();
        this.markerCards.dispose();

        // Clean up event listener using stored reference
        if (this._sampleDataChangedHandler) {
            this.universe.off('fleet-ops.sample-data.changed', this._sampleDataChangedHandler);
            this._sampleDataChangedHandler = null;
        }
        if (this._locationUpdateHandler) {
            this.universe.off('user.located', this._locationUpdateHandler);
            this._locationUpdateHandler = null;
        }
        if (this._currentUserLoadedHandler) {
            this.currentUser.off('user.loaded', this._currentUserLoadedHandler);
            this._currentUserLoadedHandler = null;
        }
        if (this._geofenceEnteredHandler) {
            this.universe.off('fleet-ops.geofence.entered', this._geofenceEnteredHandler);
            this._geofenceEnteredHandler = null;
        }
        if (this._geofenceExitedHandler) {
            this.universe.off('fleet-ops.geofence.exited', this._geofenceExitedHandler);
            this._geofenceExitedHandler = null;
        }
        this._stopRemovalListener?.();
        this._stopRemovalListener = null;
        if (this._viewportReloadHandler && this.map && typeof this.map.off === 'function') {
            this.map.off('moveend', this._viewportReloadHandler);
            this.map.off('zoomend', this._viewportReloadHandler);
            this._viewportReloadHandler = null;
        }
        this.#sizeObserver?.disconnect();
        this.#sizeObserver = null;
        this.#idleListener?.remove?.();
        this.#idleListener = null;

        // The map is gone: its markers' channels go too.
        for (const marker of [...this.#trackedMarkers.keys()]) {
            this.#untrackMarker(marker);
        }
    }

    @action didLoad({ target: map }) {
        this.#setMap(map);
        this.#createMapContextMenu(map);
        this.trigger('onLoad', ...arguments);
        map.on('click', this.markerCards.mapClicked);
        this.load.perform();
        // Listen for map move/zoom events to trigger viewport-based resource reload
        this._viewportReloadHandler = () => this.reloadResourcesInViewport.perform();
        map.on('moveend', this._viewportReloadHandler);
        map.on('zoomend', this._viewportReloadHandler);
    }

    /**
     * Called when the Google Maps adapter is ready.
     * Mirrors `didLoad` but receives the adapter instance instead of a raw Leaflet map.
     *
     * @param {{ target: * }} event
     */
    @action didLoadGoogleMap({ target: map }) {
        this.#setMapFromAdapter(map);
        this.trigger('onLoad', { target: map });
        this.load.perform();
    }

    /** The canvas draws its windows over this map, so its cards keep clear of them. */
    get isBackdrop() {
        return (this.args.wrapperClass ?? '').includes('fleetops-backdrop-live-map-inner');
    }

    suspendViewportReload(lockId = 'default') {
        this._viewportReloadLocks.add(lockId);
    }

    resumeViewportReload(lockId = 'default') {
        this._viewportReloadLocks.delete(lockId);
    }

    get isViewportReloadSuspended() {
        return this._viewportReloadLocks.size > 0;
    }

    @action trigger(name, ...rest) {
        if (typeof this[name] === 'function') {
            this[name](...rest);
        }
        if (typeof this.args[name] === 'function') {
            this.args[name](...rest);
        }
        // Fire as universe event
        const uevent = dasherize(name);
        this.universe.trigger(`fleet-ops.live-map.${uevent}`, ...rest);
    }

    @action didCreateDrawControl(drawControl) {
        this.leafletMapManager.setDrawControl(drawControl);
        this.mapManager.adapter?.setDrawControl?.(drawControl, this.leafletMapManager.drawControlFeatureGroup);
        this.trigger('onDrawControlCreated', ...arguments);
    }

    @action didCreateDrawControlFeatureGroup(featureGroup) {
        this.leafletMapManager.setDrawControlFeatureGroup(featureGroup);
        this.mapManager.adapter?.setDrawControl?.(this.leafletMapManager.drawControl, featureGroup);
        this.trigger('onDrawFeatureGroupCreated', ...arguments);
    }

    @action onDriverAdded(driver, { target: layer }) {
        this.#setResourceLayer(driver, layer);
        this.#createDriverContextMenu(driver, layer);
        this.#trackMarker(driver, layer);
        this.markerCards.add('driver', driver);
    }

    /** A driver or vehicle marker left the map: its record's channel is released. */
    @action onTrackedMarkerDestroyed({ target: marker } = {}) {
        this.#untrackMarker(marker);
    }

    /** The Google map dropped a marker (`#removeMarkersNotIn`), by record id. */
    @action onMarkerRemoved(markerId) {
        this.markerCards.remove(markerId);
        for (const [marker, record] of [...this.#trackedMarkers]) {
            if (record?.id === markerId) {
                this.#untrackMarker(marker);
            }
        }
    }

    @action onDriverClicked(driver) {
        this.driverActions.panel.view(driver, {
            size: 'xs',
            onOpen: () => {
                this.mapManager.once?.('moveend', () => this.mapManager.panBy?.(200, 0)) ?? this.map?.once?.('moveend', () => this.map?.panBy?.([200, 0]));
            },
        });
    }

    @action onVehicleAdded(vehicle, { target: layer }) {
        this.#setResourceLayer(vehicle, layer);
        this.#createVehicleContextMenu(vehicle, layer);
        this.#trackMarker(vehicle, layer);
        this.markerCards.add('vehicle', vehicle);
    }

    @action onVehicleClicked(vehicle) {
        this.vehicleActions.panel.view(vehicle, {
            size: 'xs',
            onOpen: () => {
                this.mapManager.once?.('moveend', () => this.mapManager.panBy?.(200, 0)) ?? this.map?.once?.('moveend', () => this.map?.panBy?.([200, 0]));
            },
        });
    }

    @action onPlaceAdded(place, { target: layer }) {
        this.#setResourceLayer(place, layer);
        this.markerCards.add('place', place);
    }

    @action onPlaceClicked(place) {
        this.placeActions.panel.view(place, {
            size: 'xs',
            onOpen: () => {
                this.mapManager.once?.('moveend', () => this.mapManager.panBy?.(200, 0)) ?? this.map?.once?.('moveend', () => this.map?.panBy?.([200, 0]));
            },
        });
    }

    @action onServiceAreaLayerAdded(serviceArea, { target: layer }) {
        this.#setResourceLayer(serviceArea, layer, { hidden: true });
        this.#createServiceAreaContextMenu(serviceArea, layer);
        this.markerCards.add('service-area', serviceArea);
        this.mapManager.bindShapeCard(serviceArea.id, layer);
        this.geofence.layerAdded(serviceArea, { hidden: true });
    }

    @action onZoneLayerAdd(zone, { target: layer }) {
        this.#setResourceLayer(zone, layer, { hidden: true });
        this.#createZoneContextMenu(zone, layer);
        this.markerCards.add('zone', zone);
        this.mapManager.bindShapeCard(zone.id, layer);
        this.geofence.layerAdded(zone, { hidden: true });
    }

    @action onServiceAreaClicked(serviceArea) {
        this.resourceRegistry.open(serviceArea, { resourceType: 'service-area' });
    }

    @action onZoneClicked(zone) {
        this.resourceRegistry.open(zone, { resourceType: 'zone' });
    }

    @action rebuildMapContextMenu() {
        if (!this.map) {
            return;
        }

        this.#createMapContextMenu(this.map);
        this.#refreshResourceContextMenus();
        this.#pruneResourceContextMenus();
    }

    @action syncServiceAreaContextMenus() {
        this.rebuildMapContextMenu();
    }

    /**
     * When the company chose "Fit to my vehicles", frame every positioned
     * vehicle before the first viewport-filtered load. With no positioned
     * vehicles the map stays on the default view resolved by the location
     * service.
     *
     * @return {Boolean} whether the view was fitted
     */
    /**
     * K10: with drivers loaded and none of them online, one chip over the map
     * says so (the map stays) and offers to fit the map to where they were last seen.
     */
    get offlineFleet() {
        if (!this.load.isIdle || this.drivers.length === 0 || this.drivers.some((driver) => driver.online)) {
            return null;
        }

        return { offline: this.drivers.length };
    }

    @action showLastKnownPositions() {
        const bounds = positionedBounds(this.drivers);
        if (!bounds) return false;

        const options = { maxZoom: FIT_VEHICLES_MAX_ZOOM, padding: [40, 40] };
        if (typeof this.mapManager.fitBounds === 'function' && this.mapManager.adapter) {
            this.mapManager.fitBounds(bounds, options);
        } else {
            this.map?.fitBounds?.(bounds, options);
        }

        return true;
    }

    @task *fitToPositionedVehicles() {
        if (!this.mapSettings.fitMapToVehicles || this.abilities.cannot('fleet-ops list vehicle')) {
            return false;
        }

        try {
            const vehicles = yield this.fetch.get('fleet-ops/live/vehicles', { limit: this.liveViewportResourceLimit });
            const bounds = positionedBounds(vehicles);
            if (!bounds) {
                return false;
            }

            const options = { maxZoom: FIT_VEHICLES_MAX_ZOOM, padding: [40, 40], animate: false };
            if (typeof this.mapManager.fitBounds === 'function' && this.mapManager.adapter) {
                this.mapManager.fitBounds(bounds, options);
            } else {
                this.map?.fitBounds?.(bounds, options);
            }

            return true;
        } catch (err) {
            debug('Failed to fit live map to vehicles: ' + err.message);
            return false;
        }
    }

    /** load resources and wait for stuff here and trigger map ready **/
    @task *load() {
        this.#loading = true;
        try {
            // An order opening with the map puts its route in view: that decides where the map is.
            if (!this.mapManager.isMoveExpected) {
                yield this.fitToPositionedVehicles.perform();
            }

            // A map without a size has no area yet (its bounds are a point): wait for it, so
            // the first load asks for what the map shows instead of loading twice.
            yield this.#whenMapSized();
            yield this.mapManager.whenMoved?.();

            // Get initial map bounds for spatial filtering (provider-agnostic)
            const bounds = this.#currentRequestBounds();
            const params = this.#liveViewportRequestParams(bounds);

            const data = yield all([
                this.loadResource.perform('routes'),
                this.loadResource.perform('vehicles', { params }),
                this.loadResource.perform('drivers', { params }),
                this.loadResource.perform('places', { params }),
                this.loadResource.perform('service-areas'),
            ]);
            this.#rememberLoadedViewport(bounds, data.slice(1, 4));

            this.#createMapContextMenu(this.map);
            this.trigger('onLoaded', { map: this.map, data });
            this.ready = true;
        } catch (err) {
            debug('Failed to load live map: ' + err.message);
        }

        // Moves while loading were held back: catch up if the map left the loaded area.
        this.#loading = false;
        if (!this.isDestroying && !this.isDestroyed) {
            this.reloadResourcesInViewport.perform();
        }
    }

    @task({ restartable: true }) *reloadResourcesInViewport() {
        if (!this.map && !this.mapManager.isReady) {
            return;
        }
        if (this.isViewportReloadSuspended) {
            return;
        }
        // The first load reads the bounds once the map is sized and catches up after.
        if (this.#loading) {
            return;
        }

        yield timeout(this.liveViewportReloadDebounceMs);

        if (this.isViewportReloadSuspended || this.#loading) {
            return;
        }

        // Get current map bounds (provider-agnostic)
        const bounds = this.#currentRequestBounds();
        if (!bounds) return;
        if (this.#isInsideLoadedViewport(bounds)) return;
        const params = this.#liveViewportRequestParams(bounds);

        // Reload spatially-filtered resources (drivers, vehicles, places)
        // Orders, routes, and service-areas are not spatially filtered
        try {
            const data = yield all([this.loadResource.perform('vehicles', { params }), this.loadResource.perform('drivers', { params }), this.loadResource.perform('places', { params })]);
            this.#rememberLoadedViewport(bounds, data);
        } catch (err) {
            debug('Failed to reload resources in viewport: ' + err.message);
        }
    }

    @task *loadResource(path, options = {}) {
        // Permissions use the singular resource name (e.g. `fleet-ops list vehicle`), not the plural endpoint path.
        if (this.abilities.cannot(`fleet-ops list ${singularize(path)}`)) return [];

        if (path === 'service-areas') {
            const serviceAreas = yield this.serviceAreaActions.loadAll.perform();
            this.trigger('onServiceAreasLoaded', serviceAreas);
            return serviceAreas;
        }

        const name = camelize(path);
        const callback = `on${capitalize(name)}Loaded`;
        // A compact driver leaves out what the map does not show: the user's permissions and the vehicle's details.
        const params = path === 'drivers' ? { ...options.params, compact: 1 } : (options.params ?? {});
        const url = `fleet-ops/live/${path}`;

        try {
            // Read before it becomes records: a driver's speed and last position time are not on the model.
            const answer = yield this.fetch.get(url, params);
            seedReadings(name, answer);
            const data = this.fetch.normalizeModel?.(answer, singularize(dasherize(name))) ?? answer;

            this.trigger(callback, data);
            this[name] = data;

            if (typeof options.onLoaded === 'function') {
                options.onLoaded(data);
            }

            return data;
        } catch (err) {
            debug('Failed to load resource: ' + err.message);
            if (typeof options.onFailure === 'function') {
                options.onFailure(err);
            }
        }
    }

    isReady() {
        return this.ready === true;
    }

    get shouldUseGoogleMaps() {
        return this.mapSettings.isGoogleMaps;
    }

    async prepareLeafletPlugins() {
        try {
            await ensureLeafletPluginsReady();
            if (!this.isDestroying && !this.isDestroyed) {
                this.leafletPluginsReady = true;
            }
        } catch (error) {
            debug('Failed to prepare Leaflet plugins: ' + error.message);
        }
    }

    /**
     * Get valid zoom level for map initialization
     * @returns {number} Valid zoom level between 1-20
     */
    getValidZoom() {
        const zoom = this.args.zoom;
        // Validate zoom is a valid number within Leaflet bounds (1-20)
        if (typeof zoom === 'number' && !isNaN(zoom) && zoom >= 1 && zoom <= 20) {
            return zoom;
        }
        // The company's default view (or a country centre) suggests its own zoom
        const locationZoom = this.location.getZoom?.();
        if (isZoom(locationZoom)) {
            return locationZoom;
        }
        // Return default zoom of 14 if invalid
        return 14;
    }

    /**
     * Handles a geofence.entered event from the GeofenceEventBus.
     * Briefly highlights the geofence layer on the map to provide visual feedback.
     *
     * @param {Object} event - Normalised geofence event object
     */
    #handleGeofenceEntered(event) {
        debug(`[LiveMap] geofence.entered — driver: ${event.driverName}, geofence: ${event.geofenceName}`);
        this.#flashGeofenceLayer(event.geofenceUuid, '#22c55e'); // green
    }

    /**
     * Handles a geofence.exited event from the GeofenceEventBus.
     * Briefly highlights the geofence layer on the map to provide visual feedback.
     *
     * @param {Object} event - Normalised geofence event object
     */
    #handleGeofenceExited(event) {
        debug(`[LiveMap] geofence.exited — driver: ${event.driverName}, geofence: ${event.geofenceName}`);
        this.#flashGeofenceLayer(event.geofenceUuid, '#ef4444'); // red
    }

    /**
     * Briefly changes the fill colour of a geofence polygon layer on the map
     * to provide visual feedback when a driver enters or exits.
     *
     * @param {string} geofenceUuid - UUID of the zone or service area
     * @param {string} flashColor   - Hex colour to flash
     */
    #flashGeofenceLayer(geofenceUuid, flashColor) {
        if (!geofenceUuid || !this.map) {
            return;
        }

        // Iterate over all Leaflet layers to find the matching geofence polygon
        this.map.eachLayer((layer) => {
            const model = layer._model;
            if (model && model.uuid === geofenceUuid && typeof layer.setStyle === 'function') {
                const originalStyle = {
                    color: layer.options.color,
                    fillColor: layer.options.fillColor,
                    weight: layer.options.weight,
                };

                // Flash to the event colour
                layer.setStyle({ color: flashColor, fillColor: flashColor, weight: 3 });

                // Restore original style after 2 seconds
                setTimeout(() => {
                    if (!layer._map) return; // layer may have been removed
                    layer.setStyle(originalStyle);
                }, 2000);
            }
        });
    }

    /**
     * Handles location updates from the location service
     * @param {Object} coordinates - The new coordinates
     */
    #handleLocationUpdate(coordinates) {
        if (coordinates && typeof coordinates.latitude === 'number' && typeof coordinates.longitude === 'number') {
            this.latitude = coordinates.latitude;
            this.longitude = coordinates.longitude;
            if (isZoom(coordinates.zoom) && !isZoom(this.args.zoom)) {
                this.zoom = coordinates.zoom;
            }

            // Update map position if map is loaded
            if (this.map && this.map.setView) {
                this.map.setView([coordinates.latitude, coordinates.longitude], this.zoom);
            }
        }
    }

    /**
     * Updates coordinates from location service on initialization
     */
    #updateCoordinatesFromLocation() {
        // Initial coordinates are already set via tracked properties
        // This method ensures we have the latest location service values
        this.latitude = this.location.getLatitude();
        this.longitude = this.location.getLongitude();
    }

    #setMap(map) {
        set(map, 'livemap', this);
        this.map = map;
        this.leafletMapManager.setMap(map);
        this.mapManager.setLivemap(this);
        // Also register with the provider-agnostic manager so all services can use it
        this.mapManager.setActiveProvider('leaflet');
        this.mapManager.setMapInstance(map);
        this.universe.trigger('fleet-ops.live-map.loaded', map);
        this.universe.set('component:fleet-ops:live-map', this);
    }

    /**
     * Called when the Google Maps adapter initialises.
     * Registers the adapter as the active provider so all services
     * route through the provider-agnostic MapManagerService.
     *
     * @param {import('../services/map-manager').default} adapter
     */
    #setMapFromAdapter(map) {
        this.map = map;
        this.mapManager.setLivemap(this);
        this.mapManager.setActiveProvider('google');
        this.universe.trigger('fleet-ops.live-map.loaded', map);
        this.universe.set('component:fleet-ops:live-map', this);
    }

    #serializeBoundsForRequest(rawBounds) {
        if (!rawBounds) return null;

        if (isArray(rawBounds) && rawBounds.length === 2) {
            const [[south, west], [north, east]] = rawBounds;
            return [south, west, north, east].every(Number.isFinite) ? [south, west, north, east] : null;
        }

        if (typeof rawBounds.getSouth === 'function') {
            const bounds = [rawBounds.getSouth(), rawBounds.getWest(), rawBounds.getNorth(), rawBounds.getEast()];
            return bounds.every(Number.isFinite) ? bounds : null;
        }

        if (typeof rawBounds.getSouthWest === 'function') {
            const sw = rawBounds.getSouthWest();
            const ne = rawBounds.getNorthEast();
            const bounds = [sw.lat(), sw.lng(), ne.lat(), ne.lng()];
            return bounds.every(Number.isFinite) ? bounds : null;
        }

        return null;
    }

    /** The map's bounds as `[south, west, north, east]`, or null when it has none yet. */
    #currentRequestBounds() {
        const rawBounds = this.mapManager.getBounds?.() ?? (this.map ? this.map.getBounds?.() : null);
        const bounds = this.#serializeBoundsForRequest(rawBounds);
        if (!bounds) return null;

        // A zero-size map reports its centre as its bounds.
        const [south, west, north, east] = bounds;
        return south === north && west === east ? null : bounds;
    }

    /**
     * Resolves once the map has an area to load for. A Leaflet map waits for its
     * container to have a size (telling Leaflet about it); a Google map has no bounds
     * until it first settles, so it waits for its first `idle` with bounds. Anything
     * else (and tests without a container) resolves at once.
     */
    #whenMapSized() {
        const map = this.map;
        const container = typeof map?.getContainer === 'function' ? map.getContainer() : null;
        const hasSize = () => container.clientWidth > 0 && container.clientHeight > 0;
        if (!container) {
            return this.#whenMapHasBounds(map);
        }
        if (typeof ResizeObserver === 'undefined') {
            return Promise.resolve();
        }

        const settle = () => {
            const size = map.getSize?.();
            // Leaflet keeps the size it read last; a container sized since needs telling.
            if (size && (size.x !== container.clientWidth || size.y !== container.clientHeight)) {
                map.invalidateSize?.({ pan: false });
            }
        };

        if (hasSize()) {
            settle();
            return Promise.resolve();
        }

        return new Promise((resolve) => {
            this.#sizeObserver?.disconnect();
            const observer = new ResizeObserver(() => {
                if (!hasSize() || this.isDestroying || this.isDestroyed) return;
                observer.disconnect();
                if (this.#sizeObserver === observer) this.#sizeObserver = null;
                settle();
                resolve();
            });
            this.#sizeObserver = observer;
            observer.observe(container);
        });
    }

    /** A Google map: resolves at its first `idle` that has bounds (at once if it has them). */
    #whenMapHasBounds(map) {
        if (this.#currentRequestBounds() || typeof map?.addListener !== 'function') {
            return Promise.resolve();
        }

        return new Promise((resolve) => {
            this.#idleListener?.remove?.();
            let fallback = null;
            const startFallback = () => {
                if (fallback === null && document.visibilityState !== 'hidden') {
                    fallback = setTimeout(done, this.liveViewportBoundsWaitMs);
                }
            };
            const done = () => {
                listener.remove?.();
                clearTimeout(fallback);
                document.removeEventListener('visibilitychange', startFallback);
                if (this.#idleListener === listener) this.#idleListener = null;
                resolve();
            };
            const listener = map.addListener('idle', () => {
                if (!this.#currentRequestBounds() || this.isDestroying || this.isDestroyed) return;
                done();
            });
            // A map that never settles where it can be seen (a bad key never draws) still loads,
            // unbounded as before, and its first settled view reloads for its area. A hidden tab
            // draws nothing until shown, so the wait starts when it is.
            document.addEventListener('visibilitychange', startFallback);
            startFallback();
            this.#idleListener = listener;
        });
    }

    /**
     * Remember the area a viewport load covered. It counts as complete only when every
     * resource came back whole: one cut off at the limit may be missing records a
     * smaller area inside it would list.
     */
    #rememberLoadedViewport(bounds, results = []) {
        const complete = Boolean(bounds) && results.every((records) => records !== undefined && (records?.length ?? 0) < this.liveViewportResourceLimit);
        this.#loadedViewport = bounds ? { bounds, complete, revision: this.sandbox?.revision } : null;
    }

    /** Whether the area is inside the last complete load, whose records are all still loaded. */
    #isInsideLoadedViewport([south, west, north, east]) {
        const loaded = this.#loadedViewport;
        if (!loaded?.complete || loaded.revision !== this.sandbox?.revision) {
            return false;
        }

        // Records unloaded since (test mode switched, the store emptied) need loading again.
        const records = [...this.drivers, ...this.vehicles, ...this.places];
        if (records.some((record) => record?.isDestroying || record?.isDestroyed)) {
            return false;
        }

        const [loadedSouth, loadedWest, loadedNorth, loadedEast] = loaded.bounds;
        return south >= loadedSouth && west >= loadedWest && north <= loadedNorth && east <= loadedEast;
    }

    /** Follow a marker's record on its socket channel, until the marker goes. */
    #trackMarker(record, marker) {
        if (!record || !marker) return;

        const previous = this.#trackedMarkers.get(marker);
        if (previous && previous !== record) {
            this.movementTracker.untrack(previous, { owner: marker });
        }
        this.#trackedMarkers.set(marker, record);
        this.movementTracker.track(record, { owner: marker });
    }

    #untrackMarker(marker) {
        const record = this.#trackedMarkers.get(marker);
        if (!record) return;

        this.#trackedMarkers.delete(marker);
        this.movementTracker.untrack(record, { owner: marker });
        this.markerCards.remove(record.id);
    }

    /** The marker's card offers what a right-click does, less what its own Open does. */
    @action cardMenuFor({ type, record }) {
        if (type === 'place') {
            return this.#placeMenuItems(record);
        }

        const items = this.mapManager
            .getContextMenuItems(`${type}:${record.public_id}`)
            .filter((item) => !item.isView)
            .map(({ separator, text, cardText, glyph, danger, callback }) => ({ separator, label: cardText ?? text, icon: glyph, danger, fn: callback }));

        // What deletes goes last, apart from the rest.
        return [...items.filter(({ danger }) => !danger), { separator: true }, ...items.filter(({ danger }) => danger)];
    }

    #placeMenuItems(place) {
        return [
            {
                label: this.intl.t('live-map.card.edit-place'),
                icon: 'pencil',
                permission: 'fleet-ops update place',
                fn: () => this.placeActions.panel.edit(place, { useDefaultSaveTask: true }),
            },
            { separator: true },
            { label: this.intl.t('live-map.card.delete-place'), icon: 'trash', danger: true, permission: 'fleet-ops delete place', fn: () => this.placeActions.delete(place) },
        ];
    }

    #liveViewportRequestParams(bounds) {
        return bounds ? { bounds, limit: this.liveViewportResourceLimit } : { limit: this.liveViewportResourceLimit };
    }

    #setResourceLayer(model, layer, options = {}) {
        const type = getModelName(model);
        // A marker added while its layer is hidden or filtered (Layers panel) starts hidden.
        const fleetLayer = FLEET_LAYERS.includes(pluralize(type)) ? pluralize(type) : null;
        const hidden = options.hidden ?? (fleetLayer ? !this.mapLayers.shows(fleetLayer, model) : false);
        // Leaflet backward-compat: keep leafletLayer for existing code
        set(model, 'leafletLayer', layer);
        set(layer, 'record_id', model.id);
        set(layer, 'record_type', type);
        this.leafletLayerVisibilityManager.registerLayer(pluralize(type), layer, { id: model.id, hidden });

        if (type === 'service-area' || type === 'zone') {
            this.mapManager.registerPolygon?.(model.id, layer, { type, hidden });
        } else {
            this.mapManager.registerMarker?.(model.id, layer, { type, hidden });
            // The leaflet visibility manager above only reaches a Leaflet map; this hides it on any.
            if (fleetLayer && hidden) {
                this.mapManager.hideLayer?.(layer);
            }
        }
    }

    #createMapContextMenu(map) {
        const serviceAreas = Array.from(this.serviceAreaActions.serviceAreas ?? []);
        const items = [
            {
                text: this.intl.t('live-map.show-coordinates'),
                callback: this.mapManager.showCoordinates?.bind(this.mapManager) ?? this.leafletMapManager.showCoordinates,
                index: 0,
            },
            {
                text: this.intl.t('live-map.center-map'),
                callback: this.mapManager.centerMap?.bind(this.mapManager) ?? this.leafletMapManager.centerMap,
                index: 1,
            },
            {
                text: this.intl.t('live-map.zoom-in'),
                callback: this.mapManager.zoomIn?.bind(this.mapManager) ?? this.leafletMapManager.zoomIn,
                index: 2,
            },
            {
                text: this.intl.t('live-map.zoom-out'),
                callback: this.mapManager.zoomOut?.bind(this.mapManager) ?? this.leafletMapManager.zoomOut,
                index: 3,
            },
            {
                text: this.intl.t('live-map.toggle-draw-controls'),
                callback: this.geofence.toggleDrawControl.bind(this.geofence),
                index: 4,
            },
            { separator: true },
            {
                text: this.intl.t('live-map.create-new-service'),
                callback: () => this.geofence.createServiceArea(),
                index: 5,
            },
            serviceAreas.length ? { separator: true } : null,
            ...serviceAreas.map((serviceArea, i) => {
                return {
                    text: this.intl.t('live-map.focus-service', { serviceName: this.#resourceDisplayName(serviceArea) }),
                    callback: () => this.geofence.focusServiceArea(serviceArea),
                    index: 6 + i,
                };
            }),
        ].filter(Boolean);

        const registry = this.leafletContextmenuManager.createContextMenu('map', map, items);
        this.universe.trigger('fleet-ops:contextmenu:map:created', registry, this.leafletContextmenuManager);

        return registry;
    }

    #createZoneContextMenu(zone, layer) {
        const zoneName = this.#resourceDisplayName(zone);
        let items = [
            {
                separator: true,
            },
            {
                text: this.intl.t('live-map.edit-zone', { zoneName }),
                cardText: this.intl.t('live-map.card.edit-zone'),
                glyph: 'pencil',
                callback: () => this.geofence.editZoneDetails(zone),
            },
            {
                text: this.intl.t('live-map.edit-boundaries', { resource: zoneName }),
                cardText: this.intl.t('live-map.card.edit-boundaries'),
                glyph: 'draw-polygon',
                callback: () => this.geofence.editZone(zone),
            },
            {
                text: this.intl.t('live-map.delete-zone', { zoneName }),
                cardText: this.intl.t('live-map.card.delete-zone'),
                glyph: 'trash',
                danger: true,
                callback: () => this.geofence.deleteZone(zone),
            },
        ];

        // create contextmenu registry
        const contextmenuRegistry = this.leafletContextmenuManager.createContextMenu(this.#resourceContextKey('zone', zone), layer, items, { zone });
        this.universe.trigger('fleet-ops:contextmenu:zone:created', contextmenuRegistry, this.leafletContextmenuManager);

        return contextmenuRegistry;
    }

    #createServiceAreaContextMenu(serviceArea, layer) {
        const serviceName = this.#resourceDisplayName(serviceArea);
        let items = [
            {
                separator: true,
            },
            {
                text: this.intl.t('live-map.blur-service', { serviceName }),
                cardText: this.intl.t('live-map.card.hide-service'),
                glyph: 'eye-slash',
                callback: () => this.geofence.blurServiceArea(serviceArea),
            },
            {
                text: this.intl.t('live-map.create-zone', { serviceName }),
                cardText: this.intl.t('live-map.card.create-zone'),
                glyph: 'plus',
                callback: () => this.geofence.createZone(serviceArea),
            },
            {
                text: this.intl.t('live-map.edit-service', { serviceName }),
                cardText: this.intl.t('live-map.card.edit-service'),
                glyph: 'pencil',
                callback: () => this.geofence.editServiceAreaDetails(serviceArea),
            },
            {
                text: this.intl.t('live-map.edit-boundaries', { resource: serviceName }),
                cardText: this.intl.t('live-map.card.edit-boundaries'),
                glyph: 'draw-polygon',
                callback: () => this.geofence.editServiceArea(serviceArea),
            },
            {
                text: this.intl.t('live-map.delete-service', { serviceName }),
                cardText: this.intl.t('live-map.card.delete-service'),
                glyph: 'trash',
                danger: true,
                callback: () => this.geofence.deleteServiceArea(serviceArea),
            },
        ];

        // create contextmenu registry
        const contextmenuRegistry = this.leafletContextmenuManager.createContextMenu(this.#resourceContextKey('service-area', serviceArea), layer, items, { serviceArea });
        this.universe.trigger('fleet-ops:contextmenu:service-area:created', contextmenuRegistry, this.leafletContextmenuManager);

        return contextmenuRegistry;
    }

    #resourceContextKey(type, resource) {
        return `${type}:${resource?.public_id ?? resource?.id}`;
    }

    #resourceDisplayName(resource) {
        return resource?.get?.('name') || resource?.name || resource?.display_name || resource?.public_id || resource?.id || '';
    }

    #removeServiceAreaFromMapState(serviceArea, zones = []) {
        const serviceAreaKey = this.#resourceContextKey('service-area', serviceArea);

        zones.forEach((zone) => this.#removeZoneFromMapState(zone));
        this.#removeOverlay(serviceArea);
        this.leafletContextmenuManager.removeContextMenu(serviceAreaKey);
    }

    #removeZoneFromMapState(zone) {
        const zoneKey = this.#resourceContextKey('zone', zone);

        this.#removeOverlay(zone);
        this.leafletContextmenuManager.removeContextMenu(zoneKey);
    }

    #removeOverlay(resource) {
        if (!resource?.id) {
            return;
        }

        this.markerCards.remove(resource.id);
        this.mapManager.removeOverlay?.(resource.id);

        const layer = resource?.leafletLayer;
        if (layer) {
            this.mapManager.removeLayer?.(layer);
        }
    }

    #refreshResourceContextMenus() {
        for (const serviceArea of Array.from(this.serviceAreaActions.serviceAreas ?? [])) {
            const serviceAreaLayer = this.mapManager.getOverlay(serviceArea?.id) ?? serviceArea?.leafletLayer;
            if (serviceAreaLayer) {
                this.#createServiceAreaContextMenu(serviceArea, serviceAreaLayer);
            }

            for (const zone of Array.from(serviceArea?.zones ?? [])) {
                const zoneLayer = this.mapManager.getOverlay(zone?.id) ?? zone?.leafletLayer;
                if (zoneLayer) {
                    this.#createZoneContextMenu(zone, zoneLayer);
                }
            }
        }
    }

    #pruneResourceContextMenus() {
        const activeServiceAreaKeys = new Set();
        const activeZoneKeys = new Set();

        for (const serviceArea of Array.from(this.serviceAreaActions.serviceAreas ?? [])) {
            activeServiceAreaKeys.add(this.#resourceContextKey('service-area', serviceArea));

            for (const zone of Array.from(serviceArea?.zones ?? [])) {
                activeZoneKeys.add(this.#resourceContextKey('zone', zone));
            }
        }

        for (const registry of Object.values(this.leafletContextmenuManager.contextMenuRegistry ?? {})) {
            if (registry?.serviceArea && !activeServiceAreaKeys.has(this.#resourceContextKey('service-area', registry.serviceArea))) {
                this.leafletContextmenuManager.removeContextMenu(this.#resourceContextKey('service-area', registry.serviceArea));
            }

            if (registry?.zone && !activeZoneKeys.has(this.#resourceContextKey('zone', registry.zone))) {
                this.leafletContextmenuManager.removeContextMenu(this.#resourceContextKey('zone', registry.zone));
            }
        }
    }

    /** Whether the user may do what a marker's menu item does. */
    #allows({ permission }) {
        return !permission || !this.abilities.cannot(permission);
    }

    #createDriverContextMenu(driver, layer) {
        let items = [
            {
                separator: true,
            },
            {
                isView: true,
                text: this.intl.t('live-map.view-driver', { driverName: driver.name }),
                callback: () => this.driverActions.panel.view(driver),
            },
            {
                text: this.intl.t('live-map.edit-driver', { driverName: driver.name }),
                cardText: this.intl.t('live-map.card.edit-driver'),
                glyph: 'pencil',
                permission: 'fleet-ops update driver',
                callback: () => this.driverActions.panel.edit(driver, { useDefaultSaveTask: true }),
            },
            {
                text: this.intl.t('live-map.delete-driver', { driverName: driver.name }),
                cardText: this.intl.t('live-map.card.delete-driver'),
                glyph: 'trash',
                danger: true,
                permission: 'fleet-ops delete driver',
                callback: () => this.driverActions.delete(driver),
            },
            ...(driver.vehicle_uuid
                ? [
                      {
                          text: this.intl.t('live-map.view-vehicle-for', { driverName: driver.name }),
                          cardText: this.intl.t('live-map.card.view-vehicle'),
                          glyph: 'truck',
                          permission: 'fleet-ops view vehicle',
                          callback: () => this.vehicleActions.panel.view(driver.vehicle),
                      },
                  ]
                : []),
        ].filter((item) => this.#allows(item));

        // append items from universe registry
        const registeredContextMenuItems = this.menuService.getMenuItems('fleet-ops:contextmenu:driver');
        if (isArray(registeredContextMenuItems)) {
            items = [
                ...items,
                ...registeredContextMenuItems.map((menuItem) => {
                    return {
                        text: menuItem.title,
                        callback: () => {
                            const callbackContext = {
                                driver,
                                layer,
                                contextmenuService: this.leafletContextmenuManager,
                                menuItem,
                            };
                            return menuItem.onClick(callbackContext);
                        },
                    };
                }),
            ];
        }

        // create contextmenu registry
        const contextmenuRegistry = this.leafletContextmenuManager.createContextMenu(`driver:${driver.public_id}`, layer, items, { driver });
        this.universe.trigger('fleet-ops:contextmenu:driver:created', contextmenuRegistry, this.leafletContextmenuManager);

        return contextmenuRegistry;
    }

    #createVehicleContextMenu(vehicle, layer) {
        let items = [
            {
                separator: true,
            },
            {
                isView: true,
                text: this.intl.t('live-map.view-vehicle', { vehicleName: vehicle.displayName }),
                callback: () => this.vehicleActions.panel.view(vehicle),
            },
            {
                text: this.intl.t('live-map.edit-vehicle', { vehicleName: vehicle.displayName }),
                cardText: this.intl.t('live-map.card.edit-vehicle'),
                glyph: 'pencil',
                permission: 'fleet-ops update vehicle',
                callback: () => this.vehicleActions.panel.edit(vehicle, { useDefaultSaveTask: true }),
            },
            {
                text: this.intl.t('live-map.delete-vehicle', { vehicleName: vehicle.displayName }),
                cardText: this.intl.t('live-map.card.delete-vehicle'),
                glyph: 'trash',
                danger: true,
                permission: 'fleet-ops delete vehicle',
                callback: () => this.vehicleActions.delete(vehicle),
            },
        ].filter((item) => this.#allows(item));

        // append items from universe registry
        const registeredContextMenuItems = this.menuService.getMenuItems('fleet-ops:contextmenu:vehicle');
        if (isArray(registeredContextMenuItems)) {
            items = [
                ...items,
                ...registeredContextMenuItems.map((menuItem) => {
                    return {
                        text: menuItem.title,
                        callback: () => {
                            const callbackContext = {
                                vehicle,
                                layer,
                                contextmenuService: this.leafletContextmenuManager,
                                menuItem,
                            };
                            return menuItem.onClick(callbackContext);
                        },
                    };
                }),
            ];
        }

        // create contextmenu registry
        const contextmenuRegistry = this.leafletContextmenuManager.createContextMenu(`vehicle:${vehicle.public_id}`, layer, items, { vehicle });
        this.universe.trigger('fleet-ops:contextmenu:vehicle:created', contextmenuRegistry, this.leafletContextmenuManager);

        return contextmenuRegistry;
    }
}
