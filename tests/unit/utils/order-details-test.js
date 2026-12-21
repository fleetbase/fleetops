import { module, test } from 'qunit';
import { OrderDispatch } from '@fleetbase/fleetops-engine/utils/order-dispatch';
import {
    ageLine,
    customersOf,
    dayTime,
    detailFacts,
    driverCaption,
    itemGroups,
    labelsOf,
    lateAlert,
    liveBar,
    minutesLine,
    progressOf,
    proofSections,
    proofSubject,
    proofTiles,
    proofsAt,
    proofsToCome,
    stopMarker,
    stopRows,
    thinned,
} from '@fleetbase/fleetops-engine/utils/order-details';

const NOW = new Date(2026, 11, 21, 10, 19);
const at = (hour, minute = 0) => new Date(2026, 11, 21, hour, minute).toISOString();

const place = (id, more = {}) => ({ id, public_id: `place_${id}`, name: id.toUpperCase(), latitude: 1.3, longitude: 103.8, ...more });
const meridian = { id: 'mf', name: 'Meridian Foods' };
const lionCity = { id: 'lc', name: 'Lion City Catering' };

/** Five stops: a pickup and four drops. Two are done, the fourth will be late. */
function fiveStops({ customers = false } = {}) {
    const stop = (id, open, close, more = {}) => ({ ...place(id), waypoint_public_id: `waypoint_${id}`, time_window_start: open, time_window_end: close, customer: meridian, ...more });
    const waypoints = [
        stop('jurong', at(9, 15), at(9, 45), { type: 'pickup' }),
        stop('clementi', at(9, 45), at(10, 30)),
        stop('rochester', at(10), at(11)),
        stop('holland', at(10), at(10, 30), customers ? { customer: lionCity } : {}),
        stop('alexandra', at(10), at(11)),
    ];
    const entity = (id, destination, quantity) => ({
        id,
        public_id: `entity_${id}`,
        name: id,
        destination_uuid: destination,
        weight: 18,
        weight_unit: 'kg',
        declared_value: 240,
        currency: 'SGD',
        meta: { quantity },
    });
    const tracked = (id, more) => ({ uuid: id, public_id: `place_${id}`, ...more });
    return {
        id: 'order-1',
        public_id: 'order_1',
        status: 'started',
        started: true,
        started_at: at(9, 22),
        customer: meridian,
        payload: { waypoints, entities: [entity('crate', 'clementi', 3), entity('box', 'holland', 3)] },
        tracker_data: {
            stops: [
                tracked('jurong', { completed: true, status_at: at(9, 45) }),
                tracked('clementi', { completed: true, status_at: at(10, 17) }),
                tracked('rochester', { completed: false }),
                tracked('holland', { completed: false }),
                tracked('alexandra', { completed: false }),
            ],
            active_stop: { uuid: 'rochester' },
            lifecycle: { show_live_eta: true },
            progress: { remaining_distance_m: 8200 },
            eta: { completion_at: at(11, 3) },
            route: {
                duration_s: 840,
                legs: [
                    { stop: tracked('rochester'), eta_at: at(10, 24) },
                    { stop: tracked('holland'), eta_at: at(10, 38) },
                    { stop: tracked('alexandra'), eta_at: at(10, 53) },
                ],
            },
        },
    };
}

const read = (order) => {
    const dispatch = new OrderDispatch(order);
    return { order, dispatch, rows: stopRows(order, dispatch, NOW) };
};

