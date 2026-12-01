<?php

namespace Fleetbase\FleetOps\Exceptions;

/**
 * The live tracking link could not go out on the channel asked for; the message says why
 * in words a driver can act on, and the code is the HTTP status to answer with.
 */
class TrackingLinkRefusal extends \RuntimeException
{
    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        return $this->getCode() ?: 422;
    }
}
