<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\Models\Setting;
use Illuminate\Database\Eloquent\Model as EloquentModel;

if (!function_exists('covOrders_saveSettings')) {
    /** Settings saved through NavigatorSettings::save, without the core model's cache hooks (no cache() helper here). */
    function covOrders_saveSettings(string $company, array $settings): array
    {
        return Setting::withoutEvents(fn () => NavigatorSettings::save($company, $settings));
    }
}

beforeEach(function () {
    covOrders_db();
});

test('an organisation that never chose gets every default', function () {
    expect(NavigatorSettings::get('company-1'))->toBe(NavigatorSettings::normalize([]))
        ->and(NavigatorSettings::get('company-1')['failedDeliveryDecideMinutes'])->toBe(5)
        ->and(NavigatorSettings::get('company-1')['hoursOfServiceRules'])->toBe('eu');
});

test('normalize keeps known keys only, each in its own shape', function () {
    $normalized = NavigatorSettings::normalize([
        'allowDriverDispatch'         => 'true',
        'failedDeliveryDecideMinutes' => 500,
        'hoursOfServiceRules'         => 'us_fmcsa',
        'driverCreateOrderPickupFrom' => 'nowhere',
        'driverCreateOrderTypes'      => ['config_a', 'config_a', '', 7, str_repeat('x', 200), 'config_b'],
        'driverCreateOrderCodLimit'   => '-12.6',
        'unknown'                     => true,
    ]);

    expect($normalized['allowDriverDispatch'])->toBeTrue()
        ->and($normalized['failedDeliveryDecideMinutes'])->toBe(60)
        ->and($normalized['hoursOfServiceRules'])->toBe('us_fmcsa')
        ->and($normalized['driverCreateOrderPickupFrom'])->toBe('driver')
        ->and($normalized['driverCreateOrderTypes'])->toBe(['config_a', 'config_b'])
        ->and($normalized['driverCreateOrderCodLimit'])->toBe(0)
        ->and($normalized)->not->toHaveKey('unknown');

    expect(NavigatorSettings::normalize(['failedDeliveryDecideMinutes' => 0, 'driverCreateOrderCodLimit' => 'lots'])['failedDeliveryDecideMinutes'])->toBe(1)
        ->and(NavigatorSettings::normalize(['driverCreateOrderCodLimit' => 'lots'])['driverCreateOrderCodLimit'])->toBe(50000);
});

test('saved settings are stored normalized and read back', function () {
    $saved = covOrders_saveSettings('company-1', ['allowDriverDispatch' => true, 'hoursOfServiceRules' => 'off']);

    expect($saved['allowDriverDispatch'])->toBeTrue()
        ->and(Setting::where('key', NavigatorSettings::PREFIX . 'company-1')->exists())->toBeTrue()
        ->and(NavigatorSettings::get('company-1')['allowDriverDispatch'])->toBeTrue()
        ->and(NavigatorSettings::allowsDriverDispatch('company-1'))->toBeTrue()
        ->and(NavigatorSettings::hoursRules('company-1'))->toBeNull();
});

test('the driver app reads the settings in its own words', function () {
    covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'config_one', 'company_uuid' => 'company-1', 'name' => 'Parcel', 'key' => 'parcel', 'namespace' => 'fleet-ops:parcel']);
    covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Co', 'currency' => 'gbp']);
    covOrders_insert('schedule_items', ['uuid' => 'item-1', 'company_uuid' => 'company-1']);
    Setting::withoutEvents(fn () => Setting::configure('company.company-1.routing', ['unit' => 'Miles']));
    covOrders_saveSettings('company-1', [
        'driverCreateOrderTypes'    => ['config_one', 'config_missing'],
        'hoursOfServiceRules'       => 'off',
        'driverCreateOrderCodLimit' => 2500,
    ]);

    $app = NavigatorSettings::forDriverApp('company-1');

    expect($app['failed_delivery'])->toBe(['dispatch_decides' => false, 'decide_minutes' => 5, 'call_first' => false, 'allow_neighbour' => true, 'allow_safe_place' => true])
        ->and($app['distance_unit'])->toBe('mi')
        ->and($app['driver_shifts'])->toBeTrue()
        ->and($app['hours_rules'])->toBeNull()
        ->and($app['show_driver_pay'])->toBeBool()
        ->and($app['driver_create_orders']['order_types'])->toBe([['id' => 'config_one', 'key' => 'parcel', 'namespace' => 'fleet-ops:parcel', 'name' => 'Parcel']])
        ->and($app['driver_create_orders']['cod_limit'])->toBe(2500)
        ->and($app['driver_create_orders']['currency'])->toBe('GBP');
});

