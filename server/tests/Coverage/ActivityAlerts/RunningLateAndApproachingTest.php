<?php

require_once __DIR__ . '/../OrdersDelivery/covOrdersHarness.php';

use Fleetbase\FleetOps\Console\Commands\ProcessOperationalAlerts;
use Fleetbase\FleetOps\Events\OrderDriverApproaching;
use Fleetbase\FleetOps\Events\OrderRunningLate;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Support\DriverApproachingStop;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/*
 * The command raises its events with the foundation's event(), which this package's tests do
 * not load. Another test file may have put one in the command's namespace first; the constant
 * says whether events raised there reach this file's recorder.
 */
if (!function_exists('Fleetbase\\FleetOps\\Console\\Commands\\event')) {
    eval('namespace Fleetbase\\FleetOps\\Console\\Commands; function event($event = null, $payload = [], $halt = false) { \\covOrders_Recorder::$events[] = $event; return []; }');
    define('COVALERTS_OWNS_COMMAND_EVENTS', true);
}

if (!class_exists('covAlerts_Log', false)) {
    class covAlerts_Log extends Psr\Log\AbstractLogger
    {
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
        }

        public function channel(?string $name = null): self
        {
            return $this;
        }
    }
}

if (!function_exists('covAlerts_order')) {
    /** An order row as the command reads it, at 10:00 on 1 December 2026. */
    function covAlerts_order(string $uuid, array $attributes): Order
    {
        covOrders_insert('orders', array_merge(['uuid' => $uuid, 'public_id' => 'order_' . $uuid, 'company_uuid' => 'company-1', 'status' => 'dispatched', 'started' => 0], $attributes));

        return Order::where('uuid', $uuid)->first();
    }

    /** Whether the command finds the order running late, as a run (or a dry run) would. */
    function covAlerts_runningLate(Order $order, bool $dryRun = false, int $grace = 15): bool
    {
        return covOrders_call(new ProcessOperationalAlerts(), 'processRunningLate', $order, ['late_departures' => ['grace_period_minutes' => $grace]], $dryRun);
    }

    function covAlerts_lateEvents(): array
    {
        return array_values(array_filter(covOrders_Recorder::$events, fn ($event) => $event instanceof OrderRunningLate));
    }

    function covAlerts_place(string $uuid, ?Point $location): Place
    {
        $place = new Place();
        $place->setRawAttributes(['uuid' => $uuid, 'public_id' => 'place_' . $uuid, 'company_uuid' => 'company-1', 'name' => 'Place ' . $uuid, 'location' => $location], true);
        $place->exists = true;

        return $place;
    }

    /** An order whose payload is already loaded, as the driver's location update has it. */
    function covAlerts_approachOrder(array $order, array $payload = [], array $relations = []): Order
    {
        $model = new Order();
        $model->setRawAttributes(array_merge(['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'status' => 'started', 'started' => 1], $order), true);
        $model->exists = true;
        if ($payload !== ['none' => true]) {
            $record = new Payload();
            $record->setRawAttributes(array_merge(['uuid' => 'payload-1', 'company_uuid' => 'company-1'], $payload), true);
            $record->exists = true;
            foreach (array_merge(['pickup' => null, 'dropoff' => null, 'waypoints' => collect()], $relations) as $name => $value) {
                $record->setRelation($name, $value);
            }
            $model->setRelation('payload', $record);
        } else {
            $model->setRelation('payload', null);
        }

        return $model;
    }

    function covAlerts_driver(?Point $location): Driver
    {
        $driver = new Driver();
        $driver->setRawAttributes(['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'location' => $location], true);

        return $driver;
    }

    function covAlerts_cache(): void
    {
        Cache::swap(new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
    }
}

beforeEach(function () {
    covOrders_db(['orders' => ['time', 'time_window_end']]);
    Carbon::setTestNow('2026-12-01 10:00:00');
    $log = new covAlerts_Log();
    app()->instance('log', $log);
    Illuminate\Support\Facades\Log::clearResolvedInstance('log');
    covAlerts_cache();
});

afterEach(function () {
    Carbon::setTestNow();
});

test('an order that has not set off within the grace period after its time is running late, told once', function () {
    $order = covAlerts_order('late', ['scheduled_at' => '2026-12-01 09:00:00']);

    expect(covAlerts_runningLate($order))->toBeTrue();

    $saved = Order::where('uuid', 'late')->first();
    expect($saved->getMeta('operational_alerts.running_late'))->toBe(['notified_at' => '2026-12-01 10:00:00', 'reason' => OrderRunningLate::LATE_DEPARTURE, 'minutes_late' => 60])
        // Told once: the marker says it has been.
        ->and(covAlerts_runningLate($saved))->toBeFalse();

    if (defined('COVALERTS_OWNS_COMMAND_EVENTS')) {
        $events = covAlerts_lateEvents();
        expect($events)->toHaveCount(1)
            ->and($events[0]->order->uuid)->toBe('late')
            ->and($events[0]->minutesLate)->toBe(60)
            ->and($events[0]->reason)->toBe(OrderRunningLate::LATE_DEPARTURE);
    }
});

test('an order still within its grace period, or not on its way at all, is not running late', function () {
    expect(covAlerts_runningLate(covAlerts_order('soon', ['scheduled_at' => '2026-12-01 09:50:00'])))->toBeFalse()
        ->and(covAlerts_runningLate(covAlerts_order('failed', ['scheduled_at' => '2026-12-01 06:00:00', 'status' => 'failed'])))->toBeFalse()
        ->and(covAlerts_runningLate(covAlerts_order('returning', ['scheduled_at' => '2026-12-01 06:00:00', 'status' => 'returning'])))->toBeFalse()
        ->and(Order::where('uuid', 'soon')->first()->getMeta('operational_alerts.running_late'))->toBeNull();
});

test('a started order whose estimated arrival is past the end of its window by more than the grace period is running late', function () {
    // Estimated five minutes ago: an hour to go, and the window closed ten minutes ago.
    $order = covAlerts_order('eta', ['status' => 'started', 'started' => 1, 'time' => 3600, 'time_window_end' => '2026-12-01 09:50:00', 'updated_at' => '2026-12-01 09:55:00']);

    // A dry run says so and changes nothing.
    expect(covAlerts_runningLate($order, true))->toBeTrue()
        ->and(Order::where('uuid', 'eta')->first()->getMeta('operational_alerts.running_late'))->toBeNull()
        ->and(covAlerts_lateEvents())->toBe([]);

    expect(covAlerts_runningLate($order))->toBeTrue()
        ->and(Order::where('uuid', 'eta')->first()->getMeta('operational_alerts.running_late'))->toBe(['notified_at' => '2026-12-01 10:00:00', 'reason' => OrderRunningLate::ETA_PAST_WINDOW, 'minutes_late' => 65]);
});

test('an estimate within the window and its grace, or one too old to go by, is not running late', function () {
    // Arrives 10:25, the window closes at 10:15: within the 15 minutes' grace.
    expect(covAlerts_runningLate(covAlerts_order('close', ['status' => 'started', 'started' => 1, 'time' => 1800, 'time_window_end' => '2026-12-01 10:15:00', 'updated_at' => '2026-12-01 09:55:00'])))->toBeFalse()
        // Estimated an hour ago: no longer used.
        ->and(covAlerts_runningLate(covAlerts_order('stale', ['status' => 'started', 'started' => 1, 'time' => 36000, 'time_window_end' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-01 09:00:00'])))->toBeFalse();
});

test('the running-late event carries the order, how late and why', function () {
    $order = new Order();
    $event = new OrderRunningLate($order, 12, OrderRunningLate::ETA_PAST_WINDOW);
    $plain = new OrderRunningLate($order);

    expect($event->order)->toBe($order)
        ->and($event->minutesLate)->toBe(12)
        ->and($event->reason)->toBe('eta_past_window')
        ->and($plain->minutesLate)->toBeNull()
        ->and($plain->reason)->toBe('late_departure');
});

test('a driver within a kilometre of the drop-off of a started order is approaching it, once', function () {
    $dropoff = covAlerts_place('dropoff', new Point(1.3000, 103.8000));
    $order   = covAlerts_approachOrder([], [], ['dropoff' => $dropoff]);
    $driver  = covAlerts_driver(new Point(1.3050, 103.8000));

    expect(DriverApproachingStop::check($driver, $order))->toBeTrue()
        // The same stop again: already told.
        ->and(DriverApproachingStop::check($driver, $order))->toBeFalse();

    if (covOrders_ownsEvents()) {
        $events = array_values(array_filter(covOrders_Recorder::$events, fn ($event) => $event instanceof OrderDriverApproaching));
        expect($events)->toHaveCount(1)
            ->and($events[0]->place)->toBe($dropoff)
            ->and($events[0]->distanceMeters)->toBeGreaterThan(500)->toBeLessThan(600)
            ->and($events[0]->etaSeconds)->toBeNull();
    }
});

test('a driver further off is approaching when about ten minutes away at their speed, within five kilometres', function () {
    $dropoff = covAlerts_place('dropoff', new Point(1.3000, 103.8000));
    $order   = covAlerts_approachOrder([], [], ['dropoff' => $dropoff]);
    // About 3.3 km away.
    $driver = covAlerts_driver(new Point(1.3300, 103.8000));

    // Walking pace, or no speed: too far.
    expect(DriverApproachingStop::check($driver, $order, 1))->toBeFalse()
        ->and(DriverApproachingStop::check($driver, $order, 'fast'))->toBeFalse()
        // At 10 m/s, five or six minutes away.
        ->and(DriverApproachingStop::check($driver, $order, '10'))->toBeTrue();

    if (covOrders_ownsEvents()) {
        $event = collect(covOrders_Recorder::$events)->last(fn ($event) => $event instanceof OrderDriverApproaching);
        expect($event->etaSeconds)->toBeGreaterThan(300)->toBeLessThan(400);
    }
});

test('the next stop of a multi-stop order is its current waypoint; without one, the drop-off once started', function () {
    $current = (string) Str::uuid();
    $pickup  = covAlerts_place((string) Str::uuid(), new Point(1.2, 103.7));
    $stop    = covAlerts_place($current, new Point(1.25, 103.75));
    $dropoff = covAlerts_place('dropoff', new Point(1.3, 103.8));

    $order = covAlerts_approachOrder([], ['current_waypoint_uuid' => $current], ['pickup' => $pickup, 'dropoff' => $dropoff, 'waypoints' => collect([$stop])]);
    expect(DriverApproachingStop::nextStop($order))->toBe($stop);

    // The current one is the pickup: the drop-off is next.
    $order = covAlerts_approachOrder([], ['current_waypoint_uuid' => $pickup->uuid], ['pickup' => $pickup, 'dropoff' => $dropoff, 'waypoints' => collect([$stop])]);
    expect(DriverApproachingStop::nextStop($order))->toBe($dropoff);

    // A current stop that is not among the waypoints, on an order not started: none yet.
    $order = covAlerts_approachOrder(['started' => 0], ['current_waypoint_uuid' => (string) Str::uuid()], ['dropoff' => $dropoff, 'waypoints' => collect([$stop])]);
    expect(DriverApproachingStop::nextStop($order))->toBeNull();

    // Started, but no drop-off; and no payload at all.
    expect(DriverApproachingStop::nextStop(covAlerts_approachOrder([], [])))->toBeNull()
        ->and(DriverApproachingStop::nextStop(covAlerts_approachOrder([], ['none' => true])))->toBeNull();
});

test('a stop without a place on the map, or one the driver is far from, is not approached; a check that fails is logged', function () {
    $driver = covAlerts_driver(new Point(1.3, 103.8));

    expect(DriverApproachingStop::check($driver, covAlerts_approachOrder([], [], ['dropoff' => covAlerts_place('nowhere', null)])))->toBeFalse()
        ->and(DriverApproachingStop::check($driver, covAlerts_approachOrder([], [], ['dropoff' => covAlerts_place('far', new Point(1.5, 103.8))]), 20))->toBeFalse();

    Cache::swap(new class {
        public function add(...$arguments)
        {
            throw new RuntimeException('cache down');
        }
    });
    expect(DriverApproachingStop::check($driver, covAlerts_approachOrder([], [], ['dropoff' => covAlerts_place('here', new Point(1.3, 103.8))])))->toBeFalse()
        ->and(collect(app('log')->records)->firstWhere('message', 'Could not check whether the driver is close to the next stop')['context'])->toBe(['order' => 'order_one', 'error' => 'cache down']);
    covAlerts_cache();
});
