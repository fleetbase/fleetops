<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\FleetOps\Support\Geocoding;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\PlaceSearch;
use Fleetbase\FleetOps\Support\Routing\MatrixProvider;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /v1/navigator/places/search?query=&near=lat,lng — places a driver may add to their
 * route as a stop of their own (fuel, a break, the depot, another place).
 *
 * The organisation's places search (`GET places/search`) is closed to drivers, because the
 * organisation's places include its customers' addresses and names. This one answers only
 * a name, an address and a point, and from the organisation's own places only those that
 * are nobody's home or delivery address:
 *
 *   - not owned by a customer (a contact); owned by nobody, a vendor, a fleet or a store,
 *     or by the driver asking (stops they added before);
 *   - not used as any order's pickup, drop-off, return or waypoint.
 *
 * Then, when a geocoder is ready (the provider chosen in the console's system admin, or
 * Google Maps with an API key in the services settings), that geocoder for the text, biased
 * to `near` where the provider can (PlaceSearch::geocode). Those results are not saved: they carry no id, and adding one
 * as a stop sends its latitude, longitude, name and address.
 *
 * Without a query, the organisation's places nearest to `near`.
 */
class NavigatorPlaceController extends Controller
{
    public const LIMIT = 10;

    public function search(Request $request)
    {
        $companyUuid = session('company');
        if (!$companyUuid) {
            return response()->apiError('No organisation.', 401);
        }

        $query = trim((string) $request->input('query', ''));
        $query = mb_substr($query, 0, 120);
        $near  = static::nearFrom($request);
        $limit = max(1, min(20, (int) $request->input('limit', static::LIMIT)));

        if ($query === '' && !$near) {
            return response()->json(['data' => [], 'geocoder' => static::geocoderName()]);
        }

        $saved = $this->savedPlaces($companyUuid, $query, $near, $limit);

        $geocoded = collect();
        if ($query !== '' && mb_strlen($query) >= 3 && Geocoding::canGeocode('forward')) {
            $geocoded = PlaceSearch::geocode($query, $near?->getLat(), $near?->getLng())->take($limit);
        }

        $rows = [];
        $seen = [];
        foreach ([[$saved, 'saved'], [$geocoded, 'geocoded']] as [$places, $source]) {
            foreach ($places as $place) {
                $row = static::row($place, $source, $near);
                if (!$row) {
                    continue;
                }
                $key = round($row['latitude'], 4) . ',' . round($row['longitude'], 4);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $rows[]     = $row;
            }
        }

        return response()->json(['data' => array_slice($rows, 0, $limit * 2), 'geocoder' => static::geocoderName()]);
    }

    /**
     * GET /v1/navigator/places/reverse?latitude=&longitude= (or near=lat,lng) — the addresses
     * at a point a driver dropped a pin on, nearest first: the geocoder's answers (not saved,
     * no id), each with its distance from the pin. `geocoder` is null when the organisation
     * has no geocoder, and the app then uses the point as it is.
     */
    public function reverse(Request $request)
    {
        if (!session('company')) {
            return response()->apiError('No organisation.', 401);
        }
        $point = static::nearFrom($request);
        if (!$point) {
            return response()->apiError('A latitude and longitude are needed.', 422);
        }
        $limit = max(1, min(10, (int) $request->input('limit', 6)));

        $places = collect();
        if (Geocoding::canGeocode('reverse')) {
            try {
                $places = PlaceSearch::geocode(null, $point->getLat(), $point->getLng());
                // PlaceSearch::geocode() catches its own failures and answers an empty list.
                // @codeCoverageIgnoreStart
            } catch (\Throwable) {
                return response()->apiError('The address lookup failed.', 502);
            }
            // @codeCoverageIgnoreEnd
        }

        $rows = [];
        $seen = [];
        foreach ($places as $place) {
            $row = static::row($place, 'geocoded', $point);
            if (!$row) {
                continue;
            }
            $key = mb_strtolower((string) ($row['address'] ?? $row['name']));
            // A plus code ("7VR2+4Q SINGAPORE") is no address a driver could recognise.
            if ($key === '' || isset($seen[$key]) || preg_match('/^[23456789cfghjmpqrvwx]{4,8}\+[23456789cfghjmpqrvwx]{2,3}\b/', $key)) {
                continue;
            }
            $seen[$key] = true;
            $rows[]     = $row;
        }
        usort($rows, fn ($a, $b) => ($a['distance_m'] ?? PHP_INT_MAX) <=> ($b['distance_m'] ?? PHP_INT_MAX));

        return response()->json(['data' => array_slice($rows, 0, $limit), 'geocoder' => static::geocoderName()]);
    }

