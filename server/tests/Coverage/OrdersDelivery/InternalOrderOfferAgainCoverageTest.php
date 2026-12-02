<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderController;
use Fleetbase\FleetOps\Models\Order;

/** The console's order controller, with the re-offer itself answered by the test. */
if (!class_exists('covOrders_OAController', false)) {
    class covOrders_OAController extends OrderController
    {
        public array $reoffered      = [];
        public int|Throwable $answer = 2;

        protected function reofferOrder(Order $order): int
        {
            $this->reoffered[] = $order->uuid;
            if ($this->answer instanceof Throwable) {
                throw $this->answer;
            }

            return $this->answer;
        }
    }
}

if (!function_exists('covOrders_oaWorld')) {
    /** A dispatcher who may dispatch orders, a clerk who may not, and adhoc orders in every state. */
    function covOrders_oaWorld(): void
    {
        $connection = covOrders_db([
            'drivers'               => ['break_started_at'],
            'orders'                => ['adhoc', 'adhoc_strategy'],
            'permissions'           => ['name', 'guard_name', 'service'],
            'roles'                 => ['name', 'guard_name', 'service'],
            'model_has_permissions' => ['permission_id', 'model_type', 'model_uuid'],
            'model_has_roles'       => ['role_id', 'model_type', 'model_uuid'],
            'role_has_permissions'  => ['permission_id', 'role_id'],
            'categories'            => ['for', 'owner_uuid', 'owner_type', 'order', 'name'],
            'order_offers'          => ['order_uuid', 'driver_uuid', 'status', 'expires_at', 'responded_at'],
        ]);
        config()->set('auth.defaults.guard', 'sanctum');
        // Nobody is online near anything here: the distance functions find no one.
        foreach (['st_distance_sphere', 'ST_X', 'ST_Y'] as $function) {
            $connection->getPdo()->sqliteCreateFunction($function, fn (...$arguments) => null);
        }
        config()->set('permission.cache.expiration_time', 60);
        config()->set('permission.cache.key', 'covorders.permission.cache');
        config()->set('permission.cache.store', 'array');
        config()->set('cache.stores.array', ['driver' => 'array']);
        config()->set('permission.models.permission', Fleetbase\Models\Permission::class);
        config()->set('permission.models.role', Fleetbase\Models\Role::class);
        config()->set('permission.table_names', ['roles' => 'roles', 'permissions' => 'permissions', 'model_has_permissions' => 'model_has_permissions', 'model_has_roles' => 'model_has_roles', 'role_has_permissions' => 'role_has_permissions']);
        config()->set('permission.column_names', ['role_pivot_key' => null, 'permission_pivot_key' => null, 'model_morph_key' => 'model_uuid', 'team_foreign_key' => 'team_id']);
        config()->set('permission.teams', false);
        config()->set('permission.events_enabled', false);
        // Spatie keeps its permissions in a cache; this one is plain memory.
        $caches = new class(app()) extends Illuminate\Cache\CacheManager {
            private ?Illuminate\Cache\Repository $memory = null;

            public function store($name = null)
            {
                return $this->memory ??= new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore());
            }
        };
        app()->instance(Illuminate\Cache\CacheManager::class, $caches);
        app()->instance(Spatie\Permission\PermissionRegistrar::class, new Spatie\Permission\PermissionRegistrar($caches));

        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers']);
        foreach (['dispatcher' => 'Dee Dispatch', 'clerk' => 'Cal Clerk'] as $id => $name) {
            covOrders_insert('users', ['uuid' => 'user-' . $id, 'public_id' => 'user_' . $id, 'company_uuid' => 'company-1', 'name' => $name, 'type' => 'user']);
            covOrders_insert('company_users', ['uuid' => 'cu-' . $id, 'company_uuid' => 'company-1', 'user_uuid' => 'user-' . $id, 'status' => 'active']);
        }
        covOrders_insert('permissions', ['name' => 'fleet-ops dispatch order', 'guard_name' => 'sanctum', 'service' => 'fleet-ops']);
        $permission = Illuminate\Database\Eloquent\Model::resolveConnection()->table('permissions')->value('id');
        covOrders_insert('model_has_permissions', ['permission_id' => $permission, 'model_type' => Fleetbase\Models\CompanyUser::class, 'model_uuid' => 'cu-dispatcher']);

        $order = fn (string $id, array $more) => covOrders_insert('orders', array_merge(['uuid' => 'order-' . $id, 'public_id' => 'order_' . $id, 'company_uuid' => 'company-1', 'adhoc' => 1, 'dispatched' => 1, 'status' => 'dispatched'], $more));
        $order('open', ['adhoc_strategy' => 'broadcast']);
        $order('fixed', ['adhoc' => 0]);
        $order('taken', ['driver_assigned_uuid' => 'driver-1']);
        $order('undispatched', ['dispatched' => 0]);
        $order('ended', ['status' => 'canceled']);
        $order('theirs', ['company_uuid' => 'company-2']);
        session(['user' => 'user-dispatcher']);
    }
}

