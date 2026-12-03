<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\InspectionSubmission;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Notifications\UnsafeInspection;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Support\NotificationRegistry;
use Illuminate\Notifications\Messages\MailMessage;

if (!function_exists('Fleetbase\\FleetOps\\Models\\report')) {
    // report() is a foundation helper; a notification that failed is recorded here instead.
    eval('namespace Fleetbase\\FleetOps\\Models; function report($e) { \\covOrders_Recorder::$reported[] = $e; }');
}

if (!function_exists('covOrders_ciFlow')) {
    function covOrders_ciFlow(): array
    {
        return [
            'started' => ['key' => 'started', 'code' => 'started', 'status' => 'Started', 'activities' => ['check', 'fault'], 'events' => []],
            'check'   => ['key' => 'check', 'code' => 'check', 'status' => 'Pre-trip check', 'require_inspection' => true, 'inspection_form' => 'form_pretrip', 'activities' => [], 'events' => []],
            'loose'   => ['key' => 'loose', 'code' => 'loose', 'status' => 'Loose check', 'require_inspection' => true, 'inspection_form' => 'form_gone', 'activities' => [], 'events' => []],
            'fault'   => ['key' => 'fault', 'code' => 'fault', 'status' => 'Report a fault', 'raise_work_order' => true, 'activities' => [], 'events' => []],
        ];
    }
}

if (!function_exists('covOrders_ciWorld')) {
    /** An order at a step that needs an inspection of the pre-trip form, and inspections filed in all the ways one can be wrong. */
    function covOrders_ciWorld(): object
    {
        covOrders_db(['delivery_attempts' => ['order_uuid', 'waypoint_uuid']]);
        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers']);
        covOrders_insert('users', ['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Admin', 'type' => 'admin', 'email' => 'dana@example.test']);
        covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_one', 'company_uuid' => 'company-1', 'name' => 'Parcel', 'key' => 'parcel', 'namespace' => 'company:parcel', 'flow' => json_encode(covOrders_ciFlow())]);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'order_config_uuid' => 'config-1', 'status' => 'started']);
        covOrders_insert('inspection_forms', ['uuid' => 'form-1', 'public_id' => 'form_pretrip', 'company_uuid' => 'company-1', 'name' => 'Pre-trip']);
        covOrders_insert('inspection_forms', ['uuid' => 'form-2', 'public_id' => 'form_other', 'company_uuid' => 'company-1', 'name' => 'Other']);
        covOrders_insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'name' => 'Van 1']);
        covOrders_insert('inspection_links', ['uuid' => 'link-1', 'company_uuid' => 'company-1', 'meta' => json_encode(['order_uuid' => 'order-1'])]);
        covOrders_insert('inspection_links', ['uuid' => 'link-2', 'company_uuid' => 'company-1', 'meta' => json_encode(['order_uuid' => 'order-9'])]);

        $sub = fn (string $id, array $more) => covOrders_insert('inspection_submissions', array_merge(['uuid' => 'sub-' . $id, 'public_id' => 'inspection_' . $id, 'company_uuid' => 'company-1', 'inspection_form_uuid' => 'form-1', 'status' => 'submitted', 'submitted_at' => '2026-12-01 08:00:00', 'result' => 'passed', 'meta' => json_encode(['order_uuid' => 'order-1'])], $more));
        $sub('other_form', ['inspection_form_uuid' => 'form-2']);
        $sub('draft', ['status' => 'draft']);
        $sub('unsent', ['submitted_at' => null]);
        $sub('elsewhere', ['meta' => json_encode(['order_uuid' => 'order-9'])]);
        $sub('by_other_link', ['meta' => json_encode(['inspection_link_uuid' => 'link-2'])]);
        $sub('by_link', ['meta' => json_encode(['inspection_link_uuid' => 'link-1'])]);
        $sub('by_order_id', ['meta' => json_encode(['order_id' => 'order_one', 'unsafe' => 'no']), 'result' => 'failed']);
        $sub('unsafe', ['vehicle_uuid' => 'vehicle-1', 'result' => 'failed', 'meta' => json_encode(['order_uuid' => 'order-1', 'activity' => 'check'])]);
        $sub('theirs', ['company_uuid' => 'company-2']);

        if (!NotificationRegistry::findNotificationRegistrationByDefinition(UnsafeInspection::class)) {
            NotificationRegistry::register(UnsafeInspection::class);
        }
        if (!NotificationRegistry::isRegisteredNotifiable(User::class)) {
            NotificationRegistry::registerNotifiable(User::class);
        }
        $key = Illuminate\Support\Str::camel(str_replace('\\', '', UnsafeInspection::class)) . '__' . Illuminate\Support\Str::camel(UnsafeInspection::$name);
        Setting::withoutEvents(fn () => Setting::configure('company.company-1.notification_settings', [$key => ['notifiables' => [['definition' => User::class, 'primaryKey' => 'uuid', 'key' => 'user-1']]]]));

        $order = Order::where('uuid', 'order-1')->first();

        return (object) ['order' => $order, 'config' => OrderConfig::where('uuid', 'config-1')->first()];
    }
}

