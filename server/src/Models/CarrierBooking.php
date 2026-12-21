<?php

namespace Fleetbase\FleetOps\Models;

use Fleetbase\Carriers\TrackingStatus;
use Fleetbase\Casts\Json;
use Fleetbase\Models\CarrierAccount;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An order sent to a carrier.
 *
 * `status` is one of {@see TrackingStatus}, or `unanswered` while the
 * carrier has not said whether it took the booking, or `proposed` while a
 * rule waits to be allowed to book it. A booking is open until
 * it is delivered, returned or cancelled; an order has at most one open.
 */
class CarrierBooking extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    /** The request went out and no answer came back: it may or may not exist at the carrier. */
    public const UNANSWERED = 'unanswered';

    /** A rule would book this and may not without being asked: nothing exists at the carrier yet. */
    public const PROPOSED = 'proposed';

    /** A proposal a dispatcher turned down, or that was overtaken. */
    public const SKIPPED = 'skipped';

    public const BY_PERSON = 'person';
    public const BY_RULE   = 'rule';

    protected $table = 'carrier_bookings';

    protected $publicIdType = 'booking';

    protected $fillable = [
        'company_uuid', 'order_uuid', 'carrier_account_uuid', 'carrier', 'carrier_name', 'request_reference', 'reference', 'tracking_number', 'tracking_url', 'service', 'service_name',
        'status', 'status_note', 'cost', 'customer_price', 'currency', 'booked_by', 'booked_by_uuid', 'driver', 'position', 'events', 'meta', 'arrives_at', 'status_at', 'checked_at', 'closed_at',
    ];

    protected $casts = [
        'driver'         => Json::class,
        'position'       => Json::class,
        'events'         => Json::class,
        'meta'           => Json::class,
        'cost'           => 'integer',
        'customer_price' => 'integer',
        'arrives_at'     => 'datetime',
        'status_at'      => 'datetime',
        'checked_at'     => 'datetime',
        'closed_at'      => 'datetime',
    ];

    /** What the driver kept for itself stays on the server. */
    protected $hidden = ['meta'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_uuid', 'uuid');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CarrierAccount::class, 'carrier_account_uuid', 'uuid')->withTrashed();
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null && !$this->isProposal() && !TrackingStatus::isFinal($this->status);
    }

    /** Waiting for a dispatcher's yes or no. */
    public function isProposal(): bool
    {
        return $this->status === self::PROPOSED && $this->closed_at === null;
    }

    public function isUnanswered(): bool
    {
        return $this->status === self::UNANSWERED;
    }

    /** What is left for the business: the customer's price less the carrier's. Null when either is not known. */
    public function margin(): ?int
    {
        return $this->cost === null || $this->customer_price === null ? null : $this->customer_price - $this->cost;
    }
}
