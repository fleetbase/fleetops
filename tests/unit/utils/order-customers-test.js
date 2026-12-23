import { module, test } from 'qunit';
import { hasCustomerPerStop, setOrderCustomer, setStopCustomer, settleCustomers, stopCustomers } from '@fleetbase/fleetops-engine/utils/order-customers';

const MERIDIAN = { uuid: 'm', customer_type: 'customer-vendor' };
const LION = { uuid: 'l', customer_type: 'customer-contact' };
const order = (count) => ({ customer: null, payload: { waypoints: Array.from({ length: count }, () => ({ customer: null })) } });
const ids = (subject) => subject.payload.waypoints.map((stop) => stop.customer_uuid);

module('Unit | Utility | order-customers', function () {
    test('the order’s customer goes to every stop', function (assert) {
        const subject = order(3);
        setOrderCustomer(subject, MERIDIAN);
        assert.deepEqual(ids(subject), ['m', 'm', 'm']);
        assert.strictEqual(subject.payload.waypoints[0].customer_type, 'fleet-ops:vendor');
        assert.false(hasCustomerPerStop(subject));
    });

    test('a stop with another customer makes it one per stop, and who is billed stays', function (assert) {
        const subject = order(3);
        setOrderCustomer(subject, MERIDIAN);
        setStopCustomer(subject, subject.payload.waypoints[2], LION);
        assert.true(hasCustomerPerStop(subject));
        assert.deepEqual(
            stopCustomers(subject).map(({ id, stops }) => [id, stops]),
            [
                ['m', [1, 2]],
                ['l', [3]],
            ]
        );
        assert.strictEqual(subject.customer_uuid, 'm');

        setStopCustomer(subject, subject.payload.waypoints[2], MERIDIAN);
        assert.false(hasCustomerPerStop(subject));
    });

    test('whoever is billed has a stop', function (assert) {
        const subject = order(2);
        setOrderCustomer(subject, MERIDIAN);
        setStopCustomer(subject, subject.payload.waypoints[1], LION);
        subject.payload.waypoints.shift();
        settleCustomers(subject);
        assert.strictEqual(subject.customer_uuid, 'l');
        assert.false(hasCustomerPerStop(subject));
    });

    test('the first customer picked at a stop is the order’s', function (assert) {
        const subject = order(2);
        setStopCustomer(subject, subject.payload.waypoints[0], LION);
        assert.strictEqual(subject.customer_uuid, 'l');
        assert.deepEqual(ids(subject), ['l', 'l']);
    });
});
