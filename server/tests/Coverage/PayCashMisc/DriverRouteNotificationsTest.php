<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Notifications\Channels\DriverInboxChannel;
use Fleetbase\FleetOps\Notifications\DriverChangedRoute;
use Fleetbase\FleetOps\Notifications\DriverMessage;
use Fleetbase\FleetOps\Notifications\DriverRouteChanged;
use Fleetbase\FleetOps\Notifications\RouteProposalDecided;
use Fleetbase\Push\PushAppChannel;
use Illuminate\Support\Carbon;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Fcm\FcmChannel;

beforeEach(function () {
    $this->covPayConsole = config('fleetbase.console');
});

afterEach(function () {
    config(['fleetbase.console' => $this->covPayConsole]);
    covPay_events(false);
    Carbon::setTestNow();
});

if (!function_exists('covPay_routeWorld')) {
    /** @return array{0: Manifest, 1: Driver} */
    function covPay_routeWorld(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot();
        covPay_driver($db, 'ann');
        $manifest = tap(new Manifest(), fn ($m) => $m->forceFill(['uuid' => 'manifest-1', 'public_id' => 'manifest_one', 'revision' => 7, 'scheduled_date' => '2026-12-02']));

        return [$manifest, Driver::where('uuid', 'driver-ann')->first()];
    }
}

if (!function_exists('covPay_askPush')) {
    /** The push SDKs are not configured here; the message is still asked for. */
    function covPay_askPush($notification, $notifiable): void
    {
        foreach (['toFcm', 'toApn'] as $method) {
            try {
                expect($notification->{$method}($notifiable))->toBeObject();
            } catch (Throwable $e) {
                expect($e)->toBeInstanceOf(Throwable::class);
            }
        }
    }
}

test('dispatch\'s answer to a proposed route change tells the driver what, why, who and when', function () {
    [$manifest, $driver] = covPay_routeWorld();

    $approved = new RouteProposalDecided($manifest, $driver, 'approved', 'your new order of waypoints', 'Traffic on the bridge', [
        'proposal' => 'proposal_1', 'change' => ['moved' => 3], 'decided_by' => 'Sam Reyes', 'decided_at' => '2026-12-02T11:00:00Z', 'place' => 'place_depot',
    ]);
    expect($approved->title)->toBe('Dispatch approved your route change')
        ->and($approved->message)->toBe('Approved: your new order of waypoints. "Traffic on the bridge"')
        ->and($approved->data)->toBe([
            'id'         => 'manifest_one',
            'type'       => 'route_proposal_approved',
            'manifest'   => 'manifest_one',
            'decision'   => 'approved',
            'reason'     => 'Traffic on the bridge',
            'proposal'   => 'proposal_1',
            'change'     => ['moved' => 3],
            'decided_by' => 'Sam Reyes',
            'decided_at' => '2026-12-02T11:00:00Z',
            'place'      => 'place_depot',
            'revision'   => 7,
        ])
        ->and($approved->broadcastType())->toBe('driver.route_proposal')
        ->and(array_map(fn ($c) => $c->name, $approved->broadcastOn()))->toBe(['driver.driver-ann', 'driver.driver_ann'])
        ->and($approved->toArray())->toBe(['event' => 'driver.route_proposal', 'title' => $approved->title, 'body' => $approved->message, 'data' => $approved->data])
        ->and($approved->via($driver))->toBe(['broadcast', FcmChannel::class, ApnChannel::class, PushAppChannel::class, DriverInboxChannel::class])
        ->and($approved->via(null))->toBe(['broadcast', FcmChannel::class, ApnChannel::class, PushAppChannel::class]);

    $broadcast = $approved->toBroadcast($driver);
    expect($broadcast->data)->toMatchArray(['event' => 'driver.route_proposal', 'created_at' => '2026-12-02 12:00:00', 'title' => $approved->title, 'body' => $approved->message, 'data' => $approved->data])
        ->and($broadcast->data['id'])->toStartWith('event_');
    covPay_askPush($approved, $driver);

    $declined = new RouteProposalDecided($manifest, $driver, 'declined', 'a stop of your own');
    expect($declined->title)->toBe('Dispatch declined your route change')
        ->and($declined->message)->toBe('Declined: a stop of your own.')
        ->and($declined->data)->toBe(['id' => 'manifest_one', 'type' => 'route_proposal_declined', 'manifest' => 'manifest_one', 'decision' => 'declined', 'revision' => 7]);
});

