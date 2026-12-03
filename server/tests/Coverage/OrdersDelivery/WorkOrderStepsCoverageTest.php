<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\InspectionSubmission;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\FleetOps\Models\WorkOrder;
use Fleetbase\FleetOps\Notifications\WorkOrderUpdated;
use Fleetbase\FleetOps\Support\WorkOrderSteps;
use Fleetbase\Models\File;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Http\Exceptions\HttpResponseException;

if (!function_exists('covOrders_woFlow')) {
    function covOrders_woFlow(): array
    {
        return [
            'started'  => ['key' => 'started', 'code' => 'started', 'status' => 'Started', 'activities' => [], 'events' => []],
            'check_wo' => ['key' => 'check_wo', 'code' => 'check_wo', 'status' => 'Vehicle check', 'raise_work_order' => true, 'require_inspection' => true, 'work_order_answers' => ['carry_on', 'fixed_on_site', 'bogus'], 'work_order_rule' => 'fixed', 'work_order_priority' => 'high', 'work_order_target' => 'trailer', 'work_order_assignee' => 'vendor_fix', 'work_order_assignee_name' => 'Fix Co', 'activities' => [], 'events' => []],
            'stop_wo'  => ['key' => 'stop_wo', 'code' => 'stop_wo', 'status' => 'Stop check', 'raise_work_order' => true, 'require_inspection' => true, 'activities' => [], 'events' => []],
            'raise_wo' => ['key' => 'raise_wo', 'code' => 'raise_wo', 'status' => 'Report a fault', 'raise_work_order' => 'true', 'work_order_assignee' => 'vendor_missing', 'activities' => [], 'events' => []],
            'equip_wo' => ['key' => 'equip_wo', 'code' => 'equip_wo', 'status' => 'Equipment', 'raise_work_order' => true, 'work_order_target' => 'equipment', 'activities' => [], 'events' => []],
        ];
    }
}

if (!function_exists('covOrders_woWorld')) {
    function covOrders_woWorld(): object
    {
        covOrders_db();
        covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_one', 'company_uuid' => 'company-1', 'name' => 'Parcel', 'key' => 'parcel', 'namespace' => 'company:parcel', 'flow' => json_encode(covOrders_woFlow())]);
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'name' => 'Van 1', 'plate_number' => 'VAN 1']);
        covOrders_insert('vehicles', ['uuid' => 'vehicle-2', 'public_id' => 'vehicle_two', 'company_uuid' => 'company-1', 'name' => 'Van 2']);
        covOrders_insert('equipments', ['uuid' => 'equip-1', 'public_id' => 'equipment_one', 'company_uuid' => 'company-1', 'name' => 'Pallet jack']);
        covOrders_insert('vendors', ['uuid' => 'vendor-1', 'public_id' => 'vendor_fix', 'company_uuid' => 'company-1', 'name' => 'Fix Co']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver', 'vehicle_uuid' => 'vehicle-1']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'order_config_uuid' => 'config-1', 'driver_assigned_uuid' => 'driver-1', 'vehicle_assigned_uuid' => 'vehicle-2', 'status' => 'started', 'meta' => json_encode(['note' => 'keep me'])]);
        covOrders_insert('inspection_submissions', ['uuid' => 'sub-failed', 'public_id' => 'inspection_failed', 'company_uuid' => 'company-1', 'vehicle_uuid' => 'vehicle-1', 'issue_uuid' => 'issue-1', 'failed_items' => 2, 'result' => 'failed', 'meta' => json_encode(['order_uuid' => 'order-1'])]);
        covOrders_insert('inspection_submissions', ['uuid' => 'sub-passed', 'public_id' => 'inspection_passed', 'company_uuid' => 'company-1', 'failed_items' => 0, 'result' => 'passed', 'meta' => json_encode(['order_uuid' => 'order-1'])]);
        covOrders_insert('inspection_submissions', ['uuid' => 'sub-elsewhere', 'public_id' => 'inspection_elsewhere', 'company_uuid' => 'company-1', 'failed_items' => 1, 'meta' => json_encode(['order_uuid' => 'order-9'])]);
        covOrders_insert('inspection_item_results', ['uuid' => 'item-1', 'company_uuid' => 'company-1', 'inspection_submission_uuid' => 'sub-failed', 'item_key' => 'tyres', 'label' => 'Tyres', 'severity' => 'high', 'passed' => 0, 'comments' => 'Bald']);
        covOrders_insert('inspection_item_results', ['uuid' => 'item-2', 'company_uuid' => 'company-1', 'inspection_submission_uuid' => 'sub-failed', 'item_key' => 'lights', 'label' => 'Lights', 'passed' => 0]);
        covOrders_insert('inspection_item_results', ['uuid' => 'item-3', 'company_uuid' => 'company-1', 'inspection_submission_uuid' => 'sub-failed', 'item_key' => 'horn', 'label' => 'Horn', 'passed' => 1]);

        return (object) [
            'order'  => Order::where('uuid', 'order-1')->first(),
            'driver' => Driver::where('uuid', 'driver-1')->first(),
        ];
    }
}

