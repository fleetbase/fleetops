<?php

namespace Fleetbase\FleetOps\Models\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * A morph-many or morph-one relation that finds rows stored under any name of
 * the parent's type, not only the one it writes under.
 *
 * A Fleet-Ops type can be stored under several names: its class, and the
 * aliases in the morph map ("Fleetbase\Models\Driver", "fleet-ops:driver").
 * The platform's schedules are stored under the class, while a driver writes
 * under its first alias, so Laravel's single-name match found none of a
 * driver's schedules. Rows created through the relation keep the name it
 * writes under.
 */
trait MatchesEveryMorphName
{
    public function addConstraints()
    {
        if (static::$constraints) {
            $this->getRelationQuery()->whereIn($this->morphType, $this->morphNames());

            HasOneOrMany::addConstraints();
        }
    }

    public function addEagerConstraints(array $models)
    {
        HasOneOrMany::addEagerConstraints($models);

        $this->getRelationQuery()->whereIn($this->morphType, $this->morphNames());
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        return HasOneOrMany::getRelationExistenceQuery($query, $parentQuery, $columns)->whereIn(
            $query->qualifyColumn($this->getMorphType()),
            $this->morphNames()
        );
    }

    /**
     * Every name the parent's type is stored under: the one written, the class, and its aliases.
     *
     * @return array<int, string>
     */
    public function morphNames(): array
    {
        $class   = get_class($this->parent);
        $aliases = array_keys(array_filter(Relation::morphMap(), fn ($mapped) => $mapped === $class));

        return array_values(array_unique([$this->morphClass, $class, ...$aliases]));
    }
}
