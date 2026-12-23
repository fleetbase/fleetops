<?php

require_once __DIR__ . '/../OrdersDelivery/covOrdersHarness.php';

use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Proof;

if (!class_exists('covTemplate_Log', false)) {
    class covTemplate_Log extends Psr\Log\AbstractLogger
    {
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
        }

        public function channel(?string $name = null): self
        {
            return $this;
        }
    }
}

if (!function_exists('covTemplate_world')) {
    /** An order from the Depot, with its tracking number, and a proof taken on it. */
    function covTemplate_world(): void
    {
        covOrders_db();
        app()->instance('log', new covTemplate_Log());
        Illuminate\Support\Facades\Log::clearResolvedInstance('log');

        covOrders_place(['uuid' => 'pickup', 'public_id' => 'place_pickup', 'name' => 'Depot']);
        covOrders_place(['uuid' => 'dropoff', 'public_id' => 'place_dropoff', 'name' => 'Front door']);
        covOrders_insert('payloads', ['uuid' => 'payload-1', 'public_id' => 'payload_one', 'company_uuid' => 'company-1', 'pickup_uuid' => 'pickup', 'dropoff_uuid' => 'dropoff']);
        covOrders_insert('tracking_numbers', ['uuid' => 'tn-1', 'public_id' => 'tracking_one', 'company_uuid' => 'company-1', 'tracking_number' => 'TRK-1']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'tracking_number_uuid' => 'tn-1', 'status' => 'started']);
        covOrders_insert('proofs', ['uuid' => 'proof-1', 'public_id' => 'proof_one', 'company_uuid' => 'company-1', 'subject_uuid' => 'order-1', 'remarks' => 'Signed']);
    }

    function covTemplate_written(): object
    {
        return Illuminate\Database\Eloquent\Model::resolveConnection()->table('tracking_statuses')->where('tracking_number_uuid', 'tn-1')->orderByDesc('id')->first();
    }
}

test('a proof named by its public id or uuid is found; anything else is none', function () {
    covTemplate_world();

    expect(Order::resolveProof('proof_one')->uuid)->toBe('proof-1')
        ->and(Order::resolveProof('proof-1')->public_id)->toBe('proof_one')
        ->and(Order::resolveProof('proof_missing'))->toBeNull()
        ->and(Order::resolveProof(42))->toBeNull();
});

test('an order\'s activity fills its placeholders from the order, and keeps the proof given by id', function () {
    covTemplate_world();
    $order = Order::where('uuid', 'order-1')->first();

    $order->insertActivity(new Activity(['code' => 'picked_up', 'status' => 'Collected at {pickup.name}', 'details' => 'On its way to {dropoff.name | uppercase}', 'complete' => false], []), [1.3, 103.8], 'proof_one');

    $written = covTemplate_written();
    expect($written->status)->toBe('Collected at Depot')
        ->and($written->details)->toBe('On its way to FRONT DOOR')
        ->and($written->code)->toBe('PICKED_UP')
        ->and($written->proof_uuid)->toBe('proof-1');
});

test('a placeholder the order cannot fill leaves the text as written, and says so in the log', function () {
    covTemplate_world();
    $order = new class extends Order {
        public function resolveDynamicProperty(string $property)
        {
            throw new RuntimeException('no such thing as ' . $property);
        }
    };
    $order = $order->newFromBuilder((array) Illuminate\Database\Eloquent\Model::resolveConnection()->table('orders')->where('uuid', 'order-1')->first());

    $order->insertActivity(new Activity(['code' => 'started', 'status' => 'At {stop.name}', 'details' => 'Plain words', 'complete' => false], []), new Fleetbase\LaravelMysqlSpatial\Types\Point(1.3, 103.8));

    $written = covTemplate_written();
    $warning = collect(app('log')->records)->firstWhere('message', 'Activity template resolution failed.');
    expect($written->status)->toBe('At {stop.name}')
        ->and($written->details)->toBe('Plain words')
        ->and($warning['level'])->toBe('warning')
        ->and($warning['context'])->toBe(['template' => 'At {stop.name}', 'target' => $order::class, 'message' => 'no such thing as stop.name']);
});