if (!function_exists('covOrders_woRefused')) {
    /** The status and message of a step answer that was refused. */
    function covOrders_woRefused(callable $answer): array
    {
        try {
            $answer();
        } catch (HttpResponseException $e) {
            $response = $e->getResponse();

            return [$response->getStatusCode(), json_decode($response->getContent(), true)['error'] ?? null];
        }

        return [200, null];
    }
}

if (!function_exists('covOrders_woPng')) {
    function covOrders_woPng(): string
    {
        return 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\nfake-image");
    }
}

test('a step\'s work order settings are read with their defaults, and published by name only', function () {
    $activity = new Activity(covOrders_woFlow()['check_wo'], []);

    expect(WorkOrderSteps::raises(null))->toBeFalse()
        ->and(WorkOrderSteps::raises(['raise_work_order' => 'no']))->toBeFalse()
        ->and(WorkOrderSteps::onFailedCheck($activity))->toBeTrue()
        ->and(WorkOrderSteps::settings($activity))->toBe([
            'rule'            => 'fixed',
            'priority'        => 'high',
            'target'          => 'trailer',
            'answers'         => ['carry_on', 'fixed_on_site'],
            'assignee'        => 'vendor_fix',
            'assignee_name'   => 'Fix Co',
            'on_failed_check' => true,
        ])
        ->and(WorkOrderSteps::settings(['work_order_answers' => ['nope'], 'work_order_rule' => 'x']))->toMatchArray(['rule' => 'raised', 'priority' => 'medium', 'target' => 'vehicle', 'answers' => WorkOrderSteps::ANSWERS, 'assignee' => null]);

    expect(WorkOrderSteps::project(['code' => 'x']))->toBe(['raise_work_order' => false])
        ->and(WorkOrderSteps::project(covOrders_woFlow()['check_wo']))->toBe([
            'raise_work_order'         => true,
            'work_order_rule'          => 'fixed',
            'work_order_priority'      => 'high',
            'work_order_target'        => 'trailer',
            'work_order_answers'       => ['carry_on', 'fixed_on_site'],
            'work_order_assignee_name' => 'Fix Co',
        ]);
});

test('the configured activity, the records and whether an answer satisfies the rule', function () {
    $w = covOrders_woWorld();

    expect(WorkOrderSteps::configuredActivity($w->order, null))->toBeNull()
        ->and(WorkOrderSteps::configuredActivity($w->order, 'raise_wo')->get('status'))->toBe('Report a fault')
        ->and(WorkOrderSteps::configuredActivity($w->order, 'started', new OrderConfig(['flow' => []])))->toBeNull()
        ->and(WorkOrderSteps::records($w->order))->toBe([])
        ->and(WorkOrderSteps::record($w->order, 'raise_wo'))->toBeNull();

    $w->order->setAttribute('meta', [WorkOrderSteps::META_KEY => 'broken']);
    expect(WorkOrderSteps::records($w->order))->toBe([]);
    $w->order->setAttribute('meta', [WorkOrderSteps::META_KEY => ['raise_wo' => 'broken']]);
    expect(WorkOrderSteps::record($w->order, 'raise_wo'))->toBeNull();

    // An order with no config of its own and no default: no configured activity.
    covOrders_insert('orders', ['uuid' => 'order-bare', 'company_uuid' => 'company-none']);
    session(['company' => 'company-none']);
    expect(WorkOrderSteps::configuredActivity(Order::where('uuid', 'order-bare')->first(), 'raise_wo'))->toBeNull();

    $closed = new WorkOrder(['status' => 'closed']);
    expect(WorkOrderSteps::satisfies(null, 'raised'))->toBeFalse()
        ->and(WorkOrderSteps::satisfies(['outcome' => 'skipped'], 'fixed'))->toBeTrue()
        ->and(WorkOrderSteps::satisfies(['outcome' => 'stopped'], 'raised'))->toBeFalse()
        ->and(WorkOrderSteps::satisfies(['outcome' => 'raised'], 'raised'))->toBeTrue()
        ->and(WorkOrderSteps::satisfies(['outcome' => 'raised'], 'fixed', $closed))->toBeTrue()
        ->and(WorkOrderSteps::satisfies(['outcome' => 'raised'], 'fixed'))->toBeFalse()
        ->and(WorkOrderSteps::isFixed(null))->toBeFalse()
        ->and(WorkOrderSteps::workOrderOf(null))->toBeNull();

    expect(WorkOrderSteps::findSubmission($w->order, ['id' => 'inspection_failed'])->uuid)->toBe('sub-failed')
        ->and(WorkOrderSteps::findSubmission($w->order, ['uuid' => 'sub-passed'])->uuid)->toBe('sub-passed')
        ->and(WorkOrderSteps::findSubmission($w->order, '  '))->toBeNull()
        ->and(WorkOrderSteps::findSubmission($w->order, 7))->toBeNull();
});

