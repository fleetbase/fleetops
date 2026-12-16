import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';

module('Unit | Controller | management/fuel-reports/index/details/virtual', function (hooks) {
    setupTest(hooks);

    test('it exists', function (assert) {
        let controller = this.owner.lookup('controller:management/fuel-reports/index/details/virtual');
        assert.ok(controller);
    });
});
