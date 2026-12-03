<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Events\OrderTrackingOpened;
use Fleetbase\FleetOps\Exceptions\TrackingLinkRefusal;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderTrackingLinkController;
use Fleetbase\FleetOps\Jobs\SendTrackingLinkOnStart;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\FleetOps\Support\TrackingLinks;
use Fleetbase\Models\Setting;
use Fleetbase\Services\SmsService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

if (!function_exists('covOrders_tlWorld')) {
    /**
     * An order on its way to a customer who has a phone and an email, a driver, and the company;
     * a cache in memory, and texts recorded instead of sent.
     */
    function covOrders_tlWorld(array $settings = [], array $customer = [], bool $sms = true): object
    {
        covOrders_db();
        app()->instance('cache', new Repository(new ArrayStore()));
        Cache::clearResolvedInstance('cache');
        config(['app.key' => 'base64:covorders', 'services.twilio' => $sms ? ['sid' => 'AC1', 'token' => 'secret'] : []]);
        $texts = new class {
            public array $sent  = [];
            public bool $throws = false;

            public function send($phone, $message, array $options = [])
            {
                if ($this->throws) {
                    throw new RuntimeException('provider down');
                }
                $this->sent[] = [$phone, $message, $options];

                return true;
            }
        };
        app()->instance(SmsService::class, $texts);

        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers', 'options' => json_encode(['alpha_numeric_sender_id_enabled' => true, 'alpha_numeric_sender_id' => 'PURBECK'])]);
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        covOrders_insert('contacts', array_merge(['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Sam Customer', 'phone' => '+447700900123', 'email' => 'sam@example.test'], $customer));
        covOrders_insert('tracking_numbers', ['uuid' => 'tn-1', 'public_id' => 'tracking_one', 'company_uuid' => 'company-1', 'tracking_number' => 'TRK100']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'tracking_number_uuid' => 'tn-1', 'driver_assigned_uuid' => 'driver-1', 'customer_uuid' => 'contact-1', 'customer_type' => Contact::class, 'status' => 'started']);
        covOrders_insert('orders', ['uuid' => 'order-2', 'public_id' => 'order_two', 'company_uuid' => 'company-1', 'status' => 'started']);
        if ($settings) {
            Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', $settings));
        }

        return (object) ['order' => Order::where('uuid', 'order-1')->first(), 'bare' => Order::where('uuid', 'order-2')->first(), 'texts' => $texts];
    }
}

if (!function_exists('covOrders_tlRefused')) {
    function covOrders_tlRefused(callable $send): array
    {
        try {
            $send();
        } catch (TrackingLinkRefusal $refusal) {
            return [$refusal->status(), $refusal->getMessage()];
        }

        return [];
    }
}

test('the link is the order\'s page with a share token for its customer, kept until near its end', function () {
    Carbon::setTestNow('2026-12-02 09:00:30');
    $w = covOrders_tlWorld();

    [$url, $expires] = TrackingLinks::link($w->order);
    expect($url)->toStartWith('https://console.test/~/track/TRK100?share=')
        ->and($expires)->toBe('2026-12-03T21:00:00.000000Z')
        ->and(TrackingLinks::link($w->order))->toBe([$url, $expires]);

    // Fewer than 12 hours left: a fresh link.
    Carbon::setTestNow('2026-12-03 10:00:00');
    expect(TrackingLinks::link($w->order)[1])->toBe('2026-12-04T22:00:00.000000Z');

    // No customer or no number: the plain page.
    expect(TrackingLinks::link($w->bare))->toBe(['https://console.test/~/track', null]);
    Carbon::setTestNow();
});