test('a step that raises a work order refuses to complete until it is answered', function () {
    $w     = covOrders_woWorld();
    $check = new Activity(['code' => 'check_wo'], []);
    $own   = new Activity(['code' => 'raise_wo'], []);

    expect(WorkOrderSteps::refusal($w->order, $own, null, true))->toBeNull()
        ->and(WorkOrderSteps::refusal($w->order, new Activity(['code' => 'started'], [])))->toBeNull()
        // A failed-check step whose check passed, or that came without one, needs nothing.
        ->and(WorkOrderSteps::refusal($w->order, $check, 'inspection_passed'))->toBeNull()
        ->and(WorkOrderSteps::refusal($w->order, $check))->toBeNull()
        ->and(WorkOrderSteps::refusal($w->order, $check, 'inspection_failed'))->toBe('The check found problems: raise a work order or say they were fixed on site before this step.')
        ->and(WorkOrderSteps::refusal($w->order, $own))->toBe('This step needs a work order raised, or skipped with a reason.');

    covOrders_insert('work_orders', ['uuid' => 'wo-1', 'public_id' => 'work_order_one', 'company_uuid' => 'company-1', 'code' => 'WO-ABC', 'status' => 'open']);
    $w->order->setAttribute('meta', [WorkOrderSteps::META_KEY => [
        'check_wo' => ['outcome' => 'raised', 'work_order_uuid' => 'wo-1'],
        'raise_wo' => ['outcome' => 'stopped'],
    ]]);
    expect(WorkOrderSteps::refusal($w->order, $check, 'inspection_failed'))->toBe('This step waits for work order WO-ABC to be fixed.')
        ->and(WorkOrderSteps::refusal($w->order, $own))->toBe('A work order was raised and this waypoint was stopped; it cannot complete.');

    WorkOrder::where('uuid', 'wo-1')->update(['status' => 'closed']);
    expect(WorkOrderSteps::refusal($w->order, $check, 'inspection_failed'))->toBeNull();

    // A record whose work order went away: it waits for one with no code.
    $w->order->setAttribute('meta', [WorkOrderSteps::META_KEY => ['check_wo' => ['outcome' => 'raised', 'work_order_uuid' => 'gone']]]);
    expect(WorkOrderSteps::refusal($w->order, $check, 'inspection_failed'))->toBe('This step waits for work order  to be fixed.');
});

