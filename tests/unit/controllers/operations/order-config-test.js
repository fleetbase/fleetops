import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';

module('Unit | Controller | operations/order-config', function (hooks) {
    setupTest(hooks);

    // TODO: Replace this with your real tests.
    test('it exists', function (assert) {
        let controller = this.owner.lookup('controller:operations/order-config');
        assert.ok(controller);
    });

    test('the list pane narrows the configs to those whose name or key holds the search', function (assert) {
        const controller = this.owner.lookup('controller:operations/order-config');
        const configs = [
            { name: 'Transport', key: 'transport' },
            { name: 'Cold chain delivery', key: 'cold-chain' },
            { name: undefined, key: undefined },
        ];

        assert.strictEqual(controller.visibleConfigs(configs).length, 3, 'all of them without a search');
        controller.setConfigQuery({ target: { value: '  COLD ' } });
        assert.deepEqual(
            controller.visibleConfigs(configs).map((config) => config.key),
            ['cold-chain'],
            'by name, ignoring case and spaces'
        );
        controller.setConfigQuery({ target: { value: 'transp' } });
        assert.deepEqual(
            controller.visibleConfigs(configs).map((config) => config.name),
            ['Transport'],
            'or by key'
        );
        assert.deepEqual(controller.visibleConfigs(null), [], 'no configs yet');
    });
});
