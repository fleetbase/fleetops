import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

module('Unit | Service | geofence', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        class MapManagerStubService extends Service {
            shownConfig = null;
            drawCreatedHandler = null;
            shownPolygons = [];
            overlays = new Map();
            removedLayers = [];
            shownLayers = [];
            registeredPolygons = [];

            showDrawControl(config = {}) {
                this.shownConfig = config;
            }

            on(event, handler) {
                if (event === 'draw:created') {
                    this.drawCreatedHandler = handler;
                }
            }

            off(event, handler) {
                if (event === 'draw:created' && this.drawCreatedHandler === handler) {
                    this.drawCreatedHandler = null;
                }
            }

            hideDrawControl() {}
            removeLayer(layer) {
                this.removedLayers.push(layer);
            }
            showPolygon(id) {
                this.shownPolygons.push(id);
            }
            showLayer(layer) {
                this.shownLayers.push(layer);
            }
            registerPolygon(id, layer, meta) {
                this.registeredPolygons.push({ id, layer, meta });
                this.overlays.set(id, layer);
                return layer;
            }
            hidePolygon() {}
            fitBounds() {}
            editPolygon() {
                return Promise.resolve({ type: 'unsupported' });
            }
            getOverlay(id) {
                return this.overlays.get(id) ?? null;
            }
        }

        class ServiceAreaActionsStubService extends Service {
            serviceAreas = [];
            loadAll = {
                perform: () => Promise.resolve(this.serviceAreas),
            };
            modal = {
                create: (attrs, options, saveOptions) => {
                    this.createdAttrs = attrs;
                    this.createOptions = options;
                    this.saveOptions = saveOptions;
                },
            };
        }

        class ZoneActionsStubService extends Service {
            modal = {
                create: (attrs, options, saveOptions) => {
                    this.createdAttrs = attrs;
                    this.createOptions = options;
                    this.saveOptions = saveOptions;
                },
            };
        }

        class NotificationsStubService extends Service {
            info() {}
            success() {}
        }

        class IntlStubService extends Service {
            t(key) {
                return key;
            }
        }

        this.owner.register('service:map-manager', MapManagerStubService);
        this.owner.register('service:service-area-actions', ServiceAreaActionsStubService);
        this.owner.register('service:zone-actions', ZoneActionsStubService);
        this.owner.register('service:notifications', NotificationsStubService);
        this.owner.register('service:intl', IntlStubService);
        this.owner.register(
            'service:host-router',
            class extends Service {
                currentRouteName = 'console.fleet-ops.operations.orders.index.index';
                currentRoute = { queryParams: { layout: 'map' } };
            }
        );
    });

    test('it exists', function (assert) {
        let service = this.owner.lookup('service:geofence');
        assert.ok(service);
    });

    test('createServiceArea uses the agnostic draw-control flow', function (assert) {
        const service = this.owner.lookup('service:geofence');
        const mapManager = this.owner.lookup('service:map-manager');
        const serviceAreaActions = this.owner.lookup('service:service-area-actions');

        service.createServiceArea();
        mapManager.drawCreatedHandler({
            geoJson: {
                type: 'Polygon',
                coordinates: [
                    [
                        [0, 0],
                        [1, 0],
                        [1, 1],
                        [0, 0],
                    ],
                ],
            },
        });

        assert.deepEqual(mapManager.shownConfig.tools, ['polygon', 'circle', 'rectangle']);
        assert.strictEqual(serviceAreaActions.createdAttrs.border.type, 'MultiPolygon');
    });

    test('the drawing is known while an area or zone is drawn, and ends with it', function (assert) {
        const service = this.owner.lookup('service:geofence');
        const mapManager = this.owner.lookup('service:map-manager');
        const serviceArea = { id: 'sa_1', name: 'Central' };
        let hidden = 0;
        mapManager.hideDrawControl = () => hidden++;

        assert.false(service.isDrawing);

        service.createServiceArea();
        assert.deepEqual(service.drawing, { mode: 'service-area', serviceArea: null });

        service.createZone(serviceArea);
        assert.strictEqual(service.drawing.mode, 'zone', 'one drawing replaces another');
        assert.strictEqual(service.drawing.serviceArea, serviceArea);

        mapManager.shownConfig.onCancel();
        assert.false(service.isDrawing, 'the bar cancels it');
        assert.strictEqual(hidden, 1);

        service.createServiceArea();
        service.cancelDrawing();
        assert.false(service.isDrawing, 'leaving the map cancels it');
        assert.strictEqual(hidden, 2);
        assert.strictEqual(mapManager.drawCreatedHandler, null);

        service.cancelDrawing();
        assert.strictEqual(hidden, 2, 'with nothing drawn there is nothing to cancel');
    });

    test('a drawing declined in its form ends; a boundary edit ends a drawing too', async function (assert) {
        const service = this.owner.lookup('service:geofence');
        const mapManager = this.owner.lookup('service:map-manager');
        const serviceAreaActions = this.owner.lookup('service:service-area-actions');

        service.createServiceArea();
        mapManager.drawCreatedHandler({
            layer: {},
            geoJson: {
                type: 'Polygon',
                coordinates: [
                    [
                        [0, 0],
                        [1, 0],
                        [1, 1],
                        [0, 0],
                    ],
                ],
            },
        });
        assert.true(service.isDrawing, 'still drawing while its form is open');
        serviceAreaActions.createOptions.decline({ done() {} });
        assert.false(service.isDrawing);

        service.createServiceArea();
        await service.editServiceArea({ name: 'Gone', zones: [] });
        assert.false(service.isDrawing);
    });

    test('created service area reloads canonical records before it is shown', async function (assert) {
        const service = this.owner.lookup('service:geofence');
        const mapManager = this.owner.lookup('service:map-manager');
        const serviceAreaActions = this.owner.lookup('service:service-area-actions');
        const savedServiceArea = { id: 'sa_1', zones: [] };
        const canonicalServiceArea = { id: 'sa_1', name: 'Test service area', zones: [] };
        const draftLayer = { id: 'draft-layer' };
        serviceAreaActions.serviceAreas = [canonicalServiceArea];

        service.createServiceArea();
        mapManager.drawCreatedHandler({
            layer: draftLayer,
            geoJson: {
                type: 'Polygon',
                coordinates: [
                    [
                        [0, 0],
                        [1, 0],
                        [1, 1],
                        [0, 0],
                    ],
                ],
            },
        });

        mapManager.overlays.set('sa_1', {});
        serviceAreaActions.saveOptions.callback(savedServiceArea);
        await Promise.resolve();

        assert.deepEqual(serviceAreaActions.serviceAreas, [canonicalServiceArea]);
        assert.deepEqual(mapManager.shownPolygons, ['sa_1']);
        assert.deepEqual(mapManager.registeredPolygons, []);
        assert.deepEqual(mapManager.shownLayers, []);
        assert.deepEqual(mapManager.removedLayers, [draftLayer]);
    });

    test('created zone uses the service_area relationship and reloads canonical records before it is shown', async function (assert) {
        const service = this.owner.lookup('service:geofence');
        const mapManager = this.owner.lookup('service:map-manager');
        const serviceAreaActions = this.owner.lookup('service:service-area-actions');
        const zoneActions = this.owner.lookup('service:zone-actions');
        const serviceArea = { id: 'sa_1', zones: [] };
        const zone = { id: 'zone_1', name: 'Saved zone' };
        const canonicalZone = { id: 'zone_1', name: 'Canonical zone' };
        const canonicalServiceArea = { id: 'sa_1', zones: [canonicalZone] };
        const draftLayer = { id: 'draft-layer' };
        serviceAreaActions.serviceAreas = [canonicalServiceArea];

        service.createZone(serviceArea);
        mapManager.drawCreatedHandler({
            layer: draftLayer,
            geoJson: {
                type: 'Polygon',
                coordinates: [
                    [
                        [0, 0],
                        [1, 0],
                        [1, 1],
                        [0, 0],
                    ],
                ],
            },
        });

        mapManager.overlays.set('zone_1', {});
        zoneActions.saveOptions.callback(zone);
        await Promise.resolve();

        assert.strictEqual(zoneActions.createdAttrs.service_area, serviceArea);
        assert.notOk(zoneActions.createdAttrs.serviceArea);
        assert.notOk(zoneActions.createdAttrs.service_area_uuid);
        assert.deepEqual(mapManager.shownPolygons, ['zone_1']);
        assert.deepEqual(mapManager.registeredPolygons, []);
        assert.deepEqual(mapManager.shownLayers, []);
        assert.deepEqual(mapManager.removedLayers, [draftLayer]);
    });

    test('saved draft layer is not removed before a persisted overlay is registered', async function (assert) {
        const service = this.owner.lookup('service:geofence');
        const mapManager = this.owner.lookup('service:map-manager');
        const serviceAreaActions = this.owner.lookup('service:service-area-actions');
        const serviceArea = { id: 'sa_1', zones: [] };
        const draftLayer = { id: 'draft-layer' };
        serviceAreaActions.serviceAreas = [serviceArea];

        service.createServiceArea();
        mapManager.drawCreatedHandler({
            layer: draftLayer,
            geoJson: {
                type: 'Polygon',
                coordinates: [
                    [
                        [0, 0],
                        [1, 0],
                        [1, 1],
                        [0, 0],
                    ],
                ],
            },
        });

        serviceAreaActions.saveOptions.callback(serviceArea);
        await Promise.resolve();

        assert.deepEqual(serviceAreaActions.serviceAreas, [serviceArea]);
        assert.deepEqual(mapManager.registeredPolygons, []);
        assert.deepEqual(mapManager.shownLayers, []);
        assert.deepEqual(mapManager.removedLayers, []);
    });

    test('a layer drawn hidden reads as hidden until it is shown', function (assert) {
        const service = this.owner.lookup('service:geofence');
        const serviceArea = { id: 'sa_1', zones: [{ id: 'z_1' }] };

        service.layerAdded(serviceArea, { hidden: true });
        service.layerAdded(serviceArea.zones[0], { hidden: true });
        assert.true(service.isHidden(serviceArea));
        assert.true(service.isHidden(serviceArea.zones[0]));

        service.toggleServiceAreaVisibility(serviceArea);
        assert.false(service.isHidden(serviceArea), 'one click shows it');
        assert.false(service.isHidden(serviceArea.zones[0]), 'with its zones');
    });

    test('drawing puts its prompt in a bar that carries one, and in a toast otherwise', function (assert) {
        const service = this.owner.lookup('service:geofence');
        const mapManager = this.owner.lookup('service:map-manager');
        const notifications = this.owner.lookup('service:notifications');
        const toasts = [];
        notifications.info = (message) => toasts.push(message);

        mapManager.adapter = { supportsDrawHints: true };
        service.createZone({ id: 'sa_1', name: 'Central' });
        assert.strictEqual(mapManager.shownConfig.hint, 'geofence.prompts.draw-zone-hint');
        assert.deepEqual(toasts, [], 'no toast over the bar');

        mapManager.adapter = {};
        service.createServiceArea();
        assert.deepEqual(toasts, ['geofence.prompts.use-draw-controls-create-service-area']);
    });

    test('deleting a service area takes it, its zones and their state off the map and the lists', async function (assert) {
        const service = this.owner.lookup('service:geofence');
        const serviceAreaActions = this.owner.lookup('service:service-area-actions');
        const zone = { id: 'z_1' };
        const serviceArea = { id: 'sa_1', zones: [zone] };
        const other = { id: 'sa_2', zones: [] };
        serviceAreaActions.serviceAreas = [serviceArea, other];
        serviceAreaActions.delete = (record, options, deleteOptions) => deleteOptions.callback(record);
        service.layerAdded(serviceArea);
        service.layerAdded(zone);

        const removed = [];
        const stop = service.onRemoved((record, zones) => removed.push([record.id, zones.map((z) => z.id)]));
        service.deleteServiceArea(serviceArea);
        stop();
        service.deleteServiceArea(other);

        assert.deepEqual(removed, [['sa_1', ['z_1']]], 'listeners hear of it until they stop');
        assert.deepEqual(serviceAreaActions.serviceAreas, [], 'the lists drop both');
        assert.deepEqual(service.hiddenIds, [], 'no hidden state is left behind');
    });

    test('deleting a zone takes it out of its service area', async function (assert) {
        const service = this.owner.lookup('service:geofence');
        const serviceAreaActions = this.owner.lookup('service:service-area-actions');
        const zoneActions = this.owner.lookup('service:zone-actions');
        const zone = { id: 'z_1', constructor: { modelName: 'zone' } };
        const keep = { id: 'z_2', constructor: { modelName: 'zone' } };
        const serviceArea = {
            id: 'sa_1',
            zones: [zone, keep],
            set(key, value) {
                this[key] = value;
            },
        };
        serviceAreaActions.serviceAreas = [serviceArea];
        zoneActions.delete = (record, options, deleteOptions) => deleteOptions.callback(record);

        const removed = [];
        service.onRemoved((record) => removed.push(record.id));
        service.deleteZone(zone);

        assert.deepEqual(removed, ['z_1']);
        assert.deepEqual(
            serviceArea.zones.map((z) => z.id),
            ['z_2']
        );
        assert.strictEqual(serviceAreaActions.serviceAreas[0], serviceArea);
    });

    test('a boundary edit started away from the map goes to the map and waits for the layer', async function (assert) {
        const service = this.owner.lookup('service:geofence');
        const mapManager = this.owner.lookup('service:map-manager');
        const serviceAreaActions = this.owner.lookup('service:service-area-actions');
        const transitions = [];
        const hostRouter = this.owner.lookup('service:host-router');
        hostRouter.currentRouteName = 'console.fleet-ops.management.fleets.index';
        hostRouter.currentRoute = { queryParams: {} };
        serviceAreaActions.transitionTo = (route, options) => {
            transitions.push([route, options.queryParams.layout]);
            return Promise.resolve();
        };
        const layer = {};
        let editOptions = null;
        mapManager.editPolygon = (edited, options) => {
            editOptions = { edited, options };
            return Promise.resolve({
                type: 'edited',
                geoJson: {
                    type: 'Polygon',
                    coordinates: [
                        [
                            [0, 0],
                            [1, 0],
                            [1, 1],
                            [0, 0],
                        ],
                    ],
                },
            });
        };
        let saved = false;
        const serviceArea = {
            id: 'sa_1',
            name: 'Central',
            zones: [],
            set(key, value) {
                this[key] = value;
            },
            save() {
                saved = true;
                return Promise.resolve();
            },
        };

        const editing = service.editServiceArea(serviceArea);
        await Promise.resolve();
        await Promise.resolve();
        assert.strictEqual(editOptions, null, 'no edit before the layer is drawn');

        mapManager.overlays.set('sa_1', layer);
        service.layerAdded(serviceArea);
        await editing;

        assert.deepEqual(transitions, [['operations.orders.index', 'map']]);
        assert.strictEqual(editOptions.edited, layer);
        assert.strictEqual(editOptions.options.hint, 'geofence.prompts.edit-boundary-hint');
        assert.false(service.isHidden(serviceArea), 'the area is shown while it is edited');
        assert.strictEqual(serviceArea.border.type, 'MultiPolygon');
        assert.true(saved);
    });
});
