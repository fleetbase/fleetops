<?php

require_once __DIR__ . '/../../Support/CarrierLab.php';

use Fleetbase\Carriers\Booking;
use Fleetbase\Carriers\CarrierException;
use Fleetbase\Carriers\Rate;
use Fleetbase\FleetOps\Console\Commands\OverflowToCarriers;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\CarrierController;
use Fleetbase\FleetOps\Models\CarrierBooking;
use Fleetbase\FleetOps\Models\CarrierRule;
use Fleetbase\FleetOps\Support\CarrierDispatch;
use Fleetbase\FleetOps\Support\CarrierOverflow;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * Overflow rules. The order in the database was created half an hour ago
 * and nobody was assigned to it.
 */
beforeEach(function () {
    fleetopsCarrierBoot();
    fleetopsCarrierSeededOrder();
    DB::table('orders')->where('uuid', 'order-1')->update(['created_at' => now()->subMinutes(30), 'tracking_number_uuid' => 'tn-1', 'type' => 'transport']);
    $this->account = fleetopsCarrierAccount(['modules' => ['fleet-ops' => ['markup_percent' => 20]]]);
    $this->order   = fn () => FleetOpsCarrierOrder::where('uuid', 'order-1')->first();
});
afterEach(fn () => Carbon::setTestNow());

test('a rule is saved with what it is narrowed to, and refuses what makes no sense', function () {
    $rule = CarrierOverflow::save(['name' => ' Evening overflow ', 'wait_minutes' => '20', 'pick' => 'fastest', 'approval_limit' => '3000', 'daily_budget' => '', 'currency' => 'sgd', 'accounts' => [$this->account->public_id, $this->account->public_id, 5],
        'conditions'                      => ['order_types' => ['transport', 7], 'max_weight' => '400', 'from' => '18:00', 'until' => '25:00', 'extra' => 1]]);
    $shown = CarrierOverflow::present($rule);
    expect($shown['name'])->toBe('Evening overflow')->and($shown['wait_minutes'])->toBe(20)->and($shown['pick'])->toBe('fastest')->and($shown['approval_limit'])->toBe(3000)->and($shown['daily_budget'])->toBeNull()->and($shown['currency'])->toBe('SGD')
        ->and($shown['accounts'])->toBe([$this->account->public_id])->and(json_encode($shown['conditions']))->toBe(json_encode(['order_types' => ['transport'], 'max_weight' => 400.0, 'from' => '18:00']))->and($shown['spent_today'])->toBe(0)->and($shown['is_enabled'])->toBeTrue()->and($shown['sort'])->toBe(1);

    $changed = CarrierOverflow::save(['is_enabled' => false, 'sort' => 5, 'currency' => '', 'approval_limit' => null, 'conditions' => []], $rule->public_id);
    expect($changed->is_enabled)->toBeFalse()->and($changed->sort)->toBe(5)->and($changed->currency)->toBeNull()->and($changed->approval_limit)->toBeNull()->and($changed->conditions)->toBe([])->and($changed->name)->toBe('Evening overflow')
        ->and(CarrierOverflow::save(['name' => 'Second'])->sort)->toBe(6)->and(CarrierOverflow::rules())->toHaveCount(2);

    expect(fn () => CarrierOverflow::save(['name' => '']))->toThrow(RuntimeException::class, 'Give the rule a name')
        ->and(fn () => CarrierOverflow::save(['name' => 'x', 'wait_minutes' => 'soon']))->toThrow(RuntimeException::class, 'The wait is a number of minutes')
        ->and(fn () => CarrierOverflow::save(['name' => 'x', 'pick' => 'luckiest']))->toThrow(RuntimeException::class, 'Pick the cheapest')
        ->and(fn () => CarrierOverflow::save(['name' => 'x', 'approval_limit' => -5]))->toThrow(RuntimeException::class, 'The approval limit is an amount of 0 or more, or empty.')
        ->and(fn () => CarrierOverflow::save(['name' => 'x', 'daily_budget' => 'much']))->toThrow(RuntimeException::class, 'The day’s budget is an amount');

    CarrierOverflow::remove($rule->uuid);
    expect(CarrierOverflow::rules())->toHaveCount(1);

    Illuminate\Support\Facades\Schema::drop('carrier_rules');
    CarrierOverflow::flush();
    expect(CarrierOverflow::rules())->toHaveCount(0)->and(CarrierOverflow::proposals())->toHaveCount(0)->and(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 0])
        ->and(fn () => CarrierOverflow::save(['name' => 'x']))->toThrow(RuntimeException::class, 'carrier tables are not there yet');
});

