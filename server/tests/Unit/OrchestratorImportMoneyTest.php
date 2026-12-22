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
