import Service from '@ember/service';
import { module, test } from 'qunit';
import { setupTest } from 'dummy/tests/helpers';
import { addDays, startOfWeek } from 'date-fns';
import FleetScheduleController, { shiftTone } from '@fleetbase/fleetops-engine/controllers/operations/scheduler/fleet-schedule';
import { fromWallClock, toWallClock } from '@fleetbase/ember-ui/utils/zoned-time';

/** The user's zone in these tests: not the browser's, and a quarter hour off any whole-hour one. */
const ZONE = 'Asia/Kathmandu';

/** The instant `hour` o'clock on day `day` of the week of May 4, on the user's clock. */
const at = (day, hour) => fromWallClock(new Date(2026, 4, 4 + day, hour), ZONE).toISOString();

class CurrentUserStub extends Service {
    getOption(key) {
        return { timezone: ZONE }[key];
    }
}

class StoreStub extends Service {
    queries = [];

    async query(model, params) {
        this.queries.push([model, params]);
        return { toArray: () => [] };
    }
}

class NotificationsStub extends Service {
    successes = [];
    errors = [];

    success(message) {
        this.successes.push(message);
    }

    serverError(error) {
        this.errors.push(error);
    }
}

/** A shift record: saves, or fails to when told. */
function shift(props, { fail = false } = {}) {
    return {
        id: props.id,
        status: 'scheduled',
        ...props,
        saved: 0,
        setProperties(values) {
            Object.assign(this, values);
        },
        async save() {
            this.saved++;
            if (fail) {
                throw new Error('nope');
            }
        },
    };
}

function dragEvent() {
    return {
        prevented: 0,
        dataTransfer: {
            setData(type, value) {
                this.value = value;
            },
        },
        preventDefault() {
            this.prevented++;
        },
    };
}