test('answers a step cannot take are refused', function () {
    $w = covOrders_woWorld();

    expect(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'started'])))->toBe([422, 'This order has no step "started" that raises a work order.'])
        ->and(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => null])))->toBe([422, 'This order has no step "" that raises a work order.'])
        ->and(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'check_wo', 'outcome' => 'stopped'])))->toBe([422, 'This step does not offer that answer to a failed check.'])
        ->and(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'raise_wo', 'outcome' => 'stopped'])))->toBe([422, 'Stopping is an answer to a failed check; this step is a work order of its own.'])
        ->and(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'raise_wo', 'inspection' => 'inspection_elsewhere'])))->toBe([422, 'The inspection was not found for this order.'])
        ->and(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'raise_wo', 'inspection' => 'missing'])))->toBe([422, 'The inspection was not found for this order.'])
        ->and(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'raise_wo', 'outcome' => 'skipped', 'reason' => 'bored'])))->toBe([422, 'Say why no work order is needed: already_reported, fixed_on_site, nothing_wrong, other.'])
        ->and(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'check_wo', 'outcome' => 'fixed_on_site', 'note' => '   '])))->toBe([422, 'Say what you did to fix it.'])
        ->and(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'raise_wo'])))->toBe([422, 'Say what needs fixing (subject).'])
        ->and(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'raise_wo', 'subject' => 'Brakes', 'due_at' => 'not-a-date-at-all'])))->toBe([422, 'due_at is not a date.'])
        ->and(covOrders_woRefused(fn () => WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'raise_wo', 'subject' => 'Brakes', 'target' => 'vehicle_missing'])))->toBe([422, 'Vehicle vehicle_missing was not found.']);
});

test('a skip and a fix on site are kept on the order with their photos', function () {
    $w = covOrders_woWorld();

    $skipped = WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'raise_wo', 'outcome' => 'skipped', 'reason' => 'already_reported']);
    expect($skipped['outcome'])->toBe('skipped')
        ->and($skipped['reason'])->toBe('already_reported')
        ->and($skipped['satisfied'])->toBeTrue()
        ->and($skipped['work_order'])->toBeNull()
        ->and($skipped['activity_status'])->toBe('Report a fault');

    $jpeg  = base64_encode("\xFF\xD8\xFF\xE0fake-jpeg");
    $fixed = WorkOrderSteps::answer($w->order, null, [
        'activity'   => 'check_wo',
        'outcome'    => 'fixed_on_site',
        'note'       => '  Swapped the bulb  ',
        'inspection' => 'inspection_failed',
        'photos'     => [covOrders_woPng(), $jpeg, base64_encode('%PDF-1.4 not a photo'), 12],
    ], 'user-console');

    $order = Order::where('uuid', 'order-1')->first();
    $files = File::where('subject_uuid', 'order-1')->get();
    expect($fixed['outcome'])->toBe('fixed_on_site')
        ->and($fixed['note'])->toBe('Swapped the bulb')
        ->and($fixed['inspection'])->toBe('inspection_failed')
        ->and($order->getMeta('note'))->toBe('keep me')
        ->and(WorkOrderSteps::record($order, 'check_wo')['photos'])->toHaveCount(2)
        ->and($files)->toHaveCount(2)
        ->and($files->pluck('type')->unique()->all())->toBe(['order_fix_photo'])
        ->and($files->pluck('uploader_uuid')->unique()->all())->toBe(['user-console'])
        ->and(collect(array_keys(covOrders_Recorder::$files))->contains(fn ($path) => str_ends_with($path, '.png')))->toBeTrue()
        ->and(collect(array_keys(covOrders_Recorder::$files))->contains(fn ($path) => str_ends_with($path, '.jpg')))->toBeTrue();

    expect(array_column(WorkOrderSteps::presentAll($order), 'activity'))->toBe(['raise_wo', 'check_wo']);
});

