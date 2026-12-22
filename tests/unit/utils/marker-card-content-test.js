import { module, test } from 'qunit';
import { addressBeside, orderStopCard, positionCard, routeLineCard, routeStopCard } from '@fleetbase/fleetops-engine/utils/marker-card-content';

const intl = { t: (key, options) => [key.split('.').pop(), ...Object.values(options ?? {})].join(' ') };
const shown = (rows) => Object.fromEntries(rows.filter(({ value }) => value).map(({ label, value }) => [label, value]));

module('Unit | Utility | marker-card-content', function () {
    test('an address leaves out the name in front of it', function (assert) {
        assert.strictEqual(addressBeside({ name: 'Hub', address: 'HUB - 55 Ubi Ave' }), '55 Ubi Ave');
        assert.strictEqual(addressBeside({ name: 'Hub', address: 'Hub' }), null);
    });

    test('a stop of an order not yet made says its place and nothing it cannot know', function (assert) {
        const place = { name: 'Hub', street1: '55 Ubi Ave', latitude: '1.3', longitude: '103.8' };
        const card = orderStopCard(intl, { role: 'pickup', place }, 'P');

        assert.strictEqual(card.labelName, 'pickup · Hub');
        assert.strictEqual(card.line, '55 Ubi Ave');
        assert.strictEqual(card.number, 'P');
        assert.deepEqual(shown(card.live), {});
        assert.deepEqual(card.point, { lat: 1.3, lng: 103.8 });
    });

    test('a past position says its readings; a speed and heading both 0 were never reported', function (assert) {
        const at = new Date(2026, 11, 20, 14, 8, 21);
        const moving = positionCard(intl, { created_at: at, speed: 10.5, heading: 84, altitude: 12, latitude: 1.2868, longitude: 103.8054 }, 147, 412);
        assert.strictEqual(moving.name, 'position 148');
        assert.strictEqual(moving.line, '14:08 · 38 km/h');
        assert.deepEqual(shown(moving.live), { speed: '38 km/h', heading: '84°', altitude: '12 m' });
        assert.deepEqual(shown(moving.facts), { location: '1.2868, 103.8054' });

        const silent = positionCard(intl, { created_at: at, speed: 0, heading: 0, altitude: 0, latitude: 1, longitude: 2 }, 0, 1);
        assert.deepEqual(shown(silent.live), {});

        const stopped = positionCard(intl, { created_at: at, speed: 0, heading: 84, latitude: 1, longitude: 2 }, 0, 1);
        assert.strictEqual(shown(stopped.live).speed, '0 km/h');
    });

    test('a route stop says its plan, how late it is and its order', function (assert) {
        let opened = null;
        const order = { id: 'order_1', tracking_number: 'FB-1' };
        const card = routeStopCard(
            intl,
            { name: 'Harbour', role: 'dropoff', timing: 'delayed', late_s: 720, estimated_arrival: new Date(2026, 11, 20, 14, 52).toISOString() },
            { number: 2, route: { driver: { name: 'Aisha' } }, details: { order }, openOrder: (value) => (opened = value) }
        );

        assert.strictEqual(card.labelName, 'stop 2 · Harbour');
        assert.deepEqual(shown(card.live), { planned: '14:52', late: 'for-minutes 12' });
        assert.deepEqual(shown(card.facts), { order: 'FB-1', driver: 'Aisha' });
        card.facts[0].open();
        assert.strictEqual(opened, order);
    });

    test('a route line is a label that a click acts on', function (assert) {
        const onClick = () => {};
        const card = routeLineCard(intl, { name: 'Aisha', color: '#123456', total: 8, done: 3, onClick });
        assert.strictEqual(card.line, 'route-of 8 · route-done 3');
        assert.true(card.labelOnly);
        assert.strictEqual(card.onClick, onClick);
    });
});