module('Unit | Utility | order-details', function () {
    test('each stop says what is done there, when, and how that is against its window', function (assert) {
        const { rows } = read(fiveStops());

        assert.deepEqual(
            rows.map(({ mark, sub, time, note, noteTone }) => [mark, sub, time, note, noteTone]),
            [
                ['done', 'Picked up 6 items · 09:15–09:45', '09:45', 'Done', 'ok'],
                ['done', 'Dropped 3 items · 09:45–10:30', '10:17', 'Done', 'ok'],
                ['next', '10:00–11:00', '10:24', 'in 5 min', 'muted'],
                ['late', 'Drop 3 items · 10:00–10:30', '10:38', '8 min late', 'critical'],
                ['ahead', '10:00–11:00', '10:53', '7 min to spare', 'warn'],
            ]
        );
    });

    test('several customers are told apart, and the one billed is marked', function (assert) {
        const order = fiveStops({ customers: true });
        const { rows } = read(order);

        assert.deepEqual(
            customersOf(order).map(({ id, stops, tone, isBilled }) => [id, stops, tone, isBilled]),
            [
                ['mf', [1, 2, 3, 5], 'emerald', true],
                ['lc', [4], 'violet', false],
            ]
        );
        assert.strictEqual(rows[3].sub, 'Lion City Catering · Drop 3 items');
        assert.strictEqual(rows[3].customerTone, 'violet');
        assert.strictEqual(customersOf(fiveStops())[0].tone, null, 'one customer needs no colour');
    });

    test('the alert names the first late stop and by how much', function (assert) {
        const { rows } = read(fiveStops());
        const alert = lateAlert(rows);
        assert.strictEqual(alert.title, 'HOLLAND will be 8 min late');
        assert.strictEqual(alert.detail, 'Expected 10:38, its window closes 10:30.');
        assert.strictEqual(lateAlert(rows.slice(0, 3)), null);
    });

    test('nobody is late while the server has no live arrival time', function (assert) {
        const order = fiveStops();
        order.tracker_data.lifecycle.show_live_eta = false;
        order.tracker_data.route.legs = [];
        order.eta = { holland: 999999 };
        const { rows } = read(order);
        assert.strictEqual(rows[3].time, null);
        assert.strictEqual(lateAlert(rows), null);
    });

    test('a dropoff without a window has the order’s', function (assert) {
        const order = {
            status: 'started',
            started: true,
            time_window_end: at(11),
            payload: { pickup: place('a'), dropoff: place('b'), waypoints: [], entities: [{ id: 'x', name: 'Box' }] },
            tracker_data: { route: { legs: [{ stop: { uuid: 'b' }, eta_at: at(11, 5) }] } },
        };
        const { rows } = read(order);
        assert.strictEqual(rows[1].note, '5 min late');
        assert.strictEqual(rows[1].items.length, 1, 'an item with no stop goes to the only one there is');
    });

    test('progress', function (assert) {
        const { order, dispatch, rows } = read(fiveStops());
        const progress = progressOf(order, dispatch, rows);
        assert.strictEqual(progress.done, 2);
        assert.strictEqual(progress.total, 5);
        assert.strictEqual(progress.endsLabel, 'Done by');
        assert.deepEqual(
            progress.segments.map(({ state }) => state),
            ['done', 'done', 'now', 'ahead', 'ahead']
        );
    });

    test('items are under their stop, delivered or on board', function (assert) {
        const order = fiveStops();
        order.payload.entities.push({ id: 'loose', name: 'loose' });
        const { rows } = read(order);
        assert.deepEqual(
            itemGroups(order, rows).map(({ title, items }) => [title, items.map(({ name, quantity, state }) => [name, quantity, state.label])]),
            [
                ['2 · CLEMENTI', [['crate', 3, 'Delivered']]],
                ['4 · HOLLAND', [['box', 3, 'On board']]],
                ['No stop chosen', [['loose', 1, 'On board']]],
            ]
        );
    });

    test('a proof is with the stop, or the item for it, that it was taken of', function (assert) {
        const order = { ...fiveStops(), pod_required: true };
        const { rows } = read(order);
        const proofs = [{ subject_id: 'waypoint_clementi' }, { subject_id: 'entity_crate' }, { subject_id: 'order_1', subject_type: 'order' }];
        assert.deepEqual(proofsAt(rows[1], order, proofs), proofs.slice(0, 2));
        assert.deepEqual(proofsAt(rows[0], order, proofs), [], 'not where it was picked up');
        assert.strictEqual(proofsToCome(order, rows), 'Stops 3, 4 and 5 still to come.');
    });

    test('the bar on the map: under way, before and after', function (assert) {
        const { order, dispatch, rows } = read(fiveStops());
        const live = liveBar(order, dispatch, rows, { now: NOW });
        assert.deepEqual([live.mode, live.label, live.from, live.to], ['live', 'Live, 10:19', '09:22', '11:03']);
        assert.deepEqual(
            live.facts.map(({ label, value }) => `${label} ${value}`),
            ['To go 8.2 km', 'Driving left 14 min']
        );
        assert.true(live.at > 0.5 && live.at < 0.6);

        const before = liveBar({ ...order, started: false, started_at: null, scheduled_at: at(12) }, dispatch, rows, { now: NOW });
        assert.deepEqual([before.mode, before.label, before.from], ['before', 'Not started', 'Today 12:00']);

        const done = liveBar(order, dispatch, rows, { isClosed: true, now: NOW });
        assert.deepEqual([done.mode, done.to], ['done', '10:17'], 'the last stop done, with no closing activity');
        assert.strictEqual(done.facts.find(({ key }) => key === 'on-time').value, '2 of 2');
    });

    test('a marker says what its stop says', function (assert) {
        const { rows } = read(fiveStops());
        assert.deepEqual(stopMarker(rows[1]).caption, { title: 'CLEMENTI', note: 'Delivered 10:17', tone: 'ok' });
        assert.deepEqual(stopMarker(rows[2], { isOpen: true }), { waypointLabel: '3', waypointColor: '#2563eb', isOn: true, caption: { title: 'ROCHESTER', line: 'Next, 10:24' } });
        assert.deepEqual(stopMarker(rows[3]).caption, { title: 'HOLLAND', line: '10:38', note: '8 min late', tone: 'critical' });
        assert.true(stopMarker(rows[4]).isOutlined, 'a stop further ahead is a ring');
    });

    test('the map names the driver and how fresh the location is', function (assert) {
        assert.deepEqual(driverCaption({ name: 'Daniel Ong', online: true }, { location_age_seconds: 8 }), { title: 'Daniel Ong', line: 'Online · 8 s ago' });
        assert.deepEqual(driverCaption({ name: 'Daniel Ong' }), { title: 'Daniel Ong', line: '' });
        assert.strictEqual(driverCaption(null), null);
    });

    test('only the fields an order has are shown', function (assert) {
        assert.deepEqual(
            detailFacts({ public_id: 'order_1', created_at: at(8, 41), created_by_name: 'Aisha', orchestrator_priority: 50, time_window_start: at(9, 45), time_window_end: at(11) }, NOW).map(
                ({ key, value }) => [key, value]
            ),
            [
                ['order-id', 'order_1'],
                ['created', 'Today 08:41, by Aisha'],
                ['window', 'Today 09:45–11:00'],
                ['priority', '50 of 100'],
            ]
        );
    });

    test('times and ages in words', function (assert) {
        assert.strictEqual(minutesLine(65), '1 h 05 min');
        assert.strictEqual(minutesLine(undefined), null);
        assert.strictEqual(dayTime(new Date(2026, 11, 20, 18), NOW), 'Yesterday 18:00');
        assert.strictEqual(dayTime(new Date(2025, 11, 20, 18), NOW), '20 Dec 2025, 18:00');
        assert.strictEqual(dayTime(null), null);
        assert.strictEqual(ageLine(8), '8 s ago');
        assert.strictEqual(ageLine(null), null);
        assert.strictEqual(ageLine(90000), '1 day ago');
    });

    test('a long trip is thinned to its ends and an even spread', function (assert) {
        const all = Array.from({ length: 1000 }, (_, index) => index);
        const some = thinned(all, 5);
        assert.deepEqual(some, [0, 250, 500, 749, 999]);
        assert.strictEqual(thinned([1, 2], 5).length, 2);
    });

    test('labels: the stops with one of their own, and the items saved', function (assert) {
        const stops = [
            { label: '1', name: 'Hub', waypoint: { waypoint_public_id: 'waypoint_1' } },
            { label: 'D', name: 'Shop', waypoint: null },
        ];
        const labels = labelsOf({ payload: { entities: [{ public_id: 'entity_1', name: 'Crate' }, { name: 'Not saved' }] } }, stops);

        assert.deepEqual(labels.stops, [{ id: 'waypoint_1', label: '1 · Hub' }]);
        assert.deepEqual(
            labels.items.map(({ id, label }) => [id, label]),
            [['entity_1', 'Crate']]
        );
    });

    test('a proof is shown once, those of the whole order last', function (assert) {
        const stops = [{ role: 'waypoint', label: '1', items: [{ public_id: 'entity_1' }], waypoint: { waypoint_public_id: 'waypoint_1' } }];
        const proofs = [
            { id: 'b', subject_id: 'order_1', subject_type: 'order', type: 'photo', url: 'b.jpg' },
            { id: 'a', subject_id: 'waypoint_1', subject_type: 'waypoint', type: 'photo', url: 'a.jpg' },
        ];

        assert.deepEqual(
            proofTiles({ payload: { waypoints: [{}] } }, stops, proofs).map(({ id, stop }) => [id, stop ?? null]),
            [
                ['a', '1'],
                ['b', null],
            ]
        );
    });

    test('a done stop without its proof is missing it, one to come says what it needs', function (assert) {
        const order = { payload: { waypoints: [{}] }, pod_required: true, pod_method: 'signature' };
        const stop = (label, completed) => ({ key: label, role: 'waypoint', label, name: label, completed, time: '10:24', items: [], waypoint: { waypoint_public_id: `waypoint_${label}` } });
        const proofs = [{ id: 'a', subject_id: 'waypoint_1', subject_type: 'waypoint', type: 'photo', data: { added_late: true, added_by: 'Aisha' } }];
        const { sections, rest } = proofSections(order, [stop('1', true), stop('2', true), stop('3', false)], proofs, false);

        assert.deepEqual(
            sections.map(({ missing, line, canAdd }) => [missing, line, canAdd]),
            [
                [null, null, true],
                ['No signature', null, true],
                [null, 'Needs a signature. Expected 10:24.', false],
            ]
        );
        assert.strictEqual(sections[0].tiles[0].late, 'Added later by Aisha');
        assert.deepEqual(rest, []);
        assert.strictEqual(proofSubject(stop('2', true)), 'waypoint_2');
        assert.strictEqual(proofSubject({ role: 'dropoff', place: { public_id: 'place_1' } }), null);
        assert.strictEqual(proofSubject({ role: 'pickup', place: { public_id: 'place_1' } }), 'place_1');
    });
});
