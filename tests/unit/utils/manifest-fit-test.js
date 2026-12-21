import { allowedPosition, candidateRow, dayFrom, dayWord, fitView, spanLine, stopWords } from '@fleetbase/fleetops-engine/utils/manifest-fit';
import { module, test } from 'qunit';

const at = (minute) => new Date(2026, 11, 21, 10, minute).toISOString();
const stop = (id, closes = null, role = 'dropoff') => ({ id, name: id.toUpperCase(), role, locked: false, location: { latitude: 1.3, longitude: 103.8 }, closes });
const fit = {
    manifest: { id: 'm1' },
    passed: 1,
    position: 1,
    stops: [stop('a', null, 'pickup'), stop('b', at(30)), stop('c', at(20))],
    own: [stop('x', at(50))],
    arrives: [at(5), at(15), at(18)],
    runs: [
        { position: 0, allowed: false, added_distance_m: 900, added_total_s: 300, arrives: [at(10), at(20), at(23)], own_arrives: [at(2)] },
        { position: 1, allowed: true, added_distance_m: 3500, added_total_s: 1140, arrives: [at(5), at(34), at(37)], own_arrives: [at(12)] },
        { position: 2, allowed: true, added_distance_m: 4000, added_total_s: 1200, arrives: [at(5), at(15), at(38)], own_arrives: [at(22)] },
        { position: 3, allowed: true, added_distance_m: 5100, added_total_s: 1320, arrives: [at(5), at(15), at(18)], own_arrives: [at(54)] },
    ],
};

module('Unit | Utility | manifest-fit', function () {
    test('the order is slotted in, with the old and the new times', function (assert) {
        const view = fitView(fit, 1);
        assert.deepEqual(
            view.rows.map(({ label, name, was, time, mark }) => [label, name, was, time, mark]),
            [
                ['2', 'A', null, '10:05', 'pickup'],
                ['3', 'X', null, '10:12', 'ahead'],
                ['4', 'B', '10:15', '10:34', 'late'],
                ['5', 'C', '10:18', '10:37', 'late'],
            ]
        );
        assert.deepEqual(
            view.facts.map(({ value }) => value),
            ['+3.5 km', '+19 min', '2']
        );
        assert.deepEqual(view.warning, { lead: 'B would be 4 min late', rest: 'C 17 min' });
        assert.true(view.isBest);
        assert.deepEqual(view.numbers, [3]);
    });

    test('put last, only the order itself is late', function (assert) {
        const view = fitView(fit, 3);
        assert.deepEqual(view.warning, { lead: 'X would be 4 min late', rest: '' });
        assert.deepEqual([view.isLast, view.isBest, view.rows.at(-1).name], [true, false, 'X']);
    });

    test('a round with no start has no times', function (assert) {
        const bare = { ...fit, arrives: [null, null, null], runs: fit.runs.map((run) => ({ ...run, arrives: [null, null, null], own_arrives: [null] })) };
        const view = fitView(bare, 1);
        assert.deepEqual([view.isTimed, view.warning, view.facts[2].value, view.rows[0].time], [false, null, '–', null]);
    });

    test('a stop never goes ahead of the ones that are locked', function (assert) {
        assert.deepEqual([allowedPosition(fit, 0), allowedPosition(fit, 2), allowedPosition(fit, 9)], [1, 2, 3]);
    });

    test('its words', function (assert) {
        assert.deepEqual([stopWords([3]), stopWords([3, 4]), stopWords([3, 4, 5])], ['stop 3', 'stops 3 and 4', 'stops 3 to 5']);
        assert.deepEqual([spanLine(20), spanLine(2700), spanLine(7500), spanLine(598435)], ['1 min', '45 min', '2 h 5 min', '7 days']);
        const now = new Date(2026, 11, 31, 23, 30);
        assert.deepEqual([dayFrom(0, now), dayFrom(1, now), dayWord('2026-12-31', now), dayWord('2027-01-01', now)], ['2026-12-31', '2027-01-01', 'Today', 'Tomorrow']);
        const row = candidateRow({ manifest_id: 'm', number: 'FP1', driver_name: 'Ken Driver', status: 'published', stop_count: 1, vehicle_name: 'EAS-01', added_distance_m: -400 });
        assert.deepEqual([row.name, row.line, row.short], ['Ken Driver · FP1', 'Published · 1 stop · EAS-01', '−0.4 km']);
    });
});
