import Service from '@ember/service';
import { module, test } from 'qunit';
import { settled } from '@ember/test-helpers';
import { setupTest } from 'dummy/tests/helpers';
import { rangeLabelOf, orderTitleOf, partiesOf, routeLabelOf } from '@fleetbase/fleetops-engine/controllers/operations/scheduler/index';
import { toWallClock } from '@fleetbase/ember-ui/utils/zoned-time';

class SocketStub extends Service {
    listened = [];
    callbacks = {};
    channels = [];
    closed = [];
    // Channels named here are only "subscribed" when subscribeNow() runs, like the real
    // service, which subscribes a moment after listen() returns.
    deferred = new Set();

    listen(name, callback) {
        this.listened.push(name);
        this.callbacks[name] = callback;
        if (!this.deferred.has(name)) {
            this.subscribeNow(name);
        }

        return Promise.resolve();
    }

    subscribeNow(name) {
        this.channels = [...this.channels, { name, close: () => this.closed.push(name) }];
    }

    closeChannels() {
        throw new Error('the scheduler must not close every channel');
    }
}

class StoreStub extends Service {
    pushed = [];

    pushPayload(modelName, payload) {
        this.pushed.push([modelName, payload]);
    }

    peekAll() {
        return [];
    }
}

module('Unit | Controller | operations/scheduler/index', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:socket', SocketStub);
        this.owner.register('service:store', StoreStub);
        this.socket = this.owner.lookup('service:socket');
        this.controller = this.owner.lookup('controller:operations/scheduler/index');
        this.controller.drivers = [{ id: 'driver_a' }, { id: 'driver_b' }, {}];
    });

    test('it listens on each driver channel and not on a company orders channel', async function (assert) {
        await this.controller.subscribeToRealTimeUpdates();
        await this.controller.subscribeToRealTimeUpdates();

        assert.deepEqual(this.socket.listened, ['driver.driver_a', 'driver.driver_b'], 'one listener per driver, opened once');
        assert.notOk(
            this.socket.listened.some((name) => name.startsWith('company.')),
            'the dead company orders channel is gone'
        );
    });

    test('teardown closes only the channels the board opened', async function (assert) {
        this.socket.subscribeNow('chat_channel.abc');
        await this.controller.subscribeToRealTimeUpdates();

        this.controller.unsubscribeFromRealTimeUpdates();
        await settled();

        assert.deepEqual(this.socket.closed.sort(), ['driver.driver_a', 'driver.driver_b'], 'chat and other channels stay open');

        this.controller.unsubscribeFromRealTimeUpdates();
        await settled();
        assert.strictEqual(this.socket.closed.length, 2, 'a second teardown has nothing to close');
    });

    test('teardown also closes a channel the socket subscribed after teardown began', async function (assert) {
        this.socket.deferred.add('driver.driver_b');
        await this.controller.subscribeToRealTimeUpdates();

        this.controller.unsubscribeFromRealTimeUpdates();
        assert.deepEqual(this.socket.closed, ['driver.driver_a']);

        this.socket.subscribeNow('driver.driver_b');
        await settled();

        assert.deepEqual(this.socket.closed, ['driver.driver_a', 'driver.driver_b']);
    });

    test('the delayed sweep leaves a channel the board opened again', async function (assert) {
        this.socket.deferred.add('driver.driver_b');
        await this.controller.subscribeToRealTimeUpdates();
        this.controller.unsubscribeFromRealTimeUpdates();

        // The board is entered again before the sweep runs.
        await this.controller.subscribeToRealTimeUpdates();
        this.socket.subscribeNow('driver.driver_b');
        await settled();

        assert.deepEqual(this.socket.closed, ['driver.driver_a']);
    });

    test('teardown closes the handles the socket service gave for its channels', async function (assert) {
        const closedHandles = [];
        this.socket.listen = (channelId) => Promise.resolve({ channelId, close: () => closedHandles.push(channelId) });
        await this.controller.subscribeToRealTimeUpdates();

        this.controller.unsubscribeFromRealTimeUpdates();
        await settled();

        assert.deepEqual(closedHandles, ['driver.driver_a', 'driver.driver_b']);
        assert.deepEqual(this.socket.closed, [], 'nothing is closed by name');

        this.controller.unsubscribeFromRealTimeUpdates();
        assert.strictEqual(closedHandles.length, 2, 'a second teardown has nothing to close');
    });

    test('a channel still opening when the board is left is closed once it opens', async function (assert) {
        const closedHandles = [];
        this.socket.listen = (channelId) => Promise.resolve({ channelId, close: () => closedHandles.push(channelId) });
        const opening = this.controller.subscribeToRealTimeUpdates();
        this.controller.unsubscribeFromRealTimeUpdates();
        await opening;

        assert.deepEqual(closedHandles, ['driver.driver_a', 'driver.driver_b']);
    });

    test('driver events update the store but location pings do not', async function (assert) {
        const store = this.owner.lookup('service:store');
        await this.controller.subscribeToRealTimeUpdates();

        const callback = this.socket.callbacks['driver.driver_a'];
        callback({ event: 'driver.location_changed', data: { id: 'driver_a' } });
        callback({ event: 'driver.updated', data: {} });
        callback({ event: 'driver.updated', data: { id: 'driver_a', status: 'active' } });

        assert.deepEqual(store.pushed, [['driver', { driver: { id: 'driver_a', status: 'active' } }]]);
    });
});

