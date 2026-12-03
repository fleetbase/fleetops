<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Console\Commands\RebuildOpenManifests;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\ManifestController;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Observers\ManifestOrderObserver;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Illuminate\Console\OutputStyle;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!class_exists('covManifests_HooksBuilder')) {
    /** The builder, recording what it is asked to place or rebuild, and failing when told to. */
    class covManifests_HooksBuilder extends ManifestBuilder
    {
        public array $placed       = [];
        public array $rebuilt      = [];
        public ?Throwable $failure = null;

        public function placeOrder(Order $order, string $source = 'system'): ?Manifest
        {
            $this->placed[] = [$order->uuid, $source];
            if ($this->failure) {
                throw $this->failure;
            }

            return null;
        }

        public function rebuild(Manifest $manifest, string $source = 'backfill'): int
        {
            $this->rebuilt[] = [$manifest->uuid, $source];

            return 2;
        }
    }
}

if (!class_exists('covManifests_HooksSync')) {
    class covManifests_HooksSync extends ManifestStopSync
    {
        public array $synced       = [];
        public ?string $finished   = null;
        public ?Throwable $failure = null;

        public function finishedState(Order $order): ?string
        {
            return $this->finished;
        }

        public function syncOrder(Order $order, string $source = 'order_flow'): int
        {
            $this->synced[] = [$order->uuid, $source];
            if ($this->failure) {
                throw $this->failure;
            }

            return 0;
        }
    }
}

if (!function_exists('covManifests_hooksProbes')) {
    function covManifests_hooksProbes(): array
    {
        $builder = new covManifests_HooksBuilder();
        $sync    = new covManifests_HooksSync();
        app()->instance(ManifestBuilder::class, $builder);
        app()->instance(ManifestStopSync::class, $sync);

        return [$builder, $sync];
    }
}

if (!function_exists('covManifests_hooksSaved')) {
    /** The order after a save that changed these attributes. */
    function covManifests_hooksSaved(array $changes): Order
    {
        $order = Order::where('uuid', 'o1')->first();
        $order->forceFill($changes);
        $order->syncChanges();

        return $order;
    }
}

test('an order given to a driver, moved, dispatched, finished, deleted or restored has its stops placed', function () {
    [$builder, $sync] = covManifests_hooksProbes();
    covManifests_Db::order('o1', ['driver_assigned_uuid' => null, 'status' => 'created']);
    $observer = new ManifestOrderObserver();

    $observer->created(Order::where('uuid', 'o1')->first());
    $observer->restored(Order::where('uuid', 'o1')->first());
    expect($builder->placed)->toBe([]);

    covManifests_Db::$connection->table('orders')->where('uuid', 'o1')->update(['driver_assigned_uuid' => 'driver-1']);
    $observer->created(Order::where('uuid', 'o1')->first());
    $observer->restored(Order::where('uuid', 'o1')->first());
    $observer->deleted(Order::where('uuid', 'o1')->first());
    expect(count($builder->placed))->toBe(3);

    $observer->updated(covManifests_hooksSaved(['driver_assigned_uuid' => 'driver-2']));
    $observer->updated(covManifests_hooksSaved(['scheduled_at' => '2026-08-06 10:00:00']));
    $observer->updated(covManifests_hooksSaved(['status' => 'dispatched']));
    $sync->finished = 'completed';
    $observer->updated(covManifests_hooksSaved(['status' => 'delivered']));
    expect(count($builder->placed))->toBe(7)
        ->and($sync->synced)->toBe([]);

    // Any other status change: the stops follow the order flow.
    $sync->finished = null;
    $observer->updated(covManifests_hooksSaved(['status' => 'driver_enroute']));
    $observer->updated(covManifests_hooksSaved(['notes' => 'ring twice']));
    expect($sync->synced)->toBe([['o1', 'order_flow']])
        ->and(count($builder->placed))->toBe(7);
});

