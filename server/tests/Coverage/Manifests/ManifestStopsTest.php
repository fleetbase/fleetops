<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\DriverBreak;
use Fleetbase\FleetOps\Models\FuelReport;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    foreach (range(1, 5) as $i) {
        covManifests_Db::place('p' . $i, 51.5, -0.12 + 0.02 * $i);
    }
    covManifests_Db::place('nowhere', null, null);
    covManifests_Db::driver();
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covManifests_msReport')) {
    function covManifests_msReport(array $attributes = []): FuelReport
    {
        $report = new FuelReport();
        $report->forceFill(array_merge(['uuid' => 'fr-1', 'public_id' => 'fuel_report_one', 'driver_uuid' => 'driver-1'], $attributes));

        return $report;
    }

    function covManifests_msBreak(array $attributes = []): DriverBreak
    {
        $break = new DriverBreak();
        $break->setRawAttributes(array_merge(['uuid' => 'br-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-08-05 08:30:00', 'ended_at' => '2026-08-05 09:00:00'], $attributes));

        return $break;
    }
}

test('a break lasts as the organisation\'s hours rules say; fuel ten minutes; anything else as long as it takes', function () {
    expect(ManifestStops::defaultDuration('break', 'company-1'))->toBe(2700)
        ->and(ManifestStops::defaultDuration('fuel', 'company-1'))->toBe(600)
        ->and(ManifestStops::defaultDuration('depot', 'company-1'))->toBeNull();

    covManifests_Db::navigator(['hoursOfServiceRules' => 'us_fmcsa']);
    expect(ManifestStops::defaultBreakSeconds('company-1'))->toBe(1800);
});

test('every gap on the route is priced for a new stop, with waits and late arrivals counted', function () {
    $manifest = covManifests_Db::manifest();
    covManifests_Db::order('o1', ['time_window_start' => '2026-08-05 10:00:00', 'time_window_end' => '2026-08-05 10:30:00'], ['dropoff_uuid' => 'p2']);
    covManifests_Db::order('o2', ['time_window_end' => '2026-08-05 09:01:00'], ['dropoff_uuid' => 'p4']);
    covManifests_Db::stop('done', 1, ['place_uuid' => 'p1', 'status' => 'completed']);
    covManifests_Db::stop('held', 2, ['place_uuid' => 'p1', 'locked' => 1]);
    covManifests_Db::stop('wait', 3, ['place_uuid' => 'p2', 'kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1']);
    covManifests_Db::stop('lost', 4, ['place_uuid' => 'nowhere']);
    covManifests_Db::stop('late', 5, ['place_uuid' => 'p4', 'kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o2']);
    $stops = ManifestStops::make();

    $fit = $stops->fit($manifest, new Point(51.5, -0.06), 120, null, ['min' => 2, 'max' => 3, 'min_reason' => 'pickup_first', 'min_stop' => ManifestStop::where('uuid', 'wait')->first(), 'max_stop' => null]);

    expect(array_column($fit['gaps'], 'reason'))->toBe(['locked', 'pickup_first', null, null, 'precedence'])
        ->and($fit['gaps'][0])->toMatchArray(['after_stop_id' => 'stop_done', 'reason_stop_id' => 'stop_held', 'reason_stop_name' => 'Place p1', 'allowed' => false])
        ->and($fit['gaps'][1]['reason_stop_id'])->toBe('stop_wait')
        ->and($fit['position'])->toBeIn([2, 3])
        ->and(array_column($fit['gaps'], 'best'))->toContain(true)
        ->and($fit['matrix'])->toBe('haversine')
        ->and($fit['measured'])->toBe('straight_line')
        ->and($fit['finish_at'])->not->toBeNull()
        // The drop-off of o2 is late whatever happens.
        ->and(max(array_column($fit['gaps'], 'added_late_s')))->toBeGreaterThan(0);

    // No gap may take it: it goes last.
    $fit = $stops->fit($manifest, new Point(51.5, -0.06), 0, new Point(51.4, -0.1), ['min' => 9, 'max' => 9]);
    expect($fit['position'])->toBe(4)
        ->and(array_column($fit['gaps'], 'best'))->not->toContain(true)
        ->and($fit['after']->public_id)->toBe('stop_late')
        ->and($fit['before'])->toBeNull();
});

