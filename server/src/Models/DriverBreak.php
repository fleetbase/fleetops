<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Models\Model;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One break a driver took while on duty. `ended_at` is null while it is still
 * running. Written only by Support\DriverBreaks.
 */
class DriverBreak extends Model
{
    use HasUuid;
    use SoftDeletes;

    protected $table = 'driver_breaks';

    protected $fillable = ['company_uuid', 'driver_uuid', 'started_at', 'ended_at', 'planned_minutes'];

    protected $casts = [
        'started_at'      => 'datetime',
        'ended_at'        => 'datetime',
        'planned_minutes' => 'integer',
    ];

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_uuid', 'uuid');
    }
}
