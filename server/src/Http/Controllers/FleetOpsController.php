<?php

namespace Fleetbase\FleetOps\Http\Controllers;

use Fleetbase\FleetOps\Traits\AuthorizesMethods;
use Fleetbase\Http\Controllers\FleetbaseController;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Collection;

class FleetOpsController extends FleetbaseController
{
    use AuthorizesMethods;

    /**
     * The package namespace used to resolve from.
     */
    public string $namespace = '\\Fleetbase\\FleetOps';

    /**
     * Explicit permissions for custom actions, keyed by controller method, e.g.
     * `['bulkDispatch' => 'dispatch order']`. Those methods also carry
     * `#[SkipAuthorizationCheck]` so AuthorizationGuard does not demand the
     * permission it would otherwise infer from the HTTP verb.
     *
     * @var array<string, string|string[]>
     */
    protected array $methodPermissions = [];

    public function __construct(?Model $model = null, ?string $resource = null)
    {
        parent::__construct($model, $resource);

        $this->authorizeMethods($this->methodPermissions);
    }

    /**
     * Lists records, and lets the controller read what their rows show for all of them at once.
     */
    public function queryRecord(Request $request)
    {
        $response = parent::queryRecord($request);

        if ($response instanceof ResourceCollection) {
            $this->preloadList($response->collection->map->resource);
        }

        return $response;
    }

    /**
     * Load what the rows of a list show (see Support\ListPreload).
     */
    protected function preloadList(Collection $records): void
    {
    }
}
