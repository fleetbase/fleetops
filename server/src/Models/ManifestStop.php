<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasMetaAttributes;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\TracksApiCredential;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * ManifestStop.
 *
 * Represents a single physical stop within a Manifest. Each stop links to:
 *   - The parent Manifest
 *   - The Order being fulfilled at this stop (none for a fuel, break, depot or custom stop)
 *   - The Place (physical address) to visit
 *   - Optionally, the specific Waypoint within the order's Payload
 *
 * The sequence field holds the driving order (1-indexed). An order has one stop per point:
 * its pickup, each of its waypoints and its drop-off (`kind` order_point, `role` says which).
 */
class ManifestStop extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasMetaAttributes;
    use HasApiModelBehavior;
    use TracksApiCredential;
    use SoftDeletes;

    /**
     * The database table used by the model.
     */
    protected $table = 'manifest_stops';

    /**
     * The type of public ID to generate.
     */
    protected $publicIdType = 'mstop';

    /**
     * Mass-assignable attributes.
     */
    protected $fillable = [
        'manifest_uuid',
        'order_uuid',
        'place_uuid',
        'waypoint_uuid',
        'kind',
        'role',
        'status',
        'sequence',
        'locked',
        'added_by',
        'label',
        'planned_duration_s',
        'estimated_arrival',
        'actual_arrival',
        'distance_from_prev_m',
        'duration_from_prev_s',
        'meta',
    ];

    /**
     * Attribute casts.
     */
    protected $casts = [
        'meta'                 => Json::class,
        'estimated_arrival'    => 'datetime',
        'actual_arrival'       => 'datetime',
        'sequence'             => 'integer',
        'distance_from_prev_m' => 'integer',
        'duration_from_prev_s' => 'integer',
        'planned_duration_s'   => 'integer',
        'locked'               => 'boolean',
    ];

    /** A stop at one of an order's points (pickup, waypoint, drop-off, return). */
    public const KIND_ORDER_POINT = 'order_point';
    public const KINDS            = ['order_point', 'fuel', 'break', 'depot', 'custom'];

    public const ADDED_BY_DRIVER       = 'driver';
    public const ADDED_BY_DISPATCH     = 'dispatch';
    public const ADDED_BY_ORCHESTRATOR = 'orchestrator';
    public const ADDED_BY_SYSTEM       = 'system';

    /** Done with: completed or skipped. */
    public const DONE_STATUSES = ['completed', 'skipped'];

    /**
     * Attributes appended to the model's JSON representation.
     */
    protected $appends = [
        'tracking_number',
        'address',
    ];

    // ── Relationships ─────────────────────────────────────────────────────────

    /**
     * The parent manifest.
     */
    public function manifest(): BelongsTo
    {
        return $this->belongsTo(Manifest::class, 'manifest_uuid', 'uuid');
    }

    /**
     * The order this stop fulfils.
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_uuid', 'uuid')
            ->with(['trackingNumber', 'payload.dropoff']);
    }

    /**
     * The physical Place to visit.
     */
    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class, 'place_uuid', 'uuid');
    }

    /**
     * The specific Waypoint within the order payload (nullable).
     */
    public function waypoint(): BelongsTo
    {
        return $this->belongsTo(Waypoint::class, 'waypoint_uuid', 'uuid');
    }

    // ── Computed Attributes ───────────────────────────────────────────────────

    public function getTrackingNumberAttribute(): ?string
    {
        return $this->order?->trackingNumber?->tracking_number;
    }

    public function getAddressAttribute(): ?string
    {
        return $this->place?->address ?? $this->order?->payload?->dropoff?->address;
    }

    // ── Business Logic ────────────────────────────────────────────────────────

    /** True for a stop that stands for one of an order's points. */
    public function isOrderPoint(): bool
    {
        return ($this->kind ?? self::KIND_ORDER_POINT) === self::KIND_ORDER_POINT && (bool) $this->order_uuid;
    }

    /**
     * Mark this stop as arrived and record the actual arrival time. The first arrival
     * starts the manifest.
     */
    public function markArrived(): self
    {
        $this->update(['status' => 'arrived', 'actual_arrival' => $this->actual_arrival ?? now()]);
        $this->manifest?->markStarted();

        return $this;
    }

    /**
     * Mark this stop as completed and trigger manifest auto-completion check.
     */
    public function markCompleted(): self
    {
        $this->update(['status' => 'completed']);
        $this->manifest?->markStarted();
        $this->manifest?->checkAndAutoComplete();

        return $this;
    }

    /**
     * Mark this stop as skipped.
     */
    public function markSkipped(): self
    {
        $this->update(['status' => 'skipped']);
        $this->manifest?->checkAndAutoComplete();

        return $this;
    }
}
