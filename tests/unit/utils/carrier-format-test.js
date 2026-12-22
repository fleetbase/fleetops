import { module, test } from 'qunit';
import { bookingStatus, carrierMoney, carrierTime, draftKey, majorUnits, minorUnits, offerRows, orderDraft } from '@fleetbase/fleetops-engine/utils/carrier-format';

module('Unit | Utility | carrier-format', function () {
    test('money is kept in minor units and shown with its currency', function (assert) {
        assert.strictEqual(carrierMoney(1980, 'sgd'), 'SGD 19.80');
        assert.strictEqual(carrierMoney(null, 'SGD'), '—');
        assert.strictEqual(carrierMoney(0), '0.00');
        assert.strictEqual(minorUnits('19.8'), 1980);
        assert.strictEqual(minorUnits('1,250.5'), 125050);
        assert.strictEqual(minorUnits(''), null);
        assert.strictEqual(minorUnits('-1'), null);
        assert.strictEqual(majorUnits(1980), '19.80');
        assert.strictEqual(majorUnits(null), '');
        // A currency without decimals is kept in whole units, as MoneyInput keeps it.
        assert.strictEqual(carrierMoney(1980, 'JPY'), 'JPY 1,980');
        assert.strictEqual(minorUnits('1980', 'MNT'), 1980);
        assert.strictEqual(majorUnits(1980, 'MNT'), '1980');
    });

    test('a status has its words, and one nobody knows is shown as it came', function (assert) {
        assert.strictEqual(bookingStatus('in_transit').label, 'On the way');
        assert.strictEqual(bookingStatus('proposed').tone, 'warn');
        assert.strictEqual(bookingStatus('odd_one').label, 'odd one');
        assert.strictEqual(carrierTime('nonsense'), '');
    });

    test('every rate is one row, the cheapest first, with the cheapest and the soonest marked', function (assert) {
        const rate = (service, amount, arrives, more = {}) => ({ service, amount, customer_price: amount + 400, margin: 400, currency: 'SGD', arrives_at: arrives, ...more });
        const rows = offerRows([
            { account: 'a', carrier_name: 'A', rates: [rate('van', 2600, '2026-12-21T15:00:00+08:00'), rate('car', 2000, '2026-12-21T15:30:00+08:00')] },
            { account: 'b', carrier_name: 'B', cannot: 'Outside its area.', rates: [] },
            { account: 'c', carrier_name: 'C', rates: [rate('bike', 1750, null, { transit_days: 2 })] },
        ]);

        assert.deepEqual(
            rows.map((row) => row.key),
            ['c:bike', 'a:car', 'a:van']
        );
        assert.deepEqual(
            rows.map((row) => [row.isCheapest, row.isSoonest]),
            [
                [true, false],
                [false, false],
                [false, true],
            ]
        );
        assert.strictEqual(rows[0].arrives, '2 d');
        assert.strictEqual(rows[1].quote, 'SGD 24.00');
        assert.deepEqual(offerRows(null), []);
    });

    test('an order still being written is sent as its places and items', function (assert) {
        const draft = orderDraft({
            scheduled_at: null,
            pod_required: 1,
            payload: { pickup: { id: 'p1' }, dropoff: { public_id: 'p2' }, waypoints: [{ place: { id: 'w1' } }, {}], entities: [{ name: 'Box', weight: '2' }] },
        });

        assert.deepEqual([draft.pickup, draft.dropoff, draft.waypoints, draft.pod_required, draft.entities[0].name], ['p1', 'p2', ['w1'], true, 'Box']);
        assert.strictEqual(draftKey(draft), 'p1|w1|p2||1|2');
        assert.deepEqual(orderDraft(null).waypoints, []);

        // a place picked on the map and not saved yet goes as its address and point
        const unsaved = orderDraft({
            payload: { pickup: { id: 'p1' }, dropoff: { name: 'New customer', street1: '5 Tuas Avenue', latitude: 1.32, longitude: 103.65 }, waypoints: [{ name: 'Nowhere' }], entities: [] },
        });
        assert.strictEqual(unsaved.dropoff.name, 'New customer');
        assert.deepEqual(unsaved.waypoints, []);
        assert.strictEqual(draftKey(unsaved), 'p1|1.32,103.65||0|0');
    });
});
