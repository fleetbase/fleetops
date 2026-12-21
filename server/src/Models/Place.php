<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Casts\PolymorphicType;
use Fleetbase\FleetOps\Casts\Point;
use Fleetbase\FleetOps\Support\Geocoding;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\LaravelMysqlSpatial\Eloquent\SpatialTrait;
use Fleetbase\LaravelMysqlSpatial\Types\Point as SpatialPoint;
use Fleetbase\Models\File;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasApiModelCache;
use Fleetbase\Traits\HasCustomFields;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\Searchable;
use Fleetbase\Traits\SendsWebhooks;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Place extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use HasApiModelCache;
    use Searchable;
    use SendsWebhooks;
    use TracksApiCredential;
    use SpatialTrait;
    use HasMetaAttributes;
    use HasCustomFields;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'places';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'place';

    /**
     * The attributes that can be queried.
     *
     * @var array
     */
    protected $searchableColumns = ['name', 'street1', 'street2', 'country', 'province', 'district', 'city', 'postal_code', 'phone'];

    /**
     * The attributes that are spatial columns.
     *
     * @var array
     */
    protected $spatialFields = ['location'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        '_key',
        '_import_id',
        'company_uuid',
        'owner_uuid',
        'owner_type',
        'avatar_url',
        'name',
        'type',
        'street1',
        'street2',
        'city',
        'province',
        'postal_code',
        'neighborhood',
        'district',
        'building',
        'security_access_code',
        'country',
        'location',
        'meta',
        'phone',
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array
     */
    protected $appends = ['country_name', 'address', 'address_html'];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = [
        'id',
        '_key',
        'connect_company_uuid',
        'owner_uuid',
        'owner_type',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'meta'          => Json::class,
        'location'      => Point::class,
        'owner_type'    => PolymorphicType::class,
    ];

    /**
     * Attributes that is filterable on this model.
     *
     * @var array
     */
    protected $filterParams = ['vendor', 'contact', 'vendor_uuid', 'vendor_name', 'avatar_value', 'eta'];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\MorphTo
     */
    public function owner()
    {
        return $this->morphTo(__FILE__, 'owner_type', 'owner_uuid');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function company()
    {
        return $this->belongsTo(\Fleetbase\Models\Company::class);
    }

    /**
     * Get the country data for the model instance.
     */
    public function getCountryDataAttribute(): array
    {
        return $this->fromCache(
            'country_data',
            function () {
                if (empty($this->country)) {
                    return [];
                }

                return Utils::getCountryData($this->country);
            }
        );
    }

    /**
     * Returns the full country name.
     */
    public function getCountryNameAttribute(): ?string
    {
        return data_get($this, 'country_data.name.common');
    }

    /**
     * Get avatar url.
     *
     * @return string|null
     */
    public function getAvatarUrlAttribute($value)
    {
        if (!$value) {
            return static::getAvatar();
        }

        if (Str::isUuid($value)) {
            return static::getAvatar($value);
        }

        // legacy rows hold an absolute URL; re-sign it if it points into the private media bucket
        return Utils::signStoredFileUrl($value);
    }

    /**
     * Get an avatar url by key.
     *
     * @param string $key
     */
    public static function getAvatar($key = 'basic-building'): ?string
    {
        if (Str::isUuid($key)) {
            $file = File::where('uuid', $key)->first();
            if ($file) {
                return $file->url;
            }

            return null;
        }

        // Custom avatars are keyed "Custom: {file name}" and the built-in options win
        // every other key, so only a custom key needs the files query (which ran once
        // per serialized row, audit C-7).
        if (!is_string($key) || !Str::startsWith($key, 'Custom: ')) {
            return static::getAvatarOptions(includeCustom: false)->get($key);
        }

        return static::getAvatarOptions()->get($key);
    }

    /**
     * Get all avatar options for a vehicle.
     *
     * @return \Illuminate\Support\Collection
     */
    public static function getAvatarOptions(bool $includeCustom = true)
    {
        $options = [
            'basic-building.png',
        ];

        // Get custom avatars
        $customAvatars = collect(($includeCustom ? File::where('type', 'place-avatar')->get() : collect())->mapWithKeys(
            function ($file) {
                $key = str_replace(['.svg', '.png'], '', 'Custom: ' . $file->original_filename);

                return [$key => $file->uuid];
            }
        )->toArray());

        // Create default avatars included from fleetbase
        $avatars = collect($options)->mapWithKeys(
            function ($option) {
                $key = str_replace(['.svg', '.png'], '', $option);

                return [$key => Utils::assetFromFleetbase('static/place-icons/' . $option)];
            }
        );

        return $customAvatars->merge($avatars);
    }

    /**
     * Returns a Point instance from the location of the model.
     */
    public function getLocationAsPoint(): SpatialPoint
    {
        return Utils::getPointFromCoordinates($this->location);
    }

    /**
     * Fills empty address attributes from a geocoded address, whichever
     * provider it came from.
     *
     * @return Place $this
     */
    public function fillWithAddress(\Geocoder\Location $address): Place
    {
        if (empty($this->street1)) {
            $this->setAttribute('street1', static::streetFromAddress($address));
        }

        if (empty($this->postal_code)) {
            $this->setAttribute('postal_code', $address->getPostalCode());
        }

        if (empty($this->neighborhood)) {
            $this->setAttribute('neighborhood', static::neighborhoodFromAddress($address));
        }

        if (empty($this->city)) {
            $this->setAttribute('city', $address->getLocality());
        }

        if (empty($this->building)) {
            $this->setAttribute('building', $address->getStreetNumber());
        }

        if (empty($this->province) && ($province = static::provinceFromAddress($address))) {
            $this->setAttribute('province', $province);
        }

        if (empty($this->country)) {
            $this->setAttribute('country', $address->getCountry() instanceof \Geocoder\Model\Country ? $address->getCountry()->getCode() : null);
        }

        if ($coordinates = $address->getCoordinates()) {
            $this->setAttribute('location', new SpatialPoint($coordinates->getLatitude(), $coordinates->getLongitude()));
        }

        return $this;
    }

    /**
     * Fills empty address attributes with Google address attributes.
     *
     * @return Place $this
     */
    public function fillWithGoogleAddress(\Geocoder\Provider\GoogleMaps\Model\GoogleAddress $address): Place
    {
        return $this->fillWithAddress($address);
    }

    /**
     * Returns an array of address attributes from a geocoded address,
     * whichever provider it came from.
     */
    public static function getAddressArray(?\Geocoder\Location $address): array
    {
        $attributes = ['location' => new SpatialPoint(0, 0)];

        if (!$address instanceof \Geocoder\Location) {
            return $attributes;
        }

        // Google results keep the street exactly as they always had it
        $streetAddress = $address instanceof \Geocoder\Provider\GoogleMaps\Model\GoogleAddress
            ? $address->getStreetAddress() ?? $address->getStreetNumber() . ' ' . $address->getStreetName()
            : static::streetFromAddress($address);
        $coordinates   = $address->getCoordinates();

        $attributes['name']         = $streetAddress;
        $attributes['street1']      = $streetAddress;
        $attributes['postal_code']  = $address->getPostalCode();
        $attributes['neighborhood'] = static::neighborhoodFromAddress($address);
        $attributes['city']         = $address->getLocality();
        $attributes['building']     = $address->getStreetNumber();
        $attributes['country']      = $address->getCountry() instanceof \Geocoder\Model\Country ? $address->getCountry()->getCode() : null;

        if ($province = static::provinceFromAddress($address)) {
            $attributes['province'] = $province;
        }

        if ($coordinates) {
            $attributes['location'] = new SpatialPoint($coordinates->getLatitude(), $coordinates->getLongitude());
        }

        return $attributes;
    }

    /**
     * Returns an array of address attributes using Google address object.
     */
    public static function getGoogleAddressArray(?\Geocoder\Provider\GoogleMaps\Model\GoogleAddress $address): array
    {
        return static::getAddressArray($address);
    }

    /**
     * The street line of a geocoded address: the provider's own street address
     * when it has one (Google), else the number and street, else the start of
     * the provider's full address line, else the name of what was found.
     */
    protected static function streetFromAddress(\Geocoder\Location $address): string
    {
        $streetAddress = trim((string) (static::addressValue($address, ['getStreetAddress']) ?? $address->getStreetNumber() . ' ' . $address->getStreetName()));
        if ($streetAddress !== '') {
            return $streetAddress;
        }

        // Google calls the full line the formatted address, Nominatim the display name
        $formattedAddress = static::addressValue($address, ['getFormattedAddress', 'getDisplayName']);
        if ($formattedAddress) {
            $parts = explode(',', $formattedAddress, 3);

            if (!isset($parts[2])) {
                return $formattedAddress;
            }

            // Google results keep the spacing they always had
            return $address instanceof \Geocoder\Provider\GoogleMaps\Model\GoogleAddress ? trim($parts[0] . ', ' . $parts[1]) : trim($parts[0]) . ', ' . trim($parts[1]);
        }

        return (string) static::addressValue($address, ['getName']);
    }

    /**
     * Google spells it neighborhood, Nominatim neighbourhood; every provider
     * has the sub-locality.
     */
    protected static function neighborhoodFromAddress(\Geocoder\Location $address): ?string
    {
        if ($address instanceof \Geocoder\Provider\GoogleMaps\Model\GoogleAddress) {
            return $address->getNeighborhood();
        }

        return static::addressValue($address, ['getNeighborhood', 'getNeighbourhood']) ?? $address->getSubLocality();
    }

    /**
     * The state or province of an address from a provider other than Google,
     * whose results never filled it.
     */
    protected static function provinceFromAddress(\Geocoder\Location $address): ?string
    {
        if ($address instanceof \Geocoder\Provider\GoogleMaps\Model\GoogleAddress) {
            return null;
        }

        $levels = $address->getAdminLevels();

        return static::addressValue($address, ['getState']) ?? ($levels->has(1) ? $levels->get(1)->getName() : null);
    }

    /**
     * The first non-empty value among the getters a provider's address model
     * has. Only the Location interface is common to every provider.
     */
    protected static function addressValue(\Geocoder\Location $address, array $getters): ?string
    {
        foreach ($getters as $getter) {
            if (method_exists($address, $getter) && is_scalar($value = $address->{$getter}()) && trim((string) $value) !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * Create a new Place instance from a geocoded address, whichever provider
     * it came from, and optionally save it to the database.
     *
     * @return \Fleetbase\Models\Place|null
     */
    public static function createFromAddress(\Geocoder\Location $address, bool $saveInstance = false): ?Place
    {
        $instance = (new static())->fillWithAddress($address);

        // Before saving or returning this instance check the database for a duplicate address
        // it cannot have any owner, and must belong to this session
        if ($duplicate = static::findExistingSharedPlace($instance->toArray())) {
            return $duplicate;
        }

        if ($saveInstance) {
            $instance->save();
        }

        return $instance;
    }

    /**
     * Create a new Place instance from a Google Address instance and optionally save it to the database.
     *
     * @return \Fleetbase\Models\Place|null
     */
    public static function createFromGoogleAddress(\Geocoder\Provider\GoogleMaps\Model\GoogleAddress $address, bool $saveInstance = false): ?Place
    {
        return static::createFromAddress($address, $saveInstance);
    }

    /**
     * Inserts a new Place record into the database with attributes from a
     * geocoded address, whichever provider it came from.
     *
     * @return string The UUID of the new record
     */
    public static function insertFromAddress(\Geocoder\Location $address)
    {
        return static::insertGetUuid(static::getAddressArray($address));
    }

    /**
     * Inserts a new Place record into the database with attributes from a Google Maps address.
     *
     * @return string The UUID of the new record
     */
    public static function insertFromGoogleAddress(\Geocoder\Provider\GoogleMaps\Model\GoogleAddress $address)
    {
        return static::insertFromAddress($address);
    }

    /**
     * Create a new Place instance from a geocoding lookup.
     *
     * @param bool $saveInstance
     *
     * @return \Fleetbase\Models\Place|null
     */
    public static function createFromGeocodingLookup(string $address, $saveInstance = false): ?Place
    {
        $results = Geocoding::lookupAddress($address);

        if ($results->isEmpty() || !$results->first()) {
            $place = (new static())->newInstance(['street1' => $address, 'location' => new SpatialPoint(0, 0)]);
            if ($saveInstance) {
                $place->save();
            }

            return $place;
        }

        return static::createFromAddress($results->first(), $saveInstance);
    }

    /**
     * Create a new Place instance from a geocoding lookup.
     */
    public static function getValuesFromGeocodingLookup(string $address): array
    {
        $results = Geocoding::lookupAddress($address);

        if ($results->isEmpty() || !$results->first()) {
            return ['street1' => $address, 'location' => new SpatialPoint(0, 0)];
        }

        return static::getAddressArray($results->first());
    }

    /**
     * Inserts a new place into the database from a geocoding lookup on an address.
     *
     * @return string|bool the UUID of the newly created place or false if the place was not created
     */
    public static function insertFromGeocodingLookup(string $address)
    {
        return static::insertGetUuid(static::getValuesFromGeocodingLookup($address));
    }

    /**
     * Whether a place array carries address fields, as opposed to being only coordinates.
     */
    public static function hasStructuredAddress(mixed $place): bool
    {
        if (!is_array($place)) {
            return false;
        }

        foreach (['street1', 'address', 'city', 'postal_code'] as $field) {
            if (static::normalizePlaceValue(data_get($place, $field)) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turn `latitude`/`longitude` (or `lat`/`lng`) on a structured place array into its
     * `location`, unless a location was given explicitly. The loose keys are removed so they are
     * not mass assigned.
     *
     * @param array<string, mixed> $place
     *
     * @return array<string, mixed>
     */
    public static function withProvidedLocation(array $place): array
    {
        $coordinates = array_intersect_key($place, array_flip(['latitude', 'longitude', 'lat', 'lng', 'lon']));

        if (empty($place['location']) && count($coordinates) >= 2) {
            $point = Utils::getPointFromCoordinatesStrict($coordinates);
            if ($point && !($point->getLat() == 0.0 && $point->getLng() == 0.0)) {
                $place['location'] = new SpatialPoint($point->getLat(), $point->getLng());
            }
        }

        return array_diff_key($place, array_flip(['latitude', 'longitude', 'lat', 'lng', 'lon']));
    }

    /**
     * Whether a structured place already has both a street and a usable location.
     *
     * @param array<string, mixed> $place
     */
    public static function hasProvidedLocationAndStreet(array $place): bool
    {
        if (static::normalizePlaceValue(data_get($place, 'street1')) === null || empty($place['location'])) {
            return false;
        }

        $point = Utils::getPointFromMixed($place['location']);

        return $point instanceof SpatialPoint && !($point->getLat() == 0.0 && $point->getLng() == 0.0);
    }

    /**
     * Compose a fuller geocoding query from structured place attributes.
     */
    public static function composeGeocodingQuery(array $place): ?string
    {
        $parts = [];

        foreach (['street1', 'street2', 'city', 'province', 'postal_code', 'country'] as $field) {
            $value = static::normalizePlaceValue(data_get($place, $field));
            if ($value) {
                $parts[] = $value;
            }
        }

        if (empty($parts)) {
            return null;
        }

        return implode(', ', array_values(array_unique($parts)));
    }

    /**
     * Normalize a place field value for matching and persistence.
     */
    public static function normalizePlaceValue($value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    /**
     * Merge explicit structured place attributes with geocoded fallbacks.
     * Explicit values always win.
     */
    public static function mergeStructuredPlaceAttributes(array $place, array $geocoded = []): array
    {
        $place = array_merge($geocoded, $place);

        foreach (['name', 'street1', 'street2', 'city', 'province', 'postal_code', 'country', 'phone'] as $field) {
            $normalized = static::normalizePlaceValue(data_get($place, $field));
            if ($normalized !== null) {
                $place[$field] = $normalized;
            } elseif (array_key_exists($field, $place)) {
                $place[$field] = null;
            }
        }

        if (!empty($place['location'])) {
            $place['location'] = Utils::getPointFromMixed($place['location']) ?? $place['location'];
        }

        return array_filter($place, fn ($value) => $value !== '');
    }

    /**
     * Find an existing shared place using normalized address identity.
     */
    public static function findExistingSharedPlace(array $place): ?Place
    {
        if (data_get($place, 'owner_uuid')) {
            return null;
        }

        $companyUuid = data_get($place, 'company_uuid', session('company'));
        $street1     = static::normalizePlaceValue(data_get($place, 'street1'));
        $city        = static::normalizePlaceValue(data_get($place, 'city'));
        $country     = static::normalizePlaceValue(data_get($place, 'country'));

        if (!$companyUuid || !$street1 || !$city || !$country) {
            return null;
        }

        $postalCode    = static::normalizePlaceValue(data_get($place, 'postal_code'));
        $street2       = static::normalizePlaceValue(data_get($place, 'street2'));
        $locationValue = data_get($place, 'location');
        $location      = new SpatialPoint(0, 0);
        if (!empty($locationValue)) {
            try {
                $location = Utils::getPointFromMixed($locationValue);
            } catch (\Throwable $e) {
                $location = new SpatialPoint(0, 0);
            }
        }

        $existingPlace = static::query()
            ->where('company_uuid', $companyUuid)
            ->whereNull('owner_uuid')
            ->whereNull('deleted_at')
            ->where('street1', $street1)
            ->where('city', $city)
            ->where('country', $country)
            ->when(
                $postalCode !== null,
                fn ($query) => $query->where('postal_code', $postalCode)
            )
            ->when(
                $postalCode === null,
                fn ($query) => $query->whereNull('postal_code')
            )
            ->when(
                $street2 !== null,
                fn ($query) => $query->where('street2', $street2)
            )
            ->first();

        if ($existingPlace) {
            return $existingPlace;
        }

        if (!$location instanceof SpatialPoint) {
            return null;
        }

        return static::query()
                ->where('company_uuid', $companyUuid)
                ->whereNull('owner_uuid')
                ->whereNull('deleted_at')
                ->where('street1', $street1)
                ->where('city', $city)
                ->where('country', $country)
                ->whereRaw('ST_Equals(location, ST_GeomFromText(?))', [
                    sprintf('POINT(%s %s)', $location->getLng(), $location->getLat()),
                ])
                ->first();
    }

    /**
     * Update safe missing fields on an existing shared place.
     */
    public static function hydrateSharedPlace(Place $existingPlace, array $values): Place
    {
        $updates = [];

        foreach (['name', 'street2', 'province', 'postal_code', 'neighborhood', 'district', 'building', 'phone'] as $field) {
            $current = static::normalizePlaceValue($existingPlace->{$field});
            $next    = static::normalizePlaceValue(data_get($values, $field));

            if ($current === null && $next !== null) {
                $updates[$field] = $next;
            }
        }

        $existingLocation = Utils::getPointFromMixed($existingPlace->location);
        $location         = Utils::getPointFromMixed(data_get($values, 'location'));
        $hasZeroLocation  = $existingLocation instanceof SpatialPoint
            && $existingLocation->getLat() == 0.0
            && $existingLocation->getLng() == 0.0;

        if (($existingLocation === null || $hasZeroLocation) && $location instanceof SpatialPoint) {
            $updates['location'] = $location;
        }

        if (!empty($updates)) {
            $existingPlace->fill($updates);
            $existingPlace->save();
        }

        return $existingPlace;
    }

    /**
     * Create a new Place instance from a geocoding lookup.
     *
     * @param bool $saveInstance
     *
     * @return \Fleetbase\Models\Place|null
     */
    public static function createFromReverseGeocodingLookup(SpatialPoint $point, $saveInstance = false): ?Place
    {
        // A geocoder that fails, or has no address for the point, leaves a
        // place at the given coordinates rather than no place at all
        try {
            $place = Geocoding::reverseFromCoordinates($point->getLat(), $point->getLng())->first();
        } catch (\Throwable $e) {
            Log::warning('Reverse geocoding lookup failed: ' . $e->getMessage(), ['latitude' => $point->getLat(), 'longitude' => $point->getLng()]);
            $place = null;
        }

        if (!$place) {
            $place = (new static())->newInstance(['location' => $point]);
        } elseif (empty($place->location)) {
            $place->setAttribute('location', $point);
        }

        if ($saveInstance) {
            $place->save();
        }

        return $place;
    }

    /**
     * Creates a new Place instance from given coordinates.
     *
     * @param SpatialPoint|array $coordinates
     * @param bool               $saveInstance
     *
     * @return \Fleetbase\Models\Place|null
     */
    public static function createFromCoordinates($coordinates, array $attributes = [], $saveInstance = false): ?Place
    {
        $instance = new Place();
        $point    = Utils::getPointFromMixed($coordinates);

        if ($coordinates instanceof SpatialPoint) {
            $latitude               = $coordinates->getLat();
            $longitude              = $coordinates->getLng();
        } elseif ($point instanceof SpatialPoint) {
            $latitude               = $point->getLat();
            $longitude              = $point->getLng();
        }

        $instance->setAttribute('location', new SpatialPoint($latitude, $longitude));
        $instance->fill($attributes);

        $results = Geocoding::lookupCoordinates($latitude, $longitude);

        if (!$results->isEmpty()) {
            $instance->fillWithAddress($results->first());
        }

        if ($saveInstance) {
            $instance->save();
        }

        return $instance;
    }

    /**
     * Inserts a new place into the database using latitude and longitude coordinates.
     *
     * @param SpatialPoint|array        $coordinates
     * @param SpatialPoint|string|array $coordinates the coordinates to use for the new place
     *
     * @return mixed returns the UUID of the new place on success or false on failure
     */
    public static function insertFromCoordinates($coordinates, array $attributes = [])
    {
        $attributes = array_merge([], $attributes);
        $point      = Utils::getPointFromMixed($coordinates);

        if ($coordinates instanceof SpatialPoint) {
            $attributes['location'] = $coordinates;
            $latitude               = $coordinates->getLat();
            $longitude              = $coordinates->getLng();
        } elseif ($point instanceof SpatialPoint) {
            $attributes['location'] = $point;
            $latitude               = $point->getLat();
            $longitude              = $point->getLng();
        }

        $results = Geocoding::lookupCoordinates($latitude, $longitude);

        if ($results->count() === 0) {
            return false;
        }

        $address = static::getAddressArray($results->first());
        $values  = array_merge($attributes, $address);

        return static::insertGetUuid($values);
    }

    /**
     * Creates a Place object from mixed input.
     *
     * @param array $attributes
     * @param bool  $saveInstance
     *
     * @return \Fleetbase\Models\Place|null
     */
    public static function createFromMixed($place, $attributes = [], $saveInstance = true): ?Place
    {
        // If place is already an instance
        if ($place instanceof Place) {
            return $place;
        }

        // If $place is a string
        if (is_string($place)) {
            // Check if $place is a valid public_id, return matching Place object if found
            if (Utils::isPublicId($place)) {
                return static::where('public_id', $place)->first();
            }

            // Check if $place is a valid uuid, return matching Place object if found
            if (Str::isUuid($place)) {
                return static::where('uuid', $place)->first();
            }

            // Attempt to find by address or name
            $resolvedFromSearch = static::query()
                ->where('company_uuid', session('company'))
                ->where(function ($q) use ($place) {
                    $q->where('street1', $place);
                    $q->orWhere('name', $place);
                })
                ->first();

            if ($resolvedFromSearch) {
                return $resolvedFromSearch;
            }

            // Return a new Place object created from a geocoding lookup
            return static::createFromGeocodingLookup($place, $saveInstance);
        }
        // If $place is only coordinates. An array that also carries address fields is a
        // structured place: its address is kept and the coordinates become its location.
        elseif (Utils::isCoordinatesStrict($place) && !static::hasStructuredAddress($place)) {
            return static::createFromCoordinates($place, $attributes, $saveInstance);
        }
        // If $place is an array
        elseif (is_array($place)) {
            // Get uuid if set
            $uuid = data_get($place, 'uuid');

            // If $place has a valid uuid and a matching Place object exists, return the uuid
            if (Str::isUuid($uuid) && $existingPlace = static::where('uuid', $uuid)->first()) {
                return $existingPlace;
            }

            // Get public_id if supplied if set
            $id = data_get($place, 'id') ?: data_get($place, 'public_id');

            // If $place has a valid uuid and a matching Place object exists, return the uuid
            if (Utils::isPublicId($id) && $existingPlace = static::where('public_id', $id)->first()) {
                return $existingPlace;
            }

            // Coordinates sent alongside the address are the caller's location for it.
            $place = static::withProvidedLocation($place);

            $query = static::composeGeocodingQuery($place)
                ?? static::normalizePlaceValue(data_get($place, 'address'))
                ?? static::normalizePlaceValue(data_get($place, 'street1'));

            // A street address that arrives with its own coordinates needs no lookup: geocoding
            // would only add latency and could move the pin to a different nearby address.
            $geocoded = [];
            if ($query && !static::hasProvidedLocationAndStreet($place)) {
                $geocoded = static::getValuesFromGeocodingLookup($query);
            }

            $values = static::mergeStructuredPlaceAttributes($place, $geocoded);

            if ($existingPlace = static::findExistingSharedPlace($values)) {
                return static::hydrateSharedPlace($existingPlace, $values);
            }

            if (empty($values['location'])) {
                $values['location'] = new SpatialPoint(0, 0);
            }

            return static::create($values);
        }
        // If $place is an address from a geocoder
        elseif ($place instanceof \Geocoder\Location) {
            return static::createFromAddress($place, $saveInstance);
        }

        return null;
    }

    /**
     * Inserts a new place into the database from mixed data.
     *
     * @param mixed $place the data to use to create the new place
     *
     * @return string|bool the UUID of the newly created place or false if the place was not created
     */
    public static function insertFromMixed($place)
    {
        if (Utils::isCoordinatesStrict($place)) {
            // create a place from coordinates using reverse loopup
            return static::insertFromCoordinates($place);
        } elseif (is_string($place)) {
            if (Utils::isPublicId($place)) {
                $resolvedPlace = static::where('public_id', $place)->first();

                if ($resolvedPlace) {
                    return $resolvedPlace->uuid;
                }
            }

            if (Str::isUuid($place)) {
                $resolvedPlace = static::where('uuid', $place)->first();

                if ($resolvedPlace) {
                    return $resolvedPlace->uuid;
                }
            }

            return static::insertFromGeocodingLookup($place);
        } elseif ($place instanceof \Geocoder\Location) {
            // Must be tested before the array/object arm below, which would
            // otherwise swallow it and flatten it to an array
            return static::insertFromAddress($place);
        } elseif (is_array($place) || is_object($place)) {
            // if place already exists just return uuid
            if (static::isValidPlaceUuid(data_get($place, 'uuid'))) {
                return data_get($place, 'uuid');
            }

            // if place already exists using `public_id` then resolve and return uuid
            if (static::isValidPlacePublicId(data_get($place, 'public_id'))) {
                $resolvedPlace = static::where('public_id', data_get($place, 'public_id'))->first();

                if ($resolvedPlace) {
                    return $resolvedPlace->uuid;
                }
            }

            $values = is_array($place) ? $place : (array) $place;

            // handle address if set
            if (!empty($values['address'])) {
                return static::insertFromGeocodingLookup($values['address']);
            }

            if ($existingPlace = static::findExistingSharedPlace($values)) {
                return $existingPlace->uuid;
            }

            // create a new place
            return static::insertGetUuid((array) $values);
        }
    }

    public static function isValidPlaceUuid($uuid): bool
    {
        return is_string($uuid) && Str::isUuid($uuid) && static::where('uuid', $uuid)->exists();
    }

    public static function isValidPlacePublicId($publicId): bool
    {
        return is_string($publicId) && Utils::isPublicId($publicId) && static::where('public_id', $publicId)->exists();
    }

    /**
     * Inserts a new row into the database and returns the UUID of the inserted row.
     *
     * @param array $values Associative array of values to be inserted
     *
     * @return string|false Returns the UUID of the inserted row if successful, false otherwise
     */
    public static function insertGetUuid($values = [])
    {
        $instance   = new static();
        $fillable   = $instance->getFillable();
        $insertKeys = array_keys($values);
        // clean insert data
        foreach ($insertKeys as $key) {
            if (!in_array($key, $fillable)) {
                unset($values[$key]);
            }
        }

        $values['uuid']         = $uuid = static::generateUuid();
        $values['public_id']    = static::generatePublicId('place');
        $values['created_at']   = Carbon::now()->toDateTimeString();
        $values['company_uuid'] = session('company');
        $values['_key']         = session('api_key', 'console');

        if (isset($values['location'])) {
            $values['location'] = Utils::parsePointToWkt($values['location']);
        }

        if ($existing = static::findExistingSharedPlace($values)) {
            return static::hydrateSharedPlace($existing, $values)->uuid;
        }

        if (isset($values['meta']) && (is_object($values['meta']) || is_array($values['meta']))) {
            $values['meta'] = json_encode($values['meta']);
        }

        $result = static::insert($values);

        // Inserted without model events
        if ($result) {
            static::invalidateApiCacheManually($values['company_uuid']);
        }

        return $result ? $uuid : false;
    }

    /**
     * Create a new Place instance from an import row.
     *
     * @param array       $row      the import row to create a Place from
     * @param int         $importId the ID of the import the row is associated with
     * @param string|null $country  an optional country to append to the address if it doesn't already contain it
     *
     * @return Place|null the newly created Place instance, or null if no valid address could be found
     */
    public static function createFromImportRow(array $row, ?string $importId = null, $country = null): ?Place
    {
        $addressFields = [
            'street_number' => ['alias' => ['number', 'house_number', 'st_number', 'street_number']],
            'street1'       => ['alias' => ['street', 'address']],
            'street2'       => ['alias' => ['unit', 'unit_number']],
            'city'          => ['alias' => ['town']],
            'neighborhood'  => ['alias' => ['district']],
            'province'      => ['alias' => ['state']],
            'country'       => ['alias' => []],
            'postal_code'   => ['alias' => ['postal', 'zip', 'zip_code']],
            'phone'         => ['alias' => ['phone', 'mobile', 'phone_number', 'number', 'cell', 'cell_phone', 'mobile_number', 'contact_number', 'tel', 'telephone', 'telephone_number']],
            'location'      => ['alias' => ['position']],
            'latitude'      => ['alias' => ['lat', 'x']],
            'longitude'     => ['alias' => ['lon', 'lng', 'long', 'y']],
        ];
        $address   = '';
        $latitude  = null;
        $longitude = null;

        foreach ($addressFields as $field => $options) {
            if ($field === 'phone') {
                continue;
            }

            if ($field === 'latitude') {
                $latitude = Utils::or($row, array_merge([$field], $options['alias']));
                continue;
            }

            if ($field === 'longitude') {
                $longitude = Utils::or($row, array_merge([$field], $options['alias']));
                continue;
            }

            $value = Utils::or($row, array_merge([$field], $options['alias']));
            if ($value) {
                $address .= $value . ' ';
            }
        }

        $address = rtrim($address);

        // if latitude and longitude provided
        if ($latitude && $longitude) {
            $address = $latitude . ', ' . $longitude;
        }

        // if no address
        if (!$address) {
            return null;
        }

        $place = static::createFromGeocodingLookup($address, false);
        foreach ($addressFields as $field => $options) {
            if ($place->isFillable($field) && empty($place->{$field})) {
                $value = Utils::or($row, array_merge([$field], $options['alias']));

                if ($value) {
                    $place->{$field} = $value;
                }
            }
        }

        if ($country && !Str::contains($address, $country)) {
            $address .= ' ' . $country;
        }

        // set the phone number if found
        $place->phone = Utils::or($row, $addressFields['phone']['alias']);

        // set meta data
        $meta = collect($row)->except(['name', ...$addressFields['street_number']['alias'], ...$addressFields['street1']['alias'], ...$addressFields['street2']['alias'], ...$addressFields['city']['alias'], ...$addressFields['neighborhood']['alias'], ...$addressFields['province']['alias'], ...$addressFields['postal_code']['alias'], ...$addressFields['phone']['alias']])->toArray();
        $place->setMeta($meta);

        // Handle location
        if (empty($place->location)) {
            if ($latitude && $longitude) {
                $place->location = new SpatialPoint($latitude, $longitude);
            } else {
                $place->location = new SpatialPoint(0, 0);
            }
        }

        // set the import id
        if ($importId) {
            $place->setAttribute('_import_id', $importId);
        }

        return $place;
    }

    /**
     * Creates a new Place instance from an imported row of data. This function primarily processes a
     * single or multiple column import to create a Place. Single column imports are expected to contain
     * an address, which is then geocoded. For multiple columns, the import is handled by another method,
     * `createFromImportRow`, assuming these columns directly map to the Place model's attributes.
     *
     * In cases where geocoding is necessary and succeeds, the newly created Place is optionally saved
     * to the database based on the $saveInstance parameter. If geocoding fails or no data is geocodable,
     * the address or data is passed to `createFromMixed` for handling.
     *
     * @param array $row          an associative array representing a row of data to import, typically with keys
     *                            as column names and values as the data entries
     * @param bool  $saveInstance Optional. Whether to save the newly created Place instance to the
     *                            database. Defaults to false, meaning the Place instance is not saved
     *                            unless specified.
     *
     * @return Place Returns a Place instance populated with the provided data or with data derived
     *               from the geocoding results. If the import data cannot directly create a valid Place,
     *               an attempt is made to handle it as mixed data.
     *
     * @throws \Throwable Throws an exception if the geocoding request fails, which should be handled
     *                    by the caller to manage any import or data entry errors.
     *
     * Example:
     * $data = ['address' => '123 Main St, Anytown, USA'];
     * $place = Place::createFromImport($data, true);
     */
    public static function createFromImport(array $row, bool $saveInstance = false): ?Place
    {
        // Filter array for null key values
        $row = array_filter($row);

        // Handle single column imports
        if (count(array_keys($row)) === 1) {
            // Get the single column name
            $columnName = array_keys($row)[0];

            // Handle when only address column is provided
            if (isset($row[$columnName])) {
                $address = $row[$columnName];

                // Store geocoding results
                $geocodingResults = collect();

                // Try geocoding query
                try {
                    $geocodingResults = Geocoding::query($address, null, null);
                } catch (\Throwable $e) {
                    return static::createFromMixed($address, ['company_uuid' => session('company')], $saveInstance);
                }

                if ($geocodingResults->count()) {
                    $place = $geocodingResults->first();
                    if ($place instanceof Place) {
                        // Set session values
                        $place->setAttribute('company_uuid', session('company'));
                        if ($saveInstance === true) {
                            $place->save();
                        }

                        return $place;
                    }
                }

                // If no geocoding results provided create place from string
                return static::createFromMixed($address, ['company_uuid' => session('company')], $saveInstance);
            }
        }

        // Handle multiple column import with address values
        $place = static::createFromImportRow($row);
        if ($place instanceof Place) {
            $place->setAttribute('company_uuid', session('company'));
            if ($saveInstance === true) {
                $place->save();
            }
        }

        return $place;
    }

    /**
     * Returns a formatted string representation of the address for this Place instance.
     *
     * @param array $except  an optional array of address components to exclude from the returned string
     * @param bool  $useHtml whether to format the returned string as HTML
     *
     * @return string the formatted address string
     */
    public function toAddressString($except = [], $useHtml = false)
    {
        return Utils::getAddressStringForPlace($this, $useHtml, $except);
    }

    /**
     * Get the full place address as a string.
     *
     * @param bool $useHtml whether to use HTML formatting for the address string
     *
     * @return string the full address as a string
     */
    public function getAddressString($useHtml = false)
    {
        return $this->toAddressString($useHtml);
    }

    /**
     * Get the vendor's address as an HTML string.
     *
     * @return string the vendor's address as an HTML string
     */
    public function getAddressHtmlAttribute()
    {
        return $this->getAddressString(true);
    }

    /**
     * Get the vendor's address as a string.
     *
     * @return string the vendor's address as a string
     */
    public function getAddressAttribute()
    {
        return $this->getAddressString();
    }
}
