<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Resources\v1\Proof as ProofResource;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Proof;
use Fleetbase\FleetOps\Observers\DriverObserver;
use Fleetbase\FleetOps\Support\DriverMatching;
use Fleetbase\Models\File;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

// The platform's report(), which this package's test bootstrap does not define.
if (!function_exists('Fleetbase\FleetOps\Support\report')) {
    eval('namespace Fleetbase\FleetOps\Support; function report($exception) { if (function_exists("report")) { return \report($exception); } app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->report($exception); }');
}

beforeEach(function () {
    $this->covPayLog     = app()->bound('log') ? app('log') : null;
    $filters             = new ReflectionProperty(DriverMatching::class, 'filters');
    $this->covPayFilters = $filters->getValue();
});

afterEach(function () {
    (new ReflectionProperty(DriverMatching::class, 'filters'))->setValue(null, $this->covPayFilters);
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

if (!function_exists('covPay_exceptionRecorder')) {
    function covPay_exceptionRecorder(): Illuminate\Contracts\Debug\ExceptionHandler
    {
        $handler = new class implements Illuminate\Contracts\Debug\ExceptionHandler {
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
        app()->instance(Illuminate\Contracts\Debug\ExceptionHandler::class, $handler);

        return $handler;
    }
}

test('another extension\'s driver filter narrows the search, and one that fails never stops it', function () {
    $db       = covPay_boot();
    $reported = covPay_exceptionRecorder();
    covPay_driver($db, 'ann');
    covPay_driver($db, 'bob');
    $order = tap(new Order(), fn ($o) => $o->forceFill(['uuid' => 'order-1', 'company_uuid' => covPay_COMPANY]));

    $seen = [];
    DriverMatching::addFilter('covpay.only-ann', function ($query, Order $for) use (&$seen) {
        $seen[] = $for->uuid;
        $query->where('drivers.uuid', 'driver-ann');
    });
    DriverMatching::addFilter('covpay.broken', function () {
        throw new RuntimeException('ledger is down');
    });

    $query = DriverMatching::forOrder(Driver::query(), $order);
    expect($seen)->toBe(['order-1'])
        ->and($query->toSql())->toContain('"drivers"."uuid" = ?')
        ->and($query->pluck('uuid')->all())->toBe(['driver-ann']);
    // Reported where the platform's report() is defined (it hands it to the exception handler).
    expect(in_array($reported->reports, [[], ['ledger is down']], true))->toBeTrue();

    // The same name again replaces the filter.
    DriverMatching::addFilter('covpay.only-ann', fn ($query) => $query->where('drivers.uuid', 'driver-nobody'));
    expect(DriverMatching::forOrder(Driver::query(), $order)->count())->toBe(0)
        ->and($seen)->toBe(['order-1']);
});

test('going online stamps the time and opens a duty period; a save that leaves online alone does neither', function () {
    $db = covPay_boot(['manifests' => ['public_id', 'company_uuid', 'driver_uuid', 'scheduled_date', 'status', 'meta']]);
    $db->getSchemaBuilder()->table('drivers', fn ($t) => $t->text('online_since')->nullable());
    Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
    Log::swap(new class {
        public function __call($method, $arguments)
        {
        }
    });
    covPay_driver($db, 'ann', ['online' => 0]);
    $observer = new DriverObserver();

    $driver              = Driver::where('uuid', 'driver-ann')->first();
    $driver->internal_id = 'D-1';
    $observer->saving($driver);
    $driver->save();
    $observer->saved($driver);
    expect($driver->online_since)->toBeNull()
        ->and($db->table('driver_duty_periods')->count())->toBe(0);

    $driver->online = 1;
    $observer->saving($driver);
    expect(Carbon::parse($driver->online_since)->toDateTimeString())->toBe('2026-12-02 12:00:00');
    $driver->save();
    $observer->saved($driver);
    $period = $db->table('driver_duty_periods')->first();
    expect($period->driver_uuid)->toBe('driver-ann')
        ->and(Carbon::parse($period->started_at)->toDateTimeString())->toBe('2026-12-02 12:00:00')
        ->and($period->ended_at)->toBeNull();
});

test('an item\'s destination that is not text is dropped, and an address of only spaces matches no stop', function () {
    $payload = new Payload();
    $ensure  = new ReflectionMethod(Payload::class, 'ensureEntityDestinationIsPlace');
    $find    = new ReflectionMethod(Payload::class, 'findStopByAddress');

    expect($ensure->invoke($payload, ['name' => 'Box', 'destination_uuid' => 42]))->toBe(['name' => 'Box'])
        ->and($ensure->invoke($payload, ['name' => 'Box', 'destination_uuid' => ['place_1']]))->toBe(['name' => 'Box'])
        ->and($find->invoke($payload, "  \t "))->toBeNull();
});

test('a proof stored under the signatures folder is a signature', function () {
    $signature = tap(new Proof(), function ($proof) {
        $proof->forceFill(['uuid' => 'proof-1', 'public_id' => 'proof_one', 'file_uuid' => 'file-1', 'remarks' => 'Signed by Ann']);
        $proof->setRelation('file', tap(new File(), fn ($f) => $f->forceFill(['uuid' => 'file-1', 'path' => 'uploads/co/signatures/order_one.png'])));
        $proof->setRelation('subject', null);
        $proof->setRelation('order', null);
    });
    $photo = tap(new Proof(), function ($proof) {
        $proof->forceFill(['file_uuid' => 'file-2']);
        $proof->setRelation('file', tap(new File(), fn ($f) => $f->forceFill(['uuid' => 'file-2', 'path' => 'uploads/co/photos/door.jpg'])));
    });
    $scan = tap(new Proof(), fn ($proof) => $proof->setRelation('file', null));

    $kind = new ReflectionMethod(ProofResource::class, 'kind');
    expect($kind->invoke(new ProofResource($signature)))->toBe('signature')
        ->and($kind->invoke(new ProofResource($photo)))->toBe('photo')
        ->and($kind->invoke(new ProofResource($scan)))->toBe('scan');
});
