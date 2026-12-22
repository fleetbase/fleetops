<?php

namespace Fleetbase\FleetOps\Support;

/**
 * A carrier's price went up between the moment somebody saw it and the
 * moment the order was to be booked. Nothing was booked. `offer` is the
 * account with its one new rate, as the quotes give it, ready to be shown
 * and booked if the dispatcher agrees.
 */
class CarrierPriceChanged extends \RuntimeException
{
    public function __construct(string $carrier, public readonly int $seen, public readonly array $offer)
    {
        parent::__construct("{$carrier}’s price changed. Nothing was booked.");
    }
}
