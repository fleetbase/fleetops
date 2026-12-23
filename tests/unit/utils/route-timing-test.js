import { module, test } from 'qunit';
import { ROUTE_FILTERS, filterCounts, lateMinutes, matchesFilter, matchesQuery, nextStop, stopGlyph } from '@fleetbase/fleetops-engine/utils/route-timing';

const route = (id, state, extra = {}) => ({ id, state, ...extra });

module('Unit | Utility | route-timing', function () {
    test('active keeps routes being driven, late or not; the others keep their own state', function (assert) {
        const routes = [route('a', 'in_progress'), route('b', 'delayed'), route('c', 'scheduled'), route('d', 'completed')];

        assert.deepEqual(ROUTE_FILTERS, ['active', 'scheduled', 'delayed', 'completed']);
        assert.deepEqual(
            routes.filter((r) => matchesFilter(r, 'active')).map((r) => r.id),
            ['a', 'b']
        );
        assert.deepEqual(filterCounts(routes), { active: 2, scheduled: 1, delayed: 1, completed: 1 });
        assert.true(matchesFilter(routes[2], 'unknown'), 'an unknown filter keeps every route');
    });

    test('the search matches the route, its driver, its vehicle and its plate', function (assert) {
        const r = route('MAN-1', 'in_progress', { driver: { name: 'Ana Lim' }, vehicle: { name: 'Van 4', plate_number: 'SG 123' } });

        assert.true(matchesQuery(r, ''));
        assert.true(matchesQuery(r, 'man-1'));
        assert.true(matchesQuery(r, 'ana'));
        assert.true(matchesQuery(r, 'van'));
        assert.true(matchesQuery(r, 'sg 1'));
        assert.false(matchesQuery(r, 'truck'));
    });

    test('the next stop is the current one, else the first not done', function (assert) {
        const stops = [
            { id: 1, status: 'completed' },
            { id: 2, status: 'skipped' },
            { id: 3, status: 'pending' },
            { id: 4, status: 'pending' },
        ];

        assert.strictEqual(nextStop({ stops, current_stop_id: 4 }).id, 4);
        assert.strictEqual(nextStop({ stops }).id, 3);
        assert.strictEqual(nextStop({ stops: [{ id: 1, status: 'completed' }] }), null);
        assert.strictEqual(nextStop(null), null);
    });

    test('lateness is whole minutes, none when not late, and each timing has its glyph', function (assert) {
        assert.strictEqual(lateMinutes(600), 10);
        assert.strictEqual(lateMinutes(89), 1);
        assert.strictEqual(lateMinutes(0), null);
        assert.strictEqual(lateMinutes(null), null);

        assert.strictEqual(stopGlyph('on_time'), '✓');
        assert.strictEqual(stopGlyph('delayed'), '!');
        assert.strictEqual(stopGlyph('not_visited'), '×');
        assert.strictEqual(stopGlyph('upcoming'), '');
    });
});
