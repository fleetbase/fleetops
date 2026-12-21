<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\FleetOps\Casts\Point;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\LaravelMysqlSpatial\Eloquent\SpatialTrait;
use Fleetbase\Models\Model;
use Fleetbase\Support\ApiModelCache;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\SendsWebhooks;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class TrackingStatus extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use HasMetaAttributes;
    use SendsWebhooks;
    use TracksApiCredential;
    use SpatialTrait;

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'tracking_statuses';

    /**
     * The type of public Id to generate.
     *
     * @var string
     */
    protected $publicIdType = 'status';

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
    protected $fillable = [
        '_key',
        'company_uuid',
        'tracking_number_uuid',
        'proof_uuid',
        'status',
        'details',
        'code',
        'complete',
        'city',
        'province',
        'postal_code',
        'country',
        'location',
    ];

    /**
     * The attributes that are spatial columns.
     *
     * @var array
     */
    protected $spatialFields = [
        'location',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'meta'     => Json::class,
        'location' => Point::class,
        'complete' => 'boolean',
    ];

    /**
     * Attributes that is filterable on this model.
     *
     * @var array
     */
    protected $filterParams = [
        'order',
        'entity',
    ];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array
     */
    protected $appends = [];

    /**
     * The attributes excluded from the model's JSON form.
     *
     * @var array
     */
    protected $hidden = [];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function trackingNumber()
    {
        return $this->belongsTo(TrackingNumber::class);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function proof()
    {
        return $this->belongsTo(Proof::class);
    }

    public function setCodeAttribute($code)
    {
        $this->attributes['code'] = static::prepareCode($code);
    }

    public function setStatusAttribute($status)
    {
        $this->attributes['status'] = Str::title($status);
    }

    public static function prepareCode($string)
    {
        $string = str_replace(' ', '_', $string);
        $string = preg_replace('/[^A-Za-z0-9\-_]/', '', $string);
        $string = strtoupper($string);

        return $string;
    }

    public static function insertGetUuid($values = [], ?TrackingNumber $trackingNumber = null)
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

        if ($trackingNumber) {
            $values['tracking_number_uuid'] = $trackingNumber->uuid;
            $values['status']               = Str::title($trackingNumber->type . ' created');
            $values['details']              = 'New ' . Str::lower($trackingNumber->type) . ' created.';
        }

        if (isset($values['meta']) && (is_object($values['meta']) || is_array($values['meta']))) {
            $values['meta'] = json_encode($values['meta']);
        }

        $result = static::insertTrackingStatus($values);

        // Inserted without model events
        if ($result) {
            ApiModelCache::invalidateModelCache($instance, $values['company_uuid']);
        }

        return $result ? $uuid : false;
    }

    protected static function newUuid(): string
    {
        return (string) Str::uuid();
    }

    protected static function newPublicId(): string
    {
        return static::generatePublicId('status');
    }

    /** When what is written down now happened, if not now. */
    protected static ?Carbon $happenedAt = null;

    /**
     * Everything written down in the callback happened at that time (an operator says so later).
     */
    public static function happenedAt(?\DateTimeInterface $at, callable $write): mixed
    {
        $before             = static::$happenedAt;
        static::$happenedAt = $at ? Carbon::instance($at) : null;
        try {
            return $write();
        } finally {
            static::$happenedAt = $before;
        }
    }

    protected static function currentTimestamp(): string
    {
        return (static::$happenedAt ?? Carbon::now())->toDateTimeString();
    }

    protected static function insertTrackingStatus(array $values): bool
    {
        return static::insert($values);
    }

    public function isComplete(): bool
    {
        return Utils::isTrue($this->complete);
    }
}
