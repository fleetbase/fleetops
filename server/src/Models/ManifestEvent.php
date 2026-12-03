<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a manifest: a stop added, removed, moved or finished, the sequence
 * rewritten, the manifest's status changed. Written only by Support\Manifests\ManifestEvents.
 *
 * `source` says what made the change (driver, dispatch, orchestrator, order_flow, system,
 * backfill); `user_uuid` / `driver_uuid` say who, when someone did. `before` / `after` hold
 * what changed, and the deltas what it did to the route's distance and time when known.
 */
class ManifestEvent extends Model
{
    use HasUuid;

    public const UPDATED_AT = null;

    protected $table = 'manifest_events';

    protected $fillable = [
        'company_uuid',
        'manifest_uuid',
        'manifest_stop_uuid',
        'type',
        'source',
        'user_uuid',
        'driver_uuid',
        'revision',
        'before',
        'after',
        'distance_delta_m',
        'duration_delta_s',
        'meta',
        'created_at',
    ];

    protected $casts = [
        'before'           => Json::class,
        'after'            => Json::class,
        'meta'             => Json::class,
        'revision'         => 'integer',
        'distance_delta_m' => 'integer',
        'duration_delta_s' => 'integer',
        'created_at'       => 'datetime',
    ];

    public function manifest(): BelongsTo
    {
        return $this->belongsTo(Manifest::class, 'manifest_uuid', 'uuid');
    }

    public function stop(): BelongsTo
    {
        return $this->belongsTo(ManifestStop::class, 'manifest_stop_uuid', 'uuid');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_uuid', 'uuid');
    }
}
