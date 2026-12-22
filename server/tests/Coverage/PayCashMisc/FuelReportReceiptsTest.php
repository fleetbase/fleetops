<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\FuelReportController;
use Fleetbase\FleetOps\Http\Requests\CreateFuelReportRequest;
use Fleetbase\FleetOps\Http\Requests\UpdateFuelReportRequest;
use Fleetbase\FleetOps\Models\FuelReport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->covPayLog = app()->bound('log') ? app('log') : null;
});

afterEach(function () {
    Log::clearResolvedInstance('log');
    if ($this->covPayLog) {
        app()->instance('log', $this->covPayLog);
    } elseif (app()->bound('log')) {
        app()->offsetUnset('log');
    }
    covPay_events(false);
    Carbon::setTestNow();
    app()->instance('request', Request::create('/'));
});

if (!function_exists('covPay_png')) {
    function covPay_png(): string
    {
        return base64_encode("\x89PNG\r\n\x1a\n" . str_repeat('receipt', 8));
    }
}

if (!function_exists('covPay_fuelDisk')) {
    /** The public disk under a fresh folder; `throw` makes a failed write an exception instead of false. */
    function covPay_fuelDisk(string $root, bool $throw = false): void
    {
        config([
            'filesystems.default'      => 'public',
            'filesystems.disks.public' => ['driver' => 'local', 'root' => $root, 'url' => 'https://files.test/storage', 'visibility' => 'public', 'throw' => $throw],
        ]);
        $manager = new Illuminate\Filesystem\FilesystemManager(app());
        app()->instance('filesystem', $manager);
        app()->instance(Illuminate\Contracts\Filesystem\Factory::class, $manager);
        Illuminate\Support\Facades\Storage::clearResolvedInstances();
        Illuminate\Support\Facades\Storage::swap($manager);
    }
}

if (!function_exists('covPay_fuelWorld')) {
    function covPay_fuelWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot([
            'fuel_reports'        => ['public_id', 'company_uuid', 'driver_uuid', 'vehicle_uuid', 'reported_by_uuid', 'report', 'odometer', 'location', 'amount', 'currency', 'volume', 'metric_unit', 'meta', 'status'],
            'custom_field_values' => ['company_uuid', 'custom_field_uuid', 'subject_type', 'subject_uuid', 'value'],
        ]);
        $db->getSchemaBuilder()->table('files', fn ($t) => $t->text('file_size')->nullable());
        // The spatial column is plain text here: keep the point's text.
        $db->getPdo()->sqliteCreateFunction('ST_GeomFromText', fn ($wkt, $srid = null) => $wkt);
        covPay_driver($db, 'ann', ['vehicle_uuid' => 'vehicle-1']);
        covPay_driver($db, 'bob');
        covPay_driver($db, 'zed', ['company_uuid' => 'other-co']);
        $db->table('vehicles')->insert([
            ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => covPay_COMPANY],
            ['uuid' => 'vehicle-2', 'public_id' => 'vehicle_two', 'company_uuid' => covPay_COMPANY],
            ['uuid' => 'vehicle-x', 'public_id' => 'vehicle_x', 'company_uuid' => 'other-co'],
        ]);
        covPay_fuelDisk(sys_get_temp_dir() . '/covpay-fuel-' . bin2hex(random_bytes(4)));

        return $db;
    }
}

if (!function_exists('covPay_fuelRequest')) {
    function covPay_fuelRequest(string $class, array $input, ?string $user, string $method = 'POST'): Request
    {
        session(['user' => $user]);
        $request = $class::create('/v1/fuel-reports', $method, $input);
        $request->attributes->set('fleetops.person_token', $user !== null);
        app()->instance('request', $request);

        return $request;
    }
}

if (!function_exists('covPay_fuelBody')) {
    function covPay_fuelBody($resource): array
    {
        return $resource instanceof Illuminate\Http\JsonResponse ? covPay_json($resource) : $resource->resolve();
    }
}

