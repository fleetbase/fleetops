import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import Service from '@ember/service';

class ResourceViewServiceStub extends Service {
    calls = [];

    queryParamsFor(extension, resource, baseQueryParams = []) {
        this.calls.push([extension, resource]);
        return [...baseQueryParams, 'fuel_card'];
    }
}

module('Unit | Controller | management/fuel-transactions/index', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:universe/resource-view-service', ResourceViewServiceStub);
    });

    test('it declares the filter params of registered columns', function (assert) {
        const controller = this.owner.lookup('controller:management/fuel-transactions/index');
        const resourceView = this.owner.lookup('service:universe/resource-view-service');

        assert.deepEqual(resourceView.calls, [['fleet-ops', 'fuel-transaction']]);
        assert.true(controller.queryParams.includes('transaction_at'));
        assert.true(controller.queryParams.includes('fuel_card'));
    });
});
