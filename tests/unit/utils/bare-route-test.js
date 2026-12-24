import { module, test } from 'qunit';
import bareRoute from '@fleetbase/fleetops-engine/utils/bare-route';

module('Unit | Utility | bare-route', function () {
    test('it has the stops and what holds them all, and no line', function (assert) {
        const stops = [
            [1.3, 103.9],
            [1.4, 103.7],
            [1.2, 103.8],
        ];

        assert.deepEqual(bareRoute(stops), {
            engine: null,
            waypoints: stops,
            coordinates: [],
            bounds: [
                [1.2, 103.7],
                [1.4, 103.9],
            ],
            summary: {},
            legs: [],
        });
    });
});
