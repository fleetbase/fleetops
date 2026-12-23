import waypointPlace from '@fleetbase/fleetops-engine/utils/waypoint-place';
import { module, test } from 'qunit';

const storeWith = (known = {}) => ({
    peekRecord: (type, id) => known[id] ?? null,
    modelFor: () => ({ eachAttribute: (each) => ['name', 'type', 'location'].forEach((name) => each(name)) }),
    push: ({ data }) => data,
});

module('Unit | Utility | waypoint-place', function () {
    test('a stop with a place of its own keeps it, and nothing has none', function (assert) {
        const place = { id: 'a' };
        assert.strictEqual(waypointPlace(storeWith(), { id: 'w', place }), place);
        assert.strictEqual(waypointPlace(storeWith(), null), null);
    });

    test('a stop sent as its place becomes that place, once', function (assert) {
        const known = { id: 'a' };
        assert.strictEqual(waypointPlace(storeWith({ a: known }), { id: 'a' }), known);
        assert.deepEqual(waypointPlace(storeWith(), { id: 'b', name: 'Depot', type: 'pickup', location: 'point', notes: 'x' }), {
            id: 'b',
            type: 'place',
            attributes: { name: 'Depot', location: 'point' },
        });
    });
});