test('a driver files a fill-up with its receipt, station, fuel, time and what the app noticed', function () {
    $db = covPay_fuelWorld();

    $request = covPay_fuelRequest(CreateFuelReportRequest::class, [
        'driver'      => 'driver_ann',
        'vehicle'     => 'vehicle_two',
        'volume'      => '42.5',
        'metric_unit' => 'L',
        'amount'      => '$88.20',
        'currency'    => 'SGD',
        'note'        => '  Pump 4  ',
        'station'     => ' Shell Jurong ',
        'fuel_type'   => 'diesel',
        'filled_at'   => '2026-12-02T09:15:00+08:00',
        'flags'       => ['over_tank', ' over_tank ', 'price_off', 12, ''],
        // A PDF is not a receipt photo; a raw JPEG is told by its bytes; only two are kept.
        'photos'      => ['data:application/pdf;base64,' . base64_encode('%PDF-1.4'), 'data:image/png;base64,' . covPay_png(), base64_encode("\xFF\xD8\xFF\xE0" . 'jpeg-bytes'), 'data:image/png;base64,' . covPay_png(), ['not' => 'a photo']],
    ], 'user-ann');
    $body = covPay_fuelBody((new FuelReportController())->create($request));

    $row = $db->table('fuel_reports')->first();
    expect($row->driver_uuid)->toBe('driver-ann')
        ->and($row->vehicle_uuid)->toBe('vehicle-2')
        ->and($row->reported_by_uuid)->toBe('user-ann')
        ->and($row->report)->toBe('Pump 4')
        ->and($row->amount)->toBe('8820')
        ->and(json_decode($row->meta, true))->toBe(['station' => 'Shell Jurong', 'fuel_type' => 'diesel', 'filled_at' => '2026-12-02T09:15:00+08:00', 'flags' => ['over_tank', 'price_off']])
        ->and($body['id'])->toBe($row->public_id);

    // Of the first two sent, the PDF was skipped: one receipt, a PNG, filed as Ann's on the report.
    $files = $db->table('files')->where('subject_uuid', $row->uuid)->get();
    expect($files)->toHaveCount(1)
        ->and($files[0]->type)->toBe('fuel_receipt')
        ->and($files[0]->content_type)->toBe('image/png')
        ->and($files[0]->uploader_uuid)->toBe('user-ann')
        ->and($files[0]->company_uuid)->toBe(covPay_COMPANY)
        ->and($files[0]->path)->toStartWith('fuel-reports/' . $row->uuid . '/fuel-receipt-')
        ->and($files[0]->path)->toEndWith('.png');

    // The next report: a JPEG told by its bytes and a PNG, both kept; the vehicle is the driver's own.
    covPay_fuelRequest(CreateFuelReportRequest::class, ['driver' => 'driver_ann', 'photos' => [base64_encode("\xFF\xD8\xFF\xE0" . 'jpeg-bytes'), covPay_png(), covPay_png()]], 'user-ann');
    (new FuelReportController())->create(app('request'));
    $second = FuelReport::where('uuid', '!=', $row->uuid)->first();
    expect($second->vehicle_uuid)->toBe('vehicle-1')
        ->and($second->meta)->toBeEmpty()
        ->and($db->table('files')->where('subject_uuid', $second->uuid)->orderBy('id')->pluck('content_type')->all())->toBe(['image/jpeg', 'image/png'])
        ->and($db->table('files')->where('subject_uuid', $second->uuid)->orderBy('id')->pluck('path')->map(fn ($p) => pathinfo($p, PATHINFO_EXTENSION))->all())->toBe(['jpg', 'png']);
});

test('a receipt that cannot be written is left out, and one that fails is logged, without losing the report', function () {
    $db  = covPay_fuelWorld();
    $log = new class {
        public array $warnings = [];

        public function warning($message, array $context = []): void
        {
            $this->warnings[] = [$message, $context];
        }
    };
    Log::swap($log);

    // A disk that will not take the file: left out.
    $disk = new class {
        public ?Throwable $throw = null;

        public function disk($name = null)
        {
            return $this;
        }

        public function put($path, $contents)
        {
            if ($this->throw) {
                throw $this->throw;
            }

            return false;
        }
    };
    Illuminate\Support\Facades\Storage::swap($disk);
    (new FuelReportController())->create(covPay_fuelRequest(CreateFuelReportRequest::class, ['driver' => 'driver_ann', 'photos' => [covPay_png()]], 'user-ann'));
    expect($db->table('fuel_reports')->count())->toBe(1)
        ->and($db->table('files')->count())->toBe(0)
        ->and($log->warnings)->toBe([]);

    // One that fails outright: logged.
    $disk->throw = new RuntimeException('disk is full');
    (new FuelReportController())->create(covPay_fuelRequest(CreateFuelReportRequest::class, ['driver' => 'driver_ann', 'photos' => [covPay_png()]], 'user-ann'));
    $second = $db->table('fuel_reports')->orderByDesc('id')->value('public_id');
    expect($db->table('fuel_reports')->count())->toBe(2)
        ->and($db->table('files')->count())->toBe(0)
        ->and($log->warnings)->toBe([['Unable to store a receipt sent with a fuel report', ['fuel_report' => $second, 'error' => 'disk is full']]]);
    Illuminate\Support\Facades\Storage::clearResolvedInstances();
});

