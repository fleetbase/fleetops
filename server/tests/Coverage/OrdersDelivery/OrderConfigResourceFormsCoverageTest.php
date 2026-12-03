<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Resources\v1\OrderConfig as OrderConfigResource;
use Fleetbase\FleetOps\Models\OrderConfig;

test('a flow\'s steps name the inspection form they need by its public id and current name', function () {
    covOrders_db();
    covOrders_insert('inspection_forms', ['uuid' => 'form-1', 'public_id' => 'form_pretrip', 'company_uuid' => 'company-1', 'name' => 'Pre-trip (renamed)']);
    covOrders_insert('inspection_forms', ['uuid' => 'form-2', 'public_id' => 'form_drop', 'company_uuid' => 'company-1', 'name' => 'Drop check']);
    covOrders_insert('inspection_forms', ['uuid' => 'form-theirs', 'public_id' => 'form_theirs', 'company_uuid' => 'company-2', 'name' => 'Theirs']);

    $config = new OrderConfig(['company_uuid' => 'company-1', 'flow' => [
        'by_public_id' => ['code' => 'by_public_id', 'status' => 'Pre-trip', 'require_inspection' => true, 'inspection_form' => 'form_pretrip', 'inspection_form_name' => 'Pre-trip'],
        'by_uuid'      => ['code' => 'by_uuid', 'require_inspection' => 'true', 'inspection_form' => 'form-2'],
        'deleted'      => ['code' => 'deleted', 'require_inspection' => true, 'inspection_form' => 'form_gone', 'inspection_form_name' => 'Old form'],
        'theirs'       => ['code' => 'theirs', 'require_inspection' => true, 'inspection_form' => 'form_theirs'],
        'off'          => ['code' => 'off', 'require_inspection' => false, 'inspection_form' => 'form_pretrip'],
    ]]);
    $config->setAttribute('company_uuid', 'company-1');

    $flow = collect(covOrders_call(new OrderConfigResource($config), 'projectFlow'))->keyBy('code');
    expect($flow['by_public_id']['inspection_form'])->toBe('form_pretrip')
        ->and($flow['by_public_id']['inspection_form_name'])->toBe('Pre-trip (renamed)')
        ->and($flow['by_uuid']['inspection_form'])->toBe('form_drop')
        ->and($flow['by_uuid']['inspection_form_name'])->toBe('Drop check')
        // A form that went away keeps what the step stored.
        ->and($flow['deleted']['inspection_form'])->toBe('form_gone')
        ->and($flow['deleted']['inspection_form_name'])->toBe('Old form')
        // Another organisation's form is never read.
        ->and($flow['theirs']['inspection_form'])->toBe('form_theirs')
        ->and($flow['theirs']['inspection_form_name'])->toBeNull()
        ->and($flow['off']['inspection_form'])->toBeNull()
        ->and($flow['off']['inspection_form_name'])->toBeNull();
});
