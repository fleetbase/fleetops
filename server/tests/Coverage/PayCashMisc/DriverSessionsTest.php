<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Support\DriverSessions;
use Fleetbase\Models\User;

afterEach(function () {
    covPay_events(false);
});

test('revoking a driver\'s sessions deletes their tokens but the one kept, remembering why', function () {
    $db = covPay_boot();
    $db->getSchemaBuilder()->create('personal_access_tokens', function ($table) {
        $table->increments('id');
        $table->text('tokenable_type')->nullable();
        $table->text('tokenable_id')->nullable();
        $table->text('name')->nullable();
        $table->text('token')->nullable();
        $table->text('abilities')->nullable();
        $table->text('last_used_at')->nullable();
        $table->text('expires_at')->nullable();
        $table->timestamps();
    });
    covPay_driver($db, 'ann');
    covPay_driver($db, 'bob');
    $user = User::where('uuid', 'user-ann')->first();
    foreach ([['user-ann', 'hash-1'], ['user-ann', 'hash-2'], ['user-ann', 'hash-3'], ['user-bob', 'hash-4']] as [$owner, $hash]) {
        $db->table('personal_access_tokens')->insert(['tokenable_type' => $user->getMorphClass(), 'tokenable_id' => $owner, 'name' => 'app', 'token' => $hash]);
    }

    DriverSessions::revoke($user, DriverSessions::PASSWORD_CHANGED, 2);

    expect($db->table('personal_access_tokens')->orderBy('id')->pluck('token')->all())->toBe(['hash-2', 'hash-4'])
        ->and(app('cache')->get('token-revocation:hash-1'))->toBe('password_changed')
        ->and(app('cache')->get('token-revocation:hash-3'))->toBe('password_changed')
        ->and(app('cache')->get('token-revocation:hash-2'))->toBeNull();

    DriverSessions::revoke($user, DriverSessions::ACCOUNT_DEACTIVATED);
    expect($db->table('personal_access_tokens')->pluck('token')->all())->toBe(['hash-4']);
});