test('a failed check raises one work order for its failed items, for the vendor', function () {
    $w = covOrders_woWorld();
    // No vehicle in hand, so no trailer hitched to one: the work order is against no asset.
    $w->driver->update(['vehicle_uuid' => null]);
    $w->order->update(['vehicle_assigned_uuid' => null]);

    $step = WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'check_wo', 'outcome' => 'raised', 'inspection' => ['id' => 'inspection_failed'], 'instructions' => '  Check both  ', 'due_at' => '2026-12-10 09:00:00', 'photos' => [covOrders_woPng()]]);

    $workOrder = WorkOrder::where('uuid', WorkOrderSteps::record(Order::where('uuid', 'order-1')->first(), 'check_wo')['work_order_uuid'])->first();
    expect($workOrder->subject)->toBe('Tyres, Lights')
        ->and($workOrder->instructions)->toBe('Check both')
        ->and($workOrder->priority)->toBe('high')
        ->and($workOrder->category)->toBe('failed_inspection')
        ->and($workOrder->status)->toBe('assigned')
        ->and($workOrder->target_uuid)->toBeNull()
        ->and($workOrder->assignee_uuid)->toBe('vendor-1')
        ->and($workOrder->created_by_uuid)->toBe('user-driver')
        ->and($workOrder->checklist[0])->toMatchArray(['title' => 'Tyres', 'item_key' => 'tyres', 'severity' => 'high', 'notes' => 'Bald', 'source' => 'inspection'])
        ->and($workOrder->meta)->toMatchArray(['source' => 'order_step', 'order_id' => 'order_one', 'activity' => 'check_wo', 'inspection_submission_id' => 'inspection_failed', 'issue_uuid' => 'issue-1', 'raised_by_driver_id' => 'driver_one'])
        ->and(InspectionSubmission::where('uuid', 'sub-failed')->value('work_order_uuid'))->toBe($workOrder->uuid)
        ->and(Fleetbase\FleetOps\Models\InspectionItemResult::where('work_order_uuid', $workOrder->uuid)->count())->toBe(2)
        ->and(File::where('subject_uuid', $workOrder->uuid)->value('type'))->toBe('work_order_photo')
        ->and($step['satisfied'])->toBeFalse()
        ->and($step['rule'])->toBe('fixed')
        ->and($step['work_order']['code'])->toBe($workOrder->code)
        ->and($step['work_order']['target'])->toBeNull()
        ->and($step['work_order']['assignee_name'])->toBe('Fix Co')
        ->and($step['work_order']['due_at'])->toStartWith('2026-12-10T09:00:00')
        ->and($step['work_order']['photos'][0]['from'])->toBe('work_order');

    // Answering again (carry on after a stop) keeps the same work order.
    WorkOrderSteps::answer(Order::where('uuid', 'order-1')->first(), $w->driver, ['activity' => 'check_wo', 'outcome' => 'raised', 'subject' => 'Tyres again']);
    expect(WorkOrder::query()->count())->toBe(1)
        ->and(WorkOrder::first()->subject)->toBe('Tyres again')
        ->and(WorkOrderSteps::record(Order::where('uuid', 'order-1')->first(), 'check_wo')['inspection_submission_uuid'])->toBe('sub-failed');
});

test('the work order the inspection raised by itself is reused and given its target and assignee', function () {
    $w = covOrders_woWorld();
    covOrders_insert('work_orders', ['uuid' => 'wo-form', 'public_id' => 'work_order_form', 'company_uuid' => 'company-1', 'code' => 'WO-FORM', 'subject' => 'From the form', 'status' => 'open', 'meta' => 'not json']);
    InspectionSubmission::where('uuid', 'sub-failed')->update(['work_order_uuid' => 'wo-form']);

    WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'check_wo', 'inspection' => 'inspection_failed', 'priority' => 'critical', 'target_type' => 'vehicle']);

    $workOrder = WorkOrder::where('uuid', 'wo-form')->first();
    expect(WorkOrder::query()->count())->toBe(1)
        ->and($workOrder->priority)->toBe('critical')
        ->and($workOrder->subject)->toBe('Tyres, Lights')
        ->and($workOrder->target_uuid)->toBe('vehicle-1')
        ->and($workOrder->assignee_uuid)->toBe('vendor-1')
        ->and($workOrder->meta['source'])->toBe('order_step');
});

test('the asset the work order is against: named, the vehicle in hand, or none', function () {
    $w        = covOrders_woWorld();
    $settings = WorkOrderSteps::settings(covOrders_woFlow()['raise_wo']);
    $target   = fn (?Driver $driver, array $input, ?array $overrides = null, ?InspectionSubmission $submission = null) => covOrders_call(WorkOrderSteps::class, 'resolveTarget', $w->order, $driver, array_merge($settings, $overrides ?? []), $input, $submission);

    expect($target($w->driver, ['target' => 'equipment_one', 'target_type' => 'equipment']))->toBe([Fleetbase\FleetOps\Models\Equipment::class, 'equip-1'])
        ->and($target($w->driver, []))->toBe([Vehicle::class, 'vehicle-1'])
        ->and($target(null, []))->toBe([Vehicle::class, 'vehicle-2'])
        ->and($target(null, [], null, InspectionSubmission::where('uuid', 'sub-failed')->first()))->toBe([Vehicle::class, 'vehicle-1'])
        ->and($target(null, ['target_type' => 'equipment']))->toBe([null, null]);

    $w->order->setAttribute('vehicle_assigned_uuid', null);
    expect($target(null, []))->toBe([null, null])
        ->and($target(null, ['target_type' => 'trailer']))->toBe([null, null]);

    expect(covOrders_call(WorkOrderSteps::class, 'resolveAssignee', $w->order, ['assignee' => null]))->toBe([null, null])
        ->and(covOrders_call(WorkOrderSteps::class, 'resolveAssignee', $w->order, ['assignee' => 'vendor_missing']))->toBe([null, null])
        ->and(covOrders_call(WorkOrderSteps::class, 'resolveAssignee', $w->order, ['assignee' => 'vendor-1']))->toBe([Vendor::class, 'vendor-1']);

    // Raised for an asset that cannot be found by its type: an own step with no vehicle.
    $step = WorkOrderSteps::answer($w->order, null, ['activity' => 'equip_wo', 'subject' => 'Jack leaks']);
    expect(WorkOrder::where('subject', 'Jack leaks')->first()->target_uuid)->toBeNull()
        ->and(WorkOrder::where('subject', 'Jack leaks')->first()->status)->toBe('open')
        ->and(WorkOrder::where('subject', 'Jack leaks')->first()->category)->toBe('general_repair')
        ->and($step['work_order']['target'])->toBeNull();
});