test('order types that cannot be read leave the list empty, and the currency falls back to USD', function () {
    covOrders_saveSettings('company-1', ['driverCreateOrderTypes' => ['config_one'], 'driverCreateOrderAllowCod' => false]);
    EloquentModel::resolveConnection()->getSchemaBuilder()->drop('order_configs');
    EloquentModel::resolveConnection()->getSchemaBuilder()->drop('companies');

    $create = NavigatorSettings::driverCreateOrdersFor('company-1');

    expect($create['order_types'])->toBe([])
        ->and($create['cod_limit'])->toBeNull()
        ->and($create['currency'])->toBe('USD')
        ->and(NavigatorSettings::currency('company-1'))->toBe('USD');
});

test('each switch reads its own setting, and its default without a company', function () {
    covOrders_saveSettings('company-1', [
        'driverOrderWaypointsNeedApproval' => false,
        'allowDriverCreateOrders'          => true,
        'allowDriverOptimise'              => false,
        'allowDriverReorder'               => false,
        'driverRouteChangesNeedApproval'   => true,
        'allowDriverAddStops'              => false,
        'allowDriverAddOrderWaypoints'     => true,
        'driverBreaks'                     => false,
        'allowDriverCloseIssues'           => true,
        'allowDriverReopenIssues'          => false,
        'autoSendTrackingLink'             => true,
    ]);

    expect(NavigatorSettings::driverOrderWaypointsNeedApproval('company-1'))->toBeFalse()
        ->and(NavigatorSettings::allowsDriverCreateOrders('company-1'))->toBeTrue()
        ->and(NavigatorSettings::allowsDriverOptimise('company-1'))->toBeFalse()
        ->and(NavigatorSettings::allowsDriverReorder('company-1'))->toBeFalse()
        ->and(NavigatorSettings::driverRouteChangesNeedApproval('company-1'))->toBeTrue()
        ->and(NavigatorSettings::allowsDriverAddStops('company-1'))->toBeFalse()
        ->and(NavigatorSettings::allowsDriverAddOrderWaypoints('company-1'))->toBeTrue()
        ->and(NavigatorSettings::allowsDriverBreaks('company-1'))->toBeFalse()
        ->and(NavigatorSettings::allowsDriverCloseIssues('company-1'))->toBeTrue()
        ->and(NavigatorSettings::allowsDriverReopenIssues('company-1'))->toBeFalse()
        ->and(NavigatorSettings::autoSendsTrackingLink('company-1'))->toBeTrue()
        ->and(NavigatorSettings::hoursRules('company-1'))->toBe('eu')
        ->and(NavigatorSettings::plansShifts('company-1'))->toBeFalse()
        ->and(NavigatorSettings::distanceUnit('company-1'))->toBe('km');

    expect(NavigatorSettings::allowsDriverReopenIssues(null))->toBeTrue()
        ->and(NavigatorSettings::allowsDriverDispatch(null))->toBeFalse()
        ->and(NavigatorSettings::hoursRules(null))->toBeNull();
});

test('a settings table that cannot be read falls back to the defaults', function () {
    $schema = EloquentModel::resolveConnection()->getSchemaBuilder();
    $schema->drop('settings');
    $schema->drop('schedule_items');

    expect(NavigatorSettings::allowsDriverReopenIssues('company-1'))->toBeTrue()
        ->and(NavigatorSettings::allowsDriverDispatch('company-1'))->toBeFalse()
        ->and(NavigatorSettings::hoursRules('company-1'))->toBe('eu')
        ->and(NavigatorSettings::plansShifts('company-1'))->toBeFalse()
        ->and(NavigatorSettings::distanceUnit('company-1'))->toBe('km');
});
