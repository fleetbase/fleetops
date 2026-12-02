<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverAccountController;
use Fleetbase\FleetOps\Notifications\DriverAccountDeleted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->covPayConfig = ['auth.defaults.guard' => config('auth.defaults.guard'), 'permission' => config('permission')];
});

afterEach(function () {
    config($this->covPayConfig);
    covPay_events(false);
    app()->instance('request', Request::create('/'));
});

if (!class_exists('covPay_AccountNotifications')) {
    /** Records each notification by who it went to; one person's mail can be made to fail. */
    class covPay_AccountNotifications implements Illuminate\Contracts\Notifications\Dispatcher
    {
        public array $sent      = [];
        public ?string $failFor = null;

        public function send($notifiables, $notification)
        {
            foreach (Illuminate\Support\Arr::wrap($notifiables) as $notifiable) {
                if ($notifiable->uuid === $this->failFor) {
                    throw new RuntimeException('mail is down');
                }
                $this->sent[] = [$notifiable->uuid, $notification];
            }
        }

        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            $this->send($notifiables, $notification);
        }
    }
}

if (!function_exists('covPay_accountWorld')) {
    /** Ann drives only here; Bob also belongs to another organization; Olga owns it; Bea is an administrator, Cal is not. */
    function covPay_accountWorld(): Illuminate\Database\SQLiteConnection
    {
        $db = covPay_boot([
            'user_devices'           => ['public_id', 'user_uuid', 'token', 'platform'],
            'personal_access_tokens' => ['tokenable_type', 'tokenable_id', 'name', 'token', 'abilities', 'last_used_at', 'expires_at'],
        ]);
        $schema = $db->getSchemaBuilder();
        $schema->create('roles', function ($t) {
            $t->string('id')->nullable();
            foreach (['uuid', 'public_id', 'name', 'guard_name', 'company_uuid', 'service', 'description', '_key'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('permissions', function ($t) {
            $t->string('id')->nullable();
            foreach (['name', 'guard_name', 'service', 'description'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });
        foreach (['model_has_roles' => 'role_id', 'model_has_permissions' => 'permission_id'] as $table => $key) {
            $schema->create($table, function ($t) use ($key) {
                $t->string($key)->nullable();
                $t->string('model_type')->nullable();
                $t->string('model_uuid')->nullable();
            });
        }
        $schema->create('role_has_permissions', function ($t) {
            $t->string('permission_id')->nullable();
            $t->string('role_id')->nullable();
        });

        config()->set('permission.cache.expiration_time', 60);
        config()->set('permission.cache.key', 'covpay.permission.cache');
        config()->set('permission.cache.store', 'default');
        config()->set('permission.models.permission', Fleetbase\Models\Permission::class);
        config()->set('permission.models.role', Fleetbase\Models\Role::class);
        config()->set('permission.table_names', ['roles' => 'roles', 'permissions' => 'permissions', 'model_has_permissions' => 'model_has_permissions', 'model_has_roles' => 'model_has_roles', 'role_has_permissions' => 'role_has_permissions']);
        config()->set('permission.column_names', ['role_pivot_key' => null, 'permission_pivot_key' => null, 'model_morph_key' => 'model_uuid', 'team_foreign_key' => 'team_id']);
        config()->set('permission.teams', false);
        config()->set('permission.events_enabled', false);
        config()->set('auth.defaults.guard', 'web');
        $cacheManager = new Illuminate\Cache\CacheManager(app());
        app()->instance(Illuminate\Cache\CacheManager::class, $cacheManager);
        app()->instance(Spatie\Permission\PermissionRegistrar::class, new Spatie\Permission\PermissionRegistrar($cacheManager));

        $db->table('companies')->where('uuid', covPay_COMPANY)->update(['owner_uuid' => 'user-olga']);
        $db->table('companies')->insert(['uuid' => 'company-other', 'public_id' => 'company_other', 'name' => 'Other Co']);
        covPay_driver($db, 'ann');
        covPay_driver($db, 'bob', [], ['email' => 'bob@example.test', 'phone' => '+6590000000']);
        covPay_driver($db, 'olga');
        covPay_driver($db, 'root', [], ['type' => 'admin']);
        foreach (['olga' => 'Olga Owner', 'bea' => 'Bea Boss', 'cal' => 'Cal Clerk'] as $key => $name) {
            if ($key !== 'olga') {
                $db->table('users')->insert(['uuid' => 'user-' . $key, 'public_id' => 'user_' . $key, 'company_uuid' => covPay_COMPANY, 'name' => $name, 'type' => 'user']);
            }
        }
        $members = [];
        foreach (['ann', 'bob', 'olga', 'root', 'bea', 'cal'] as $key) {
            $members[] = ['uuid' => 'cu-' . $key, 'company_uuid' => covPay_COMPANY, 'user_uuid' => 'user-' . $key, 'status' => 'active'];
        }
        $members[] = ['uuid' => 'cu-bob-other', 'company_uuid' => 'company-other', 'user_uuid' => 'user-bob', 'status' => 'active'];
        $db->table('company_users')->insert($members);
        $db->table('roles')->insert(['id' => 'role-admin', 'uuid' => 'role-admin', 'name' => 'Administrator', 'guard_name' => 'sanctum', 'company_uuid' => covPay_COMPANY]);
        $db->table('model_has_roles')->insert(['role_id' => 'role-admin', 'model_type' => Fleetbase\Models\CompanyUser::class, 'model_uuid' => 'cu-bea']);
        $db->table('user_devices')->insert([
            ['uuid' => 'device-ann', 'user_uuid' => 'user-ann', 'token' => 'push-ann', 'platform' => 'ios'],
            ['uuid' => 'device-bob', 'user_uuid' => 'user-bob', 'token' => 'push-bob', 'platform' => 'android'],
        ]);
        foreach (['ann', 'bob'] as $key) {
            $db->table('personal_access_tokens')->insert(['tokenable_type' => Fleetbase\Models\User::class, 'tokenable_id' => 'user-' . $key, 'name' => 'navigator', 'token' => 'hash-' . $key]);
        }

        $notifications = new covPay_AccountNotifications();
        app()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, $notifications);
        app()->instance('covpay.account.notifications', $notifications);

        return $db;
    }
}

if (!function_exists('covPay_deleteAccount')) {
    function covPay_deleteAccount(?string $user, array $input = ['confirm' => 'DELETE'], bool $person = true)
    {
        session(['user' => $user]);
        $request = covPay_personRequest('/v1/drivers/me', 'DELETE', $input, $person);

        return (new DriverAccountController())->destroy($request);
    }
}

test('a driver deletes their account: profile, membership, user, devices and sessions go, and the administrators hear of it', function () {
    $db                                          = covPay_accountWorld();
    app('covpay.account.notifications')->failFor = 'user-olga';
    $log                                         = new class {
        public array $warnings = [];

        public function warning($message, array $context = []): void
        {
            $this->warnings[] = [$message, $context];
        }
    };
    $previous = app()->bound('log') ? app('log') : null;
    Log::swap($log);

    $response = covPay_deleteAccount('user-ann');

    expect($response->getStatusCode())->toBe(200)
        ->and(covPay_json($response))->toBe(['deleted' => true, 'driver' => 'driver_ann', 'user_deleted' => true])
        ->and($db->table('drivers')->where('uuid', 'driver-ann')->value('deleted_at'))->not->toBeNull()
        ->and($db->table('company_users')->whereNull('deleted_at')->where('user_uuid', 'user-ann')->count())->toBe(0)
        ->and($db->table('users')->where('uuid', 'user-ann')->value('deleted_at'))->not->toBeNull()
        ->and($db->table('user_devices')->whereNull('deleted_at')->pluck('uuid')->all())->toBe(['device-bob'])
        ->and($db->table('personal_access_tokens')->pluck('token')->all())->toBe(['hash-bob']);

    // The owner's mail failed; Bea the administrator was told, Cal the clerk was not.
    $sent = app('covpay.account.notifications')->sent;
    expect(array_column($sent, 0))->toBe(['user-bea'])
        ->and($sent[0][1])->toBeInstanceOf(DriverAccountDeleted::class)
        ->and($sent[0][1]->driverName)->toBe('Driver Ann')
        ->and($sent[0][1]->organizationName)->toBe('Cov Pay Co')
        ->and($sent[0][1]->userDeleted)->toBeTrue()
        ->and($log->warnings)->toBe([['Could not notify an administrator of a deleted driver account', ['error' => 'mail is down']]]);

    Log::clearResolvedInstance('log');
    if ($previous) {
        app()->instance('log', $previous);
    } else {
        app()->offsetUnset('log');
    }
});

test('a driver who belongs to another organization keeps their account and signs in there next', function () {
    $db = covPay_accountWorld();
    // Without the roles tables nobody can be shown to be an administrator: only the owner is told.
    $db->getSchemaBuilder()->drop('model_has_roles');
    $db->getSchemaBuilder()->drop('roles');

    $response = covPay_deleteAccount('user-bob');

    expect(covPay_json($response))->toBe(['deleted' => true, 'driver' => 'driver_bob', 'user_deleted' => false])
        ->and($db->table('users')->where('uuid', 'user-bob')->value('deleted_at'))->toBeNull()
        ->and($db->table('users')->where('uuid', 'user-bob')->value('company_uuid'))->toBe('company-other')
        ->and($db->table('company_users')->whereNull('deleted_at')->where('user_uuid', 'user-bob')->pluck('company_uuid')->all())->toBe(['company-other'])
        ->and($db->table('user_devices')->whereNull('deleted_at')->count())->toBe(2)
        ->and($db->table('personal_access_tokens')->pluck('token')->all())->toBe(['hash-ann'])
        ->and(array_column(app('covpay.account.notifications')->sent, 0))->toBe(['user-olga'])
        ->and(app('covpay.account.notifications')->sent[0][1]->driverEmail)->toBe('bob@example.test');

    // Already signed in elsewhere: the account's organization is left alone.
    $db = covPay_accountWorld();
    $db->table('users')->where('uuid', 'user-bob')->update(['company_uuid' => 'company-other']);
    $db->table('companies')->where('uuid', covPay_COMPANY)->update(['owner_uuid' => 'user-gone']);
    expect(covPay_json(covPay_deleteAccount('user-bob'))['user_deleted'])->toBeFalse()
        ->and($db->table('users')->where('uuid', 'user-bob')->value('company_uuid'))->toBe('company-other')
        ->and(array_column(app('covpay.account.notifications')->sent, 0))->toBe(['user-bea']);
});

test('only a driver\'s own token, with the confirmation, may delete an account that is not the owner\'s or an administrator\'s', function () {
    covPay_accountWorld();

    expect(covPay_deleteAccount('user-ann', ['confirm' => 'DELETE'], false)->getStatusCode())->toBe(403)
        ->and(covPay_deleteAccount('user-ann', ['confirm' => 'yes'])->getStatusCode())->toBe(422)
        ->and(covPay_deleteAccount('user-cal')->getStatusCode())->toBe(404)
        ->and(covPay_deleteAccount('user-root')->getStatusCode())->toBe(403)
        ->and(covPay_deleteAccount('user-olga')->getStatusCode())->toBe(409);

    session(['company' => 'company-missing']);
    expect(covPay_deleteAccount('user-ann')->getStatusCode())->toBe(404);
});

test('the administrators\' notice says who left, how to reach them and whether the account went too', function () {
    $gone = new DriverAccountDeleted('driver_ann', 'Ann', 'ann@example.test', '+6511111111', 'Cov Pay Co', true);
    $mail = $gone->toMail(null);
    expect($gone->via(null))->toBe(['mail', 'database'])
        ->and($mail->subject)->toBe('Ann deleted their driver account')
        ->and($mail->introLines[0])->toBe('Ann (ann@example.test, +6511111111) deleted their driver account in Cov Pay Co from the Navigator app.')
        ->and($mail->introLines)->toHaveCount(3)
        ->and($gone->toArray(null))->toBe([
            'event'        => 'driver.account_deleted',
            'driver_id'    => 'driver_ann',
            'driver_name'  => 'Ann',
            'user_deleted' => true,
            'message'      => 'Ann deleted their driver account from the Navigator app.',
        ]);

    $kept = new DriverAccountDeleted('driver_bob', null, null, null, 'Cov Pay Co', false);
    expect($kept->toMail(null)->subject)->toBe('driver_bob deleted their driver account')
        ->and($kept->toMail(null)->introLines[0])->toBe('driver_bob deleted their driver account in Cov Pay Co from the Navigator app.')
        ->and($kept->toMail(null)->introLines)->toHaveCount(2)
        ->and($kept->toArray(null)['message'])->toBe('driver_bob deleted their driver account from the Navigator app.');
});
