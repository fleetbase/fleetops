<?php

/*
 * FleetOpsController::queryRecord(): a list hands its records to preloadList() before it
 * is returned, so a controller can load what the rows show for all of them at once; a
 * single record is not a list.
 */

require_once __DIR__ . '/CovSampleDataHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\FleetController;
use Fleetbase\FleetOps\Models\Fleet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Collection;

if (!class_exists('covSampleData_ListingController')) {
    /** The fleets controller, keeping what it was asked to preload. */
    class covSampleData_ListingController extends FleetController
    {
        public ?array $preloaded = null;

        protected function preloadList(Collection $records): void
        {
            $this->preloaded = $records->map(fn ($record) => $record->uuid)->all();
        }
    }

    /** A model query that answers with the given records. */
    class covSampleData_ListedQuery
    {
        public array $requests = [];

        public function __construct(public array $records)
        {
        }

        public function queryFromRequest(Request $request, $callback = null)
        {
            $this->requests[] = $request->query();

            return collect($this->records);
        }
    }
}

if (!function_exists('covSampleData_fleets')) {
    function covSampleData_fleets(): array
    {
        return array_map(function ($uuid) {
            $fleet = new Fleet();
            $fleet->setRawAttributes(['uuid' => $uuid, 'public_id' => 'fleet_' . $uuid, 'name' => ucfirst($uuid)], true);

            return $fleet;
        }, ['north', 'south']);
    }
}

beforeEach(function () {
    covSampleData_Db::boot();
});

afterEach(function () {
    covManifests_Db::reset();
});

test('a list is returned as a collection after its records are preloaded', function () {
    $controller        = new covSampleData_ListingController();
    $controller->model = new covSampleData_ListedQuery(covSampleData_fleets());

    $response = $controller->queryRecord(Request::create('/int/v1/fleets', 'GET', ['limit' => 2]));

    expect($response)->toBeInstanceOf(ResourceCollection::class)
        ->and($response->collection->map->resource->pluck('uuid')->all())->toBe(['north', 'south'])
        ->and($controller->preloaded)->toBe(['north', 'south'])
        ->and($controller->model->requests)->toEqual([['limit' => 2]]);
});

test('a controller that preloads nothing lists its records as they are', function () {
    $controller        = new FleetController();
    $controller->model = new covSampleData_ListedQuery(covSampleData_fleets());

    $response = $controller->queryRecord(Request::create('/int/v1/fleets'));

    expect($response)->toBeInstanceOf(ResourceCollection::class)
        ->and($response->collection)->toHaveCount(2);
});

test('a single record is not preloaded', function () {
    $controller        = new covSampleData_ListingController();
    $controller->model = new covSampleData_ListedQuery(covSampleData_fleets());

    $response = $controller->queryRecord(Request::create('/int/v1/fleets', 'GET', ['single' => 1]));

    expect($response)->toBeInstanceOf(JsonResource::class)
        ->and($response)->not->toBeInstanceOf(ResourceCollection::class)
        ->and($response->resource->uuid)->toBe('north')
        ->and($controller->preloaded)->toBeNull();
});