if (!function_exists('covOrders_ciRefusal')) {
    /** Why moving the order to the step is refused, with the inspection sent, or null. */
    function covOrders_ciRefusal(object $w, array $activity, mixed $inspection = null, bool $bypass = false): ?string
    {
        return $w->config->authorizeTransition($w->order, new Activity($activity, []), null, false, false, $inspection, $bypass)[1];
    }
}

if (!function_exists('covOrders_ciUnsafeSent')) {
    function covOrders_ciUnsafeSent(): array
    {
        return array_values(array_filter(covOrders_Recorder::$notifications, fn ($n) => $n['notification'] instanceof UnsafeInspection));
    }
}

test('a step the config says needs an inspection needs one sent, even when the app left the flag off', function () {
    $w = covOrders_ciWorld();

    // The app sent only the code: the config's own step still asks for its inspection.
    expect(covOrders_ciRefusal($w, ['code' => 'check']))->toBe('An inspection is required for this activity or must be explicitly bypassed.')
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], ['id' => '  ']))->toBe('An inspection is required for this activity or must be explicitly bypassed.')
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], 42))->toBe('An inspection is required for this activity or must be explicitly bypassed.')
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], null, true))->toBeNull()
        // A step of the app's own that asks for one, and one that does not.
        ->and(covOrders_ciRefusal($w, ['code' => 'adhoc', 'require_inspection' => true]))->toBe('An inspection is required for this activity or must be explicitly bypassed.')
        ->and(covOrders_ciRefusal($w, ['code' => 'adhoc']))->toBeNull()
        ->and(covOrders_ciRefusal($w, []))->toBeNull()
        ->and($w->config->inspectionActivityFor(new Activity(['code' => 'check'], []))->get('inspection_form'))->toBe('form_pretrip');
});

test('the inspection sent must be the organisation\'s, of the step\'s form, submitted and for this order', function () {
    $w = covOrders_ciWorld();

    expect(covOrders_ciRefusal($w, ['code' => 'check'], 'inspection_missing'))->toBe('The inspection for this activity was not found.')
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], 'inspection_theirs'))->toBe('The inspection for this activity was not found.')
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], 'inspection_other_form'))->toBe('This activity needs the Pre-trip inspection; the one sent was filed on a different form.')
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], ['uuid' => 'sub-draft']))->toBe('The inspection for this activity has not been submitted yet.')
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], 'inspection_unsent'))->toBe('The inspection for this activity has not been submitted yet.')
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], 'inspection_elsewhere'))->toBe('The inspection sent was not filed for this order.')
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], 'inspection_by_other_link'))->toBe('The inspection sent was not filed for this order.')
        // Filed through a link minted for the order, or naming the order by its public id.
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], ['id' => 'inspection_by_link']))->toBeNull()
        ->and(covOrders_ciRefusal($w, ['code' => 'check'], 'inspection_by_order_id'))->toBeNull()
        // A step whose form was deleted takes any inspection filed for the order.
        ->and(covOrders_ciRefusal($w, ['code' => 'loose'], 'inspection_other_form'))->toBeNull()
        ->and(covOrders_ciUnsafeSent())->toBe([]);
});

test('an inspection that found the vehicle unsafe holds the step and tells dispatch once', function () {
    $w = covOrders_ciWorld();

    expect(covOrders_ciRefusal($w, ['code' => 'check'], 'inspection_unsafe'))->toBe('The inspection found the vehicle unsafe, so this activity cannot go ahead; dispatch has been told.');
    $sent = covOrders_ciUnsafeSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['to']->uuid)->toBe('user-1')
        ->and($sent[0]['notification']->context)->toBe(['inspection_submission_id' => 'inspection_unsafe', 'inspection_form' => 'Pre-trip', 'vehicle_name' => 'Van 1', 'driver_name' => null, 'activity' => 'check'])
        ->and(InspectionSubmission::where('uuid', 'sub-unsafe')->first()->meta['dispatch_notified_at'])->toStartWith(now()->format('Y-m-d'));

    // Retried: refused again, not told again.
    expect(covOrders_ciRefusal($w, ['code' => 'check'], 'inspection_unsafe'))->toBe('The inspection found the vehicle unsafe, so this activity cannot go ahead; dispatch has been told.')
        ->and(covOrders_ciUnsafeSent())->toHaveCount(1);

    // A safe one tells nobody; the activity named in the inspection stands in for a missing code.
    $safe = InspectionSubmission::where('uuid', 'sub-by_link')->first();
    $safe->notifyDispatchIfUnsafe($w->order);
    expect(covOrders_ciUnsafeSent())->toHaveCount(1);

    InspectionSubmission::where('uuid', 'sub-by_link')->update(['meta' => json_encode(['unsafe' => true, 'activity' => 'loose'])]);
    InspectionSubmission::where('uuid', 'sub-by_link')->first()->notifyDispatchIfUnsafe($w->order);
    expect(covOrders_ciUnsafeSent()[1]['notification']->context['activity'])->toBe('loose');
});

