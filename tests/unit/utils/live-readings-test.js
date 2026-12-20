import { module, test } from 'qunit';
import { compassPoint, elapsed, readingOf, recordReading, seedReading, speedLabel } from '@fleetbase/fleetops-engine/utils/live-readings';

const T = Date.parse('2026-12-18T10:00:00Z');

module('Unit | Utility | live-readings', function () {
    test('it knows since when a vehicle stands still once it saw it stop', function (assert) {
        recordReading('v-stop', { speed: 42, heading: 47, at: T });
        assert.false(readingOf('v-stop').isStopped);

        recordReading('v-stop', { speed: 0, heading: 47, at: T + 1000 });
        recordReading('v-stop', { speed: 0, heading: 47, at: T + 9000 });
        assert.true(readingOf('v-stop').isStopped);
        assert.strictEqual(readingOf('v-stop').stoppedAt, T + 1000, 'since the first report of it');

        recordReading('v-stop', { speed: 20, at: T + 12000 });
        assert.strictEqual(readingOf('v-stop').stoppedAt, null);
        assert.strictEqual(readingOf('v-stop').heading, 47, 'an update without a heading keeps the last');
    });

    test('a vehicle found standing is stopped, for an unknown time', function (assert) {
        seedReading('v-found', { speed: 0, at: '2026-12-18T09:00:00Z' });
        assert.true(readingOf('v-found').isStopped);
        assert.strictEqual(readingOf('v-found').stoppedAt, null);
    });

    test('a late report or an older answer from the server never replaces a newer one', function (assert) {
        recordReading('v-late', { speed: 30, at: T });
        recordReading('v-late', { speed: 99, at: T - 5000 });
        seedReading('v-late', { speed: 5, at: '2026-12-18T09:00:00Z', order: { id: 'o1', reference: 'FB-1' } });

        assert.strictEqual(readingOf('v-late').speed, 30);
        assert.strictEqual(readingOf('v-late').order.reference, 'FB-1', 'its order is taken all the same');
    });

    test('an unknown speed or heading is not zero', function (assert) {
        assert.strictEqual(speedLabel(null), null);
        assert.strictEqual(speedLabel('41.6'), '42 km/h');
        assert.strictEqual(compassPoint(-1), null);
        assert.strictEqual(recordReading('v-unknown', { speed: -1, heading: -1, at: T }).speed, null, 'a phone sends -1 for a speed it does not know');
        assert.deepEqual([0, 47, 180, 350].map(compassPoint), ['N', 'NE', 'S', 'N']);
        assert.false(readingOf('v-nothing').isStopped);
    });

    test('time passed is told in its largest unit', function (assert) {
        const ago = (seconds) => elapsed(T - seconds * 1000, T);
        assert.deepEqual([2, 12, 200, 7300, 180000].map(ago), [
            { key: 'now', count: 0 },
            { key: 'seconds', count: 12 },
            { key: 'minutes', count: 3 },
            { key: 'hours', count: 2 },
            { key: 'days', count: 2 },
        ]);
        assert.strictEqual(elapsed(null, T), null);
    });
});