test('an order nobody took goes to the carrier by itself when the price is within the rule’s limit', function () {
    $rule = CarrierOverflow::save(['name' => 'Overflow', 'wait_minutes' => 15, 'approval_limit' => 3000, 'daily_budget' => 5000]);

    expect(CarrierOverflow::run())->toBe(['booked' => 1, 'proposed' => 0, 'unplaced' => 0]);
    $booking = CarrierBooking::first();
    expect($booking->booked_by)->toBe('rule')->and($booking->reference)->toBe('LM-88213046')->and(data_get($booking->meta, 'rule'))->toBe($rule->public_id)->and(data_get($booking->meta, 'rule_name'))->toBe('Overflow')
        ->and(($this->order)()->status)->toBe('dispatched')->and(CarrierOverflow::spentToday($rule))->toBe(1980)
        // it is with a carrier: the rule leaves it alone from now on
        ->and(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 0]);
});

test('a price over the limit or the day’s budget waits for a dispatcher, who says yes or no', function () {
    $rule = CarrierOverflow::save(['name' => 'Overflow', 'approval_limit' => 1500]);
    expect(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 1, 'unplaced' => 0])->and(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 0]);

    $proposal = CarrierOverflow::proposals()->first();
    expect($proposal->isProposal())->toBeTrue()->and($proposal->isOpen())->toBeFalse()->and($proposal->status_note)->toBe('Over SGD 15.00 an order.')->and($proposal->cost)->toBe(1980)->and($proposal->customer_price)->toBe(2376)->and($proposal->reference)->toBeNull()
        ->and(CarrierDispatch::open(($this->order)()))->toBeNull()->and(($this->order)()->status)->toBe('created')->and(FleetOpsFakeCourier::$calls)->toBe(['rates']);

    $controller = new CarrierController();
    [, $list]   = fleetopsCarrierJson($controller->approvals());
    expect($list['approvals'])->toHaveCount(1)->and($list['approvals'][0]['order'])->toBe('order_20431')->and($list['approvals'][0]['rule'])->toBe('Overflow')->and($list['approvals'][0]['is_proposal'])->toBeTrue();

    // the price went up since: it is asked about again at the new price, and nothing is booked
    FleetOpsFakeCourier::$rates = [new Rate('car', 'Car', 2340, 'SGD')];
    [$status, $dearer]          = fleetopsCarrierJson($controller->approve($proposal->public_id));
    expect($status)->toBe(409)->and($dearer['offer']['rates'][0]['amount'])->toBe(2340)->and($proposal->refresh()->cost)->toBe(2340)->and($proposal->status_note)->toBe('The price went up since this was proposed.');
    [, $yes] = fleetopsCarrierJson($controller->approve($proposal->public_id));
    expect($yes['booking']['reference'])->toBe('LM-88213046')->and($yes['booking']['booked_by'])->toBe('person')->and($proposal->refresh()->status)->toBe('skipped')
        ->and(data_get(CarrierBooking::where('reference', 'LM-88213046')->first()->meta, 'approved'))->toBeTrue()->and(data_get(CarrierBooking::where('reference', 'LM-88213046')->first()->meta, 'rule'))->toBe($rule->public_id)
        ->and(fleetopsCarrierJson($controller->approve($proposal->public_id)))->toBe([400, ['errors' => ['That proposal is not waiting any more.']]]);
});