/** Two orders to plan, for the canvas tests. */
class PlanningStoreStub extends StoreStub {
    peekAll() {
        return [
            { id: 'a', status: 'created' },
            { id: 'b', status: 'dispatched' },
        ];
    }
}

module('Unit | Controller | operations/scheduler/index (canvas, R1)', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.owner.register('service:store', PlanningStoreStub);
        this.owner.register(
            'service:current-user',
            class extends Service {
                timezone = 'Asia/Singapore';
                company = { timezone: 'Europe/London' };
                getOption(key) {
                    return { timezone: 'Asia/Kathmandu' }[key];
                }
            }
        );
        this.owner.register(
            'service:canvas-shell',
            class extends Service {
                isCanvas = true;
            }
        );
        this.controller = this.owner.lookup('controller:operations/scheduler/index');
    });

    test("the board is in the zone the user picked, not the company's or the browser's", function (assert) {
        assert.strictEqual(this.controller.timezone, 'Asia/Kathmandu');
        assert.strictEqual(this.controller.companyTimezone, 'Europe/London', 'kept for the schedules a driver gets');
        const now = this.controller.calendarNow;
        const expected = toWallClock(new Date(), 'Asia/Kathmandu');
        assert.true(Math.abs(now - expected) < 5000);
        assert.strictEqual(this.controller.viewDate.getDate(), expected.getDate(), "it opens on today in the user's zone");
    });

    test('the window bar names the day or the week the calendar shows', function (assert) {
        assert.strictEqual(rangeLabelOf(new Date(2026, 4, 5), new Date(2026, 4, 6), 'day'), 'Tue, May 5');
        assert.strictEqual(rangeLabelOf(new Date(2026, 4, 4), new Date(2026, 4, 11), 'week'), 'May 4 – 10, 2026');
        assert.strictEqual(rangeLabelOf(new Date(2026, 3, 27), new Date(2026, 4, 4), 'week'), 'Apr 27 – May 3, 2026', 'across months');
        assert.strictEqual(rangeLabelOf(new Date(2026, 4, 4), undefined, 'week'), 'Mon, May 4', 'a day until the calendar reports its range');
        assert.strictEqual(rangeLabelOf(new Date('nope'), undefined, 'week'), '');
        assert.strictEqual(rangeLabelOf(null), '');
    });

    test('the label follows the calendar after its render', async function (assert) {
        this.controller.viewRange = 'week';
        this.controller.onDatesSet({ start: new Date(2026, 4, 4), end: new Date(2026, 4, 11) });
        await settled();
        assert.strictEqual(this.controller.rangeLabel, 'May 4 – 10, 2026');
        assert.strictEqual(this.controller.calendarOptions.datesSet, this.controller.onDatesSet);
    });

    test('a tile carries its status class; the canvas has no calendar title', function (assert) {
        const { eventClassNames } = this.controller.calendarOptions;
        assert.deepEqual(eventClassNames({ event: { extendedProps: { status: 'dispatched' } } }), ['is-dispatched']);
        assert.deepEqual(eventClassNames({ event: { extendedProps: {} } }), []);
        assert.deepEqual(eventClassNames({}), []);
        assert.deepEqual(this.controller.calendarHeaderToolbar, { start: '', center: '', end: '' });
    });

    test('driver lanes and tiles are canvas markup, their names escaped', function (assert) {
        const { html } = this.controller.renderResourceLabel({
            resource: { extendedProps: { driver: { name: 'Ava <b>Driver</b>' }, workload: { assigned: 9, capacity: 10, percentage: 90 } } },
        });
        assert.true(html.includes('fleetops-scheduler-driver is-full'));
        assert.true(html.includes('Ava &lt;b&gt;Driver&lt;/b&gt;'));
        assert.true(html.includes('>A&lt;<'), 'initials, escaped too');
        assert.true(html.includes('width:90%') && html.includes('9/10'));
        assert.true(this.controller.renderResourceLabel({ resource: { extendedProps: { driver: { name: 'Ken' }, workload: { percentage: 75 } } } }).html.includes('is-busy'));
        assert.true(this.controller.renderResourceLabel({ resource: { extendedProps: { driver: { name: 'Ken' } } } }).html.includes('0/10'));

        const tile = this.controller.renderEventContent({
            event: { title: 'T1', start: new Date(2026, 4, 5, 9), extendedProps: { order: { public_id: 'order_1', scheduledAtTime: '17:00', pickupName: 'A & B' } } },
        });
        assert.strictEqual(tile.html, '<div class="fleetops-scheduler-event"><strong>order_1</strong><span>09:00</span><span>A &amp; B</span></div>');

        const full = this.controller.renderEventContent({
            event: {
                title: 'T3',
                start: new Date(2026, 4, 5, 15),
                extendedProps: {
                    order: {
                        public_id: 'order_2',
                        tracking: 'FLB-1001',
                        customer_name: 'Acme <Ltd>',
                        vehicle_assigned: { displayName: 'WRK-03' },
                        pickupName: 'Depot',
                        dropoffName: '81 Beach Road',
                    },
                },
            },
        });
        assert.strictEqual(
            full.html,
            '<div class="fleetops-scheduler-event"><strong>FLB-1001</strong><span>15:00 · Acme &lt;Ltd&gt; · WRK-03</span><span>Depot → 81 Beach Road</span></div>',
            'the tracking number, who and what, and the stops'
        );
        assert.strictEqual(this.controller.renderEventContent({ event: { title: 'T2', extendedProps: {} } }).html, '<div class="fleetops-scheduler-event"><strong>T2</strong></div>');
    });

    test('an order shows its route, with what is known of it', function (assert) {
        assert.strictEqual(this.controller.routeOf({ pickupName: 'Depot', dropoffName: '81 Beach Road' }), 'Depot → 81 Beach Road');
        assert.strictEqual(this.controller.routeOf({ pickupName: 'None', dropoffName: '81 Beach Road' }), '81 Beach Road');
        assert.strictEqual(this.controller.routeOf({ pickupName: 'None', dropoffName: 'None' }), '');
        assert.strictEqual(this.controller.routeOf(null), '');
    });

    test('a card names an order by its tracking number, with its customer, vehicle and stops', function (assert) {
        assert.strictEqual(orderTitleOf({ tracking: 'FLB-1001', public_id: 'order_1' }), 'FLB-1001');
        assert.strictEqual(orderTitleOf({ public_id: 'order_1' }), 'order_1');
        assert.strictEqual(orderTitleOf(null), '');
        assert.strictEqual(this.controller.titleOf({ tracking: 'FLB-1' }), 'FLB-1');

        assert.strictEqual(partiesOf({ customer_name: 'Acme', vehicle_assigned: { displayName: 'WRK-03' } }), 'Acme · WRK-03');
        assert.strictEqual(partiesOf({ customer: { name: 'Bo' }, vehicle_assigned: { plate_number: 'GBB-1' } }), 'Bo · GBB-1');
        assert.strictEqual(partiesOf({}), '');
        assert.strictEqual(this.controller.partiesOf({ customer_name: 'Acme' }), 'Acme');

        const stops = (...names) => ({ payload: { isMultiDrop: true, waypoints: names.map((name) => (name.startsWith('#') ? { street1: name.slice(1) } : { name })) } });
        assert.strictEqual(routeLabelOf(stops('A', '#2 Main St')), 'A → 2 Main St', 'two stops, by name or street');
        assert.strictEqual(routeLabelOf(stops('A', 'B', 'C', 'D')), 'A → +2 stops → D', 'the first and last, and how many between');
        assert.strictEqual(routeLabelOf(stops('A', 'B', 'C'), { t: (key, { count }) => `${key}:${count}` }), 'A → scheduler.canvas.more-stops:1 → C', 'translated');
        assert.strictEqual(routeLabelOf({ payload: { isMultiDrop: true, waypoints: { toArray: () => [{ name: 'X' }, { name: 'None' }] } } }), 'X', 'a record array, and no unnamed stop');
        assert.strictEqual(this.controller.routeOf(stops('A', 'B', 'C')), 'A → +1 stop → C');
    });

    test('an order shows its time window', function (assert) {
        assert.strictEqual(
            this.controller.timeWindowOf({ time_window_start: new Date('2026-05-05T03:15:00Z'), time_window_end: new Date('2026-05-05T06:45:00Z') }),
            '09:00–12:30',
            "on the user's clock (Kathmandu, +05:45)"
        );
        assert.strictEqual(this.controller.timeWindowOf({ time_window_start: '2026-05-05T03:15:00Z' }), '09:00');
        assert.strictEqual(this.controller.timeWindowOf({ time_window_end: 'nope' }), '');
        assert.strictEqual(this.controller.timeWindowOf(null), '');
    });

    test('the select-all box selects every unscheduled order, then none', function (assert) {
        assert.strictEqual(this.controller.unscheduledOrders.length, 2);
        assert.false(this.controller.allSelected);
        this.controller.toggleAllOrders();
        assert.true(this.controller.allSelected);
        this.controller.toggleAllOrders();
        assert.false(this.controller.hasSelection);
    });
});

