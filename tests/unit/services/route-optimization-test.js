import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

module('Unit | Service | route-optimization', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.routing = {};
        const routing = () => this.routing;
        const registry = { engines: {} };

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

        this.owner.register('service:universe', UniverseStubService);

        class CurrentUserStubService extends Service {
            getOption() {
                return routing();
            }
        }

        this.owner.register('service:current-user', CurrentUserStubService);
    });

    test('it exists', function (assert) {
        let service = this.owner.lookup('service:route-optimization');
        assert.ok(service);
    });

    test('it hides and refuses engines the administrator switched off', async function (assert) {
        const service = this.owner.lookup('service:route-optimization');
        service.register('osrm', { name: 'OSRM', optimize: () => Promise.resolve('osrm'), handler: () => 'osrm-handled' });
        service.register('vroom', { name: 'VROOM', optimize: () => Promise.resolve('vroom'), handler: () => 'vroom-handled' });

        this.routing = { allowed_providers: ['osrm'] };

        assert.deepEqual(
            service.availableServices.map(({ key }) => key),
            ['osrm']
        );
        assert.deepEqual(service.availableEngines, ['osrm']);
        assert.deepEqual(
            service.allServices.map(({ key }) => key),
            ['osrm', 'vroom']
        );
        assert.strictEqual(await service.optimize('osrm'), 'osrm');
        assert.strictEqual(service.handler('osrm'), 'osrm-handled');

        await assert.rejects(service.optimize('vroom'), /switched off by the administrator/);
        assert.throws(() => service.handler('vroom'), /switched off by the administrator/);

        this.routing = {};
        assert.strictEqual(await service.optimize('vroom'), 'vroom');
    });

    test('a lazy engine is listed at once and loads on its first optimize', async function (assert) {
        const service = this.owner.lookup('service:route-optimization');
        let loads = 0;
        const vroom = { name: 'VROOM', optimize: (params, options) => Promise.resolve({ params, options }) };
        service.registerLazy('vroom', {
            name: 'VROOM',
            load: () => {
                loads++;
                return vroom;
            },
        });

        assert.deepEqual(service.allServices, [{ key: 'vroom', name: 'VROOM' }], 'listed under its display name');
        assert.strictEqual(loads, 0, 'nothing loads until it optimizes');

        const [first, second] = await Promise.all([service.optimize('vroom', { a: 1 }, { b: 2 }), service.optimize('vroom', { c: 3 })]);
        assert.deepEqual(first, { params: { a: 1 }, options: { b: 2 } }, 'the call is handed to the real engine');
        assert.deepEqual(second, { params: { c: 3 }, options: {} });
        assert.strictEqual(loads, 1, 'the engine loads once');
    });

    test('a lazy engine that fails to load is retried, and a real registration wins', async function (assert) {
        const service = this.owner.lookup('service:route-optimization');
        let attempts = 0;
        service.registerLazy('vroom', {
            load: () => {
                attempts++;
                return attempts === 1 ? Promise.reject(new Error('offline')) : null;
            },
        });
        assert.strictEqual(service.allServices[0].name, 'vroom', 'the key names it without a display name');

        await assert.rejects(service.optimize('vroom'), /offline/);
        await assert.rejects(service.optimize('vroom'), /The vroom routing service is not available/, 'a load with no service is an error');
        assert.strictEqual(attempts, 2);

        const real = { name: 'Real VROOM', optimize: () => Promise.resolve('real') };
        service.register('vroom', real);
        service.registerLazy('vroom', { name: 'Stand-in', load: () => assert.ok(false, 'never loads') });
        assert.strictEqual(await service.optimize('vroom'), 'real');
        assert.strictEqual(service.allServices[0].name, 'Real VROOM');
    });
});
