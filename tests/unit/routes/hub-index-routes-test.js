import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

class HostRouterStubService extends Service {
    replacements = [];

    replaceWith(route) {
        this.replacements.push(route);
        return route;
    }
}

module('Unit | Route | fleet-ops section index routes', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:host-router', HostRouterStubService);
    });

    test('it keeps the analytics dashboard route and template', function (assert) {
        assert.ok(this.owner.resolveRegistration('route:analytics/index'), 'analytics hub route is registered');
        assert.ok(this.owner.resolveRegistration('template:analytics/index'), 'analytics hub template is registered');
    });

    test('section indexes without a landing page redirect to their first page', function (assert) {
        const hostRouter = this.owner.lookup('service:host-router');
        const redirects = {
            'management/index': 'console.fleet-ops.management.drivers',
            'maintenance/index': 'console.fleet-ops.maintenance.inspection-forms',
            'settings/index': 'console.fleet-ops.settings.navigator-app',
        };

        for (const [name, target] of Object.entries(redirects)) {
            const route = this.owner.lookup(`route:${name}`);

            assert.strictEqual(route.beforeModel(), target, `${name} replaces itself with ${target}`);
            assert.notOk(this.owner.resolveRegistration(`template:${name}`), `${name} has no template`);
            assert.notOk(this.owner.resolveRegistration(`controller:${name}`), `${name} has no controller`);
        }

        assert.deepEqual(hostRouter.replacements, Object.values(redirects));
    });

    test('resource action target routes expose hub query params', function (assert) {
        const devicesRoute = this.owner.lookup('route:connectivity/devices/index');
        const devicesController = this.owner.lookup('controller:connectivity/devices/index');
        const workOrdersRoute = this.owner.lookup('route:maintenance/work-orders/index');

        assert.deepEqual(devicesRoute.queryParams.status, { refreshModel: true }, 'devices route refreshes status filters');
        assert.deepEqual(devicesRoute.queryParams.attachment_state, { refreshModel: true }, 'devices route refreshes attachment state filters');
        assert.deepEqual(devicesRoute.queryParams.telematic, { refreshModel: true }, 'devices route refreshes telematic filters');
        assert.true(devicesController.queryParams.includes('attachment_state'), 'devices controller keeps attachment state in URL state');
        assert.true(devicesController.queryParams.includes('telematic'), 'devices controller keeps telematic in URL state');
        assert.deepEqual(workOrdersRoute.queryParams.status, { refreshModel: true }, 'work orders route refreshes status filters');
        assert.deepEqual(workOrdersRoute.queryParams.priority, { refreshModel: true }, 'work orders route refreshes priority filters');
    });
});