module('Unit | Controller | operations/scheduler/index (which orders it shows)', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        const at = '2026-05-05T03:00:00Z';
        const orders = [
            { id: 'enroute', status: 'driver_enroute', scheduled_at: at, driver_assigned_uuid: 'driver_a' },
            { id: 'no-driver', status: 'created', scheduled_at: at },
            { id: 'customs', status: 'at_customs' },
            { id: 'done', status: 'completed', scheduled_at: at, driver_assigned_uuid: 'driver_a' },
            { id: 'canceled', status: 'canceled' },
        ];
        this.orders = orders;
        this.owner.register(
            'service:store',
            class extends StoreStub {
                peekAll() {
                    return orders;
                }
                peekRecord(_type, id) {
                    return orders.find((order) => order.id === id) ?? null;
                }
            }
        );
        const assigned = [];
        this.assigned = assigned;
        this.owner.register(
            'service:scheduling',
            class extends Service {
                async assignOrder(order, driverId) {
                    assigned.push([order.id, driverId]);
                    return { hasConflict: false };
                }
            }
        );
        const notes = [];
        this.notes = notes;
        this.owner.register(
            'service:notifications',
            class extends Service {
                info(message) {
                    notes.push(message);
                }
            }
        );
        this.owner.register(
            'service:intl',
            class extends Service {
                t(key) {
                    return key;
                }
            }
        );
        this.owner.register(
            'service:current-user',
            class extends Service {
                timezone = 'UTC';
                getOption() {
                    return 'UTC';
                }
            }
        );
        this.controller = this.owner.lookup('controller:operations/scheduler/index');
        this.controller.drivers = [{ id: 'driver_a', name: 'Ava' }];
    });

    test('an order under way stays on the board whatever its status is called; a finished one leaves it', function (assert) {
        assert.deepEqual(
            this.controller.allActiveOrders.map(({ id }) => id),
            ['enroute', 'no-driver', 'customs']
        );
        assert.deepEqual(
            this.controller.unscheduledOrders.map(({ id }) => id),
            ['customs']
        );
        assert.strictEqual(this.controller.calendarResources.at(-1).extendedProps.workload.assigned, 1, "and counts in its driver's load");
    });

    test('a scheduled order without a driver has a lane of its own, first, while there is one', function (assert) {
        const lanes = this.controller.calendarResources;
        assert.deepEqual(
            lanes.map(({ id }) => id),
            ['unassigned', 'driver_a']
        );
        const laneOf = Object.fromEntries(this.controller.calendarEvents.map((event) => [event.id, event.resourceId]));
        assert.deepEqual(laneOf, { enroute: 'driver_a', 'no-driver': 'unassigned' });
        assert.strictEqual(this.controller.renderResourceLabel({ resource: lanes[0] }), 'scheduler.order-sheet.unassigned');
        this.controller.canvasShell = { isCanvas: true };
        assert.true(this.controller.renderResourceLabel({ resource: lanes[0] }).html.includes('<strong>scheduler.order-sheet.unassigned</strong>'));

        this.orders.splice(1, 1);
        this.controller._orderRevision += 1;
        assert.deepEqual(
            this.controller.calendarResources.map(({ id }) => id),
            ['driver_a']
        );
    });

    test('the lane is not a driver: an order is given one from it, moved along it, and not taken off one by it', async function (assert) {
        const drag = (id, lane) => {
            let reverted = false;
            const info = { event: { id, start: new Date(2026, 4, 5, 9), extendedProps: {}, resourceIds: [lane] }, revert: () => (reverted = true) };
            return this.controller.rescheduleEventFromDrag(info).then(() => reverted);
        };

        assert.false(await drag('no-driver', 'driver_a'));
        assert.false(await drag('no-driver', 'unassigned'));
        assert.deepEqual(this.assigned, [
            ['no-driver', 'driver_a'],
            ['no-driver', null],
        ]);

        assert.true(await drag('enroute', 'unassigned'), 'it goes back');
        assert.strictEqual(this.assigned.length, 2);
        assert.deepEqual(this.notes, ['scheduler.unassign-from-order']);

        this.controller._draggedOrder = this.orders[2];
        this.controller.calendar = { dateFromPoint: () => ({ date: new Date(2026, 4, 5, 9), resource: { id: 'unassigned' } }) };
        await this.controller.onCalendarDrop({ preventDefault() {}, clientX: 0, clientY: 0 });
        assert.deepEqual(this.assigned.at(-1), ['customs', null], 'dropped from the list it gets a time and no driver');
    });
});