module('Unit | Controller | operations/scheduler/fleet-schedule (canvas, R2)', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:store', StoreStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:current-user', CurrentUserStub);
        this.store = this.owner.lookup('service:store');
        this.notifications = this.owner.lookup('service:notifications');
        this.owner.register('controller:fleet-schedule', FleetScheduleController);
        this.controller = this.owner.lookup('controller:fleet-schedule');
        this.controller.weekStart = new Date(2026, 4, 4);
        this.controller.loadedFrom = new Date(2026, 4, 4);
        this.controller.drivers = [
            { id: 'ava', name: 'Ava Driver' },
            { id: 'ken', name: 'Ken' },
        ];
    });

    test('a shift is morning, late or night by when it starts', function (assert) {
        assert.strictEqual(shiftTone(new Date(2026, 4, 4, 6)), 'is-morning');
        assert.strictEqual(shiftTone(new Date(2026, 4, 4, 14)), 'is-late');
        assert.strictEqual(shiftTone(new Date(2026, 4, 4, 22)), 'is-night');
        assert.strictEqual(shiftTone(new Date(2026, 4, 4, 2)), 'is-night');
    });

    test('the week: its days, its label, and whether it is this one', function (assert) {
        const { days } = this.controller;
        assert.deepEqual(
            days.map((day) => `${day.weekday} ${day.label}`),
            ['Mon 4', 'Tue 5', 'Wed 6', 'Thu 7', 'Fri 8', 'Sat 9', 'Sun 10']
        );
        assert.strictEqual(this.controller.weekLabel, 'May 4 – 10, 2026');
        assert.false(this.controller.isThisWeek);

        this.controller.weekStart = new Date(2026, 3, 27);
        assert.strictEqual(this.controller.weekLabel, 'Apr 27 – May 3, 2026', 'across months');

        this.controller.weekStart = startOfWeek(toWallClock(new Date(), ZONE), { weekStartsOn: 1 });
        assert.true(this.controller.isThisWeek);
        assert.true(this.controller.days.some((day) => day.isToday));
    });

    test("a row per driver: each day's shifts in order, time off, the week's hours; coverage per day", function (assert) {
        this.controller.scheduleItems = [
            shift({ id: 's2', assignee_uuid: 'ava', start_at: at(0, 14), end_at: at(0, 22) }),
            shift({ id: 's1', assignee_uuid: 'ava', start_at: at(0, 6), end_at: at(0, 10), title: 'Early' }),
            shift({ id: 's3', assignee_uuid: 'ken', start_at: at(1, 6), end_at: at(1, 14) }),
            shift({ id: 'x', assignee_uuid: 'ken', start_at: at(2, 6), end_at: at(2, 14), status: 'cancelled' }),
            shift({ id: 'bad', assignee_uuid: 'ken', start_at: 'nope' }),
            shift({ id: 'open', assignee_uuid: 'ken', start_at: at(3, 9) }),
        ];
        this.controller.exceptions = [
            { status: 'approved', subject_uuid: 'ava', start_at: at(4, 0), end_at: at(6, 0) },
            { status: 'pending', subject_uuid: 'ken', start_at: at(4, 0), end_at: at(5, 0) },
            { status: 'approved', subject_uuid: 'ken', start_at: 'nope' },
            { status: 'approved', subject_uuid: 'ken', start_at: at(6, 8) },
        ];

        const [ava, ken] = this.controller.rows;
        assert.strictEqual(ava.initials, 'AD');
        assert.deepEqual(
            ava.cells[0].shifts.map((s) => [s.label, s.tone, s.title]),
            [
                ['06:00–10:00', 'is-morning', 'Early'],
                ['14:00–22:00', 'is-late', undefined],
            ]
        );
        assert.strictEqual(ava.hours, 12);
        assert.deepEqual(
            ava.cells.map((cell) => cell.isOff),
            [false, false, false, false, true, true, false],
            'time off through the end, not the day it ends at midnight'
        );
        assert.strictEqual(ken.hours, 8, 'no cancelled, unreadable or open-ended hours');
        assert.strictEqual(ken.cells[2].shifts.length, 0);
        assert.strictEqual(ken.cells[3].shifts[0].label, '09:00–09:00');
        assert.false(ken.cells[4].isOff, 'only approved time off');
        assert.true(ken.cells[6].isOff, 'a moment of time off marks its day');
        assert.deepEqual(
            this.controller.coverage.map((day) => day.count),
            [1, 1, 0, 1, 0, 0, 0]
        );
    });

    test('a week within what is loaded shows at once; past it, it loads from that week', async function (assert) {
        this.controller.showNextWeek();
        assert.deepEqual(this.controller.weekStart, new Date(2026, 4, 11));
        assert.strictEqual(this.store.queries.length, 0, 'loaded already');

        this.controller.showPreviousWeek();
        this.controller.showPreviousWeek();
        assert.deepEqual(this.controller.weekStart, new Date(2026, 3, 27));
        await this.controller.loadScheduleItems.last;
        assert.deepEqual(this.controller.loadedFrom, new Date(2026, 3, 27));
        assert.strictEqual(this.store.queries[0][1].start_at_gte, this.controller.windowStart);

        for (let i = 0; i < 5; i++) {
            this.controller.showNextWeek();
        }
        assert.deepEqual(this.controller.loadedFrom, addDays(new Date(2026, 3, 27), 35), 'past the five weeks loaded');

        this.controller.showThisWeek();
        assert.true(this.controller.isThisWeek);
    });

    test('a shift dropped on another cell moves there: same hours, that driver', async function (assert) {
        const item = shift({ id: 's1', assignee_uuid: 'ava', start_at: at(0, 6), end_at: at(0, 14) });
        this.controller.scheduleItems = [item];
        const wed = this.controller.days[2];

        const over = dragEvent();
        this.controller.onCellDragOver(over);
        assert.strictEqual(over.prevented, 0, 'nothing dragged, no drop');

        const start = dragEvent();
        this.controller.onShiftDragStart(item, start);
        assert.strictEqual(start.dataTransfer.value, 's1');
        this.controller.onCellDragOver(over);
        assert.strictEqual(over.prevented, 1);
        assert.strictEqual(over.dataTransfer.dropEffect, 'move');

        await this.controller.onCellDrop({ id: 'ken' }, wed, dragEvent());
        assert.strictEqual(item.assignee_uuid, 'ken');
        assert.strictEqual(item.start_at, at(2, 6));
        assert.strictEqual(item.end_at, at(2, 14));
        assert.strictEqual(item.saved, 1);
        assert.strictEqual(this.notifications.successes.length, 1);

        await this.controller.onCellDrop({ id: 'ken' }, wed, dragEvent());
        assert.strictEqual(item.saved, 1, 'nothing dragged, nothing moves');

        this.controller.onShiftDragStart(item, dragEvent());
        await this.controller.onCellDrop({ id: 'ken' }, wed, dragEvent());
        assert.strictEqual(item.saved, 1, 'dropped where it was');
    });

    test("the grid is on the user's clock: its weeks load as that zone's instants, and a new driver schedule is in it", function (assert) {
        assert.strictEqual(this.controller.timezone, ZONE);
        assert.strictEqual(new Date(this.controller.windowStart).toISOString(), '2026-05-03T18:15:00.000Z', 'Monday midnight in Kathmandu');
        this.controller.loadedFrom = this.controller.weekStart = startOfWeek(toWallClock(new Date(), ZONE), { weekStartsOn: 1 });
        assert.true(this.controller.isThisWeek, "this week is the user's");
    });

    test("the classic calendar shows shifts and time off on the user's clock, and a drop there is that instant", async function (assert) {
        const item = shift({ id: 's1', assignee_uuid: 'ava', start_at: at(0, 6), end_at: at(0, 14) });
        this.controller.scheduleItems = [item];
        this.controller.exceptions = [{ id: 'e', status: 'approved', subject_uuid: 'ava', start_at: at(1, 0), end_at: at(2, 0) }];
        const [shiftEvent, offEvent] = this.controller.events;
        assert.deepEqual(shiftEvent.start, new Date(2026, 4, 4, 6));
        assert.deepEqual(shiftEvent.end, new Date(2026, 4, 4, 14));
        assert.deepEqual(offEvent.start, new Date(2026, 4, 5));

        await this.controller.onEventDrop({
            event: { start: new Date(2026, 4, 6, 8), end: new Date(2026, 4, 6, 16), extendedProps: { scheduleItem: item } },
            newResource: { id: 'ken' },
            revert() {},
        });
        assert.strictEqual(item.start_at, at(2, 8));
        assert.strictEqual(item.end_at, at(2, 16));
        assert.strictEqual(item.assignee_uuid, 'ken');
    });

    test('a move that fails to save goes back', async function (assert) {
        const item = shift({ id: 's1', assignee_uuid: 'ava', start_at: at(0, 6) }, { fail: true });
        this.controller.scheduleItems = [item];
        this.controller.onShiftDragStart(item, dragEvent());
        await this.controller.onCellDrop({ id: 'ken' }, this.controller.days[1], dragEvent());

        assert.strictEqual(item.assignee_uuid, 'ava');
        assert.strictEqual(item.start_at, at(0, 6));
        assert.strictEqual(this.notifications.errors.length, 1);

        const broken = shift({ id: 'b', assignee_uuid: 'ava', start_at: 'nope' });
        this.controller.onShiftDragStart(broken, dragEvent());
        await this.controller.onCellDrop({ id: 'ken' }, this.controller.days[1], dragEvent());
        assert.strictEqual(broken.saved, 0, 'an unreadable shift stays');
    });
});
