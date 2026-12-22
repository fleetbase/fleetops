import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

module('Unit | Route | settings/scheduling', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        // The engine host provides this; the dummy app does not.
        this.owner.register('service:hostRouter', class extends Service {});
        const requests = (this.requests = []);
        this.owner.register(
            'service:fetch',
            class extends Service {
                get(path) {
                    requests.push(path);
                    return Promise.resolve({});
                }
            }
        );
        this.owner.register(
            'service:store',
            class extends Service {
                query(modelName) {
                    requests.push(`query ${modelName}`);
                    return Promise.resolve([]);
                }
            }
        );
    });

    test('building the controller loads nothing', function (assert) {
        this.owner.lookup('controller:settings/scheduling');
        assert.deepEqual(this.requests, [], 'the controller may be built before the auth check');
    });

    test('the settings and templates load when the page is set up', async function (assert) {
        const route = this.owner.lookup('route:settings/scheduling');
        const controller = this.owner.lookup('controller:settings/scheduling');

        route.setupController(controller, {});

        assert.deepEqual(this.requests, ['fleet-ops/settings/scheduling-settings', 'query schedule-template']);
        await controller.getSettings.last;
        await controller.loadTemplates.last;
    });
});
