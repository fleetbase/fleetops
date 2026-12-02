<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverController;
use Fleetbase\FleetOps\Http\Requests\UpdateDriverRequest;
use Fleetbase\FleetOps\Support\DriverOnboarding;
use Fleetbase\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
    app()->instance('request', Request::create('/'));
});

if (!function_exists('report')) {
    // The platform's report() helper (illuminate/foundation, not installed here): hand the
    // exception to the bound handler, as Laravel's does.
    function report($exception)
    {
        app(Illuminate\Contracts\Debug\ExceptionHandler::class)->report($exception);
    }
}

if (!class_exists('covPay_ApiDriverProbe')) {
    class covPay_ApiDriverProbe extends DriverController
    {
        public array $input   = [];
        public bool $platform = false;

        protected function driverInputFromRequest($request, ...$rest): array
        {
            return $this->input;
        }

        protected function isPlatformRequest(?Request $request = null): bool
        {
            return $this->platform;
        }

        public function reviewCompany(): ?Company
        {
            return $this->navigatorReviewCompany();
        }
    }
}

if (!function_exists('covPay_apiDriverWorld')) {
    function covPay_apiDriverWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot([
            'user_devices'   => ['public_id', 'company_uuid', 'user_uuid', 'platform', 'name', 'model', 'manufacturer', 'os_version', 'app_version', 'app_build', 'environment', 'locale', 'timezone', 'status', 'token', 'last_seen_at', 'signed_out_at', 'push_provider', 'push_app_uuid', 'app_identifier'],
            'manifests'      => ['public_id', 'company_uuid', 'driver_uuid', 'scheduled_date', 'status', 'started_at', 'completed_at', 'meta'],
            'manifest_stops' => ['public_id', 'company_uuid', 'manifest_uuid', 'order_uuid', 'status', 'actual_arrival'],
            'vehicles'       => ['public_id', 'internal_id', 'company_uuid', 'vendor_uuid', 'photo_uuid', 'avatar_url', 'name', 'plate_number', 'status', 'odometer', 'odometer_unit', 'location', 'online', 'speed', 'heading', 'altitude', 'meta', 'slug', 'make', 'model', 'year', 'trim', 'class', 'color', 'call_sign', 'specs', 'vin_data', 'telematics'],
            'contacts'       => ['public_id', 'company_uuid', 'user_uuid', 'name', 'type'],
            'positions'      => ['public_id', 'company_uuid', 'subject_uuid', 'subject_type', 'order_uuid', 'location', 'speed', 'heading', 'altitude'],
        ]);
        // The platform's request macros, as its service provider registers them.
        if (!Request::hasMacro('or')) {
            Request::macro('or', (new Fleetbase\Expansions\Request())->or());
        }
        covPay_driver($db, 'ann', ['vehicle_uuid' => null]);
        covPay_driver($db, 'bob', ['vehicle_uuid' => 'vehicle-bob']);
        covPay_driver($db, 'nameless', ['vehicle_uuid' => 'vehicle-van'], ['name' => null]);
        covPay_driver($db, 'new', ['status' => 'pending', 'online' => 0]);
        $db->table('vehicles')->insert([
            ['uuid' => 'vehicle-bob', 'public_id' => 'vehicle_bob', 'company_uuid' => covPay_COMPANY],
            ['uuid' => 'vehicle-van', 'public_id' => 'vehicle_van', 'company_uuid' => covPay_COMPANY],
            ['uuid' => 'vehicle-free', 'public_id' => 'vehicle_free', 'company_uuid' => covPay_COMPANY],
        ]);

        return $db;
    }
}

test('a driver cannot take a vehicle someone else is driving, and is told who has it', function () {
    covPay_apiDriverWorld();
    session(['user' => 'user-ann']);
    $probe  = new covPay_ApiDriverProbe();
    $update = function (string $vehicle) use ($probe) {
        $request = UpdateDriverRequest::create('/v1/drivers/driver_ann', 'PUT', ['vehicle' => $vehicle]);
        $request->attributes->set('fleetops.person_token', true);
        app()->instance('request', $request);
        $probe->input = ['vehicle_uuid' => $vehicle];

        return $probe->update('driver_ann', $request);
    };

    $named = $update('vehicle-bob');
    expect($named->getStatusCode())->toBe(409)
        ->and(covPay_json($named))->toBe(['error' => 'This vehicle is assigned to Driver Bob. Ask dispatch to move it to you.', 'code' => 'vehicle_assigned_to_another_driver']);

    $unnamed = $update('vehicle-van');
    expect($unnamed->getStatusCode())->toBe(409)
        ->and(covPay_json($unnamed)['error'])->toBe('This vehicle is assigned to another driver. Ask dispatch to move it to you.');
});

test('a driver who signed themselves up cannot go online before their documents are approved', function () {
    $db = covPay_apiDriverWorld();
    $db->table('settings')->insert(['key' => DriverOnboarding::SETTINGS_PREFIX . covPay_COMPANY, 'value' => json_encode([
        'enableDriverOnboardFromApp' => true, 'driverMustProvideOnboardDocuments' => true, 'requiredOnboardDocuments' => ['Driving licence'],
    ])]);

    $response = (new DriverController())->toggleOnline('driver_new', Request::create('/', 'POST', ['online' => true]));
    expect($response->getStatusCode())->toBe(403)
        ->and(covPay_json($response))->toBe(['error' => 'Your documents have not been approved yet. You can go online once they are.', 'code' => 'documents_pending'])
        ->and($db->table('drivers')->where('uuid', 'driver-new')->value('online'))->toBe('0');
});

