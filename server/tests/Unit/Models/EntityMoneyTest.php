<?php

use Fleetbase\FleetOps\Models\Entity;

test("an item's money is kept in minor units, whatever form it arrives in", function () {
    $entity                 = new Entity();
    $entity->declared_value = '$30.00';
    $entity->price          = '1,250.50';
    $entity->sale_price     = 999;

    expect((int) $entity->getAttributes()['declared_value'])->toBe(3000)
        ->and((int) $entity->getAttributes()['price'])->toBe(125050)
        ->and((int) $entity->getAttributes()['sale_price'])->toBe(999);
});
