<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Tracking\Contracts\TrackingProviderInterface;
use Fleetbase\FleetOps\Tracking\TrackingContext;
use Fleetbase\FleetOps\Tracking\TrackingContextBuilder;
use Fleetbase\FleetOps\Tracking\TrackingIntelligenceService;
use Fleetbase\FleetOps\Tracking\TrackingOptions;
use Fleetbase\FleetOps\Tracking\TrackingProviderCapabilities;
use Fleetbase\FleetOps\Tracking\TrackingProviderManager;
use Fleetbase\FleetOps\Tracking\TrackingProviderRegistry;
use Fleetbase\FleetOps\Tracking\TrackingProviderResult;
use Fleetbase\FleetOps\Tracking\TrackingStop;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

/** A clock that tells the time but cannot say how far into the future a moment is. */
if (!class_exists('covOrders_TLClock', false)) {
    class covOrders_TLClock extends Carbon
    {
        public function getTimestamp(): int
        {
            throw new RuntimeException('This clock cannot count that far.');
        }
    }
}

if (!function_exists('covOrders_tlContext')) {
    /** A started order of the driver's, on its way to the stop of the given type. */
    function covOrders_tlContext(string $type, ?Waypoint $waypoint = null, array $order = []): TrackingContext
    {
        $model = new Order();
        $model->setRawAttributes(array_merge(['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'status' => 'started', 'started' => 1, 'driver_assigned_uuid' => 'driver-1'], $order), true);
        $stop = new TrackingStop('stop-1', 'stop_one', $type, 'started', null, $waypoint);

        return new TrackingContext($model, null, null, null, null, collect([$stop]), collect(), collect([$stop]), $stop, null, null);
    }
}

if (!function_exists('covOrders_tlInsights')) {
    function covOrders_tlInsights(TrackingContext $context, float $seconds): array
    {
        $service = new TrackingIntelligenceService(new TrackingContextBuilder(), new TrackingProviderManager(new TrackingProviderRegistry()));
        $result  = covOrders_call($service, 'buildResult', $context, new TrackingProviderResult(provider: 'calculated', durationSeconds: $seconds, legs: [['duration_s' => $seconds]]), new TrackingOptions());

        return [$result['insights'], $result['active_stop']];
    }
}

afterEach(function () {
    Date::useDefault();
    Carbon::setTestNow();
});

test('a drop-off with no window of its own is late against the order\'s', function () {
    covOrders_db();
    Carbon::setTestNow('2026-12-02 10:00:00');

    // Due at 10:30, an hour away: half an hour late, and the stop carries the order's window.
    [$insights, $active] = covOrders_tlInsights(covOrders_tlContext('dropoff', null, ['time_window_end' => '2026-12-02 10:30:00']), 3600);
    expect($insights['is_delayed'])->toBeTrue()
        ->and($insights['delay_seconds'])->toBe(1800)
        ->and($insights['due_by'])->toBe('2026-12-02T10:30:00.000000Z')
        ->and((string) $active['time_window_end'])->toBe('2026-12-02 10:30:00');

    // Ten minutes away: on time.
    [$insights] = covOrders_tlInsights(covOrders_tlContext('dropoff', null, ['time_window_end' => '2026-12-02 10:30:00']), 600);
    expect($insights['is_delayed'])->toBeFalse()->and($insights['delay_seconds'])->toBe(0);

    // A pickup is not held to the order's window; a waypoint's own window comes first.
    [$insights, $active] = covOrders_tlInsights(covOrders_tlContext('pickup', null, ['time_window_end' => '2026-12-02 10:30:00']), 3600);
    expect($insights['due_by'])->toBeNull()->and($active['time_window_end'])->toBeNull();

    $waypoint            = (new Waypoint())->forceFill(['time_window_end' => '2026-12-02 10:50:00']);
    [$insights, $active] = covOrders_tlInsights(covOrders_tlContext('dropoff', $waypoint, ['time_window_end' => '2026-12-02 10:30:00']), 3600);
    expect($insights['delay_seconds'])->toBe(600)
        ->and((string) $active['time_window_end'])->toBe('2026-12-02 10:50:00');
});

test('a leg without traffic data still says when the driver arrives, and how late', function () {
    covOrders_db();
    Carbon::setTestNow('2026-12-02 10:00:00');
    $context = covOrders_tlContext('dropoff', null, ['time_window_end' => '2026-12-02 10:30:00']);
    $service = new TrackingIntelligenceService(new TrackingContextBuilder(), new TrackingProviderManager(new TrackingProviderRegistry()));
    $track   = fn (array $legs) => covOrders_call($service, 'buildResult', $context, new TrackingProviderResult(provider: 'osrm', durationSeconds: 4000, legs: $legs), new TrackingOptions());

    // OSRM, Valhalla and the straight-line estimate send the key, with nothing in it.
    $result = $track([['duration_s' => 3600, 'duration_in_traffic_s' => null]]);
    expect($result['eta']['active_stop_seconds'])->toBe(3600)
        ->and($result['eta']['active_stop_at'])->toBe('2026-12-02T11:00:00.000000Z')
        ->and($result['route']['legs'][0]['eta_seconds'])->toBe(3600.0)
        ->and($result['route']['legs'][0]['eta_at'])->toBe('2026-12-02T11:00:00.000000Z')
        ->and($result['insights'])->toMatchArray(['is_delayed' => true, 'delay_seconds' => 1800]);

    // Google knows the traffic: that time is used.
    expect($track([['duration_s' => 3600, 'duration_in_traffic_s' => 4200]])['eta']['active_stop_seconds'])->toBe(4200)
        // No legs at all: the whole route's time.
        ->and($track([])['eta']['active_stop_seconds'])->toBe(4000.0);
});

test('a delay the clock cannot work out is no delay', function () {
    covOrders_db();
    Date::use(covOrders_TLClock::class);
    Carbon::setTestNow('2026-12-02 10:00:00');

    [$insights] = covOrders_tlInsights(covOrders_tlContext('dropoff', null, ['time_window_end' => '2026-12-02 10:30:00']), 3600);
    expect($insights['is_delayed'])->toBeFalse()
        ->and($insights['delay_seconds'])->toBe(0)
        ->and($insights['due_by'])->toBe('2026-12-02T10:30:00.000000Z');
});

test('an engine that failed a moment ago is not asked again yet', function () {
    covOrders_db();
    app()->instance('cache', new Repository(new ArrayStore()));
    Cache::clearResolvedInstances();
    $resting = new class implements TrackingProviderInterface {
        public int $asked = 0;

        public function key(): string
        {
            return 'resting';
        }

        public function capabilities(): TrackingProviderCapabilities
        {
            return new TrackingProviderCapabilities();
        }

        public function canTrack(TrackingContext $context): bool
        {
            return true;
        }

        public function track(TrackingContext $context, TrackingOptions $options): TrackingProviderResult
        {
            $this->asked++;

            return new TrackingProviderResult(provider: 'resting');
        }
    };
    $registry = (new TrackingProviderRegistry())->register($resting)->register(new class implements TrackingProviderInterface {
        public function key(): string
        {
            return 'calculated';
        }

        public function capabilities(): TrackingProviderCapabilities
        {
            return new TrackingProviderCapabilities();
        }

        public function canTrack(TrackingContext $context): bool
        {
            return true;
        }

        public function track(TrackingContext $context, TrackingOptions $options): TrackingProviderResult
        {
            return new TrackingProviderResult(provider: 'calculated');
        }
    });
    Cache::put('order_tracking_provider_resting:resting:company-1', true, 120);

    $result = (new TrackingProviderManager($registry))->track(covOrders_tlContext('dropoff'), new TrackingOptions(provider: 'resting'));
    expect($result->provider)->toBe('calculated')
        ->and($result->warnings)->toContain('provider_failed:resting')
        ->and($resting->asked)->toBe(0);
});