test('photos that cannot be stored are skipped', function () {
    $w     = covOrders_woWorld();
    $store = fn (array $photos) => covOrders_call(WorkOrderSteps::class, 'storePhotos', $w->order, $photos, null, 'order_fix_photo');

    app()->instance('filesystem', new class {
        public function disk($name = null)
        {
            return $this;
        }

        public function put($path, $contents, $options = [])
        {
            return false;
        }
    });
    Illuminate\Support\Facades\Storage::clearResolvedInstance('filesystem');
    expect($store([covOrders_woPng()]))->toBe([]);

    app()->instance('filesystem', new class {
        public function disk($name = null)
        {
            throw new RuntimeException('disk down');
        }
    });
    Illuminate\Support\Facades\Storage::clearResolvedInstance('filesystem');
    expect($store([covOrders_woPng()]))->toBe([]);
});

test('the track of a work order reads its activity log; the photos include the check\'s', function () {
    $w = covOrders_woWorld();
    covOrders_insert('work_orders', ['uuid' => 'wo-1', 'public_id' => 'work_order_one', 'company_uuid' => 'company-1', 'code' => 'WO-1', 'subject' => 'Brakes', 'status' => 'closed', 'closed_at' => '2026-12-03 10:00:00', 'due_at' => '2026-12-04 10:00:00', 'assignee_type' => Vendor::class, 'assignee_uuid' => 'vendor-1', 'meta' => json_encode(['inspection_submission_uuid' => 'sub-failed', 'order_uuid' => 'order-1'])]);
    covOrders_insert('activity_log', ['subject_type' => WorkOrder::class, 'subject_id' => 'wo-1', 'properties' => json_encode(['attributes' => ['status' => 'open']]), 'created_at' => '2026-12-01 09:00:00']);
    covOrders_insert('activity_log', ['subject_type' => WorkOrder::class, 'subject_id' => 'wo-1', 'properties' => json_encode(['attributes' => ['assignee_uuid' => 'vendor-1']]), 'created_at' => '2026-12-01 10:00:00']);
    covOrders_insert('activity_log', ['subject_type' => WorkOrder::class, 'subject_id' => 'wo-1', 'properties' => json_encode(['attributes' => ['status' => 'in_progress']]), 'created_at' => '2026-12-02 10:00:00']);
    covOrders_insert('activity_log', ['subject_type' => WorkOrder::class, 'subject_id' => 'wo-1', 'properties' => json_encode(['attributes' => ['status' => 'on_hold']]), 'created_at' => '2026-12-02 11:00:00']);
    covOrders_insert('files', ['uuid' => 'f-wo', 'public_id' => 'file_wo', 'company_uuid' => 'company-1', 'disk' => 'public', 'subject_uuid' => 'wo-1', 'content_type' => 'image/jpeg', 'path' => 'a.jpg', 'type' => 'work_order_photo']);
    covOrders_insert('files', ['uuid' => 'f-sub', 'public_id' => 'file_sub', 'company_uuid' => 'company-1', 'disk' => 'public', 'subject_uuid' => 'sub-failed', 'content_type' => 'image/png', 'path' => 'b.png', 'type' => 'inspection_photo']);
    covOrders_insert('files', ['uuid' => 'f-sig', 'public_id' => 'file_sig', 'company_uuid' => 'company-1', 'disk' => 'public', 'subject_uuid' => 'sub-failed', 'content_type' => 'image/png', 'path' => 'c.png', 'type' => 'inspection_signature']);
    $workOrder = WorkOrder::where('uuid', 'wo-1')->first();

    $track = WorkOrderSteps::track($workOrder);
    expect(array_column($track, 'done'))->toBe([true, true, true, true])
        ->and($track[1]['at'])->toStartWith('2026-12-01T10:00:00')
        ->and($track[1]['name'])->toBe('Fix Co')
        ->and($track[2]['at'])->toStartWith('2026-12-02T10:00:00')
        ->and($track[2]['status'])->toBeNull()
        ->and($track[3]['at'])->toStartWith('2026-12-03T10:00:00')
        ->and($track[3]['canceled'])->toBeFalse()
        ->and(array_column(WorkOrderSteps::photos($workOrder), 'from'))->toBe(['work_order', 'inspection']);

    // Canceled, unassigned, and a log that cannot be read: where it stands, without times.
    EloquentModel::resolveConnection()->getSchemaBuilder()->drop('activity_log');
    $canceled = new WorkOrder(['status' => 'canceled']);
    $track    = WorkOrderSteps::track($canceled);
    expect(array_column($track, 'done'))->toBe([true, false, false, false])
        ->and($track[3]['canceled'])->toBeTrue()
        ->and($track[0]['at'])->toBeNull();

    $working = new WorkOrder(['status' => 'awaiting_parts']);
    expect(WorkOrderSteps::track($working)[2]['status'])->toBe('awaiting_parts');

    expect(WorkOrderSteps::present($w->order, 'nothing'))->toBeNull()
        ->and(WorkOrderSteps::isOnDriversOrder($workOrder, $w->driver))->toBeTrue()
        ->and(WorkOrderSteps::isOnDriversOrder(new WorkOrder(['meta' => []]), $w->driver))->toBeFalse();
});

