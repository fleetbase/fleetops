<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Models\File;
use Fleetbase\Models\Model;
use Fleetbase\Models\User;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Cash a driver handed in at the depot: the orders it covers, what the app
 * says was collected, what the depot counted, and who took it. Written by
 * Support\CashHandovers; see the migration for the statuses.
 */
class CashHandover extends Model
{
    use HasUuid;
    use HasPublicId;
    use HasApiModelBehavior;
    use SoftDeletes;

    public const STATUSES = ['waiting', 'confirmed', 'short', 'over', 'disputed'];

    /** Confirmed one way or another: the cash reached the depot. */
    public const SETTLED = ['confirmed', 'short', 'over', 'disputed'];

    protected $table = 'cash_handovers';

    protected $publicIdType = 'cash_handover';

    /**
     * Every write is announced, for extensions that keep the books on it (Ledger).
     */
    protected $dispatchesEvents = [
        'saved' => \Fleetbase\FleetOps\Events\CashHandoverSaved::class,
    ];

    protected $fillable = [
        'company_uuid',
        'driver_uuid',
        'received_by_uuid',
        'received_by_name',
        'method',
        'status',
        'currency',
        'amount_expected',
        'amount_counted',
        'difference',
        'orders',
        'signature_file_uuid',
        'note',
        'depot_note',
        'handed_at',
        'confirmed_at',
        'meta',
    ];

    protected $casts = [
        'orders'          => Json::class,
        'meta'            => Json::class,
        'amount_expected' => 'integer',
        'amount_counted'  => 'integer',
        'difference'      => 'integer',
        'handed_at'       => 'datetime',
        'confirmed_at'    => 'datetime',
    ];

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'driver_uuid', 'uuid');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_uuid', 'uuid');
    }

    public function signature(): BelongsTo
    {
        return $this->belongsTo(File::class, 'signature_file_uuid', 'uuid');
    }

    /** The uuids of the orders this hand-over covers. */
    public function orderUuids(): array
    {
        return collect((array) $this->orders)->pluck('uuid')->filter()->values()->all();
    }
}