test('a driver files only for themselves, in their organization, on its vehicles', function () {
    $db     = covPay_fuelWorld();
    $create = fn (array $input, ?string $user) => (new FuelReportController())->create(covPay_fuelRequest(CreateFuelReportRequest::class, $input, $user));

    expect($create(['driver' => 'driver_bob'], 'user-ann')->getStatusCode())->toBe(404)
        ->and($create(['driver' => 'driver_zed'], null)->getStatusCode())->toBe(404)
        ->and($create(['driver' => 'driver_nobody'], null)->getStatusCode())->toBe(404)
        ->and(covPay_json($create(['driver' => 'driver_ann', 'vehicle' => 'vehicle_x'], 'user-ann')))->toBe(['error' => 'Vehicle not found.'])
        ->and($db->table('fuel_reports')->count())->toBe(0);

    // Found outside the organization (the lookup could not scope itself to it): still refused.
    $schema = app('db.schema');
    app()->instance('db.schema', new class($schema) {
        public function __construct(public $schema)
        {
        }

        public function hasColumn($table, $column)
        {
            return false;
        }

        public function __call($method, $arguments)
        {
            return $this->schema->{$method}(...$arguments);
        }
    });
    Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');
    $outside = $create(['driver' => 'driver_zed'], null);
    app()->instance('db.schema', $schema);
    Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');
    expect(covPay_json($outside))->toBe(['error' => 'Driver reporting fuel report not found.']);

    // An organization's key files for any of its drivers.
    covPay_fuelBody($create(['driver' => 'driver_bob', 'station' => '', 'fuel_type' => 'petrol', 'filled_at' => 'not a time', 'flags' => []], null));
    expect(json_decode($db->table('fuel_reports')->value('meta'), true))->toBe(['fuel_type' => 'petrol']);
});

test('the driver who filed a report changes it, its vehicle and its receipt, or removes it', function () {
    $db = covPay_fuelWorld();
    $db->table('fuel_reports')->insert([
        ['uuid' => 'fuel-ann', 'public_id' => 'fuel_ann', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'vehicle_uuid' => 'vehicle-1', 'reported_by_uuid' => 'user-ann', 'meta' => json_encode(['source' => 'card', 'provider' => 'wex', 'station' => 'Old', 'filled_at' => '2026-12-01T08:00:00+00:00', 'flags' => ['price_off']]), 'created_at' => '2026-12-01 08:00:00'],
    ]);
    $db->table('files')->insert(['uuid' => 'file-old', 'public_id' => 'file_old', 'company_uuid' => covPay_COMPANY, 'subject_uuid' => 'fuel-ann', 'type' => 'fuel_receipt', 'path' => 'fuel-reports/fuel-ann/old.png', 'disk' => 'public', 'created_at' => '2026-12-01 08:00:00']);
    $update = fn (array $input, ?string $user, string $id = 'fuel_ann') => (new FuelReportController())->update($id, covPay_fuelRequest(UpdateFuelReportRequest::class, $input, $user, 'PUT'));

    // Not Bob's, and not a driver with no profile here.
    expect($update(['volume' => '1'], 'user-bob')->getStatusCode())->toBe(404)
        ->and($update(['volume' => '1'], 'user-nobody')->getStatusCode())->toBe(404)
        ->and($update(['volume' => '1'], null, 'fuel_missing')->getStatusCode())->toBe(404)
        ->and(covPay_json($update(['vehicle' => 'vehicle_x'], 'user-ann')))->toBe(['error' => 'Vehicle not found.']);

    $body = covPay_fuelBody($update(['vehicle' => 'vehicle-2', 'volume' => '30', 'station' => 'Caltex', 'filled_at' => '', 'flags' => ['', null], 'photos' => [covPay_png()]], 'user-ann'));
    $row  = $db->table('fuel_reports')->where('uuid', 'fuel-ann')->first();
    expect($row->vehicle_uuid)->toBe('vehicle-2')
        ->and($row->volume)->toBe('30')
        ->and(json_decode($row->meta, true))->toBe(['source' => 'card', 'provider' => 'wex', 'station' => 'Caltex'])
        ->and($body['id'])->toBe('fuel_ann')
        // The old receipt went; the new one is filed as the reporter's.
        ->and($db->table('files')->where('uuid', 'file-old')->value('deleted_at'))->not->toBeNull()
        ->and($db->table('files')->whereNull('deleted_at')->where('subject_uuid', 'fuel-ann')->pluck('uploader_uuid')->all())->toBe(['user-ann']);

    // Changing nothing in the details leaves meta alone; an empty list of photos removes the receipt.
    $update(['note' => '', 'photos' => []], null);
    expect($db->table('fuel_reports')->where('uuid', 'fuel-ann')->value('report'))->toBeNull()
        ->and(json_decode($db->table('fuel_reports')->where('uuid', 'fuel-ann')->value('meta'), true))->toBe(['source' => 'card', 'provider' => 'wex', 'station' => 'Caltex'])
        ->and($db->table('files')->whereNull('deleted_at')->where('subject_uuid', 'fuel-ann')->count())->toBe(0);

    // Removing: not Bob's; Ann's own goes.
    session(['user' => 'user-bob']);
    covPay_personRequest();
    expect((new FuelReportController())->delete('fuel_ann')->getStatusCode())->toBe(404);
    session(['user' => 'user-ann']);
    covPay_personRequest();
    expect(covPay_fuelBody((new FuelReportController())->delete('fuel_ann'))['id'])->toBe('fuel_ann')
        ->and($db->table('fuel_reports')->where('uuid', 'fuel-ann')->value('deleted_at'))->not->toBeNull();
});

