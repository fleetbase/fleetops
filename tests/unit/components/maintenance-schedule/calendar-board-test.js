import { module, test } from 'qunit';
import { daysFrom, needsScheduling, DUE_SOON_DAYS } from '@fleetbase/fleetops-engine/components/maintenance-schedule/calendar-board';

const TODAY = new Date(2026, 10, 25, 15, 30);
const on = (day) => new Date(2026, 10, day, 9, 0);

module('Unit | Component | maintenance-schedule/calendar-board (H3)', function () {
    test('daysFrom counts whole days, whatever the time of day', function (assert) {
        assert.strictEqual(daysFrom(on(25), TODAY), 0);
        assert.strictEqual(daysFrom(on(26), TODAY), 1);
        assert.strictEqual(daysFrom(on(22), TODAY), -3);
    });

    test('needsScheduling: overdue first (most overdue first), then due soon (soonest first)', function (assert) {
        const schedules = [
            { id: 'later', next_due_date: on(25 + DUE_SOON_DAYS + 1) },
            { id: 'soon', next_due_date: on(28) },
            { id: 'today', next_due_date: on(25) },
            { id: 'late', next_due_date: on(24) },
            { id: 'very-late', next_due_date: on(20) },
            { id: 'flagged', status: 'overdue' },
            { id: 'paused', status: 'paused', next_due_date: on(20) },
            { id: 'undated' },
            null,
        ];
        const { overdue, dueSoon } = needsScheduling(schedules, TODAY);

        assert.deepEqual(
            overdue.map(({ schedule, days }) => [schedule.id, days]),
            [
                ['very-late', 5],
                ['late', 1],
                ['flagged', 0],
            ]
        );
        assert.deepEqual(
            dueSoon.map(({ schedule, days }) => [schedule.id, days]),
            [
                ['today', 0],
                ['soon', 3],
            ]
        );
    });

    test('needsScheduling copes with nothing', function (assert) {
        assert.deepEqual(needsScheduling(undefined), { overdue: [], dueSoon: [] });
    });
});
