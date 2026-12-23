<?php

if (!function_exists('Fleetbase\Traits\config')) {
    eval('namespace Fleetbase\Traits; function config($key = null, $default = null) { return $key === "api.cache.enabled" ? false : $default; }');
}

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\OrchestrationRun;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Notifications\ManifestPublished;
use Fleetbase\FleetOps\Orchestration\Support\UnassignedReasons;
use Fleetbase\FleetOps\Support\Dispatch\DispatchDate;
use Fleetbase\FleetOps\Support\Dispatch\InsertionEstimator;
use Fleetbase\FleetOps\Support\Dispatch\ManifestPublisher;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Carbon;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Fcm\FcmChannel;

/**
 * The Dispatch workspace's supporting pieces on their own: the reasons map,
 * strict dates, the push a driver receives, the plan run model, best-fit ranking
 * and the publisher's refusals.
 */
function dispatchSupportManifest(array $attributes = [], ?Driver $driver = null): Manifest
{
    $manifest = new Manifest();
    $manifest->setRawAttributes(array_merge([
        'uuid'           => 'manifest-uuid',
        'public_id'      => 'manifest_public',
        'company_uuid'   => 'company-1',
        'status'         => 'published',
        'scheduled_date' => '2026-11-28',
        'stop_count'     => 3,
    ], $attributes), true);
    $manifest->setRelation('driver', $driver);
    $manifest->setRelation('vehicle', null);

    return $manifest;
}

function dispatchSupportDriver(string $key = 'a', ?Point $location = null): Driver
{
    $driver = new Driver();
    $driver->setRawAttributes(['uuid' => "driver-{$key}", 'public_id' => "driver_{$key}"], true);
    $driver->setRelation('user', (object) ['name' => 'Driver ' . strtoupper($key)]);
    if ($location) {
        $driver->setRawAttributes(array_merge($driver->getAttributes(), ['location' => $location]), true);
    }

    return $driver;
}

function dispatchSupportOrder(?Point $dropoff): Order
{
    $place = new Place();
    $place->setRawAttributes(['uuid' => 'place-order', 'location' => $dropoff], true);
    $payload = new Payload();
    $payload->setRawAttributes(['uuid' => 'payload-order'], true);
    $payload->setRelation('dropoff', $dropoff ? $place : null);
    $payload->setRelation('waypoints', collect());

    // Relations are set up front; nothing here has a database to load from.
    $order = new class extends Order {
        public function loadMissing($relations)
        {
            return $this;
        }
    };
    $order->setRawAttributes(['uuid' => 'order-uuid', 'public_id' => 'order_late'], true);
    $order->setRelation('payload', $payload);

    return $order;
}

test('unassigned reasons key every unplaced order by id with a code and a message', function () {
    $result = [
        'unassigned' => ['order_a', 'order_b', 'order_c', 'order_d', '', ['not', 'an', 'id']],
        'summary'    => [
            'engine'             => 'capacity',
            'unassigned_reasons' => [
                ['order_id' => 'order_a', 'reason' => 'capacity_exceeded'],
                ['order_id' => 'order_b', 'reason' => 'some_new_code'],
                'not an entry',
                ['reason' => 'no order id'],
            ],
            'invalid'            => [['order_id' => 'order_c', 'reason' => 'Order dropoff stop is missing valid coordinates.']],
        ],
    ];

    expect(UnassignedReasons::fromResult($result))->toBe([
        'order_a' => ['reason' => 'capacity_exceeded', 'message' => UnassignedReasons::MESSAGES['capacity_exceeded']],
        'order_b' => ['reason' => 'some_new_code', 'message' => UnassignedReasons::MESSAGES['not_placed']],
        'order_c' => ['reason' => 'invalid_order', 'message' => 'Order dropoff stop is missing valid coordinates.'],
        // Not explained by the engine: the capacity engine's usual cause.
        'order_d' => ['reason' => 'no_available_vehicle', 'message' => UnassignedReasons::MESSAGES['no_available_vehicle']],
    ])
        ->and(UnassignedReasons::fromResult(['unassigned' => ['order_x']], 'vroom')['order_x']['reason'])->toBe('not_feasible')
        ->and(UnassignedReasons::fromResult(['unassigned' => ['order_x']], 'someone_elses')['order_x']['reason'])->toBe('not_placed')
        ->and(UnassignedReasons::fromResult(['summary' => 'odd'], null))->toBe([])
        ->and(UnassignedReasons::describe(null))->toBe(['reason' => 'not_placed', 'message' => UnassignedReasons::MESSAGES['not_placed']])
        ->and(UnassignedReasons::all(['order_y'], 'no_available_driver'))->toBe(['order_y' => ['reason' => 'no_available_driver', 'message' => UnassignedReasons::MESSAGES['no_available_driver']]]);
});

