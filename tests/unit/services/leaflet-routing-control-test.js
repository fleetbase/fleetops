import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

module('Unit | Service | leaflet-routing-control', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.routing = {};
        const routing = () => this.routing;
        const registry = { routers: {}, loaders: new Map() };

        class UniverseStubService extends Service {
            application = {
                hasRegistration() {
                    return false;
                },
                register() {},
                resolveRegistration() {
                    return registry;
                },
            };

            getApplicationInstance() {
                return this.application;
            }
        }

        class CurrentUserStubService extends Service {
            getOption(key, defaultValue) {
                return Object.keys(routing()).length ? routing() : defaultValue;
            }
        }

        this.owner.register('service:universe', UniverseStubService);
        this.owner.register('service:current-user', CurrentUserStubService);
    });

    test('it exists', function (assert) {
        let service = this.owner.lookup('service:leaflet-routing-control');
        assert.ok(service);
    });

    test('it defaults to valhalla and never uses a switched-off engine', function (assert) {
        const service = this.owner.lookup('service:leaflet-routing-control');
        const osrm = { name: 'OSRM' };
        const valhalla = { name: 'Valhalla' };
        const google = { name: 'Google' };
        service.register('osrm', osrm);
        service.register('valhalla', valhalla);
        service.register('google', google);

        // Without saved routing settings the platform default is Valhalla
        assert.strictEqual(service.getRouter(), 'valhalla');
        assert.strictEqual(service.get(), valhalla);

        this.routing = { router: 'osrm', allowed_providers: ['osrm', 'valhalla'] };
        assert.strictEqual(service.get('google'), osrm, 'a switched-off engine falls back to the organization router');
        assert.strictEqual(service.get('valhalla'), valhalla);
        assert.strictEqual(service.get('mapbox'), valhalla, 'an unregistered engine falls back to Valhalla');
    });

    test('ensure loads the lazy router get() would pick, and only that one', async function (assert) {
        const service = this.owner.lookup('service:leaflet-routing-control');
        const loaded = [];
        const osrm = { name: 'OSRM' };
        const valhalla = { name: 'Valhalla' };
        service.registerLazy('osrm', async () => {
            loaded.push('osrm');
            service.register('osrm', osrm);
        });
        service.registerLazy('valhalla', async () => {
            loaded.push('valhalla');
            service.register('valhalla', valhalla);
        });

        this.routing = { router: 'osrm' };
        await service.ensure();
        assert.deepEqual(loaded, ['osrm'], 'the organization router loads');
        assert.strictEqual(service.get(), osrm);

        await service.ensure('osrm');
        assert.deepEqual(loaded, ['osrm'], 'a registered router does not load again');

        await service.ensure('mapbox');
        assert.deepEqual(loaded, ['osrm', 'valhalla'], 'an unknown router loads the Valhalla fallback');
        assert.strictEqual(service.get('mapbox'), valhalla);

        await service.ensure('mapbox');
        assert.deepEqual(loaded, ['osrm', 'valhalla'], 'nothing loads once the fallback is registered');
    });

    test('ensure loads the organization router in place of a switched-off one, and survives a failed load', async function (assert) {
        const service = this.owner.lookup('service:leaflet-routing-control');
        const loaded = [];
        service.register('osrm', { name: 'OSRM' });
        service.registerLazy('google', async () => loaded.push('google'));
        service.registerLazy('valhalla', async () => {
            loaded.push('valhalla');
            throw new Error('offline');
        });

        this.routing = { router: 'valhalla', allowed_providers: ['osrm', 'valhalla'] };
        await service.ensure('google');
        assert.deepEqual(loaded, ['valhalla'], 'the switched-off router never loads');
        assert.strictEqual(service.get('google').name, 'OSRM', 'get() keeps its fallback when the load fails');
    });

    test('ensure does nothing without a loader for the router', async function (assert) {
        const service = this.owner.lookup('service:leaflet-routing-control');
        await service.ensure('mapbox');
        assert.strictEqual(service.get('mapbox'), undefined);
    });
});
