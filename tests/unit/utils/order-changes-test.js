import orderDraft from '@fleetbase/fleetops-engine/utils/order-draft';
import { draftChanges, draftInput, readDraft, toldLine } from '@fleetbase/fleetops-engine/utils/order-changes';
import { setStopCustomer, setOrderCustomer } from '@fleetbase/fleetops-engine/utils/order-customers';
import { sendItemTo } from '@fleetbase/fleetops-engine/utils/stop-items';
import { module, test } from 'qunit';

const place = (id) => ({ id, name: `Place ${id}` });
const customer = (id) => ({ id, name: `Customer ${id}`, customer_type: 'contact' });
const stop = (id, completed = false) => ({
    role: 'waypoint',
    key: id,
    completed,
    name: `Place ${id}`,
    place: place(id),
    waypoint: { type: 'dropoff', waypoint_public_id: `waypoint_${id}`, time_window_start: null, time_window_end: '2026-08-06T10:30:00.000Z', notes: null },
});

function edited(order = {}, done = false) {
    const rows = [stop('a', done), stop('b'), stop('c')];
    const source = {
        id: 'o',
        customer: customer('1'),
        customer_uuid: '1',
        customer_type: 'fleet-ops:contact',
        internal_id: 'MF-1',
        notes: null,
        scheduled_at: new Date('2026-08-06T09:00:00.000Z'),
        driver_assigned: { id: 'd1', name: 'Daniel Ong' },
        vehicle_assigned: { id: 'v1', displayName: 'GBH 4471K' },
        orchestrator_priority: 50,
        meta: { gate: '3' },
        payload: {
            waypoints: rows.map(({ waypoint }) => waypoint),
            entities: [
                { id: 'i1', uuid: 'i1', name: 'Crate', weight: '5', weight_unit: 'kg', destination_uuid: 'b', meta: { quantity: 2 } },
                { id: 'i2', uuid: 'i2', name: 'Box', destination_uuid: 'c' },
            ],
        },
        ...order,
    };
    const draft = orderDraft(source, rows);
    return { rows, source, draft, before: readDraft(draft, rows) };
}

const lines = (changes) => changes.filter(({ isQuiet }) => !isQuiet).map(({ label, was, now }) => [label, was, now]);