test('dispatch dates are strict days and moments are read leniently', function () {
    expect(DispatchDate::normalize('2026-11-28'))->toBe('2026-11-28')
        ->and(DispatchDate::normalize('2026-02-30'))->toBeNull()
        ->and(DispatchDate::normalize('tomorrow'))->toBeNull()
        ->and(DispatchDate::normalize(20261128))->toBeNull()
        ->and(DispatchDate::moment('2026-11-28T05:00:00+08:00')?->toIso8601String())->toBe('2026-11-28T05:00:00+08:00')
        ->and(DispatchDate::moment('not a time at all'))->toBeNull()
        ->and(DispatchDate::moment('  '))->toBeNull()
        ->and(DispatchDate::moment(null))->toBeNull();
});

test('a day starts and ends in its time zone, daylight saving included', function () {
    $bounds = fn (string $day, string $timezone) => array_map(fn (Carbon $at) => $at->toDateTimeString(), DispatchDate::bounds($day, $timezone));

    expect($bounds('2026-11-28', 'UTC'))->toBe(['2026-11-28 00:00:00', '2026-11-28 23:59:59'])
        ->and($bounds('2026-11-28', 'Asia/Singapore'))->toBe(['2026-11-27 16:00:00', '2026-11-28 15:59:59'])
        // The clocks go back that day in New York: it has 25 hours.
        ->and($bounds('2026-11-01', 'America/New_York'))->toBe(['2026-11-01 04:00:00', '2026-11-02 04:59:59'])
        // No organization: the server's time zone.
        ->and(DispatchDate::companyTimezone(null))->toBe('UTC');
});

test('the published route push names the day and the stop count', function () {
    $notification = new ManifestPublished(dispatchSupportManifest());

    expect($notification->title)->toBe('Your route for 2026-11-28 is ready')
        ->and($notification->message)->toBe('3 stops.')
        ->and($notification->data)->toBe(['type' => 'manifest_published', 'id' => 'manifest_public', 'scheduled_date' => '2026-11-28'])
        ->and($notification->via(null))->toBe([FcmChannel::class, ApnChannel::class, Fleetbase\Push\PushAppChannel::class])
        ->and($notification->toArray())->toMatchArray(['event' => 'manifest.published_notification', 'data' => $notification->data])
        ->and((new ManifestPublished(dispatchSupportManifest(['scheduled_date' => null, 'stop_count' => 1])))->title)->toBe('Your route is ready')
        ->and((new ManifestPublished(dispatchSupportManifest(['stop_count' => 1])))->message)->toBe('1 stop.');

    // The push builders reach for the FCM and APN clients, which the harness does not configure
    expect(fn () => $notification->toFcm(null))->toThrow(TypeError::class)
        ->and(fn () => $notification->toApn(null))->toThrow(Error::class);
});

test('a plan run stores its scope and reasons as json', function () {
    $run = new OrchestrationRun();

    expect($run->getTable())->toBe('orchestration_runs')
        ->and($run->getFillable())->toContain('unassigned_reasons', 'order_ids', 'scheduled_date', 'committed_at')
        ->and($run->getCasts())->toMatchArray(['scheduled_date' => 'date', 'committed_at' => 'datetime']);
});