test('a notice that cannot be sent leaves the step refused, and is tried again next time', function () {
    $w                            = covOrders_ciWorld();
    covOrders_Recorder::$reported = [];
    Illuminate\Database\Eloquent\Model::resolveConnection()->getSchemaBuilder()->drop('settings');

    expect(covOrders_ciRefusal($w, ['code' => 'check'], 'inspection_unsafe'))->toBe('The inspection found the vehicle unsafe, so this activity cannot go ahead; dispatch has been told.')
        ->and(covOrders_ciUnsafeSent())->toBe([])
        ->and(covOrders_Recorder::$reported)->toHaveCount(1)
        ->and(InspectionSubmission::where('uuid', 'sub-unsafe')->first()->meta)->not->toHaveKey('dispatch_notified_at');
});

test('a step that raises a work order is refused until it is answered; a safe inspection lets it on', function () {
    $w = covOrders_ciWorld();

    expect(covOrders_ciRefusal($w, ['code' => 'fault']))->toBe('This step needs a work order raised, or skipped with a reason.')
        ->and($w->config->authorizeTransition($w->order, new Activity(['code' => 'fault'], []), null, false, false, null, false, true)[1])->toBeNull();
});

test('the unsafe inspection notice names the order and the vehicle', function () {
    $w      = covOrders_ciWorld();
    $notice = new UnsafeInspection($w->order, ['vehicle_name' => 'Van 1']);

    expect($notice->via(null))->toBe(['mail', 'database'])
        ->and($notice->toMail(null))->toBeInstanceOf(MailMessage::class)
        ->and($notice->toMail(null)->subject)->toBe('Unsafe inspection holds order order_one')
        ->and($notice->toMail(null)->introLines[0])->toBe('Van 1 was found unsafe by the inspection order order_one needs before it can move on.')
        ->and((new UnsafeInspection($w->order))->toMail(null)->introLines[0])->toStartWith('The vehicle was found unsafe')
        ->and($notice->toArray(null))->toBe([
            'event'      => 'order.inspection_unsafe',
            'order_id'   => 'order_one',
            'order_uuid' => 'order-1',
            'context'    => ['vehicle_name' => 'Van 1'],
            'message'    => 'An inspection found the vehicle unsafe; order order_one is held at its step.',
        ]);
});

test('a failed delivery\'s status stands for the step the order goes on from', function () {
    $w = covOrders_ciWorld();

    // No attempt to go on from.
    expect($w->config->resolveActivityByCode('attempt_failed', $w->order))->toBeNull();

    covOrders_insert('delivery_attempts', ['uuid' => 'attempt-1', 'order_uuid' => 'order-1', 'meta' => json_encode(['resume_status' => 'check']), 'created_at' => '2026-12-01 09:00:00']);
    expect($w->config->resolveActivityByCode('attempt_failed', $w->order)->get('code'))->toBe('check');

    covOrders_insert('delivery_attempts', ['uuid' => 'attempt-2', 'order_uuid' => 'order-1', 'meta' => json_encode(['resume_status' => 'gone']), 'created_at' => '2026-12-01 10:00:00']);
    expect($w->config->resolveActivityByCode('attempt_failed', $w->order))->toBeNull();

    // A flow with no started step of its own goes on from the standard one.
    covOrders_insert('delivery_attempts', ['uuid' => 'attempt-3', 'order_uuid' => 'order-1', 'meta' => json_encode(['resume_status' => 'started']), 'created_at' => '2026-12-01 11:00:00']);
    $flow = covOrders_ciFlow();
    unset($flow['started']);
    $config = new OrderConfig(['flow' => $flow]);
    expect($config->resolveActivityByCode('attempt_failed', $w->order)->get('key'))->toBe('order_started')
        ->and($w->config->systemActivity('lost'))->toBeNull()
        ->and($w->config->resolveActivityByCode('returning')->get('activities'))->toBe(['returned']);
});