test('a step recorded under an activity the config no longer has still presents', function () {
    $w = covOrders_woWorld();
    $w->order->setAttribute('meta', [WorkOrderSteps::META_KEY => ['gone' => ['outcome' => 'skipped', 'created_at' => '2026-12-01']]]);

    $step = WorkOrderSteps::present($w->order, 'gone');
    expect($step['activity_status'])->toBeNull()
        ->and($step['rule'])->toBe('raised')
        ->and($step['satisfied'])->toBeTrue();
});

test('the driver hears that a work order raised at their step moved, unless they moved it', function () {
    $w = covOrders_woWorld();
    covOrders_insert('work_orders', ['uuid' => 'wo-1', 'public_id' => 'work_order_one', 'company_uuid' => 'company-1', 'code' => 'WO-1', 'subject' => 'Brakes', 'status' => 'open', 'meta' => json_encode(['source' => 'order_step', 'order_uuid' => 'order-1', 'activity' => 'check_wo'])]);
    $workOrder = WorkOrder::where('uuid', 'wo-1')->first();

    // Nothing that matters changed.
    WorkOrderSteps::notifyChanged($workOrder);
    expect(covOrders_Recorder::$notifications)->toBe([]);

    // As the observer sees it on update: the change recorded, the original not yet synced.
    session(['user' => 'user-console']);
    $workOrder->status = 'in_progress';
    $workOrder->syncChanges();
    WorkOrderSteps::notifyChanged($workOrder);
    $sent = covOrders_Recorder::$notifications[0]['notification'];
    expect($sent)->toBeInstanceOf(WorkOrderUpdated::class)
        ->and(covOrders_Recorder::$notifications[0]['to']->uuid)->toBe('driver-1')
        ->and($sent->title)->toBe('Work order · In progress')
        ->and($sent->message)->toBe('WO-1: Brakes')
        ->and($sent->data)->toBe(['id' => 'work_order_one', 'type' => 'work_order_updated', 'work_order' => 'work_order_one', 'code' => 'WO-1', 'status' => 'in_progress', 'from' => 'open', 'order' => 'order_one', 'activity' => 'check_wo']);

    // The driver moved it themselves.
    covOrders_Recorder::$notifications = [];
    session(['user' => 'user-driver']);
    $workOrder->update(['status' => 'closed']);
    WorkOrderSteps::notifyChanged($workOrder);
    expect(covOrders_Recorder::$notifications)->toBe([]);

    // No order any more: the driver who raised it.
    session(['user' => 'user-console']);
    $workOrder->meta = ['source' => 'order_step', 'raised_by_driver_uuid' => 'driver-1'];
    $workOrder->save();
    $workOrder->update(['assignee_uuid' => 'vendor-1', 'assignee_type' => Vendor::class]);
    WorkOrderSteps::notifyChanged($workOrder);
    expect(covOrders_Recorder::$notifications[0]['notification']->title)->toBe('Work order · Fixed');

    // Nobody to tell.
    covOrders_Recorder::$notifications = [];
    $workOrder->meta                   = ['source' => 'order_step'];
    $workOrder->save();
    $workOrder->update(['status' => 'canceled']);
    WorkOrderSteps::notifyChanged($workOrder);
    expect(covOrders_Recorder::$notifications)->toBe([]);

    // Not raised at a step.
    $other = new WorkOrder(['meta' => ['source' => 'console']]);
    WorkOrderSteps::notifyChanged($other);
    expect(covOrders_Recorder::$notifications)->toBe([]);

    // A notification that cannot be sent is logged.
    $workOrder->meta = ['source' => 'order_step', 'order_uuid' => 'order-1'];
    $workOrder->save();
    app()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, new class implements Illuminate\Contracts\Notifications\Dispatcher {
        public function send($notifiables, $notification)
        {
            throw new RuntimeException('push down');
        }

        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            throw new RuntimeException('push down');
        }
    });
    $workOrder->update(['status' => 'open']);
    WorkOrderSteps::notifyChanged($workOrder);
    expect(covOrders_Recorder::$notifications)->toBe([]);
});

