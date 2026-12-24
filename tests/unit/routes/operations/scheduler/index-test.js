import Service from '@ember/service';
import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';

module('Unit | Route | operations/scheduler/index', function (hooks) {
    setupTest(hooks);

    test('it asks for every open order, not for a list of statuses', async function (assert) {
        const queries = {};
        this.owner.register('service:hostRouter', class extends Service {});
        this.owner.register(
            'service:store',
            class extends Service {
                async query(type, params) {
                    queries[type] = params;
                    return [];
                }
            }
        );

        await this.owner.lookup('route:operations/scheduler/index').model();

        assert.strictEqual(queries.order.open, 1);
        assert.notOk('status' in queries.order, 'an order type may call its steps anything');
    });
});