test('a list of reports carries each one\'s receipts, read in one go', function () {
    $db = covPay_fuelWorld();
    $db->table('fuel_reports')->insert([
        ['uuid' => 'fuel-1', 'public_id' => 'fuel_one', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'created_at' => '2026-12-01 08:00:00'],
        ['uuid' => 'fuel-2', 'public_id' => 'fuel_two', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-bob', 'created_at' => '2026-12-02 08:00:00'],
    ]);
    $db->table('files')->insert(['uuid' => 'file-1', 'public_id' => 'file_one', 'company_uuid' => covPay_COMPANY, 'subject_uuid' => 'fuel-1', 'type' => 'fuel_receipt', 'path' => 'a.png', 'disk' => 'public']);

    $controller = new class extends FuelReportController {
        protected function queryFuelReports(Request $request)
        {
            return FuelReport::where('company_uuid', session('company'))->orderBy('created_at')->get();
        }
    };
    $results = $controller->query(Request::create('/v1/fuel-reports'));
    $reports = $results->collection;
    expect($reports->pluck('public_id')->all())->toBe(['fuel_one', 'fuel_two'])
        ->and($reports[0]->resource->relationLoaded('files'))->toBeTrue()
        ->and($reports[0]->resource->files->pluck('uuid')->all())->toBe(['file-1'])
        ->and($reports[1]->resource->files)->toHaveCount(0);

    // What a report keeps in meta, read back.
    $report = tap(new FuelReport(), fn ($r) => $r->forceFill(['meta' => ['station' => 'Shell', 'fuel_type' => 'diesel', 'filled_at' => '2026-12-02T09:00:00+08:00', 'flags' => ['over_tank', 3, 'price_off']]]));
    expect($report->station)->toBe('Shell')
        ->and($report->fuel_type)->toBe('diesel')
        ->and($report->filled_at)->toBe('2026-12-02T09:00:00+08:00')
        ->and($report->flags)->toBe(['over_tank', 'price_off'])
        ->and((new FuelReport())->flags)->toBe([]);
});

test('a fill-up for a driver of another organization is refused even when the lookup returns them', function () {
    $db         = covPay_fuelWorld();
    $controller = new class extends FuelReportController {
        public ?string $foundIn = null;

        // A lookup that does not scope itself to the organization
        protected function findDriverRecord(?string $id): Fleetbase\FleetOps\Models\Driver
        {
            $driver        = Fleetbase\FleetOps\Models\Driver::withoutGlobalScopes()->where('public_id', $id)->firstOrFail();
            $this->foundIn = $driver->company_uuid;

            return $driver;
        }
    };

    $response = $controller->create(covPay_fuelRequest(CreateFuelReportRequest::class, ['driver' => 'driver_zed'], null));

    expect($response->getStatusCode())->toBe(404)
        ->and(covPay_json($response))->toBe(['error' => 'Driver reporting fuel report not found.'])
        ->and($controller->foundIn)->toBe('other-co')
        ->and($db->table('fuel_reports')->count())->toBe(0);
});