test('a skipped proposal is not made again, and one whose order was placed another way is retired', function () {
    CarrierOverflow::save(['name' => 'Asks always', 'approval_limit' => null]);
    CarrierOverflow::run();
    $proposal   = CarrierOverflow::proposals()->first();
    $controller = new CarrierController();
    expect($proposal->status_note)->toBe('This rule asks before every booking.');
    [, $skipped] = fleetopsCarrierJson($controller->skip($proposal->public_id));
    expect($skipped['booking']['status'])->toBe('skipped')->and(data_get(($this->order)()->meta, 'carrier_rule.note'))->toBe('Skipped by a dispatcher.')->and(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 0])
        ->and(CarrierOverflow::skip($proposal->refresh())->status)->toBe('skipped');

    // a dispatcher assigns a driver while a proposal waits
    DB::table('orders')->where('uuid', 'order-1')->update(['meta' => null]);
    CarrierOverflow::run();
    $waiting = CarrierOverflow::proposals()->first();
    DB::table('orders')->where('uuid', 'order-1')->update(['driver_assigned_uuid' => 'driver-1']);
    CarrierOverflow::run();
    expect($waiting->refresh()->status)->toBe('skipped')->and($waiting->status_note)->toBe('The order was placed another way.');

    // approving one whose order is gone closes it
    DB::table('orders')->where('uuid', 'order-1')->update(['driver_assigned_uuid' => null]);
    CarrierOverflow::run();
    $orphan = CarrierOverflow::proposals()->first();
    DB::table('orders')->where('uuid', 'order-1')->delete();
    expect(fn () => CarrierOverflow::approve($orphan))->toThrow(RuntimeException::class, 'not there any more')->and($orphan->refresh()->status)->toBe('skipped');
});

test('the day’s budget stops a rule that is otherwise within its limit', function () {
    $rule = CarrierOverflow::save(['name' => 'Tight', 'approval_limit' => 3000, 'daily_budget' => 2500]);
    CarrierBooking::create(['company_uuid' => 'company-1', 'order_uuid' => 'earlier', 'carrier' => 'fakecourier', 'request_reference' => 'e', 'reference' => 'LM-E', 'status' => 'delivered', 'cost' => 1000, 'closed_at' => now(), 'meta' => ['rule' => $rule->public_id]]);
    CarrierBooking::create(['company_uuid' => 'company-1', 'order_uuid' => 'other', 'carrier' => 'fakecourier', 'request_reference' => 'o', 'reference' => 'LM-O', 'status' => 'delivered', 'cost' => 9000, 'closed_at' => now(), 'meta' => ['rule' => 'another']]);

    expect(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 1, 'unplaced' => 0])->and(CarrierOverflow::proposals()->first()->status_note)->toBe('Over the day’s budget of SGD 25.00.');
});

test('an order no carrier can take is written on, looked at again later, and given up after three looks', function () {
    $rule                       = CarrierOverflow::save(['name' => 'Overflow', 'approval_limit' => 3000]);
    FleetOpsFakeCourier::$rates = CarrierException::refused('Tuas is outside its area.');

    expect(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 1])->and(data_get(($this->order)()->meta, 'carrier_rule.note'))->toBe('Tuas is outside its area.')->and(data_get(($this->order)()->meta, 'carrier_rule.tries'))->toBe(1)
        // not again for ten minutes
        ->and(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 0]);
    Carbon::setTestNow(now()->addMinutes(11));
    // the carrier takes it now, and then refuses the booking itself
    FleetOpsFakeCourier::reset();
    FleetOpsFakeCourier::$kind  = Fleetbase\Carriers\CarrierProfile::PARCEL;
    FleetOpsFakeCourier::$books = CarrierException::refused('No driver nearby.');
    expect(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 1])->and(data_get(($this->order)()->meta, 'carrier_rule.note'))->toBe('No driver nearby.');
    Carbon::setTestNow(now()->addMinutes(11));
    // the rule names an account that is not there
    CarrierOverflow::save(['accounts' => ['carrier_account_gone']], $rule->public_id);
    expect(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 1])->and(data_get(($this->order)()->meta, 'carrier_rule.note'))->toBe('No carrier account is switched on for this rule.')
        ->and(FleetOpsCarrierOrder::$log)->toBe(['carrier_unplaced: No carrier took this order (Overflow) (No carrier account is switched on for this rule.)']);
    Carbon::setTestNow(now()->addMinutes(11));
    expect(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 0]);
});

