<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\PolymorphicType;
use Fleetbase\FleetOps\Support\LabelPdf;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\FleetOps\Traits\HasTrackingNumber;
use Fleetbase\FleetOps\Traits\PayloadAccessors;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelCache;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Waypoint extends Model
{
    use HasUuid;
    // Writes bump the waypoints API cache version, which cached order lists embed.
    use HasApiModelCache;
    use HasPublicId;
    use TracksApiCredential;
    use HasTrackingNumber;
    use PayloadAccessors;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'waypoints';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'waypoint';

    /**
     * These attributes that can be queried.
     *
     * @var array
     */
    protected $searchableColumns = [];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = ['_key', '_import_id', 'company_uuid', 'payload_uuid', 'place_uuid', 'tracking_number_uuid', 'customer_uuid', 'customer_type', 'type', 'order', 'time_window_start', 'time_window_end', 'service_time', 'notes', 'pod_method', 'pod_required'];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array
     */
    protected $appends = ['status', 'status_code', 'tracking'];

    /**
     * Relationships to always append to model.
     *
     * @var array
     */
    protected $with = ['place'];

    /**
     * Relations whose rows the cached waypoint lists embed: the eager loaded place.
     *
     * @var string[]
     */
    protected $apiCacheDependencies = ['place'];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = [];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'customer_type'    => PolymorphicType::class,
        // Orchestrator
        'time_window_start' => 'datetime',
        'time_window_end'   => 'datetime',
        'service_time'      => 'integer',
        // Per-stop POD and notes (mirrors order-level fields)
        'pod_required'      => 'boolean',
    ];

    /**
     * The pdf source stream for label.
     */
    public function pdfLabel()
    {
        return LabelPdf::fromHtml($this->label());
    }

    /**
     * The pdf source stream for label.
     */
    public function pdfLabelStream()
    {
        return $this->pdfLabel()->stream();
    }

    /**
     * @return HasMany
     */
    public function entities()
    {
        return $this->hasMany(Entity::class, 'destination_uuid', 'place_uuid')->where('payload_uuid', $this->payload_uuid);
    }

    /**
     * The html for the shipment label.
     */
    public function label()
    {
        $this->load(['trackingNumber', 'company', 'place', 'entities']);

        return view('fleetops::labels/waypoint-label', [
            'waypoint'          => $this,
            'dropoff'           => $this->place,
            'entities'          => $this->entities()->get(),
            'trackingNumber'    => $this->trackingNumber,
            'company'           => $this->company,
        ])->render();
    }

    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    public function trackingNumber(): BelongsTo
    {
        return $this->belongsTo(TrackingNumber::class);
    }

    public function proofs(): HasMany
    {
        return $this->hasMany(Proof::class, 'subject_uuid');
    }

    public function payload(): BelongsTo
    {
        return $this->belongsTo(Payload::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(\Fleetbase\Models\Company::class);
    }

    public function customer(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'customer_type', 'customer_uuid');
    }

    /**
     * The tracking number for waypoint.
     */
    public function getTrackingAttribute()
    {
        return data_get($this, 'trackingNumber.tracking_number');
    }

    /**
     * The latest tracking status for waypoint.
     */
    public function getStatusAttribute()
    {
        return data_get($this, 'trackingNumber.last_status');
    }

    /**
     * The latest tracking status code for waypoint.
     */
    public function getStatusCodeAttribute()
    {
        return data_get($this, 'trackingNumber.last_status_code');
    }

    /**
     * The latest tracking status code for waypoint.
     */
    public function getCompleteAttribute()
    {
        return data_get($this, 'trackingNumber.last_status_complete');
    }

    public static function insertGetUuid($values = [], ?Payload $payload = null)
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

        $values['uuid']         = $uuid = static::newUuid();
        $values['public_id']    = static::newPublicId();
        $values['_key']         = session('api_key') ?? 'console';
        $values['created_at']   = static::currentTimestamp();
        $values['company_uuid'] = session('company');

        if ($payload) {
            $values['payload_uuid'] = $payload->uuid;
        }

        if (isset($values['meta']) && (is_object($values['meta']) || is_array($values['meta']))) {
            $values['meta'] = json_encode($values['meta']);
        }

        $result = static::insertWaypoint($values);
        if ($result && $payload) {
            // create tracking number for entity
            $trackingNumberId = static::createTrackingNumber([
                'owner_uuid'      => $uuid,
                'owner_type'      => Utils::getModelClassName('waypoint'),
                'owner_public_id' => $values['public_id'],
                'region'          => $payload->getPickupRegion(),
                'location'        => static::pickupLocationWkt($payload),
            ]);

            // set tracking number
            static::updateTrackingNumberUuid($uuid, $trackingNumberId);
        }

        // Inserted and updated without model events
        if ($result) {
            static::invalidateApiCacheManually($values['company_uuid']);
        }

        return $result ? $uuid : false;
    }

    protected static function newUuid(): string
    {
        return static::generateUuid();
    }

    protected static function newPublicId(): string
    {
        return static::generatePublicId('waypoint');
    }

    protected static function currentTimestamp(): string
    {
        return Carbon::now()->toDateTimeString();
    }

    protected static function insertWaypoint(array $values): bool
    {
        return static::insert($values);
    }

    protected static function createTrackingNumber(array $values)
    {
        return TrackingNumber::insertGetUuid($values);
    }

    protected static function pickupLocationWkt(Payload $payload)
    {
        return Utils::parsePointToWkt($payload->getPickupLocation());
    }

    protected static function updateTrackingNumberUuid(string $uuid, mixed $trackingNumberId): void
    {
        static::where('uuid', $uuid)->update(['tracking_number_uuid' => $trackingNumberId]);
    }

    /**
     * Get this waypoint place record.
     */
    public function getPlace(): ?Place
    {
        $this->loadMissing('place');

        return $this->place ?? Place::where('uuid', $this->place_uuid)->first();
    }

    /**
     * Find the first waypoint for a given place and order/payload.
     *
     * This method attempts to locate a waypoint belonging to the provided order's payload
     * that is associated with the given place. It supports lookup by:
     * - `Place` model instance (direct UUID match),
     * - UUID string (direct lookup on `place_uuid`),
     * - or public identifier string (fallback through `whereHas('place')`).
     *
     * @param \Fleetbase\Models\Place|string                    $place   the place instance or identifier (UUID or public_id)
     * @param \Fleetbase\Models\Order|\Fleetbase\Models\Payload $order   the order or payload model to scope the search
     * @param array                                             $with    optional relationships to eager load
     * @param array                                             $columns columns to select from the waypoints table
     *
     * @return static|null the matching waypoint, or null if none is found
     *
     * @throws \InvalidArgumentException if the provided order or payload is missing a payload UUID
     */
    public static function findByPlace(
        Place|string $place,
        Order|Payload $order,
        array $with = [],
        array $columns = ['*'],
    ): ?self {
        $payloadId = match (true) {
            $order instanceof Order => $order->payload_uuid,
            default                 => $order->uuid,
        };

        if (!$payloadId) {
            throw new \InvalidArgumentException('Missing payload UUID for lookup.');
        }

        if ($place instanceof Place) {
            return static::with($with)
                ->select($columns)
                ->where('payload_uuid', $payloadId)
                ->where('place_uuid', $place->uuid)
                ->first();
        }

        if (Str::isUuid($place)) {
            return static::with($with)
                ->select($columns)
                ->where('payload_uuid', $payloadId)
                ->where('place_uuid', $place)
                ->first();
        }

        return static::with($with)
            ->select($columns)
            ->where('payload_uuid', $payloadId)
            ->whereHas('place', fn ($q) => $q->where('public_id', $place))
            ->first();
    }
}
