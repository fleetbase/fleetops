<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderController;
use Fleetbase\FleetOps\Models\Driver;
use Illuminate\Http\Request;

// Core's request expansions, which its service provider would add.
if (!Request::hasMacro('or')) {
    Request::macro('or', (new Fleetbase\Expansions\Request())->or());
}
if (!Request::hasMacro('isArray')) {
    Request::macro('isArray', fn (string $key) => is_array($this->input($key)));
}
if (!Request::hasMacro('getController')) {
    Request::macro('getController', fn () => new OrderController());
}

if (!function_exists('covOrders_anWkb')) {
    function covOrders_anWkb(float $lat, float $lng): string
    {
        return pack('V', 0) . pack('C', 1) . pack('V', 1) . pack('d', $lng) . pack('d', $lat);
    }
}

if (!function_exists('covOrders_anWorld')) {
    /** A driver by the depot, and orders around it: an open offer, one waiting for dispatch, and another driver's. */
    function covOrders_anWorld(): Driver
    {
        $connection = covOrders_db([
            'orders'             => ['adhoc', 'adhoc_strategy', 'internal_id', 'pod_required'],
            'order_offers'       => ['order_uuid', 'driver_uuid', 'status', 'expires_at'],
            'directives'         => ['permission_uuid', 'subject_type', 'subject_uuid', 'key', 'rules'],
            'integrated_vendors' => ['provider'],
            'delivery_attempts'  => ['order_uuid', 'place_uuid', 'driver_uuid'],
            'entities'           => ['payload_uuid', 'internal_id'],
        ]);
        $decode = function ($value): ?array {
            if (!is_string($value) || strlen($value) < 21) {
                return null;
            }
            $parts = @unpack('Vsrid/Corder/Vtype/dlng/dlat', $value);

            return $parts === false ? null : ['lng' => $parts['lng'], 'lat' => $parts['lat']];
        };
        $pdo = $connection->getPdo();
        $pdo->sqliteCreateFunction('ST_X', fn ($value) => $decode($value)['lng'] ?? null);
        $pdo->sqliteCreateFunction('ST_Y', fn ($value) => $decode($value)['lat'] ?? null);
        $pdo->sqliteCreateFunction('ST_Distance_Sphere', function ($a, $b) use ($decode) {
            [$from, $to] = [$decode($a), $decode($b)];
            if (!$from || !$to) {
                return null;
            }

            return 111000 * hypot($from['lat'] - $to['lat'], $from['lng'] - $to['lng']);
        });

        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers', 'options' => json_encode(['fleetops' => ['adhoc_distance' => 5000]])]);
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver', 'location' => covOrders_anWkb(50.715, -1.987)]);
        covOrders_insert('places', ['uuid' => 'place-1', 'public_id' => 'place_one', 'company_uuid' => 'company-1', 'name' => 'Depot', 'street1' => '1 Depot Way', 'location' => covOrders_anWkb(50.716, -1.988)]);
        foreach (['offer' => ['adhoc' => 1], 'waiting' => ['adhoc' => 0], 'taken' => ['adhoc' => 1, 'driver_assigned_uuid' => 'driver-2']] as $id => $more) {
            covOrders_insert('payloads', ['uuid' => 'payload-' . $id, 'company_uuid' => 'company-1', 'pickup_uuid' => 'place-1']);
            covOrders_insert('orders', array_merge(['uuid' => 'order-' . $id, 'public_id' => 'order_' . $id, 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-' . $id, 'status' => 'created'], $more));
        }

        // The offer made to this driver, still open.
        covOrders_insert('order_offers', ['uuid' => 'offer-1', 'order_uuid' => 'order-offer', 'driver_uuid' => 'driver-1', 'status' => Fleetbase\FleetOps\Models\OrderOffer::PENDING]);

        return Driver::where('uuid', 'driver-1')->first();
    }
}

if (!function_exists('covOrders_anQuery')) {
    function covOrders_anQuery(array $input, ?Driver $driver): array
    {
        $request = Request::create('/v1/orders', 'GET', $input);
        $store   = new Illuminate\Session\Store('covorders', new Illuminate\Session\ArraySessionHandler(10));
        $store->put('company', 'company-1');
        $request->setLaravelSession($store);
        $request->setRouteResolver(fn () => new class {
            public function getAction($key = null)
            {
                return OrderController::class . '@query';
            }

            public function getActionMethod()
            {
                return 'query';
            }

            public function uri()
            {
                return 'v1/orders';
            }

            public function getName()
            {
                return 'api.v1.orders.query';
            }

            public function parameters()
            {
                return [];
            }
        });
        $request->attributes->set('fleetops.person_token', $driver !== null);
        $request->attributes->set('fleetops.token_driver', $driver ?: false);
        app()->instance('request', $request);

        $result = (new OrderController())->query($request);

        return collect($result->collection ?? $result)->map(fn ($row) => data_get($row, 'resource.public_id') ?? data_get($row, 'public_id'))->sort()->values()->all();
    }
}

test('a driver\'s own token asking what is near them sees only the offers they could take', function () {
    $driver = covOrders_anWorld();

    expect(covOrders_anQuery(['nearby' => 'driver_one'], $driver))->toBe(['order_offer'])
        // Dispatch asking what is near the driver sees everything near them.
        ->and(covOrders_anQuery(['nearby' => 'driver_one'], null))->toBe(['order_offer', 'order_taken', 'order_waiting']);
});
