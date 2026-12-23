import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

module('Unit | Service | route-engine', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        const registry = { engines: {} };
        this.registry = registry;
        this.routing = {
            router: 'osrm',
            routing_display_engine: 'google',
            routing_optimization_engine: 'vroom',
        };
        const routing = () => this.routing;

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
            getOption() {
                return routing();
            }
        }

        this.owner.register('service:universe', UniverseStubService);
        this.owner.register('service:current-user', CurrentUserStubService);
    });

    test('it resolves display and optimization settings from routing options', function (assert) {
        const service = this.owner.lookup('service:route-engine');

        assert.strictEqual(service.getDisplayEngine(), 'google');
        assert.strictEqual(service.getOptimizationEngine(), 'vroom');
    });

    test('it hides and never uses engines the administrator switched off', function (assert) {
        const service = this.owner.lookup('service:route-engine');
        const osrm = { name: 'OSRM', computeRoute: () => 'osrm-route' };
        const google = { name: 'Google', computeRoute: () => 'google-route' };
        const mapbox = { name: 'Mapbox', computeRoute: () => 'mapbox-route' };
        service.register('osrm', osrm);
        service.register('google', google);
        service.register('mapbox', mapbox);

        this.routing = { routing_display_engine: 'osrm', allowed_providers: ['osrm', 'valhalla'] };

        assert.deepEqual(
            service.availableServices.map(({ key }) => key),
            ['osrm', 'mapbox'],
            'google is not offered; extension engines are'
        );
        assert.deepEqual(
            service.allServices.map(({ key }) => key),
            ['osrm', 'google', 'mapbox'],
            'admin screens still see every engine'
        );
        assert.strictEqual(service.get('google'), osrm, 'a switched-off engine falls back to the display engine');
        assert.strictEqual(service.get('mapbox'), mapbox);

        // Without an allowed list nothing is filtered
        this.routing = { routing_display_engine: 'google' };
        assert.strictEqual(service.get('google'), google);
        assert.strictEqual(service.availableServices.length, 3);
    });

    test('a lazy display engine is listed at once and forwards to the real engine on first use', async function (assert) {
        const service = this.owner.lookup('service:route-engine');
        let loads = 0;
        const valhalla = {
            name: 'Valhalla',
            computeRoute: (...args) => Promise.resolve(['route', ...args]),
            optimize: (...args) => Promise.resolve(['optimized', ...args]),
        };
        service.registerLazy('valhalla', { name: 'Valhalla', load: () => (loads++, valhalla) }, { display: true });

        assert.deepEqual(
            service.allServices.map(({ key, name }) => [key, name]),
            [['valhalla', 'Valhalla']]
        );
        assert.true(service.get('valhalla').isLazy, 'the stand-in is registered until it loads');
        assert.strictEqual(loads, 0);

        assert.deepEqual(await service.get('valhalla').computeRoute('a', 'b'), ['route', 'a', 'b']);
        assert.deepEqual(await service.get('valhalla').optimize('c'), ['optimized', 'c']);
        assert.strictEqual(loads, 1, 'the engine loads once');

        const real = { name: 'Real', computeRoute: () => 'real' };
        service.register('osrm', real);
        service.registerLazy('osrm', { name: 'Stand-in', load: () => assert.ok(false, 'never loads') });
        assert.strictEqual(service.get('osrm'), real, 'a real registration wins');
    });
});