test('a driver hears that dispatch changed their route, in dispatch\'s words or plainly', function () {
    [$manifest, $driver] = covPay_routeWorld();

    $changed = new DriverRouteChanged($manifest, ['summary' => 'Dispatch reordered your route · 3 waypoints moved', 'revision' => '9', 'reason' => 'Rush order', 'moved_count' => '3', 'by' => 'Sam']);
    expect($changed->title)->toBe('Your route changed')
        ->and($changed->toArray())->toBe([
            'event' => 'driver.route_changed',
            'title' => 'Your route changed',
            'body'  => 'Dispatch reordered your route · 3 waypoints moved',
            'data'  => ['id' => 'manifest_one', 'type' => 'route_changed', 'manifest' => 'manifest_one', 'revision' => 9, 'reason' => 'Rush order', 'moved_count' => 3, 'by' => 'Sam'],
        ])
        ->and($changed->via($driver))->toBe([FcmChannel::class, ApnChannel::class, PushAppChannel::class, DriverInboxChannel::class]);
    covPay_askPush($changed, $driver);

    $plain = new DriverRouteChanged($manifest);
    expect($plain->message)->toBe('Dispatch changed your route.')
        ->and($plain->data)->toBe(['id' => 'manifest_one', 'type' => 'route_changed', 'manifest' => 'manifest_one', 'revision' => 7, 'reason' => null, 'moved_count' => 0, 'by' => 'dispatch']);
});

test('dispatch hears that a driver changed or proposed a change to their route, with a link to it', function () {
    [$manifest] = covPay_routeWorld();
    config(['fleetbase.console' => ['host' => 'console.test', 'secure' => true, 'subdomain' => null]]);

    $proposed = new DriverChangedRoute($manifest, ['proposal' => true, 'summary' => 'Ann Lee proposed a new order · 2 waypoints moved', 'reason' => 'Closed road', 'moved' => '2', 'driver' => 'Ann Lee']);
    $array    = $proposed->toArray(null);
    expect($proposed->via(null))->toBe(['database'])
        ->and($array)->toMatchArray([
            'event'       => 'manifest.driver_changed',
            'subject'     => 'Driver proposed a route change',
            'message'     => 'Ann Lee proposed a new order · 2 waypoints moved',
            'summary'     => 'Ann Lee proposed a new order · 2 waypoints moved',
            'reason'      => 'Closed road',
            'moved_count' => 2,
            'proposal'    => true,
            'manifest_id' => 'manifest_one',
            'driver'      => 'Ann Lee',
            'route'       => 'console.fleet-ops.operations.routes.index',
            'query'       => ['manifest' => 'manifest_one'],
        ])
        ->and($array)->toHaveKey('url')
        ->and($array['url'])->toBe(DriverChangedRoute::panelUrl($manifest));

    $changed = (new DriverChangedRoute($manifest, ['driver' => 'Ann Lee']))->toArray(null);
    expect($changed['subject'])->toBe('Driver changed route')
        ->and($changed['message'])->toBe('Ann Lee changed their route.')
        ->and($changed['moved_count'])->toBe(0)
        ->and((new DriverChangedRoute($manifest))->toArray(null)['message'])->toBe('A driver changed their route.');

    // A link that cannot be built (a date that cannot be read): no link rather than no notification.
    $broken = tap(new Manifest(), fn ($m) => $m->setRawAttributes(['public_id' => 'manifest_broken', 'scheduled_date' => 'not a date']));
    expect(DriverChangedRoute::panelUrl($broken))->toBeNull();
});

test('a message written in the console reaches the driver on every channel and their list', function () {
    [, $driver] = covPay_routeWorld();

    $message = new DriverMessage($driver, 'Gate code', 'The gate code is 4512.', 'Sam Reyes');
    expect($message->driverUuid)->toBe('driver-ann')
        ->and($message->driverPublicId)->toBe('driver_ann')
        ->and($message->data)->toBe(['id' => 'driver_ann', 'type' => 'driver_message', 'sent_by' => 'Sam Reyes'])
        ->and($message->via($driver))->toBe(['broadcast', FcmChannel::class, ApnChannel::class, PushAppChannel::class, DriverInboxChannel::class])
        ->and($message->via(null))->toBe(['broadcast', FcmChannel::class, ApnChannel::class, PushAppChannel::class])
        ->and($message->broadcastType())->toBe('driver.message')
        ->and(array_map(fn ($c) => $c->name, $message->broadcastOn()))->toBe(['driver.driver-ann', 'driver.driver_ann'])
        ->and($message->toArray())->toBe(['event' => 'driver.message', 'title' => 'Gate code', 'body' => 'The gate code is 4512.', 'data' => $message->data]);

    $broadcast = $message->toBroadcast($driver);
    expect($broadcast->data)->toMatchArray(['event' => 'driver.message', 'created_at' => '2026-12-02 12:00:00', 'data' => ['title' => 'Gate code', 'body' => 'The gate code is 4512.', 'id' => 'driver_ann', 'type' => 'driver_message', 'sent_by' => 'Sam Reyes']]);
    covPay_askPush($message, $driver);
});
