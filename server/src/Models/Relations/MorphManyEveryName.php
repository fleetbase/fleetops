<?php

namespace Fleetbase\FleetOps\Models\Relations;

use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A morph-many that matches every name the parent's type is stored under.
 */
class MorphManyEveryName extends MorphMany
{
    use MatchesEveryMorphName;
}