module('Unit | Utility | order-changes', function () {
    test('an order nobody touched has no changes and nothing to save', function (assert) {
        const { before, draft, source } = edited();
        assert.deepEqual(draftChanges(before, draft), []);
        assert.deepEqual(draftInput(before, draft, source), {});
        assert.strictEqual(toldLine([], before, draft), null);
    });

    test('a change says how it was, is the only thing saved, and can be put back', function (assert) {
        const { before, draft, source } = edited();
        draft.setProperties({ internal_id: 'MF-1-B', pod_required: true, pod_method: 'photo', meta: { gate: '4', dock: 'B' } });

        const changes = draftChanges(before, draft);
        assert.deepEqual(lines(changes), [
            ['Internal ID', 'MF-1', 'MF-1-B'],
            ['Proof', 'None', 'Photo'],
            ['Metadata', '1 key', 'dock added, gate changed'],
        ]);
        assert.deepEqual(draftInput(before, draft, source), { order: { internal_id: 'MF-1-B', pod_required: true, pod_method: 'photo', meta: { gate: '4', dock: 'B' } } });

        changes.forEach(({ undo }) => undo());
        assert.deepEqual(draftChanges(before, draft), []);
        assert.strictEqual(source.meta.gate, '3', 'the order itself is not touched');
    });

    test('a customer given to the whole order is one change; one given to a stop is the stop’s', function (assert) {
        const { before, draft, source } = edited();
        setOrderCustomer(draft, customer('2'));
        assert.deepEqual(lines(draftChanges(before, draft)), [['Customer', 'Customer 1', 'Customer 2']]);
        assert.deepEqual(draftInput(before, draft, source).order, { customer_uuid: '2' });
        assert.deepEqual(
            draftInput(before, draft, source).route.waypoints.map(({ customer_uuid: id }) => id),
            ['2', '2', '2']
        );

        draftChanges(before, draft)[0].undo();
        assert.deepEqual(draftChanges(before, draft), []);

        setStopCustomer(draft, draft.payload.waypoints[1], customer('3'));
        assert.deepEqual(lines(draftChanges(before, draft)), [['Stop 2 customer', 'Customer 1', 'Customer 3']]);
    });

    test('stops: a new window, another order, one taken off', function (assert) {
        const { before, draft, source } = edited({}, true);
        const { waypoints } = draft.payload;
        waypoints[1].set('time_window_end', new Date('2026-08-06T10:45:00.000Z'));
        assert.deepEqual(
            lines(draftChanges(before, draft)).map(([label]) => label),
            ['Stop 3 window']
        );

        waypoints.reverse();
        assert.deepEqual(
            draftChanges(before, draft).map(({ label, now }) => (label === 'Route' ? now : label)),
            ['Order changed', 'Stop 2 window']
        );
        assert.deepEqual(
            draftInput(before, draft, source).route.waypoints.map(({ waypoint_public_id: id }) => id),
            ['waypoint_a', 'waypoint_c', 'waypoint_b'],
            'the stop already done stays first'
        );

        waypoints.removeObject(waypoints[1]);
        assert.strictEqual(draftChanges(before, draft)[0].now, 'Stop removed');
        draftChanges(before, draft).forEach(({ undo }) => undo());
        assert.deepEqual(draftChanges(before, draft), []);
    });

    test('items: changed, taken off and added; one that follows its stop is not changed', function (assert) {
        const { before, draft, source } = edited();
        const { entities, waypoints } = draft.payload;
        const moved = { ...place('x'), isNew: true, serialize: () => ({ name: 'New' }) };
        waypoints[1].set('place', moved);
        sendItemTo(entities[0], { place: moved });
        assert.deepEqual(lines(draftChanges(before, draft)), [['Route', null, 'Stop moved']]);
        assert.strictEqual(draftInput(before, draft, source).entities, undefined);

        draftChanges(before, draft)[0].undo();
        assert.deepEqual(draftChanges(before, draft), [], 'the item goes back with its stop');

        entities[0].set('meta', { quantity: 3 });
        entities.removeObject(entities[1]);
        entities.pushObject({ name: 'Bag', isNew: true, destination_uuid: 'b' });
        assert.deepEqual(lines(draftChanges(before, draft)), [['Items', '3 items · 10 kg', '1 added, 1 taken off, 1 edited']]);
        const saved = draftInput(before, draft, source).entities;
        assert.deepEqual(
            saved.map(({ uuid, name }) => [uuid, name]),
            [
                ['i1', 'Crate'],
                [undefined, 'Bag'],
            ]
        );
        assert.deepEqual(saved[0].meta, { quantity: 3 });

        draftChanges(before, draft)[0].undo();
        assert.deepEqual(draftChanges(before, draft), []);
    });

    test('hours that follow the dispatch to another day are saved but not listed', function (assert) {
        const { before, draft, source } = edited();
        draft.set('scheduled_at', new Date('2026-08-07T09:00:00.000Z'));
        draft.payload.waypoints.forEach((record) => record.set('time_window_end', new Date('2026-08-07T10:30:00.000Z')));

        const changes = draftChanges(before, draft);
        assert.deepEqual(
            lines(changes).map(([label]) => label),
            ['Dispatch at']
        );
        assert.strictEqual(new Date(draftInput(before, draft, source).route.waypoints[0].time_window_end).getUTCDate(), 7);

        changes.find(({ key }) => key === 'schedule').undo();
        assert.deepEqual(draftChanges(before, draft), []);
    });

    test('it says who is told, and what', function (assert) {
        const { before, draft } = edited();
        const told = () => toldLine(draftChanges(before, draft), before, draft);
        draft.set('internal_id', 'MF-2');
        assert.strictEqual(told(), 'Nobody is told: none of it concerns the driver.');
        draft.setProperties({ notes: 'Call Lucas', scheduled_at: new Date('2026-08-06T09:20:00.000Z') });
        assert.strictEqual(told(), 'Daniel Ong is told: the new start time and the note.');
        draft.set('driver_assigned', { id: 'd2', name: 'Mira Chen' });
        assert.strictEqual(told(), 'Mira Chen is told the order is theirs. Daniel Ong is told it is not theirs any more.');
    });
});