test('an order that cannot be asked about, or that breaks a rule, does not stop the others', function () {
    CarrierOverflow::save(['name' => 'Overflow', 'approval_limit' => 3000]);
    DB::table('payloads')->where('uuid', 'payload-1')->update(['dropoff_uuid' => null]);
    expect(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 1])->and(data_get(($this->order)()->meta, 'carrier_rule.note'))->toContain('needs a place to collect from');

    // a weight limit needs the request, which this order cannot give: reported, written on the order, and the run goes on
    DB::table('orders')->where('uuid', 'order-1')->update(['meta' => null]);
    CarrierOverflow::save(['name' => 'Light only', 'sort' => -1, 'conditions' => ['max_weight' => 10]]);
    FleetOpsCarrierOrder::$broken = true;
    DB::table('orders')->where('uuid', 'order-1')->update(['meta' => json_encode(['carrier_rule' => ['tries' => 2]])]);
    expect(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 1])->and(data_get(($this->order)()->meta, 'carrier_rule.note'))->toBe('Something went wrong while asking the carriers.')->and(data_get(($this->order)()->meta, 'carrier_rule.rule'))->toBeNull()
        ->and(array_map(fn ($failed) => $failed->getMessage(), $GLOBALS['fleetopsCarrierReported']))->toContain('no activity');
});

test('a rule is only for the orders it is narrowed to, after they waited', function () {
    // ten past two in the afternoon where the organization is; ten past six in the morning on the server
    DB::table('companies')->where('uuid', 'company-1')->update(['timezone' => 'Asia/Singapore']);
    $order = ($this->order)();
    $rule  = fn (array $with) => new CarrierRule($with + ['wait_minutes' => 15, 'company_uuid' => 'company-1']);

    expect(CarrierOverflow::matches($rule([]), $order))->toBeTrue()
        ->and(CarrierOverflow::matches($rule(['wait_minutes' => 45]), $order))->toBeFalse()
        ->and(CarrierOverflow::matches($rule(['conditions' => ['order_types' => ['haulage']]]), $order))->toBeFalse()
        ->and(CarrierOverflow::matches($rule(['conditions' => ['order_types' => ['transport']]]), $order))->toBeTrue()
        ->and(CarrierOverflow::matches($rule(['conditions' => ['from' => '15:00']]), $order))->toBeFalse()
        ->and(CarrierOverflow::matches($rule(['conditions' => ['until' => '13:00']]), $order))->toBeFalse()
        ->and(CarrierOverflow::matches($rule(['conditions' => ['from' => '08:00', 'until' => '20:00']]), $order))->toBeTrue()
        // no weight on the order: the rule does not hold that against it
        ->and(CarrierOverflow::matches($rule(['conditions' => ['max_weight' => 10]]), $order))->toBeTrue();
    DB::table('entities')->insert(['uuid' => 'e1', 'payload_uuid' => 'payload-1', 'name' => 'Pallet', 'weight' => '480', 'weight_unit' => 'kg']);
    expect(CarrierOverflow::matches($rule(['conditions' => ['max_weight' => 400]]), ($this->order)()))->toBeFalse()->and(CarrierOverflow::matches($rule(['conditions' => ['max_weight' => 500]]), ($this->order)()))->toBeTrue();

    DB::table('companies')->where('uuid', 'company-1')->update(['timezone' => 'Nowhere/Atall']);
    expect(CarrierOverflow::clock($rule([])))->toBe('06:10');
    DB::table('companies')->where('uuid', 'company-1')->update(['timezone' => null]);
    expect(CarrierOverflow::clock($rule([])))->toBe('06:10');

    // scheduled for later: it waits from then, and is not picked up before
    $order->forceFill(['scheduled_at' => now()->addHour()->toDateTimeString()])->saveQuietly();
    CarrierOverflow::save(['name' => 'Overflow', 'approval_limit' => 3000]);
    expect(CarrierOverflow::matches($rule([]), $order))->toBeFalse()->and(CarrierOverflow::run())->toBe(['booked' => 0, 'proposed' => 0, 'unplaced' => 0]);
    $order->forceFill(['scheduled_at' => now()->subMinutes(20)->toDateTimeString()])->saveQuietly();
    expect(CarrierOverflow::matches($rule([]), $order))->toBeTrue();
    // an order without a time it was made is nobody's to place
    expect(CarrierOverflow::matches($rule([]), new FleetOpsCarrierOrder()))->toBeFalse();
});