test('best fit prices each route, ranks on-time routes by drive added and offers each driver once', function () {
    $estimator = new class extends InsertionEstimator {
        public array $fits = [];

        public function fitOrder(Manifest $manifest, Order $order): ?array
        {
            return $this->fits[$manifest->public_id] ?? null;
        }
    };

    expect($estimator->bestFit(dispatchSupportOrder(null), collect([dispatchSupportManifest()])))->toBe([]);

    $after = new ManifestStop();
    $after->setRawAttributes(['public_id' => 'stop_after'], true);
    $fit = fn (int $position, int $seconds, int $metres, int $late = 0, ?ManifestStop $after = null) => [
        'position' => $position, 'after' => $after, 'added_duration_s' => $seconds, 'added_distance_m' => $metres, 'added_late_s' => $late, 'measured' => 'road',
    ];
    $estimator->fits = [
        'manifest_cheap'   => $fit(2, 300, 2500, 0, $after),
        'manifest_dearer'  => $fit(0, 900, 8000),
        'manifest_late'    => $fit(1, 60, 400, 120),
        'manifest_again_a' => $fit(0, 1200, 9000),
    ];

    $routes = collect([
        dispatchSupportManifest(['public_id' => 'manifest_late', 'stop_count' => 4], dispatchSupportDriver('c')),
        dispatchSupportManifest(['public_id' => 'manifest_dearer'], dispatchSupportDriver('b')),
        dispatchSupportManifest(['public_id' => 'manifest_again_a'], dispatchSupportDriver('a')),
        dispatchSupportManifest(['public_id' => 'manifest_cheap'], dispatchSupportDriver('a')),
        // A route that cannot be priced is left out.
        dispatchSupportManifest(['public_id' => 'manifest_unpriced'], dispatchSupportDriver('d')),
    ]);
    $offers = $estimator->bestFit(dispatchSupportOrder(new Point(1.300, 103.830)), $routes);

    // Late for a window ranks last, whatever it adds; driver A is offered once, on the cheaper route.
    expect(array_column($offers, 'manifest_id'))->toBe(['manifest_cheap', 'manifest_dearer', 'manifest_late'])
        ->and($offers[0])->toMatchArray([
            'driver_id'        => 'driver_a',
            'driver_name'      => 'Driver A',
            'vehicle_id'       => null,
            'status'           => 'published',
            'position'         => 2,
            'after_stop_id'    => 'stop_after',
            'added_duration_s' => 300,
            'added_distance_m' => 2500,
            'added_late_s'     => 0,
            'extra_km'         => 2.5,
            'extra_minutes'    => 5.0,
            'measured'         => 'road',
            'stop_count'       => 3,
        ])
        ->and($offers[1]['after_stop_id'])->toBeNull();
});

test('best fit prices a route with the road-matrix fit, and a fit that throws prices nothing', function () {
    $estimator = new InsertionEstimator();
    app()->instance('log', new class {
        public array $warnings = [];

        public function warning($message, array $context = [])
        {
            $this->warnings[] = $message;
        }

        public function __call($method, $arguments)
        {
            return null;
        }
    });
    Illuminate\Support\Facades\Log::clearResolvedInstance('log');
    app()->instance(Fleetbase\FleetOps\Support\Manifests\ManifestStops::class, new class extends Fleetbase\FleetOps\Support\Manifests\ManifestStops {
        public function fit(Manifest $manifest, Point $point, int $serviceS = 0, ?Point $from = null, ?array $bounds = null): array
        {
            if ($manifest->public_id === 'manifest_broken') {
                throw new RuntimeException('matrix down');
            }

            return ['position' => 1, 'priced' => $manifest->public_id];
        }
    });

    expect($estimator->fit(dispatchSupportManifest(), new Point(1.3, 103.8)))->toBe(['position' => 1, 'priced' => 'manifest_public'])
        ->and($estimator->fit(dispatchSupportManifest(['public_id' => 'manifest_broken']), new Point(1.3, 103.8)))->toBeNull()
        ->and(app('log')->warnings)->toBe(['A route could not be priced for an insertion']);

    app()->forgetInstance(Fleetbase\FleetOps\Support\Manifests\ManifestStops::class);
});

test('the publisher refuses anything but a draft and ignores bookings that do not match', function () {
    $publisher = new ManifestPublisher();

    $published = dispatchSupportManifest(['status' => 'published']);
    $unbooked  = dispatchSupportManifest(['status' => 'draft', 'publish_at' => null]);

    expect($publisher->schedule($published, Carbon::parse('2030-01-01')))->toBeFalse()
        ->and($publisher->publishIfDue($published, '2030-01-01T00:00:00+00:00'))->toBeFalse()
        ->and($publisher->publishIfDue($unbooked, '2030-01-01T00:00:00+00:00'))->toBeFalse();
});