test('the message names the driver and the organisation when it knows them', function () {
    $w = covOrders_tlWorld();

    expect(TrackingLinks::message($w->order, 'URL'))->toBe('Jamie from Purbeck Couriers is on the way. Follow your delivery live: URL');

    $w->order->driver_assigned_uuid = null;
    expect(TrackingLinks::message($w->order, 'URL'))->toBe('Your delivery from Purbeck Couriers is on the way. Follow it live: URL');

    // The platform's own name is never the organisation's.
    Fleetbase\Models\Company::where('uuid', 'company-1')->update(['name' => 'Fleetbase']);
    expect(TrackingLinks::message($w->order, 'URL'))->toBe('Your delivery is on the way. Follow it live: URL')
        ->and(TrackingLinks::organizationName($w->bare))->toBeNull();

    $w->order->driver_assigned_uuid = 'driver-1';
    expect(TrackingLinks::message($w->order, 'URL'))->toBe('Jamie is on the way with your delivery. Follow it live: URL');

    // The tracking page's own brand name comes first.
    Setting::withoutEvents(fn () => Setting::configure('company.company-1.' . Fleetbase\FleetOps\Support\TrackingPage\TrackingPageConfig::SETTING_KEY, ['branding' => ['display_name' => '  Purbeck Parcels  ']]));
    expect(TrackingLinks::organizationName($w->order))->toBe('Purbeck Parcels');

    // A tracking page config that cannot be read: the company's own name.
    Fleetbase\Models\Company::where('uuid', 'company-1')->update(['name' => 'Purbeck Couriers']);
    Illuminate\Database\Eloquent\Model::resolveConnection()->getSchemaBuilder()->drop('settings');
    expect(TrackingLinks::organizationName($w->order))->toBe('Purbeck Couriers');
});

test('the share sheet: the link, the customer, what can be sent, and what happened', function () {
    $w = covOrders_tlWorld(['autoSendTrackingLink' => true]);

    $payload = TrackingLinks::payload($w->order);
    expect($payload['url'])->toContain('share=')
        ->and($payload['message'])->toContain($payload['url'])
        ->and($payload['customer'])->toBe(['first_name' => 'Sam', 'can_sms' => true, 'can_email' => true])
        ->and($payload['auto_send'])->toBeTrue()
        ->and($payload['opened_at'])->toBeNull()
        ->and($payload['watching'])->toBeFalse()
        ->and($payload['history'])->toBe([]);

    TrackingLinks::recordView($w->order);
    $payload = TrackingLinks::payload($w->order);
    expect($payload['opened_at'])->not->toBeNull()
        ->and($payload['watching'])->toBeTrue()
        ->and($payload['history'][0]['type'])->toBe('opened');

    $bare = TrackingLinks::payload($w->bare);
    expect($bare['customer'])->toBe(['first_name' => null, 'can_sms' => false, 'can_email' => false])
        ->and($bare['expires_at'])->toBeNull();
});