beforeEach(function () {
    $this->covOrdersConfig = ['auth.defaults.guard' => config('auth.defaults.guard'), 'permission' => config('permission'), 'cache.stores' => config('cache.stores')];
});

afterEach(function () {
    config($this->covOrdersConfig);
});

if (!function_exists('covOrders_oaAsk')) {
    function covOrders_oaAsk(covOrders_OAController $controller, string $id): array
    {
        $response = $controller->offerAgain($id);

        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

test('only a dispatcher offers an order again, and only an adhoc order nobody has, that was dispatched and has not ended', function () {
    covOrders_oaWorld();
    $controller = new covOrders_OAController();

    session(['user' => 'user-clerk']);
    expect(covOrders_oaAsk($controller, 'order_open')[0])->toBe(403);

    session(['user' => 'user-dispatcher']);
    expect(covOrders_oaAsk($controller, 'order_missing')[0])->toBe(404)
        ->and(covOrders_oaAsk($controller, 'order_theirs')[0])->toBe(404)
        ->and(json_encode(covOrders_oaAsk($controller, 'order_fixed')))->toContain('Only an order offered to nearby drivers can be offered again.')
        ->and(json_encode(covOrders_oaAsk($controller, 'order_taken')))->toContain('This order already has a driver.')
        ->and(json_encode(covOrders_oaAsk($controller, 'order_undispatched')))->toContain('Dispatch the order first to offer it to drivers.')
        ->and(json_encode(covOrders_oaAsk($controller, 'order_ended')))->toContain('This order has already started or ended.')
        ->and($controller->reoffered)->toBe([]);
});

test('the order is offered again: to how many drivers, by which strategy, or why it could not be', function () {
    covOrders_oaWorld();
    $controller = new covOrders_OAController();

    expect(covOrders_oaAsk($controller, 'order_open'))->toBe([200, ['status' => 'ok', 'offered' => 2, 'strategy' => 'broadcast', 'message' => 'Order offered to 2 drivers.']]);

    $controller->answer = 1;
    expect(covOrders_oaAsk($controller, 'order-open')[1]['message'])->toBe('Order offered to 1 driver.');

    $controller->answer = 0;
    expect(covOrders_oaAsk($controller, 'order_open')[1]['message'])->toBe('No available driver is online within range of the pickup.');

    $controller->answer = new RuntimeException('Offers are down.');
    [$status, $body]    = covOrders_oaAsk($controller, 'order_open');
    expect($status)->toBe(500)
        ->and(json_encode($body))->toContain('Unable to offer the order again.')
        ->and($controller->reoffered)->toBe(['order-open', 'order-open', 'order-open', 'order-open']);
});

test('the re-offer itself is the adhoc dispatcher\'s, which offers it to nobody when nobody is near', function () {
    covOrders_oaWorld();

    expect(covOrders_call(new OrderController(), 'reofferOrder', Order::where('uuid', 'order-open')->first()))->toBe(0);
});