test('a stop goes after the one named, first when that one is done, and nowhere when it is not on the route', function () {
    $manifest = covManifests_Db::manifest();
    covManifests_Db::stop('done', 1, ['place_uuid' => 'p1', 'status' => 'completed']);
    covManifests_Db::stop('here', 2, ['place_uuid' => 'p2', 'status' => 'arrived']);
    covManifests_Db::stop('next', 3, ['place_uuid' => 'p3', 'locked' => 1]);
    covManifests_Db::stop('then', 4, ['place_uuid' => 'p4']);
    $stops = ManifestStops::make();

    expect($stops->positionAfter($manifest, 'stop_done'))->toBe(0)
        ->and($stops->positionAfter($manifest, 'here'))->toBe(0)
        ->and($stops->positionAfter($manifest, 'stop_then'))->toBe(2)
        ->and($stops->positionAfter($manifest, 'stop_gone'))->toBeNull()
        ->and($stops->firstAllowedPosition($manifest))->toBe(1);
});

test('a stop added to a finished route opens it again, and says who added it', function () {
    $manifest = covManifests_Db::manifest(['status' => 'completed', 'completed_at' => '2026-08-05 08:00:00']);
    covManifests_Db::stop('done', 1, ['place_uuid' => 'p1', 'status' => 'completed']);
    $stops = ManifestStops::make();
    $place = Place::where('uuid', 'p2')->first();

    $stop = $stops->add($manifest, ['kind' => 'depot', 'place' => $place], 5, 'orchestrator');
    expect($stop->added_by)->toBe('orchestrator')
        ->and($stop->sequence)->toBe(2)
        ->and(Manifest::where('uuid', 'manifest-1')->value('status'))->toBe('active')
        ->and(Manifest::where('uuid', 'manifest-1')->value('stop_count'))->toBe(2)
        ->and(covManifests_Db::events('stop_added')[0]->meta['position'])->toBe(5);

    $system = $stops->add(Manifest::where('uuid', 'manifest-1')->first(), ['kind' => 'custom', 'place' => $place, 'label' => 'Yard'], 0, 'order_flow', new Point(51.5, -0.12), ['note' => 'auto']);
    expect($system->added_by)->toBe('system')
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_done', $system->public_id, $stop->public_id])
        ->and(end(covManifests_Db::events('stop_added'))->meta)->toMatchArray(['position' => 0, 'note' => 'auto']);
});

test('a stop the driver asks for waits for dispatch as a proposal', function () {
    $manifest = covManifests_Db::manifest();

    $held  = ManifestStops::make()->propose($manifest, ['kind' => 'fuel', 'place' => Place::where('uuid', 'p3')->first(), 'planned_duration_s' => 600], 2, 'stop_x', 'driver', ['why' => 'low tank', 'empty' => null]);
    $event = covManifests_Db::events('proposed')[0];

    expect($held)->toBe(['pending' => true, 'proposal_id' => $event->uuid, 'revision' => 1])
        ->and($event->after)->toBe(['change' => 'stop_added', 'stop' => ['kind' => 'fuel', 'planned_duration_s' => 600, 'place' => 'p3', 'place_id' => 'place_p3', 'position' => 2, 'after_stop_id' => 'stop_x']])
        ->and($event->meta)->toBe(['status' => 'pending', 'change' => 'stop_added', 'source' => 'add_stop', 'why' => 'low tank'])
        ->and(ManifestStop::query()->count())->toBe(0);
});

