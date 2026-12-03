<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\LaravelMysqlSpatial\Eloquent\SpatialTrait;
use Fleetbase\Models\Model;
use Fleetbase\Models\User;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A failed delivery attempt: why a driver could not deliver, what they did to show they tried,
 * and what happens to the parcel. Written by Support\DeliveryAttempts; see the migration for
 * the statuses and what `meta` holds.
 *
 * Its photos and the neighbour's signature are proofs whose subject is the attempt, with their
 * `data.attempt_role`: evidence (the attempt's own photos), safe_place, or signature.
 */
class DeliveryAttempt extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SpatialTrait;
    use SoftDeletes;

    public const STATUSES = ['awaiting_dispatch', 'applied', 'returned'];

    protected $table = 'delivery_attempts';

    /** `attempt_…`, as the ids kept on orders before this table were. */
    protected $publicIdType = 'attempt';

    protected $searchableColumns = ['public_id', 'reason', 'note', 'neighbour_name', 'safe_place'];

    protected $filterParams = ['order', 'driver', 'reason', 'outcome', 'status', 'created_at', 'occurred_at', 'from', 'to'];

    protected $fillable = [
        'company_uuid',
        'order_uuid',
        'waypoint_uuid',
        'place_uuid',
        'driver_uuid',
        'vehicle_uuid',
        'work_order_uuid',
        'number',
        'reason',
        'note',
        'calls',
        'location',
        'distance_m',
        'outcome',
        'status',
        'decided_by',
        'decided_by_user_uuid',
        'decide_by',
        'instruction',
        'neighbour_name',
        'neighbour_house',
        'safe_place',
        'rescheduled_for',
        'occurred_at',
        'applied_at',
        'returned_at',
        'meta',
    ];

    protected $spatialFields = ['location'];

    protected $casts = [
        'calls'           => Json::class,
        'instruction'     => Json::class,
        'meta'            => Json::class,
        'number'          => 'integer',
        'distance_m'      => 'integer',
        'decide_by'       => 'datetime',
        'rescheduled_for' => 'date',
        'occurred_at'     => 'datetime',
        'applied_at'      => 'datetime',
        'returned_at'     => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_uuid', 'uuid')->withoutGlobalScopes();
    }

    public function waypoint(): BelongsTo
    {
        return $this->belongsTo(Waypoint::class, 'waypoint_uuid', 'uuid');
    }

    /** The place of the stop that failed. */
    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class, 'place_uuid', 'uuid')->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_uuid', 'uuid')->withTrashed();
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_uuid', 'uuid')->withTrashed();
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'work_order_uuid', 'uuid');
    }

    /** Whoever in dispatch answered it, or changed it. */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_uuid', 'uuid');
    }

    /** Its photos and signature (proofs store their subject's class with a leading backslash, so by uuid alone). */
    public function proofs(): HasMany
    {
        return $this->hasMany(Proof::class, 'subject_uuid', 'uuid')->orderBy('created_at');
    }

    public function isAwaitingDispatch(): bool
    {
        return $this->status === 'awaiting_dispatch';
    }

    public function metaValue(string $key, mixed $default = null): mixed
    {
        return data_get($this->meta, $key, $default);
    }

    /** Sets keys in `meta` (null removes one). */
    public function setMetaValues(array $values): static
    {
        $meta = (array) ($this->meta ?? []);
        foreach ($values as $key => $value) {
            if ($value === null) {
                unset($meta[$key]);
            } else {
                $meta[$key] = $value;
            }
        }
        $this->meta = $meta;

        return $this;
    }
}