test('nothing the observer does may fail an order save', function () {
    [$builder, $sync] = covManifests_hooksProbes();
    $builder->failure = new RuntimeException('builder down');
    $sync->failure    = new RuntimeException('sync down');
    covManifests_Db::order('o1', ['driver_assigned_uuid' => 'driver-1', 'status' => 'created', 'public_id' => 'order_one']);
    $observer = new ManifestOrderObserver();

    $observer->created(Order::where('uuid', 'o1')->first());
    $observer->updated(covManifests_hooksSaved(['status' => 'started']));

    expect(covManifests_Db::$log->messages('warning'))->toBe(['Manifest stops did not follow an order change', 'Manifest sync after an order status change failed']);
    $contexts = array_column(array_filter(covManifests_Db::$log->records, fn ($r) => $r['level'] === 'warning'), 'context');
    expect(array_values($contexts))->toBe([['order' => 'order_one', 'error' => 'builder down'], ['order' => 'order_one', 'error' => 'sync down']]);
});

test('dispatch locks or unlocks a stop where it stands', function () {
    covManifests_Db::driver();
    covManifests_Db::manifest(['revision' => 2]);
    covManifests_Db::stop('s1', 1, ['public_id' => 'stop_public']);
    session(['company' => 'company-1', 'user' => 'user-dispatch']);
    $controller = new ManifestController();

    $locked = $controller->updateStop(new Request(['locked' => true]), 'stop_public')->getData(true);
    expect($locked['stop']['locked'])->toBeTruthy()
        ->and(ManifestStop::where('uuid', 's1')->first()->meta['locked_by'])->toBe('dispatch')
        ->and((int) Manifest::where('uuid', 'manifest-1')->value('revision'))->toBe(3)
        ->and(covManifests_Db::events('stop_pinned'))->toHaveCount(1);

    $unlocked = $controller->updateStop(new Request(['locked' => '0']), 'stop_public')->getData(true);
    expect($unlocked['stop']['locked'])->toBeFalsy()
        ->and(covManifests_Db::events('stop_unpinned'))->toHaveCount(1);
});

test('the backfill rebuilds open drop-off-only routes of today and later, and only says so when dry', function () {
    [$builder] = covManifests_hooksProbes();
    covManifests_Db::driver();
    covManifests_Db::manifest(['uuid' => 'm-today', 'public_id' => 'manifest_today']);
    covManifests_Db::manifest(['uuid' => 'm-past', 'public_id' => 'manifest_past', 'scheduled_date' => '2026-08-01']);
    covManifests_Db::manifest(['uuid' => 'm-undated', 'public_id' => 'manifest_undated', 'driver_uuid' => null, 'scheduled_date' => null]);
    covManifests_Db::manifest(['uuid' => 'm-other', 'public_id' => 'manifest_other', 'company_uuid' => 'company-2']);
    covManifests_Db::manifest(['uuid' => 'm-roles', 'public_id' => 'manifest_roles']);
    covManifests_Db::manifest(['uuid' => 'm-done', 'public_id' => 'manifest_done', 'status' => 'completed']);
    foreach (['m-today', 'm-past', 'm-undated', 'm-other', 'm-done'] as $i => $manifest) {
        covManifests_Db::stop('s' . $i, 1, ['manifest_uuid' => $manifest]);
    }
    covManifests_Db::stop('s-role', 1, ['manifest_uuid' => 'm-roles', 'role' => 'dropoff']);

    $run = function (array $options) {
        $command = new RebuildOpenManifests();
        $command->setLaravel(app());
        $input  = new ArrayInput($options, $command->getDefinition());
        $output = new BufferedOutput();
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, $output));
        $code = $command->handle();

        return [$code, trim($output->fetch())];
    };

    [$code, $text] = $run(['--company' => 'company-1', '--dry' => true]);
    expect($code)->toBe(0)
        ->and($text)->toContain('would rebuild manifest_today (2026-08-05, 1 stops)')
        ->and($text)->toContain('would rebuild manifest_undated (no date, 1 stops)')
        ->and($text)->not->toContain('manifest_other')
        ->and($text)->toEndWith('Would rebuild 2 manifest(s), 0 stop(s) added, 1 past manifest(s) left as they were.')
        ->and($builder->rebuilt)->toBe([]);

    [$code, $text] = $run([]);
    expect($code)->toBe(0)
        ->and($text)->toBe('Rebuilt 3 manifest(s), 6 stop(s) added, 1 past manifest(s) left as they were.')
        ->and(array_column($builder->rebuilt, 0))->toEqualCanonicalizing(['m-today', 'm-undated', 'm-other'])
        ->and(array_unique(array_column($builder->rebuilt, 1)))->toBe(['backfill']);
});
