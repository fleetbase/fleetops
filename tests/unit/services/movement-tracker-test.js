import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';

module('Unit | Service | movement-tracker', function (hooks) {
    setupTest(hooks);

    test('it exists', function (assert) {
        let service = this.owner.lookup('service:movement-tracker');
        assert.ok(service);
    });

    test('closing channels ends the reconnect consumer with return()', function (assert) {
        const service = this.owner.lookup('service:movement-tracker');
        let ended = 0;
        // A socket stream consumer: it ends with return(), and has no close().
        service.reconnectConsumer = { return: () => ended++ };
        service.closeChannels();
        assert.strictEqual(ended, 1);

        service.reconnectConsumer = {};
        service.closeChannels();
        assert.ok(true, 'a consumer without return() is left alone');
    });

    test('destroying the service ends the reconnect consumer', function (assert) {
        const service = this.owner.lookup('service:movement-tracker');
        let ended = 0;
        service.reconnectConsumer = { return: () => ended++ };
        service.destroy();
        return new Promise((resolve) => setTimeout(resolve, 0)).then(() => {
            assert.strictEqual(ended, 1);
        });
    });
});
