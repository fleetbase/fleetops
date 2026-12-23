import { module, test } from 'qunit';
import cachedRecord from '@fleetbase/fleetops-engine/utils/cached-record';

function storeWith(records) {
    return { peekAll: () => records };
}

module('Unit | Utility | cached-record', function () {
    test('a record the store holds is the model at once, refreshed in the background', async function (assert) {
        const driver = { id: 'uuid-1', public_id: 'driver_1' };
        const loads = [];
        const load = () => {
            loads.push('load');
            return Promise.resolve(driver);
        };

        assert.strictEqual(cachedRecord(storeWith([driver]), 'driver', 'driver_1', load), driver, 'by public_id');
        assert.deepEqual(loads, [], 'the refresh waits for the page');
        await Promise.resolve();
        await Promise.resolve();
        assert.deepEqual(loads, ['load']);

        assert.strictEqual(cachedRecord(storeWith([driver]), 'driver', 'uuid-1', load), driver, 'by id');
    });

    test('a failed refresh leaves the cached record', async function (assert) {
        const driver = { id: 'uuid-1', public_id: 'driver_1' };
        assert.strictEqual(
            cachedRecord(storeWith([driver]), 'driver', 'driver_1', () => Promise.reject(new Error('offline'))),
            driver
        );
        await new Promise((resolve) => setTimeout(resolve, 0));
        assert.ok(true, 'no unhandled rejection');
    });

    test('without a usable cached record the model is the load', function (assert) {
        const loaded = Promise.resolve('fetched');
        const load = () => loaded;

        assert.strictEqual(cachedRecord(storeWith([]), 'driver', 'driver_1', load), loaded, 'not in the store');
        assert.strictEqual(cachedRecord(storeWith([{ public_id: 'driver_1', isDeleted: true }]), 'driver', 'driver_1', load), loaded, 'deleted');
        assert.strictEqual(cachedRecord(storeWith([{ public_id: 'driver_1', isDestroyed: true }]), 'driver', 'driver_1', load), loaded, 'destroyed');
        assert.strictEqual(cachedRecord(storeWith([{ public_id: 'driver_1' }]), 'driver', undefined, load), loaded, 'no id to look for');
    });
});
