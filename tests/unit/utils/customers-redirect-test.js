import redirectToCustomers, { customerId } from '@fleetbase/fleetops-engine/utils/customers-redirect';
import { module, test } from 'qunit';

module('Unit | Utility | customers-redirect', function () {
    const router = { replaceWith: (...args) => args };

    test('an old customers address goes to the new one with its query string', function (assert) {
        assert.deepEqual(redirectToCustomers(router, { to: { queryParams: { query: 'ron' } } }), ['console.fleet-ops.management.customers.index', { queryParams: { query: 'ron' } }]);
        assert.deepEqual(redirectToCustomers(router, undefined, 'details.virtual', 'contact_1', 'orders'), [
            'console.fleet-ops.management.customers.index.details.virtual',
            'contact_1',
            'orders',
            { queryParams: {} },
        ]);
    });

    test('the id comes from the url or from the record a link was given', function (assert) {
        assert.strictEqual(customerId('contact_1'), 'contact_1');
        assert.strictEqual(customerId({ public_id: 'contact_1', id: 'uuid' }), 'contact_1');
        assert.strictEqual(customerId({ id: 'uuid' }), 'uuid');
    });
});