test('a stop\'s place is one of the organisation\'s, or one made from coordinates and named by the street', function () {
    $stops  = ManifestStops::make();
    $driver = Driver::where('uuid', 'driver-1')->first();

    expect($stops->placeFrom(['place' => 'place_p1'], 'company-1')[0]->uuid)->toBe('p1')
        ->and($stops->placeFrom(['place' => 'p1'], 'company-2')[1])->toBe(['unknown_place', 'That place is not one of your organisation\'s.', 422])
        ->and($stops->placeFrom(['place' => 'place_nowhere'], 'company-1')[1][0])->toBe('place_has_no_location')
        ->and($stops->placeFrom(['latitude' => 'north'], 'company-1')[1][0])->toBe('place_required')
        ->and($stops->placeFrom(['latitude' => 0, 'longitude' => 0], 'company-1')[1])->toBe(['place_has_no_location', 'Those coordinates are not a place on the map.', 422]);

    [$made] = $stops->placeFrom(['latitude' => '51.51', 'longitude' => '-0.13', 'name' => '  Gate 4  ', 'address' => str_repeat('A', 200)], 'company-1', $driver);
    expect($made->name)->toBe('Gate 4')
        ->and(mb_strlen($made->street1))->toBe(190)
        ->and($made->owner_uuid)->toBe('driver-1')
        ->and($made->owner_type)->toBe(Driver::class)
        ->and($made->meta)->toBe(['added_from' => 'navigator_route_stop']);

    // "Here", with Google to name the street.
    config()->set('services.google_maps.api_key', 'key');
    $address = Geocoder\Provider\GoogleMaps\Model\GoogleAddress::createFromArray(['providedBy' => 'google', 'latitude' => 51.52, 'longitude' => -0.14, 'streetNumber' => '10', 'streetName' => 'Fleet Street', 'locality' => 'London', 'postalCode' => 'EC4Y']);
    app()->instance('fleetops.geocoder', new class($address) {
        public function __construct(public $address)
        {
        }

        public function reverseQuery($query)
        {
            return new Geocoder\Model\AddressCollection($this->address ? [$this->address] : []);
        }
    });
    [$here] = $stops->placeFrom(['latitude' => 51.52, 'longitude' => -0.14, 'name' => 7], 'company-1');
    expect($here->street1)->toContain('Fleet Street')
        ->and($here->city)->toBe('London')
        ->and($here->name)->toBeNull();

    // A lookup that answers with an address without a street: the place is still made.
    app()->instance('fleetops.geocoder', new class {
        public function reverseQuery($query)
        {
            return new Geocoder\Model\AddressCollection([new Geocoder\Model\Address('other', new Geocoder\Model\AdminLevelCollection())]);
        }
    });
    [$plain] = $stops->placeFrom(['latitude' => 51.53, 'longitude' => -0.15], 'company-1');
    expect($plain->street1)->toBeNull();

    // A lookup that answers with something that is no address: the place is still made, and
    // the failure is noted. (A lookup that throws is answered with nothing by lookupCoordinates().)
    app()->instance('fleetops.geocoder', new class {
        public function reverseQuery($query)
        {
            return new class {
                public function all()
                {
                    return [new stdClass()];
                }
            };
        }
    });
    [$failed] = $stops->placeFrom(['latitude' => 51.54, 'longitude' => -0.16], 'company-1');
    expect($failed->street1)->toBeNull()
        ->and(covManifests_Db::$log->messages('info'))->toContain('A route stop\'s address could not be looked up.');
    app()->forgetInstance('fleetops.geocoder');
});