test('sending: shared from the phone, texted, emailed, or refused with the reason', function () {
    $w = covOrders_tlWorld();

    expect(covOrders_tlRefused(fn () => TrackingLinks::send($w->order, 'pigeon')))->toBe([422, 'channel must be one of sms, email, text, whatsapp, share.'])
        ->and(covOrders_tlRefused(fn () => TrackingLinks::send($w->bare, 'sms')))->toBe([422, 'This order has no customer to send the link to.']);

    // From the driver's own phone: only recorded.
    TrackingLinks::send($w->order, 'whatsapp');
    expect(TrackingLinks::history($w->order)[0])->toMatchArray(['type' => 'sent', 'channel' => 'whatsapp', 'by' => 'driver']);

    TrackingLinks::send($w->order, 'sms');
    expect($w->texts->sent)->toHaveCount(1)
        ->and($w->texts->sent[0][0])->toBe('+447700900123')
        ->and($w->texts->sent[0][1])->toStartWith('Jamie from Purbeck Couriers is on the way.')
        ->and($w->texts->sent[0][2])->toBe(['twilioParams' => ['from' => 'PURBECK']]);

    // Not twice in a minute.
    expect(covOrders_tlRefused(fn () => TrackingLinks::send($w->order, 'email')))->toBe([429, 'The link was just sent. Try again in a minute.']);

    Cache::flush();
    TrackingLinks::send($w->order, 'email');
    expect(covOrders_Recorder::$mails[0]['to'])->toBe(['sam@example.test'])
        ->and(covOrders_Recorder::$mails[0]['subject'])->toBe('Your delivery from Purbeck Couriers is on the way')
        ->and(array_column(TrackingLinks::history($w->order), 'channel'))->toBe(['email']);

    // A provider that fails: the lock is let go, and the driver is told.
    Cache::flush();
    $w->texts->throws = true;
    expect(covOrders_tlRefused(fn () => TrackingLinks::send($w->order, 'sms')))->toBe([422, 'The link could not be sent just now. Try again, or send it from your phone.'])
        ->and(Cache::has('fleetops:tracking-link:order-1:send-lock'))->toBeFalse();

    // An organisation without a name gets the plain subject.
    Cache::flush();
    Fleetbase\Models\Company::where('uuid', 'company-1')->update(['name' => '']);
    TrackingLinks::send($w->order, 'email');
    expect(collect(covOrders_Recorder::$mails)->last()['subject'])->toBe('Your delivery is on the way');
});

test('a customer with nothing to send to, or an instance that cannot text, is refused', function () {
    $w = covOrders_tlWorld([], ['phone' => null, 'email' => null], false);

    expect(covOrders_tlRefused(fn () => TrackingLinks::send($w->order, 'sms')))->toBe([422, 'Text messages are not set up for this organization. Send the link from your phone instead.'])
        ->and(covOrders_tlRefused(fn () => TrackingLinks::send($w->order, 'email')))->toBe([422, 'The customer has no email address. Send the link another way.'])
        ->and(TrackingLinks::smsAvailable())->toBeFalse();

    // Providers whose configuration cannot be read: no texting.
    config(['services.callpromn' => 'broken']);
    expect(TrackingLinks::smsAvailable())->toBeFalse();
    config(['services.callpromn' => []]);

    config(['services.twilio' => ['sid' => 'AC1', 'token' => 'secret']]);
    expect(covOrders_tlRefused(fn () => TrackingLinks::send($w->order, 'sms')))->toBe([422, 'The customer has no phone number to text. Send the link another way.']);
});

test('the link goes out once when the order starts, if the organisation asked for it', function () {
    $w = covOrders_tlWorld();

    // Not asked for.
    TrackingLinks::autoSend($w->order);
    expect($w->texts->sent)->toBe([]);

    Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['autoSendTrackingLink' => true]));
    (new SendTrackingLinkOnStart('order-1'))->handle();
    TrackingLinks::autoSend($w->order);
    expect($w->texts->sent)->toHaveCount(1)
        ->and(TrackingLinks::history($w->order)[0])->toMatchArray(['type' => 'sent', 'channel' => 'sms', 'by' => 'auto']);

    // By email when it cannot text.
    $mailed = covOrders_tlWorld(['autoSendTrackingLink' => true], ['phone' => null]);
    TrackingLinks::autoSend($mailed->order);
    expect(covOrders_Recorder::$mails)->toHaveCount(1);

    // Nobody to send to; and a job for an order that is gone.
    $nobody = covOrders_tlWorld(['autoSendTrackingLink' => true], ['phone' => null, 'email' => null]);
    TrackingLinks::autoSend($nobody->order);
    (new SendTrackingLinkOnStart('order-missing'))->handle();
    expect(TrackingLinks::history($nobody->order))->toBe([]);

    // A send that fails never stops the order starting.
    $failing                = covOrders_tlWorld(['autoSendTrackingLink' => true]);
    $failing->texts->throws = true;
    TrackingLinks::autoSend($failing->order);
    expect(TrackingLinks::history($failing->order))->toBe([]);
});