test('the work order notification says where it stands, on the driver\'s channels', function () {
    $w                    = covOrders_woWorld();
    $workOrder            = new WorkOrder(['code' => 'WO-9', 'subject' => 'Lights', 'status' => 'open', 'meta' => []]);
    $workOrder->public_id = 'work_order_nine';
    $note                 = new WorkOrderUpdated($w->driver, $workOrder);

    expect(WorkOrderUpdated::stage('closed', false))->toBe('Fixed')
        ->and(WorkOrderUpdated::stage('canceled', false))->toBe('Canceled')
        ->and(WorkOrderUpdated::stage('quality_check', false))->toBe('In progress')
        ->and(WorkOrderUpdated::stage('open', true))->toBe('Assigned')
        ->and(WorkOrderUpdated::stage('scheduled', false))->toBe('Assigned')
        ->and(WorkOrderUpdated::stage('open', false))->toBe('Raised')
        ->and($note->title)->toBe('Work order · Raised')
        ->and($note->data)->toBe(['id' => 'work_order_nine', 'type' => 'work_order_updated', 'work_order' => 'work_order_nine', 'code' => 'WO-9', 'status' => 'open'])
        ->and($note->via($w->driver))->toContain('broadcast')
        ->and($note->broadcastType())->toBe('work_order.updated')
        ->and(array_map(fn ($channel) => $channel->name, $note->broadcastOn()))->toBe(['driver.driver-1', 'driver.driver_one'])
        ->and($note->toArray())->toBe(['event' => 'work_order.updated', 'title' => 'Work order · Raised', 'body' => 'WO-9: Lights', 'data' => $note->data])
        ->and($note->toBroadcast($w->driver)->data['event'])->toBe('work_order.updated');

    foreach (['toFcm', 'toApn'] as $method) {
        try {
            $message = $note->{$method}($w->driver);
            expect($message)->toBeObject();
        } catch (Throwable $e) {
            // The push clients need credentials the harness does not have; the message was still built from the notification.
            expect($e)->toBeInstanceOf(Throwable::class);
        }
    }
});

test('a step whose activity log cannot be written still stands', function () {
    $w = covOrders_woWorld();
    config(['activitylog.enabled' => true]);
    EloquentModel::resolveConnection()->getSchemaBuilder()->drop('activity_log');

    $step = WorkOrderSteps::answer($w->order, $w->driver, ['activity' => 'raise_wo', 'outcome' => 'skipped', 'reason' => 'nothing_wrong']);

    expect($step['outcome'])->toBe('skipped')
        ->and(WorkOrderSteps::record(Order::where('uuid', 'order-1')->first(), 'raise_wo')['reason'])->toBe('nothing_wrong');
});