test('a fill-up finishes the fuel stop the driver is at, else the nearest one close by', function () {
    covManifests_Db::manifest();
    covManifests_Db::stop('fuel-far', 1, ['place_uuid' => 'p5', 'kind' => 'fuel']);
    covManifests_Db::stop('fuel-near', 2, ['place_uuid' => 'p1', 'kind' => 'fuel']);
    covManifests_Db::stop('fuel-lost', 3, ['place_uuid' => 'nowhere', 'kind' => 'fuel']);
    $stops = ManifestStops::make();

    // Filled up a long way from any of them.
    $stops->afterFillUp(covManifests_msReport(['location' => new Point(50.0, 1.0)]));
    expect(ManifestStop::where('kind', 'fuel')->pluck('status')->unique()->all())->toBe(['pending']);

    // Where the report says, else where the driver is.
    $stops->afterFillUp(covManifests_msReport(['location' => new Point(51.5, -0.1)]));
    expect(ManifestStop::where('uuid', 'fuel-near')->value('status'))->toBe('completed')
        ->and(ManifestStop::where('uuid', 'fuel-near')->first()->meta)->toBe(['finished_by' => 'fuel_report', 'fuel_report' => 'fuel_report_one']);

    covManifests_Db::$connection->table('drivers')->update(['location' => covManifests_Db::wkb(51.5, -0.02)]);
    $stops->afterFillUp(covManifests_msReport(['location' => null]));
    expect(ManifestStop::where('uuid', 'fuel-far')->value('status'))->toBe('completed');

    // The one the driver is at, wherever the report puts them.
    covManifests_Db::stop('fuel-here', 4, ['place_uuid' => 'p3', 'kind' => 'fuel', 'status' => 'arrived']);
    $stops->afterFillUp(covManifests_msReport(['location' => new Point(50.0, 1.0)]));
    expect(ManifestStop::where('uuid', 'fuel-here')->value('status'))->toBe('completed');

    // Nobody, or nothing open.
    $stops->afterFillUp(covManifests_msReport(['driver_uuid' => null]));
    $stops->afterFillUp(covManifests_msReport(['driver_uuid' => 'driver-x']));
    ManifestStop::query()->update(['status' => 'completed']);
    $stops->afterFillUp(covManifests_msReport());
    Manifest::query()->update(['status' => 'completed']);
    $stops->afterFillUp(covManifests_msReport());
    expect(covManifests_Db::$log->messages('warning'))->toBe([]);

    covManifests_Db::$connection->getSchemaBuilder()->drop('manifests');
    $stops->afterFillUp(covManifests_msReport());
    expect(covManifests_Db::$log->messages('warning'))->toBe(['A fuel stop could not be finished from a fill-up.']);
});

test('the end of a break finishes the break stop the driver is at, else the next one', function () {
    covManifests_Db::manifest();
    covManifests_Db::stop('break-1', 1, ['place_uuid' => 'p1', 'kind' => 'break']);
    covManifests_Db::stop('break-2', 2, ['place_uuid' => 'p2', 'kind' => 'break', 'status' => 'arrived']);
    $stops = ManifestStops::make();

    $stops->afterBreak(covManifests_msBreak(['ended_at' => null]));
    $stops->afterBreak(covManifests_msBreak(['driver_uuid' => 'driver-x']));
    expect(ManifestStop::where('kind', 'break')->pluck('status')->all())->toBe(['pending', 'arrived']);

    $stops->afterBreak(covManifests_msBreak());
    expect(ManifestStop::where('uuid', 'break-2')->value('status'))->toBe('completed')
        ->and(ManifestStop::where('uuid', 'break-2')->first()->meta)->toBe(['finished_by' => 'break', 'break_started_at' => '2026-08-05T08:30:00.000000Z']);

    $stops->afterBreak(covManifests_msBreak());
    expect(ManifestStop::where('uuid', 'break-1')->value('status'))->toBe('completed');

    $stops->afterBreak(covManifests_msBreak());
    expect(covManifests_Db::$log->messages('warning'))->toBe([]);

    $stops->afterBreak(covManifests_msBreak(['started_at' => 'not a time']));
    covManifests_Db::stop('break-3', 3, ['place_uuid' => 'p3', 'kind' => 'break']);
    Manifest::query()->update(['status' => 'in_progress']);
    $stops->afterBreak(covManifests_msBreak(['started_at' => 'not a time']));
    expect(covManifests_Db::$log->messages('warning'))->toBe(['A break stop could not be finished from a break.']);
});
