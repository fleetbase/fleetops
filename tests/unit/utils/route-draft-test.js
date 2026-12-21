import routeDraft, { reorderLine, routeChanges, routeInput, strandedItems } from '@fleetbase/fleetops-engine/utils/route-draft';
import { module, test } from 'qunit';

const place = (id, name = id) => ({ id, name });
const stop = (id, completed = false) => ({
    role: 'waypoint',
    key: id,
    completed,
    place: place(id),
    waypoint: { type: 'dropoff', waypoint_public_id: `waypoint_${id}`, service_time: 300, customer: { uuid: 'c1' } },
});
const stopsOrder = () => {
    const rows = [stop('a', true), stop('b'), stop('c'), stop('d')];
    return { rows, order: { payload: { pickup: null, dropoff: null, return: null, waypoints: rows.map(({ waypoint }) => waypoint), entities: [] } } };
};

module('Unit | Utility | route-draft', function () {
    test('stops that are done are left out of the draft and kept in what is saved', function (assert) {
        const { order, rows } = stopsOrder();
        const draft = routeDraft(order, rows);
        assert.deepEqual(
            [...draft.payload.waypoints].map((record) => record.place.id),
            ['b', 'c', 'd']
        );
        assert.deepEqual(
            routeInput(order, rows, draft).waypoints.map(({ place_uuid, waypoint_public_id }) => [place_uuid, waypoint_public_id]),
            ['a', 'b', 'c', 'd'].map((id) => [id, `waypoint_${id}`])
        );
        assert.strictEqual(routeInput(order, rows, draft).waypoints[1].customer_uuid, 'c1');
    });

    test('it says what changed, and nothing when nothing did', function (assert) {
        const { order, rows } = stopsOrder();
        const draft = routeDraft(order, rows);
        const { waypoints } = draft.payload;
        assert.deepEqual(routeChanges(rows, draft), []);

        const [b, c, d] = [...waypoints];
        waypoints.splice(0, 3, d, b);
        assert.deepEqual(routeChanges(rows, draft), ['Stop removed', 'Order changed']);

        waypoints.splice(0, 2, b, c, d, { place: place('x') });
        c.set('place', place('y'));
        assert.deepEqual(routeChanges(rows, draft), ['Stop added', 'Stop moved']);
        assert.strictEqual(rows[2].place.id, 'c', 'the order itself is untouched');
    });

    test('items for a stop taken off have nowhere to go', function (assert) {
        const { order, rows } = stopsOrder();
        rows[1].name = 'Stop B';
        order.payload.entities = [{ destination_uuid: 'b' }, { destination_uuid: 'b' }, { destination_uuid: 'c' }];
        const draft = routeDraft(order, rows);
        assert.deepEqual(strandedItems(rows, draft), []);
        draft.payload.waypoints.shift();
        assert.deepEqual(strandedItems(rows, draft), [{ name: 'Stop B', count: 2 }]);
    });

    test('a pickup that is done stays, and an open drop-off can be moved', function (assert) {
        const rows = [
            { role: 'pickup', completed: true, place: place('p') },
            { role: 'dropoff', completed: false, place: place('q') },
        ];
        const order = { payload: { pickup: place('p'), dropoff: place('q'), return: null, waypoints: [] } };
        const draft = routeDraft(order, rows);
        assert.strictEqual(draft.payload.pickup, null);
        draft.payload.set('dropoff', place('z'));
        assert.deepEqual(routeChanges(rows, draft), ['Stop moved']);
        assert.deepEqual(routeInput(order, rows, draft), { pickup: 'p', dropoff: 'z', return: null, waypoints: [] });
        assert.strictEqual(routeInput(order, rows).dropoff, 'q', 'the route as it was, for Undo');
    });

    test('a new place is sent whole', function (assert) {
        const { order, rows } = stopsOrder();
        const draft = routeDraft(order, rows);
        draft.payload.waypoints.push({ place: { isNew: true, serialize: () => ({ street1: '13 Dover Close East' }) } });
        const added = routeInput(order, rows, draft).waypoints.at(-1);
        assert.deepEqual([added.place, added.place_uuid, added.waypoint_public_id, added.type], [{ street1: '13 Dover Close East' }, undefined, undefined, 'dropoff']);
    });

    test('a new order is said by its first change', function (assert) {
        const [a, b, c] = ['A', 'B', 'C'].map((name) => ({ place: { name } }));
        assert.strictEqual(reorderLine([a, b, c], [a, b, c]), null);
        assert.strictEqual(reorderLine([a, b, c], [b, a, c]), 'B moves before A.');
        assert.strictEqual(reorderLine([a, b, c], [c, a, b]), 'C moves before A. 3 stops change places.');
    });
});
