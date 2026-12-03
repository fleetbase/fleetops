<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Flow\Activity;

afterEach(function () {
    covPay_events(false);
});

test('an activity that needs an inspection names its form, found in the company by public id or uuid', function () {
    $db = covPay_boot(['inspection_forms' => ['public_id', 'company_uuid', 'name']]);
    $db->table('inspection_forms')->insert([
        ['uuid' => 'form-1', 'public_id' => 'inspection_form_one', 'company_uuid' => covPay_COMPANY, 'name' => 'Proof of condition'],
        ['uuid' => 'form-x', 'public_id' => 'inspection_form_x', 'company_uuid' => 'other-co', 'name' => 'Theirs'],
    ]);

    $byPublicId = new Activity(['code' => 'dispatched', 'require_inspection' => 'true', 'inspection_form' => 'inspection_form_one']);
    expect($byPublicId->requiresInspection())->toBeTrue()
        ->and($byPublicId->inspectionFormId())->toBe('inspection_form_one')
        ->and($byPublicId->inspectionForm(covPay_COMPANY)->uuid)->toBe('form-1')
        ->and($byPublicId->withInspectionForm(covPay_COMPANY))->toBe($byPublicId)
        ->and($byPublicId->get('require_inspection'))->toBeTrue()
        ->and($byPublicId->get('inspection_form_name'))->toBe('Proof of condition');

    // By uuid, and without a company to look in.
    $byUuid = (new Activity(['require_inspection' => true, 'inspection_form' => 'form-x']))->withInspectionForm();
    expect($byUuid->get('inspection_form'))->toBe('inspection_form_x')
        ->and($byUuid->get('inspection_form_name'))->toBe('Theirs');

    // Another company's form, or one that is gone: still needs an inspection, with no form named.
    $missing = (new Activity(['require_inspection' => 1, 'inspection_form' => 'form-x']))->withInspectionForm(covPay_COMPANY);
    expect($missing->get('require_inspection'))->toBeTrue()
        ->and($missing->get('inspection_form'))->toBe('form-x')
        ->and($missing->get('inspection_form_name'))->toBeNull();

    // Needing none, or naming no form.
    $none = new Activity(['inspection_form' => 'inspection_form_one']);
    expect($none->requiresInspection())->toBeFalse()
        ->and($none->inspectionForm(covPay_COMPANY))->toBeNull()
        ->and($none->withInspectionForm(covPay_COMPANY))->toBe($none)
        ->and($none->get('inspection_form_name'))->toBeNull()
        ->and((new Activity(['require_inspection' => true, 'inspection_form' => '']))->inspectionFormId())->toBeNull()
        ->and((new Activity(['require_inspection' => true, 'inspection_form' => ['x']]))->inspectionForm())->toBeNull();
});
