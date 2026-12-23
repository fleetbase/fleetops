import { module, test } from 'qunit';
import { bestInsertIndex, drivenPart, moveToDay, planStops, routeLegs, routeTotals, timeOnDay } from '@fleetbase/fleetops-engine/utils/route-plan';

const at = (time) => timeOnDay(time, new Date(2026, 11, 21));

module('Unit | Utility | route-plan', function () {
    test('every engine’s distances and times are km and minutes', function (assert) {
        assert.deepEqual(routeTotals({ engine: 'osrm', summary: { totalDistance: 17800, totalTime: 1620 } }), { km: 17.8, minutes: 27 });
        assert.deepEqual(routeTotals({ engine: 'valhalla', summary: { totalDistance: 17.8, totalTime: 1620 } }), { km: 17.8, minutes: 27 });
        assert.strictEqual(routeTotals({ summary: {} }), null);
        assert.deepEqual(routeLegs({ legs: [{ distance: 8400, duration: 660, summary: '' }] }), [{ km: 8.4, minutes: 11 }]);
        assert.deepEqual(routeLegs({ legs: [{ summary: { length: 8.4, time: 660 } }] }), [{ km: 8.4, minutes: 11 }]);
    });

    test('a stop is reached after the one before was served, and waits for its window', function (assert) {
        const stops = [
            { time_window_start: at('09:15'), time_window_end: at('09:45'), service_time: 900 },
            { time_window_start: at('10:00'), service_time: 600 },
            { time_window_end: at('10:20') },
            { time_window_end: at('10:15') },
        ];
        const legs = [{ minutes: 11 }, { minutes: 5 }, { minutes: 5 }];
        const plan = planStops(stops, legs, at('09:00'));

        assert.deepEqual(
            plan.map(({ arrives, state }) => [arrives.getTime(), state]),
            [
                [at('09:15').getTime(), 'ok'],
                [at('09:41').getTime(), 'ok'],
                [at('10:15').getTime(), 'tight'],
                [at('10:20').getTime(), 'late'],
            ]
        );
        assert.strictEqual(plan[2].spare, 5);
        assert.strictEqual(planStops(stops, [], at('09:00')), null, 'not without the legs');
    });

    test('a new stop goes where it adds the least, never first', function (assert) {
        const line = [
            [1.3, 103.7],
            [1.3, 103.8],
            [1.3, 103.9],
        ];
        assert.strictEqual(bestInsertIndex(line, [1.31, 103.85]), 2);
        assert.strictEqual(bestInsertIndex(line, [1.3, 103.95]), 3);
        assert.strictEqual(bestInsertIndex(line, [1.3, 103.6]), 1);
        assert.strictEqual(bestInsertIndex([], [1, 1]), 0);
    });

    test('times keep to the order’s day', function (assert) {
        assert.strictEqual(timeOnDay('', new Date()), null);
        assert.deepEqual(moveToDay(at('10:30'), new Date(2026, 11, 24, 8)), new Date(2026, 11, 24, 10, 30));
    });

    test('a route whose legs were merged is split where it passes the stops', function (assert) {
        const legs = routeLegs({
            engine: 'valhalla',
            waypoints: [
                [0, 0],
                [0, 1],
                [0, 4],
            ],
            coordinates: [
                [0, 0],
                [0, 1],
                [0, 2],
                [0, 4],
            ],
            summary: { totalDistance: 40, totalTime: 2400 },
            legs: [{ summary: { length: 40, time: 2400 } }],
        });
        assert.deepEqual(
            legs.map(({ km, minutes }) => [Math.round(km), Math.round(minutes)]),
            [
                [10, 10],
                [30, 30],
            ]
        );
    });

    test('the part already driven ends at the driver, else at the last stop done', function (assert) {
        const line = [0, 1, 2, 3, 4].map((step) => [1.3, 103.8 + step * 0.01]);
        assert.deepEqual(drivenPart(line, []), [], 'nothing done yet');
        assert.strictEqual(drivenPart(line, [line[0], line[2]]).length, 3);
        assert.strictEqual(drivenPart(line, [line[0], line[2]], line[3]).length, 4);
        assert.strictEqual(drivenPart(line, [line[0], line[2]], [1.4, 103.9]).length, 3, 'a driver off the route adds nothing');
        const back = [...line, ...[...line].reverse()];
        assert.strictEqual(drivenPart(back, [line[0], line[2]]).length, 3, 'the first time past a stop, not the way back');
    });
});