    protected function savedPlaces(string $companyUuid, string $query, ?Point $near, int $limit)
    {
        $driverUuid = DriverToken::isPersonToken() ? DriverToken::driver()?->uuid : null;

        $builder = Place::where('places.company_uuid', $companyUuid)
            ->whereNull('places.deleted_at')
            ->where(function (Builder $q) use ($driverUuid) {
                $q->whereNull('places.owner_uuid')
                    ->orWhere(fn (Builder $q) => $q->where('places.owner_type', 'not like', '%Contact%')->where('places.owner_type', 'not like', '%Driver%'));
                if ($driverUuid) {
                    $q->orWhere(fn (Builder $q) => $q->where('places.owner_uuid', $driverUuid)->where('places.owner_type', 'like', '%Driver%'));
                }
            })
            // Nobody's delivery address: not a point of any order.
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('payloads')->whereNull('payloads.deleted_at')
                ->where(fn ($q) => $q->whereColumn('payloads.pickup_uuid', 'places.uuid')->orWhereColumn('payloads.dropoff_uuid', 'places.uuid')->orWhereColumn('payloads.return_uuid', 'places.uuid')))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('waypoints')->whereNull('waypoints.deleted_at')->whereColumn('waypoints.place_uuid', 'places.uuid'));

        return PlaceSearch::search($builder, $query !== '' ? $query : null, [
            'limit'     => $limit,
            'geo'       => false,
            'latitude'  => $near?->getLat() ?: false,
            'longitude' => $near?->getLng() ?: false,
        ]);
    }

    /** Only what a driver needs to pick it: a name, an address, a point. */
    protected static function row($place, string $source, ?Point $near): ?array
    {
        // PlaceSearch answers places only; kept for anything else a caller might pass.
        // @codeCoverageIgnoreStart
        if (!$place instanceof Place) {
            return null;
        }
        // @codeCoverageIgnoreEnd
        $point = ManifestSequencer::pointOf($place);
        if (!$point) {
            return null;
        }
        $name    = trim((string) $place->name) ?: null;
        $address = trim((string) ($place->address ?? $place->street1)) ?: null;
        // A place's address starts with its name ("DEPOT - 9 DEPOT WAY"): the name is shown on its own.
        if ($name && $address && str_starts_with($address, $name . ' - ')) {
            $address = trim(substr($address, strlen($name) + 3)) ?: null;
        }

        return [
            'id'         => $source === 'saved' ? $place->public_id : null,
            'name'       => $name,
            'address'    => $address,
            'latitude'   => (float) $point->getLat(),
            'longitude'  => (float) $point->getLng(),
            'distance_m' => $near ? (int) round(MatrixProvider::metres($near, $point)) : null,
            'source'     => $source,
        ];
    }

    /** `near=lat,lng`, or `latitude` and `longitude`. */
    protected static function nearFrom(Request $request): ?Point
    {
        $lat  = $request->input('latitude');
        $lng  = $request->input('longitude');
        $near = $request->input('near');
        if (is_string($near) && str_contains($near, ',')) {
            [$lat, $lng] = array_map('trim', explode(',', $near, 2));
        }
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }
        $point = new Point((float) $lat, (float) $lng);

        return ManifestSequencer::validPoint($point) ? $point : null;
    }

    /** Which geocoder answers text (`google`, `photon`, ...), or null when only saved places are searched. */
    protected static function geocoderName(): ?string
    {
        return Geocoding::providerName();
    }
}