test('a rule picks the cheapest, the fastest, or the first carrier it names', function () {
    $rate   = fn (string $service, int $amount, ?string $arrives) => ['service' => $service, 'service_name' => $service, 'amount' => $amount, 'currency' => 'SGD', 'arrives_at' => $arrives];
    $offers = collect([
        ['account' => 'a', 'rates' => [$rate('van', 2600, '2026-12-21T15:00:00+08:00'), $rate('car', 2000, '2026-12-21T15:30:00+08:00')]],
        ['account' => 'b', 'rates' => [$rate('bike', 1750, null), $rate('express', 2600, '2026-12-21T15:00:00+08:00'), $rate('rush', 2500, '2026-12-21T15:00:00+08:00')]],
    ]);
    $pick = fn (array $with) => CarrierOverflow::choose(new CarrierRule($with), $offers)[1]['service'];

    expect($pick(['pick' => 'cheapest']))->toBe('bike')->and($pick(['pick' => 'fastest']))->toBe('rush')->and($pick(['pick' => 'first']))->toBe('car')
        ->and($pick(['pick' => 'first', 'accounts' => ['gone', 'b', 'a']]))->toBe('bike')
        ->and(CarrierOverflow::choose(new CarrierRule(['pick' => 'cheapest']), collect()))->toBeNull();
});

test('the command runs the rules, and the endpoints keep them', function () {
    $controller = new CarrierController();
    [, $made]   = fleetopsCarrierJson($controller->saveRule(new Request(['rule' => ['name' => 'Overflow', 'approval_limit' => 3000]])));
    $id         = $made['rule']['id'];
    expect($made['rule']['name'])->toBe('Overflow')
        ->and(fleetopsCarrierJson($controller->saveRule(new Request(['wait_minutes' => 5]), $id))[1]['rule']['wait_minutes'])->toBe(5)
        ->and(fleetopsCarrierJson($controller->saveRule(new Request(['name' => ''])))[0])->toBe(400)
        ->and(fleetopsCarrierJson($controller->rules())[1])->toMatchArray(['is_ready' => true])->and(fleetopsCarrierJson($controller->rules())[1]['rules'])->toHaveCount(1);

    $command = new class extends OverflowToCarriers {
        public array $lines = [];

        public function info($string, $verbosity = null)
        {
            $this->lines[] = $string;
        }
    };
    expect($command->handle())->toBe(0)->and($command->lines)->toBe(['Booked 1, proposed 0, could not place 0.']);
    expect(fleetopsCarrierJson($controller->removeRule($id)))->toBe([200, ['status' => 'ok']])->and(fleetopsCarrierJson($controller->removeRule($id))[0])->toBe(404);
    // the bookings list says how many wait for a yes
    expect(CarrierDispatch::bookings()['summary']['waiting'])->toBe(0);
});
