<?php

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrchestrationController;

function importMoney(mixed $value, ?string $currency): ?int
{
    $controller = (new ReflectionClass(OrchestrationController::class))->newInstanceWithoutConstructor();
    $method     = new ReflectionMethod($controller, 'importMoney');

    return $method->invoke($controller, $value, $currency);
}

test("a spreadsheet's amount is major units, kept in minor units", function () {
    expect(importMoney('30.00', 'USD'))->toBe(3000)
        ->and(importMoney('30', 'USD'))->toBe(3000)
        ->and(importMoney('30.5', null))->toBe(3050)
        ->and(importMoney('1500', 'JPY'))->toBe(1500)
        ->and(importMoney('25000', 'MNT'))->toBe(25000)
        ->and(importMoney('', 'USD'))->toBeNull()
        ->and(importMoney(null, 'USD'))->toBeNull();
});

test('an amount in a currency that is not known is kept in cents', function () {
    expect(importMoney('30.00', 'zzz'))->toBe(3000)
        ->and(importMoney('12.345', 'NOT-A-CODE'))->toBe(1235);
});

test('an import cell is a positive number, with thousands separators and spaces read through', function () {
    $number = fn ($value) => (new ReflectionMethod(OrchestrationController::class, 'importNumber'))->invoke(null, $value);

    expect($number('12'))->toBe(12)
        ->and($number('12.5'))->toBe(12.5)
        ->and($number('1,200'))->toBe(1200)
        ->and($number(' 3 400 '))->toBe(3400)
        ->and($number(7))->toBe(7)
        ->and($number('0'))->toBeNull()
        ->and($number('-4'))->toBeNull()
        ->and($number('heavy'))->toBeNull()
        ->and($number(''))->toBeNull()
        ->and($number(null))->toBeNull();
});