test('the first view tells the driver; later views only move the last seen time', function () {
    Carbon::setTestNow('2026-12-02 09:00:00');
    $w = covOrders_tlWorld();

    TrackingLinks::recordView($w->order);
    Carbon::setTestNow('2026-12-02 09:05:00');
    TrackingLinks::recordView($w->order);

    expect(TrackingLinks::views($w->order))->toBe(['opened_at' => '2026-12-02T09:00:00.000000Z', 'last_viewed_at' => '2026-12-02T09:05:00.000000Z'])
        ->and(array_column(TrackingLinks::history($w->order), 'type'))->toBe(['opened']);

    if (covOrders_ownsEvents()) {
        $opened = array_values(array_filter(covOrders_Recorder::$events, fn ($event) => $event instanceof OrderTrackingOpened));
        expect($opened)->toHaveCount(1)
            ->and($opened[0]->broadcastOn()[0]->name)->toBe('driver.driver_one')
            ->and($opened[0]->broadcastAs())->toBe('order.tracking_opened')
            ->and($opened[0]->broadcastWith()['data'])->toBe(['id' => 'order_one', 'opened_at' => '2026-12-02T09:00:00.000000Z']);
    }

    // No driver to tell; and a failing announcement is let go.
    TrackingLinks::recordView($w->bare);
    expect(TrackingLinks::history($w->bare)[0]['type'])->toBe('opened');

    $quiet                          = covOrders_tlWorld();
    covOrders_Recorder::$failEvents = true;
    TrackingLinks::recordView($quiet->order);
    covOrders_Recorder::$failEvents = false;
    expect(TrackingLinks::views($quiet->order))->toHaveKey('opened_at');

    // A cache that cannot be read leaves the view unrecorded.
    app()->instance('cache', new class {
        public function __call($method, $arguments)
        {
            throw new RuntimeException('cache down');
        }
    });
    Cache::clearResolvedInstance('cache');
    TrackingLinks::recordView($w->order);
    Carbon::setTestNow();

    // Garbage in the cache reads as nothing.
    $odd = covOrders_tlWorld();
    Cache::put('fleetops:tracking-link:order-1:history', 'not a list');
    Cache::put('fleetops:tracking-link:order-1:views', 'not a map');
    expect(TrackingLinks::history($odd->order))->toBe([])
        ->and(TrackingLinks::views($odd->order))->toBe([]);

    $event = new OrderTrackingOpened('order_one', 'now', null, 'driver-1');
    expect($event->channelNames)->toBe(['driver.driver-1']);
});

test('the driver\'s tracking link endpoint shows the sheet and sends the link', function () {
    $w          = covOrders_tlWorld();
    $controller = new OrderTrackingLinkController();
    $answer     = fn ($response) => [$response->getStatusCode(), covOrders_apiBody($response)];

    expect($answer($controller->show('order_missing')))->toBe([404, ['error' => 'Order resource not found.']])
        ->and($answer($controller->send('order_missing', Request::create('/', 'POST'))))->toBe([404, ['error' => 'Order resource not found.']])
        ->and($answer($controller->send('order_one', Request::create('/', 'POST', ['channel' => 'pigeon']))))->toBe([422, ['error' => 'channel must be one of sms, email, text, whatsapp, share.']])
        ->and($answer($controller->send('order_two', Request::create('/', 'POST', ['channel' => 'sms']))))->toBe([422, ['error' => 'This order has no customer to send the link to.']]);

    [$status, $body] = $answer($controller->show('order_one'));
    expect($status)->toBe(200)->and($body['customer']['first_name'])->toBe('Sam');

    [$status, $body] = $answer($controller->send('order_one', Request::create('/', 'POST', ['channel' => 'text'])));
    expect($status)->toBe(200)->and($body['history'][0]['channel'])->toBe('text');

    expect((new TrackingLinkRefusal('no', 0))->status())->toBe(422);
});
