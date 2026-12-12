/**
 * GeofenceService
 *
 * Refactored to use the provider-agnostic MapManagerService for all map
 * interactions (drawing, fitBounds, showDrawControl, etc.).
 *
 */
import Service, { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { debug } from '@ember/debug';
import { dasherize } from '@ember/string';
import { later, cancel } from '@ember/runloop';
import toMultiPolygon from '../utils/to-multi-polygon';

/** How long an edit started away from the map waits for the area's layer to be drawn. */
const LAYER_WAIT_MS = 6000;

export default class GeofenceService extends Service {
    @service mapManager;
    @service hostRouter;
    @service store;
    @service modalsManager;
    @service serviceAreas;
    @service serviceAreaActions;
    @service zoneActions;
    @service notifications;
    @service intl;
    _draftSession = null;
    _draftCreatedHandler = null;

    /** Callers waiting for a service area's or zone's layer, by record id. */
    #layerWaiters = new Map();

    /** Called with each deleted service area or zone, so a live map can drop its layers. */
    #removalListeners = new Set();

    /**
     * What is being drawn, while a service area or zone is drawn: `{ mode, serviceArea }`,
     * `serviceArea` being the area a zone is drawn inside. The canvas "Service areas"
     * panel (E1) shows while it is set.
     */
    @tracked drawing = null;

    /** Ids of the service areas and zones hidden on the map, so the panel can show their state. */
    @tracked hiddenIds = [];

    get isDrawing() {
        return this.drawing !== null;
    }

    /** Ends a drawing under way, the draft and drawing bar with it. */
    @action cancelDrawing() {
        if (this._draftSession) {
            this.#resetDraftSession({ hideControl: true, removeDraft: true });
        }
    }

    isHidden(model) {
        return Boolean(model?.id) && this.hiddenIds.includes(model.id);
    }

    @action toggleServiceAreaVisibility(serviceArea) {
        if (this.isHidden(serviceArea)) {
            this.#showServiceArea(serviceArea);
        } else {
            this.#hideServiceArea(serviceArea);
        }
    }

    @action toggleZoneVisibility(zone) {
        if (this.isHidden(zone)) {
            this.#showZone(zone);
        } else {
            this.#hideZone(zone);
        }
    }

    @action createServiceArea() {
        this.#startDraftSession('service-area', {
            prompt: this.intl.t('geofence.prompts.use-draw-controls-create-service-area'),
            hint: this.intl.t('geofence.prompts.draw-service-area-hint'),
        });
    }

    @action createZone(serviceArea) {
        if (serviceArea.leafletCoordinates) {
            this.mapManager.fitBounds(serviceArea.leafletCoordinates, { paddingBottomRight: [300, 0], maxZoom: 15, animate: true });
        }

        this.#startDraftSession('zone', {
            serviceArea,
            prompt: this.intl.t('geofence.prompts.use-draw-controls-create-zone'),
            hint: this.intl.t('geofence.prompts.draw-zone-hint', { name: serviceArea.name }),
        });
    }

    @action toggleDrawControl() {
        if (this._draftSession) {
            this.#resetDraftSession({ hideControl: true, removeDraft: true });
            return;
        }

        this.#startDraftSession('generic', {
            prompt: this.intl.t('geofence.prompts.use-draw-controls-create-service-area'),
            hint: this.intl.t('geofence.prompts.draw-service-area-hint'),
        });
    }

    /** Edits a service area's name, type, colours and triggers in the resource modal. */
    @action editServiceAreaDetails(serviceArea) {
        return this.serviceAreaActions.modal.edit(serviceArea, {}, { refresh: false, callback: () => this.#touchServiceAreas() });
    }

    /** Edits a zone's name, colours and triggers in the resource modal. */
    @action editZoneDetails(zone) {
        return this.zoneActions.modal.edit(zone, {}, { refresh: false, callback: () => this.#touchServiceAreas() });
    }

    /** Asks to delete a service area; once deleted, its zones and layers leave the map and the lists. */
    @action deleteServiceArea(serviceArea, options = {}) {
        const zones = Array.from(serviceArea?.zones ?? []);
        return this.serviceAreaActions.delete(serviceArea, options, { refresh: false, callback: () => this.#didRemove(serviceArea, zones) });
    }

    /** Asks to delete a zone; once deleted, it leaves the map and its service area. */
    @action deleteZone(zone, options = {}) {
        return this.zoneActions.delete(zone, options, { refresh: false, callback: () => this.#didRemove(zone) });
    }

    /**
     * Registers `listener(record, zones)` for deleted service areas and zones (`zones` is
     * empty for a zone). Returns the function that unregisters it.
     */
    onRemoved(listener) {
        this.#removalListeners.add(listener);
        return () => this.#removalListeners.delete(listener);
    }

    /**
     * The live map drew a service area's or zone's layer. Layers are drawn hidden, so the
     * panels show them hidden until they are focused or shown; an edit waiting for the
     * layer goes on.
     */
    layerAdded(model, { hidden = true } = {}) {
        if (!model?.id) return;
        if (hidden) {
            this.markHidden([model], true);
        }

        const waiters = this.#layerWaiters.get(model.id);
        if (waiters) {
            this.#layerWaiters.delete(model.id);
            const layer = this.#layerOf(model);
            waiters.forEach((resolve) => resolve(layer));
        }
    }

    /** Reshapes a service area's boundary on the map, going to the map first from elsewhere. */
    @action async editServiceArea(serviceArea) {
        const resource = this.intl.t('resource.service-area');
        const layer = await this.#prepareBoundaryEdit(serviceArea, resource);
        if (!layer) return;

        try {
            const result = await this.#editPolygonLayer(layer, { focusBounds: serviceArea.leafletCoordinates, name: serviceArea.name });

            if (result?.type === 'edited') {
                const border = toMultiPolygon(result.geoJson ?? result.toGeoJSON?.());
                serviceArea.set('border', border);
                await serviceArea.save?.();

                this.notifications.success(this.intl.t('geofence.prompts.resource-boundaries-updated', { resource }));
            } else if (!this.#hasDrawHints) {
                this.notifications.info(this.intl.t('geofence.prompts.edit-canceled'));
            }
        } catch (e) {
            debug(`editServiceArea error: ${e?.message ?? e}`);
            serviceArea.rollbackAttributes?.();
            this.notifications.serverError?.(e) || this.notifications.error?.(this.intl.t('geofence.prompts.failed-to-update-resource', { resource }));
        }
    }

    /** Reshapes a zone's boundary on the map, going to the map first from elsewhere. */
    @action async editZone(zone) {
        const resource = this.intl.t('resource.zone');
        const layer = await this.#prepareBoundaryEdit(zone, resource);
        if (!layer) return;

        try {
            const result = await this.#editPolygonLayer(layer, { focusBounds: zone.leafletCoordinates, name: zone.name });

            if (result?.type === 'edited') {
                const border = result.geoJson ?? result.toGeoJSON?.();
                zone.set('border', border);
                await zone.save?.();

                this.notifications.success(this.intl.t('geofence.prompts.resource-boundaries-updated', { resource }));
            } else if (!this.#hasDrawHints) {
                this.notifications.info(this.intl.t('geofence.prompts.edit-canceled'));
            }
        } catch (e) {
            debug(`editZone error: ${e?.message ?? e}`);
            zone.rollbackAttributes?.();
            this.notifications.serverError?.(e) || this.notifications.error?.(this.intl.t('geofence.prompts.failed-to-update-resource', { resource }));
        }
    }

    /**
     * Brings the map up when the edit starts elsewhere (a details panel), waits for the
     * record's layer, and shows it pinned so a sync cannot hide it mid-edit.
     */
    async #prepareBoundaryEdit(model, resource) {
        // A boundary edit takes the map from a drawing under way, as one drawing does from another.
        this.cancelDrawing();
        await this.#showMap();

        const layer = await this.#waitForLayer(model);
        if (!layer) {
            this.notifications.info(this.intl.t('geofence.prompts.no-layer-found-for-resource', { resource }));
            return null;
        }

        if (this.isZone(model)) {
            this.#showZone(model, { pin: true });
        } else {
            this.#showServiceArea(model, { pin: true });
        }

        if (!this.#hasDrawHints) {
            this.notifications.info(this.intl.t('geofence.prompts.editing-enabled'));
        }

        return layer;
    }

    /** Goes to the live map when the orders map is not the page on screen. */
    async #showMap() {
        const route = this.hostRouter.currentRouteName ?? '';
        const layout = this.hostRouter.currentRoute?.queryParams?.layout;
        // The orders map is `operations.orders.index` and its child `.index`; a sheet over it is a deeper child.
        if (/\.operations\.orders\.index(\.|$)/.test(route) && (!layout || layout === 'map')) {
            return;
        }

        try {
            await this.serviceAreaActions.transitionTo('operations.orders.index', { queryParams: { layout: 'map' } });
        } catch (e) {
            debug(`Unable to open the live map: ${e?.message ?? e}`);
        }
    }

    #layerOf(model) {
        return this.mapManager.getOverlay(model?.id) ?? model?.leafletLayer ?? null;
    }

    #waitForLayer(model) {
        const layer = this.#layerOf(model);
        if (layer || !model?.id) {
            return Promise.resolve(layer);
        }

        return new Promise((resolve) => {
            const waiters = this.#layerWaiters.get(model.id) ?? [];
            const timer = later(
                this,
                () => {
                    const rest = (this.#layerWaiters.get(model.id) ?? []).filter((waiter) => waiter !== settle);
                    if (rest.length) {
                        this.#layerWaiters.set(model.id, rest);
                    } else {
                        this.#layerWaiters.delete(model.id);
                    }
                    resolve(this.#layerOf(model));
                },
                LAYER_WAIT_MS
            );
            const settle = (found) => {
                cancel(timer);
                resolve(found);
            };
            this.#layerWaiters.set(model.id, [...waiters, settle]);
        });
    }

    /** Whether the map's drawing bar carries its own prompt, so no toast is needed (or wanted over it). */
    get #hasDrawHints() {
        return Boolean(this.mapManager.adapter?.supportsDrawHints);
    }

    isZone(model) {
        const name = model?.constructor?.modelName ?? model?._internalModel?.modelName;
        return name === 'zone';
    }

    #didRemove(model, zones = []) {
        this.markHidden([model, ...zones], false);
        for (const listener of this.#removalListeners) {
            try {
                listener(model, zones);
            } catch (e) {
                debug(`geofence removal listener failed: ${e?.message ?? e}`);
            }
        }
        // The lists read `serviceAreas`; a fresh array re-renders them without the record.
        if (this.isZone(model)) {
            this.#forgetZone(model);
        } else {
            this.serviceAreaActions.serviceAreas = Array.from(this.serviceAreaActions.serviceAreas ?? []).filter((candidate) => candidate?.id !== model?.id);
        }
    }

    #forgetZone(zone) {
        for (const serviceArea of Array.from(this.serviceAreaActions.serviceAreas ?? [])) {
            const zones = serviceArea?.zones;
            if (!zones) continue;

            const current = Array.from(zones);
            if (current.some((candidate) => candidate?.id === zone?.id)) {
                if (typeof zones.removeObject === 'function') {
                    zones.removeObject(zone);
                } else {
                    serviceArea.set?.(
                        'zones',
                        current.filter((candidate) => candidate?.id !== zone?.id)
                    );
                }
                break;
            }
        }
        this.#touchServiceAreas();
    }

    #touchServiceAreas() {
        this.serviceAreaActions.serviceAreas = Array.from(this.serviceAreaActions.serviceAreas ?? []);
    }

    @action showAllServiceAreas() {
        this.serviceAreaActions.serviceAreas.forEach((serviceArea) => {
            this.#showServiceArea(serviceArea);
        });
    }

    @action hideAllServiceAreas() {
        this.serviceAreaActions.serviceAreas.forEach((serviceArea) => {
            this.#hideServiceArea(serviceArea);
        });
    }

    @action focusServiceArea(serviceArea) {
        this.#showServiceArea(serviceArea, { pin: true });
        if (serviceArea.leafletCoordinates) {
            this.mapManager.fitBounds(serviceArea.leafletCoordinates, { paddingBottomRight: [0, 0], maxZoom: 15, animate: true });
        }
    }

    @action blurServiceArea(serviceArea) {
        this.#showServiceArea(serviceArea, { pin: false });
        this.#hideServiceArea(serviceArea);
    }

    @action focusZone(zone) {
        this.#showZone(zone, { pin: true });
        if (zone.leafletCoordinates) {
            this.mapManager.fitBounds(zone.leafletCoordinates, { paddingBottomRight: [0, 0], maxZoom: 15, animate: true });
        }
    }

    #startDraftSession(mode, { serviceArea = null, prompt = null, hint = null } = {}) {
        this.#resetDraftSession();

        // A drawing bar with its own prompt says what to draw; a toast would sit over it.
        if (prompt && !this.#hasDrawHints) {
            this.notifications.info(prompt);
        }

        this._draftSession = {
            mode,
            serviceArea,
            draftLayer: null,
        };
        this.drawing = { mode, serviceArea };

        this.mapManager.showDrawControl({
            tools: ['polygon', 'circle', 'rectangle'],
            allowEdit: true,
            allowDelete: true,
            defaultMode: null,
            hint,
            cancelText: this.intl.t('common.cancel'),
            onCancel: () => this.#resetDraftSession({ hideControl: true, removeDraft: true }),
        });

        this._draftCreatedHandler = (payload) => {
            this.#handleDraftCreated(payload);
        };

        this.mapManager.on('draw:created', this._draftCreatedHandler);
    }

    #handleDraftCreated({ layer, geoJson }) {
        if (!this._draftSession) return;

        this._draftSession.draftLayer = layer;
        this.mapManager.off('draw:created', this._draftCreatedHandler);
        this._draftCreatedHandler = null;

        if (this._draftSession.mode === 'service-area') {
            const border = toMultiPolygon(geoJson);
            this.serviceAreaActions.modal.create(
                { border },
                {
                    decline: (modal) => {
                        this.#resetDraftSession({ hideControl: true, removeDraft: true });
                        modal.done?.();
                    },
                },
                {
                    callback: (serviceArea) => {
                        this.#finishDraftSave((draftLayer) => {
                            this.#reloadThenFocusServiceArea(serviceArea, { draftLayer });
                        });
                    },
                    refresh: false,
                }
            );
            return;
        }

        if (this._draftSession.mode === 'zone') {
            const serviceArea = this._draftSession.serviceArea;
            this.zoneActions.modal.create(
                { border: geoJson, service_area: serviceArea },
                {
                    decline: (modal) => {
                        this.#resetDraftSession({ hideControl: true, removeDraft: true });
                        modal.done?.();
                    },
                },
                {
                    callback: (zone) => {
                        this.#finishDraftSave((draftLayer) => {
                            this.#reloadThenFocusZone(serviceArea, zone, { draftLayer });
                        });
                    },
                    refresh: false,
                }
            );
            return;
        }

        this.#openGenericLayerModal(geoJson);
    }

    #openGenericLayerModal(geoJson) {
        this.modalsManager.show('modals/map-layer-form', {
            title: 'Create new Layer',
            modalClass: 'flb-resource-modal',
            acceptButtonText: 'Create',
            acceptButtonIcon: 'magic',
            declineButtonIcon: 'times',
            declineButtonIconPrefix: 'fas',
            layerTypes: ['Service Area', 'Zone'],
            selectedLayerType: 'Service Area',
            serviceAreaTypes: this.serviceAreas.serviceAreaTypes,
            layerOptions: {
                trigger_on_entry: false,
                trigger_on_exit: false,
                dwell_threshold_minutes: null,
                speed_limit_kmh: null,
                description: null,
            },
            confirm: (modal) => {
                modal.startLoading();

                const selectedLayerType = modal.getOption('selectedLayerType');
                const layerOptions = modal.getOption('layerOptions') ?? {};
                const selectedServiceArea = layerOptions.service_area;

                if (selectedLayerType === 'Zone' && !selectedServiceArea) {
                    this.notifications.error('Service Area required to create Zone!');
                    modal.stopLoading?.();
                    return;
                }

                const record = this.store.createRecord(dasherize(selectedLayerType), layerOptions);

                if (selectedLayerType === 'Service Area') {
                    record.setProperties({
                        border: toMultiPolygon(geoJson),
                        status: 'active',
                    });
                } else {
                    record.setProperties({
                        border: geoJson,
                        service_area: selectedServiceArea,
                    });
                }

                return record.save().then((savedRecord) => {
                    if (selectedLayerType === 'Service Area') {
                        this.#finishDraftSave((draftLayer) => {
                            this.#reloadThenFocusServiceArea(savedRecord, { draftLayer });
                        });
                    } else {
                        this.#finishDraftSave((draftLayer) => {
                            this.#reloadThenFocusZone(selectedServiceArea, savedRecord, { draftLayer });
                        });
                    }

                    return savedRecord;
                });
            },
            decline: (modal) => {
                this.#resetDraftSession({ hideControl: true, removeDraft: true });
                modal.done?.();
            },
        });
    }

    #resetDraftSession({ hideControl = false, removeDraft = false } = {}) {
        if (this._draftCreatedHandler) {
            this.mapManager.off('draw:created', this._draftCreatedHandler);
            this._draftCreatedHandler = null;
        }

        const draftLayer = this._draftSession?.draftLayer;
        if (removeDraft && draftLayer) {
            this.mapManager.removeLayer(draftLayer);
        }

        if (hideControl) {
            this.mapManager.hideDrawControl();
        }

        this._draftSession = null;
        if (this.drawing) {
            this.drawing = null;
        }
    }

    #finishDraftSave(callback) {
        const draftLayer = this._draftSession?.draftLayer ?? null;
        callback?.(draftLayer);
        this.#resetDraftSession({ hideControl: true, removeDraft: false });
    }

    async #editPolygonLayer(originalLayer, { focusBounds = null, name = '' } = {}) {
        return this.mapManager.editPolygon(originalLayer, {
            focusBounds,
            hint: this.intl.t('geofence.prompts.edit-boundary-hint', { name }),
            saveText: this.intl.t('common.save'),
            cancelText: this.intl.t('common.cancel'),
        });
    }

    markHidden(models, hidden) {
        const ids = models.map((model) => model?.id).filter(Boolean);
        const rest = this.hiddenIds.filter((id) => !ids.includes(id));
        this.hiddenIds = hidden ? [...rest, ...ids] : rest;
    }

    #hideZone(zone) {
        const overlay = this.mapManager.getOverlay(zone.id);
        const layer = zone?.leafletLayer;
        this.#setLayerPinned(layer ?? overlay, false);
        if (overlay) {
            this.mapManager.hidePolygon(zone.id);
        }
        if (layer && layer !== overlay) {
            this.mapManager.hideLayer?.(layer);
        }
        this.markHidden([zone], true);
    }

    #showZone(zone, { pin = false } = {}) {
        this.markHidden([zone], false);
        const overlay = this.mapManager.getOverlay(zone.id);
        const layer = overlay ?? zone?.leafletLayer ?? null;
        this.#setLayerPinned(layer, pin);
        if (overlay) {
            this.mapManager.showPolygon(zone.id);
        } else if (layer) {
            this.mapManager.showLayer?.(layer);
        }
    }

    #includeServiceArea(serviceArea) {
        if (!serviceArea?.id) return;

        const currentServiceAreas = this.serviceAreaActions.serviceAreas;
        if (!currentServiceAreas) {
            this.serviceAreaActions.serviceAreas = [serviceArea];
            return;
        }

        const serviceAreas = Array.from(currentServiceAreas);
        const exists = serviceAreas.some((existingServiceArea) => existingServiceArea?.id === serviceArea.id);
        if (exists) return;

        this.serviceAreaActions.serviceAreas = [...serviceAreas, serviceArea];
    }

    #includeZone(serviceArea, zone) {
        if (!serviceArea?.id || !zone?.id) return;

        const zones = serviceArea.zones;
        if (!zones) {
            serviceArea.set?.('zones', [zone]);
            this.serviceAreaActions.serviceAreas = Array.from(this.serviceAreaActions.serviceAreas ?? []);
            return;
        }

        const exists = Array.from(zones).some((existingZone) => existingZone?.id === zone.id);
        if (exists) return;

        if (typeof zones.pushObject === 'function') {
            zones.pushObject(zone);
        } else if (typeof zones.addObject === 'function') {
            zones.addObject(zone);
        } else if (typeof zones.push === 'function') {
            zones.push(zone);
        }

        this.serviceAreaActions.serviceAreas = Array.from(this.serviceAreaActions.serviceAreas ?? []);
    }

    #reloadThenFocusServiceArea(serviceArea, options = {}) {
        this.#reloadServiceAreas()
            .then((serviceAreas) => {
                const canonicalServiceArea = this.#findResource(serviceAreas, serviceArea) ?? serviceArea;
                this.#focusServiceAreaAfterCreate(canonicalServiceArea, options);
            })
            .catch(() => {
                this.#includeServiceArea(serviceArea);
                this.#focusServiceAreaAfterCreate(serviceArea, options);
            });
    }

    #reloadThenFocusZone(serviceArea, zone, options = {}) {
        this.#reloadServiceAreas()
            .then((serviceAreas) => {
                const canonicalServiceArea = this.#findResource(serviceAreas, serviceArea) ?? serviceArea;
                const canonicalZone = this.#findResource(canonicalServiceArea?.zones, zone) ?? zone;
                this.#focusZoneAfterCreate(canonicalZone, options);
            })
            .catch(() => {
                this.#includeZone(serviceArea, zone);
                this.#focusZoneAfterCreate(zone, options);
            });
    }

    #reloadServiceAreas() {
        return Promise.resolve(this.serviceAreaActions.loadAll.perform()).then(() => this.serviceAreaActions.serviceAreas ?? []);
    }

    #findResource(resources, resource) {
        if (!resource || !resources) return null;

        const resourceId = resource.id ?? resource.public_id;
        const publicId = resource.public_id ?? resource.id;

        return (
            Array.from(resources).find((candidate) => {
                return candidate?.id === resourceId || candidate?.id === publicId || candidate?.public_id === publicId || candidate?.public_id === resourceId;
            }) ?? null
        );
    }

    #focusServiceAreaAfterCreate(serviceArea, options = {}) {
        this.#focusWhenReady([serviceArea], () => this.focusServiceArea(serviceArea), options);
    }

    #focusZoneAfterCreate(zone, options = {}) {
        this.#focusWhenReady([zone], () => this.focusZone(zone), options);
    }

    #focusWhenReady(models, focus, { attempts = 60, delay = 100, draftLayer = null } = {}) {
        const overlays = models
            .map((model) => {
                const overlay = this.mapManager.getOverlay(model?.id);
                if (overlay) {
                    return overlay;
                }

                return model?.leafletLayer === draftLayer ? null : model?.leafletLayer;
            })
            .filter(Boolean);
        const allRegistered = overlays.length === models.length;

        if (allRegistered || attempts <= 0) {
            focus();
            if (draftLayer && !draftLayer.__removedAfterCreate && !overlays.includes(draftLayer)) {
                draftLayer.__removedAfterCreate = true;
                this.mapManager.removeLayer(draftLayer);
            }
            return;
        }

        later(this, () => this.#focusWhenReady(models, focus, { attempts: attempts - 1, delay, draftLayer }), delay);
    }

    #showServiceArea(serviceArea, { pin = false } = {}) {
        this.markHidden([serviceArea, ...(serviceArea.zones ?? [])], false);
        [serviceArea, ...(serviceArea.zones ?? [])].forEach((model) => {
            const overlay = this.mapManager.getOverlay(model.id);
            const layer = overlay ?? model?.leafletLayer ?? null;
            this.#setLayerPinned(layer, pin);
            if (overlay) {
                this.mapManager.showPolygon(model.id);
            } else if (layer) {
                this.mapManager.showLayer?.(layer);
            }
        });
    }

    #hideServiceArea(serviceArea) {
        this.markHidden([serviceArea, ...(serviceArea.zones ?? [])], true);
        [serviceArea, ...(serviceArea.zones ?? [])].forEach((model) => {
            const overlay = this.mapManager.getOverlay(model.id);
            const layer = model?.leafletLayer;

            this.#setLayerPinned(layer ?? overlay, false);
            if (overlay) {
                this.mapManager.hidePolygon(model.id);
            }

            if (layer && layer !== overlay) {
                this.mapManager.hideLayer?.(layer);
            }
        });
    }

    #setLayerPinned(layer, pinned = false) {
        if (!layer) return;
        layer.__pinnedByFocus = pinned;
    }
}