test('what a driver did on a day, in the day and timezone asked for', function () {
    covPay_apiDriverWorld();
    $summary = fn (array $input, string $id = 'driver_ann') => (new DriverController())->daySummary($id, Request::create('/', 'GET', $input));

    expect($summary([], 'driver_nobody')->getStatusCode())->toBe(404)
        ->and(covPay_json($summary(['date' => '2026-02-30'])))->toBe(['error' => 'The date must be a day written as YYYY-MM-DD.'])
        ->and($summary(['date' => '02/12/2026'])->getStatusCode())->toBe(422)
        ->and(covPay_json($summary(['timezone' => 'Mars/Olympus'])))->toBe(['error' => 'The timezone must be a name such as Asia/Singapore.']);

    $day = $summary(['date' => '2026-12-01', 'timezone' => 'Asia/Singapore']);
    expect($day->getStatusCode())->toBe(200)
        ->and(covPay_json($day))->toMatchArray(['date' => '2026-12-01', 'timezone' => 'Asia/Singapore']);

    $today = covPay_json($summary([]));
    expect($today['date'])->toBe('2026-12-02');
});

test('a phone is registered with what it is, and signed out when the driver signs out', function () {
    $db = covPay_apiDriverWorld();

    $register = fn (array $input) => (new DriverController())->registerDevice('driver_ann', Request::create('/', 'POST', $input));
    $response = $register(['token' => 'tok-1', 'platform' => 'ios', 'name' => '  Ann\'s iPhone ', 'model' => 'iPhone 16', 'app_version' => str_repeat('9', 200), 'locale' => '']);
    $device   = $db->table('user_devices')->where('token', 'tok-1')->first();
    expect(covPay_json($response))->toBe(['device' => $device->public_id])
        ->and($device->user_uuid)->toBe('user-ann')
        ->and($device->company_uuid)->toBe(covPay_COMPANY)
        ->and($device->name)->toBe('Ann\'s iPhone')
        ->and($device->model)->toBe('iPhone 16')
        ->and($device->app_version)->toBe(str_repeat('9', 180))
        ->and($device->locale)->toBeNull()
        ->and($device->status)->toBe('active');

    // A device whose details cannot be saved is still registered (and the failure reported, where
    // the platform's report() is defined).
    $reported = new class implements Illuminate\Contracts\Debug\ExceptionHandler {
        public array $reports = [];

        public function report(Throwable $e)
        {
            $this->reports[] = $e->getMessage();
        }

        public function shouldReport(Throwable $e)
        {
            return true;
        }

        public function render($request, Throwable $e)
        {
        }

        public function renderForConsole($output, Throwable $e)
        {
        }
    };
    app()->instance(Illuminate\Contracts\Debug\ExceptionHandler::class, $reported);
    $schema = app('db.schema');
    app()->instance('db.schema', new class($schema) {
        public function __construct(public $schema)
        {
        }

        public function getColumnListing($table)
        {
            throw new RuntimeException('no columns');
        }

        public function __call($method, $arguments)
        {
            return $this->schema->{$method}(...$arguments);
        }
    });
    Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');
    $again = $register(['token' => 'tok-2', 'platform' => 'android', 'name' => 'Tablet']);
    app()->instance('db.schema', $schema);
    Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');
    expect($again->getStatusCode())->toBe(200)
        ->and($db->table('user_devices')->where('token', 'tok-2')->value('name'))->toBeNull()
        ->and($reported->reports)->toBe(['no columns']);

    // Signing out.
    $unregister = fn (array $input, string $id = 'driver_ann') => (new DriverController())->unregisterDevice($id, Request::create('/', 'POST', $input));
    expect($unregister(['token' => 'tok-1'], 'driver_nobody')->getStatusCode())->toBe(404)
        ->and($unregister([])->getStatusCode())->toBe(400)
        ->and(covPay_json($unregister(['token' => 'tok-1'])))->toBe(['status' => 'ok']);
    $device = $db->table('user_devices')->where('token', 'tok-1')->first();
    expect($device->status)->toBe('signed_out')
        ->and($device->signed_out_at)->not->toBeNull()
        ->and($db->table('user_devices')->where('token', 'tok-2')->value('status'))->toBe('active');
});

test('a platform-token request names the organization its Navigator is for', function () {
    $db    = covPay_apiDriverWorld();
    $probe = new covPay_ApiDriverProbe();

    expect($probe->reviewCompany()->uuid)->toBe(covPay_COMPANY);

    session(['company' => null]);
    app()->instance('request', Request::create('/', 'GET', ['organization' => 'company_covpay']));
    expect($probe->reviewCompany())->toBeNull();

    $probe->platform = true;
    expect($probe->reviewCompany()->uuid)->toBe(covPay_COMPANY);
    app()->instance('request', Request::create('/', 'GET', ['organization' => covPay_COMPANY]));
    expect($probe->reviewCompany()->public_id)->toBe('company_covpay');
    app()->instance('request', Request::create('/', 'GET', ['organization' => 'company_nope']));
    expect($probe->reviewCompany())->toBeNull();
    app()->instance('request', Request::create('/'));
    expect($probe->reviewCompany())->toBeNull();
});
