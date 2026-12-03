<?php

namespace Fleetbase\FleetOps\Models\Relations;

use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * A morph-one that matches every name the parent's type is stored under.
 */
class MorphOneEveryName extends MorphOne
{
    use MatchesEveryMorphName;
}
